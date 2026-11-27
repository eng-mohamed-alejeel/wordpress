<?php
/** Offline safety checks for the generated text registry and resolver. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ADC_PATH', ABSPATH . 'wp-content/plugins/auto-dealership-core/' );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
function is_admin(): bool { return false; }
function get_user_locale(): string { return 'en_US'; }
function get_option( string $name, $default = false ) { return $GLOBALS['adc_text_test_options'][ $name ] ?? $default; }
require ADC_PATH . 'src/Content/TextCatalog.php';

$registry = \AutoDealership\Content\TextCatalog::registry();
if ( count( $registry ) < 3000 ) { throw new RuntimeException( 'Text registry is unexpectedly small.' ); }
$pair = $registry[0];
$key = \AutoDealership\Content\TextCatalog::key( $pair['ar'], $pair['en'] );
$GLOBALS['adc_text_test_options']['adc_text_overrides'] = array(
	$key => array(
		'source_hash' => \AutoDealership\Content\TextCatalog::source_hash( $pair['ar'], $pair['en'] ),
		'ar' => 'Custom Arabic text',
		'en' => 'Custom text',
	),
);
if ( 'Custom text' !== \AutoDealership\Content\TextCatalog::resolve( $pair['ar'], $pair['en'], 'en' ) ) { throw new RuntimeException( 'English override did not resolve.' ); }
if ( 'Custom Arabic text' !== \AutoDealership\Content\TextCatalog::resolve( $pair['ar'], $pair['en'], 'ar' ) ) { throw new RuntimeException( 'Arabic override did not resolve.' ); }
if ( ! is_array( \AutoDealership\Content\TextCatalog::validate( 'عرض {site_name} بنسبة %s', 'Offer from {site_name} at %s' ) ) ) { throw new RuntimeException( 'Valid text tokens were rejected.' ); }
if ( ! \AutoDealership\Content\TextCatalog::validate( 'عرض {site_name}', 'Offer' ) instanceof WP_Error ) { throw new RuntimeException( 'Invalid text tokens were accepted.' ); }
$legacy_key = hash( 'sha256', "copy\0" . $pair['ar'] . "\0" . $pair['en'] );
$GLOBALS['adc_text_test_options']['adc_text_overrides'] = false;
$GLOBALS['adc_text_test_options']['adc_copy_overrides'] = array( $legacy_key => array( 'source_hash' => \AutoDealership\Content\TextCatalog::source_hash( $pair['ar'], $pair['en'] ), 'ar' => 'Legacy Arabic text', 'en' => 'Legacy text' ) );
\AutoDealership\Content\TextCatalog::reset_cache();
if ( 'Legacy text' !== \AutoDealership\Content\TextCatalog::resolve( $pair['ar'], $pair['en'], 'en' ) ) { throw new RuntimeException( 'Legacy text option did not remain readable.' ); }
echo 'PASS text catalog offline checks: ' . count( $registry ) . " registry entries.\n";
