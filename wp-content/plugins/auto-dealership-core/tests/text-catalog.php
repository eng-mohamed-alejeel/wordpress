<?php
/** Central text registry and override scenarios for the disposable verification database. */
use AutoDealership\Content\TextCatalog;

if ( ! defined( 'ABSPATH' ) ) { require dirname( __DIR__, 4 ) . '/wp-load.php'; }
if ( ! class_exists( TextCatalog::class ) ) { require_once dirname( __DIR__ ) . '/src/Content/TextCatalog.php'; }

$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$checks ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$checks;
	echo "PASS TextCatalog: {$label}\n";
};

$registry = TextCatalog::registry();
$check( count( $registry ) >= 3000, 'Generated registry contains the reviewed platform text surface' );
$pair = $registry[0];
$key = TextCatalog::key( (string) $pair['ar'], (string) $pair['en'] );
$overrides = array(
	$key => array(
		'source_hash' => TextCatalog::source_hash( (string) $pair['ar'], (string) $pair['en'] ),
		'ar' => 'Company custom Arabic text',
		'en' => 'Company custom text',
	),
);
add_filter( 'pre_option_' . TextCatalog::OPTION, static function () use ( $overrides ) { return $overrides; } );
TextCatalog::reset_cache();
$check( 'Company custom text' === TextCatalog::resolve( (string) $pair['ar'], (string) $pair['en'], 'en' ), 'English override resolves from the database option' );
$check( 'Company custom Arabic text' === TextCatalog::resolve( (string) $pair['ar'], (string) $pair['en'], 'ar' ), 'Arabic override resolves from the database option' );
$check( (string) $pair['en'] === TextCatalog::resolve( (string) $pair['ar'] . ' changed', (string) $pair['en'], 'en' ), 'Stale source hashes never override changed built-in text' );
$valid = TextCatalog::validate( 'عرض {site_name} بنسبة %s', 'Offer from {site_name} at %s' );
$check( is_array( $valid ) && ! is_wp_error( $valid ), 'Matching template variables are accepted' );
$check( is_wp_error( TextCatalog::validate( 'عرض {site_name}', 'Offer' ) ), 'Mismatched template variables are rejected' );
$check( is_wp_error( TextCatalog::validate( 'نص', 'Arabic نص' ) ), 'Arabic content is rejected in the English field' );
echo "TextCatalog checks: {$checks}\n";
