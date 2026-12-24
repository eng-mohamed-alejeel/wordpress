<?php
namespace AutoDealership\Admin;

use AutoDealership\Reports\OperationalReport;
use AutoDealership\Admin\ReportView;

defined( 'ABSPATH' ) || exit;

/** Aggregate operational report and audited CSV download. */
final class OperationalReportPage {
	private const LABELS = array(
		'inventory'=>'المخزون الحالي',
		'leads'=>'العملاء المحتملون الجدد',
		'reservations'=>'الحجوزات',
		'quotations'=>'عروض الأسعار',
		'sales'=>'المبيعات',
		'deliveries'=>'التسليم',
		'exceptions'=>'الاستثناءات التي تحتاج متابعة',
	);
	private const SECTION_META = array(
		'inventory'    => array( 'page'=>'adc-inventory', 'capabilities'=>array( 'adc_view_inventory' ), 'period'=>false, 'note'=>'لقطة حالية لحالات المركبات؛ لا تعتمد على فترة التاريخ.' ),
		'leads'        => array( 'page'=>'adc-crm', 'capabilities'=>array( 'adc_view_sales_opportunities' ), 'period'=>true, 'note'=>'حسب created_at لفرص المبيعات ضمن الفترة المحلية المختارة.' ),
		'reservations' => array( 'page'=>'adc-sales-journey', 'section'=>'reservations', 'capabilities'=>array( 'adc_view_own_leads', 'adc_view_branch_leads' ), 'period'=>false, 'note'=>'حسب created_at للحجوزات؛ القائمة المصدر تعرض حالات الحجز ضمن نطاق الحساب.' ),
		'quotations'  => array( 'page'=>'adc-quotes', 'capabilities'=>array( 'adc_view_own_leads', 'adc_view_branch_leads', 'adc_view_finance' ), 'period'=>false, 'note'=>'حسب created_at للعروض؛ المبلغ هو final_amount بالعملة التشغيلية.' ),
		'sales'       => array( 'page'=>'adc-approvals', 'section'=>'sales', 'capabilities'=>array( 'adc_approve_sales' ), 'period'=>false, 'note'=>'حسب created_at للمبيعات؛ رابط المصدر يفتح قائمة اعتماد المبيعات المعلقة فقط.' ),
		'deliveries'  => array( 'page'=>'adc-delivery', 'capabilities'=>array( 'adc_approve_delivery', 'adc_confirm_vehicle_vin' ), 'period'=>false, 'note'=>'حسب created_at للتسليم؛ القائمة المصدر تعرض مراحل التجهيز والتسليم المتاحة للحساب.' ),
		'exceptions'  => array( 'page'=>'adc-follow-ups', 'capabilities'=>array( 'adc_view_workspace' ), 'period'=>false, 'note'=>'لقطة حالية للاستثناءات المفتوحة؛ تُراجع الحالات في قوائم المتابعة المتخصصة.' ),
	);

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_adc_operational_report_export', array( self::class, 'download' ) );
	}

	public static function menu(): void {
		add_menu_page( __( 'التقارير التشغيلية', 'auto-dealership-core' ), __( 'التقارير التشغيلية', 'auto-dealership-core' ), 'adc_view_reports', 'adc-operational-reports', array( self::class, 'render' ), 'dashicons-chart-bar', 63 );
	}

	public static function render(): void {
		if ( ! current_user_can( 'adc_view_reports' ) ) { wp_die( esc_html__( 'لا تملك صلاحية عرض التقارير التشغيلية.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		$today = new \DateTimeImmutable( 'today', wp_timezone() );
		$from = isset( $_GET['from'] ) ? ( is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '' ) : $today->modify( '-30 days' )->format( 'Y-m-d' );
		$to = isset( $_GET['to'] ) ? ( is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '' ) : $today->format( 'Y-m-d' );
		$compare_from = isset( $_GET['compare_from'] ) ? ( is_string( $_GET['compare_from'] ) ? sanitize_text_field( wp_unslash( $_GET['compare_from'] ) ) : '' ) : '';
		$compare_to = isset( $_GET['compare_to'] ) ? ( is_string( $_GET['compare_to'] ) ? sanitize_text_field( wp_unslash( $_GET['compare_to'] ) ) : '' ) : '';
		$report = OperationalReport::summary( $from, $to );
		$comparison = null;
		if ( '' !== $compare_from || '' !== $compare_to ) {
			$comparison = '' !== $compare_from && '' !== $compare_to ? OperationalReport::summary( $compare_from, $compare_to ) : new \WP_Error( 'adc_report_compare_dates', __( 'Both comparison dates are required.', 'auto-dealership-core' ) );
		}
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>"><h1><?php esc_html_e( 'التقارير التشغيلية', 'auto-dealership-core' ); ?></h1>
			<p><?php esc_html_e( 'مؤشرات مجمعة ضمن فروعك النشطة. لا يتضمن التقرير أسماء العملاء أو وسائل الاتصال أو VIN أو أرقام المخزون.', 'auto-dealership-core' ); ?></p>
			<p class="description"><?php printf( esc_html__( 'تُفسر التواريخ حسب المنطقة الزمنية للموقع (%s).', 'auto-dealership-core' ), esc_html( wp_timezone_string() ) ); ?></p>
			<form method="get"><input type="hidden" name="page" value="adc-operational-reports"><label><?php esc_html_e( 'من', 'auto-dealership-core' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $from ); ?>" required></label> <label><?php esc_html_e( 'إلى', 'auto-dealership-core' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $to ); ?>" required></label> <label><?php esc_html_e( 'مقارنة من (اختياري)', 'auto-dealership-core' ); ?> <input type="date" name="compare_from" value="<?php echo esc_attr( $compare_from ); ?>"></label> <label><?php esc_html_e( 'مقارنة إلى (اختياري)', 'auto-dealership-core' ); ?> <input type="date" name="compare_to" value="<?php echo esc_attr( $compare_to ); ?>"></label> <?php submit_button( __( 'عرض', 'auto-dealership-core' ), 'secondary', 'submit', false ); ?></form>
			<?php if ( is_wp_error( $report ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $report->get_error_message() ); ?> <code><?php echo esc_html( $report->get_error_code() ); ?></code></p></div>
			<?php else : ?>
				<?php ReportView::print_button(); $totals = self::totals( $report['sections'] ); ?>
				<?php if ( is_wp_error( $comparison ) ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( $comparison->get_error_message() ); ?></p></div><?php elseif ( is_array( $comparison ) ) : self::comparison_table( $totals, self::totals( $comparison['sections'] ), $compare_from, $compare_to ); endif; ?>
				<?php ReportView::summary_cards( array( array( 'label'=>__( 'إجمالي المؤشرات', 'auto-dealership-core' ), 'value'=>number_format_i18n( array_sum( array_column( $totals, 'total' ) ) ) ), array( 'label'=>__( 'عروض الأسعار', 'auto-dealership-core' ), 'value'=>number_format_i18n( $totals['quotations']['total'] ?? 0 ), 'note'=>\AutoDealership\Core\CurrencySettings::ui_unit() ), array( 'label'=>__( 'المبيعات', 'auto-dealership-core' ), 'value'=>number_format_i18n( $totals['sales']['total'] ?? 0 ), 'note'=>\AutoDealership\Core\CurrencySettings::ui_unit() ), array( 'label'=>__( 'استثناءات تحتاج متابعة', 'auto-dealership-core' ), 'value'=>number_format_i18n( $totals['exceptions']['total'] ?? 0 ) ) ) ); ?>
				<?php ReportView::bar_chart( __( 'حجم المؤشرات حسب القسم', 'auto-dealership-core' ), array_map( static function ( string $section, array $value ): array { return array( 'label' => $section, 'value' => $value['total'] ); }, array_keys( $totals ), $totals ) ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adc-export-actions"><input type="hidden" name="action" value="adc_operational_report_export"><input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>"><input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>"><?php wp_nonce_field( 'adc_operational_report_export' ); ?><?php submit_button( __( 'تنزيل CSV مدقق', 'auto-dealership-core' ), 'primary', 'submit', false ); ?></form>
				<p><small><?php echo esc_html( sprintf( __( 'أُنشئ في %s UTC. المخزون والاستثناءات لقطة حالية، وبقية الأقسام ضمن الفترة المختارة.', 'auto-dealership-core' ), $report['generated_at'] ) ); ?></small></p>
				<?php foreach ( OperationalReport::SECTIONS as $section ) { self::table( $section, $report['sections'][ $section ], $from, $to ); } ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function download(): void {
		if ( ! current_user_can( 'adc_view_reports' ) ) { wp_die( esc_html__( 'لا تملك صلاحية تصدير التقارير التشغيلية.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		check_admin_referer( 'adc_operational_report_export' );
		$from = sanitize_text_field( wp_unslash( $_POST['from'] ?? '' ) );
		$to = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );
		$result = OperationalReport::export( $from, $to );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response'=>(int) ( $data['status'] ?? 500 ) ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="dealership-operational-' . $from . '-' . $to . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $result['csv']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private static function table( string $section, array $rows, string $from, string $to ): void {
		$meta = self::SECTION_META[ $section ] ?? array();
		$source = self::source_url( $section, $from, $to );
		?>
		<section id="adc-report-section-<?php echo esc_attr( $section ); ?>" data-report-section="<?php echo esc_attr( $section ); ?>">
		<h2><?php echo esc_html__( self::LABELS[ $section ] ?? $section, 'auto-dealership-core' ); ?> <?php if ( $source ) : ?><a class="button button-small no-print" href="<?php echo esc_url( $source ); ?>"><?php esc_html_e( 'فتح القائمة المصدر', 'auto-dealership-core' ); ?></a><?php endif; ?></h2>
		<?php if ( ! empty( $meta['note'] ) ) : ?><p class="description"><?php echo esc_html( $meta['note'] ); ?></p><?php endif; ?>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'الفرع', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحالة/المؤشر', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'العدد', 'auto-dealership-core' ); ?></th><th><?php printf( esc_html__( 'المبلغ المجمع (%s)', 'auto-dealership-core' ), esc_html( \AutoDealership\Core\CurrencySettings::ui_unit() ) ); ?></th></tr></thead><tbody>
		<?php if ( $rows ) : foreach ( $rows as $row ) : $row_source = self::row_source_url( $section, $row, $from, $to ); ?><tr><td><?php echo esc_html( \AutoDealership\Content\StoredTranslations::text( 'branches', (int) $row['branch_id'], 'name', (string) $row['branch_name'] ) ); ?> <small>#<?php echo absint( $row['branch_id'] ); ?></small></td><td><?php if ( $row_source ) : ?><a data-report-drilldown="<?php echo esc_attr( $section ); ?>" href="<?php echo esc_url( $row_source ); ?>"><?php echo esc_html( \AutoDealership\Core\Localization::label( (string ) $row['status'] ) ); ?></a><?php else : ?><code><?php echo esc_html( \AutoDealership\Core\Localization::label( (string ) $row['status'] ) ); ?></code><?php endif; ?></td><td><?php echo absint( $row['total'] ); ?></td><td><?php echo in_array( $section, array( 'quotations','sales' ), true ) ? esc_html( \AutoDealership\Pricing\Money::display( $row['amount'] ) ) : '—'; ?></td></tr><?php endforeach; else : ?><tr><td colspan="4"><?php esc_html_e( 'لا توجد نتائج ضمن النطاق المسموح.', 'auto-dealership-core' ); ?></td></tr><?php endif; ?>
		</tbody></table></section>
		<?php
	}

	private static function totals( array $sections ): array {
		$totals = array();
		foreach ( $sections as $section => $rows ) {
			$totals[ $section ] = array( 'total'=>0, 'amount'=>0 );
			foreach ( $rows as $row ) { $totals[ $section ]['total'] += (int) $row['total']; $totals[ $section ]['amount'] += (int) $row['amount']; }
		}
		return $totals;
	}

	private static function comparison_table( array $current, array $previous, string $from, string $to ): void {
		?><section class="card adc-report-comparison" data-report-comparison><h2><?php esc_html_e( 'مقارنة الفترات', 'auto-dealership-core' ); ?></h2><p class="description"><?php echo esc_html( sprintf( __( 'الفترة الحالية مقابل %1$s إلى %2$s. المقارنة تعرض فرق العدد فقط ولا تستنتج معدل تحويل أو ربحًا.', 'auto-dealership-core' ), $from, $to ) ); ?></p><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'القسم', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحالي', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'المقارنة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الفرق', 'auto-dealership-core' ); ?></th></tr></thead><tbody><?php foreach ( OperationalReport::SECTIONS as $section ) : $now = (int) ( $current[ $section ]['total'] ?? 0 ); $before = (int) ( $previous[ $section ]['total'] ?? 0 ); ?><tr><td><?php echo esc_html( self::LABELS[ $section ] ?? $section ); ?></td><td><?php echo esc_html( number_format_i18n( $now ) ); ?></td><td><?php echo esc_html( number_format_i18n( $before ) ); ?></td><td><?php echo esc_html( number_format_i18n( $now - $before ) ); ?></td></tr><?php endforeach; ?></tbody></table></section><?php
	}

	private static function source_url( string $section, string $from, string $to ): string {
		$meta = self::SECTION_META[ $section ] ?? array();
		if ( empty( $meta['page'] ) || ! self::can_open_source( $meta['capabilities'] ?? array() ) ) { return ''; }
		$args = array( 'page'=>$meta['page'] );
		if ( ! empty( $meta['section'] ) ) { $args['section'] = $meta['section']; }
		if ( ! empty( $meta['period'] ) ) { $args['from'] = $from; $args['to'] = $to; }
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	private static function row_source_url( string $section, array $row, string $from, string $to ): string {
		if ( 'leads' !== $section || ! self::can_open_source( array( 'adc_view_sales_opportunities' ) ) ) { return ''; }
		return add_query_arg( array( 'page'=>'adc-crm', 'branch_id'=>absint( $row['branch_id'] ?? 0 ), 'stage'=>sanitize_key( (string) ( $row['status'] ?? '' ) ), 'from'=>$from, 'to'=>$to ), admin_url( 'admin.php' ) );
	}

	private static function can_open_source( array $capabilities ): bool {
		if ( current_user_can( 'manage_options' ) ) { return true; }
		foreach ( $capabilities as $capability ) { if ( current_user_can( $capability ) ) { return true; } }
		return false;
	}
}
