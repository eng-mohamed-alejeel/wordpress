<?php
/** Regression test for public price inclusions, editable plate fees and runtime %s placeholders. */
if ( ! defined( 'ABSPATH' ) ) {
	require dirname( __DIR__, 4 ) . '/wp-load.php';
}

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		echo "FAIL price labels: {$message}\n";
		exit( 1 );
	}
};

$post_id = wp_insert_post( array( 'post_type' => 'car', 'post_status' => 'draft', 'post_title' => 'Price label regression fixture' ), true );
$check( ! is_wp_error( $post_id ) && $post_id > 0, 'temporary vehicle fixture created' );
update_post_meta( $post_id, '_car_plate_type', 'private_transport' );
$label = \AutoDealership\Pricing\PublicVehiclePrice::label( (int) $post_id );
$check( false !== strpos( $label, \AutoDealership\Pricing\Money::decimal( (int) get_option( 'adc_plate_private_fee_amount', 90000 ) ) ), 'plate amount remains in the inclusion label' );
$check( false === strpos( $label, ': ' . \AutoDealership\Core\CurrencySettings::ui_unit() ), 'currency unit does not replace the runtime amount placeholder' );

$sentinel = new stdClass();
$private_existed = $sentinel !== get_option( 'adc_plate_private_fee_amount', $sentinel );
$commercial_existed = $sentinel !== get_option( 'adc_plate_commercial_fee_amount', $sentinel );
$private_previous = get_option( 'adc_plate_private_fee_amount', null );
$commercial_previous = get_option( 'adc_plate_commercial_fee_amount', null );
register_shutdown_function( static function () use ( $private_existed, $commercial_existed, $private_previous, $commercial_previous ): void {
	$private_existed ? update_option( 'adc_plate_private_fee_amount', $private_previous, false ) : delete_option( 'adc_plate_private_fee_amount' );
	$commercial_existed ? update_option( 'adc_plate_commercial_fee_amount', $commercial_previous, false ) : delete_option( 'adc_plate_commercial_fee_amount' );
} );
update_option( 'adc_plate_private_fee_amount', 12345, false );
update_option( 'adc_plate_commercial_fee_amount', 54321, false );
$check( 12345 === \AutoDealership\Pricing\PublicVehiclePrice::plates( (int) $post_id ), 'private plate fee follows the editable option' );
$check( false !== strpos( \AutoDealership\Pricing\PublicVehiclePrice::plate_label( 'private_transport' ), \AutoDealership\Pricing\Money::decimal( 12345 ) ), 'private plate label uses the editable amount' );
$check( false !== strpos( \AutoDealership\Pricing\PublicVehiclePrice::sql( '100000', (string) $post_id ), '54321' ), 'price SQL uses the editable commercial fee' );

global $wpdb;
$profile_table = \AutoDealership\Database\Schema::table( 'plate_fee_profiles' );
$profile_key   = 'test-price-label-' . wp_generate_password( 8, false, false );
$wpdb->insert( $profile_table, array( 'profile_key' => $profile_key, 'name_ar' => 'اختبار رسوم اللوحات', 'name_en' => 'Price label test', 'private_fee_amount' => 77777, 'commercial_fee_amount' => 88888, 'active' => 1, 'version' => 1, 'created_by' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ), array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ) );
$profile_id = (int) $wpdb->insert_id;
$check( $profile_id > 0, 'plate-fee profile fixture created' );
register_shutdown_function( static function () use ( $profile_table, $profile_id, $post_id ): void {
	global $wpdb;
	$wpdb->delete( $profile_table, array( 'id' => $profile_id ), array( '%d' ) );
	wp_delete_post( (int) $post_id, true );
} );
update_post_meta( $post_id, \AutoDealership\Pricing\PlateFeeService::META, $profile_id );
$check( 77777 === \AutoDealership\Pricing\PublicVehiclePrice::plates( (int) $post_id ), 'vehicle plate fee follows its assigned profile' );
$check( false !== strpos( \AutoDealership\Pricing\PublicVehiclePrice::plate_label( 'private_transport', (int) $post_id ), \AutoDealership\Pricing\Money::decimal( 77777 ) ), 'vehicle editor label follows its assigned profile' );
$calculated = \AutoDealership\Pricing\PublicVehiclePrice::calculate( 100000, (int) $post_id );
$check( 77777 === (int) $calculated['plate_amount'] && $profile_id === (int) $calculated['plate_profile_id'], 'public calculation carries plate profile provenance' );
$check( false !== strpos( \AutoDealership\Pricing\PublicVehiclePrice::sql( '100000', (string) $post_id ), 'profile.private_fee_amount' ), 'price SQL uses the assigned profile fee column' );
$wpdb->update( $profile_table, array( 'active' => 0 ), array( 'id' => $profile_id ), array( '%d' ), array( '%d' ) );
$check( 12345 === \AutoDealership\Pricing\PublicVehiclePrice::plates( (int) $post_id ), 'inactive profile falls back to global fee' );
$wpdb->delete( $profile_table, array( 'id' => $profile_id ), array( '%d' ) );
wp_delete_post( (int) $post_id, true );
echo "PASS price labels\n";
