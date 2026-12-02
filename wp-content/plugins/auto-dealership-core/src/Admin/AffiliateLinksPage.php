<?php
namespace AutoDealership\Admin;

use AutoDealership\Marketing\AffiliateReferralService;

defined( 'ABSPATH' ) || exit;

/** Affiliate link generation screen; attribution remains server-owned. */
final class AffiliateLinksPage {
	public static function boot(): void {
		add_action( 'admin_menu', static function(): void {
			add_submenu_page( 'adc-workspace', __( 'روابط المسوقين بالعمولة', 'auto-dealership-core' ), __( 'روابط الإحالة', 'auto-dealership-core' ), 'adc_manage_affiliate_links', 'adc-affiliate-links', array( self::class, 'render' ) );
		}, 110 );
		add_action( 'admin_post_adc_create_affiliate_link', array( self::class, 'create' ) );
		add_action( 'admin_post_adc_toggle_affiliate_link', array( self::class, 'toggle' ) );
	}

	public static function create(): void {
		if ( ! current_user_can( 'adc_manage_affiliate_links' ) && ! current_user_can( 'adc_manage_affiliate_commissions' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية إنشاء روابط الإحالة.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		check_admin_referer( 'adc_create_affiliate_link' );
		$affiliate_user_id = absint( $_POST['affiliate_user_id'] ?? 0 );
		if ( ! $affiliate_user_id || ! AffiliateReferralService::can_manage_all() ) { $affiliate_user_id = get_current_user_id(); }
		$asset = sanitize_text_field( wp_unslash( $_POST['asset'] ?? '' ) );
		list( $asset_type, $asset_id ) = array_pad( explode( ':', $asset, 2 ), 2, 0 );
		$result = AffiliateReferralService::create_link( $affiliate_user_id, sanitize_key( $asset_type ), absint( $asset_id ), sanitize_text_field( wp_unslash( $_POST['campaign'] ?? '' ) ), esc_url_raw( wp_unslash( $_POST['destination_url'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['starts_at'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['expires_at'] ?? '' ) ) );
		if ( is_wp_error( $result ) ) { wp_safe_redirect( add_query_arg( array( 'page'=>'adc-affiliate-links', 'adc_error'=>rawurlencode( $result->get_error_message() ) ), admin_url( 'admin.php' ) ) ); exit; }
		wp_safe_redirect( add_query_arg( array( 'page'=>'adc-affiliate-links', 'created'=>1, 'link_url'=>rawurlencode( (string) $result['url'] ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function toggle(): void {
		$link_id = absint( $_POST['link_id'] ?? 0 );
		check_admin_referer( 'adc_toggle_affiliate_link_' . $link_id );
		$result = AffiliateReferralService::set_link_status( $link_id, '1' === (string) ( $_POST['active'] ?? '0' ) );
		if ( is_wp_error( $result ) ) { wp_safe_redirect( add_query_arg( array( 'page'=>'adc-affiliate-links', 'adc_error'=>rawurlencode( $result->get_error_message() ) ), admin_url( 'admin.php' ) ) ); exit; }
		wp_safe_redirect( admin_url( 'admin.php?page=adc-affiliate-links' ) ); exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'adc_manage_affiliate_links' ) && ! current_user_can( 'adc_manage_affiliate_commissions' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية عرض روابط الإحالة.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		$can_manage = AffiliateReferralService::can_manage_all();
		$affiliates = $can_manage ? get_users( array( 'role'=>'dealership_marketing_affiliate', 'number'=>200, 'orderby'=>'display_name' ) ) : array( wp_get_current_user() );
		$posts = get_posts( array( 'post_type'=>array( 'car', 'car_offer' ), 'post_status'=>'publish', 'posts_per_page'=>200, 'orderby'=>'date', 'order'=>'DESC' ) );
		$links = AffiliateReferralService::links_for_user( $can_manage ? 0 : get_current_user_id() );
		$dashboard = AffiliateReferralService::dashboard_snapshot( $can_manage ? 0 : get_current_user_id() );
		$referred_leads = AffiliateReferralService::leads_for_user( $can_manage ? 0 : get_current_user_id() );
		$asset_options = '<option value="">' . esc_html__( 'اختر السيارة أو العرض', 'auto-dealership-core' ) . '</option>';
		foreach ( $posts as $post ) { $asset_options .= '<option value="' . esc_attr( ( 'car' === $post->post_type ? 'car' : 'offer' ) . ':' . $post->ID ) . '">' . esc_html( ( 'car' === $post->post_type ? 'سيارة: ' : 'عرض: ' ) . $post->post_title . ' (#' . $post->ID . ')' ) . '</option>'; }
		$created_url = isset( $_GET['link_url'] ) ? esc_url( rawurldecode( (string) $_GET['link_url'] ) ) : '';
		echo '<div class="wrap" dir="rtl"><h1>' . esc_html__( 'روابط المسوقين بالعمولة', 'auto-dealership-core' ) . '</h1>';
		echo '<section class="adc-crm-summary" aria-label="' . esc_attr__( 'ملخص الإحالة', 'auto-dealership-core' ) . '"><div class="card"><strong>' . number_format_i18n( $dashboard['links'] ) . '</strong><br>' . esc_html__( 'إجمالي الروابط', 'auto-dealership-core' ) . '</div><div class="card"><strong>' . number_format_i18n( $dashboard['active_links'] ) . '</strong><br>' . esc_html__( 'الروابط النشطة', 'auto-dealership-core' ) . '</div><div class="card"><strong>' . number_format_i18n( $dashboard['clicks'] ) . '</strong><br>' . esc_html__( 'النقرات', 'auto-dealership-core' ) . '</div><div class="card"><strong>' . number_format_i18n( $dashboard['leads'] ) . '</strong><br>' . esc_html__( 'الفرص المحالة', 'auto-dealership-core' ) . '</div><div class="card"><strong>' . number_format_i18n( $dashboard['won_leads'] ) . '</strong><br>' . esc_html__( 'الفرص الناجحة', 'auto-dealership-core' ) . '</div><div class="card"><strong>' . esc_html( \AutoDealership\Pricing\Money::display( $dashboard['commission_amount'] ) ) . '</strong><br>' . esc_html__( 'إجمالي العمولات', 'auto-dealership-core' ) . '</div></section>';
		if ( ! empty( $_GET['adc_error'] ) ) { echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( (string) $_GET['adc_error'] ) ) . '</p></div>'; }
		if ( $created_url ) { echo '<div class="notice notice-success"><p>' . esc_html__( 'تم إنشاء الرابط. انسخه وانشره في القناة المناسبة:', 'auto-dealership-core' ) . ' <input type="text" readonly value="' . esc_attr( $created_url ) . '" style="min-width:420px;direction:ltr"></p></div>'; }
		echo '<section class="card"><h2>' . esc_html__( 'إنشاء رابط إحالة', 'auto-dealership-core' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_create_affiliate_link">';
		wp_nonce_field( 'adc_create_affiliate_link' );
		if ( $can_manage ) { echo '<label>' . esc_html__( 'المسوق', 'auto-dealership-core' ) . ' <select name="affiliate_user_id" required>'; foreach ( $affiliates as $affiliate ) { echo '<option value="' . absint( $affiliate->ID ) . '">' . esc_html( $affiliate->display_name ) . '</option>'; } echo '</select></label> '; } else { echo '<input type="hidden" name="affiliate_user_id" value="' . absint( get_current_user_id() ) . '">'; }
		echo '<label>' . esc_html__( 'السيارة أو العرض', 'auto-dealership-core' ) . ' <select name="asset" required>' . $asset_options . '</select></label> <label>' . esc_html__( 'اسم الحملة', 'auto-dealership-core' ) . ' <input name="campaign" maxlength="190"></label> <label>' . esc_html__( 'يبدأ في (اختياري)', 'auto-dealership-core' ) . ' <input type="datetime-local" name="starts_at"></label> <label>' . esc_html__( 'ينتهي في (اختياري)', 'auto-dealership-core' ) . ' <input type="datetime-local" name="expires_at"></label> <label>' . esc_html__( 'رابط وجهة مخصص (اختياري)', 'auto-dealership-core' ) . ' <input type="url" name="destination_url" maxlength="500"></label> <button class="button button-primary">' . esc_html__( 'إنشاء الرابط', 'auto-dealership-core' ) . '</button></form></section>';
		echo '<section class="card"><h2>' . esc_html__( 'الروابط الحالية والمشاركة', 'auto-dealership-core' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'المسوق', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'الأصل', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'الرابط', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'الأداء', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'الحالة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'إجراء', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $links as $link ) { $affiliate = get_userdata( (int) $link['affiliate_user_id'] ); $url = add_query_arg( 'adc_ref', $link['token'], $link['destination_url'] ?: home_url( '/' ) ); $share_text = rawurlencode( sprintf( __( 'اطّلع على %s', 'auto-dealership-core' ), $link['campaign'] ?: ( $link['asset_type'] . ' #' . (int) $link['asset_id'] ) ) ); $share_url = rawurlencode( $url ); echo '<tr><td>' . esc_html( $affiliate ? $affiliate->display_name : '#' . (int) $link['affiliate_user_id'] ) . '</td><td>' . esc_html( $link['asset_type'] . ' #' . (int) $link['asset_id'] ) . '</td><td>' . esc_html( $link['campaign'] ?: '—' ) . '</td><td><input type="text" readonly value="' . esc_attr( $url ) . '" style="width:100%;direction:ltr"><p><a class="button button-small" href="https://wa.me/?text=' . esc_attr( $share_text . '%20' . $share_url ) . '" target="_blank" rel="noopener">WhatsApp</a> <a class="button button-small" href="https://www.facebook.com/sharer/sharer.php?u=' . esc_attr( $share_url ) . '" target="_blank" rel="noopener">Facebook</a> <a class="button button-small" href="https://t.me/share/url?url=' . esc_attr( $share_url ) . '&text=' . esc_attr( $share_text ) . '" target="_blank" rel="noopener">Telegram</a></p></td><td>' . number_format_i18n( (int) $link['click_count'] ) . ' ' . esc_html__( 'نقرة', 'auto-dealership-core' ) . '<br>' . number_format_i18n( (int) $link['lead_count'] ) . ' ' . esc_html__( 'فرصة', 'auto-dealership-core' ) . '</td><td>' . esc_html( (int) $link['active'] ? __( 'نشط', 'auto-dealership-core' ) : __( 'موقوف', 'auto-dealership-core' ) ) . '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_toggle_affiliate_link"><input type="hidden" name="link_id" value="' . absint( $link['id'] ) . '"><input type="hidden" name="active" value="' . ( (int) $link['active'] ? '0' : '1' ) . '">'; wp_nonce_field( 'adc_toggle_affiliate_link_' . (int) $link['id'] ); echo '<button class="button">' . esc_html( (int) $link['active'] ? __( 'إيقاف', 'auto-dealership-core' ) : __( 'تفعيل', 'auto-dealership-core' ) ) . '</button></form></td></tr>'; }
		if ( ! $links ) { echo '<tr><td colspan="7">' . esc_html__( 'لا توجد روابط إحالة بعد.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table></section>';
		echo '<section class="card"><h2>' . esc_html__( 'الفرص الناتجة عن الإحالات', 'auto-dealership-core' ) . '</h2><table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html__( 'العميل', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المصدر', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المرحلة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'التاريخ', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $referred_leads as $lead ) { echo '<tr><td>#' . absint( $lead['id'] ) . '</td><td>' . esc_html( $lead['full_name'] ) . '</td><td>' . esc_html( $lead['source'] ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( (string) $lead['stage'] ) ) . '</td><td>' . esc_html( $lead['created_at'] ) . '</td></tr>'; }
		if ( ! $referred_leads ) { echo '<tr><td colspan="5">' . esc_html__( 'لا توجد فرص محالة بعد.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table></section></div>';
	}
}
