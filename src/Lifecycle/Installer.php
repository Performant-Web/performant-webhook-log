<?php
/**
 * Creates, upgrades and removes the deliveries table and the clean-up event (SPEC §9 component 16, §14).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Lifecycle;

use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Install, upgrade, deactivate and uninstall, for one site or for every site of a network.
 */
final class Installer {

	public const DB_VERSION = '2';
	public const CLEANUP    = 'perfwhlog_cleanup';

	private const NOT_CREATED = ' The deliveries table could not be created.';

	private const SITES_PER_PAGE = 100;

	/**
	 * Register the hooks that live outside the main file.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_tables' ), 10, 2 );
	}

	/**
	 * Activation: the table and the clean-up event, on every site when network-wide.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( bool $network_wide ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				self::install_site();
				self::schedule_cleanup();
			}
		);
	}

	/**
	 * Deactivation: the event goes; the table and options stay.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( bool $network_wide ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				wp_unschedule_hook( self::CLEANUP );
			}
		);
	}

	/**
	 * Create or update the current site's table and check it exists.
	 *
	 * @return string|null Null on success, else the database error.
	 */
	public static function install_site(): ?string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$wpdb->last_error = '';
		dbDelta( self::schema() );
		$error = $wpdb->last_error;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking our own table.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( DeliveryTable::name() ) ) );
		if ( DeliveryTable::name() !== $found ) {
			return $error . self::NOT_CREATED;
		}

		// A column dbDelta left out keeps the stored version back, so the next admin request tries again.
		if ( ! self::has_columns() ) {
			return $error . ' The deliveries table is missing a column.';
		}

		update_option( 'perfwhlog_db_version', self::DB_VERSION, true );
		return null;
	}

	/**
	 * Whether the v0.2 columns are there.
	 */
	private static function has_columns(): bool {
		global $wpdb;
		foreach ( array( 'direction', 'method' ) as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Checking our own table.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM `' . esc_sql( DeliveryTable::name() ) . '` LIKE %s', $column ) );
			if ( null === $found ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bring the table back when it is missing.
	 *
	 * @return string|null Null when the table is there, else the database error.
	 */
	public static function ensure_table(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking our own table.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( DeliveryTable::name() ) ) );
		return DeliveryTable::name() === $found ? null : self::install_site();
	}

	/**
	 * Run the table update when the stored version is older than this release's.
	 */
	public static function maybe_upgrade(): void {
		$stored = get_option( 'perfwhlog_db_version' );
		if ( false !== $stored && version_compare( (string) $stored, self::DB_VERSION, '<' ) ) {
			self::install_site();
		}
	}

	/**
	 * A new site of a network where the plugin is network-active gets its table and event.
	 *
	 * @param \WP_Site $new_site The new site.
	 */
	public static function initialize_site( $new_site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( plugin_basename( PERFWHLOG_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $new_site->blog_id );
		self::install_site();
		self::schedule_cleanup();
		restore_current_blog();
	}

	/**
	 * Add our table to the ones WordPress drops with a deleted site.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id The deleted site.
	 * @return string[]
	 */
	public static function drop_tables( $tables, $site_id ): array {
		global $wpdb;
		$tables   = (array) $tables;
		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . DeliveryTable::SUFFIX;
		return $tables;
	}

	/**
	 * Uninstall: the table (incoming rows with it) and the three settings go unless the keep box is ticked; the rest always goes.
	 */
	public static function uninstall(): void {
		self::for_each_site(
			is_multisite(),
			static function (): void {
				global $wpdb;
				if ( ! get_option( 'perfwhlog_keep_data' ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Our own table, name from DeliveryTable.
					$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( DeliveryTable::name() ) . '`' );
					delete_option( 'perfwhlog_bodies' );
					delete_option( 'perfwhlog_retention_days' );
					delete_option( Settings::INCOMING );
				}
				delete_option( 'perfwhlog_keep_data' );
				delete_option( 'perfwhlog_dismissed_disabled' );
				delete_option( 'perfwhlog_db_version' );
				self::delete_transients();
				wp_unschedule_hook( self::CLEANUP );
			}
		);
	}

	/**
	 * Remove the resend windows and the clean-up lock. An expired transient stays in the options table
	 * until something reads it, so they are deleted by name, not by waiting for them to expire.
	 */
	private static function delete_transients(): void {
		global $wpdb;
		$value   = $wpdb->esc_like( '_transient_perfwhlog_' ) . '%';
		$timeout = $wpdb->esc_like( '_transient_timeout_perfwhlog_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own transients, in this site's options table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $value, $timeout ) );
	}

	/**
	 * One daily clean-up event, first run at the next cron tick.
	 */
	private static function schedule_cleanup(): void {
		if ( false === wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP );
		}
	}

	/**
	 * Run a callback on this site, or on every site of the network 100 at a time.
	 *
	 * @param bool     $network_wide Whether to visit every site.
	 * @param callable $callback     What to run on each.
	 */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$callback();
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$more    = count( $ids ) === self::SITES_PER_PAGE;
		} while ( $more );
	}

	/**
	 * The CREATE TABLE statement (SPEC §9 Data).
	 */
	private static function schema(): string {
		global $wpdb;
		$table   = DeliveryTable::name();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_gmt datetime NOT NULL,
  webhook_id bigint(20) unsigned NOT NULL DEFAULT 0,
  webhook_name varchar(200) NOT NULL DEFAULT '',
  topic varchar(100) NOT NULL DEFAULT '',
  resource_id bigint(20) unsigned NOT NULL DEFAULT 0,
  host varchar(255) NOT NULL DEFAULT '',
  path varchar(255) NOT NULL DEFAULT '',
  code smallint(5) unsigned NULL DEFAULT NULL,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  result tinyint(3) unsigned NOT NULL DEFAULT 0,
  error varchar(200) NOT NULL DEFAULT '',
  resend_of bigint(20) unsigned NULL DEFAULT NULL,
  headers text NULL,
  request_body mediumtext NULL,
  response_body mediumtext NULL,
  direction tinyint(3) unsigned NOT NULL DEFAULT 0,
  method varchar(10) NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY created_gmt (created_gmt),
  KEY webhook_created (webhook_id,created_gmt),
  KEY topic (topic),
  KEY direction_created (direction,created_gmt)
) {$charset};";
	}
}
