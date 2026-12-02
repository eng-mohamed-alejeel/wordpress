<?php
namespace AutoDealership\Marketing;

use AutoDealership\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Public affiliate links, privacy-safe click capture and lead attribution. */
final class AffiliateReferralService {
	private const QUERY_KEY = 'adc_ref';
	private const TOKEN_COOKIE = 'adc_referral_token';
	private const SESSION_COOKIE = 'adc_referral_session';
	private const CLICK_COOKIE = 'adc_referral_click';
	private const COOKIE_DAYS = 30;
	private static $context = null;

	public static function boot(): void {
		add_action( 'init', array( self::class, 'capture' ), 1 );
	}

	private static function can_manage(): bool {
		return current_user_can( 'adc_manage_affiliate_links' ) || current_user_can( 'adc_manage_affiliate_commissions' ) || current_user_can( 'manage_options' );
	}

	/** Only managers can create links for other affiliate accounts or view all links. */
	public static function can_manage_all(): bool {
		$user = wp_get_current_user();
		return current_user_can( 'manage_options' ) || current_user_can( 'adc_manage_affiliate_commissions' ) || ( current_user_can( 'adc_manage_affiliate_links' ) && ! in_array( 'dealership_marketing_affiliate', (array) $user->roles, true ) );
	}

	private static function valid_asset( string $asset_type, int $asset_id ): bool {
		if ( ! in_array( $asset_type, array( 'car', 'offer', 'landing' ), true ) || $asset_id < 0 ) { return false; }
		if ( 'landing' === $asset_type ) { return 0 === $asset_id; }
		$post_type = 'car' === $asset_type ? 'car' : 'car_offer';
		return (bool) get_post( $asset_id ) && $post_type === get_post_type( $asset_id ) && 'publish' === get_post_status( $asset_id );
	}

