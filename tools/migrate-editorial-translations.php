<?php
/** Inspect or safely migrate legacy public translation meta into structured post state. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( '--inspect', '--apply' ), true ) ) {
	fwrite( STDERR, "Usage: php tools/migrate-editorial-translations.php --inspect|--apply\n" );
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__ ) . '/wp-load.php';

$types = array( 'page', 'car', 'car_offer' );
$posts = get_posts( array( 'post_type' => $types, 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true ) );
$report = array( 'posts' => count( $posts ), 'with_legacy_copy' => 0, 'approved' => 0, 'needs_review' => 0, 'not_added' => 0, 'changes' => array() );
$backup = array();
foreach ( $posts as $post ) {
	$title = (string) get_post_meta( $post->ID, '_adc_title_en', true );
	$content = (string) get_post_meta( $post->ID, '_adc_content_en', true );
	$state = \AutoDealership\Content\PublicEditorialTranslations::state( $post->ID );
	$status = \AutoDealership\Content\PublicEditorialTranslations::overall_status( $post->ID );
	if ( '' !== trim( $title . $content ) ) { ++$report['with_legacy_copy']; }
	++$report[ $status ];
	if ( ! isset( $state['en']['title'], $state['en']['content'] ) && '' !== trim( $title . $content ) ) {
		$report['changes'][] = array( 'id' => (int) $post->ID, 'type' => $post->post_type, 'slug' => $post->post_name, 'status' => $status );
		$backup[] = array( 'id' => (int) $post->ID, 'type' => $post->post_type, 'title' => $post->post_title, 'content' => $post->post_content, 'meta' => array( '_adc_title_en' => $title, '_adc_content_en' => $content, '_adc_title_en_source_hash' => get_post_meta( $post->ID, '_adc_title_en_source_hash', true ), '_adc_content_en_source_hash' => get_post_meta( $post->ID, '_adc_content_en_source_hash', true ), '_adc_editorial_translation_state' => get_post_meta( $post->ID, '_adc_editorial_translation_state', true ) ) );
	}
}

if ( '--inspect' === $argv[1] ) {
	echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
	exit( 0 );
}

$root = dirname( __DIR__ );
$backup_path = $root . '/.tmp/editorial-translations-before-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.json';
if ( ! is_dir( $root . '/.tmp' ) || false === file_put_contents( $backup_path, wp_json_encode( $backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
	fwrite( STDERR, "Cannot create the editorial translation backup; no data was changed.\n" );
	exit( 2 );
}

$migrated = 0;
foreach ( $posts as $post ) { if ( \AutoDealership\Content\PublicEditorialTranslations::migrate_legacy( (int) $post->ID ) ) { ++$migrated; } }
echo wp_json_encode( array( 'report' => $report, 'migrated' => $migrated, 'backup' => $backup_path, 'content_changed' => false ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
