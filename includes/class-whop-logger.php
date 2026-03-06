<?php
/**
 * Logger Class
 *
 * Wrapper for WooCommerce logger with plugin-specific context.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Logger Class.
 */
class Whop_Logger {

	/**
	 * WC Logger instance.
	 *
	 * @var WC_Logger
	 */
	private $logger;

	/**
	 * Log source identifier.
	 *
	 * @var string
	 */
	private $source = 'whop-payment-gateway';

	/**
	 * Debug mode enabled.
	 *
	 * @var bool
	 */
	private $debug_mode = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger     = wc_get_logger();
		$gateway_settings = get_option( 'woocommerce_whop_settings', array() );
		$this->debug_mode = isset( $gateway_settings['debug_mode'] ) && 'yes' === $gateway_settings['debug_mode'];
	}

	/**
	 * Get log context.
	 *
	 * @param array $additional_context Additional context to merge.
	 * @return array
	 */
	private function get_context( $additional_context = array() ) {
		return array_merge(
			array( 'source' => $this->source ),
			$additional_context
		);
	}

	/**
	 * Log emergency message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function emergency( $message, $context = array() ) {
		$this->logger->emergency( $message, $this->get_context( $context ) );
	}

	/**
	 * Log alert message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function alert( $message, $context = array() ) {
		$this->logger->alert( $message, $this->get_context( $context ) );
	}

	/**
	 * Log critical message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function critical( $message, $context = array() ) {
		$this->logger->critical( $message, $this->get_context( $context ) );
	}

	/**
	 * Log error message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function error( $message, $context = array() ) {
		$this->logger->error( $message, $this->get_context( $context ) );
	}

	/**
	 * Log warning message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function warning( $message, $context = array() ) {
		$this->logger->warning( $message, $this->get_context( $context ) );
	}

	/**
	 * Log notice message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function notice( $message, $context = array() ) {
		$this->logger->notice( $message, $this->get_context( $context ) );
	}

	/**
	 * Log info message.
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function info( $message, $context = array() ) {
		$this->logger->info( $message, $this->get_context( $context ) );
	}

	/**
	 * Log debug message (only if debug mode is enabled).
	 *
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 */
	public function debug( $message, $context = array() ) {
		if ( $this->debug_mode ) {
			$this->logger->debug( $message, $this->get_context( $context ) );
		}
	}

	/**
	 * Log API request.
	 *
	 * @param string $url     Full API URL.
	 * @param string $method  HTTP method.
	 * @param array  $body    Request body.
	 * @param array  $headers Request headers.
	 */
	public function log_api_request( $url, $method, $body = array(), $headers = array() ) {
		if ( ! $this->debug_mode ) {
			return;
		}

		// Format message with detailed information.
		$log_parts = array(
			'',
			'==================== WHOP API REQUEST ====================',
			sprintf( 'Method: %s', $method ),
			sprintf( 'URL: %s', $url ),
		);

		// Add headers (sanitized).
		if ( ! empty( $headers ) ) {
			$log_parts[] = '';
			$log_parts[] = 'Headers:';
			foreach ( $this->sanitize_log_data( $headers ) as $key => $value ) {
				$log_parts[] = sprintf( '  %s: %s', $key, $value );
			}
		}

		// Add body/payload.
		if ( ! empty( $body ) ) {
			$log_parts[] = '';
			$log_parts[] = 'Payload:';
			$log_parts[] = wp_json_encode( $this->sanitize_log_data( $body ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}

		$log_parts[] = '============================================================';

		$this->debug( implode( "\n", $log_parts ) );
	}

	/**
	 * Log API response.
	 *
	 * @param string $url         Full API URL.
	 * @param string $method      HTTP method.
	 * @param int    $status_code HTTP status code.
	 * @param mixed  $body        Response body.
	 */
	public function log_api_response( $url, $method, $status_code, $body ) {
		if ( ! $this->debug_mode ) {
			return;
		}

		// Format message with detailed information.
		$log_parts = array(
			'',
			'==================== WHOP API RESPONSE ====================',
			sprintf( 'Method: %s', $method ),
			sprintf( 'URL: %s', $url ),
			sprintf( 'Status Code: %d', $status_code ),
		);

		// Add response body.
		$log_parts[] = '';
		$log_parts[] = 'Response Body:';
		if ( is_array( $body ) ) {
			$log_parts[] = wp_json_encode( $this->sanitize_log_data( $body ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		} else {
			$log_parts[] = (string) $body;
		}

		$log_parts[] = '============================================================';

		$this->debug( implode( "\n", $log_parts ) );
	}

	/**
	 * Log webhook event.
	 *
	 * @param string $event_type Event type.
	 * @param string $event_id   Event ID.
	 * @param string $status     Processing status.
	 * @param string $message    Optional message.
	 */
	public function log_webhook( $event_type, $event_id, $status, $message = '' ) {
		$log_message = sprintf( 'Webhook %s: %s - %s', $event_type, $event_id, $status );
		if ( $message ) {
			$log_message .= ' - ' . $message;
		}

		$this->info(
			$log_message,
			array(
				'event_type' => $event_type,
				'event_id'   => $event_id,
				'status'     => $status,
			)
		);
	}

	/**
	 * Log sync event.
	 *
	 * @param string $entity_type Entity type (order, subscription).
	 * @param int    $entity_id   Entity ID.
	 * @param string $action      Sync action.
	 * @param string $status      Sync status.
	 * @param string $message     Optional message.
	 */
	public function log_sync( $entity_type, $entity_id, $action, $status, $message = '' ) {
		$log_message = sprintf( 'Sync %s #%d: %s - %s', $entity_type, $entity_id, $action, $status );
		if ( $message ) {
			$log_message .= ' - ' . $message;
		}

		$level = 'success' === $status ? 'info' : 'error';
		$this->$level(
			$log_message,
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'action'      => $action,
				'status'      => $status,
			)
		);
	}

	/**
	 * Sanitize data before logging (remove sensitive information).
	 *
	 * @param mixed $data Data to sanitize.
	 * @return mixed Sanitized data.
	 */
	private function sanitize_log_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$sensitive_keys = array(
			'api_key',
			'secret',
			'password',
			'token',
			'authorization',
			'card_number',
			'cvv',
			'cvc',
		);

		foreach ( $data as $key => $value ) {
			$key_lower = strtolower( $key );
			foreach ( $sensitive_keys as $sensitive ) {
				if ( false !== strpos( $key_lower, $sensitive ) ) {
					$data[ $key ] = '***REDACTED***';
					break;
				}
			}

			if ( is_array( $value ) ) {
				$data[ $key ] = $this->sanitize_log_data( $value );
			}
		}

		return $data;
	}

	/**
	 * Check if debug mode is enabled.
	 *
	 * @return bool
	 */
	public function is_debug_mode() {
		return $this->debug_mode;
	}

	/**
	 * Set debug mode.
	 *
	 * @param bool $enabled Enable or disable debug mode.
	 */
	public function set_debug_mode( $enabled ) {
		$this->debug_mode = (bool) $enabled;
	}
}
