<?php
namespace AutoDealership\Content;

use AutoDealership\Inventory\CatalogPresentation;

defined( 'ABSPATH' ) || exit;

/** Optional approved English editorial copy for public pages, vehicles and offers. */
final class PublicEditorialTranslations {
	private const TYPES = array( 'page', 'post', 'car', 'car_offer' );
	private const TITLE_META = '_adc_title_en';
	private const CONTENT_META = '_adc_content_en';
	private const STATE_META = '_adc_editorial_translation_state';
	private const HISTORY_META = '_adc_editorial_revision_history';

	public static function boot(): void {
		add_action( 'add_meta_boxes', array( self::class, 'register_box' ) );
		add_action( 'save_post', array( self::class, 'save' ), 20, 2 );
		add_action( 'post_updated', array( self::class, 'capture_legacy_source' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'invalidate_on_source_change' ), 15, 3 );
		add_filter( 'the_title', array( self::class, 'title' ), 8, 2 );
		add_filter( 'the_content', array( self::class, 'content' ), 8 );
		add_filter( 'get_the_excerpt', array( self::class, 'excerpt' ), 8, 2 );
		add_filter( 'document_title_parts', array( self::class, 'document_title' ) );
	}

	public static function register_box(): void {
		foreach ( self::TYPES as $type ) {
			// Pages, vehicles and offers are edited, translated and approved by
			// their canonical editors. A second meta box would create two sources.
			if ( in_array( $type, array( 'page', 'car', 'car_offer' ), true ) ) { continue; }
			add_meta_box( 'adc-public-english', __( 'English public content', 'auto-dealership-core' ), array( self::class, 'render_box' ), $type, 'normal', 'default' );
		}
	}

