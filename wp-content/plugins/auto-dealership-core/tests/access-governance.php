<?php
/** Real WordPress access enforcement and role lifecycle regression checks. */
if ( PHP_SAPI !== 'cli' ) { exit; }
if ( ! defined( 'DB_NAME' ) ) {
	putenv( 'ADC_ACCESS_GOVERNANCE_ONLY=1' );
	$runner = __DIR__ . '/database-runner.php';
	$process = proc_open( array( PHP_BINARY, $runner, '--run' ), array( 0 => STDIN, 1 => STDOUT, 2 => STDERR ), $pipes );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Cannot start isolated access-governance tests.' ); }
	exit( proc_close( $process ) );
}
if ( ! preg_match( '/\Aadc_verify_[a-f0-9]{16}\z/', DB_NAME ) ) { throw new RuntimeException( 'Access-governance tests require a disposable verification database.' ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
use AutoDealership\Security\AccessPolicy;
use AutoDealership\Admin\AccessReviewPage;
use AutoDealership\Admin\RoleManager;
use AutoDealership\Admin\SettingsPage;
use AutoDealership\Audit\AuditLog;
use AutoDealership\Database\Schema;

$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void { if ( ! $ok ) { throw new RuntimeException( $message ); } ++$checks; echo "PASS $message\n"; };
$admin = (int) get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0];
$roles_before = get_option( wp_roles()->role_key ); $defs_before = get_option( 'adc_role_definitions', null );
$review_before = get_option( 'adc_access_review_summary', null ); $post_before = $_POST;
$users = array(); $prefix = 'adc_role_governance_' . strtolower( wp_generate_password( 8, false ) );
$password = wp_generate_password( 40 );
try {
	wp_set_current_user( $admin );
	AccessPolicy::boot();
	$report = AccessReviewPage::report( get_userdata( $admin ) );
	if ( ! get_option( 'link_manager_enabled' ) ) {
		$check( ! $report['manage_links']['allowed'] && 'The legacy link manager is disabled in site settings.' === $report['manage_links']['reason'], 'Explain disabled link manager without changing administrator permissions.' );
	}
	if ( ! defined( 'ALLOW_UNFILTERED_UPLOADS' ) || ! ALLOW_UNFILTERED_UPLOADS ) {
		$check( ! $report['unfiltered_upload']['allowed'] && str_starts_with( $report['unfiltered_upload']['reason'], 'Unrestricted uploads are disabled' ), 'Explain site restriction on unrestricted uploads.' );
	}
	$id = wp_insert_user( array( 'user_login' => $prefix, 'user_pass' => $password, 'role' => 'dealership_finance' ) );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); } $users[] = $id;
	$user = get_userdata( $id );
	$render_access_page = static function ( array $get ): string {
		$previous_get = $_GET;
		$_GET = $get;
		ob_start();
		try {
			AccessReviewPage::render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous_get;
		}
	};
	$branch_query_prefix = 'SELECT id,code,name,city FROM ' . Schema::table( 'branches' ) . ' WHERE active = 1';
	$with_branch_read_failure = static function ( callable $operation ) use ( $branch_query_prefix, $wpdb ): array {
		$hits = 0;
		$filter = static function ( string $query ) use ( &$hits, $branch_query_prefix ): string {
			if ( str_starts_with( $query, $branch_query_prefix ) ) { ++$hits; return 'SELECT * FROM missing_access_review_branch'; }
			return $query;
		};
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $filter );
		try {
			$html = $operation();
		} finally {
			remove_filter( 'query', $filter );
			$wpdb->suppress_errors( $suppressed );
		}
		return array( $html, $hits );
	};
	$render_with_branch_failure = static fn( array $get ): array => $with_branch_read_failure( static fn(): string => $render_access_page( $get ) );
	$accounts_page = $render_access_page( array( 'page'=>'adc-access-review' ) );
	$check( str_contains( $accounts_page, '<select name="branch_id"' ) && str_contains( $accounts_page, $prefix ), 'Account review retains its branch filter and account list when branch references load.' );
	list( $failed_accounts_page, $failed_accounts_queries ) = $render_with_branch_failure( array( 'page'=>'adc-access-review', 'branch_id'=>'1' ) );
	$failed_account_checks = array(
		'one_branch_query'=>( 1 === $failed_accounts_queries ),
		'failure_message'=>str_contains( $failed_accounts_page, esc_html__( 'Branch data could not be loaded. The branch filter is unavailable; account records and other filters remain available.', 'auto-dealership-core' ) ),
	'filter_hidden'=>! str_contains( $failed_accounts_page, '<select name="branch_id"' ),
		'account_retained'=>str_contains( $failed_accounts_page, $prefix ),
		'scope_labeled'=>str_contains( $failed_accounts_page, esc_html__( 'Branch data unavailable', 'auto-dealership-core' ) ),
	);
	$check(
		! in_array( false, $failed_account_checks, true ),
		'Account review reports failed branch reads, disables only that filter, and does not mislabel scopes as empty: ' . wp_json_encode( $failed_account_checks )
	);
	$failed_user_report = $render_with_branch_failure( array( 'page'=>'adc-access-review', 'user_id'=>(string) $id ) );
	$check(
		1 === $failed_user_report[1]
		&& str_contains( $failed_user_report[0], esc_html__( 'Branch data could not be loaded. The account permission report remains available, but branch information may be incomplete.', 'auto-dealership-core' ) )
		&& str_contains( $failed_user_report[0], esc_html__( 'Branch data unavailable', 'auto-dealership-core' ) )
		&& str_contains( $failed_user_report[0], 'class="adc-permission-report"' )
		&& str_contains( $failed_user_report[0], 'class="adc-access-operation"' ),
		'Individual access report identifies unavailable branch scope while keeping permission details and account actions available.'
	);
	$workspace_context_method = new ReflectionMethod( \AutoDealership\Admin\WorkspacePage::class, 'context' );
	$workspace_context_method->setAccessible( true );
	list( $failed_workspace_context, $failed_workspace_queries ) = $with_branch_read_failure( static function () use ( $workspace_context_method, $user ): array {
		return $workspace_context_method->invoke( null, $user );
	} );
	$unavailable_branch_label = \AutoDealership\Core\ProductSetup::t( 'بيانات الفروع غير متاحة', 'Branch data unavailable' );
	$workspace_scope_error = \AutoDealership\Core\ProductSetup::t( 'الحساب نشط، لكن تعذر التحقق من نطاق الفروع.', 'The account is active, but branch scope could not be verified.' );
	$check(
		1 === $failed_workspace_queries
		&& ! empty( $failed_workspace_context['branch_data_error'] )
		&& $unavailable_branch_label === $failed_workspace_context['scope']
		&& $unavailable_branch_label === $failed_workspace_context['primary_branch']
		&& $workspace_scope_error === $failed_workspace_context['status']['detail'],
		'Workspace access context distinguishes branch-read failure from a user with no active branch.'
	);
	$render_branch_settings = static function (): string {
		$previous_get = $_GET;
		$_GET = array( 'page'=>'adc-settings', 'section'=>'branches' );
		ob_start();
		try {
			SettingsPage::render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous_get;
		}
	};
	$normal_branch_settings = $render_branch_settings();
	$check(
		str_contains( $normal_branch_settings, 'name="default_branch_id"' )
		&& str_contains( $normal_branch_settings, 'name="action" value="adc_create_branch"' ),
		'Branch settings retain the default-branch selector and branch-creation form when references load.'
	);
	list( $failed_branch_settings, $failed_branch_settings_queries ) = $with_branch_read_failure( $render_branch_settings );
	$check(
		1 === $failed_branch_settings_queries
		&& str_contains( $failed_branch_settings, 'تعذر تحميل بيانات الفروع' )
		&& ! str_contains( $failed_branch_settings, 'name="default_branch_id"' )
		&& str_contains( $failed_branch_settings, 'name="action" value="adc_create_branch"' )
		&& str_contains( $failed_branch_settings, 'قائمة الفروع غير متاحة حاليًا' ),
		'Branch settings show read failures, preserve other settings and branch creation, and omit only unsafe branch selection.'
	);
	$render_branch_field = static function () use ( $user ): string {
		ob_start();
		try {
			SettingsPage::branch_field( $user );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	};
	$normal_branch_field = $render_branch_field();
	$check(
		str_contains( $normal_branch_field, 'data-branch-assignment' )
		&& str_contains( $normal_branch_field, 'adc_branch_scope_present' ),
		'User profile retains branch assignment controls when references load.'
	);
	list( $failed_branch_field, $failed_branch_field_queries ) = $with_branch_read_failure( $render_branch_field );
	$check(
		1 === $failed_branch_field_queries
		&& str_contains( $failed_branch_field, 'تعذر تحميل الفروع النشطة' )
		&& ! str_contains( $failed_branch_field, 'adc_branch_scope_present' )
		&& ! str_contains( $failed_branch_field, 'data-branch-assignment' ),
		'User profile withholds branch assignment controls on a read failure so saving other profile fields cannot clear branch scope.'
	);
	$check( count( AccessPolicy::financial_flags( $user ) ) === 2, 'Review detects payment and refund dual duties.' );
	$user->add_cap( 'adc_view_inventory', false );
	$check( 'Denied by an individual permission override.' === AccessReviewPage::report( get_userdata( $id ) )['adc_view_inventory']['reason'], 'Identify individual denial separately from site restrictions.' );
	$date = wp_date( 'Y-m-d\TH:i', time() + HOUR_IN_SECONDS );
	$check( true === AccessPolicy::change( $id, 'grant', array( 'cap' => 'adc_view_inventory', 'expires' => $date ), 'Temporary cover' ), 'Grant a time-limited permission.' );
	$check( user_can( $id, 'adc_view_inventory' ), 'Temporary grant overrides an explicit denial.' );
	$check( '' === AccessReviewPage::report( get_userdata( $id ) )['adc_view_inventory']['reason'], 'Granted permissions have no denial explanation.' );
	$check( 'Temporary grant' === AccessReviewPage::report( get_userdata( $id ) )['adc_view_inventory']['source'], 'Effective report identifies temporary source.' );
	ob_start(); \AutoDealership\Admin\UserPermissions::render( get_userdata( $id ) ); $profile = ob_get_clean();
	$check( (bool) preg_match( '/value="adc_view_inventory"\s*>/', $profile ), 'Profile edits retain permanent denial beneath a temporary grant.' );
	$check( is_wp_error( AccessPolicy::change( $id, 'grant', array( 'cap' => 'manage_options', 'expires' => $date ), 'Forged' ) ), 'Temporary grants cannot grant system administration.' );
	$check( is_wp_error( AccessPolicy::change( $id, 'grant', array( 'cap' => 'adc_view_inventory', 'expires' => '2020-01-01T00:00' ), 'Past date' ) ), 'Reject past expiry.' );
	$check( is_wp_error( AccessPolicy::change( $id, 'suspend', array(), '' ) ), 'Require reason for access changes.' );
	$token = WP_Session_Tokens::get_instance( $id )->create( time() + HOUR_IN_SECONDS );
	$check( true === AccessPolicy::change( $id, 'suspend', array(), 'Employee departure' ), 'Suspend account.' );
	$check( ! WP_Session_Tokens::get_instance( $id )->verify( $token ), 'Suspension terminates existing sessions.' );
	$check( ! user_can( $id, 'read' ) && ! user_can( $id, 'adc_view_inventory' ), 'Suspension denies both native and temporary capabilities.' );
	$check( 'Blocked by account suspension' === AccessReviewPage::report( get_userdata( $id ) )['adc_view_inventory']['reason'], 'Suspension explains denial even when a temporary grant exists.' );
	ob_start(); \AutoDealership\Admin\UserPermissions::render( get_userdata( $id ) ); $profile = ob_get_clean();
	$check( (bool) preg_match( '/value="adc_record_payments"\s+checked=/', $profile ), 'Suspension does not erase permanent permissions in the editor.' );
	$check( 0 === AccessPolicy::current_user( $id ), 'Existing authenticated requests are rejected.' );
	$check( is_wp_error( wp_authenticate( $prefix, $password ) ), 'Suspended account cannot authenticate.' );
	$check( true === AccessPolicy::change( $id, 'resume', array(), 'Reinstated' ) && user_can( $id, 'adc_view_inventory' ), 'Resume restores permitted access.' );
	$token = WP_Session_Tokens::get_instance( $id )->create( time() + HOUR_IN_SECONDS );
	$check( true === AccessPolicy::change( $id, 'sessions', array(), 'Session review' ) && ! WP_Session_Tokens::get_instance( $id )->verify( $token ), 'Terminate sessions without suspending the account.' );
	$grants = AccessPolicy::temporary( $id ); $grants['adc_view_inventory']['expires'] = time() - 1; update_user_meta( $id, 'adc_temporary_permissions', $grants );
	$check( ! user_can( $id, 'adc_view_inventory' ), 'Expiry is enforced immediately without running cron.' );
	AccessPolicy::expire( $id, 'adc_view_inventory' );
	$check( ! AccessPolicy::temporary( $id ) && false === get_userdata( $id )->caps['adc_view_inventory'], 'Expiry removes grant and preserves original denial.' );
	$check( is_wp_error( AccessPolicy::change( $admin, 'suspend', array(), 'Protected' ) ), 'System administrator account is protected.' );
	wp_set_current_user( $id );
	$check( is_wp_error( AccessPolicy::change( $id, 'grant', array( 'cap' => 'adc_view_inventory', 'expires' => $date ), 'Self escalation' ) ), 'Employee cannot grant themselves access.' );
	wp_set_current_user( $admin );
	$input = array( 'slug' => $prefix, 'ar' => 'دور حوكمة', 'en' => 'Governance role', 'caps' => array( 'adc_view_inventory' ), 'new' => '1', 'reason' => 'Role regression' );
	$check( $prefix === RoleManager::save_role( $input ), 'Create a role for lifecycle testing.' );
	$temporary_user = wp_insert_user( array( 'user_login' => $prefix . '_temporary', 'user_pass' => $password, 'role' => $prefix ) );
	if ( is_wp_error( $temporary_user ) ) { throw new RuntimeException( $temporary_user->get_error_message() ); }
	$users[] = $temporary_user;
	update_user_meta( $temporary_user, 'adc_temporary_permissions', array( 'adc_view_inventory' => array( 'expires' => time() + HOUR_IN_SECONDS, 'granted_by' => $admin, 'reason' => 'Impact preview regression' ) ) );
	$suspended_user = wp_insert_user( array( 'user_login' => $prefix . '_suspended', 'user_pass' => $password, 'role' => $prefix ) );
	if ( is_wp_error( $suspended_user ) ) { throw new RuntimeException( $suspended_user->get_error_message() ); }
	$users[] = $suspended_user;
	update_user_meta( $suspended_user, 'adc_suspended', '1' );
	$effective_impact = RoleManager::impact( $prefix, array( 'read' => true, 'adc_manage_inventory' => true ) );
	$temporary_impact = current( array_filter( $effective_impact['users'], static fn( $row ) => $row['id'] === $temporary_user ) );
	$suspended_impact = current( array_filter( $effective_impact['users'], static fn( $row ) => $row['id'] === $suspended_user ) );
	$check( 1 === count( $temporary_impact['added'] ) && empty( $temporary_impact['removed'] ) && 1 === count( $effective_impact['role_added'] ) && 1 === count( $effective_impact['role_removed'] ), 'Role impact preview distinguishes effective temporary grants from role-level additions and removals.' );
	$check( empty( $suspended_impact['added'] ) && empty( $suspended_impact['removed'] ), 'Role impact preview does not report capability changes for a suspended user.' );
	$user = get_userdata( $id ); $user->set_role( $prefix ); $user->add_role( 'dealership_marketing' );
	$user->add_cap( 'adc_manage_inventory', false );
	$impact = RoleManager::impact( $prefix, array( 'read' => true, 'adc_view_inventory' => true, 'adc_manage_inventory' => true ) );
	$check( 2 === $impact['users'][0]['overrides'] && ! $impact['users'][0]['added'], 'Role preview accounts for per-user overrides.' );
	$input['new'] = '0'; $input['caps'] = array( 'adc_manage_inventory' );
	$preview = RoleManager::save_role( $input, true ); $input['revision'] = $preview['revision'];
	$user->add_cap( 'adc_view_inventory', true );
	$check( is_wp_error( RoleManager::save_role( $input ) ), 'Reject stale role preview after an individual permission change.' );
	$preview = RoleManager::save_role( $input, true ); $input['revision'] = $preview['revision'];
	$check( $prefix === RoleManager::save_role( $input ), 'Apply a current reviewed role change.' );
	$delete = RoleManager::delete_role( $prefix, 'dealership_inventory', 'Role retired', true );
	$check( is_array( $delete ) && 3 === count( $delete['users'] ), 'Preview every affected user before deleting a custom role.' );
	$check( 'dealership_inventory' === RoleManager::delete_role( $prefix, 'dealership_inventory', 'Role retired', false, $delete['revision'] ), 'Transfer users and delete custom role.' );
	$user = get_userdata( $id );
	$check( ! get_role( $prefix ) && in_array( 'dealership_inventory', $user->roles, true ) && in_array( 'dealership_marketing', $user->roles, true ) && false === $user->caps['adc_manage_inventory'] && in_array( 'dealership_inventory', get_userdata( $temporary_user )->roles, true ) && in_array( 'dealership_inventory', get_userdata( $suspended_user )->roles, true ) && AccessPolicy::suspended( $suspended_user ), 'Transfer preserves other roles, individual overrides and account suspension.' );
	$check( is_wp_error( RoleManager::delete_role( 'dealership_sales', 'dealership_inventory', 'Forbidden deletion', true ) ), 'Factory roles cannot be deleted.' );
	$_POST = array( 'adc_branch_scope_present' => '1', 'adc_branch_id' => '0', 'adc_branch_ids' => array( '999999999' ), 'adc_branch_nonce' => wp_create_nonce( 'adc_assign_branch_' . $id ) );
	$errors = new WP_Error(); SettingsPage::validate_branch( $errors, true, (object) array( 'ID' => $id ) );
	$check( $errors->has_errors() && ! get_user_meta( $id, 'adc_branch_ids', true ), 'Invalid branches fail validation without changing assignments.' );
	AccessPolicy::maintenance();
	$review = get_option( 'adc_access_review_summary' );
	$check( $review['accounts'] >= 2 && $review['generated_at'] <= time(), 'Scheduled maintenance creates an account review summary.' );
	global $wpdb;
	$events = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . AuditLog::table_name() . " WHERE subject_id=%d AND event_key LIKE 'security.access_%%' AND before_data IS NOT NULL AND after_data IS NOT NULL AND actor_user_id=%d", $id, $admin ) );
	$check( $events >= 4, 'Access changes audit actor, reason and full before/after state.' );
} finally {
	wp_set_current_user( $admin ); $_POST = $post_before;
	foreach ( $users as $id ) { wp_clear_scheduled_hook( 'adc_expire_user_permission', array( $id, 'adc_view_inventory' ) ); wp_delete_user( $id ); }
	update_option( wp_roles()->role_key, $roles_before );
	if ( null === $defs_before ) { delete_option( 'adc_role_definitions' ); } else { update_option( 'adc_role_definitions', $defs_before, false ); }
	if ( null === $review_before ) { delete_option( 'adc_access_review_summary' ); } else { update_option( 'adc_access_review_summary', $review_before, false ); }
	wp_roles()->for_site();
}
echo "Access governance: $checks checks passed.\n";
