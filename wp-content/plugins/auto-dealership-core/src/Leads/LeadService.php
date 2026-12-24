<?php
namespace AutoDealership\Leads;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Database\Schema;
use AutoDealership\Database\Transaction;
use AutoDealership\Security\BranchScope;

defined( 'ABSPATH' ) || exit;

final class LeadService {
	private const SOURCES = array( 'website', 'whatsapp', 'phone', 'walk_in', 'instagram', 'tiktok', 'snapchat', 'google', 'referral', 'campaign', 'other' );
	private const INTAKE_TYPES = array( 'contact', 'finance', 'finance_request', 'price_request', 'offer_request', 'test_drive', 'purchase', 'message', 'booking', 'marketing', 'sales_manual' );
	private const OPPORTUNITY_TYPES = array( 'general_inquiry', 'sales_opportunity' );
	private const WORK_TYPES = array( 'service_request', 'sales_opportunity' );
	private const SERVICE_STATUSES = array( 'new', 'assigned', 'in_progress', 'waiting_customer', 'needs_vehicle', 'converted', 'resolved', 'closed' );
	/** Stable closure codes keep reporting independent from free-text loss notes. */
	private const CLOSURE_REASONS = array(
		'competitor_price', 'competitor_product', 'customer_declined', 'financing_rejected',
		'vehicle_unavailable', 'not_serious', 'unreachable', 'duplicate', 'invalid',
		'deferred', 'awaiting_customer', 'other',
	);
	private const PRE_CONTACT_CLOSURE_REASONS = array( 'unreachable', 'duplicate', 'invalid', 'deferred', 'awaiting_customer' );
	private const STAGE_TRANSITIONS = array(
		'new' => array( 'lost' ),
		'assigned' => array( 'contacted', 'lost' ),
		'contacted' => array( 'qualified', 'lost' ),
		'qualified' => array( 'quotation', 'lost' ),
		'quotation' => array( 'finance', 'negotiation', 'reserved', 'lost' ),
		'finance' => array( 'negotiation', 'reserved', 'lost' ),
		'negotiation' => array( 'quotation', 'finance', 'reserved', 'lost' ),
		'reserved' => array( 'won', 'lost' ),
		'won' => array(),
		'lost' => array( 'new' ),
	);

	public static function allowed_stage_transitions( string $from ): array {
		return self::STAGE_TRANSITIONS[ sanitize_key( $from ) ] ?? array();
	}

	public static function inventory_options( int $branch_id ): array {
		global $wpdb;
		if ( $branch_id < 1 ) { return array(); }
		return $wpdb->get_results( $wpdb->prepare( "SELECT id,stock_number,brand,model,model_year,status FROM " . Schema::table( 'vehicles' ) . " WHERE branch_id=%d AND status IN ('available','reserved') ORDER BY stock_number LIMIT 100", $branch_id ), ARRAY_A ) ?: array();
	}

