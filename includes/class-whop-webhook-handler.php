<?php
/**
 * Webhook Handler Class
 *
 * Processes incoming webhooks from Whop.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Webhook_Handler Class.
 */
class Whop_Webhook_Handler {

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
		// Register webhook endpoint.
		add_action( 'woocommerce_api_whop_webhook', array( $this, 'handle_webhook' ) );

		// Also register via REST API.
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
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
	 * Register REST API route.
	 */
	public function register_rest_route() {
		register_rest_route(
			'whop-gateway/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle incoming webhook.
	 */
	public function handle_webhook() {
		// Get raw payload.
		$payload = file_get_contents( 'php://input' );

		if ( empty( $payload ) ) {
			$this->send_response( 400, 'Empty payload' );
			return;
		}

		// Get signature from headers.
		$signature = $this->get_signature_from_headers();

		// Verify signature.
		if ( ! $this->verify_signature( $payload, $signature ) ) {
			$this->get_logger()->error( 'Webhook signature verification failed' );
			$this->send_response( 401, 'Invalid signature' );
			return;
		}

		// Decode payload.
		$data = json_decode( $payload, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$this->get_logger()->error( 'Invalid JSON payload: ' . json_last_error_msg() );
			$this->send_response( 400, 'Invalid JSON' );
			return;
		}

		// Log incoming webhook.
		$event_id   = $data['id'] ?? '';
		$event_type = $data['event'] ?? $data['type'] ?? '';

		$this->log_webhook( $event_id, $event_type, $payload, $signature );

		// Process webhook.
		try {
			$result = $this->process_webhook( $data );
			$this->update_webhook_log( $event_id, 'processed', 200, 'Success' );
			$this->send_response( 200, 'Webhook processed' );
		} catch ( Exception $e ) {
			$this->get_logger()->error( 'Webhook processing error: ' . $e->getMessage() );
			$this->update_webhook_log( $event_id, 'failed', 500, $e->getMessage() );
			$this->send_response( 500, $e->getMessage() );
		}
	}

	/**
	 * Get signature from request headers.
	 *
	 * @return string
	 */
	private function get_signature_from_headers() {
		$headers = array(
			'HTTP_X_WHOP_SIGNATURE',
			'HTTP_WHOP_SIGNATURE',
			'HTTP_X_WEBHOOK_SIGNATURE',
		);

		foreach ( $headers as $header ) {
			if ( isset( $_SERVER[ $header ] ) ) {
				return sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			}
		}

		// Try to get from getallheaders.
		if ( function_exists( 'getallheaders' ) ) {
			$all_headers = getallheaders();
			foreach ( array( 'X-Whop-Signature', 'Whop-Signature', 'X-Webhook-Signature' ) as $header ) {
				if ( isset( $all_headers[ $header ] ) ) {
					return $all_headers[ $header ];
				}
			}
		}

		return '';
	}

	/**
	 * Verify webhook signature.
	 *
	 * @param string $payload   Raw payload.
	 * @param string $signature Signature from headers.
	 * @return bool
	 */
	private function verify_signature( $payload, $signature ) {
		// Skip verification if no webhook secret is configured.
		$gateway_settings = get_option( 'woocommerce_whop_settings', array() );
		$secret = isset( $gateway_settings['webhook_secret'] ) ? $gateway_settings['webhook_secret'] : '';
		if ( empty( $secret ) ) {
			$this->get_logger()->warning( 'Webhook secret not configured, skipping signature verification' );
			return true;
		}

		if ( empty( $signature ) ) {
			return false;
		}

		return $this->get_api_client()->verify_webhook_signature( $payload, $signature, $secret );
	}

	/**
	 * Process webhook based on event type.
	 *
	 * @param array $data Webhook data.
	 * @return bool
	 * @throws Exception If processing fails.
	 */
	private function process_webhook( $data ) {
		$event_type = $data['event'] ?? $data['type'] ?? '';

		$this->get_logger()->log_webhook( $event_type, $data['id'] ?? '', 'processing' );

		switch ( $event_type ) {
			// Payment events.
			case 'payment.succeeded':
			case 'payment.completed':
				return $this->handle_payment_succeeded( $data );

			case 'payment.failed':
				return $this->handle_payment_failed( $data );

			case 'payment.pending':
				return $this->handle_payment_pending( $data );

			// Membership events.
			case 'membership.activated':
			case 'membership.went_valid':
				return $this->handle_membership_activated( $data );

			case 'membership.deactivated':
			case 'membership.went_invalid':
				return $this->handle_membership_deactivated( $data );

			case 'membership.cancelled':
				return $this->handle_membership_cancelled( $data );

			// Refund events.
			case 'refund.created':
			case 'payment.refunded':
				return $this->handle_refund_created( $data );

			default:
				$this->get_logger()->info( 'Unhandled webhook event type: ' . $event_type );
				return true;
		}
	}

	/**
	 * Handle payment succeeded event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_payment_succeeded( $data ) {
		$payment_id = $data['data']['id'] ?? $data['payment_id'] ?? '';

		if ( empty( $payment_id ) ) {
			throw new Exception( 'Missing payment ID in webhook data' );
		}

		// Find order by Whop payment ID.
		$order = $this->find_order_by_whop_payment_id( $payment_id );

		if ( ! $order ) {
			$this->get_logger()->warning( 'Order not found for payment ID: ' . $payment_id );
			return true; // Not necessarily an error, payment might be from Whop directly.
		}

		// Update order status.
		if ( ! $order->is_paid() ) {
			$order->payment_complete( $payment_id );
			$order->add_order_note(
				sprintf(
					/* translators: %s: Whop payment ID */
					__( 'Payment completed via Whop. Payment ID: %s', 'whop-payment-gateway' ),
					$payment_id
				)
			);
		}

		// Update meta.
		$order->update_meta_data( '_whop_payment_status', 'succeeded' );
		$order->update_meta_data( '_whop_sync_status', 'synced' );
		$order->update_meta_data( '_whop_last_sync', time() );
		$order->save();

		$this->get_logger()->log_webhook( 'payment.succeeded', $payment_id, 'processed', 'Order #' . $order->get_id() );

		return true;
	}

	/**
	 * Handle payment failed event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_payment_failed( $data ) {
		$payment_id = $data['data']['id'] ?? $data['payment_id'] ?? '';

		if ( empty( $payment_id ) ) {
			throw new Exception( 'Missing payment ID in webhook data' );
		}

		$order = $this->find_order_by_whop_payment_id( $payment_id );

		if ( ! $order ) {
			return true;
		}

		// Update order status.
		$order->update_status(
			'failed',
			sprintf(
				/* translators: %s: Whop payment ID */
				__( 'Payment failed via Whop. Payment ID: %s', 'whop-payment-gateway' ),
				$payment_id
			)
		);

		// Update meta.
		$order->update_meta_data( '_whop_payment_status', 'failed' );
		$order->save();

		$this->get_logger()->log_webhook( 'payment.failed', $payment_id, 'processed', 'Order #' . $order->get_id() );

		return true;
	}

	/**
	 * Handle payment pending event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_payment_pending( $data ) {
		$payment_id = $data['data']['id'] ?? $data['payment_id'] ?? '';

		if ( empty( $payment_id ) ) {
			return true;
		}

		$order = $this->find_order_by_whop_payment_id( $payment_id );

		if ( ! $order ) {
			return true;
		}

		$order->update_meta_data( '_whop_payment_status', 'pending' );
		$order->save();

		return true;
	}

	/**
	 * Handle membership activated event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_membership_activated( $data ) {
		$membership_id = $data['data']['id'] ?? $data['membership_id'] ?? '';

		if ( empty( $membership_id ) ) {
			throw new Exception( 'Missing membership ID in webhook data' );
		}

		// Find subscription by Whop membership ID.
		$subscription = $this->find_subscription_by_whop_membership_id( $membership_id );

		if ( ! $subscription ) {
			$this->get_logger()->warning( 'Subscription not found for membership ID: ' . $membership_id );
			return true;
		}

		// Activate subscription if not already active.
		if ( ! $subscription->has_status( 'active' ) ) {
			$subscription->update_status(
				'active',
				sprintf(
					/* translators: %s: Whop membership ID */
					__( 'Membership activated via Whop. Membership ID: %s', 'whop-payment-gateway' ),
					$membership_id
				)
			);
		}

		// Update meta.
		$subscription->update_meta_data( '_whop_membership_status', 'active' );
		$subscription->update_meta_data( '_whop_sync_status', 'synced' );
		$subscription->update_meta_data( '_whop_last_sync', time() );
		$subscription->save();

		$this->get_logger()->log_webhook( 'membership.activated', $membership_id, 'processed', 'Subscription #' . $subscription->get_id() );

		return true;
	}

	/**
	 * Handle membership deactivated event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_membership_deactivated( $data ) {
		$membership_id = $data['data']['id'] ?? $data['membership_id'] ?? '';

		if ( empty( $membership_id ) ) {
			throw new Exception( 'Missing membership ID in webhook data' );
		}

		$subscription = $this->find_subscription_by_whop_membership_id( $membership_id );

		if ( ! $subscription ) {
			return true;
		}

		// Cancel or expire subscription.
		if ( ! $subscription->has_status( array( 'cancelled', 'expired' ) ) ) {
			$subscription->update_status(
				'cancelled',
				sprintf(
					/* translators: %s: Whop membership ID */
					__( 'Membership deactivated via Whop. Membership ID: %s', 'whop-payment-gateway' ),
					$membership_id
				)
			);
		}

		// Update meta.
		$subscription->update_meta_data( '_whop_membership_status', 'deactivated' );
		$subscription->save();

		$this->get_logger()->log_webhook( 'membership.deactivated', $membership_id, 'processed', 'Subscription #' . $subscription->get_id() );

		return true;
	}

	/**
	 * Handle membership cancelled event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_membership_cancelled( $data ) {
		return $this->handle_membership_deactivated( $data );
	}

	/**
	 * Handle refund created event.
	 *
	 * @param array $data Event data.
	 * @return bool
	 */
	private function handle_refund_created( $data ) {
		$payment_id = $data['data']['payment_id'] ?? $data['payment_id'] ?? '';
		$refund_id  = $data['data']['id'] ?? $data['refund_id'] ?? '';
		$amount     = $data['data']['amount'] ?? 0;

		if ( empty( $payment_id ) ) {
			throw new Exception( 'Missing payment ID in refund webhook data' );
		}

		$order = $this->find_order_by_whop_payment_id( $payment_id );

		if ( ! $order ) {
			return true;
		}

		// Convert amount from cents.
		$refund_amount = $amount / 100;

		// Create WooCommerce refund if not already exists.
		$existing_refunds = $order->get_refunds();
		$refund_exists    = false;

		foreach ( $existing_refunds as $refund ) {
			if ( $refund->get_meta( '_whop_refund_id' ) === $refund_id ) {
				$refund_exists = true;
				break;
			}
		}

		if ( ! $refund_exists && $refund_amount > 0 ) {
			$refund = wc_create_refund(
				array(
					'amount'   => $refund_amount,
					'reason'   => sprintf(
						/* translators: %s: Whop refund ID */
						__( 'Refunded via Whop. Refund ID: %s', 'whop-payment-gateway' ),
						$refund_id
					),
					'order_id' => $order->get_id(),
				)
			);

			if ( ! is_wp_error( $refund ) ) {
				$refund->update_meta_data( '_whop_refund_id', $refund_id );
				$refund->save();
			}
		}

		$this->get_logger()->log_webhook( 'refund.created', $refund_id, 'processed', 'Order #' . $order->get_id() );

		return true;
	}

	/**
	 * Find order by Whop payment ID.
	 *
	 * @param string $payment_id Whop payment ID.
	 * @return WC_Order|false
	 */
	private function find_order_by_whop_payment_id( $payment_id ) {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_whop_payment_id',
				'meta_value' => $payment_id,
				'limit'      => 1,
			)
		);

		return ! empty( $orders ) ? $orders[0] : false;
	}

	/**
	 * Find subscription by Whop membership ID.
	 *
	 * @param string $membership_id Whop membership ID.
	 * @return WC_Subscription|false
	 */
	private function find_subscription_by_whop_membership_id( $membership_id ) {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return false;
		}

		$subscriptions = wcs_get_subscriptions(
			array(
				'meta_key'         => '_whop_membership_id',
				'meta_value'       => $membership_id,
				'subscriptions_per_page' => 1,
			)
		);

		return ! empty( $subscriptions ) ? reset( $subscriptions ) : false;
	}

	/**
	 * Log webhook to database.
	 *
	 * @param string $event_id   Event ID.
	 * @param string $event_type Event type.
	 * @param string $payload    Raw payload.
	 * @param string $signature  Signature.
	 */
	private function log_webhook( $event_id, $event_type, $payload, $signature ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'whop_webhook_logs',
			array(
				'event_id'   => $event_id,
				'event_type' => $event_type,
				'payload'    => $payload,
				'signature'  => $signature,
				'status'     => 'pending',
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Update webhook log status.
	 *
	 * @param string $event_id         Event ID.
	 * @param string $status           Status.
	 * @param int    $response_code    Response code.
	 * @param string $response_message Response message.
	 */
	private function update_webhook_log( $event_id, $status, $response_code, $response_message ) {
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'whop_webhook_logs',
			array(
				'status'           => $status,
				'response_code'    => $response_code,
				'response_message' => $response_message,
				'processed_at'     => current_time( 'mysql' ),
			),
			array( 'event_id' => $event_id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Send HTTP response.
	 *
	 * @param int    $status_code Status code.
	 * @param string $message     Message.
	 */
	private function send_response( $status_code, $message ) {
		status_header( $status_code );
		header( 'Content-Type: application/json' );
		echo wp_json_encode(
			array(
				'status'  => $status_code,
				'message' => $message,
			)
		);
		exit;
	}
}
