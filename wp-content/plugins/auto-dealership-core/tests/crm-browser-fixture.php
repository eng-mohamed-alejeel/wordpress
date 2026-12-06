<?php
/** Disposable CRM lifecycle fixture for the authenticated Chromium acceptance test. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( untrailingslashit( get_option( 'siteurl' ) ) !== 'http://localhost/wordpress' ) { exit( 2 ); }

$path = ABSPATH . '.tmp/crm-browser-fixture.json';
global $wpdb;

$fail = static function ( string $message ): void { throw new RuntimeException( $message ); };
$assert_insert = static function ( $result, string $label ) use ( $fail ): int {
	if ( false === $result ) { $fail( $label . ': ' . ( $GLOBALS['wpdb']->last_error ?: 'database write failed' ) ); }
	return (int) $GLOBALS['wpdb']->insert_id;
};

if ( '--prepare' === ( $argv[1] ?? '' ) ) {
	if ( is_file( $path ) ) { throw new RuntimeException( 'Clean up the previous CRM browser fixture first.' ); }
	$branch_id = (int) $wpdb->get_var( 'SELECT id FROM ' . \AutoDealership\Database\Schema::table( 'branches' ) . ' WHERE active=1 ORDER BY id LIMIT 1' );
	if ( $branch_id < 1 ) { throw new RuntimeException( 'No active branch is available for the CRM browser fixture.' ); }
	$now = current_time( 'mysql', true );
	$key = 'browser-crm-' . bin2hex( random_bytes( 8 ) );
	$leads = array();
	$definitions = array(
		'contact' => array( 'label'=>'Browser CRM first-contact ' . $key, 'mobile'=>'+966500' . random_int( 100000, 999999 ), 'stage'=>'assigned', 'first_contact_at'=>null ),
		'duplicate' => array( 'label'=>'Browser CRM duplicate ' . $key, 'mobile'=>'+966501' . random_int( 100000, 999999 ), 'stage'=>'assigned', 'first_contact_at'=>null ),
		'unreachable' => array( 'label'=>'Browser CRM unreachable ' . $key, 'mobile'=>'+966502' . random_int( 100000, 999999 ), 'stage'=>'assigned', 'first_contact_at'=>null ),
		'deferred' => array( 'label'=>'Browser CRM deferred ' . $key, 'mobile'=>'+966503' . random_int( 100000, 999999 ), 'stage'=>'assigned', 'first_contact_at'=>null ),
		'sale' => array( 'label'=>'Browser CRM duplicate sale ' . $key, 'mobile'=>'+966504' . random_int( 100000, 999999 ), 'stage'=>'negotiation', 'first_contact_at'=>$now ),
	);
	foreach ( $definitions as $type => $definition ) {
		$customer_id = $assert_insert( $wpdb->insert( \AutoDealership\Database\Schema::table( 'customers' ), array( 'full_name'=>$definition['label'], 'mobile'=>$definition['mobile'], 'email'=>strtolower( $type ) . '.' . $key . '@example.invalid', 'city'=>'Riyadh', 'created_at'=>$now, 'updated_at'=>$now ), array( '%s','%s','%s','%s','%s','%s' ) ), 'customer ' . $type );
		$lead_id = $assert_insert( $wpdb->insert( \AutoDealership\Database\Schema::table( 'leads' ), array( 'customer_id'=>$customer_id, 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'source'=>'website', 'intake_type'=>'contact', 'stage'=>$definition['stage'], 'outcome'=>'open', 'closure_reason_code'=>'', 'closed_stage'=>'', 'reopen_count'=>0, 'lost_reason'=>'', 'first_contact_at'=>$definition['first_contact_at'], 'external_id'=>$key . '-' . $type, 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%d','%d','%s','%s','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s' ) ), 'lead ' . $type );
		$history_table = \AutoDealership\Database\Schema::table( 'lead_stage_history' );
		$assert_insert( $wpdb->insert( $history_table, array( 'lead_id'=>$lead_id, 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'actor_user_id'=>0, 'from_stage'=>'', 'to_stage'=>'new', 'changed_at'=>$now ), array( '%d','%d','%d','%d','%s','%s','%s' ) ), 'history baseline ' . $type );
		$assert_insert( $wpdb->insert( $history_table, array( 'lead_id'=>$lead_id, 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'actor_user_id'=>0, 'from_stage'=>'new', 'to_stage'=>$definition['stage'], 'changed_at'=>$now ), array( '%d','%d','%d','%d','%s','%s','%s' ) ), 'history stage ' . $type );
		$leads[ $type ] = array( 'id'=>$lead_id, 'customer_id'=>$customer_id, 'label'=>$definition['label'] );
	}
	$vehicle_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . \AutoDealership\Database\Schema::table( 'vehicles' ) . " WHERE branch_id=%d AND status='available' AND public_post_id>0 ORDER BY id LIMIT 1", $branch_id ) );
	$created_vehicle = false;
	$created_catalog_post = false;
	$catalog_post_id = $vehicle_id ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT public_post_id FROM ' . \AutoDealership\Database\Schema::table( 'vehicles' ) . ' WHERE id=%d', $vehicle_id ) ) : 0;
	if ( ! $vehicle_id ) {
		$created_catalog_post = true;
		$catalog_post_id = wp_insert_post( array( 'post_type'=>'car', 'post_status'=>'publish', 'post_title'=>'Browser CRM Test Vehicle ' . substr( $key, -8 ) ) );
		if ( is_wp_error( $catalog_post_id ) || $catalog_post_id < 1 ) { $fail( 'fixture catalogue post: could not create a public vehicle page' ); }
		update_post_meta( $catalog_post_id, '_car_inventory_status', 'available' );
		$created_vehicle = true;
		$vehicle_id = $assert_insert( $wpdb->insert( \AutoDealership\Database\Schema::table( 'vehicles' ), array( 'vin'=>'1HGCM82633A' . random_int( 100000, 999999), 'stock_number'=>'BROWSER-' . strtoupper( substr( $key, -8 ) ), 'brand'=>'Browser', 'model'=>'CRM Test Vehicle', 'trim_name'=>'Acceptance', 'model_year'=>(int) gmdate( 'Y' ) + 1, 'condition_key'=>'new', 'branch_id'=>$branch_id, 'public_post_id'=>$catalog_post_id, 'status'=>'available', 'retail_price'=>10000000, 'gallery_media_ids'=>'', 'document_media_ids'=>'', 'internal_notes'=>'CRM browser fixture', 'currency'=>\AutoDealership\Core\CurrencySettings::base_code(), 'created_at'=>$now, 'updated_at'=>$now ), array( '%s','%s','%s','%s','%s','%d','%s','%d','%d','%s','%d','%s','%s','%s','%s','%s','%s' ) ), 'fixture vehicle' );
	}
	foreach ( $leads as $lead ) {
		if ( 1 !== $wpdb->update( \AutoDealership\Database\Schema::table( 'leads' ), array( 'requested_car_id'=>$catalog_post_id, 'opportunity_type'=>'sales_opportunity', 'work_type'=>'sales_opportunity', 'service_status'=>'new' ), array( 'id'=>(int) $lead['id'] ), array( '%d','%s','%s','%s' ), array( '%d' ) ) ) { $fail( 'lead ' . $lead['id'] . ': could not bind the vehicle opportunity fixture' ); }
	}
	$sale_id = $assert_insert( $wpdb->insert( \AutoDealership\Database\Schema::table( 'sales' ), array( 'quotation_id'=>0, 'reservation_id'=>0, 'customer_id'=>$leads['sale']['customer_id'], 'vehicle_id'=>$vehicle_id, 'status'=>'approved', 'owner_user_id'=>0, 'lead_id'=>$leads['sale']['id'], 'sale_amount'=>10000000, 'payment_method'=>'cash', 'employee_commission_amount'=>0, 'employee_commission_status'=>'disabled', 'invoice_reference'=>'BROWSER-FIXTURE-' . $key, 'approved_by'=>0, 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%d','%d','%d','%s','%d','%d','%d','%s','%d','%s','%s','%d','%s','%s' ) ), 'fixture active sale' );
	$data = array( 'key'=>$key, 'branch_id'=>$branch_id, 'leads'=>$leads, 'vehicle_id'=>$vehicle_id, 'catalog_post_id'=>$catalog_post_id, 'created_vehicle'=>$created_vehicle, 'created_catalog_post'=>$created_catalog_post, 'sale_id'=>$sale_id );
	if ( ! wp_mkdir_p( dirname( $path ) ) || false === file_put_contents( $path, wp_json_encode( $data ) ) ) { throw new RuntimeException( 'Could not persist CRM browser fixture.' ); }
	echo "CRM browser fixture prepared.\n";
} elseif ( '--cleanup' === ( $argv[1] ?? '' ) ) {
	if ( ! is_file( $path ) ) { echo "CRM browser fixture already clean.\n"; exit; }
	$data = json_decode( (string) file_get_contents( $path ), true );
	if ( ! is_array( $data ) || ! preg_match( '/\Abrowser-crm-[a-f0-9]{16}\z/', (string) ( $data['key'] ?? '' ) ) ) { throw new RuntimeException( 'Invalid CRM browser fixture manifest.' ); }
	$lead_ids = array_values( array_filter( array_map( static fn( $row ) => absint( $row['id'] ?? 0 ), (array) ( $data['leads'] ?? array() ) ) ) );
	foreach ( $lead_ids as $lead_id ) {
		$wpdb->delete( \AutoDealership\Database\Schema::table( 'activities' ), array( 'lead_id'=>$lead_id ), array( '%d' ) );
		$wpdb->delete( \AutoDealership\Database\Schema::table( 'lead_stage_history' ), array( 'lead_id'=>$lead_id ), array( '%d' ) );
		$wpdb->delete( \AutoDealership\Database\Schema::table( 'sales' ), array( 'lead_id'=>$lead_id ), array( '%d' ) );
		$wpdb->delete( \AutoDealership\Database\Schema::table( 'leads' ), array( 'id'=>$lead_id ), array( '%d' ) );
	}
	foreach ( (array) ( $data['leads'] ?? array() ) as $row ) { $wpdb->delete( \AutoDealership\Database\Schema::table( 'customers' ), array( 'id'=>absint( $row['customer_id'] ?? 0 ) ), array( '%d' ) ); }
	if ( ! empty( $data['created_vehicle'] ) ) { $wpdb->delete( \AutoDealership\Database\Schema::table( 'vehicles' ), array( 'id'=>absint( $data['vehicle_id'] ?? 0 ) ), array( '%d' ) ); }
	if ( ! empty( $data['created_catalog_post'] ) ) { wp_delete_post( absint( $data['catalog_post_id'] ?? 0 ), true ); }
	if ( $wpdb->last_error ) { throw new RuntimeException( 'CRM browser fixture cleanup failed: ' . $wpdb->last_error ); }
	unlink( $path );
	echo "CRM browser fixture destroyed.\n";
}
