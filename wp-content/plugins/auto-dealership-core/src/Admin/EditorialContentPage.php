<?php
namespace AutoDealership\Admin;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Content\PublicEditorialTranslations;
use AutoDealership\Content\SiteContent;

defined( 'ABSPATH' ) || exit;

/** Central editor for public WordPress pages without duplicating post content. */
final class EditorialContentPage {
	private const MAX_CONTENT_BYTES = 100000;

	public static function boot(): void {
		add_action( 'admin_post_adc_editorial_content', array( self::class, 'submit' ) );
		add_action( 'admin_post_adc_restore_structured_page', array( self::class, 'restore_structured_page' ) );
		add_action( 'admin_post_adc_restore_editorial_revision', array( self::class, 'restore_editorial_revision' ) );
		add_filter( 'get_edit_post_link', array( self::class, 'filter_edit_post_link' ), 20, 2 );
		add_action( 'load-post.php', array( self::class, 'redirect_native_page_editor' ) );
	}

	/** Route public page edit links to the single supported page-content editor. */
	public static function filter_edit_post_link( $url, int $post_id ) {
		if ( 'page' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return $url;
		}
		return self::edit_url( $post_id );
	}

	/** Keep the native page screen as an explicit administrator recovery path. */
	public static function redirect_native_page_editor(): void {
		global $pagenow;
		if ( 'post.php' !== $pagenow || 'edit' !== (string) ( $_GET['action'] ?? '' ) || ( '1' === (string) ( $_GET['adc_native'] ?? '' ) && current_user_can( 'manage_options' ) ) ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id || 'page' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		wp_safe_redirect( self::edit_url( $post_id ) );
		exit;
	}

	/** @return array<int,\WP_Post> */
	private static function pages(): array {
		$pages = get_posts(
			array(
				'post_type'              => 'page',
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'         => -1,
				'orderby'                => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
				'order'                  => 'ASC',
				'suppress_filters'       => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);
		return array_values( array_filter( $pages, static fn( $page ): bool => $page instanceof \WP_Post && 'page' === $page->post_type ) );
	}

	private static function edit_url( int $post_id = 0 ): string {
		$args = array( 'page' => 'adc-site-content', 'tab' => 'pages' );
		if ( $post_id > 0 ) {
			$args['edit_page'] = $post_id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	private static function status_label( string $status ): string {
		$labels = array(
			'publish' => SiteContent::t( 'منشورة', 'Published' ),
			'draft'   => SiteContent::t( 'مسودة', 'Draft' ),
			'pending' => SiteContent::t( 'بانتظار المراجعة', 'Pending review' ),
			'private' => SiteContent::t( 'خاصة', 'Private' ),
			'future'  => SiteContent::t( 'مجدولة', 'Scheduled' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/** @return array<int,array{title:string,detail:string,url:string}> */
	private static function management_map(): array {
		return array(
			array( 'title' => SiteContent::t( 'الصفحة الرئيسية', 'Homepage' ), 'detail' => SiteContent::t( 'الأقسام والنصوص والصورة الرئيسية من تبويب Home.', 'Sections, copy and the hero image are managed from the Home tab.' ), 'url' => SiteContentPage::url( 'home' ) ),
			array( 'title' => SiteContent::t( 'الصفحات التعريفية والقانونية', 'Editorial and legal pages' ), 'detail' => SiteContent::t( 'كل صفحة في الجدول أدناه تستخدم المحرر المرئي عند فتحها وحفظها.', 'Every page in the table below uses the visual editor when opened and saved.' ), 'url' => self::edit_url() ),
			array( 'title' => SiteContent::t( 'فريق العمل والآراء والإحصاءات', 'Team, reviews and metrics' ), 'detail' => SiteContent::t( 'البيانات والمراجعات التي تظهر داخل المكوّنات الرسمية.', 'Records and approvals consumed by official page components.' ), 'url' => SiteContentPage::url( 'team' ) ),
			array( 'title' => SiteContent::t( 'النصوص والترجمات العامة', 'Global text and translations' ), 'detail' => SiteContent::t( 'النصوص العامة التي لا تنتمي إلى صفحة محددة.', 'Shared platform text that does not belong to one page.' ), 'url' => admin_url( 'admin.php?page=adc-text-studio' ) ),
			array( 'title' => SiteContent::t( 'السيارات والكتالوج الديناميكي', 'Vehicles and dynamic catalogue' ), 'detail' => SiteContent::t( 'المخزون والسيارات والمقارنة تُدار من وحدات السيارات، لا من محرر الصفحات.', 'Inventory, vehicles and comparison are managed by vehicle modules, not the page editor.' ), 'url' => admin_url( 'admin.php?page=adc-car-publishing' ) ),
		);
	}

	private static function render_management_map(): void {
		echo '<section class="adc-content-map" aria-labelledby="adc-content-map-title"><h3 id="adc-content-map-title">' . esc_html( SiteContent::t( 'خريطة إدارة المحتوى', 'Content management map' ) ) . '</h3><p>' . esc_html( SiteContent::t( 'استخدم المسار المناسب لكل نوع من المحتوى. لا يتم تعديل الصفحات القديمة تلقائيًا؛ تظهر حالتها في الجدول.', 'Use the appropriate surface for each content type. Legacy pages are not changed automatically; their state is shown in the table.' ) ) . '</p><div class="adc-content-map-grid">';
		foreach ( self::management_map() as $item ) {
			echo '<a class="adc-content-map-card" href="' . esc_url( $item['url'] ) . '"><strong>' . esc_html( $item['title'] ) . '</strong><span>' . esc_html( $item['detail'] ) . '</span><small>' . esc_html( SiteContent::t( 'فتح الإدارة ←', 'Open management →' ) ) . '</small></a>';
		}
		echo '</div></section>';
	}

	private static function has_arabic( string $value ): bool {
		return 1 === preg_match( '/[\x{0600}-\x{06ff}]/u', $value );
	}

	private static function translation_state( \WP_Post $page ): array {
		$title = (string) get_post_meta( $page->ID, '_adc_title_en', true );
		$content = (string) get_post_meta( $page->ID, '_adc_content_en', true );
		$approved_title = '' !== $title && '' !== PublicEditorialTranslations::approved( $page->ID, '_adc_title_en' );
		$approved_content = '' !== trim( $content ) && '' !== PublicEditorialTranslations::approved( $page->ID, '_adc_content_en' );
		return array(
			'has_copy'  => '' !== trim( $title . $content ),
			'approved'  => '' !== trim( $title ) && '' !== trim( $content ) && $approved_title && $approved_content,
			'complete'  => '' !== trim( $title ) && '' !== trim( $content ),
		);
	}

	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator access is required.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}

		$notice = get_transient( 'adc_editorial_content_notice_' . get_current_user_id() );
		delete_transient( 'adc_editorial_content_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			echo '<div class="notice ' . ( ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error' ) . ' is-dismissible"><p>' . esc_html( (string) ( $notice['text'] ?? '' ) ) . '</p></div>';
		}

		$post_id = isset( $_GET['edit_page'] ) && is_scalar( $_GET['edit_page'] ) ? absint( $_GET['edit_page'] ) : 0;
		if ( $post_id > 0 ) {
			$page = get_post( $post_id );
			if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || ! current_user_can( 'edit_post', $page->ID ) ) {
				self::notice( false, SiteContent::t( 'الصفحة غير متاحة للتحرير.', 'This page is not available for editing.' ) );
			} else {
				self::edit_screen( $page );
				return;
			}
		}

		self::list_screen();
	}

	private static function list_screen(): void {
		$pages = self::pages();
		$setup_url = admin_url( 'admin.php?page=adc-editorial-setup' );
		echo '<div class="adc-editorial-content-screen">';
		echo '<h2>' . esc_html( SiteContent::t( 'إدارة صفحات الموقع', 'Website pages' ) ) . '</h2>';
		echo '<p>' . esc_html( SiteContent::t( 'حرّر الصفحات التعريفية والقانونية والتواصل من مكان واحد. تحفظ العربية في الصفحة نفسها، وتحفظ الإنجليزية كترجمة مرتبطة بها مع حالة مراجعة واضحة.', 'Edit public, legal and contact pages in one place. Arabic remains the canonical page content; English is stored as a linked translation with an explicit review state.' ) ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( $setup_url ) . '">' . esc_html( SiteContent::t( 'إعداد الصفحات المفقودة', 'Prepare missing pages' ) ) . '</a> <a class="button" href="' . esc_url( admin_url( 'edit.php?post_type=page' ) ) . '">' . esc_html( SiteContent::t( 'فتح إدارة WordPress المتقدمة', 'Open advanced WordPress management' ) ) . '</a></p>';
		echo '<div class="notice notice-info inline"><p>' . esc_html( SiteContent::t( 'المحرر المرئي هنا هو المسار الأساسي للصفحات. تُستخدم إدارة WordPress المتقدمة للمراجعة أو الاسترجاع فقط، ولا تُحرّر الترجمة منها.', 'The visual editor here is the primary page-editing path. Advanced WordPress management is for review or recovery; page translations are not edited there.' ) ) . '</p></div>';
		self::render_management_map();
		if ( ! $pages ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( SiteContent::t( 'لا توجد صفحات تحريرية بعد. أنشئ الصفحات من إعداد الصفحات أولًا.', 'No editorial pages exist yet. Prepare the pages first.' ) ) . '</p></div></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html( SiteContent::t( 'الصفحة', 'Page' ) ) . '</th><th>' . esc_html( SiteContent::t( 'الحالة', 'Status' ) ) . '</th><th>' . esc_html( SiteContent::t( 'المحرر المرئي', 'Visual editor' ) ) . '</th><th>' . esc_html( SiteContent::t( 'الترجمة الإنجليزية', 'English translation' ) ) . '</th><th>' . esc_html( SiteContent::t( 'الإجراءات', 'Actions' ) ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $page ) {
			$state = self::translation_state( $page );
			$edit = self::edit_url( $page->ID );
			$view = 'publish' === $page->post_status ? get_permalink( $page ) : get_preview_post_link( $page );
			$translation = ! $state['has_copy'] ? SiteContent::t( 'غير مضافة', 'Not added' ) : ( $state['approved'] ? SiteContent::t( 'مراجعة ومعتمدة', 'Reviewed and approved' ) : SiteContent::t( 'تحتاج مراجعة', 'Needs review' ) );
			$visual = \AutoDealership\Content\StructuredPage::is_active( (int) $page->ID ) ? SiteContent::t( 'مفعّل ومحفوظ', 'Active and saved' ) : SiteContent::t( 'جاهز للمراجعة والحفظ', 'Ready to review and save' );
			echo '<tr><td><strong>' . esc_html( $page->post_title ?: SiteContent::t( '(بدون عنوان)', '(Untitled)' ) ) . '</strong><br><code>/' . esc_html( $page->post_name ) . '/</code></td><td>' . esc_html( self::status_label( $page->post_status ) ) . '</td><td>' . esc_html( $visual ) . '</td><td>' . esc_html( $translation ) . '</td><td><a class="button button-primary" href="' . esc_url( $edit ) . '">' . esc_html( SiteContent::t( 'تحرير المحتوى', 'Edit content' ) ) . '</a> ' . ( $view ? '<a class="button" target="_blank" rel="noopener" href="' . esc_url( $view ) . '">' . esc_html( SiteContent::t( 'عرض', 'View' ) ) . '</a>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function edit_screen( \WP_Post $page ): void {
		$title_en = (string) get_post_meta( $page->ID, '_adc_title_en', true );
		$content_en = (string) get_post_meta( $page->ID, '_adc_content_en', true );
		$state = self::translation_state( $page );
		$reviewed = $state['approved'];
		$template = (string) get_post_meta( $page->ID, '_wp_page_template', true );
		echo '<div class="adc-editorial-content-screen">';
		echo '<p><a href="' . esc_url( self::edit_url() ) . '">← ' . esc_html( SiteContent::t( 'العودة إلى صفحات الموقع', 'Back to website pages' ) ) . '</a></p>';
		echo '<h2>' . esc_html( SiteContent::t( 'تحرير صفحة: ', 'Edit page: ' ) . ( $page->post_title ?: SiteContent::t( '(بدون عنوان)', '(Untitled)' ) ) ) . '</h2>';
		echo '<p class="description">' . esc_html( SiteContent::t( 'الحالة الحالية: ', 'Current status: ' ) . self::status_label( $page->post_status ) . ( $template && 'default' !== $template ? ' · ' . $template : '' ) ) . '</p>';
		if ( current_user_can( 'manage_options' ) ) {
			$native_url = add_query_arg( array( 'post' => $page->ID, 'action' => 'edit', 'adc_native' => 1 ), admin_url( 'post.php' ) );
			echo '<p><a class="button" href="' . esc_url( $native_url ) . '">' . esc_html( SiteContent::t( 'فتح محرر WordPress المتقدم', 'Open advanced WordPress editor' ) ) . '</a></p>';
		}
		if ( \AutoDealership\Content\StructuredPage::supports( $page ) ) {
			\AutoDealership\Content\StructuredPage::render_editor( $page );
			echo '</div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="adc_editorial_content"><input type="hidden" name="post_id" value="' . esc_attr( $page->ID ) . '"><input type="hidden" name="post_modified_gmt" value="' . esc_attr( $page->post_modified_gmt ) . '">';
		wp_nonce_field( 'adc_editorial_content_' . $page->ID, 'adc_editorial_content_nonce' );
		echo '<div class="adc-editorial-language-grid">';
		echo '<fieldset><legend>' . esc_html( SiteContent::t( 'المحتوى العربي الأساسي', 'Primary Arabic content' ) ) . '</legend>';
		echo '<p class="description">' . esc_html( SiteContent::t( 'هذا هو المصدر الأساسي للصفحة ويحافظ على القالب والروابط الحالية.', 'This is the canonical page source and preserves the current template and links.' ) ) . '</p>';
		self::field( 'title_ar', SiteContent::t( 'العنوان', 'Title' ), $page->post_title, 'text', 'dir="rtl"' );
		self::field( 'content_ar', SiteContent::t( 'المحتوى', 'Content' ), $page->post_content, 'textarea', 'dir="rtl"' );
		echo '</fieldset><fieldset><legend>' . esc_html( SiteContent::t( 'الترجمة الإنجليزية', 'English translation' ) ) . '</legend>';
		echo '<p class="description">' . esc_html( SiteContent::t( 'لا تظهر الإنجليزية العامة إلا بعد اكتمال النص ومراجعته. عند تغيير العربية ستعود الترجمة للمراجعة تلقائيًا.', 'English is shown publicly only after complete review. Changing Arabic automatically returns the translation to review.' ) ) . '</p>';
		self::field( 'title_en', SiteContent::t( 'العنوان الإنجليزي', 'English title' ), $title_en, 'text', 'lang="en" dir="ltr"' );
		self::field( 'content_en', SiteContent::t( 'المحتوى الإنجليزي', 'English content' ), $content_en, 'textarea', 'lang="en" dir="ltr"' );
		echo '<p><label><input type="checkbox" name="translation_reviewed" value="1" ' . checked( $reviewed, true, false ) . '> ' . esc_html( SiteContent::t( 'راجعت الترجمة مقابل المحتوى العربي الحالي وأعتمد نشرها', 'I reviewed the translation against the current Arabic content and approve it for publication' ) ) . '</label></p></fieldset></div>';
		echo '<p class="submit">';
		submit_button( SiteContent::t( 'حفظ الصفحة', 'Save page' ), 'primary', 'submit', false );
		if ( 'publish' === $page->post_status && ( $permalink = get_permalink( $page ) ) ) {
			echo ' <a class="button" target="_blank" rel="noopener" href="' . esc_url( $permalink ) . '">' . esc_html( SiteContent::t( 'معاينة الصفحة المنشورة', 'View published page' ) ) . '</a>';
		} elseif ( $preview = get_preview_post_link( $page ) ) {
			echo ' <a class="button" target="_blank" rel="noopener" href="' . esc_url( $preview ) . '">' . esc_html( SiteContent::t( 'معاينة المسودة', 'Preview draft' ) ) . '</a>';
		}
		echo '</p></form></div>';
		PublicEditorialTranslations::render_revision_history( $page->ID );
	}

	private static function field( string $name, string $label, string $value, string $type, string $attributes = '' ): void {
		echo '<p><label for="adc-editorial-' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . '</strong></label><br>';
		if ( 'textarea' === $type ) {
			echo '<textarea id="adc-editorial-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="widefat" rows="14" ' . $attributes . '>' . esc_textarea( $value ) . '</textarea>';
		} else {
			echo '<input id="adc-editorial-' . esc_attr( $name ) . '" type="text" name="' . esc_attr( $name ) . '" class="widefat" value="' . esc_attr( $value ) . '" ' . $attributes . '>';
		}
		echo '</p>';
	}

	private static function notice( bool $ok, string $text ): void {
		set_transient( 'adc_editorial_content_notice_' . get_current_user_id(), array( 'ok' => $ok, 'text' => $text ), 60 );
	}

	/** Restore only a bounded editorial snapshot; operational vehicle data is excluded. */
	public static function restore_editorial_revision(): void {
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$index   = isset( $_POST['revision_index'] ) && is_scalar( $_POST['revision_index'] ) ? absint( $_POST['revision_index'] ) : -1;
		if ( ! $post_id || $index < 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to restore this editorial version.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'adc_restore_editorial_revision_' . $post_id . '_' . $index );
		$result = PublicEditorialTranslations::restore_revision( $post_id, $index );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
		}
		$url = get_edit_post_link( $post_id, 'raw' );
		wp_safe_redirect( $url ? $url : self::edit_url( $post_id ) );
		exit;
	}

	public static function restore_structured_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access is required.', 'auto-dealership-core' ), '', array( 'response' => 403 ) ); }
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'adc_restore_structured_page_' . $post_id, 'adc_restore_structured_page_nonce' );
		$page = get_post( $post_id );
		$result = $page instanceof \WP_Post && 'page' === $page->post_type ? \AutoDealership\Content\StructuredPage::restore( $page ) : new \WP_Error( 'adc_page_missing', 'This page is not available.' );
		self::notice( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : SiteContent::t( 'تم استرجاع النسخة القديمة وتعطيل المحرر المرئي لهذه الصفحة.', 'The legacy version was restored and visual editing was disabled for this page.' ) );
		wp_safe_redirect( self::edit_url( $post_id ) );
		exit;
	}

	public static function submit(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Administrator access is required.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'adc_editorial_content_' . $post_id, 'adc_editorial_content_nonce' );
		$page = get_post( $post_id );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			self::notice( false, SiteContent::t( 'الصفحة غير متاحة للتحرير.', 'This page is not available for editing.' ) );
			wp_safe_redirect( self::edit_url() );
			exit;
		}
		$submitted_modified = isset( $_POST['post_modified_gmt'] ) && is_scalar( $_POST['post_modified_gmt'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['post_modified_gmt'] ) ) : '';
		if ( '' === $submitted_modified || $submitted_modified !== (string) $page->post_modified_gmt ) {
			self::notice( false, SiteContent::t( 'تم تعديل الصفحة في نافذة أخرى. أعد تحميلها قبل الحفظ حتى لا تفقد تغييرات الآخرين.', 'This page was changed in another window. Reload it before saving to avoid overwriting another edit.' ) );
			wp_safe_redirect( self::edit_url( $post_id ) );
			exit;
		}

		$title_ar = isset( $_POST['title_ar'] ) && is_scalar( $_POST['title_ar'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['title_ar'] ) ) : '';
		$content_ar = isset( $_POST['content_ar'] ) && is_scalar( $_POST['content_ar'] ) ? wp_kses_post( wp_unslash( (string) $_POST['content_ar'] ) ) : '';
		$title_en = isset( $_POST['title_en'] ) && is_scalar( $_POST['title_en'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['title_en'] ) ) : '';
		$content_en = isset( $_POST['content_en'] ) && is_scalar( $_POST['content_en'] ) ? wp_kses_post( wp_unslash( (string) $_POST['content_en'] ) ) : '';
		$reviewed = '1' === (string) ( $_POST['translation_reviewed'] ?? '' );
		$length = function ( string $value ): int { return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value ); };
		$error = '';
		if ( '' === trim( $title_ar ) ) {
			$error = SiteContent::t( 'عنوان الصفحة مطلوب.', 'A page title is required.' );
		} elseif ( $length( $title_ar ) > 200 || strlen( $content_ar ) > self::MAX_CONTENT_BYTES || strlen( $content_en ) > self::MAX_CONTENT_BYTES ) {
			$error = SiteContent::t( 'حجم المحتوى أكبر من الحد المسموح.', 'The content exceeds the allowed size.' );
		} elseif ( self::has_arabic( $title_en ) || self::has_arabic( wp_strip_all_tags( $content_en ) ) ) {
			$error = SiteContent::t( 'يجب أن تكون الترجمة الإنجليزية باللغة الإنجليزية فقط.', 'English translation fields must contain English text only.' );
		}
		if ( '' !== $error ) {
			self::notice( false, $error );
			wp_safe_redirect( self::edit_url( $post_id ) );
			exit;
		}

		if ( '1' === (string) ( $_POST['structured_page'] ?? '' ) ) {
			$result = \AutoDealership\Content\StructuredPage::save( $page, wp_unslash( $_POST ) );
			self::notice( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : SiteContent::t( 'تم حفظ الصفحة بالأقسام المرئية.', 'Page saved with visual sections.' ) );
			wp_safe_redirect( self::edit_url( $post_id ) );
			exit;
		}

		PublicEditorialTranslations::snapshot( $post_id, 'editorial_page_save' );
		$before = array( 'title_hash' => hash( 'sha256', $page->post_title ), 'content_hash' => hash( 'sha256', $page->post_content ) );
		$updated = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_title' => $title_ar, 'post_content' => $content_ar ) ), true );
		if ( is_wp_error( $updated ) ) {
			self::notice( false, $updated->get_error_message() );
			wp_safe_redirect( self::edit_url( $post_id ) );
			exit;
		}
		PublicEditorialTranslations::save_editorial( $post_id, $title_en, $content_en, $reviewed );
		$after = array(
			'title_hash'            => hash( 'sha256', $title_ar ),
			'content_hash'          => hash( 'sha256', $content_ar ),
			'english_translation'   => '' === trim( $title_en . $content_en ) ? 'empty' : ( $reviewed ? 'approved' : 'needs_review' ),
			'content_source'        => 'central_editorial_page_manager',
		);
		AuditLog::record( 'content.editorial_page_updated', 'page', $post_id, 'Central editorial page manager', $before, $after );
		self::notice( true, SiteContent::t( 'تم حفظ الصفحة وتحديث حالة الترجمة.', 'Page saved and translation status updated.' ) );
		wp_safe_redirect( self::edit_url( $post_id ) );
		exit;
	}
}
