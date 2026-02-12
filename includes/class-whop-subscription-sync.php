<?php
/**
 * Subscription Sync Class
 *
 * Handles synchronization of WooCommerce Subscriptions to Whop memberships.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Subscription_Sync Class.
 */
class Whop_Subscription_Sync {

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
		// Only initialize if WooCommerce Subscriptions is active.
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			return;
		}

		$this->init_hooks();
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Subscription created.
		add_action( 'woocommerce_checkout_subscription_created', array( $this, 'sync_subscription_created' ), 10, 3 );

		// Subscription status changes.
		add_action( 'woocommerce_subscription_status_active', array( $this, 'sync_subscription_activated' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_on-hold', array( $this, 'sync_subscription_on_hold' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_cancelled', array( $this, 'sync_subscription_cancelled' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_expired', array( $this, 'sync_subscription_expired' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_pending-cancel', array( $this, 'sync_subscription_pending_cancel' ), 10, 1 );

		// Scheduled renewal payment (via Action Scheduler).
		add_action( 'woocommerce_scheduled_subscription_payment_whop', array( $this, 'process_scheduled_payment' ), 10, 2 );

		// Renewal order created.
		add_action( 'wcs_renewal_order_created', array( $this, 'sync_renewal_order' ), 10, 2 );

		// Subscription payment complete.
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( $this, 'sync_renewal_payment_complete' ), 10, 2 );

		// Subscription dates updated.
		add_action( 'woocommerce_subscription_date_updated', array( $this, 'sync_subscription_date_updated' ), 10, 3 );

		// Add meta box for sync status.
		add_action( 'add_meta_boxes', array( $this, 'add_sync_meta_box' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_whop_sync_subscription', array( $this, 'ajax_sync_subscription' ) );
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
	 * Check if subscription is using Whop gateway.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 * @return bool
	 */
	private function is_whop_subscription( $subscription ) {
		return 'whop' === $subscription->get_payment_method();
	}

	/**
	 * Sync subscription created.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 * @param WC_Order        $order        Order object.
	 * @param WC_Cart         $cart         Cart object.
	 */
	public function sync_subscription_created( $subscription, $order, $cart ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$this->create_whop_membership( $subscription );
	}

	/**
	 * Sync subscription activated.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 */
	public function sync_subscription_activated( $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			// Create membership if doesn't exist.
			$this->create_whop_membership( $subscription );
			return;
		}

		try {
			$this->get_api_client()->resume_membership( $membership_id );
			$subscription->update_meta_data( '_whop_membership_status', 'active' );
			$subscription->update_meta_data( '_whop_sync_status', 'synced' );
			$subscription->update_meta_data( '_whop_last_sync', time() );
			$subscription->save();

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'activated', 'success' );
		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'activate', $e->getMessage() );
		}
	}

	/**
	 * Sync subscription on hold (paused).
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 */
	public function sync_subscription_on_hold( $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			return;
		}

		try {
			$this->get_api_client()->pause_membership( $membership_id );
			$subscription->update_meta_data( '_whop_membership_status', 'paused' );
			$subscription->update_meta_data( '_whop_sync_status', 'synced' );
			$subscription->update_meta_data( '_whop_last_sync', time() );
			$subscription->save();

			$subscription->add_order_note(
				__( 'Membership paused in Whop.', 'whop-payment-gateway' )
			);

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'paused', 'success' );
		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'pause', $e->getMessage() );
		}
	}

	/**
	 * Sync subscription cancelled.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 */
	public function sync_subscription_cancelled( $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			return;
		}

		try {
			$this->get_api_client()->cancel_membership( $membership_id, false, 'Cancelled from WooCommerce' );
			$subscription->update_meta_data( '_whop_membership_status', 'cancelled' );
			$subscription->update_meta_data( '_whop_sync_status', 'synced' );
			$subscription->update_meta_data( '_whop_last_sync', time() );
			$subscription->save();

			$subscription->add_order_note(
				__( 'Membership cancelled in Whop.', 'whop-payment-gateway' )
			);

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'cancelled', 'success' );
		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'cancel', $e->getMessage() );
		}
	}

	/**
	 * Sync subscription expired.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 */
	public function sync_subscription_expired( $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			return;
		}

		try {
			$this->get_api_client()->cancel_membership( $membership_id, false, 'Expired from WooCommerce' );
			$subscription->update_meta_data( '_whop_membership_status', 'expired' );
			$subscription->update_meta_data( '_whop_sync_status', 'synced' );
			$subscription->save();

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'expired', 'success' );
		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'expire', $e->getMessage() );
		}
	}

	/**
	 * Sync subscription pending cancellation.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 */
	public function sync_subscription_pending_cancel( $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			return;
		}

		try {
			// Cancel at period end.
			$this->get_api_client()->cancel_membership( $membership_id, true, 'Pending cancellation from WooCommerce' );
			$subscription->update_meta_data( '_whop_membership_status', 'pending_cancel' );
			$subscription->save();

			$subscription->add_order_note(
				__( 'Membership set to cancel at period end in Whop.', 'whop-payment-gateway' )
			);

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'pending_cancel', 'success' );
		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'pending_cancel', $e->getMessage() );
		}
	}

	/**
	 * Process scheduled subscription payment.
	 *
	 * @param float    $amount_to_charge Amount to charge.
	 * @param WC_Order $renewal_order    Renewal order.
	 */
	public function process_scheduled_payment( $amount_to_charge, $renewal_order ) {
		$subscription = wcs_get_subscription( $renewal_order->get_meta( '_subscription_renewal' ) );

		if ( ! $subscription ) {
			$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );
			$subscription  = reset( $subscriptions );
		}

		if ( ! $subscription || ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$this->get_logger()->info(
			sprintf( 'Processing scheduled payment for subscription #%d', $subscription->get_id() )
		);

		try {
			// Get Whop membership.
			$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

			if ( empty( $membership_id ) ) {
				throw new Exception( 'Whop membership ID not found' );
			}

			// Create payment for renewal.
			$whop_user = $this->get_api_client()->get_or_create_user(
				$renewal_order->get_billing_email(),
				$renewal_order->get_formatted_billing_full_name()
			);

			$payment_data = array(
				'user_id'       => $whop_user['id'],
				'membership_id' => $membership_id,
				'amount'        => $this->get_api_client()->to_cents( $amount_to_charge ),
				'currency'      => strtolower( $renewal_order->get_currency() ),
				'metadata'      => array(
					'wc_order_id'        => $renewal_order->get_id(),
					'wc_subscription_id' => $subscription->get_id(),
					'type'               => 'renewal',
				),
			);

			$response = $this->get_api_client()->create_payment( $payment_data );

			if ( isset( $response['id'] ) && in_array( $response['status'], array( 'succeeded', 'completed', 'paid' ), true ) ) {
				$renewal_order->payment_complete( $response['id'] );
				$renewal_order->update_meta_data( '_whop_payment_id', $response['id'] );
				$renewal_order->save();

				$renewal_order->add_order_note(
					sprintf(
						/* translators: %s: Whop payment ID */
						__( 'Renewal payment completed via Whop. Payment ID: %s', 'whop-payment-gateway' ),
						$response['id']
					)
				);

				$this->get_logger()->log_sync( 'renewal', $renewal_order->get_id(), 'payment', 'success' );
			} else {
				throw new Exception( 'Payment not completed. Status: ' . ( $response['status'] ?? 'unknown' ) );
			}
		} catch ( Exception $e ) {
			$renewal_order->update_status(
				'failed',
				sprintf(
					/* translators: %s: Error message */
					__( 'Renewal payment failed: %s', 'whop-payment-gateway' ),
					$e->getMessage()
				)
			);

			$this->get_logger()->log_sync( 'renewal', $renewal_order->get_id(), 'payment', 'failed', $e->getMessage() );
		}
	}

	/**
	 * Sync renewal order created.
	 *
	 * @param WC_Order        $renewal_order Renewal order.
	 * @param WC_Subscription $subscription  Subscription.
	 */
	public function sync_renewal_order( $renewal_order, $subscription ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		// Copy Whop membership ID to renewal order.
		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );
		if ( $membership_id ) {
			$renewal_order->update_meta_data( '_whop_membership_id', $membership_id );
			$renewal_order->save();
		}
	}

	/**
	 * Sync renewal payment complete.
	 *
	 * @param WC_Subscription $subscription  Subscription.
	 * @param WC_Order        $renewal_order Renewal order.
	 */
	public function sync_renewal_payment_complete( $subscription, $renewal_order ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		$subscription->update_meta_data( '_whop_last_payment', time() );
		$subscription->save();

		$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'renewal_complete', 'success' );
	}

	/**
	 * Sync subscription date updated.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $date_type    Date type.
	 * @param string          $datetime     Datetime.
	 */
	public function sync_subscription_date_updated( $subscription, $date_type, $datetime ) {
		if ( ! $this->is_whop_subscription( $subscription ) ) {
			return;
		}

		// Only sync next payment date changes.
		if ( 'next_payment' !== $date_type ) {
			return;
		}

		$membership_id = $this->get_whop_membership_id( $subscription->get_id() );

		if ( empty( $membership_id ) ) {
			return;
		}

		try {
			// Update membership with new billing date if API supports it.
			$this->get_api_client()->update_membership(
				$membership_id,
				array(
					'next_billing_date' => $datetime,
				)
			);

			$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), 'date_updated', 'success' );
		} catch ( Exception $e ) {
			// Date sync is not critical, just log the error.
			$this->get_logger()->debug( 'Failed to sync subscription date: ' . $e->getMessage() );
		}
	}

	/**
	 * Create Whop membership for subscription.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 * @return bool|WP_Error
	 */
	public function create_whop_membership( $subscription ) {
		$subscription_id = $subscription->get_id();

		$this->get_logger()->log_sync( 'subscription', $subscription_id, 'create_membership', 'started' );

		try {
			// Check if already has membership.
			$existing_membership_id = $this->get_whop_membership_id( $subscription_id );
			if ( $existing_membership_id ) {
				return true;
			}

			// Check API configuration.
			if ( ! $this->get_api_client()->is_configured() ) {
				throw new Exception( 'Whop API not configured' );
			}

			// Get or create Whop user.
			$email = $subscription->get_billing_email();
			$name  = $subscription->get_formatted_billing_full_name();

			$whop_user = $this->get_api_client()->get_or_create_user( $email, $name );

			if ( ! isset( $whop_user['id'] ) ) {
				throw new Exception( 'Failed to get or create Whop user' );
			}

			// Get plan ID.
			$plan_id = $this->get_plan_id_for_subscription( $subscription );

			if ( empty( $plan_id ) ) {
				throw new Exception( 'No Whop plan ID configured' );
			}

			// Create membership.
			$membership_data = array(
				'user_id' => $whop_user['id'],
				'plan_id' => $plan_id,
				'status'  => 'active',
				'metadata' => array(
					'wc_subscription_id' => $subscription_id,
					'source'             => 'woocommerce',
				),
			);

			/**
			 * Filter membership data before creating in Whop.
			 *
			 * @param array           $membership_data Membership data.
			 * @param WC_Subscription $subscription    Subscription object.
			 */
			$membership_data = apply_filters( 'whop_gateway_membership_data', $membership_data, $subscription );

			$response = $this->get_api_client()->create_membership( $membership_data );

			if ( isset( $response['id'] ) ) {
				$subscription->update_meta_data( '_whop_membership_id', $response['id'] );
				$subscription->update_meta_data( '_whop_member_id', $whop_user['id'] );
				$subscription->update_meta_data( '_whop_plan_id', $plan_id );
				$subscription->update_meta_data( '_whop_membership_status', 'active' );
				$subscription->update_meta_data( '_whop_sync_status', 'synced' );
				$subscription->update_meta_data( '_whop_last_sync', time() );
				$subscription->save();

				$subscription->add_order_note(
					sprintf(
						/* translators: %s: Whop membership ID */
						__( 'Whop membership created. Membership ID: %s', 'whop-payment-gateway' ),
						$response['id']
					)
				);

				$this->get_logger()->log_sync( 'subscription', $subscription_id, 'create_membership', 'success', 'Membership ID: ' . $response['id'] );

				return true;
			}

			throw new Exception( 'Invalid response from Whop API' );

		} catch ( Exception $e ) {
			$this->handle_sync_error( $subscription, 'create_membership', $e->getMessage() );
			return new WP_Error( 'whop_membership_failed', $e->getMessage() );
		}
	}

	/**
	 * Get plan ID for subscription.
	 *
	 * @param WC_Subscription $subscription Subscription object.
	 * @return string
	 */
	private function get_plan_id_for_subscription( $subscription ) {
		// Check subscription meta first.
		$plan_id = $subscription->get_meta( '_whop_plan_id' );
		if ( ! empty( $plan_id ) ) {
			return $plan_id;
		}

		// Check product meta.
		$items = $subscription->get_items();
		foreach ( $items as $item ) {
			$product  = $item->get_product();
			if ( $product ) {
				$product_plan_id = $product->get_meta( '_whop_plan_id' );
				if ( ! empty( $product_plan_id ) ) {
					return $product_plan_id;
				}
			}
		}

		// Fall back to default.
		$gateway_settings = get_option( 'woocommerce_whop_settings', array() );
		return isset( $gateway_settings['default_plan_id'] ) ? $gateway_settings['default_plan_id'] : '';
	}

	/**
	 * Handle sync error.
	 *
	 * @param WC_Subscription $subscription   Subscription object.
	 * @param string          $action         Action that failed.
	 * @param string          $error_message  Error message.
	 */
	private function handle_sync_error( $subscription, $action, $error_message ) {
		$subscription->update_meta_data( '_whop_sync_status', 'failed' );
		$subscription->update_meta_data( '_whop_sync_error', $error_message );
		$subscription->save();

		$subscription->add_order_note(
			sprintf(
				/* translators: 1: Action, 2: Error message */
				__( 'Whop sync failed (%1$s): %2$s', 'whop-payment-gateway' ),
				$action,
				$error_message
			)
		);

		$this->get_logger()->log_sync( 'subscription', $subscription->get_id(), $action, 'failed', $error_message );

		// Queue for retry.
		$this->queue_for_retry( $subscription->get_id(), $action, $error_message );
	}

	/**
	 * Queue subscription for retry.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $action          Action.
	 * @param string $error_message   Error message.
	 */
	private function queue_for_retry( $subscription_id, $action, $error_message ) {
		global $wpdb;

		// Check if already in queue.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}whop_sync_queue 
				WHERE entity_type = 'subscription' AND entity_id = %d AND status = 'pending'",
				$subscription_id
			)
		);

		if ( $existing ) {
			return;
		}

		$wpdb->insert(
			$wpdb->prefix . 'whop_sync_queue',
			array(
				'entity_type'   => 'subscription',
				'entity_id'     => $subscription_id,
				'action'        => $action,
				'payload'       => wp_json_encode( array( 'subscription_id' => $subscription_id ) ),
				'status'        => 'pending',
				'error_message' => $error_message,
				'created_at'    => current_time( 'mysql' ),
				'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ), // 5 minutes.
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Get Whop membership ID.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return string|false
	 */
	public function get_whop_membership_id( $subscription_id ) {
		$subscription = wcs_get_subscription( $subscription_id );
		if ( ! $subscription ) {
			return false;
		}
		return $subscription->get_meta( '_whop_membership_id' );
	}

	/**
	 * Save Whop membership ID.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $membership_id   Whop membership ID.
	 */
	public function save_whop_membership_id( $subscription_id, $membership_id ) {
		$subscription = wcs_get_subscription( $subscription_id );
		if ( ! $subscription ) {
			return;
		}
		$subscription->update_meta_data( '_whop_membership_id', $membership_id );
		$subscription->save();
	}

	/**
	 * Add sync status meta box.
	 */
	public function add_sync_meta_box() {
		add_meta_box(
			'whop_subscription_sync_status',
			__( 'Whop Sync Status', 'whop-payment-gateway' ),
			array( $this, 'render_sync_meta_box' ),
			'shop_subscription',
			'side',
			'default'
		);
	}

	/**
	 * Render sync status meta box.
	 *
	 * @param WP_Post $post Post object.
	 */
	public function render_sync_meta_box( $post ) {
		$subscription = wcs_get_subscription( $post->ID );

		if ( ! $subscription || ! $this->is_whop_subscription( $subscription ) ) {
			echo '<p>' . esc_html__( 'This subscription is not using Whop payment gateway.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		$membership_id    = $subscription->get_meta( '_whop_membership_id' );
		$member_id        = $subscription->get_meta( '_whop_member_id' );
		$sync_status      = $subscription->get_meta( '_whop_sync_status' );
		$membership_status = $subscription->get_meta( '_whop_membership_status' );
		$last_sync        = $subscription->get_meta( '_whop_last_sync' );
		$sync_error       = $subscription->get_meta( '_whop_sync_error' );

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
		<?php if ( $membership_id ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Whop Membership ID:', 'whop-payment-gateway' ); ?></label>
				<span><code><?php echo esc_html( $membership_id ); ?></code></span>
			</div>
		<?php endif; ?>
		<?php if ( $member_id ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Whop Member ID:', 'whop-payment-gateway' ); ?></label>
				<span><code><?php echo esc_html( $member_id ); ?></code></span>
			</div>
		<?php endif; ?>
		<?php if ( $membership_status ) : ?>
			<div class="whop-sync-info">
				<label><?php esc_html_e( 'Membership Status:', 'whop-payment-gateway' ); ?></label>
				<span><?php echo esc_html( ucfirst( str_replace( '_', ' ', $membership_status ) ) ); ?></span>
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
			<button type="button" class="button whop-sync-subscription" data-subscription-id="<?php echo esc_attr( $subscription->get_id() ); ?>">
				<?php esc_html_e( 'Sync to Whop', 'whop-payment-gateway' ); ?>
			</button>
		</p>
		<script>
		jQuery(document).ready(function($) {
			$('.whop-sync-subscription').on('click', function() {
				var $btn = $(this);
				var subscriptionId = $btn.data('subscription-id');
				
				$btn.prop('disabled', true).text('<?php esc_html_e( 'Syncing...', 'whop-payment-gateway' ); ?>');
				
				$.post(ajaxurl, {
					action: 'whop_sync_subscription',
					subscription_id: subscriptionId,
					nonce: '<?php echo esc_js( wp_create_nonce( 'whop_sync_subscription' ) ); ?>'
				}, function(response) {
					if (response.success) {
						alert('<?php esc_html_e( 'Subscription synced successfully!', 'whop-payment-gateway' ); ?>');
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
	 * AJAX handler for manual subscription sync.
	 */
	public function ajax_sync_subscription() {
		check_ajax_referer( 'whop_sync_subscription', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'whop-payment-gateway' ) );
		}

		$subscription_id = isset( $_POST['subscription_id'] ) ? absint( $_POST['subscription_id'] ) : 0;
		$subscription    = wcs_get_subscription( $subscription_id );

		if ( ! $subscription ) {
			wp_send_json_error( __( 'Subscription not found.', 'whop-payment-gateway' ) );
		}

		// Clear previous sync status to force re-sync.
		$subscription->delete_meta_data( '_whop_membership_id' );
		$subscription->delete_meta_data( '_whop_sync_status' );
		$subscription->delete_meta_data( '_whop_sync_error' );
		$subscription->save();

		$result = $this->create_whop_membership( $subscription );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();
	}
}
