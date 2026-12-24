<?php
namespace AutoDealership\Sales;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Core\CurrencySettings;
use AutoDealership\Database\Schema;
use AutoDealership\Database\Transaction;
use AutoDealership\Security\BranchScope;

defined( 'ABSPATH' ) || exit;

/** Stores local preparation drafts only; it has no transport or official-issuance path. */
final class SaudiInvoiceDraftService {
	public static function create( int $sale_id, string $document_type, string $buyer_type = 'individual', string $buyer_vat_number = '' ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_approve_sales' ) ) { return self::error( 'adc_invoice_draft_forbidden', 403 ); }
		$document_type = sanitize_key( $document_type );
		if ( ! in_array( $document_type, array( 'standard', 'simplified' ), true ) ) { return self::error( 'adc_invoice_draft_type', 400 ); }
		$buyer_type = sanitize_key( $buyer_type );
		$buyer_vat_number = trim( sanitize_text_field( $buyer_vat_number ) );
		if ( ! in_array( $buyer_type, array( 'individual', 'business' ), true ) ) { return self::error( 'adc_invoice_draft_buyer_type', 400 ); }
		if ( '' !== $buyer_vat_number && ! SaudiInvoiceDraftValidator::valid_vat_number( $buyer_vat_number ) ) { return self::error( 'adc_invoice_draft_buyer_vat', 400 ); }
		$profile = SaudiInvoiceProfile::current();
		if ( ! $profile['ready'] ) { return self::error( 'adc_invoice_draft_profile_incomplete', 409 ); }
		if ( ! Transaction::begin( array( Schema::table( 'saudi_invoice_drafts' ) ) ) ) { return self::error( 'adc_invoice_draft_storage', 503 ); }
		$sale = $wpdb->get_row( $wpdb->prepare(
			"SELECT s.id,s.status,s.customer_id,s.vehicle_id,s.quotation_id,v.branch_id,q.final_amount,q.tax_amount,q.currency_code FROM " . Schema::table( 'sales' ) . ' s INNER JOIN ' . Schema::table( 'vehicles' ) . ' v ON v.id=s.vehicle_id INNER JOIN ' . Schema::table( 'quotations' ) . ' q ON q.id=s.quotation_id INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=s.customer_id WHERE s.id=%d FOR UPDATE',
			$sale_id
		), ARRAY_A );
		if ( ! $sale || 'approved' !== $sale['status'] || ! BranchScope::allows( (int) $sale['branch_id'] ) ) { return self::rollback( 'adc_invoice_draft_sale_unavailable', 404 ); }
		$sale_currency = strtoupper( (string) $sale['currency_code'] );
		if ( 'SAR' !== CurrencySettings::base_code() || ( '' !== $sale_currency && 'SAR' !== $sale_currency ) ) { return self::rollback( 'adc_invoice_draft_currency', 409 ); }
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'saudi_invoice_drafts' ) . ' WHERE sale_id=%d FOR UPDATE', $sale_id ), ARRAY_A );
		if ( $wpdb->last_error ) { return self::rollback( 'adc_invoice_draft_storage', 503 ); }
		if ( $existing ) {
			$existing_snapshot = json_decode( (string) $existing['snapshot_json'], true );
			$same_buyer = is_array( $existing_snapshot ) && $buyer_type === ( $existing_snapshot['buyer']['type'] ?? '' ) && $buyer_vat_number === ( $existing_snapshot['buyer']['vat_number'] ?? '' );
			$wpdb->query( 'ROLLBACK' );
			return $existing['document_type'] === $document_type && $same_buyer ? array( 'id'=>(int) $existing['id'], 'existing'=>true, 'status'=>$existing['status'], 'data_status'=>$existing['data_status'] ) : self::error( 'adc_invoice_draft_exists', 409 );
		}
		$official = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . Schema::table( 'onyx_documents' ) . " WHERE sale_id=%d AND document_kind='invoice' LIMIT 1", $sale_id ) );
		if ( $wpdb->last_error ) { return self::rollback( 'adc_invoice_draft_storage', 503 ); }
		if ( $official ) { return self::rollback( 'adc_invoice_draft_official_document_exists', 409 ); }
		$gross = (int) $sale['final_amount'];
		$tax = (int) $sale['tax_amount'];
		if ( $gross < 1 || $tax < 0 || $tax > $gross ) { return self::rollback( 'adc_invoice_draft_source_invalid', 409 ); }
		$uuid = wp_generate_uuid4();
		$snapshot = array(
			'snapshot_version'=>1,
			'document_type'=>$document_type,
			'internal_draft_number'=>'DRAFT-SALE-' . (int) $sale['id'],
			'invoice_uuid'=>$uuid,
			'seller'=>array( 'legal_name'=>sanitize_text_field( (string) get_option( 'adc_seller_name', get_bloginfo( 'name' ) ) ), 'vat_number'=>sanitize_text_field( (string) get_option( 'adc_seller_tax_number', '' ) ), 'address'=>sanitize_textarea_field( (string) get_option( 'adc_seller_address', '' ) ) ),
			'buyer'=>array( 'customer_id'=>(int) $sale['customer_id'], 'type'=>$buyer_type, 'vat_number'=>$buyer_vat_number ),
			'sale'=>array( 'sale_id'=>(int) $sale['id'], 'quotation_id'=>(int) $sale['quotation_id'], 'vehicle_id'=>(int) $sale['vehicle_id'], 'branch_id'=>(int) $sale['branch_id'] ),
			'currency'=>'SAR',
			'amounts'=>array( 'net'=>( $gross - $tax ), 'tax'=>$tax, 'total'=>$gross ),
			'source_gaps'=>array_values( array_filter( array( 'buyer_address_not_recorded', 'buyer_identity_not_snapshotted', 'invoice_lines_and_tax_categories_not_snapshotted', '' !== $buyer_vat_number ? 'buyer_tax_number_not_verified' : ( 'business' === $buyer_type ? 'business_tax_status_not_recorded' : '' ) ) ) ),
		);
		$json = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) { return self::rollback( 'adc_invoice_draft_storage', 503 ); }
		$hash = hash( 'sha256', $json );
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert( Schema::table( 'saudi_invoice_drafts' ), array(
			'sale_id'=>(int) $sale['id'], 'branch_id'=>(int) $sale['branch_id'], 'document_type'=>$document_type,
			'invoice_uuid'=>$uuid, 'status'=>'draft', 'data_status'=>'incomplete', 'snapshot_json'=>$json,
			'snapshot_hash'=>$hash, 'created_by'=>get_current_user_id(), 'created_at'=>$now, 'updated_at'=>$now,
		) );
		$id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || ! Transaction::commit( static fn(): bool => AuditLog::record( 'invoice.local_draft_created', 'invoice_draft', $id, 'Local invoice preparation draft created; no official issuance or external delivery', null, array( 'sale_id'=>(int) $sale['id'], 'branch_id'=>(int) $sale['branch_id'], 'document_type'=>$document_type, 'snapshot_hash'=>$hash ) ) ) ) {
			return self::rollback( 'adc_invoice_draft_storage', 503 );
		}
		return array( 'id'=>$id, 'existing'=>false, 'status'=>'draft', 'data_status'=>'incomplete', 'invoice_uuid'=>$uuid );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_approve_sales' ) ) { return null; }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT d.*,c.full_name customer_name FROM ' . Schema::table( 'saudi_invoice_drafts' ) . ' d INNER JOIN ' . Schema::table( 'sales' ) . ' s ON s.id=d.sale_id INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=s.customer_id WHERE d.id=%d', $id ), ARRAY_A );
		if ( ! $row || ! BranchScope::allows( (int) $row['branch_id'] ) || ! hash_equals( (string) $row['snapshot_hash'], hash( 'sha256', (string) $row['snapshot_json'] ) ) ) { return null; }
		$snapshot = json_decode( (string) $row['snapshot_json'], true );
		if ( ! is_array( $snapshot ) ) { return null; }
		$row['snapshot'] = $snapshot;
		return $row;
	}

	/** Save local buyer/address and item details against the exact reviewed draft revision. */
	public static function update_details( int $id, string $expected_hash, string $buyer_name, string $buyer_business_name, string $buyer_address, array $lines ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_approve_sales' ) ) { return self::error( 'adc_invoice_draft_forbidden', 403 ); }
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $expected_hash ) ) { return self::error( 'adc_invoice_draft_revision', 400 ); }
		$buyer_name = sanitize_text_field( $buyer_name );
		$buyer_business_name = sanitize_text_field( $buyer_business_name );
		$buyer_address = sanitize_textarea_field( $buyer_address );
		if ( '' === trim( $buyer_name ) || mb_strlen( $buyer_name ) > 190 || '' === trim( $buyer_address ) || mb_strlen( $buyer_address ) > 1000 || mb_strlen( $buyer_business_name ) > 190 || ! is_array( $lines ) || count( $lines ) < 1 || count( $lines ) > 10 ) { return self::error( 'adc_invoice_draft_details_invalid', 400 ); }
		if ( ! Transaction::begin( array( Schema::table( 'saudi_invoice_drafts' ) ) ) ) { return self::error( 'adc_invoice_draft_storage', 503 ); }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'saudi_invoice_drafts' ) . ' WHERE id=%d FOR UPDATE', $id ), ARRAY_A );
		if ( ! $row || ! BranchScope::allows( (int) $row['branch_id'] ) ) { return self::rollback( 'adc_invoice_draft_not_found', 404 ); }
		if ( 'draft' !== $row['status'] || ! hash_equals( (string) $row['snapshot_hash'], $expected_hash ) || ! hash_equals( (string) $row['snapshot_hash'], hash( 'sha256', (string) $row['snapshot_json'] ) ) ) { return self::rollback( 'adc_invoice_draft_stale', 409 ); }
		$snapshot = json_decode( (string) $row['snapshot_json'], true );
		if ( ! is_array( $snapshot ) || ( 'business' === ( $snapshot['buyer']['type'] ?? '' ) && '' === trim( $buyer_business_name ) ) ) { return self::rollback( 'adc_invoice_draft_details_invalid', 400 ); }
		$normalized_lines = array(); $net_total = 0; $tax_total = 0;
		$categories = array( 'standard_rated', 'zero_rated', 'exempt', 'out_of_scope' );
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) { return self::rollback( 'adc_invoice_draft_line_invalid', 400 ); }
			$description = sanitize_text_field( (string) ( $line['description'] ?? '' ) );
			$category = sanitize_key( (string) ( $line['tax_category'] ?? '' ) );
			$net = $line['net_amount'] ?? null; $tax = $line['tax_amount'] ?? null;
			$net_empty = null === $net || '' === $net; $tax_empty = null === $tax || '' === $tax;
			if ( '' === $description && '' === $category && $net_empty && $tax_empty ) { continue; }
			if ( '' === $description || mb_strlen( $description ) > 190 || ! in_array( $category, $categories, true ) || ! is_int( $net ) || ! is_int( $tax ) || $net < 0 || $tax < 0 || $net > PHP_INT_MAX - $tax || ( $net + $tax ) < 1 || ( 'standard_rated' !== $category && $tax > 0 ) ) { return self::rollback( 'adc_invoice_draft_line_invalid', 400 ); }
			if ( $net_total > PHP_INT_MAX - $net || $tax_total > PHP_INT_MAX - $tax ) { return self::rollback( 'adc_invoice_draft_line_invalid', 400 ); }
			$net_total += $net; $tax_total += $tax;
			$normalized_lines[] = array( 'description'=>$description, 'tax_category'=>$category, 'net_amount'=>$net, 'tax_amount'=>$tax, 'total_amount'=>$net + $tax );
		}
		if ( ! $normalized_lines || $net_total !== (int) ( $snapshot['amounts']['net'] ?? -1 ) || $tax_total !== (int) ( $snapshot['amounts']['tax'] ?? -1 ) ) { return self::rollback( 'adc_invoice_draft_line_totals', 409 ); }
		$before_hash = (string) $row['snapshot_hash'];
		$snapshot['buyer']['name'] = $buyer_name;
		$snapshot['buyer']['business_name'] = 'business' === $snapshot['buyer']['type'] ? $buyer_business_name : '';
		$snapshot['buyer']['address'] = $buyer_address;
		$snapshot['lines'] = $normalized_lines;
		$snapshot['source_gaps'] = array_values( array_diff( (array) ( $snapshot['source_gaps'] ?? array() ), array( 'buyer_address_not_recorded', 'buyer_identity_not_snapshotted', 'invoice_lines_and_tax_categories_not_snapshotted' ) ) );
		$json = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) { return self::rollback( 'adc_invoice_draft_storage', 503 ); }
		$after_hash = hash( 'sha256', $json );
		if ( hash_equals( $before_hash, $after_hash ) ) { $wpdb->query( 'ROLLBACK' ); return array( 'id'=>$id, 'snapshot_hash'=>$after_hash, 'data_status'=>'incomplete', 'line_count'=>count( $normalized_lines ), 'existing'=>true ); }
		if ( 1 !== $wpdb->update( Schema::table( 'saudi_invoice_drafts' ), array( 'snapshot_json'=>$json, 'snapshot_hash'=>$after_hash, 'updated_at'=>current_time( 'mysql', true ) ), array( 'id'=>$id, 'snapshot_hash'=>$before_hash, 'status'=>'draft' ) ) || ! Transaction::commit( static fn(): bool => AuditLog::record( 'invoice.local_draft_updated', 'invoice_draft', $id, 'Local buyer and line details saved; draft remains unissued', array( 'snapshot_hash'=>$before_hash ), array( 'snapshot_hash'=>$after_hash, 'line_count'=>count( $normalized_lines ) ) ) ) ) { return self::rollback( 'adc_invoice_draft_storage', 503 ); }
		return array( 'id'=>$id, 'snapshot_hash'=>$after_hash, 'data_status'=>'incomplete', 'line_count'=>count( $normalized_lines ) );
	}

	private static function rollback( string $code, int $status ) {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		return self::error( $code, $status );
	}

	private static function error( string $code, int $status ): \WP_Error {
		return new \WP_Error( $code, __( 'Local invoice draft could not be created.', 'auto-dealership-core' ), array( 'status'=>$status ) );
	}
}
