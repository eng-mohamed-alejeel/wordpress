<?php
namespace AutoDealership\Admin;

use AutoDealership\Content\TextCatalog;
use AutoDealership\Core\Localization;
use AutoDealership\Core\ProductSetup;

defined( 'ABSPATH' ) || exit;

/** Administrator editor for tenant text overrides and bilingual platform text. */
final class TextStudioPage {
	public static function boot(): void {
		add_action( 'admin_menu', static function (): void {
			add_submenu_page( 'adc-settings', ProductSetup::t( 'مركز النصوص والترجمات', 'Text and translation studio' ), ProductSetup::t( 'النصوص والترجمات', 'Text and translations' ), 'manage_options', 'adc-text-studio', array( self::class, 'render' ) );
		} );
		add_action( 'admin_post_adc_save_text', array( self::class, 'save' ) );
		// Accept the previous action for already-rendered forms and third-party integrations.
		add_action( 'admin_post_adc_save_copy', array( self::class, 'save' ) );
		add_action( 'admin_init', static function (): void {
			if ( 'adc-copy-studio' !== (string) ( $_GET['page'] ?? '' ) ) { return; }
			$args = array( 'page' => 'adc-text-studio' );
			foreach ( array( 'q', 'paged', 'saved' ) as $key ) {
				if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) { $args[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ); }
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) ); exit;
		} );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access is required.', 'auto-dealership-core' ) ); }
		$query = isset( $_GET['q'] ) && is_scalar( $_GET['q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
		$page = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page = 30; $total = TextCatalog::count( $query ); $entries = TextCatalog::entries( $query, $page, $per_page );
		$pages = max( 1, (int) ceil( $total / $per_page ) ); if ( $page > $pages ) { $page = $pages; $entries = TextCatalog::entries( $query, $page, $per_page ); }
		$direction = 'en' === Localization::language() ? 'ltr' : 'rtl';
		?>
		<div class="wrap" dir="<?php echo esc_attr( $direction ); ?>">
		<h1><?php echo esc_html( ProductSetup::t( 'مركز النصوص والترجمات', 'Text and translation studio' ) ); ?></h1>
		<p><?php echo esc_html( ProductSetup::t( 'عدّل النصوص العامة للشركة حسب الحاجة. تبقى مفاتيح النظام والمنطق والصلاحيات محمية، ويؤدي تفريغ الحقلين إلى استعادة النص الافتراضي.', 'Override platform text for this site. System keys, logic and permissions remain protected; clear both fields to restore the built-in defaults.' ) ); ?></p>
		<?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( ProductSetup::t( 'تم حفظ النص وتحديث التخزين المؤقت.', 'Text saved and caches refreshed.' ) ); ?></p></div><?php endif; ?>
		<form method="get" class="search-box"><input type="hidden" name="page" value="adc-text-studio"><label for="adc-text-search"><?php echo esc_html( ProductSetup::t( 'بحث', 'Search' ) ); ?></label> <input id="adc-text-search" type="search" name="q" value="<?php echo esc_attr( $query ); ?>" placeholder="<?php echo esc_attr( ProductSetup::t( 'ابحث بالعربية أو الإنجليزية أو الملف', 'Search Arabic, English or source file' ) ); ?>"> <button class="button"><?php echo esc_html( ProductSetup::t( 'بحث', 'Search' ) ); ?></button></form>
		<p><?php echo esc_html( sprintf( ProductSetup::t( '%d نص مسجل · الصفحة %d من %d', '%d registered text entries · page %d of %d' ), $total, $page, $pages ) ); ?></p>
		<?php foreach ( $entries as $entry ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adc-text-entry" style="margin:1rem 0;padding:1rem;border:1px solid #ccd0d4;background:#fff;">
		<input type="hidden" name="action" value="adc_save_text"><input type="hidden" name="source_ar" value="<?php echo esc_attr( $entry['ar'] ); ?>"><input type="hidden" name="source_en" value="<?php echo esc_attr( $entry['en'] ); ?>"><input type="hidden" name="q" value="<?php echo esc_attr( $query ); ?>"><input type="hidden" name="paged" value="<?php echo absint( $page ); ?>"><?php wp_nonce_field( 'adc_text_' . $entry['key'] ); ?>
		<p><code><?php echo esc_html( $entry['key'] ); ?></code> <small><?php echo esc_html( $entry['source'] ); ?></small></p>
		<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1rem;">
			<label><?php echo esc_html( ProductSetup::t( 'العربية', 'Arabic' ) ); ?><textarea name="text_ar" rows="4" class="widefat" lang="ar" dir="rtl" placeholder="<?php echo esc_attr( $entry['ar'] ); ?>"><?php echo esc_textarea( $entry['ar_override'] ); ?></textarea><small><?php echo esc_html( ProductSetup::t( 'اتركه فارغاً لاستخدام النص الافتراضي.', 'Leave blank to use the built-in default.' ) ); ?></small></label>
			<label><?php echo esc_html( ProductSetup::t( 'الإنجليزية', 'English' ) ); ?><textarea name="text_en" rows="4" class="widefat" lang="en" dir="ltr" placeholder="<?php echo esc_attr( $entry['en'] ); ?>"><?php echo esc_textarea( $entry['en_override'] ); ?></textarea><small><?php echo esc_html( ProductSetup::t( 'يجب ألا يحتوي النص الإنجليزي على العربية أو متغيرات غير صالحة.', 'English text cannot contain Arabic or invalid variables.' ) ); ?></small></label>
		</div>
		<p><button class="button button-primary"><?php echo esc_html( ProductSetup::t( 'حفظ النص', 'Save text' ) ); ?></button></p>
		</form>
		<?php endforeach; ?>
		<?php if ( $pages > 1 ) : ?><p class="tablenav"><span class="pagination-links"><?php for ( $i = 1; $i <= $pages; $i++ ) : ?><a class="button <?php echo $i === $page ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'adc-text-studio', 'q' => $query, 'paged' => $i ), admin_url( 'admin.php' ) ) ); ?>"><?php echo absint( $i ); ?></a> <?php endfor; ?></span></p><?php endif; ?>
		</div>
		<?php
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access is required.', 'auto-dealership-core' ) ); }
		$source_ar = isset( $_POST['source_ar'] ) && is_scalar( $_POST['source_ar'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['source_ar'] ) ) : '';
		$source_en = isset( $_POST['source_en'] ) && is_scalar( $_POST['source_en'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['source_en'] ) ) : '';
		$key = TextCatalog::key( $source_ar, $source_en );
		$legacy_key = hash( 'sha256', "copy\0" . $source_ar . "\0" . $source_en );
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_scalar( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'adc_text_' . $key ) && ! wp_verify_nonce( $nonce, 'adc_copy_' . $legacy_key ) ) { wp_die( esc_html__( 'Security check failed.', 'auto-dealership-core' ) ); }
		$exists = false; foreach ( TextCatalog::registry() as $entry ) { if ( $source_ar === (string) $entry['ar'] && $source_en === (string) $entry['en'] ) { $exists = true; break; } }
		if ( ! $exists ) { wp_die( esc_html__( 'The text entry is no longer available.', 'auto-dealership-core' ), '', array( 'back_link' => true ) ); }
		$ar_field = isset( $_POST['text_ar'] ) ? 'text_ar' : 'copy_ar'; $en_field = isset( $_POST['text_en'] ) ? 'text_en' : 'copy_en';
		$ar = isset( $_POST[ $ar_field ] ) && is_scalar( $_POST[ $ar_field ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ $ar_field ] ) ) : '';
		$en = isset( $_POST[ $en_field ] ) && is_scalar( $_POST[ $en_field ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ $en_field ] ) ) : '';
		$result = TextCatalog::save( $source_ar, $source_en, $ar, $en );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) ); }
		$query = isset( $_POST['q'] ) && is_scalar( $_POST['q'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['q'] ) ) : '';
		$page = isset( $_POST['paged'] ) && is_scalar( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;
		wp_safe_redirect( add_query_arg( array( 'page' => 'adc-text-studio', 'q' => $query, 'paged' => $page, 'saved' => 1 ), admin_url( 'admin.php' ) ) ); exit;
	}
}