	public static function render_box( \WP_Post $post ): void {
		wp_nonce_field( 'adc_public_english_' . $post->ID, 'adc_public_english_nonce' );
		$title = (string) get_post_meta( $post->ID, self::TITLE_META, true );
		$content = (string) get_post_meta( $post->ID, self::CONTENT_META, true );
		if ( ( '' !== $title && '' === self::approved( $post->ID, self::TITLE_META ) ) || ( '' !== $content && '' === self::approved( $post->ID, self::CONTENT_META ) ) ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'Needs translation review', 'auto-dealership-core' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Enter approved English copy. Missing or outdated translations show an English notice instead of Arabic content.', 'auto-dealership-core' ) . '</p>';
		echo '<p><label for="adc-title-en"><strong>' . esc_html__( 'English title', 'auto-dealership-core' ) . '</strong></label><br>';
		echo '<input id="adc-title-en" name="adc_title_en" type="text" lang="en" dir="ltr" class="widefat" value="' . esc_attr( $title ) . '"></p>';
		echo '<p><label for="adc-content-en"><strong>' . esc_html__( 'English content', 'auto-dealership-core' ) . '</strong></label><br>';
		echo '<textarea id="adc-content-en" name="adc_content_en" lang="en" dir="ltr" class="widefat" rows="8">' . esc_textarea( $content ) . '</textarea></p>';
		echo '<p><label><input type="checkbox" name="adc_english_reviewed" value="1"> ' . esc_html__( 'I reviewed the English copy against the current original content.', 'auto-dealership-core' ) . '</label></p>';
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! in_array( $post->post_type, self::TYPES, true ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Pages, vehicles and offers save through their canonical editors. Posts
		// still use this compatibility metabox, but write to the same state store.
		if ( in_array( $post->post_type, array( 'page', 'car', 'car_offer' ), true ) ) { return; }
		$nonce = isset( $_POST['adc_public_english_nonce'] ) && is_scalar( $_POST['adc_public_english_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['adc_public_english_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'adc_public_english_' . $post_id ) ) {
			return;
		}
		$translations = array();
		if ( isset( $_POST['adc_title_en'] ) && is_scalar( $_POST['adc_title_en'] ) ) { $translations['title'] = wp_unslash( (string) $_POST['adc_title_en'] ); }
		if ( isset( $_POST['adc_content_en'] ) && is_scalar( $_POST['adc_content_en'] ) ) { $translations['content'] = wp_unslash( (string) $_POST['adc_content_en'] ); }
		if ( $translations ) { self::save_fields( $post_id, $translations, '1' === (string) ( $_POST['adc_english_reviewed'] ?? '' ) ); }
	}

	public static function title( string $title, int $post_id ): string {
		if ( ( is_admin() && ! wp_doing_ajax() ) || 'en' !== CatalogPresentation::language() || ! in_array( get_post_type( $post_id ), self::TYPES, true ) ) {
			return $title;
		}
		$english = self::approved( $post_id, self::TITLE_META );
		return '' !== trim( $english ) ? $english : ( preg_match( '/\p{Arabic}/u', $title ) ? 'Content #' . $post_id : $title );
	}

	/** Keep the browser tab title consistent with the approved public translation. */
	public static function document_title( array $parts ): array {
		if ( is_admin() || 'en' !== CatalogPresentation::language() || ! is_singular( self::TYPES ) ) {
			return $parts;
		}
		$post_id = get_queried_object_id();
		$parts['title'] = self::title( (string) ( $parts['title'] ?? '' ), $post_id );
		return $parts;
	}

	public static function content( string $content ): string {
		if ( is_admin() || 'en' !== CatalogPresentation::language() || ! is_singular( self::TYPES ) || get_queried_object_id() !== get_the_ID() ) {
			return $content;
		}
		$english = self::approved( get_the_ID(), self::CONTENT_META );
		if ( '' !== trim( $english ) ) {
			return $english;
		}
		if ( preg_match( '/\p{Arabic}/u', $content ) ) {
			return '<p class="adc-translation-notice" lang="en">The English translation is awaiting review.</p>';
		}
		return $content;
	}

	public static function approved( int $post_id, string $key ): string {
		if ( ! in_array( $key, array( self::TITLE_META, self::CONTENT_META ), true ) ) { return ''; }
		$post = get_post( $post_id );
		if ( ! $post ) { return ''; }
		$field = self::TITLE_META === $key ? 'title' : 'content';
		$modern = self::approved_field( $post_id, $field );
		if ( '' !== $modern ) { return $modern; }
		$hash = (string) get_post_meta( $post_id, $key . '_source_hash', true );
		$source = self::TITLE_META === $key ? $post->post_title : $post->post_content;
		if ( '' !== $hash && ! hash_equals( $hash, hash( 'sha256', $source ) ) ) { return ''; }
		$copy = (string) get_post_meta( $post_id, $key, true );
		return preg_match( '/\p{Arabic}/u', strip_shortcodes( wp_strip_all_tags( $copy ) ) ) ? '' : $copy;
	}

	/** Save central-editor translations and keep approval tied to the current Arabic source. */
	public static function save_editorial( int $post_id, string $title, string $content, bool $reviewed ): void {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) ) {
			return;
		}
		self::save_fields( $post_id, array( 'title' => $title, 'content' => $content ), $reviewed );
	}

	/**
	 * Fields owned by a public WordPress editorial record. Operational inventory
	 * values remain outside this store and are never translated here.
	 */
	public static function fields_for( string $post_type ): array {
		return array(
			'page'     => array( 'title', 'content' ),
			'post'     => array( 'title', 'content', 'excerpt' ),
			'car'      => array( 'title', 'content', 'excerpt', 'features' ),
			'car_offer' => array( 'title', 'content', 'excerpt' ),
		)[ $post_type ] ?? array();
	}

	private static function source_value( \WP_Post $post, string $field ): string {
		if ( 'title' === $field ) { return (string) $post->post_title; }
		if ( 'content' === $field ) { return (string) $post->post_content; }
		if ( 'excerpt' === $field ) { return (string) $post->post_excerpt; }
		if ( 'features' === $field ) {
			$value = get_post_meta( $post->ID, '_car_features', true );
			return is_array( $value ) ? implode( "\n", array_map( 'strval', $value ) ) : (string) $value;
		}
		return '';
	}

	private static function sanitize_field( string $field, string $value ): string {
		if ( in_array( $field, array( 'title' ), true ) ) { return sanitize_text_field( $value ); }
		if ( 'content' === $field ) { return wp_kses_post( $value ); }
		return sanitize_textarea_field( $value );
	}

	/** @return array<string,mixed> */
	public static function state( int $post_id ): array {
		$value = get_post_meta( $post_id, self::STATE_META, true );
		return is_array( $value ) ? $value : array( 'version' => 1, 'en' => array() );
	}

