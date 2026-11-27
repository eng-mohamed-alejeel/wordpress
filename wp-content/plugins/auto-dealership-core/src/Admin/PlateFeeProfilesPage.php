<?php
namespace AutoDealership\Admin;

use AutoDealership\Core\ProductSetup;
use AutoDealership\Pricing\Money;
use AutoDealership\Pricing\PlateFeeService;

defined( 'ABSPATH' ) || exit;

/** Manage reusable plate-fee profiles without changing imported inventory data. */
final class PlateFeeProfilesPage {
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_adc_save_plate_profile', array( self::class, 'save' ) );
		add_action( 'admin_post_adc_deactivate_plate_profile', array( self::class, 'deactivate' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'adc-settings', ProductSetup::t( 'ملفات رسوم اللوحات', 'Plate-fee profiles' ), ProductSetup::t( 'رسوم اللوحات حسب النوع', 'Plate fees by vehicle type' ), 'manage_options', 'adc-plate-fee-profiles', array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'لا تملك صلاحية الوصول.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$id      = absint( $_GET['profile_id'] ?? 0 );
		$profile = $id ? PlateFeeService::get( $id ) : null;
		if ( $id && ! $profile ) {
			wp_die( esc_html__( 'ملف رسوم اللوحات غير موجود.', 'auto-dealership-core' ), '', array( 'response' => 404 ) );
		}
		$profiles = PlateFeeService::profiles();
		$language = \AutoDealership\Core\Localization::language();
		echo '<div class="wrap" dir="' . ( 'en' === $language ? 'ltr' : 'rtl' ) . '"><h1>' . esc_html( ProductSetup::t( 'رسوم اللوحات حسب نوع السيارة', 'Plate fees by vehicle type' ) ) . '</h1>';
		echo '<p>' . esc_html( ProductSetup::t( 'أنشئ ملفًا لكل نوع سيارة واربطه بصفحة السيارة. تبقى رسوم الإعداد العامة هي البديل عند عدم اختيار ملف، ولا تتغير الاقتباسات السابقة.', 'Create a profile for each vehicle type and assign it to a vehicle page. Global settings remain the fallback, and previous quotations never change.' ) ) . '</p>';
		if ( isset( $_GET['updated'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html( ProductSetup::t( 'تم حفظ ملف رسوم اللوحات.', 'Plate-fee profile saved.' ) ) . '</p></div>'; }
		if ( isset( $_GET['deactivated'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html( ProductSetup::t( 'تم تعطيل الملف. بقيت الاقتباسات السابقة محفوظة.', 'The profile was deactivated. Previous quotations remain preserved.' ) ) . '</p></div>'; }
		echo '<div class="adc-two-column-settings"><section><h2>' . esc_html( $profile ? ProductSetup::t( 'تعديل الملف', 'Edit profile' ) : ProductSetup::t( 'إضافة ملف جديد', 'Add profile' ) ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'adc_save_plate_profile' );
		echo '<input type="hidden" name="action" value="adc_save_plate_profile"><input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
		self::input( 'profile_key', ProductSetup::t( 'المعرّف الداخلي (اختياري)', 'Internal key (optional)' ), (string) ( $profile['profile_key'] ?? '' ), 'text' );
		self::input( 'name_ar', ProductSetup::t( 'اسم الملف بالعربية', 'Profile name in Arabic' ), (string) ( $profile['name_ar'] ?? '' ), 'text', true );
		self::input( 'name_en', ProductSetup::t( 'اسم الملف بالإنجليزية', 'Profile name in English' ), (string) ( $profile['name_en'] ?? '' ), 'text' );
		self::input( 'private_fee_amount', ProductSetup::t( 'رسوم النقل الخصوصي', 'Private transport plate fee' ), Money::decimal( (int) ( $profile['private_fee_amount'] ?? PlateFeeService::default_fee( 'private_transport' ) ) ), 'number', true );
		self::input( 'commercial_fee_amount', ProductSetup::t( 'رسوم النقل التجاري', 'Commercial transport plate fee' ), Money::decimal( (int) ( $profile['commercial_fee_amount'] ?? PlateFeeService::default_fee( 'commercial_transport' ) ) ), 'number', true );
		echo '<p><label><input type="checkbox" name="active" value="1" ' . checked( $profile ? (int) $profile['active'] : 1, 1, false ) . '> ' . esc_html( ProductSetup::t( 'ملف فعال ويمكن اختياره للسيارات', 'Profile is active and can be assigned to vehicles' ) ) . '</label></p>';
		if ( function_exists( 'submit_button' ) ) {
			submit_button( ProductSetup::t( 'حفظ الملف', 'Save profile' ) );
		} else {
			echo '<p><button class="button button-primary" type="submit">' . esc_html( ProductSetup::t( 'حفظ الملف', 'Save profile' ) ) . '</button></p>';
		}
		if ( $id ) { echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=adc-plate-fee-profiles' ) ) . '">' . esc_html( ProductSetup::t( 'إضافة ملف جديد', 'Add new profile' ) ) . '</a>'; }
		echo '</form></section><section><h2>' . esc_html( ProductSetup::t( 'الملفات الحالية', 'Current profiles' ) ) . '</h2><div class="adc-table-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html( ProductSetup::t( 'الملف', 'Profile' ) ) . '</th><th>' . esc_html( ProductSetup::t( 'خصوصي', 'Private' ) ) . '</th><th>' . esc_html( ProductSetup::t( 'تجاري', 'Commercial' ) ) . '</th><th>' . esc_html( ProductSetup::t( 'الحالة', 'Status' ) ) . '</th><th>' . esc_html( ProductSetup::t( 'الإجراءات', 'Actions' ) ) . '</th></tr></thead><tbody>';
		if ( ! $profiles ) {
			echo '<tr><td colspan="5">' . esc_html( ProductSetup::t( 'لا توجد ملفات بعد. ستستخدم السيارات رسوم الإعداد العامة.', 'No profiles yet. Vehicles will use the global fee settings.' ) ) . '</td></tr>';
		}
		foreach ( $profiles as $item ) {
			$name = 'en' === $language && '' !== $item['name_en'] ? $item['name_en'] : $item['name_ar'];
			echo '<tr><th scope="row">' . esc_html( $name ) . '<br><code>' . esc_html( $item['profile_key'] ) . '</code></th><td>' . esc_html( Money::display( $item['private_fee_amount'] ) ) . '</td><td>' . esc_html( Money::display( $item['commercial_fee_amount'] ) ) . '</td><td>' . esc_html( $item['active'] ? ProductSetup::t( 'فعال', 'Active' ) : ProductSetup::t( 'موقوف', 'Inactive' ) ) . '</td><td><a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'adc-plate-fee-profiles', 'profile_id' => (int) $item['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( ProductSetup::t( 'تعديل', 'Edit' ) ) . '</a> ';
			if ( $item['active'] ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
				wp_nonce_field( 'adc_deactivate_plate_profile_' . (int) $item['id'] );
				echo '<input type="hidden" name="action" value="adc_deactivate_plate_profile"><input type="hidden" name="id" value="' . (int) $item['id'] . '"><button class="button" type="submit">' . esc_html( ProductSetup::t( 'تعطيل', 'Deactivate' ) ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></section></div></div>';
	}

	private static function input( string $name, string $label, string $value, string $type, bool $required = false ): void {
		$step = in_array( $name, array( 'private_fee_amount', 'commercial_fee_amount' ), true ) ? \AutoDealership\Core\CurrencySettings::input_step() : '';
		echo '<p><label for="adc_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><br><input class="regular-text" id="adc_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"' . ( $required ? ' required' : '' ) . ( $step ? ' min="0" step="' . esc_attr( $step ) . '"' : '' ) . '></p>';
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية حفظ ملفات الرسوم.', 'auto-dealership-core' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( 'adc_save_plate_profile' );
		$result = PlateFeeService::save_profile( wp_unslash( $_POST ) );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400, 'back_link' => true ) ); }
		wp_safe_redirect( add_query_arg( array( 'page' => 'adc-plate-fee-profiles', 'profile_id' => (int) $result['id'], 'updated' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function deactivate(): void {
		$id = absint( $_POST['id'] ?? 0 );
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية تعطيل ملفات الرسوم.', 'auto-dealership-core' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( 'adc_deactivate_plate_profile_' . $id );
		$result = PlateFeeService::deactivate( $id, ProductSetup::t( 'تعطيل ملف رسوم اللوحات من لوحة التحكم', 'Plate-fee profile deactivated from the dashboard' ) );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400, 'back_link' => true ) ); }
		wp_safe_redirect( add_query_arg( array( 'page' => 'adc-plate-fee-profiles', 'deactivated' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