	/** Public vehicle choices used by controlled staff intake forms. */
	public static function public_inventory_options( int $branch_id ): array {
		global $wpdb;
		if ( $branch_id < 1 ) { return array(); }
		$vehicles = Schema::table( 'vehicles' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT v.id,v.public_post_id,v.stock_number,v.brand,v.model,v.trim_name,v.exterior_color,v.model_year,v.retail_price,v.status FROM $vehicles v INNER JOIN {$wpdb->posts} p ON p.ID=v.public_post_id AND p.post_type='car' AND p.post_status='publish' WHERE v.branch_id=%d AND v.public_post_id>0 AND v.status IN ('available','reserved') ORDER BY v.brand,v.model,v.model_year DESC,v.trim_name,v.exterior_color,v.stock_number LIMIT 200", $branch_id ), ARRAY_A ) ?: array();
	}

	/** Build the canonical variant identity from the public catalog, never from a title string. */
	private static function variant_identity( int $post_id, string $variant_key = '' ) {
		$variant_key = sanitize_key( $variant_key );
		if ( '' === $variant_key ) { return array( 'key'=>'', 'snapshot'=>'' ); }
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/D', $variant_key ) || ! class_exists( '\\AutoDealership\\Inventory\\VehicleColors' ) ) {
			return new \WP_Error( 'adc_invalid_vehicle_variant', __( 'The selected vehicle option is invalid.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$variant = \AutoDealership\Inventory\VehicleColors::selected( $post_id, $variant_key );
		if ( ! $variant ) {
			return new \WP_Error( 'adc_vehicle_variant_unavailable', __( 'The selected vehicle option is no longer available.', 'auto-dealership-core' ), array( 'status'=>409 ) );
		}
		$snapshot = array(
			'label' => sanitize_text_field( (string) ( $variant['full_name'] ?? '' ) ),
			'brand' => sanitize_text_field( (string) ( $variant['brand'] ?? '' ) ),
			'model' => sanitize_text_field( (string) ( $variant['model'] ?? '' ) ),
			'trim' => sanitize_text_field( (string) ( $variant['trim_name'] ?? '' ) ),
			'year' => absint( $variant['model_year'] ?? 0 ),
			'color' => sanitize_text_field( (string) ( $variant['exterior_color'] ?? '' ) ),
			'interior_color' => sanitize_text_field( (string) ( $variant['interior_color'] ?? '' ) ),
			'listed_price' => absint( $variant['listed_price'] ?? 0 ),
			'public_price' => absint( $variant['public_price'] ?? 0 ),
		);
		return array( 'key'=>$variant_key, 'snapshot'=>wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE ) );
	}

	/** Resolve a concrete stock row to the public variant it represents. */
	private static function vehicle_variant_identity( int $vehicle_id, int $post_id = 0 ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id,public_post_id,brand,model,trim_name,model_year,exterior_color,interior_color,retail_price,branch_id,status FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d LIMIT 1', $vehicle_id ), ARRAY_A );
		if ( ! $row ) { return new \WP_Error( 'adc_vehicle_not_found', __( 'The selected operational vehicle was not found.', 'auto-dealership-core' ), array( 'status'=>404 ) ); }
		$post_id = $post_id > 0 ? $post_id : (int) $row['public_post_id'];
		$identity = array( 'key'=>'', 'snapshot'=>'' );
		if ( $post_id > 0 && class_exists( '\\AutoDealership\\Inventory\\GroupedModelCatalog' ) && class_exists( '\\AutoDealership\\Inventory\\VehicleColors' ) ) {
			$view = \AutoDealership\Inventory\GroupedModelCatalog::view( $post_id );
			$options = $view['catalog_model']['options'] ?? array();
			$matches = array_values( array_filter( $options, static function ( array $option ) use ( $row ): bool {
				return (string) ( $option['model_year'] ?? '' ) === (string) $row['model_year']
					&& trim( (string) ( $option['trim_name'] ?? '' ) ) === trim( (string) $row['trim_name'] )
					&& trim( (string) ( $option['exterior_color'] ?? '' ) ) === trim( (string) $row['exterior_color'] );
			} ) );
			if ( count( $matches ) > 1 ) {
				$priced = array_values( array_filter( $matches, static fn( array $option ): bool => absint( $option['listed_price'] ?? 0 ) === absint( $row['retail_price'] ?? 0 ) ) );
				if ( 1 === count( $priced ) ) { $matches = $priced; }
			}
			if ( 1 === count( $matches ) ) { $identity = self::variant_identity( $post_id, \AutoDealership\Inventory\VehicleColors::option_id( $matches[0] ) ); }
		}
		if ( '' === $identity['snapshot'] ) {
			$identity['snapshot'] = wp_json_encode( array( 'label'=>trim( (string) $row['brand'] . ' ' . (string) $row['model'] ), 'brand'=>(string) $row['brand'], 'model'=>(string) $row['model'], 'trim'=>(string) $row['trim_name'], 'year'=>absint( $row['model_year'] ), 'color'=>(string) $row['exterior_color'], 'interior_color'=>(string) $row['interior_color'], 'listed_price'=>absint( $row['retail_price'] ) ), JSON_UNESCAPED_UNICODE );
		}
		$identity['vehicle_id'] = (int) $row['id'];
		$identity['public_post_id'] = (int) $row['public_post_id'];
		$identity['branch_id'] = (int) $row['branch_id'];
		$identity['status'] = (string) $row['status'];
		return $identity;
	}

	/** Validate one operational vehicle against the canonical public identity. */
	private static function validate_vehicle_reference( int $vehicle_id, int $post_id = 0, string $variant_key = '', int $branch_id = 0, array $statuses = array() ) {
		$identity = self::vehicle_variant_identity( $vehicle_id, $post_id );
		if ( is_wp_error( $identity ) ) { return $identity; }
		if ( $post_id > 0 && (int) $identity['public_post_id'] !== $post_id ) { return new \WP_Error( 'adc_vehicle_identity_mismatch', __( 'The operational vehicle does not match the requested public vehicle.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
		if ( $branch_id > 0 && (int) $identity['branch_id'] !== $branch_id ) { return new \WP_Error( 'adc_vehicle_branch_mismatch', __( 'The operational vehicle does not belong to the opportunity branch.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
		if ( $statuses && ! in_array( (string) $identity['status'], array_map( 'sanitize_key', $statuses ), true ) ) { return new \WP_Error( 'adc_vehicle_unavailable', __( 'The operational vehicle is not available for this operation.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
		$variant_key = sanitize_key( $variant_key );
		if ( $variant_key && ( empty( $identity['key'] ) || ! hash_equals( $variant_key, (string) $identity['key'] ) ) ) { return new \WP_Error( 'adc_vehicle_variant_mismatch', __( 'The operational vehicle does not match the requested vehicle option.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
		return $identity;
	}

	/**
	 * Keep the commercial vehicle on a sale identical to the opportunity vehicle.
	 * A quotation can be linked to an opportunity while still carrying a stale or
	 * manually altered stock row, so the final stage must verify the full identity.
	 */
	private static function vehicle_matches_opportunity( array $lead, int $vehicle_id ): bool {
		$identity = self::validate_vehicle_reference(
			$vehicle_id,
			absint( $lead['requested_car_id'] ?? 0 ),
			(string) ( $lead['requested_variant_key'] ?? '' ),
			absint( $lead['branch_id'] ?? 0 )
		);
		if ( is_wp_error( $identity ) ) { return false; }
		return absint( $lead['requested_vehicle_id'] ?? 0 ) < 1 || absint( $lead['requested_vehicle_id'] ) === $vehicle_id;
	}

	/** Return a stock row only when it matches the opportunity's canonical variant. */
	public static function matching_vehicle_id( int $post_id, string $variant_key = '', int $branch_id = 0, array $statuses = array( 'available' ) ): int {
		global $wpdb;
		if ( $post_id < 1 ) { return 0; }
		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( ! $statuses ) { return 0; }
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql = 'SELECT id FROM ' . Schema::table( 'vehicles' ) . ' WHERE public_post_id=%d AND status IN (' . $placeholders . ')';
		$args = array_merge( array( $post_id ), $statuses );
		if ( $branch_id > 0 ) { $sql .= ' AND branch_id=%d'; $args[] = $branch_id; }
		$rows = $wpdb->get_col( $wpdb->prepare( $sql . ' ORDER BY id ASC', $args ) ) ?: array();
		$variant_key = sanitize_key( $variant_key );
		$matches = array();
		foreach ( $rows as $vehicle_id ) {
			$identity = self::vehicle_variant_identity( (int) $vehicle_id, $post_id );
			if ( ! is_wp_error( $identity ) && ( '' === $variant_key || ( ! empty( $identity['key'] ) && hash_equals( $variant_key, (string) $identity['key'] ) ) ) ) { $matches[] = (int) $vehicle_id; }
		}
		return 1 === count( $matches ) ? $matches[0] : 0;
	}

	/** Return the active branches that contain the requested public model/variant. */
	public static function available_branch_ids( int $post_id, string $variant_key = '', array $statuses = array( 'available' ) ): array {
		global $wpdb;
		if ( $post_id < 1 ) { return array(); }
		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( ! $statuses ) { return array(); }
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,branch_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE public_post_id=%d AND status IN (' . $placeholders . ') ORDER BY id ASC', array_merge( array( $post_id ), $statuses ) ), ARRAY_A ) ?: array();
		$variant_key = sanitize_key( $variant_key );
		$branches = array();
		foreach ( $rows as $row ) {
			$identity = '' === $variant_key ? array( 'key'=>'' ) : self::vehicle_variant_identity( (int) $row['id'], $post_id );
			if ( ! is_wp_error( $identity ) && ( '' === $variant_key || ( ! empty( $identity['key'] ) && hash_equals( $variant_key, (string) $identity['key'] ) ) ) ) { $branches[] = (int) $row['branch_id']; }
		}
		return array_values( array_unique( array_filter( $branches ) ) );
	}

	public static function stage_keys(): array {
		return self::STAGE_TRANSITIONS;
	}

	public static function stage_labels(): array {
		$labels = array();
		foreach ( array_keys( self::STAGE_TRANSITIONS ) as $stage ) {
			$labels[ $stage ] = \AutoDealership\Core\Localization::label( $stage );
		}
		return $labels;
	}

	/** Structured quick choices for each non-terminal CRM transition. */
	public static function transition_forms(): array {
		return array(
			'qualified' => array(
				'title' => __( 'تأهيل الفرصة', 'auto-dealership-core' ),
				'description' => __( 'اختر أقرب وصف لحالة العميل الحالية.', 'auto-dealership-core' ),
				'option_label' => __( 'نتيجة التأهيل', 'auto-dealership-core' ),
				'follow_up' => true,
				'options' => array(
					'interested' => __( 'مهتم وجاد', 'auto-dealership-core' ),
					'needs_comparison' => __( 'يحتاج مقارنة بين الخيارات', 'auto-dealership-core' ),
					'budget_review' => __( 'يحتاج مراجعة الميزانية', 'auto-dealership-core' ),
					'not_ready' => __( 'غير جاهز حاليًا', 'auto-dealership-core' ),
				),
			),
			'quotation' => array(
				'title' => __( 'متابعة عرض السعر', 'auto-dealership-core' ),
				'description' => __( 'حدد حالة عرض السعر قبل نقل الفرصة.', 'auto-dealership-core' ),
				'option_label' => __( 'حالة العرض', 'auto-dealership-core' ),
				'follow_up' => true,
				'options' => array(
					'quote_requested' => __( 'تم طلب عرض السعر', 'auto-dealership-core' ),
					'quote_sent' => __( 'تم إرسال عرض السعر', 'auto-dealership-core' ),
					'quote_review' => __( 'العميل يراجع العرض', 'auto-dealership-core' ),
				),
			),
			'finance' => array(
				'title' => __( 'متابعة التمويل', 'auto-dealership-core' ),
				'description' => __( 'حدد حالة طلب التمويل أو المستندات المطلوبة.', 'auto-dealership-core' ),
				'option_label' => __( 'حالة التمويل', 'auto-dealership-core' ),
				'follow_up' => true,
				'options' => array(
					'finance_requested' => __( 'تم تقديم طلب التمويل', 'auto-dealership-core' ),
					'finance_documents' => __( 'بانتظار المستندات', 'auto-dealership-core' ),
					'finance_preapproved' => __( 'قبول مبدئي', 'auto-dealership-core' ),
					'finance_rejected' => __( 'تم رفض التمويل', 'auto-dealership-core' ),
				),
			),
			'negotiation' => array(
				'title' => __( 'متابعة التفاوض', 'auto-dealership-core' ),
				'description' => __( 'سجل نتيجة التفاوض والخطوة التالية.', 'auto-dealership-core' ),
				'option_label' => __( 'نتيجة التفاوض', 'auto-dealership-core' ),
				'follow_up' => true,
				'options' => array(
					'offer_sent' => __( 'تم إرسال العرض النهائي', 'auto-dealership-core' ),
					'price_objection' => __( 'اعتراض على السعر', 'auto-dealership-core' ),
					'awaiting_decision' => __( 'بانتظار قرار العميل', 'auto-dealership-core' ),
					'terms_agreed' => __( 'تم الاتفاق على الشروط', 'auto-dealership-core' ),
				),
			),
			'reserved' => array(
				'title' => __( 'متابعة الحجز', 'auto-dealership-core' ),
				'description' => __( 'حدد حالة الحجز والعربون المسجل.', 'auto-dealership-core' ),
				'option_label' => __( 'حالة الحجز', 'auto-dealership-core' ),
				'follow_up' => true,
				'options' => array(
					'reservation_requested' => __( 'تم طلب الحجز', 'auto-dealership-core' ),
					'deposit_pending' => __( 'العربون بانتظار التحقق', 'auto-dealership-core' ),
					'deposit_received' => __( 'تم استلام العربون', 'auto-dealership-core' ),
				),
			),
		);
	}

	public static function revision( int $lead_id ): int {
		global $wpdb;
		if ( $lead_id < 1 ) { return 0; }
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT revision FROM ' . Schema::table( 'leads' ) . ' WHERE id=%d LIMIT 1', $lead_id ) );
	}

	/** Canonical server-side policy consumed by every CRM entry point. */
	public static function transition_policy(): array {
		return array(
			'transitions' => self::STAGE_TRANSITIONS,
			'closure_reasons' => array_keys( self::closure_reason_options() ),
			'pre_contact_closure_reasons' => self::PRE_CONTACT_CLOSURE_REASONS,
			'requires_first_contact' => array( 'contacted', 'qualified', 'quotation', 'finance', 'negotiation', 'reserved', 'won' ),
			'requires_vehicle' => array( 'quotation', 'reserved', 'won' ),
		);
	}

	public static function opportunity_types(): array {
		return array(
			'general_inquiry' => __( 'استفسار عام', 'auto-dealership-core' ),
			'sales_opportunity' => __( 'فرصة بيع مرتبطة بسيارة', 'auto-dealership-core' ),
		);
	}

	public static function work_types(): array {
		return array(
			'service_request' => __( 'طلب خدمة عملاء', 'auto-dealership-core' ),
			'sales_opportunity' => __( 'فرصة بيع مرتبطة بسيارة', 'auto-dealership-core' ),
		);
	}

	public static function service_statuses(): array {
		return array(
			'new' => __( 'جديد', 'auto-dealership-core' ),
			'assigned' => __( 'مسند', 'auto-dealership-core' ),
			'in_progress' => __( 'قيد المعالجة', 'auto-dealership-core' ),
			'waiting_customer' => __( 'بانتظار العميل', 'auto-dealership-core' ),
			'needs_vehicle' => __( 'يحتاج تحديد سيارة', 'auto-dealership-core' ),
			'converted' => __( 'حوّل إلى فرصة بيع', 'auto-dealership-core' ),
			'resolved' => __( 'تمت المعالجة', 'auto-dealership-core' ),
			'closed' => __( 'مغلق', 'auto-dealership-core' ),
		);
	}

	public static function can_view_sales_opportunities(): bool {
		return current_user_can( 'adc_view_sales_opportunities' ) || current_user_can( 'manage_options' );
	}

	public static function can_view_customer_requests(): bool {
		return current_user_can( 'adc_view_customer_requests' ) || current_user_can( 'manage_options' );
	}

	public static function list_customer_requests( int $page = 1, int $per_page = 25, array $filters = array() ): array {
		if ( ! self::can_view_customer_requests() ) { return array(); }
		$filters['work_type'] = 'service_request';
		$rows = self::list_for_current_user( $page, $per_page, $filters );
		if ( ! $rows ) { return array(); }
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', array_column( $rows, 'id' ) ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$extra = $wpdb->get_results( $wpdb->prepare( 'SELECT id,service_status,parent_lead_id,converted_opportunity_id FROM ' . Schema::table( 'leads' ) . " WHERE id IN ($placeholders)", $ids ), ARRAY_A ) ?: array();
		$by_id = array(); foreach ( $extra as $item ) { $by_id[(int) $item['id']] = $item; }
		foreach ( $rows as &$row ) { $row = array_merge( $row, $by_id[(int) $row['id']] ?? array( 'service_status'=>'new', 'parent_lead_id'=>0, 'converted_opportunity_id'=>0 ) ); }
		unset( $row );
		return $rows;
	}

	public static function count_customer_requests( array $filters = array() ): int {
		return self::can_view_customer_requests() ? self::count_for_current_user( array_merge( $filters, array( 'work_type'=>'service_request' ) ) ) : 0;
	}

	public static function closure_reason_options(): array {
		return array(
			'competitor_price' => __( 'السعر لدى منافس', 'auto-dealership-core' ),
			'competitor_product' => __( 'منتج أو عرض لدى منافس', 'auto-dealership-core' ),
			'customer_declined' => __( 'رفض العميل المتابعة', 'auto-dealership-core' ),
			'financing_rejected' => __( 'رفض التمويل', 'auto-dealership-core' ),
			'vehicle_unavailable' => __( 'السيارة غير متاحة', 'auto-dealership-core' ),
			'not_serious' => __( 'العميل غير جاد', 'auto-dealership-core' ),
			'unreachable' => __( 'تعذر الوصول إلى العميل', 'auto-dealership-core' ),
			'duplicate' => __( 'فرصة مكررة', 'auto-dealership-core' ),
			'invalid' => __( 'بيانات أو طلب غير صالح', 'auto-dealership-core' ),
			'deferred' => __( 'مؤجلة لإعادة التواصل', 'auto-dealership-core' ),
			'awaiting_customer' => __( 'بانتظار رد العميل', 'auto-dealership-core' ),
			'other' => __( 'سبب آخر', 'auto-dealership-core' ),
		);
	}

	public static function normalize_closure_reason( string $reason ): string {
		$reason = sanitize_key( $reason );
		return in_array( $reason, self::CLOSURE_REASONS, true ) ? $reason : '';
	}

	public static function is_open_outcome( string $outcome ): bool {
		return 'open' === sanitize_key( $outcome );
	}

	/** Converts browser-local site time or an already canonical UTC value to UTC. */
	private static function input_datetime_to_utc( string $value, bool $future = false ) {
		$value = sanitize_text_field( $value );
		if ( '' === $value ) { return null; }
		$format = false !== strpos( $value, 'T' ) ? '!Y-m-d\\TH:i' : '!Y-m-d H:i:s';
		$zone = false !== strpos( $value, 'T' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$date = \DateTimeImmutable::createFromFormat( $format, $value, $zone );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) || $date->format( false !== strpos( $value, 'T' ) ? 'Y-m-d\\TH:i' : 'Y-m-d H:i:s' ) !== $value ) { return false; }
		$timestamp = $date->getTimestamp();
		if ( $future ? $timestamp <= time() : $timestamp > time() ) { return false; }
		return $timestamp;
	}

	/** Sales employees see new unassigned leads from every branch, and their own leads inside their branches. */
	private static function is_sales_only_viewer(): bool {
		return ( current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_create_own_sales_leads' ) ) && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' );
	}

	/** Whether the current account may open its own created/owned opportunities. */
	public static function can_view_current_user(): bool {
		return current_user_can( 'adc_view_own_leads' )
			|| current_user_can( 'adc_create_own_sales_leads' )
			|| current_user_can( 'adc_create_marketing_leads' )
			|| current_user_can( 'adc_view_marketing_leads' )
			|| current_user_can( 'adc_view_branch_leads' )
			|| current_user_can( 'adc_view_customer_requests' )
			|| current_user_can( 'manage_options' );
	}

	/** Uses the affiliate's cross-branch self-only scope when appropriate. */
	private static function lead_branch_predicate( string $column ): array {
		return BranchScope::is_affiliate_self_viewer()
			? BranchScope::affiliate_predicate( $column )
			: BranchScope::predicate( $column );
	}

	private static function append_marketing_visibility_scope( string &$scope, array &$args ): void {
		if ( self::is_sales_only_viewer() ) {
			$scope = "((($scope) AND (l.owner_user_id=%d OR l.created_by=%d)) OR (l.owner_user_id=0 AND l.stage='new'))";
			$args[] = get_current_user_id();
			$args[] = get_current_user_id();
			return;
		}
		if ( BranchScope::is_affiliate_self_viewer() ) {
			$scope .= ' AND (l.created_by=%d OR l.affiliate_user_id=%d)';
			$args[] = get_current_user_id();
			$args[] = get_current_user_id();
			return;
		}
		if ( ! current_user_can( 'adc_view_marketing_leads' ) || current_user_can( 'adc_view_branch_leads' ) || current_user_can( 'manage_options' ) ) { return; }
		if ( current_user_can( 'adc_view_marketing_team_leads' ) ) {
			$scope .= ' AND l.created_by>0';
			return;
		}
		$scope .= ' AND l.created_by=%d';
		$args[] = get_current_user_id();
	}

	public static function create_marketing( array $input, array $campaign ) {
		if ( ! current_user_can( 'adc_create_marketing_leads' ) ) {
			return new \WP_Error( 'adc_marketing_lead_forbidden', __( 'لا تملك صلاحية إنشاء فرص تسويقية.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		if ( empty( $input['consent_marketing'] ) ) {
			return new \WP_Error( 'adc_consent_required', __( 'موافقة التواصل مطلوبة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$vehicle_id = absint( $input['vehicle_id'] ?? 0 );
		if ( $vehicle_id ) {
			global $wpdb;
			$vehicle = $wpdb->get_row( $wpdb->prepare( 'SELECT id,branch_id,status,public_post_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d LIMIT 1', $vehicle_id ), ARRAY_A );
			if ( ! $vehicle || empty( $vehicle['public_post_id'] ) || ! in_array( (string) $vehicle['status'], array( 'available', 'reserved' ), true ) || ( ! empty( $input['branch_id'] ) && (int) $input['branch_id'] !== (int) $vehicle['branch_id'] ) ) {
				return new \WP_Error( 'adc_invalid_marketing_vehicle', 'يجب اختيار سيارة منشورة ومتاحة من نفس الفرع.', array( 'status'=>400 ) );
			}
			$input['car_id'] = (int) $vehicle['public_post_id'];
			$input['requested_vehicle_id'] = $vehicle_id;
			$vehicle_identity = self::vehicle_variant_identity( $vehicle_id, (int) $vehicle['public_post_id'] );
			if ( ! is_wp_error( $vehicle_identity ) ) {
				if ( ! empty( $vehicle_identity['key'] ) ) { $input['vehicle_option'] = $vehicle_identity['key']; }
				$input['requested_variant_snapshot'] = $vehicle_identity['snapshot'];
			}
		}
		$campaign = array(
			'source'=>sanitize_key( (string) ( $campaign['source'] ?? '' ) ),
			'campaign'=>sanitize_text_field( (string) ( $campaign['campaign'] ?? '' ) ),
			'platform'=>sanitize_text_field( (string) ( $campaign['platform'] ?? '' ) ),
			'ad_url'=>esc_url_raw( (string) ( $campaign['ad_url'] ?? '' ) ),
			'staff_id'=>absint( $campaign['staff_id'] ?? 0 ),
		);
		$notes = trim( implode( "\n", array_filter( array(
			'Marketing campaign: ' . $campaign['campaign'],
			'Platform: ' . $campaign['platform'],
			'Source: ' . $campaign['source'],
			$campaign['ad_url'] ? 'Ad URL: ' . $campaign['ad_url'] : '',
			sanitize_textarea_field( (string) ( $campaign['notes'] ?? '' ) ),
		) ) ) );
		$input['request_kind'] = 'marketing';
		$input['opportunity_type'] = $vehicle_id ? 'sales_opportunity' : 'general_inquiry';
		return self::create_public( $input, null, $notes, '', $campaign );
	}

	/** Creates a lead owned directly by the sales employee who entered it. */
	public static function create_sales( array $input ) {
		if ( ! current_user_can( 'adc_create_own_sales_leads' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'adc_sales_lead_forbidden', __( 'لا تملك صلاحية إنشاء فرص مبيعات مباشرة.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return new \WP_Error( 'adc_sales_lead_forbidden', __( 'يجب تسجيل الدخول لإنشاء فرصة مبيعات مباشرة.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$branch_id = absint( $input['branch_id'] ?? 0 );
		if ( ! current_user_can( 'manage_options' ) ) {
			$assigned = array_values( array_filter( array_map( 'absint', (array) BranchScope::assigned_branches( $user_id ) ), static fn( int $id ): bool => BranchScope::is_active( $id ) ) );
			if ( ! $assigned ) { $branch_id = 0; }
			elseif ( ! in_array( $branch_id, $assigned, true ) ) { $branch_id = 1 === count( $assigned ) ? (int) $assigned[0] : 0; }
		}
		if ( $branch_id < 1 || ! BranchScope::is_active( $branch_id ) || ( ! current_user_can( 'manage_options' ) && ! BranchScope::allows( $branch_id, $user_id ) ) ) {
			return new \WP_Error( 'adc_sales_branch_required', __( 'يجب أن يكون لك فرع نشط لإنشاء الفرصة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$source = sanitize_key( (string) ( $input['source'] ?? 'other' ) );
		if ( ! in_array( $source, self::SOURCES, true ) || 'marketing' === $source ) { $source = 'other'; }
		$opportunity_type = sanitize_key( (string) ( $input['opportunity_type'] ?? 'general_inquiry' ) );
		if ( ! in_array( $opportunity_type, self::OPPORTUNITY_TYPES, true ) ) { $opportunity_type = 'general_inquiry'; }
		if ( 'sales_opportunity' !== $opportunity_type ) {
			return new \WP_Error( 'adc_general_request_service_queue', __( 'الطلبات العامة تُدار من خدمة العملاء. اختر سيارة لإنشاء فرصة بيع مرتبطة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$car_id = absint( $input['car_id'] ?? 0 );
		$requested_vehicle_id = absint( $input['vehicle_id'] ?? $input['requested_vehicle_id'] ?? 0 );
		if ( 'sales_opportunity' === $opportunity_type && ! $car_id ) {
			return new \WP_Error( 'adc_sales_vehicle_required', __( 'اختر السيارة قبل إنشاء فرصة بيع.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		if ( $car_id ) {
			global $wpdb;
			if ( ! \AutoDealership\Inventory\PublicCatalog::is_post_publicly_eligible( $car_id ) ) {
				return new \WP_Error( 'adc_sales_vehicle_unavailable', __( 'السيارة المحددة غير منشورة أو غير متاحة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
			}
			$vehicles = $wpdb->get_results( $wpdb->prepare( 'SELECT id,branch_id,status FROM ' . Schema::table( 'vehicles' ) . ' WHERE public_post_id=%d AND branch_id=%d AND status IN (\'available\',\'reserved\') ORDER BY id ASC', $car_id, $branch_id ), ARRAY_A ) ?: array();
			if ( $requested_vehicle_id < 1 && 1 === count( $vehicles ) ) { $requested_vehicle_id = (int) $vehicles[0]['id']; }
			if ( $requested_vehicle_id > 0 && ! in_array( $requested_vehicle_id, array_map( 'absint', array_column( $vehicles, 'id' ) ), true ) ) {
				return new \WP_Error( 'adc_sales_vehicle_unavailable', __( 'The selected operational vehicle is not available in the selected branch.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
			if ( ! $vehicles || ( $requested_vehicle_id < 1 && count( $vehicles ) > 1 ) ) {
				return new \WP_Error( 'adc_sales_vehicle_unavailable', __( 'السيارة يجب أن تكون منشورة ومتاحة في فرعك.', 'auto-dealership-core' ), array( 'status'=>400 ) );
			}
		}
		if ( empty( $input['consent_marketing'] ) ) {
			return new \WP_Error( 'adc_consent_required', __( 'موافقة العميل على التواصل مطلوبة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$input['branch_id'] = $branch_id;
		$input['source'] = $source;
		$input['car_id'] = $car_id;
		$input['requested_vehicle_id'] = $requested_vehicle_id;
		if ( $requested_vehicle_id > 0 ) {
			$identity = self::vehicle_variant_identity( $requested_vehicle_id, $car_id );
			if ( ! is_wp_error( $identity ) ) {
				if ( ! empty( $identity['key'] ) ) { $input['vehicle_option'] = $identity['key']; }
				$input['requested_variant_snapshot'] = $identity['snapshot'];
			}
		}
		$input['request_kind'] = 'sales_manual';
		$input['opportunity_type'] = $opportunity_type;
		$input['direct_owner_user_id'] = $user_id;
		$input['public_intake'] = true;
		return self::create_public( $input, null, sanitize_textarea_field( (string) ( $input['notes'] ?? '' ) ), '', array() );
	}

	/** Converts one service request into one linked vehicle opportunity. */
	public static function convert_customer_request( int $request_id, int $car_public_id, string $notes = '', int $requested_vehicle_id = 0 ) {
		global $wpdb;
		if ( ! current_user_can( 'adc_convert_customer_requests' ) && ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'adc_customer_request_forbidden', __( 'لا تملك صلاحية تحويل طلب خدمة إلى فرصة بيع.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$car_public_id = absint( $car_public_id );
		if ( $request_id < 1 || $car_public_id < 1 || ! \AutoDealership\Inventory\PublicCatalog::is_post_publicly_eligible( $car_public_id ) ) { return new \WP_Error( 'adc_conversion_vehicle_required', __( 'اختر سيارة منشورة ومتاحة قبل إنشاء فرصة البيع.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		if ( ! Transaction::begin() ) { return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء عملية التحويل.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		$lead_table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $lead_table WHERE id=%d FOR UPDATE", $request_id ), ARRAY_A );
		if ( ! $lead || 'service_request' !== (string) $lead['work_type'] || (int) $lead['converted_opportunity_id'] > 0 || ( ! current_user_can( 'manage_options' ) && ! BranchScope::allows( (int) $lead['branch_id'] ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_customer_request_not_found', __( 'طلب الخدمة غير موجود أو خارج نطاق صلاحيتك أو تم تحويله سابقًا.', 'auto-dealership-core' ), array( 'status'=>404 ) );
		}
		$vehicle_table = Schema::table( 'vehicles' );
		$vehicle = null;
		if ( $requested_vehicle_id > 0 ) {
			$vehicle = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,status,public_post_id FROM $vehicle_table WHERE id=%d AND public_post_id=%d AND status IN ('available','reserved') LIMIT 1 FOR UPDATE", $requested_vehicle_id, $car_public_id ), ARRAY_A );
		} else {
			$candidates = $wpdb->get_results( $wpdb->prepare( "SELECT id,branch_id,status,public_post_id FROM $vehicle_table WHERE public_post_id=%d AND status IN ('available','reserved') ORDER BY id ASC FOR UPDATE", $car_public_id ), ARRAY_A ) ?: array();
			$candidates = array_values( array_filter( $candidates, static function ( array $candidate ) use ( $lead ): bool {
				return (int) $lead['branch_id'] < 1 || (int) $lead['branch_id'] === (int) $candidate['branch_id'];
			} ) );
			if ( count( $candidates ) > 1 ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_conversion_vehicle_selection_required', __( 'Select the exact operational vehicle before converting this request.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
			$vehicle = $candidates[0] ?? null;
		}
		if ( ! $vehicle || ! in_array( (string) $vehicle['status'], array( 'available', 'reserved' ), true ) || ( (int) $lead['branch_id'] > 0 && (int) $lead['branch_id'] !== (int) $vehicle['branch_id'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_conversion_vehicle_unavailable', __( 'السيارة غير متاحة في فرع طلب الخدمة.', 'auto-dealership-core' ), array( 'status'=>409 ) );
		}
		$now = current_time( 'mysql', true );
		$branch_id = (int) $vehicle['branch_id'];
		$vehicle_identity = self::vehicle_variant_identity( (int) $vehicle['id'], $car_public_id );
		$variant_key = ! is_wp_error( $vehicle_identity ) ? (string) ( $vehicle_identity['key'] ?? '' ) : '';
		$variant_snapshot = ! is_wp_error( $vehicle_identity ) ? (string) ( $vehicle_identity['snapshot'] ?? '' ) : '';
		$opportunity = array(
			'customer_id'=>(int) $lead['customer_id'], 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'source'=>(string) $lead['source'],
			'campaign'=>(string) $lead['campaign'], 'platform'=>(string) $lead['platform'], 'ad_url'=>(string) $lead['ad_url'],
			'intake_type'=>'purchase', 'opportunity_type'=>'sales_opportunity', 'work_type'=>'sales_opportunity', 'service_status'=>'new',
			'requested_car_id'=>$car_public_id, 'requested_variant_key'=>$variant_key ?: (string) ( $lead['requested_variant_key'] ?? '' ), 'requested_variant_snapshot'=>$variant_snapshot ?: (string) ( $lead['requested_variant_snapshot'] ?? '' ), 'requested_vehicle_id'=>(int) $vehicle['id'], 'final_vehicle_id'=>0, 'vehicle_change_reason'=>'', 'vehicle_changed_by'=>0, 'vehicle_changed_at'=>null,
			'revision'=>1, 'external_id'=>'', 'utm_source'=>(string) $lead['utm_source'], 'utm_medium'=>(string) $lead['utm_medium'], 'utm_content'=>(string) $lead['utm_content'],
			'landing_page'=>(string) $lead['landing_page'], 'referrer_url'=>(string) $lead['referrer_url'], 'consent_marketing'=>(int) $lead['consent_marketing'],
			'created_by'=>(int) $lead['created_by'], 'referred_at'=>$lead['referred_at'], 'affiliate_link_id'=>(int) $lead['affiliate_link_id'], 'affiliate_click_id'=>(int) $lead['affiliate_click_id'],
			'affiliate_user_id'=>(int) $lead['affiliate_user_id'], 'affiliate_asset_type'=>(string) $lead['affiliate_asset_type'], 'affiliate_asset_id'=>(int) $lead['affiliate_asset_id'],
			'stage'=>'new', 'outcome'=>'open', 'closure_reason_code'=>'', 'closed_stage'=>'', 'reopen_count'=>0, 'lost_reason'=>'', 'lost_competitor'=>'', 'lost_comparative_price'=>0,
			'next_action_at'=>null, 'claimed_at'=>null, 'first_contact_at'=>null, 'first_contact_activity_id'=>null, 'closed_at'=>null, 'archived_at'=>null, 'sale_amount'=>0,
			'priority'=>(string) $lead['priority'], 'legacy_request_type'=>null, 'legacy_request_id'=>null, 'parent_lead_id'=>$request_id, 'converted_opportunity_id'=>0, 'converted_at'=>null, 'converted_by'=>0,
			'public_request_key'=>null, 'public_payload_hash'=>null, 'created_at'=>$now, 'updated_at'=>$now,
		);
		$formats = array();
		foreach ( array_keys( $opportunity ) as $field ) { $formats[] = in_array( $field, array( 'customer_id','branch_id','owner_user_id','requested_car_id','requested_vehicle_id','final_vehicle_id','vehicle_changed_by','revision','consent_marketing','created_by','affiliate_link_id','affiliate_click_id','affiliate_user_id','affiliate_asset_id','reopen_count','lost_comparative_price','sale_amount','parent_lead_id','converted_opportunity_id','converted_by' ), true ) ? '%d' : '%s'; }
		if ( false === $wpdb->insert( $lead_table, $opportunity, $formats ) ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_conversion_failed', __( 'تعذر إنشاء فرصة البيع المرتبطة.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		$opportunity_id = (int) $wpdb->insert_id;
		$history = self::record_stage_transition( $opportunity_id, $branch_id, 0, get_current_user_id(), '', 'new', $now );
		$conversion_note = trim( sanitize_textarea_field( $notes ) );
		$conversion_note = trim( 'Converted from customer service request #' . $request_id . ( $conversion_note ? "\n" . $conversion_note : '' ) );
		$old_activity = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$request_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'conversion', 'notes'=>$conversion_note, 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) );
		$new_activity = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$opportunity_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'conversion', 'notes'=>'Created from customer service request #' . $request_id, 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $lead_table SET service_status='converted',converted_opportunity_id=%d,converted_at=%s,converted_by=%d,revision=revision+1,updated_at=%s WHERE id=%d AND work_type='service_request' AND converted_opportunity_id=0", $opportunity_id, $now, get_current_user_id(), $now, $request_id ) );
		if ( 1 !== $updated || ! $history || false === $old_activity || false === $new_activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.customer_request_converted', 'lead', $request_id, 'Customer service request converted to vehicle opportunity', array( 'work_type'=>'service_request' ), array( 'work_type'=>'service_request', 'converted_opportunity_id'=>$opportunity_id, 'vehicle_post_id'=>$car_public_id ) ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_conversion_failed', __( 'تعذر إكمال تحويل الطلب بأمان.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		return array( 'request_id'=>$request_id, 'opportunity_id'=>$opportunity_id, 'vehicle_id'=>(int) $vehicle['id'], 'status'=>'converted' );
	}

	/** Updates the service queue without reusing sales stages. */
	public static function update_customer_request_status( int $request_id, string $status, string $notes = '' ) {
		global $wpdb;
		if ( ! current_user_can( 'adc_manage_customer_requests' ) && ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'adc_customer_request_forbidden', __( 'لا تملك صلاحية إدارة طلبات خدمة العملاء.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$status = sanitize_key( $status );
		if ( ! in_array( $status, self::SERVICE_STATUSES, true ) || 'converted' === $status ) { return new \WP_Error( 'adc_invalid_customer_request_status', __( 'حالة طلب الخدمة غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		if ( ! Transaction::begin() ) { return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء عملية تحديث الطلب.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		$table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,work_type,service_status,converted_opportunity_id,revision FROM $table WHERE id=%d FOR UPDATE", $request_id ), ARRAY_A );
		if ( ! $lead || 'service_request' !== (string) $lead['work_type'] || (int) $lead['converted_opportunity_id'] > 0 || ( ! current_user_can( 'manage_options' ) && ! BranchScope::allows( (int) $lead['branch_id'] ) ) ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_customer_request_not_found', __( 'طلب الخدمة غير موجود أو خارج نطاق صلاحيتك.', 'auto-dealership-core' ), array( 'status'=>404 ) ); }
		$now = current_time( 'mysql', true );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET service_status=%s,revision=revision+1,updated_at=%s WHERE id=%d AND revision=%d", $status, $now, $request_id, (int) $lead['revision'] ) );
		$activity = $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$request_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'service_status', 'notes'=>trim( $status . ( $notes ? ': ' . sanitize_textarea_field( $notes ) : '' ) ), 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
		if ( 1 !== $updated || false === $activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.customer_request_status_changed', 'lead', $request_id, 'Customer service status changed', array( 'service_status'=>$lead['service_status'] ), array( 'service_status'=>$status ) ) ) ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_customer_request_update_failed', __( 'تعذر حفظ حالة طلب الخدمة.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		return array( 'id'=>$request_id, 'service_status'=>$status, 'revision'=>(int) $lead['revision'] + 1 );
	}

	/** Assigns a general customer request to a customer-service staff member. */
	public static function assign_customer_request( int $request_id, int $staff_id, string $reason = '' ) {
		global $wpdb;
		if ( ! current_user_can( 'adc_manage_customer_requests' ) && ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'adc_customer_request_forbidden', __( 'لا تملك صلاحية إسناد طلبات خدمة العملاء.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$staff = get_userdata( $staff_id );
		$reason = sanitize_textarea_field( $reason );
		if ( ! $staff || ! in_array( 'dealership_customer_service', (array) $staff->roles, true ) ) { return new \WP_Error( 'adc_invalid_customer_service_assignment', __( 'يجب إسناد الطلب إلى موظف خدمة عملاء صالح.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		if ( ! Transaction::begin() ) { return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		$table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage,service_status,revision,work_type FROM $table WHERE id=%d FOR UPDATE", $request_id ), ARRAY_A );
		$staff_branch = BranchScope::assigned_branch( $staff_id );
		if ( ! $lead || 'service_request' !== (string) $lead['work_type'] || ( ! current_user_can( 'manage_options' ) && ! BranchScope::allows( (int) $lead['branch_id'] ) ) || ! $staff_branch || $staff_branch !== (int) $lead['branch_id'] || ( (int) $lead['owner_user_id'] > 0 && (int) $lead['owner_user_id'] !== $staff_id && '' === $reason ) || (int) $lead['owner_user_id'] === $staff_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_invalid_customer_service_assignment', __( 'الموظف أو فرع طلب الخدمة غير صالح للإسناد.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		$now = current_time( 'mysql', true );
		$updated = $wpdb->update( $table, array( 'owner_user_id'=>$staff_id, 'stage'=>'assigned', 'service_status'=>'assigned', 'claimed_at'=>$now, 'revision'=>(int) $lead['revision'] + 1, 'updated_at'=>$now ), array( 'id'=>$request_id, 'revision'=>(int) $lead['revision'] ), array( '%d','%s','%s','%s','%d','%s' ), array( '%d','%d' ) );
		$history = 1 === $updated && ( 'assigned' === $lead['stage'] || self::record_stage_transition( $request_id, (int) $lead['branch_id'], $staff_id, get_current_user_id(), (string) $lead['stage'], 'assigned', $now ) );
		$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$request_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'assignment', 'notes'=>$reason ?: 'Customer service assignment', 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
		if ( 1 !== $updated || ! $history || 1 !== $activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.customer_request_assigned', 'lead', $request_id, $reason, array( 'owner_user_id'=>(int) $lead['owner_user_id'], 'service_status'=>(string) $lead['service_status'] ), array( 'owner_user_id'=>$staff_id, 'service_status'=>'assigned' ) ) ) ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_customer_request_assignment_failed', __( 'تعذر حفظ إسناد طلب الخدمة.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		return array( 'id'=>$request_id, 'owner_user_id'=>$staff_id, 'stage'=>'assigned', 'service_status'=>'assigned', 'revision'=>(int) $lead['revision'] + 1 );
	}

	private static function record_stage_transition( int $lead_id, int $branch_id, int $owner_user_id, int $actor_user_id, string $from, string $to, string $changed_at ): bool {
		global $wpdb;
		$table = Schema::table( 'lead_stage_history' );
		$previous_at = $wpdb->get_var( $wpdb->prepare( "SELECT changed_at FROM $table WHERE lead_id=%d ORDER BY changed_at DESC,id DESC LIMIT 1", $lead_id ) );
		if ( $wpdb->last_error ) { return false; }
		$duration = null;
		if ( null !== $previous_at ) {
			$previous_timestamp = strtotime( $previous_at . ' UTC' );
			$changed_timestamp = strtotime( $changed_at . ' UTC' );
			if ( false === $previous_timestamp || false === $changed_timestamp ) { return false; }
			$duration = max( 0, $changed_timestamp - $previous_timestamp );
		}
		return 1 === $wpdb->insert(
			$table,
			array( 'lead_id'=>$lead_id, 'branch_id'=>$branch_id, 'owner_user_id'=>$owner_user_id, 'actor_user_id'=>$actor_user_id, 'from_stage'=>$from, 'to_stage'=>$to, 'duration_seconds'=>$duration, 'changed_at'=>$changed_at ),
			array( '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s' )
		);
	}

	/** Atomically claims an unassigned lead for the current sales employee. */
	public static function claim( int $lead_id ) {
		global $wpdb;
		if ( ! current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_view_marketing_leads' ) ) { return new \WP_Error( 'adc_claim_forbidden', __( 'لا تملك صلاحية استلام الفرص.', 'auto-dealership-core' ), array( 'status' => 403 ) ); }
		if ( 'manual' !== self::assignment_mode() ) { return new \WP_Error( 'adc_claim_disabled', __( 'الاستلام الذاتي غير مفعّل؛ تُسند الفرص عبر مدير المبيعات أو التوزيع الآلي.', 'auto-dealership-core' ), array( 'status' => 403 ) ); }
		$daily_cap = self::daily_cap();
		if ( $daily_cap > 0 && self::leads_received_today( get_current_user_id() ) >= $daily_cap ) { return new \WP_Error( 'adc_daily_cap_reached', __( 'بلغت الحد اليومي للفرص الجديدة.', 'auto-dealership-core' ), array( 'status' => 429 ) ); }
		$user_id = get_current_user_id();
		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'dealership_sales', (array) $user->roles, true ) ) { return new \WP_Error( 'adc_claim_forbidden', __( 'يجب أن يكون المستخدم موظف مبيعات نشطًا لاستلام الفرص.', 'auto-dealership-core' ), array( 'status' => 403 ) ); }
		$claim_branch = 0;
		foreach ( BranchScope::assigned_branches( $user_id ) as $candidate_branch ) {
			if ( BranchScope::is_active( $candidate_branch ) ) { $claim_branch = $candidate_branch; break; }
		}
		if ( $claim_branch < 1 ) { return new \WP_Error( 'adc_claim_forbidden', __( 'لا يوجد فرع نشط مرتبط بحسابك لاستلام الفرص.', 'auto-dealership-core' ), array( 'status' => 403 ) ); }
		$table = Schema::table( 'leads' );
		if ( ! Transaction::begin() ) { return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) ); }
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage FROM $table WHERE id=%d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( ! $lead || 'new' !== $lead['stage'] || 0 !== (int) $lead['owner_user_id'] ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_claim_unavailable', __( 'الفرصة لم تعد متاحة للاستلام.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		$now = current_time( 'mysql', true );
		// New leads are open to every branch; the claim moves the lead into the claiming employee's branch.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET owner_user_id=%d,branch_id=%d,stage='assigned',claimed_at=%s,updated_at=%s WHERE id=%d AND branch_id=%d AND owner_user_id=0 AND stage='new'", $user_id, $claim_branch, $now, $now, $lead_id, (int) $lead['branch_id'] ) );
		$history = 1 === $updated && self::record_stage_transition( $lead_id, $claim_branch, $user_id, $user_id, 'new', 'assigned', $now );
		$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$lead_id, 'actor_user_id'=>$user_id, 'type'=>'assignment', 'notes'=>'Claimed from shared branch queue', 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
		if ( 1 !== $updated || ! $history || 1 !== $activity ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_claim_failed', __( 'تعذر حفظ استلام الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( ! Transaction::commit( static fn() => AuditLog::record( 'lead.claimed', 'lead', $lead_id, 'Sales employee claimed lead', array( 'stage'=>'new','owner_user_id'=>0 ), array( 'stage'=>'assigned','owner_user_id'=>$user_id ) ) ) ) { return new \WP_Error( 'adc_claim_audit_failed', __( 'تعذر توثيق استلام الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) ); }
		return array( 'id'=>$lead_id, 'stage'=>'assigned', 'owner_user_id'=>$user_id, 'claimed_at'=>$now );
	}

	/** Releases claims with no recorded first contact after the configured window. */
	public static function release_stale_claims(): int {
		global $wpdb;
		$minutes = max( 5, min( 1440, absint( get_option( 'adc_lead_claim_timeout_minutes', 30 ) ) ) );
		$table = Schema::table( 'leads' ); $cutoff = gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM $table WHERE stage='assigned' AND claimed_at IS NOT NULL AND claimed_at<=%s AND first_contact_at IS NULL ORDER BY claimed_at ASC LIMIT 100", $cutoff ), ARRAY_A );
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: stale lead claim scan failed: ' . $wpdb->last_error );
			return 0;
		}
		$rows = $rows ?: array();
		$released = 0;
		foreach ( $rows as $row ) {
			if ( ! Transaction::begin() ) {
				error_log( 'Auto Dealership Core: unable to start stale lead claim transaction.' );
				break;
			}
			$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage,claimed_at,first_contact_at FROM $table WHERE id=%d FOR UPDATE", (int) $row['id'] ), ARRAY_A );
			if ( ! $lead || 'assigned' !== $lead['stage'] || empty( $lead['claimed_at'] ) || $lead['claimed_at'] > $cutoff || null !== $lead['first_contact_at'] ) {
				$wpdb->query( 'ROLLBACK' );
				continue;
			}
			$now = current_time( 'mysql', true );
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET owner_user_id=0,stage='new',claimed_at=NULL,updated_at=%s WHERE id=%d AND owner_user_id=%d AND stage='assigned' AND claimed_at=%s AND first_contact_at IS NULL", $now, (int) $lead['id'], (int) $lead['owner_user_id'], $lead['claimed_at'] ) );
			$history = 1 === $updated && self::record_stage_transition( (int) $lead['id'], (int) $lead['branch_id'], (int) $lead['owner_user_id'], 0, 'assigned', 'new', $now );
			$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>(int) $lead['id'], 'actor_user_id'=>0, 'type'=>'assignment', 'notes'=>'Claim expired before first contact; returned to shared queue', 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
			$notifications = 1 === $updated && 1 === $activity ? \AutoDealership\Operations\FollowUpNotifications::queue_claim_expired( (int) $lead['id'], (int) $lead['branch_id'], (int) $lead['owner_user_id'], $now ) : false;
			if ( 1 !== $updated || ! $history || 1 !== $activity || ! $notifications || ! Transaction::commit( static fn() => AuditLog::record( 'lead.claim_expired', 'lead', (int) $lead['id'], 'No first contact before claim deadline', array( 'owner_user_id'=>(int) $lead['owner_user_id'], 'stage'=>'assigned' ), array( 'owner_user_id'=>0, 'stage'=>'new' ) ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				error_log( 'Auto Dealership Core: stale lead claim release failed.' );
				continue;
			}
			$released++;
			do_action( 'adc_lead_claim_expired', (int) $lead['id'], (int) $lead['owner_user_id'], (int) $lead['branch_id'] );
		}
		return $released;
	}

	private static function round_robin_assignment( int $branch_id, string $now, bool $any_branch = false ) {
		global $wpdb;
		if ( $branch_id < 1 || 'round_robin' !== get_option( 'adc_lead_assignment_mode', 'manual' ) ) {
			return array( 'owner_user_id'=>0, 'stage'=>'new', 'claimed_at'=>null );
		}

		$branch = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'branches' ) . ' WHERE id=%d AND active=1 FOR UPDATE', $branch_id ), ARRAY_A );
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: round-robin branch lock failed: ' . $wpdb->last_error );
			return new \WP_Error( 'adc_assignment_unavailable', __( 'تعذر التحقق من موظفي الفرع لتوزيع الطلب.', 'auto-dealership-core' ), array( 'status'=>503 ) );
		}
		if ( ! $branch && ! $any_branch ) {
			return new \WP_Error( 'adc_assignment_branch_unavailable', __( 'الفرع غير نشط ولا يمكن توزيع الطلب عليه.', 'auto-dealership-core' ), array( 'status'=>409 ) );
		}

		$users = get_users( array( 'role'=>'dealership_sales', 'fields'=>'ID', 'number'=>-1, 'orderby'=>'ID', 'order'=>'ASC' ) );
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: round-robin staff lookup failed: ' . $wpdb->last_error );
			return new \WP_Error( 'adc_assignment_unavailable', __( 'تعذر التحقق من موظفي الفرع لتوزيع الطلب.', 'auto-dealership-core' ), array( 'status'=>503 ) );
		}
		$staff = array();
		$staff_branches = array();
		foreach ( $users as $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id || ! user_can( $user_id, 'adc_manage_own_leads' ) || user_can( $user_id, 'manage_options' ) ) { continue; }
			if ( $any_branch ) {
				foreach ( BranchScope::assigned_branches( $user_id ) as $candidate_branch ) {
					if ( BranchScope::is_active( $candidate_branch ) ) { $staff[] = $user_id; $staff_branches[$user_id] = $candidate_branch; break; }
				}
			} elseif ( BranchScope::allows( $branch_id, $user_id ) ) {
				$staff[] = $user_id;
				$staff_branches[$user_id] = $branch_id;
			}
		}
		if ( ! $staff ) {
			return array( 'owner_user_id'=>0, 'stage'=>'new', 'claimed_at'=>null );
		}

		$day_start = self::day_start_utc();
		$placeholders = implode( ',', array_fill( 0, count( $staff ), '%d' ) );
		$sql = 'SELECT owner_user_id, COUNT(*) AS total, MAX(claimed_at) AS last_claimed FROM ' . Schema::table( 'leads' ) . " WHERE owner_user_id IN ($placeholders) AND claimed_at>=%s GROUP BY owner_user_id FOR UPDATE";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $staff, array( $day_start ) ) ), ARRAY_A );
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: lead workload lookup failed: ' . $wpdb->last_error );
			return new \WP_Error( 'adc_assignment_unavailable', __( 'تعذر التحقق من سجل توزيع الطلبات.', 'auto-dealership-core' ), array( 'status'=>503 ) );
		}
		$loads = array();
		foreach ( (array) $rows as $row ) { $loads[(int) $row['owner_user_id']] = array( (int) $row['total'], (string) $row['last_claimed'] ); }
		$cap = self::daily_cap();
		$candidates = array();
		foreach ( $staff as $user_id ) {
			$total = $loads[$user_id][0] ?? 0;
			if ( $cap > 0 && $total >= $cap ) { continue; }
			$candidates[] = array( $total, $loads[$user_id][1] ?? '', $user_id );
		}
		if ( ! $candidates ) {
			return array( 'owner_user_id'=>0, 'stage'=>'new', 'claimed_at'=>null );
		}
		// Fewest new leads today first; ties go to whoever received a lead longest ago.
		usort( $candidates, static fn( $a, $b ) => array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] ) );
		return array( 'owner_user_id'=>$candidates[0][2], 'stage'=>'assigned', 'claimed_at'=>$now, 'branch_id'=>$staff_branches[$candidates[0][2]] ?? $branch_id );
			}
	public static function assignment_mode(): string {
		$mode = sanitize_key( (string) get_option( 'adc_lead_assignment_mode', 'manual' ) );
		return in_array( $mode, array( 'manual', 'manager', 'round_robin' ), true ) ? $mode : 'manual';
	}

	/** Maximum new leads one sales employee may receive per site-local day; 0 means unlimited. */
	public static function daily_cap(): int {
		return min( 500, absint( get_option( 'adc_lead_daily_cap', 0 ) ) );
	}

	private static function day_start_utc(): string {
		$start = new \DateTimeImmutable( 'today', wp_timezone() );
		return $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function leads_received_today( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'leads' ) . ' WHERE owner_user_id=%d AND claimed_at>=%s', $user_id, self::day_start_utc() ) );
	}

	/** Distributes unassigned branch leads in automatic mode once staff capacity is available. */
	public static function distribute_pending(): int {
		global $wpdb;
		if ( 'round_robin' !== self::assignment_mode() ) { return 0; }
		$table = Schema::table( 'leads' );
		$ids = $wpdb->get_col( "SELECT id FROM $table WHERE stage='new' AND owner_user_id=0 AND branch_id>0 ORDER BY created_at ASC,id ASC LIMIT 50" );
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: pending lead scan failed: ' . $wpdb->last_error );
			return 0;
		}
		$distributed = 0;
		foreach ( (array) $ids as $lead_id ) {
			if ( ! Transaction::begin() ) { break; }
			$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage FROM $table WHERE id=%d FOR UPDATE", (int) $lead_id ), ARRAY_A );
			if ( ! $lead || 'new' !== $lead['stage'] || 0 !== (int) $lead['owner_user_id'] ) { $wpdb->query( 'ROLLBACK' ); continue; }
			$now = current_time( 'mysql', true );
			$pick = self::round_robin_assignment( (int) $lead['branch_id'], $now );
			if ( is_wp_error( $pick ) || 0 === (int) $pick['owner_user_id'] ) {
				// Branch staff are full or unavailable: the lead is open to every branch.
				$pick = self::round_robin_assignment( (int) $lead['branch_id'], $now, true );
			}
			if ( is_wp_error( $pick ) || 0 === (int) $pick['owner_user_id'] ) {
				$wpdb->query( 'ROLLBACK' );
				continue;
			}
			$owner = (int) $pick['owner_user_id'];
			$new_branch = (int) ( $pick['branch_id'] ?? $lead['branch_id'] );
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET owner_user_id=%d,branch_id=%d,stage='assigned',claimed_at=%s,updated_at=%s WHERE id=%d AND owner_user_id=0 AND stage='new'", $owner, $new_branch, $now, $now, (int) $lead['id'] ) );
			$history = 1 === $updated && self::record_stage_transition( (int) $lead['id'], $new_branch, $owner, 0, 'new', 'assigned', $now );
			$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>(int) $lead['id'], 'actor_user_id'=>0, 'type'=>'assignment', 'notes'=>'Automatic distribution by daily workload', 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
			if ( 1 !== $updated || ! $history || 1 !== $activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.auto_assigned', 'lead', (int) $lead['id'], 'Automatic distribution', array( 'stage'=>'new','owner_user_id'=>0 ), array( 'stage'=>'assigned','owner_user_id'=>$owner ) ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				error_log( 'Auto Dealership Core: automatic lead distribution failed.' );
				continue;
			}
			$distributed++;
		}
		return $distributed;
	}

	public static function create_public( array $input, ?array $legacy_ref = null, string $initial_activity_notes = '', string $compatibility_type = '', array $marketing = array() ) {
		global $wpdb;
		$direct_owner_user_id = absint( $input['direct_owner_user_id'] ?? 0 );
		if ( $marketing && ! current_user_can( 'adc_create_marketing_leads' ) ) {
			return new \WP_Error( 'adc_marketing_lead_forbidden', __( 'لا تملك صلاحية إنشاء فرص تسويقية.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$identity = ContactIdentity::normalize( $input );
		if ( is_wp_error( $identity ) ) { return $identity; }
		$input = array_merge( $input, $identity );
		$name = $identity['name']; $mobile = $identity['mobile']; $email = $identity['email'];
		$branch_id = \AutoDealership\Pricing\Money::parse( $input['branch_id'] ?? 0 );
		$source = 'website';
		if ( $direct_owner_user_id ) {
			$source = sanitize_key( (string) ( $input['source'] ?? 'other' ) );
			if ( ! in_array( $source, self::SOURCES, true ) ) { $source = 'other'; }
		}
		$campaign = sanitize_text_field( (string) ( $input['campaign'] ?? $input['utm_campaign'] ?? '' ) );
		$platform = sanitize_text_field( (string) ( $input['platform'] ?? $input['utm_source'] ?? '' ) );
		$ad_url = '';
		$intake_type = sanitize_key( (string) ( $input['request_kind'] ?? ( $compatibility_type ?: 'contact' ) ) );
		$intake_type = '' !== $intake_type ? substr( $intake_type, 0, 32 ) : 'contact';
		$requested_car_id = absint( $input['car_id'] ?? 0 );
		$referral_context = class_exists( 'AutoDealership\\Marketing\\AffiliateReferralService' ) ? \AutoDealership\Marketing\AffiliateReferralService::context() : null;
		$referral_attribution_only = $referral_context && ! empty( $referral_context['attribution_only'] );
		if ( ! $requested_car_id && ! $referral_attribution_only && $referral_context && ! empty( $referral_context['link']['asset_type'] ) && 'car' === $referral_context['link']['asset_type'] ) {
			$requested_car_id = absint( $referral_context['link']['asset_id'] );
		}
		if ( ! $requested_car_id && ! $referral_attribution_only && $referral_context && ! empty( $referral_context['link']['asset_type'] ) && 'offer' === $referral_context['link']['asset_type'] ) {
			$offer_car_id = absint( get_post_meta( (int) $referral_context['link']['asset_id'], '_offer_car_id', true ) );
			if ( $offer_car_id > 0 ) { $requested_car_id = $offer_car_id; }
		}
		$requested_variant_key = sanitize_key( (string) ( $input['vehicle_option'] ?? $input['variant_key'] ?? '' ) );
		if ( '' === $requested_variant_key && $referral_context && ! empty( $referral_context['link']['variant_key'] ) && ! $referral_attribution_only ) {
			$requested_variant_key = sanitize_key( (string) $referral_context['link']['variant_key'] );
		}
		$requested_vehicle_id = absint( $input['requested_vehicle_id'] ?? $input['vehicle_id'] ?? 0 );
		$vehicle_identity = null;
		if ( $requested_vehicle_id > 0 ) {
			$vehicle_identity = self::validate_vehicle_reference( $requested_vehicle_id, $requested_car_id, $requested_variant_key, (int) $branch_id, array( 'available', 'reserved' ) );
			if ( is_wp_error( $vehicle_identity ) ) { return $vehicle_identity; }
			if ( ! $requested_car_id ) { $requested_car_id = (int) $vehicle_identity['public_post_id']; }
		}
		$variant_identity = self::variant_identity( $requested_car_id, $requested_variant_key );
		if ( is_wp_error( $variant_identity ) ) { return $variant_identity; }
		$requested_variant_key = (string) $variant_identity['key'];
		$requested_variant_snapshot = (string) $variant_identity['snapshot'];
		if ( $vehicle_identity ) {
			if ( '' === $requested_variant_key && ! empty( $vehicle_identity['key'] ) ) { $requested_variant_key = (string) $vehicle_identity['key']; }
			if ( ! empty( $vehicle_identity['snapshot'] ) ) { $requested_variant_snapshot = (string) $vehicle_identity['snapshot']; }
		}
		$opportunity_type = sanitize_key( (string) ( $input['opportunity_type'] ?? '' ) );
		if ( ! in_array( $opportunity_type, self::OPPORTUNITY_TYPES, true ) ) {
			$opportunity_type = $requested_car_id ? 'sales_opportunity' : 'general_inquiry';
		}
		if ( 'sales_opportunity' === $opportunity_type && ! $requested_car_id ) {
			return new \WP_Error( 'adc_sales_vehicle_required', __( 'يجب اختيار السيارة قبل إنشاء فرصة بيع. يمكنك إنشاء استفسار عام إذا لم يحدد العميل سيارة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		if ( ! $branch_id && $requested_car_id ) {
			$resolved_vehicle_id = $requested_vehicle_id > 0 ? $requested_vehicle_id : self::matching_vehicle_id( $requested_car_id, $requested_variant_key, 0, array( 'available', 'reserved' ) );
			$branch_id = $resolved_vehicle_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT branch_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d LIMIT 1', $resolved_vehicle_id ) ) : 0;
		}
		$external_id = sanitize_text_field( (string) ( $input['external_id'] ?? '' ) );
		$utm_source = sanitize_text_field( (string) ( $input['utm_source'] ?? '' ) );
		$utm_medium = sanitize_text_field( (string) ( $input['utm_medium'] ?? '' ) );
		$utm_content = sanitize_text_field( (string) ( $input['utm_content'] ?? '' ) );
		$landing_page = esc_url_raw( (string) ( $input['landing_page'] ?? '' ) );
		$referrer_url = esc_url_raw( (string) ( $input['referrer_url'] ?? '' ) );
		$created_by = $direct_owner_user_id ? get_current_user_id() : 0;
		$referred_at = null;
		$marketing_staff_id = 0;
		if ( $marketing ) {
			$source = sanitize_key( (string) ( $marketing['source'] ?? '' ) );
			$campaign = sanitize_text_field( (string) ( $marketing['campaign'] ?? '' ) );
			$platform = sanitize_text_field( (string) ( $marketing['platform'] ?? '' ) );
			$ad_url = esc_url_raw( (string) ( $marketing['ad_url'] ?? '' ) );
			$marketing_staff_id = absint( $marketing['staff_id'] ?? 0 );
			$campaign_length = function_exists( 'mb_strlen' ) ? mb_strlen( $campaign, 'UTF-8' ) : strlen( $campaign );
			$platform_length = function_exists( 'mb_strlen' ) ? mb_strlen( $platform, 'UTF-8' ) : strlen( $platform );
			if ( ! in_array( $source, array_merge( self::SOURCES, array( 'marketing' ) ), true ) || '' === $campaign || '' === $platform || $campaign_length > 190 || $platform_length > 80 || empty( $identity['consent_marketing'] ) ) {
				return new \WP_Error( 'adc_invalid_marketing_lead', __( 'تحقق من المصدر والحملة والمنصة وموافقة التواصل.', 'auto-dealership-core' ), array( 'status'=>400 ) );
			}
			$created_by = get_current_user_id();
			$referred_at = current_time( 'mysql', true );
		}
		if ( null === $branch_id || ! in_array( $compatibility_type, array( '', 'message','booking' ), true ) || ( $branch_id && ! \AutoDealership\Inventory\VehicleService::branch_exists( $branch_id ) ) ) {
			return new \WP_Error( 'adc_invalid_lead', __( 'تحقق من الاسم ورقم الجوال والبريد والفرع.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		if ( $marketing_staff_id ) {
			$staff = get_userdata( $marketing_staff_id );
			$staff_branch = BranchScope::assigned_branch( $marketing_staff_id );
			if ( ! $staff || ! in_array( 'dealership_sales', (array) $staff->roles, true ) || ! user_can( $marketing_staff_id, 'adc_manage_own_leads' ) || ! $branch_id || $staff_branch !== (int) $branch_id || ( ! current_user_can( 'manage_options' ) && ! \AutoDealership\Inventory\VehicleService::user_can_access_branch( (int) $branch_id ) ) ) {
				return new \WP_Error( 'adc_invalid_marketing_assignment', __( 'موظف المبيعات المحدد غير متاح لهذا الفرع.', 'auto-dealership-core' ), array( 'status'=>400 ) );
			}
		}
		$now = current_time( 'mysql', true );
		$raw_key = $input['idempotency_key'] ?? '';
		if ( ! is_string( $raw_key ) || ( '' !== $raw_key && ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $raw_key ) ) ) { return new \WP_Error( 'adc_invalid_intake_key', '', array( 'status'=>400 ) ); }
		$request_key = '' === $raw_key ? null : hash_hmac( 'sha256', get_current_user_id() . '|' . strtolower( $raw_key ), wp_salt( 'auth' ) );
		// A contact alone is not enough to merge two genuine enquiries. Explicit external IDs opt into safe cross-request deduplication; the idempotency key still protects exact retries.
		// Public enquiries are deduplicated by customer, type and vehicle for a short window.
		// An explicit external ID remains supported for integrations, while normal website
		// submissions are protected from repeated clicks/forms without merging old enquiries.
		// Authenticated compatibility forms intentionally create a new opportunity
		// while reusing the locked customer account; guest intake uses short-window
		// deduplication to absorb repeated submissions.
		$dedupe_enabled = ! $marketing && ! empty( $input['public_intake'] ) && !( $compatibility_type && get_current_user_id() );
		$payload_hash = $request_key ? hash_hmac( 'sha256', wp_json_encode( array( $identity, $branch_id, $legacy_ref, $initial_activity_notes, $compatibility_type, $input['request_kind'] ?? '', $opportunity_type, $requested_car_id, $requested_variant_key, $requested_vehicle_id, $input['date'] ?? '', $input['time'] ?? '', $external_id, $utm_source, $utm_medium, $utm_content, $landing_page, $referrer_url, $marketing ) ), wp_salt( 'auth' ) ) : null;
		if ( $request_key ) {
			$replay = self::intake_replay( $request_key, $payload_hash, $compatibility_type );
			if ( null !== $replay ) { return $replay; }
		}
		$compatibility_table = '';
		if ( $compatibility_type ) {
			$compatibility_table = $wpdb->prefix . 'car_dealer_' . ( 'booking' === $compatibility_type ? 'bookings' : 'messages' );
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $compatibility_table ) );
			if ( 'InnoDB' !== $engine ) { return new \WP_Error( 'adc_intake_storage_unavailable', __( 'تعذر حفظ الطلب مؤقتًا.', 'auto-dealership-core' ), array( 'status'=>503 ) ); }
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		// Serialize intake decisions per branch. This closes the small race between
		// duplicate detection and compatibility-row creation for simultaneous retries.
		if ( $branch_id ) {
			$locked_branch = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'branches' ) . ' WHERE id=%d FOR UPDATE', (int) $branch_id ) );
			if ( $wpdb->last_error || ! $locked_branch ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_assignment_unavailable', __( 'Unable to verify the branch.', 'auto-dealership-core' ), array( 'status'=>503 ) );
			}
		}
		$assignment = $direct_owner_user_id
			? array( 'owner_user_id'=>$direct_owner_user_id, 'stage'=>'assigned', 'claimed_at'=>$now )
			: ( $marketing_staff_id
			? array( 'owner_user_id'=>$marketing_staff_id, 'stage'=>'assigned', 'claimed_at'=>$now )
			: self::round_robin_assignment( (int) $branch_id, $now ) );
		if ( is_wp_error( $assignment ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $assignment;
		}
		if ( $compatibility_type && get_current_user_id() ) {
			$customer_id = CustomerIdentity::account_customer( $identity );
			if ( is_wp_error( $customer_id ) ) { $wpdb->query( 'ROLLBACK' ); return $customer_id; }
		} elseif ( $dedupe_enabled ) {
			$customer_id = self::reusable_public_customer( $mobile, $email, (int) $branch_id, $intake_type, $requested_car_id, $external_id, $compatibility_type );
			if ( $customer_id < 0 ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_lead_failed', 'Unable to check the existing customer safely.', array( 'status'=>503 ) ); }
			if ( ! $customer_id ) {
				$ok = $wpdb->insert( Schema::table( 'customers' ), array( 'full_name'=>$name, 'mobile'=>$mobile, 'email'=>$email, 'city'=>$identity['city'], 'consent_marketing'=>$identity['consent_marketing'] ? 1 : 0, 'consent_at'=>$identity['consent_marketing'] ? $now : null, 'created_at'=>$now, 'updated_at'=>$now ) );
				if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
				$customer_id = (int) $wpdb->insert_id;
			}
		} else {
			$ok = $wpdb->insert( Schema::table( 'customers' ), array( 'full_name'=>$name, 'mobile'=>$mobile, 'email'=>$email, 'city'=>$identity['city'], 'consent_marketing'=>$identity['consent_marketing'] ? 1 : 0, 'consent_at'=>$identity['consent_marketing'] ? $now : null, 'created_at'=>$now, 'updated_at'=>$now ) );
			if ( false === $ok ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
			$customer_id = (int) $wpdb->insert_id;
		}
		$duplicate = $dedupe_enabled ? self::find_open_duplicate( $customer_id, $intake_type, $requested_car_id, $requested_variant_key, (int) $branch_id, $external_id, $compatibility_type ) : null;
		if ( is_wp_error( $duplicate ) ) { $wpdb->query( 'ROLLBACK' ); return $duplicate; }
		if ( $duplicate ) {
			$note = trim( 'Repeated public enquiry was attached to this open opportunity.' . ( $initial_activity_notes ? "\n" . $initial_activity_notes : '' ) );
			$activity = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>(int) $duplicate['id'], 'actor_user_id'=>0, 'type'=>'note', 'notes'=>sanitize_textarea_field( $note ), 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) );
			$updated = false !== $wpdb->update( Schema::table( 'leads' ), array( 'updated_at'=>$now ), array( 'id'=>(int) $duplicate['id'] ), array( '%s' ), array( '%d' ) );
			$audited = $activity && $updated && Transaction::commit( static fn() => AuditLog::record( 'lead.duplicate_intake', 'lead', (int) $duplicate['id'], 'Repeated public enquiry attached to an open opportunity', null, array( 'intake_type'=>$intake_type, 'requested_car_id'=>$requested_car_id ) ) );
			if ( ! $audited ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_lead_failed', 'Unable to record the repeated enquiry safely.', array( 'status'=>500 ) ); }
			$result = array( 'id'=>(int) $duplicate['id'], 'status'=>'duplicate', 'duplicate'=>true, 'reused'=>true );
			if ( $compatibility_type && $compatibility_type === (string) $duplicate['legacy_request_type'] ) { $result['legacy_request_id'] = (int) $duplicate['legacy_request_id']; }
			return $result;
		}
		if ( $compatibility_table ) {
			$row = array( 'user_id'=>get_current_user_id(), 'car_id'=>(int) ( $input['car_id'] ?? 0 ), 'name'=>$name, 'email'=>$email, 'phone'=>$mobile, 'status'=>'booking' === $compatibility_type ? 'pending' : 'new', 'customer_reply'=>'', 'created_at'=>current_time( 'mysql' ) );
			if ( 'booking' === $compatibility_type ) {
				$row['requested_date'] = $input['date']; $row['requested_time'] = $input['time'];
			} else { $row['lead_type'] = $input['request_kind']; $row['message'] = $input['message']; }
			if ( 1 !== $wpdb->insert( $compatibility_table, $row ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status'=>500 ) );
			}
			$legacy_ref = array( 'type'=>$compatibility_type, 'id'=>(int) $wpdb->insert_id );
		}
		// A concurrent public retry can pass the first duplicate check before the
		// winning transaction commits. Re-check after the legacy row is inserted so
		// the losing request cannot leave an orphan compatibility record.
		$race_duplicate = $dedupe_enabled ? self::find_open_duplicate( $customer_id, $intake_type, $requested_car_id, $requested_variant_key, (int) $branch_id, $external_id, $compatibility_type ) : null;
		if ( is_wp_error( $race_duplicate ) ) { $wpdb->query( 'ROLLBACK' ); return $race_duplicate; }
		if ( $race_duplicate ) {
			$legacy_deleted = ! $compatibility_table || ( 1 === $wpdb->delete( $compatibility_table, array( 'id'=>(int) $legacy_ref['id'] ), array( '%d' ) ) );
			$note = trim( 'Repeated public enquiry was attached to this open opportunity.' . ( $initial_activity_notes ? "\n" . $initial_activity_notes : '' ) );
			$activity = $legacy_deleted && $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>(int) $race_duplicate['id'], 'actor_user_id'=>0, 'type'=>'note', 'notes'=>sanitize_textarea_field( $note ), 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) );
			$updated = false !== $wpdb->update( Schema::table( 'leads' ), array( 'updated_at'=>$now ), array( 'id'=>(int) $race_duplicate['id'] ), array( '%s' ), array( '%d' ) );
			$audited = $activity && $updated && Transaction::commit( static fn() => AuditLog::record( 'lead.duplicate_intake', 'lead', (int) $race_duplicate['id'], 'Repeated public enquiry attached to an open opportunity', null, array( 'intake_type'=>$intake_type, 'requested_car_id'=>$requested_car_id ) ) );
			if ( ! $audited ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_lead_failed', 'Unable to record the repeated enquiry safely.', array( 'status'=>500 ) ); }
			$result = array( 'id'=>(int) $race_duplicate['id'], 'status'=>'duplicate', 'duplicate'=>true, 'reused'=>true );
			if ( $compatibility_type === (string) $race_duplicate['legacy_request_type'] ) { $result['legacy_request_id'] = (int) $race_duplicate['legacy_request_id']; }
			return $result;
		}
		$legacy_type = isset( $legacy_ref['type'] ) && in_array( $legacy_ref['type'], array( 'message', 'booking' ), true ) ? $legacy_ref['type'] : null;
		$legacy_id = $legacy_type && ! empty( $legacy_ref['id'] ) ? absint( $legacy_ref['id'] ) : null;
		$work_type = 'sales_opportunity' === $opportunity_type && $requested_car_id > 0 ? 'sales_opportunity' : 'service_request';
		$service_status = 'service_request' === $work_type ? ( 'assigned' === $assignment['stage'] ? 'assigned' : 'new' ) : 'new';
		$lead_data = array( 'customer_id'=>$customer_id, 'branch_id'=>$branch_id, 'owner_user_id'=>$assignment['owner_user_id'], 'source'=>$source, 'intake_type'=>$intake_type, 'opportunity_type'=>$opportunity_type, 'work_type'=>$work_type, 'service_status'=>$service_status, 'requested_car_id'=>$requested_car_id, 'requested_variant_key'=>$requested_variant_key, 'requested_variant_snapshot'=>$requested_variant_snapshot, 'requested_vehicle_id'=>$requested_vehicle_id, 'external_id'=>$external_id, 'utm_source'=>$utm_source, 'utm_medium'=>$utm_medium, 'utm_content'=>$utm_content, 'landing_page'=>$landing_page, 'referrer_url'=>$referrer_url, 'stage'=>$assignment['stage'], 'outcome'=>'open', 'closure_reason_code'=>'', 'closed_stage'=>'', 'reopen_count'=>0, 'lost_reason'=>'', 'legacy_request_type'=>$legacy_type, 'legacy_request_id'=>$legacy_id, 'claimed_at'=>$assignment['claimed_at'], 'revision'=>1, 'parent_lead_id'=>0, 'converted_opportunity_id'=>0, 'converted_at'=>null, 'converted_by'=>0, 'created_at'=>$now, 'updated_at'=>$now, 'public_request_key'=>$request_key, 'public_payload_hash'=>$payload_hash );
		$lead_formats = array();
		foreach ( array_keys( $lead_data ) as $lead_field ) {
			$lead_formats[] = in_array( $lead_field, array( 'customer_id', 'branch_id', 'owner_user_id', 'requested_car_id', 'requested_vehicle_id', 'reopen_count', 'legacy_request_id', 'revision', 'parent_lead_id', 'converted_opportunity_id', 'converted_by' ), true ) ? '%d' : '%s';
		}
		if ( $marketing ) {
			$lead_data = array_merge( $lead_data, array( 'campaign'=>$campaign, 'platform'=>$platform, 'ad_url'=>$ad_url, 'consent_marketing'=>1, 'created_by'=>$created_by, 'referred_at'=>$referred_at ) );
			$lead_formats = array_merge( $lead_formats, array( '%s', '%s', '%s', '%d', '%d', '%s' ) );
		} elseif ( $direct_owner_user_id ) {
			$lead_data['consent_marketing'] = 1;
			$lead_data['created_by'] = $created_by;
			$lead_formats[] = '%d';
			$lead_formats[] = '%d';
		}
		$ok = $wpdb->insert( Schema::table( 'leads' ), $lead_data, $lead_formats );
		if ( false === $ok ) {
			$wpdb->query( 'ROLLBACK' );
			if ( $request_key ) {
				$replay = self::intake_replay( $request_key, $payload_hash, $compatibility_type );
				if ( null !== $replay ) { return $replay; }
			}
			return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$lead_id = (int) $wpdb->insert_id;
		if ( $referral_context && class_exists( 'AutoDealership\\Marketing\\AffiliateReferralService' ) && ! \AutoDealership\Marketing\AffiliateReferralService::attach_lead( $lead_id, $requested_car_id ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_referral_failed', __( 'تعذر حفظ مصدر الإحالة للفرصة.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		$history = self::record_stage_transition( $lead_id, (int) $branch_id, 0, 0, '', 'new', $now );
		if ( $history && 'assigned' === $assignment['stage'] ) {
			$history = self::record_stage_transition( $lead_id, (int) $branch_id, (int) $assignment['owner_user_id'], 0, 'new', 'assigned', $now );
		}
		if ( ! $history ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ سجل مراحل الطلب.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		if ( $assignment['owner_user_id'] && 1 !== $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$lead_id, 'actor_user_id'=>( $marketing_staff_id || $direct_owner_user_id ) ? get_current_user_id() : 0, 'type'=>'assignment', 'notes'=>$direct_owner_user_id ? 'Created and assigned directly by sales employee' : ( $marketing_staff_id ? 'Marketing intake assignment' : 'Automatically assigned by branch round robin' ), 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ إسناد الطلب.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		$initial_activity_notes = sanitize_textarea_field( $initial_activity_notes );
		if ( '' !== $initial_activity_notes ) {
			$activity = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id' => $lead_id, 'actor_user_id' => 0, 'type' => 'note', 'notes' => $initial_activity_notes, 'created_at' => $now ), array( '%d', '%d', '%s', '%s', '%s' ) );
			if ( 1 !== $activity ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_lead_failed', __( 'تعذر حفظ سياق الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status' => 500 ) );
			}
		}
		// Keep the public-intake notification inside the intake transaction.
		if ( ! empty( $input['public_intake'] ) && ! \AutoDealership\Operations\FollowUpNotifications::queue_lead_created( $lead_id, (int) $branch_id, (int) $assignment['owner_user_id'], $now ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_failed', __( 'Unable to record the opportunity notification.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( ! Transaction::commit( static function () use ( $lead_id, $customer_id, $source, $assignment, $branch_id, $marketing, $campaign, $platform, $created_by, $marketing_staff_id, $direct_owner_user_id ): bool {
			$details = array( 'customer_id'=>$customer_id, 'source'=>$source, 'stage'=>$assignment['stage'], 'owner_user_id'=>$assignment['owner_user_id'], 'branch_id'=>(int) $branch_id );
			if ( $marketing ) { $details['campaign'] = $campaign; $details['platform'] = $platform; $details['created_by'] = $created_by; }
			$created = AuditLog::record( 'lead.created', 'lead', $lead_id, $direct_owner_user_id ? 'Sales employee direct intake' : ( $marketing ? 'Marketing CRM intake' : 'Public website enquiry' ), null, $details );
			$assigned = ! $assignment['owner_user_id'] || AuditLog::record( $direct_owner_user_id || $marketing_staff_id ? 'lead.assigned' : 'lead.auto_assigned', 'lead', $lead_id, $direct_owner_user_id ? 'Direct sales employee assignment' : ( $marketing_staff_id ? 'Marketing intake assignment' : 'Branch round-robin assignment' ), array( 'owner_user_id'=>0, 'stage'=>'new' ), array( 'owner_user_id'=>$assignment['owner_user_id'], 'stage'=>'assigned' ) );
			return $created && $assigned;
		} ) ) {
			return new \WP_Error( 'adc_lead_failed', __( 'تعذر توثيق الطلب. حاول لاحقًا.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( $compatibility_type && get_current_user_id() ) { do_action( 'adc_customer_account_linked', get_current_user_id(), $customer_id ); }
		$result = array( 'id' => $lead_id, 'status' => 'new' );
		if ( $compatibility_type ) { $result['legacy_request_id'] = $legacy_id; }
		return $result;
	}

	private static function reusable_public_customer( string $mobile, string $email, int $branch_id, string $intake_type, int $requested_car_id, string $external_id, string $compatibility_type ): int {
		global $wpdb;
		$customer_table = Schema::table( 'customers' );
		$lead_table = Schema::table( 'leads' );
		$match = '(c.mobile=%s';
		$args = array( $mobile );
		if ( '' !== $email ) { $match .= ' OR c.email=%s'; $args[] = $email; }
		$match .= ')';
		$conditions = array( $match, '(c.account_user_id=0 OR c.account_user_id IS NULL)', 'c.merged_into_id IS NULL', 'l.branch_id=%d', 'l.intake_type=%s', $compatibility_type ? 'l.legacy_request_type=%s' : 'l.legacy_request_type IS NULL', 'l.outcome="open"', 'l.archived_at IS NULL' );
		$args[] = $branch_id;
		$args[] = $intake_type;
		if ( $compatibility_type ) { $args[] = $compatibility_type; }
		if ( '' !== $external_id ) { $conditions[] = 'l.external_id=%s'; $args[] = $external_id; }
		else { $conditions[] = 'l.created_at>=%s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ); }
		if ( $requested_car_id ) { $conditions[] = 'l.requested_car_id=%d'; $args[] = $requested_car_id; }
		else { $conditions[] = 'l.requested_car_id=0'; $conditions[] = 'l.created_at>=%s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ); }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT c.id FROM ' . $customer_table . ' c INNER JOIN ' . $lead_table . ' l ON l.customer_id=c.id WHERE ' . implode( ' AND ', $conditions ) . ' ORDER BY l.id DESC LIMIT 1 FOR UPDATE', $args ), ARRAY_A );
		if ( $wpdb->last_error ) { return -1; }
		return $row ? (int) $row['id'] : 0;
	}

	private static function find_open_duplicate( int $customer_id, string $intake_type, int $requested_car_id, string $requested_variant_key, int $branch_id, string $external_id, string $compatibility_type ) {
		global $wpdb;
		$conditions = array( 'customer_id=%d', 'branch_id=%d', 'intake_type=%s', $compatibility_type ? 'legacy_request_type=%s' : 'legacy_request_type IS NULL', 'outcome="open"', 'archived_at IS NULL' );
		$args = array( $customer_id, $branch_id, $intake_type );
		if ( $compatibility_type ) { $args[] = $compatibility_type; }
		if ( '' !== $external_id ) { $conditions[] = 'external_id=%s'; $args[] = $external_id; }
		else { $conditions[] = 'created_at>=%s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ); }
		if ( $requested_car_id ) {
			$conditions[] = 'requested_car_id=%d';
			$args[] = $requested_car_id;
			$conditions[] = 'requested_variant_key=%s';
			$args[] = $requested_variant_key;
		} else {
			$conditions[] = 'requested_car_id=0';
			$conditions[] = 'created_at>=%s';
			$args[] = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id,legacy_request_type,legacy_request_id FROM ' . Schema::table( 'leads' ) . ' WHERE ' . implode( ' AND ', $conditions ) . ' ORDER BY id DESC LIMIT 1 FOR UPDATE', $args ), ARRAY_A );
		if ( $wpdb->last_error ) { return new \WP_Error( 'adc_lead_failed', 'Unable to check duplicate opportunities safely.', array( 'status'=>503 ) ); }
		return $row ?: null;
	}

	private static function intake_replay( string $key, string $hash, string $compatibility_type ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id,public_payload_hash,legacy_request_id FROM ' . Schema::table( 'leads' ) . ' WHERE public_request_key=%s', $key ), ARRAY_A );
		if ( $wpdb->last_error ) { return new \WP_Error( 'adc_intake_unavailable', '', array( 'status'=>503 ) ); }
		if ( ! $row ) { return null; }
		if ( ! hash_equals( (string) $row['public_payload_hash'], $hash ) ) { return new \WP_Error( 'adc_intake_key_conflict', __( 'تغيرت بيانات الطلب. أرسل طلبًا جديدًا.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
		$result = array( 'id'=>(int) $row['id'], 'status'=>'new' );
		if ( $compatibility_type ) { $result['legacy_request_id'] = (int) $row['legacy_request_id']; }
		return $result;
	}

	/** Imports new requests from the current theme hook without changing source records. */
	public static function capture_theme_request( string $type, int $request_id ): void {
		global $wpdb;
		if ( ! in_array( $type, array( 'message', 'booking' ), true ) || $request_id < 1 ) {
			return;
		}
		$table = $wpdb->prefix . 'car_dealer_' . ( 'booking' === $type ? 'bookings' : 'messages' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $request_id ), ARRAY_A );
		if ( ! $row ) {
			return;
		}
		$lead_table = Schema::table( 'leads' );
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $lead_table WHERE legacy_request_type = %s AND legacy_request_id = %d", $type, $request_id ) );
		if ( $existing ) {
			return;
		}
		$branch_id = 0;
		$car_id = absint( $row['car_id'] ?? 0 );
		if ( $car_id ) {
			$branch_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT branch_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE public_post_id = %d LIMIT 1', $car_id ) );
		}
		if ( ! $branch_id ) {
			$branch_id = absint( get_option( 'adc_default_branch_id', 0 ) );
		}
		if ( $branch_id && ! \AutoDealership\Inventory\VehicleService::branch_exists( $branch_id ) ) {
			$branch_id = 0;
		}
		$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		$mobile = (string) ( $row['phone'] ?? '' );
		if ( '' === $name || '' === preg_replace( '/[^0-9+]/', '', $mobile ) ) {
			return;
		}
		$context = array( 'Legacy request type: ' . sanitize_key( (string) ( $row['lead_type'] ?? $type ) ), 'Legacy status: ' . sanitize_key( (string) ( $row['status'] ?? '' ) ) );
		if ( ! empty( $row['subject'] ) ) { $context[] = 'Subject: ' . sanitize_text_field( (string) $row['subject'] ); }
		if ( ! empty( $row['requested_date'] ) ) { $context[] = 'Requested date: ' . sanitize_text_field( (string) $row['requested_date'] ); }
		if ( ! empty( $row['requested_time'] ) ) { $context[] = 'Requested time: ' . sanitize_text_field( (string) $row['requested_time'] ); }
		$message = sanitize_textarea_field( (string) ( $row['message'] ?? '' ) );
		$reply = sanitize_textarea_field( (string) ( $row['customer_reply'] ?? '' ) );
		if ( $message ) { $context[] = 'Message: ' . $message; }
		if ( $reply ) { $context[] = 'Previous reply: ' . $reply; }
		self::create_public( array( 'name' => $name, 'mobile' => $mobile, 'email' => (string) ( $row['email'] ?? '' ), 'branch_id' => $branch_id ), array( 'type' => $type, 'id' => $request_id ), implode( "\n", $context ) );
	}

	/** Lists only leads within the current user's authorized branch or self-only scope. */
	public static function list_for_current_user( int $page = 1, int $per_page = 20, array $filters = array() ): array {
		global $wpdb;
		if ( ! self::can_view_current_user() ) {
			return array();
		}
		$page = max( 1, $page );
		$per_page = min( 100, max( 1, $per_page ) );
		$lead_table = Schema::table( 'leads' );
		$customer_table = Schema::table( 'customers' );
		list( $scope, $args ) = self::lead_branch_predicate( 'l.branch_id' );
		self::append_marketing_visibility_scope( $scope, $args );
		$where = ' WHERE ' . $scope;
		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (c.full_name LIKE %s OR c.mobile LIKE %s OR c.email LIKE %s OR CAST(l.id AS CHAR) LIKE %s)';
			array_push( $args, $like, $like, $like, $like );
		}
		$stage = sanitize_key( (string) ( $filters['stage'] ?? '' ) );
		if ( '' !== $stage && array_key_exists( $stage, self::STAGE_TRANSITIONS ) ) {
			$where .= ' AND l.stage=%s';
			$args[] = $stage;
		}
		$priority = sanitize_key( (string) ( $filters['priority'] ?? '' ) );
		if ( '' !== $priority && in_array( $priority, array( 'low', 'normal', 'high', 'urgent' ), true ) ) { $where .= ' AND l.priority=%s'; $args[] = $priority; }
		if ( array_key_exists( 'branch_id', $filters ) && absint( $filters['branch_id'] ) > 0 ) {
			$branch_id = absint( $filters['branch_id'] );
			if ( ! BranchScope::allows( $branch_id ) && !( BranchScope::is_affiliate_self_viewer() && BranchScope::is_active( $branch_id ) ) ) { $where .= ' AND 1=0'; }
			else { $where .= ' AND l.branch_id=%d'; $args[] = $branch_id; }
		}
		$source = sanitize_key( (string) ( $filters['source'] ?? '' ) );
		if ( '' !== $source && in_array( $source, self::SOURCES, true ) ) { $where .= ' AND l.source=%s'; $args[] = $source; }
		$intake_type = sanitize_key( (string) ( $filters['intake_type'] ?? '' ) );
		if ( '' !== $intake_type && in_array( $intake_type, self::INTAKE_TYPES, true ) ) { $where .= ' AND l.intake_type=%s'; $args[] = $intake_type; }
		$work_type = sanitize_key( (string) ( $filters['work_type'] ?? '' ) );
		if ( in_array( $work_type, self::WORK_TYPES, true ) ) { $where .= ' AND l.work_type=%s'; $args[] = $work_type; }
		$service_status = sanitize_key( (string) ( $filters['service_status'] ?? '' ) );
		if ( 'service_request' === $work_type && in_array( $service_status, self::SERVICE_STATUSES, true ) ) { $where .= ' AND l.service_status=%s'; $args[] = $service_status; }
		$utm_source = sanitize_text_field( (string) ( $filters['utm_source'] ?? '' ) );
		if ( '' !== $utm_source ) { $where .= ' AND l.utm_source LIKE %s'; $args[] = '%' . $wpdb->esc_like( $utm_source ) . '%'; }
		$campaign = trim( (string) ( $filters['campaign'] ?? '' ) ); if ( '' !== $campaign ) { $where .= ' AND l.campaign LIKE %s'; $args[] = '%' . $wpdb->esc_like( $campaign ) . '%'; }
		$platform_raw = (string) ( $filters['platform'] ?? '' );
		$platform = function_exists( 'sanitize_text_field' ) ? \sanitize_text_field( $platform_raw ) : preg_replace( '/[^\p{L}\p{N} _.-]/u', '', $platform_raw );
		if ( '' !== $platform ) { $where .= ' AND l.platform=%s'; $args[] = $platform; }
		if ( ! empty( $filters['created_by'] ) ) { $where .= ' AND l.created_by=%d'; $args[] = absint( $filters['created_by'] ); }
		if ( array_key_exists( 'owner', $filters ) ) { $where .= ' AND l.owner_user_id=%d'; $args[] = absint( $filters['owner'] ); }
		if ( ! empty( $filters['overdue'] ) ) {
			$where .= " AND l.next_action_at IS NOT NULL AND l.next_action_at<=%s AND l.stage NOT IN ('won','lost')";
			$args[] = current_time( 'mysql', true );
		}
		self::append_lifecycle_filters( $where, $args, $filters );
		if ( ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_view_customer_requests' ) ) {
			if ( ! current_user_can( 'adc_view_branch_leads' ) ) {
				$where .= " AND (l.owner_user_id=%d OR l.created_by=%d OR (l.owner_user_id=0 AND l.stage='new'))";
				$args[] = get_current_user_id();
				$args[] = get_current_user_id();
			}
		}
		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;
		$sql = 'SELECT l.id,l.customer_id,l.branch_id,l.owner_user_id,l.source,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.intake_type END intake_type,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.campaign END campaign,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.platform END platform,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN 0 ELSE l.created_by END created_by,l.referred_at,l.requested_car_id,l.revision,COALESCE((SELECT rv.id FROM ' . Schema::table( 'vehicles' ) . ' rv WHERE l.requested_car_id>0 AND rv.public_post_id>0 AND rv.public_post_id=l.requested_car_id ORDER BY rv.id ASC LIMIT 1),0) requested_vehicle_id,COALESCE((SELECT CONCAT(rv.stock_number," — ",rv.brand," ",rv.model," ",rv.model_year) FROM ' . Schema::table( 'vehicles' ) . ' rv WHERE l.requested_car_id>0 AND rv.public_post_id>0 AND rv.public_post_id=l.requested_car_id ORDER BY rv.id ASC LIMIT 1),"") requested_vehicle_label,COALESCE((SELECT s.vehicle_id FROM ' . Schema::table( 'sales' ) . ' s WHERE s.lead_id=l.id AND s.status NOT IN ("cancelled","rejected","void","returned","paid_sale_returned") ORDER BY s.id DESC LIMIT 1),0) actual_vehicle_id,l.stage,l.outcome,l.closure_reason_code,l.closed_stage,l.reopen_count,l.next_action_at,l.claimed_at,l.first_contact_at,l.priority,l.created_at,c.full_name,c.mobile,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE c.email END email,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE c.city END city FROM ' . $lead_table . ' l INNER JOIN ' . $customer_table . ' c ON c.id=l.customer_id' . $where . ' ORDER BY FIELD(l.priority,"urgent","high","normal","low"),l.created_at ASC LIMIT %d OFFSET %d';
		return self::canonicalize_vehicle_projections( $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: array() );
	}

	private static function canonicalize_vehicle_projections( array $rows ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( static fn( array $row ): int => absint( $row['id'] ?? 0 ), $rows ) ) );
		if ( ! $ids ) { return $rows; }
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$canonical_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,requested_vehicle_id,requested_variant_key,requested_variant_snapshot FROM ' . Schema::table( 'leads' ) . " WHERE id IN ($placeholders)", $ids ), ARRAY_A ) ?: array();
		$canonical = array();
		foreach ( $canonical_rows as $canonical_row ) { $canonical[(int) $canonical_row['id']] = $canonical_row; }
		foreach ( $rows as &$row ) {
			$source = $canonical[(int) ( $row['id'] ?? 0 )] ?? null;
			if ( ! $source ) { continue; }
			$row['requested_vehicle_id'] = (int) ( $source['requested_vehicle_id'] ?? 0 );
			$row['requested_variant_key'] = (string) ( $source['requested_variant_key'] ?? '' );
			$row['requested_variant_snapshot'] = (string) ( $source['requested_variant_snapshot'] ?? '' );
			$snapshot = json_decode( (string) $row['requested_variant_snapshot'], true );
			if ( is_array( $snapshot ) && ! empty( $snapshot['label'] ) ) {
				$row['requested_vehicle_label'] = (string) $snapshot['label'];
			} elseif ( 0 === (int) $row['requested_vehicle_id'] && '' === trim( (string) $row['requested_variant_snapshot'] ) ) {
				// Never expose the arbitrary first vehicle selected by the legacy projection.
				$row['requested_vehicle_label'] = '';
			}
		}
		unset( $row );
		return $rows;
	}

	public static function count_for_current_user( array $filters = array() ): int {
		global $wpdb;
		if ( ! self::can_view_current_user() ) { return 0; }
		$lead_table = Schema::table( 'leads' ); $customer_table = Schema::table( 'customers' );
		list( $scope, $args ) = self::lead_branch_predicate( 'l.branch_id' ); self::append_marketing_visibility_scope( $scope, $args ); $where = ' WHERE ' . $scope;
		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) { $like = '%' . $wpdb->esc_like( $search ) . '%'; $where .= ' AND (c.full_name LIKE %s OR c.mobile LIKE %s OR c.email LIKE %s OR CAST(l.id AS CHAR) LIKE %s)'; array_push( $args, $like, $like, $like, $like ); }
		$stage = sanitize_key( (string) ( $filters['stage'] ?? '' ) );
		if ( '' !== $stage && array_key_exists( $stage, self::STAGE_TRANSITIONS ) ) { $where .= ' AND l.stage=%s'; $args[] = $stage; }
		$priority = sanitize_key( (string) ( $filters['priority'] ?? '' ) );
		if ( '' !== $priority && in_array( $priority, array( 'low', 'normal', 'high', 'urgent' ), true ) ) { $where .= ' AND l.priority=%s'; $args[] = $priority; }
		if ( array_key_exists( 'branch_id', $filters ) && absint( $filters['branch_id'] ) > 0 ) {
			$branch_id = absint( $filters['branch_id'] );
			if ( ! BranchScope::allows( $branch_id ) && !( BranchScope::is_affiliate_self_viewer() && BranchScope::is_active( $branch_id ) ) ) { $where .= ' AND 1=0'; }
			else { $where .= ' AND l.branch_id=%d'; $args[] = $branch_id; }
		}
		$source = sanitize_key( (string) ( $filters['source'] ?? '' ) );
		if ( '' !== $source && in_array( $source, self::SOURCES, true ) ) { $where .= ' AND l.source=%s'; $args[] = $source; }
		$intake_type = sanitize_key( (string) ( $filters['intake_type'] ?? '' ) );
		if ( '' !== $intake_type && in_array( $intake_type, self::INTAKE_TYPES, true ) ) { $where .= ' AND l.intake_type=%s'; $args[] = $intake_type; }
		$work_type = sanitize_key( (string) ( $filters['work_type'] ?? '' ) );
		if ( in_array( $work_type, self::WORK_TYPES, true ) ) { $where .= ' AND l.work_type=%s'; $args[] = $work_type; }
		$service_status = sanitize_key( (string) ( $filters['service_status'] ?? '' ) );
		if ( 'service_request' === $work_type && in_array( $service_status, self::SERVICE_STATUSES, true ) ) { $where .= ' AND l.service_status=%s'; $args[] = $service_status; }
		$utm_source = sanitize_text_field( (string) ( $filters['utm_source'] ?? '' ) );
		if ( '' !== $utm_source ) { $where .= ' AND l.utm_source LIKE %s'; $args[] = '%' . $wpdb->esc_like( $utm_source ) . '%'; }
		$campaign = trim( (string) ( $filters['campaign'] ?? '' ) ); if ( '' !== $campaign ) { $where .= ' AND l.campaign LIKE %s'; $args[] = '%' . $wpdb->esc_like( $campaign ) . '%'; }
		$platform = sanitize_text_field( (string) ( $filters['platform'] ?? '' ) ); if ( '' !== $platform ) { $where .= ' AND l.platform=%s'; $args[] = $platform; }
		if ( ! empty( $filters['created_by'] ) ) { $where .= ' AND l.created_by=%d'; $args[] = absint( $filters['created_by'] ); }
		if ( ! empty( $filters['overdue'] ) ) { $where .= " AND l.next_action_at IS NOT NULL AND l.next_action_at<=%s AND l.outcome='open'"; $args[] = current_time( 'mysql', true ); }
		if ( array_key_exists( 'owner', $filters ) ) { $where .= ' AND l.owner_user_id=%d'; $args[] = absint( $filters['owner'] ); }
		self::append_lifecycle_filters( $where, $args, $filters );
		if ( ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'adc_view_customer_requests' ) ) { $where .= " AND (l.owner_user_id=%d OR l.created_by=%d OR (l.owner_user_id=0 AND l.stage='new'))"; $args[] = get_current_user_id(); $args[] = get_current_user_id(); }
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $lead_table . ' l INNER JOIN ' . $customer_table . ' c ON c.id=l.customer_id' . $where, $args ) );
	}

	private static function append_lifecycle_filters( string &$where, array &$args, array $filters ): void {
		global $wpdb;
		$from = isset( $filters['from'] ) && is_scalar( $filters['from'] ) ? (string) $filters['from'] : ''; $to = isset( $filters['to'] ) && is_scalar( $filters['to'] ) ? (string) $filters['to'] : '';
		if ( preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $from ) ) { $where .= ' AND l.created_at>=%s'; $args[] = $from . ' 00:00:00'; }
		if ( preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $to ) ) { $where .= ' AND l.created_at<%s'; $args[] = gmdate( 'Y-m-d H:i:s', strtotime( $to . ' +1 day' ) ); }
		$archived = isset( $filters['archived'] ) && is_scalar( $filters['archived'] ) ? strtolower( (string) $filters['archived'] ) : ''; $days = max( 0, (int) get_option( 'adc_lead_archive_days', 30 ) );
		if ( 'all' !== $archived ) {
		if ( '1' === $archived ) { $where .= ' AND (l.archived_at IS NOT NULL'; if ( $days > 0 ) { $where .= " OR (l.outcome<>'open' AND l.closed_at IS NOT NULL AND l.closed_at<%s)"; $args[] = gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ); } $where .= ')'; }
		else { $where .= ' AND l.archived_at IS NULL'; if ( $days > 0 ) { $where .= " AND NOT (l.outcome<>'open' AND l.closed_at IS NOT NULL AND l.closed_at<%s)"; $args[] = gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ); } }
		}
	}

	private static function month_start_utc(): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )
			->modify( 'first day of this month' )
			->setTime( 0, 0, 0 )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	private static function summary_query_error(): \WP_Error {
		return new \WP_Error( 'adc_lead_summary_query', __( 'Unable to load CRM summary metrics.', 'auto-dealership-core' ) );
	}

	/** Aggregate-only pipeline summary for report users without opportunity detail access. */
	private static function aggregate_pipeline_summary(): array|\WP_Error {
		global $wpdb;
		list( $scope, $scope_args ) = BranchScope::predicate( 'l.branch_id' );
		$now = current_time( 'mysql', true );
		$month_start = self::month_start_utc();
		$where = " WHERE $scope AND l.work_type='sales_opportunity'";
		$where_args = $scope_args;
		self::append_lifecycle_filters( $where, $where_args, array() );
		$sql = "SELECT COUNT(*) total,
				COALESCE(SUM(CASE WHEN l.stage='new' AND l.outcome='open' THEN 1 ELSE 0 END),0) new_count,
				COALESCE(SUM(CASE WHEN l.next_action_at IS NOT NULL AND l.next_action_at<=%s AND l.outcome='open' THEN 1 ELSE 0 END),0) overdue,
				COALESCE(SUM(CASE WHEN l.owner_user_id=0 AND l.outcome='open' THEN 1 ELSE 0 END),0) unassigned,
				COALESCE(SUM(CASE WHEN l.outcome='won' AND l.closed_at>=%s THEN l.sale_amount ELSE 0 END),0) month_sales_amount,
				COALESCE(SUM(CASE WHEN l.outcome='open' THEN l.sale_amount ELSE 0 END),0) open_value,
				COALESCE(SUM(CASE WHEN l.outcome='won' THEN 1 ELSE 0 END),0) won_count,
				COALESCE(SUM(CASE WHEN l.outcome<>'open' THEN 1 ELSE 0 END),0) closed_count
				FROM " . Schema::table( 'leads' ) . " l$where";
		$row = $wpdb->get_row( $wpdb->prepare( $sql, array_merge( array( $now, $month_start ), $where_args ) ), ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $row ) ) { return self::summary_query_error(); }
		$closed = (int) ( $row['closed_count'] ?? 0 );
		return array(
			'total' => (int) ( $row['total'] ?? 0 ),
			'new' => (int) ( $row['new_count'] ?? 0 ),
			'overdue' => (int) ( $row['overdue'] ?? 0 ),
			'unassigned' => (int) ( $row['unassigned'] ?? 0 ),
			'month_sales_amount' => (int) ( $row['month_sales_amount'] ?? 0 ),
			'open_value' => (int) ( $row['open_value'] ?? 0 ),
			'conversion_percent' => $closed > 0 ? round( 100 * (int) ( $row['won_count'] ?? 0 ) / $closed, 1 ) : 0,
		);
	}

	public static function pipeline_summary(): array|\WP_Error {
		global $wpdb;
		if ( ! self::can_view_current_user() ) {
			return ( current_user_can( 'adc_view_reports' ) || current_user_can( 'manage_options' ) ) ? self::aggregate_pipeline_summary() : array( 'total'=>0, 'new'=>0, 'overdue'=>0, 'unassigned'=>0, 'month_sales_amount'=>0, 'open_value'=>0, 'conversion_percent'=>0 );
		}
		$base = array();
		$total = self::count_for_current_user( array( 'work_type'=>'sales_opportunity' ) );
		if ( $wpdb->last_error ) { return self::summary_query_error(); }
		$base['total'] = $total;
		$base['new'] = self::count_for_current_user( array( 'stage' => 'new', 'work_type'=>'sales_opportunity' ) );
		if ( $wpdb->last_error ) { return self::summary_query_error(); }
		$base['overdue'] = self::count_for_current_user( array( 'overdue' => true, 'work_type'=>'sales_opportunity' ) );
		if ( $wpdb->last_error ) { return self::summary_query_error(); }
		$base['unassigned'] = self::count_for_current_user( array( 'owner' => 0, 'work_type'=>'sales_opportunity' ) );
		if ( $wpdb->last_error ) { return self::summary_query_error(); }
		list( $scope, $args ) = self::lead_branch_predicate( 'l.branch_id' );
		self::append_marketing_visibility_scope( $scope, $args );
		$month_start = self::month_start_utc();
		$metric_where = " WHERE $scope AND l.work_type='sales_opportunity'"; $metric_args = $args; self::append_lifecycle_filters( $metric_where, $metric_args, array() );
		$metrics = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN l.outcome='won' AND l.closed_at>=%s THEN l.sale_amount ELSE 0 END),0) month_sales_amount,COALESCE(SUM(CASE WHEN l.outcome='open' THEN l.sale_amount ELSE 0 END),0) open_value,SUM(l.outcome='won') won_count,SUM(l.outcome<>'open') closed_count FROM " . Schema::table( 'leads' ) . " l$metric_where", array_merge( array( $month_start ), $metric_args ) ), ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $metrics ) ) { return self::summary_query_error(); }
		$base['month_sales_amount'] = (int) ( $metrics['month_sales_amount'] ?? 0 );
		$base['open_value'] = (int) ( $metrics['open_value'] ?? 0 );
		$base['conversion_percent'] = ( (int) ( $metrics['closed_count'] ?? 0 ) > 0 ) ? round( 100 * (int) ( $metrics['won_count'] ?? 0 ) / (int) $metrics['closed_count'], 1 ) : 0;
		return $base;
	}

	/** Monthly sales goal and achieved value for a sales employee. */
	public static function monthly_goal_progress( int $user_id = 0 ): array {
		global $wpdb;
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$goal = absint( get_user_meta( $user_id, 'adc_monthly_sales_goal', true ) );
		$start = gmdate( 'Y-m-01 00:00:00' );
		$end = gmdate( 'Y-m-01 00:00:00', strtotime( '+1 month', strtotime( $start ) ) );
		$achieved = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(sale_amount),0) FROM ' . Schema::table( 'leads' ) . " WHERE owner_user_id=%d AND outcome='won' AND closed_at>=%s AND closed_at<%s", $user_id, $start, $end ) );
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'leads' ) . " WHERE owner_user_id=%d AND outcome='won' AND closed_at>=%s AND closed_at<%s", $user_id, $start, $end ) );
		return array( 'goal' => $goal, 'achieved' => $achieved, 'won_count' => $count, 'percent' => $goal > 0 ? min( 100, round( 100 * $achieved / $goal, 1 ) ) : 0 );
	}

	/** Persist the archive state so old closed leads are not evaluated on every CRM request. */
	public static function archive_closed_leads(): int {
		global $wpdb;
		$days = absint( get_option( 'adc_lead_archive_days', 30 ) );
		if ( $days < 1 ) { return 0; }
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return max( 0, (int) $wpdb->query( $wpdb->prepare( "UPDATE " . Schema::table( 'leads' ) . " SET archived_at=%s,updated_at=%s WHERE archived_at IS NULL AND outcome<>'open' AND closed_at IS NOT NULL AND closed_at<%s", current_time( 'mysql', true ), current_time( 'mysql', true ), $cutoff ) ) );
	}

	public static function find_for_current_user( int $lead_id ) {
		global $wpdb;
		if ( $lead_id < 1 || ! self::can_view_current_user() ) { return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) ); }
		list( $scope, $args ) = self::lead_branch_predicate( 'l.branch_id' );
		self::append_marketing_visibility_scope( $scope, $args );
		if ( ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'adc_view_customer_requests' ) ) { $scope .= " AND (l.owner_user_id=%d OR l.created_by=%d OR (l.owner_user_id=0 AND l.stage='new'))"; $args[] = get_current_user_id(); $args[] = get_current_user_id(); }
		$args[] = $lead_id;
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT l.id,l.customer_id,l.branch_id,l.owner_user_id,l.source,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.intake_type END intake_type,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.external_id END external_id,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.utm_source END utm_source,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.utm_medium END utm_medium,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.utm_content END utm_content,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.landing_page END landing_page,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.referrer_url END referrer_url,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.campaign END campaign,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE l.platform END platform,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN 0 ELSE l.created_by END created_by,l.referred_at,l.requested_car_id,l.revision,COALESCE((SELECT rv.id FROM ' . Schema::table( 'vehicles' ) . ' rv WHERE l.requested_car_id>0 AND rv.public_post_id>0 AND rv.public_post_id=l.requested_car_id ORDER BY rv.id ASC LIMIT 1),0) requested_vehicle_id,COALESCE((SELECT CONCAT(rv.stock_number," — ",rv.brand," ",rv.model," ",rv.model_year) FROM ' . Schema::table( 'vehicles' ) . ' rv WHERE l.requested_car_id>0 AND rv.public_post_id>0 AND rv.public_post_id=l.requested_car_id ORDER BY rv.id ASC LIMIT 1),"") requested_vehicle_label,COALESCE((SELECT s.vehicle_id FROM ' . Schema::table( 'sales' ) . ' s WHERE s.lead_id=l.id AND s.status NOT IN ("cancelled","rejected","void","returned","paid_sale_returned") ORDER BY s.id DESC LIMIT 1),0) actual_vehicle_id,l.stage,l.next_action_at,l.claimed_at,l.first_contact_at,l.priority,l.created_at,l.updated_at,c.full_name,c.mobile,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE c.email END email,CASE WHEN l.owner_user_id=0 AND l.stage="new" THEN "" ELSE c.city END city FROM ' . Schema::table( 'leads' ) . ' l INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=l.customer_id WHERE ' . $scope . ' AND l.id=%d', $args ), ARRAY_A );
		return $row ? self::canonicalize_vehicle_projections( array( $row ) )[0] : new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) );
	}

	/**
	 * Returns the people responsible for a visible opportunity without copying
	 * WordPress user data into the CRM lead row.
	 *
	 * Internal staff may see staff phone numbers only within their existing lead
	 * visibility scope. Affiliate self-view remains name-only for other staff.
	 */
	public static function opportunity_participants( array $lead ): array {
		if ( ! BranchScope::can_view_lead( $lead ) ) {
			return array();
		}
		global $wpdb;
		$creator_id = absint( $lead['created_by'] ?? 0 );
		$owner_id = absint( $lead['owner_user_id'] ?? 0 );
		$current_user_id = get_current_user_id();
		$is_affiliate = BranchScope::is_affiliate_self_viewer( $current_user_id );
		$can_view_staff_contacts = ! $is_affiliate && (
			BranchScope::is_global( $current_user_id )
			|| current_user_can( 'adc_view_branch_leads' )
			|| current_user_can( 'adc_view_marketing_team_leads' )
			|| $current_user_id === $creator_id
			|| $current_user_id === $owner_id
		);
		$branch_id = absint( $lead['branch_id'] ?? 0 );
		$branch_name = $branch_id > 0 ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Schema::table( 'branches' ) . ' WHERE id=%d LIMIT 1', $branch_id ) ) : '';

		$person = static function ( int $user_id, string $empty_label ) use ( $can_view_staff_contacts, $current_user_id, $is_affiliate, $branch_name ): array {
			if ( $user_id < 1 ) {
				return array( 'id'=>0, 'name'=>$empty_label, 'phone'=>'', 'phone_href'=>'', 'phone_visible'=>false, 'role'=>'', 'branch_name'=>$branch_name, 'active'=>false );
			}
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return array( 'id'=>$user_id, 'name'=>__( 'User record unavailable', 'auto-dealership-core' ), 'phone'=>'', 'phone_href'=>'', 'phone_visible'=>false, 'role'=>'', 'branch_name'=>$branch_name, 'active'=>false );
			}
			$phone = trim( (string) get_user_meta( $user_id, 'car_dealer_phone', true ) );
			$phone_href = preg_replace( '/[^0-9+]/', '', $phone );
			$phone_visible = ( $can_view_staff_contacts || $current_user_id === $user_id ) && ( ! $is_affiliate || $current_user_id === $user_id );
			$roles = array();
			foreach ( (array) $user->roles as $role ) {
				$roles[] = \AutoDealership\Core\Capabilities::role_label( (string) $role );
			}
			return array(
				'id' => $user_id,
				'name' => (string) $user->display_name,
				'phone' => $phone_visible ? $phone : '',
				'phone_href' => $phone_visible ? $phone_href : '',
				'phone_visible' => $phone_visible,
				'role' => implode( ', ', array_filter( $roles ) ),
				'branch_name' => $branch_name,
				'active' => '1' !== (string) get_user_meta( $user_id, 'adc_suspended', true ),
			);
		};

		return array(
			'creator' => $person( $creator_id, __( 'System-generated intake', 'auto-dealership-core' ) ),
			'assignee' => $person( $owner_id, __( 'Unassigned', 'auto-dealership-core' ) ),
			'can_view_staff_contacts' => $can_view_staff_contacts,
		);
	}

	/** Activity content uses the same read scope as the lead list. */
	public static function activity_history( int $lead_id, int $page = 1, int $per_page = 50 ) {
		global $wpdb;
		if ( ! self::can_view_current_user() ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية عرض الفرص.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$lead_access = $wpdb->get_row( $wpdb->prepare( 'SELECT branch_id,owner_user_id,created_by,affiliate_user_id,work_type FROM ' . Schema::table( 'leads' ) . ' WHERE id=%d LIMIT 1', $lead_id ), ARRAY_A );
		if ( ! is_array( $lead_access ) || ! BranchScope::can_view_lead( $lead_access ) ) {
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) );
		}
		list( $scope, $args ) = self::lead_branch_predicate( 'l.branch_id' );
		self::append_marketing_visibility_scope( $scope, $args );
		$visible_scope = $scope;
		$visible_args = $args;
		if ( ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'adc_view_customer_requests' ) ) {
			$scope .= ' AND (l.owner_user_id=%d OR l.created_by=%d)'; $args[] = get_current_user_id(); $args[] = get_current_user_id();
			// Unassigned new leads can be opened, but their history is only for the assigned employee or creator.
			$visible_scope .= " AND (l.owner_user_id=%d OR l.created_by=%d OR (l.owner_user_id=0 AND l.stage='new'))"; $visible_args[] = get_current_user_id(); $visible_args[] = get_current_user_id();
		}
		$args[] = $lead_id;
		$visible_args[] = $lead_id;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT l.id FROM ' . Schema::table( 'leads' ) . " l WHERE $visible_scope AND l.id=%d", $visible_args ) ) ) {
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) );
		}
		$per_page = min( 100, max( 1, $per_page ) );
		$args[] = $per_page; $args[] = ( max( 1, $page ) - 1 ) * $per_page;
		// Reapply scope to the content query; reassignment between reads cannot expose notes.
		$sql = 'SELECT a.id,a.lead_id,a.actor_user_id,a.type,a.notes,a.result,a.occurred_at,a.next_action_at,a.created_at FROM ' . Schema::table( 'activities' ) . ' a INNER JOIN ' . Schema::table( 'leads' ) . " l ON l.id=a.lead_id WHERE $scope AND l.id=%d ORDER BY a.id DESC LIMIT %d OFFSET %d";
		$items = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return $wpdb->last_error ? new \WP_Error( 'adc_activity_unavailable', __( 'تعذر تحميل سجل المتابعة.', 'auto-dealership-core' ), array( 'status'=>503 ) ) : ( $items ?: array() );
	}

	/** Records the first real customer contact and advances the lead atomically. */
	public static function record_first_contact( int $lead_id, string $type, string $contacted_at, string $result, string $notes, string $next_action_at = '', int $revision = 0 ) {
		global $wpdb;
		$type = sanitize_key( $type );
		$result = sanitize_textarea_field( $result );
		$notes = sanitize_textarea_field( $notes );
		if ( ! in_array( $type, array( 'call', 'whatsapp', 'email', 'meeting', 'other' ), true ) || '' === trim( $result ) || '' === trim( $notes ) ) {
			return new \WP_Error( 'adc_invalid_first_contact', __( 'نوع التواصل والنتيجة والملاحظات مطلوبة.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		$local_contact = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $contacted_at, wp_timezone() );
		$parse_errors = \DateTimeImmutable::getLastErrors();
		if ( ! $local_contact || ( is_array( $parse_errors ) && ( $parse_errors['warning_count'] || $parse_errors['error_count'] ) ) || $local_contact->format( 'Y-m-d\TH:i' ) !== $contacted_at || $local_contact->getTimestamp() > time() ) {
			return new \WP_Error( 'adc_invalid_contact_time', __( 'تاريخ ووقت التواصل غير صالحين.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		$due = null;
		if ( '' !== $next_action_at ) {
			$due_timestamp = self::input_datetime_to_utc( $next_action_at, true );
			if ( false === $due_timestamp || null === $due_timestamp ) {
				return new \WP_Error( 'adc_invalid_follow_up', __( 'موعد المتابعة يجب أن يكون في المستقبل.', 'auto-dealership-core' ), array( 'status' => 400 ) );
			}
			$due = gmdate( 'Y-m-d H:i:s', $due_timestamp );
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$lead_table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage,first_contact_at,revision,work_type FROM $lead_table WHERE id=%d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( ! $lead || 'assigned' !== $lead['stage'] || ! BranchScope::can_manage_lead( $lead ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status' => 404 ) );
		}
		if ( $revision > 0 && $revision !== (int) $lead['revision'] ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_stale', __( 'تغيرت الفرصة في نافذة أخرى. أعد تحميلها قبل المتابعة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		if ( null !== $lead['first_contact_at'] ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_first_contact_exists', __( 'تم تسجيل أول تواصل لهذه الفرصة مسبقًا.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		$now = current_time( 'mysql', true );
		$occurred_at = $local_contact->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$inserted = $wpdb->insert(
			Schema::table( 'activities' ),
			array( 'lead_id'=>$lead_id, 'actor_user_id'=>get_current_user_id(), 'type'=>$type, 'notes'=>$notes, 'result'=>$result, 'occurred_at'=>$occurred_at, 'next_action_at'=>$due, 'created_at'=>$now ),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$activity_id = (int) $wpdb->insert_id;
		$contact_changes = array( 'stage'=>'contacted', 'first_contact_at'=>$occurred_at, 'first_contact_activity_id'=>$activity_id, 'next_action_at'=>$due, 'revision'=>(int) $lead['revision'] + 1, 'updated_at'=>$now );
		$contact_formats = array( '%s', '%s', '%d', '%s', '%d', '%s' );
		if ( 'service_request' === (string) ( $lead['work_type'] ?? '' ) ) { $contact_changes['service_status'] = 'in_progress'; $contact_formats[] = '%s'; }
		$updated = 1 === $inserted ? $wpdb->update(
			$lead_table,
			$contact_changes,
			array( 'id'=>$lead_id, 'stage'=>'assigned', 'first_contact_at'=>null ),
			$contact_formats,
			array( '%d', '%s', '%s' )
		) : false;
		$history = 1 === $updated && self::record_stage_transition( $lead_id, (int) $lead['branch_id'], (int) $lead['owner_user_id'], get_current_user_id(), 'assigned', 'contacted', $now );
		if ( 1 !== $inserted || 1 !== $updated || ! $history || ! Transaction::commit( static fn() => AuditLog::record( 'lead.first_contact_recorded', 'lead', $lead_id, '', array( 'stage'=>'assigned' ), array( 'stage'=>'contacted', 'activity_id'=>$activity_id, 'contact_type'=>$type, 'occurred_at'=>$occurred_at ) ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_first_contact_failed', __( 'تعذر حفظ سجل التواصل الأول.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		return array( 'id'=>$lead_id, 'stage'=>'contacted', 'activity_id'=>$activity_id, 'first_contact_at'=>$occurred_at, 'revision'=>(int) $lead['revision'] + 1 );
	}

	public static function update_stage( int $lead_id, string $to, string $reason = '', int $sale_amount = 0, int $vehicle_id = 0, string $payment_method = '', string $invoice_reference = '', string $next_action_at = '', string $lost_competitor = '', int $lost_comparative_price = 0, string $closure_reason_code = '', int $revision = 0, string $transition_code = '' ) {
		global $wpdb;
		$user_id = get_current_user_id();
		$to = sanitize_key( $to );
		$reason = sanitize_textarea_field( $reason );
		if ( ! current_user_can( 'adc_manage_own_leads' ) && ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية تحديث الفرصة.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		if ( ! array_key_exists( $to, self::STAGE_TRANSITIONS ) || ( 'lost' === $to && '' === $reason ) ) {
			return new \WP_Error( 'adc_invalid_lead_stage', __( 'المرحلة غير صالحة أو سبب الخسارة مطلوب.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,customer_id,branch_id,owner_user_id,stage,outcome,closure_reason_code,closed_stage,reopen_count,first_contact_at,lost_reason,legacy_request_type,legacy_request_id,requested_car_id,requested_variant_key,requested_variant_snapshot,requested_vehicle_id,final_vehicle_id,revision,opportunity_type,work_type,source,created_by,affiliate_user_id,consent_marketing FROM $table WHERE id = %d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( ! $lead || ! BranchScope::can_manage_lead( $lead ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status' => 404 ) );
		}
		if ( 'sales_opportunity' !== (string) ( $lead['work_type'] ?? '' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_service_request_not_sales', __( 'طلبات خدمة العملاء لا تستخدم مراحل CRM. حوّل الطلب إلى سيارة أولًا لإنشاء فرصة بيع.', 'auto-dealership-core' ), array( 'status'=>409 ) );
		}
		if ( $revision > 0 && $revision !== (int) $lead['revision'] ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_stale', __( 'تغيرت الفرصة في نافذة أخرى. أعد تحميلها قبل المتابعة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		$vehicle_id = absint( $vehicle_id );
		$payment_method = sanitize_key( $payment_method );
		$invoice_reference = sanitize_text_field( $invoice_reference );
		$transition_code = sanitize_key( $transition_code );
		$lost_competitor = sanitize_text_field( $lost_competitor );
		$lost_comparative_price = absint( $lost_comparative_price );
		$closure_reason_code = self::normalize_closure_reason( $closure_reason_code );
		$transition_forms = self::transition_forms();
		if ( $transition_code && ( ! isset( $transition_forms[ $to ]['options'][ $transition_code ] ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_invalid_transition_choice', __( 'الخيار المحدد غير متوافق مع المرحلة المطلوبة.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		if ( 'lost' === $to && ! $closure_reason_code && preg_match( '/\A\[([a-z_]+)\]/', $reason, $match ) ) { $closure_reason_code = self::normalize_closure_reason( $match[1] ); }
		if ( 'lost' === $to && ! $closure_reason_code ) { $closure_reason_code = 'other'; }
		$recontact_at = null;
		$next_action_timestamp = null;
		if ( ! in_array( $to, array( 'lost', 'won' ), true ) && '' !== trim( $next_action_at ) ) {
			$next_action_timestamp = self::input_datetime_to_utc( $next_action_at, true );
			if ( false === $next_action_timestamp || null === $next_action_timestamp ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_invalid_follow_up_date', __( 'يجب أن يكون موعد المتابعة في المستقبل.', 'auto-dealership-core' ), array( 'status' => 400 ) );
			}
			$next_action_timestamp = gmdate( 'Y-m-d H:i:s', $next_action_timestamp );
		}
		if ( 'lost' === $to && '' !== trim( $next_action_at ) ) {
			$recontact_timestamp = self::input_datetime_to_utc( $next_action_at, true );
			if ( false === $recontact_timestamp || null === $recontact_timestamp ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_invalid_recontact_date', __( 'يجب أن يكون موعد إعادة التواصل في المستقبل.', 'auto-dealership-core' ), array( 'status' => 400 ) );
			}
			$recontact_at = gmdate( 'Y-m-d H:i:s', $recontact_timestamp );
		}
		if ( 'lost' === $to && in_array( $closure_reason_code, array( 'deferred', 'awaiting_customer' ), true ) && null === $recontact_at ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_recontact_required', __( 'يجب تحديد موعد مستقبلي لإعادة التواصل عند تأجيل الفرصة أو انتظار رد العميل.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		$from = $lead['stage'];
		if ( ! in_array( $to, self::STAGE_TRANSITIONS[ $from ] ?? array(), true ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_transition', __( 'الانتقال بين مراحل الفرصة غير مسموح.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		if ( 'lost' === $to && empty( $lead['first_contact_at'] ) && ! in_array( $closure_reason_code, self::PRE_CONTACT_CLOSURE_REASONS, true ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_first_contact_required', __( 'يجب تسجيل أول تواصل قبل إغلاق الفرصة بهذا السبب. استخدم سببًا مناسبًا لمرحلة ما قبل التواصل إذا لم يتم الوصول إلى العميل.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		if ( in_array( $to, array( 'contacted', 'qualified', 'quotation', 'finance', 'negotiation', 'reserved', 'won' ), true ) && empty( $lead['first_contact_at'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_first_contact_required', __( 'سجل أول تواصل فعلي قبل الانتقال إلى هذه المرحلة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		if ( in_array( $to, array( 'quotation', 'reserved', 'won' ), true ) && 'sales_opportunity' === (string) ( $lead['work_type'] ?? $lead['opportunity_type'] ) && empty( $lead['requested_car_id'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_opportunity_vehicle_required', __( 'يجب ربط فرصة البيع بسيارة قبل الوصول إلى هذه المرحلة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		if ( 'reserved' === $to ) {
			$commercial_path = $wpdb->get_var( $wpdb->prepare( "SELECT q.id FROM " . Schema::table( 'quotations' ) . " q INNER JOIN " . Schema::table( 'reservations' ) . " r ON r.vehicle_id=q.vehicle_id AND r.customer_id=q.customer_id AND r.lead_id=q.opportunity_id WHERE q.opportunity_id=%d AND q.status='approved' AND q.valid_until>=%s AND r.status='confirmed' AND r.expires_at>%s ORDER BY q.id DESC LIMIT 1 FOR UPDATE", $lead_id, gmdate( 'Y-m-d' ), current_time( 'mysql', true ) ) );
			if ( ! $commercial_path ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_offer_required_before_reservation', __( 'Create and approve a quotation linked to this opportunity, then confirm its reservation before moving it to the reserved stage.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
		}
		if ( 'new' === $to && 'lost' === $from && ( '' === $reason || ( ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_reopen_forbidden', __( 'إعادة فتح الفرصة المفقودة تتطلب صلاحية المدير وسببًا موثقًا.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		$linked_sale = null;
		$previous_vehicle_id = (int) $lead['final_vehicle_id'];
		if ( 'won' === $to ) {
			$linked_sale = $wpdb->get_row( $wpdb->prepare( "SELECT s.id,s.vehicle_id,s.sale_amount,s.status,s.quotation_id,s.reservation_id,q.status AS quote_status,q.customer_id AS quote_customer_id,r.status AS reservation_status,r.customer_id AS reservation_customer_id,v.branch_id,v.public_post_id FROM " . Schema::table( 'sales' ) . " s INNER JOIN " . Schema::table( 'quotations' ) . " q ON q.id=s.quotation_id INNER JOIN " . Schema::table( 'reservations' ) . " r ON r.id=s.reservation_id INNER JOIN " . Schema::table( 'vehicles' ) . " v ON v.id=s.vehicle_id WHERE s.lead_id=%d AND q.opportunity_id=%d AND s.status='approved' AND q.status='approved' AND r.status='converted_to_sale' AND s.customer_id=%d AND q.customer_id=%d AND r.customer_id=%d AND v.branch_id=%d ORDER BY s.id DESC LIMIT 1 FOR UPDATE", $lead_id, $lead_id, (int) $lead['customer_id'], (int) $lead['customer_id'], (int) $lead['customer_id'], (int) $lead['branch_id'] ), ARRAY_A );
			if ( ! $linked_sale ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_sale_workflow_required', __( 'The opportunity can be marked as won only after a linked quotation, reservation and approved sale exist. Payments and delivery are completed in their dedicated workspaces.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
			if ( ! self::vehicle_matches_opportunity( $lead, (int) $linked_sale['vehicle_id'] ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_sale_vehicle_mismatch', __( 'The approved sale is linked to a different vehicle or vehicle option than this opportunity. Correct the quotation and reservation before closing the opportunity.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
			$vehicle_id = (int) $linked_sale['vehicle_id'];
			$sale_amount = (int) $linked_sale['sale_amount'];
			$vehicle = array( 'id'=>$vehicle_id, 'branch_id'=>(int) $linked_sale['branch_id'], 'status'=>'sold', 'public_post_id'=>(int) $linked_sale['public_post_id'] );
		}
		if ( 'won' === $to && ! $linked_sale ) {
			if ( $sale_amount < 1 || ! in_array( $payment_method, array( 'cash', 'bank', 'card', 'finance', 'other' ), true ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_sale_details_required', __( 'مبلغ البيع وطريقة الدفع والمركبة مطلوبة لإغلاق الفرصة.', 'auto-dealership-core' ), array( 'status' => 400 ) );
			}
			$existing_sale = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . Schema::table( 'sales' ) . " WHERE lead_id=%d AND status NOT IN ('cancelled','rejected','void','returned','paid_sale_returned') ORDER BY id DESC LIMIT 1 FOR UPDATE", $lead_id ) );
			if ( $existing_sale ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_lead_sale_exists', __( 'لا يمكن إتمام البيع؛ توجد عملية بيع فعالة مرتبطة بهذه الفرصة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
			}
			// Public forms store the WordPress car page ID; sales store the operational vehicle ID.
			// Resolve the former before validating availability so a successful opportunity never
			// becomes visually detached from the vehicle that generated it.
			if ( ! $vehicle_id && ! empty( $lead['requested_vehicle_id'] ) ) { $vehicle_id = (int) $lead['requested_vehicle_id']; }
			if ( ! $vehicle_id && ! empty( $lead['requested_car_id'] ) ) { $vehicle_id = self::matching_vehicle_id( (int) $lead['requested_car_id'], (string) ( $lead['requested_variant_key'] ?? '' ), (int) $lead['branch_id'], array( 'available', 'reserved' ) ); }
			$legacy_table = $wpdb->prefix . 'car_dealer_' . ( 'booking' === (string) $lead['legacy_request_type'] ? 'bookings' : 'messages' );
			$legacy_vehicle = ( $lead['legacy_request_id'] && in_array( (string) $lead['legacy_request_type'], array( 'booking', 'message' ), true ) ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT car_id FROM $legacy_table WHERE id=%d", (int) $lead['legacy_request_id'] ) ) : 0;
			if ( ! $vehicle_id && $legacy_vehicle ) { $vehicle_id = self::matching_vehicle_id( $legacy_vehicle, (string) ( $lead['requested_variant_key'] ?? '' ), (int) $lead['branch_id'], array( 'available', 'reserved' ) ); }
			$vehicle = $wpdb->get_row( $wpdb->prepare( 'SELECT id,branch_id,status,public_post_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d FOR UPDATE', $vehicle_id ), ARRAY_A );
			if ( ! $vehicle || (int) $vehicle['branch_id'] !== (int) $lead['branch_id'] || ! in_array( $vehicle['status'], array( 'available', 'reserved' ), true ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_sale_vehicle_required', __( 'اختر مركبة متاحة من مخزون فرع الفرصة.', 'auto-dealership-core' ), array( 'status' => 409 ) );
			}
			$previous_vehicle_id = (int) $lead['final_vehicle_id'];
			$active_reservation = $wpdb->get_row( $wpdb->prepare( "SELECT id,customer_id,deposit_amount,payment_reference FROM " . Schema::table( 'reservations' ) . " WHERE vehicle_id=%d AND status='confirmed' ORDER BY id DESC LIMIT 1 FOR UPDATE", $vehicle_id ), ARRAY_A );
			if ( ( 'reserved' === $vehicle['status'] && ! $active_reservation ) || ( $active_reservation && (int) $active_reservation['customer_id'] !== (int) $lead['customer_id'] ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_sale_vehicle_reserved', __( 'المركبة محجوزة لعميل آخر أو لا يملك النظام حجزًا صالحًا لها.', 'auto-dealership-core' ), array( 'status' => 409 ) );
			}
			$now = current_time( 'mysql', true );
			if ( $active_reservation ) {
				$wpdb->update( Schema::table( 'reservations' ), array( 'status'=>'cancelled', 'deposit_refund_status'=>( (int) $active_reservation['deposit_amount'] > 0 ? 'pending_refund' : 'no_refund_due' ), 'updated_at'=>$now ), array( 'id'=>(int) $active_reservation['id'], 'status'=>'confirmed' ), array( '%s','%s','%s' ), array( '%d','%s' ) );
			}
			$vehicle_changed = $wpdb->update( Schema::table( 'vehicles' ), array( 'status'=>'sold', 'updated_at'=>$now ), array( 'id'=>$vehicle_id, 'status'=>$vehicle['status'] ), array( '%s','%s' ), array( '%d','%s' ) );
			$movement = 1 === $vehicle_changed ? $wpdb->insert( Schema::table( 'vehicle_movements' ), array( 'vehicle_id'=>$vehicle_id, 'from_branch_id'=>(int) $lead['branch_id'], 'to_branch_id'=>(int) $lead['branch_id'], 'from_status'=>$vehicle['status'], 'to_status'=>'sold', 'actor_user_id'=>$user_id, 'reason'=>'Lead #' . $lead_id . ' won', 'created_at'=>$now ), array( '%d','%d','%d','%s','%s','%d','%s','%s' ) ) : false;
			$commission_type = sanitize_key( (string) get_option( 'adc_employee_commission_type', 'none' ) );
			$commission_value = absint( get_option( 'adc_employee_commission_value', 0 ) );
			$employee_commission_amount = 'fixed' === $commission_type ? $commission_value : ( 'percentage' === $commission_type ? (int) round( $sale_amount * min( 10000, $commission_value ) / 10000 ) : 0 );
			$employee_commission_status = $employee_commission_amount > 0 ? 'pending_review' : 'disabled';
			// Direct CRM wins do not have a quotation row. Preserve the verified referral
			// attribution on the sale so delivery and historical repair can use the same
			// financial path as quotation-based sales.
			$affiliate_user_id = \AutoDealership\Marketing\AffiliateCommissionService::lead_affiliate_user_id( $lead );
			if ( $affiliate_user_id > 0 && (int) $lead['branch_id'] !== (int) $vehicle['branch_id'] ) { $affiliate_user_id = 0; }
			$affiliate_commission_amount = $affiliate_user_id > 0 ? ( \AutoDealership\Marketing\AffiliateCommissionService::configured_amount() ) : 0;
			$affiliate_currency_code = $affiliate_user_id > 0 ? \AutoDealership\Core\CurrencySettings::base_code() : '';
			$sale = $wpdb->insert( Schema::table( 'sales' ), array( 'quotation_id'=>0, 'reservation_id'=>(int) ( $active_reservation['id'] ?? 0 ), 'customer_id'=>(int) $lead['customer_id'], 'vehicle_id'=>$vehicle_id, 'status'=>'approved', 'owner_user_id'=>(int) $lead['owner_user_id'], 'lead_id'=>$lead_id, 'affiliate_user_id'=>$affiliate_user_id, 'affiliate_commission_amount'=>$affiliate_commission_amount, 'affiliate_currency_code'=>$affiliate_currency_code, 'sale_amount'=>$sale_amount, 'payment_method'=>$payment_method, 'employee_commission_amount'=>$employee_commission_amount, 'employee_commission_status'=>$employee_commission_status, 'invoice_reference'=>$invoice_reference, 'approved_by'=>$user_id, 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%d','%d','%d','%s','%d','%d','%d','%d','%s','%d','%s','%d','%s','%s','%d','%s','%s' ) );
			if ( 1 !== $vehicle_changed || false === $movement || 1 !== $sale ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'adc_sale_creation_failed', __( 'تعذر إنشاء سجل البيع وتحديث المخزون.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		}
		$now = current_time( 'mysql', true );
		$changes = array( 'stage'=>$to, 'revision'=>(int) $lead['revision'] + 1, 'updated_at'=>$now );
		$formats = array( '%s', '%d', '%s' );
		if ( 'lost' === $to ) { $changes['outcome'] = $closure_reason_code; $formats[] = '%s'; $changes['closure_reason_code'] = $closure_reason_code; $formats[] = '%s'; $changes['closed_stage'] = $from; $formats[] = '%s'; $changes['lost_reason'] = $reason; $formats[] = '%s'; $changes['lost_competitor'] = $lost_competitor; $formats[] = '%s'; $changes['lost_comparative_price'] = $lost_comparative_price; $formats[] = '%d'; $changes['next_action_at'] = $recontact_at; $formats[] = '%s'; }
		if ( 'won' === $to ) { $changes['outcome'] = 'won'; $formats[] = '%s'; $changes['closure_reason_code'] = 'won'; $formats[] = '%s'; $changes['closed_stage'] = $from; $formats[] = '%s'; }
		if ( 'won' === $to && empty( $lead['requested_car_id'] ) && ! empty( $vehicle['public_post_id'] ) ) { $changes['requested_car_id'] = (int) $vehicle['public_post_id']; $formats[] = '%d'; }
		if ( in_array( $to, array( 'won', 'lost' ), true ) ) { $changes['closed_at'] = $now; $formats[] = '%s'; }
		if ( 'won' === $to ) { $changes['next_action_at'] = null; $formats[] = '%s'; }
		if ( null !== $next_action_timestamp && 'won' !== $to ) { $changes['next_action_at'] = $next_action_timestamp; $formats[] = '%s'; }
		if ( 'won' === $to ) { $changes['sale_amount'] = max( 0, $sale_amount ); $formats[] = '%d'; }
		$won_vehicle_identity = null;
		if ( 'won' === $to && ! empty( $vehicle['id'] ) ) {
			$won_vehicle_identity = self::vehicle_variant_identity( (int) $vehicle['id'], (int) ( $vehicle['public_post_id'] ?? 0 ) );
			if ( is_wp_error( $won_vehicle_identity ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'adc_vehicle_identity_mismatch', __( 'تعذر تثبيت هوية المركبة قبل إتمام البيع.', 'auto-dealership-core' ), array( 'status'=>409 ) );
			}
		}
		if ( 'won' === $to ) {
			$changes['final_vehicle_id'] = (int) $vehicle_id; $formats[] = '%d';
			$changes['requested_vehicle_id'] = (int) $vehicle_id; $formats[] = '%d';
			if ( is_array( $won_vehicle_identity ) ) {
				$changes['requested_variant_key'] = (string) ( $won_vehicle_identity['key'] ?? '' ); $formats[] = '%s';
				$changes['requested_variant_snapshot'] = (string) ( $won_vehicle_identity['snapshot'] ?? '' ); $formats[] = '%s';
			}
		}
		if ( 'won' === $to && (int) ( $previous_vehicle_id ?? 0 ) !== (int) $vehicle_id ) { $changes['vehicle_changed_by'] = $user_id; $formats[] = '%d'; $changes['vehicle_changed_at'] = $now; $formats[] = '%s'; $changes['vehicle_change_reason'] = $reason ?: 'Vehicle selected when the opportunity was won.'; $formats[] = '%s'; }
		if ( 'new' === $to ) { $changes['owner_user_id'] = 0; $changes['claimed_at'] = null; $formats[] = '%d'; $formats[] = '%s'; }
		if ( 'new' === $to ) { $changes['outcome'] = 'open'; $formats[] = '%s'; $changes['closure_reason_code'] = ''; $formats[] = '%s'; $changes['lost_reason'] = ''; $formats[] = '%s'; $changes['lost_competitor'] = ''; $formats[] = '%s'; $changes['lost_comparative_price'] = 0; $formats[] = '%d'; $changes['next_action_at'] = null; $formats[] = '%s'; $changes['reopen_count'] = (int) $lead['reopen_count'] + 1; $formats[] = '%d'; $changes['last_reopened_at'] = $now; $formats[] = '%s'; }
		if ( 'lost' === $to ) {
			// Only cancel a reservation explicitly linked to this opportunity. A customer can have multiple independent opportunities.
			$release = $wpdb->get_row( $wpdb->prepare( "SELECT id,vehicle_id,deposit_amount,payment_reference FROM " . Schema::table( 'reservations' ) . " WHERE lead_id=%d AND customer_id=%d AND status='confirmed' ORDER BY id DESC LIMIT 1 FOR UPDATE", $lead_id, (int) $lead['customer_id'] ), ARRAY_A );
			if ( $release ) {
				$release_status = ( (int) $release['deposit_amount'] > 0 || '' !== $release['payment_reference'] ) ? 'hold' : 'available';
				$wpdb->update( Schema::table( 'reservations' ), array( 'status'=>'cancelled', 'deposit_refund_status'=>( $release_status === 'hold' ? 'pending_refund' : 'no_refund_due' ), 'updated_at'=>$now ), array( 'id'=>(int) $release['id'], 'status'=>'confirmed' ), array( '%s','%s','%s' ), array( '%d','%s' ) );
				$wpdb->update( Schema::table( 'vehicles' ), array( 'status'=>$release_status, 'updated_at'=>$now ), array( 'id'=>(int) $release['vehicle_id'], 'status'=>'reserved' ), array( '%s','%s' ), array( '%d','%s' ) );
			}
		}
		$updated = $wpdb->update( $table, $changes, array( 'id' => $lead_id ), $formats, array( '%d' ) );
		$history = 1 === $updated && self::record_stage_transition( $lead_id, (int) $lead['branch_id'], 'new' === $to ? 0 : (int) $lead['owner_user_id'], $user_id, $from, $to, $now );
		$vehicle_history = true;
		if ( 'won' === $to && (int) ( $previous_vehicle_id ?? 0 ) !== (int) $vehicle_id ) {
			$vehicle_history = 1 === $wpdb->insert( Schema::table( 'lead_vehicle_history' ), array( 'lead_id'=>$lead_id, 'from_vehicle_id'=>(int) ( $previous_vehicle_id ?? 0 ), 'to_vehicle_id'=>(int) $vehicle_id, 'reason'=>$reason ?: 'Vehicle selected when the opportunity was won.', 'actor_user_id'=>$user_id, 'stage'=>$from, 'created_at'=>$now ), array( '%d','%d','%d','%s','%d','%s','%s' ) );
		}
		$activity = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id' => $lead_id, 'actor_user_id' => $user_id, 'type' => 'stage_change', 'notes' => $reason, 'result' => $transition_code, 'created_at' => $now ), array( '%d', '%d', '%s', '%s', '%s', '%s' ) );
		if ( 1 !== $updated || ! $history || ! $vehicle_history || 1 !== $activity ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_update_failed', __( 'تعذر حفظ تحديث الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( ! Transaction::commit( static fn() => AuditLog::record( 'lead.stage_changed', 'lead', $lead_id, $reason, array( 'stage' => $from ), array( 'stage' => $to ) ) ) ) {
			return new \WP_Error( 'adc_lead_update_failed', __( 'تعذر توثيق تحديث الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( in_array( $to, array( 'won', 'lost' ), true ) && ! \AutoDealership\Operations\FollowUpNotifications::queue_lead_closed( $lead_id, (int) $lead['branch_id'], (int) $lead['owner_user_id'], $to, $now ) ) { error_log( 'Auto Dealership Core: failed to queue lead close notification #' . $lead_id ); }
		return array( 'id' => $lead_id, 'stage' => $to, 'revision' => (int) $lead['revision'] + 1, 'final_vehicle_id' => 'won' === $to ? (int) $vehicle_id : (int) $lead['final_vehicle_id'] );
	}

	public static function assign( int $lead_id, int $staff_id, string $reason = '' ) {
		global $wpdb;
		$reason = sanitize_textarea_field( $reason );
		$legacy_assignment_access = current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' );
		if ( ! current_user_can( 'adc_assign_marketing_leads' ) && ! $legacy_assignment_access ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية إسناد الفرص.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		$staff = get_userdata( $staff_id );
		$staff_branch = BranchScope::assigned_branch( $staff_id );
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$lead_table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage,source,created_by FROM $lead_table WHERE id = %d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( $lead && ! $legacy_assignment_access && (int) $lead['created_by'] < 1 ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_forbidden', __( 'This permission only allows assigning marketing leads.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		if ( $lead && 0 === (int) $lead['branch_id'] && ! current_user_can( 'manage_options' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_global_lead_admin_only', __( 'الفرص غير المرتبطة بفرع مخصصة للإدارة العليا فقط حتى تُسند إلى فرع صحيح.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		$assign_branch = $lead && 0 === (int) $lead['branch_id'] && current_user_can( 'manage_options' ) ? $staff_branch : (int) ( $lead['branch_id'] ?? 0 );
		if ( ! $lead || ! $staff || ! in_array( 'dealership_sales', (array) $staff->roles, true ) || ! \AutoDealership\Inventory\VehicleService::user_can_access_branch( (int) $lead['branch_id'] ) || ! \AutoDealership\Inventory\VehicleService::branch_exists( $assign_branch ) || $staff_branch !== $assign_branch || ( (int) $lead['owner_user_id'] > 0 && (int) $lead['owner_user_id'] !== $staff_id && '' === $reason ) || (int) $lead['owner_user_id'] === $staff_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_invalid_assignment', __( 'الموظف أو الفرع غير صالح للإسناد.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		$now = current_time( 'mysql', true );
		// claimed_at is also the current assignment timestamp. Refresh it on
		// reassignment so the opportunity detail never shows a stale owner date.
		$changes = array( 'owner_user_id'=>$staff_id, 'branch_id'=>$assign_branch, 'claimed_at'=>$now, 'updated_at'=>$now );
		$formats = array( '%d', '%d', '%s' );
		if ( 'new' === $lead['stage'] ) { $changes['stage'] = 'assigned'; $changes['claimed_at'] = $now; $formats[] = '%s'; $formats[] = '%s'; }
		$updated = $wpdb->update( $lead_table, $changes, array( 'id' => $lead_id ), $formats, array( '%d' ) );
		$history = 1 !== $updated || 'new' !== $lead['stage'] || self::record_stage_transition( $lead_id, $assign_branch, $staff_id, get_current_user_id(), 'new', 'assigned', $now );
		$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$lead_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'assignment', 'notes'=>'' !== $reason ? $reason : 'Initial manager assignment', 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
		if ( 1 !== $updated || ! $history || 1 !== $activity ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_assignment_failed', __( 'تعذر إسناد الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		if ( ! Transaction::commit( static fn() => AuditLog::record( 'lead.assigned', 'lead', $lead_id, $reason, array( 'owner_user_id' => (int) $lead['owner_user_id'], 'branch_id' => (int) $lead['branch_id'], 'stage'=>$lead['stage'] ), array( 'owner_user_id' => $staff_id, 'branch_id' => $assign_branch, 'stage'=> 'new' === $lead['stage'] ? 'assigned' : $lead['stage'] ) ) ) ) {
			return new \WP_Error( 'adc_assignment_failed', __( 'تعذر توثيق إسناد الفرصة.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		return array( 'id' => $lead_id, 'owner_user_id' => $staff_id, 'branch_id' => $assign_branch );
	}

	/** Returns an uncontacted claimed lead to its branch queue; managers only. */
	public static function release_assignment( int $lead_id, string $reason ) {
		global $wpdb;
		$reason = sanitize_textarea_field( $reason );
		$legacy_assignment_access = current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' );
		if ( '' === trim( $reason ) ) {
			return new \WP_Error( 'adc_assignment_reason_required', __( 'سبب تحرير الإسناد مطلوب.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		if ( ! current_user_can( 'adc_assign_marketing_leads' ) && ! $legacy_assignment_access ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية تحرير إسناد الفرصة.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		$table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,stage,first_contact_at,source,created_by FROM $table WHERE id=%d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( ! $lead || ! BranchScope::allows( (int) $lead['branch_id'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) );
		}
		if ( ! $legacy_assignment_access && (int) $lead['created_by'] < 1 ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_forbidden', __( 'This permission only allows releasing marketing lead assignments.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		if ( 0 === (int) $lead['owner_user_id'] || 'assigned' !== $lead['stage'] || null !== $lead['first_contact_at'] ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_assignment_state', __( 'لا يمكن إعادة هذه الفرصة إلى قائمة الاستلام بعد بدء التواصل أو تغير مرحلتها.', 'auto-dealership-core' ), array( 'status'=>409 ) );
		}
		$now = current_time( 'mysql', true );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET owner_user_id=0,stage='new',claimed_at=NULL,updated_at=%s WHERE id=%d AND owner_user_id=%d AND stage='assigned' AND first_contact_at IS NULL", $now, $lead_id, (int) $lead['owner_user_id'] ) );
		$history = 1 === $updated && self::record_stage_transition( $lead_id, (int) $lead['branch_id'], 0, get_current_user_id(), 'assigned', 'new', $now );
		$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$lead_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'assignment', 'notes'=>$reason, 'created_at'=>$now ), array( '%d','%d','%s','%s','%s' ) ) : false;
		if ( 1 !== $updated || ! $history || 1 !== $activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.assignment_released', 'lead', $lead_id, $reason, array( 'owner_user_id'=>(int) $lead['owner_user_id'], 'stage'=>'assigned' ), array( 'owner_user_id'=>0, 'stage'=>'new' ) ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_assignment_release_failed', __( 'تعذر تحرير إسناد الفرصة.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		return array( 'id'=>$lead_id, 'owner_user_id'=>0, 'stage'=>'new' );
	}

	public static function set_priority( int $lead_id, string $priority ) {
		global $wpdb;
		$priority = sanitize_key( $priority );
		if ( ! in_array( $priority, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
			return new \WP_Error( 'adc_invalid_lead_priority', __( 'أولوية الفرصة غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) );
		}
		if ( ! current_user_can( 'adc_manage_own_leads' ) && ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية تغيير أولوية الفرصة.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		$table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,priority FROM $table WHERE id=%d FOR UPDATE", $lead_id ), ARRAY_A );
		if ( ! $lead || ! BranchScope::can_manage_lead( $lead ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status'=>404 ) );
		}
		if ( $priority === $lead['priority'] ) {
			$wpdb->query( 'ROLLBACK' );
			return array( 'id'=>$lead_id, 'priority'=>$priority, 'updated'=>false );
		}
		$now = current_time( 'mysql', true );
		$updated = $wpdb->update( $table, array( 'priority'=>$priority, 'updated_at'=>$now ), array( 'id'=>$lead_id ), array( '%s', '%s' ), array( '%d' ) );
		$activity = 1 === $updated ? $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id'=>$lead_id, 'actor_user_id'=>get_current_user_id(), 'type'=>'priority_change', 'notes'=>'Priority changed to ' . $priority, 'created_at'=>$now ), array( '%d', '%d', '%s', '%s', '%s' ) ) : false;
		if ( 1 !== $updated || 1 !== $activity || ! Transaction::commit( static fn() => AuditLog::record( 'lead.priority_changed', 'lead', $lead_id, '', array( 'priority'=>$lead['priority'] ), array( 'priority'=>$priority ) ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_priority_failed', __( 'تعذر حفظ أولوية الفرصة.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		return array( 'id'=>$lead_id, 'priority'=>$priority, 'updated'=>true );
	}

	public static function add_activity( int $lead_id, string $type, string $notes, string $next_action_at = '' ) {
		global $wpdb;
		$can_manage_leads = current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'adc_manage_customer_requests' ) || current_user_can( 'manage_options' );
		$marketing_activity_only = ! $can_manage_leads && current_user_can( 'adc_add_marketing_activity' );
		if ( ! $can_manage_leads && ! $marketing_activity_only ) {
			return new \WP_Error( 'adc_forbidden', __( 'لا تملك صلاحية إضافة نشاط للفرصة.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$types = array( 'call', 'whatsapp', 'email', 'meeting', 'test_drive', 'quotation', 'follow_up', 'finance_request', 'reservation', 'sale', 'note' );
		if ( ! in_array( $type, $types, true ) || '' === trim( $notes ) ) {
			return new \WP_Error( 'adc_invalid_activity', __( 'نوع النشاط والملاحظة مطلوبان.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		if ( $marketing_activity_only && ! in_array( $type, array( 'call', 'whatsapp', 'email', 'meeting', 'follow_up', 'note' ), true ) ) {
			return new \WP_Error( 'adc_activity_forbidden', __( 'لا تملك صلاحية إضافة هذا النوع من النشاط.', 'auto-dealership-core' ), array( 'status'=>403 ) );
		}
		$due = null;
		if ( '' !== $next_action_at ) {
			$timestamp = self::input_datetime_to_utc( $next_action_at, true );
			if ( false === $timestamp || null === $timestamp ) {
				return new \WP_Error( 'adc_invalid_follow_up', __( 'موعد المتابعة غير صالح.', 'auto-dealership-core' ), array( 'status' => 400 ) );
			}
			$due = gmdate( 'Y-m-d H:i:s', $timestamp );
		}
		if ( ! Transaction::begin() ) {
			return new \WP_Error( 'adc_transaction_failed', __( 'تعذر بدء العملية.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$lead_table = Schema::table( 'leads' );
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id,branch_id,owner_user_id,source,created_by,affiliate_user_id FROM $lead_table WHERE id = %d FOR UPDATE", $lead_id ), ARRAY_A );
		$created_by = $lead ? (int) ( $lead['created_by'] ?? 0 ) : 0;
		$created_by_current_user = $lead && get_current_user_id() === $created_by;
		$created_by_marketing_team = $lead && current_user_can( 'adc_view_marketing_team_leads' ) && $created_by > 0;
		$can_add_to_marketing_lead = $marketing_activity_only && $lead && ( $created_by_current_user || $created_by_marketing_team || ( BranchScope::is_affiliate_self_viewer() && get_current_user_id() === (int) ( $lead['affiliate_user_id'] ?? 0 ) ) ) && BranchScope::can_view_lead( $lead );
		if ( ! $lead || ( ! $can_add_to_marketing_lead && ! BranchScope::can_manage_lead( $lead ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_lead_not_found', __( 'الفرصة غير موجودة أو لا تملك صلاحية الوصول إليها.', 'auto-dealership-core' ), array( 'status' => 404 ) );
		}
		$ok = $wpdb->insert( Schema::table( 'activities' ), array( 'lead_id' => $lead_id, 'actor_user_id' => get_current_user_id(), 'type' => $type, 'notes' => sanitize_textarea_field( $notes ), 'next_action_at' => $due, 'created_at' => current_time( 'mysql', true ) ), array( '%d', '%d', '%s', '%s', '%s', '%s' ) );
		if ( false === $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_activity_failed', __( 'تعذر حفظ النشاط.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$id = (int) $wpdb->insert_id;
		$changes = array( 'updated_at'=>current_time( 'mysql', true ) );
		if ( null !== $due ) { $changes['next_action_at'] = $due; }
		if ( false === $wpdb->update( $lead_table, $changes, array( 'id'=>$lead_id ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'adc_activity_failed', __( 'تعذر حفظ موعد المتابعة.', 'auto-dealership-core' ), array( 'status'=>500 ) );
		}
		if ( ! Transaction::commit( static fn() => AuditLog::record( 'lead.activity_added', 'lead', $lead_id, '', null, array( 'activity_id' => $id, 'type' => $type ) ) ) ) {
			return new \WP_Error( 'adc_activity_failed', __( 'تعذر توثيق النشاط.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		return array( 'id' => $id, 'lead_id' => $lead_id, 'type' => $type );
	}
}
