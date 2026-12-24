<?php
use AutoDealership\Sales\SaudiInvoiceDraftValidator;
use AutoDealership\Sales\SaudiInvoiceProfile;

$saudi_invoice_draft = array(
	'document_type' => 'standard',
	'buyer_type' => 'individual',
	'seller_vat_number' => '300000000000003',
	'buyer_vat_number' => '',
	'invoice_uuid' => '1d81e26b-3c39-4f9e-8c55-32451408f9be',
	'invoice_number' => 'LOCAL-DRAFT-001',
	'currency' => 'SAR',
	'issue_datetime' => gmdate( 'Y-m-d\TH:i:s+00:00' ),
	'net_amount' => 10000,
	'tax_amount' => 1500,
	'total_amount' => 11500,
);
adc_check( true === SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft ), 'Local Saudi invoice draft accepts structurally valid SAR amounts without external delivery.' );
$saudi_business_draft = $saudi_invoice_draft;
$saudi_business_draft['buyer_type'] = 'business';
$saudi_business_draft['buyer_vat_number'] = '300000000000003';
adc_check( true === SaudiInvoiceDraftValidator::validate( $saudi_business_draft ), 'Local Saudi invoice draft supports a business buyer with an optional well-formed VAT number.' );
$saudi_invoice_draft['total_amount'] = 11501;
adc_check( is_wp_error( SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft ) ) && 'adc_invoice_draft_totals' === SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft )->get_error_code(), 'Local Saudi invoice draft rejects unbalanced totals.' );
$saudi_invoice_draft['total_amount'] = 11500;
$saudi_invoice_draft['seller_vat_number'] = '300000000000004';
adc_check( is_wp_error( SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft ) ) && 'adc_invoice_draft_seller_vat' === SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft )->get_error_code(), 'Local Saudi invoice draft rejects malformed seller VAT numbers.' );
$saudi_invoice_draft['seller_vat_number'] = '300000000000003';
$saudi_invoice_draft['document_type'] = 'unknown';
adc_check( is_wp_error( SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft ) ) && 'adc_invoice_draft_type' === SaudiInvoiceDraftValidator::validate( $saudi_invoice_draft )->get_error_code(), 'Local Saudi invoice draft rejects unsupported document types.' );
$saudi_profile = SaudiInvoiceProfile::assess( array( 'legal_name'=>'مؤسسة اختبار', 'vat_number'=>'300000000000003', 'address'=>'الرياض', 'currency'=>'SAR' ) );
adc_check( true === $saudi_profile['ready'] && array() === $saudi_profile['missing'], 'Single-site seller profile passes local completeness checks when existing fields are structurally valid.' );
$saudi_profile = SaudiInvoiceProfile::assess( array( 'legal_name'=>'مؤسسة اختبار', 'vat_number'=>'', 'address'=>'الرياض', 'currency'=>'USD' ) );
adc_check( false === $saudi_profile['ready'] && in_array( 'vat_number', $saudi_profile['missing'], true ) && in_array( 'currency', $saudi_profile['missing'], true ), 'Single-site seller profile identifies incomplete tax identity and non-SAR currency without exposing profile values.' );

