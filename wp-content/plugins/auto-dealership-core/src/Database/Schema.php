<?php
namespace AutoDealership\Database;

defined( 'ABSPATH' ) || exit;

/** Installs versioned operational tables using WordPress dbDelta. */
final class Schema {
	public const VERSION = '1.55.0';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'adc_' . $name;
	}

	/** Canonical DDL is also the verification contract. */
	public static function definitions(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$tables  = array(
			"CREATE TABLE " . self::table( 'saudi_invoice_drafts' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				document_type varchar(24) NOT NULL,
				invoice_uuid char(36) NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'draft',
				data_status varchar(24) NOT NULL DEFAULT 'incomplete',
				snapshot_json longtext NOT NULL,
				snapshot_hash char(64) NOT NULL,
				created_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY sale_id (sale_id),
				UNIQUE KEY invoice_uuid (invoice_uuid),
				KEY branch_status (branch_id,status,id),
				KEY created_at (created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table('onyx_documents') . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				document_kind varchar(24) NOT NULL,
				reference varchar(100) NOT NULL,
				reference_key char(64) NOT NULL,
				document_date date NOT NULL,
				total_amount bigint(20) unsigned NOT NULL,
				tax_amount bigint(20) unsigned NOT NULL,
				parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
				checksum char(64) NOT NULL,
				file_bytes longblob NOT NULL,
				verified_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY reference_key (reference_key),
				KEY sale_documents (sale_id,document_kind),
				KEY parent_id (parent_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table('vehicle_acquisition_documents') . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				source_attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
				file_name varchar(255) NOT NULL,
				mime_type varchar(100) NOT NULL,
				checksum char(64) NOT NULL,
				file_bytes longblob NOT NULL,
				uploaded_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_documents (vehicle_id,id),
				KEY branch_id (branch_id),
				KEY source_attachment_id (source_attachment_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table('followup_notifications') . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				notification_key char(64) NOT NULL,
				source_type varchar(24) NOT NULL,
				source_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				recipient_id bigint(20) unsigned NOT NULL,
				level tinyint(1) unsigned NOT NULL DEFAULT 0,
				due_at datetime NOT NULL,
				delivered_at datetime NULL,
				delivery_channel varchar(16) NOT NULL DEFAULT '',
				acknowledged_at datetime NULL,
				resolved_at datetime NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY notification_key (notification_key),
				KEY recipient_inbox (recipient_id,acknowledged_at,resolved_at,id),
				KEY source_work (source_type,source_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'brands' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				brand_key varchar(64) NOT NULL,
				name_ar varchar(120) NOT NULL,
				name_en varchar(120) NOT NULL DEFAULT '',
				active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY brand_key (brand_key),
				KEY active_name (active,name_ar)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'branches' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code varchar(32) NOT NULL,
				name varchar(190) NOT NULL,
				city varchar(100) NOT NULL DEFAULT '',
				address text NOT NULL,
				active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code),
				KEY active_city (active,city)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'locations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				branch_id bigint(20) unsigned NOT NULL,
				code varchar(64) NOT NULL,
				name varchar(190) NOT NULL,
				location_type varchar(24) NOT NULL DEFAULT 'showroom',
				active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code),
				KEY branch_active (branch_id,active)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'suppliers' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				supplier_code varchar(64) NOT NULL,
				display_name varchar(190) NOT NULL,
				legal_name varchar(190) NOT NULL DEFAULT '',
				country varchar(80) NOT NULL DEFAULT '',
				tax_number varchar(100) NOT NULL DEFAULT '',
				contact_name varchar(190) NOT NULL DEFAULT '',
				contact_email varchar(190) NOT NULL DEFAULT '',
				contact_phone varchar(40) NOT NULL DEFAULT '',
				notes text NOT NULL,
				active tinyint(1) NOT NULL DEFAULT 1,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY supplier_code (supplier_code),
				KEY active_name (active,display_name)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicles' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vin varchar(32) NOT NULL,
				stock_number varchar(64) NOT NULL,
				brand varchar(100) NOT NULL,
				brand_id bigint(20) unsigned NOT NULL DEFAULT 0,
				model varchar(120) NOT NULL,
				trim_name varchar(120) NOT NULL DEFAULT '',
				model_year smallint(5) unsigned NOT NULL,
				condition_key varchar(16) NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				location_id bigint(20) unsigned NOT NULL DEFAULT 0,
				supplier_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(32) NOT NULL DEFAULT 'received',
				body_type varchar(40) NOT NULL DEFAULT '',
				fuel_type varchar(40) NOT NULL DEFAULT '',
				transmission varchar(40) NOT NULL DEFAULT '',
				exterior_color varchar(80) NOT NULL DEFAULT '',
				interior_color varchar(80) NOT NULL DEFAULT '',
				engine_size varchar(40) NOT NULL DEFAULT '',
				origin_country varchar(80) NOT NULL DEFAULT '',
				drivetrain varchar(8) NOT NULL DEFAULT '',
				cylinders tinyint(3) unsigned NULL,
				doors tinyint(3) unsigned NULL,
				seats tinyint(3) unsigned NULL,
				horsepower smallint(5) unsigned NULL,
				warranty text NULL,
				interior_features text NULL,
				exterior_features text NULL,
				safety_features text NULL,
				mileage int(10) unsigned NOT NULL DEFAULT 0,
				retail_price bigint(20) unsigned NOT NULL DEFAULT 0,
				minimum_price bigint(20) unsigned NULL,
				purchase_cost bigint(20) unsigned NULL,
				additional_cost bigint(20) unsigned NOT NULL DEFAULT 0,
				total_cost bigint(20) unsigned NULL,
				wholesale_price bigint(20) unsigned NULL,
				customs_reference varchar(100) NOT NULL DEFAULT '',
				arrival_date date NULL,
				video_url varchar(500) NOT NULL DEFAULT '',
				gallery_media_ids text NOT NULL,
				document_media_ids text NOT NULL,
				internal_notes text NOT NULL,
				currency char(3) NOT NULL DEFAULT '',
				public_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY vin (vin),
				UNIQUE KEY stock_number (stock_number),
				KEY branch_status (branch_id,status),
				KEY brand_id (brand_id),
				KEY location_id (location_id),
				KEY supplier_id (supplier_id),
				KEY arrival_status (arrival_date,status),
				KEY catalog (status,brand,model_year),
				KEY public_post_id (public_post_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_movements' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				from_branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				to_branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				from_location_id bigint(20) unsigned NOT NULL DEFAULT 0,
				to_location_id bigint(20) unsigned NOT NULL DEFAULT 0,
				from_status varchar(32) NOT NULL,
				to_status varchar(32) NOT NULL,
				actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reason text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_date (vehicle_id,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_receipts' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				location_id bigint(20) unsigned NOT NULL DEFAULT 0,
				received_by bigint(20) unsigned NOT NULL,
				odometer int(10) unsigned NOT NULL DEFAULT 0,
				condition_key varchar(24) NOT NULL,
				document_reference varchar(100) NOT NULL DEFAULT '',
				notes text NOT NULL,
				evidence_media_ids text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY vehicle_id (vehicle_id),
				KEY location_date (location_id,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_inspections' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				inspector_user_id bigint(20) unsigned NOT NULL,
				status varchar(16) NOT NULL,
				checklist longtext NOT NULL,
				notes text NOT NULL,
				evidence_media_ids text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_date (vehicle_id,created_at),
				KEY status_date (status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_issues' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				inspection_id bigint(20) unsigned NOT NULL DEFAULT 0,
				cancellation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				inspection_baseline_id bigint(20) unsigned NOT NULL DEFAULT 0,
				issue_type varchar(20) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'open',
				reason text NOT NULL,
				assigned_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				review_at datetime NULL,
				resolution text NOT NULL,
				opened_by bigint(20) unsigned NOT NULL,
				resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				resolved_at datetime NULL,
				PRIMARY KEY  (id),
				KEY vehicle_status (vehicle_id,status),
				KEY assigned_review (assigned_user_id,status,review_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_returns' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				delivery_id bigint(20) unsigned NOT NULL,
				vehicle_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				location_id bigint(20) unsigned NOT NULL DEFAULT 0,
				inspection_baseline_id bigint(20) unsigned NOT NULL DEFAULT 0,
				condition_key varchar(24) NOT NULL,
				odometer int(10) unsigned NOT NULL DEFAULT 0,
				document_reference varchar(100) NOT NULL DEFAULT '',
				reason text NOT NULL,
				financial_status varchar(24) NOT NULL DEFAULT 'pending_refund',
				received_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY sale_id (sale_id),
				UNIQUE KEY delivery_id (delivery_id),
				KEY vehicle_date (vehicle_id,created_at),
				KEY branch_financial (branch_id,financial_status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'vehicle_transfers' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				vehicle_id bigint(20) unsigned NOT NULL,
				from_branch_id bigint(20) unsigned NOT NULL,
				to_branch_id bigint(20) unsigned NOT NULL,
				requested_by bigint(20) unsigned NOT NULL,
				approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
				dispatched_by bigint(20) unsigned NOT NULL DEFAULT 0,
				received_by bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(24) NOT NULL DEFAULT 'requested',
				reason text NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY (id),
				KEY vehicle_status (vehicle_id,status),
				KEY source_queue (from_branch_id,status,created_at),
				KEY destination_queue (to_branch_id,status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'customers' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				account_user_id bigint(20) unsigned NULL,
				merged_into_id bigint(20) unsigned NULL,
				full_name varchar(190) NOT NULL,
				mobile varchar(32) NOT NULL DEFAULT '',
				email varchar(190) NOT NULL DEFAULT '',
				city varchar(100) NOT NULL DEFAULT '',
				consent_marketing tinyint(1) NOT NULL DEFAULT 0,
				consent_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY mobile (mobile),
				UNIQUE KEY account_user_id (account_user_id),
				KEY merged_into_id (merged_into_id),
				KEY email (email)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'leads' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				customer_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source varchar(40) NOT NULL DEFAULT 'website',
				campaign varchar(190) NOT NULL DEFAULT '',
				platform varchar(80) NOT NULL DEFAULT '',
				ad_url varchar(500) NOT NULL DEFAULT '',
				intake_type varchar(32) NOT NULL DEFAULT 'contact',
				opportunity_type varchar(24) NOT NULL DEFAULT 'general_inquiry',
				work_type varchar(24) NOT NULL DEFAULT 'service_request',
				service_status varchar(24) NOT NULL DEFAULT 'new',
				requested_car_id bigint(20) unsigned NOT NULL DEFAULT 0,
				requested_variant_key char(64) NOT NULL DEFAULT '',
				requested_variant_snapshot longtext NOT NULL,
				requested_vehicle_id bigint(20) unsigned NOT NULL DEFAULT 0,
				final_vehicle_id bigint(20) unsigned NOT NULL DEFAULT 0,
				vehicle_change_reason text NOT NULL,
				vehicle_changed_by bigint(20) unsigned NOT NULL DEFAULT 0,
				vehicle_changed_at datetime NULL,
				revision bigint(20) unsigned NOT NULL DEFAULT 1,
				external_id varchar(190) NOT NULL DEFAULT '',
				utm_source varchar(120) NOT NULL DEFAULT '',
				utm_medium varchar(120) NOT NULL DEFAULT '',
				utm_content varchar(190) NOT NULL DEFAULT '',
				landing_page varchar(500) NOT NULL DEFAULT '',
				referrer_url varchar(500) NOT NULL DEFAULT '',
				consent_marketing tinyint(1) NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				referred_at datetime NULL,
				affiliate_link_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_click_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_asset_type varchar(24) NOT NULL DEFAULT '',
				affiliate_asset_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_variant_key char(64) NOT NULL DEFAULT '',
				stage varchar(32) NOT NULL DEFAULT 'new',
				outcome varchar(24) NOT NULL DEFAULT 'open',
				closure_reason_code varchar(32) NOT NULL DEFAULT '',
				closed_stage varchar(32) NOT NULL DEFAULT '',
				reopen_count bigint(20) unsigned NOT NULL DEFAULT 0,
				last_reopened_at datetime NULL,
				lost_reason text NOT NULL,
				lost_competitor varchar(190) NOT NULL DEFAULT '',
				lost_comparative_price bigint(20) unsigned NOT NULL DEFAULT 0,
				next_action_at datetime NULL,
				claimed_at datetime NULL,
				first_contact_at datetime NULL,
				first_contact_activity_id bigint(20) unsigned NULL,
				closed_at datetime NULL,
				archived_at datetime NULL,
				sale_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				priority varchar(16) NOT NULL DEFAULT 'normal',
				legacy_request_type varchar(16) NULL,
				legacy_request_id bigint(20) unsigned NULL,
				parent_lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
				converted_opportunity_id bigint(20) unsigned NOT NULL DEFAULT 0,
				converted_at datetime NULL,
				converted_by bigint(20) unsigned NOT NULL DEFAULT 0,
				public_request_key char(64) NULL,
				public_payload_hash char(64) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY customer_id (customer_id),
				UNIQUE KEY legacy_request (legacy_request_type,legacy_request_id),
				UNIQUE KEY public_request_key (public_request_key),
				KEY pipeline (branch_id,stage,owner_user_id),
				KEY claim_expiry (stage,claimed_at,first_contact_at),
				KEY first_contact (first_contact_at),
				KEY archive_state (stage,archived_at,closed_at),
				KEY lifecycle (outcome,stage,closed_at),
				KEY closure_reason (closure_reason_code),
				KEY campaign (campaign),
				KEY duplicate_intake (customer_id,intake_type,requested_car_id,stage),
				KEY requested_variant (requested_car_id,requested_variant_key,outcome),
				KEY requested_vehicle (requested_vehicle_id),
				KEY external_lookup (source,external_id),
				KEY created_by (created_by),
				KEY source (source),
				KEY opportunity_type (opportunity_type),
				KEY work_type (work_type,branch_id,service_status),
				KEY parent_lead_id (parent_lead_id),
				KEY converted_opportunity_id (converted_opportunity_id),
				KEY final_vehicle (final_vehicle_id),
				KEY revision (revision),
				KEY affiliate_lookup (affiliate_user_id,affiliate_link_id,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'activities' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL,
				actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				type varchar(32) NOT NULL,
				notes text NOT NULL,
				result varchar(500) NOT NULL DEFAULT '',
				occurred_at datetime NULL,
				next_action_at datetime NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY lead_date (lead_id,created_at),
				KEY next_action_at (next_action_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'lead_stage_history' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				audit_event_id bigint(20) unsigned NULL,
				from_stage varchar(32) NOT NULL DEFAULT '',
				to_stage varchar(32) NOT NULL,
				duration_seconds bigint(20) unsigned NULL,
				changed_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY lead_history (lead_id,changed_at,id),
				KEY branch_transition (branch_id,changed_at,to_stage),
				KEY owner_transition (owner_user_id,changed_at,to_stage),
				UNIQUE KEY audit_event_id (audit_event_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'lead_vehicle_history' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL,
				from_vehicle_id bigint(20) unsigned NOT NULL DEFAULT 0,
				to_vehicle_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reason text NOT NULL,
				actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				stage varchar(32) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY (id),
				KEY lead_created (lead_id,created_at,id),
				KEY vehicle_created (to_vehicle_id,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'reservations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
				vehicle_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				owner_user_id bigint(20) unsigned NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'confirmed',
				deposit_policy varchar(100) NOT NULL DEFAULT 'none',
				deposit_required_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				deposit_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				deposit_refund_status varchar(24) NOT NULL DEFAULT 'no_refund_due',
				payment_reference varchar(100) NOT NULL DEFAULT '',
				expires_at datetime NOT NULL,
				idempotency_key char(36) NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY vehicle_status (vehicle_id,status),
				KEY lead_id (lead_id),
				KEY expiry (status,expires_at),
				KEY customer_id (customer_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'quotations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				quote_number varchar(40) NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				vehicle_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_user_id bigint(20) unsigned NOT NULL,
				opportunity_id bigint(20) unsigned NOT NULL DEFAULT 0,
				marketing_lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_commission_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				currency_code char(3) NOT NULL DEFAULT '',
				base_amount bigint(20) unsigned NOT NULL,
				source_base_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				margin_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				margin_stage varchar(16) NOT NULL DEFAULT '',
				margin_revision bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_type varchar(24) NOT NULL DEFAULT '',
				plate_profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_profile_version int(10) unsigned NOT NULL DEFAULT 0,
				plate_profile_name varchar(190) NOT NULL DEFAULT '',
				fee_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				promotion_code varchar(64) NOT NULL DEFAULT '',
				promotion_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				discount_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				subtotal_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				tax_rate_bps smallint(5) unsigned NULL,
				tax_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				final_amount bigint(20) unsigned NOT NULL,
				valid_until date NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'draft',
				version int(10) unsigned NOT NULL DEFAULT 1,
				seller_name varchar(190) NOT NULL DEFAULT '',
				seller_tax_number varchar(60) NOT NULL DEFAULT '',
				seller_address text NOT NULL,
				seller_phone varchar(60) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY quote_number (quote_number),
				KEY customer_id (customer_id),
				KEY vehicle_id (vehicle_id),
				KEY branch_id (branch_id),
				KEY opportunity_lookup (opportunity_id,status)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'quotation_versions' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				quotation_id bigint(20) unsigned NOT NULL,
				quote_number varchar(40) NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				vehicle_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_user_id bigint(20) unsigned NOT NULL,
				customer_name varchar(190) NOT NULL DEFAULT '',
				vehicle_stock_number varchar(80) NOT NULL DEFAULT '',
				vehicle_description varchar(255) NOT NULL DEFAULT '',
				version int(10) unsigned NOT NULL,
				base_amount bigint(20) unsigned NOT NULL,
				source_base_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				margin_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				margin_stage varchar(16) NOT NULL DEFAULT '',
				margin_revision bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_type varchar(24) NOT NULL DEFAULT '',
				plate_profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				plate_profile_version int(10) unsigned NOT NULL DEFAULT 0,
				plate_profile_name varchar(190) NOT NULL DEFAULT '',
				fee_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				promotion_code varchar(64) NOT NULL DEFAULT '',
				promotion_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				discount_amount bigint(20) unsigned NOT NULL,
				subtotal_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				tax_rate_bps smallint(5) unsigned NULL,
				tax_amount bigint(20) unsigned NOT NULL,
				final_amount bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL DEFAULT '',
				valid_until date NOT NULL,
				status varchar(24) NOT NULL,
				seller_name varchar(190) NOT NULL DEFAULT '',
				seller_tax_number varchar(60) NOT NULL DEFAULT '',
				seller_address text NOT NULL,
				seller_phone varchar(60) NOT NULL DEFAULT '',
				event_key varchar(40) NOT NULL,
				actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reason text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY quotation_version (quotation_id,version),
				KEY customer_id (customer_id),
				KEY branch_id (branch_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'discount_requests' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				quotation_id bigint(20) unsigned NOT NULL,
				requester_user_id bigint(20) unsigned NOT NULL,
				approver_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				requested_amount bigint(20) unsigned NOT NULL,
				approval_tier varchar(24) NOT NULL DEFAULT '',
				margin_before bigint(20) NULL,
				margin_after bigint(20) NULL,
				reason text NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				decided_at datetime NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY quotation_id (quotation_id),
				KEY approval_queue (status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'sales' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				quotation_id bigint(20) unsigned NOT NULL,
				reservation_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				vehicle_id bigint(20) unsigned NOT NULL,
				status varchar(32) NOT NULL DEFAULT 'pending_approval',
				owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_commission_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				affiliate_currency_code char(3) NOT NULL DEFAULT '',
				sale_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				payment_method varchar(24) NOT NULL DEFAULT '',
				employee_commission_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				employee_commission_status varchar(20) NOT NULL DEFAULT 'disabled',
				employee_commission_reference varchar(100) NOT NULL DEFAULT '',
				invoice_reference varchar(100) NOT NULL DEFAULT '',
				approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY status_created (status,created_at),
				KEY lead_id (lead_id),
				KEY affiliate_lookup (affiliate_user_id,status),
				KEY vehicle_id (vehicle_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'delivery_documents' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				delivery_id bigint(20) unsigned NOT NULL,
				document_key varchar(40) NOT NULL,
				reference varchar(190) NOT NULL,
				confirmed_by bigint(20) unsigned NOT NULL,
				confirmed_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY delivery_document (delivery_id,document_key),
				KEY confirmed_at (confirmed_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'finance_requests' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				attempt_number smallint(5) unsigned NOT NULL DEFAULT 1,
				previous_request_id bigint(20) unsigned NOT NULL DEFAULT 0,
				provider varchar(100) NOT NULL DEFAULT '',
				requested_amount bigint(20) unsigned NOT NULL,
				down_payment bigint(20) unsigned NOT NULL DEFAULT 0,
				term_months smallint(5) unsigned NOT NULL DEFAULT 0,
				monthly_payment bigint(20) unsigned NOT NULL DEFAULT 0,
				requested_by bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(24) NOT NULL DEFAULT 'submitted',
				provider_reference varchar(100) NOT NULL DEFAULT '',
				decision_reason text NOT NULL,
				consent_at datetime NULL,
				submitted_at datetime NULL,
				decided_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY sale_attempt (sale_id,attempt_number),
				KEY previous_request_id (previous_request_id),
				KEY status_created (status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'payment_confirmations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				amount bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL DEFAULT '',
				source varchar(32) NOT NULL,
				reference varchar(100) NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'pending',
				recorded_by bigint(20) unsigned NOT NULL,
				decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
				decision_reason text NOT NULL,
				created_at datetime NOT NULL,
				decided_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source_reference (source,reference),
				KEY sale_status (sale_id,status)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'reservation_deposits' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reservation_id bigint(20) unsigned NOT NULL,
				amount bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL DEFAULT '',
				source varchar(32) NOT NULL,
				reference varchar(100) NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'pending',
				recorded_by bigint(20) unsigned NOT NULL,
				decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
				decision_reason text NOT NULL,
				created_at datetime NOT NULL,
				decided_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY reservation_id (reservation_id),
				UNIQUE KEY source_reference (source,reference),
				KEY status_created (status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'payment_refunds' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				return_id bigint(20) unsigned NOT NULL DEFAULT 0,
				cancellation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reservation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				sale_id bigint(20) unsigned NOT NULL,
				amount bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL DEFAULT '',
				method varchar(32) NOT NULL,
				reference varchar(100) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'pending',
				requested_by bigint(20) unsigned NOT NULL,
				decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
				decision_reason text NOT NULL,
				created_at datetime NOT NULL,
				decided_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY method_reference (method,reference),
				KEY return_status (return_id,status),
				KEY cancellation_status (cancellation_id,status),
				KEY reservation_status (reservation_id,status),
				KEY sale_status (sale_id,status)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'sale_cancellations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				reservation_id bigint(20) unsigned NOT NULL,
				delivery_id bigint(20) unsigned NOT NULL DEFAULT 0,
				vehicle_id bigint(20) unsigned NOT NULL,
				branch_id bigint(20) unsigned NOT NULL,
				previous_sale_status varchar(32) NOT NULL,
				verified_amount bigint(20) unsigned NOT NULL DEFAULT 0,
				financial_status varchar(24) NOT NULL DEFAULT 'no_refund_due',
				reason text NOT NULL,
				cancelled_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY sale_id (sale_id),
				KEY branch_financial (branch_id,financial_status,created_at)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'deliveries' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sale_id bigint(20) unsigned NOT NULL,
				vehicle_id bigint(20) unsigned NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'preparing',
				vin_confirmed_by bigint(20) unsigned NOT NULL DEFAULT 0,
				approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
				delivered_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY sale_id (sale_id),
				KEY vehicle_id (vehicle_id)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'outbox' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_key varchar(100) NOT NULL,
				idempotency_key char(64) NULL,
				payload longtext NOT NULL,
				payload_hash char(64) NOT NULL DEFAULT '',
				status varchar(16) NOT NULL DEFAULT 'pending',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				locked_at datetime NULL,
				lock_token char(36) NULL,
				completed_at datetime NULL,
				failed_at datetime NULL,
				last_error varchar(100) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY pending (completed_at,next_attempt_at),
				KEY queue (status,next_attempt_at,id),
				KEY lock_token (lock_token)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'integration_receipts' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				outbox_id bigint(20) unsigned NULL,
				adapter_id varchar(64) NOT NULL,
				event_key varchar(100) NOT NULL,
				remote_reference varchar(190) NOT NULL,
				reference_hash char(64) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'pending',
				acknowledged_at datetime NULL,
				last_checked_at datetime NULL,
				last_error varchar(100) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY outbox_id (outbox_id),
				UNIQUE KEY adapter_reference (adapter_id,reference_hash),
				KEY status_updated (status,updated_at),
				KEY event_status (event_key,status)
			) $collate ENGINE=InnoDB",
			"CREATE TABLE " . self::table( 'request_limits' ) . " (
				bucket_key char(64) NOT NULL,
				policy_key varchar(32) NOT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				window_started datetime NOT NULL,
				expires_at datetime NOT NULL,
				PRIMARY KEY  (bucket_key),
				KEY expires_at (expires_at),
				KEY policy_expires (policy_key,expires_at)
			) $collate ENGINE=InnoDB",
		);

		$tables[] = \AutoDealership\Audit\AuditLog::definition();
		$tables[] = "CREATE TABLE " . self::table( 'plate_fee_profiles' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			profile_key varchar(64) NOT NULL,
			name_ar varchar(190) NOT NULL,
			name_en varchar(190) NOT NULL DEFAULT '',
			private_fee_amount bigint(20) unsigned NOT NULL DEFAULT 0,
			commercial_fee_amount bigint(20) unsigned NOT NULL DEFAULT 0,
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			version int(10) unsigned NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY profile_key (profile_key),
			KEY active_name (active,name_ar),
			KEY updated_at (updated_at)
		) $collate ENGINE=InnoDB";
		require_once __DIR__ . '/ExtensionSchema.php';
		require_once __DIR__ . '/OnyxSchema.php';
		require_once __DIR__ . '/../Portal/PortalSchema.php';
		return array_merge( $tables, ExtensionSchema::definitions( $collate ), OnyxSchema::definitions( $collate ), \AutoDealership\Portal\PortalSchema::definitions($collate) );
	}

	/** Empty means that every declared table, column and index matches its contract. */
	public static function verify(): array {
		return SchemaInspector::verify( self::definitions() );
	}

	public static function is_ready(): bool {
		return self::VERSION === get_option( 'adc_db_version' ) && ! get_option( 'adc_schema_issues', array() );
	}

	public static function install( bool $capture_legacy_quotes = true ): void {
		global $wpdb;
		$lock = 'adc_schema_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 40 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			foreach ( self::definitions() as $sql ) {
				dbDelta( $sql );
			}
			// dbDelta can leave an existing signed BIGINT column NOT NULL when
			// its declaration changes to nullable. Repair only that known legacy
			// shape; NULL distinguishes an unknown historical margin from zero.
			$table = self::table( 'discount_requests' );
			$columns = array_column( $wpdb->get_results( "SHOW FULL COLUMNS FROM `$table`", ARRAY_A ) ?: array(), null, 'Field' );
			foreach ( array( 'margin_before', 'margin_after' ) as $column ) {
				$actual = $columns[ $column ] ?? null;
				if ( $actual && 'NO' === $actual['Null'] && preg_match( '/\Abigint(?:\(\d+\))?\z/i', $actual['Type'] ) ) {
					$wpdb->query( "ALTER TABLE `$table` MODIFY COLUMN `$column` bigint(20) NULL" );
				}
			}
			// Explicitly repair the opportunity link on legacy reservation tables.
			// Some dbDelta versions do not add this column when the table predates the contract.
			$reservation_table = self::table( 'reservations' );
			$reservation_columns = array_column( $wpdb->get_results( "SHOW FULL COLUMNS FROM `$reservation_table`", ARRAY_A ) ?: array(), null, 'Field' );
			if ( ! isset( $reservation_columns['lead_id'] ) ) {
				$wpdb->query( "ALTER TABLE `$reservation_table` ADD COLUMN `lead_id` bigint(20) unsigned NOT NULL DEFAULT 0 AFTER `branch_id`" );
			}
			$lead_index_exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND INDEX_NAME='lead_id'", $reservation_table ) );
			if ( ! $lead_index_exists ) {
				$wpdb->query( "ALTER TABLE `$reservation_table` ADD KEY `lead_id` (`lead_id`)" );
			}
			if ( $wpdb->last_error ) {
				update_option( 'adc_schema_issues', array( 'reservations:lead_link_repair_failed' ), false );
				set_transient( 'adc_schema_retry_pending', 1, 300 );
				delete_option( 'adc_db_version' );
				return;
			}
			// Preserve historical data while normalizing the opportunity/vehicle model.
			// Existing requested-car links remain untouched; only an empty final vehicle
			// is backfilled from the latest active sale for the same opportunity.
			$wpdb->query( "UPDATE `" . self::table( 'leads' ) . "` l INNER JOIN `" . self::table( 'sales' ) . "` s ON s.lead_id=l.id AND s.status NOT IN ('cancelled','rejected','void','returned','paid_sale_returned') LEFT JOIN `" . self::table( 'sales' ) . "` newer ON newer.lead_id=s.lead_id AND newer.status NOT IN ('cancelled','rejected','void','returned','paid_sale_returned') AND newer.id>s.id SET l.final_vehicle_id=s.vehicle_id WHERE l.final_vehicle_id=0 AND newer.id IS NULL" );
			$wpdb->query( "UPDATE `" . self::table( 'leads' ) . "` SET opportunity_type=CASE WHEN requested_car_id>0 OR intake_type IN ('purchase','test_drive','booking','offer_request','price_request','marketing') THEN 'sales_opportunity' ELSE 'general_inquiry' END WHERE opportunity_type='' OR opportunity_type IS NULL OR (opportunity_type='general_inquiry' AND (requested_car_id>0 OR intake_type IN ('purchase','test_drive','booking','offer_request','price_request','marketing')))" );
			// Promote already recorded affiliate variants to the canonical opportunity identity.
			// This is deliberately conservative: it never invents a variant for old leads.
			$wpdb->query( "UPDATE `" . self::table( 'leads' ) . "` SET requested_variant_key=affiliate_variant_key WHERE requested_variant_key='' AND affiliate_variant_key<>''" );
			// Make the service/sales boundary explicit without deleting or rewriting the
			// historical lead. A sales record without a vehicle is safely retained in
			// customer service until it is completed, so it cannot enter the sales CRM.
			$wpdb->query( "UPDATE `" . self::table( 'leads' ) . "` SET work_type=CASE WHEN opportunity_type='sales_opportunity' AND requested_car_id>0 THEN 'sales_opportunity' ELSE 'service_request' END, service_status=CASE WHEN opportunity_type='sales_opportunity' AND requested_car_id>0 THEN 'new' WHEN stage='lost' OR stage='won' THEN 'closed' WHEN stage='assigned' THEN 'assigned' WHEN stage IN ('contacted','qualified','quotation','finance','negotiation','reserved') THEN 'in_progress' ELSE 'new' END" );
			if ( $wpdb->last_error ) {
				update_option( 'adc_schema_issues', array( 'leads:work_type_backfill_failed' ), false );
				set_transient( 'adc_schema_retry_pending', 1, 300 );
				delete_option( 'adc_db_version' );
				return;
			}
			// Normalize the legacy two-state stage model into the explicit lifecycle outcome.
			$lead_table = self::table( 'leads' );
			$wpdb->query( "UPDATE `$lead_table` SET outcome=CASE WHEN stage='won' THEN 'won' WHEN stage='lost' THEN 'lost' ELSE 'open' END, closure_reason_code=CASE WHEN stage='won' THEN 'won' WHEN stage='lost' AND closure_reason_code='' THEN 'other' ELSE closure_reason_code END WHERE (stage IN ('won','lost') AND outcome='open') OR (stage NOT IN ('won','lost') AND outcome<>'open')" );
			if ( $wpdb->last_error ) {
				update_option( 'adc_schema_issues', array( 'leads:lifecycle_normalization_failed' ), false );
				set_transient( 'adc_schema_retry_pending', 1, 300 );
				delete_option( 'adc_db_version' );
				return;
			}
			$issues = self::verify();
			if ( ! $issues && $capture_legacy_quotes && ! \AutoDealership\Pricing\QuoteHistory::backfill() ) {
				$issues[] = 'quotation_versions:backfill_failed';
			}
			if ( $issues ) {
				update_option( 'adc_schema_issues', $issues, false );
				set_transient( 'adc_schema_retry_pending', 1, 300 );
				// Never leave a previously successful version marker on a failed repair.
				delete_option( 'adc_db_version' );
				error_log( 'Auto Dealership Core: schema verification failed; review administrator diagnostics.' );
				return;
			}
			delete_option( 'adc_schema_issues' );
			delete_transient( 'adc_schema_retry_pending' );
			update_option( 'adc_db_version', self::VERSION, false );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
