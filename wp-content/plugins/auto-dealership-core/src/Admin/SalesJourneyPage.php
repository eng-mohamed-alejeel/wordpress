<?php
namespace AutoDealership\Admin;

use AutoDealership\Database\Schema;
use AutoDealership\Pricing\Money;
use AutoDealership\Pricing\PricingPolicy;
use AutoDealership\Pricing\QuoteHistory;
use AutoDealership\Reservations\ReservationService;
use AutoDealership\Sales\SalesService;
use AutoDealership\Security\BranchScope;

defined( 'ABSPATH' ) || exit;

/** Staff entry points reuse transactional services; reads apply branch and ownership scope. */
final class SalesJourneyPage {
	private const CHOICE_PAGE_SIZE = 50;

	public static function boot(): void {
		add_action( 'admin_menu', static function (): void {
			if ( QuoteHistory::can_read() ) {
				add_submenu_page( 'adc-quotes', self::text( 'دورة المبيعات', 'Sales journey' ), self::text( 'دورة المبيعات', 'Sales journey' ), 'read', 'adc-sales-journey', array( self::class, 'render' ) );
			}
		} );
		add_action( 'admin_post_adc_sales_journey', array( self::class, 'submit' ) );
	}

	private static function text( string $ar, string $en ): string {
		return \AutoDealership\Core\CurrencySettings::localize_unit_text( \AutoDealership\Core\ProductSetup::t( $ar, $en ) );
	}

