<?php
/**
 * Admin Class
 *
 * Handles all admin functionality for Whop Payment Gateway.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Admin Class.
 */
class Whop_Admin {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Admin menu.
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ), 99 );

		// Admin scripts and styles.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// Settings link.
		add_filter( 'plugin_action_links_' . WHOP_GATEWAY_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_whop_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_whop_clear_logs', array( $this, 'ajax_clear_logs' ) );
	}

	/**
	 * Add admin menu.
	 */
	public function add_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Whop Gateway', 'whop-payment-gateway' ),
			__( 'Whop Gateway', 'whop-payment-gateway' ),
			'manage_woocommerce',
			'whop-gateway',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Enqueue admin scripts and styles.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_scripts( $hook ) {
		// Only load on Whop pages.
		if ( 'woocommerce_page_whop-gateway' !== $hook && 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'whop-admin',
			WHOP_GATEWAY_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			WHOP_GATEWAY_VERSION
		);

		wp_enqueue_script(
			'whop-admin',
			WHOP_GATEWAY_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			WHOP_GATEWAY_VERSION,
			true
		);

		wp_localize_script(
			'whop-admin',
			'whopAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'whop_admin_nonce' ),
				'i18n'    => array(
					'testing'      => __( 'Testing...', 'whop-payment-gateway' ),
					'success'      => __( 'Success!', 'whop-payment-gateway' ),
					'error'        => __( 'Error:', 'whop-payment-gateway' ),
					'confirmClear' => __( 'Are you sure you want to clear all logs?', 'whop-payment-gateway' ),
				),
			)
		);
	}

	/**
	 * Render admin page.
	 */
	public function render_admin_page() {
		$current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		?>
		<div class="wrap whop-admin-wrap">
			<h1><?php esc_html_e( 'Whop Payment Gateway', 'whop-payment-gateway' ); ?></h1>

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=whop-gateway&tab=dashboard' ) ); ?>" 
					class="nav-tab <?php echo 'dashboard' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Dashboard', 'whop-payment-gateway' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=whop-gateway&tab=webhooks' ) ); ?>" 
					class="nav-tab <?php echo 'webhooks' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Webhooks', 'whop-payment-gateway' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' ) ); ?>" 
					class="nav-tab">
					<?php esc_html_e( 'Settings', 'whop-payment-gateway' ); ?>
				</a>
			</nav>

			<div class="whop-admin-content">
				<?php
				switch ( $current_tab ) {
					case 'webhooks':
						$this->render_webhooks_tab();
						break;

					case 'dashboard':
					default:
						$this->render_dashboard_tab();
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render dashboard tab.
	 */
	private function render_dashboard_tab() {
		$gateway = WC()->payment_gateways()->payment_gateways()['whop'] ?? null;
		?>
		<div class="whop-dashboard">
			<div class="whop-dashboard-grid">
				<!-- Connection Status -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Connection Status', 'whop-payment-gateway' ); ?></h3>
					<?php $this->render_connection_status(); ?>
				</div>

				<!-- Quick Actions -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Quick Actions', 'whop-payment-gateway' ); ?></h3>
					<div class="whop-actions">
						<button type="button" id="whop-test-connection" class="button button-secondary">
							<?php esc_html_e( 'Test Connection', 'whop-payment-gateway' ); ?>
						</button>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ); ?>" class="button button-secondary">
							<?php esc_html_e( 'View Logs', 'whop-payment-gateway' ); ?>
						</a>
					</div>
					<div id="whop-action-result" class="whop-action-result"></div>
				</div>

				<!-- Configuration Info -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Configuration', 'whop-payment-gateway' ); ?></h3>
					<?php
					$product_id = $gateway ? $gateway->get_option( 'product_id' ) : '';
					if ( ! empty( $product_id ) ) {
						echo '<p><strong>' . esc_html__( 'Whop Product ID:', 'whop-payment-gateway' ) . '</strong> <code>' . esc_html( $product_id ) . '</code></p>';
						echo '<p class="description">' . esc_html__( 'All WooCommerce orders will create plans under this Whop product.', 'whop-payment-gateway' ) . '</p>';
					} else {
						echo '<p class="whop-status whop-status-warning">' . esc_html__( 'Whop Product ID is not configured.', 'whop-payment-gateway' ) . '</p>';
						echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' ) ) . '" class="button">' . esc_html__( 'Configure Settings', 'whop-payment-gateway' ) . '</a></p>';
					}
					?>
				</div>

				<!-- Recent Activity -->
				<div class="whop-card whop-card-wide">
					<h3><?php esc_html_e( 'Recent Webhook Activity', 'whop-payment-gateway' ); ?></h3>
					<?php $this->render_recent_webhooks(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render connection status.
	 */
	private function render_connection_status() {
		$gateway = WC()->payment_gateways()->payment_gateways()['whop'] ?? null;

		if ( ! $gateway ) {
			echo '<p class="whop-status whop-status-error">' . esc_html__( 'Gateway not loaded.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		$api_key    = $gateway->get_option( 'api_key' );
		$company_id = $gateway->get_option( 'company_id' );

		if ( empty( $api_key ) || empty( $company_id ) ) {
			echo '<p class="whop-status whop-status-warning">' . esc_html__( 'Not configured. Please enter your API credentials.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		try {
			$api_client = new Whop_API_Client();
			$company    = $api_client->get_company();

			if ( ! is_wp_error( $company ) && isset( $company['id'] ) ) {
				echo '<p class="whop-status whop-status-success">';
				/* translators: %s: Company name */
				printf( esc_html__( 'Connected: %s', 'whop-payment-gateway' ), '<strong>' . esc_html( $company['title'] ?? $company['id'] ) . '</strong>' );
				echo '</p>';
				echo '<p><strong>' . esc_html__( 'Company ID:', 'whop-payment-gateway' ) . '</strong> ' . esc_html( $company['id'] ) . '</p>';
			} else {
				echo '<p class="whop-status whop-status-error">' . esc_html__( 'Connection failed. Please check your credentials.', 'whop-payment-gateway' ) . '</p>';
			}
		} catch ( Exception $e ) {
			echo '<p class="whop-status whop-status-error">' . esc_html( $e->getMessage() ) . '</p>';
		}
	}

	/**
	 * Render recent webhooks.
	 */
	private function render_recent_webhooks() {
		global $wpdb;

		$webhooks = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}whop_webhook_logs 
			ORDER BY received_at DESC 
			LIMIT 10"
		);

		if ( empty( $webhooks ) ) {
			echo '<p>' . esc_html__( 'No webhook activity yet.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Event', 'whop-payment-gateway' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'whop-payment-gateway' ) . '</th>';
		echo '<th>' . esc_html__( 'Time', 'whop-payment-gateway' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ( $webhooks as $webhook ) {
			$status_class = 'processed' === $webhook->status ? 'success' : ( 'failed' === $webhook->status ? 'error' : 'warning' );
			echo '<tr>';
			echo '<td><code>' . esc_html( $webhook->event_type ) . '</code></td>';
			echo '<td><span class="whop-status-badge whop-status-' . esc_attr( $status_class ) . '">' . esc_html( $webhook->status ) . '</span></td>';
			echo '<td>' . esc_html( human_time_diff( strtotime( $webhook->received_at ), current_time( 'timestamp' ) ) ) . ' ' . esc_html__( 'ago', 'whop-payment-gateway' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Render webhooks tab.
	 */
	private function render_webhooks_tab() {
		global $wpdb;

		// Handle clear action.
		if ( isset( $_POST['whop_clear_webhooks'] ) && check_admin_referer( 'whop_clear_webhooks' ) ) {
			$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}whop_webhook_logs" );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Webhook logs cleared.', 'whop-payment-gateway' ) . '</p></div>';
		}

		$webhooks = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}whop_webhook_logs 
			ORDER BY received_at DESC 
			LIMIT 100"
		);

		$webhook_url = home_url( '/wc-api/whop_webhook/' );
		?>
		<div class="whop-webhooks">
			<div class="whop-card">
				<h3><?php esc_html_e( 'Webhook Configuration', 'whop-payment-gateway' ); ?></h3>
				<p><?php esc_html_e( 'Configure this URL in your Whop dashboard:', 'whop-payment-gateway' ); ?></p>
				<code class="whop-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
				<p class="description"><?php esc_html_e( 'Events to enable: payment.succeeded, payment.failed, membership.activated, membership.deactivated, refund.created', 'whop-payment-gateway' ); ?></p>
			</div>

			<div class="whop-card">
				<div class="whop-card-header">
					<h3><?php esc_html_e( 'Webhook Logs', 'whop-payment-gateway' ); ?></h3>
					<form method="post" style="display: inline;">
						<?php wp_nonce_field( 'whop_clear_webhooks' ); ?>
						<button type="submit" name="whop_clear_webhooks" class="button button-secondary" onclick="return confirm('<?php esc_attr_e( 'Are you sure?', 'whop-payment-gateway' ); ?>');">
							<?php esc_html_e( 'Clear Logs', 'whop-payment-gateway' ); ?>
						</button>
					</form>
				</div>

				<?php if ( empty( $webhooks ) ) : ?>
					<p><?php esc_html_e( 'No webhook logs yet.', 'whop-payment-gateway' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th style="width: 50px;"><?php esc_html_e( 'ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Event', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Whop ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Status', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Error', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Received', 'whop-payment-gateway' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $webhooks as $webhook ) : ?>
								<tr>
									<td><?php echo esc_html( $webhook->id ); ?></td>
									<td><code><?php echo esc_html( $webhook->event_type ); ?></code></td>
									<td><code><?php echo esc_html( $webhook->whop_event_id ?: '-' ); ?></code></td>
									<td>
										<?php
										$status_class = 'processed' === $webhook->status ? 'success' : ( 'failed' === $webhook->status ? 'error' : 'warning' );
										echo '<span class="whop-status-badge whop-status-' . esc_attr( $status_class ) . '">' . esc_html( $webhook->status ) . '</span>';
										?>
									</td>
									<td><?php echo esc_html( $webhook->error_message ?: '-' ); ?></td>
									<td><?php echo esc_html( $webhook->received_at ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Add plugin action links.
	 *
	 * @param array $links Plugin action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' ),
			__( 'Settings', 'whop-payment-gateway' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * AJAX: Test connection.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'whop_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'whop-payment-gateway' ) );
		}

		try {
			$api_client = new Whop_API_Client();
			$company    = $api_client->get_company();

			if ( is_wp_error( $company ) ) {
				wp_send_json_error( $company->get_error_message() );
			}

			if ( isset( $company['id'] ) ) {
				wp_send_json_success(
					array(
						'message' => sprintf(
							/* translators: %s: Company name */
							__( 'Connected successfully to: %s', 'whop-payment-gateway' ),
							$company['title'] ?? $company['id']
						),
						'company' => $company,
					)
				);
			}

			wp_send_json_error( __( 'Invalid response from Whop API.', 'whop-payment-gateway' ) );
		} catch ( Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * AJAX: Clear logs.
	 */
	public function ajax_clear_logs() {
		check_ajax_referer( 'whop_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'whop-payment-gateway' ) );
		}

		global $wpdb;

		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}whop_webhook_logs" );

		wp_send_json_success( __( 'Logs cleared successfully.', 'whop-payment-gateway' ) );
	}
}
