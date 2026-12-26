<?php
namespace AutoDealership\Core;

use AutoDealership\Inventory\CatalogPresentation;

defined( 'ABSPATH' ) || exit;

/** Built-in UI translations; stored business keys and customer content stay intact. */
final class Localization {
	private static ?array $catalog = null;
	/** @var array<int,string> */
	private static array $language_overrides = array();

	public static function boot(): void {
		add_filter( 'gettext_auto-dealership-core', array( self::class, 'gettext' ), 20, 3 );
		add_filter( 'gettext_with_context_auto-dealership-core', array( self::class, 'gettext_context' ), 20, 4 );
		add_filter( 'gettext_car-dealer', array( self::class, 'gettext' ), 30, 3 );
		add_filter( 'gettext_with_context_car-dealer', array( self::class, 'gettext_context' ), 30, 4 );
	}

	public static function language(): string {
		$override = self::language_override();
		if ( null !== $override ) { return $override; }
		if ( is_admin() && ! wp_doing_ajax() ) {
			return str_starts_with( get_user_locale(), 'en' ) ? 'en' : 'ar';
		}
		return CatalogPresentation::language();
	}

	public static function language_override(): ?string {
		$language = end( self::$language_overrides );
		return is_string( $language ) && in_array( $language, array( 'ar', 'en' ), true ) ? $language : null;
	}

	public static function push_language( string $language ): void {
		self::$language_overrides[] = in_array( $language, array( 'ar', 'en' ), true ) ? $language : self::platform_language();
	}

	public static function pop_language(): void {
		array_pop( self::$language_overrides );
	}

	/** @return mixed */
	public static function with_language( string $language, callable $callback ) {
		self::push_language( $language );
		try {
			return $callback();
		} finally {
			self::pop_language();
		}
	}

	/** The platform's configured default language, independent of the current user. */
	public static function platform_language(): string {
		if ( class_exists( '\\AutoDealership\\Core\\ProductSetup' ) ) {
			$profile = \AutoDealership\Core\ProductSetup::profile();
			if ( isset( $profile['language'] ) && in_array( $profile['language'], array( 'ar', 'en' ), true ) ) {
				return 'en' === $profile['language'] ? 'en' : 'ar';
			}
		}
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'ar';
		return str_starts_with( $locale, 'en' ) ? 'en' : 'ar';
	}

	/** Map the product language to the WordPress locale used by core admin screens. */
	public static function wordpress_locale( ?string $language = null ): string {
		$language = $language && in_array( $language, array( 'ar', 'en' ), true ) ? $language : self::platform_language();
		return 'en' === $language ? 'en_US' : 'ar';
	}

	/** Keep WordPress's site default aligned with the product profile. */
	public static function sync_wordpress_locale( ?string $language = null ): void {
		update_option( 'WPLANG', self::wordpress_locale( $language ), false );
	}

	/** Normalize a document language without coupling printable HTML to a PDF engine. */
	public static function normalize_document_language( ?string $language = null ): string {
		$language = sanitize_key( (string) ( $language ?: self::language() ) );
		return 'en' === $language ? 'en' : 'ar';
	}

	public static function gettext( string $translation, string $text, string $domain ): string {
		if ( null === self::$catalog ) {
			self::$catalog = require __DIR__ . '/../../languages/ui.php';
		}
		static $labels = null;
		if ( null === $labels ) {
			$labels = require __DIR__ . '/../../languages/labels.php';
		}
		$display = $labels[$text] ?? $text;
		$language = self::language();
		$fallback = self::$catalog[ $language ][ $display ] ?? ( $display !== $text ? $display : $translation );
		if ( ! array_key_exists( $display, self::$catalog[ $language ] ) && class_exists( '\AutoDealership\Content\TextCatalog' ) ) {
			$registered = \AutoDealership\Content\TextCatalog::resolve_single( $display, $language );
			if ( $registered !== $display ) { return ProductSetup::interpolate_text( $registered, $language ); }
		}
		$ar = self::$catalog['ar'][ $display ] ?? $display;
		$en = self::$catalog['en'][ $display ] ?? ( $display !== $text ? $text : $translation );
		$value = class_exists( '\\AutoDealership\\Content\\TextCatalog' ) ? \AutoDealership\Content\TextCatalog::resolve( $ar, $en, $language, $fallback ) : $fallback;
		return ProductSetup::interpolate_text( $value, $language );
	}

	public static function gettext_context( string $translation, string $text, string $context, string $domain ): string {
		return self::gettext( $translation, $text, $domain );
	}

	/** Human-readable display for an internal status, action or reference type. */
	public static function label( string $value ): string {
		static $labels = null;
		if ( null === $labels ) {
			$labels = require __DIR__ . '/../../languages/labels.php';
		}
		return isset( $labels[$value] ) ? __( $labels[$value], 'auto-dealership-core' ) : __( $value, 'auto-dealership-core' );
	}
}
