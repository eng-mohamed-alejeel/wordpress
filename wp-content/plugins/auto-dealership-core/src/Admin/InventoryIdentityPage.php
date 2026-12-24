<?php
namespace AutoDealership\Admin;

use AutoDealership\Inventory\VehicleIntakeService;
use AutoDealership\Inventory\VehicleService;
use AutoDealership\Reference\ReferenceService;

defined( 'ABSPATH' ) || exit;

/** Physical receipt, inspection and location workflow. */
final class InventoryIdentityPage {
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_adc_record_vehicle_receipt', array( self::class, 'receipt' ) );
		add_action( 'admin_post_adc_start_vehicle_inspection', array( self::class, 'start_inspection' ) );
		add_action( 'admin_post_adc_record_vehicle_inspection', array( self::class, 'inspection' ) );
		add_action( 'admin_post_adc_approve_vehicle_availability', array( self::class, 'approve_availability' ) );
	}

	public static function menu(): void {
		if ( current_user_can( 'adc_manage_inventory' ) || current_user_can( 'adc_view_inventory' ) || current_user_can( 'adc_view_intake_history' ) || current_user_can( 'adc_change_vehicle_vin' ) ) {
			$view_capability = current_user_can( 'adc_view_inventory' ) ? 'adc_view_inventory' : ( current_user_can( 'adc_view_intake_history' ) ? 'adc_view_intake_history' : 'adc_change_vehicle_vin' );
			add_submenu_page( 'adc-workspace', __( 'Locations and VIN', 'auto-dealership-core' ), __( 'Locations and VIN', 'auto-dealership-core' ), $view_capability, 'adc-inventory-identity', array( self::class, 'render' ) );
		}
	}

	public static function render(): void {
		$vin_page   = 'adc-vehicle-vin' === ( $_GET['page'] ?? '' ) || ( ! current_user_can( 'adc_manage_inventory' ) && current_user_can( 'adc_change_vehicle_vin' ) );
		$can_view_intake = current_user_can( 'adc_view_inventory' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'adc_view_intake_history' ) || current_user_can( 'adc_receive_vehicles' ) || current_user_can( 'adc_inspect_vehicles' ) || current_user_can( 'adc_approve_vehicle_availability' ) || current_user_can( 'adc_move_vehicle_locations' ) || current_user_can( 'manage_options' );
		$can_receive = current_user_can( 'adc_receive_vehicles' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		$can_inspect = current_user_can( 'adc_inspect_vehicles' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		$can_approve = current_user_can( 'adc_approve_vehicle_availability' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		$can_move = current_user_can( 'adc_move_vehicle_locations' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		if ( ( $vin_page && ( ! current_user_can( 'adc_change_vehicle_vin' ) || ! $can_view_intake ) ) || ( ! $vin_page && ! $can_view_intake ) ) {
			wp_die( esc_html__( 'Inventory access is required.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}

		$tabs    = array( 'receipt' => 'استلام المركبات', 'inspection' => 'فحص المركبات', 'locations' => 'حركة المواقع' );
		$section = sanitize_key( wp_unslash( $_GET['section'] ?? 'receipt' ) );
		if ( ! isset( $tabs[ $section ] ) ) {
			$section = 'receipt';
		}
		if ( $vin_page ) {
			$section = 'vin';
		}

		$page          = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$phase         = 'receipt' === $section ? 'received' : '';
		$vehicle_page  = VehicleService::page_for_current_user( $page, $phase );
		$vehicles      = is_wp_error( $vehicle_page ) ? array() : $vehicle_page['rows'];
		if ( ! empty( $_GET['vehicle_id'] ) ) {
			$selected = VehicleService::get( absint( $_GET['vehicle_id'] ), true );
			$vehicles = is_array( $selected ) ? array( $selected ) : array();
			global $wpdb;
			if ( $wpdb->last_error ) {
				$vehicle_page = new \WP_Error( 'adc_inventory_load', 'Unable to load the selected vehicle' );
			}
		}
		$locations_error = false;
		$locations       = array();
		if ( 'locations' === $section ) {
			$locations = ReferenceService::locations();
			global $wpdb;
			$locations_error = (bool) $wpdb->last_error;
		}
		$pending_inspection = 'inspection' === $section ? VehicleIntakeService::pending_inspection() : array();
		$language           = \AutoDealership\Core\Localization::language();
		?>
		<div class="wrap" dir="<?php echo 'en' === $language ? 'ltr' : 'rtl'; ?>">
			<h1><?php echo esc_html( $vin_page ? 'تصحيح رقم الهيكل VIN' : 'استلام وفحص المركبات وحركة المواقع' ); ?></h1>
			<?php if ( ! $vin_page ) : ?><?php Navigation::tabs( 'adc-inventory-identity', $tabs, $section ); ?><?php endif; ?>
			<?php self::render_notice(); ?>
			<?php if ( $locations_error ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'تعذر تحميل المواقع؛ أُخفي نموذج النقل حتى تتوفر بيانات صحيحة. أعد المحاولة.', 'auto-dealership-core' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $vin_page ) : ?>
				<p><?php esc_html_e( 'تصحيح رقم الهيكل يتطلب سببًا موثقًا ولا يسمح به بعد بدء البيع أو التسليم.', 'auto-dealership-core' ); ?></p>
			<?php elseif ( 'receipt' === $section ) : ?>
				<p><?php esc_html_e( 'سجّل الاستلام مرة واحدة، ثم ابدأ الفحص من بطاقة المركبة. لن يتكرر نموذج الاستلام بعد حفظه.', 'auto-dealership-core' ); ?></p>
			<?php elseif ( 'inspection' === $section ) : ?>
				<p><?php esc_html_e( 'لا تصبح المركبة متاحة للبيع إلا بعد اجتياز الفحص واعتماد الإتاحة التجارية.', 'auto-dealership-core' ); ?></p>
			<?php endif; ?>

			<?php if ( is_wp_error( $pending_inspection ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'تعذر تحميل قائمة المركبات الجاهزة للفحص. أعد المحاولة.', 'auto-dealership-core' ); ?></p></div>
			<?php elseif ( $pending_inspection ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'مركبات جاهزة لبدء الفحص', 'auto-dealership-core' ); ?></strong></p>
					<p><?php esc_html_e( 'تم توثيق استلام هذه المركبات، ويمكن الآن نقلها إلى مرحلة الفحص.', 'auto-dealership-core' ); ?></p>
					<?php foreach ( $pending_inspection as $pending ) : ?>
						<?php if ( ! $can_inspect ) : ?><?php continue; ?><?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:center;margin:8px 0;">
							<strong><?php echo esc_html( self::vehicle_title( $pending ) ); ?></strong>
							<input type="hidden" name="action" value="adc_start_vehicle_inspection"><input type="hidden" name="id" value="<?php echo absint( $pending['id'] ); ?>">
							<?php wp_nonce_field( 'adc_start_vehicle_inspection_' . (int) $pending['id'] ); ?><button class="button button-primary"><?php esc_html_e( 'بدء الفحص', 'auto-dealership-core' ); ?></button>
						</form>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'المركبة', 'auto-dealership-core' ); ?></th><th><?php echo esc_html( $tabs[ $section ] ?? 'VIN' ); ?></th></tr></thead>
				<tbody>
				<?php $shown = 0; foreach ( $vehicles as $vehicle ) : ?>
					<?php
					$latest_inspection = 'inspection' === $section ? VehicleIntakeService::latest_inspection( (int) $vehicle['id'] ) : null;
					if ( is_wp_error( $latest_inspection ) ) :
						++$shown;
						?>
						<tr><td><strong><?php echo esc_html( self::vehicle_title( $vehicle ) ); ?></strong></td><td><div class="notice notice-error inline"><p><?php esc_html_e( 'تعذر تحميل نتيجة الفحص. أعد المحاولة.', 'auto-dealership-core' ); ?></p></div></td></tr>
						<?php
						continue;
					endif;
					if ( ( 'receipt' === $section && 'received' !== $vehicle['status'] ) || ( 'inspection' === $section && ! $latest_inspection ) ) { continue; }
					$receipt           = in_array( $section, array( 'receipt', 'inspection' ), true ) ? VehicleIntakeService::receipt( (int) $vehicle['id'] ) : null;
					if ( is_wp_error( $receipt ) ) :
						++$shown;
						?>
						<tr><td><strong><?php echo esc_html( self::vehicle_title( $vehicle ) ); ?></strong></td><td><div class="notice notice-error inline"><p><?php esc_html_e( 'تعذر تحميل مستند الاستلام. أعد المحاولة.', 'auto-dealership-core' ); ?></p></div></td></tr>
						<?php
						continue;
					endif;
					++$shown;
					?>
					<tr>
						<td><strong><?php echo esc_html( self::vehicle_title( $vehicle ) ); ?></strong><br><span class="description"><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $vehicle['status'] ) ); ?></span></td>
						<td>
							<?php if ( 'receipt' === $section ) : ?>
								<?php if ( $receipt ) : ?>
									<div class="notice notice-success inline"><p><strong><?php esc_html_e( 'تم توثيق الاستلام', 'auto-dealership-core' ); ?></strong></p><p><?php echo esc_html( sprintf( __( 'مرجع المستند: %s', 'auto-dealership-core' ), $receipt['document_reference'] ) ); ?></p></div>
									<?php if ( $can_inspect ) : ?><?php self::start_inspection_form( (int) $vehicle['id'] ); ?><?php else : ?><p class="description"><?php esc_html_e( 'تم الاستلام. بانتظار مستخدم مخول ببدء الفحص.', 'auto-dealership-core' ); ?></p><?php endif; ?>
								<?php else : ?>
									<?php if ( $can_receive ) : ?><?php self::receipt_form( (int) $vehicle['id'] ); ?><?php else : ?><p class="description"><?php esc_html_e( 'بانتظار تسجيل الاستلام من مستخدم مخول.', 'auto-dealership-core' ); ?></p><?php endif; ?>
								<?php endif; ?>
							<?php elseif ( 'inspection' === $section ) : ?>
								<?php self::inspection_content( (int) $vehicle['id'], $latest_inspection, (string) $vehicle['status'] ); ?>
							<?php elseif ( 'locations' === $section ) : ?>
								<?php if ( $locations_error ) : ?><p class="description"><?php esc_html_e( 'بيانات الموقع غير متاحة مؤقتًا.', 'auto-dealership-core' ); ?></p><?php elseif ( $can_move ) : ?><?php self::location_form( $vehicle, $locations ); ?><?php else : ?><p><?php echo esc_html( sprintf( __( 'الموقع الحالي: %s', 'auto-dealership-core' ), self::location_name( (int) $vehicle['location_id'], $locations ) ) ); ?></p><?php endif; ?>
							<?php elseif ( $vin_page && current_user_can( 'adc_change_vehicle_vin' ) ) : ?>
								<?php self::vin_form( $vehicle ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $shown ) : ?>
					<tr><td colspan="2">
						<?php if ( is_wp_error( $vehicle_page ) ) : InventoryListState::render( $vehicle_page, $phase ); elseif ( ! empty( $_GET['vehicle_id'] ) ) : echo esc_html( 'en' === $language ? 'The selected vehicle is unavailable for this stage or outside your access.' : 'المركبة المحددة غير متاحة لهذه المرحلة أو خارج نطاق وصولك.' ); else : InventoryListState::render( $vehicle_page, $phase ); endif; ?>
					</td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( empty( $_GET['vehicle_id'] ) ) : InventoryListState::pagination( $vehicle_page, $vin_page ? 'adc-vehicle-vin' : 'adc-inventory-identity', $section ); endif; ?>
		</div>
		<?php
	}

	private static function vehicle_title( array $vehicle ): string {
		$brand = \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'brand', (string) $vehicle['brand'] );
		$model = \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'model', (string) $vehicle['model'] );
		return trim( (string) $vehicle['stock_number'] . ' — ' . $brand . ' ' . $model . ' (' . \AutoDealership\Core\Localization::label( (string) $vehicle['status'] ) . ')' );
	}

	private static function location_name( int $location_id, array $locations ): string {
		foreach ( $locations as $location ) { if ( (int) $location['id'] === $location_id ) { return (string) $location['name']; } }
		return $location_id > 0 ? (string) $location_id : __( 'غير محدد', 'auto-dealership-core' );
	}

	private static function receipt_form( int $id ): void {
		?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_record_vehicle_receipt"><input type="hidden" name="id" value="<?php echo absint( $id ); ?>"><?php wp_nonce_field( 'adc_record_vehicle_receipt_' . $id ); ?><label class="adc-field"><?php esc_html_e( 'مرجع مستند الاستلام', 'auto-dealership-core' ); ?><input name="document_reference" required maxlength="100"></label><label class="adc-field"><?php esc_html_e( 'قراءة العداد', 'auto-dealership-core' ); ?><input name="odometer" type="number" min="0" value="0"></label><label class="adc-field"><?php esc_html_e( 'حالة المركبة عند الاستلام', 'auto-dealership-core' ); ?><select name="condition"><option value="good"><?php echo esc_html( \AutoDealership\Core\Localization::label( 'good' ) ); ?></option><option value="damaged"><?php echo esc_html( \AutoDealership\Core\Localization::label( 'damaged' ) ); ?></option><option value="incomplete"><?php echo esc_html( \AutoDealership\Core\Localization::label( 'incomplete' ) ); ?></option></select></label><label class="adc-field"><?php esc_html_e( 'ملاحظات الاستلام', 'auto-dealership-core' ); ?><input name="notes" maxlength="2000"></label><button class="button button-primary"><?php esc_html_e( 'توثيق الاستلام', 'auto-dealership-core' ); ?></button></form><?php
	}

	private static function start_inspection_form( int $id ): void {
		?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;"><input type="hidden" name="action" value="adc_start_vehicle_inspection"><input type="hidden" name="id" value="<?php echo absint( $id ); ?>"><?php wp_nonce_field( 'adc_start_vehicle_inspection_' . $id ); ?><button class="button button-primary"><?php esc_html_e( 'بدء الفحص', 'auto-dealership-core' ); ?></button></form><?php
	}

	private static function inspection_content( int $id, ?array $latest, string $vehicle_status = '' ): void {
		$history = VehicleIntakeService::inspection_history( $id );
		if ( is_wp_error( $history ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'تعذر تحميل سجل الفحوصات. أعد المحاولة قبل المتابعة.', 'auto-dealership-core' ) . '</p></div>';
			return;
		}
		self::render_inspection_history( $history );
		if ( 'available' === $vehicle_status ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'تم اعتماد المركبة وإتاحتها للبيع.', 'auto-dealership-core' ) . '</p></div>'; return; }
		$can_inspect = current_user_can( 'adc_inspect_vehicles' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		$can_approve = current_user_can( 'adc_approve_vehicle_availability' ) || current_user_can( 'adc_manage_inventory' ) || current_user_can( 'manage_options' );
		if ( ! $can_inspect && ! $can_approve ) { echo '<p class="description">' . esc_html__( 'للاطلاع فقط: لا تملك صلاحية تنفيذ دورة الفحص.', 'auto-dealership-core' ) . '</p>'; return; }
		if ( $latest && 'passed' === $latest['status'] && ! $can_approve ) { echo '<div class="notice notice-info inline"><p>' . esc_html__( 'اجتاز الفحص وبانتظار اعتماد مستخدم مخول لإتاحته للبيع.', 'auto-dealership-core' ) . '</p></div>'; return; }
		if ( ! $latest && ! $can_inspect ) { echo '<p class="description">' . esc_html__( 'بانتظار مستخدم مخول لتسجيل نتيجة الفحص.', 'auto-dealership-core' ) . '</p>'; return; }
		if ( $latest && 'passed' === $latest['status'] ) {
			$passed = VehicleIntakeService::passed( $id );
			if ( is_wp_error( $passed ) ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'تعذر التحقق من صلاحية نتيجة الفحص. أعد المحاولة.', 'auto-dealership-core' ) . '</p></div>';
				return;
			}
			if ( $passed ) {
				?><div class="notice notice-success inline"><p><strong><?php esc_html_e( 'اجتازت المركبة الفحص الفني.', 'auto-dealership-core' ); ?></strong></p><p><?php esc_html_e( 'يلزم اعتماد الإتاحة التجارية قبل ظهورها في الفرص أو عرضها للبيع.', 'auto-dealership-core' ); ?></p></div><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_approve_vehicle_availability"><input type="hidden" name="id" value="<?php echo absint( $id ); ?>"><?php wp_nonce_field( 'adc_approve_vehicle_availability_' . $id ); ?><label class="adc-field"><?php esc_html_e( 'سبب اعتماد الإتاحة', 'auto-dealership-core' ); ?><input name="reason" required maxlength="500" value="اجتياز الفحص واعتماد الإتاحة التجارية"></label><button class="button button-primary"><?php esc_html_e( 'اعتماد وإتاحة للبيع', 'auto-dealership-core' ); ?></button></form><?php
			} else {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'نتيجة الفحص ناجحة، لكن اعتمادها غير متاح بعد بسبب حالة تشغيلية سابقة أو سجل مفتوح. راجع حالة المركبة قبل إعادة الفحص.', 'auto-dealership-core' ) . '</p></div>';
			}
			return;
		}
		if ( $latest && 'failed' === $latest['status'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'آخر فحص لم يجتز المتطلبات. انتقلت المركبة إلى الصيانة وتحتاج إلى معالجة ثم إعادة فحص.', 'auto-dealership-core' ) . '</p></div>';
			return;
		}
		self::inspection_form( $id );
	}

	private static function render_inspection_history( array $history ): void {
		if ( ! $history ) { return; }
		?><details class="adc-intake-history" style="margin:8px 0 14px;"><summary><?php esc_html_e( 'سجل الفحوصات السابقة', 'auto-dealership-core' ); ?> (<?php echo count( $history ); ?>)</summary><table class="widefat striped" style="margin-top:8px;"><thead><tr><th><?php esc_html_e( 'النتيجة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الملاحظات', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'التاريخ', 'auto-dealership-core' ); ?></th></tr></thead><tbody><?php foreach ( $history as $item ) : ?><tr><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $item['status'] ) ); ?></td><td><?php echo esc_html( (string) $item['notes'] ); ?></td><td><?php echo esc_html( (string) $item['created_at'] ); ?></td></tr><?php endforeach; ?></tbody></table></details><?php
	}

	private static function inspection_form( int $id ): void {
		?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_record_vehicle_inspection"><input type="hidden" name="id" value="<?php echo absint( $id ); ?>"><?php wp_nonce_field( 'adc_record_vehicle_inspection_' . $id ); ?><?php foreach ( array( 'exterior', 'interior', 'engine', 'tires', 'vin' ) as $check ) : ?><label><?php echo esc_html( \AutoDealership\Core\Localization::label( $check ) ); ?> <select name="checklist[<?php echo esc_attr( $check ); ?>]"><option value="pass"><?php echo esc_html( \AutoDealership\Core\Localization::label( 'pass' ) ); ?></option><option value="fail"><?php echo esc_html( \AutoDealership\Core\Localization::label( 'fail' ) ); ?></option></select></label> <?php endforeach; ?><label class="adc-field"><?php esc_html_e( 'ملاحظات الفحص أو الإخفاق', 'auto-dealership-core' ); ?><input name="notes" maxlength="2000"></label><button class="button button-primary"><?php esc_html_e( 'حفظ نتيجة الفحص', 'auto-dealership-core' ); ?></button></form><?php
	}

	private static function location_form( array $vehicle, array $locations ): void {
		?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_move_vehicle_location"><input type="hidden" name="id" value="<?php echo absint( $vehicle['id'] ); ?>"><?php wp_nonce_field( 'adc_move_vehicle_location_' . (int) $vehicle['id'] ); ?><label class="adc-field"><?php esc_html_e( 'الموقع', 'auto-dealership-core' ); ?><select name="location_id" required><option value=""><?php esc_html_e( 'اختر الموقع', 'auto-dealership-core' ); ?></option><?php foreach ( $locations as $location ) : if ( empty( $location['active'] ) || (int) $location['branch_id'] !== (int) $vehicle['branch_id'] ) { continue; } ?><option value="<?php echo absint( $location['id'] ); ?>" <?php selected( (int) $vehicle['location_id'], (int) $location['id'] ); ?>><?php echo esc_html( \AutoDealership\Content\StoredTranslations::text( 'locations', (int) $location['id'], 'name', (string) $location['name'] ) . ' (' . \AutoDealership\Core\Localization::label( (string) $location['location_type'] ) . ')' ); ?></option><?php endforeach; ?></select></label><label class="adc-field"><?php esc_html_e( 'سبب النقل', 'auto-dealership-core' ); ?><input name="reason" required maxlength="500"></label><button class="button"><?php esc_html_e( 'نقل', 'auto-dealership-core' ); ?></button></form><?php
	}

	private static function vin_form( array $vehicle ): void {
		?><code><?php echo esc_html( $vehicle['vin'] ); ?></code><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_change_vehicle_vin"><input type="hidden" name="id" value="<?php echo absint( $vehicle['id'] ); ?>"><?php wp_nonce_field( 'adc_change_vehicle_vin_' . (int) $vehicle['id'] ); ?><label class="adc-field"><?php esc_html_e( 'VIN الجديد', 'auto-dealership-core' ); ?><input name="vin" minlength="17" maxlength="17" required></label><label class="adc-field"><?php esc_html_e( 'سبب التصحيح', 'auto-dealership-core' ); ?><input name="reason" required maxlength="500"></label><button class="button"><?php esc_html_e( 'تصحيح', 'auto-dealership-core' ); ?></button></form><?php
	}

	private static function render_notice(): void {
		if ( isset( $_GET['saved'] ) ) {
			$message = 'already_recorded' === (string) ( $_GET['notice'] ?? '' ) ? 'تم تسجيل الاستلام مسبقًا. لم تتم إضافة سجل مكرر.' : 'تم حفظ التغيير بنجاح.';
			echo '<div class="notice notice-success"><p>' . esc_html( $message ) . '</p></div>';
		}
		if ( isset( $_GET['error'] ) ) {
			$code     = sanitize_key( wp_unslash( $_GET['error_code'] ?? '' ) );
			$messages = array( 'adc_receipt_state' => 'لا يمكن تسجيل الاستلام بهذه الحالة. قد يكون الاستلام مسجلًا مسبقًا أو أن المركبة خارج نطاق فرعك.', 'adc_invalid_receipt' => 'أدخل مرجع مستند الاستلام وحالة المركبة بصورة صحيحة.', 'adc_inspection_state' => 'لا يمكن فحص المركبة قبل توثيق الاستلام وبدء مرحلة الفحص.', 'adc_inspection_notes_required' => 'أضف ملاحظات إلزامية عند إخفاق أي عنصر في الفحص.', 'adc_intake_incomplete' => 'لا يمكن اعتماد الإتاحة قبل وجود إيصال استلام وفحص ناجح وحديث.', 'adc_onyx_absent' => 'لا يمكن إتاحة المركبة لأنها غير موجودة في آخر مخزون Onyx.', 'adc_onyx_conflict' => 'لا يمكن إتاحة المركبة بسبب تعارض في هوية مخزون Onyx.', 'adc_onyx_read' => 'تعذر التحقق من مخزون Onyx. أعد المحاولة بعد التأكد من الاتصال بقاعدة البيانات.', 'adc_forbidden' => 'لا تملك صلاحية تنفيذ هذه العملية.' );
			$message  = $messages[ $code ] ?? 'تعذر تنفيذ العملية. راجع حالة المركبة والصلاحيات ثم أعد المحاولة.';
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/** @param mixed $result */
	private static function redirect( $result ): void {
		$action  = sanitize_key( $_POST['action'] ?? '' );
		$section = in_array( $action, array( 'adc_record_vehicle_inspection', 'adc_start_vehicle_inspection', 'adc_approve_vehicle_availability' ), true ) ? 'inspection' : 'receipt';
		$args    = array( is_wp_error( $result ) ? 'error' : 'saved' => '1', 'section' => $section );
		if ( is_wp_error( $result ) ) { $args['error_code'] = $result->get_error_code(); } elseif ( is_array( $result ) && ! empty( $result['already_recorded'] ) ) { $args['notice'] = 'already_recorded'; }
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=adc-inventory-identity' ) ) );
		exit;
	}

	public static function receipt(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_record_vehicle_receipt_' . $id ); self::redirect( VehicleIntakeService::receive( $id, array( 'document_reference' => wp_unslash( $_POST['document_reference'] ?? '' ), 'odometer' => absint( $_POST['odometer'] ?? 0 ), 'condition' => wp_unslash( $_POST['condition'] ?? '' ), 'notes' => wp_unslash( $_POST['notes'] ?? '' ) ) ) ); }
	public static function start_inspection(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_start_vehicle_inspection_' . $id ); self::redirect( VehicleService::transition( $id, 'inspection', 'Documented receipt; inspection started from the intake queue.' ) ); }
	public static function inspection(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_record_vehicle_inspection_' . $id ); self::redirect( VehicleIntakeService::inspect( $id, array( 'checklist' => is_array( $_POST['checklist'] ?? null ) ? wp_unslash( $_POST['checklist'] ) : array(), 'notes' => wp_unslash( $_POST['notes'] ?? '' ) ) ) ); }
	public static function approve_availability(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_approve_vehicle_availability_' . $id ); self::redirect( VehicleService::transition( $id, 'available', wp_unslash( $_POST['reason'] ?? '' ) ) ); }
}
