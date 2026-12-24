<?php
namespace AutoDealership\Sales;

defined( 'ABSPATH' ) || exit;

/** Local structural checks for a Saudi invoice draft; this does not issue or transmit invoices. */
final class SaudiInvoiceDraftValidator {
	private const DOCUMENT_TYPES = array( 'standard', 'simplified', 'standard_credit_note', 'simplified_credit_note' );

	/**
	 * Validate normalized draft fields without network access or persistence.
	 * Amounts are integer halalas. Returns true or a safe WP_Error machine code.
	 */
	public static function validate( array $draft ) {
		$type = sanitize_key( (string) ( $draft['document_type'] ?? '' ) );
		if ( ! in_array( $type, self::DOCUMENT_TYPES, true ) ) {
			return self::error( 'adc_invoice_draft_type' );
		}
		$buyer_type = sanitize_key( (string) ( $draft['buyer_type'] ?? '' ) );
		if ( ! in_array( $buyer_type, array( 'individual', 'business' ), true ) ) {
			return self::error( 'adc_invoice_draft_buyer_type' );
		}
		if ( ! self::valid_vat_number( (string) ( $draft['seller_vat_number'] ?? '' ) ) ) {
			return self::error( 'adc_invoice_draft_seller_vat' );
		}
		$buyer_vat = trim( (string) ( $draft['buyer_vat_number'] ?? '' ) );
		if ( '' !== $buyer_vat && ! self::valid_vat_number( $buyer_vat ) ) {
			return self::error( 'adc_invoice_draft_buyer_vat' );
		}
		$uuid = strtolower( (string) ( $draft['invoice_uuid'] ?? '' ) );
		if ( ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid ) ) {
			return self::error( 'adc_invoice_draft_uuid' );
		}
		$number = trim( (string) ( $draft['invoice_number'] ?? '' ) );
		if ( '' === $number || mb_strlen( $number ) > 100 || sanitize_text_field( $number ) !== $number ) {
			return self::error( 'adc_invoice_draft_number' );
		}
		if ( 'SAR' !== strtoupper( (string) ( $draft['currency'] ?? '' ) ) ) {
			return self::error( 'adc_invoice_draft_currency' );
		}
		$date = (string) ( $draft['issue_datetime'] ?? '' );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $date );
		$issues = \DateTimeImmutable::getLastErrors();
		if ( ! $parsed || ( is_array( $issues ) && ( $issues['warning_count'] || $issues['error_count'] ) ) || $parsed->format( 'Y-m-d\TH:i:sP' ) !== $date ) {
			return self::error( 'adc_invoice_draft_datetime' );
		}
		$net = self::amount( $draft['net_amount'] ?? null );
		$tax = self::amount( $draft['tax_amount'] ?? null );
		$total = self::amount( $draft['total_amount'] ?? null );
		if ( null === $net || null === $tax || null === $total || $net + $tax !== $total || $total < 1 ) {
			return self::error( 'adc_invoice_draft_totals' );
		}
		return true;
	}

	public static function valid_vat_number( string $value ): bool {
		return 1 === preg_match( '/\A3[0-9]{13}3\z/', $value );
	}

	private static function amount( $value ): ?int {
		if ( ! is_int( $value ) || $value < 0 ) { return null; }
		return $value;
	}

	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, __( 'Invoice draft validation failed.', 'auto-dealership-core' ) );
	}
}
