<?php
namespace AutoDealership\API;

use AutoDealership\Pricing\Money;

defined( 'ABSPATH' ) || exit;

/** Normalize API monetary fields against the configured base currency. */
final class CurrencyContract {
	public const FIELDS = array( 'amount','retail_price','minimum_price','purchase_cost','additional_cost','total_cost','wholesale_price','down_payment','monthly_payment','requested_amount','base_amount','fee_amount','promotion_amount','discount_amount','subtotal_amount','tax_amount','final_amount','deposit_required_amount','deposit_amount','verified_amount','margin_before','margin_after','min_price','max_price' );

	public static function input( array $input ) {
		foreach ( self::FIELDS as $field ) {
			$minor_alias = $field . '_minor';
			$alias = $field . '_major';
			if ( array_key_exists( $minor_alias, $input ) ) {
				if ( array_key_exists( $field, $input ) || array_key_exists( $alias, $input ) ) { return new \WP_Error( 'adc_currency_conflict', 'Provide only one of the minor-unit, major-unit, or legacy monetary fields.', array( 'status'=>400 ) ); }
				$minor = Money::parse( $input[$minor_alias] );
				if ( null === $minor ) { return new \WP_Error( 'adc_currency_invalid', 'Provide a non-negative integer minor-unit amount.', array( 'status'=>400 ) ); }
				$input[$field] = $minor;
				unset( $input[$minor_alias] );
			}
			if ( ! array_key_exists( $alias, $input ) ) { continue; }
			if ( array_key_exists( $field, $input ) ) { return new \WP_Error( 'adc_currency_conflict', 'Provide only one of the minor-unit, major-unit, or legacy monetary fields.', array( 'status'=>400 ) ); }
			$minor = Money::from_major( $input[$alias] );
			if ( null === $minor ) { return new \WP_Error( 'adc_currency_invalid', 'Provide a decimal amount with the precision supported by the configured currency.', array( 'status'=>400 ) ); }
			$input[$field] = $minor;
			unset( $input[$alias] );
		}
		if ( isset( $input['acquisition'] ) && is_array( $input['acquisition'] ) ) {
			$input['acquisition'] = self::input( $input['acquisition'] );
			if ( is_wp_error( $input['acquisition'] ) ) { return $input['acquisition']; }
		}
		return $input;
	}

	public static function output( array $data ): array {
		foreach ( $data as $key=>$value ) {
			if ( is_array( $value ) ) { $data[$key] = self::output( $value ); }
			elseif ( in_array( $key, self::FIELDS, true ) && ( null === $value || is_int( $value ) || ( is_string( $value ) && preg_match( '/\A-?[0-9]+\z/', $value ) ) ) ) {
				$data[$key . '_minor'] = null === $value ? null : (int) $value;
				$data[$key . '_major'] = null === $value ? null : Money::decimal( $value );
				if ( ! isset( $data['currency'] ) && ! isset( $data['currency_code'] ) ) { $data['currency'] = \AutoDealership\Core\CurrencySettings::base_code(); }
			}
		}
		return $data;
	}

	/** Detect monetary fields at any nesting level before normalizing their aliases. */
	private static function contains_currency_field( array $input ): bool {
		foreach ( $input as $key => $value ) {
			if ( is_string( $key ) && in_array( preg_replace( '/_(?:minor|major)\\z/', '', $key ), self::FIELDS, true ) ) {
				return true;
			}
			if ( is_array( $value ) && self::contains_currency_field( $value ) ) {
				return true;
			}
		}
		return false;
	}

	public static function endpoint( array $endpoint ): array {
		$original = $endpoint['args'] ?? array();
		$requires_currency = ! empty( $endpoint['adc_requires_currency'] );
		foreach ( self::FIELDS as $field ) {
			if ( ! isset( $original[$field] ) ) { continue; }
			$endpoint['args'][$field]['required'] = false;
			$endpoint['args'][$field]['description'] = 'Legacy integer minor units for the configured base currency. Prefer ' . $field . '_minor or ' . $field . '_major; never provide more than one.';
			unset( $endpoint['args'][$field]['default'] );
			$endpoint['args'][$field . '_minor'] = array( 'type'=>'integer', 'minimum'=>0, 'description'=>'Integer minor units for the configured base currency.' );
			$endpoint['args'][$field . '_major'] = array( 'type'=>'string', 'description'=>'Amount in the configured base currency using major units and the currency-supported precision.' );
		}
		unset( $endpoint['adc_requires_currency'] );
		$callback = $endpoint['callback'];
		$endpoint['callback'] = static function ( \WP_REST_Request $request ) use ( $callback, $original, $requires_currency ) {
			$currency_configured = \AutoDealership\Core\CurrencySettings::is_configured();
			$raw_input = $request->get_params();
			$request_requires_currency = $requires_currency || self::contains_currency_field( $raw_input );
			if ( $request_requires_currency && ! $currency_configured ) { return new \WP_Error( 'adc_currency_required', 'Choose the base currency in Platform setup before submitting monetary data.', array( 'status'=>409 ) ); }
			$input = self::input( $raw_input );
			if ( is_wp_error( $input ) ) { return $input; }
			foreach ( $original as $field=>$schema ) {
				if ( ! in_array( $field, self::FIELDS, true ) ) { continue; }
				if ( ! array_key_exists( $field, $input ) ) {
					if ( ! empty( $schema['required'] ) ) { return new \WP_Error( 'rest_missing_callback_param', 'Missing monetary amount.', array( 'status'=>400 ) ); }
					if ( array_key_exists( 'default', $schema ) ) { $request->set_param( $field, $schema['default'] ); }
					continue;
				}
				$valid = rest_validate_value_from_schema( $input[$field], $schema, $field );
				if ( is_wp_error( $valid ) ) { return $valid; }
				$request->set_param( $field, $input[$field] );
			}
			if ( isset( $input['acquisition'] ) ) { $request->set_param( 'acquisition', $input['acquisition'] ); }
			foreach ( self::FIELDS as $field ) { if ( array_key_exists( $field, $input ) ) { $request->set_param( $field, $input[$field] ); } }
			foreach ( self::FIELDS as $field ) { unset( $request[$field . '_minor'], $request[$field . '_major'] ); }
			$result = call_user_func( $callback, $request );
			if ( is_wp_error( $result ) ) { return $result; }
			$response = rest_ensure_response( $result );
			if ( $currency_configured ) {
				$data = $response->get_data();
				if ( is_array( $data ) ) { $response->set_data( self::output( $data ) ); }
				$response->header( 'X-ADC-Currency', \AutoDealership\Core\CurrencySettings::base_code() );
				$response->header( 'X-ADC-Currency-Decimals', (string) \AutoDealership\Core\CurrencySettings::decimals() );
				$response->header( 'X-ADC-Money-Unit', 'minor; *_major=major' );
			}
			return $response;
		};
		return $endpoint;
	}
}