	private static function site_datetime( string $value ): string {
		if ( '' === $value ) { return '—'; }
		try { return wp_date( 'Y-m-d H:i T', ( new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) ) )->getTimestamp() ); }
		catch ( \Exception $error ) { return $value; }
	}

	private static function reservation_return_args(): array {
		$args = array( 'page'=>'adc-sales-journey', 'section'=>'reservations' );
		foreach ( array( 'search','queue_page' ) as $key ) { if ( isset( $_GET[$key] ) && is_scalar( $_GET[$key] ) ) { $args[$key] = sanitize_text_field( wp_unslash( (string) $_GET[$key] ) ); } }
		return $args;
	}

	private static function scope( string $alias, bool $manage = false ): array {
		list( $sql, $args ) = BranchScope::predicate( $alias . '.branch_id' );
		if ( ! BranchScope::is_global() && ! current_user_can( $manage ? 'adc_manage_branch_leads' : 'adc_view_branch_leads' ) && ! ( ! $manage && current_user_can( 'adc_view_finance' ) ) ) {
			$sql .= ' AND ' . $alias . '.owner_user_id=%d';
			$args[] = get_current_user_id();
		}
		return array( $sql, $args );
	}

	private static function rows( string $sql, array $args = array() ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A );
		if ( $wpdb->last_error ) { wp_die( esc_html( self::text( 'تعذر تحميل البيانات. أعد المحاولة.', 'Unable to load data. Please retry.' ) ), '', array( 'response' => 500 ) ); }
		return $rows ?: array();
	}

	private static function form( string $operation, array $fields = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'adc_sales_journey_' . $operation );
		foreach ( array_merge( array( 'action'=>'adc_sales_journey', 'operation'=>$operation, 'adc_money_unit'=>\AutoDealership\Core\CurrencySettings::base_code() ), $fields ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
	}

	private static function input( string $name, string $label, string $type = 'text', string $value = '' ): void {
		echo '<p><label>' . esc_html( $label ) . ' <input required name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"' . ( 'number' === $type ? ' min="0.01" step="' . esc_attr( \AutoDealership\Core\CurrencySettings::input_step() ) . '"' : '' ) . '></label></p>';
	}

	private static function button( string $ar, string $en ): void {
		echo '<button type="submit" class="button button-primary">' . esc_html( self::text( $ar, $en ) ) . '</button>';
		echo '</form>';
	}

	private static function choice_page( string $key ): int {
		return max( 1, absint( $_GET[ $key ] ?? 1 ) );
	}

	private static function choice_pager( string $key, int $page, int $total, string $customer_search, string $vehicle_search, int $opportunity_id ): void {
		$pages = (int) ceil( $total / self::CHOICE_PAGE_SIZE );
		if ( $pages < 2 ) { return; }
		$base = array( 'page'=>'adc-sales-journey', 'customer_search'=>$customer_search, 'vehicle_search'=>$vehicle_search );
		if ( $opportunity_id > 0 ) { $base['opportunity_id'] = $opportunity_id; }
		echo '<nav class="tablenav"><span class="displaying-num">' . esc_html( sprintf( self::text( '%d نتيجة', '%d results' ), $total ) ) . '</span> ';
		if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $base, array( $key=>$page - 1 ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'السابق', 'Previous' ) ) . '</a> '; }
		echo '<span>' . esc_html( sprintf( self::text( 'صفحة %1$d من %2$d', 'Page %1$d of %2$d' ), $page, $pages ) ) . '</span> ';
		if ( $page < $pages ) { echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $base, array( $key=>$page + 1 ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'التالي', 'Next' ) ) . '</a>'; }
		echo '</nav>';
	}

	private static function quote_opportunity_id( int $quote_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT opportunity_id FROM ' . Schema::table( 'quotations' ) . ' WHERE id=%d LIMIT 1', $quote_id ) );
	}

	public static function render(): void {
		if ( ! QuoteHistory::can_read() ) { wp_die( 'Forbidden', '', array( 'response'=>403 ) ); }
		echo '<div class="wrap" dir="' . ( 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl' ) . '"><h1>' . esc_html( self::text( 'دورة المبيعات', 'Sales journey' ) ) . '</h1>';
		if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html( self::text( 'تم حفظ العملية.', 'Operation saved.' ) ) . '</p></div>'; }
		Navigation::tabs( 'adc-sales-journey', array( 'create'=>self::text( 'إنشاء عرض', 'Create quote' ), 'reservations'=>self::text( 'الحجوزات التجارية', 'Commercial reservations' ) ), sanitize_key( $_GET['section'] ?? 'create' ) );
		$quote_id = absint( $_GET['quote_id'] ?? 0 );
		if ( $quote_id ) { self::quote( $quote_id ); }
		elseif ( 'reservations' === ( $_GET['section'] ?? '' ) ) { self::reservations(); }
		elseif ( current_user_can( 'adc_create_quotes' ) || current_user_can( 'manage_options' ) ) { self::create_form(); }
		echo '</div>';
	}

	private static function create_form(): void {
		$opportunity_id = absint( $_GET['lead_id'] ?? $_GET['opportunity_id'] ?? 0 );
		$customer_search = mb_substr( sanitize_text_field( wp_unslash( $_GET['customer_search'] ?? '' ) ), 0, 100 );
		$vehicle_search = mb_substr( sanitize_text_field( wp_unslash( $_GET['vehicle_search'] ?? '' ) ), 0, 100 );
		$customer_page = self::choice_page( 'customer_page' );
		$vehicle_page = self::choice_page( 'vehicle_page' );
		global $wpdb;
		$opportunity = null;
		$linked_vehicle_id = 0;
		if ( $opportunity_id > 0 ) {
			list( $opportunity_scope, $opportunity_args ) = self::scope( 'l', true );
			$opportunity_args[] = $opportunity_id;
			$opportunity = $wpdb->get_row( $wpdb->prepare( 'SELECT l.id,l.customer_id,l.branch_id,l.owner_user_id,l.stage,l.outcome,l.work_type,c.full_name FROM ' . Schema::table( 'leads' ) . ' l INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=l.customer_id WHERE ' . $opportunity_scope . ' AND l.id=%d LIMIT 1', $opportunity_args ), ARRAY_A );
			if ( ! $opportunity || 'sales_opportunity' !== (string) $opportunity['work_type'] || 'open' !== (string) $opportunity['outcome'] || in_array( (string) $opportunity['stage'], array( 'won', 'lost' ), true ) ) {
				wp_die( esc_html( self::text( 'الفرصة غير متاحة لإنشاء عرض سعر.', 'This opportunity is not available for a quotation.' ) ), '', array( 'response'=>409 ) );
			}
		}
		echo '<form method="get"><input type="hidden" name="page" value="adc-sales-journey"><label>' . esc_html( self::text( 'بحث العميل', 'Customer search' ) ) . ' <input name="customer_search" value="' . esc_attr( $customer_search ) . '"></label> <label>' . esc_html( self::text( 'بحث المركبة / رقم المخزون', 'Vehicle / Stock number search' ) ) . ' <input name="vehicle_search" value="' . esc_attr( $vehicle_search ) . '"></label> <button class="button">' . esc_html( self::text( 'بحث', 'Search' ) ) . '</button></form>';
		list( $scope, $args ) = BranchScope::predicate( 'v.branch_id' );
		if ( '' !== $vehicle_search ) { $scope .= ' AND (v.stock_number LIKE %s OR v.brand LIKE %s OR v.model LIKE %s)'; $like = '%' . $wpdb->esc_like( $vehicle_search ) . '%'; $args = array_merge( $args, array( $like, $like, $like ) ); }
		if ( $opportunity ) {
			$opportunity_identity = $wpdb->get_row( $wpdb->prepare( 'SELECT requested_car_id,requested_variant_key,requested_vehicle_id,branch_id FROM ' . Schema::table( 'leads' ) . ' WHERE id=%d LIMIT 1', $opportunity_id ), ARRAY_A );
			$linked_vehicle_id = (int) ( $opportunity_identity['requested_vehicle_id'] ?? 0 );
			if ( $linked_vehicle_id < 1 ) {
				$linked_vehicle_id = \AutoDealership\Leads\LeadService::matching_vehicle_id( (int) ( $opportunity_identity['requested_car_id'] ?? 0 ), (string) ( $opportunity_identity['requested_variant_key'] ?? '' ), (int) ( $opportunity_identity['branch_id'] ?? 0 ), array( 'available' ) );
			}
			if ( $linked_vehicle_id < 1 ) {
				wp_die( esc_html( self::text( 'لا توجد مركبة تشغيلية متاحة مرتبطة بهذه الفرصة لإنشاء عرض سعر.', 'No available operational vehicle is linked to this opportunity.' ) ), '', array( 'response'=>409 ) );
			}
			$scope .= ' AND v.id=%d';
			$args[] = $linked_vehicle_id;
		}
		$scope.=' AND '.\AutoDealership\Inventory\OnyxOperationalPolicy::predicate('v');
		$vehicle_total = (int) ( self::rows( 'SELECT COUNT(*) total FROM ' . Schema::table( 'vehicles' ) . " v WHERE v.status='available' AND " . $scope, $args )[0]['total'] ?? 0 );
		$vehicle_page = min( $vehicle_page, max( 1, (int) ceil( $vehicle_total / self::CHOICE_PAGE_SIZE ) ) );
		$vehicles = self::rows( 'SELECT v.id,v.stock_number,v.brand,v.model FROM ' . Schema::table( 'vehicles' ) . " v WHERE v.status='available' AND " . $scope . ' ORDER BY v.id DESC LIMIT %d OFFSET %d', array_merge( $args, array( self::CHOICE_PAGE_SIZE, ( $vehicle_page - 1 ) * self::CHOICE_PAGE_SIZE ) ) );
		if ( BranchScope::is_global() ) {
			$customer_scope = 'c.merged_into_id IS NULL AND c.full_name LIKE %s';
			$customer_args = array( '%' . $wpdb->esc_like( $customer_search ) . '%' );
		} else {
			list( $lead_scope, $lead_args ) = self::scope( 'l', true );
			$customer_scope = 'c.merged_into_id IS NULL AND ' . $lead_scope;
			$customer_args = $lead_args;
			if ( '' !== $customer_search ) { $customer_scope .= ' AND c.full_name LIKE %s'; $customer_args[] = '%' . $wpdb->esc_like( $customer_search ) . '%'; }
		}
		$customer_from = Schema::table( 'customers' ) . ' c' . ( BranchScope::is_global() ? '' : ' INNER JOIN ' . Schema::table( 'leads' ) . ' l ON l.customer_id=c.id' );
		$customer_total = (int) ( self::rows( 'SELECT COUNT(DISTINCT c.id) total FROM ' . $customer_from . ' WHERE ' . $customer_scope, $customer_args )[0]['total'] ?? 0 );
		$customer_page = min( $customer_page, max( 1, (int) ceil( $customer_total / self::CHOICE_PAGE_SIZE ) ) );
		$customers = self::rows( 'SELECT DISTINCT c.id,c.full_name FROM ' . $customer_from . ' WHERE ' . $customer_scope . ' ORDER BY c.id DESC LIMIT %d OFFSET %d', array_merge( $customer_args, array( self::CHOICE_PAGE_SIZE, ( $customer_page - 1 ) * self::CHOICE_PAGE_SIZE ) ) );
		self::form( 'preview', $opportunity_id ? array( 'opportunity_id'=>$opportunity_id ) : array() );
		if ( $opportunity ) { echo '<div class="notice notice-info"><p>Quotation linked to opportunity #' . absint( $opportunity_id ) . ' — ' . esc_html( $opportunity['full_name'] ) . '</p></div>'; }
		echo '<p>' . esc_html( self::text( 'استخدم البحث والتنقل بين الصفحات للوصول إلى السجلات المؤهلة دون سقف نتائج مخفي.', 'Use search and pagination to reach eligible records without a hidden result cap.' ) ) . '</p>';
		foreach ( array( 'customer_id'=>array( self::text( 'العميل', 'Customer' ), $customers ), 'vehicle_id'=>array( self::text( 'المركبة', 'Vehicle' ), $vehicles ) ) as $name => $data ) {
			if ( $opportunity && 'customer_id' === $name ) {
				echo '<input type="hidden" name="customer_id" value="' . absint( $opportunity['customer_id'] ) . '"><p><strong>' . esc_html( $data[0] ) . ':</strong> ' . esc_html( $opportunity['full_name'] ) . ' <span class="description">(' . esc_html( self::text( 'مثبتة من الفرصة', 'Locked from opportunity' ) ) . ')</span></p>';
				continue;
			}
			echo '<p><label>' . esc_html( $data[0] ) . ' <select required name="' . esc_attr( $name ) . '"><option value="">—</option>';
			foreach ( $data[1] as $row ) { echo '<option value="' . absint( $row['id'] ) . '">' . esc_html( $row['full_name'] ?? ( $row['stock_number'] . ' ' . $row['brand'] . ' ' . $row['model'] ) ) . '</option>'; }
			echo '</select></label></p>';
			if ( 'customer_id' === $name ) { self::choice_pager( 'customer_page', $customer_page, $customer_total, $customer_search, $vehicle_search, $opportunity_id ); }
			else { self::choice_pager( 'vehicle_page', $vehicle_page, $vehicle_total, $customer_search, $vehicle_search, $opportunity_id ); }
		}
			$commission_amount = Money::parse( get_option( 'adc_affiliate_commission_amount', 0 ) ) ?? 0;
			$affiliate_ids = $commission_amount > 0 ? get_users( array( 'role'=>'dealership_marketing_affiliate', 'fields'=>'ID', 'number'=>500 ) ) : array();
			$referrals = array();
			if ( $affiliate_ids ) {
				list( $referral_scope, $referral_args ) = BranchScope::predicate( 'l.branch_id' );
				$placeholders = implode( ',', array_fill( 0, count( $affiliate_ids ), '%d' ) );
				$referrals = self::rows(
					'SELECT l.id,l.customer_id,c.full_name FROM ' . Schema::table( 'leads' ) . ' l INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=l.customer_id WHERE l.created_by IN (' . $placeholders . ') AND l.consent_marketing=1 AND c.merged_into_id IS NULL AND ' . $referral_scope . ' ORDER BY l.id DESC LIMIT 200',
					array_merge( array_map( 'absint', $affiliate_ids ), $referral_args )
				);
			}
			echo '<p><label>' . esc_html( self::text( 'إحالة مسوّق بالعمولة (اختياري)', 'Affiliate referral (optional)' ) ) . ' <select name="marketing_lead_id"><option value="0">' . esc_html( self::text( 'بدون إحالة', 'No referral' ) ) . '</option>';
			foreach ( $referrals as $referral ) { echo '<option value="' . absint( $referral['id'] ) . '">' . esc_html( '#' . $referral['id'] . ' — ' . $referral['full_name'] ) . '</option>'; }
			echo '</select></label> ' . esc_html( self::text( 'تُقبل الإحالة فقط إذا طابق العميل والفرع، وتُثبت العمولة حسب الإعداد الحالي.', 'The referral is accepted only when customer and branch match; the current commission setting is snapshotted.' ) ) . '</p>';
		self::input( 'valid_until', self::text( 'صالح حتى (UTC)', 'Valid until (UTC)' ), 'date', gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ) );
		echo '<p><label>' . esc_html( self::text( 'رمز العرض الترويجي', 'Promotion code' ) ) . ' <input name="promotion_code" maxlength="100"></label></p>';
		self::button( 'معاينة السعر والضريبة', 'Preview price and tax' );
	}

	private static function quote( int $id ): void {
		$versions = QuoteHistory::versions( $id );
		if ( is_wp_error( $versions ) || ! $versions ) { wp_die( 'Quote unavailable', '', array( 'response'=>404 ) ); }
		$q = $versions[0];
		$opportunity_id = self::quote_opportunity_id( $id );
		if ( $opportunity_id > 0 ) { echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page'=>'adc-crm', 'lead_id'=>$opportunity_id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'فتح الفرصة المرتبطة', 'Open linked opportunity' ) ) . '</a></p>'; }
		else { echo '<div class="notice notice-warning"><p>' . esc_html( self::text( 'هذا العرض غير مرتبط بفرصة مبيعات؛ لا يمكن استخدامه لإغلاق فرصة أو تجاوز متطلبات مسار البيع.', 'This quotation is not linked to a sales opportunity and cannot close an opportunity or bypass its sales journey.' ) ) . '</p></div>'; }
		echo '<h2>' . esc_html( $q['quote_number'] . ' — ' . $q['customer_name'] . ' — ' . $q['vehicle_description'] ) . '</h2><p>' . esc_html( Money::display( $q['final_amount'] ) . ' / ' . \AutoDealership\Core\Localization::label( $q['status'] ) . ' / ' . $q['valid_until'] ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page'=>'adc-quotes', 'quote_id'=>$id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'النسخ والطباعة', 'Versions and print' ) ) . '</a></p>';
		$discounts = self::rows( 'SELECT d.status,d.requested_amount,d.reason,(SELECT a.reason FROM ' . \AutoDealership\Audit\AuditLog::table_name() . " a WHERE a.subject_type='discount_request' AND a.subject_id=d.id AND a.event_key IN ('discount.approved','discount.rejected') ORDER BY a.id DESC LIMIT 1) decision_reason FROM " . Schema::table( 'discount_requests' ) . ' d WHERE d.quotation_id=%d ORDER BY d.id DESC LIMIT 50', array( $id ) );
		foreach ( $discounts as $d ) { echo '<p>' . esc_html( self::text( 'طلب الخصم', 'Discount request' ) . ': ' . Money::display( $d['requested_amount'] ) . ' / ' . \AutoDealership\Core\Localization::label( $d['status'] ) . ' / ' . $d['reason'] . ' / ' . $d['decision_reason'] ) . '</p>'; }
		$committed = (bool) self::rows( 'SELECT id FROM ' . Schema::table( 'sales' ) . ' WHERE quotation_id=%d LIMIT 1', array( $id ) );
		if ( ! $committed && 'approved' === $q['status'] && ( current_user_can( 'adc_request_discounts' ) || current_user_can( 'manage_options' ) ) ) {
			self::form( 'discount', array( 'quote_id'=>$id ) ); self::input( 'amount', self::text( 'الخصم المطلوب (%s)', 'Requested discount (%s)' ), 'number' ); self::input( 'reason', self::text( 'السبب', 'Reason' ) ); self::button( 'طلب الخصم', 'Request discount' );
		}
		list( $scope, $args ) = self::scope( 'r', true );
		$matches = self::rows( 'SELECT r.id,r.status,r.expires_at,r.deposit_required_amount,r.deposit_amount FROM ' . Schema::table( 'reservations' ) . ' r WHERE r.customer_id=%d AND r.vehicle_id=%d AND ' . $scope . ' ORDER BY r.id DESC LIMIT 50', array_merge( array( (int) $q['customer_id'], (int) $q['vehicle_id'] ), $args ) );
		$active = array_filter( $matches, static fn( array $r ): bool => in_array( $r['status'], array( 'confirmed', 'converted_to_sale' ), true ) );
		if ( ! $committed && ! $active && 'approved' === $q['status'] && $q['valid_until'] >= gmdate( 'Y-m-d' ) && ( current_user_can( 'adc_create_reservations' ) || current_user_can( 'adc_manage_reservations' ) ) ) {
			self::form( 'reserve', array( 'quote_id'=>$id, 'idempotency_key'=>wp_generate_uuid4() ) ); self::button( 'إنشاء حجز لهذا العرض', 'Reserve this quotation' );
		}
		list( $sale_scope, $sale_args ) = self::scope( 's' );
		$sales = self::rows( 'SELECT s.id,s.status FROM ' . Schema::table( 'sales' ) . ' s INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id WHERE s.quotation_id=%d AND ' . str_replace( 's.branch_id', 'v.branch_id', $sale_scope ) . ' ORDER BY s.id DESC LIMIT 50', array_merge( array( $id ), $sale_args ) );
		foreach ( $sales as $sale ) { echo '<p>' . esc_html( self::text( 'عملية البيع', 'Sale' ) . ' #' . $sale['id'] . ' / ' . \AutoDealership\Core\Localization::label( $sale['status'] ) ) . '</p>'; }
		foreach ( array( 'adc_view_finance'=>array( 'adc-payments', 'السداد والعربون', 'Payments and deposits' ), 'adc_approve_sales'=>array( 'adc-approvals&section=sales', 'اعتماد البيع', 'Sale approval' ), 'adc_approve_delivery'=>array( 'adc-delivery', 'التسليم', 'Delivery' ) ) as $cap => $link ) { if ( current_user_can( $cap ) ) { echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . $link[0] ) ) . '">' . esc_html( self::text( $link[1], $link[2] ) ) . '</a></p>'; } }
		echo '<p><a href="' . esc_url( add_query_arg( array( 'page'=>'adc-customer-workspace', 'customer_id'=>$q['customer_id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'ملف العميل', 'Customer workspace' ) ) . '</a></p>';
		foreach ( $matches as $r ) {
			echo '<p>' . esc_html( self::text( 'الحجز', 'Reservation' ) . ' #' . $r['id'] . ' / ' . \AutoDealership\Core\Localization::label( $r['status'] ) . ' / ' . self::text( 'ينتهي', 'Expires' ) . ' ' . self::site_datetime( (string) $r['expires_at'] ) . ' / ' . Money::display( $r['deposit_amount'] ) . ' / ' . Money::display( $r['deposit_required_amount'] ) ) . '</p>';
			if ( 'confirmed' === $r['status'] && $r['expires_at'] > current_time( 'mysql', true ) && 'approved' === $q['status'] && $q['valid_until'] >= gmdate( 'Y-m-d' ) && (int) $r['deposit_amount'] >= (int) $r['deposit_required_amount'] && ( current_user_can( 'adc_start_sales' ) || current_user_can( 'manage_options' ) ) ) {
				self::form( 'sale', array( 'quote_id'=>$id, 'reservation_id'=>$r['id'] ) ); self::button( 'بدء البيع وإرساله للاعتماد', 'Start sale and submit for approval' );
			}
		}
		echo '<p><a href="' . esc_url( add_query_arg( self::reservation_return_args(), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'العودة إلى قائمة الحجوزات', 'Back to reservation list' ) ) . '</a></p>';
	}

	private static function reservations(): void {
		list( $scope, $args ) = self::scope( 'r' );
		$reservation_id = absint( $_GET['reservation_id'] ?? 0 );
		if ( $reservation_id ) { $scope .= ' AND r.id=%d'; $args[] = $reservation_id; }
		$sql = 'SELECT r.*,c.full_name,v.stock_number FROM ' . Schema::table( 'reservations' ) . ' r INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=r.customer_id INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=r.vehicle_id WHERE ' . $scope . ' ORDER BY r.id DESC LIMIT 100';
		$page = QueueTable::fetch( $sql, $args, array( 'c.full_name', 'v.stock_number', 'r.status' ) );
		QueueTable::controls( 'adc-sales-journey', 'reservations' );
		echo '<p class="description">' . esc_html( self::text( 'أوقات الانتهاء أدناه بتوقيت الموقع: ', 'Expiry times below use the site timezone: ' ) . wp_timezone_string() ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html( self::text( 'الحجز / العميل / المركبة', 'Reservation / Customer / Vehicle' ) ) . '</th><th>' . esc_html( self::text( 'الحالة / الانتهاء بتوقيت الموقع', 'Status / Expiry in site time' ) ) . '</th><th>' . esc_html( self::text( 'العربون المثبت / المطلوب', 'Verified / Required deposit' ) ) . '</th><th>' . esc_html( self::text( 'الإجراء', 'Action' ) ) . '</th></tr></thead><tbody>';
		foreach ( $page['rows'] as $r ) {
			$detail_args = self::reservation_return_args(); $detail_args['reservation_id'] = (int) $r['id'];
			echo '<tr><td><a href="' . esc_url( add_query_arg( $detail_args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( '#' . $r['id'] . ' ' . $r['full_name'] . ' ' . $r['stock_number'] ) . '</a></td><td>' . esc_html( \AutoDealership\Core\Localization::label( $r['status'] ) . ' / ' . self::site_datetime( (string) $r['expires_at'] ) . ' / ' . \AutoDealership\Core\Localization::label( $r['deposit_refund_status'] ) ) . '</td><td>' . esc_html( Money::display( $r['deposit_amount'] ) . ' / ' . Money::display( $r['deposit_required_amount'] ) ) . '</td><td>';
			if ( 'confirmed' === $r['status'] && current_user_can( 'adc_manage_reservations' ) ) { self::form( 'cancel', array( 'reservation_id'=>$r['id'] ) ); self::input( 'reason', self::text( 'سبب الإلغاء', 'Cancellation reason' ) ); self::button( 'إلغاء الحجز', 'Cancel reservation' ); }
			if ( 'confirmed' === $r['status'] && current_user_can( 'adc_record_payments' ) ) { self::form( 'deposit', array( 'reservation_id'=>$r['id'] ) ); self::input( 'amount', self::text( 'العربون (%s)', 'Deposit (%s)' ), 'number' ); self::input( 'reference', self::text( 'مرجع الإيصال', 'Receipt reference' ) ); echo '<select name="source"><option value="bank_transfer">' . esc_html( self::text( 'تحويل بنكي', 'Bank transfer' ) ) . '</option><option value="cash">' . esc_html( self::text( 'نقدي', 'Cash' ) ) . '</option></select>'; self::button( 'تسجيل العربون للمراجعة', 'Record deposit for review' ); }
			echo '</td></tr>';
		}
		if ( ! $page['rows'] ) { echo '<tr><td colspan="4">' . esc_html( self::text( 'لا توجد نتائج ضمن نطاق وصولك.', 'No results within your access scope.' ) ) . '</td></tr>'; }
		echo '</tbody></table>'; QueueTable::footer( $page, 'adc-sales-journey', 'reservations' );
		if ( $reservation_id ) { echo '<p><a class="button" href="' . esc_url( add_query_arg( self::reservation_return_args(), admin_url( 'admin.php' ) ) ) . '">' . esc_html( self::text( 'العودة إلى نتائج البحث والحجوزات', 'Back to reservation results' ) ) . '</a></p>'; }
		if ( $reservation_id ) {
			if ( ! $page['rows'] ) { wp_die( 'Reservation unavailable', '', array( 'response'=>404 ) ); }
			$r = $page['rows'][0];
			list( $quote_scope, $quote_args ) = self::scope( 'q' );
			$quotes = self::rows( 'SELECT q.id,q.quote_number,q.status FROM ' . Schema::table( 'quotations' ) . ' q WHERE q.customer_id=%d AND q.vehicle_id=%d AND ' . $quote_scope . ' ORDER BY q.id DESC LIMIT 50', array_merge( array( $r['customer_id'], $r['vehicle_id'] ), $quote_args ) );
			echo '<h2>' . esc_html( self::text( 'العروض المطابقة', 'Matching quotations' ) ) . '</h2>';
			foreach ( $quotes as $quote ) { echo '<p><a href="' . esc_url( add_query_arg( array( 'page'=>'adc-sales-journey', 'quote_id'=>$quote['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $quote['quote_number'] . ' / ' . \AutoDealership\Core\Localization::label( $quote['status'] ) ) . '</a></p>'; }
			if ( 'confirmed' === $r['status'] && $r['expires_at'] <= current_time( 'mysql', true ) ) { echo '<p>' . esc_html( self::text( 'انتهت المهلة. الحجوزات ذات الدفعات تتطلب مراجعة المسؤول وإلغاءً صريحًا وتسوية مالية قبل تحرير المركبة.', 'The deadline has passed. Reservations with payment evidence require manager review, explicit cancellation and financial settlement before vehicle release.' ) ) . '</p>'; }
			if ( current_user_can( 'adc_view_finance' ) ) {
				foreach ( array( 'reservation_deposits'=>self::text( 'إيصالات العربون', 'Deposit receipts' ), 'payment_refunds'=>self::text( 'سجل الاسترداد', 'Refund history' ) ) as $table => $title ) {
					$history = self::rows( 'SELECT id,amount,reference,status,decision_reason,created_at,decided_at FROM ' . Schema::table( $table ) . ' WHERE reservation_id=%d ORDER BY id DESC LIMIT 100', array( $reservation_id ) );
					echo '<h2>' . esc_html( $title ) . '</h2><table class="widefat striped"><tbody>';
					foreach ( $history as $entry ) { echo '<tr><td>#' . absint( $entry['id'] ) . '</td><td>' . esc_html( Money::display( $entry['amount'] ) ) . '</td><td>' . esc_html( $entry['reference'] ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( $entry['status'] ) ) . '</td><td>' . esc_html( $entry['decision_reason'] ) . '</td><td>' . esc_html( self::site_datetime( (string) $entry['created_at'] ) . ' / ' . self::site_datetime( (string) $entry['decided_at'] ) ) . '</td></tr>'; }
					echo '</tbody></table>';
				}
				foreach ( array( 'adc-payments'=>self::text( 'مراجعة الدفعات', 'Payment review' ), 'adc-refunds'=>self::text( 'متابعة الاسترداد', 'Refund tracking' ) ) as $slug => $label ) { echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '">' . esc_html( $label ) . '</a></p>'; }
			}
		}
	}

	public static function submit(): void {
		foreach ( $_POST as $value ) { if ( ! is_scalar( $value ) ) { wp_die( 'Invalid form input', '', array( 'response'=>400 ) ); } }
		$op = sanitize_key( $_POST['operation'] ?? '' );
		if ( ! in_array( $op, array( 'preview', 'create', 'discount', 'reserve', 'sale', 'cancel', 'deposit' ), true ) ) { wp_die( 'Invalid operation', '', array( 'response'=>400 ) ); }
		check_admin_referer( 'adc_sales_journey_' . $op );
		if ( ! QuoteHistory::can_read() ) { wp_die( 'Forbidden', '', array( 'response'=>403 ) ); }
		$p = wp_unslash( $_POST ); $id = absint( $p['quote_id'] ?? 0 );
		if ( 'create' === $op && ( ! wp_is_uuid( $p['idempotency_key'] ?? '' ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $p['preview_signature'] ?? '' ) ) ) { wp_die( 'Preview this quotation before saving', '', array( 'response'=>400 ) ); }
		if ( in_array( $op, array( 'reserve', 'discount', 'sale' ), true ) ) {
			$versions = QuoteHistory::versions( $id );
			if ( is_wp_error( $versions ) || ! $versions ) { wp_die( 'Quote unavailable', '', array( 'response'=>404 ) ); }
			$q = $versions[0];
		}
		if ( 'preview' === $op ) { nocache_headers(); self::preview( $p ); exit; }
		if ( 'create' === $op ) { $result = SalesService::create_quote( absint( $p['customer_id'] ?? 0 ), absint( $p['vehicle_id'] ?? 0 ), sanitize_text_field( $p['valid_until'] ?? '' ), sanitize_key( $p['promotion_code'] ?? '' ), sanitize_text_field( $p['idempotency_key'] ?? '' ), sanitize_text_field( $p['preview_signature'] ?? '' ), absint( $p['marketing_lead_id'] ?? 0 ), absint( $p['opportunity_id'] ?? 0 ) ); if ( ! is_wp_error( $result ) ) { $id = $result['id']; } }
		elseif ( 'discount' === $op || 'deposit' === $op ) {
			Money::require_currency_form(); $amount = Money::from_major( $p['amount'] ?? '' );
			if ( null === $amount ) { wp_die( 'Invalid amount in the configured base currency', '', array( 'response'=>400 ) ); }
			$result = 'discount' === $op ? SalesService::request_discount( $id, $amount, sanitize_textarea_field( $p['reason'] ?? '' ) ) : ReservationService::record_deposit( absint( $p['reservation_id'] ?? 0 ), $amount, sanitize_key( $p['source'] ?? '' ), sanitize_text_field( $p['reference'] ?? '' ) );
		}
		elseif ( 'reserve' === $op ) { $result = ReservationService::create( array( 'lead_id'=>self::quote_opportunity_id( $id ), 'customer_id'=>$q['customer_id'], 'vehicle_id'=>$q['vehicle_id'], 'deposit_amount'=>0, 'idempotency_key'=>$p['idempotency_key'] ?? '' ) ); }
		elseif ( 'sale' === $op ) { $result = SalesService::create_sale( $id, absint( $p['reservation_id'] ?? 0 ) ); }
		else { $result = ReservationService::cancel( absint( $p['reservation_id'] ?? 0 ), sanitize_textarea_field( $p['reason'] ?? '' ) ); }
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response'=>(int) ( $result->get_error_data()['status'] ?? 400 ), 'back_link'=>true ) ); }
		wp_safe_redirect( add_query_arg( array( 'page'=>'adc-sales-journey', 'quote_id'=>$id, 'section'=>$id ? 'create' : 'reservations', 'saved'=>1 ), admin_url( 'admin.php' ) ) ); exit;
	}

	private static function preview( array $p ): void {
		global $wpdb;
		if ( ! current_user_can( 'adc_create_quotes' ) && ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', '', array( 'response'=>403 ) ); }
		$v = $wpdb->get_row( $wpdb->prepare( 'SELECT id,branch_id,retail_price,minimum_price,status FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', absint( $p['vehicle_id'] ?? 0 ) ), ARRAY_A );
		$source=$v?\AutoDealership\Inventory\OnyxOperationalPolicy::current((int)$v['id']):null;if(is_wp_error($source)){wp_die(esc_html($source->get_error_message()),'',array('response'=>409));}if($source){$v['retail_price']=$source['listed_price'];}
		if ( ! $v || 'available' !== $v['status'] || ! \AutoDealership\Security\CustomerScope::allows( absint( $p['customer_id'] ?? 0 ), (int) $v['branch_id'] ) ) { wp_die( 'Selection unavailable', '', array( 'response'=>403 ) ); }
		try { $amounts = PricingPolicy::vehicle_quote( (int) $v['id'], (int) $v['retail_price'], sanitize_key( $p['promotion_code'] ?? '' ) ); }
		catch ( \InvalidArgumentException | \OverflowException $e ) { wp_die( esc_html( self::text( 'تعذر احتساب السعر وفق السياسة الحالية.', 'Unable to calculate current pricing policy.' ) ), '', array( 'response'=>400 ) ); return; }
		if ( null !== $v['minimum_price'] && $amounts['base_amount'] - $amounts['promotion_amount'] < (int) $v['minimum_price'] ) { wp_die( 'Price below approved minimum', '', array( 'response'=>409 ) ); }
		echo '<!doctype html><html lang="' . ( 'en' === \AutoDealership\Core\Localization::language() ? 'en' : 'ar' ) . '"><meta charset="utf-8"><title>' . esc_html( self::text( 'معاينة عرض السعر', 'Quotation preview' ) ) . '</title><body><h1>' . esc_html( self::text( 'معاينة عرض السعر', 'Quotation preview' ) ) . '</h1><dl>';
		foreach ( array( 'base_amount'=>self::text( 'السعر الأساسي', 'Base price' ), 'fee_amount'=>self::text( 'الرسوم', 'Fees' ), 'promotion_amount'=>self::text( 'العرض الترويجي', 'Promotion' ), 'subtotal_amount'=>self::text( 'قبل الضريبة', 'Subtotal' ), 'tax_amount'=>self::text( 'الضريبة', 'Tax' ), 'plate_amount'=>self::text('رسوم اللوحات','Plate fees'), 'final_amount'=>self::text( 'الإجمالي', 'Total' ) ) as $field => $label ) { echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( Money::display( $amounts[$field] ) ) . '</dd>'; }
		echo '</dl><p>' . esc_html( self::text( 'يعاد التحقق من السعر والتوفر عند الحفظ.', 'Pricing and availability are revalidated on save.' ) ) . '</p>';
		self::form( 'create', array( 'customer_id'=>absint( $p['customer_id'] ), 'vehicle_id'=>$v['id'], 'opportunity_id'=>absint( $p['opportunity_id'] ?? 0 ), 'marketing_lead_id'=>absint( $p['marketing_lead_id'] ?? 0 ), 'idempotency_key'=>wp_generate_uuid4(), 'preview_signature'=>hash_hmac( 'sha256', wp_json_encode( $amounts ), wp_salt( 'nonce' ) ), 'valid_until'=>sanitize_text_field( $p['valid_until'] ?? '' ), 'promotion_code'=>sanitize_key( $p['promotion_code'] ?? '' ) ) ); self::button( 'حفظ عرض السعر', 'Save quotation' ); echo '</body></html>';
	}
}
