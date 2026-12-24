<?php
if ( PHP_SAPI !== 'cli' || ! preg_match( '/\Aadc_verify_[a-f0-9]{16}\z/', DB_NAME ) ) { exit( 1 ); }

use AutoDealership\Admin\InventoryIdentityPage;
use AutoDealership\Admin\InventoryWorkspacePage;
use AutoDealership\Admin\OperationsPages;
use AutoDealership\Admin\ReferencePage;
use AutoDealership\Admin\SupplierPage;
use AutoDealership\Admin\VehicleAcquisitionPage;
use AutoDealership\Branches\BranchService;
use AutoDealership\Database\Schema;
use AutoDealership\Inventory\OnyxImportService;
use AutoDealership\Inventory\VehicleAcquisitionService;
use AutoDealership\Inventory\VehicleService;
use AutoDealership\Purchasing\SupplierService;
use AutoDealership\Reference\ReferenceService;

global $wpdb;
$admin = (int) get_user_by( 'login', 'verify_admin' )->ID;
wp_set_current_user( $admin );
$now = current_time( 'mysql', true );
$model = array(
	'model_key'    => OnyxImportService::model_key( 'Reference test', 'Inventory model', 'Base', 2026 ),
	'brand'        => 'Reference test',
	'model'        => 'Inventory model',
	'trim_name'    => 'Base',
	'model_year'   => 2026,
	'public_post_id' => null,
	'created_at'   => $now,
);
if ( false === $wpdb->insert( Schema::table( 'catalog_models' ), $model ) ) { throw new RuntimeException( 'Cannot create inventory reference test model: ' . $wpdb->last_error ); }
$stock = Schema::table( 'onyx_stock' );
$stock_row = array(
	'source_identifier' => 'INV-REFERENCE-001',
	'model_id'          => (int) $wpdb->insert_id,
	'vehicle_id'        => null,
	'brand'             => $model['brand'],
	'model'             => $model['model'],
	'trim_name'         => $model['trim_name'],
	'model_year'        => $model['model_year'],
	'exterior_color'    => 'White',
	'interior_color'    => 'Black',
	'listed_price'      => 8500000,
	'supplier_name'     => 'Reference test supplier',
	'warehouse_name'    => 'Reference test warehouse',
	'notes'             => '',
	'stock_age'         => 1,
	'present'           => 1,
	'last_import_id'    => 0,
	'created_at'        => $now,
	'updated_at'        => $now,
);
if ( false === $wpdb->insert( $stock, $stock_row ) ) { throw new RuntimeException( 'Cannot create inventory reference test stock: ' . $wpdb->last_error ); }
$stock_id = (int) $wpdb->insert_id;
$branch = BranchService::create( array( 'code' => 'IRF-TEST', 'name' => 'Inventory reference test' ) );
if ( is_wp_error( $branch ) ) { throw new RuntimeException( 'Cannot create inventory reference test branch: ' . $branch->get_error_code() ); }
$brand = ReferenceService::create_brand( array( 'key' => 'irf-brand', 'name_ar' => 'علامة اختبار المرجع', 'name_en' => 'Reference test brand' ) );
if ( is_wp_error( $brand ) ) { throw new RuntimeException( 'Cannot create inventory reference test brand: ' . $brand->get_error_code() ); }
$location = ReferenceService::create_location( array( 'branch_id' => (int) $branch['id'], 'code' => 'IRF-LOCATION', 'name' => 'Inventory reference test location', 'type' => 'warehouse' ) );
if ( is_wp_error( $location ) ) { throw new RuntimeException( 'Cannot create inventory reference test location: ' . $location->get_error_code() ); }
$api_brand = ReferenceService::create_brand( array( 'key' => 'irf-api-brand', 'name_ar' => 'علامة اختبار الواجهة', 'name_en' => 'REST test brand' ) );
if ( is_wp_error( $api_brand ) ) { throw new RuntimeException( 'Cannot create REST reference test brand: ' . $api_brand->get_error_code() ); }
$api_location = ReferenceService::create_location( array( 'branch_id' => (int) $branch['id'], 'code' => 'IRF-API-LOCATION', 'name' => 'REST test location', 'type' => 'warehouse' ) );
if ( is_wp_error( $api_location ) ) { throw new RuntimeException( 'Cannot create REST reference test location: ' . $api_location->get_error_code() ); }
$user = get_user_by( 'id', $admin );
$user->add_cap( 'adc_transfer_inventory' );
$user->add_cap( 'adc_view_inventory' );
$user->add_cap( 'adc_manage_inventory' );
$user->add_cap( 'adc_move_vehicle_locations' );
$user->add_cap( 'adc_view_suppliers' );
$user->add_cap( 'adc_manage_suppliers' );
$user->add_cap( 'adc_view_vehicle_costs' );
$user->add_cap( 'adc_manage_vehicle_costs' );
$supplier = SupplierService::create( array( 'supplier_code' => 'IRF-SUPPLIER', 'display_name' => 'Inventory reference supplier' ) );
if ( is_wp_error( $supplier ) ) { throw new RuntimeException( 'Cannot create inventory reference test supplier: ' . $supplier->get_error_code() ); }
$vehicle = VehicleService::create( array( 'vin' => 'ABCDEFGHJKL000001', 'stock_number' => 'IRF-VEHICLE', 'brand' => 'Reference test', 'model' => 'Inventory model', 'trim' => 'Base', 'model_year' => 2026, 'condition' => 'new', 'branch_id' => (int) $branch['id'], 'retail_price' => 8500000 ) );
if ( is_wp_error( $vehicle ) ) { throw new RuntimeException( 'Cannot create inventory reference test vehicle: ' . $vehicle->get_error_code() ); }
$wpdb->update( Schema::table( 'vehicles' ), array( 'status' => 'available' ), array( 'id' => (int) $vehicle['id'] ) );

