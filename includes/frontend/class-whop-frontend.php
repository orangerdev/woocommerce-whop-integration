<?php
/**
 * Frontend Class
 *
 * Handles all frontend functionality for Whop Payment Gateway.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Frontend Class.
 */
class Whop_Frontend {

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
		// Enqueue scripts and styles.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// My Account - Whop Memberships.
		add_action( 'init', array( $this, 'add_endpoints' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_items' ) );
		add_action( 'woocommerce_account_whop-memberships_endpoint', array( $this, 'memberships_content' ) );

		// Thank you page.
		add_action( 'woocommerce_thankyou_whop', array( $this, 'thankyou_content' ), 10, 1 );

		// Order details.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details_whop_info' ), 10, 1 );

		// Checkout validation.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'checkout_validation' ), 10, 2 );
	}

	/**
	 * Enqueue frontend scripts and styles.
	 */
	public function enqueue_scripts() {
		// Only load on relevant pages.
		if ( ! is_checkout() && ! is_account_page() && ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		wp_enqueue_style(
			'whop-frontend',
			WHOP_GATEWAY_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			WHOP_GATEWAY_VERSION
		);

		wp_enqueue_script(
			'whop-frontend',
			WHOP_GATEWAY_PLUGIN_URL . 'assets/js/frontend.js',
			array( 'jquery' ),
			WHOP_GATEWAY_VERSION,
			true
		);

		wp_localize_script(
			'whop-frontend',
			'whopFrontend',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'whop_frontend_nonce' ),
				'i18n'    => array(
					'processing' => __( 'Processing...', 'whop-payment-gateway' ),
					'error'      => __( 'An error occurred. Please try again.', 'whop-payment-gateway' ),
				),
			)
		);
	}

	/**
	 * Add custom endpoints.
	 */
	public function add_endpoints() {
		add_rewrite_endpoint( 'whop-memberships', EP_ROOT | EP_PAGES );
	}

	/**
	 * Add menu items to My Account.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public function add_menu_items( $items ) {
		// Only show if user has Whop memberships.
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return $items;
		}

		$whop_user_id = get_user_meta( $user_id, '_whop_user_id', true );

		if ( empty( $whop_user_id ) ) {
			return $items;
		}

		// Insert before logout.
		$logout = false;
		if ( isset( $items['customer-logout'] ) ) {
			$logout = $items['customer-logout'];
			unset( $items['customer-logout'] );
		}

		$items['whop-memberships'] = __( 'Whop Memberships', 'whop-payment-gateway' );

		if ( $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Whop Memberships endpoint content.
	 */
	public function memberships_content() {
		$user_id      = get_current_user_id();
		$whop_user_id = get_user_meta( $user_id, '_whop_user_id', true );

		if ( empty( $whop_user_id ) ) {
			echo '<p>' . esc_html__( 'You do not have any Whop memberships.', 'whop-payment-gateway' ) . '</p>';
			return;
		}

		// Get memberships from Whop.
		try {
			$api_client  = new Whop_API_Client();
			$memberships = $api_client->get_user_memberships( $whop_user_id );

			if ( is_wp_error( $memberships ) ) {
				echo '<p>' . esc_html__( 'Unable to retrieve memberships. Please try again later.', 'whop-payment-gateway' ) . '</p>';
				return;
			}

			if ( empty( $memberships['data'] ) ) {
				echo '<p>' . esc_html__( 'You do not have any active Whop memberships.', 'whop-payment-gateway' ) . '</p>';
				return;
			}

			$this->render_memberships_list( $memberships['data'] );

		} catch ( Exception $e ) {
			echo '<p>' . esc_html__( 'Unable to retrieve memberships. Please try again later.', 'whop-payment-gateway' ) . '</p>';
		}
	}

