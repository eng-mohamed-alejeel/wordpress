<?php
/** Read-only checks for the tenant-owned homepage copy contract. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require dirname( __DIR__, 4 ) . '/wp-load.php';

use AutoDealership\Content\SiteContent;

$defaults = SiteContent::defaults();
$required = array(
	'hero' => array( 'primary_action_ar', 'whatsapp_message_en' ),
	'why' => array( 'feature_4_text_ar' ),
	'needs' => array( 'all_action_en' ),
	'branches' => array( 'directions_to_ar' ),
);
foreach ( $required as $section => $fields ) {
	foreach ( $fields as $field ) {
		if ( ! array_key_exists( $field, $defaults['home'][ $section ] ) ) { throw new RuntimeException( "Missing homepage field {$section}.{$field}" ); }
	}
}
$normalized = SiteContent::normalize( $defaults );
if ( is_wp_error( $normalized ) ) { throw new RuntimeException( $normalized->get_error_message() ); }

add_filter( 'pre_option_' . SiteContent::OPTION, static function () use ( $defaults ): array {
	$fixture = $defaults;
	$fixture['home']['hero']['primary_action_ar'] = 'Custom homepage action';
	return $fixture;
} );
if ( 'Custom homepage action' !== SiteContent::home_copy( 'hero', 'primary_action', 'Fallback AR', 'Fallback EN' ) ) {
	throw new RuntimeException( 'Homepage copy did not resolve from the tenant option.' );
}

echo "PASS homepage content contract\n";
