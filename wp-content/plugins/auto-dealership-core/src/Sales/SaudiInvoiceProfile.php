<?php
namespace AutoDealership\Sales;

use AutoDealership\Core\CurrencySettings;

defined( 'ABSPATH' ) || exit;

/** Read-only local completeness check over the existing single-site seller settings. */
final class SaudiInvoiceProfile {
	public static function current(): array {
		return self::assess( array(
			'legal_name' => (string) get_option( 'adc_seller_name', get_bloginfo( 'name' ) ),
			'vat_number' => (string) get_option( 'adc_seller_tax_number', '' ),
			'address' => (string) get_option( 'adc_seller_address', '' ),
			'currency' => CurrencySettings::base_code(),
		) );
	}

	/** Returns structural completeness only; it does not assert legal or ZATCA compliance. */
	public static function assess( array $profile ): array {
		$checks = array(
			'legal_name' => '' !== trim( sanitize_text_field( (string) ( $profile['legal_name'] ?? '' ) ) ),
			'vat_number' => SaudiInvoiceDraftValidator::valid_vat_number( trim( (string) ( $profile['vat_number'] ?? '' ) ) ),
			'address' => '' !== trim( sanitize_textarea_field( (string) ( $profile['address'] ?? '' ) ) ),
			'currency' => 'SAR' === strtoupper( (string) ( $profile['currency'] ?? '' ) ),
		);
		return array( 'ready' => ! in_array( false, $checks, true ), 'checks' => $checks, 'missing' => array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) ) );
	}
}
