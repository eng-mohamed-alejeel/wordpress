<?php
namespace AutoDealership\Content;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Core\Localization;

defined( 'ABSPATH' ) || exit;

/**
 * Structured, tenant-editable page sections.
 *
 * The legacy post content is retained as a recovery copy. Public rendering is
 * switched to the structured record only after an administrator saves it.
 */
final class StructuredPage {
	private const META = '_adc_structured_page_sections';
	private const MODE = '_adc_structured_page_mode';
	private const LEGACY_AR = '_adc_structured_page_legacy_ar';
	private const LEGACY_EN = '_adc_structured_page_legacy_en';
	private const LEGACY_TITLE_AR = '_adc_structured_page_legacy_title_ar';
	private const LEGACY_TITLE_EN = '_adc_structured_page_legacy_title_en';
	private const LEGACY_TITLE_HASH = '_adc_structured_page_legacy_title_hash';
	private const LEGACY_CONTENT_HASH = '_adc_structured_page_legacy_content_hash';
	private const MAX_SECTIONS = 40;
	private const MAX_ITEMS = 12;

	public static function boot(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 9 );
	}

	public static function supports( \WP_Post $page ): bool {
		return 'page' === $page->post_type;
	}

	public static function is_active( int $post_id ): bool {
		return '1' === (string) get_post_meta( $post_id, self::MODE, true ) && is_array( get_post_meta( $post_id, self::META, true ) );
	}

	/** @return array<int,array<string,mixed>> */
	public static function sections( \WP_Post $page ): array {
		$stored = get_post_meta( $page->ID, self::META, true );
		if ( is_array( $stored ) && $stored ) {
			$legacy = (string) get_post_meta( $page->ID, self::LEGACY_AR, true );
			if ( self::is_flattened_legacy( $stored, $legacy ) ) {
				$repaired = self::merge_english_sections( self::legacy_sections( $legacy ), $page );
				if ( $repaired ) { return $repaired; }
			}
			return self::sanitize_sections( $stored );
		}
		return self::defaults( $page );
	}

	/** @return array<string,array{ar:string,en:string}> */
	public static function type_labels(): array {
		return array(
			'hero'      => array( 'ar' => 'مقدمة الصفحة', 'en' => 'Page introduction' ),
			'rich_text' => array( 'ar' => 'نص ومحتوى', 'en' => 'Text content' ),
			'cards'     => array( 'ar' => 'بطاقات وخدمات', 'en' => 'Cards and services' ),
			'component' => array( 'ar' => 'مكوّن من النظام', 'en' => 'System component' ),
			'cta'       => array( 'ar' => 'دعوة إلى الإجراء', 'en' => 'Call to action' ),
		);
	}

	/** @return array<int,array<string,mixed>> */
	private static function defaults( \WP_Post $page ): array {
		$slug = (string) $page->post_name;
		if ( 'about' === $slug ) {
			return self::merge_english_sections( self::about_defaults( (string) $page->post_content ), $page );
		}
		return self::merge_english_sections( self::legacy_sections( (string) $page->post_content ), $page ) ?: array( array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => '', 'title_en' => '', 'body_ar' => '', 'body_en' => '' ) );
	}

	/** Preserve an existing reviewed English copy when a legacy page is first reconstructed. */
	private static function merge_english_sections( array $sections, \WP_Post $page ): array {
		$english = (string) get_post_meta( $page->ID, '_adc_content_en', true );
		if ( '' === trim( $english ) ) { return self::sanitize_sections( $sections ); }
		$translation = self::legacy_sections( $english );
		$translation_text = array_values( array_filter( $translation, static fn( $section ): bool => is_array( $section ) && 'rich_text' === (string) ( $section['type'] ?? '' ) ) );
		$index = 0;
		foreach ( $sections as &$section ) {
			if ( 'rich_text' !== (string) ( $section['type'] ?? '' ) || ! isset( $translation_text[ $index ] ) ) { continue; }
			$section['title_en'] = (string) ( $translation_text[ $index ]['title_ar'] ?? '' );
			$section['body_en'] = (string) ( $translation_text[ $index ]['body_ar'] ?? '' );
			++$index;
		}
		unset( $section );
		return self::sanitize_sections( $sections );
	}

	/** @return array<int,array<string,mixed>> */
	private static function legacy_sections( string $content ): array {
		$sections = array();
		$without_shortcodes = trim( strip_shortcodes( $content ) );
		$blocks = array();
		preg_match_all( '~<(h[1-6]|p|li|blockquote|pre)\b[^>]*>(.*?)</\1>~is', $without_shortcodes, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$text = self::legacy_text( (string) $match[2] );
			if ( '' !== $text ) { $blocks[] = array( 'tag' => strtolower( (string) $match[1] ), 'text' => $text ); }
		}
		if ( ! $blocks ) {
			$plain = self::legacy_text( $without_shortcodes );
			if ( '' !== $plain ) { $sections[] = array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => '', 'title_en' => '', 'body_ar' => $plain, 'body_en' => '' ); }
		} else {
			$title = '';
			$body = array();
			$flush = static function () use ( &$sections, &$title, &$body ): void {
				if ( '' === $title && ! $body ) { return; }
				$sections[] = array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => $title, 'title_en' => '', 'body_ar' => implode( "\n\n", $body ), 'body_en' => '' );
				$title = '';
				$body = array();
			};
			foreach ( $blocks as $block ) {
				if ( str_starts_with( $block['tag'], 'h' ) ) {
					$flush();
					$title = $block['text'];
				} else {
					$body[] = $block['text'];
				}
			}
			$flush();
		}
		foreach ( self::components_from_legacy( $content ) as $component ) {
			$sections[] = array( 'id' => self::id(), 'type' => 'component', 'component' => $component, 'count' => 6, 'price' => 0 );
		}
		return self::sanitize_sections( $sections );
	}

	private static function legacy_text( string $value ): string {
		$value = preg_replace( '~</li>~i', "\n", $value );
		$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = wp_strip_all_tags( (string) $value );
		$value = preg_replace( '/[ \t\r\n]+/u', ' ', (string) $value );
		return trim( (string) $value );
	}

	/** @param array<int,array<string,mixed>> $stored */
	private static function is_flattened_legacy( array $stored, string $legacy ): bool {
		if ( '' === trim( $legacy ) || ! preg_match( '~<h[1-6]\b~i', $legacy ) || empty( $stored[0] ) || 'rich_text' !== (string) ( $stored[0]['type'] ?? '' ) ) { return false; }
		$stored_text = self::legacy_text( (string) ( $stored[0]['body_ar'] ?? '' ) );
		$legacy_text = self::legacy_text( strip_shortcodes( $legacy ) );
		return '' !== $stored_text && $stored_text === $legacy_text;
	}

	/** @return array<int,array<string,mixed>> */
	private static function about_defaults( string $content ): array {
		$find = static function ( string $pattern, string $fallback = '' ) use ( $content ): string {
			return preg_match( $pattern, $content, $match ) ? trim( wp_strip_all_tags( html_entity_decode( (string) $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) : $fallback;
		};
		$hero_title = $find( '~<h1[^>]*>(.*?)</h1>~is', 'معرفة بالسيارات. واهتمام باختيارك.' );
		$hero_lead = $find( '~class="adc-about-lead"[^>]*>(.*?)</p>~is' );
		$story_title = $find( '~class="adc-about-story".*?<h2[^>]*>(.*?)</h2>~is', 'المعلومة أولًا، والقرار لك.' );
		$story_body = array();
		if ( preg_match( '~class="adc-about-story-copy"[^>]*>(.*?)</div>~is', $content, $story ) ) {
			preg_match_all( '~<p[^>]*>(.*?)</p>~is', $story[1], $paragraphs );
			$story_body = array_map( static fn( $value ): string => trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), $paragraphs[1] ?? array() );
		}
		$services = array();
		if ( preg_match( '~class="adc-about-service-grid"[^>]*>(.*?)</div>\s*</section>~is', $content, $grid ) ) {
			preg_match_all( '~class="adc-about-service"[^>]*>.*?<h3[^>]*>(.*?)</h3>.*?<p[^>]*>(.*?)</p>.*?</article>~is', $grid[1], $cards, PREG_SET_ORDER );
			foreach ( $cards as $card ) { $services[] = array( 'title_ar' => trim( wp_strip_all_tags( html_entity_decode( $card[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), 'body_ar' => trim( wp_strip_all_tags( html_entity_decode( $card[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ); }
		}
		return array(
			array( 'id' => self::id(), 'type' => 'hero', 'eyebrow_ar' => $find( '~class="adc-about-eyebrow"[^>]*>(.*?)</p>~is', 'من نحن · [adc_brand_name]' ), 'eyebrow_en' => '', 'title_ar' => $hero_title, 'title_en' => '', 'body_ar' => $hero_lead, 'body_en' => '', 'visual_ar' => $find( '~class="adc-about-visual-copy"[^>]*>.*?<p[^>]*>(.*?)</p>~is', 'وضوح في التفاصيل. عناية في التعامل.' ), 'visual_en' => '' ),
			array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => $story_title, 'title_en' => '', 'body_ar' => implode( "\n\n", $story_body ), 'body_en' => '' ),
			array( 'id' => self::id(), 'type' => 'cards', 'title_ar' => $find( '~class="adc-about-services".*?<h2[^>]*>(.*?)</h2>~is', 'السيارات والعناية بها' ), 'title_en' => '', 'body_ar' => '', 'body_en' => '', 'items' => $services ?: array( array( 'title_ar' => '', 'title_en' => '', 'body_ar' => '', 'body_en' => '' ) ) ),
			array( 'id' => self::id(), 'type' => 'component', 'component' => 'adc_management', 'count' => 6, 'price' => 0 ),
			array( 'id' => self::id(), 'type' => 'component', 'component' => 'adc_about_branches', 'count' => 6, 'price' => 0 ),
			array( 'id' => self::id(), 'type' => 'cta', 'title_ar' => $find( '~class="adc-about-cta".*?<h2[^>]*>(.*?)</h2>~is', 'يسعدنا التعرف على احتياجك.' ), 'title_en' => '', 'body_ar' => $find( '~class="adc-about-cta".*?<p[^>]*>(.*?)</p>~is', 'استعرض السيارات أو أرسل استفسارك، وسيساعدك الفريق في تحديد الخطوة المناسبة.' ), 'body_en' => '' ),
		);
	}

	/** @return array<int,string> */
	private static function components_from_legacy( string $content ): array {
		preg_match_all( '/\[([a-z][a-z0-9_]+)(?:\s[^\]]*)?\]/i', $content, $matches );
		$known = array_column( ComponentEditor::catalog(), 'tag' );
		return array_values( array_unique( array_intersect( array_map( 'sanitize_key', $matches[1] ?? array() ), $known ) ) );
	}

	/** @param array<int,mixed> $sections @return array<int,array<string,mixed>> */
	private static function sanitize_sections( array $sections ): array {
		$out = array();
		$allowed = array_keys( self::type_labels() );
		foreach ( array_slice( $sections, 0, self::MAX_SECTIONS ) as $section ) {
			if ( ! is_array( $section ) || ! in_array( (string) ( $section['type'] ?? '' ), $allowed, true ) ) { continue; }
			$type = sanitize_key( (string) $section['type'] );
			$row = array( 'id' => sanitize_key( (string) ( $section['id'] ?? self::id() ) ), 'type' => $type );
			foreach ( array( 'eyebrow_ar', 'eyebrow_en', 'title_ar', 'title_en', 'body_ar', 'body_en', 'visual_ar', 'visual_en' ) as $key ) { $row[ $key ] = self::text( $section[ $key ] ?? '', 12000 ); }
			if ( 'component' === $type ) { $row['component'] = self::component( $section['component'] ?? '' ); $row['count'] = max( 1, min( 48, absint( $section['count'] ?? 6 ) ) ); $row['price'] = max( 0, min( 100000000, (float) ( $section['price'] ?? 0 ) ) ); }
			if ( 'cards' === $type ) {
				$row['items'] = array();
				foreach ( array_slice( is_array( $section['items'] ?? null ) ? $section['items'] : array(), 0, self::MAX_ITEMS ) as $item ) { if ( ! is_array( $item ) ) { continue; } $row['items'][] = array( 'title_ar' => self::text( $item['title_ar'] ?? '', 300 ), 'title_en' => self::text( $item['title_en'] ?? '', 300 ), 'body_ar' => self::text( $item['body_ar'] ?? '', 3000 ), 'body_en' => self::text( $item['body_en'] ?? '', 3000 ) ); }
			}
			$out[] = $row;
		}
		return $out ?: array( array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => '', 'title_en' => '', 'body_ar' => '', 'body_en' => '' ) );
	}

	private static function text( $value, int $limit ): string {
		$value = sanitize_textarea_field( is_scalar( $value ) ? (string) $value : '' );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $limit ) : substr( $value, 0, $limit );
	}
	private static function component( $value ): string { $value = sanitize_key( is_scalar( $value ) ? (string) $value : '' ); return in_array( $value, array_column( ComponentEditor::catalog(), 'tag' ), true ) ? $value : ''; }
	private static function id(): string { return 'section-' . wp_generate_uuid4(); }

	private static function contains_arabic( string $value ): bool {
		return (bool) preg_match( '/\p{Arabic}/u', $value );
	}

	public static function content( string $content ): string {
		if ( is_admin() || ! is_singular( 'page' ) || get_queried_object_id() !== get_the_ID() || ! self::is_active( get_the_ID() ) ) { return $content; }
		if ( 'en' === Localization::language() ) { return $content; }
		$page = get_post( get_the_ID() );
		return $page instanceof \WP_Post ? self::render( self::sections( $page ), 'ar' ) : $content;
	}

	/** @param array<int,array<string,mixed>> $sections */
	public static function render( array $sections, string $lang = '' ): string {
		$lang = in_array( $lang, array( 'ar', 'en' ), true ) ? $lang : Localization::language();
		return Localization::with_language(
			$lang,
			static function () use ( $sections, $lang ): string {
				$sanitized = self::sanitize_sections( $sections );
				$has_about_hero = in_array( 'hero', array_column( $sanitized, 'type' ), true );
				$root_class = $has_about_hero ? 'adc-about-page adc-structured-page' : 'adc-structured-page';
				$html = '<div class="' . esc_attr( $root_class ) . '" dir="' . ( 'ar' === $lang ? 'rtl' : 'ltr' ) . '">';
				foreach ( $sanitized as $section ) {
					$type = $section['type']; $title = esc_html( (string) ( $section[ 'title_' . $lang ] ?? '' ) ); $body = nl2br( esc_html( (string) ( $section[ 'body_' . $lang ] ?? '' ) ) );
					if ( 'component' === $type && $section['component'] ) { $shortcode = '[' . $section['component']; if ( in_array( $section['component'], array( 'adc_team', 'adc_reviews', 'adc_metrics', 'car_dealer_cars' ), true ) ) { $shortcode .= ' count="' . (int) $section['count'] . '"'; } if ( 'car_dealer_loan_calculator' === $section['component'] ) { $shortcode .= ' price="' . esc_attr( (string) $section['price'] ) . '"'; } $html .= '<section class="adc-structured-section adc-structured-component">' . do_shortcode( $shortcode . ']' ) . '</section>'; continue; }
					if ( 'hero' === $type ) { $html .= '<section class="adc-about-hero adc-structured-section"><div class="adc-about-hero-copy"><p class="adc-about-eyebrow">' . esc_html( (string) ( $section[ 'eyebrow_' . $lang ] ?? '' ) ) . '</p><h1>' . nl2br( $title ) . '</h1><p class="adc-about-lead">' . $body . '</p></div><div class="adc-about-visual"><div class="adc-about-orbit" aria-hidden="true"></div>[adc_about_logo]<div class="adc-about-visual-copy"><p>' . esc_html( (string) ( $section[ 'visual_' . $lang ] ?? '' ) ) . '</p></div></div></section>'; continue; }
					if ( 'cards' === $type ) { $html .= '<section class="adc-about-section adc-about-services adc-structured-section"><div class="adc-about-section-heading"><h2>' . $title . '</h2>' . ( $body ? '<p>' . $body . '</p>' : '' ) . '</div><div class="adc-about-service-grid">'; foreach ( $section['items'] ?? array() as $index => $item ) { $ititle = esc_html( (string) ( $item[ 'title_' . $lang ] ?? '' ) ); $ibody = nl2br( esc_html( (string) ( $item[ 'body_' . $lang ] ?? '' ) ) ); $html .= '<article class="adc-about-service"><span class="adc-about-number" aria-hidden="true">' . esc_html( str_pad( (string) ( $index + 1 ), 2, '0', STR_PAD_LEFT ) ) . '</span><h3>' . $ititle . '</h3><p>' . $ibody . '</p></article>'; } $html .= '</div></section>'; continue; }
					$class = 'cta' === $type ? 'adc-about-cta' : ( 'rich_text' === $type ? ( $has_about_hero ? 'adc-about-section adc-about-story' : 'adc-structured-text' ) : 'adc-structured-section' );
					$html .= '<section class="' . esc_attr( $class ) . ' adc-structured-section">' . ( $title ? '<h2>' . $title . '</h2>' : '' ) . ( $body ? '<div class="adc-about-story-copy"><p>' . $body . '</p></div>' : '' ) . ( 'cta' === $type ? do_shortcode( '[adc_about_actions]' ) : '' ) . '</section>';
				}
				return do_shortcode( $html . '</div>' );
			}
		);
	}

	public static function render_editor( \WP_Post $page ): void {
		wp_enqueue_style( 'adc-structured-page-admin', plugins_url( 'assets/css/structured-page-admin.css', ADC_FILE ), array(), ADC_VERSION );
		wp_enqueue_script( 'adc-structured-page-admin', plugins_url( 'assets/js/structured-page-admin.js', ADC_FILE ), array(), ADC_VERSION, true );
		$sections = self::sections( $page );
		$title_en = (string) get_post_meta( $page->ID, '_adc_title_en', true );
		$reviewed = '' !== $title_en && '' !== (string) PublicEditorialTranslations::approved( $page->ID, '_adc_title_en' ) && '' !== (string) PublicEditorialTranslations::approved( $page->ID, '_adc_content_en' );
		$translation_state = $reviewed ? 'approved' : ( '' !== trim( $title_en . (string) get_post_meta( $page->ID, '_adc_content_en', true ) ) ? 'needs-review' : 'not-added' );
		$translation_label = array( 'approved' => array( 'مراجعة ومعتمدة', 'Reviewed and approved' ), 'needs-review' => array( 'تحتاج مراجعة', 'Needs review' ), 'not-added' => array( 'غير مضافة', 'Not added' ) )[ $translation_state ];
		echo '<div class="adc-structured-editor">';
		echo '<div class="adc-structured-editor-intro"><strong>' . esc_html( SiteContent::t( 'محرر الصفحة المرئي', 'Visual page editor' ) ) . '</strong><p>' . esc_html( SiteContent::t( 'عدّل الأقسام والحقول مباشرة. سيبقى المحتوى القديم محفوظًا للرجوع.', 'Edit sections and fields directly. The legacy content is retained for recovery.' ) ) . '</p></div>';
		echo '<div class="adc-structured-translation-state is-' . esc_attr( $translation_state ) . '" data-translation-state="' . esc_attr( $translation_state ) . '"><strong>' . esc_html( SiteContent::t( 'حالة الترجمة الإنجليزية:', 'English translation status:' ) ) . '</strong> <span>' . esc_html( SiteContent::t( $translation_label[0], $translation_label[1] ) ) . '</span></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="adc-structured-form">';
		echo '<input type="hidden" name="action" value="adc_editorial_content"><input type="hidden" name="structured_page" value="1"><input type="hidden" name="post_id" value="' . esc_attr( $page->ID ) . '"><input type="hidden" name="post_modified_gmt" value="' . esc_attr( $page->post_modified_gmt ) . '">';
		wp_nonce_field( 'adc_editorial_content_' . $page->ID, 'adc_editorial_content_nonce' );
		echo '<nav class="adc-structured-language-tabs" data-editor-language-tabs aria-label="' . esc_attr( SiteContent::t( 'لغة التحرير', 'Editing language' ) ) . '"><button type="button" class="button button-primary" data-editor-language-tab="ar" aria-selected="true">' . esc_html( SiteContent::t( 'العربية', 'Arabic' ) ) . '</button><button type="button" class="button" data-editor-language-tab="en" aria-selected="false">English</button></nav>';
		echo '<div class="adc-structured-fields"><label data-editor-language="ar"><span>' . esc_html( SiteContent::t( 'عنوان الصفحة بالعربية', 'Arabic page title' ) ) . '</span><input name="title_ar" value="' . esc_attr( $page->post_title ) . '" dir="rtl" required></label><label data-editor-language="en" hidden><span>' . esc_html( SiteContent::t( 'عنوان الصفحة بالإنجليزية', 'English page title' ) ) . '</span><input name="title_en" value="' . esc_attr( $title_en ) . '" lang="en" dir="ltr"></label></div>';
		echo '<div class="adc-structured-sections" data-structured-sections>';
		foreach ( $sections as $index => $section ) { self::editor_section( $section, (string) $index ); }
		echo '</div>';
		echo '<template data-structured-template>'; self::editor_section( array( 'id' => self::id(), 'type' => 'rich_text', 'title_ar' => '', 'title_en' => '', 'body_ar' => '', 'body_en' => '' ), '__INDEX__' ); echo '</template>';
		echo '<p class="adc-structured-actions"><button type="button" class="button" data-structured-add>' . esc_html( SiteContent::t( 'إضافة قسم', 'Add section' ) ) . '</button> <button type="submit" class="button button-primary">' . esc_html( SiteContent::t( 'حفظ الصفحة', 'Save page' ) ) . '</button></p>';
		echo '<p><label><input type="checkbox" name="translation_reviewed" value="1" ' . checked( $reviewed, true, false ) . '> ' . esc_html( SiteContent::t( 'راجعت الترجمة الإنجليزية وأعتمد نشرها', 'I reviewed and approve the English translation' ) ) . '</label></p>';
		$legacy = (string) get_post_meta( $page->ID, self::LEGACY_AR, true );
		if ( '' === $legacy ) { $legacy = (string) $page->post_content; }
		echo '<details class="adc-structured-legacy"><summary>' . esc_html( SiteContent::t( 'المحتوى القديم المحفوظ (للمراجعة فقط)', 'Saved legacy content (review only)' ) ) . '</summary><p>' . esc_html( SiteContent::t( 'لن يُستخدم هذا الحقل عند تفعيل المحرر المرئي، لكنه محفوظ للتراجع الآمن.', 'This content is not edited in visual mode; it is retained for safe rollback.' ) ) . '</p><pre>' . esc_html( $legacy ) . '</pre></details>';
		echo '</form>';
		if ( self::is_active( $page->ID ) && metadata_exists( 'post', $page->ID, self::LEGACY_AR ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="adc-structured-restore"><input type="hidden" name="action" value="adc_restore_structured_page"><input type="hidden" name="post_id" value="' . esc_attr( $page->ID ) . '">';
			wp_nonce_field( 'adc_restore_structured_page_' . $page->ID, 'adc_restore_structured_page_nonce' );
			echo '<p>' . esc_html( SiteContent::t( 'يمكنك التراجع إلى النسخة التي كانت موجودة قبل أول تفعيل للمحرر المرئي. لن تُحذف النسخة الاحتياطية.', 'You can restore the version that existed before visual editing was first activated. The backup will be retained.' ) ) . '</p><button type="submit" class="button" onclick="return confirm(\'' . esc_attr( SiteContent::t( 'سيتم تعطيل المحرر المرئي لهذه الصفحة واسترجاع النسخة القديمة. هل تريد المتابعة؟', 'Visual editing will be disabled for this page and the legacy version restored. Continue?' ) ) . '\');">' . esc_html( SiteContent::t( 'استرجاع النسخة القديمة', 'Restore legacy version' ) ) . '</button></form>';
		}
		PublicEditorialTranslations::render_revision_history( $page->ID );
		echo '</div>';
	}

	private static function editor_section( array $section, string $index ): void {
		$type = self::type_labels()[ $section['type'] ?? 'rich_text' ] ?? self::type_labels()['rich_text'];
		$name = static fn( string $key ): string => 'sections[' . $index . '][' . $key . ']';
		echo '<fieldset class="adc-structured-section-card" data-structured-section><legend><span>' . esc_html( SiteContent::t( $type['ar'], $type['en'] ) ) . '</span> <button type="button" class="button-link-delete" data-structured-remove>' . esc_html( SiteContent::t( 'إزالة', 'Remove' ) ) . '</button></legend>';
		echo '<input type="hidden" name="' . esc_attr( $name( 'id' ) ) . '" value="' . esc_attr( $section['id'] ?? self::id() ) . '">';
		echo '<div class="adc-structured-row"><label><span>' . esc_html( SiteContent::t( 'نوع القسم', 'Section type' ) ) . '</span><select name="' . esc_attr( $name( 'type' ) ) . '" data-structured-type>'; foreach ( self::type_labels() as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '" ' . selected( $key, $section['type'] ?? 'rich_text', false ) . '>' . esc_html( SiteContent::t( $label['ar'], $label['en'] ) ) . '</option>'; } echo '</select></label><span class="adc-structured-move"><button type="button" class="button" data-structured-up>↑</button> <button type="button" class="button" data-structured-down>↓</button></span></div>';
		foreach ( array( 'title_ar' => array( 'العنوان بالعربية', 'Arabic heading', 'rtl', 'ar' ), 'title_en' => array( 'العنوان بالإنجليزية', 'English heading', 'ltr', 'en' ), 'body_ar' => array( 'النص بالعربية', 'Arabic text', 'rtl', 'ar' ), 'body_en' => array( 'النص بالإنجليزية', 'English text', 'ltr', 'en' ) ) as $key => $label ) {
			$tag = str_starts_with( $key, 'body_' ) ? 'textarea' : 'input'; $value = (string) ( $section[ $key ] ?? ''); echo '<label class="adc-structured-copy" data-editor-language="' . esc_attr( $label[3] ) . '"' . ( 'en' === $label[3] ? ' hidden' : '' ) . '><span>' . esc_html( SiteContent::t( $label[0], $label[1] ) ) . '</span><' . $tag . ' name="' . esc_attr( $name( $key ) ) . '" ' . ( 'ltr' === $label[2] ? 'lang="en" dir="ltr"' : 'dir="rtl"' ) . ( 'input' === $tag ? ' value="' . esc_attr( $value ) . '"' : '' ) . '>' . ( 'textarea' === $tag ? esc_textarea( $value ) : '' ) . '</' . $tag . '></label>';
		}
		$current_type = (string) ( $section['type'] ?? 'rich_text' );
		$panel_hidden = static fn( string $type ): string => $type === $current_type ? '' : ' hidden';
		echo '<div class="adc-structured-panel" data-structured-panel="hero"' . $panel_hidden( 'hero' ) . '><div class="adc-structured-panel-heading">' . esc_html( SiteContent::t( 'تفاصيل المقدمة', 'Introduction details' ) ) . '</div>';
		foreach ( array( 'eyebrow_ar' => array( 'العنوان الصغير بالعربية', 'Arabic eyebrow', 'ar' ), 'eyebrow_en' => array( 'العنوان الصغير بالإنجليزية', 'English eyebrow', 'en' ), 'visual_ar' => array( 'النص البصري بالعربية', 'Arabic visual note', 'ar' ), 'visual_en' => array( 'النص البصري بالإنجليزية', 'English visual note', 'en' ) ) as $key => $label ) { echo '<label class="adc-structured-copy" data-editor-language="' . esc_attr( $label[2] ) . '"' . ( 'en' === $label[2] ? ' hidden' : '' ) . '><span>' . esc_html( SiteContent::t( $label[0], $label[1] ) ) . '</span><input name="' . esc_attr( $name( $key ) ) . '" value="' . esc_attr( (string) ( $section[ $key ] ?? '' ) ) . '" ' . ( 'en' === $label[2] ? 'lang="en" dir="ltr"' : 'dir="rtl"' ) . '></label>'; }
		echo '</div>';
		echo '<div class="adc-structured-panel" data-structured-panel="component"' . $panel_hidden( 'component' ) . '><div class="adc-structured-panel-heading">' . esc_html( SiteContent::t( 'المكوّن الرسمي', 'Official component' ) ) . '</div><label class="adc-structured-copy"><span>' . esc_html( SiteContent::t( 'اختر مكوّنًا من النظام', 'Choose a system component' ) ) . '</span><select name="' . esc_attr( $name( 'component' ) ) . '"><option value="">' . esc_html( SiteContent::t( 'اختر مكوّنًا', 'Choose a component' ) ) . '</option>'; foreach ( ComponentEditor::catalog() as $item ) { echo '<option value="' . esc_attr( $item['tag'] ) . '" ' . selected( $item['tag'], $section['component'] ?? '', false ) . '>' . esc_html( $item['title'] ) . '</option>'; } echo '</select></label></div>';
		echo '<div class="adc-structured-panel" data-structured-panel="cards"' . $panel_hidden( 'cards' ) . '><div class="adc-structured-panel-heading">' . esc_html( SiteContent::t( 'بطاقات القسم', 'Section cards' ) ) . '</div><div class="adc-structured-items" data-structured-items>'; $items = is_array( $section['items'] ?? null ) && $section['items'] ? $section['items'] : array( array( 'title_ar' => '', 'title_en' => '', 'body_ar' => '', 'body_en' => '' ) ); foreach ( $items as $item_index => $item ) { self::editor_item( $item, $index, (string) $item_index ); } echo '</div><button type="button" class="button" data-structured-add-item>' . esc_html( SiteContent::t( 'إضافة بطاقة', 'Add card' ) ) . '</button></div>';
		echo '</fieldset>';
	}

	private static function editor_item( array $item, string $section, string $index ): void {
		$prefix = 'sections[' . $section . '][items][' . $index . ']'; echo '<div class="adc-structured-item" data-structured-item><button type="button" class="button-link-delete" data-structured-remove-item>' . esc_html( SiteContent::t( 'إزالة البطاقة', 'Remove card' ) ) . '</button><input data-editor-language="ar" name="' . esc_attr( $prefix . '[title_ar]' ) . '" value="' . esc_attr( $item['title_ar'] ?? '' ) . '" placeholder="' . esc_attr( SiteContent::t( 'عنوان البطاقة بالعربية', 'Arabic card title' ) ) . '" dir="rtl"><input data-editor-language="en" hidden name="' . esc_attr( $prefix . '[title_en]' ) . '" value="' . esc_attr( $item['title_en'] ?? '' ) . '" placeholder="' . esc_attr( SiteContent::t( 'عنوان البطاقة بالإنجليزية', 'English card title' ) ) . '" lang="en" dir="ltr"><textarea data-editor-language="ar" name="' . esc_attr( $prefix . '[body_ar]' ) . '" placeholder="' . esc_attr( SiteContent::t( 'وصف البطاقة بالعربية', 'Arabic card description' ) ) . '" dir="rtl">' . esc_textarea( $item['body_ar'] ?? '' ) . '</textarea><textarea data-editor-language="en" hidden name="' . esc_attr( $prefix . '[body_en]' ) . '" placeholder="' . esc_attr( SiteContent::t( 'وصف البطاقة بالإنجليزية', 'English card description' ) ) . '" lang="en" dir="ltr">' . esc_textarea( $item['body_en'] ?? '' ) . '</textarea></div>';
	}

	/** @param array<string,mixed> $input */
	public static function save( \WP_Post $page, array $input ) {
		if ( ! current_user_can( 'edit_post', $page->ID ) ) { return new \WP_Error( 'adc_structured_forbidden', 'You cannot edit this page.' ); }
		$sections = self::sanitize_sections( is_array( $input['sections'] ?? null ) ? $input['sections'] : array() );
		if ( ! $sections ) { return new \WP_Error( 'adc_structured_empty', 'Add at least one page section.' ); }
		foreach ( $sections as $section ) {
			foreach ( array( 'eyebrow_en', 'title_en', 'body_en', 'visual_en' ) as $key ) {
				if ( self::contains_arabic( (string) ( $section[ $key ] ?? '' ) ) ) {
					return new \WP_Error( 'adc_structured_english_arabic', 'English fields must contain English text only.' );
				}
			}
			foreach ( $section['items'] ?? array() as $item ) {
				foreach ( array( 'title_en', 'body_en' ) as $key ) {
					if ( self::contains_arabic( (string) ( $item[ $key ] ?? '' ) ) ) {
						return new \WP_Error( 'adc_structured_english_arabic', 'English fields must contain English text only.' );
					}
				}
			}
		}
		$ar = self::render( $sections, 'ar' ); $en = self::render( $sections, 'en' );
		PublicEditorialTranslations::snapshot( $page->ID, 'structured_page_save' );
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_AR ) ) { update_post_meta( $page->ID, self::LEGACY_AR, $page->post_content ); }
		$legacy_en = (string) get_post_meta( $page->ID, '_adc_content_en', true );
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_EN ) ) { update_post_meta( $page->ID, self::LEGACY_EN, $legacy_en ); }
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_TITLE_AR ) ) { update_post_meta( $page->ID, self::LEGACY_TITLE_AR, $page->post_title ); }
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_TITLE_EN ) ) { update_post_meta( $page->ID, self::LEGACY_TITLE_EN, (string) get_post_meta( $page->ID, '_adc_title_en', true ) ); }
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_TITLE_HASH ) ) { update_post_meta( $page->ID, self::LEGACY_TITLE_HASH, (string) get_post_meta( $page->ID, '_adc_title_en_source_hash', true ) ); }
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_CONTENT_HASH ) ) { update_post_meta( $page->ID, self::LEGACY_CONTENT_HASH, (string) get_post_meta( $page->ID, '_adc_content_en_source_hash', true ) ); }
		$updated = wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_title' => sanitize_text_field( (string) ( $input['title_ar'] ?? $page->post_title ) ), 'post_content' => $ar ) ), true );
		if ( is_wp_error( $updated ) ) { return $updated; }
		update_post_meta( $page->ID, self::META, $sections ); update_post_meta( $page->ID, self::MODE, '1' );
		$reviewed = '1' === (string) ( $input['translation_reviewed'] ?? '' );
		PublicEditorialTranslations::save_editorial( $page->ID, sanitize_text_field( (string) ( $input['title_en'] ?? '' ) ), $en, $reviewed );
		AuditLog::record( 'content.structured_page_updated', 'page', $page->ID, 'Structured page editor', null, array( 'sections' => count( $sections ), 'reviewed' => $reviewed ) );
		return true;
	}

	public static function restore( \WP_Post $page ) {
		if ( ! current_user_can( 'edit_post', $page->ID ) ) { return new \WP_Error( 'adc_structured_forbidden', 'You cannot edit this page.' ); }
		if ( ! metadata_exists( 'post', $page->ID, self::LEGACY_AR ) ) { return new \WP_Error( 'adc_structured_backup_missing', 'No legacy page backup is available.' ); }
		$title = (string) get_post_meta( $page->ID, self::LEGACY_TITLE_AR, true );
		$updated = wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_title' => '' !== $title ? $title : $page->post_title, 'post_content' => (string) get_post_meta( $page->ID, self::LEGACY_AR, true ) ) ), true );
		if ( is_wp_error( $updated ) ) { return $updated; }
		$legacy_title_en = (string) get_post_meta( $page->ID, self::LEGACY_TITLE_EN, true );
		$legacy_content_en = (string) get_post_meta( $page->ID, self::LEGACY_EN, true );
		if ( '' !== $legacy_title_en ) { update_post_meta( $page->ID, '_adc_title_en', $legacy_title_en ); } else { delete_post_meta( $page->ID, '_adc_title_en' ); }
		if ( '' !== $legacy_content_en ) { update_post_meta( $page->ID, '_adc_content_en', $legacy_content_en ); } else { delete_post_meta( $page->ID, '_adc_content_en' ); }
		foreach ( array( '_adc_title_en_source_hash' => self::LEGACY_TITLE_HASH, '_adc_content_en_source_hash' => self::LEGACY_CONTENT_HASH ) as $target => $backup ) {
			$hash = (string) get_post_meta( $page->ID, $backup, true );
			if ( '' !== $hash ) { update_post_meta( $page->ID, $target, $hash ); } else { delete_post_meta( $page->ID, $target ); }
		}
		delete_post_meta( $page->ID, self::META );
		delete_post_meta( $page->ID, self::MODE );
		AuditLog::record( 'content.structured_page_restored', 'page', $page->ID, 'Restored legacy page content', null, array( 'structured_mode' => 'disabled' ) );
		return true;
	}
}
