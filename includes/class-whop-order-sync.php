<?php
/**
 * Order Sync Class
 *
 * Handles synchronization of WooCommerce orders to Whop payments.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Order_Sync Class.
 */
class Whop_Order_Sync {

	/**
	 * Logger instance.
	 *
	 * @var Whop_Logger
	 */
	private $logger;

	/**
	 * API client instance.
	 *
	 * @var Whop_API_Client
	 */
	private $api_client;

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
		// Order payment completed.
		add_action( 'woocommerce_payment_complete', array( $this, 'sync_on_payment_complete' ), 10, 1 );

		// Order status changes.
		add_action( 'woocommerce_order_status_completed', array( $this, 'sync_on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'sync_on_order_refunded' ), 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'sync_on_order_cancelled' ), 10, 1 );

		// Refund created.
		add_action( 'woocommerce_order_refunded', array( $this, 'sync_refund_to_whop' ), 10, 2 );

		// Add meta box for sync status.
		add_action( 'add_meta_boxes', array( $this, 'add_sync_meta_box' ) );

		// AJAX handlers for manual sync.
		add_action( 'wp_ajax_whop_sync_order', array( $this, 'ajax_sync_order' ) );
	}

	/**
	 * Get logger instance.
	 *
	 * @return Whop_Logger
	 */
	private function get_logger() {
		if ( null === $this->logger ) {
			$this->logger = whop_gateway()->get_logger();
		}
		return $this->logger;
	}

	/**
	 * Get API client instance.
	 *
	 * @return Whop_API_Client
	 */
	private function get_api_client() {
		if ( null === $this->api_client ) {
			$this->api_client = whop_gateway()->get_api_client();
		}
		return $this->api_client;
	}

	/**
	 * Check if order is using Whop gateway.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function is_whop_order( $order ) {
		return 'whop' === $order->get_payment_method();
	}

	/**
	 * Sync order on payment complete.
	 *
	 * @param int $order_id Order ID.
	 */
	public function sync_on_payment_complete( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! $this->is_whop_order( $order ) ) {
			return;
		}

		$this->sync_order_to_whop( $order );
	}

	/**
	 * Sync order on completed status.
	 *
	 * @param int $order_id Order ID.
	 */
	public function sync_on_order_completed( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! $this->is_whop_order( $order ) ) {
			return;
		}

