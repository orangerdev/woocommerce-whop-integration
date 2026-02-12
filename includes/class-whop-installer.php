<?php
/**
 * Plugin Installer
 *
 * Handles plugin installation, database table creation, and upgrades.
 *
 * @package Whop_Payment_Gateway
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whop_Installer Class.
 */
class Whop_Installer {

	/**
	 * Database version.
	 *
	 * @var string
	 */
	const DB_VERSION = '1.0.0';

	/**
	 * Install the plugin.
	 */
	public static function install() {
		// Check if we are not already running this routine.
		if ( 'yes' === get_transient( 'whop_gateway_installing' ) ) {
			return;
		}

		// Set installing transient.
		set_transient( 'whop_gateway_installing', 'yes', MINUTE_IN_SECONDS * 10 );

		// Create database tables.
		self::create_tables();

		// Create default options.
		self::create_options();

		// Set database version.
		self::update_db_version();

		// Clear installing transient.
		delete_transient( 'whop_gateway_installing' );

		/**
		 * Fires after the plugin is installed.
		 *
		 * @since 1.0.0
		 */
		do_action( 'whop_gateway_installed' );
	}

	/**
	 * Create database tables.
	 */
	private static function create_tables() {
		global $wpdb;

		$wpdb->hide_errors();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$tables = self::get_table_schema( $charset_collate );

		foreach ( $tables as $table_sql ) {
			dbDelta( $table_sql );
		}
	}

	/**
	 * Get table schema.
	 *
	 * @param string $charset_collate Database charset and collation.
	 * @return array Array of table creation SQL statements.
	 */
	private static function get_table_schema( $charset_collate ) {
		global $wpdb;

		$tables = array();

		// Webhook logs table.
		$tables[] = "
			CREATE TABLE {$wpdb->prefix}whop_webhook_logs (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				event_id VARCHAR(100) NOT NULL,
				event_type VARCHAR(100) NOT NULL,
				payload LONGTEXT NOT NULL,
				signature VARCHAR(255) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				response_code INT(5) NULL,
				response_message TEXT NULL,
				order_id BIGINT(20) UNSIGNED NULL,
				subscription_id BIGINT(20) UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				processed_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY event_id (event_id),
				KEY event_type (event_type),
				KEY status (status),
				KEY order_id (order_id),
				KEY subscription_id (subscription_id),
				KEY created_at (created_at)
			) $charset_collate;
		";

		// Sync queue table.
		$tables[] = "
			CREATE TABLE {$wpdb->prefix}whop_sync_queue (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				entity_type VARCHAR(50) NOT NULL,
				entity_id BIGINT(20) UNSIGNED NOT NULL,
				action VARCHAR(50) NOT NULL,
				payload LONGTEXT NOT NULL,
				attempts INT(3) NOT NULL DEFAULT 0,
				max_attempts INT(3) NOT NULL DEFAULT 3,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				error_message TEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				next_retry_at DATETIME NULL,
				completed_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY entity_type (entity_type),
				KEY entity_id (entity_id),
				KEY status (status),
				KEY next_retry_at (next_retry_at)
			) $charset_collate;
		";

		return $tables;
	}

	/**
	 * Create default options.
	 */
	private static function create_options() {
		// Only add options if they don't exist.
		add_option( 'whop_gateway_version', WHOP_GATEWAY_VERSION );
		add_option( 'whop_gateway_db_version', self::DB_VERSION );

		// Default settings.
		$default_settings = array(
			'enabled'         => 'no',
			'title'           => __( 'Whop', 'whop-payment-gateway' ),
			'description'     => __( 'Pay securely using Whop.', 'whop-payment-gateway' ),
			'test_mode'       => 'yes',
			'debug_mode'      => 'no',
			'api_key'         => '',
			'company_id'      => '',
			'webhook_secret'  => '',
			'default_plan_id' => '',
		);

		// Add each setting if it doesn't exist.
		foreach ( $default_settings as $key => $value ) {
			add_option( 'whop_gateway_' . $key, $value );
		}
	}

	/**
	 * Update database version.
	 */
	private static function update_db_version() {
		update_option( 'whop_gateway_db_version', self::DB_VERSION );
	}

	/**
	 * Check if update is needed.
	 *
	 * @return bool
	 */
	public static function needs_update() {
		$current_db_version = get_option( 'whop_gateway_db_version', '0' );
		return version_compare( $current_db_version, self::DB_VERSION, '<' );
	}

	/**
	 * Run updates if needed.
	 */
	public static function maybe_update() {
		if ( self::needs_update() ) {
			self::install();
		}
	}

	/**
	 * Uninstall the plugin (for cleanup when deleting).
	 */
	public static function uninstall() {
		global $wpdb;

		// Only run if uninstall is called from WordPress.
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return;
		}

		// Drop custom tables.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}whop_webhook_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}whop_sync_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Delete options.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'whop_gateway_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Delete post meta.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '_whop_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Delete order meta (HPOS compatible).
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE '_whop_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}

		// Clear any scheduled actions.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'whop_process_sync_queue' );
			as_unschedule_all_actions( 'whop_retry_failed_sync' );
		}

		// Clear transients.
		delete_transient( 'whop_gateway_activated' );
		delete_transient( 'whop_gateway_installing' );
	}
}
