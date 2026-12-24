<?php
namespace AutoDealership\Admin;

use AutoDealership\Audit\AuditLog;
use AutoDealership\Branches\BranchService;
use AutoDealership\Inventory\VehicleService;
use AutoDealership\Leads\LeadService;
use AutoDealership\Security\BranchScope;

defined( 'ABSPATH' ) || exit;

/** Capability-scoped staff screens over the same application services used by REST. */
final class OperationsPages {
	private const CRM_EXPORT_MAX_ROWS = 5000;
	private const CRM_EXPORT_PAGE_SIZE = 100;

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'wp_ajax_adc_move_lead_stage', array( self::class, 'move_lead_stage_ajax' ) );
		add_action( 'wp_ajax_adc_claim_lead_ajax', array( self::class, 'claim_lead_ajax' ) );
		add_action( 'wp_ajax_adc_assign_lead_ajax', array( self::class, 'assign_lead_ajax' ) );
		add_action( 'wp_ajax_adc_first_contact_ajax', array( self::class, 'first_contact_ajax' ) );
		add_action( 'admin_post_adc_export_leads', array( self::class, 'export_leads' ) );
		add_action( 'admin_post_adc_create_marketing_lead', array( self::class, 'create_marketing_lead' ) );
		add_action( 'admin_post_adc_create_sales_lead', array( self::class, 'create_sales_lead' ) );
		add_action( 'admin_enqueue_scripts', static function(): void { if ( 'adc-crm' === ( $_GET['page'] ?? '' ) ) { wp_enqueue_style( 'adc-crm-admin', plugins_url( 'assets/css/crm-admin.css', ADC_FILE ), array( 'adc-admin' ), ADC_VERSION . '.' . (int) @filemtime( dirname( ADC_FILE ) . '/assets/css/crm-admin.css' ) ); wp_enqueue_script( 'adc-crm-board', plugins_url( 'assets/js/crm-board.js', ADC_FILE ), array(), ADC_VERSION . '.' . (int) @filemtime( dirname( ADC_FILE ) . '/assets/js/crm-board.js' ), true ); wp_localize_script( 'adc-crm-board', 'adcCrmBoard', array( 'ajaxUrl'=>admin_url( 'admin-ajax.php' ), 'nonce'=>wp_create_nonce( 'adc_crm_board' ), 'currencyLabel'=>\AutoDealership\Core\CurrencySettings::display_unit(), 'cancelLabel'=>__( 'إلغاء', 'auto-dealership-core' ), 'keyboardStageLabel'=>__( 'اختر المرحلة المسموحة لنقل الفرصة', 'auto-dealership-core' ), 'keyboardContinueLabel'=>__( 'متابعة النقل', 'auto-dealership-core' ), 'transitionNoteLabel'=>__( 'أكد نقل الفرصة إلى «%s» وأضف ملاحظة عند الحاجة:', 'auto-dealership-core' ), 'stageLabels'=>LeadService::stage_labels(), 'transitionForms'=>LeadService::transition_forms(), 'closureReasonOptions'=>LeadService::closure_reason_options(), 'policy'=>LeadService::transition_policy() ) ); } } );
		add_action( 'admin_print_scripts', static function(): void { if ( 'adc-crm' !== ( $_GET['page'] ?? '' ) ) { return; } wp_add_inline_script( 'adc-crm-board', 'window.adcCrmBoard=Object.assign(window.adcCrmBoard||{},' . wp_json_encode( array( 'claimTitle'=>__( 'استلام الفرصة', 'auto-dealership-core' ), 'claimDescription'=>__( 'سيتم إسناد هذه الفرصة إلى حسابك ونقلها إلى مرحلة «مسندة». هل تريد المتابعة؟', 'auto-dealership-core' ), 'noAssignmentStaffLabel'=>__( 'لا يوجد موظف مبيعات نشط متاح لإسناد الفرصة حاليًا.', 'auto-dealership-core' ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ');', 'before' ); } );
		add_action('admin_post_adc_inventory_map',array(InventoryWorkspacePage::class,'submit_mapping'));
		add_action( 'admin_post_adc_create_vehicle', array( self::class, 'create_vehicle' ) );
		add_action( 'admin_post_adc_transition_vehicle', array( self::class, 'transition_vehicle' ) );
		add_action( 'admin_post_adc_transfer_vehicle', array( self::class, 'transfer_vehicle' ) );
		add_action( 'admin_post_adc_move_vehicle_location', array( self::class, 'move_vehicle_location' ) );
		add_action( 'admin_post_adc_change_vehicle_vin', array( self::class, 'change_vehicle_vin' ) );
		add_action( 'admin_post_adc_update_lead_stage', array( self::class, 'update_lead_stage' ) );
		add_action( 'admin_post_adc_assign_lead', array( self::class, 'assign_lead' ) );
		add_action( 'admin_post_adc_release_lead_assignment', array( self::class, 'release_lead_assignment' ) );
		add_action( 'admin_post_adc_claim_lead', array( self::class, 'claim_lead' ) );
		add_action( 'admin_post_adc_record_first_contact', array( self::class, 'record_first_contact' ) );
		add_action( 'admin_post_adc_update_lead_priority', array( self::class, 'update_lead_priority' ) );
		add_action( 'admin_post_adc_add_activity', array( self::class, 'add_activity' ) );
		add_action( 'admin_post_adc_convert_customer_request', array( self::class, 'convert_customer_request' ) );
		add_action( 'admin_post_adc_update_customer_request', array( self::class, 'update_customer_request' ) );
		add_action( 'admin_post_adc_assign_customer_request', array( self::class, 'assign_customer_request' ) );
		add_action( 'admin_head', static function(): void {
			if ( 'adc-crm' !== ( $_GET['page'] ?? '' ) || empty( $_GET['adc_modal'] ) || ! absint( $_GET['lead_id'] ?? 0 ) ) { return; }
			echo '<style id="adc-crm-modal-critical">html,html body{background:#fff!important;margin-top:0!important;padding-top:0!important}html #wpadminbar,html #adminmenumain,html #adminmenuback,html #adminmenuwrap,html #wpfooter,html .adc-crm-back,html .adc-admin-header,html .update-nag,html .notice.update-nag{display:none!important}html #wpcontent{margin-inline-start:0!important;margin-left:0!important;padding-left:0!important}</style>';
		} );
	}

	public static function menu(): void {
		if ( current_user_can( 'adc_view_workspace' ) ) {
			add_menu_page( __( 'مساحة عمليات المعرض', 'auto-dealership-core' ), __( 'عمليات المعرض', 'auto-dealership-core' ), 'adc_view_workspace', 'adc-workspace', array( WorkspacePage::class, 'render' ), 'dashicons-car', 57 );
			add_submenu_page( 'adc-workspace', __( 'مساحة العمل', 'auto-dealership-core' ), __( 'مساحة العمل', 'auto-dealership-core' ), 'adc_view_workspace', 'adc-workspace', array( WorkspacePage::class, 'render' ) );
		}
		if ( current_user_can( 'adc_view_inventory' ) ) {
			add_submenu_page( 'adc-workspace', __( 'إدارة السيارات', 'auto-dealership-core' ), __( 'إدارة السيارات', 'auto-dealership-core' ), 'adc_view_inventory', 'adc-inventory', array( self::class, 'render' ) );
		}
		if ( current_user_can( 'adc_transfer_inventory' ) ) {
			add_submenu_page( 'adc-workspace', __( 'Branch Transfers', 'auto-dealership-core' ), __( 'Branch Transfers', 'auto-dealership-core' ), 'adc_transfer_inventory', 'adc-transfers', array( self::class, 'render_transfers' ) );
		}
		if ( LeadService::can_view_sales_opportunities() ) {
			$lead_capability = current_user_can( 'adc_view_sales_opportunities' ) ? 'adc_view_sales_opportunities' : 'manage_options';
			add_submenu_page( 'adc-workspace', __( 'CRM Leads', 'auto-dealership-core' ), __( 'CRM Leads', 'auto-dealership-core' ), $lead_capability, 'adc-crm', array( self::class, 'render_leads' ) );
		}
		if ( current_user_can( 'adc_view_customer_requests' ) || current_user_can( 'manage_options' ) ) {
			add_submenu_page( 'adc-workspace', __( 'Customer service requests', 'auto-dealership-core' ), __( 'Customer service requests', 'auto-dealership-core' ), current_user_can( 'adc_view_customer_requests' ) ? 'adc_view_customer_requests' : 'manage_options', 'adc-customer-requests', array( self::class, 'render_customer_requests' ) );
		}
		if ( current_user_can( 'adc_view_campaign_metrics' ) || current_user_can( 'manage_options' ) ) { add_submenu_page( 'adc-workspace', __( 'Marketing reports', 'auto-dealership-core' ), __( 'Marketing reports', 'auto-dealership-core' ), current_user_can( 'adc_view_campaign_metrics' ) ? 'adc_view_campaign_metrics' : 'manage_options', 'adc-marketing-reports', array( self::class, 'render_marketing_reports' ) ); }
	}

	public static function render(): void {
		if(empty($_GET['new'])&&empty($_GET['legacy'])){InventoryWorkspacePage::render();return;}
		$source=null;if(!empty($_GET['source_id'])){$source=\AutoDealership\Inventory\InventoryWorkspace::source(absint($_GET['source_id']));if(is_wp_error($source)||!$source['present']||$source['vehicle_id']||!current_user_can('adc_manage_inventory')){wp_die('Source unavailable','',array('response'=>403));}}
		ob_start();self::render_operational();$html=ob_get_clean();
		if($source){$html=str_replace('إضافة سيارة إلى المخزون','استكمال سيارة من أونكس',$html);$values=array('onyx_identifier'=>$source['source_identifier'],'brand'=>$source['brand'],'model'=>$source['model'],'trim'=>$source['trim_name'],'model_year'=>(string)$source['model_year'],'stock_number'=>'ONYX-'.$source['source_identifier'],'retail_price'=>\AutoDealership\Pricing\Money::decimal((int)$source['listed_price']),'branch_id'=>(string)$source['mapped_branch_id']);
			foreach($values as$name=>$value){if($name==='branch_id'){continue;}$html=preg_replace_callback('/(<input[^>]*name="'.preg_quote($name,'/').'"[^>]*)(>)/',static fn($match)=>$match[1].' value="'.esc_attr($value).'"'.(in_array($name,array('brand','model','trim','model_year','retail_price','onyx_identifier'),true)?' readonly':'').$match[2],$html,1);}
			echo $html;echo '<script>document.addEventListener("DOMContentLoaded",()=>{const action=document.querySelector("input[value=adc_create_vehicle]");if(!action)return;const form=action.form;const branch='.wp_json_encode($values['branch_id']).';if(branch!=="0"){form.elements.branch_id.value=branch;}form.elements.onyx_identifier.dispatchEvent(new Event("blur"));});</script>';
		}else{echo $html;}
	}
	private static function render_operational(): void {
		if ( ! current_user_can( 'adc_view_inventory' ) ) {
			wp_die( esc_html__( 'لا تملك صلاحية عرض المخزون.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$vehicle_page=VehicleService::page_for_current_user(max(1,absint($_GET['paged']??1)));$vehicles=is_wp_error($vehicle_page)?array():$vehicle_page['rows'];
		global $wpdb;
		$branches = array();
		$branches_error = false;
		if ( current_user_can( 'manage_options' ) ) {
			$branches = BranchService::public_list();
			$branches_error = (bool) $wpdb->last_error;
		}
		$own_branch = BranchScope::assigned_branch();
		$money_step = \AutoDealership\Core\CurrencySettings::input_step();
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>"><h1><?php echo esc_html('en'===\AutoDealership\Core\Localization::language()?'Operational records':'السجلات التشغيلية'); ?></h1>
			<?php self::notice(); ?><?php if ( $branches_error ) : ?><div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'تعذر تحميل قائمة الفروع؛ أُوقف نموذج إضافة السيارة حتى تتوفر بيانات صحيحة.', 'auto-dealership-core' ); ?></p></div><?php endif; ?><p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=adc-inventory')); ?>"><?php echo esc_html('en'===\AutoDealership\Core\Localization::language()?'Back to vehicle management':'العودة إلى إدارة السيارات'); ?></a></p>
			<?php if ( current_user_can( 'adc_manage_inventory' ) && ! $branches_error ) : ?><h2><?php esc_html_e( 'إضافة سيارة إلى المخزون', 'auto-dealership-core' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="card">
				<input type="hidden" name="action" value="adc_create_vehicle"><input type="hidden" name="adc_money_unit" value="<?php echo esc_attr( \AutoDealership\Core\CurrencySettings::base_code() ); ?>"><?php wp_nonce_field( 'adc_create_vehicle' ); ?>
				<p><label><?php echo esc_html__( 'VIN', 'auto-dealership-core' ); ?> <input name="vin" required minlength="17" maxlength="17"></label> <label><?php esc_html_e( 'رقم المخزون', 'auto-dealership-core' ); ?> <input name="stock_number" required></label></p>
				<p><label><?php echo esc_html( 'en' === \AutoDealership\Core\Localization::language() ? 'Onyx chassis identifier (optional)' : 'معرّف الهيكل المختصر في أونكس (اختياري)' ); ?> <input name="onyx_identifier" maxlength="32" autocomplete="off"></label></p><p data-vin-status role="status" aria-live="polite"></p><input type="hidden" name="onyx_stock_id" value=""><label data-onyx-link hidden><input type="checkbox" name="onyx_link_confirmed" value="1"><?php echo esc_html( 'en' === \AutoDealership\Core\Localization::language() ? 'Complete and link the existing Onyx vehicle' : 'استكمال بيانات السيارة الموجودة في أونكس وربطها' ); ?></label>
				<p><label><?php esc_html_e( 'الماركة', 'auto-dealership-core' ); ?> <input name="brand" required></label> <label><?php esc_html_e( 'الموديل', 'auto-dealership-core' ); ?> <input name="model" required></label> <label><?php esc_html_e( 'الفئة', 'auto-dealership-core' ); ?> <input name="trim"></label></p>
				<p><label><?php esc_html_e( 'السنة', 'auto-dealership-core' ); ?> <input name="model_year" type="number" min="1900" required></label> <label><?php esc_html_e( 'الحالة', 'auto-dealership-core' ); ?> <select name="condition"><option value="new"><?php echo esc_html__( 'جديدة', 'auto-dealership-core' ); ?></option><option value="used"><?php echo esc_html__( 'مستعملة', 'auto-dealership-core' ); ?></option></select></label> <label><?php printf( esc_html__( 'السعر (%s)', 'auto-dealership-core' ), esc_html( \AutoDealership\Core\CurrencySettings::ui_unit() ) ); ?> <input step="<?php echo esc_attr( $money_step ); ?>" name="retail_price" type="number" min="0.01" required></label>
				<?php if ( current_user_can( 'manage_options' ) ) : ?><label><?php esc_html_e( 'الفرع', 'auto-dealership-core' ); ?> <select name="branch_id" required><?php foreach ( $branches as $branch ) : ?><option value="<?php echo absint( $branch['id'] ); ?>"><?php echo esc_html( \AutoDealership\Content\StoredTranslations::text( 'branches', (int) $branch['id'], 'name', (string) $branch['name'] ) ); ?></option><?php endforeach; ?></select></label><?php else : ?><input type="hidden" name="branch_id" value="<?php echo absint( $own_branch ); ?>"><?php endif; ?></p>
				<?php submit_button( __( 'إضافة السيارة', 'auto-dealership-core' ), 'primary', 'submit', false ); ?>
			</form><?php endif; ?>
			<?php if(empty($_GET['new'])): ?><h2><?php esc_html_e( 'السيارات', 'auto-dealership-core' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'ID', 'auto-dealership-core' ); ?></th><th><?php echo esc_html__( 'VIN', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'المخزون', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'السيارة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'السنة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحالة', 'auto-dealership-core' ); ?></th><th><?php printf( esc_html__( 'السعر (%s)', 'auto-dealership-core' ), esc_html( \AutoDealership\Core\CurrencySettings::ui_unit() ) ); ?></th><th><?php esc_html_e( 'تغيير الحالة', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $vehicles as $vehicle ) : ?><tr><td><?php echo absint( $vehicle['id'] ); ?></td><td><code><?php echo esc_html( $vehicle['vin'] ); ?></code></td><td><?php echo esc_html( $vehicle['stock_number'] ); ?></td><td><?php echo esc_html( trim( \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'brand', (string) $vehicle['brand'] ) . ' ' . \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'model', (string) $vehicle['model'] ) . ' ' . \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'trim_name', (string) $vehicle['trim_name'] ) ) ); ?></td><td><?php echo absint( $vehicle['model_year'] ); ?></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string ) $vehicle['status'] ) ); ?></td><td><?php echo esc_html( \AutoDealership\Pricing\Money::display( $vehicle['retail_price'] ) ); ?></td><td><?php if ( current_user_can( 'adc_manage_inventory' ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_transition_vehicle"><input type="hidden" name="id" value="<?php echo absint( $vehicle['id'] ); ?>"><?php wp_nonce_field( 'adc_transition_vehicle_' . (int) $vehicle['id'] ); ?><select name="status"><option value="inspection"><?php echo esc_html__( 'inspection', 'auto-dealership-core' ); ?></option><option value="available"><?php echo esc_html__( 'available', 'auto-dealership-core' ); ?></option><option value="hold"><?php echo esc_html__( 'hold', 'auto-dealership-core' ); ?></option><option value="maintenance"><?php echo esc_html__( 'maintenance', 'auto-dealership-core' ); ?></option></select><input name="reason" placeholder="<?php esc_attr_e( 'سبب التغيير', 'auto-dealership-core' ); ?>" required><button class="button"><?php esc_html_e( 'حفظ', 'auto-dealership-core' ); ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
			<?php if ( ! $vehicles ) : ?><tr><td colspan="8"><?php InventoryListState::render($vehicle_page); ?></td></tr><?php endif; ?>
			</tbody></table><?php InventoryListState::pagination($vehicle_page,'adc-inventory');endif; ?>
		</div>
		<?php
	}

	public static function render_transfers(): void {
		if ( ! current_user_can( 'adc_transfer_inventory' ) ) {
			wp_die( esc_html__( 'You are not allowed to transfer inventory.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		$vehicle_page=VehicleService::page_for_current_user(max(1,absint($_GET['paged']??1)),'available');$vehicles=is_wp_error($vehicle_page)?array():$vehicle_page['rows'];
		global $wpdb;
		$branches = BranchService::public_list();
		$branches_error = (bool) $wpdb->last_error;
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>"><h1><?php echo esc_html( \AutoDealership\Core\ProductSetup::t( 'نقل المركبات بين الفروع', 'Vehicle transfers between branches' ) ); ?></h1><?php TransferPages::tabs( 'new' ); self::notice(); ?><?php if ( $branches_error ) : ?><div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'تعذر تحميل قائمة الفروع؛ أُوقف نموذج النقل حتى تتوفر بيانات صحيحة.', 'auto-dealership-core' ); ?></p></div><?php endif; ?>
			<p><?php esc_html_e( 'Submitting a request places the vehicle on transfer hold until the destination branch decision and receipt.', 'auto-dealership-core' ); ?></p>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'ID', 'auto-dealership-core' ); ?></th><th><?php echo esc_html__( 'VIN', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Vehicle', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Current status', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Destination branch', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $vehicles as $vehicle ) : ?><tr><td><?php echo absint( $vehicle['id'] ); ?></td><td><code><?php echo esc_html( $vehicle['vin'] ); ?></code></td><td><?php echo esc_html( \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'brand', (string) $vehicle['brand'] ) . ' ' . \AutoDealership\Content\StoredTranslations::text( 'vehicles', (int) $vehicle['id'], 'model', (string) $vehicle['model'] ) . ' (' . $vehicle['stock_number'] . ' )' ); ?></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string ) $vehicle['status'] ) ); ?></td><td><?php if ( $branches_error ) : ?><span class="description"><?php esc_html_e( 'تعذر تحميل قائمة الفروع؛ أعد المحاولة.', 'auto-dealership-core' ); ?></span><?php else : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_transfer_vehicle"><input type="hidden" name="id" value="<?php echo absint( $vehicle['id'] ); ?>"><?php wp_nonce_field( 'adc_transfer_vehicle_' . (int) $vehicle['id'] ); ?><select name="target_branch_id" required><option value=""><?php esc_html_e( 'Select branch', 'auto-dealership-core' ); ?></option><?php foreach ( $branches as $branch ) : if ( (int) $branch['id'] === (int) $vehicle['branch_id'] ) { continue; } ?><option value="<?php echo absint( $branch['id'] ); ?>"><?php echo esc_html( \AutoDealership\Content\StoredTranslations::text( 'branches', (int) $branch['id'], 'name', (string) $branch['name'] ) . ' — ' . \AutoDealership\Content\StoredTranslations::text( 'branches', (int) $branch['id'], 'city', (string) $branch['city'] ) ); ?></option><?php endforeach; ?></select><input name="reason" required maxlength="500" placeholder="<?php esc_attr_e( 'Transfer reason', 'auto-dealership-core' ); ?>"><button class="button button-primary"><?php esc_html_e( 'Transfer', 'auto-dealership-core' ); ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
			<?php if ( ! $vehicles ) : ?><tr><td colspan="5"><?php InventoryListState::render($vehicle_page,'available'); ?></td></tr><?php endif; ?></tbody></table><?php InventoryListState::pagination($vehicle_page,'adc-transfers','new'); ?>
		</div>
		<?php
	}

	public static function render_leads(): void {
		if ( ! LeadService::can_view_sales_opportunities() ) {
			wp_die( esc_html__( 'لا تملك صلاحية عرض الفرص.', 'auto-dealership-core' ), '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$filters = array( 'work_type'=>'sales_opportunity', 'search' => $_GET['s'] ?? '', 'stage' => $_GET['stage'] ?? '', 'priority'=>$_GET['priority'] ?? '', 'branch_id'=>absint( $_GET['branch_id'] ?? 0 ), 'source' => $_GET['source'] ?? '', 'intake_type' => $_GET['intake_type'] ?? '', 'utm_source' => $_GET['utm_source'] ?? '', 'campaign' => $_GET['campaign'] ?? '', 'platform' => $_GET['platform'] ?? '', 'created_by' => absint( $_GET['created_by'] ?? 0 ), 'overdue' => ! empty( $_GET['overdue'] ), 'from'=>$_GET['from'] ?? '', 'to'=>$_GET['to'] ?? '', 'archived'=>$_GET['archived'] ?? '' );
		if ( isset( $_GET['owner'] ) && '' !== (string) $_GET['owner'] ) { $filters['owner'] = absint( $_GET['owner'] ); }
		$branches = BranchService::public_list();
		$branch_list_error = (bool) $wpdb->last_error;
		$filter_branches = $branch_list_error ? array() : array_values( array_filter( $branches, static fn( $branch ) => BranchScope::allows( (int) $branch['id'] ) ) );
		$is_sales_employee = current_user_can( 'adc_manage_own_leads' ) && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' );
		$claim_queue = array();
		$queue_total = 0;
		$queue_page = max( 1, absint( $_GET['queue_page'] ?? 1 ) );
		$assignment_mode = LeadService::assignment_mode();
		// New unassigned leads stay visible to every sales rep in all modes; scoping hides other reps' leads from assignment onward.
		$board_filters = $is_sales_employee ? array_diff_key( $filters, array( 'owner'=>true ) ) : $filters;
		$board_total = LeadService::count_for_current_user( $board_filters );
		$board_page = max( 1, absint( $_GET['board_page'] ?? 1 ) );
		$board_per_page = 100;
		$board_pages = max( 1, (int) ceil( $board_total / $board_per_page ) );
		$board_page = min( $board_page, $board_pages );
		if ( $is_sales_employee ) {
			$queue_filters = $filters;
			unset( $queue_filters['owner'] );
			$queue_filters['stage'] = 'new';
			$queue_total = LeadService::count_for_current_user( $queue_filters );
			$queue_pages = max( 1, (int) ceil( $queue_total / 100 ) );
			$queue_page = min( $queue_page, $queue_pages );
			$claim_queue = array_values( array_filter( LeadService::list_for_current_user( $queue_page, 100, $queue_filters ), static fn( $lead ) => 0 === (int) $lead['owner_user_id'] ) );
			$filters['owner'] = get_current_user_id();
		}
		$current_page = max( 1, absint( $_GET['paged'] ?? 1 ) ); $per_page = 25;
		$total_leads = LeadService::count_for_current_user( $filters );
		$total_pages = max( 1, (int) ceil( $total_leads / $per_page ) );
		$current_page = min( $current_page, $total_pages );
		$leads = LeadService::list_for_current_user( $current_page, $per_page, $filters );
		$board_leads = LeadService::list_for_current_user( $board_page, $board_per_page, $board_filters );
		$summary = LeadService::pipeline_summary();
		if ( $is_sales_employee && 'manual' === LeadService::assignment_mode() ) {
			echo '<section class="card adc-lead-claim-queue"><h2>' . esc_html__( 'الفرص المتاحة للاستلام', 'auto-dealership-core' ) . ' (' . esc_html( number_format_i18n( $queue_total ) ) . '			)</h2><ul>';
			foreach ( $claim_queue as $claimable ) {
				if ( 'new' !== $claimable['stage'] || (int) $claimable['owner_user_id'] !== 0 ) { continue; }
				echo '<li><strong>' . esc_html( $claimable['full_name'] ) . '</strong> — <a href="tel:' . esc_attr( $claimable['mobile'] ) . '">' . esc_html( $claimable['mobile'] ) . '</a> — ' . esc_html( $claimable['created_at'] ) . ' — ' . esc_html( \AutoDealership\Core\Localization::label( (string) ( $claimable['priority'] ?? 'normal' ) ) );
				echo '<form class="adc-inline-action-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_claim_lead"><input type="hidden" name="lead_id" value="' . absint( $claimable['id'] ) . '">' . wp_nonce_field( 'adc_claim_lead_' . (int) $claimable['id'], '_wpnonce', true, false ) . '<button class="button button-primary">' . esc_html__( 'استلام الفرصة', 'auto-dealership-core' ) . '</button></form></li>';
			}
			if ( ! $claim_queue ) { echo '<li>' . esc_html__( 'لا توجد فرص متاحة في هذه الصفحة.', 'auto-dealership-core' ) . '</li>'; }
			echo '</ul>';
			if ( $queue_pages > 1 ) {
				echo '<nav class="tablenav" aria-label="' . esc_attr__( 'صفحات فرص الاستلام', 'auto-dealership-core' ) . '">';
				for ( $page_number = max( 1, $queue_page - 2 ); $page_number <= min( $queue_pages, $queue_page + 2 ); ++$page_number ) {
					$url = add_query_arg( array_merge( self::crm_filter_query_args(), array( 'page'=>'adc-crm', 'queue_page'=>$page_number ) ), admin_url( 'admin.php' ) );
					echo '<a class="button ' . ( $page_number === $queue_page ? 'button-primary' : '' ) . '" href="' . esc_url( $url ) . '">' . absint( $page_number ) . '</a> ';
				}
				echo '<span class="description">' . esc_html( sprintf( __( 'صفحة %1$d من %2$d', 'auto-dealership-core' ), $queue_page, $queue_pages ) ) . '</span></nav>';
			}
			echo '</section>';
		}
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>"><?php $in_modal = ! empty( $_GET['adc_modal'] ) && absint( $_GET['lead_id'] ?? 0 ); ?><?php if ( ! $in_modal ) : ?><h1><?php esc_html_e( 'فرص العملاء CRM', 'auto-dealership-core' ); ?></h1><?php endif; ?><?php self::notice(); ?><?php if ( $branch_list_error && ! $in_modal ) : ?><div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'تعذر تحميل قائمة الفروع؛ أُوقف مرشح الفرع ونماذج الإدخال التي تعتمد عليها.', 'auto-dealership-core' ); ?></p></div><?php endif; ?>
			<?php if ( ! $in_modal ) { self::render_marketing_intake_v3(); self::render_sales_intake(); } ?>
			<?php if ( ! $in_modal ) { self::render_marketing_filters(); } ?>
			<?php if ( ! $in_modal ) : ?>
			<?php if ( is_wp_error( $summary ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'تعذر تحميل مؤشرات CRM. أعد المحاولة لاحقًا.', 'auto-dealership-core' ); ?></p></div>
			<?php else : ?>
			<div class="adc-crm-summary"><div class="card"><strong><?php echo esc_html( number_format_i18n( $summary['total'] ) ); ?></strong><br><?php esc_html_e( 'إجمالي الفرص', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( number_format_i18n( $summary['new'] ) ); ?></strong><br><?php esc_html_e( 'فرص جديدة', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( number_format_i18n( $summary['overdue'] ) ); ?></strong><br><?php esc_html_e( 'متابعات متأخرة', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( number_format_i18n( $summary['unassigned'] ) ); ?></strong><br><?php esc_html_e( 'غير مسندة', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( \AutoDealership\Pricing\Money::display( $summary['month_sales_amount'] ) ); ?></strong><br><?php esc_html_e( 'مبيعات الشهر', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( number_format_i18n( $summary['conversion_percent'], 1 ) ); ?>%</strong><br><?php esc_html_e( 'نسبة التحويل', 'auto-dealership-core' ); ?></div><div class="card"><strong><?php echo esc_html( \AutoDealership\Pricing\Money::display( $summary['open_value'] ) ); ?></strong><br><?php esc_html_e( 'قيمة الفرص المفتوحة', 'auto-dealership-core' ); ?></div></div>
			<?php endif; ?>
			<?php
			self::render_crm_alerts();
			$goal_staff = current_user_can( 'adc_view_branch_leads' ) || current_user_can( 'manage_options' ) ? get_users( array( 'role' => 'dealership_sales', 'number' => 100, 'orderby' => 'display_name' ) ) : array( wp_get_current_user() );
			if ( $goal_staff ) :
				echo '<section class="card adc-crm-goals"><h2>' . esc_html__( 'الأهداف الشهرية', 'auto-dealership-core' ) . '</h2><div class="adc-crm-goals-list">';
				foreach ( $goal_staff as $goal_user ) { $goal = LeadService::monthly_goal_progress( (int) $goal_user->ID ); if ( $goal['goal'] < 1 && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { continue; } $label = esc_html( $goal_user->display_name ); $value = esc_html( \AutoDealership\Pricing\Money::display( $goal['achieved'] ) . ' / ' . \AutoDealership\Pricing\Money::display( $goal['goal'] ) ); echo '<div class="adc-crm-goal"><strong>' . $label . '</strong><progress class="adc-report-progress adc-report-progress--action" max="100" value="' . esc_attr( $goal['percent'] ) . '">' . esc_html( $goal['percent'] ) . '%</progress><small>' . $value . ' — ' . esc_html( number_format_i18n( $goal['percent'], 1 ) ) . '% (' . esc_html( number_format_i18n( $goal['won_count'] ) ) . ' ' . esc_html__( 'مبيعات', 'auto-dealership-core' ) . ')</small></div>'; }
				echo '</div></section>';
			endif;
			?>
						<?php
						$mode_labels = array(
							'manual' => array( __( 'استلام ذاتي', 'auto-dealership-core' ), __( 'يستلم موظف المبيعات الفرص الجديدة بسحبها إلى «مُسندة».', 'auto-dealership-core' ) ),
							'manager' => array( __( 'إسناد عبر مدير المبيعات', 'auto-dealership-core' ), __( 'يسند مدير المبيعات كل فرصة جديدة بسحبها إلى «مُسندة» واختيار الموظف، ولا يستلم الموظفون الفرص بأنفسهم.', 'auto-dealership-core' ) ),
							'round_robin' => array( __( 'توزيع آلي متوازن', 'auto-dealership-core' ), __( 'تُوزَّع الفرص الجديدة تلقائيًا على الموظف الأقل فرصًا اليوم.', 'auto-dealership-core' ) ),
						);
						$mode_cap = LeadService::daily_cap();
						?>
						<div class="notice notice-info inline adc-assignment-mode"><p><strong><?php esc_html_e( 'طريقة الإسناد الحالية:', 'auto-dealership-core' ); ?> <?php echo esc_html( $mode_labels[ $assignment_mode ][0] ); ?></strong> — <?php echo esc_html( $mode_labels[ $assignment_mode ][1] ); ?>
							<?php if ( $mode_cap > 0 ) : ?><br><?php echo esc_html( sprintf( __( 'الحد اليومي لكل موظف: %d فرصة جديدة.', 'auto-dealership-core' ), $mode_cap ) ); ?><?php if ( $is_sales_employee ) { echo ' ' . esc_html( sprintf( __( 'استلمت اليوم: %1$d من %2$d.', 'auto-dealership-core' ), LeadService::leads_received_today( get_current_user_id() ), $mode_cap ) ); } ?><?php endif; ?>
							<?php if ( current_user_can( 'manage_options' ) ) : ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=adc-settings&section=crm' ) ); ?>"><?php esc_html_e( 'تغيير الإعداد', 'auto-dealership-core' ); ?></a><?php endif; ?></p></div>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="tablenav top">
				<input type="hidden" name="page" value="adc-crm">
				<input type="hidden" name="campaign" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['campaign'] ?? '' ) ) ); ?>">
				<input type="hidden" name="platform" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['platform'] ?? '' ) ) ); ?>">
				<input type="hidden" name="created_by" value="<?php echo absint( $_GET['created_by'] ?? 0 ); ?>">
				<input type="search" name="s" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) ); ?>" placeholder="<?php esc_attr_e( 'بحث بالاسم أو الجوال أو البريد أو الرقم', 'auto-dealership-core' ); ?>">
				<select name="stage"><option value=""><?php esc_html_e( 'كل المراحل', 'auto-dealership-core' ); ?></option><?php foreach ( array( 'new','assigned','contacted','qualified','quotation','finance','negotiation','reserved','won','lost' ) as $filter_stage ) : ?><option value="<?php echo esc_attr( $filter_stage ); ?>" <?php selected( sanitize_key( $_GET['stage'] ?? '' ), $filter_stage ); ?>><?php echo esc_html( \AutoDealership\Core\Localization::label( $filter_stage ) ); ?></option><?php endforeach; ?></select>
				<select name="priority"><option value=""><?php esc_html_e( 'كل الأولويات', 'auto-dealership-core' ); ?></option><?php foreach ( array( 'urgent','high','normal','low' ) as $filter_priority ) : ?><option value="<?php echo esc_attr( $filter_priority ); ?>" <?php selected( sanitize_key( $_GET['priority'] ?? '' ), $filter_priority ); ?>><?php echo esc_html( \AutoDealership\Core\Localization::label( $filter_priority ) ); ?></option><?php endforeach; ?></select>
				<?php if ( current_user_can( 'adc_view_branch_leads' ) || current_user_can( 'adc_view_marketing_team_leads' ) || current_user_can( 'manage_options' ) ) : ?>
					<?php if ( ! $branch_list_error ) : ?><select name="branch_id"><option value="0"><?php esc_html_e( 'كل الفروع المسموحة', 'auto-dealership-core' ); ?></option><?php foreach ( $filter_branches as $filter_branch ) : ?><option value="<?php echo absint( $filter_branch['id'] ); ?>" <?php selected( absint( $_GET['branch_id'] ?? 0 ), (int) $filter_branch['id'] ); ?>><?php echo esc_html( $filter_branch['name'] ); ?></option><?php endforeach; ?></select><?php endif; ?>
					<select name="owner"><option value=""><?php esc_html_e( 'كل الموظفين', 'auto-dealership-core' ); ?></option><option value="0" <?php selected( isset( $_GET['owner'] ) && '0' === (string) $_GET['owner'] ); ?>><?php esc_html_e( 'غير مسندة', 'auto-dealership-core' ); ?></option><?php foreach ( self::sales_staff( absint( $_GET['branch_id'] ?? 0 ) ) as $filter_staff ) : ?><option value="<?php echo absint( $filter_staff->ID ); ?>" <?php selected( absint( $_GET['owner'] ?? 0 ), (int) $filter_staff->ID ); ?>><?php echo esc_html( $filter_staff->display_name ); ?></option><?php endforeach; ?></select>
				<?php endif; ?>
				<select name="source"><option value=""><?php esc_html_e( 'كل المصادر', 'auto-dealership-core' ); ?></option><?php foreach ( array( 'website','whatsapp','phone','walk_in','instagram','tiktok','snapchat','google','referral','campaign','other' ) as $filter_source ) : ?><option value="<?php echo esc_attr( $filter_source ); ?>" <?php selected( sanitize_key( $_GET['source'] ?? '' ), $filter_source ); ?>><?php echo esc_html( \AutoDealership\Core\Localization::label( $filter_source ) ); ?></option><?php endforeach; ?></select>
				<label><input type="checkbox" name="overdue" value="1" <?php checked( ! empty( $_GET['overdue'] ) ); ?>><?php esc_html_e( 'المتابعات المتأخرة', 'auto-dealership-core' ); ?></label>
				<button class="button"><?php esc_html_e( 'تصفية', 'auto-dealership-core' ); ?></button>
			</form>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="adc-crm">
				<?php foreach ( self::crm_filter_query_args() as $filter_key=>$filter_value ) : ?><input type="hidden" name="<?php echo esc_attr( $filter_key ); ?>" value="<?php echo esc_attr( $filter_value ); ?>"><?php endforeach; ?>
				<label for="adc-history-lead"><?php esc_html_e( 'سجل متابعة الفرصة', 'auto-dealership-core' ); ?></label>
				<select id="adc-history-lead" name="lead_id" required><option value=""><?php esc_html_e( 'اختر فرصة', 'auto-dealership-core' ); ?></option>
				<?php foreach ( $leads as $item ) : ?><option value="<?php echo absint( $item['id'] ); ?>" <?php selected( absint( $_GET['lead_id'] ?? 0 ), (int) $item['id'] ); ?>><?php echo esc_html( '#' . $item['id'] . ' — ' . $item['full_name'] ); ?></option><?php endforeach; ?>
				</select><button class="button"><?php esc_html_e( 'عرض السجل', 'auto-dealership-core' ); ?></button>
			</form>
			<?php endif; ?>
			<?php self::render_activity_history(); ?>
			<?php if ( ! absint( $_GET['lead_id'] ?? 0 ) && current_user_can( 'adc_export_crm_leads' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="card">
					<input type="hidden" name="action" value="adc_export_leads">
					<?php foreach ( self::crm_filter_query_args() as $filter_key => $filter_value ) : ?><input type="hidden" name="<?php echo esc_attr( $filter_key ); ?>" value="<?php echo esc_attr( $filter_value ); ?>"><?php endforeach; ?>
					<?php wp_nonce_field( 'adc_export_leads' ); ?>
					<label for="adc-crm-export-purpose"><?php esc_html_e( 'غرض تصدير بيانات CRM', 'auto-dealership-core' ); ?></label>
					<select id="adc-crm-export-purpose" name="purpose" required>
						<option value=""><?php esc_html_e( 'اختر الغرض', 'auto-dealership-core' ); ?></option>
						<?php foreach ( self::crm_export_purpose_options() as $purpose_code => $purpose_label ) : ?><option value="<?php echo esc_attr( $purpose_code ); ?>"><?php echo esc_html( $purpose_label ); ?></option><?php endforeach; ?>
					</select>
					<label for="adc-crm-export-reason"><?php esc_html_e( 'سبب تصدير بيانات CRM', 'auto-dealership-core' ); ?></label>
					<select id="adc-crm-export-reason" name="reason" required>
						<option value=""><?php esc_html_e( 'اختر السبب', 'auto-dealership-core' ); ?></option>
						<?php foreach ( self::crm_export_reason_options() as $reason_code => $reason_label ) : ?><option value="<?php echo esc_attr( $reason_code ); ?>"><?php echo esc_html( $reason_label ); ?></option><?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'تختلف أعمدة الملف حسب الغرض المختار. يُسجّل النظام فئتي الغرض والسبب فقط؛ لا تُدخل بيانات العملاء في وصف حر.', 'auto-dealership-core' ); ?></p>
					<button class="button"><?php esc_html_e( 'تصدير النتائج CSV', 'auto-dealership-core' ); ?></button>
				</form>
			<?php endif; ?>
			<?php if ( ! absint( $_GET['lead_id'] ?? 0 ) ) : ?>
				<section class="adc-crm-board" aria-label="<?php esc_attr_e( 'لوحة مراحل الفرص', 'auto-dealership-core' ); ?>">
					<p class="adc-crm-board-status" data-crm-board-status role="status" aria-live="polite"></p>
					<p class="adc-crm-board-help"><?php esc_html_e( 'اسحب البطاقة إلى مرحلة ظاهرة أو مرّر اللوحة أثناء السحب للوصول إلى المراحل البعيدة. ويمكن تحديد البطاقة والضغط على Space للنقل.', 'auto-dealership-core' ); ?></p>
					<?php
					$board_stage_counts = array_count_values( array_column( $board_leads, 'stage' ) );
					$can_move_leads = current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' );
					$now_timestamp = time();
					?>
					<div class="adc-crm-board-track">
					<?php foreach ( array( 'new', 'assigned', 'contacted', 'qualified', 'quotation', 'finance', 'negotiation', 'reserved', 'won', 'lost' ) as $board_stage ) : ?>
						<div class="adc-crm-board-column<?php echo in_array( $board_stage, array( 'won', 'lost' ), true ) ? ' is-collapsed' : ''; ?>" data-lead-stage="<?php echo esc_attr( $board_stage ); ?>" data-stage-tone="<?php echo esc_attr( $board_stage ); ?>"<?php echo in_array( $board_stage, array( 'won', 'lost' ), true ) ? ' data-collapsible="1"' : ''; ?>>
							<h2><span class="adc-crm-stage-name"><?php echo esc_html( \AutoDealership\Core\Localization::label( $board_stage ) ); ?></span><span class="adc-crm-stage-count" data-stage-count><?php echo esc_html( number_format_i18n( (int) ( $board_stage_counts[ $board_stage ] ?? 0 ) ) ); ?></span><?php if ( in_array( $board_stage, array( 'won', 'lost' ), true ) ) : ?><button type="button" class="button-link adc-crm-column-toggle" data-collapse-stage="<?php echo esc_attr( $board_stage ); ?>" aria-expanded="false"><?php esc_html_e( 'عرض', 'auto-dealership-core' ); ?></button><?php endif; ?></h2>
							<div class="adc-crm-board-empty"><?php esc_html_e( 'لا توجد فرص', 'auto-dealership-core' ); ?></div>
							<?php foreach ( $board_leads as $board_lead ) : ?>
								<?php if ( $board_stage !== $board_lead['stage'] ) { continue; } ?>
								<?php $allowed_stages = LeadService::allowed_stage_transitions( (string) $board_lead['stage'] ); ?>
								<?php $needs_first_contact = 'assigned' === $board_lead['stage'] && empty( $board_lead['first_contact_at'] ); ?>
								<?php // «تم التواصل» تبقى هدفًا للسحب؛ تفتح الواجهة نموذج أول تواصل بدل الانتقال المباشر. ?>
								<?php
								$lead_priority = sanitize_key( (string) ( $board_lead['priority'] ?? 'normal' ) );
								$created_timestamp = strtotime( (string) $board_lead['created_at'] . ' UTC' ) ?: 0;
								$is_fresh = 'new' === $board_lead['stage'] && $created_timestamp && ( $now_timestamp - $created_timestamp ) < DAY_IN_SECONDS;
								$is_overdue = ! empty( $board_lead['next_action_at'] ) && ! in_array( $board_lead['stage'], array( 'won', 'lost' ), true ) && ( strtotime( (string) $board_lead['next_action_at'] . ' UTC' ) ?: PHP_INT_MAX ) < $now_timestamp;
								$can_claim = 'new' === $board_lead['stage'] && 								0 === (int) $board_lead['owner_user_id'] && 'manual' === LeadService::assignment_mode() && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) && current_user_can( 'adc_manage_own_leads' );
								$can_assign = 'new' === $board_lead['stage'] && 0 === (int) $board_lead['owner_user_id'] && ! $can_claim && 'manager' === LeadService::assignment_mode() && ( current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) );
								// Outside manager mode an unassigned lead cannot be dragged to "assigned" except by self-claim.
								if ( 'new' === $board_lead['stage'] && 0 === (int) $board_lead['owner_user_id'] && ! $can_claim && ! $can_assign ) { $allowed_stages = array_values( array_diff( $allowed_stages, array( 'assigned' ) ) ); }
								$assign_staff = array();
								if ( $can_assign ) {
									foreach ( self::sales_staff( (int) $board_lead['branch_id'] ) as $staff_member ) { $assign_staff[] = array( 'id' => (int) $staff_member->ID, 'name' => $staff_member->display_name ); }
									if ( $assign_staff ) { $allowed_stages = array( 'assigned', 'lost' ); }
								}
								if ( $can_claim ) { $allowed_stages = array( 'assigned' ); }
								$can_drag = $can_claim || ( $can_move_leads && (bool) $allowed_stages );
								?>
				<article class="adc-crm-board-card<?php echo $is_fresh ? ' is-fresh' : ''; ?><?php echo $is_overdue ? ' is-overdue' : ''; ?>" tabindex="0" aria-grabbed="false" aria-keyshortcuts="Enter Space" draggable="<?php echo $can_drag ? 'true' : 'false'; ?>" data-lead-card data-lead-id="<?php echo absint( $board_lead['id'] ); ?>" data-revision="<?php echo absint( $board_lead['revision'] ?? LeadService::revision( (int) $board_lead['id'] ) ); ?>" data-stage="<?php echo esc_attr( $board_lead['stage'] ); ?>" data-branch-id="<?php echo absint( $board_lead['branch_id'] ); ?>" data-requested-vehicle-id="<?php echo absint( $board_lead['requested_vehicle_id'] ?? 0 ); ?>" data-actual-vehicle-id="<?php echo absint( $board_lead['actual_vehicle_id'] ?? 0 ); ?>" data-vehicles="<?php echo esc_attr( wp_json_encode( LeadService::inventory_options( (int) $board_lead['branch_id'] ) ) ); ?>" data-priority="<?php echo esc_attr( $lead_priority ); ?>" data-needs-contact="<?php echo $needs_first_contact ? '1' : '0'; ?>"<?php echo $assign_staff ? ' data-assign-staff="' . esc_attr( wp_json_encode( $assign_staff ) ) . '"' : ''; ?> data-allowed="<?php echo esc_attr( wp_json_encode( $allowed_stages ) ); ?>">
									<header class="adc-crm-card-head"><strong><?php echo esc_html( $board_lead['full_name'] ); ?></strong><span class="adc-crm-card-id">#<?php echo absint( $board_lead['id'] ); ?></span></header>
									<div class="adc-crm-card-badges">
										<?php if ( $is_fresh ) : ?><span class="adc-crm-badge adc-crm-badge-fresh"><?php esc_html_e( 'جديدة', 'auto-dealership-core' ); ?></span><?php endif; ?>
										<span class="adc-crm-badge adc-crm-badge-priority"><?php echo esc_html( \AutoDealership\Core\Localization::label( $lead_priority ) ); ?></span>
										<?php if ( $is_overdue ) : ?><span class="adc-crm-badge adc-crm-badge-overdue"><?php esc_html_e( 'متابعة متأخرة', 'auto-dealership-core' ); ?></span><?php endif; ?>
										<?php if ( 0 === (int) $board_lead['owner_user_id'] ) : ?><span class="adc-crm-badge adc-crm-badge-unassigned"><?php esc_html_e( 'غير مسندة', 'auto-dealership-core' ); ?></span><?php endif; ?>
										<?php if ( ! empty( $board_lead['closure_reason_code'] ) ) : ?><span class="adc-crm-badge adc-crm-badge-closure"><?php echo esc_html( 'won' === $board_lead['closure_reason_code'] ? \AutoDealership\Core\Localization::label( 'won' ) : ( LeadService::closure_reason_options()[ $board_lead['closure_reason_code'] ] ?? \AutoDealership\Core\Localization::label( 'lost' ) ) ); ?></span><?php endif; ?>
									</div>
									<?php if ( ! empty( $board_lead['source'] ) ) : ?><span class="adc-crm-card-meta"><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $board_lead['source'] ) ); ?></span><?php endif; ?>
					<?php if ( ! empty( $board_lead['requested_vehicle_label'] ) ) : ?><span class="adc-crm-card-meta">🚗 <?php echo esc_html( $board_lead['requested_vehicle_label'] ); ?></span><?php elseif ( ! empty( $board_lead['actual_vehicle_id'] ) ) : ?><span class="adc-crm-card-meta">🚗 <?php echo esc_html( sprintf( __( 'السيارة المباعة #%d', 'auto-dealership-core' ), (int) $board_lead['actual_vehicle_id'] ) ); ?></span><?php endif; ?>
									<?php if ( $created_timestamp ) : ?><span class="adc-crm-card-meta"><?php echo esc_html( sprintf( __( 'منذ %s', 'auto-dealership-core' ), human_time_diff( $created_timestamp, $now_timestamp ) ) ); ?></span><?php endif; ?>
									<?php if ( 'new' === $board_lead['stage'] && 0 === (int) $board_lead['owner_user_id'] && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) ) : ?>
										<a href="tel:<?php echo esc_attr( $board_lead['mobile'] ); ?>"><?php echo esc_html( $board_lead['mobile'] ); ?></a>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_claim_lead"><input type="hidden" name="lead_id" value="<?php echo absint( $board_lead['id'] ); ?>"><?php wp_nonce_field( 'adc_claim_lead_' . (int) $board_lead['id'] ); ?><button class="button button-primary"><?php esc_html_e( 'استلام الفرصة', 'auto-dealership-core' ); ?></button></form>
									<?php else : ?>
										<a data-lead-details href="<?php echo esc_url( add_query_arg( array_merge( self::crm_filter_query_args(), array( 'page'=>'adc-crm','lead_id'=>(int) $board_lead['id'] ) ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'التفاصيل', 'auto-dealership-core' ); ?></a>
									<?php endif; ?>
									<?php if ( $can_drag ) : ?><span class="adc-crm-drag-hint" aria-hidden="true">⠿ <?php esc_html_e( 'اسحب البطاقة إلى المرحلة المناسبة', 'auto-dealership-core' ); ?></span><?php endif; ?>
								</article>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
					</div>
				</section>
				<?php if ( $board_pages > 1 ) : ?><nav class="tablenav" aria-label="<?php esc_attr_e( 'صفحات لوحة المراحل', 'auto-dealership-core' ); ?>"><?php for ( $page_number = max( 1, $board_page - 2 ); $page_number <= min( $board_pages, $board_page + 2 ); ++$page_number ) : $board_url = add_query_arg( array_merge( self::crm_filter_query_args(), array( 'page'=>'adc-crm', 'board_page'=>$page_number ) ), admin_url( 'admin.php' ) ); ?><a class="button <?php echo $page_number === $board_page ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $board_url ); ?>"><?php echo absint( $page_number ); ?></a> <?php endfor; ?><span class="description"><?php echo esc_html( sprintf( __( 'عرض %1$d–%2$d من %3$d فرصة في اللوحة', 'auto-dealership-core' ), ( ( $board_page - 1 ) * $board_per_page ) + 1, min( $board_page * $board_per_page, $board_total ), $board_total ) ); ?></span></nav><?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $_GET['owner'] ) ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'تصفية حسب المسؤول رقم %d', 'auto-dealership-core' ), absint( $_GET['owner'] ) ) ); ?></p><?php endif; ?>
			<?php if ( absint( $_GET['lead_id'] ?? 0 ) ) : ?><p class="adc-crm-back"><a class="button" href="<?php echo esc_url( remove_query_arg( array( 'lead_id', 'activity_page' ) ) ); ?>"><?php esc_html_e( 'العودة إلى قائمة الفرص', 'auto-dealership-core' ); ?></a></p></div><?php return; endif; ?>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'ID', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'العميل', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الجوال', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'البريد', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'المصدر', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'المرحلة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'تحديث', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'إضافة نشاط', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $leads as $lead ) : ?><tr><td><?php echo absint( $lead['id'] ); ?></td><td><?php if ( current_user_can( 'adc_view_own_leads' ) || current_user_can( 'adc_view_branch_leads' ) || current_user_can( 'adc_view_finance' ) ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page'=>'adc-customer-workspace', 'customer_id'=>(int) $lead['customer_id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $lead['full_name'] ); ?></a><?php else : echo esc_html( $lead['full_name'] ); endif; ?></td><td><?php echo esc_html( $lead['mobile'] ); ?></td><td><?php echo esc_html( $lead['email'] ); ?></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $lead['source'] ) ); ?></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $lead['stage'] ) ); ?><?php if ( current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) || ( current_user_can( 'adc_assign_marketing_leads' ) && ( (int) $lead['created_by'] > 0 || current_user_can( 'adc_view_marketing_team_leads' ) ) ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_assign_lead"><input type="hidden" name="lead_id" value="<?php echo absint( $lead['id'] ); ?>"><?php wp_nonce_field( 'adc_assign_lead_' . (int) $lead['id'] ); ?><select name="staff_id" aria-label="<?php esc_attr_e( 'إسناد إلى', 'auto-dealership-core' ); ?>" required><option value="0"><?php esc_html_e( 'إسناد إلى...', 'auto-dealership-core' ); ?></option><?php foreach ( self::sales_staff( (int) $lead['branch_id'] ) as $staff ) : ?><option value="<?php echo absint( $staff->ID ); ?>" <?php selected( (int) $lead['owner_user_id'], (int) $staff->ID ); ?>><?php echo esc_html( $staff->display_name ); ?></option><?php endforeach; ?></select><button class="button"><?php esc_html_e( 'إسناد', 'auto-dealership-core' ); ?></button></form><?php endif; ?></td><td><?php if ( current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_update_lead_stage"><input type="hidden" name="lead_id" value="<?php echo absint( $lead['id'] ); ?>"><?php wp_nonce_field( 'adc_update_lead_stage_' . (int) $lead['id'] ); ?><select name="stage" aria-label="<?php esc_attr_e( 'المرحلة', 'auto-dealership-core' ); ?>"><?php foreach ( array( 'contacted', 'qualified', 'quotation', 'finance', 'negotiation', 'reserved' ) as $stage ) : ?><option value="<?php echo esc_attr( $stage ); ?>"><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $stage ) ); ?></option><?php endforeach; ?></select><input name="reason" aria-label="<?php esc_attr_e( 'سبب التحديث', 'auto-dealership-core' ); ?>" placeholder="<?php esc_attr_e( 'سبب التحديث (اختياري)', 'auto-dealership-core' ); ?>"><button class="button"><?php esc_html_e( 'تحديث', 'auto-dealership-core' ); ?></button></form><?php endif; ?> <a class="button-link" href="<?php echo esc_url( add_query_arg( array( 'page'=>'adc-crm', 'lead_id'=>(int) $lead['id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'التفاصيل والإغلاق', 'auto-dealership-core' ); ?></a></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_add_activity"><input type="hidden" name="lead_id" value="<?php echo absint( $lead['id'] ); ?>"><?php wp_nonce_field( 'adc_add_activity_' . (int) $lead['id'] ); ?><select name="type" aria-label="<?php esc_attr_e( 'نوع النشاط', 'auto-dealership-core' ); ?>"><option value="call"><?php echo esc_html__( 'call', 'auto-dealership-core' ); ?></option><option value="whatsapp"><?php echo esc_html__( 'WhatsApp', 'auto-dealership-core' ); ?></option><option value="meeting"><?php echo esc_html__( 'meeting', 'auto-dealership-core' ); ?></option><option value="follow_up"><?php echo esc_html__( 'follow-up', 'auto-dealership-core' ); ?></option><option value="note"><?php echo esc_html__( 'note', 'auto-dealership-core' ); ?></option></select><input name="notes" aria-label="<?php esc_attr_e( 'ملاحظات النشاط', 'auto-dealership-core' ); ?>" required><label><?php echo esc_html__( 'Follow-up (site time)', 'auto-dealership-core' ); ?> <input name="next_action_at" type="datetime-local"></label><button class="button"><?php esc_html_e( 'إضافة', 'auto-dealership-core' ); ?></button></form></td></tr><?php endforeach; ?>
			<?php if ( ! $leads ) : ?><tr><td colspan="8"><?php esc_html_e( 'لا توجد فرص في نطاق صلاحيتك.', 'auto-dealership-core' ); ?></td></tr><?php endif; ?>
			</tbody></table>
			<?php if ( $total_pages > 1 ) : ?><nav class="tablenav" aria-label="<?php esc_attr_e( 'صفحات فرص العملاء', 'auto-dealership-core' ); ?>"><span class="displaying-num"><?php echo esc_html( sprintf( _n( '%s فرصة', '%s فرص', $total_leads, 'auto-dealership-core' ), number_format_i18n( $total_leads ) ) ); ?></span><?php for ( $page_number = max( 1, $current_page - 2 ); $page_number <= min( $total_pages, $current_page + 2 ); ++$page_number ) : $page_url = add_query_arg( array_merge( self::crm_filter_query_args(), array( 'page'=>'adc-crm', 'paged'=>$page_number ) ), admin_url( 'admin.php' ) ); ?><a class="button <?php echo $page_number === $current_page ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $page_url ); ?>"><?php echo absint( $page_number ); ?></a> <?php endfor; ?></nav><?php endif; ?>
		</div>
		<?php
	}

	/** Dedicated service queue; general requests never enter the vehicle CRM board. */
	public static function render_customer_requests(): void {
		if ( ! LeadService::can_view_customer_requests() ) { wp_die( esc_html__( 'لا تملك صلاحية عرض طلبات خدمة العملاء.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		global $wpdb;
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page = 25;
		$filters = array( 'service_status'=>sanitize_key( (string) ( $_GET['status'] ?? '' ) ), 'search'=>sanitize_text_field( (string) ( $_GET['s'] ?? '' ) ) );
		$total = LeadService::count_customer_requests( $filters );
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$page = min( $page, $total_pages );
		$requests = LeadService::list_customer_requests( $page, $per_page, $filters );
		$statuses = LeadService::service_statuses();
		$vehicles = array();
		$branches = BranchService::public_list();
		$branches_error = (bool) $wpdb->last_error;
		if ( ! $branches_error ) {
			foreach ( $branches as $branch ) {
				if ( ! BranchScope::allows( (int) $branch['id'] ) && ! current_user_can( 'manage_options' ) ) { continue; }
				foreach ( LeadService::public_inventory_options( (int) $branch['id'] ) as $vehicle ) {
					$vehicle['public_post_id'] = absint( $vehicle['public_post_id'] ?? $vehicle['id'] ?? 0 );
					$vehicle['id'] = absint( $vehicle['id'] ?? 0 );
					$vehicles[] = $vehicle;
				}
			}
		}
		$vehicle_options = '<option value="">' . esc_html__( 'اختر سيارة لتحويل الطلب', 'auto-dealership-core' ) . '</option>';
		foreach ( $vehicles as $vehicle ) { $vehicle_options .= '<option value="' . absint( $vehicle['public_post_id'] ) . '">' . esc_html( trim( $vehicle['stock_number'] . ' — ' . $vehicle['brand'] . ' ' . $vehicle['model'] . ' (' . $vehicle['model_year'] . ')' ) ) . '</option>'; }
		$vehicle_options = '<option value="">' . esc_html__( 'اختر السيارة والمخزون المحدد', 'auto-dealership-core' ) . '</option>';
		foreach ( $vehicles as $vehicle ) {
			$vehicle_label = trim( implode( ' - ', array_filter( array( (string) ( $vehicle['stock_number'] ?? '' ), trim( (string) ( $vehicle['brand'] ?? '' ) . ' ' . (string) ( $vehicle['model'] ?? '' ) ), (string) ( $vehicle['trim_name'] ?? '' ), (string) ( $vehicle['exterior_color'] ?? '' ), (string) ( $vehicle['model_year'] ?? '' ) ) ) ) );
			$vehicle_options .= '<option value="' . absint( $vehicle['public_post_id'] ) . '" data-vehicle-id="' . absint( $vehicle['id'] ) . '">' . esc_html( $vehicle_label ) . '</option>';
		}
		?>
		<div class="wrap" dir="<?php echo 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl'; ?>">
			<h1><?php esc_html_e( 'طلبات خدمة العملاء', 'auto-dealership-core' ); ?></h1>
			<p class="description"><?php esc_html_e( 'هذه الطلبات عامة ولا تظهر في CRM. عند تحديد سيارة، أنشئ منها فرصة بيع مرتبطة مع الاحتفاظ بسجل الطلب الأصلي.', 'auto-dealership-core' ); ?></p>
			<?php self::notice(); ?>
			<?php if ( $branches_error ) : ?><div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'تعذر تحميل قائمة الفروع؛ أُوقف تحويل الطلبات إلى فرص بيع حتى تتوفر بيانات صحيحة. ما زال بإمكانك متابعة الطلبات وتحديث حالتها.', 'auto-dealership-core' ); ?></p></div><?php endif; ?>
			<form method="get" class="tablenav"><input type="hidden" name="page" value="adc-customer-requests"><input type="search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'بحث بالاسم أو الجوال أو الرقم', 'auto-dealership-core' ); ?>"><select name="status"><option value=""><?php esc_html_e( 'كل الحالات', 'auto-dealership-core' ); ?></option><?php foreach ( $statuses as $key=>$label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['service_status'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select><button class="button"><?php esc_html_e( 'تصفية', 'auto-dealership-core' ); ?></button></form>
			<table class="widefat striped"><thead><tr><th>ID</th><th><?php esc_html_e( 'العميل', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'النوع والمصدر', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'الحالة', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'تحويل إلى فرصة بيع', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $requests as $request ) : ?><tr><td><?php echo absint( $request['id'] ); ?><br><small><?php echo esc_html( $request['created_at'] ); ?></small></td><td><strong><?php echo esc_html( $request['full_name'] ); ?></strong><br><a href="tel:<?php echo esc_attr( $request['mobile'] ); ?>"><?php echo esc_html( $request['mobile'] ); ?></a><?php if ( ! empty( $request['email'] ) ) : ?><br><?php echo esc_html( $request['email'] ); ?><?php endif; ?></td><td><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $request['intake_type'] ) ); ?><br><small><?php echo esc_html( \AutoDealership\Core\Localization::label( (string) $request['source'] ) ); ?></small></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_update_customer_request"><input type="hidden" name="request_id" value="<?php echo absint( $request['id'] ); ?>"><?php wp_nonce_field( 'adc_update_customer_request_' . (int) $request['id'] ); ?><select name="status" aria-label="<?php esc_attr_e( 'حالة الطلب', 'auto-dealership-core' ); ?>"><?php foreach ( $statuses as $key=>$label ) : if ( 'converted' === $key ) { continue; } ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( (string) $request['service_status'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select><input name="notes" placeholder="<?php esc_attr_e( 'ملاحظة اختيارية', 'auto-dealership-core' ); ?>"><button class="button"><?php esc_html_e( 'حفظ', 'auto-dealership-core' ); ?></button></form><?php if ( current_user_can( 'adc_manage_customer_requests' ) || current_user_can( 'manage_options' ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_assign_customer_request"><input type="hidden" name="request_id" value="<?php echo absint( $request['id'] ); ?>"><?php wp_nonce_field( 'adc_assign_customer_request_' . (int) $request['id'] ); ?><select name="staff_id" aria-label="<?php esc_attr_e( 'موظف خدمة العملاء', 'auto-dealership-core' ); ?>"><option value=""><?php esc_html_e( 'إسناد إلى موظف', 'auto-dealership-core' ); ?></option><?php foreach ( self::customer_service_staff( (int) $request['branch_id'] ) as $service_staff ) : ?><option value="<?php echo absint( $service_staff->ID ); ?>" <?php selected( (int) ( $request['owner_user_id'] ?? 0 ), (int) $service_staff->ID ); ?>><?php echo esc_html( $service_staff->display_name ); ?></option><?php endforeach; ?></select><input name="reason" placeholder="<?php esc_attr_e( 'سبب الإسناد أو إعادة الإسناد', 'auto-dealership-core' ); ?>"><button class="button"><?php esc_html_e( 'إسناد', 'auto-dealership-core' ); ?></button></form><?php endif; ?></td><td><?php if ( (int) $request['converted_opportunity_id'] > 0 ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=adc-crm&lead_id=' . (int) $request['converted_opportunity_id'] ) ); ?>"><?php echo esc_html( sprintf( __( 'فتح الفرصة #%d', 'auto-dealership-core' ), (int) $request['converted_opportunity_id'] ) ); ?></a><?php elseif ( $branches_error ) : ?><span class="description"><?php esc_html_e( 'تعذر تحميل بيانات الفروع؛ لا يمكن تحويل الطلب الآن.', 'auto-dealership-core' ); ?></span><?php elseif ( current_user_can( 'adc_convert_customer_requests' ) || current_user_can( 'manage_options' ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="adc_convert_customer_request"><input type="hidden" name="request_id" value="<?php echo absint( $request['id'] ); ?>"><?php wp_nonce_field( 'adc_convert_customer_request_' . (int) $request['id'] ); ?><select name="car_id" required><?php echo $vehicle_options; ?></select><input name="notes" placeholder="<?php esc_attr_e( 'سبب أو ملاحظة التحويل', 'auto-dealership-core' ); ?>"><button class="button button-primary"><?php esc_html_e( 'إنشاء فرصة بيع', 'auto-dealership-core' ); ?></button></form><?php else : ?><span class="description"><?php esc_html_e( 'بانتظار تحديد السيارة', 'auto-dealership-core' ); ?></span><?php endif; ?></td></tr><?php endforeach; ?>
			<?php if ( ! $requests ) : ?><tr><td colspan="5"><?php esc_html_e( 'لا توجد طلبات خدمة عملاء ضمن نطاقك.', 'auto-dealership-core' ); ?></td></tr><?php endif; ?></tbody></table>
			<?php if ( $total_pages > 1 ) : ?><p class="tablenav"><?php for ( $number = 1; $number <= $total_pages; ++$number ) : ?><a class="button <?php echo $number === $page ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page'=>'adc-customer-requests', 'paged'=>$number, 'status'=>$filters['service_status'], 's'=>$filters['search'] ), admin_url( 'admin.php' ) ) ); ?>"><?php echo absint( $number ); ?></a> <?php endfor; ?></p><?php endif; ?>
		<script>
		(function () {
			function bindVehicleSelection(form) {
				var select = form.querySelector('select[name="car_id"]');
				if (!select) { return; }
				var hidden = form.querySelector('input[name="vehicle_id"]');
				if (!hidden) {
					hidden = document.createElement('input');
					hidden.type = 'hidden';
					hidden.name = 'vehicle_id';
					form.appendChild(hidden);
				}
				var sync = function () {
					var option = select.options[select.selectedIndex];
					hidden.value = option ? (option.getAttribute('data-vehicle-id') || '') : '';
				};
				select.addEventListener('change', sync);
				sync();
			}
			document.querySelectorAll('form input[name="action"][value="adc_convert_customer_request"]').forEach(function (action) {
				var form = action.closest('form');
				if (form) { bindVehicleSelection(form); }
			});
		}());
		</script>
		</div>
		<?php
	}

	public static function render_area_reports(): void {
		if ( ! current_user_can( 'adc_view_reports' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية عرض التقارير.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		$can_open_crm = LeadService::can_view_current_user();
		$summary = LeadService::pipeline_summary(); $dir = 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl';
		echo '<div class="wrap" dir="' . esc_attr( $dir ) . '"><h1>' . esc_html__( 'النظرة العامة للتقارير', 'auto-dealership-core' ) . '</h1><p>' . esc_html__( 'ملخص سريع لأداء CRM الحالي. استخدم التقارير التفصيلية للتحليل حسب الموظف والفرع والمصدر.', 'auto-dealership-core' ) . '</p>';
		if ( ! $can_open_crm ) { echo '<div class="notice notice-info"><p>' . esc_html__( 'حسابك مخصص للتقارير المجمعة فقط؛ لا تظهر لك بيانات العملاء أو لوحة تشغيل الفرص.', 'auto-dealership-core' ) . '</p></div>'; }
		\AutoDealership\Admin\ReportView::print_button();
		if ( is_wp_error( $summary ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'تعذر تحميل مؤشرات CRM. أعد المحاولة لاحقًا.', 'auto-dealership-core' ) . '</p></div><section class="card"><h2>' . esc_html__( 'الوصول السريع', 'auto-dealership-core' ) . '</h2><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=adc-crm-reports' ) ) . '">' . esc_html__( 'فتح تقارير CRM التفصيلية', 'auto-dealership-core' ) . '</a>' . ( $can_open_crm ? ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=adc-crm' ) ) . '">' . esc_html__( 'فتح لوحة الفرص', 'auto-dealership-core' ) . '</a>' : '' ) . '</p></section></div>';
			return;
		}
		echo '<div class="adc-crm-summary">';
		foreach ( array( 'total'=>'إجمالي الفرص', 'new'=>'فرص جديدة', 'overdue'=>'متابعات متأخرة', 'unassigned'=>'غير مسندة', 'month_sales_amount'=>'مبيعات الشهر', 'conversion_percent'=>'نسبة التحويل', 'open_value'=>'قيمة الفرص المفتوحة' ) as $key => $label ) { $value = in_array( $key, array( 'month_sales_amount', 'open_value' ), true ) ? \AutoDealership\Pricing\Money::display( $summary[$key] ) : ( 'conversion_percent' === $key ? number_format_i18n( $summary[$key], 1 ) . '%' : number_format_i18n( $summary[$key] ) ); echo '<div class="card"><strong>' . esc_html( $value ) . '</strong><br>' . esc_html__( $label, 'auto-dealership-core' ) . '</div>'; }
		echo '</div>';
		$overview_rows = array();
		foreach ( array( 'total', 'new', 'overdue', 'unassigned' ) as $key ) {
			$overview_rows[] = array( 'label' => (string) $key, 'value' => (int) ( $summary[ $key ] ?? 0 ) );
		}
		\AutoDealership\Admin\ReportView::bar_chart( __( 'مؤشرات CRM الأساسية', 'auto-dealership-core' ), $overview_rows );
		echo '<section class="card"><h2>' . esc_html__( 'الوصول السريع', 'auto-dealership-core' ) . '</h2><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=adc-crm-reports' ) ) . '">' . esc_html__( 'فتح تقارير CRM التفصيلية', 'auto-dealership-core' ) . '</a>' . ( $can_open_crm ? ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=adc-crm' ) ) . '">' . esc_html__( 'فتح لوحة الفرص', 'auto-dealership-core' ) . '</a>' : '' ) . '</p></section></div>';
	}

	private static function crm_filter_query_args(): array {
		$args = array();
		foreach ( array( 's'=>'text', 'stage'=>'key', 'priority'=>'key', 'source'=>'key', 'intake_type'=>'key', 'utm_source'=>'text', 'campaign'=>'text', 'platform'=>'text' ) as $key=>$type ) {
			if ( ! isset( $_GET[$key] ) || ! is_scalar( $_GET[$key] ) ) { continue; }
			$value = wp_unslash( (string) $_GET[$key] );
			$args[$key] = 'key' === $type ? sanitize_key( $value ) : sanitize_text_field( $value );
		}
		foreach ( array( 'branch_id', 'created_by' ) as $key ) {
			if ( isset( $_GET[$key] ) && is_scalar( $_GET[$key] ) ) { $args[$key] = absint( $_GET[$key] ); }
		}
		foreach ( array( 'from', 'to' ) as $key ) { if ( isset( $_GET[$key] ) && is_scalar( $_GET[$key] ) ) { $args[$key] = sanitize_text_field( (string) wp_unslash( $_GET[$key] ) ); } }
		if ( isset( $_GET['archived'] ) && is_scalar( $_GET['archived'] ) ) { $args['archived'] = sanitize_key( (string) $_GET['archived'] ); }
		if ( isset( $_GET['owner'] ) && is_scalar( $_GET['owner'] ) && '' !== (string) $_GET['owner'] ) { $args['owner'] = absint( $_GET['owner'] ); }
		if ( ! empty( $_GET['overdue'] ) ) { $args['overdue'] = 1; }
		foreach ( array( 'paged', 'queue_page', 'board_page' ) as $key ) {
			if ( isset( $_GET[$key] ) && is_scalar( $_GET[$key] ) ) { $args[$key] = max( 1, absint( $_GET[$key] ) ); }
		}
		return $args;
	}

	private static function render_crm_alerts(): void {
		$alerts = \AutoDealership\Operations\FollowUpNotifications::inbox();
		if ( ! $alerts ) { return; }
		echo '<section class="notice notice-warning adc-crm-alerts"><h2 class="adc-crm-alerts-title">' . esc_html__( 'تنبيهات CRM', 'auto-dealership-core' ) . '</h2><ul>';
		foreach ( array_slice( $alerts, 0, 10 ) as $alert ) {
			$label = \AutoDealership\Operations\FollowUpNotifications::label( (string) $alert['source_type'] );
			echo '<li><a href="' . esc_url( \AutoDealership\Operations\FollowUpNotifications::url( $alert ) ) . '">' . esc_html( $label . ' #' . (int) $alert['source_id'] ) . '</a> — ' . esc_html( wp_date( 'Y-m-d H:i', strtotime( $alert['due_at'] . ' UTC' ) ) ) . ( (int) $alert['level'] ? ' — ' . esc_html__( 'تصعيد للمدير', 'auto-dealership-core' ) : '' ) . '</li>';
		}
		echo '</ul><p class="adc-crm-alerts-action"><a href="' . esc_url( admin_url( 'admin.php?page=adc-follow-ups' ) ) . '">' . esc_html__( 'فتح صندوق التنبيهات والإقرار', 'auto-dealership-core' ) . '</a></p></section>';
	}

	private static function render_marketing_intake_v3(): void {
		if ( ! current_user_can( 'adc_create_marketing_leads' ) ) { return; }
		global $wpdb;
		$branches = BranchService::public_list();
		if ( $wpdb->last_error ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__( 'تعذر تحميل قائمة الفروع؛ أُوقف نموذج التسويق حتى تتوفر بيانات صحيحة.', 'auto-dealership-core' ) . '</p></div>';
			return;
		}
		$marketing_vehicle_options = '<option value="">' . esc_html__( 'اختر السيارة المرتبطة بالفرصة', 'auto-dealership-core' ) . '</option>';
		foreach ( $branches as $marketing_branch ) {
			if ( ! BranchScope::allows( (int) $marketing_branch['id'] ) ) { continue; }
			foreach ( LeadService::inventory_options( (int) $marketing_branch['id'] ) as $marketing_vehicle ) {
				$marketing_vehicle_options .= '<option value="' . absint( $marketing_vehicle['id'] ) . '" data-branch="' . absint( $marketing_branch['id'] ) . '">' . esc_html( $marketing_vehicle['stock_number'] . ' — ' . $marketing_vehicle['brand'] . ' ' . $marketing_vehicle['model'] . ' (' . $marketing_vehicle['model_year'] . ')' ) . '</option>';
			}
		}
		echo '<details class="card adc-marketing-intake-v2"><summary>' . esc_html__( 'إضافة فرصة من فريق التسويق', 'auto-dealership-core' ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_create_marketing_lead"><input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( 'adc_create_marketing_lead' );
		echo '<p><label>' . esc_html__( 'اسم العميل', 'auto-dealership-core' ) . ' <input name="name" required></label> <label>' . esc_html__( 'الجوال', 'auto-dealership-core' ) . ' <input name="mobile" required></label> <label>' . esc_html__( 'البريد', 'auto-dealership-core' ) . ' <input type="email" name="email"></label> <label>' . esc_html__( 'المدينة', 'auto-dealership-core' ) . ' <input name="city"></label></p>';
		echo '<p><label>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . ' <select name="branch_id"><option value="0" data-branch="' . absint( BranchScope::assigned_branch() ) . '">' . esc_html__( 'الفرع الافتراضي', 'auto-dealership-core' ) . '</option>';
		foreach ( $branches as $branch ) { if ( ! BranchScope::allows( (int) $branch['id'] ) ) { continue; } echo '<option value="' . absint( $branch['id'] ) . '">' . esc_html( $branch['name'] ) . '</option>'; }
		echo '<label>' . esc_html__( 'السيارة المرتبطة', 'auto-dealership-core' ) . ' <select name="vehicle_id" required>' . $marketing_vehicle_options . '</select></label> ';
		echo '</select></label> <label>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . ' <input name="campaign" required></label> <label>' . esc_html__( 'المنصة', 'auto-dealership-core' ) . ' <input name="platform" required></label></p>';
		echo '<p><label>' . esc_html__( 'المصدر', 'auto-dealership-core' ) . ' <select name="source"><option value="marketing">Marketing</option><option value="whatsapp">WhatsApp</option><option value="phone">Phone</option><option value="walk_in">Walk-in</option></select></label> <label>' . esc_html__( 'موظف المبيعات', 'auto-dealership-core' ) . ' <select name="staff_id"><option value="0">' . esc_html__( 'إسناد لاحقاً', 'auto-dealership-core' ) . '</option>';
		foreach ( get_users( array( 'role'=>'dealership_sales', 'number'=>-1, 'fields'=>array( 'ID','display_name' ) ) ) as $staff ) { $staff_branch = BranchScope::assigned_branch( (int) $staff->ID ); if ( ! BranchScope::allows( $staff_branch ) ) { continue; } echo '<option data-branch="' . absint( $staff_branch ) . '" value="' . absint( $staff->ID ) . '">' . esc_html( $staff->display_name ) . '</option>'; }
		echo '</select></label></p><p><label>' . esc_html__( 'رابط الإعلان', 'auto-dealership-core' ) . ' <input type="url" name="ad_url"></label> <label>' . esc_html__( 'ملاحظات', 'auto-dealership-core' ) . ' <textarea name="notes" rows="2"></textarea></label></p><p><label><input type="checkbox" name="consent_marketing" value="1" required> ' . esc_html__( 'تم الحصول على موافقة العميل للتواصل', 'auto-dealership-core' ) . '</label></p><button class="button button-primary">' . esc_html__( 'إنشاء الفرصة', 'auto-dealership-core' ) . '</button></form></details>';
		echo "<script>(function(){var b=document.querySelector('.adc-marketing-intake-v2 select[name=branch_id]'),s=document.querySelector('.adc-marketing-intake-v2 select[name=staff_id]');if(!b||!s)return;function f(){var branch=b.value||b.options[0].dataset.branch||'0';Array.prototype.forEach.call(s.options,function(o){if(!o.value)return;o.hidden=o.dataset.branch!==branch;});if(s.selectedOptions[0]&&s.selectedOptions[0].hidden)s.value='0';}b.addEventListener('change',f);f();})();</script>";
	}

	private static function render_sales_intake(): void {
		if ( ! current_user_can( 'adc_create_own_sales_leads' ) && ! current_user_can( 'manage_options' ) ) { return; }
		global $wpdb;
		$all_branches = BranchService::public_list();
		if ( $wpdb->last_error ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__( 'تعذر تحميل قائمة الفروع؛ أُوقف نموذج المبيعات حتى تتوفر بيانات صحيحة.', 'auto-dealership-core' ) . '</p></div>';
			return;
		}
		$branches = array_values( array_filter( $all_branches, static fn( array $branch ): bool => current_user_can( 'manage_options' ) ? true : BranchScope::allows( (int) $branch['id'] ) ) );
		$default_branch = current_user_can( 'manage_options' ) ? (int) ( $branches[0]['id'] ?? 0 ) : (int) BranchScope::assigned_branch();
		$vehicle_options = '<option value="">' . esc_html__( 'لا توجد سيارة محددة / استفسار عام', 'auto-dealership-core' ) . '</option>';
		foreach ( $branches as $branch ) {
			foreach ( LeadService::public_inventory_options( (int) $branch['id'] ) as $vehicle ) {
				$vehicle_options .= '<option value="' . absint( $vehicle['public_post_id'] ) . '" data-vehicle-id="' . absint( $vehicle['id'] ?? 0 ) . '" data-branch="' . absint( $branch['id'] ) . '">' . esc_html( trim( $vehicle['stock_number'] . ' — ' . $vehicle['brand'] . ' ' . $vehicle['model'] . ' ' . $vehicle['trim_name'] . ' — ' . $vehicle['exterior_color'] . ' (' . $vehicle['model_year'] . ')' ) ) . '</option>';
			}
		}
		echo '<details class="card adc-sales-intake"><summary>' . esc_html__( 'إضافة فرصة مبيعات مباشرة', 'auto-dealership-core' ) . '</summary><p class="description">' . esc_html__( 'ستُسند الفرصة تلقائيًا إلى حسابك ولن تظهر لموظفي المبيعات الآخرين.', 'auto-dealership-core' ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_create_sales_lead"><input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( 'adc_create_sales_lead' );
		echo '<p><label>' . esc_html__( 'اسم العميل', 'auto-dealership-core' ) . ' <input name="name" required maxlength="120"></label> <label>' . esc_html__( 'الجوال', 'auto-dealership-core' ) . ' <input name="mobile" required></label> <label>' . esc_html__( 'البريد', 'auto-dealership-core' ) . ' <input type="email" name="email"></label> <label>' . esc_html__( 'المدينة', 'auto-dealership-core' ) . ' <input name="city"></label></p>';
		echo '<p><label>' . esc_html__( 'مصدر العميل', 'auto-dealership-core' ) . ' <select name="source" required><option value="instagram">Instagram</option><option value="tiktok">TikTok</option><option value="snapchat">Snapchat</option><option value="whatsapp">WhatsApp</option><option value="phone">' . esc_html__( 'هاتف', 'auto-dealership-core' ) . '</option><option value="walk_in">' . esc_html__( 'زيارة مباشرة', 'auto-dealership-core' ) . '</option><option value="referral">' . esc_html__( 'إحالة شخصية', 'auto-dealership-core' ) . '</option><option value="other">' . esc_html__( 'أخرى', 'auto-dealership-core' ) . '</option></select></label> <input type="hidden" name="opportunity_type" value="sales_opportunity"><span class="description">' . esc_html__( 'نوع المعالجة: فرصة بيع مرتبطة بسيارة', 'auto-dealership-core' ) . '</span>';
		if ( current_user_can( 'manage_options' ) || count( $branches ) > 1 ) { echo '<label>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . ' <select name="branch_id" required>'; foreach ( $branches as $branch ) { echo '<option value="' . absint( $branch['id'] ) . '"' . selected( (int) $branch['id'], $default_branch, false ) . '>' . esc_html( $branch['name'] ) . '</option>'; } echo '</select></label>'; } else { echo '<input type="hidden" name="branch_id" value="' . absint( $default_branch ) . '"><span class="description">' . esc_html__( 'الفرع المرتبط بحسابك', 'auto-dealership-core' ) . '</span>'; }
		echo '</p><p><label>' . esc_html__( 'السيارة', 'auto-dealership-core' ) . ' <select name="car_id" required>' . $vehicle_options . '</select></label><input type="hidden" name="vehicle_id" value="0"> <label>' . esc_html__( 'ملاحظات', 'auto-dealership-core' ) . ' <textarea name="notes" rows="2" maxlength="4000"></textarea></label></p><p><label><input type="checkbox" name="consent_marketing" value="1" required> ' . esc_html__( 'وافق العميل على تواصل فريق المبيعات معه', 'auto-dealership-core' ) . '</label></p><button class="button button-primary">' . esc_html__( 'إنشاء وإسناد الفرصة لي', 'auto-dealership-core' ) . '</button></form></details>';
		echo '<script>(function(){var f=document.querySelector(".adc-sales-intake form"),b=document.querySelector(".adc-sales-intake select[name=branch_id]"),c=document.querySelector(".adc-sales-intake select[name=car_id]"),v=f&&f.querySelector("input[name=vehicle_id]");if(!c)return;function sync(){var branch=b?b.value:"' . absint( $default_branch ) . '";Array.prototype.forEach.call(c.options,function(o){if(!o.value)return;o.hidden=!!o.dataset.branch&&o.dataset.branch!==branch;});if(c.selectedOptions[0]&&c.selectedOptions[0].hidden)c.value="";if(v)v.value=c.selectedOptions[0]?c.selectedOptions[0].dataset.vehicleId||"0":"0";}if(b)b.addEventListener("change",sync);c.addEventListener("change",sync);sync();})();</script>';
	}

	private static function render_marketing_intake_v2(): void {
		if ( ! current_user_can( 'adc_create_marketing_leads' ) ) { return; }
		echo '<details class="card adc-marketing-intake-v2"><summary>' . esc_html__( 'إضافة فرصة من فريق التسويق', 'auto-dealership-core' ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_create_marketing_lead"><input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( 'adc_create_marketing_lead' );
		echo '<p><label>' . esc_html__( 'اسم العميل', 'auto-dealership-core' ) . ' <input name="name" required></label> <label>' . esc_html__( 'الجوال', 'auto-dealership-core' ) . ' <input name="mobile" required></label> <label>' . esc_html__( 'البريد', 'auto-dealership-core' ) . ' <input type="email" name="email"></label> <label>' . esc_html__( 'المدينة', 'auto-dealership-core' ) . ' <input name="city"></label></p>';
		echo '<p><label>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . ' <select name="branch_id"><option value="0" data-branch="' . absint( BranchScope::assigned_branch() ) . '">' . esc_html__( 'الفرع الافتراضي', 'auto-dealership-core' ) . '</option>';
		foreach ( BranchService::public_list() as $branch ) { if ( ! BranchScope::allows( (int) $branch['id'] ) ) { continue; } echo '<option value="' . absint( $branch['id'] ) . '">' . esc_html( $branch['name'] ) . '</option>'; }
		echo '</select></label> <label>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . ' <input name="campaign" required></label> <label>' . esc_html__( 'المنصة', 'auto-dealership-core' ) . ' <input name="platform" required></label></p>';
		echo '<p><label>' . esc_html__( 'المصدر', 'auto-dealership-core' ) . ' <select name="source"><option value="marketing">Marketing</option><option value="whatsapp">WhatsApp</option><option value="phone">Phone</option><option value="walk_in">Walk-in</option></select></label> <label>' . esc_html__( 'موظف المبيعات', 'auto-dealership-core' ) . ' <select name="staff_id"><option value="0">' . esc_html__( 'إسناد لاحقًا', 'auto-dealership-core' ) . '</option>';
		foreach ( get_users( array( 'role'=>'dealership_sales', 'number'=>-1, 'fields'=>array( 'ID','display_name' ) ) ) as $staff ) { $staff_branch = BranchScope::assigned_branch( (int) $staff->ID ); if ( ! BranchScope::allows( $staff_branch ) ) { continue; } echo '<option data-branch="' . absint( $staff_branch ) . '" value="' . absint( $staff->ID ) . '">' . esc_html( $staff->display_name ) . '</option>'; }
		echo '</select></label></p><p><label>' . esc_html__( 'رابط الإعلان', 'auto-dealership-core' ) . ' <input type="url" name="ad_url"></label> <label>' . esc_html__( 'ملاحظات', 'auto-dealership-core' ) . ' <textarea name="notes" rows="2"></textarea></label></p><p><label><input type="checkbox" name="consent_marketing" value="1" required> ' . esc_html__( 'تم الحصول على موافقة العميل للتواصل', 'auto-dealership-core' ) . '</label></p><button class="button button-primary">' . esc_html__( 'إنشاء الفرصة', 'auto-dealership-core' ) . '</button></form></details><script>(function(){var b=document.querySelector(\".adc-marketing-intake-v2 select[name=branch_id]\"),s=document.querySelector(\".adc-marketing-intake-v2 select[name=staff_id]\");if(!b||!s)return;function f(){var branch=b.value||b.options[0].dataset.branch||\"0\";Array.prototype.forEach.call(s.options,function(o){if(!o.value)return;o.hidden=o.dataset.branch!==branch;});if(s.selectedOptions[0]&&s.selectedOptions[0].hidden)s.value=\"0\";}b.addEventListener(\"change\",f);f();})();</script>';
	}

	private static function render_marketing_filters(): void {
		if ( ! current_user_can( 'adc_view_own_leads' ) && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { return; }
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="adc-marketing-filters"><input type="hidden" name="page" value="adc-crm">';
		echo '<label>' . esc_html__( 'نوع الطلب', 'auto-dealership-core' ) . ' <select name="intake_type"><option value="">' . esc_html__( 'كل أنواع الطلبات', 'auto-dealership-core' ) . '</option>';
		foreach ( array( 'contact'=>'تواصل', 'finance'=>'تمويل', 'finance_request'=>'طلب تمويل', 'price_request'=>'طلب سعر', 'offer_request'=>'طلب عرض', 'test_drive'=>'تجربة قيادة', 'purchase'=>'طلب شراء', 'message'=>'رسالة', 'booking'=>'حجز', 'marketing'=>'تسويق' ) as $type_key => $type_label ) {
			echo '<option value="' . esc_attr( $type_key ) . '" ' . selected( sanitize_key( $_GET['intake_type'] ?? '' ), $type_key, false ) . '>' . esc_html__( $type_label, 'auto-dealership-core' ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'مصدر UTM', 'auto-dealership-core' ) . ' <input name="utm_source" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['utm_source'] ?? '' ) ) ) . '" placeholder="google / instagram"></label>';
		foreach ( array( 's', 'stage', 'priority', 'branch_id', 'owner', 'source', 'intake_type', 'utm_source', 'overdue', 'from', 'to', 'archived' ) as $key ) {
			if ( ! isset( $_GET[$key] ) || ! is_scalar( $_GET[$key] ) || ( 'owner' === $key && '' === (string) $_GET[$key] ) ) { continue; }
			$raw_value = (string) wp_unslash( $_GET[$key] );
			$value = in_array( $key, array( 's', 'from', 'to', 'utm_source' ), true ) ? sanitize_text_field( $raw_value ) : ( in_array( $key, array( 'stage', 'priority', 'source', 'intake_type', 'archived' ), true ) ? sanitize_key( $raw_value ) : absint( $raw_value ) );
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<label>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . ' <input name="campaign" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['campaign'] ?? '' ) ) ) . '"></label> <label>' . esc_html__( 'المنصة', 'auto-dealership-core' ) . ' <input name="platform" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['platform'] ?? '' ) ) ) . '"></label> <label>' . esc_html__( 'منشئ الفرصة', 'auto-dealership-core' ) . ' <input type="number" min="1" name="created_by" value="' . absint( $_GET['created_by'] ?? 0 ) . '"></label> <label>' . esc_html__( 'من تاريخ', 'auto-dealership-core' ) . ' <input type="date" name="from" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) ) ) . '"></label> <label>' . esc_html__( 'إلى تاريخ', 'auto-dealership-core' ) . ' <input type="date" name="to" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) ) ) . '"></label> <label>' . esc_html__( 'السجلات المؤرشفة', 'auto-dealership-core' ) . ' <select name="archived"><option value="">' . esc_html__( 'النشطة فقط', 'auto-dealership-core' ) . '</option><option value="1" ' . selected( sanitize_key( $_GET['archived'] ?? '' ), '1', false ) . '>' . esc_html__( 'المؤرشفة فقط', 'auto-dealership-core' ) . '</option><option value="all" ' . selected( sanitize_key( $_GET['archived'] ?? '' ), 'all', false ) . '>' . esc_html__( 'الكل', 'auto-dealership-core' ) . '</option></select></label> <button class="button">' . esc_html__( 'تصفية التسويق', 'auto-dealership-core' ) . '</button></form>';
	}

	public static function render_lead_performance(): void {
		if ( ! current_user_can( 'adc_view_reports' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية عرض تقرير أداء CRM.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		$today = new \DateTimeImmutable( 'today', wp_timezone() );
		$from = isset( $_GET['from'] ) ? ( is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '' ) : $today->modify( '-29 days' )->format( 'Y-m-d' );
		$to = isset( $_GET['to'] ) ? ( is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '' ) : $today->format( 'Y-m-d' );
		$report = \AutoDealership\Reports\LeadPerformanceReport::summary( $from, $to );
		echo '<div class="wrap" dir="' . ( 'en' === \AutoDealership\Core\Localization::language() ? 'ltr' : 'rtl' ) . '"><h1>' . esc_html__( 'أداء العملاء المحتملين CRM', 'auto-dealership-core' ) . '</h1>';
		if ( is_wp_error( $report ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $report->get_error_message() ) . '</p></div></div>';
			return;
		}
		echo '<form method="get" class="adc-marketing-filters"><input type="hidden" name="page" value="adc-lead-performance"><label>' . esc_html__( 'من تاريخ', 'auto-dealership-core' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '" required></label> <label>' . esc_html__( 'إلى تاريخ', 'auto-dealership-core' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '" required></label> <button class="button">' . esc_html__( 'تطبيق', 'auto-dealership-core' ) . '</button></form>';
		\AutoDealership\Admin\ReportView::print_button();
		echo '<p class="description">' . esc_html__( 'تعتمد حدود التاريخ على المنطقة الزمنية للموقع. تشمل المؤشرات الفرص المنشأة خلال الفترة المحددة، بينما تعكس المرحلة الحالية والمتابعات المتأخرة حالتها عند إعداد التقرير، لا الأحداث التي وقعت داخل الفترة فقط.', 'auto-dealership-core' ) . '</p>';
		$backfill_complete = (bool) get_option( 'adc_lead_stage_history_backfill_complete', false ) && (bool) get_option( 'adc_lead_stage_history_duration_complete', false );
		$backfill_health = get_option( 'adc_lead_stage_history_backfill_health', array() );
		if ( ! is_array( $backfill_health ) ) { $backfill_health = array(); }
		$backfill_status = $backfill_complete ? __( 'مكتملة', 'auto-dealership-core' ) : ( ! empty( $backfill_health['last_error_at'] ) ? __( 'تعذر إكمال آخر دفعة وستتم إعادة المحاولة', 'auto-dealership-core' ) : __( 'قيد التنفيذ أو بانتظار المجدول', 'auto-dealership-core' ) );
		echo '<p class="description">' . esc_html( sprintf( __( 'استعادة سجل المراحل: %1$s. عولج %2$s حدث تدقيق، وأعيد حساب مدد %3$s فرصة؛ مؤشر الأحداث %4$s.', 'auto-dealership-core' ), $backfill_status, number_format_i18n( absint( $backfill_health['processed_total'] ?? 0 ) ), number_format_i18n( absint( $backfill_health['duration_processed_total'] ?? 0 ) ), number_format_i18n( absint( $backfill_health['cursor'] ?? 0 ) ) ) ) . '</p>';
		$totals = $report['totals'];
		echo '<div class="adc-crm-summary">';
		foreach ( array( 'total'=>'إجمالي الفرص', 'new'=>'جديدة', 'first_contact'=>'تم أول تواصل', 'overdue'=>'متابعات متأخرة', 'won'=>'مباعة', 'lost'=>'خاسرة' ) as $key=>$label ) {
			echo '<div class="card"><strong>' . esc_html( number_format_i18n( (int) $totals[$key] ) ) . '</strong><br>' . esc_html__( $label, 'auto-dealership-core' ) . '</div>';
		}
		echo '<div class="card"><strong>' . esc_html( \AutoDealership\Pricing\Money::display( (int) $totals['sales_amount'] ) ) . '</strong><br>' . esc_html__( 'قيمة المبيعات', 'auto-dealership-core' ) . '</div>';
		echo '<div class="card"><strong>' . esc_html( \AutoDealership\Pricing\Money::display( (int) $totals['employee_commission_amount'] ) ) . '</strong><br>' . esc_html__( 'عمولات الموظفين', 'auto-dealership-core' ) . '</div>';
		$avg_minutes = null === $totals['avg_first_contact_seconds'] ? null : (float) $totals['avg_first_contact_seconds'] / MINUTE_IN_SECONDS;
		echo '</div><p class="description">' . esc_html( sprintf( __( 'متوسط الزمن من إنشاء الفرصة إلى أول تواصل: %s دقيقة', 'auto-dealership-core' ), null === $avg_minutes ? '—' : number_format_i18n( $avg_minutes, 1 ) ) ) . '</p>';
		\AutoDealership\Admin\ReportView::bar_chart( __( 'الفرص الناجحة حسب الفرع', 'auto-dealership-core' ), array_map( static function ( array $row ): array { return array( 'label' => (string) $row['branch_name'], 'value' => (int) $row['won_count'] ); }, $report['branches'] ) );

		echo '<h2>' . esc_html__( 'مؤشرات الفروع', 'auto-dealership-core' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'إجمالي الفرص', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'جديدة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'تم أول تواصل', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'متوسط أول تواصل (دقيقة)', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'متأخرة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'مباعة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'خاسرة', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $report['branches'] as $row ) {
			echo '<tr><td>' . esc_html( $row['branch_name'] ?: __( 'بدون فرع', 'auto-dealership-core' ) ) . '</td><td>' . esc_html( number_format_i18n( $row['total'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['new_count'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['first_contact_count'] ) ) . '</td><td>' . esc_html( null === $row['avg_first_contact_seconds'] ? '—' : number_format_i18n( $row['avg_first_contact_seconds'] / MINUTE_IN_SECONDS, 1 ) ) . '</td><td>' . esc_html( number_format_i18n( $row['overdue_count'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['won_count'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['lost_count'] ) ) . '</td></tr>';
		}
		if ( ! $report['branches'] ) { echo '<tr><td colspan="8">' . esc_html__( 'لا توجد بيانات للفترة المحددة.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table>';
		$avg_close_minutes = null === $totals['avg_close_seconds'] ? null : (float) $totals['avg_close_seconds'] / MINUTE_IN_SECONDS;
		echo '<p class="description">' . esc_html( sprintf( __( 'متوسط مدة الإغلاق: %s دقيقة', 'auto-dealership-core' ), null === $avg_close_minutes ? '—' : number_format_i18n( $avg_close_minutes, 1 ) ) ) . '</p>';

		echo '<p class="description">' . esc_html__( 'تعرض مؤشرات الأداء مجمعة حسب الفرع فقط؛ لا تتضمن هوية الموظف قبل اعتماد الجمهور والغرض.', 'auto-dealership-core' ) . '</p>';
		echo '<h2>' . esc_html__( 'توزيع المراحل حسب الفرع', 'auto-dealership-core' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المرحلة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'العدد', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $report['pipeline'] as $row ) {
			echo '<tr><td>' . esc_html( (string) ( array_column( $report['branches'], 'branch_name', 'branch_id' )[$row['branch_id']] ?? __( 'بدون فرع', 'auto-dealership-core' ) ) ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( $row['stage'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['total'] ) ) . '</td></tr>';
		}
		if ( ! $report['pipeline'] ) { echo '<tr><td colspan="3">' . esc_html__( 'لا توجد مراحل مسجلة للفترة المحددة.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table><h2>' . esc_html__( 'التحولات التاريخية بين المراحل حسب الفرع', 'auto-dealership-core' ) . '</h2><p class="description">' . esc_html__( 'يعرض الانتقالات المسجلة خلال الفترة؛ لا تتوفر بيانات انتقالات ما قبل تفعيل سجل المراحل. حصة كل وجهة هي نسبة الفرص الفريدة التي غادرت المرحلة المصدر ووصلت إليها؛ وقد يتجاوز مجموع حصص الوجهات 100% إذا انتقلت الفرصة إلى وجهات مختلفة خلال الفترة.', 'auto-dealership-core' ) . '</p><table class="widefat striped"><thead><tr><th>' . esc_html__( 'الفرع', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'من مرحلة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'إلى مرحلة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'عدد الانتقالات', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'عدد الفرص', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'حصة الوجهة من المغادرين', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'متوسط الزمن بالساعة', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $report['transitions'] as $row ) {
			echo '<tr><td>' . esc_html( $row['branch_name'] ?: __( 'بدون فرع', 'auto-dealership-core' ) ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( $row['from_stage'] ) ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( $row['to_stage'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['transition_count'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['lead_count'] ) ) . '</td><td>' . esc_html( null === $row['destination_share_percent'] ? '—' : number_format_i18n( $row['destination_share_percent'], 1 ) . '%' ) . '</td><td>' . esc_html( null === $row['avg_duration_seconds'] ? '—' : number_format_i18n( $row['avg_duration_seconds'] / HOUR_IN_SECONDS, 1 ) ) . '</td></tr>';
		}
		if ( ! $report['transitions'] ) { echo '<tr><td colspan="7">' . esc_html__( 'لا توجد انتقالات مسجلة للفترة المحددة.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table></div>';
	}

	public static function render_marketing_reports(): void {
		if ( ! current_user_can( 'adc_view_campaign_metrics' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية عرض تقارير التسويق.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		global $wpdb; $table = \AutoDealership\Database\Schema::table( 'leads' ); list( $scope, $args ) = \AutoDealership\Security\BranchScope::predicate( 'l.branch_id' );
		$where = ' WHERE ' . $scope . ' AND l.campaign<>""'; if ( current_user_can( 'adc_view_marketing_team_leads' ) ) { $where .= ' AND l.created_by>0'; } $period = sanitize_key( $_GET['period'] ?? '' ); $now = new \DateTimeImmutable( 'now', wp_timezone() ); $utc = new \DateTimeZone( 'UTC' ); if ( 'today' === $period ) { $where .= ' AND l.created_at>=%s'; $args[] = $now->setTime( 0, 0 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ); } elseif ( '7days' === $period ) { $where .= ' AND l.created_at>=%s'; $args[] = $now->setTimezone( $utc )->modify( '-7 days' )->format( 'Y-m-d H:i:s' ); } elseif ( 'month' === $period ) { $where .= ' AND l.created_at>=%s'; $args[] = $now->modify( 'first day of this month' )->setTime( 0, 0 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ); } $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT l.campaign,l.platform,l.stage,COUNT(*) total FROM ' . $table . ' l' . $where . ' GROUP BY l.campaign,l.platform,l.stage ORDER BY total DESC', $args ), ARRAY_A );
		if ( $wpdb->last_error ) { error_log( 'Auto Dealership Core: campaign metrics query failed: ' . $wpdb->last_error ); wp_die( esc_html__( 'تعذر تحميل تقارير التسويق.', 'auto-dealership-core' ), '', array( 'response'=>503 ) ); return; }
		if ( ! is_array( $rows ) ) { wp_die( esc_html__( 'تعذر تحميل تقارير التسويق.', 'auto-dealership-core' ), '', array( 'response'=>503 ) ); return; }
		$summary = array( 'total'=>0, 'new'=>0, 'contacted'=>0, 'qualified'=>0, 'reserved'=>0, 'won'=>0, 'lost'=>0, 'overdue'=>0 );
		$activity_table = \AutoDealership\Database\Schema::table( 'activities' );
		$avg_first_followup = $wpdb->get_var( $wpdb->prepare( 'SELECT AVG(TIMESTAMPDIFF(SECOND,l.created_at,a.first_activity)) FROM ' . $table . ' l INNER JOIN (SELECT lead_id,MIN(created_at) first_activity FROM ' . $activity_table . ' GROUP BY lead_id) a ON a.lead_id=l.id' . $where, $args ) );
		if ( $wpdb->last_error ) { error_log( 'Auto Dealership Core: campaign follow-up metric query failed: ' . $wpdb->last_error ); wp_die( esc_html__( 'تعذر تحميل متوسط متابعة الحملات.', 'auto-dealership-core' ), '', array( 'response'=>503 ) ); return; }
		self::render_report_filters( $period );
		echo '<p class="description">' . esc_html__( 'مقاييس الأداء المعروضة مجمعة للحملة؛ لا تعرض اسم الموظف أو معرفه قبل اعتماد الجمهور والغرض.', 'auto-dealership-core' ) . '</p>';
		echo '<p class="description">' . esc_html( sprintf( __( 'متوسط زمن أول متابعة: %s ساعة', 'auto-dealership-core' ), $avg_first_followup ? number_format_i18n( (float) $avg_first_followup / HOUR_IN_SECONDS, 1 ) : '0' ) ) . '</p>';
		foreach ( $rows as $row ) { $count = (int) $row['total']; $summary['total'] += $count; if ( isset( $summary[ $row['stage'] ] ) ) { $summary[ $row['stage'] ] += $count; } }
		$overdue = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' l' . $where . " AND l.next_action_at IS NOT NULL AND l.next_action_at<=%s AND l.stage NOT IN ('won','lost')", array_merge( $args, array( current_time( 'mysql', true ) ) ) ) );
		if ( $wpdb->last_error ) { error_log( 'Auto Dealership Core: campaign overdue metric query failed: ' . $wpdb->last_error ); wp_die( esc_html__( 'تعذر تحميل مؤشرات المتابعة المتأخرة.', 'auto-dealership-core' ), '', array( 'response'=>503 ) ); return; }
		$summary['overdue'] = (int) $overdue;
		echo '<div class="wrap"><h1>' . esc_html__( 'تقارير التسويق', 'auto-dealership-core' ) . '</h1><p>' . esc_html__( 'توزيع الفرص التسويقية حسب الحملة والمنصة والمرحلة ضمن نطاق صلاحيتك.', 'auto-dealership-core' ) . '</p>';
		echo '<p class="description">' . esc_html( sprintf( __( 'تُحسب فلاتر الفترات حسب المنطقة الزمنية للموقع (%s).', 'auto-dealership-core' ), wp_timezone_string() ) ) . '</p>';
		\AutoDealership\Admin\ReportView::print_button();
		echo '<div class="adc-crm-summary">';
		foreach ( array( 'total'=>'الإجمالي','new'=>'جديدة','contacted'=>'تم التواصل','qualified'=>'مؤهلة','reserved'=>'محجوزة','won'=>'مباعة','lost'=>'خاسرة','overdue'=>'متأخرة' ) as $key=>$label ) { echo '<div class="card"><strong>' . esc_html( number_format_i18n( $summary[ $key ] ) ) . '</strong><br>' . esc_html__( $label, 'auto-dealership-core' ) . '</div>'; }
		$conversion = static function ( int $value, int $base ): string { return $base > 0 ? number_format_i18n( ( $value / $base ) * 100, 1 ) . '%' : '0%'; };
		echo '</div><div class="card"><h2>' . esc_html__( 'نسب التحويل', 'auto-dealership-core' ) . '</h2><p>' . esc_html( sprintf( __( 'التواصل من الإجمالي: %s — التأهيل من التواصل: %s — البيع من الإجمالي: %s — الخسارة من الإجمالي: %s', 'auto-dealership-core' ), $conversion( $summary['contacted'], $summary['total'] ), $conversion( $summary['qualified'], $summary['contacted'] ), $conversion( $summary['won'], $summary['total'] ), $conversion( $summary['lost'], $summary['total'] ) ) ) . '</p></div>';
		\AutoDealership\Admin\ReportView::bar_chart( __( 'حجم الفرص حسب الحملة والمنصة', 'auto-dealership-core' ), array_map( static function ( array $row ): array { return array( 'label' => (string) $row['campaign'] . ' · ' . (string) $row['platform'], 'value' => (int) $row['total'] ); }, array_slice( $rows, 0, 12 ) ) );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المنصة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المرحلة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'العدد', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) { echo '<tr><td>' . esc_html( $row['campaign'] ) . '</td><td>' . esc_html( $row['platform'] ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( $row['stage'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $row['total'] ) ) . '</td></tr>'; }
		if ( ! $rows ) { echo '<tr><td colspan="4">' . esc_html__( 'لا توجد بيانات تسويقية بعد.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table></div>';
	}

	private static function render_report_filters( string $period ): void {
		echo '<form method="get" class="adc-marketing-filters"><input type="hidden" name="page" value="adc-marketing-reports"><label>' . esc_html__( 'الفترة', 'auto-dealership-core' ) . ' <select name="period"><option value="">كل الفترات</option><option value="today" ' . selected( $period, 'today', false ) . '>اليوم</option><option value="7days" ' . selected( $period, '7days', false ) . '>آخر 7 أيام</option><option value="month" ' . selected( $period, 'month', false ) . '>هذا الشهر</option></select></label><button class="button">' . esc_html__( 'تطبيق', 'auto-dealership-core' ) . '</button></form>';
	}

	private static function crm_datetime( string $value ): string {
		if ( '' === trim( $value ) ) {
			return '—';
		}
		$timestamp = strtotime( $value . ' UTC' );
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp, wp_timezone() ) : $value;
	}

	private static function render_activity_history(): void {
		$lead_id = absint( $_GET['lead_id'] ?? 0 );
		if ( ! $lead_id ) { return; }
		$page = max( 1, absint( $_GET['activity_page'] ?? 1 ) );
		$items = LeadService::activity_history( $lead_id, $page, 20 );
		if ( is_wp_error( $items ) ) { echo '<p role="alert">' . esc_html( $items->get_error_message() ) . '</p>'; return; }
		$lead = LeadService::find_for_current_user( $lead_id );
		if ( is_wp_error( $lead ) ) { echo '<p role="alert">' . esc_html( $lead->get_error_message() ) . '</p>'; return; }
		$participants = LeadService::opportunity_participants( $lead );
		if ( $participants ) {
			$render_person = static function ( array $person ): string {
				$phone = ! empty( $person['phone_visible'] ) && ! empty( $person['phone'] )
					? '<a href="tel:' . esc_attr( $person['phone_href'] ) . '" dir="ltr">' . esc_html( $person['phone'] ) . '</a>'
					: '<span class="description">' . esc_html__( 'Not available', 'auto-dealership-core' ) . '</span>';
				$status = ! empty( $person['id'] ) && empty( $person['active'] ) ? ' <span class="adc-crm-participant-status">' . esc_html__( 'Inactive', 'auto-dealership-core' ) . '</span>' : '';
				return '<article class="adc-crm-participant"><h3>' . esc_html( $person['name'] ) . $status . '</h3><dl><dt>' . esc_html__( 'Mobile', 'auto-dealership-core' ) . '</dt><dd>' . $phone . '</dd><dt>' . esc_html__( 'Role', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $person['role'] ?: '—' ) . '</dd><dt>' . esc_html__( 'Branch', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $person['branch_name'] ?: '—' ) . '</dd></dl></article>';
			};
			echo '<section class="card adc-crm-participants"><h2>' . esc_html__( 'Opportunity participants', 'auto-dealership-core' ) . '</h2><div class="adc-crm-participants-grid"><div><p class="adc-crm-participant-label">' . esc_html__( 'Lead creator', 'auto-dealership-core' ) . '</p>' . $render_person( $participants['creator'] ) . '<p class="adc-crm-participant-date"><span>' . esc_html__( 'Created at', 'auto-dealership-core' ) . '</span> ' . esc_html( self::crm_datetime( (string) ( $lead['created_at'] ?? '' ) ) ) . '</p></div><div><p class="adc-crm-participant-label">' . esc_html__( 'Assigned sales representative', 'auto-dealership-core' ) . '</p>' . $render_person( $participants['assignee'] ) . '<p class="adc-crm-participant-date"><span>' . esc_html__( 'Assignment date', 'auto-dealership-core' ) . '</span> ' . esc_html( self::crm_datetime( (string) ( $lead['claimed_at'] ?? '' ) ) ) . '</p></div></div></section>';
		}
		echo '<section class="card adc-crm-lead-summary"><h2>' . esc_html__( 'ملخص الفرصة', 'auto-dealership-core' ) . '</h2><dl><dt>' . esc_html__( 'العميل', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['full_name'] ) . '</dd><dt>' . esc_html__( 'الجوال', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['mobile'] ) . '</dd><dt>' . esc_html__( 'البريد', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['email'] ?: '—' ) . '</dd><dt>' . esc_html__( 'الحملة', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['campaign'] ?: '—' ) . '</dd><dt>' . esc_html__( 'المنصة', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['platform'] ?: '—' ) . '</dd><dt>' . esc_html__( 'المرحلة', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( \AutoDealership\Core\Localization::label( (string) $lead['stage'] ) ) . '</dd><dt>' . esc_html__( 'المتابعة التالية', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['next_action_at'] ?: '—' ) . '</dd></dl></section>';
		echo '<section class="card adc-crm-attribution"><h2>' . esc_html__( 'مصدر الطلب', 'auto-dealership-core' ) . '</h2><dl><dt>' . esc_html__( 'نوع الطلب', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['intake_type'] ?: '—' ) . '</dd><dt>' . esc_html__( 'مصدر UTM', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['utm_source'] ?: '—' ) . '</dd><dt>' . esc_html__( 'وسيط UTM', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['utm_medium'] ?: '—' ) . '</dd><dt>' . esc_html__( 'محتوى UTM', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['utm_content'] ?: '—' ) . '</dd><dt>' . esc_html__( 'المعرّف الخارجي', 'auto-dealership-core' ) . '</dt><dd>' . esc_html( $lead['external_id'] ?: '—' ) . '</dd></dl></section>';
		$read_only_new = 0 === (int) $lead['owner_user_id'] && ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) && ! current_user_can( 'adc_view_marketing_leads' );
		if ( $read_only_new ) {
			echo '<p class="description">' . esc_html__( 'هذه فرصة جديدة غير مسندة؛ تتاح إجراءات المتابعة بعد إسنادها إليك.', 'auto-dealership-core' ) . '</p>';
			return;
		}
		if ( current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) ) {
			echo '<form class="card" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_update_lead_priority"><input type="hidden" name="lead_id" value="' . absint( $lead_id ) . '">';
			wp_nonce_field( 'adc_update_lead_priority_' . $lead_id );
			echo '<label>' . esc_html__( 'الأولوية', 'auto-dealership-core' ) . ' <select name="priority"><option value="low" ' . selected( 'low', $lead['priority'], false ) . '>' . esc_html__( 'منخفضة', 'auto-dealership-core' ) . '</option><option value="normal" ' . selected( 'normal', $lead['priority'], false ) . '>' . esc_html__( 'عادية', 'auto-dealership-core' ) . '</option><option value="high" ' . selected( 'high', $lead['priority'], false ) . '>' . esc_html__( 'عالية', 'auto-dealership-core' ) . '</option><option value="urgent" ' . selected( 'urgent', $lead['priority'], false ) . '>' . esc_html__( 'عاجلة', 'auto-dealership-core' ) . '</option></select></label> <button class="button">' . esc_html__( 'حفظ الأولوية', 'auto-dealership-core' ) . '</button></form>';
		}
		echo '<section class="card adc-crm-vehicle-link"><h2>' . esc_html__( 'السيارة المرتبطة بالفرصة', 'auto-dealership-core' ) . '</h2><p>' . esc_html( $lead['requested_vehicle_label'] ?? ( ! empty( $lead['requested_car_id'] ) ? '#' . (int) $lead['requested_car_id'] : '—' ) ) . ( ! empty( $lead['actual_vehicle_id'] ) ? ' — ' . esc_html( sprintf( __( 'السيارة المباعة #%d', 'auto-dealership-core' ), (int) $lead['actual_vehicle_id'] ) ) : '' ) . '</p></section>';
		if ( ! empty( $lead['requested_car_id'] ) && ! in_array( (string) $lead['stage'], array( 'won', 'lost' ), true ) && ( current_user_can( 'adc_create_quotes' ) || current_user_can( 'manage_options' ) ) ) {
			echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( array( 'page'=>'adc-sales-journey', 'lead_id'=>$lead_id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'إنشاء عرض سعر مرتبط بالفرصة', 'auto-dealership-core' ) . '</a></p>';
		}
		RequestPage::render( $lead_id );
		if ( 'assigned' === $lead['stage'] && empty( $lead['first_contact_at'] ) && ( current_user_can( 'adc_manage_own_leads' ) || current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) ) ) {
			echo '<section class="card"><h2>' . esc_html__( 'تسجيل أول تواصل فعلي', 'auto-dealership-core' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_record_first_contact"><input type="hidden" name="lead_id" value="' . absint( $lead_id ) . '"><input type="hidden" name="revision" value="' . absint( LeadService::revision( $lead_id ) ) . '">';
			wp_nonce_field( 'adc_record_first_contact_' . $lead_id );
			echo '<p><label>' . esc_html__( 'نوع التواصل', 'auto-dealership-core' ) . ' <select name="type" required><option value="call">' . esc_html__( 'اتصال هاتفي', 'auto-dealership-core' ) . '</option><option value="whatsapp">WhatsApp</option><option value="email">' . esc_html__( 'رسالة', 'auto-dealership-core' ) . '</option><option value="meeting">' . esc_html__( 'زيارة', 'auto-dealership-core' ) . '</option><option value="other">' . esc_html__( 'أخرى', 'auto-dealership-core' ) . '</option></select></label> ';
			echo '<label>' . esc_html__( 'تاريخ ووقت التواصل', 'auto-dealership-core' ) . ' <input type="datetime-local" name="contacted_at" value="' . esc_attr( current_time( 'Y-m-d\TH:i' ) ) . '" required></label></p>';
			echo '<p><label>' . esc_html__( 'نتيجة التواصل', 'auto-dealership-core' ) . ' <input name="result" maxlength="500" required></label></p><p><label>' . esc_html__( 'ملاحظات مختصرة', 'auto-dealership-core' ) . ' <textarea name="notes" maxlength="4000" rows="3" required></textarea></label></p>';
			echo '<p><label>' . esc_html__( 'موعد المتابعة التالية (اختياري)', 'auto-dealership-core' ) . ' <input name="next_action_at" type="datetime-local"></label></p><button class="button button-primary">' . esc_html__( 'حفظ التواصل وتحديث المرحلة', 'auto-dealership-core' ) . '</button></form></section>';
		}
		if ( current_user_can( 'adc_manage_branch_leads' ) || current_user_can( 'manage_options' ) ) {
			echo '<section class="card"><h2>' . esc_html__( 'إدارة الإسناد', 'auto-dealership-core' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_assign_lead"><input type="hidden" name="lead_id" value="' . absint( $lead_id ) . '">';
			wp_nonce_field( 'adc_assign_lead_' . $lead_id );
			echo '<label>' . esc_html__( 'الموظف الجديد', 'auto-dealership-core' ) . ' <select name="staff_id" required>';
			foreach ( self::sales_staff( (int) $lead['branch_id'] ) as $staff ) { echo '<option value="' . absint( $staff->ID ) . '" ' . selected( (int) $lead['owner_user_id'], (int) $staff->ID, false ) . '>' . esc_html( $staff->display_name ) . '</option>'; }
			echo '</select></label> <label>' . esc_html__( 'سبب الإسناد أو إعادة الإسناد', 'auto-dealership-core' ) . ' <input name="reason" maxlength="2000" required></label> <button class="button">' . esc_html__( 'حفظ الإسناد', 'auto-dealership-core' ) . '</button></form>';
			if ( 'assigned' === $lead['stage'] && empty( $lead['first_contact_at'] ) && (int) $lead['owner_user_id'] > 0 ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adc_release_lead_assignment"><input type="hidden" name="lead_id" value="' . absint( $lead_id ) . '">';
				wp_nonce_field( 'adc_release_lead_assignment_' . $lead_id );
				echo '<label>' . esc_html__( 'سبب إعادة الفرصة إلى قائمة الاستلام', 'auto-dealership-core' ) . ' <input name="reason" maxlength="2000" required></label> <button class="button">' . esc_html__( 'إعادة إلى القائمة المشتركة', 'auto-dealership-core' ) . '</button></form>';
			}
			echo '</section>';
		}
		CustomerIdentityPage::link_for_lead( $lead_id );
		echo '<h2>' . esc_html__( 'سجل المتابعة', 'auto-dealership-core' ) . ' #' . $lead_id . '</h2><p>' . esc_html__( 'التواريخ أدناه بالتوقيت العالمي UTC.', 'auto-dealership-core' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'التاريخ', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'النشاط', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'التفاصيل', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'النتيجة', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'المتابعة التالية', 'auto-dealership-core' ) . '</th><th>' . esc_html__( 'بواسطة', 'auto-dealership-core' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$actor = ! empty( $item['actor_user_id'] ) ? get_userdata( (int) $item['actor_user_id'] ) : null;
			echo '<tr><td>' . esc_html( $item['occurred_at'] ?: $item['created_at'] ) . '</td><td>' . esc_html( \AutoDealership\Core\Localization::label( (string) $item['type'] ) ) . '</td><td>' . nl2br( esc_html( $item['notes'] ) ) . '</td><td>' . esc_html( $item['result'] ?? '' ) . '</td><td>' . esc_html( $item['next_action_at'] ?? '—' ) . '</td><td>' . esc_html( $actor ? $actor->display_name : __( 'النظام', 'auto-dealership-core' ) ) . '</td></tr>';
		}
		if ( ! $items ) { echo '<tr><td colspan="6">' . esc_html__( 'لا توجد أنشطة في هذه الصفحة.', 'auto-dealership-core' ) . '</td></tr>'; }
		echo '</tbody></table><p>';
		foreach ( array( $page - 1=>__( 'السابق', 'auto-dealership-core' ), $page + 1=>__( 'التالي', 'auto-dealership-core' ) ) as $target => $label ) {
			if ( $target < 1 || ( $target > $page && count( $items ) < 20 ) ) { continue; }
			$url = add_query_arg( array( 'page'=>'adc-crm', 'lead_id'=>$lead_id, 'activity_page'=>$target, 'paged'=>max( 1, absint( $_GET['paged'] ?? 1 ) ) ), admin_url( 'admin.php' ) );
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( $label, 'auto-dealership-core' ) . '</a> ';
		}
		echo '</p>';
	}

	private static function sales_staff( int $branch_id ): array {
		$staff = get_users( array( 'role' => 'dealership_sales', 'number' => 500, 'fields' => array( 'ID', 'display_name' ) ) );
		return array_values( array_filter( $staff, static function ( $user ) use ( $branch_id ): bool {
			$user_id = (int) $user->ID;
			return user_can( $user_id, 'adc_manage_own_leads' ) && ( $branch_id > 0 ? BranchScope::allows( $branch_id, $user_id ) : ( current_user_can( 'manage_options' ) || (bool) array_filter( BranchScope::assigned_branches(), static fn( $allowed_branch ) => BranchScope::allows( (int) $allowed_branch, $user_id ) ) ) );
		} ) );
	}

	private static function customer_service_staff( int $branch_id ): array {
		$staff = get_users( array( 'role' => 'dealership_customer_service', 'number' => 500, 'fields' => array( 'ID', 'display_name' ) ) );
		return array_values( array_filter( $staff, static function ( $user ) use ( $branch_id ): bool {
			return user_can( (int) $user->ID, 'adc_manage_customer_requests' ) && $branch_id > 0 && BranchScope::allows( $branch_id, (int) $user->ID );
		} ) );
	}

	private static function notice(): void {
		if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html__( 'تم حفظ العملية.', 'auto-dealership-core' ) . '</p></div>'; }
		if ( isset( $_GET['error'] ) ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'تعذر حفظ العملية. تحقق من الصلاحيات والبيانات وحالة سير العمل.', 'auto-dealership-core' ) . '</p></div>'; }
	}

	/**
	 * @param mixed $result
	 */
	private static function redirect( string $page, $result ): void {
		$url = add_query_arg( is_wp_error( $result ) ? 'error' : 'saved', '1', admin_url( 'admin.php?page=' . $page ) );
		wp_safe_redirect( $url );
		exit;
	}

	public static function create_vehicle(): void {
		\AutoDealership\Pricing\Money::require_currency_form();
		check_admin_referer( 'adc_create_vehicle' );
		$data = array();
		foreach ( array( 'vin', 'stock_number', 'brand', 'model', 'trim', 'condition', 'model_year', 'branch_id', 'retail_price', 'onyx_stock_id', 'onyx_link_confirmed' ) as $key ) {
			$data[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		self::redirect( 'adc-inventory', VehicleService::create( \AutoDealership\Pricing\Money::form_values( $data, array( 'retail_price' ) ) ) );
	}

	public static function transition_vehicle(): void {
		$id = absint( $_POST['id'] ?? 0 );
		check_admin_referer( 'adc_transition_vehicle_' . $id );
		$result = VehicleService::transition( $id, sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
		self::redirect( 'adc-inventory', $result );
	}

	public static function transfer_vehicle(): void {
		$id = absint( $_POST['id'] ?? 0 );
		check_admin_referer( 'adc_transfer_vehicle_' . $id );
		$result = VehicleService::transfer( $id, absint( $_POST['target_branch_id'] ?? 0 ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
		self::redirect( 'adc-transfers', $result );
	}

	public static function move_vehicle_location(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_move_vehicle_location_' . $id ); self::redirect( 'adc-inventory-identity&section=locations', VehicleService::move_location( $id, absint( $_POST['location_id'] ?? 0 ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) ) ); }
	public static function change_vehicle_vin(): void { $id = absint( $_POST['id'] ?? 0 ); check_admin_referer( 'adc_change_vehicle_vin_' . $id ); self::redirect( 'adc-vehicle-vin', VehicleService::change_vin( $id, sanitize_text_field( wp_unslash( $_POST['vin'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) ) ); }

	public static function update_lead_stage(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_update_lead_stage_' . $id );
		if ( current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_manage_own_leads' ) && ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية تغيير مراحل الفرص.', 'auto-dealership-core' ), '', array( 'response' => 403 ) ); }
		$stage = sanitize_key( wp_unslash( $_POST['stage'] ?? '' ) );
		if ( in_array( $stage, array( 'won', 'lost' ), true ) ) { wp_die( esc_html__( 'يجب تنفيذ الإغلاق النهائي من لوحة تفاصيل الفرصة حتى تُسجّل بيانات البيع أو سبب الإغلاق المصنف.', 'auto-dealership-core' ), '', array( 'response' => 400 ) ); }
		$result = LeadService::update_stage( $id, $stage, sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ), 0, 0, '', '', sanitize_text_field( wp_unslash( $_POST['next_action_at'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['lost_competitor'] ?? '' ) ), absint( $_POST['lost_comparative_price'] ?? 0 ), sanitize_key( wp_unslash( $_POST['closure_reason_code'] ?? '' ) ), absint( $_POST['revision'] ?? 0 ), sanitize_key( wp_unslash( $_POST['transition_code'] ?? '' ) ) );
		self::redirect( 'adc-crm', $result );
	}

	public static function move_lead_stage_ajax(): void {
		check_ajax_referer( 'adc_crm_board', 'nonce' );
		if ( current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_manage_own_leads' ) && ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { wp_send_json_error( array( 'message' => __( 'لا تملك صلاحية تغيير مراحل الفرص.', 'auto-dealership-core' ) ), 403 ); }
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$stage = sanitize_key( wp_unslash( $_POST['stage'] ?? '' ) );
		$sale_amount = absint( $_POST['sale_amount'] ?? 0 );
		$vehicle_id = absint( $_POST['vehicle_id'] ?? 0 );
		$payment_method = sanitize_key( wp_unslash( $_POST['payment_method'] ?? '' ) );
		$invoice_reference = sanitize_text_field( wp_unslash( $_POST['invoice_reference'] ?? '' ) );
		$next_action_at = sanitize_text_field( wp_unslash( $_POST['next_action_at'] ?? '' ) );
		$lost_competitor = sanitize_text_field( wp_unslash( $_POST['lost_competitor'] ?? '' ) );
		$lost_comparative_price = absint( $_POST['lost_comparative_price'] ?? 0 );
		$closure_reason_code = sanitize_key( wp_unslash( $_POST['closure_reason_code'] ?? '' ) );
		$transition_code = sanitize_key( wp_unslash( $_POST['transition_code'] ?? '' ) );
		// LeadService is the canonical gate for workflow-backed closures. The board
		// does not perform a second sale validation before the service is called.
		$result = LeadService::update_stage( $lead_id, $stage, sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ), $sale_amount, $vehicle_id, $payment_method, $invoice_reference, $next_action_at, $lost_competitor, $lost_comparative_price, $closure_reason_code, absint( $_POST['revision'] ?? 0 ), $transition_code );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) ); }
		$result_stage = sanitize_key( (string) ( $result['stage'] ?? $stage ) );
		wp_send_json_success( array( 'id'=>$lead_id, 'stage'=>$result_stage, 'revision'=>(int) ( $result['revision'] ?? LeadService::revision( $lead_id ) ), 'allowed_stages'=>LeadService::allowed_stage_transitions( $result_stage ) ) );
	}

	public static function assign_lead_ajax(): void {
		check_ajax_referer( 'adc_crm_board', 'nonce' );
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		if ( 'manager' !== LeadService::assignment_mode() ) { wp_send_json_error( array( 'message' => __( 'الإسناد بالسحب متاح فقط عند تفعيل «الإسناد عبر مدير المبيعات».', 'auto-dealership-core' ) ), 403 ); }
		$result = LeadService::assign( $lead_id, absint( $_POST['staff_id'] ?? 0 ), '' );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) ); }
		wp_send_json_success( array( 'id'=>$lead_id, 'stage'=>'assigned', 'allowed_stages'=>LeadService::allowed_stage_transitions( 'assigned' ) ) );
	}

	public static function first_contact_ajax(): void {
		check_ajax_referer( 'adc_crm_board', 'nonce' );
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$result = LeadService::record_first_contact( $lead_id, sanitize_key( wp_unslash( $_POST['type'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['contacted_at'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['result'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['next_action_at'] ?? '' ) ), absint( $_POST['revision'] ?? 0 ) );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) ); }
		wp_send_json_success( array( 'id'=>$lead_id, 'stage'=>'contacted', 'revision'=>(int) ( $result['revision'] ?? LeadService::revision( $lead_id ) ), 'allowed_stages'=>LeadService::allowed_stage_transitions( 'contacted' ) ) );
	}

	public static function claim_lead_ajax(): void {
		check_ajax_referer( 'adc_crm_board', 'nonce' );
		$result = LeadService::claim( absint( $_POST['lead_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) ); }
		wp_send_json_success( array( 'id'=>(int) $result['id'], 'stage'=>'assigned', 'allowed_stages'=>LeadService::allowed_stage_transitions( 'assigned' ) ) );
	}

	public static function export_leads(): void {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) { wp_die( esc_html__( 'يجب إرسال طلب التصدير بطريقة POST.', 'auto-dealership-core' ), '', array( 'response' => 405 ) ); }
		if ( ! current_user_can( 'adc_export_crm_leads' ) || ( ! current_user_can( 'adc_view_own_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'manage_options' ) ) ) { wp_die( esc_html__( 'لا تملك صلاحية تصدير الفرص.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		check_admin_referer( 'adc_export_leads' );
		$post = wp_unslash( $_POST );
		$purpose = isset( $post['purpose'] ) && is_scalar( $post['purpose'] ) ? sanitize_key( (string) $post['purpose'] ) : '';
		$reason = isset( $post['reason'] ) && is_scalar( $post['reason'] ) ? sanitize_key( (string) $post['reason'] ) : '';
		if ( ! array_key_exists( $purpose, self::crm_export_purpose_options() ) || ! array_key_exists( $reason, self::crm_export_reason_options() ) ) {
			wp_die( esc_html__( 'اختر غرضًا وسببًا صالحين من القائمتين.', 'auto-dealership-core' ), '', array( 'response' => 400 ) );
		}
		$filters = self::crm_export_filters( $post );
		$audit_context = self::crm_export_audit_context( $filters, $purpose, $reason );
		global $wpdb;
		$count_exception_code = null;
		$total_rows = 0;
		$previous_error_suppression = $wpdb->suppress_errors( true );
		try {
			$total_rows = LeadService::count_for_current_user( $filters );
		} catch ( \mysqli_sql_exception $exception ) {
			$count_exception_code = (int) $exception->getCode();
		} finally {
			$wpdb->suppress_errors( $previous_error_suppression );
		}
		if ( null !== $count_exception_code ) {
			error_log( 'Auto Dealership Core: CRM lead export count failed with database error ' . $count_exception_code . '.' );
			wp_die( esc_html__( 'تعذر حساب صفوف التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 503 ) );
		}
		if ( $wpdb->last_error ) {
			error_log( 'Auto Dealership Core: CRM lead export count failed: ' . $wpdb->last_error );
			wp_die( esc_html__( 'تعذر حساب صفوف التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 503 ) );
		}
		if ( $total_rows > self::CRM_EXPORT_MAX_ROWS ) {
			self::reject_crm_export_row_limit( $audit_context, $total_rows );
		}
		$export_rows = array();
		$max_pages = (int) ceil( ( self::CRM_EXPORT_MAX_ROWS + 1 ) / self::CRM_EXPORT_PAGE_SIZE );
		for ( $page = 1; $page <= $max_pages; ++$page ) {
			$page_exception_code = null;
			$rows = array();
			$previous_error_suppression = $wpdb->suppress_errors( true );
			try {
				$rows = LeadService::list_for_current_user( $page, self::CRM_EXPORT_PAGE_SIZE, $filters );
			} catch ( \mysqli_sql_exception $exception ) {
				$page_exception_code = (int) $exception->getCode();
			} finally {
				$wpdb->suppress_errors( $previous_error_suppression );
			}
			if ( null !== $page_exception_code ) {
				error_log( 'Auto Dealership Core: CRM lead export page failed with database error ' . $page_exception_code . '.' );
				wp_die( esc_html__( 'تعذر تحميل صفوف التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 503 ) );
			}
			if ( $wpdb->last_error ) {
				error_log( 'Auto Dealership Core: CRM lead export page failed: ' . $wpdb->last_error );
				wp_die( esc_html__( 'تعذر تحميل صفوف التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 503 ) );
			}
			if ( count( $export_rows ) + count( $rows ) > self::CRM_EXPORT_MAX_ROWS ) {
				self::reject_crm_export_row_limit( $audit_context, count( $export_rows ) + count( $rows ) );
			}
			array_push( $export_rows, ...$rows );
			if ( count( $rows ) < self::CRM_EXPORT_PAGE_SIZE ) { break; }
		}
		$audit_context['row_count'] = count( $export_rows );
		$audit_context['row_limit'] = self::CRM_EXPORT_MAX_ROWS;
		$export_columns = self::crm_export_columns( $purpose );
		$audit_context['export_fields'] = array_keys( $export_columns );
		if ( ! AuditLog::record( 'leads.csv_exported', 'lead_export', 0, 'CRM lead CSV export', null, $audit_context ) ) {
			wp_die( esc_html__( 'تعذر تسجيل عملية التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 500 ) );
		}
		nocache_headers(); header( 'Content-Type: text/csv; charset=UTF-8' ); header( 'Content-Disposition: attachment; filename=crm-leads-' . gmdate( 'Y-m-d' ) . '.csv' );
		echo "\xEF\xBB\xBF"; $out = fopen( 'php://output', 'w' ); fputcsv( $out, array_values( $export_columns ) );
		foreach ( $export_rows as $row ) { fputcsv( $out, array_map( array( self::class, 'safe_csv_cell' ), array_map( static fn( string $field ) => $row[$field] ?? '', array_keys( $export_columns ) ) ) ); }
		fclose( $out ); exit;
	}

	private static function crm_export_purpose_options(): array {
		return array(
			'customer_follow_up' => __( 'متابعة العملاء', 'auto-dealership-core' ),
			'campaign_analysis' => __( 'تحليل الحملات', 'auto-dealership-core' ),
			'management_reporting' => __( 'تقارير الإدارة', 'auto-dealership-core' ),
			'compliance_review' => __( 'مراجعة الالتزام', 'auto-dealership-core' ),
			'data_quality_review' => __( 'مراجعة جودة البيانات', 'auto-dealership-core' ),
		);
	}

	private static function crm_export_reason_options(): array {
		return array(
			'assigned_work' => __( 'مهمة عمل مسندة', 'auto-dealership-core' ),
			'campaign_review' => __( 'مراجعة حملة', 'auto-dealership-core' ),
			'management_request' => __( 'طلب إداري', 'auto-dealership-core' ),
			'compliance_requirement' => __( 'متطلب امتثال', 'auto-dealership-core' ),
			'data_correction' => __( 'تصحيح بيانات', 'auto-dealership-core' ),
		);
	}

	private static function crm_export_columns( string $purpose ): array {
		$column_labels = array(
			'id' => 'ID',
			'full_name' => 'Customer',
			'mobile' => 'Mobile',
			'email' => 'Email',
			'source' => 'Source',
			'campaign' => 'Campaign',
			'platform' => 'Platform',
			'referred_at' => 'Referred at',
			'stage' => 'Stage',
			'created_at' => 'Created',
			'next_action_at' => 'Next follow-up',
		);
		$fields_by_purpose = array(
			'customer_follow_up' => array( 'id', 'full_name', 'mobile', 'source', 'stage', 'created_at', 'next_action_at' ),
			'campaign_analysis' => array( 'source', 'campaign', 'platform', 'stage', 'referred_at', 'created_at' ),
			'management_reporting' => array( 'source', 'stage', 'created_at' ),
			'compliance_review' => array( 'id', 'source', 'stage', 'referred_at', 'created_at' ),
			'data_quality_review' => array( 'id', 'full_name', 'mobile', 'email', 'source', 'campaign', 'platform', 'stage', 'created_at', 'next_action_at' ),
		);
		$columns = array();
		foreach ( $fields_by_purpose[$purpose] ?? array() as $field ) {
			$columns[$field] = $column_labels[$field];
		}
		return $columns;
	}

	private static function crm_export_filters( array $post ): array {
		$filters = array( 'work_type'=>'sales_opportunity' );
		foreach ( array( 's' => 'search', 'utm_source' => 'utm_source', 'campaign' => 'campaign', 'platform' => 'platform' ) as $input_key => $filter_key ) {
			if ( isset( $post[$input_key] ) && is_scalar( $post[$input_key] ) ) { $filters[$filter_key] = sanitize_text_field( (string) $post[$input_key] ); }
		}
		foreach ( array( 'stage', 'priority', 'source', 'intake_type' ) as $key ) {
			if ( isset( $post[$key] ) && is_scalar( $post[$key] ) ) { $filters[$key] = sanitize_key( (string) $post[$key] ); }
		}
		foreach ( array( 'branch_id', 'created_by' ) as $key ) {
			if ( isset( $post[$key] ) && is_scalar( $post[$key] ) ) { $filters[$key] = absint( $post[$key] ); }
		}
		foreach ( array( 'from', 'to' ) as $key ) { if ( isset( $post[$key] ) && is_scalar( $post[$key] ) ) { $filters[$key] = sanitize_text_field( (string) $post[$key] ); } }
		if ( isset( $post['archived'] ) && is_scalar( $post['archived'] ) ) { $filters['archived'] = sanitize_key( (string) $post['archived'] ); }
		if ( isset( $post['owner'] ) && is_scalar( $post['owner'] ) && '' !== (string) $post['owner'] ) { $filters['owner'] = absint( $post['owner'] ); }
		if ( ! empty( $post['overdue'] ) ) { $filters['overdue'] = 1; }
		return $filters;
	}

	private static function crm_export_audit_context( array $filters, string $purpose, string $reason ): array {
		$scope = 'owned_and_unassigned_new';
		$branch_ids = array();
		if ( current_user_can( 'manage_options' ) ) {
			$scope = 'all_branches';
		} elseif ( current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) ) {
			$scope = 'creator_owned_marketing_leads';
		} elseif ( current_user_can( 'adc_view_branch_leads' ) ) {
			$scope = 'assigned_branches';
			$branch_ids = array_values( array_filter( BranchScope::assigned_branches(), array( BranchScope::class, 'is_active' ) ) );
		}
		$safe_filter_keys = array( 'stage', 'priority', 'branch_id', 'source', 'intake_type', 'utm_source', 'created_by', 'owner', 'overdue' );
		return array(
			'purpose' => $purpose,
			'reason_code' => $reason,
			'scope' => $scope,
			'branch_ids' => $branch_ids,
			'filters' => array_intersect_key( $filters, array_flip( $safe_filter_keys ) ),
		);
	}

	private static function reject_crm_export_row_limit( array $audit_context, int $row_count ): void {
		$audit_context['row_count'] = $row_count;
		$audit_context['row_limit'] = self::CRM_EXPORT_MAX_ROWS;
		$audit_context['rejection'] = 'row_limit';
		if ( ! AuditLog::record( 'leads.csv_export_rejected', 'lead_export', 0, 'CRM lead CSV export exceeded technical row limit', null, $audit_context ) ) {
			wp_die( esc_html__( 'تعذر تسجيل رفض التصدير؛ لم يتم إنشاء الملف.', 'auto-dealership-core' ), '', array( 'response' => 500 ) );
		}
		wp_die( esc_html( sprintf( __( 'يتجاوز التصدير الحد التقني البالغ %d صف؛ قلّص التصفية ثم أعد المحاولة.', 'auto-dealership-core' ), self::CRM_EXPORT_MAX_ROWS ) ), '', array( 'response' => 413 ) );
	}

	private static function safe_csv_cell( $value ): string {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	public static function create_marketing_lead(): void {
		if ( ! current_user_can( 'adc_create_marketing_leads' ) ) { wp_die( esc_html__( 'لا تملك صلاحية إنشاء فرص تسويقية.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		check_admin_referer( 'adc_create_marketing_lead' );
		$campaign = sanitize_text_field( wp_unslash( $_POST['campaign'] ?? '' ) );
		$platform = sanitize_text_field( wp_unslash( $_POST['platform'] ?? '' ) );
		$branch_id = absint( $_POST['branch_id'] ?? 0 ); if ( ! $branch_id ) { $branch_id = \AutoDealership\Security\BranchScope::assigned_branch(); } $source = sanitize_key( wp_unslash( $_POST['source'] ?? 'marketing' ) ); $ad_url = esc_url_raw( wp_unslash( $_POST['ad_url'] ?? '' ) ); $consent = ! empty( $_POST['consent_marketing'] );
		if ( ! $consent ) { self::redirect( 'adc-crm', new \WP_Error( 'adc_consent_required', __( 'موافقة التواصل مطلوبة.', 'auto-dealership-core' ) ) ); }
		$idempotency_key = sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) );
		if ( '' !== $idempotency_key && ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $idempotency_key ) ) { self::redirect( 'adc-crm', new \WP_Error( 'adc_invalid_intake_key', __( 'مفتاح إعادة إرسال الطلب غير صالح.', 'auto-dealership-core' ) ) ); }
		if ( $branch_id && ! \AutoDealership\Inventory\VehicleService::user_can_access_branch( $branch_id ) && ! current_user_can( 'manage_options' ) ) { self::redirect( 'adc-crm', new \WP_Error( 'adc_branch_forbidden', __( 'الفرع المحدد غير متاح لصلاحيتك.', 'auto-dealership-core' ) ) ); }
		global $wpdb; $mobile = sanitize_text_field( wp_unslash( $_POST['mobile'] ?? '' ) ); $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$request_key = '' !== $idempotency_key ? hash_hmac( 'sha256', get_current_user_id() . '|' . strtolower( $idempotency_key ), wp_salt( 'auth' ) ) : '';
		$existing_request = null;
		if ( $request_key ) {
			$existing_request = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . \AutoDealership\Database\Schema::table( 'leads' ) . ' WHERE public_request_key=%s LIMIT 1', $request_key ) );
			if ( $wpdb->last_error ) {
				error_log( 'Auto Dealership Core: CRM marketing retry lookup failed: ' . $wpdb->last_error );
				self::redirect( 'adc-crm', new \WP_Error( 'adc_marketing_duplicate_check_failed', __( 'تعذر التحقق من الفرص المشابهة؛ لم يتم إنشاء فرصة جديدة.', 'auto-dealership-core' ) ) );
			}
		}
		$duplicate = null;
		if ( ! $existing_request ) {
			list( $duplicate_scope, $duplicate_args ) = \AutoDealership\Security\BranchScope::predicate( 'l.branch_id' );
			if ( current_user_can( 'adc_view_marketing_leads' ) && ! current_user_can( 'adc_view_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { $duplicate_scope = 'l.created_by=%d'; $duplicate_args = array( get_current_user_id() ); }
			$duplicate_sql = 'SELECT l.id FROM ' . \AutoDealership\Database\Schema::table( 'leads' ) . ' l INNER JOIN ' . \AutoDealership\Database\Schema::table( 'customers' ) . ' c ON c.id=l.customer_id WHERE ' . $duplicate_scope . ' AND l.stage NOT IN (\'won\',\'lost\') AND (c.mobile=%s OR (c.email<>"" AND c.email=%s)) LIMIT 1';
			$duplicate = $wpdb->get_var( $wpdb->prepare( $duplicate_sql, array_merge( $duplicate_args, array( $mobile, $email ) ) ) );
			if ( $wpdb->last_error ) {
				error_log( 'Auto Dealership Core: CRM marketing duplicate lookup failed: ' . $wpdb->last_error );
				self::redirect( 'adc-crm', new \WP_Error( 'adc_marketing_duplicate_check_failed', __( 'تعذر التحقق من الفرص المشابهة؛ لم يتم إنشاء فرصة جديدة.', 'auto-dealership-core' ) ) );
			}
		}
		if ( $duplicate ) {
			$activity = LeadService::add_activity( (int) $duplicate, 'note', trim( 'Duplicate marketing touchpoint. Campaign: ' . $campaign . "\nPlatform: " . $platform . "\nSource: " . $source . "\nAd URL: " . $ad_url ) );
			self::redirect( 'adc-crm', $activity );
		}
		$result = LeadService::create_marketing(
			array(
				'name'=>sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
				'mobile'=>$mobile,
				'email'=>$email,
				'city'=>sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) ),
				'branch_id'=>$branch_id,
				'vehicle_id'=>absint( $_POST['vehicle_id'] ?? 0 ),
				'consent_marketing'=>true,
				'idempotency_key'=>$idempotency_key,
			),
			array(
				'campaign'=>$campaign,
				'platform'=>$platform,
				'source'=>$source,
				'ad_url'=>$ad_url,
				'notes'=>sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
				'staff_id'=>absint( $_POST['staff_id'] ?? 0 ),
			)
		);
		self::redirect( 'adc-crm', $result );
	}

	public static function create_sales_lead(): void {
		if ( ! current_user_can( 'adc_create_own_sales_leads' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية إنشاء فرص مبيعات مباشرة.', 'auto-dealership-core' ), '', array( 'response'=>403 ) ); }
		check_admin_referer( 'adc_create_sales_lead' );
		$result = LeadService::create_sales( array(
			'name'=>sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'mobile'=>sanitize_text_field( wp_unslash( $_POST['mobile'] ?? '' ) ),
			'email'=>sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			'city'=>sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) ),
			'branch_id'=>absint( $_POST['branch_id'] ?? 0 ),
			'car_id'=>absint( $_POST['car_id'] ?? 0 ),
			'vehicle_id'=>absint( $_POST['vehicle_id'] ?? 0 ),
			'source'=>sanitize_key( wp_unslash( $_POST['source'] ?? 'other' ) ),
			'opportunity_type'=>'sales_opportunity',
			'notes'=>sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
			'consent_marketing'=>! empty( $_POST['consent_marketing'] ),
			'idempotency_key'=>sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) ),
		) );
		self::redirect( 'adc-crm', $result );
	}

	public static function assign_lead(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_assign_lead_' . $id );
		if ( ! current_user_can( 'adc_manage_branch_leads' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'لا تملك صلاحية إسناد الفرص.', 'auto-dealership-core' ), '', array( 'response' => 403 ) ); }
		self::redirect( 'adc-crm', LeadService::assign( $id, absint( $_POST['staff_id'] ?? 0 ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) ) );
	}

	public static function release_lead_assignment(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_release_lead_assignment_' . $id );
		self::redirect( 'adc-crm', LeadService::release_assignment( $id, sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) ) );
	}

	public static function claim_lead(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_claim_lead_' . $id );
		self::redirect( 'adc-crm', LeadService::claim( $id ) );
	}

	public static function record_first_contact(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_record_first_contact_' . $id );
		$result = LeadService::record_first_contact(
			$id,
			sanitize_key( wp_unslash( $_POST['type'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['contacted_at'] ?? '' ) ),
			sanitize_textarea_field( wp_unslash( $_POST['result'] ?? '' ) ),
			sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
			self::follow_up_input(),
			absint( $_POST['revision'] ?? 0 )
		);
		self::redirect( 'adc-crm', $result );
	}

	public static function update_lead_priority(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_update_lead_priority_' . $id );
		$result = LeadService::set_priority( $id, sanitize_key( wp_unslash( $_POST['priority'] ?? '' ) ) );
		self::redirect( 'adc-crm', $result );
	}

	private static function follow_up_input(): string {
		$value = sanitize_text_field( wp_unslash( $_POST['next_action_at'] ?? '' ) );
		if ( '' === $value ) { return ''; }
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, wp_timezone() );
		return $date ? $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : '';
	}

	public static function add_activity(): void {
		$id = absint( $_POST['lead_id'] ?? 0 );
		check_admin_referer( 'adc_add_activity_' . $id );
		$result = LeadService::add_activity( $id, sanitize_key( wp_unslash( $_POST['type'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ), self::follow_up_input() );
		self::redirect( 'adc-crm', $result );
	}

	public static function convert_customer_request(): void {
		$id = absint( $_POST['request_id'] ?? 0 );
		check_admin_referer( 'adc_convert_customer_request_' . $id );
		$result = LeadService::convert_customer_request( $id, absint( $_POST['car_id'] ?? 0 ), sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ), absint( $_POST['vehicle_id'] ?? 0 ) );
		self::redirect( 'adc-customer-requests', $result );
	}

	public static function update_customer_request(): void {
		$id = absint( $_POST['request_id'] ?? 0 );
		check_admin_referer( 'adc_update_customer_request_' . $id );
		$result = LeadService::update_customer_request_status( $id, sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ) );
		self::redirect( 'adc-customer-requests', $result );
	}

	public static function assign_customer_request(): void {
		$id = absint( $_POST['request_id'] ?? 0 );
		check_admin_referer( 'adc_assign_customer_request_' . $id );
		$result = LeadService::assign_customer_request( $id, absint( $_POST['staff_id'] ?? 0 ), sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
		self::redirect( 'adc-customer-requests', $result );
	}
}
