<?php
namespace AutoDealership\Admin;

use AutoDealership\API\Routes;
use AutoDealership\Database\Schema;
use AutoDealership\Security\PublicRequestGuard;

defined( 'ABSPATH' ) || exit;

/** Read-only security posture for the deliberately public application surface. */
final class SecurityPage {
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'adc-audit', __( 'Public API Security', 'auto-dealership-core' ), __( 'Public API Security', 'auto-dealership-core' ), 'adc_view_audit', 'adc-public-security', array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'adc_view_audit' ) ) {
			wp_die( esc_html__( 'You are not allowed to view public API security.', 'auto-dealership-core' ), '', array( 'response'=>403 ) );
		}
		$summary = PublicRequestGuard::summary();
		if ( is_wp_error( $summary ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Public API Security', 'auto-dealership-core' ) . '</h1><div class="notice notice-error"><p>' . esc_html( $summary->get_error_code() ) . '</p></div></div>';
			return;
		}
		$next = wp_next_scheduled( 'adc_prune_request_limits' );
		$health = is_array( $summary['health'] ?? null ) ? $summary['health'] : array();
		$finished = self::timestamp( $health['finished_at'] ?? '' );
		$cleanup_result = ! $finished ? 'not_run' : ( ! empty( $health['error'] ) ? sanitize_key( (string) $health['error'] ) : 'ok' );
		$cleanup_age = $finished ? human_time_diff( $finished, time() ) : '';
		$policy_labels = self::policy_labels();
		?>
		<div class="wrap" data-security-timezone="<?php echo esc_attr( wp_timezone_string() ); ?>">
			<h1><?php esc_html_e( 'Public API Security', 'auto-dealership-core' ); ?></h1>
			<p><?php esc_html_e( 'Read-only operational metadata. Client addresses, bucket fingerprints, trusted network rules and credentials are never displayed. No control here disables request protection.', 'auto-dealership-core' ); ?></p>
			<h2><?php esc_html_e( 'Anonymous REST routes', 'auto-dealership-core' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Method and route', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Policy', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Limit', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Window (seconds)', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Active buckets', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( Routes::public_endpoints() as $endpoint => $policy_key ) : $policy = $summary['policies'][ $policy_key ]; ?>
				<tr data-policy-key="<?php echo esc_attr( $policy_key ); ?>"><td><code><?php echo esc_html( $endpoint ); ?></code></td><td><code><?php echo esc_html( $policy_key ); ?></code></td><td><?php echo absint( $policy['limit'] ); ?></td><td><?php echo absint( $policy['window'] ); ?></td><td><?php echo absint( $summary['active_buckets'][ $policy_key ] ?? 0 ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<h2><?php esc_html_e( 'All configured request policies', 'auto-dealership-core' ); ?></h2>
			<p><?php esc_html_e( 'This table is the administrative view of PublicRequestGuard::POLICIES. It includes account, network, registration, recovery, application-password and portal limits, even when a policy is not an anonymous REST route.', 'auto-dealership-core' ); ?></p>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Policy', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Purpose / scope', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Limit', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Window (seconds)', 'auto-dealership-core' ); ?></th><th><?php esc_html_e( 'Active buckets', 'auto-dealership-core' ); ?></th></tr></thead><tbody>
			<?php foreach ( $summary['policies'] as $policy_key => $policy ) : ?>
				<tr data-policy-key="<?php echo esc_attr( $policy_key ); ?>"><td><code><?php echo esc_html( $policy_key ); ?></code></td><td><?php echo esc_html( $policy_labels[ $policy_key ] ?? __( 'Configured request policy', 'auto-dealership-core' ) ); ?></td><td><?php echo absint( $policy['limit'] ); ?></td><td><?php echo absint( $policy['window'] ); ?></td><td><?php echo absint( $summary['active_buckets'][ $policy_key ] ?? 0 ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<h2><?php esc_html_e( 'Runtime status', 'auto-dealership-core' ); ?></h2>
			<dl>
				<dt><?php esc_html_e( 'Atomic request-limit storage', 'auto-dealership-core' ); ?></dt><dd><?php echo esc_html( Schema::is_ready() ? __( 'Ready', 'auto-dealership-core' ) : __( 'Not ready', 'auto-dealership-core' ) ); ?></dd>
				<dt><?php esc_html_e( 'Trusted proxy rules declared', 'auto-dealership-core' ); ?></dt><dd><?php echo absint( $summary['trusted_proxy_rules'] ); ?> <span class="description"><?php esc_html_e( '(configuration count only; does not validate proxy behavior)', 'auto-dealership-core' ); ?></span></dd>
				<dt><?php esc_html_e( 'Bounded cleanup schedule (site timezone)', 'auto-dealership-core' ); ?></dt><dd><?php echo esc_html( $next ? wp_date( 'Y-m-d H:i T', $next ) : __( 'Not scheduled', 'auto-dealership-core' ) ); ?></dd>
				<dt><?php esc_html_e( 'Last cleanup (site timezone)', 'auto-dealership-core' ); ?></dt><dd><?php echo esc_html( $finished ? wp_date( 'Y-m-d H:i T', $finished ) : __( 'Not run yet', 'auto-dealership-core' ) ); ?></dd>
				<dt><?php esc_html_e( 'Cleanup age', 'auto-dealership-core' ); ?></dt><dd><?php echo esc_html( $cleanup_age ?: '—' ); ?></dd>
				<dt><?php esc_html_e( 'Last cleanup result', 'auto-dealership-core' ); ?></dt><dd><code><?php echo esc_html( $cleanup_result ); ?></code></dd>
			</dl>
		</div>
		<?php
	}

	private static function timestamp( $value ): int {
		if ( is_numeric( $value ) ) { return max( 0, (int) $value ); }
		if ( ! is_string( $value ) || '' === trim( $value ) ) { return 0; }
		$parsed = strtotime( trim( $value ) . ' UTC' );
		return false === $parsed ? 0 : max( 0, (int) $parsed );
	}

	private static function policy_labels(): array {
		return array(
			'intake'                 => __( 'Public lead intake', 'auto-dealership-core' ),
			'public_read'            => __( 'Public read access', 'auto-dealership-core' ),
			'account_auth'           => __( 'Account password authentication', 'auto-dealership-core' ),
			'application_auth'       => __( 'Application password authentication', 'auto-dealership-core' ),
			'auth_network'           => __( 'Password authentication network ceiling', 'auto-dealership-core' ),
			'application_network'    => __( 'Application password network ceiling', 'auto-dealership-core' ),
			'account_register'       => __( 'Account registration', 'auto-dealership-core' ),
			'registration_network'   => __( 'Registration network ceiling', 'auto-dealership-core' ),
			'email_verification'     => __( 'Email verification', 'auto-dealership-core' ),
			'verification_network'   => __( 'Verification network ceiling', 'auto-dealership-core' ),
			'recovery_network'       => __( 'Password recovery network ceiling', 'auto-dealership-core' ),
			'password_recovery'      => __( 'Password recovery account limit', 'auto-dealership-core' ),
			'email_send'             => __( 'Verification email sending', 'auto-dealership-core' ),
			'portal_message'         => __( 'Portal messages', 'auto-dealership-core' ),
			'portal_context'         => __( 'Portal context', 'auto-dealership-core' ),
			'portal_review'          => __( 'Portal reviews', 'auto-dealership-core' ),
			'portal_presence'        => __( 'Portal presence', 'auto-dealership-core' ),
		);
	}
}
