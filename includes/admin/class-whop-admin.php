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

		// Product data tabs.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_data_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'add_product_data_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_meta' ) );

		// Settings link.
		add_filter( 'plugin_action_links_' . WHOP_GATEWAY_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_whop_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_whop_sync_products', array( $this, 'ajax_sync_products' ) );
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
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'whop_admin_nonce' ),
				'i18n'           => array(
					'testing'        => __( 'Testing...', 'whop-payment-gateway' ),
					'syncing'        => __( 'Syncing...', 'whop-payment-gateway' ),
					'success'        => __( 'Success!', 'whop-payment-gateway' ),
					'error'          => __( 'Error:', 'whop-payment-gateway' ),
					'confirmClear'   => __( 'Are you sure you want to clear all logs?', 'whop-payment-gateway' ),
					'confirmRetry'   => __( 'Are you sure you want to retry this sync?', 'whop-payment-gateway' ),
					'confirmDelete'  => __( 'Are you sure you want to delete this item?', 'whop-payment-gateway' ),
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
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=whop-gateway&tab=sync-queue' ) ); ?>" 
				   class="nav-tab <?php echo 'sync-queue' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Sync Queue', 'whop-payment-gateway' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=whop-gateway&tab=webhooks' ) ); ?>" 
				   class="nav-tab <?php echo 'webhooks' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Webhooks', 'whop-payment-gateway' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=whop-gateway&tab=products' ) ); ?>" 
				   class="nav-tab <?php echo 'products' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Product Mapping', 'whop-payment-gateway' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' ) ); ?>" 
				   class="nav-tab">
					<?php esc_html_e( 'Settings', 'whop-payment-gateway' ); ?>
				</a>
			</nav>

			<div class="whop-admin-content">
				<?php
				switch ( $current_tab ) {
					case 'sync-queue':
						$this->render_sync_queue_tab();
						break;

					case 'webhooks':
						$this->render_webhooks_tab();
						break;

					case 'products':
						$this->render_products_tab();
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
		$sync_queue = new Whop_Sync_Queue();
		$stats      = $sync_queue->get_queue_stats();
		$gateway    = WC()->payment_gateways()->payment_gateways()['whop'] ?? null;
		?>
		<div class="whop-dashboard">
			<div class="whop-dashboard-grid">
				<!-- Connection Status -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Connection Status', 'whop-payment-gateway' ); ?></h3>
					<?php $this->render_connection_status(); ?>
				</div>

				<!-- Sync Statistics -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Sync Queue', 'whop-payment-gateway' ); ?></h3>
					<div class="whop-stats">
						<div class="whop-stat">
							<span class="whop-stat-value"><?php echo esc_html( $stats['pending'] ); ?></span>
							<span class="whop-stat-label"><?php esc_html_e( 'Pending', 'whop-payment-gateway' ); ?></span>
						</div>
						<div class="whop-stat">
							<span class="whop-stat-value"><?php echo esc_html( $stats['processing'] ); ?></span>
							<span class="whop-stat-label"><?php esc_html_e( 'Processing', 'whop-payment-gateway' ); ?></span>
						</div>
						<div class="whop-stat whop-stat-success">
							<span class="whop-stat-value"><?php echo esc_html( $stats['completed'] ); ?></span>
							<span class="whop-stat-label"><?php esc_html_e( 'Completed', 'whop-payment-gateway' ); ?></span>
						</div>
						<div class="whop-stat whop-stat-error">
							<span class="whop-stat-value"><?php echo esc_html( $stats['failed'] ); ?></span>
							<span class="whop-stat-label"><?php esc_html_e( 'Failed', 'whop-payment-gateway' ); ?></span>
						</div>
					</div>
				</div>

				<!-- Quick Actions -->
				<div class="whop-card">
					<h3><?php esc_html_e( 'Quick Actions', 'whop-payment-gateway' ); ?></h3>
					<div class="whop-actions">
						<button type="button" id="whop-test-connection" class="button button-secondary">
							<?php esc_html_e( 'Test Connection', 'whop-payment-gateway' ); ?>
						</button>
						<button type="button" id="whop-sync-products" class="button button-secondary">
							<?php esc_html_e( 'Sync Products', 'whop-payment-gateway' ); ?>
						</button>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ); ?>" class="button button-secondary">
							<?php esc_html_e( 'View Logs', 'whop-payment-gateway' ); ?>
						</a>
					</div>
					<div id="whop-action-result" class="whop-action-result"></div>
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
				echo sprintf( esc_html__( 'Connected: %s', 'whop-payment-gateway' ), '<strong>' . esc_html( $company['title'] ?? $company['id'] ) . '</strong>' );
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
	 * Render sync queue tab.
	 */
	private function render_sync_queue_tab() {
		$sync_queue = new Whop_Sync_Queue();
		$items      = $sync_queue->get_pending_items( 100 );
		$stats      = $sync_queue->get_queue_stats();
		?>
		<div class="whop-sync-queue">
			<div class="whop-card-header">
				<h2><?php esc_html_e( 'Sync Queue', 'whop-payment-gateway' ); ?></h2>
				<div class="whop-queue-stats">
					<span class="whop-badge whop-badge-pending"><?php echo esc_html( $stats['pending'] ); ?> <?php esc_html_e( 'Pending', 'whop-payment-gateway' ); ?></span>
					<span class="whop-badge whop-badge-failed"><?php echo esc_html( $stats['failed'] ); ?> <?php esc_html_e( 'Failed', 'whop-payment-gateway' ); ?></span>
				</div>
			</div>

			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No pending or failed sync items.', 'whop-payment-gateway' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Entity', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Action', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Status', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Error', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Next Retry', 'whop-payment-gateway' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'whop-payment-gateway' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td><?php echo esc_html( $item->id ); ?></td>
								<td>
									<?php
									$entity_link = '';
									if ( 'order' === $item->entity_type ) {
										$entity_link = admin_url( 'post.php?post=' . $item->entity_id . '&action=edit' );
									} elseif ( 'subscription' === $item->entity_type ) {
										$entity_link = admin_url( 'post.php?post=' . $item->entity_id . '&action=edit' );
									}

									if ( $entity_link ) {
										echo '<a href="' . esc_url( $entity_link ) . '">';
									}
									echo esc_html( ucfirst( $item->entity_type ) ) . ' #' . esc_html( $item->entity_id );
									if ( $entity_link ) {
										echo '</a>';
									}
									?>
								</td>
								<td><?php echo esc_html( $item->action ); ?></td>
								<td>
									<?php
									$status_class = 'pending' === $item->status ? 'warning' : 'error';
									echo '<span class="whop-status-badge whop-status-' . esc_attr( $status_class ) . '">' . esc_html( $item->status ) . '</span>';
									?>
								</td>
								<td><?php echo esc_html( $item->attempts ); ?>/<?php echo esc_html( Whop_Sync_Queue::MAX_ATTEMPTS ); ?></td>
								<td><?php echo esc_html( $item->error_message ?: '-' ); ?></td>
								<td>
									<?php
									if ( $item->next_retry_at ) {
										echo esc_html( human_time_diff( strtotime( $item->next_retry_at ), current_time( 'timestamp' ) ) );
									} else {
										echo '-';
									}
									?>
								</td>
								<td>
									<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'whop_retry_sync', $item->id ), 'whop_retry_sync' ) ); ?>" class="button button-small">
										<?php esc_html_e( 'Retry', 'whop-payment-gateway' ); ?>
									</a>
									<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'whop_delete_sync', $item->id ), 'whop_delete_sync' ) ); ?>" class="button button-small whop-delete-btn">
										<?php esc_html_e( 'Delete', 'whop-payment-gateway' ); ?>
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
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
	 * Render products tab.
	 */
	private function render_products_tab() {
		// Get Whop products.
		$api_client   = new Whop_API_Client();
		$whop_products = array();
		$whop_plans    = array();

		try {
			$products_result = $api_client->get_products();
			if ( ! is_wp_error( $products_result ) && isset( $products_result['data'] ) ) {
				$whop_products = $products_result['data'];
			}

			$plans_result = $api_client->get_plans();
			if ( ! is_wp_error( $plans_result ) && isset( $plans_result['data'] ) ) {
				$whop_plans = $plans_result['data'];
			}
		} catch ( Exception $e ) {
			// Silent fail.
		}

		// Get WooCommerce products with Whop mapping.
		$wc_products = wc_get_products(
			array(
				'limit'      => -1,
				'status'     => 'publish',
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => '_whop_product_id',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_whop_plan_id',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		?>
		<div class="whop-products">
			<div class="whop-card">
				<h3><?php esc_html_e( 'Product Mapping', 'whop-payment-gateway' ); ?></h3>
				<p><?php esc_html_e( 'Map WooCommerce products to Whop products and plans.', 'whop-payment-gateway' ); ?></p>
				<p class="description"><?php esc_html_e( 'You can configure product mapping in the product edit page under the "Whop" tab.', 'whop-payment-gateway' ); ?></p>
			</div>

			<div class="whop-card">
				<h3><?php esc_html_e( 'Mapped Products', 'whop-payment-gateway' ); ?></h3>
				<?php if ( empty( $wc_products ) ) : ?>
					<p><?php esc_html_e( 'No products mapped yet.', 'whop-payment-gateway' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'WC Product', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Whop Product ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Whop Plan ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Actions', 'whop-payment-gateway' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $wc_products as $product ) : ?>
								<tr>
									<td>
										<a href="<?php echo esc_url( get_edit_post_link( $product->get_id() ) ); ?>">
											<?php echo esc_html( $product->get_name() ); ?>
										</a>
									</td>
									<td><code><?php echo esc_html( $product->get_meta( '_whop_product_id' ) ?: '-' ); ?></code></td>
									<td><code><?php echo esc_html( $product->get_meta( '_whop_plan_id' ) ?: '-' ); ?></code></td>
									<td>
										<a href="<?php echo esc_url( get_edit_post_link( $product->get_id() ) ); ?>" class="button button-small">
											<?php esc_html_e( 'Edit', 'whop-payment-gateway' ); ?>
										</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $whop_products ) ) : ?>
				<div class="whop-card">
					<h3><?php esc_html_e( 'Available Whop Products', 'whop-payment-gateway' ); ?></h3>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Name', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Status', 'whop-payment-gateway' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $whop_products as $product ) : ?>
								<tr>
									<td><?php echo esc_html( $product['name'] ?? $product['id'] ); ?></td>
									<td><code><?php echo esc_html( $product['id'] ); ?></code></td>
									<td><?php echo esc_html( $product['visibility'] ?? '-' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $whop_plans ) ) : ?>
				<div class="whop-card">
					<h3><?php esc_html_e( 'Available Whop Plans', 'whop-payment-gateway' ); ?></h3>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Name', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'ID', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Price', 'whop-payment-gateway' ); ?></th>
								<th><?php esc_html_e( 'Billing Period', 'whop-payment-gateway' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $whop_plans as $plan ) : ?>
								<tr>
									<td><?php echo esc_html( $plan['internal_notes'] ?? $plan['id'] ); ?></td>
									<td><code><?php echo esc_html( $plan['id'] ); ?></code></td>
									<td>
										<?php
										$amount   = $plan['base_currency_price'] ?? $plan['initial_price'] ?? 0;
										$currency = $plan['currency'] ?? 'USD';
										echo esc_html( wc_price( $amount / 100, array( 'currency' => strtoupper( $currency ) ) ) );
										?>
									</td>
									<td>
										<?php
										$period = $plan['renewal_period'] ?? '-';
										echo esc_html( $period );
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Add product data tab.
	 *
	 * @param array $tabs Product data tabs.
	 * @return array
	 */
	public function add_product_data_tab( $tabs ) {
		$tabs['whop'] = array(
			'label'    => __( 'Whop', 'whop-payment-gateway' ),
			'target'   => 'whop_product_data',
			'class'    => array(),
			'priority' => 80,
		);

		return $tabs;
	}

	/**
	 * Add product data panel.
	 */
	public function add_product_data_panel() {
		global $post;

		echo '<div id="whop_product_data" class="panel woocommerce_options_panel">';

		woocommerce_wp_text_input(
			array(
				'id'          => '_whop_product_id',
				'label'       => __( 'Whop Product ID', 'whop-payment-gateway' ),
				'description' => __( 'Enter the Whop product ID to link with this WooCommerce product.', 'whop-payment-gateway' ),
				'desc_tip'    => true,
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => '_whop_plan_id',
				'label'       => __( 'Whop Plan ID', 'whop-payment-gateway' ),
				'description' => __( 'Enter the Whop plan ID for subscription products.', 'whop-payment-gateway' ),
				'desc_tip'    => true,
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => '_whop_auto_sync',
				'label'       => __( 'Auto Sync', 'whop-payment-gateway' ),
				'description' => __( 'Automatically sync orders for this product to Whop.', 'whop-payment-gateway' ),
				'default'     => 'yes',
			)
		);

		echo '</div>';
	}

	/**
	 * Save product meta.
	 *
	 * @param int $post_id Product ID.
	 */
	public function save_product_meta( $post_id ) {
		$product = wc_get_product( $post_id );

		if ( ! $product ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_POST['_whop_product_id'] ) ) {
			$product->update_meta_data( '_whop_product_id', sanitize_text_field( wp_unslash( $_POST['_whop_product_id'] ) ) );
		}

		if ( isset( $_POST['_whop_plan_id'] ) ) {
			$product->update_meta_data( '_whop_plan_id', sanitize_text_field( wp_unslash( $_POST['_whop_plan_id'] ) ) );
		}

		$auto_sync = isset( $_POST['_whop_auto_sync'] ) ? 'yes' : 'no';
		$product->update_meta_data( '_whop_auto_sync', $auto_sync );
		// phpcs:enable

		$product->save();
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
	 * AJAX: Sync products.
	 */
	public function ajax_sync_products() {
		check_ajax_referer( 'whop_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'whop-payment-gateway' ) );
		}

		try {
			$api_client = new Whop_API_Client();
			$products   = $api_client->get_products();

			if ( is_wp_error( $products ) ) {
				wp_send_json_error( $products->get_error_message() );
			}

			$plans = $api_client->get_plans();

			wp_send_json_success(
				array(
					'message'  => sprintf(
						/* translators: 1: Number of products, 2: Number of plans */
						__( 'Synced %1$d products and %2$d plans from Whop.', 'whop-payment-gateway' ),
						count( $products['data'] ?? array() ),
						count( $plans['data'] ?? array() )
					),
					'products' => $products['data'] ?? array(),
					'plans'    => $plans['data'] ?? array(),
				)
			);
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