	/** Return the currently approved copy only when its source fingerprint still matches. */
	public static function approved_field( int $post_id, string $field ): string {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $field, self::fields_for( $post->post_type ), true ) ) { return ''; }
		$entry = self::state( $post_id )['en'][ $field ] ?? array();
		$text = is_array( $entry ) ? (string) ( $entry['text'] ?? '' ) : '';
		$hash = is_array( $entry ) ? (string) ( $entry['source_hash'] ?? '' ) : '';
		if ( '' !== trim( $text ) && 'approved' === ( $entry['status'] ?? '' ) && hash_equals( hash( 'sha256', self::source_value( $post, $field ) ), $hash ) && ! self::contains_arabic( $text ) ) {
			return $text;
		}
		return '';
	}

	/** @return array<string,array<string,mixed>> */
	public static function field_statuses( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) { return array(); }
		$state = self::state( $post_id );
		$result = array();
		foreach ( self::fields_for( $post->post_type ) as $field ) {
			$entry = $state['en'][ $field ] ?? array();
			$text = is_array( $entry ) ? (string) ( $entry['text'] ?? '' ) : '';
			if ( '' === trim( $text ) && in_array( $field, array( 'title', 'content' ), true ) ) {
				$legacy_key = 'title' === $field ? self::TITLE_META : self::CONTENT_META;
				$text = (string) get_post_meta( $post_id, $legacy_key, true );
				if ( '' !== trim( $text ) ) { $entry = array( 'source_hash' => (string) get_post_meta( $post_id, $legacy_key . '_source_hash', true ), 'status' => self::approved( $post_id, $legacy_key ) !== '' ? 'approved' : 'needs_review' ); }
			}
			$valid = '' !== $text && ! self::contains_arabic( $text ) && hash_equals( hash( 'sha256', self::source_value( $post, $field ) ), (string) ( $entry['source_hash'] ?? '' ) );
			$result[ $field ] = '' === trim( $text ) ? 'not_added' : ( $valid && 'approved' === ( $entry['status'] ?? '' ) ? 'approved' : 'needs_review' );
		}
		return $result;
	}

	public static function overall_status( int $post_id ): string {
		$statuses = self::field_statuses( $post_id );
		if ( ! $statuses || ! in_array( 'needs_review', $statuses, true ) && ! in_array( 'not_added', $statuses, true ) ) { return 'approved'; }
		return in_array( 'needs_review', $statuses, true ) ? 'needs_review' : 'not_added';
	}

	/** Save all supplied English editorial fields with reviewer and timestamp metadata. */
	public static function save_fields( int $post_id, array $translations, bool $reviewed ): void {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) ) { return; }
		$state = self::state( $post_id );
		$state['version'] = 1;
		$state['en'] = is_array( $state['en'] ?? null ) ? $state['en'] : array();
		$now = current_time( 'mysql', true );
		foreach ( self::fields_for( $post->post_type ) as $field ) {
			if ( ! array_key_exists( $field, $translations ) ) { continue; }
			$text = self::sanitize_field( $field, is_scalar( $translations[ $field ] ) ? (string) $translations[ $field ] : '' );
			if ( self::contains_arabic( $text ) ) { $text = ''; }
			if ( '' === trim( $text ) ) { unset( $state['en'][ $field ] ); continue; }
			$source_hash = hash( 'sha256', self::source_value( $post, $field ) );
			$state['en'][ $field ] = array(
				'text'        => $text,
				'source_hash' => $source_hash,
				'status'      => $reviewed ? 'approved' : 'needs_review',
				'reviewer_id' => $reviewed ? get_current_user_id() : 0,
				'reviewed_at' => $reviewed ? $now : '',
				'updated_at'  => $now,
			);
		}
		$state['updated_at'] = $now;
		update_post_meta( $post_id, self::STATE_META, $state );

		// Keep the established public filters and older extensions working during migration.
		$legacy = array( self::TITLE_META => $state['en']['title']['text'] ?? '', self::CONTENT_META => $state['en']['content']['text'] ?? '' );
		foreach ( $legacy as $key => $value ) {
			$hash_key = $key . '_source_hash';
			if ( '' === trim( $value ) ) { delete_post_meta( $post_id, $key ); delete_post_meta( $post_id, $hash_key ); continue; }
			update_post_meta( $post_id, $key, $value );
			update_post_meta( $post_id, $hash_key, $reviewed ? hash( 'sha256', self::TITLE_META === $key ? $post->post_title : $post->post_content ) : str_repeat( '0', 64 ) );
		}
	}

	/** Import the established title/content meta into the structured state without changing public content. */
	public static function migrate_legacy( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) ) { return false; }
		$state = self::state( $post_id );
		$state['version'] = 1;
		$state['en'] = is_array( $state['en'] ?? null ) ? $state['en'] : array();
		$changed = false;
		foreach ( array( 'title' => self::TITLE_META, 'content' => self::CONTENT_META ) as $field => $legacy_key ) {
			if ( isset( $state['en'][ $field ] ) && is_array( $state['en'][ $field ] ) && '' !== trim( (string) ( $state['en'][ $field ]['text'] ?? '' ) ) ) { continue; }
			$text = (string) get_post_meta( $post_id, $legacy_key, true );
			if ( '' === trim( $text ) ) { continue; }
			$source = self::source_value( $post, $field );
			$approved = '' !== self::legacy_approved( $post, $legacy_key );
			$state['en'][ $field ] = array( 'text' => self::sanitize_field( $field, $text ), 'source_hash' => hash( 'sha256', $source ), 'status' => $approved ? 'approved' : 'needs_review', 'reviewer_id' => 0, 'reviewed_at' => '', 'updated_at' => current_time( 'mysql', true ) );
			$changed = true;
		}
		if ( ! $changed ) { return false; }
		$state['updated_at'] = current_time( 'mysql', true );
		update_post_meta( $post_id, self::STATE_META, $state );
		return true;
	}

	/** Keep a bounded, editorial-only history before every canonical editor save. */
	public static function snapshot( int $post_id, string $reason = 'editorial_save' ): void {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) ) { return; }
		$features = get_post_meta( $post_id, '_car_features', true );
		$record = array(
			'created_at' => current_time( 'mysql', true ),
			'user_id' => get_current_user_id(),
			'reason' => sanitize_key( $reason ),
			'title' => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'excerpt' => (string) $post->post_excerpt,
			'features' => is_array( $features ) ? array_values( $features ) : (string) $features,
			'translation_state' => self::state( $post_id ),
			'structured_sections' => get_post_meta( $post_id, '_adc_structured_page_sections', true ),
			'structured_mode' => get_post_meta( $post_id, '_adc_structured_page_mode', true ),
		);
		$history = get_post_meta( $post_id, self::HISTORY_META, true );
		$history = is_array( $history ) ? $history : array();
		$signature = hash( 'sha256', wp_json_encode( array( $record['title'], $record['content'], $record['excerpt'], $record['features'], $record['translation_state'], $record['structured_sections'] ) ) );
		if ( ! empty( $history[0]['signature'] ) && hash_equals( (string) $history[0]['signature'], $signature ) ) { return; }
		$record['signature'] = $signature;
		array_unshift( $history, $record );
		update_post_meta( $post_id, self::HISTORY_META, array_slice( $history, 0, 20 ) );
	}

	public static function revisions( int $post_id ): array {
		$value = get_post_meta( $post_id, self::HISTORY_META, true );
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/** Restore only editorial fields; inventory, prices, links and operational metadata remain untouched. */
	public static function restore_revision( int $post_id, int $index ) {
		$post = get_post( $post_id );
		$history = self::revisions( $post_id );
		if ( ! $post || ! isset( $history[ $index ] ) || ! is_array( $history[ $index ] ) ) { return new \WP_Error( 'adc_revision_missing', __( 'The editorial version was not found.', 'auto-dealership-core' ) ); }
		$revision = $history[ $index ];
		self::snapshot( $post_id, 'before_restore' );
		$updated = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_title' => (string) ( $revision['title'] ?? $post->post_title ), 'post_content' => (string) ( $revision['content'] ?? $post->post_content ), 'post_excerpt' => (string) ( $revision['excerpt'] ?? $post->post_excerpt ) ) ), true );
		if ( is_wp_error( $updated ) ) { return $updated; }
		if ( 'car' === $post->post_type && array_key_exists( 'features', $revision ) ) { update_post_meta( $post_id, '_car_features', is_array( $revision['features'] ) ? implode( "\n", array_map( 'strval', $revision['features'] ) ) : (string) $revision['features'] ); }
		if ( is_array( $revision['translation_state'] ?? null ) ) { update_post_meta( $post_id, self::STATE_META, $revision['translation_state'] ); }
		if ( 'page' === $post->post_type ) {
			if ( is_array( $revision['structured_sections'] ?? null ) ) { update_post_meta( $post_id, '_adc_structured_page_sections', $revision['structured_sections'] ); }
			if ( '' !== (string) ( $revision['structured_mode'] ?? '' ) ) { update_post_meta( $post_id, '_adc_structured_page_mode', (string) $revision['structured_mode'] ); }
		}
		clean_post_cache( $post_id );
		return true;
	}

	public static function render_revision_history( int $post_id ): void {
		$history = self::revisions( $post_id );
		if ( ! $history || ! current_user_can( 'edit_post', $post_id ) ) { return; }
		echo '<details class="adc-editorial-revision-history"><summary>' . esc_html__( 'Editorial version history', 'auto-dealership-core' ) . '</summary><p class="description">' . esc_html__( 'Restore an earlier editorial version without changing inventory or pricing data.', 'auto-dealership-core' ) . '</p><ol>';
		foreach ( $history as $index => $revision ) {
			$label = sprintf( '%s · %s', (string) ( $revision['created_at'] ?? '' ), (string) ( $revision['reason'] ?? 'editorial_save' ) );
			echo '<li><span>' . esc_html( $label ) . '</span> <form class="adc-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_restore_editorial_revision"><input type="hidden" name="post_id" value="' . absint( $post_id ) . '"><input type="hidden" name="revision_index" value="' . absint( $index ) . '">';
			wp_nonce_field( 'adc_restore_editorial_revision_' . $post_id . '_' . $index );
			echo '<button type="submit" class="button" onclick="return confirm(\'' . esc_attr__( 'Restore this editorial version?', 'auto-dealership-core' ) . '\');">' . esc_html__( 'Restore', 'auto-dealership-core' ) . '</button></form></li>';
		}
		echo '</ol></details>';
	}

	private static function legacy_approved( \WP_Post $post, string $key ): string {
		$hash = (string) get_post_meta( $post->ID, $key . '_source_hash', true );
		$source = self::TITLE_META === $key ? $post->post_title : $post->post_content;
		if ( '' !== $hash && ! hash_equals( $hash, hash( 'sha256', $source ) ) ) { return ''; }
		$copy = (string) get_post_meta( $post->ID, $key, true );
		return self::contains_arabic( strip_shortcodes( wp_strip_all_tags( $copy ) ) ) ? '' : $copy;
	}

	public static function render_editor_fields( int $post_id, array $fields, string $post_type = '' ): void {
		$post = get_post( $post_id );
		$post_type = $post ? $post->post_type : $post_type;
		if ( ! $post_type || ! self::fields_for( $post_type ) ) { return; }
		$state = $post ? self::state( $post_id ) : array( 'en' => array() );
		$status = $post ? self::overall_status( $post_id ) : 'not_added';
		$labels = array( 'title' => array( 'العنوان', 'Title' ), 'content' => array( 'الوصف والمحتوى', 'Description and content' ), 'excerpt' => array( 'الملخص', 'Summary' ), 'features' => array( 'المزايا', 'Features' ) );
		echo '<section class="adc-editorial-translation-panel" data-editorial-translation-panel><header><h3>' . esc_html__( 'English translation', 'auto-dealership-core' ) . '</h3><span class="adc-editorial-translation-status is-' . esc_attr( $status ) . '">' . esc_html( 'approved' === $status ? __( 'Reviewed and approved', 'auto-dealership-core' ) : ( 'needs_review' === $status ? __( 'Needs review', 'auto-dealership-core' ) : __( 'Not added', 'auto-dealership-core' ) ) ) . '</span></header><p class="description">' . esc_html__( 'English is published only after review against the current Arabic source.', 'auto-dealership-core' ) . '</p><div class="adc-editorial-language-tabs"><button type="button" class="button button-primary" data-editorial-language="ar" aria-selected="true">العربية</button><button type="button" class="button" data-editorial-language="en" aria-selected="false">English</button></div><div data-editorial-language-panel="en">';
		foreach ( $fields as $field ) {
			if ( ! in_array( $field, self::fields_for( $post_type ), true ) ) { continue; }
			$copy = (string) ( $state['en'][ $field ]['text'] ?? '' );
			if ( '' === trim( $copy ) && $post && in_array( $field, array( 'title', 'content' ), true ) ) { $copy = (string) get_post_meta( $post_id, 'title' === $field ? self::TITLE_META : self::CONTENT_META, true ); }
			$tag = 'content' === $field || 'excerpt' === $field || 'features' === $field ? 'textarea' : 'input';
			echo '<label class="adc-editorial-translation-field"><strong>' . esc_html( $labels[ $field ][1] ?? $field ) . '</strong>';
			if ( 'textarea' === $tag ) { echo '<textarea name="translation[' . esc_attr( $field ) . ']" rows="4" lang="en" dir="ltr">' . esc_textarea( $copy ) . '</textarea>'; } else { echo '<input type="text" name="translation[' . esc_attr( $field ) . ']" value="' . esc_attr( $copy ) . '" lang="en" dir="ltr">'; }
			echo '</label>';
		}
		echo '<label class="adc-editorial-translation-review"><input type="checkbox" name="translation_reviewed" value="1" ' . checked( 'approved' === $status, true, false ) . '> ' . esc_html__( 'I reviewed and approve the English translation', 'auto-dealership-core' ) . '</label></div></section>';
	}

	private static function contains_arabic( string $value ): bool { return 1 === preg_match( '/\p{Arabic}/u', wp_strip_all_tags( $value ) ); }

	public static function invalidate_on_source_change( int $id, \WP_Post $after, \WP_Post $before ): void {
		if ( ! in_array( $after->post_type, self::TYPES, true ) ) { return; }
		$changed = $after->post_title !== $before->post_title || self::meaning( $after->post_content ) !== self::meaning( $before->post_content ) || $after->post_excerpt !== $before->post_excerpt;
		if ( ! $changed ) { return; }
		$state = self::state( $id );
		foreach ( $state['en'] ?? array() as &$entry ) { if ( is_array( $entry ) ) { $entry['status'] = 'needs_review'; $entry['reviewer_id'] = 0; $entry['reviewed_at'] = ''; } }
		unset( $entry );
		if ( ! empty( $state['en'] ) ) { update_post_meta( $id, self::STATE_META, $state ); }
	}

	/** Legacy approved copies acquire the old source hash before the first subsequent edit. */
	public static function capture_legacy_source( int $id, \WP_Post $after, \WP_Post $before ): void {
		if ( ! in_array( $after->post_type, self::TYPES, true ) ) { return; }
		foreach ( array( self::TITLE_META => $before->post_title, self::CONTENT_META => $before->post_content ) as $key => $source ) {
			if ( '' !== (string) get_post_meta( $id, $key, true ) && '' === (string) get_post_meta( $id, $key . '_source_hash', true ) ) { update_post_meta( $id, $key . '_source_hash', hash( 'sha256', $source ) ); }
			$next = self::TITLE_META === $key ? $after->post_title : $after->post_content;
			$hash = (string)get_post_meta($id,$key.'_source_hash',true);
			if(hash_equals(hash('sha256',$source),$hash) && self::meaning($source)===self::meaning($next)) { update_post_meta($id,$key.'_source_hash',hash('sha256',$next)); }
		}
	}
	/** Ignore formatting-only edits, retaining link targets and shortcode arguments. */
	public static function meaning(string $content): string {
		$content=\AutoDealership\Core\AboutPage::normalize_legacy_logo($content);
		preg_match_all('/\b(?:href|src)\s*=\s*(["\'])(.*?)\1/is',$content,$links);
		$content=preg_replace('~<(?:br\b[^>]*|/?(?:p|div|section|article|h[1-6]|li|blockquote)\b[^>]*)>~i',' ',$content);
		$text=html_entity_decode(wp_strip_all_tags($content),ENT_QUOTES|ENT_HTML5,'UTF-8');
		return hash('sha256',preg_replace('/\s+/u',' ',trim($text)).wp_json_encode($links[2]??[]));
	}

	public static function excerpt( string $excerpt, \WP_Post $post ): string {
		if ( is_admin() || 'en' !== CatalogPresentation::language() || ! in_array( $post->post_type, self::TYPES, true ) ) { return $excerpt; }
		$english = self::approved( $post->ID, self::CONTENT_META );
		if ( '' !== trim( $english ) ) { return wp_trim_words( wp_strip_all_tags( strip_shortcodes( $english ) ), 35 ); }
		return preg_match( '/\p{Arabic}/u', $excerpt ) ? 'The English translation is awaiting review.' : $excerpt;
	}
}
