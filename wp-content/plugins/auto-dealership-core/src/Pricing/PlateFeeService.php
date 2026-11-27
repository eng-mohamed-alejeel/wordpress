<?php
namespace AutoDealership\Pricing;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Resolves company plate-fee profiles without modifying imported Onyx records. */
final class PlateFeeService {
	public const META = '_adc_plate_fee_profile_id';

	private const TYPES = array( 'private_transport', 'commercial_transport' );
	private const DEFAULTS = array(
		'private_transport'    => array( 'option' => 'adc_plate_private_fee_amount', 'default' => 90000, 'field' => 'private_fee_amount' ),
		'commercial_transport' => array( 'option' => 'adc_plate_commercial_fee_amount', 'default' => 120000, 'field' => 'commercial_fee_amount' ),
	);

	public static function types(): array {
		return self::TYPES;
	}

	public static function default_fee( string $type ): int {
		$type = sanitize_key( $type );
		if ( ! isset( self::DEFAULTS[ $type ] ) ) {
			return 0;
		}
		$definition = self::DEFAULTS[ $type ];
		$value      = Money::parse( get_option( $definition['option'], $definition['default'] ) );
		return null === $value ? (int) $definition['default'] : $value;
	}

	public static function profiles( bool $active_only = false ): array {
		if ( ! Schema::is_ready() ) {
			return array();
		}
		global $wpdb;
		$where = $active_only ? ' WHERE active=1' : '';
		$rows  = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'plate_fee_profiles' ) . $where . ' ORDER BY active DESC,name_ar ASC,id ASC', ARRAY_A ) ?: array();
		return array_map( array( self::class, 'normalize' ), $rows );
	}

	/** Portable settings representation; IDs are intentionally excluded. */
	public static function export_profiles(): array {
		return array_map(
			static function ( array $profile ): array {
				return array(
					'profile_key'           => (string) $profile['profile_key'],
					'name_ar'               => (string) $profile['name_ar'],
					'name_en'               => (string) $profile['name_en'],
					'private_fee_amount'    => Money::decimal( (int) $profile['private_fee_amount'] ),
					'commercial_fee_amount' => Money::decimal( (int) $profile['commercial_fee_amount'] ),
					'active'                => (int) $profile['active'],
				);
			},
			self::profiles()
		);
	}

	/**
	 * Import profiles by stable key. Existing profiles not present in the file survive;
	 * IDs and vehicle assignments are never imported.
	 */
	public static function import_profiles( array $profiles ) {
		if ( count( $profiles ) > 500 ) {
			return new \WP_Error( 'adc_plate_profiles_limit', __( 'Too many plate-fee profiles.', 'auto-dealership-core' ) );
		}
		global $wpdb;
		$table = Schema::table( 'plate_fee_profiles' );
		$seen  = array();
		foreach ( $profiles as $input ) {
			if ( ! is_array( $input ) ) {
				return new \WP_Error( 'adc_plate_profile_import', __( 'Invalid plate-fee profile data.', 'auto-dealership-core' ) );
			}
			$key        = substr( sanitize_key( (string) ( $input['profile_key'] ?? '' ) ), 0, 64 );
			$name_ar    = sanitize_text_field( (string) ( $input['name_ar'] ?? '' ) );
			$name_en    = sanitize_text_field( (string) ( $input['name_en'] ?? '' ) );
			$private    = Money::from_major( $input['private_fee_amount'] ?? '' );
			$commercial  = Money::from_major( $input['commercial_fee_amount'] ?? '' );
			$active     = empty( $input['active'] ) ? 0 : 1;
			if ( '' === $key || '' === $name_ar || mb_strlen( $name_ar ) > 190 || mb_strlen( $name_en ) > 190 || null === $private || null === $commercial || isset( $seen[ $key ] ) ) {
				return new \WP_Error( 'adc_plate_profile_import', __( 'Each plate-fee profile needs a unique key, a name and valid fees.', 'auto-dealership-core' ) );
			}
			$seen[ $key ] = true;
			$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $table . ' WHERE profile_key=%s LIMIT 1', $key ), ARRAY_A );
			$before   = is_array( $existing ) ? self::normalize( $existing ) : null;
			$same     = $before && $before['name_ar'] === $name_ar && $before['name_en'] === $name_en && (int) $before['private_fee_amount'] === (int) $private && (int) $before['commercial_fee_amount'] === (int) $commercial && (int) $before['active'] === $active;
			if ( $same ) {
				continue;
			}
			$now  = current_time( 'mysql', true );
			$data = array( 'profile_key' => $key, 'name_ar' => $name_ar, 'name_en' => $name_en, 'private_fee_amount' => $private, 'commercial_fee_amount' => $commercial, 'active' => $active, 'version' => $before ? ( (int) $before['version'] + 1 ) : 1, 'created_by' => $before ? (int) $before['created_by'] : get_current_user_id(), 'created_at' => $before ? $before['created_at'] : $now, 'updated_at' => $now );
			$formats = array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' );
			$ok      = $before ? $wpdb->update( $table, $data, array( 'id' => (int) $before['id'] ), $formats, array( '%d' ) ) : $wpdb->insert( $table, $data, $formats );
			$id      = $before ? (int) $before['id'] : (int) $wpdb->insert_id;
			$after   = $id ? self::get( $id ) : null;
			if ( false === $ok || ! $after || ! AuditLog::record( 'pricing.plate_profile_imported', 'plate_profile', $id, 'Plate-fee profile imported from product settings', $before, $after ) ) {
				return new \WP_Error( 'adc_plate_profile_import', __( 'The plate-fee profile import could not be completed.', 'auto-dealership-core' ) );
			}
		}
		self::clear_cache( 0 );
		return true;
	}

	public static function get( int $id, bool $active_only = false ): ?array {
		if ( $id < 1 || ! Schema::is_ready() ) {
			return null;
		}
		global $wpdb;
		$sql = 'SELECT * FROM ' . Schema::table( 'plate_fee_profiles' ) . ' WHERE id=%d' . ( $active_only ? ' AND active=1' : '' ) . ' LIMIT 1';
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $id ), ARRAY_A );
		return is_array( $row ) ? self::normalize( $row ) : null;
	}

	public static function assigned_profile_id( int $post_id ): int {
		$profile_id = self::sanitize_profile_id( get_post_meta( $post_id, self::META, true ) );
		return is_wp_error( $profile_id ) ? 0 : (int) $profile_id;
	}

	public static function sanitize_profile_id( $value ) {
		if ( '' === $value || null === $value || 0 === $value || '0' === (string) $value ) {
			return 0;
		}
		if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) ) {
			return new \WP_Error( 'adc_plate_profile_invalid', __( 'Invalid plate-fee profile.', 'auto-dealership-core' ) );
		}
		$id = absint( $value );
		if ( $id < 1 || ! self::get( $id ) ) {
			return new \WP_Error( 'adc_plate_profile_invalid', __( 'The selected plate-fee profile is unavailable.', 'auto-dealership-core' ) );
		}
		return $id;
	}

	/** Resolve one amount and its auditable source for a public vehicle. */
	public static function context( int $post_id, string $type ): array {
		$type = sanitize_key( $type );
		$context = array(
			'type'          => in_array( $type, self::TYPES, true ) ? $type : '',
			'amount'        => self::default_fee( $type ),
			'profile_id'    => 0,
			'profile_version' => 0,
			'profile_name'  => '',
			'source'        => 'default',
		);
		if ( $post_id < 1 || '' === $context['type'] ) {
			$context['amount'] = 0;
			return $context;
		}
		$profile = self::get( self::assigned_profile_id( $post_id ), true );
		if ( ! $profile ) {
			return $context;
		}
		$context['amount']          = (int) $profile[ self::DEFAULTS[ $type ]['field'] ];
		$context['profile_id']      = (int) $profile['id'];
		$context['profile_version'] = (int) $profile['version'];
		$context['profile_name']    = (string) ( 'en' === \AutoDealership\Core\Localization::language() && '' !== $profile['name_en'] ? $profile['name_en'] : $profile['name_ar'] );
		$context['source']          = 'profile';
		return $context;
	}

	/** SQL equivalent of context(); used by public price filters and sorting. */
	public static function sql( string $post_id_expression ): string {
		global $wpdb;
		$plate_meta   = $wpdb->postmeta;
		$private      = self::default_fee( 'private_transport' );
		$commercial   = self::default_fee( 'commercial_transport' );
		if ( ! Schema::is_ready() ) {
			return "COALESCE((SELECT CASE meta_value WHEN 'private_transport' THEN {$private} WHEN 'commercial_transport' THEN {$commercial} ELSE 0 END FROM {$plate_meta} WHERE post_id={$post_id_expression} AND meta_key='_car_plate_type' ORDER BY meta_id ASC LIMIT 1),0)";
		}
		$profile_meta = $wpdb->postmeta;
		$profiles     = Schema::table( 'plate_fee_profiles' );
		return "COALESCE((SELECT CASE plate.meta_value WHEN 'private_transport' THEN COALESCE(profile.private_fee_amount,{$private}) WHEN 'commercial_transport' THEN COALESCE(profile.commercial_fee_amount,{$commercial}) ELSE 0 END FROM {$plate_meta} plate LEFT JOIN {$profile_meta} profile_link ON profile_link.post_id=plate.post_id AND profile_link.meta_key='" . self::META . "' LEFT JOIN {$profiles} profile ON profile.id=CAST(profile_link.meta_value AS UNSIGNED) AND profile.active=1 WHERE plate.post_id={$post_id_expression} AND plate.meta_key='_car_plate_type' ORDER BY plate.meta_id ASC LIMIT 1),0)";
	}

	public static function save_profile( array $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'adc_plate_profile_forbidden', __( 'You cannot manage plate-fee profiles.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		$id       = absint( $input['id'] ?? 0 );
		$name_ar  = sanitize_text_field( (string) ( $input['name_ar'] ?? '' ) );
		$name_en  = sanitize_text_field( (string) ( $input['name_en'] ?? '' ) );
		$key      = sanitize_key( (string) ( $input['profile_key'] ?? '' ) );
		$private  = Money::from_major( $input['private_fee_amount'] ?? '' );
		$commercial = Money::from_major( $input['commercial_fee_amount'] ?? '' );
		$active   = empty( $input['active'] ) ? 0 : 1;
		if ( '' === $name_ar || mb_strlen( $name_ar ) > 190 || mb_strlen( $name_en ) > 190 || null === $private || null === $commercial ) {
			return new \WP_Error( 'adc_plate_profile_invalid', __( 'Enter a name and valid non-negative fees using the configured currency precision.', 'auto-dealership-core' ), array( 'status' => 400 ) );
		}
		if ( '' === $key ) {
			$key = sanitize_key( sanitize_title( $name_en ?: $name_ar ) );
		}
		if ( '' === $key ) {
			$key = 'profile-' . substr( hash( 'sha256', $name_ar . '|' . microtime( true ) ), 0, 12 );
		}
		$key = substr( $key, 0, 64 );
		global $wpdb;
		$table = Schema::table( 'plate_fee_profiles' );
		$existing = $id ? self::get( $id ) : null;
		if ( $id && ! $existing ) {
			return new \WP_Error( 'adc_plate_profile_not_found', __( 'The plate-fee profile no longer exists.', 'auto-dealership-core' ), array( 'status' => 404 ) );
		}
		$duplicate = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $table . ' WHERE profile_key=%s AND id<>%d LIMIT 1', $key, $id ) );
		if ( $duplicate ) {
			return new \WP_Error( 'adc_plate_profile_key', __( 'The profile key is already in use.', 'auto-dealership-core' ), array( 'status' => 409 ) );
		}
		$now  = current_time( 'mysql', true );
		$data = array( 'profile_key' => $key, 'name_ar' => $name_ar, 'name_en' => $name_en, 'private_fee_amount' => $private, 'commercial_fee_amount' => $commercial, 'active' => $active, 'version' => $existing ? ( (int) $existing['version'] + 1 ) : 1, 'created_by' => $existing ? (int) $existing['created_by'] : get_current_user_id(), 'created_at' => $existing ? $existing['created_at'] : $now, 'updated_at' => $now );
		$formats = array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' );
		$ok = $id ? $wpdb->update( $table, $data, array( 'id' => $id ), $formats, array( '%d' ) ) : $wpdb->insert( $table, $data, $formats );
		if ( false === $ok ) {
			return new \WP_Error( 'adc_plate_profile_save', __( 'The plate-fee profile could not be saved.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		$id = $id ?: (int) $wpdb->insert_id;
		$after = self::get( $id );
		if ( ! $after || ! AuditLog::record( 'pricing.plate_profile_saved', 'plate_profile', $id, 'Plate-fee profile saved', $existing, $after ) ) {
			if ( $existing ) {
				$wpdb->update( $table, $existing, array( 'id' => $id ) );
			} else {
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			}
			return new \WP_Error( 'adc_plate_profile_audit', __( 'The profile was restored because its audit record could not be saved.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		self::clear_cache( $id );
		return $after;
	}

	public static function deactivate( int $id, string $reason = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'adc_plate_profile_forbidden', __( 'You cannot manage plate-fee profiles.', 'auto-dealership-core' ), array( 'status' => 403 ) );
		}
		$before = self::get( $id );
		if ( ! $before ) {
			return new \WP_Error( 'adc_plate_profile_not_found', __( 'The plate-fee profile no longer exists.', 'auto-dealership-core' ), array( 'status' => 404 ) );
		}
		if ( ! $before['active'] ) {
			return $before;
		}
		global $wpdb;
		$ok = $wpdb->update( Schema::table( 'plate_fee_profiles' ), array( 'active' => 0, 'version' => (int) $before['version'] + 1, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ), array( '%d', '%d', '%s' ), array( '%d' ) );
		$after = self::get( $id );
		if ( 1 !== $ok || ! $after || ! AuditLog::record( 'pricing.plate_profile_deactivated', 'plate_profile', $id, $reason, $before, $after ) ) {
			$wpdb->update( Schema::table( 'plate_fee_profiles' ), $before, array( 'id' => $id ) );
			return new \WP_Error( 'adc_plate_profile_audit', __( 'The profile could not be deactivated and was restored.', 'auto-dealership-core' ), array( 'status' => 500 ) );
		}
		self::clear_cache( $id );
		return $after;
	}

	private static function normalize( array $row ): array {
		foreach ( array( 'id', 'private_fee_amount', 'commercial_fee_amount', 'active', 'version', 'created_by' ) as $key ) {
			$row[ $key ] = (int) ( $row[ $key ] ?? 0 );
		}
		return $row;
	}

	private static function clear_cache( int $id ): void {
		if ( $id > 0 ) {
			wp_cache_delete( 'adc_plate_fee_profile_' . $id, 'adc_pricing' );
		}
		wp_cache_delete( 'adc_plate_fee_profiles', 'adc_pricing' );
		if ( function_exists( 'car_dealer_clear_public_page_cache' ) ) {
			car_dealer_clear_public_page_cache();
		}
	}
}