$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	++$checks;
	echo "PASS: $message\n";
};
$has_error = static function ( $result, string $code, int $status ): bool {
	if ( ! is_wp_error( $result ) || $code !== $result->get_error_code() ) { return false; }
	$data = $result->get_error_data();
	return is_array( $data ) && $status === (int) ( $data['status'] ?? 0 );
};
$vehicle_input = static function ( string $suffix, string $stock_number ) use ( $branch ): array {
	return array( 'vin' => 'ABCDEFGHJKL' . $suffix, 'stock_number' => $stock_number, 'brand' => 'Reference test', 'model' => 'Inventory model', 'trim' => 'Base', 'model_year' => 2026, 'condition' => 'new', 'branch_id' => (int) $branch['id'], 'retail_price' => 8500000 );
};
$rest_dispatch = static function ( string $version, string $method, string $route, array $body = array() ) {
	$request = new \WP_REST_Request( $method, '/auto-dealership/' . $version . $route );
	if ( $body ) { $request->set_body_params( $body ); }
	$response = rest_do_request( $request );
	if ( 'v2' === $version && $response instanceof \WP_REST_Response ) { $response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); }
	return $response;
};
$rest_error_is = static function ( $response, string $version, string $code, int $status ): bool {
	if ( ! $response instanceof \WP_REST_Response || $status !== $response->get_status() ) { return false; }
	$data = $response->get_data();
	$response_code = 'v2' === $version ? ( $data['error']['code'] ?? '' ) : ( $data['code'] ?? '' );
	return $code === $response_code;
};
$rest_has_error = static function ( $response, string $version, string $code ) use ( $rest_error_is ): bool {
	return $rest_error_is( $response, $version, $code, 503 );
};
$check(
	is_array( ReferenceService::active_brand_result( (int) $brand['id'] ) )
	&& is_array( ReferenceService::active_location_result( (int) $location['id'], (int) $branch['id'] ) )
	&& is_array( SupplierService::active_result( (int) $supplier['id'] ) ),
	'Active brands, locations and suppliers remain readable.'
);
$render_inventory = static function (): string {
	$_GET = array( 'page' => 'adc-inventory' );
	ob_start();
	try {
		InventoryWorkspacePage::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_intake = static function (): string {
	$_GET = array( 'page' => 'adc-inventory', 'new' => 1 );
	ob_start();
	try {
		OperationsPages::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_source_intake = static function () use ( $stock_id ): string {
	$_GET = array( 'page' => 'adc-inventory', 'new' => 1, 'source_id' => $stock_id );
	ob_start();
	try {
		OperationsPages::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_transfers = static function (): string {
	$_GET = array();
	ob_start();
	try {
		OperationsPages::render_transfers();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_identity_locations = static function (): string {
	$_GET = array( 'page' => 'adc-inventory-identity', 'section' => 'locations' );
	ob_start();
	try {
		InventoryIdentityPage::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_references = static function ( string $section ): string {
	$_GET = array( 'page' => 'adc-reference', 'section' => $section );
	ob_start();
	try {
		ReferencePage::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_suppliers = static function (): string {
	$_GET = array( 'page' => 'adc-suppliers' );
	ob_start();
	try {
		SupplierPage::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$render_acquisition = static function (): string {
	$_GET = array( 'page' => 'adc-vehicle-acquisition' );
	ob_start();
	try {
		VehicleAcquisitionPage::render();
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = array();
	}
};
$with_sql_failure = static function ( string $prefix, callable $render ) use ( $wpdb, $stock ) {
	$failure = static function ( string $query ) use ( $prefix, $stock ): string {
		return str_starts_with( $query, $prefix ) ? 'SELECT missing_inventory_failure FROM ' . $stock : $query;
	};
	$suppressed = $wpdb->suppress_errors( true );
	add_filter( 'query', $failure );
	try {
		return $render();
	} finally {
		remove_filter( 'query', $failure );
		$wpdb->suppress_errors( $suppressed );
	}
};

$normal_html = $render_inventory();
$check( str_contains( $normal_html, '<select name="branch_id"' ) && str_contains( $normal_html, 'value="adc_inventory_map"' ), 'Inventory branch filtering and warehouse mapping remain available when reference reads succeed.' );
$normal_intake_html = $render_intake();
$check( str_contains( $normal_intake_html, 'value="adc_create_vehicle"' ) && str_contains( $normal_intake_html, 'name="branch_id"' ), 'Vehicle intake remains available when the branch list loads successfully.' );
$normal_transfers_html = $render_transfers();
$check( str_contains( $normal_transfers_html, 'name="target_branch_id"' ) && str_contains( $normal_transfers_html, 'value="adc_transfer_vehicle"' ), 'Vehicle transfer forms remain available when the branch list loads successfully.' );
$branch_prefix = 'SELECT id,code,name,city FROM ' . Schema::table( 'branches' );
$branch_html = $with_sql_failure( $branch_prefix, $render_inventory );
$check( str_contains( $branch_html, 'تعذر تحميل قائمة الفروع' ) && ! str_contains( $branch_html, '<select name="branch_id"' ) && ! str_contains( $branch_html, 'value="adc_inventory_map"' ) && str_contains( $branch_html, 'adc-inventory-table' ), 'Branch-read failures are reported and withhold branch controls without hiding inventory.' );
$intake_html = $with_sql_failure( $branch_prefix, $render_intake );
$check( str_contains( $intake_html, 'أُوقف نموذج إضافة السيارة' ) && ! str_contains( $intake_html, 'value="adc_create_vehicle"' ), 'Vehicle intake reports branch-read failures and withholds creation without valid branch options.' );
$source_intake_html = $with_sql_failure( $branch_prefix, $render_source_intake );
$check( str_contains( $source_intake_html, 'if(!action)return;' ) && ! str_contains( $source_intake_html, 'value="adc_create_vehicle"' ), 'Onyx completion safely skips form initialization when branch-read failure withholds the form.' );
$transfers_html = $with_sql_failure( $branch_prefix, $render_transfers );
$check( str_contains( $transfers_html, 'أُوقف نموذج النقل' ) && ! str_contains( $transfers_html, 'name="target_branch_id"' ) && ! str_contains( $transfers_html, 'value="adc_transfer_vehicle"' ), 'Vehicle transfers report branch-read failures and withhold transfer forms.' );
$warehouse_html = $with_sql_failure( 'SELECT DISTINCT warehouse_name FROM ' . $stock, $render_inventory );
$check( str_contains( $warehouse_html, 'تعذر تحميل أسماء مخازن أونكس' ) && ! str_contains( $warehouse_html, 'value="adc_inventory_map"' ) && str_contains( $warehouse_html, 'adc-inventory-table' ), 'Warehouse-read failures are reported and withhold mapping without hiding inventory.' );
$normal_locations_html = $render_identity_locations();
$check( str_contains( $normal_locations_html, 'name="location_id"' ), 'Inventory location controls remain available when the physical-location list loads successfully.' );
$location_prefix = 'SELECT l.id,l.branch_id,l.code,l.name,l.location_type,l.active,b.name branch_name FROM ' . Schema::table( 'locations' );
$identity_locations_html = $with_sql_failure( $location_prefix, $render_identity_locations );
$check( str_contains( $identity_locations_html, 'تعذر تحميل المواقع' ) && ! str_contains( $identity_locations_html, 'value="adc_move_vehicle_location"' ), 'Inventory location-read failures are reported and withhold movement controls.' );
$normal_brands_html = $render_references( 'brands' );
$check( str_contains( $normal_brands_html, 'name="key"' ) && str_contains( $normal_brands_html, '<table class="widefat striped">' ), 'Brand creation and listing remain available when the brand list loads successfully.' );
$brand_prefix = 'SELECT id,brand_key,name_ar,name_en,active FROM ' . Schema::table( 'brands' );
$brands_html = $with_sql_failure( $brand_prefix, static function () use ( $render_references ): string { return $render_references( 'brands' ); } );
$brand_error_notice = __( 'تعذر تحميل قائمة العلامات التجارية؛ لم تُعرض القائمة على أنها فارغة. أعد المحاولة.', 'auto-dealership-core' );
$check( str_contains( $brands_html, $brand_error_notice ) && ! str_contains( $brands_html, '<table class="widefat striped">' ), 'Brand-read failures are surfaced instead of rendering an empty list.' );
$normal_suppliers_html = $render_suppliers();
$check( str_contains( $normal_suppliers_html, '<table class="widefat striped">' ) && ! str_contains( $normal_suppliers_html, 'Supplier records could not be loaded.' ), 'Supplier directory renders normally after a successful read.' );
$supplier_prefix = 'SELECT id,supplier_code,display_name,legal_name,country,tax_number,contact_name,contact_email,contact_phone,notes,active,created_at,updated_at FROM ' . Schema::table( 'suppliers' );
$suppliers_html = $with_sql_failure( $supplier_prefix, $render_suppliers );
$supplier_read_notice = __( 'Supplier records could not be loaded. Retry before using the directory.', 'auto-dealership-core' );
$supplier_empty_state = __( 'No suppliers have been entered. The empty state is expected until approved business data is available.', 'auto-dealership-core' );
$check( str_contains( $suppliers_html, $supplier_read_notice ) && ! str_contains( $suppliers_html, $supplier_empty_state ), 'Supplier directory distinguishes a failed read from a genuine empty list.' );
$normal_acquisition_html = $render_acquisition();
$check( str_contains( $normal_acquisition_html, 'value="adc_update_vehicle_acquisition"' ), 'Vehicle acquisition updates remain available when supplier options load successfully.' );
$acquisition_html = $with_sql_failure( $supplier_prefix, $render_acquisition );
$supplier_options_notice = __( 'Supplier options could not be loaded. Supplier assignments are unchanged; other acquisition fields remain editable.', 'auto-dealership-core' );
$check( str_contains( $acquisition_html, $supplier_options_notice ) && str_contains( $acquisition_html, 'value="adc_update_vehicle_acquisition"' ) && ! str_contains( $acquisition_html, 'name="supplier_id"' ) && str_contains( $acquisition_html, 'name="internal_notes"' ), 'Supplier read failures withhold supplier changes but keep other acquisition fields editable.' );
$supplier_request = new \WP_REST_Request( 'GET', '/auto-dealership/v1/suppliers' );
$supplier_response = rest_do_request( $supplier_request );
$check( $supplier_response instanceof \WP_REST_Response && 200 === $supplier_response->get_status() && is_array( $supplier_response->get_data() ), 'Supplier API preserves its successful response shape.' );
$supplier_api_response = $with_sql_failure( $supplier_prefix, static function () use ( $supplier_request ) { return rest_do_request( $supplier_request ); } );
$supplier_error_data = $supplier_api_response instanceof \WP_REST_Response ? $supplier_api_response->get_data() : null;
$check( $supplier_api_response instanceof \WP_REST_Response && 503 === $supplier_api_response->get_status() && 'adc_supplier_read_failed' === ( $supplier_error_data['code'] ?? '' ), 'Supplier API returns a service-unavailable error when its list query fails.' );
$supplier_v2_response = $rest_dispatch( 'v2', 'GET', '/suppliers' );
$supplier_v2_data = $supplier_v2_response instanceof \WP_REST_Response ? $supplier_v2_response->get_data() : array();
$check( $supplier_v2_response instanceof \WP_REST_Response && 200 === $supplier_v2_response->get_status() && true === ( $supplier_v2_data['success'] ?? false ) && is_array( $supplier_v2_data['data'] ?? null ), 'Supplier V2 API preserves its success envelope.' );
$supplier_v2_failure = $with_sql_failure( $supplier_prefix, static function () use ( $rest_dispatch ) { return $rest_dispatch( 'v2', 'GET', '/suppliers' ); } );
$check( $rest_has_error( $supplier_v2_failure, 'v2', 'adc_supplier_read_failed' ), 'Supplier V2 API preserves the 503 error envelope when its list query fails.' );
$supplier_error_ar = \AutoDealership\Core\Localization::with_language( 'ar', static function (): string { return __( 'Supplier records could not be loaded. Retry before using the directory.', 'auto-dealership-core' ); } );
$supplier_error_en = \AutoDealership\Core\Localization::with_language( 'en', static function (): string { return __( 'تعذر تحميل الموردين الآن.', 'auto-dealership-core' ); } );
$check( 'تعذر تحميل بيانات الموردين. أعد المحاولة قبل استخدام الدليل.' === $supplier_error_ar && 'Unable to load suppliers right now.' === $supplier_error_en, 'Supplier failure messages are translated in both product languages.' );
$reference_error_ar = \AutoDealership\Core\Localization::with_language( 'ar', static function (): string { return __( 'Reference data could not be loaded. Please retry.', 'auto-dealership-core' ); } );
$reference_error_en = \AutoDealership\Core\Localization::with_language( 'en', static function (): string { return __( 'تعذر تحميل بيانات المرجع. أعد المحاولة.', 'auto-dealership-core' ); } );
$check( 'تعذر تحميل بيانات المرجع. أعد المحاولة.' === $reference_error_ar && 'Reference data could not be loaded. Please retry.' === $reference_error_en, 'Reference read failure messages are translated in both product languages.' );
$brand_active_prefix = 'SELECT id,name_ar,name_en FROM ' . Schema::table( 'brands' ) . ' WHERE id=';
$brand_input = $vehicle_input( '000002', 'IRF-BRAND-READ-FAILURE' );
$brand_input['brand_id'] = (int) $brand['id'];
$brand_read_failure = $with_sql_failure( $brand_active_prefix, static function () use ( $brand_input ) { return VehicleService::create( $brand_input ); } );
$check( $has_error( $brand_read_failure, 'adc_reference_read_failed', 503 ), 'Vehicle creation distinguishes a brand query failure from an inactive brand.' );
$active_location_prefix = 'SELECT id,branch_id,name,location_type FROM ' . Schema::table( 'locations' ) . ' WHERE id=';
$location_input = $vehicle_input( '000003', 'IRF-LOCATION-READ-FAILURE' );
$location_input['location_id'] = (int) $location['id'];
$location_read_failure = $with_sql_failure( $active_location_prefix, static function () use ( $location_input ) { return VehicleService::create( $location_input ); } );
$check( $has_error( $location_read_failure, 'adc_reference_read_failed', 503 ), 'Vehicle creation distinguishes a location query failure from an inactive or out-of-branch location.' );
$move_read_failure = $with_sql_failure( $active_location_prefix, static function () use ( $vehicle, $location ) { return VehicleService::move_location( (int) $vehicle['id'], (int) $location['id'], 'Reference read failure test' ); } );
$vehicle_location = $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$check( $has_error( $move_read_failure, 'adc_reference_read_failed', 503 ) && ( null === $vehicle_location || 0 === (int) $vehicle_location ), 'Location movement reports read failures and rolls back without changing the vehicle.' );
$supplier_active_prefix = 'SELECT id,supplier_code,display_name,country FROM ' . Schema::table( 'suppliers' ) . ' WHERE id=';
$supplier_read_failure = $with_sql_failure( $supplier_active_prefix, static function () use ( $vehicle, $supplier ) { return VehicleAcquisitionService::update( (int) $vehicle['id'], array( 'supplier_id' => (int) $supplier['id'] ), 'Supplier read failure test' ); } );
$check( $has_error( $supplier_read_failure, 'adc_supplier_read_failed', 503 ), 'Acquisition updates distinguish a supplier query failure from an inactive supplier.' );
update_option( 'adc_base_currency_code', 'SAR', false );
$brand_api_input = $vehicle_input( '000011', 'IRF-REST-BRAND-FAILURE' );
$brand_api_input['brand_id'] = (int) $api_brand['id'];
foreach ( array( 'v1', 'v2' ) as $version ) {
	$brand_api_failure = $with_sql_failure( 'SELECT id,name_ar,name_en FROM ' . Schema::table( 'brands' ) . ' WHERE id=', static function () use ( $rest_dispatch, $version, $brand_api_input ) { return $rest_dispatch( $version, 'POST', '/vehicles', $brand_api_input ); } );
	$check( $rest_has_error( $brand_api_failure, $version, 'adc_reference_read_failed' ), strtoupper( $version ) . ' vehicle creation API preserves the 503 brand-read failure contract.' );
}
$brand_api_partial_writes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $brand_api_input['stock_number'] ) );
$brand_api_retry = $rest_dispatch( 'v1', 'POST', '/vehicles', $brand_api_input );
$brand_api_retry_data = $brand_api_retry instanceof \WP_REST_Response ? $brand_api_retry->get_data() : array();
$check( 0 === $brand_api_partial_writes && $brand_api_retry instanceof \WP_REST_Response && 200 === $brand_api_retry->get_status() && ! empty( $brand_api_retry_data['id'] ), 'Vehicle creation REST retry succeeds after the transient brand read failure without a partial first write.' );
$location_api_input = $vehicle_input( '000012', 'IRF-REST-LOCATION-FAILURE' );
$location_api_input['location_id'] = (int) $location['id'];
foreach ( array( 'v1', 'v2' ) as $version ) {
	$location_api_failure = $with_sql_failure( $active_location_prefix, static function () use ( $rest_dispatch, $version, $location_api_input ) { return $rest_dispatch( $version, 'POST', '/vehicles', $location_api_input ); } );
	$check( $rest_has_error( $location_api_failure, $version, 'adc_reference_read_failed' ), strtoupper( $version ) . ' vehicle creation API preserves the 503 location-read failure contract.' );
}
$location_api_partial_writes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $location_api_input['stock_number'] ) );
$check( 0 === $location_api_partial_writes, 'Location-read failures through REST leave no partially created vehicle.' );
$move_api_input = array( 'location_id' => (int) $api_location['id'], 'reason' => 'REST location read failure test' );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$move_api_failure = $with_sql_failure( $active_location_prefix, static function () use ( $rest_dispatch, $version, $vehicle, $move_api_input ) { return $rest_dispatch( $version, 'POST', '/vehicles/' . (int) $vehicle['id'] . '/location', $move_api_input ); } );
	$check( $rest_has_error( $move_api_failure, $version, 'adc_reference_read_failed' ), strtoupper( $version ) . ' vehicle location API preserves the 503 reference-read failure contract.' );
}
$move_api_location_after_failure = $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$move_api_retry = $rest_dispatch( 'v2', 'POST', '/vehicles/' . (int) $vehicle['id'] . '/location', $move_api_input );
$move_api_retry_data = $move_api_retry instanceof \WP_REST_Response ? $move_api_retry->get_data() : array();
$check( ( null === $move_api_location_after_failure || 0 === (int) $move_api_location_after_failure ) && $move_api_retry instanceof \WP_REST_Response && 200 === $move_api_retry->get_status() && true === ( $move_api_retry_data['success'] ?? false ) && (int) ( $move_api_retry_data['data']['location_id'] ?? 0 ) === (int) $api_location['id'], 'Location REST retry succeeds after a transient failure and the V2 envelope contains the committed location.' );
$acquisition_api_request = array( 'acquisition' => array( 'supplier_id' => (int) $supplier['id'] ), 'reason' => 'REST supplier read failure test' );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$acquisition_api_failure = $with_sql_failure( $supplier_active_prefix, static function () use ( $rest_dispatch, $version, $vehicle, $acquisition_api_request ) { return $rest_dispatch( $version, 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $acquisition_api_request ); } );
	$check( $rest_has_error( $acquisition_api_failure, $version, 'adc_supplier_read_failed' ), strtoupper( $version ) . ' acquisition API preserves the 503 supplier-read failure contract.' );
}
$acquisition_supplier_after_failure = $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$acquisition_api_retry = $rest_dispatch( 'v1', 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $acquisition_api_request );
$acquisition_api_retry_data = $acquisition_api_retry instanceof \WP_REST_Response ? $acquisition_api_retry->get_data() : array();
$acquisition_supplier_after_retry = $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$check( ( null === $acquisition_supplier_after_failure || 0 === (int) $acquisition_supplier_after_failure ) && $acquisition_api_retry instanceof \WP_REST_Response && 200 === $acquisition_api_retry->get_status() && ! empty( $acquisition_api_retry_data['updated'] ) && (int) $acquisition_supplier_after_retry === (int) $supplier['id'], 'Acquisition REST retry assigns the supplier only after the transient read succeeds.' );
$invalid_vehicle_input = $vehicle_input( '000014', 'IRF-REST-INVALID-VEHICLE' );
$invalid_vehicle_input['brand_id'] = (int) $api_brand['id'];
$invalid_vehicle_input['model'] = '';
$invalid_location_move_input = array( 'location_id' => (int) $api_location['id'] );
$invalid_acquisition_input = array( 'acquisition' => array( 'supplier_id' => 'not-a-supplier-id' ), 'reason' => 'Invalid supplier input test' );
$vehicle_location_before_invalid_requests = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$supplier_before_invalid_requests = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$invalid_vehicle_response = $rest_dispatch( $version, 'POST', '/vehicles', $invalid_vehicle_input );
	$check( $rest_error_is( $invalid_vehicle_response, $version, 'adc_invalid_vehicle', 400 ), strtoupper( $version ) . ' vehicle API rejects an invalid model with HTTP 400.' );
	$missing_move_reason_response = $rest_dispatch( $version, 'POST', '/vehicles/' . (int) $vehicle['id'] . '/location', $invalid_location_move_input );
	$check( $rest_error_is( $missing_move_reason_response, $version, 'rest_missing_callback_param', 400 ), strtoupper( $version ) . ' location API rejects a missing required reason with HTTP 400.' );
	$invalid_acquisition_response = $rest_dispatch( $version, 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $invalid_acquisition_input );
	$check( $rest_error_is( $invalid_acquisition_response, $version, 'adc_acquisition_invalid', 400 ), strtoupper( $version ) . ' acquisition API rejects a malformed supplier identifier with HTTP 400.' );
}
$invalid_vehicle_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $invalid_vehicle_input['stock_number'] ) );
$vehicle_location_after_invalid_requests = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$supplier_after_invalid_requests = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$check( 0 === $invalid_vehicle_count && $vehicle_location_before_invalid_requests === $vehicle_location_after_invalid_requests && $supplier_before_invalid_requests === $supplier_after_invalid_requests, 'Invalid REST payloads do not create or alter inventory records.' );
$original_user_id = get_current_user_id();
$unprivileged_user_id = wp_insert_user( array( 'user_login' => 'irf-rest-unprivileged', 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ) );
if ( is_wp_error( $unprivileged_user_id ) ) { throw new RuntimeException( 'Cannot create REST permissions test user: ' . $unprivileged_user_id->get_error_code() ); }
wp_set_current_user( (int) $unprivileged_user_id );
$unauthorized_vehicle_input = $vehicle_input( '000013', 'IRF-REST-FORBIDDEN' );
$unauthorized_vehicle_input['brand_id'] = (int) $api_brand['id'];
foreach ( array( 'v1', 'v2' ) as $version ) {
	$vehicle_forbidden = $rest_dispatch( $version, 'POST', '/vehicles', $unauthorized_vehicle_input );
	$check( $rest_error_is( $vehicle_forbidden, $version, 'rest_forbidden', 403 ), strtoupper( $version ) . ' vehicle creation API denies users without inventory-management permission.' );
	$acquisition_forbidden = $rest_dispatch( $version, 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $acquisition_api_request );
	$check( $rest_error_is( $acquisition_forbidden, $version, 'rest_forbidden', 403 ), strtoupper( $version ) . ' acquisition API denies users without vehicle-cost permission.' );
}
wp_set_current_user( $original_user_id );
$unauthorized_vehicle_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $unauthorized_vehicle_input['stock_number'] ) );
$check( 0 === $unauthorized_vehicle_count, 'Denied vehicle creation requests make no database writes.' );
$foreign_branch = BranchService::create( array( 'code' => 'IRF-FOREIGN', 'name' => 'Inventory reference out-of-scope test' ) );
if ( is_wp_error( $foreign_branch ) ) { throw new RuntimeException( 'Cannot create out-of-scope branch for REST tests: ' . $foreign_branch->get_error_code() ); }
$scoped_user = get_user_by( 'id', (int) $unprivileged_user_id );
$scoped_user->add_cap( 'adc_manage_inventory' );
$scoped_user->add_cap( 'adc_move_vehicle_locations' );
$scoped_user->add_cap( 'adc_manage_vehicle_costs' );
$scoped_user->add_cap( 'adc_transfer_inventory' );
update_user_meta( (int) $unprivileged_user_id, 'adc_branch_id', (int) $foreign_branch['id'] );
update_user_meta( (int) $unprivileged_user_id, 'adc_branch_ids', array( (int) $foreign_branch['id'] ) );
\AutoDealership\Security\BranchScope::clear_cache();
wp_set_current_user( (int) $unprivileged_user_id );
$out_of_scope_vehicle_input = $vehicle_input( '000015', 'IRF-REST-OUT-OF-SCOPE' );
$out_of_scope_vehicle_input['brand_id'] = (int) $api_brand['id'];
$out_of_scope_move_input = array( 'location_id' => (int) $api_location['id'], 'reason' => 'Out-of-scope REST test' );
$out_of_scope_acquisition_input = array( 'acquisition' => array( 'internal_notes' => 'must remain unchanged' ), 'reason' => 'Out-of-scope REST test' );
$out_of_scope_transfer_input = array( 'target_branch_id' => (int) $foreign_branch['id'], 'reason' => 'Out-of-scope REST transfer test' );
$vehicle_location_before_out_of_scope = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$vehicle_status_before_out_of_scope = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$vehicle_notes_before_out_of_scope = $wpdb->get_var( $wpdb->prepare( 'SELECT internal_notes FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$out_of_scope_create = $rest_dispatch( $version, 'POST', '/vehicles', $out_of_scope_vehicle_input );
	$check( $rest_error_is( $out_of_scope_create, $version, 'adc_forbidden_branch', 403 ), strtoupper( $version ) . ' vehicle creation API denies writes to an unassigned branch.' );
	$out_of_scope_move = $rest_dispatch( $version, 'POST', '/vehicles/' . (int) $vehicle['id'] . '/location', $out_of_scope_move_input );
	$check( $rest_error_is( $out_of_scope_move, $version, 'adc_vehicle_not_found', 404 ), strtoupper( $version ) . ' location API conceals vehicles outside the user branch scope.' );
	$out_of_scope_acquisition = $rest_dispatch( $version, 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $out_of_scope_acquisition_input );
	$check( $rest_error_is( $out_of_scope_acquisition, $version, 'adc_vehicle_not_found', 404 ), strtoupper( $version ) . ' acquisition API conceals vehicles outside the user branch scope.' );
	$out_of_scope_transfer = $rest_dispatch( $version, 'POST', '/vehicles/' . (int) $vehicle['id'] . '/transfer', $out_of_scope_transfer_input );
	$check( $rest_error_is( $out_of_scope_transfer, $version, 'adc_vehicle_scope', 404 ), strtoupper( $version ) . ' transfer API conceals source vehicles outside the user branch scope.' );
}
wp_set_current_user( $original_user_id );
\AutoDealership\Security\BranchScope::clear_cache();
$out_of_scope_vehicle_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $out_of_scope_vehicle_input['stock_number'] ) );
$vehicle_location_after_out_of_scope = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$vehicle_status_after_out_of_scope = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$vehicle_notes_after_out_of_scope = $wpdb->get_var( $wpdb->prepare( 'SELECT internal_notes FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$out_of_scope_transfer_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicle_transfers' ) . ' WHERE vehicle_id=%d', (int) $vehicle['id'] ) );
$check( 0 === $out_of_scope_vehicle_count && $vehicle_location_before_out_of_scope === $vehicle_location_after_out_of_scope && $vehicle_status_before_out_of_scope === $vehicle_status_after_out_of_scope && $vehicle_notes_before_out_of_scope === $vehicle_notes_after_out_of_scope && 0 === $out_of_scope_transfer_count, 'Out-of-scope REST requests make no cross-branch writes or transfer records.' );
$check( is_array( ReferenceService::set_active( 'brand', (int) $brand['id'], false ) ), 'An unused brand can be deactivated for inactive-reference validation.' );
$inactive_brand_input = $vehicle_input( '000004', 'IRF-INACTIVE-BRAND' );
$inactive_brand_input['brand_id'] = (int) $brand['id'];
$check( $has_error( VehicleService::create( $inactive_brand_input ), 'adc_invalid_vehicle_reference', 400 ), 'An inactive brand remains a client validation error rather than a database error.' );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$inactive_brand_response = $rest_dispatch( $version, 'POST', '/vehicles', $inactive_brand_input );
	$check( $rest_error_is( $inactive_brand_response, $version, 'adc_invalid_vehicle_reference', 400 ), strtoupper( $version ) . ' vehicle creation API maps an inactive brand to HTTP 400, not a service error.' );
}
$inactive_brand_api_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $inactive_brand_input['stock_number'] ) );
$check( 0 === $inactive_brand_api_count, 'Inactive-brand REST failures do not create a vehicle.' );
$check( is_array( ReferenceService::set_active( 'location', (int) $location['id'], false ) ), 'An unused location can be deactivated for inactive-reference validation.' );
$inactive_location_input = $vehicle_input( '000005', 'IRF-INACTIVE-LOCATION' );
$inactive_location_input['location_id'] = (int) $location['id'];
$check( $has_error( VehicleService::create( $inactive_location_input ), 'adc_invalid_vehicle_reference', 400 ), 'An inactive location remains a client validation error rather than a database error.' );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$inactive_location_response = $rest_dispatch( $version, 'POST', '/vehicles', $inactive_location_input );
	$check( $rest_error_is( $inactive_location_response, $version, 'adc_invalid_vehicle_reference', 400 ), strtoupper( $version ) . ' vehicle creation API maps an inactive location to HTTP 400, not a service error.' );
}
$inactive_location_api_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'vehicles' ) . ' WHERE stock_number=%s', $inactive_location_input['stock_number'] ) );
$check( 0 === $inactive_location_api_count, 'Inactive-location REST failures do not create a vehicle.' );
$inactive_move_request = array( 'location_id' => (int) $location['id'], 'reason' => 'Inactive location REST test' );
$vehicle_location_before_inactive_move = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$inactive_move_response = $rest_dispatch( $version, 'POST', '/vehicles/' . (int) $vehicle['id'] . '/location', $inactive_move_request );
	$check( $rest_error_is( $inactive_move_response, $version, 'adc_location_move_denied', 409 ), strtoupper( $version ) . ' vehicle location API maps an inactive location to HTTP 409.' );
}
$vehicle_location_after_inactive_move = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$check( $vehicle_location_before_inactive_move === $vehicle_location_after_inactive_move, 'Inactive-location REST move failures preserve the vehicle location.' );
$check( is_array( VehicleAcquisitionService::update( (int) $vehicle['id'], array( 'supplier_id' => (int) $supplier['id'] ), 'Assign supplier before deactivation test' ) ), 'An active supplier can be assigned before testing inactive supplier retention.' );
$check( is_array( SupplierService::set_active( (int) $supplier['id'], false, 'Inactive reference test' ) ), 'An assigned supplier can be deactivated while preserving its historical assignment.' );
$inactive_supplier_html = $render_acquisition();
$check( str_contains( $inactive_supplier_html, 'value="' . (int) $supplier['id'] . '" selected disabled' ), 'Inactive current supplier remains selected for display but cannot be accidentally posted over.' );
$check( $has_error( VehicleAcquisitionService::update( (int) $vehicle['id'], array( 'supplier_id' => (int) $supplier['id'] ), 'Inactive supplier validation test' ), 'adc_supplier_inactive', 409 ), 'An inactive supplier remains a conflict rather than a database error.' );
foreach ( array( 'v1', 'v2' ) as $version ) {
	$inactive_supplier_response = $rest_dispatch( $version, 'PATCH', '/vehicles/' . (int) $vehicle['id'] . '/acquisition', $acquisition_api_request );
	$check( $rest_error_is( $inactive_supplier_response, $version, 'adc_supplier_inactive', 409 ), strtoupper( $version ) . ' acquisition API maps an inactive supplier to HTTP 409.' );
}
$supplier_after_inactive_api = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM ' . Schema::table( 'vehicles' ) . ' WHERE id=%d', (int) $vehicle['id'] ) );
$check( (int) $supplier['id'] === $supplier_after_inactive_api, 'Inactive-supplier REST failures preserve the existing supplier assignment.' );
echo 'Inventory reference failure checks passed: ' . $checks . "\n";
