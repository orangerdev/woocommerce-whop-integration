<?php
/**
 * Admin Notices Class
 *
 * Handles admin notices for Whop Payment Gateway.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Admin_Notices Class.
 */
class Whop_Admin_Notices {

	/**
	 * Notices to be displayed.
	 *
	 * @var array
	 */
	private $notices = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'display_notices' ) );
		add_action( 'admin_init', array( $this, 'check_requirements' ) );
		add_action( 'admin_init', array( $this, 'handle_notice_dismissal' ) );
	}

	/**
	 * Check requirements and add notices.
	 */
	public function check_requirements() {
		// Check if WooCommerce is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->add_notice(
				'woocommerce_required',
				__( 'Whop Payment Gateway requires WooCommerce to be installed and active.', 'whop-payment-gateway' ),
				'error',
				false
			);
			return;
		}

		// Check WooCommerce version.
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.0', '<' ) ) {
			$this->add_notice(
				'woocommerce_version',
				sprintf(
					/* translators: 1: Required version, 2: Current version */
					__( 'Whop Payment Gateway requires WooCommerce %1$s or higher. You are running version %2$s.', 'whop-payment-gateway' ),
					'8.0',
					WC_VERSION
				),
				'error',
				false
			);
		}

		// Check PHP version.
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			$this->add_notice(
				'php_version',
				sprintf(
					/* translators: 1: Required version, 2: Current version */
					__( 'Whop Payment Gateway requires PHP %1$s or higher. You are running version %2$s.', 'whop-payment-gateway' ),
					'8.1',
					PHP_VERSION
				),
				'error',
				false
			);
		}

		// Check if gateway is configured.
		$this->check_gateway_configuration();

		// Check for failed syncs.
		$this->check_failed_syncs();

		// Check Action Scheduler.
		$this->check_action_scheduler();
	}

	/**
	 * Check gateway configuration.
	 */
	private function check_gateway_configuration() {
		// Don't show on settings page.
		if ( isset( $_GET['page'] ) && 'wc-settings' === $_GET['page'] ) {
			return;
		}

		// Check if dismissed.
		if ( $this->is_notice_dismissed( 'gateway_not_configured' ) ) {
			return;
		}

		$gateway = WC()->payment_gateways();
		if ( ! $gateway ) {
			return;
		}

		$gateways = $gateway->payment_gateways();
		if ( ! isset( $gateways['whop'] ) ) {
			return;
		}

		$whop_gateway = $gateways['whop'];
		$api_key      = $whop_gateway->get_option( 'api_key' );
		$company_id   = $whop_gateway->get_option( 'company_id' );

		if ( empty( $api_key ) || empty( $company_id ) ) {
			$this->add_notice(
				'gateway_not_configured',
				sprintf(
					/* translators: %s: Settings URL */
					__( 'Whop Payment Gateway is not configured. <a href="%s">Click here to configure</a>.', 'whop-payment-gateway' ),
					admin_url( 'admin.php?page=wc-settings&tab=checkout&section=whop' )
				),
				'warning',
				true
			);
		}
	}

	/**
	 * Check for failed syncs.
	 */
	private function check_failed_syncs() {
		// Don't show on Whop pages.
		if ( isset( $_GET['page'] ) && 'whop-gateway' === $_GET['page'] ) {
			return;
		}

		// Check if dismissed recently.
		if ( $this->is_notice_dismissed( 'failed_syncs', HOUR_IN_SECONDS ) ) {
			return;
		}

		global $wpdb;

		$failed_count = $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}whop_sync_queue WHERE status = 'failed'"
		);

		if ( $failed_count > 0 ) {
			$this->add_notice(
				'failed_syncs',
				sprintf(
					/* translators: 1: Number of failed syncs, 2: URL to sync queue */
					_n(
						'Whop Payment Gateway: %1$d sync operation has failed. <a href="%2$s">View sync queue</a>.',
						'Whop Payment Gateway: %1$d sync operations have failed. <a href="%2$s">View sync queue</a>.',
						$failed_count,
						'whop-payment-gateway'
					),
					$failed_count,
					admin_url( 'admin.php?page=whop-gateway&tab=sync-queue' )
				),
				'error',
				true
			);
		}
	}

	/**
	 * Check Action Scheduler.
	 */
	private function check_action_scheduler() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			$this->add_notice(
				'action_scheduler_missing',
				__( 'Whop Payment Gateway: Action Scheduler is not available. Sync retries may not work correctly.', 'whop-payment-gateway' ),
				'warning',
				true
			);
		}
	}

	/**
	 * Add a notice.
	 *
	 * @param string $id          Notice ID.
	 * @param string $message     Notice message.
	 * @param string $type        Notice type (error, warning, success, info).
	 * @param bool   $dismissible Whether the notice is dismissible.
	 */
	public function add_notice( $id, $message, $type = 'info', $dismissible = true ) {
		$this->notices[ $id ] = array(
			'message'     => $message,
			'type'        => $type,
			'dismissible' => $dismissible,
		);
	}

	/**
	 * Display notices.
	 */
	public function display_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		foreach ( $this->notices as $id => $notice ) {
			// Skip if dismissed.
			if ( $notice['dismissible'] && $this->is_notice_dismissed( $id ) ) {
				continue;
			}

			$classes = array( 'notice', 'notice-' . $notice['type'] );
			if ( $notice['dismissible'] ) {
				$classes[] = 'is-dismissible';
			}

			printf(
				'<div id="whop-notice-%s" class="%s" data-notice-id="%s"><p>%s</p>%s</div>',
				esc_attr( $id ),
				esc_attr( implode( ' ', $classes ) ),
				esc_attr( $id ),
				wp_kses_post( $notice['message'] ),
				$notice['dismissible'] ? $this->get_dismiss_script( $id ) : ''
			);
		}
	}

	/**
	 * Get dismiss script for a notice.
	 *
	 * @param string $id Notice ID.
	 * @return string
	 */
	private function get_dismiss_script( $id ) {
		$nonce = wp_create_nonce( 'whop_dismiss_notice_' . $id );

		return sprintf(
			'<script>
				jQuery(document).ready(function($) {
					$("#whop-notice-%1$s").on("click", ".notice-dismiss", function() {
						$.post(ajaxurl, {
							action: "whop_dismiss_notice",
							notice_id: "%1$s",
							nonce: "%2$s"
						});
					});
				});
			</script>',
			esc_js( $id ),
			esc_js( $nonce )
		);
	}

	/**
	 * Handle notice dismissal via AJAX.
	 */
	public function handle_notice_dismissal() {
		add_action( 'wp_ajax_whop_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
	}

	/**
	 * AJAX: Dismiss notice.
	 */
	public function ajax_dismiss_notice() {
		$notice_id = isset( $_POST['notice_id'] ) ? sanitize_text_field( wp_unslash( $_POST['notice_id'] ) ) : '';

		if ( empty( $notice_id ) ) {
			wp_send_json_error( 'Invalid notice ID.' );
		}

		// Verify nonce.
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'whop_dismiss_notice_' . $notice_id ) ) {
			wp_send_json_error( 'Invalid nonce.' );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$this->dismiss_notice( $notice_id );

		wp_send_json_success();
	}

	/**
	 * Dismiss a notice.
	 *
	 * @param string $notice_id Notice ID.
	 */
	public function dismiss_notice( $notice_id ) {
		$dismissed = get_option( 'whop_dismissed_notices', array() );
		$dismissed[ $notice_id ] = time();
		update_option( 'whop_dismissed_notices', $dismissed );
	}

	/**
	 * Check if a notice is dismissed.
	 *
	 * @param string $notice_id Notice ID.
	 * @param int    $duration  Duration in seconds to keep dismissed (0 = forever).
	 * @return bool
	 */
	public function is_notice_dismissed( $notice_id, $duration = 0 ) {
		$dismissed = get_option( 'whop_dismissed_notices', array() );

		if ( ! isset( $dismissed[ $notice_id ] ) ) {
			return false;
		}

		// Check if duration has passed.
		if ( $duration > 0 ) {
			$dismissed_time = $dismissed[ $notice_id ];
			if ( time() - $dismissed_time > $duration ) {
				// Remove from dismissed list.
				unset( $dismissed[ $notice_id ] );
				update_option( 'whop_dismissed_notices', $dismissed );
				return false;
			}
		}

		return true;
	}

	/**
	 * Clear all dismissed notices.
	 */
	public function clear_dismissed_notices() {
		delete_option( 'whop_dismissed_notices' );
	}
}
