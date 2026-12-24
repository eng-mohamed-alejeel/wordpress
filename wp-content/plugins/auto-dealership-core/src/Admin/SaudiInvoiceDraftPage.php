<?php
namespace AutoDealership\Admin;

use AutoDealership\Database\Schema;
use AutoDealership\Pricing\Money;
use AutoDealership\Sales\SaudiInvoiceDraftService;
use AutoDealership\Sales\SaudiInvoiceProfile;
use AutoDealership\Security\BranchScope;

defined( 'ABSPATH' ) || exit;

/** Local-only invoice preparation queue; no issue, export or provider action exists. */
final class SaudiInvoiceDraftPage {
	public static function boot(): void {
		add_action( 'admin_post_adc_create_saudi_invoice_draft', array( self::class, 'create' ) );
		add_action( 'admin_post_adc_update_saudi_invoice_draft', array( self::class, 'update' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_approve_sales' ) ) { wp_die( esc_html__( 'لا تملك صلاحية مراجعة مسودات الفواتير.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		global $wpdb;
		list( $scope, $args ) = BranchScope::predicate( 'v.branch_id' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id sale_id,s.created_at,q.final_amount,q.currency_code,v.branch_id,d.id draft_id,d.data_status FROM " . Schema::table( 'sales' ) . ' s INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id INNER JOIN ' . Schema::table( 'quotations' ) . ' q ON q.id=s.quotation_id LEFT JOIN ' . Schema::table( 'saudi_invoice_drafts' ) . " d ON d.sale_id=s.id WHERE s.status='approved' AND $scope ORDER BY s.id DESC LIMIT 100",
			$args
		), ARRAY_A ) ?: array();
		$profile = SaudiInvoiceProfile::current();
		$draft = isset( $_GET['draft_id'] ) ? SaudiInvoiceDraftService::get( absint( $_GET['draft_id'] ) ) : null;
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>">
			<h1><?php esc_html_e( 'مسودات الفواتير المحلية', 'auto-dealership-core' ); ?></h1>
			<p><?php esc_html_e( 'هذه مساحة إعداد داخلية فقط. المسودة ليست فاتورة صادرة ولا تُصدّر أو تُرسل إلى أي جهة.', 'auto-dealership-core' ); ?></p>
			<?php if ( isset( $_GET['draft_error'] ) ) : ?><div class="notice notice-error"><p><?php echo esc_html( sanitize_key( wp_unslash( $_GET['draft_error'] ) ) ); ?></p></div><?php endif; ?>
			<?php if ( isset( $_GET['draft_saved'] ) ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'حُفظت المسودة المحلية بحالة غير مكتملة.', 'auto-dealership-core' ); ?></p></div><?php endif; ?>
			<?php if ( isset( $_GET['details_saved'] ) ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'حُفظت التفاصيل المحلية وبقيت المسودة غير صادرة.', 'auto-dealership-core' ); ?></p></div><?php endif; ?>
			<?php if ( ! $profile['ready'] ) : ?><div class="notice notice-warning"><p><?php esc_html_e( 'أكمل بيانات البائع الأساسية في إعدادات التسعير قبل إنشاء مسودة.', 'auto-dealership-core' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=adc-settings&section=pricing' ) ); ?>"><?php esc_html_e( 'إعدادات التسعير', 'auto-dealership-core' ); ?></a></p></div><?php endif; ?>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'رقم البيع', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'تاريخ البيع', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الإجمالي', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'حالة المسودة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الإجراء', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="5"><?php esc_html_e( 'لا توجد مبيعات معتمدة ضمن نطاقك في آخر 100 سجل.', 'auto-dealership-core' ); ?></td></tr><?php endif; ?>
			<?php foreach ( $rows as $row ) : ?><tr>
				<td>#<?php echo absint( $row['sale_id'] ); ?></td><td><?php echo esc_html( $row['created_at'] ); ?></td><td><?php echo esc_html( Money::display( (int) $row['final_amount'] ) ); ?></td>
				<td><?php if ( $row['draft_id'] ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page'=>'adc-saudi-invoice-drafts', 'draft_id'=>absint( $row['draft_id'] ) ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( '#' . absint( $row['draft_id'] ) . ' — ' . __( 'غير مكتملة', 'auto-dealership-core' ) ); ?></a><?php else : esc_html_e( 'لا توجد مسودة', 'auto-dealership-core' ); endif; ?></td><td>
				<?php if ( ! $row['draft_id'] && $profile['ready'] && in_array( strtoupper( (string) $row['currency_code'] ), array( '', 'SAR' ), true ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_create_saudi_invoice_draft"><input type="hidden" name="sale_id" value="<?php echo absint( $row['sale_id'] ); ?>"><label><?php esc_html_e( 'نوع المشتري', 'auto-dealership-core' ); ?> <select name="buyer_type"><option value="individual"><?php esc_html_e( 'فرد', 'auto-dealership-core' ); ?></option><option value="business"><?php esc_html_e( 'منشأة', 'auto-dealership-core' ); ?></option></select></label> <label><?php esc_html_e( 'رقم ضريبي اختياري', 'auto-dealership-core' ); ?> <input name="buyer_vat_number" inputmode="numeric" pattern="3[0-9]{13}3" maxlength="15" aria-describedby="adc-buyer-vat-help"></label><span id="adc-buyer-vat-help" class="description"><?php esc_html_e( 'لا يُطلب رقم هوية للفرد. يُفحص تنسيق الرقم الضريبي فقط إذا أُدخل.', 'auto-dealership-core' ); ?></span> <label><span class="screen-reader-text"><?php esc_html_e( 'نوع المسودة', 'auto-dealership-core' ); ?></span><select name="document_type"><option value="standard"><?php esc_html_e( 'قياسية', 'auto-dealership-core' ); ?></option><option value="simplified"><?php esc_html_e( 'مبسطة', 'auto-dealership-core' ); ?></option></select></label><?php wp_nonce_field( 'adc_create_saudi_invoice_draft_' . absint( $row['sale_id'] ) ); ?><button class="button"><?php esc_html_e( 'إنشاء مسودة محلية', 'auto-dealership-core' ); ?></button></form>
				<?php else : ?>—<?php endif; ?></td>
			</tr><?php endforeach; ?>
			</tbody></table>
			<?php if ( $draft ) : $snapshot = $draft['snapshot']; $buyer = $snapshot['buyer'] ?? array(); $draft_lines = (array) ( $snapshot['lines'] ?? array() ); if ( ! $draft_lines ) { $draft_lines = array( array( 'description'=>'', 'tax_category'=>'', 'net_amount'=>(int) $snapshot['amounts']['net'], 'tax_amount'=>(int) $snapshot['amounts']['tax'] ) ); } $draft_lines = array_slice( array_pad( $draft_lines, 5, array( 'description'=>'', 'tax_category'=>'', 'net_amount'=>'', 'tax_amount'=>'' ) ), 0, 5 ); ?>
			<hr><h2><?php echo esc_html( sprintf( __( 'تفاصيل المسودة المحلية #%d', 'auto-dealership-core' ), absint( $draft['id'] ) ) ); ?></h2>
			<p><?php esc_html_e( 'أدخل بيانات المشتري وبنود البيع. مجموع الصافي والضريبة يجب أن يطابق لقطة البيع. التصنيف اختيار محلي ولا يثبت صحة المعاملة الضريبية.', 'auto-dealership-core' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_update_saudi_invoice_draft"><input type="hidden" name="draft_id" value="<?php echo absint( $draft['id'] ); ?>"><input type="hidden" name="expected_hash" value="<?php echo esc_attr( $draft['snapshot_hash'] ); ?>"><?php wp_nonce_field( 'adc_update_saudi_invoice_draft_' . absint( $draft['id'] ) ); ?>
			<table class="form-table"><tbody><tr><th><label for="adc-draft-buyer-name"><?php esc_html_e( 'اسم المشتري', 'auto-dealership-core' ); ?></label></th><td><input class="regular-text" id="adc-draft-buyer-name" name="buyer_name" maxlength="190" required value="<?php echo esc_attr( $buyer['name'] ?? $draft['customer_name'] ); ?>"></td></tr>
			<?php if ( 'business' === ( $buyer['type'] ?? '' ) ) : ?><tr><th><label for="adc-draft-business-name"><?php esc_html_e( 'الاسم النظامي للمنشأة المشترية', 'auto-dealership-core' ); ?></label></th><td><input class="regular-text" id="adc-draft-business-name" name="buyer_business_name" maxlength="190" required value="<?php echo esc_attr( $buyer['business_name'] ?? '' ); ?>"></td></tr><?php endif; ?>
			<tr><th><label for="adc-draft-buyer-address"><?php esc_html_e( 'عنوان المشتري', 'auto-dealership-core' ); ?></label></th><td><textarea class="large-text" id="adc-draft-buyer-address" name="buyer_address" rows="3" maxlength="1000" required><?php echo esc_textarea( $buyer['address'] ?? '' ); ?></textarea></td></tr></tbody></table>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'وصف البند', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'التصنيف الضريبي المحلي', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الصافي', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الضريبة', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $draft_lines as $index=>$line ) : ?><tr><td><input name="lines[<?php echo (int) $index; ?>][description]" maxlength="190" value="<?php echo esc_attr( $line['description'] ?? '' ); ?>"></td><td><select name="lines[<?php echo (int) $index; ?>][tax_category]"><option value=""><?php esc_html_e( 'اختر التصنيف', 'auto-dealership-core' ); ?></option><?php foreach ( array( 'standard_rated'=>'خاضع للنسبة الأساسية', 'zero_rated'=>'صفري', 'exempt'=>'معفى', 'out_of_scope'=>'خارج النطاق' ) as $category=>$label ) : ?><option value="<?php echo esc_attr( $category ); ?>" <?php selected( $line['tax_category'] ?? '', $category ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td><td><input name="lines[<?php echo (int) $index; ?>][net_amount]" type="number" min="0" step="0.01" value="<?php echo esc_attr( isset( $line['net_amount'] ) && is_int( $line['net_amount'] ) ? Money::decimal( $line['net_amount'], 'SAR' ) : ( $line['net_amount'] ?? '' ) ); ?>"></td><td><input name="lines[<?php echo (int) $index; ?>][tax_amount]" type="number" min="0" step="0.01" value="<?php echo esc_attr( isset( $line['tax_amount'] ) && is_int( $line['tax_amount'] ) ? Money::decimal( $line['tax_amount'], 'SAR' ) : ( $line['tax_amount'] ?? '' ) ); ?>"></td></tr><?php endforeach; ?>
			</tbody></table><?php submit_button( __( 'حفظ تفاصيل المسودة محليًا', 'auto-dealership-core' ) ); ?></form>
			<?php elseif ( isset( $_GET['draft_id'] ) ) : ?><p class="notice notice-error"><?php esc_html_e( 'المسودة غير متاحة ضمن صلاحياتك أو تعذر التحقق من سلامتها.', 'auto-dealership-core' ); ?></p><?php endif; ?>
			<h2><?php esc_html_e( 'حدود المسودة الحالية', 'auto-dealership-core' ); ?></h2>
		<p><?php esc_html_e( 'تظل المسودة غير مكتملة حتى مراجعة البيانات والبنود. لا يوجد إجراء إصدار أو طباعة أو تنزيل أو إرسال من هذه الشاشة.', 'auto-dealership-core' ); ?></p>
		</div>
		<?php
	}

	public static function create(): void {
		$sale_id = absint( $_POST['sale_id'] ?? 0 );
		check_admin_referer( 'adc_create_saudi_invoice_draft_' . $sale_id );
		$document_type = wp_unslash( $_POST['document_type'] ?? '' ); $buyer_type = wp_unslash( $_POST['buyer_type'] ?? '' ); $buyer_vat_number = wp_unslash( $_POST['buyer_vat_number'] ?? '' );
		$result = is_string( $document_type ) && is_string( $buyer_type ) && is_string( $buyer_vat_number ) ? SaudiInvoiceDraftService::create( $sale_id, sanitize_key( $document_type ), sanitize_key( $buyer_type ), sanitize_text_field( $buyer_vat_number ) ) : new \WP_Error( 'adc_invoice_draft_input_invalid' );
		$target = add_query_arg( is_wp_error( $result ) ? array( 'draft_error'=>$result->get_error_code() ) : array( 'draft_saved'=>1, 'draft_id'=>(int) $result['id'] ), admin_url( 'admin.php?page=adc-saudi-invoice-drafts' ) );
		wp_safe_redirect( $target );
		exit;
	}

	public static function update(): void {
		$draft_id = absint( $_POST['draft_id'] ?? 0 );
		check_admin_referer( 'adc_update_saudi_invoice_draft_' . $draft_id );
		$posted_lines = wp_unslash( $_POST['lines'] ?? array() );
		if ( ! is_array( $posted_lines ) ) { $posted_lines = array(); }
		$lines = array(); $invalid_amount = false;
		foreach ( $posted_lines as $line ) {
			if ( ! is_array( $line ) ) { $invalid_amount = true; break; }
			$net_value = $line['net_amount'] ?? ''; $tax_value = $line['tax_amount'] ?? ''; $description_value = $line['description'] ?? ''; $category_value = $line['tax_category'] ?? '';
			if ( ! is_string( $net_value ) && ! is_int( $net_value ) || ! is_string( $tax_value ) && ! is_int( $tax_value ) || ! is_string( $description_value ) || ! is_string( $category_value ) ) { $invalid_amount = true; break; }
			$net_raw = (string) $net_value; $tax_raw = (string) $tax_value;
			$net = '' === trim( $net_raw ) ? '' : Money::from_currency( $net_raw, 'SAR' );
			$tax = '' === trim( $tax_raw ) ? '' : Money::from_currency( $tax_raw, 'SAR' );
			if ( null === $net || null === $tax ) { $invalid_amount = true; break; }
			$lines[] = array( 'description'=>sanitize_text_field( $description_value ), 'tax_category'=>sanitize_key( $category_value ), 'net_amount'=>$net, 'tax_amount'=>$tax );
		}
		$expected_hash = wp_unslash( $_POST['expected_hash'] ?? '' ); $buyer_name = wp_unslash( $_POST['buyer_name'] ?? '' ); $business_name = wp_unslash( $_POST['buyer_business_name'] ?? '' ); $buyer_address = wp_unslash( $_POST['buyer_address'] ?? '' );
		$invalid_details = ! is_string( $expected_hash ) || ! is_string( $buyer_name ) || ! is_string( $business_name ) || ! is_string( $buyer_address );
		$result = $invalid_amount || $invalid_details ? new \WP_Error( 'adc_invoice_draft_input_invalid' ) : SaudiInvoiceDraftService::update_details( $draft_id, sanitize_text_field( $expected_hash ), sanitize_text_field( $buyer_name ), sanitize_text_field( $business_name ), sanitize_textarea_field( $buyer_address ), $lines );
		$args = is_wp_error( $result ) ? array( 'draft_error'=>$result->get_error_code(), 'draft_id'=>$draft_id ) : array( 'details_saved'=>1, 'draft_id'=>$draft_id );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=adc-saudi-invoice-drafts' ) ) );
		exit;
	}
}
