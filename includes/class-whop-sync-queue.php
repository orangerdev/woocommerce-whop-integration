<?php
/**
 * Sync Queue Class
 *
 * Handles retry queue for failed sync operations using Action Scheduler.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Sync_Queue Class.
 */
class Whop_Sync_Queue {

	/**
	 * Logger instance.
	 *
	 * @var Whop_Logger
	 */
	private $logger;

	/**
	 * Maximum retry attempts.
	 *
	 * @var int
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Retry delays in seconds (exponential backoff).
	 *
	 * @var array
	 */
	const RETRY_DELAYS = array(
		1 => 300,   // 5 minutes.
		2 => 900,   // 15 minutes.
		3 => 2700,  // 45 minutes.
	);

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
		// Register Action Scheduler hooks.
		add_action( 'whop_process_sync_queue', array( $this, 'process_queue' ) );
		add_action( 'whop_retry_failed_sync', array( $this, 'retry_sync_item' ), 10, 1 );

		// Schedule recurring queue processing.
		add_action( 'init', array( $this, 'schedule_queue_processing' ) );

		// Admin hooks.
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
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
	 * Schedule recurring queue processing.
	 */
	public function schedule_queue_processing() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		// Schedule every 5 minutes if not already scheduled.
		if ( ! as_has_scheduled_action( 'whop_process_sync_queue' ) ) {
			as_schedule_recurring_action(
				time(),
				300, // 5 minutes.
				'whop_process_sync_queue',
				array(),
				'whop-gateway'
			);
		}
	}

	/**
	 * Process the sync queue.
	 */
	public function process_queue() {
		global $wpdb;

		$this->get_logger()->debug( 'Processing sync queue' );

		// Get pending items that are ready for retry.
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}whop_sync_queue 
				WHERE status = 'pending' 
				AND (next_retry_at IS NULL OR next_retry_at <= %s)
				ORDER BY created_at ASC
				LIMIT 10",
				current_time( 'mysql' )
			)
		);

		if ( empty( $items ) ) {
			return;
		}

		foreach ( $items as $item ) {
			$this->process_queue_item( $item );
		}
	}

	/**
	 * Process a single queue item.
	 *
	 * @param object $item Queue item.
	 */
	private function process_queue_item( $item ) {
		global $wpdb;

		$this->get_logger()->info(
			sprintf( 'Processing queue item #%d: %s %s #%d', $item->id, $item->action, $item->entity_type, $item->entity_id )
		);

		// Update status to processing.
		$wpdb->update(
			$wpdb->prefix . 'whop_sync_queue',
			array(
				'status'     => 'processing',
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $item->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		try {
			$result = $this->execute_sync( $item );

			if ( $result ) {
				// Mark as completed.
				$wpdb->update(
					$wpdb->prefix . 'whop_sync_queue',
					array(
						'status'       => 'completed',
						'completed_at' => current_time( 'mysql' ),
						'updated_at'   => current_time( 'mysql' ),
					),
					array( 'id' => $item->id ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);

				$this->get_logger()->info( sprintf( 'Queue item #%d completed successfully', $item->id ) );
			} else {
				throw new Exception( 'Sync returned false' );
			}
		} catch ( Exception $e ) {
			$this->handle_sync_failure( $item, $e->getMessage() );
		}
	}

	/**
	 * Execute sync based on entity type and action.
	 *
	 * @param object $item Queue item.
	 * @return bool
	 * @throws Exception If sync fails.
	 */
	private function execute_sync( $item ) {
		switch ( $item->entity_type ) {
			case 'order':
				return $this->sync_order( $item );

			case 'subscription':
				return $this->sync_subscription( $item );

			case 'refund':
				return $this->sync_refund( $item );

			default:
				throw new Exception( 'Unknown entity type: ' . $item->entity_type );
		}
	}

	/**
	 * Sync order.
	 *
	 * @param object $item Queue item.
	 * @return bool
	 */
	private function sync_order( $item ) {
		$order = wc_get_order( $item->entity_id );

		if ( ! $order ) {
			throw new Exception( 'Order not found' );
		}

		$order_sync = new Whop_Order_Sync();
		$result     = $order_sync->sync_order_to_whop( $order );

		return ! is_wp_error( $result );
	}

	/**
	 * Sync subscription.
	 *
	 * @param object $item Queue item.
	 * @return bool
	 */
	private function sync_subscription( $item ) {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			throw new Exception( 'WooCommerce Subscriptions not active' );
		}

		$subscription = wcs_get_subscription( $item->entity_id );

		if ( ! $subscription ) {
			throw new Exception( 'Subscription not found' );
		}

		$subscription_sync = new Whop_Subscription_Sync();
		$result            = $subscription_sync->create_whop_membership( $subscription );

		return ! is_wp_error( $result );
	}

	/**
	 * Sync refund.
	 *
	 * @param object $item Queue item.
	 * @return bool
	 */
	private function sync_refund( $item ) {
		$payload = json_decode( $item->payload, true );

		if ( empty( $payload['order_id'] ) || empty( $payload['refund_id'] ) ) {
			throw new Exception( 'Missing order_id or refund_id in payload' );
		}

		$order_sync = new Whop_Order_Sync();
		$order_sync->sync_refund_to_whop( $payload['order_id'], $payload['refund_id'] );

		return true;
	}

	/**
	 * Handle sync failure.
	 *
	 * @param object $item          Queue item.
	 * @param string $error_message Error message.
	 */
	private function handle_sync_failure( $item, $error_message ) {
		global $wpdb;

		$attempts = $item->attempts + 1;

		$this->get_logger()->warning(
			sprintf( 'Queue item #%d failed (attempt %d/%d): %s', $item->id, $attempts, self::MAX_ATTEMPTS, $error_message )
		);

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			// Mark as failed permanently.
			$wpdb->update(
				$wpdb->prefix . 'whop_sync_queue',
				array(
					'status'        => 'failed',
					'attempts'      => $attempts,
					'error_message' => $error_message,
					'updated_at'    => current_time( 'mysql' ),
				),
				array( 'id' => $item->id ),
				array( '%s', '%d', '%s', '%s' ),
				array( '%d' )
			);

			$this->get_logger()->error(
				sprintf( 'Queue item #%d failed permanently after %d attempts', $item->id, $attempts )
			);

			// Notify admin.
			$this->notify_admin_of_failure( $item, $error_message );
		} else {
			// Schedule retry.
			$delay        = self::RETRY_DELAYS[ $attempts ] ?? 300;
			$next_retry   = gmdate( 'Y-m-d H:i:s', time() + $delay );

			$wpdb->update(
				$wpdb->prefix . 'whop_sync_queue',
				array(
					'status'        => 'pending',
					'attempts'      => $attempts,
					'error_message' => $error_message,
					'next_retry_at' => $next_retry,
					'updated_at'    => current_time( 'mysql' ),
				),
				array( 'id' => $item->id ),
				array( '%s', '%d', '%s', '%s', '%s' ),
				array( '%d' )
			);

			$this->get_logger()->info(
				sprintf( 'Queue item #%d scheduled for retry at %s', $item->id, $next_retry )
			);
		}
	}

	/**
	 * Retry a specific sync item.
	 *
	 * @param int $item_id Queue item ID.
	 */
	public function retry_sync_item( $item_id ) {
		global $wpdb;

		$item = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}whop_sync_queue WHERE id = %d",
				$item_id
			)
		);

		if ( $item ) {
			$this->process_queue_item( $item );
		}
	}

	/**
	 * Add item to queue.
	 *
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id   Entity ID.
	 * @param string $action      Action.
	 * @param array  $payload     Additional payload.
	 * @return int|false Queue item ID or false on failure.
	 */
	public function add_to_queue( $entity_type, $entity_id, $action, $payload = array() ) {
		global $wpdb;

		// Check if already in queue.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}whop_sync_queue 
				WHERE entity_type = %s AND entity_id = %d AND status IN ('pending', 'processing')",
				$entity_type,
				$entity_id
			)
		);

		if ( $existing ) {
			return $existing;
		}

		$result = $wpdb->insert(
			$wpdb->prefix . 'whop_sync_queue',
			array(
				'entity_type'   => $entity_type,
				'entity_id'     => $entity_id,
				'action'        => $action,
				'payload'       => wp_json_encode( $payload ),
				'status'        => 'pending',
				'created_at'    => current_time( 'mysql' ),
				'next_retry_at' => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( $result ) {
			$this->get_logger()->info(
				sprintf( 'Added to queue: %s #%d (%s)', $entity_type, $entity_id, $action )
			);
			return $wpdb->insert_id;
		}

		return false;
	}

	/**
	 * Get queue statistics.
	 *
	 * @return array
	 */
	public function get_queue_stats() {
		global $wpdb;

		$stats = $wpdb->get_results(
			"SELECT status, COUNT(*) as count 
			FROM {$wpdb->prefix}whop_sync_queue 
			GROUP BY status",
			OBJECT_K
		);

		return array(
			'pending'    => isset( $stats['pending'] ) ? (int) $stats['pending']->count : 0,
			'processing' => isset( $stats['processing'] ) ? (int) $stats['processing']->count : 0,
			'completed'  => isset( $stats['completed'] ) ? (int) $stats['completed']->count : 0,
			'failed'     => isset( $stats['failed'] ) ? (int) $stats['failed']->count : 0,
		);
	}

	/**
	 * Get pending queue items.
	 *
	 * @param int $limit Number of items to retrieve.
	 * @return array
	 */
	public function get_pending_items( $limit = 50 ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}whop_sync_queue 
				WHERE status IN ('pending', 'failed')
				ORDER BY created_at DESC
				LIMIT %d",
				$limit
			)
		);
	}

	/**
	 * Retry failed item.
	 *
	 * @param int $item_id Queue item ID.
	 * @return bool
	 */
	public function retry_item( $item_id ) {
		global $wpdb;

		$result = $wpdb->update(
			$wpdb->prefix . 'whop_sync_queue',
			array(
				'status'        => 'pending',
				'attempts'      => 0,
				'error_message' => null,
				'next_retry_at' => current_time( 'mysql' ),
				'updated_at'    => current_time( 'mysql' ),
			),
			array( 'id' => $item_id ),
			array( '%s', '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( $result ) {
			// Schedule immediate processing.
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time(), 'whop_retry_failed_sync', array( $item_id ), 'whop-gateway' );
			}
		}

		return (bool) $result;
	}

	/**
	 * Delete queue item.
	 *
	 * @param int $item_id Queue item ID.
	 * @return bool
	 */
	public function delete_item( $item_id ) {
		global $wpdb;

		return (bool) $wpdb->delete(
			$wpdb->prefix . 'whop_sync_queue',
			array( 'id' => $item_id ),
			array( '%d' )
		);
	}

	/**
	 * Clear completed items older than X days.
	 *
	 * @param int $days Number of days.
	 * @return int Number of deleted items.
	 */
	public function clear_old_items( $days = 30 ) {
		global $wpdb;

		return $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}whop_sync_queue 
				WHERE status = 'completed' 
				AND completed_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
				$days
			)
		);
	}

	/**
	 * Notify admin of sync failure.
	 *
	 * @param object $item          Queue item.
	 * @param string $error_message Error message.
	 */
	private function notify_admin_of_failure( $item, $error_message ) {
		$admin_email = get_option( 'admin_email' );

		$subject = sprintf(
			/* translators: %s: Site name */
			__( '[%s] Whop Sync Failure', 'whop-payment-gateway' ),
			get_bloginfo( 'name' )
		);

		$message = sprintf(
			/* translators: 1: Entity type, 2: Entity ID, 3: Action, 4: Error message */
			__( 
				"A Whop sync operation has failed after multiple attempts.\n\n" .
				"Entity Type: %1\$s\n" .
				"Entity ID: %2\$d\n" .
				"Action: %3\$s\n" .
				"Error: %4\$s\n\n" .
				"Please check the sync queue in WooCommerce > Whop Gateway > Sync Queue.",
				'whop-payment-gateway'
			),
			$item->entity_type,
			$item->entity_id,
			$item->action,
			$error_message
		);

		wp_mail( $admin_email, $subject, $message );
	}

	/**
	 * Handle admin actions (retry, delete).
	 */
	public function handle_admin_actions() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Handle retry action.
		if ( isset( $_GET['whop_retry_sync'] ) && isset( $_GET['_wpnonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'whop_retry_sync' ) ) {
				$item_id = absint( $_GET['whop_retry_sync'] );
				$this->retry_item( $item_id );

				wp_safe_redirect( remove_query_arg( array( 'whop_retry_sync', '_wpnonce' ) ) );
				exit;
			}
		}

		// Handle delete action.
		if ( isset( $_GET['whop_delete_sync'] ) && isset( $_GET['_wpnonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'whop_delete_sync' ) ) {
				$item_id = absint( $_GET['whop_delete_sync'] );
				$this->delete_item( $item_id );

				wp_safe_redirect( remove_query_arg( array( 'whop_delete_sync', '_wpnonce' ) ) );
				exit;
			}
		}
	}
}
