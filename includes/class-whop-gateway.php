<?php
/**
 * Whop Payment Gateway Class
 *
 * Extends WC_Payment_Gateway to provide Whop payment integration.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * WC_Gateway_Whop Class.
 */
class WC_Gateway_Whop extends WC_Payment_Gateway {

	/**
	 * API Client instance.
	 *
	 * @var Whop_API_Client
	 */
	protected $api_client;

	/**
	 * Logger instance.
	 *
	 * @var Whop_Logger
	 */
	protected $logger;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'whop';
		$this->icon               = WHOP_GATEWAY_PLUGIN_URL . 'assets/images/whop-logo.svg';
		$this->has_fields         = true;
		$this->method_title       = __( 'Whop', 'whop-payment-gateway' );
		$this->method_description = __( 'Accept payments through Whop payment gateway with automatic membership management.', 'whop-payment-gateway' );

		// Subscription support.
		$this->supports = array(
			'products',
			'refunds',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'multiple_subscriptions',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
		);

		// Load settings.
		$this->init_form_fields();
		$this->init_settings();

		// Define user settings.
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );
		$this->testmode    = 'yes' === $this->get_option( 'testmode' );

		// Hooks.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_whop_callback', array( $this, 'handle_callback' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );

		// Subscription hooks.
		if ( class_exists( 'WC_Subscriptions_Order' ) ) {
			add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'scheduled_subscription_payment' ), 10, 2 );
		}
	}

	/**
	 * Get API client.
	 *
	 * @return Whop_API_Client
	 */
	protected function get_api_client() {
		if ( null === $this->api_client ) {
			$this->api_client = new Whop_API_Client();
		}
		return $this->api_client;
	}

	/**
	 * Get logger.
	 *
	 * @return Whop_Logger
	 */
	protected function get_logger() {
		if ( null === $this->logger ) {
			$this->logger = whop_gateway()->get_logger();
		}
		return $this->logger;
	}

	/**
	 * Initialize form fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'            => array(
				'title'   => __( 'Enable/Disable', 'whop-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Whop Payment Gateway', 'whop-payment-gateway' ),
				'default' => 'no',
			),
			'title'              => array(
				'title'       => __( 'Title', 'whop-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'This controls the title which the user sees during checkout.', 'whop-payment-gateway' ),
				'default'     => __( 'Whop', 'whop-payment-gateway' ),
				'desc_tip'    => true,
			),
			'description'        => array(
				'title'       => __( 'Description', 'whop-payment-gateway' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description which the user sees during checkout.', 'whop-payment-gateway' ),
				'default'     => __( 'Pay securely via Whop. Your membership will be automatically managed.', 'whop-payment-gateway' ),
				'desc_tip'    => true,
			),
			'testmode'           => array(
				'title'       => __( 'Test Mode', 'whop-payment-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable test mode', 'whop-payment-gateway' ),
				'default'     => 'yes',
				'description' => __( 'Use Whop sandbox for testing.', 'whop-payment-gateway' ),
			),
			'api_settings'       => array(
				'title'       => __( 'API Settings', 'whop-payment-gateway' ),
				'type'        => 'title',
				'description' => __( 'Configure your Whop API credentials. Get these from your Whop dashboard.', 'whop-payment-gateway' ),
			),
			'api_key'            => array(
				'title'       => __( 'API Key', 'whop-payment-gateway' ),
				'type'        => 'password',
				'description' => __( 'Enter your Whop API key.', 'whop-payment-gateway' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'company_id'         => array(
				'title'       => __( 'Company ID', 'whop-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Enter your Whop Company ID.', 'whop-payment-gateway' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_secret'     => array(
				'title'       => __( 'Webhook Secret', 'whop-payment-gateway' ),
				'type'        => 'password',
				'description' => __( 'Enter your Whop webhook secret for signature verification.', 'whop-payment-gateway' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_url'        => array(
				'title'             => __( 'Webhook URL', 'whop-payment-gateway' ),
				'type'              => 'text',
				'description'       => __( 'Copy this URL to your Whop webhook settings.', 'whop-payment-gateway' ),
				'default'           => '',
				'custom_attributes' => array(
					'readonly' => 'readonly',
				),
			),
			'product_settings'   => array(
				'title'       => __( 'Product Settings', 'whop-payment-gateway' ),
				'type'        => 'title',
				'description' => __( 'Configure default product mappings.', 'whop-payment-gateway' ),
			),
			'default_product_id' => array(
				'title'       => __( 'Default Product ID', 'whop-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Default Whop product ID for orders without specific mapping.', 'whop-payment-gateway' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'default_plan_id'    => array(
				'title'       => __( 'Default Plan ID', 'whop-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Default Whop plan ID for subscriptions without specific mapping.', 'whop-payment-gateway' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'advanced_settings'  => array(
				'title'       => __( 'Advanced Settings', 'whop-payment-gateway' ),
				'type'        => 'title',
				'description' => '',
			),
			'debug_mode'         => array(
				'title'       => __( 'Debug Mode', 'whop-payment-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable debug logging', 'whop-payment-gateway' ),
				'default'     => 'no',
				'description' => __( 'Log debug information to WooCommerce > Status > Logs.', 'whop-payment-gateway' ),
			),
			'auto_sync'          => array(
				'title'       => __( 'Auto Sync', 'whop-payment-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Automatically sync orders and subscriptions to Whop', 'whop-payment-gateway' ),
				'default'     => 'yes',
				'description' => __( 'When enabled, orders and subscriptions will be automatically synced to Whop.', 'whop-payment-gateway' ),
			),
			'payment_redirect'   => array(
				'title'       => __( 'Payment Redirect', 'whop-payment-gateway' ),
				'type'        => 'select',
				'description' => __( 'Choose how to handle payment processing.', 'whop-payment-gateway' ),
				'default'     => 'redirect',
				'options'     => array(
					'redirect' => __( 'Redirect to Whop checkout', 'whop-payment-gateway' ),
					'iframe'   => __( 'Embed Whop checkout (iframe)', 'whop-payment-gateway' ),
					'api'      => __( 'Process via API (server-side)', 'whop-payment-gateway' ),
				),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Admin options display.
	 */
	public function admin_options() {
		// Set the webhook URL field.
		$this->settings['webhook_url'] = home_url( '/wc-api/whop_webhook/' );

		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );

		// Display connection status.
		$this->display_connection_status();

		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Display connection status.
	 */
	private function display_connection_status() {
		$api_key    = $this->get_option( 'api_key' );
		$company_id = $this->get_option( 'company_id' );

		if ( empty( $api_key ) || empty( $company_id ) ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'Please configure your API key and Company ID to connect to Whop.', 'whop-payment-gateway' );
			echo '</p></div>';
			return;
		}

		// Test connection.
		try {
			$api_client = $this->get_api_client();
			$company    = $api_client->get_company();

			if ( ! is_wp_error( $company ) && isset( $company['id'] ) ) {
				echo '<div class="notice notice-success"><p>';
				/* translators: %s: Company name */
				printf( esc_html__( 'Connected to Whop: %s', 'whop-payment-gateway' ), '<strong>' . esc_html( $company['title'] ?? $company['id'] ) . '</strong>' );
				echo '</p></div>';
			} else {
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'Failed to connect to Whop. Please check your credentials.', 'whop-payment-gateway' );
				echo '</p></div>';
			}
		} catch ( Exception $e ) {
			echo '<div class="notice notice-error"><p>';
			/* translators: %s: Error message */
			printf( esc_html__( 'Connection error: %s', 'whop-payment-gateway' ), esc_html( $e->getMessage() ) );
			echo '</p></div>';
		}
	}

	/**
	 * Check if gateway is available.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		// Check for required settings.
		if ( empty( $this->get_option( 'api_key' ) ) || empty( $this->get_option( 'company_id' ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Payment fields displayed on checkout.
	 */
	public function payment_fields() {
		if ( $this->description ) {
			if ( $this->testmode ) {
				$this->description .= ' ' . __( 'TEST MODE ENABLED.', 'whop-payment-gateway' );
			}
			echo wpautop( wp_kses_post( $this->description ) );
		}

		// Display saved payment methods if applicable.
		if ( is_user_logged_in() ) {
			$this->display_whop_user_info();
		}
	}

	/**
	 * Display Whop user info on checkout.
	 */
	private function display_whop_user_info() {
		$user_id   = get_current_user_id();
		$whop_user = get_user_meta( $user_id, '_whop_user_id', true );

		if ( empty( $whop_user ) ) {
			return;
		}

		// Could display saved payment methods from Whop here.
		echo '<p class="whop-saved-methods">';
		echo esc_html__( 'You will be redirected to Whop to complete your payment.', 'whop-payment-gateway' );
		echo '</p>';
	}

	/**
	 * Process the payment.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return array(
				'result'   => 'failure',
				'messages' => __( 'Order not found.', 'whop-payment-gateway' ),
			);
		}

		$this->get_logger()->info( sprintf( 'Processing payment for order #%d', $order_id ) );

		$payment_redirect = $this->get_option( 'payment_redirect', 'redirect' );

		switch ( $payment_redirect ) {
			case 'api':
				return $this->process_api_payment( $order );

			case 'iframe':
			case 'redirect':
			default:
				return $this->process_redirect_payment( $order );
		}
	}

	/**
	 * Process payment via API (server-side).
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private function process_api_payment( $order ) {
		$order_id = $order->get_id();

		try {
			$api_client = $this->get_api_client();

			// Get or create Whop user.
			$whop_user_id = $this->get_or_create_whop_user( $order );

			if ( is_wp_error( $whop_user_id ) ) {
				throw new Exception( $whop_user_id->get_error_message() );
			}

			// Determine if this is a subscription.
			$is_subscription = class_exists( 'WC_Subscriptions_Order' ) && wcs_order_contains_subscription( $order );

			if ( $is_subscription ) {
				// Create membership for subscription.
				$result = $this->create_subscription_membership( $order, $whop_user_id );
			} else {
				// Create one-time payment.
				$result = $this->create_one_time_payment( $order, $whop_user_id );
			}

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			// Payment successful.
			$order->payment_complete( $result['id'] ?? '' );

			// Store Whop payment/membership ID.
			$order->update_meta_data( '_whop_payment_id', $result['id'] ?? '' );
			$order->update_meta_data( '_whop_sync_status', 'synced' );
			$order->update_meta_data( '_whop_synced_at', current_time( 'mysql' ) );
			$order->save();

			$this->get_logger()->info( sprintf( 'Payment completed for order #%d via API', $order_id ) );

			// Empty cart.
			WC()->cart->empty_cart();

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);

		} catch ( Exception $e ) {
			$this->get_logger()->error( sprintf( 'Payment failed for order #%d: %s', $order_id, $e->getMessage() ) );

			wc_add_notice( $e->getMessage(), 'error' );

			return array(
				'result'   => 'failure',
				'messages' => $e->getMessage(),
			);
		}
	}

	/**
	 * Process payment via redirect.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private function process_redirect_payment( $order ) {
		$order_id = $order->get_id();

		try {
			// Create checkout session.
			$checkout_url = $this->create_checkout_session( $order );

			if ( is_wp_error( $checkout_url ) ) {
				throw new Exception( $checkout_url->get_error_message() );
			}

			// Mark order as pending payment.
			$order->update_status( 'pending', __( 'Awaiting Whop payment.', 'whop-payment-gateway' ) );

			$this->get_logger()->info( sprintf( 'Redirecting order #%d to Whop checkout', $order_id ) );

			return array(
				'result'   => 'success',
				'redirect' => $checkout_url,
			);

		} catch ( Exception $e ) {
			$this->get_logger()->error( sprintf( 'Checkout redirect failed for order #%d: %s', $order_id, $e->getMessage() ) );

			wc_add_notice( $e->getMessage(), 'error' );

			return array(
				'result'   => 'failure',
				'messages' => $e->getMessage(),
			);
		}
	}

	/**
	 * Create Whop checkout session.
	 *
	 * @param WC_Order $order Order object.
	 * @return string|WP_Error Checkout URL or error.
	 */
	private function create_checkout_session( $order ) {
		$api_client = $this->get_api_client();

		// Get product/plan mapping.
		$whop_plan_id = $this->get_whop_plan_for_order( $order );

		if ( empty( $whop_plan_id ) ) {
			return new WP_Error( 'no_plan', __( 'No Whop plan found for this order.', 'whop-payment-gateway' ) );
		}

		// Build checkout URL.
		$checkout_url = add_query_arg(
			array(
				'plan'         => $whop_plan_id,
				'email'        => urlencode( $order->get_billing_email() ),
				'redirect_url' => urlencode( $this->get_return_url( $order ) ),
				'cancel_url'   => urlencode( $order->get_cancel_order_url() ),
				'metadata'     => urlencode(
					wp_json_encode(
						array(
							'wc_order_id' => $order->get_id(),
							'site_url'    => home_url(),
						)
					)
				),
			),
			'https://whop.com/checkout/' . $whop_plan_id
		);

		return $checkout_url;
	}

	/**
	 * Get Whop plan ID for order.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	private function get_whop_plan_for_order( $order ) {
		// Check order items for mapped products.
		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_product_id();
			$whop_plan  = get_post_meta( $product_id, '_whop_plan_id', true );

			if ( ! empty( $whop_plan ) ) {
				return $whop_plan;
			}
		}

		// Return default plan.
		return $this->get_option( 'default_plan_id' );
	}

	/**
	 * Get or create Whop user.
	 *
	 * @param WC_Order $order Order object.
	 * @return string|WP_Error Whop user ID or error.
	 */
	private function get_or_create_whop_user( $order ) {
		$customer_id = $order->get_customer_id();

		// Check if user already has Whop ID.
		if ( $customer_id ) {
			$whop_user_id = get_user_meta( $customer_id, '_whop_user_id', true );

			if ( ! empty( $whop_user_id ) ) {
				return $whop_user_id;
			}
		}

		// Create new Whop user.
		$api_client = $this->get_api_client();

		$user_data = array(
			'email'    => $order->get_billing_email(),
			'name'     => $order->get_formatted_billing_full_name(),
			'metadata' => array(
				'wc_customer_id' => $customer_id,
				'site_url'       => home_url(),
			),
		);

		$result = $api_client->create_user( $user_data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$whop_user_id = $result['id'];

		// Save Whop user ID.
		if ( $customer_id ) {
			update_user_meta( $customer_id, '_whop_user_id', $whop_user_id );
		}

		$order->update_meta_data( '_whop_user_id', $whop_user_id );
		$order->save();

		return $whop_user_id;
	}

	/**
	 * Create one-time payment.
	 *
	 * @param WC_Order $order       Order object.
	 * @param string   $whop_user_id Whop user ID.
	 * @return array|WP_Error Payment data or error.
	 */
	private function create_one_time_payment( $order, $whop_user_id ) {
		$api_client = $this->get_api_client();

		$payment_data = array(
			'user_id'     => $whop_user_id,
			'amount'      => $order->get_total(),
			'currency'    => $order->get_currency(),
			'description' => sprintf(
				/* translators: 1: Site name, 2: Order number */
				__( 'Order #%2$s from %1$s', 'whop-payment-gateway' ),
				get_bloginfo( 'name' ),
				$order->get_order_number()
			),
			'metadata'    => array(
				'wc_order_id' => $order->get_id(),
				'site_url'    => home_url(),
			),
		);

		return $api_client->create_payment( $payment_data );
	}

	/**
	 * Create subscription membership.
	 *
	 * @param WC_Order $order        Order object.
	 * @param string   $whop_user_id Whop user ID.
	 * @return array|WP_Error Membership data or error.
	 */
	private function create_subscription_membership( $order, $whop_user_id ) {
		$api_client   = $this->get_api_client();
		$whop_plan_id = $this->get_whop_plan_for_order( $order );

		$membership_data = array(
			'user_id'  => $whop_user_id,
			'plan_id'  => $whop_plan_id,
			'metadata' => array(
				'wc_order_id' => $order->get_id(),
				'site_url'    => home_url(),
			),
		);

		return $api_client->create_membership( $membership_data );
	}

	/**
	 * Process scheduled subscription payment.
	 *
	 * @param float    $amount_to_charge Amount to charge.
	 * @param WC_Order $renewal_order    Renewal order.
	 */
	public function scheduled_subscription_payment( $amount_to_charge, $renewal_order ) {
		$order_id = $renewal_order->get_id();

		$this->get_logger()->info( sprintf( 'Processing scheduled subscription payment for order #%d', $order_id ) );

		try {
			// Get subscription.
			$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );

			if ( empty( $subscriptions ) ) {
				throw new Exception( __( 'No subscription found for renewal order.', 'whop-payment-gateway' ) );
			}

			$subscription  = reset( $subscriptions );
			$membership_id = $subscription->get_meta( '_whop_membership_id' );

			if ( empty( $membership_id ) ) {
				throw new Exception( __( 'No Whop membership ID found for subscription.', 'whop-payment-gateway' ) );
			}

			// Create renewal payment via API.
			$api_client = $this->get_api_client();

			$payment_data = array(
				'membership_id' => $membership_id,
				'amount'        => $amount_to_charge,
				'currency'      => $renewal_order->get_currency(),
				'description'   => sprintf(
					/* translators: 1: Site name, 2: Order number */
					__( 'Subscription renewal #%2$s from %1$s', 'whop-payment-gateway' ),
					get_bloginfo( 'name' ),
					$renewal_order->get_order_number()
				),
				'metadata'      => array(
					'wc_order_id'        => $order_id,
					'wc_subscription_id' => $subscription->get_id(),
					'site_url'           => home_url(),
				),
			);

			$result = $api_client->create_payment( $payment_data );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			// Payment successful.
			$renewal_order->payment_complete( $result['id'] ?? '' );
			$renewal_order->update_meta_data( '_whop_payment_id', $result['id'] ?? '' );
			$renewal_order->save();

			$this->get_logger()->info( sprintf( 'Subscription renewal payment completed for order #%d', $order_id ) );

		} catch ( Exception $e ) {
			$this->get_logger()->error(
				sprintf( 'Subscription renewal payment failed for order #%d: %s', $order_id, $e->getMessage() )
			);

			$renewal_order->update_status( 'failed', $e->getMessage() );
		}
	}

	/**
	 * Process refund.
	 *
	 * @param int    $order_id Order ID.
	 * @param float  $amount   Refund amount.
	 * @param string $reason   Refund reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return new WP_Error( 'invalid_order', __( 'Order not found.', 'whop-payment-gateway' ) );
		}

		$whop_payment_id = $order->get_meta( '_whop_payment_id' );

		if ( empty( $whop_payment_id ) ) {
			return new WP_Error( 'no_payment_id', __( 'No Whop payment ID found.', 'whop-payment-gateway' ) );
		}

		$this->get_logger()->info( sprintf( 'Processing refund for order #%d, amount: %s', $order_id, $amount ) );

		try {
			$api_client = $this->get_api_client();

			$refund_data = array(
				'amount' => $amount,
				'reason' => $reason,
			);

			$result = $api_client->refund_payment( $whop_payment_id, $refund_data );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: Refund amount, 2: Refund ID */
					__( 'Whop refund processed: %1$s (Refund ID: %2$s)', 'whop-payment-gateway' ),
					wc_price( $amount, array( 'currency' => $order->get_currency() ) ),
					$result['id'] ?? 'N/A'
				)
			);

			$this->get_logger()->info( sprintf( 'Refund completed for order #%d', $order_id ) );

			return true;

		} catch ( Exception $e ) {
			$this->get_logger()->error( sprintf( 'Refund failed for order #%d: %s', $order_id, $e->getMessage() ) );

			return new WP_Error( 'refund_failed', $e->getMessage() );
		}
	}

	/**
	 * Handle callback from Whop.
	 */
	public function handle_callback() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

		if ( ! $order_id ) {
			wp_die( esc_html__( 'Invalid order.', 'whop-payment-gateway' ) );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'whop-payment-gateway' ) );
		}

		// Verify payment status (webhook should handle this, but verify here too).
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '';

		if ( 'success' === $status ) {
			// Redirect to thank you page.
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		// Redirect to checkout on failure.
		wc_add_notice( __( 'Payment was not completed. Please try again.', 'whop-payment-gateway' ), 'error' );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Receipt page.
	 *
	 * @param int $order_id Order ID.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		echo '<p>' . esc_html__( 'Thank you for your order. Please wait while we redirect you to complete your payment.', 'whop-payment-gateway' ) . '</p>';

		$checkout_url = $this->create_checkout_session( $order );

		if ( ! is_wp_error( $checkout_url ) ) {
			echo '<script>window.location.href = "' . esc_url( $checkout_url ) . '";</script>';
			echo '<p><a href="' . esc_url( $checkout_url ) . '" class="button alt">' . esc_html__( 'Click here if you are not redirected automatically.', 'whop-payment-gateway' ) . '</a></p>';
		} else {
			echo '<p class="woocommerce-error">' . esc_html( $checkout_url->get_error_message() ) . '</p>';
		}
	}
}
