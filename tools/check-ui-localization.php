<?php
/** Check literal gettext copy and the reviewed dynamic workflow label catalog. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ADC_PATH', ABSPATH . 'wp-content/plugins/auto-dealership-core/' );
$roots = array( 'wp-content/plugins/auto-dealership-core'=>'auto-dealership-core', 'wp-content/themes/car-dealer'=>'car-dealer' );
$errors = array(); $count = 0;
$translation_pairs = array();
$translation_lines = file( ABSPATH . 'tools/dealership-ui-translations.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
foreach ( $translation_lines ?: array() as $line_number => $line ) {
	if ( str_starts_with( $line, '#' ) ) { continue; }
	$parts = explode( "\t", $line, 2 );
	if ( 2 !== count( $parts ) ) { $errors[] = 'Malformed reviewed translation row ' . ( $line_number + 1 ); continue; }
	$key = hash( 'sha256', $parts[0] . "\0" . $parts[1] );
	if ( isset( $translation_pairs[$key] ) ) { $errors[] = 'Duplicate reviewed translation row ' . ( $line_number + 1 ); }
	$translation_pairs[$key] = true;
}
foreach ( $roots as $folder=>$domain ) {
	$catalog = require ABSPATH . $folder . '/languages/ui.php';
	$scan = 'auto-dealership-core' === $domain ? ABSPATH . $folder . '/src' : ABSPATH . $folder;
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $scan, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( 'php' !== $file->getExtension() || str_contains( $file->getPathname(), DIRECTORY_SEPARATOR . 'languages' . DIRECTORY_SEPARATOR ) ) { continue; }
		$source = file_get_contents( $file->getPathname() );
		preg_match_all( '/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*\x27((?:\\\\.|[^\x27\\\\])*)\x27\s*,\s*\x27' . preg_quote( $domain, '/' ) . '\x27/', $source, $matches );
		foreach ( $matches[1] as $literal ) {
			$text = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $literal );
			$language = preg_match( '/[\x{0600}-\x{06ff}]/u', $text ) ? 'en' : 'ar';
			if ( ! isset( $catalog[$language][$text] ) ) { $errors[] = $file->getFilename() . ': ' . $text; }
			++$count;
		}
	}
}
$catalog = require ABSPATH . 'wp-content/plugins/auto-dealership-core/languages/ui.php';
$labels = require ABSPATH . 'wp-content/plugins/auto-dealership-core/languages/labels.php';
foreach ( $labels as $key=>$label ) {
	if ( ! isset( $catalog['ar'][$label] ) ) { $errors[] = 'Workflow label ' . $key . ': ' . $label; }
}
// Settings tabs pass labels through gettext dynamically, so the literal-call
// scan above cannot see their source strings.
$settings_source = file_get_contents( ABSPATH . 'wp-content/plugins/auto-dealership-core/src/Admin/SettingsPage.php' );
$sections_start = strpos( $settings_source, 'public static function sections(): array' );
$sections_end = false === $sections_start ? false : strpos( $settings_source, 'private static function section(): string', $sections_start );
$sections_source = false === $sections_end ? '' : substr( $settings_source, $sections_start, $sections_end - $sections_start );
preg_match_all( "/'[^']+'\s*=>\s*array\(\s*'([^']+)'/", $sections_source, $section_matches );
foreach ( $section_matches[1] as $section_label ) {
	if ( ! isset( $catalog['en'][$section_label] ) ) { $errors[] = 'Settings section: ' . $section_label; }
}
// Navigation labels are data passed to gettext at runtime, outside literal-call scanning.
function __( $text, $domain = '' ) {
	if ( class_exists( '\AutoDealership\Core\Localization' ) ) { return \AutoDealership\Core\Localization::gettext( (string) $text, (string) $text, (string) $domain ); }
	global $catalog; return $catalog['en'][$text] ?? $text;
}
function is_admin() { return true; }
function wp_doing_ajax() { return false; }
function get_user_locale() { return 'en_US'; }
function get_option( $name, $default = false ) { return $default; }
function wp_specialchars_decode( $text, $quote_style = ENT_QUOTES ) { return html_entity_decode( (string) $text, $quote_style ); }
require ABSPATH . 'wp-content/plugins/auto-dealership-core/src/Core/Localization.php';
require ABSPATH . 'wp-content/plugins/auto-dealership-core/src/Core/ProductSetup.php';
require ABSPATH . 'wp-content/plugins/auto-dealership-core/src/Content/TextCatalog.php';
require ABSPATH . 'wp-content/plugins/auto-dealership-core/src/Admin/Navigation.php';
$resolved_pairs = 0;
foreach ( $catalog['ar'] as $english_source => $arabic_target ) {
	if ( isset( $labels[$english_source] ) ) { continue; } // Persisted workflow keys resolve through languages/labels.php first.
	\AutoDealership\Core\Localization::push_language( 'ar' );
	$rendered = \AutoDealership\Core\Localization::gettext( $english_source, $english_source, 'auto-dealership-core' );
	\AutoDealership\Core\Localization::pop_language();
	if ( $rendered !== \AutoDealership\Core\ProductSetup::interpolate_text( $arabic_target, 'ar' ) ) { $errors[] = 'Arabic locale resolution: ' . $english_source; }
	++$resolved_pairs;
}
foreach ( $catalog['en'] as $arabic_source => $english_target ) {
	\AutoDealership\Core\Localization::push_language( 'en' );
	$rendered = \AutoDealership\Core\Localization::gettext( $arabic_source, $arabic_source, 'auto-dealership-core' );
	\AutoDealership\Core\Localization::pop_language();
	if ( $rendered !== \AutoDealership\Core\ProductSetup::interpolate_text( $english_target, 'en' ) ) { $errors[] = 'English locale resolution: ' . $arabic_source; }
	++$resolved_pairs;
}
$dynamic_settings_count = 0;
foreach ( $section_matches[1] as $section_label ) {
	$rendered = \AutoDealership\Core\Localization::gettext( $section_label, $section_label, 'auto-dealership-core' );
	if ( preg_match( '/\p{Arabic}/u', $rendered ) ) { $errors[] = 'Settings section renders Arabic in English locale: ' . $section_label; }
	++$dynamic_settings_count;
}
$navigation_count = 0;
foreach ( \AutoDealership\Admin\Navigation::groups() as $group ) {
	foreach ( array_merge( array( array( 'title'=>$group['title'] ) ), $group['items'] ) as $item ) {
		foreach ( array( $item['title'], $item['description'] ?? '' ) as $copy ) { if ( preg_match( '/\p{Arabic}/u', $copy ) ) { $errors[] = 'Navigation: ' . $copy; } }
		++$navigation_count;
	}
}
if ( $errors ) { fwrite( STDERR, implode( "\n", array_unique( $errors ) ) . "\n" ); exit( 1 ); }
echo "PASS {$count} literal gettext occurrences, {$resolved_pairs} resolved catalog directions, " . count( $labels ) . " workflow labels, {$dynamic_settings_count} dynamic settings sections and {$navigation_count} navigation titles; no duplicate translation pairs.\n";
