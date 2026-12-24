<?php
namespace AutoDealership\Admin;

use AutoDealership\Operations\OutboxService;

defined( 'ABSPATH' ) || exit;

/** Restricted operational monitor for the local outbox and scheduled jobs. */
final class OutboxPage {
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_adc_retry_outbox', array( self::class, 'retry' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			'adc-audit',
			__( 'مراقبة المهام', 'auto-dealership-core' ),
			__( 'مراقبة المهام', 'auto-dealership-core' ),
			'adc_view_outbox',
			'adc-outbox',
			array( self::class, 'render' )
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'adc_view_outbox' ) ) {
			wp_die( esc_html__( 'لا تملك صلاحية عرض مراقبة المهام.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$status = in_array( $status, OutboxService::STATUSES, true ) ? $status : '';
		$page   = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$counts = OutboxService::counts();
		$events = OutboxService::events( $status, $page, 50 );
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>">
			<h1><?php esc_html_e( 'مراقبة المهام والطابور', 'auto-dealership-core' ); ?></h1>
			<?php \AutoDealership\Operations\JobRuntime::notice(); ?>
			<?php \AutoDealership\Operations\JobRuntime::panel(); ?>
			<?php self::notice(); ?>
			<?php if ( is_wp_error( $counts ) || is_wp_error( $events ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'المخطط التشغيلي غير جاهز. أكمل ترقية قاعدة البيانات ثم أعد فتح الصفحة.', 'auto-dealership-core' ); ?></p></div>
			<?php else : ?>
				<p><?php esc_html_e( 'تعرض هذه الصفحة البيانات التشغيلية الآمنة فقط. لا يتم عرض محتوى الرسائل أو مفاتيح منع التكرار.', 'auto-dealership-core' ); ?></p>
				<?php self::render_counts( $counts, $status ); ?>
				<?php self::render_jobs(); ?>
				<?php self::render_events( $events ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function retry(): void {
		if ( ! current_user_can( 'adc_manage_outbox' ) ) {
			wp_die( esc_html__( 'لا تملك صلاحية إعادة محاولة المهمة.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$id = absint( $_POST['event_id'] ?? 0 );
		check_admin_referer( 'adc_retry_outbox_' . $id );
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$result = OutboxService::retry_failed( $id, $reason );
		$notice = is_wp_error( $result ) ? $result->get_error_code() : 'retried';
		$redirect_args = array( 'page'=>'adc-outbox', 'adc_notice'=>$notice );
		$status = sanitize_key( wp_unslash( $_POST['return_status'] ?? '' ) ); if ( in_array( $status, OutboxService::STATUSES, true ) ) { $redirect_args['status'] = $status; }
		$redirect_args['paged'] = max( 1, absint( $_POST['return_paged'] ?? 1 ) );
		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function render_counts( array $counts, string $selected ): void {
		echo '<h2>' . esc_html__( 'حالة الطابور', 'auto-dealership-core' ) . '</h2><ul class="subsubsub">';
		$total = array_sum( $counts );
		$links = array( '' => __( 'الكل', 'auto-dealership-core' ) ) + array_combine( OutboxService::STATUSES, OutboxService::STATUSES );
		foreach ( $links as $status => $label ) {
			$count = '' === $status ? $total : $counts[ $status ];
			$url = add_query_arg( array_filter( array( 'page'=>'adc-outbox', 'status'=>$status ) ), admin_url( 'admin.php' ) );
			printf( '<li><a class="%1$s" href="%2$s">%3$s <span class="count">(%4$d)</span></a> | </li>', $selected === $status ? 'current' : '', esc_url( $url ), esc_html__( $label, 'auto-dealership-core' ), absint( $count ) );
		}
		echo '</ul><div class="clear"></div>';
	}

	private static function timestamp( $value ): int {
		if ( is_numeric( $value ) ) { return max( 0, (int) $value ); }
		if ( ! is_string( $value ) || '' === trim( $value ) ) { return 0; }
		$parsed = strtotime( trim( $value ) . ' UTC' );
		return false === $parsed ? 0 : max( 0, (int) $parsed );
	}

	private static function site_time( $value ): string {
		$timestamp = self::timestamp( $value );
		return $timestamp ? wp_date( 'Y-m-d H:i T', $timestamp ) : '';
	}

	private static function text( string $ar, string $en ): string {
		return \AutoDealership\Core\ProductSetup::t( $ar, $en );
	}

	private static function render_jobs(): void {
		$jobs = array(
			'adc_process_outbox'       => __( 'معالجة طابور الأحداث', 'auto-dealership-core' ),
			'adc_expire_reservations'  => __( 'إنهاء الحجوزات المنتهية', 'auto-dealership-core' ),
			'adc_privacy_retention'     => __( 'سياسة الاحتفاظ والخصوصية', 'auto-dealership-core' ),
			'adc_scan_followups' => __( 'تنبيهات المتابعة', 'auto-dealership-core' ),
			'adc_prune_request_limits' => __( 'صيانة حدود الطلبات', 'auto-dealership-core' ),
			'adc_verification_prune' => __( 'صيانة تأكيد البريد', 'auto-dealership-core' ),
			'adc_access_maintenance' => __( 'مراجعة صلاحيات الوصول', 'auto-dealership-core' ),
			'wp_update_themes' => __( 'فحص تحديثات القوالب', 'auto-dealership-core' ),
			'wp_update_plugins' => __( 'فحص تحديثات الإضافات', 'auto-dealership-core' ),
			'wp_version_check' => __( 'فحص إصدار ووردبريس', 'auto-dealership-core' ),
		);
		$health = get_option( 'adc_outbox_health', array() );
		$runtime = \AutoDealership\Operations\JobRuntime::status();
		$health = is_array( $health ) ? $health : array();
		?>
		<h2><?php esc_html_e( 'المهام المجدولة', 'auto-dealership-core' ); ?></h2>
		<p data-job-monitor-timezone="<?php echo esc_attr( wp_timezone_string() ); ?>"><?php echo esc_html( self::text( 'الأوقات التالية بتوقيت الموقع، والتشغيل المجدول لا يثبت التنفيذ حتى يظهر آخر تشغيل فعلي.', 'Times below use the site timezone; a scheduled time does not prove that a job ran until an observed run appears.' ) ); ?></p>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'المهمة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'التشغيل التالي (توقيت الموقع)', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'آخر تشغيل معروف (توقيت الموقع)', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'العمر والحالة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'النتيجة أو سبب التعطل', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
		<?php foreach ( $jobs as $hook => $label ) :
			$next = wp_next_scheduled( $hook );
			$is_outbox = 'adc_process_outbox' === $hook;
			$observed = $runtime['jobs'][$hook] ?? array();
			$last_timestamp = ! empty( $observed['finished'] ) ? (int) $observed['finished'] : ( $is_outbox && is_array( $health ) ? self::timestamp( $health['finished_at'] ?? '' ) : 0 );
			$last = self::site_time( $last_timestamp );
			$age = $last_timestamp ? human_time_diff( $last_timestamp, time() ) : '';
			$job_status = (string) ( $observed['status'] ?? ( $is_outbox && $last_timestamp ? ( ! empty( $health['summary']['error'] ) ? 'failed' : 'ok' ) : '' ) );
			$reason = sanitize_key( (string) ( $observed['error'] ?? '' ) );
			$summary = $is_outbox && is_array( $health['summary'] ?? null ) ? wp_json_encode( $health['summary'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
			if ( $is_outbox && ! $reason && is_array( $health['summary'] ?? null ) ) { $reason = sanitize_key( (string) ( $health['summary']['error'] ?? '' ) ); }
			if(!$summary && $observed){$summary=($observed['status']??'').' / '.($observed['source']??'');}
			$status_label = 'failed' === $job_status ? self::text( 'فشل', 'Failed' ) : ( 'ok' === $job_status ? self::text( 'نجح', 'OK' ) : ( $job_status ?: self::text( 'غير مرصود', 'Not observed' ) ) );
		?>
			<tr><td><strong><?php echo esc_html__( $label, 'auto-dealership-core' ); ?></strong><br><code><?php echo esc_html( $hook ); ?></code></td><td><?php echo esc_html( $next ? self::site_time( $next ) : __( 'غير مجدولة', 'auto-dealership-core' ) ); ?></td><td><?php echo esc_html( $last ?: '—' ); ?></td><td data-job-last-age="<?php echo esc_attr( $hook ); ?>"><?php echo esc_html( $age ? self::text( 'منذ ', 'Since ' ) . $age : '—' ); ?><br><strong><?php echo esc_html( $status_label ); ?></strong></td><td><code><?php echo esc_html( $reason ?: $summary ?: '—' ); ?></code></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	private static function render_events( array $events ): void {
		?>
		<h2><?php esc_html_e( 'الأحداث', 'auto-dealership-core' ); ?></h2>
		<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'ID', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحدث', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحالة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'المحاولات', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الموعد التالي (توقيت الموقع)', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'آخر رمز خطأ', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'التوقيتات', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'إجراء', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
		<?php if ( $events['rows'] ) : foreach ( $events['rows'] as $row ) : ?>
			<tr>
				<?php $held=in_array($row['event_key'],\AutoDealership\Operations\JobRuntime::MAIL_EVENTS,true)&&in_array($row['status'],array('pending','retry','processing','failed'),true)&&$row['created_at']<gmdate('Y-m-d H:i:s',time()-DAY_IN_SECONDS);$created_timestamp=self::timestamp($row['created_at']);$event_age=$created_timestamp?human_time_diff($created_timestamp,time()):''; ?>
				<td><?php echo absint( $row['id'] ); ?></td><td><code><?php echo esc_html( $row['event_key'] ); ?></code></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $row['status'] ) ); ?></td><td><?php echo absint( $row['attempts'] ); ?></td><td><?php echo esc_html( self::site_time( $row['next_attempt_at'] ) ?: '—' ); ?></td><td><code><?php echo esc_html( $row['last_error'] ?: '—' ); ?></code></td>
				<td><small><?php echo esc_html( __( 'Created:', 'auto-dealership-core' ) . ' ' . ( self::site_time( $row['created_at'] ) ?: '—' ) . ( $event_age ? ' / ' . self::text( 'منذ ', 'Age: ' ) . $event_age : '' ) ); ?><br><?php echo esc_html( __( 'Locked:', 'auto-dealership-core' ) . ' ' . ( self::site_time( $row['locked_at'] ) ?: '—' ) ); ?><br><?php echo esc_html( __( 'Completed:', 'auto-dealership-core' ) . ' ' . ( self::site_time( $row['completed_at'] ) ?: '—' ) ); ?><br><?php echo esc_html( __( 'Failed:', 'auto-dealership-core' ) . ' ' . ( self::site_time( $row['failed_at'] ) ?: '—' ) ); ?></small></td>
				<?php if($held){echo '<td><strong>'.esc_html__( 'معلّقة للمراجعة: أقدم من 24 ساعة ولن تُرسل تلقائيًا.', 'auto-dealership-core' ).'</strong></td>';}else{ ?>
				<td><?php if ( 'failed' === $row['status'] && current_user_can( 'adc_manage_outbox' ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_retry_outbox"><input type="hidden" name="event_id" value="<?php echo absint( $row['id'] ); ?>"><input type="hidden" name="return_status" value="<?php echo esc_attr( sanitize_key( $_GET['status'] ?? '' ) ); ?>"><input type="hidden" name="return_paged" value="<?php echo max( 1, absint( $_GET['paged'] ?? 1 ) ); ?>"><?php wp_nonce_field( 'adc_retry_outbox_' . absint( $row['id'] ) ); ?><textarea name="reason" required maxlength="500" rows="2" placeholder="<?php esc_attr_e( 'سبب إعادة المحاولة', 'auto-dealership-core' ); ?>"></textarea><br><button class="button button-secondary"><?php esc_html_e( 'إعادة المحاولة', 'auto-dealership-core' ); ?></button></form><?php else : ?>—<?php endif; ?></td>
				<?php } ?>
			</tr>
		<?php endforeach; else : ?><tr><td colspan="8"><?php esc_html_e( 'لا توجد أحداث مطابقة.', 'auto-dealership-core' ); ?></td></tr><?php endif; ?>
		</tbody></table>
		<?php
		$total_pages = max( 1, (int) ceil( $events['total'] / $events['limit'] ) );
		echo wp_kses_post( paginate_links( array( 'base'=>add_query_arg( 'paged', '%#%' ), 'format'=>'', 'current'=>$events['page'], 'total'=>$total_pages ) ) );
	}

	private static function notice(): void {
		$code = isset( $_GET['adc_notice'] ) ? sanitize_key( wp_unslash( $_GET['adc_notice'] ) ) : '';
		if ( ! $code ) { return; }
		if ( 'retried' === $code ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'أعيدت المهمة إلى الطابور وسُجل الإجراء في سجل التدقيق.', 'auto-dealership-core' ) . '</p></div>';
		} elseif ( 'adc_outbox_review_required' === $code ) {
			echo '<div class="notice notice-warning"><p>'.esc_html__( 'هذه الرسالة قديمة ولا تُعاد تلقائيًا. راجع سببها واستخدم طلبًا جديدًا من المسار المخصص إذا لزم.', 'auto-dealership-core' ).'</p></div>';
		} else {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'تعذر إعادة المهمة إلى الطابور.', 'auto-dealership-core' ) . ' <code>' . esc_html( $code ) . '</code></p></div>';
		}
	}
}
