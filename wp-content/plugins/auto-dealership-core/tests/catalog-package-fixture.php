<?php
/** Synthetic catalog browser fixture for the disposable product package install. */
if ( ! defined( 'WP_INSTALLING' ) || ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' ) {
	throw new RuntimeException( 'Catalog package fixture requires the isolated package worker.' );
}

global $wpdb;
$models = \AutoDealership\Database\Schema::table( 'catalog_models' );
$stock  = \AutoDealership\Database\Schema::table( 'onyx_stock' );
$now    = current_time( 'mysql', true );
$image  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5ioAAAAASUVORK5CYII=', true );
if ( false === $image ) { throw new RuntimeException( 'Could not decode the synthetic catalog image.' ); }
$upload = wp_upload_bits( 'catalog-browser-fixture.png', null, $image );
if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) { throw new RuntimeException( 'Could not create the synthetic catalog image.' ); }
require_once ABSPATH . 'wp-admin/includes/image.php';
$attachment_id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'Synthetic catalog fixture image', 'post_status' => 'inherit' ), $upload['file'] );
if ( is_wp_error( $attachment_id ) || $attachment_id < 1 ) { throw new RuntimeException( 'Could not attach the synthetic catalog image.' ); }
$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
if ( is_array( $metadata ) ) { wp_update_attachment_metadata( $attachment_id, $metadata ); }

$catalog_post_id = 0;
for ( $index = 1; $index <= 50; ++$index ) {
	if ( $index <= 2 ) {
		$brand = 'نيسان'; $model = 'التيما'; $trim = 1 === $index ? 'S' : 'SV';
	} else {
		$brand = sprintf( 'QA Brand %02d', $index ); $model = sprintf( 'QA Model %02d', $index ); $trim = 'Synthetic';
	}
	$year = 2026;
	$model_key = \AutoDealership\Inventory\OnyxImportService::model_key( $brand, $model, $trim, $year );
	$post_id = wp_insert_post( array(
		'post_type' => 'car', 'post_status' => 'publish', 'post_title' => $brand . ' ' . $model . ' ' . $trim,
		'post_content' => 'Synthetic browser acceptance catalog item.',
	) );
	if ( is_wp_error( $post_id ) || $post_id < 1 ) { throw new RuntimeException( 'Could not create synthetic catalog vehicle page ' . $index . '.' ); }
	set_post_thumbnail( $post_id, $attachment_id );
	if ( 1 === $index ) { $catalog_post_id = (int) $post_id; }
	if ( false === $wpdb->insert( $models, array(
		'model_key' => $model_key, 'brand' => $brand, 'model' => $model, 'trim_name' => $trim,
		'model_year' => $year, 'public_post_id' => (int) $post_id, 'created_at' => $now,
	), array( '%s', '%s', '%s', '%s', '%d', '%d', '%s' ) ) ) {
		throw new RuntimeException( 'Could not create synthetic catalog model: ' . $wpdb->last_error );
	}
	$model_id = (int) $wpdb->insert_id;
	$color = 1 === $index ? 'أبيض لؤلؤي' : ( 2 === $index ? 'أسود' : 'فضي' );
	if ( false === $wpdb->insert( $stock, array(
		'source_identifier' => sprintf( 'QA%06d', $index ), 'model_id' => $model_id, 'vehicle_id' => null,
		'brand' => $brand, 'model' => $model, 'trim_name' => $trim, 'model_year' => $year,
		'exterior_color' => $color, 'interior_color' => 'أسود', 'listed_price' => 12000000 + $index * 10000,
		'supplier_name' => 'Synthetic QA Supplier', 'supplier_id' => null, 'warehouse_name' => 'Synthetic QA Warehouse',
		'notes' => '', 'stock_age' => 0, 'present' => 1, 'last_import_id' => 0, 'created_at' => $now, 'updated_at' => $now,
	), array( '%s', '%d', null, '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', null, '%s', '%s', '%d', '%d', '%d', '%s', '%s' ) ) ) {
		throw new RuntimeException( 'Could not create synthetic Onyx stock: ' . $wpdb->last_error );
	}
}
$config['catalog_post_id'] = $catalog_post_id;
$config['source_stock_count'] = 50;
