<?php
/**
 * Plugin Name: Whop Payment Gateway for WooCommerce
 * Plugin URI: https://hypestacks.com/whop-payment-gateway
 * Description: Integrates Whop as a payment processor for WooCommerce with full subscription and membership management.
 * Version: 1.0.0
 * Author: Hypestacks Development Team
 * Author URI: https://hypestacks.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: whop-payment-gateway
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 * WC tested up to: 9.5
 *
 * @package Whop_Payment_Gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin constants.
 */
define( 'WHOP_GATEWAY_VERSION', '1.0.0' );
define( 'WHOP_GATEWAY_PLUGIN_FILE', __FILE__ );
define( 'WHOP_GATEWAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WHOP_GATEWAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WHOP_GATEWAY_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Main plugin class.
 *
 * @since 1.0.0
 */
final class Whop_Payment_Gateway {

	/**
	 * Plugin instance.
	 *
	 * @var Whop_Payment_Gateway
	 */
	private static $instance = null;

	/**
	 * API Client instance.
	 *
	 * @var Whop_API_Client
	 */
	public $api_client = null;

	/**
	 * Logger instance.
	 *
	 * @var Whop_Logger
	 */
	public $logger = null;

	/**
	 * Minimum PHP version required.
	 *
	 * @var string
	 */
	const MIN_PHP_VERSION = '8.1';

	/**
	 * Minimum WordPress version required.
	 *
	 * @var string
	 */
	const MIN_WP_VERSION = '6.0';

	/**
	 * Minimum WooCommerce version required.
	 *
	 * @var string
	 */
	const MIN_WC_VERSION = '8.0';

	/**
	 * Get plugin instance.
	 *
	 * @return Whop_Payment_Gateway
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->define_tables();
		$this->init_hooks();
	}

	/**
	 * Define custom database tables.
	 */
	private function define_tables() {
		global $wpdb;
		$wpdb->whop_webhook_logs = $wpdb->prefix . 'whop_webhook_logs';
		$wpdb->whop_sync_queue   = $wpdb->prefix . 'whop_sync_queue';
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Register activation/deactivation hooks.
		register_activation_hook( WHOP_GATEWAY_PLUGIN_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( WHOP_GATEWAY_PLUGIN_FILE, array( $this, 'deactivate' ) );

		// Check requirements before loading.
		add_action( 'plugins_loaded', array( $this, 'check_requirements' ), 1 );

		// Load plugin after requirements check.
		add_action( 'plugins_loaded', array( $this, 'init_plugin' ), 10 );

		// Declare HPOS compatibility.
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
	}

	/**
	 * Check plugin requirements.
	 *
	 * @return bool
	 */
	public function check_requirements() {
		$errors = array();

		// Check PHP version.
		if ( version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '<' ) ) {
			$errors[] = sprintf(
				/* translators: 1: Required PHP version, 2: Current PHP version */
				__( 'Whop Payment Gateway requires PHP %1$s or higher. You are running PHP %2$s.', 'whop-payment-gateway' ),
				self::MIN_PHP_VERSION,
				PHP_VERSION
			);
		}

		// Check WordPress version.
		if ( version_compare( get_bloginfo( 'version' ), self::MIN_WP_VERSION, '<' ) ) {
			$errors[] = sprintf(
				/* translators: 1: Required WordPress version, 2: Current WordPress version */
				__( 'Whop Payment Gateway requires WordPress %1$s or higher. You are running WordPress %2$s.', 'whop-payment-gateway' ),
				self::MIN_WP_VERSION,
				get_bloginfo( 'version' )
			);
		}

		// Check if WooCommerce is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			$errors[] = __( 'Whop Payment Gateway requires WooCommerce to be installed and activated.', 'whop-payment-gateway' );
		} elseif ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, self::MIN_WC_VERSION, '<' ) ) {
			$errors[] = sprintf(
				/* translators: 1: Required WooCommerce version, 2: Current WooCommerce version */
				__( 'Whop Payment Gateway requires WooCommerce %1$s or higher. You are running WooCommerce %2$s.', 'whop-payment-gateway' ),
				self::MIN_WC_VERSION,
				WC_VERSION
			);
		}

		// Check if WooCommerce Subscriptions is active.
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			$errors[] = __( 'Whop Payment Gateway requires WooCommerce Subscriptions to be installed and activated for subscription features.', 'whop-payment-gateway' );
		}

		// Check required PHP extensions.
		$required_extensions = array( 'curl', 'json', 'openssl', 'mbstring' );
		foreach ( $required_extensions as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$errors[] = sprintf(
					/* translators: %s: PHP extension name */
					__( 'Whop Payment Gateway requires the PHP %s extension.', 'whop-payment-gateway' ),
					$ext
				);
			}
		}

		// Display errors if any.
		if ( ! empty( $errors ) ) {
			add_action(
				'admin_notices',
				function () use ( $errors ) {
					$this->display_admin_notice( $errors );
				}
			);
			return false;
		}

		return true;
	}

	/**
	 * Display admin notice for requirement errors.
	 *
	 * @param array $errors Array of error messages.
	 */
	private function display_admin_notice( $errors ) {
		?>
		<div class="notice notice-error">
			<p><strong><?php esc_html_e( 'Whop Payment Gateway', 'whop-payment-gateway' ); ?></strong></p>
			<ul>
				<?php foreach ( $errors as $error ) : ?>
					<li><?php echo esc_html( $error ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Initialize plugin.
	 */
	public function init_plugin() {
		// Only proceed if requirements are met.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Load text domain.
		$this->load_textdomain();

		// Include required files.
		$this->includes();

		// Initialize components.
		$this->init_components();

		// Add hooks.
		$this->add_hooks();

		/**
		 * Fires after the plugin is fully loaded.
		 *
		 * @since 1.0.0
		 */
		do_action( 'whop_gateway_loaded' );
	}

	/**
	 * Load plugin text domain.
	 */
	private function load_textdomain() {
		load_plugin_textdomain(
			'whop-payment-gateway',
			false,
			dirname( WHOP_GATEWAY_PLUGIN_BASENAME ) . '/languages'
		);
	}

	/**
	 * Include required files.
	 */
	private function includes() {
		// Core classes.
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-installer.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-logger.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-api-client.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-webhook-handler.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-order-sync.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-subscription-sync.php';
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-sync-queue.php';

		// Payment gateway class.
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-gateway.php';

		// Admin classes.
		if ( is_admin() ) {
			require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/admin/class-whop-admin.php';
			require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/admin/class-whop-admin-notices.php';
		}

		// Frontend classes.
		if ( ! is_admin() || wp_doing_ajax() ) {
			require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/frontend/class-whop-frontend.php';
		}
	}

	/**
	 * Initialize plugin components.
	 */
	private function init_components() {
		// Initialize logger.
		$this->logger = new Whop_Logger();

		// Initialize API client.
		$this->api_client = new Whop_API_Client();

		// Initialize webhook handler.
		new Whop_Webhook_Handler();

		// Initialize order sync.
		new Whop_Order_Sync();

		// Initialize subscription sync (only if WC Subscriptions is active).
		if ( class_exists( 'WC_Subscriptions' ) ) {
			new Whop_Subscription_Sync();
		}

		// Initialize sync queue.
		new Whop_Sync_Queue();

		// Initialize admin.
		if ( is_admin() ) {
			new Whop_Admin();
			new Whop_Admin_Notices();
		}

		// Initialize frontend.
		if ( ! is_admin() || wp_doing_ajax() ) {
			new Whop_Frontend();
		}
	}

	/**
	 * Add plugin hooks.
	 */
	private function add_hooks() {
		// Register payment gateway.
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );

		// Add settings link to plugins page.
		add_filter( 'plugin_action_links_' . WHOP_GATEWAY_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );

		// Add meta links to plugins page.
		add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta' ), 10, 2 );
	}

	/**
	 * Declare HPOS compatibility.
	 */
	public function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WHOP_GATEWAY_PLUGIN_FILE, true );
		}
	}

	/**
	 * Add the gateway to WooCommerce.
	 *
	 * @param array $gateways Array of registered gateways.
	 * @return array
	 */
	public function add_gateway( $gateways ) {
		$gateways[] = 'WC_Gateway_Whop';
		return $gateways;
	}

	/**
	 * Add plugin action links.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$plugin_links = array(
			'<a href="' . admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' ) . '">' . __( 'Settings', 'whop-payment-gateway' ) . '</a>',
		);
		return array_merge( $plugin_links, $links );
	}

	/**
	 * Add plugin row meta links.
	 *
	 * @param array  $links Existing row meta links.
	 * @param string $file  Plugin file.
	 * @return array
	 */
	public function add_plugin_row_meta( $links, $file ) {
		if ( WHOP_GATEWAY_PLUGIN_BASENAME === $file ) {
			$row_meta = array(
				'docs'    => '<a href="https://docs.hypestacks.com/whop-gateway" target="_blank">' . __( 'Documentation', 'whop-payment-gateway' ) . '</a>',
				'support' => '<a href="https://hypestacks.com/support" target="_blank">' . __( 'Support', 'whop-payment-gateway' ) . '</a>',
			);
			return array_merge( $links, $row_meta );
		}
		return $links;
	}

	/**
	 * Plugin activation.
	 */
	public function activate() {
		// Check requirements first.
		if ( ! $this->check_requirements() ) {
			return;
		}

		// Run installer.
		require_once WHOP_GATEWAY_PLUGIN_DIR . 'includes/class-whop-installer.php';
		Whop_Installer::install();

		// Set activation transient.
		set_transient( 'whop_gateway_activated', true, 30 );
	}

	/**
	 * Plugin deactivation.
	 */
	public function deactivate() {
		// Clear scheduled actions.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'whop_process_sync_queue' );
			as_unschedule_all_actions( 'whop_retry_failed_sync' );
		}

		// Clear transients.
		delete_transient( 'whop_gateway_activated' );

		/**
		 * Fires when the plugin is deactivated.
		 *
		 * @since 1.0.0
		 */
		do_action( 'whop_gateway_deactivated' );
	}

	/**
	 * Get API client instance.
	 *
	 * @return Whop_API_Client
	 */
	public function get_api_client() {
		return $this->api_client;
	}

	/**
	 * Get logger instance.
	 *
	 * @return Whop_Logger
	 */
	public function get_logger() {
		return $this->logger;
	}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing.
	 */
	public function __wakeup() {
		throw new \Exception( 'Cannot unserialize singleton' );
	}
}

/**
 * Returns the main instance of Whop_Payment_Gateway.
 *
 * @return Whop_Payment_Gateway
 */
function whop_gateway() {
	return Whop_Payment_Gateway::instance();
}

// Initialize the plugin.
whop_gateway();
