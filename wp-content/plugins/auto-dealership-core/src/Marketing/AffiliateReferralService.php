<?php
namespace AutoDealership\Marketing;

use AutoDealership\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Public affiliate links, privacy-safe click capture and lead attribution. */
final class AffiliateReferralService {
	private const QUERY_KEY = 'adc_ref';
	private const TOKEN_COOKIE = 'adc_referral_token';
	private const ATTRIBUTION_COOKIE = 'adc_affiliate_attribution';
	private const SESSION_COOKIE = 'adc_referral_session';
	private const CLICK_COOKIE = 'adc_referral_click';
	private const COOKIE_DAYS = 30;
	private static $context = null;

	public static function boot(): void {
		add_action( 'init', array( self::class, 'capture' ), 1 );
		add_action( 'template_redirect', array( self::class, 'handle_unavailable_destination' ), 0 );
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

	/** A historical link may resolve after publication ends so it can show a useful replacement page. */
	private static function valid_asset_reference( string $asset_type, int $asset_id ): bool {
		if ( ! in_array( $asset_type, array( 'car', 'offer', 'landing' ), true ) || $asset_id < 0 ) { return false; }
		if ( 'landing' === $asset_type ) { return 0 === $asset_id; }
		$post_type = 'car' === $asset_type ? 'car' : 'car_offer';
		$post = get_post( $asset_id );
		// Keep historical tokens resolvable even after the destination was trashed
		// or deleted; asset_state() turns those cases into a branded unavailable page.
		if ( ! $post ) { return $asset_id > 0; }
		return $post_type === (string) $post->post_type && 'auto-draft' !== get_post_status( $asset_id );
	}

	/** Return a public lifecycle state without exposing operational identifiers. */
	public static function asset_state( array $link ): string {
		$type = (string) ( $link['asset_type'] ?? '' ); $id = absint( $link['asset_id'] ?? 0 );
		if ( 'landing' === $type ) { return 'available'; }
		$post = get_post( $id );
		if ( ! $post || ! self::valid_asset_reference( $type, $id ) ) { return 'unavailable'; }
		if ( 'offer' === $type ) { return 'publish' === get_post_status( $id ) ? 'available' : 'unavailable'; }
		global $wpdb;
		$operational_status = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Schema::table( 'vehicles' ) . ' WHERE public_post_id=%d ORDER BY id DESC LIMIT 1', $id ) );
		if ( in_array( $operational_status, array( 'sold', 'ready_for_delivery', 'delivered' ), true ) ) { return 'sold'; }
		if ( 'publish' !== get_post_status( $id ) || ( class_exists( '\AutoDealership\Inventory\PublicCatalog' ) && ! \AutoDealership\Inventory\PublicCatalog::is_post_publicly_eligible( $id ) ) ) {
			return 'unavailable';
		}
		$variant_key = sanitize_key( (string) ( $link['variant_key'] ?? '' ) );
		if ( $variant_key && class_exists( '\AutoDealership\Inventory\VehicleColors' ) && ! \AutoDealership\Inventory\VehicleColors::selected( $id, $variant_key ) ) { return 'unavailable'; }
		return 'available';
	}

	private static function resolve( string $token ) {
		global $wpdb;
		$token = strtolower( preg_replace( '/[^a-f0-9]/', '', $token ) );
		if ( 32 !== strlen( $token ) ) { return null; }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'affiliate_links' ) . ' WHERE token=%s LIMIT 1', $token ), ARRAY_A );
		if ( ! $row ) { return null; }
		$now = current_time( 'mysql', true );
		if ( ! self::valid_asset_reference( (string) $row['asset_type'], (int) $row['asset_id'] ) ) { return null; }
		$affiliate = get_userdata( (int) $row['affiliate_user_id'] );
		$link_state = 'active';
		if ( ! (int) $row['active'] ) { $link_state = 'inactive'; }
		elseif ( ! empty( $row['starts_at'] ) && $row['starts_at'] > $now ) { $link_state = 'scheduled'; }
		elseif ( ! empty( $row['expires_at'] ) && $row['expires_at'] <= $now ) { $link_state = 'expired'; }
		elseif ( ! $affiliate || ! in_array( 'dealership_marketing_affiliate', (array) $affiliate->roles, true ) ) { return null; }
		$row['link_state'] = $link_state;
		$row['asset_state'] = self::asset_state( $row );
		return $row;
	}

	public static function link_url( array $link ): string {
		$url = (string) ( $link['destination_url'] ?? '' );
		if ( '' === $url ) { $url = 'car' === (string) ( $link['asset_type'] ?? '' ) ? (string) get_permalink( absint( $link['asset_id'] ?? 0 ) ) : home_url( '/' ); }
		if ( ! empty( $link['variant_key'] ) && 'car' === (string) ( $link['asset_type'] ?? '' ) ) { $url = add_query_arg( 'adc_variant', sanitize_key( (string) $link['variant_key'] ), $url ); }
		return add_query_arg( self::QUERY_KEY, sanitize_key( (string) ( $link['token'] ?? '' ) ), $url );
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
		$from_query = '' !== $token;
		if ( '' === $token ) { $token = self::cookie( self::TOKEN_COOKIE ); }
		if ( '' === $token ) { $token = self::cookie( self::ATTRIBUTION_COOKIE ); }
		$link = self::resolve( $token );
		if ( ! $link ) { return; }
		if ( 'active' !== (string) ( $link['link_state'] ?? 'active' ) ) {
			// Keep the affiliate attribution without keeping the unavailable asset in
			// the next public URL. The token is opaque and is resolved server-side.
			self::set_cookie( self::ATTRIBUTION_COOKIE, (string) $link['token'] );
			self::set_cookie( self::TOKEN_COOKIE, '', -1 );
			self::set_cookie( self::CLICK_COOKIE, '', -1 );
			self::$context = array( 'link'=>$link, 'click_id'=>0, 'utm_source'=>'', 'utm_medium'=>'', 'utm_content'=>'', 'referral_entry'=>$from_query, 'attribution_only'=>true );
			return;
		}
		$utm_source = isset( $_GET['utm_source'] ) && is_scalar( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_source'] ) ) : '';
		$utm_medium = isset( $_GET['utm_medium'] ) && is_scalar( $_GET['utm_medium'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_medium'] ) ) : '';
		$utm_content = isset( $_GET['utm_content'] ) && is_scalar( $_GET['utm_content'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['utm_content'] ) ) : '';
		self::set_cookie( self::ATTRIBUTION_COOKIE, '', -1 );
		self::$context = array( 'link'=>$link, 'click_id'=>0, 'utm_source'=>$utm_source, 'utm_medium'=>$utm_medium, 'utm_content'=>$utm_content, 'referral_entry'=>$from_query, 'attribution_only'=>'available' !== (string) ( $link['asset_state'] ?? 'available' ) );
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

	/** Resolve editable bilingual copy for the reason a referral destination is unavailable. */
	private static function unavailable_copy( array $link ): array {
		$link_state  = (string) ( $link['link_state'] ?? 'active' );
		$asset_state = (string) ( $link['asset_state'] ?? 'unavailable' );
		if ( 'expired' === $link_state ) {
			return array(
				'eyebrow' => self::ui_text( 'رابط إحالة منتهي', 'Expired referral link' ),
				'heading' => self::ui_text( 'الرابط لم يعد متاحًا', 'This referral link is no longer available' ),
				'body'    => self::ui_text( 'انتهت صلاحية رابط الإحالة. يمكنك استعراض السيارات المتاحة أو إرسال طلب لسيارة مماثلة.', 'This referral link has expired. Browse available vehicles or request a similar vehicle.' ),
			);
		}
		if ( 'scheduled' === $link_state ) {
			return array(
				'eyebrow' => self::ui_text( 'رابط إحالة مجدول', 'Scheduled referral link' ),
				'heading' => self::ui_text( 'الرابط غير متاح بعد', 'This referral link is not available yet' ),
				'body'    => self::ui_text( 'لم يبدأ تفعيل رابط الإحالة بعد. يمكنك استعراض السيارات المتاحة أو العودة لاحقًا.', 'This referral link has not started yet. Browse available vehicles or come back later.' ),
			);
		}
		if ( 'inactive' === $link_state ) {
			return array(
				'eyebrow' => self::ui_text( 'رابط إحالة موقوف', 'Referral link paused' ),
				'heading' => self::ui_text( 'تم إيقاف رابط الإحالة', 'This referral link has been paused' ),
				'body'    => self::ui_text( 'تم إيقاف رابط الإحالة حاليًا. يمكنك استعراض السيارات المتاحة أو إرسال طلب لسيارة مماثلة.', 'This referral link is currently paused. Browse available vehicles or request a similar vehicle.' ),
			);
		}
		if ( 'sold' === $asset_state ) {
			return array(
				'eyebrow' => self::ui_text( 'رابط إحالة — السيارة مباعة', 'Referral link — vehicle sold' ),
				'heading' => self::ui_text( 'تم بيع هذه السيارة', 'This vehicle has been sold' ),
				'body'    => self::ui_text( 'لم تعد «%s» متاحة بالحالة السابقة، لكن يمكنك استعراض البدائل أو إرسال طلب لسيارة مماثلة.', '“%s” is no longer available in its previous configuration. Browse alternatives or request a similar vehicle.' ),
			);
		}
		return array(
			'eyebrow' => self::ui_text( 'رابط إحالة — السيارة غير متاحة', 'Referral link — vehicle unavailable' ),
			'heading' => self::ui_text( 'السيارة غير متاحة حاليًا', 'This vehicle is currently unavailable' ),
			'body'    => self::ui_text( 'لم تعد «%s» متاحة بالحالة السابقة، لكن يمكنك استعراض البدائل أو إرسال طلب لسيارة مماثلة.', '“%s” is no longer available in its previous configuration. Browse alternatives or request a similar vehicle.' ),
		);
	}

	/** Resolve a bilingual string through the central editable text catalog when available. */
	private static function ui_text( string $ar, string $en ): string {
		if ( class_exists( '\AutoDealership\Core\ProductSetup' ) ) {
			return \AutoDealership\Core\ProductSetup::t( $ar, $en );
		}
		$language = class_exists( '\AutoDealership\Core\Localization' ) ? \AutoDealership\Core\Localization::language() : 'ar';
		return 'en' === $language ? $en : $ar;
	}

	public static function handle_unavailable_destination(): void {
		$context = self::context();
		$link_state = (string) ( $context['link']['link_state'] ?? 'active' );
		$is_referral_entry = ! empty( $context['referral_entry'] ) || isset( $_GET['adc_ref_unavailable'] );
		if ( ! $context || ! $is_referral_entry || ( 'active' === $link_state && 'available' === (string) ( $context['link']['asset_state'] ?? 'available' ) ) || is_admin() ) { return; }
		$link = $context['link']; $token = sanitize_key( (string) ( $link['token'] ?? '' ) );
		if ( ! isset( $_GET['adc_ref_unavailable'] ) ) {
			$fallback = 'car' === (string) $link['asset_type'] ? get_post_type_archive_link( 'car' ) : home_url( '/' );
			$fallback = $fallback ?: home_url( '/' );
			wp_safe_redirect( add_query_arg( array( self::QUERY_KEY=>$token, 'adc_ref_unavailable'=>'1' ), $fallback ), 302 );
			exit;
		}
		nocache_headers(); status_header( 200 );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
		wp_enqueue_style( 'adc-affiliate-unavailable', plugins_url( 'assets/css/affiliate-unavailable.css', ADC_FILE ), array(), ADC_VERSION );
		get_header();
		$language = class_exists( '\AutoDealership\Core\Localization' ) ? \AutoDealership\Core\Localization::language() : 'ar';
		$is_ar = 'en' !== $language; $snapshot = json_decode( (string) ( $link['variant_snapshot'] ?? '' ), true );
		$title = get_the_title( absint( $link['asset_id'] ?? 0 ) ); $title = $title ?: self::ui_text( 'السيارة المطلوبة', 'Requested vehicle' );
		$copy = self::unavailable_copy( $link );
		echo '<main class="container adc-affiliate-unavailable" dir="' . ( $is_ar ? 'rtl' : 'ltr' ) . '"><p class="eyebrow">' . esc_html( $copy['eyebrow'] ) . '</p><h1>' . esc_html( $copy['heading'] ) . '</h1><p>' . esc_html( sprintf( $copy['body'], $title ) ) . '</p>';
		if ( is_array( $snapshot ) && ! empty( $snapshot['label'] ) ) { echo '<p class="description">' . esc_html( $is_ar ? 'الخيار المطلوب: ' . $snapshot['label'] : 'Requested option: ' . $snapshot['label'] ) . '</p>'; }
		$catalog = remove_query_arg( array( self::QUERY_KEY, 'adc_ref_unavailable', 'adc_variant' ), get_post_type_archive_link( 'car' ) ?: home_url( '/' ) );
		$contact = remove_query_arg( array( self::QUERY_KEY, 'adc_ref_unavailable', 'adc_variant' ), home_url( '/' ) ) . '#contact';
		echo '<p><a class="btn btn-primary" href="' . esc_url( $catalog ) . '">' . esc_html( $is_ar ? 'استعراض السيارات المتاحة' : 'Browse available vehicles' ) . '</a> <a class="btn btn-outline" href="' . esc_url( $contact ) . '">' . esc_html( $is_ar ? 'اطلب سيارة مماثلة' : 'Request a similar vehicle' ) . '</a></p></main>';
		get_footer(); exit;
	}

	public static function context(): ?array {
		if ( null !== self::$context ) { return self::$context; }
		$token = self::cookie( self::TOKEN_COOKIE );
		if ( '' === $token ) { $token = self::cookie( self::ATTRIBUTION_COOKIE ); }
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
		self::$context = array_merge( array( 'link'=>$link, 'click_id'=>$click_id, 'referral_entry'=>false, 'attribution_only'=>'active' !== (string) ( $link['link_state'] ?? 'active' ) || 'available' !== (string) ( $link['asset_state'] ?? 'available' ) ), $utm );
		return self::$context;
	}

	/** Adds an opaque referral continuation URL to outbound WhatsApp messages. */
	public static function whatsapp_message( string $message ): string {
		$context = self::context();
		if ( ! $context || empty( $context['link']['token'] ) ) { return $message; }
		$url = self::link_url( $context['link'] );
		return trim( $message . "\n" . __( 'رابط المتابعة:', 'auto-dealership-core' ) . ' ' . $url );
	}

	public static function create_link( int $affiliate_user_id, string $asset_type, int $asset_id, string $campaign = '', string $destination_url = '', string $starts_at = '', string $expires_at = '', string $variant_key = '' ) {
		global $wpdb;
		if ( ! self::can_manage() ) { return new \WP_Error( 'adc_affiliate_link_forbidden', __( 'لا تملك صلاحية إنشاء روابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$affiliate = get_userdata( $affiliate_user_id );
		if ( ! $affiliate || ! in_array( 'dealership_marketing_affiliate', (array) $affiliate->roles, true ) || ! self::valid_asset( $asset_type, $asset_id ) ) { return new \WP_Error( 'adc_affiliate_link_invalid', __( 'بيانات المسوق أو الأصل التسويقي غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		if ( ! self::can_manage_all() && $affiliate_user_id !== get_current_user_id() ) { return new \WP_Error( 'adc_affiliate_link_scope', __( 'يمكن للمسوق إنشاء روابط لحسابه فقط.', 'auto-dealership-core' ), array( 'status'=>403 ) ); }
		$variant_key = sanitize_key( $variant_key ); $variant_snapshot = array();
		if ( 'car' === $asset_type && $variant_key ) {
			$variant = class_exists( '\AutoDealership\Inventory\VehicleColors' ) ? \AutoDealership\Inventory\VehicleColors::selected( $asset_id, $variant_key ) : null;
			if ( ! $variant ) { return new \WP_Error( 'adc_affiliate_variant_invalid', __( 'الخيار المحدد للسيارة غير متاح أو غير صالح.', 'auto-dealership-core' ), array( 'status'=>409 ) ); }
			$variant_snapshot = array( 'label'=>(string) ( $variant['full_name'] ?? '' ), 'year'=>(string) ( $variant['model_year'] ?? '' ), 'trim'=>(string) ( $variant['trim_name'] ?? '' ), 'color'=>(string) ( $variant['exterior_color'] ?? '' ), 'price'=>(int) ( $variant['listed_price'] ?? 0 ) );
		}
		if ( '' === $destination_url && 'landing' !== $asset_type ) { $destination_url = (string) get_permalink( $asset_id ); }
		if ( $variant_key && 'car' === $asset_type ) { $destination_url = add_query_arg( 'adc_variant', $variant_key, $destination_url ); }
		$destination_url = esc_url_raw( $destination_url );
		$destination_host = (string) wp_parse_url( $destination_url, PHP_URL_HOST );
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( $destination_host && $home_host && strtolower( $destination_host ) !== strtolower( $home_host ) ) { return new \WP_Error( 'adc_affiliate_link_destination', __( 'يجب أن تكون وجهة الرابط داخل موقعك.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		$starts_at = self::normalize_datetime( $starts_at );
		$expires_at = self::normalize_datetime( $expires_at );
		if ( false === $starts_at || false === $expires_at || ( $starts_at && $expires_at && $expires_at <= $starts_at ) ) { return new \WP_Error( 'adc_affiliate_link_dates', __( 'تواريخ رابط الإحالة غير صالحة.', 'auto-dealership-core' ), array( 'status'=>400 ) ); }
		$token = bin2hex( random_bytes( 16 ) );
		$now = current_time( 'mysql', true );
		$ok = $wpdb->insert( Schema::table( 'affiliate_links' ), array( 'affiliate_user_id'=>$affiliate_user_id, 'token'=>$token, 'asset_type'=>$asset_type, 'asset_id'=>$asset_id, 'variant_key'=>$variant_key, 'variant_snapshot'=>$variant_snapshot ? wp_json_encode( $variant_snapshot, JSON_UNESCAPED_UNICODE ) : null, 'campaign'=>sanitize_text_field( $campaign ), 'destination_url'=>$destination_url, 'starts_at'=>$starts_at ?: null, 'expires_at'=>$expires_at ?: null, 'created_by'=>get_current_user_id(), 'created_at'=>$now, 'updated_at'=>$now ), array( '%d','%s','%s','%d','%s','%s','%s','%s','%s','%d','%s','%s' ) );
		if ( 1 !== $ok ) { return new \WP_Error( 'adc_affiliate_link_failed', __( 'تعذر حفظ رابط الإحالة.', 'auto-dealership-core' ), array( 'status'=>500 ) ); }
		return array( 'id'=>(int) $wpdb->insert_id, 'token'=>$token, 'url'=>self::link_url( array( 'token'=>$token, 'asset_type'=>$asset_type, 'asset_id'=>$asset_id, 'variant_key'=>$variant_key, 'destination_url'=>$destination_url ) ), 'variant_key'=>$variant_key );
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
		$changes = array( 'affiliate_link_id'=>(int) $link['id'], 'affiliate_click_id'=>(int) ( $context['click_id'] ?? 0 ), 'affiliate_user_id'=>(int) $link['affiliate_user_id'], 'affiliate_asset_type'=>sanitize_key( (string) $link['asset_type'] ), 'affiliate_asset_id'=>(int) $link['asset_id'], 'affiliate_variant_key'=>sanitize_key( (string) ( $link['variant_key'] ?? '' ) ), 'created_by'=>(int) $link['affiliate_user_id'], 'source'=>'referral', 'referred_at'=>$now, 'updated_at'=>$now );
		$formats = array( '%d','%d','%d','%s','%d','%s','%d','%s','%s','%s' );
		if ( '' !== (string) $link['campaign'] ) { $changes['campaign'] = sanitize_text_field( (string) $link['campaign'] ); $formats[] = '%s'; }
		foreach ( array( 'utm_source', 'utm_medium', 'utm_content' ) as $utm_key ) { if ( ! empty( $context[ $utm_key ] ) ) { $changes[ $utm_key ] = sanitize_text_field( (string) $context[ $utm_key ] ); $formats[] = '%s'; } }
		$lead_update = $wpdb->update( Schema::table( 'leads' ), $changes, array( 'id'=>$lead_id ), $formats, array( '%d' ) );
		if ( 1 !== $lead_update ) { return false; }
		$inserted = $wpdb->insert( Schema::table( 'lead_attributions' ), array( 'lead_id'=>$lead_id, 'link_id'=>(int) $link['id'], 'click_id'=>(int) ( $context['click_id'] ?? 0 ), 'affiliate_user_id'=>(int) $link['affiliate_user_id'], 'asset_type'=>sanitize_key( (string) $link['asset_type'] ), 'asset_id'=>(int) $link['asset_id'], 'variant_key'=>sanitize_key( (string) ( $link['variant_key'] ?? '' ) ), 'variant_snapshot'=>(string) ( $link['variant_snapshot'] ?? '' ), 'campaign'=>sanitize_text_field( (string) $link['campaign'] ), 'utm_source'=>sanitize_text_field( (string) ( $context['utm_source'] ?? '' ) ), 'utm_medium'=>sanitize_text_field( (string) ( $context['utm_medium'] ?? '' ) ), 'utm_content'=>sanitize_text_field( (string) ( $context['utm_content'] ?? '' ) ), 'created_at'=>$now ), array( '%d','%d','%d','%d','%s','%d','%s','%s','%s','%s','%s','%s','%s' ) );
		return 1 === $inserted || false !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'lead_attributions' ) . ' WHERE lead_id=%d', $lead_id ) );
	}
}
