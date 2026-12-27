<?php
/** Synthetic CRM browser fixture for product-package-runner.php only. */
if ( ! defined( 'WP_INSTALLING' ) || ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' ) {
	throw new RuntimeException( 'CRM package fixture requires the isolated package worker.' );
}

global $wpdb;
$branch = \AutoDealership\Branches\BranchService::create( array( 'code' => 'CRM_BROWSER_QA', 'name' => 'CRM Browser QA Branch' ) );
if ( is_wp_error( $branch ) || empty( $branch['id'] ) ) {
	throw new RuntimeException( 'Could not create the synthetic CRM branch.' );
}
$branch_id = (int) $branch['id'];
$now       = current_time( 'mysql', true );
$key       = 'browser-crm-' . bin2hex( random_bytes( 8 ) );
$definitions = array(
	'contact'    => array( 'stage' => 'assigned', 'first_contact_at' => null ),
	'duplicate'  => array( 'stage' => 'assigned', 'first_contact_at' => null ),
	'unreachable'=> array( 'stage' => 'assigned', 'first_contact_at' => null ),
	'deferred'   => array( 'stage' => 'assigned', 'first_contact_at' => null ),
	'sale'       => array( 'stage' => 'reserved', 'first_contact_at' => $now ),
);
$leads = array();
foreach ( $definitions as $type => $definition ) {
	$label = 'Synthetic CRM ' . $type . ' ' . $key;
	$mobile = '+9665' . random_int( 10000000, 99999999 );
	if ( false === $wpdb->insert( \AutoDealership\Database\Schema::table( 'customers' ), array(
		'full_name' => $label, 'mobile' => $mobile, 'email' => $type . '.' . $key . '@example.invalid',
		'city' => 'Riyadh', 'created_at' => $now, 'updated_at' => $now,
	), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ) ) {
		throw new RuntimeException( 'Could not create synthetic CRM customer: ' . $wpdb->last_error );
	}
	$customer_id = (int) $wpdb->insert_id;
	if ( false === $wpdb->insert( \AutoDealership\Database\Schema::table( 'leads' ), array(
		'customer_id' => $customer_id, 'branch_id' => $branch_id, 'owner_user_id' => 0,
		'source' => 'website', 'intake_type' => 'contact', 'stage' => $definition['stage'], 'outcome' => 'open',
		'closure_reason_code' => '', 'closed_stage' => '', 'reopen_count' => 0, 'lost_reason' => '',
		'first_contact_at' => $definition['first_contact_at'], 'external_id' => $key . '-' . $type,
		'created_at' => $now, 'updated_at' => $now,
	), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ) ) ) {
		throw new RuntimeException( 'Could not create synthetic CRM lead: ' . $wpdb->last_error );
	}
	$lead_id = (int) $wpdb->insert_id;
	foreach ( array( 'new', $definition['stage'] ) as $stage_index => $to_stage ) {
		$from_stage = 0 === $stage_index ? '' : 'new';
		if ( false === $wpdb->insert( \AutoDealership\Database\Schema::table( 'lead_stage_history' ), array(
			'lead_id' => $lead_id, 'branch_id' => $branch_id, 'owner_user_id' => 0, 'actor_user_id' => 0,
			'from_stage' => $from_stage, 'to_stage' => $to_stage, 'changed_at' => $now,
		), array( '%d', '%d', '%d', '%d', '%s', '%s', '%s' ) ) ) {
			throw new RuntimeException( 'Could not create synthetic CRM history: ' . $wpdb->last_error );
		}
	}
	$leads[ $type ] = array( 'id' => $lead_id, 'customer_id' => $customer_id, 'label' => $label );
}

$catalog_post_id = wp_insert_post( array( 'post_type' => 'car', 'post_status' => 'publish', 'post_title' => 'Synthetic CRM QA vehicle' ) );
if ( is_wp_error( $catalog_post_id ) || $catalog_post_id < 1 ) {
	throw new RuntimeException( 'Could not create synthetic CRM catalog post.' );
}
update_post_meta( $catalog_post_id, '_car_inventory_status', 'available' );
if ( false === $wpdb->insert( \AutoDealership\Database\Schema::table( 'vehicles' ), array(
	'vin' => '1HGCM82633A' . random_int( 100000, 999999 ), 'stock_number' => 'CRM-QA-' . strtoupper( substr( $key, -8 ) ),
	'brand' => 'Synthetic', 'model' => 'CRM QA Vehicle', 'trim_name' => 'Acceptance', 'model_year' => (int) gmdate( 'Y' ) + 1,
	'condition_key' => 'new', 'branch_id' => $branch_id, 'public_post_id' => (int) $catalog_post_id, 'status' => 'available',
	'retail_price' => 10000000, 'gallery_media_ids' => '', 'document_media_ids' => '', 'internal_notes' => 'Synthetic browser fixture',
	'currency' => \AutoDealership\Core\CurrencySettings::base_code(), 'created_at' => $now, 'updated_at' => $now,
), array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ) ) ) {
	throw new RuntimeException( 'Could not create synthetic CRM vehicle: ' . $wpdb->last_error );
}
$vehicle_id = (int) $wpdb->insert_id;
foreach ( $leads as $lead ) {
	$wpdb->update( \AutoDealership\Database\Schema::table( 'leads' ), array(
		'requested_car_id' => (int) $catalog_post_id, 'opportunity_type' => 'sales_opportunity',
		'work_type' => 'sales_opportunity', 'service_status' => 'new',
	), array( 'id' => (int) $lead['id'] ), array( '%d', '%s', '%s', '%s' ), array( '%d' ) );
}
if ( false === $wpdb->insert( \AutoDealership\Database\Schema::table( 'sales' ), array(
	'quotation_id' => 0, 'reservation_id' => 0, 'customer_id' => $leads['sale']['customer_id'], 'vehicle_id' => $vehicle_id,
	'status' => 'approved', 'owner_user_id' => 0, 'lead_id' => $leads['sale']['id'], 'sale_amount' => 10000000,
	'payment_method' => 'cash', 'employee_commission_amount' => 0, 'employee_commission_status' => 'disabled',
	'invoice_reference' => 'BROWSER-FIXTURE-' . $key, 'approved_by' => 0, 'created_at' => $now, 'updated_at' => $now,
), array( '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%s' ) ) ) {
	throw new RuntimeException( 'Could not create synthetic active CRM sale: ' . $wpdb->last_error );
}

$config['crm_fixture'] = array( 'key' => $key, 'branch_id' => $branch_id, 'leads' => $leads, 'vehicle_id' => $vehicle_id, 'catalog_post_id' => (int) $catalog_post_id );
