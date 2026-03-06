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
				'description' => __( 'Configure Whop product settings. All WooCommerce products will be linked to this Whop product.', 'whop-payment-gateway' ),
			),
			'product_id'         => array(
				'title'       => __( 'Whop Product ID', 'whop-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Enter your Whop Product ID. All orders will create plans under this product.', 'whop-payment-gateway' ),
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
		if ( empty( $this->get_option( 'api_key' ) ) || empty( $this->get_option( 'company_id' ) ) || empty( $this->get_option( 'product_id' ) ) ) {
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

		// Log detailed order information.
		$order_items = array();
		foreach ( $order->get_items() as $item ) {
			$order_items[] = array(
				'product_id' => $item->get_product_id(),
				'name'       => $item->get_name(),
				'quantity'   => $item->get_quantity(),
				'total'      => $item->get_total(),
			);
		}

		$this->get_logger()->info(
			sprintf(
				"Processing payment for order #%d\n" .
				"Customer Email: %s\n" .
				"Customer Name: %s\n" .
				"Order Total: %s %s\n" .
				'Order Items: %s',
				$order_id,
				$order->get_billing_email(),
				$order->get_formatted_billing_full_name(),
				$order->get_total(),
				$order->get_currency(),
				wp_json_encode( $order_items, JSON_PRETTY_PRINT )
			)
		);

		return $this->process_whop_checkout( $order );
	}

	/**
	 * Process checkout by creating a Whop plan and redirecting to purchase URL.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private function process_whop_checkout( $order ) {
		$order_id = $order->get_id();

		try {
			// Create plan in Whop and get purchase URL.
			$plan_result = $this->create_whop_plan_for_order( $order );

			if ( is_wp_error( $plan_result ) ) {
				throw new Exception( $plan_result->get_error_message() );
			}

			// Extract invoice ID and purchase URL from response.
			$plan_id      = $plan_result['id'] ?? '';
			$invoice_id   = $plan_result['invoice']['id'] ?? '';
			$purchase_url = $plan_result['purchase_url'] ?? '';

			if ( empty( $purchase_url ) ) {
				throw new Exception( __( 'No purchase URL returned from Whop.', 'whop-payment-gateway' ) );
			}

			// Store plan and invoice information in order meta.
			$order->update_meta_data( '_whop_plan_id', $plan_id );
			$order->update_meta_data( '_whop_invoice_id', $invoice_id );
			$order->update_meta_data( '_whop_purchase_url', $purchase_url );
			$order->update_status( 'pending', __( 'Awaiting Whop payment.', 'whop-payment-gateway' ) );
			$order->save();

			$this->get_logger()->info(
				sprintf(
					"Whop plan created for order #%d\n" .
					"Plan ID: %s\n" .
					"Invoice ID: %s\n" .
					'Purchase URL: %s',
					$order_id,
					$plan_id,
					$invoice_id,
					$purchase_url
				)
			);

			// Empty cart.
			WC()->cart->empty_cart();

			return array(
				'result'   => 'success',
				'redirect' => $purchase_url,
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
	 * Create a Whop plan for the order.
	 *
	 * @param WC_Order $order Order object.
	 * @return array|WP_Error Plan data or error.
	 */
	private function create_whop_plan_for_order( $order ) {
		$api_client = $this->get_api_client();
		$order_id   = $order->get_id();
		$product_id = $this->get_option( 'product_id' );

		if ( empty( $product_id ) ) {
			return new WP_Error( 'no_product_id', __( 'Whop Product ID is not configured.', 'whop-payment-gateway' ) );
		}

		// Check if this is a subscription order.
		$is_subscription = class_exists( 'WC_Subscriptions_Order' ) && wcs_order_contains_subscription( $order );

		// Build plan title from order items.
		$item_names = array();
		foreach ( $order->get_items() as $item ) {
			$item_names[] = $item->get_name();
		}
		$plan_title = implode( ', ', $item_names );
		if ( strlen( $plan_title ) > 30 ) {
			$plan_title = substr( $plan_title, 0, 27 ) . '...';
		}

		// Build plan data.
		$plan_data = array(
			'product_id'    => $product_id,
			'title'         => $plan_title,
			'currency'      => strtolower( $order->get_currency() ),
			'visibility'    => 'hidden', // Plans created for orders should be hidden.
			'internal_notes' => sprintf( 'WooCommerce Order #%d', $order_id ),
		);

		if ( $is_subscription ) {
			// Get subscription details.
			$subscriptions = wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) );
			$subscription  = reset( $subscriptions );

			if ( $subscription ) {
				$billing_period   = $subscription->get_billing_period();
				$billing_interval = $subscription->get_billing_interval();

				// Convert billing period to days.
				$billing_period_days = $this->get_billing_period_days( $billing_period, $billing_interval );

				$plan_data['plan_type']      = 'renewal';
				$plan_data['billing_period'] = $billing_period_days;
				$plan_data['renewal_price']  = (float) $subscription->get_total();

				// Check for sign-up fee (initial price).
				$sign_up_fee = WC_Subscriptions_Order::get_sign_up_fee( $order );
				if ( $sign_up_fee > 0 ) {
					$plan_data['initial_price'] = (float) $sign_up_fee;
				}

				// Check for trial period.
				$trial_end = $subscription->get_date( 'trial_end' );
				if ( $trial_end ) {
					$trial_days = max( 0, floor( ( strtotime( $trial_end ) - time() ) / DAY_IN_SECONDS ) );
					if ( $trial_days > 0 ) {
						$plan_data['trial_period_days'] = (int) $trial_days;
					}
				}
			}
		} else {
			// One-time payment.
			$plan_data['plan_type']     = 'one_time';
			$plan_data['initial_price'] = (float) $order->get_total();
		}

		$this->get_logger()->info(
			sprintf(
				"Creating Whop plan for order #%d\n" .
				"Endpoint: POST /plans\n" .
				'Payload: %s',
				$order_id,
				wp_json_encode( $plan_data, JSON_PRETTY_PRINT )
			)
		);

		$result = $api_client->create_plan( $plan_data );

		if ( is_wp_error( $result ) ) {
			$this->get_logger()->error(
				sprintf(
					"Failed to create Whop plan for order #%d\n" .
					'Error: %s',
					$order_id,
					$result->get_error_message()
				)
			);
		} else {
			$this->get_logger()->info(
				sprintf(
					"Whop plan created for order #%d\n" .
					'Response: %s',
					$order_id,
					wp_json_encode( $result, JSON_PRETTY_PRINT )
				)
			);
		}

		return $result;
	}

	/**
	 * Convert WooCommerce billing period to days.
	 *
	 * @param string $period   Billing period (day, week, month, year).
	 * @param int    $interval Billing interval.
	 * @return int Number of days.
	 */
	private function get_billing_period_days( $period, $interval = 1 ) {
		$days_map = array(
			'day'   => 1,
			'week'  => 7,
			'month' => 30,
			'year'  => 365,
		);

		$base_days = $days_map[ $period ] ?? 30;

		return $base_days * (int) $interval;
	}

	/**
	 * Process scheduled subscription payment.
	 *
	 * @param float    $amount_to_charge Amount to charge.
	 * @param WC_Order $renewal_order    Renewal order.
	 */
	public function scheduled_subscription_payment( $amount_to_charge, $renewal_order ) {
		$order_id = $renewal_order->get_id();

		$this->get_logger()->info(
			sprintf(
				"Processing scheduled subscription payment for order #%d\n" .
				'Amount to charge: %s %s',
				$order_id,
				$amount_to_charge,
				$renewal_order->get_currency()
			)
		);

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

			$this->get_logger()->info(
				sprintf(
					"Creating renewal payment for order #%d\n" .
					"Endpoint: POST /payments\n" .
					"Membership ID: %s\n" .
					'Payload: %s',
					$order_id,
					$membership_id,
					wp_json_encode( $payment_data, JSON_PRETTY_PRINT )
				)
			);

			$result = $api_client->create_payment( $payment_data );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			// Payment successful.
			$renewal_order->payment_complete( $result['id'] ?? '' );
			$renewal_order->update_meta_data( '_whop_payment_id', $result['id'] ?? '' );
			$renewal_order->save();

			$this->get_logger()->info(
				sprintf(
					"Subscription renewal payment completed for order #%d\n" .
					'Response: %s',
					$order_id,
					wp_json_encode( $result, JSON_PRETTY_PRINT )
				)
			);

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

		try {
			$api_client = $this->get_api_client();

			$refund_data = array(
				'amount' => $amount,
				'reason' => $reason,
			);

			$this->get_logger()->info(
				sprintf(
					"Processing refund for order #%d\n" .
					"Endpoint: POST /payments/%s/refund\n" .
					"Whop Payment ID: %s\n" .
					'Payload: %s',
					$order_id,
					$whop_payment_id,
					$whop_payment_id,
					wp_json_encode( $refund_data, JSON_PRETTY_PRINT )
				)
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

			$this->get_logger()->info(
				sprintf(
					"Refund completed for order #%d\n" .
					'Response: %s',
					$order_id,
					wp_json_encode( $result, JSON_PRETTY_PRINT )
				)
			);

			return true;

		} catch ( Exception $e ) {
			$this->get_logger()->error(
				sprintf(
					"Refund failed for order #%d\n" .
					'Error: %s',
					$order_id,
					$e->getMessage()
				)
			);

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

		$purchase_url = $order->get_meta( '_whop_purchase_url' );

		if ( ! empty( $purchase_url ) ) {
			echo '<script>window.location.href = "' . esc_url( $purchase_url ) . '";</script>';
			echo '<p><a href="' . esc_url( $purchase_url ) . '" class="button alt">' . esc_html__( 'Click here if you are not redirected automatically.', 'whop-payment-gateway' ) . '</a></p>';
		} else {
			echo '<p class="woocommerce-error">' . esc_html__( 'No payment URL available. Please contact support.', 'whop-payment-gateway' ) . '</p>';
		}
	}
}