global $wpdb;
$draft_seller_before = array( get_option( 'adc_seller_name', false ), get_option( 'adc_seller_tax_number', false ), get_option( 'adc_seller_address', false ) );
update_option( 'adc_seller_name', 'منشأة اختبار محلية', false );
update_option( 'adc_seller_tax_number', '300000000000003', false );
update_option( 'adc_seller_address', 'الرياض', false );
$draft_vehicle = (int) $pricing_vehicle;
$draft_quote = $pricing_quote;
$draft_now = current_time( 'mysql', true );
$wpdb->insert( \AutoDealership\Database\Schema::table( 'sales' ), array( 'quotation_id'=>$draft_quote['id'], 'reservation_id'=>0, 'customer_id'=>$customer_a, 'vehicle_id'=>$draft_vehicle, 'status'=>'approved', 'owner_user_id'=>$sales_a, 'lead_id'=>0, 'sale_amount'=>$draft_quote['final_amount'], 'payment_method'=>'cash', 'employee_commission_amount'=>0, 'employee_commission_status'=>'disabled', 'invoice_reference'=>'', 'approved_by'=>$admin, 'created_at'=>$draft_now, 'updated_at'=>$draft_now ) );
$draft_sale_id = (int) $wpdb->insert_id;
wp_set_current_user( $admin );
$local_draft = \AutoDealership\Sales\SaudiInvoiceDraftService::create( $draft_sale_id, 'standard' );
$local_draft_row = $local_draft && ! is_wp_error( $local_draft ) ? \AutoDealership\Sales\SaudiInvoiceDraftService::get( (int) $local_draft['id'] ) : null;
adc_check( is_array( $local_draft ) && false === $local_draft['existing'] && 'draft' === $local_draft['status'] && 'incomplete' === $local_draft['data_status'] && is_array( $local_draft_row ) && 'standard' === $local_draft_row['document_type'] && 'individual' === $local_draft_row['snapshot']['buyer']['type'] && '' === $local_draft_row['snapshot']['buyer']['vat_number'] && in_array( 'buyer_address_not_recorded', $local_draft_row['snapshot']['source_gaps'], true ) && ! isset( $local_draft_row['snapshot']['buyer']['name'] ), 'Approved individual buyer can create a local-only incomplete draft without a VAT number or identity number.' );
$local_draft_retry = \AutoDealership\Sales\SaudiInvoiceDraftService::create( $draft_sale_id, 'standard' );
adc_check( is_array( $local_draft_retry ) && true === $local_draft_retry['existing'] && (int) $local_draft['id'] === (int) $local_draft_retry['id'], 'Repeated local invoice draft creation is idempotent for one approved sale.' );
adc_check( is_wp_error( \AutoDealership\Sales\SaudiInvoiceDraftService::create( $draft_sale_id, 'simplified' ) ) && 'adc_invoice_draft_exists' === \AutoDealership\Sales\SaudiInvoiceDraftService::create( $draft_sale_id, 'simplified' )->get_error_code(), 'Existing local draft cannot be silently changed to another invoice type.' );
$draft_amounts = $local_draft_row['snapshot']['amounts'];
$draft_mismatch = \AutoDealership\Sales\SaudiInvoiceDraftService::update_details( (int) $local_draft['id'], $local_draft_row['snapshot_hash'], 'عميل اختبار', '', 'الرياض - عنوان تجريبي', array( array( 'description'=>'بيع مركبة', 'tax_category'=>( (int) $draft_amounts['tax'] > 0 ? 'standard_rated' : 'exempt' ), 'net_amount'=>max( 0, (int) $draft_amounts['net'] - 1 ), 'tax_amount'=>(int) $draft_amounts['tax'] ) ) );
adc_check( is_wp_error( $draft_mismatch ) && 'adc_invoice_draft_line_totals' === $draft_mismatch->get_error_code(), 'Local draft rejects line totals that do not match the approved sale snapshot.' );
$draft_details = \AutoDealership\Sales\SaudiInvoiceDraftService::update_details( (int) $local_draft['id'], $local_draft_row['snapshot_hash'], 'عميل اختبار', '', 'الرياض - عنوان تجريبي', array( array( 'description'=>'بيع مركبة', 'tax_category'=>( (int) $draft_amounts['tax'] > 0 ? 'standard_rated' : 'exempt' ), 'net_amount'=>(int) $draft_amounts['net'], 'tax_amount'=>(int) $draft_amounts['tax'] ) ) );
$draft_details_row = \AutoDealership\Sales\SaudiInvoiceDraftService::get( (int) $local_draft['id'] );
adc_check( is_array( $draft_details ) && 'incomplete' === $draft_details['data_status'] && is_array( $draft_details_row ) && 'عميل اختبار' === $draft_details_row['snapshot']['buyer']['name'] && 'الرياض - عنوان تجريبي' === $draft_details_row['snapshot']['buyer']['address'] && 1 === count( $draft_details_row['snapshot']['lines'] ) && ! in_array( 'buyer_address_not_recorded', $draft_details_row['snapshot']['source_gaps'], true ), 'Local draft details persist a buyer address and explicitly classified line while remaining unissued and incomplete.' );
adc_check( is_wp_error( \AutoDealership\Sales\SaudiInvoiceDraftService::update_details( (int) $local_draft['id'], $local_draft_row['snapshot_hash'], 'عميل اختبار آخر', '', 'عنوان آخر', array( array( 'description'=>'بيع مركبة', 'tax_category'=>'standard_rated', 'net_amount'=>(int) $draft_amounts['net'], 'tax_amount'=>(int) $draft_amounts['tax'] ) ) ) ) && 'adc_invoice_draft_stale' === \AutoDealership\Sales\SaudiInvoiceDraftService::update_details( (int) $local_draft['id'], $local_draft_row['snapshot_hash'], 'عميل اختبار آخر', '', 'عنوان آخر', array( array( 'description'=>'بيع مركبة', 'tax_category'=>'standard_rated', 'net_amount'=>(int) $draft_amounts['net'], 'tax_amount'=>(int) $draft_amounts['tax'] ) ) )->get_error_code(), 'A stale editor cannot overwrite newer local buyer or line details.' );
update_option( 'adc_seller_name', false === $draft_seller_before[0] ? '' : $draft_seller_before[0], false );
update_option( 'adc_seller_tax_number', false === $draft_seller_before[1] ? '' : $draft_seller_before[1], false );
update_option( 'adc_seller_address', false === $draft_seller_before[2] ? '' : $draft_seller_before[2], false );
