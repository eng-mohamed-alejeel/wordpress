<?php
/** Read-only smoke test for the central public-page editor. */
if ( ! defined( 'ABSPATH' ) ) {
	require dirname( __DIR__, 4 ) . '/wp-load.php';
}
require_once ABSPATH . 'wp-admin/includes/template.php';

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) {
	echo "SKIP editorial content screen: no administrator\n";
	exit( 0 );
}
wp_set_current_user( (int) $admins[0] );

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		echo "FAIL editorial content screen: {$message}\n";
		exit( 1 );
	}
};

$structured_source = (string) file_get_contents( dirname( __DIR__ ) . '/src/Content/StructuredPage.php' );
$check( class_exists( '\\AutoDealership\\Core\\Localization' ) && ! str_contains( $structured_source, 'use AutoDealershipCore\\Localization;' ), 'structured page uses the registered localization namespace' );
$language_probe = \AutoDealership\Core\Localization::with_language( 'en', static function (): array {
	return array( \AutoDealership\Core\Localization::language(), \AutoDealership\Inventory\CatalogPresentation::language() );
} );
$check( array( 'en', 'en' ) === $language_probe, 'explicit rendering language overrides admin and URL language sources' );

$_GET = array( 'edit_page' => 0 );
ob_start();
\AutoDealership\Admin\EditorialContentPage::screen();
$list = (string) ob_get_clean();
$check( str_contains( $list, 'adc-editorial-content-screen' ) && str_contains( $list, 'adc-content-map' ) && str_contains( $list, 'المحرر المرئي' ), 'page list rendered with content management map' );

$pages = get_posts( array( 'post_type' => 'page', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 1 ) );
if ( $pages ) {
	$central_edit_url = add_query_arg( array( 'page' => 'adc-site-content', 'tab' => 'pages', 'edit_page' => (int) $pages[0]->ID ), admin_url( 'admin.php' ) );
	$check( get_edit_post_link( (int) $pages[0]->ID, 'raw' ) === $central_edit_url, 'page edit links use the central page editor' );
	$_GET = array( 'edit_page' => (int) $pages[0]->ID );
	ob_start();
	\AutoDealership\Admin\EditorialContentPage::screen();
	$editor = (string) ob_get_clean();
	$check( str_contains( $editor, 'data-structured-sections' ) && str_contains( $editor, 'data-editor-language-tab="ar"' ) && str_contains( $editor, 'data-editor-language-tab="en"' ) && str_contains( $editor, 'data-translation-state=' ) && str_contains( $editor, 'name="title_ar"' ) && str_contains( $editor, 'name="translation_reviewed"' ) && str_contains( $editor, 'data-structured-panel="hero"' ) && str_contains( $editor, 'data-structured-panel="cards"' ) && str_contains( $editor, 'data-structured-panel="component"' ), 'page editor rendered with bilingual language tabs, translation state and type panels' );
}

// The Home tab is a separate rendering path and must remain compatible with
// the public payload names consumed by site-content-admin.js.
$_GET = array( 'tab' => 'home' );
ob_start();
\AutoDealership\Admin\SiteContentPage::render();
$home = (string) ob_get_clean();
$check( str_contains( $home, 'adc-content-admin' ) && method_exists( '\\AutoDealership\\Content\\SiteContent', 'home_copy_fields' ), 'homepage content screen rendered' );

$active_pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'posts_per_page' => -1 ) );
foreach ( $active_pages as $active_page ) {
	if ( ! \AutoDealership\Content\StructuredPage::is_active( (int) $active_page->ID ) ) { continue; }
	$legacy = (string) get_post_meta( $active_page->ID, '_adc_structured_page_legacy_ar', true );
	if ( preg_match( '~<h[1-6]\\b~i', $legacy ) ) {
		$structured = \AutoDealership\Content\StructuredPage::sections( $active_page );
		$check( count( $structured ) > 1 || '' !== (string) ( $structured[0]['title_ar'] ?? '' ), 'legacy headings remain separated on ' . $active_page->post_name );
	}
}

$faq = get_page_by_path( 'faq' );
if ( $faq instanceof \WP_Post ) {
	$english = \AutoDealership\Content\StructuredPage::render( \AutoDealership\Content\StructuredPage::sections( $faq ), 'en' );
	$check( ! preg_match( '/\p{Arabic}/u', strip_shortcodes( wp_strip_all_tags( $english ) ) ), 'FAQ English render contains no Arabic from dynamic components' );
}

echo "PASS editorial content screen\n";