	private static function resolve( string $token ) {
		global $wpdb;
		$token = strtolower( preg_replace( '/[^a-f0-9]/', '', $token ) );
		if ( 32 !== strlen( $token ) ) { return null; }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'affiliate_links' ) . ' WHERE token=%s AND active=1 LIMIT 1', $token ), ARRAY_A );
		if ( ! $row ) { return null; }
		$now = current_time( 'mysql', true );
		if ( ( ! empty( $row['starts_at'] ) && $row['starts_at'] > $now ) || ( ! empty( $row['expires_at'] ) && $row['expires_at'] <= $now ) ) { return null; }
		$affiliate = get_userdata( (int) $row['affiliate_user_id'] );
		if ( ! $affiliate || ! in_array( 'dealership_marketing_affiliate', (array) $affiliate->roles, true ) ) { return null; }
		if ( ! self::valid_asset( (string) $row['asset_type'], (int) $row['asset_id'] ) ) { return null; }
		return $row;
	}

	private static function cookie( string $name ): string {
		$value = $_COOKIE[ $name ] ?? '';
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	private static function set_cookie( string $name, string $value, int $days = self::COOKIE_DAYS ): void {
		$value = sanitize_text_field( $value );
		$_COOKIE[ $name ] = $value;
		if ( headers_sent() ) { return; }
		$options = array(
			'expires'  => time() + ( $days * DAY_IN_SECONDS ),
			'path'     => COOKIEPATH ?: '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
		setcookie( $name, $value, $options );
	}

	public static function capture(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return; }
		$raw = $_GET[ self::QUERY_KEY ] ?? '';
		$token = is_scalar( $raw ) ? sanitize_text_field( wp_unslash( (string) $raw ) ) : '';
		if ( '' === $token ) { $token = self::cookie( self::TOKEN_COOKIE ); }
		$link = self::resolve( $token );
		if ( ! $link ) { return; }
		$utm_source = isset( $_GET['utm_source'] ) && is_scalar( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_source'] ) ) : '';
		$utm_medium = isset( $_GET['utm_medium'] ) && is_scalar( $_GET['utm_medium'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_medium'] ) ) : '';
		$utm_content = isset( $_GET['utm_content'] ) && is_scalar( $_GET['utm_content'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_content'] ) ) : '';
		self::$context = array( 'link'=>$link, 'click_id'=>0, 'utm_source'=>$utm_source, 'utm_medium'=>$utm_medium, 'utm_content'=>$utm_content );
		self::set_cookie( self::TOKEN_COOKIE, (string) $link['token'] );
		$session = self::cookie( self::SESSION_COOKIE );
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $session ) ) {
			$session = hash( 'sha256', wp_generate_uuid4() . '|' . wp_salt( 'auth' ) );
			self::set_cookie( self::SESSION_COOKIE, $session );
		}
		global $wpdb;
		$clicks = Schema::table( 'affiliate_clicks' );
		$click = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $clicks WHERE link_id=%d AND session_key=%s LIMIT 1", (int) $link['id'], $session ), ARRAY_A );
		if ( ! $click ) {
			$landing = esc_url_raw( home_url( (string) ( wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ) ?: '/' ) ) );
			$wpdb->insert( $clicks, array(
				'link_id'=>(int) $link['id'], 'session_key'=>$session,
				'ip_hash'=>hash( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) . '|' . wp_salt( 'nonce' ) ),
				'user_agent_hash'=>hash( 'sha256', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) . '|' . wp_salt( 'nonce' ) ),
				'landing_url'=>$landing,
				'utm_source'=>self::$context['utm_source'], 'utm_medium'=>self::$context['utm_medium'], 'utm_content'=>self::$context['utm_content'],
				'created_at'=>current_time( 'mysql', true ),
			), array( '%d','%s','%s','%s','%s','%s','%s','%s','%s' ) );
			$click = array( 'id'=>(int) $wpdb->insert_id );
			if ( ! $click['id'] ) {
				$existing_click = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $clicks WHERE link_id=%d AND session_key=%s LIMIT 1", (int) $link['id'], $session ), ARRAY_A );
				$click = $existing_click ?: array( 'id'=>0 );
			}
		}
		self::$context['click_id'] = (int) $click['id'];
		self::set_cookie( self::CLICK_COOKIE, (string) self::$context['click_id'] );
	}

	public static function context(): ?array {
		if ( null !== self::$context ) { return self::$context; }
		$token = self::cookie( self::TOKEN_COOKIE );
		$link = self::resolve( $token );
		if ( ! $link ) { return null; }
		$click_id = absint( self::cookie( self::CLICK_COOKIE ) );
		$utm = array( 'utm_source'=>'', 'utm_medium'=>'', 'utm_content'=>'' );
		if ( $click_id > 0 ) {
			global $wpdb;
			$click = $wpdb->get_row( $wpdb->prepare( 'SELECT utm_source,utm_medium,utm_content FROM ' . Schema::table( 'affiliate_clicks' ) . ' WHERE id=%d AND link_id=%d LIMIT 1', $click_id, (int) $link['id'] ), ARRAY_A );
			if ( $click ) {
				$utm['utm_source'] = (string) $click['utm_source'];
				$utm['utm_medium'] = (string) $click['utm_medium'];
				$utm['utm_content'] = (string) $click['utm_content'];
			}
		}
		self::$context = array_merge( array( 'link'=>$link, 'click_id'=>$click_id ), $utm );
		return self::$context;
	}

	/** Adds an opaque referral continuation URL to outbound WhatsApp messages. */
	public static function whatsapp_message( string $message ): string {
		$context = self::context();
		if ( ! $context || empty( $context['link']['token'] ) ) { return $message; }
		$url = add_query_arg( self::QUERY_KEY, (string) $context['link']['token'], (string) ( $context['link']['destination_url'] ?: home_url( '/' ) ) );
		return trim( $message . "\n" . __( 'رابط المتابعة:', 'auto-dealership-core' ) . ' ' . $url );
	}

	public static function create_link( int $affiliate_user_id, string $asset_type, int $asset_id, string $campaign = '', string $destination_url = '', string $starts_at = '', string $expires_at = '' ) {
		global $wpdb;
		if ( ! self::can_manage() ) { return new \WP_Error( 'adc_affiliate_link_forbidden', __( 'لا تملك صلاحية إنشاء روابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$affiliate = get_userdata( $affiliate_user_id );
		if ( ! $affiliate || ! in_array( 'dealership_marketing_affiliate', (array) $affiliate->roles, true ) || ! self::valid_asset( $asset_type, $asset_id ) ) { return new \WP_Error( 'adc_affiliate_link_invalid', __( 'بيانات المسوق أو الأصل التسويقي غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		if ( ! self::can_manage_all() && $affiliate_user_id !== get_current_user_id() ) { return new \WP_Error( 'adc_affiliate_link_scope', __( 'يمكن للمسوق إنشاء روابط لحسابه فقط.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		if ( '' === $destination_url && 'landing' !== $asset_type ) { $destination_url = (string) get_permalink( $asset_id ); }
		$destination_url = esc_url_raw( $destination_url );
		$destination_host = (string) wp_parse_url( $destination_url, PHP_URL_HOST );
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( $destination_host && $home_host && strtolower( $destination_host ) !== strtolower( $home_host ) ) { return new \WP_Error( 'adc_affiliate_link_destination', __( 'يجب أن تكون وجهة الرابط داخل موقعك.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		$starts_at = self::normalize_datetime( $starts_at );
		$expires_at = self::normalize_datetime( $expires_at );
		if ( false === $starts_at || false === $expires_at || ( $starts_at && $expires_at && $expires_at <= $starts_at ) ) { return new \WP_Error( 'adc_affiliate_link_dates', __( 'تواريخ رابط الإحالة غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		$token = bin2hex( random_bytes( 16 ) );
		$now = current_time( 'mysql', true );
		$ok = $wpdb->insert( Schema::table( 'affiliate_links' ), array( 'affiliate_user_id'=>$affiliate_user_id, 'token'=>$token, 'asset_type'=>$asset_type, 'asset_id'=>$asset_id, 'campaign'=>sanitize_text_field( $campaign ), 'destination_url'=>$destination_url, 'starts_at'=>$starts_at ?: null, 'expires_at'=>$expires_at ?: null, 'created_by'=>get_current_user_id(), 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%s','%s','%d','%s','%s','%s','%s','%d','%s','%s' ) );
		if ( 1 !== $ok ) { return new \WP_Error( 'adc_affiliate_link_failed', __( 'تعذر حفظ رابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		return array( 'id'=>(int) $wpdb->insert_id, 'token'=>$token, 'url'=>add_query_arg( self::QUERY_KEY, $token, $destination_url ?: home_url( '/' ) ) );
	}

	private static function normalize_datetime( string $value ) {
		$value = sanitize_text_field( $value );
		if ( '' === $value ) { return ''; }
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\\TH:i', $value, new \DateTimeZone( wp_timezone_string() ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) ) { return false; }
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function set_link_status( int $link_id, bool $active ) {
		global $wpdb;
		if ( ! self::can_manage() ) { return new \WP_Error( 'adc_affiliate_link_forbidden', __( 'لا تملك صلاحية تعديل روابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$link = $wpdb->get_row( $wpdb->prepare( 'SELECT id,affiliate_user_id FROM ' . Schema::table( 'affiliate_links' ) . ' WHERE id=%d LIMIT 1', $link_id ), ARRAY_A );
		if ( ! $link || ( ! self::can_manage_all() && (int) $link['affiliate_user_id'] !== get_current_user_id() ) ) { return new \WP_Error( 'adc_affiliate_link_scope', __( 'رابط الإحالة غير متاح لحسابك.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$changed = $wpdb->update( Schema::table( 'affiliate_links' ), array( 'active'=>$active ? 1 : 0, 'updated_at'=>current_time( 'mysql', true ) ), array( 'id'=>$link_id ), array( '%d','%s' ), array( '%d' ) );
		return false === $changed ? new \WP_Error( 'adc_affiliate_link_failed', __( 'تعذر تحديث حالة رابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>500 ) ) : array( 'id'=>$link_id, 'active'=>$active ? 1 : 0 );
	}

	public static function links_for_user( int $affiliate_user_id = 0 ): array {
		global $wpdb;
		if ( ! self::can_manage() ) { return array(); }
		if ( ! $affiliate_user_id ) { $affiliate_user_id = self::can_manage_all() ? 0 : get_current_user_id(); }
		$where = $affiliate_user_id ? ' WHERE affiliate_user_id=%d' : '';
		$args = $affiliate_user_id ? array( $affiliate_user_id ) : array();
		$links = Schema::table( 'affiliate_links' );
		$clicks = Schema::table( 'affiliate_clicks' );
		$leads = Schema::table( 'leads' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT l.*,(SELECT COUNT(*) FROM $clicks c WHERE c.link_id=l.id) click_count,(SELECT COUNT(*) FROM $leads x WHERE x.affiliate_link_id=l.id) lead_count FROM $links l$where ORDER BY l.id DESC LIMIT 200", $args ), ARRAY_A ) ?: array();
	}

	/** Scoped dashboard metrics for the affiliate link workspace. */
	public static function dashboard_snapshot( int $affiliate_user_id = 0 ): array {
		global $wpdb;
		if ( ! self::can_manage() ) { return array(); }
		if ( ! $affiliate_user_id && ! self::can_manage_all() ) { $affiliate_user_id = get_current_user_id(); }
		$condition = $affiliate_user_id > 0 ? ' WHERE affiliate_user_id=%d' : '';
		$args = $affiliate_user_id > 0 ? array( $affiliate_user_id ) : array();
		$links = Schema::table( 'affiliate_links' );
		$clicks = Schema::table( 'affiliate_clicks' );
		$leads = Schema::table( 'leads' );
		$commissions = Schema::table( 'affiliate_commissions' );
		$link_sql = "SELECT COUNT(*) links,COALESCE(SUM(active),0) active_links FROM $links$condition";
		$link_stats = $wpdb->get_row( $args ? $wpdb->prepare( $link_sql, $args ) : $link_sql, ARRAY_A );
		$clicks_sql = "SELECT COUNT(*) FROM $clicks c INNER JOIN $links l2 ON l2.id=c.link_id" . ( $affiliate_user_id > 0 ? ' WHERE l2.affiliate_user_id=%d' : '' );
		$click_count = (int) $wpdb->get_var( $affiliate_user_id > 0 ? $wpdb->prepare( $clicks_sql, $affiliate_user_id ) : $clicks_sql );
		$lead_condition = $affiliate_user_id > 0 ? ' WHERE affiliate_user_id=%d' : '';
		$lead_sql = "SELECT COUNT(*) leads,COALESCE(SUM(outcome='open'),0) open_leads,COALESCE(SUM(stage='won'),0) won_leads,COALESCE(SUM(stage='lost'),0) lost_leads FROM $leads$lead_condition";
		$lead_stats = $wpdb->get_row( $args ? $wpdb->prepare( $lead_sql, $args ) : $lead_sql, ARRAY_A );
		$commission_sql = "SELECT COALESCE(SUM(amount),0) total_amount,COALESCE(SUM(status IN ('pending_review','approved')),0) pending_amount,COALESCE(SUM(status='paid'),0) paid_count FROM $commissions$condition";
		$commission_stats = $wpdb->get_row( $args ? $wpdb->prepare( $commission_sql, $args ) : $commission_sql, ARRAY_A );
		return array(
			'links'=>(int) ( $link_stats['links'] ?? 0 ),
			'active_links'=>(int) ( $link_stats['active_links'] ?? 0 ),
			'clicks'=>$click_count,
			'leads'=>(int) ( $lead_stats['leads'] ?? 0 ),
			'open_leads'=>(int) ( $lead_stats['open_leads'] ?? 0 ),
			'won_leads'=>(int) ( $lead_stats['won_leads'] ?? 0 ),
			'lost_leads'=>(int) ( $lead_stats['lost_leads'] ?? 0 ),
			'commission_amount'=>(int) ( $commission_stats['total_amount'] ?? 0 ),
			// This metric is an amount, not a row count. Keep the old key as a
			// compatibility alias because third-party dashboards may already use it.
			'pending_commission_amount'=>(int) ( $commission_stats['pending_amount'] ?? 0 ),
			'pending_commission_count'=>(int) ( $commission_stats['pending_amount'] ?? 0 ),
			'paid_commission_count'=>(int) ( $commission_stats['paid_count'] ?? 0 ),
		);
	}

	/** Returns referred leads for the current affiliate or an authorized manager. */
	public static function leads_for_user( int $affiliate_user_id = 0, int $limit = 100 ): array {
		global $wpdb;
		if ( ! self::can_manage() ) { return array(); }
		if ( ! $affiliate_user_id && ! self::can_manage_all() ) { $affiliate_user_id = get_current_user_id(); }
		$limit = min( 200, max( 1, $limit ) );
		$where = $affiliate_user_id > 0 ? ' WHERE l.affiliate_user_id=%d' : '';
		$args = $affiliate_user_id > 0 ? array( $affiliate_user_id, $limit ) : array( $limit );
		$sql = 'SELECT l.id,l.affiliate_user_id,l.source,l.intake_type,l.requested_car_id,l.stage,l.outcome,l.created_at,c.full_name FROM ' . Schema::table( 'leads' ) . ' l INNER JOIN ' . Schema::table( 'customers' ) . ' c ON c.id=l.customer_id' . $where . ' ORDER BY l.created_at DESC,l.id DESC LIMIT %d';
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: array();
	}

	public static function attach_lead( int $lead_id, int $requested_car_id = 0 ): bool {
		$context = self::context();
		if ( ! $context || empty( $context['link']['id'] ) ) { return true; }
		$link = $context['link'];
		if ( 'car' === $link['asset_type'] && ! $requested_car_id ) { $requested_car_id = (int) $link['asset_id']; }
		global $wpdb;
		$now = current_time( 'mysql', true );
		$changes = array( 'affiliate_link_id'=>(int) $link['id'], 'affiliate_click_id'=>(int) ( $context['click_id'] ?? 0 ), 'affiliate_user_id'=>(int) $link['affiliate_user_id'], 'affiliate_asset_type'=>sanitize_key( (string) $link['asset_type'] ), 'affiliate_asset_id'=>(int) $link['asset_id'], 'created_by'=>(int) $link['affiliate_user_id'], 'source'=>'referral', 'referred_at'=>$now, 'updated_at'=>$now );
		$formats = array( '%d','%d','%d','%s','%d','%d','%s','%s','%s' );
		if ( '' !== (string) $link['campaign'] ) { $changes['campaign'] = sanitize_text_field( (string) $link['campaign'] ); $formats[] = '%s'; }
		foreach ( array( 'utm_source', 'utm_medium', 'utm_content' ) as $utm_key ) { if ( ! empty( $context[ $utm_key ] ) ) { $changes[ $utm_key ] = sanitize_text_field( (string) $context[ $utm_key ] ); $formats[] = '%s'; } }
		$lead_update = $wpdb->update( Schema::table( 'leads' ), $changes, array( 'id'=>$lead_id ), $formats, array( '%d' ) );
		if ( 1 !== $lead_update ) { return false; }
		$inserted = $wpdb->insert( Schema::table( 'lead_attributions' ), array( 'lead_id'=>$lead_id, 'link_id'=>(int) $link['id'], 'click_id'=>(int) ( $context['click_id'] ?? 0 ), 'affiliate_user_id'=>(int) $link['affiliate_user_id'], 'asset_type'=>sanitize_key( (string) $link['asset_type'] ), 'asset_id'=>(int) $link['asset_id'], 'campaign'=>sanitize_text_field( (string) $link['campaign'] ), 'utm_source'=>sanitize_text_field( (string) ( $context['utm_source'] ?? '' ) ), 'utm_medium'=>sanitize_text_field( (string) ( $context['utm_medium'] ?? '' ) ), 'utm_content'=>sanitize_text_field( (string) ( $context['utm_content'] ?? '' ) ), 'created_at'=>$now ), array( '%d','%d','%d','%d','%s','%d','%s','%s','%s','%s','%s' ) );
		return 1 === $inserted || false !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'lead_attributions' ) . ' WHERE lead_id=%d', $lead_id ) );
	}
}