	/**
	 * Render memberships list.
	 *
	 * @param array $memberships Memberships data.
	 */
	private function render_memberships_list( $memberships ) {
		?>
		<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Membership', 'whop-payment-gateway' ); ?></th>
					<th><?php esc_html_e( 'Status', 'whop-payment-gateway' ); ?></th>
					<th><?php esc_html_e( 'Started', 'whop-payment-gateway' ); ?></th>
					<th><?php esc_html_e( 'Expires', 'whop-payment-gateway' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'whop-payment-gateway' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $memberships as $membership ) : ?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Membership', 'whop-payment-gateway' ); ?>">
							<?php echo esc_html( $membership['product']['name'] ?? $membership['id'] ); ?>
						</td>
						<td data-title="<?php esc_attr_e( 'Status', 'whop-payment-gateway' ); ?>">
							<?php $this->render_membership_status( $membership['status'] ?? 'unknown' ); ?>
						</td>
						<td data-title="<?php esc_attr_e( 'Started', 'whop-payment-gateway' ); ?>">
							<?php
							if ( ! empty( $membership['created_at'] ) ) {
								echo esc_html( date_i18n( wc_date_format(), strtotime( $membership['created_at'] ) ) );
							} else {
								echo '—';
							}
							?>
						</td>
						<td data-title="<?php esc_attr_e( 'Expires', 'whop-payment-gateway' ); ?>">
							<?php
							if ( ! empty( $membership['expires_at'] ) ) {
								echo esc_html( date_i18n( wc_date_format(), strtotime( $membership['expires_at'] ) ) );
							} else {
								esc_html_e( 'Never', 'whop-payment-gateway' );
							}
							?>
						</td>
						<td data-title="<?php esc_attr_e( 'Actions', 'whop-payment-gateway' ); ?>">
							<?php if ( ! empty( $membership['discord_account_id'] ) ) : ?>
								<span class="whop-discord-connected">
									<?php esc_html_e( 'Discord Connected', 'whop-payment-gateway' ); ?>
								</span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render membership status badge.
	 *
	 * @param string $status Membership status.
	 */
	private function render_membership_status( $status ) {
		$status_labels = array(
			'active'    => __( 'Active', 'whop-payment-gateway' ),
			'trialing'  => __( 'Trial', 'whop-payment-gateway' ),
			'past_due'  => __( 'Past Due', 'whop-payment-gateway' ),
			'canceled'  => __( 'Canceled', 'whop-payment-gateway' ),
			'expired'   => __( 'Expired', 'whop-payment-gateway' ),
			'completed' => __( 'Completed', 'whop-payment-gateway' ),
		);

		$status_classes = array(
			'active'    => 'success',
			'trialing'  => 'info',
			'past_due'  => 'warning',
			'canceled'  => 'error',
			'expired'   => 'error',
			'completed' => 'success',
		);

		$label = $status_labels[ $status ] ?? ucfirst( $status );
		$class = $status_classes[ $status ] ?? 'default';

		echo '<span class="whop-status-badge whop-status-' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Thank you page content.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_content( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$whop_payment_id    = $order->get_meta( '_whop_payment_id' );
		$whop_membership_id = $order->get_meta( '_whop_membership_id' );
		$sync_status        = $order->get_meta( '_whop_sync_status' );

		if ( empty( $whop_payment_id ) && empty( $whop_membership_id ) && 'synced' !== $sync_status ) {
			return;
		}

		?>
		<div class="whop-thankyou-info">
			<h2><?php esc_html_e( 'Whop Membership', 'whop-payment-gateway' ); ?></h2>

			<?php if ( ! empty( $whop_membership_id ) ) : ?>
				<p>
					<?php esc_html_e( 'Your Whop membership has been created successfully.', 'whop-payment-gateway' ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Membership ID:', 'whop-payment-gateway' ); ?></strong>
					<code><?php echo esc_html( $whop_membership_id ); ?></code>
				</p>
			<?php elseif ( ! empty( $whop_payment_id ) ) : ?>
				<p>
					<?php esc_html_e( 'Your payment has been processed through Whop.', 'whop-payment-gateway' ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Payment ID:', 'whop-payment-gateway' ); ?></strong>
					<code><?php echo esc_html( $whop_payment_id ); ?></code>
				</p>
			<?php endif; ?>

			<?php
			// Show access instructions.
			$access_url = apply_filters( 'whop_gateway_access_url', 'https://whop.com/hub', $order );
			?>
			<p>
				<a href="<?php echo esc_url( $access_url ); ?>" target="_blank" class="button">
					<?php esc_html_e( 'Access Your Content', 'whop-payment-gateway' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Order details - Whop info.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function order_details_whop_info( $order ) {
		if ( 'whop' !== $order->get_payment_method() ) {
			return;
		}

		$whop_payment_id    = $order->get_meta( '_whop_payment_id' );
		$whop_membership_id = $order->get_meta( '_whop_membership_id' );

		if ( empty( $whop_payment_id ) && empty( $whop_membership_id ) ) {
			return;
		}

		?>
		<h2><?php esc_html_e( 'Whop Details', 'whop-payment-gateway' ); ?></h2>
		<table class="woocommerce-table shop_table whop-details">
			<?php if ( ! empty( $whop_payment_id ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Payment ID', 'whop-payment-gateway' ); ?></th>
					<td><code><?php echo esc_html( $whop_payment_id ); ?></code></td>
				</tr>
			<?php endif; ?>

			<?php if ( ! empty( $whop_membership_id ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Membership ID', 'whop-payment-gateway' ); ?></th>
					<td><code><?php echo esc_html( $whop_membership_id ); ?></code></td>
				</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * Checkout validation.
	 *
	 * @param array    $data   Posted data.
	 * @param WP_Error $errors Validation errors.
	 */
	public function checkout_validation( $data, $errors ) {
		// Check if Whop gateway is selected.
		if ( 'whop' !== $data['payment_method'] ) {
			return;
		}

		// Validate that products have Whop mapping for subscription products.
		$cart = WC()->cart;

		if ( ! $cart ) {
			return;
		}

		$has_subscription = false;
		$missing_mapping  = array();

		foreach ( $cart->get_cart() as $cart_item ) {
			$product_id = $cart_item['product_id'];
			$product    = wc_get_product( $product_id );

			if ( ! $product ) {
				continue;
			}

			// Check if subscription product.
			if ( class_exists( 'WC_Subscriptions_Product' ) && WC_Subscriptions_Product::is_subscription( $product ) ) {
				$has_subscription = true;

				$whop_plan_id = $product->get_meta( '_whop_plan_id' );

				// Check for default plan.
				if ( empty( $whop_plan_id ) ) {
					$gateway = WC()->payment_gateways()->payment_gateways()['whop'] ?? null;

					if ( $gateway ) {
						$whop_plan_id = $gateway->get_option( 'default_plan_id' );
					}
				}

				if ( empty( $whop_plan_id ) ) {
					$missing_mapping[] = $product->get_name();
				}
			}
		}

		// Add error if subscription products don't have Whop mapping.
		if ( ! empty( $missing_mapping ) ) {
			$errors->add(
				'whop_missing_mapping',
				sprintf(
					/* translators: %s: Product names */
					__( 'The following subscription products are not configured for Whop: %s. Please contact support.', 'whop-payment-gateway' ),
					implode( ', ', $missing_mapping )
				)
			);
		}
	}

	/**
	 * Flush rewrite rules on activation.
	 */
	public static function flush_rewrite_rules() {
		$frontend = new self();
		$frontend->add_endpoints();
		flush_rewrite_rules();
	}
}
