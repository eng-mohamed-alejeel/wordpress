<?php
namespace AutoDealership\Content;

defined( 'ABSPATH' ) || exit;

/** Database-backed overrides for reviewed platform text without changing business semantics. */
final class TextCatalog {
	public const OPTION = 'adc_text_overrides';
	private const LEGACY_OPTION = 'adc_copy_overrides';
	private const REGISTRY = ADC_PATH . 'resources/text-registry.php';
	private static ?array $registry = null;
	private static ?array $overrides = null;

	public static function boot(): void {
		add_action( 'admin_init', static function (): void {
			if ( current_user_can( 'manage_options' ) ) { self::migrate_legacy_option(); self::ensure_option(); }
		} );
		add_action( 'wp_head', array( self::class, 'print_runtime' ), 1 );
		add_action( 'admin_head', array( self::class, 'print_runtime' ), 1 );
	}

	/** Emit only customized pairs; browser assets retain their built-in bilingual fallback otherwise. */
	public static function print_runtime(): void {
		$overrides = self::runtime_overrides();
		if ( ! $overrides ) {
			return;
		}
		$payload = wp_json_encode( $overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		echo '<script id="adc-text-runtime">window.adcText=window.adcCopyText=(function(map){return function(ar,en){return Object.prototype.hasOwnProperty.call(map,ar)?map[ar]:(Object.prototype.hasOwnProperty.call(map,en)?map[en]:(\'en\'===document.documentElement.lang.slice(0,2)?en:ar));};})(' . $payload . ');</script>';
	}

	private static function ensure_option(): void {
		if ( false === get_option( self::OPTION, false ) ) { add_option( self::OPTION, array(), '', false ); }
	}

	/** Move legacy overrides to the text namespace without deleting the old recovery copy. */
	private static function migrate_legacy_option(): void {
		if ( false !== get_option( self::OPTION, false ) ) { return; }
		$legacy = get_option( self::LEGACY_OPTION, false );
		if ( is_array( $legacy ) ) { add_option( self::OPTION, $legacy, '', false ); }
	}

	/** @return array<int,array{ar:string,en:string,source:string}> */
	public static function registry(): array {
		if ( null === self::$registry ) {
			$value = is_readable( self::REGISTRY ) ? require self::REGISTRY : array();
			self::$registry = is_array( $value ) ? array_values( array_filter( $value, static fn( $row ): bool => is_array( $row ) && isset( $row['ar'], $row['en'] ) ) ) : array();
		}
		return self::$registry;
	}

	/** @return array<string,array<string,mixed>> */
	private static function overrides(): array {
		if ( null === self::$overrides ) {
			$value = get_option( self::OPTION, false );
			$legacy = get_option( self::LEGACY_OPTION, array() );
			$modern = is_array( $value ) ? $value : array();
			$legacy = is_array( $legacy ) ? $legacy : array();
			self::$overrides = array_merge( $legacy, $modern );
		}
		return self::$overrides;
	}

	/** Clear the in-request cache after an external option update or an isolated test fixture. */
	public static function reset_cache(): void { self::$overrides = null; }

	/** @return array<string,string> */
	private static function runtime_overrides(): array {
		$language = self::language();
		$map = array();
		foreach ( self::registry() as $entry ) {
			$ar = (string) $entry['ar'];
			$en = (string) $entry['en'];
			$row = self::stored_override( $ar, $en );
			if ( ! is_array( $row ) || ! hash_equals( self::source_hash( $ar, $en ), (string) ( $row['source_hash'] ?? '' ) ) ) {
				continue;
			}
			$value = 'en' === $language ? (string) ( $row['en'] ?? '' ) : (string) ( $row['ar'] ?? '' );
			if ( '' !== trim( $value ) ) {
				$map[ $ar ] = $value;
				$map[ $en ] = $value;
			}
		}
		return $map;
	}

	public static function key( string $ar, string $en ): string { return hash( 'sha256', "text\0" . $ar . "\0" . $en ); }
	private static function legacy_key( string $ar, string $en ): string { return hash( 'sha256', "copy\0" . $ar . "\0" . $en ); }
	private static function stored_override( string $ar, string $en ): array {
		$overrides = self::overrides();
		$row = $overrides[ self::key( $ar, $en ) ] ?? ( $overrides[ self::legacy_key( $ar, $en ) ] ?? array() );
		return is_array( $row ) ? $row : array();
	}

	public static function source_hash( string $ar, string $en ): string {
		return hash( 'sha256', $ar . "\0" . $en );
	}

	public static function language(): string {
		if ( class_exists( '\AutoDealership\Core\Localization' ) ) { return 'en' === \AutoDealership\Core\Localization::language() ? 'en' : 'ar'; }
		return is_admin() && str_starts_with( (string) get_user_locale(), 'en' ) ? 'en' : 'ar';
	}

	/** Resolve an editable override, or retain the supplied built-in fallback. */
	public static function resolve( string $ar, string $en, string $language, ?string $fallback = null ): string {
		$row = self::stored_override( $ar, $en );
		if ( is_array( $row ) && hash_equals( self::source_hash( $ar, $en ), (string) ( $row['source_hash'] ?? '' ) ) ) {
			$value = 'en' === $language ? (string) ( $row['en'] ?? '' ) : (string) ( $row['ar'] ?? '' );
			if ( '' !== trim( $value ) ) { return $value; }
		}
		return null === $fallback ? ( 'en' === $language ? $en : $ar ) : $fallback;
	}

	/**
	 * Resolve a small bilingual text map for a browser asset.
	 *
	 * @param array<string,array{ar:string,en:string}> $pairs
	 * @return array<string,string>
	 */
	public static function script_pairs( array $pairs ): array {
		$language = self::language();
		$result = array();
		foreach ( $pairs as $key => $pair ) {
			if ( ! is_array( $pair ) || ! isset( $pair['ar'], $pair['en'] ) ) {
				continue;
			}
			$result[ sanitize_key( (string) $key ) ] = self::resolve( (string) $pair['ar'], (string) $pair['en'], $language );
		}
		return $result;
	}

	/** Resolve a previously registered single-language string, useful for mail and legacy text helpers. */
	public static function resolve_single( string $text, string $language ): string {
		foreach ( self::registry() as $entry ) {
			$ar = (string) $entry['ar'];
			$en = (string) $entry['en'];
			if ( $text === $ar || $text === $en ) {
				return self::resolve( $ar, $en, $language );
			}
		}
		return $text;
	}

	/** Return all registry entries with their current approved overrides. */
	public static function entries( string $search = '', int $page = 1, int $per_page = 40 ): array {
		$search = mb_strtolower( trim( $search ) );
		$rows = array();
		foreach ( self::registry() as $entry ) {
			$ar = (string) $entry['ar']; $en = (string) $entry['en'];
			if ( '' !== $search && false === mb_strpos( mb_strtolower( $ar . ' ' . $en . ' ' . (string) ( $entry['source'] ?? '' ) ), $search ) ) { continue; }
			$key = self::key( $ar, $en ); $override = self::stored_override( $ar, $en );
			$rows[] = array( 'key'=>$key, 'ar'=>$ar, 'en'=>$en, 'source'=>(string) ( $entry['source'] ?? '' ), 'ar_override'=>(string) ( $override['ar'] ?? '' ), 'en_override'=>(string) ( $override['en'] ?? '' ), 'updated_at'=>(string) ( $override['updated_at'] ?? '' ) );
		}
		$offset = max( 0, ( $page - 1 ) * $per_page );
		return array_slice( $rows, $offset, max( 1, min( 100, $per_page ) ) );
	}

	public static function count( string $search = '' ): int {
		$search = mb_strtolower( trim( $search ) );
		$count = 0;
		foreach ( self::registry() as $entry ) {
			$ar = (string) $entry['ar'];
			$en = (string) $entry['en'];
			$source = (string) ( $entry['source'] ?? '' );
			if ( '' === $search || false !== mb_strpos( mb_strtolower( $ar . ' ' . $en . ' ' . $source ), $search ) ) {
				$count++;
			}
		}
		return $count;
	}

	/** @return array{ar:string,en:string}|\WP_Error */
	public static function validate( string $ar, string $en ) {
		if ( strlen( $ar ) > 30000 || strlen( $en ) > 30000 ) { return new \WP_Error( 'adc_text_length', 'The text is too long.' ); }
		if ( preg_match( '/\p{Arabic}/u', $en ) ) { return new \WP_Error( 'adc_text_language', 'English text must not contain Arabic text.' ); }
		$tokens = static function ( string $value ): array {
			preg_match_all( '/\{[a-zA-Z0-9_.-]+\}|%(?:\d+\$)?[sdf]/', $value, $matches );
			$tokens = $matches[0] ?? array(); sort( $tokens ); return $tokens;
		};
		if ( $tokens( $ar ) !== $tokens( $en ) ) { return new \WP_Error( 'adc_text_tokens', 'Arabic and English text must contain the same template variables.' ); }
		return array( 'ar'=>$ar, 'en'=>$en );
	}

	public static function save( string $ar_source, string $en_source, string $ar, string $en ) {
		if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'adc_text_forbidden', 'Administrator access is required.' ); }
		$valid = self::validate( $ar, $en ); if ( is_wp_error( $valid ) ) { return $valid; }
		$key = self::key( $ar_source, $en_source ); $overrides = self::overrides();
		if ( '' === trim( $ar ) && '' === trim( $en ) ) { unset( $overrides[ $key ] ); }
		else { $overrides[ $key ] = array( 'source_hash'=>self::source_hash( $ar_source, $en_source), 'ar'=>$ar, 'en'=>$en, 'updated_by'=>get_current_user_id(), 'updated_at'=>current_time( 'mysql', true ) ); }
		if ( ! update_option( self::OPTION, $overrides, false ) ) {
			$stored = get_option( self::OPTION, array() );
			if ( $stored !== $overrides ) { return new \WP_Error( 'adc_text_storage', 'The text could not be saved.' ); }
		}
		self::$overrides = $overrides;
		if ( class_exists( '\AutoDealership\Cache\CacheManager' ) ) { \AutoDealership\Cache\CacheManager::purge_all( 'text_catalog' ); }
		if ( class_exists( '\AutoDealership\Audit\AuditLog' ) ) { \AutoDealership\Audit\AuditLog::record( 'content.text_saved', 'text_catalog', 0, '', null, array( 'key'=>$key, 'language_fields'=>array( 'ar','en' ) ) ); }
		return true;
	}
}