		// Only sync if not already synced.
		$sync_status = $order->get_meta( '_whop_sync_status' );
		if ( 'synced' !== $sync_status ) {
			$this->sync_order_to_whop( $order );
		}
	}

	/**
	 * Sync order on refunded status.
	 *
	 * @param int $order_id Order ID.
	 */
	public function sync_on_order_refunded( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! $this->is_whop_order( $order ) ) {
			return;
		}

		$payment_id = $order->get_meta( '_whop_payment_id' );
		if ( empty( $payment_id ) ) {
			return;
		}

		// Full refund is handled by sync_refund_to_whop.
		$order->update_meta_data( '_whop_payment_status', 'refunded' );
		$order->save();
	}

	/**
	 * Sync order on cancelled status.
	 *
	 * @param int $order_id Order ID.
	 */
	public function sync_on_order_cancelled( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! $this->is_whop_order( $order ) ) {
			return;
		}

		$order->update_meta_data( '_whop_payment_status', 'cancelled' );
		$order->save();

		$this->get_logger()->log_sync( 'order', $order_id, 'cancelled', 'success' );
	}

	/**
	 * Sync order to Whop.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool|WP_Error
	 */
	public function sync_order_to_whop( $order ) {
		$order_id = $order->get_id();

		$this->get_logger()->log_sync( 'order', $order_id, 'sync', 'started' );

		try {
			// Check if already synced.
			$payment_id = $order->get_meta( '_whop_payment_id' );
			if ( ! empty( $payment_id ) ) {
				$this->get_logger()->log_sync( 'order', $order_id, 'sync', 'skipped', 'Already synced' );
				return true;
			}

			// Check API configuration.
			if ( ! $this->get_api_client()->is_configured() ) {
				throw new Exception( 'Whop API not configured' );
			}

			// Get or create Whop user.
			$whop_user = $this->ensure_whop_user( $order );

			// Create payment data.
			$payment_data = $this->transform_order_to_payment_data( $order, $whop_user );

			// Create payment in Whop.
			$response = $this->get_api_client()->create_payment( $payment_data );

			if ( isset( $response['id'] ) ) {
				// Save Whop payment ID.
				$order->update_meta_data( '_whop_payment_id', $response['id'] );
				$order->update_meta_data( '_whop_member_id', $whop_user['id'] ?? '' );
				$order->update_meta_data( '_whop_payment_status', $response['status'] ?? 'created' );
				$order->update_meta_data( '_whop_sync_status', 'synced' );
				$order->update_meta_data( '_whop_last_sync', time() );
				$order->save();

				$order->add_order_note(
					sprintf(
						/* translators: %s: Whop payment ID */
						__( 'Order synced to Whop. Payment ID: %s', 'whop-payment-gateway' ),
						$response['id']
					)
				);

				$this->get_logger()->log_sync( 'order', $order_id, 'sync', 'success', 'Payment ID: ' . $response['id'] );

				return true;
			}

			throw new Exception( 'Invalid response from Whop API' );

		} catch ( Exception $e ) {
			$order->update_meta_data( '_whop_sync_status', 'failed' );
			$order->update_meta_data( '_whop_sync_error', $e->getMessage() );
			$order->save();

			$order->add_order_note(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to sync order to Whop: %s', 'whop-payment-gateway' ),
					$e->getMessage()
				)
			);

			$this->get_logger()->log_sync( 'order', $order_id, 'sync', 'failed', $e->getMessage() );

			// Queue for retry.
			$this->queue_for_retry( $order_id, 'order', 'sync', $e->getMessage() );

			return new WP_Error( 'whop_sync_failed', $e->getMessage() );
		}
	}

	/**
	 * Sync refund to Whop.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public function sync_refund_to_whop( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );

		if ( ! $order || ! $refund || ! $this->is_whop_order( $order ) ) {
			return;
		}

		$payment_id = $order->get_meta( '_whop_payment_id' );
		if ( empty( $payment_id ) ) {
			return;
		}

		// Check if already synced.
		$whop_refund_id = $refund->get_meta( '_whop_refund_id' );
		if ( ! empty( $whop_refund_id ) ) {
			return;
		}

		try {
			$refund_amount = abs( $refund->get_total() );
			$refund_reason = $refund->get_reason();

			$response = $this->get_api_client()->refund_payment(
				$payment_id,
				$refund_amount,
				$refund_reason
			);

			if ( isset( $response['id'] ) ) {
				$refund->update_meta_data( '_whop_refund_id', $response['id'] );
				$refund->save();

				$order->add_order_note(
					sprintf(
						/* translators: 1: Refund amount, 2: Whop refund ID */
						__( 'Refund of %1$s synced to Whop. Refund ID: %2$s', 'whop-payment-gateway' ),
						wc_price( $refund_amount ),
						$response['id']
					)
				);

				$this->get_logger()->log_sync( 'refund', $refund_id, 'sync', 'success' );
			}
		} catch ( Exception $e ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Error message */
					__( 'Failed to sync refund to Whop: %s', 'whop-payment-gateway' ),
					$e->getMessage()
				)
			);

			$this->get_logger()->log_sync( 'refund', $refund_id, 'sync', 'failed', $e->getMessage() );
		}
	}

	/**
	 * Ensure Whop user exists.
	 *
	 * @param WC_Order $order Order object.
	 * @return array Whop user data.
	 * @throws Exception If user creation fails.
	 */
	private function ensure_whop_user( $order ) {
		$email = $order->get_billing_email();
		$name  = $order->get_formatted_billing_full_name();

		$response = $this->get_api_client()->get_or_create_user( $email, $name );

		if ( ! isset( $response['id'] ) ) {
			throw new Exception( 'Failed to get or create Whop user' );
		}

		return $response;
	}

	/**
	 * Transform order to payment data.
	 *
	 * @param WC_Order $order     Order object.
	 * @param array    $whop_user Whop user data.
	 * @return array Payment data for Whop API.
	 */
	private function transform_order_to_payment_data( $order, $whop_user ) {
		$currency = $order->get_currency();
		$total    = $order->get_total();
		$plan_id  = $order->get_meta( '_whop_plan_id' );

		if ( empty( $plan_id ) ) {
			$gateway_settings = get_option( 'woocommerce_whop_settings', array() );
			$plan_id = isset( $gateway_settings['default_plan_id'] ) ? $gateway_settings['default_plan_id'] : '';
		}

		$data = array(
			'user_id'  => $whop_user['id'],
			'amount'   => $this->get_api_client()->to_cents( $total ),
			'currency' => strtolower( $currency ),
			'metadata' => array(
				'wc_order_id'     => $order->get_id(),
				'wc_order_number' => $order->get_order_number(),
				'source'          => 'woocommerce',
			),
		);

		if ( ! empty( $plan_id ) ) {
			$data['plan_id'] = $plan_id;
		}

		/**
		 * Filter payment data before sending to Whop.
		 *
		 * @param array    $data  Payment data.
		 * @param WC_Order $order Order object.
		 */
		return apply_filters( 'whop_gateway_payment_data', $data, $order );
	}

	/**
	 * Queue order for retry sync.
	 *
	 * @param int    $order_id      Order ID.
	 * @param string $entity_type   Entity type.
	 * @param string $action        Action.
	 * @param string $error_message Error message.
	 */
	private function queue_for_retry( $order_id, $entity_type, $action, $error_message ) {
		global $wpdb;

		// Check if already in queue.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}whop_sync_queue 
				WHERE entity_type = %s AND entity_id = %d AND status = 'pending'",
				$entity_type,
				$order_id
			)
		);

		if ( $existing ) {
			return;
		}

		$wpdb->insert(
			$wpdb->prefix . 'whop_sync_queue',
			array(
				'entity_type'   => $entity_type,
				'entity_id'     => $order_id,
				'action'        => $action,
				'payload'       => wp_json_encode( array( 'order_id' => $order_id ) ),
				'status'        => 'pending',
				'error_message' => $error_message,
				'created_at'    => current_time( 'mysql' ),
				'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ), // 5 minutes.
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Add sync status meta box.
	 */
	public function add_sync_meta_box() {
		$screen = wc_get_container()->get( \Automattic\WooCommerce\Internal\Admin\Orders\PageController::class )->get_current_screen_id();

		add_meta_box(
			'whop_sync_status',
			__( 'Whop Sync Status', 'whop-payment-gateway' ),
			array( $this, 'render_sync_meta_box' ),
			$screen,
			'side',
			'default'
		);

		// Also add for legacy order screen.
		add_meta_box(
			'whop_sync_status',
			__( 'Whop Sync Status', 'whop-payment-gateway' ),
			array( $this, 'render_sync_meta_box' ),
			'shop_order',
			'side',
			'default'
		);
	}

	/**
	 * Render sync status meta box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object.
	 */
	public function render_sync_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order || ! $this->is_whop_order( $order ) ) {
			echo '<p>' . esc_html__( 'This order is not using Whop payment gateway.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		$payment_id     = $order->get_meta( '_whop_payment_id' );
		$member_id      = $order->get_meta( '_whop_member_id' );
		$sync_status    = $order->get_meta( '_whop_sync_status' );
		$payment_status = $order->get_meta( '_whop_payment_status' );
		$last_sync      = $order->get_meta( '_whop_last_sync' );
		$sync_error     = $order->get_meta( '_whop_sync_error' );

		$status_class = 'synced' === $sync_status ? 'status-synced' : ( 'failed' === $sync_status ? 'status-failed' : 'status-pending' );
		?>
		<style>
			.whop-sync-info { margin-bottom: 10px; }
			.whop-sync-info label { font-weight: bold; display: block; margin-bottom: 3px; }
			.whop-sync-info span { word-break: break-all; }
			.status-synced { color: #46b450; }
			.status-failed { color: #dc3232; }
			.status-pending { color: #ffb900; }
		</style>
		<div class="whop-sync-info">
			<label><?php esc_html_e( 'Sync Status:', 'whop-payment-gateway' ); ?></label>
			<span class="<?php echo esc_attr( $status_class ); ?>">
				<?php echo esc_html( ucfirst( $sync_status ?: 'pending' ) ); ?>
			</span>
		</div>
		<?php if ( $payment_id ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Whop Payment ID:', 'whop-payment-gateway' ); ?></label>
				<span><code><?php echo esc_html( $payment_id ); ?></code></span>
			</div>
		<?php endif; ?>
		<?php if ( $member_id ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Whop Member ID:', 'whop-payment-gateway' ); ?></label>
				<span><code><?php echo esc_html( $member_id ); ?></code></span>
			</div>
		<?php endif; ?>
		<?php if ( $payment_status ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Payment Status:', 'whop-payment-gateway' ); ?></label>
				<span><?php echo esc_html( ucfirst( $payment_status ) ); ?></span>
			</div>
		<?php endif; ?>
		<?php if ( $last_sync ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Last Sync:', 'whop-payment-gateway' ); ?></label>
				<span><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_sync ) ); ?></span>
			</div>
		<?php endif; ?>
		<?php if ( $sync_error ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Last Error:', 'whop-payment-gateway' ); ?></label>
				<span class="status-failed"><?php echo esc_html( $sync_error ); ?></span>
			</div>
		<?php endif; ?>
		<p>
			<button type="button" class="button whop-sync-order" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>">
				<?php esc_html_e( 'Sync to Whop', 'whop-payment-gateway' ); ?>
			</button>
		</p>
		<script>
		jQuery(document).ready(function($) {
			$('.whop-sync-order').on('click', function() {
				var $btn = $(this);
				var orderId = $btn.data('order-id');
				
				$btn.prop('disabled', true).text('<?php esc_html_e( 'Syncing...', 'whop-payment-gateway' ); ?>');
				
				$.post(ajaxurl, {
					action: 'whop_sync_order',
					order_id: orderId,
					nonce: '<?php echo esc_js( wp_create_nonce( 'whop_sync_order' ) ); ?>'
				}, function(response) {
					if (response.success) {
						alert('<?php esc_html_e( 'Order synced successfully!', 'whop-payment-gateway' ); ?>');
						location.reload();
					} else {
						alert(response.data || '<?php esc_html_e( 'Sync failed. Please check the logs.', 'whop-payment-gateway' ); ?>');
						$btn.prop('disabled', false).text('<?php esc_html_e( 'Sync to Whop', 'whop-payment-gateway' ); ?>');
					}
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * AJAX handler for manual order sync.
	 */
	public function ajax_sync_order() {
		check_ajax_referer( 'whop_sync_order', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'whop-payment-gateway' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_send_json_error( __( 'Order not found.', 'whop-payment-gateway' ) );
		}

		// Clear previous sync status to force re-sync.
		$order->delete_meta_data( '_whop_payment_id' );
		$order->delete_meta_data( '_whop_sync_status' );
		$order->delete_meta_data( '_whop_sync_error' );
		$order->save();

		$result = $this->sync_order_to_whop( $order );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();
	}

	/**
	 * Get Whop payment ID for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return string|false
	 */
	public function get_whop_payment_id( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}
		return $order->get_meta( '_whop_payment_id' );
	}

	/**
	 * Save Whop payment ID for an order.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $payment_id Whop payment ID.
	 */
	public function save_whop_payment_id( $order_id, $payment_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( '_whop_payment_id', $payment_id );
		$order->save();
	}
}
