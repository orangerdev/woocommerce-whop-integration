<?php
/**
 * API Client Class
 *
 * Handles all communication with the Whop API.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_API_Client Class.
 */
class Whop_API_Client {

	/**
	 * API v5 base URL (for company endpoint).
	 *
	 * @var string
	 */
	private $base_url_v5 = 'https://api.whop.com/api/v5';

	/**
	 * API v1 base URL (for products, plans, memberships, etc).
	 *
	 * @var string
	 */
	private $base_url_v1 = 'https://api.whop.com/api/v1';

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Company ID.
	 *
	 * @var string
	 */
	private $company_id;

	/**
	 * Test mode.
	 *
	 * @var bool
	 */
	private $test_mode;

	/**
	 * Logger instance.
	 *
	 * @var Whop_Logger
	 */
	private $logger;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private $timeout = 30;

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Get settings from WooCommerce gateway settings.
		$gateway_settings = get_option( 'woocommerce_whop_settings', array() );

		$this->api_key    = isset( $gateway_settings['api_key'] ) ? $gateway_settings['api_key'] : '';
		$this->company_id = isset( $gateway_settings['company_id'] ) ? $gateway_settings['company_id'] : '';
		$this->test_mode  = isset( $gateway_settings['testmode'] ) && 'yes' === $gateway_settings['testmode'];
		$this->logger     = whop_gateway()->get_logger();
	}

	/**
	 * Make HTTP request to Whop API.
	 *
	 * @param string $endpoint    API endpoint.
	 * @param string $method      HTTP method (GET, POST, PATCH, DELETE).
	 * @param array  $body        Request body.
	 * @param string $api_version API version to use ('v5' or 'v1'). Default 'v1'.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 * @throws Exception If API request fails.
	 */
	private function request( $endpoint, $method = 'GET', $body = null, $api_version = 'v1' ) {
		$base_url = 'v5' === $api_version ? $this->base_url_v5 : $this->base_url_v1;
		$url = $base_url . $endpoint;

		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'User-Agent'    => 'WooCommerce-Whop-Gateway/' . WHOP_GATEWAY_VERSION,
		);

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $this->timeout,
		);

		if ( $body && in_array( $method, array( 'POST', 'PATCH', 'PUT' ), true ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		// Log detailed request when debug mode is enabled.
		$this->logger->log_api_request( $url, $method, $body ?? array(), $headers );

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->logger->error(
				'API Request Error: ' . $response->get_error_message(),
				array(
					'url'      => $url,
					'endpoint' => $endpoint,
					'method'   => $method,
					'body'     => $body ?? array(),
					'error'    => $response->get_error_message(),
				)
			);
			throw new Exception( $response->get_error_message() );
		}

		$status_code   = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );
		$data          = json_decode( $response_body, true );

		// Log detailed response when debug mode is enabled.
		$this->logger->log_api_response( $url, $method, $status_code, $data );

		// Handle error responses.
		if ( $status_code >= 400 ) {
			$error_message = $data['message'] ?? $data['error'] ?? 'Unknown API error';
			$this->logger->error(
				sprintf( 'API Error: %s (Status: %d)', $error_message, $status_code ),
				array(
					'url'         => $url,
					'endpoint'    => $endpoint,
					'method'      => $method,
					'body'        => $body ?? array(),
					'status_code' => $status_code,
					'response'    => $data,
				)
			);
			throw new Exception( $error_message, $status_code );
		}

		return $data;
	}

	/**
	 * Check if API credentials are configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return ! empty( $this->api_key ) && ! empty( $this->company_id );
	}

	/**
	 * Validate API credentials.
	 *
	 * @return bool|WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate_credentials() {
		if ( ! $this->is_configured() ) {
			return new WP_Error(
				'whop_not_configured',
				__( 'Whop API credentials are not configured.', 'whop-payment-gateway' )
			);
		}

		try {
			// Try to fetch company info to validate credentials.
			$this->get_company();
			return true;
		} catch ( Exception $e ) {
			return new WP_Error(
				'whop_invalid_credentials',
				$e->getMessage()
			);
		}
	}

	/**
	 * Get company information.
	 *
	 * @return array Company data.
	 */
	public function get_company() {
		return $this->request( '/company', 'GET', null, 'v5' );
	}

	// =========================================================================
	// PAYMENTS
	// =========================================================================

	/**
	 * Create a payment.
	 *
	 * @param array $data Payment data.
	 * @return array Payment response.
	 */
	public function create_payment( $data ) {
		$payload = array_merge(
			array(
				'company_id' => $this->company_id,
			),
			$data
		);

		return $this->request( '/payments', 'POST', $payload );
	}

	/**
	 * Get a payment by ID.
	 *
	 * @param string $payment_id Payment ID.
	 * @return array Payment data.
	 */
	public function get_payment( $payment_id ) {
		return $this->request( '/payments/' . $payment_id . '?company_id=' . $this->company_id );
	}

	/**
	 * Create a checkout session.
	 *
	 * @param array $data Checkout data.
	 * @return array Checkout session response.
	 */
	public function create_checkout_session( $data ) {
		$payload = array_merge(
			array(
				'company_id' => $this->company_id,
			),
			$data
		);

		return $this->request( '/checkout_sessions', 'POST', $payload );
	}

	/**
	 * Refund a payment.
	 *
	 * @param string $payment_id Payment ID.
	 * @param float  $amount     Refund amount (optional for full refund).
	 * @param string $reason     Refund reason.
	 * @return array Refund response.
	 */
	public function refund_payment( $payment_id, $amount = null, $reason = '' ) {
		$data = array(
			'company_id' => $this->company_id,
		);

		if ( null !== $amount ) {
			$data['amount'] = (int) ( $amount * 100 ); // Convert to cents.
		}

		if ( ! empty( $reason ) ) {
			$data['reason'] = $reason;
		}

		return $this->request( '/payments/' . $payment_id . '/refund', 'POST', $data );
	}

	// =========================================================================
	// MEMBERSHIPS
	// =========================================================================

	/**
	 * Create a membership.
	 *
	 * @param array $data Membership data.
	 * @return array Membership response.
	 */
	public function create_membership( $data ) {
		$payload = array_merge(
			array(
				'company_id' => $this->company_id,
			),
			$data
		);
		return $this->request( '/memberships', 'POST', $payload );
	}

	/**
	 * Get a membership by ID.
	 *
	 * @param string $membership_id Membership ID.
	 * @return array Membership data.
	 */
	public function get_membership( $membership_id ) {
		return $this->request( '/memberships/' . $membership_id . '?company_id=' . $this->company_id );
	}

	/**
	 * Update a membership.
	 *
	 * @param string $membership_id Membership ID.
	 * @param array  $data          Data to update.
	 * @return array Updated membership data.
	 */
	public function update_membership( $membership_id, $data ) {
		$payload = array_merge(
			array(
				'company_id' => $this->company_id,
			),
			$data
		);
		return $this->request( '/memberships/' . $membership_id, 'PATCH', $payload );
	}

	/**
	 * Cancel a membership.
	 *
	 * @param string $membership_id       Membership ID.
	 * @param bool   $cancel_at_period_end Whether to cancel at the end of the current period.
	 * @param string $reason              Cancellation reason.
	 * @return array Cancellation response.
	 */
	public function cancel_membership( $membership_id, $cancel_at_period_end = true, $reason = '' ) {
		$data = array(
			'company_id'           => $this->company_id,
			'cancel_at_period_end' => $cancel_at_period_end,
		);

		if ( ! empty( $reason ) ) {
			$data['reason'] = $reason;
		}

		return $this->request( '/memberships/' . $membership_id . '/cancel', 'POST', $data );
	}

	/**
	 * Pause a membership.
	 *
	 * @param string $membership_id Membership ID.
	 * @return array Membership response.
	 */
	public function pause_membership( $membership_id ) {
		return $this->update_membership(
			$membership_id,
			array( 'status' => 'paused' )
		);
	}

	/**
	 * Resume a membership.
	 *
	 * @param string $membership_id Membership ID.
	 * @return array Membership response.
	 */
	public function resume_membership( $membership_id ) {
		return $this->update_membership(
			$membership_id,
			array( 'status' => 'active' )
		);
	}

	/**
	 * List memberships for a user.
	 *
	 * @param string $user_id Whop user ID.
	 * @return array List of memberships.
	 */
	public function list_memberships( $user_id = '' ) {
		$endpoint = '/memberships?company_id=' . $this->company_id;
		if ( ! empty( $user_id ) ) {
			$endpoint .= '&user_id=' . $user_id;
		}
		return $this->request( $endpoint );
	}

	// =========================================================================
	// USERS
	// =========================================================================

	/**
	 * Get or create a user.
	 *
	 * @param string $email User email.
	 * @param string $name  User name (optional).
	 * @return array User data.
	 */
	public function get_or_create_user( $email, $name = '' ) {
		$data = array(
			'company_id' => $this->company_id,
			'email'      => $email,
		);

		if ( ! empty( $name ) ) {
			$data['name'] = $name;
		}

		return $this->request( '/users', 'POST', $data );
	}

	/**
	 * Get a user by ID.
	 *
	 * @param string $user_id User ID.
	 * @return array User data.
	 */
	public function get_user( $user_id ) {
		return $this->request( '/users/' . $user_id . '?company_id=' . $this->company_id );
	}

	/**
	 * Check if a user has access to a product.
	 *
	 * @param string $email      User email.
	 * @param string $product_id Product ID.
	 * @return array Access check response.
	 */
	public function check_user_access( $email, $product_id ) {
		return $this->request(
			'/users/check-access',
			'POST',
			array(
				'company_id' => $this->company_id,
				'email'      => $email,
				'product_id' => $product_id,
			)
		);
	}

	// =========================================================================
	// PRODUCTS
	// =========================================================================

	/**
	 * Get a product by ID.
	 *
	 * @param string $product_id Product ID.
	 * @return array Product data.
	 */
	public function get_product( $product_id ) {
		return $this->request( '/products/' . $product_id . '?company_id=' . $this->company_id );
	}

	/**
	 * List products.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Items per page.
	 * @return array List of products.
	 */
	public function list_products( $page = 1, $per_page = 50 ) {
		return $this->request( '/products?company_id=' . $this->company_id . '&page=' . $page . '&per_page=' . $per_page );
	}

	/**
	 * Get all products (alias for list_products).
	 *
	 * @return array List of products with 'data' key.
	 */
	public function get_products() {
		return $this->list_products( 1, 100 );
	}

	// =========================================================================
	// PLANS
	// =========================================================================

	/**
	 * Get a plan by ID.
	 *
	 * @param string $plan_id Plan ID.
	 * @return array Plan data.
	 */
	public function get_plan( $plan_id ) {
		return $this->request( '/plans/' . $plan_id . '?company_id=' . $this->company_id );
	}

	/**
	 * Create a new plan.
	 *
	 * @param array $data Plan data including:
	 *   - product_id (required): The Whop product ID.
	 *   - plan_type: 'one_time' or 'renewal'.
	 *   - initial_price: The initial/one-time price.
	 *   - renewal_price: The renewal price (for subscriptions).
	 *   - billing_period: Days between recurring charges.
	 *   - currency: Three-letter ISO currency code.
	 *   - title: Display name of the plan.
	 *   - description: Text description of the plan.
	 *   - visibility: 'visible', 'hidden', 'archived', or 'quick_link'.
	 *   - internal_notes: Private notes.
	 * @return array Plan response including id, invoice.id, and purchase_url.
	 */
	public function create_plan( $data ) {
		$payload = array_merge(
			array(
				'company_id' => $this->company_id,
			),
			$data
		);

		return $this->request( '/plans', 'POST', $payload );
	}

	/**
	 * List plans for a product.
	 *
	 * @param string $product_id Product ID.
	 * @return array List of plans.
	 */
	public function list_plans( $product_id = '' ) {
		$endpoint = '/plans?company_id=' . $this->company_id;
		if ( ! empty( $product_id ) ) {
			$endpoint .= '&product_id=' . $product_id;
		}
		return $this->request( $endpoint );
	}

	/**
	 * Get all plans.
	 *
	 * @return array List of plans with 'data' key.
	 */
	public function get_plans() {
		return $this->list_plans();
	}

	// =========================================================================
	// WEBHOOKS
	// =========================================================================

	/**
	 * Register a webhook.
	 *
	 * @param string $url    Webhook URL.
	 * @param array  $events Events to subscribe to.
	 * @return array Webhook registration response.
	 */
	public function register_webhook( $url, $events ) {
		return $this->request(
			'/webhooks',
			'POST',
			array(
				'company_id' => $this->company_id,
				'url'        => $url,
				'events'     => $events,
			)
		);
	}

	/**
	 * Delete a webhook.
	 *
	 * @param string $webhook_id Webhook ID.
	 * @return array Delete response.
	 */
	public function delete_webhook( $webhook_id ) {
		return $this->request( '/webhooks/' . $webhook_id . '?company_id=' . $this->company_id, 'DELETE' );
	}

	/**
	 * Verify webhook signature.
	 *
	 * @param string $payload   Raw request body.
	 * @param string $signature Signature from headers.
	 * @param string $secret    Webhook secret.
	 * @return bool True if signature is valid.
	 */
	public function verify_webhook_signature( $payload, $signature, $secret = null ) {
		if ( null === $secret ) {
			$gateway_settings = get_option( 'woocommerce_whop_settings', array() );
			$secret = isset( $gateway_settings['webhook_secret'] ) ? $gateway_settings['webhook_secret'] : '';
		}

		if ( empty( $secret ) ) {
			return false;
		}

		$computed_signature = hash_hmac( 'sha256', $payload, $secret );

		return hash_equals( $computed_signature, $signature );
	}

	// =========================================================================
	// HELPER METHODS
	// =========================================================================

	/**
	 * Set API key.
	 *
	 * @param string $api_key API key.
	 */
	public function set_api_key( $api_key ) {
		$this->api_key = $api_key;
	}

	/**
	 * Set company ID.
	 *
	 * @param string $company_id Company ID.
	 */
	public function set_company_id( $company_id ) {
		$this->company_id = $company_id;
	}

	/**
	 * Set test mode.
	 *
	 * @param bool $test_mode Enable test mode.
	 */
	public function set_test_mode( $test_mode ) {
		$this->test_mode = (bool) $test_mode;
	}

	/**
	 * Check if in test mode.
	 *
	 * @return bool
	 */
	public function is_test_mode() {
		return $this->test_mode;
	}

	/**
	 * Convert amount to cents.
	 *
	 * @param float $amount Amount in decimal.
	 * @return int Amount in cents.
	 */
	public function to_cents( $amount ) {
		return (int) round( $amount * 100 );
	}

	/**
	 * Convert cents to amount.
	 *
	 * @param int $cents Amount in cents.
	 * @return float Amount in decimal.
	 */
	public function from_cents( $cents ) {
		return (float) ( $cents / 100 );
	}
}
