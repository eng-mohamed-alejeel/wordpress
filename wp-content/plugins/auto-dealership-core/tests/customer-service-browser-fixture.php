<?php
/** Disposable customer-service queue fixture for authenticated browser acceptance. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( untrailingslashit( get_option( 'siteurl' ) ) !== 'http://localhost/wordpress' ) { exit( 2 ); }

$path = ABSPATH . '.tmp/customer-service-browser-fixture.json';
global $wpdb;
$schema = \AutoDealership\Database\Schema::class;
$fail = static function ( string $message ): void { throw new RuntimeException( $message ); };

if ( '--prepare' === ( $argv[1] ?? '' ) ) {
	if ( is_file( $path ) ) { throw new RuntimeException( 'Clean up the previous customer-service browser fixture first.' ); }
	$branch_id = (int) $wpdb->get_var( 'SELECT id FROM ' . $schema::table( 'branches' ) . ' WHERE active=1 ORDER BY id LIMIT 1' );
	if ( $branch_id < 1 ) { $fail( 'No active branch is available.' ); }
	$vehicle = $wpdb->get_row( $wpdb->prepare( 'SELECT id,public_post_id FROM ' . $schema::table( 'vehicles' ) . " WHERE branch_id=%d AND status='available' AND public_post_id>0 ORDER BY id LIMIT 1", $branch_id ), ARRAY_A );
	$key = 'browser-service-' . bin2hex( random_bytes( 8 ) );
	$now = current_time( 'mysql', true );
	$created_vehicle = false;
	$created_catalog_post = false;
	if ( ! $vehicle ) {
		$catalog_post_id = (int) $wpdb->get_var( 'SELECT m.public_post_id FROM ' . $schema::table( 'catalog_models' ) . ' m INNER JOIN ' . $schema::table( 'onyx_stock' ) . ' s ON s.model_id=m.id INNER JOIN ' . $wpdb->posts . " p ON p.ID=m.public_post_id AND p.post_type='car' AND p.post_status='publish' WHERE s.present=1 AND (s.vehicle_id IS NULL OR EXISTS (SELECT 1 FROM " . $schema::table( 'vehicles' ) . " v2 INNER JOIN " . $schema::table( 'branches' ) . " b2 ON b2.id=v2.branch_id AND b2.active=1 WHERE v2.id=s.vehicle_id AND v2.status='available')) ORDER BY m.id LIMIT 1" );
		if ( $catalog_post_id < 1 ) { $fail( 'No eligible grouped catalogue vehicle is available for conversion acceptance.' ); }
		$created_vehicle = true;
		$vehicle_inserted = $wpdb->insert( $schema::table( 'vehicles' ), array( 'vin'=>'1HGCM82633B' . random_int( 100000, 999999), 'stock_number'=>'BROWSER-SERVICE-' . strtoupper( substr( $key, -8 ) ), 'brand'=>'Browser', 'model'=>'Service Test Vehicle', 'trim_name'=>'Acceptance', 'model_year'=>(int) gmdate( 'Y' ) + 1, 'condition_key'=>'new', 'branch_id'=>$branch_id, 'public_post_id'=>$catalog_post_id, 'status'=>'available', 'retail_price'=>10000000, 'gallery_media_ids'=>'', 'document_media_ids'=>'', 'internal_notes'=>'Customer-service browser fixture', 'currency'=>\AutoDealership\Core\CurrencySettings::base_code(), 'created_at'=>$now, 'updated_at'=>$now ), array( '%s','%s','%s','%s','%s','%d','%s','%d','%d','%s','%d','%s','%s','%s','%s','%s','%s' ) );
		if ( false === $vehicle_inserted ) { wp_delete_post( $catalog_post_id, true ); $fail( 'fixture vehicle: ' . ( $wpdb->last_error ?: 'database write failed' ) ); }
		$vehicle = array( 'id'=>(int) $wpdb->insert_id, 'public_post_id'=>(int) $catalog_post_id );
	}
	$customer_id = $wpdb->insert( $schema::table( 'customers' ), array( 'full_name'=>'Browser customer-service request ' . $key, 'mobile'=>'+966505' . random_int( 100000, 999999 ), 'email'=>$key . '@example.invalid', 'city'=>'Riyadh', 'created_at'=>$now, 'updated_at'=>$now ), array( '%s','%s','%s','%s','%s','%s' ) );
	if ( 1 !== $customer_id ) { $fail( 'Could not create customer fixture: ' . $wpdb->last_error ); }
	$customer_id = (int) $wpdb->insert_id;
	$lead_inserted = $wpdb->insert( $schema::table( 'leads' ), array( 'customer_id'=>$customer_id, 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'source'=>'website', 'intake_type'=>'contact', 'stage'=>'new', 'outcome'=>'open', 'closure_reason_code'=>'', 'closed_stage'=>'', 'reopen_count'=>0, 'lost_reason'=>'', 'requested_car_id'=>0, 'work_type'=>'service_request', 'service_status'=>'new', 'external_id'=>$key, 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%d','%d','%s','%s','%s','%s','%s','%s','%d','%s','%d','%s','%s','%s','%s','%s' ) );
	if ( 1 !== $lead_inserted ) { $fail( 'Could not create service request fixture: ' . $wpdb->last_error ); }
	$lead_id = (int) $wpdb->insert_id;
	if ( 1 !== $wpdb->insert( $schema::table( 'lead_stage_history' ), array( 'lead_id'=>$lead_id, 'branch_id'=>$branch_id, 'owner_user_id'=>0, 'actor_user_id'=>0, 'from_stage'=>'', 'to_stage'=>'new', 'changed_at'=>$now ), array( '%d','%d','%d','%d','%s','%s','%s' ) ) ) { $fail( 'Could not create history fixture.' ); }
	$data = array( 'key'=>$key, 'branch_id'=>$branch_id, 'customer_id'=>$customer_id, 'lead_id'=>$lead_id, 'vehicle_id'=>(int) $vehicle['id'], 'car_id'=>(int) $vehicle['public_post_id'], 'created_vehicle'=>$created_vehicle, 'created_catalog_post'=>$created_catalog_post );
	if ( ! wp_mkdir_p( dirname( $path ) ) || false === file_put_contents( $path, wp_json_encode( $data ) ) ) { $fail( 'Could not persist browser fixture.' ); }
	echo "Customer-service browser fixture prepared.\n";
} elseif ( '--cleanup' === ( $argv[1] ?? '' ) ) {
	if ( ! is_file( $path ) ) { echo "Customer-service browser fixture already clean.\n"; exit; }
	$data = json_decode( (string) file_get_contents( $path ), true );
	if ( ! is_array( $data ) || ! preg_match( '/\Abrowser-service-[a-f0-9]{16}\z/', (string) ( $data['key'] ?? '' ) ) ) { $fail( 'Invalid customer-service fixture manifest.' ); }
	$lead_id = absint( $data['lead_id'] ?? 0 );
	$opportunity_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT converted_opportunity_id FROM ' . $schema::table( 'leads' ) . ' WHERE id=%d', $lead_id ) );
	if ( $opportunity_id > 0 ) {
		$wpdb->delete( $schema::table( 'activities' ), array( 'lead_id'=>$opportunity_id ), array( '%d' ) );
		$wpdb->delete( $schema::table( 'lead_stage_history' ), array( 'lead_id'=>$opportunity_id ), array( '%d' ) );
		$wpdb->delete( $schema::table( 'leads' ), array( 'id'=>$opportunity_id ), array( '%d' ) );
	}
	$wpdb->delete( $schema::table( 'activities' ), array( 'lead_id'=>$lead_id ), array( '%d' ) );
	$wpdb->delete( $schema::table( 'lead_stage_history' ), array( 'lead_id'=>$lead_id ), array( '%d' ) );
	$wpdb->delete( $schema::table( 'leads' ), array( 'id'=>$lead_id ), array( '%d' ) );
	$wpdb->delete( $schema::table( 'customers' ), array( 'id'=>absint( $data['customer_id'] ?? 0 ) ), array( '%d' ) );
	if ( ! empty( $data['created_vehicle'] ) ) { $wpdb->delete( $schema::table( 'vehicles' ), array( 'id'=>absint( $data['vehicle_id'] ?? 0 ) ), array( '%d' ) ); }
	if ( ! empty( $data['created_catalog_post'] ) ) { wp_delete_post( absint( $data['car_id'] ?? 0 ), true ); }
	if ( $wpdb->last_error ) { $fail( 'Customer-service fixture cleanup failed: ' . $wpdb->last_error ); }
	unlink( $path );
	echo "Customer-service browser fixture destroyed.\n";
}
