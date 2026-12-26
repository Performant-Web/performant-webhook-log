<?php
/**
 * The deliveries table, the clean-up event, multisite and uninstall.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers Installer.
 */
class InstallerTest extends WP_UnitTestCase {

	private const COLUMNS = array( 'id', 'created_gmt', 'webhook_id', 'webhook_name', 'topic', 'resource_id', 'host', 'path', 'code', 'duration_ms', 'result', 'error', 'resend_of', 'headers', 'request_body', 'response_body', 'direction', 'method' );

	private const OPTIONS = array( 'perfwhlog_db_version', 'perfwhlog_keep_data', 'perfwhlog_dismissed_disabled', 'perfwhlog_bodies', 'perfwhlog_retention_days', 'perfwhlog_incoming_paths' );

	public function set_up() {
		parent::set_up();
		// Real tables, so SHOW TABLES sees them; they are dropped in tear_down.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		// DDL commits, so the rollback does not undo options an earlier test wrote.
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		wp_unschedule_hook( Installer::CLEANUP );
	}

	public function tear_down() {
		wp_unschedule_hook( Installer::CLEANUP );
		$this->drop_table();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Test cleanup.
	}

	private function table_exists(): bool {
		global $wpdb;
		return DeliveryTable::name() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( DeliveryTable::name() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test.
	}

	private function seed_options(): void {
		foreach ( self::OPTIONS as $option ) {
			update_option( $option, '1' );
		}
	}

	private function existing_options(): array {
		return array_values( array_filter( self::OPTIONS, static fn( $o ) => false !== get_option( $o ) ) );
	}

	/** The names of our transients (and their timeouts) in the options table. */
	private function transient_options(): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( 'transient_' ) . '%' . $wpdb->esc_like( 'perfwhlog_' ) . '%';
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test.
	}

	public function test_activate_creates_table_version_and_event() {
		global $wpdb;
		Installer::activate( false );

		$columns = $wpdb->get_col( 'DESCRIBE ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		$this->assertSame( self::COLUMNS, $columns );

		$indexes = $wpdb->get_col( 'SHOW INDEX FROM ' . DeliveryTable::name(), 2 ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		foreach ( array( 'created_gmt', 'webhook_created', 'topic', 'direction_created' ) as $index ) {
			$this->assertContains( $index, $indexes );
		}

		$this->assertSame( '2', get_option( 'perfwhlog_db_version' ) );
		$autoloaded = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfwhlog_db_version' ) ); // phpcs:ignore WordPress.DB -- Test.
		$this->assertContains( $autoloaded, array( 'yes', 'on', 'auto-on', 'auto' ) );

		$this->assertLessThanOrEqual( time() + 1, wp_next_scheduled( Installer::CLEANUP ) );
		$this->assertSame( 'daily', wp_get_schedule( Installer::CLEANUP ) );
	}

	public function test_second_activate_changes_nothing() {
		Installer::activate( false );
		Installer::activate( false );
		$this->assertTrue( $this->table_exists() );
		$count = 0;
		foreach ( _get_cron_array() as $events ) {
			$count += isset( $events[ Installer::CLEANUP ] ) ? count( $events[ Installer::CLEANUP ] ) : 0;
		}
		$this->assertSame( 1, $count );
	}

	public function test_ensure_table_restores_a_missing_table() {
		Installer::activate( false );
		$this->drop_table();
		$this->assertNull( Installer::ensure_table() );
		$this->assertTrue( $this->table_exists() );
	}

	public function test_failed_create_reports_the_error_and_leaves_the_version_unset() {
		$break = static fn( $sql ) => str_contains( $sql, 'CREATE TABLE' ) ? 'CREATE TABLE broken (' : $sql;
		add_filter( 'query', $break );
		$wpdb  = $GLOBALS['wpdb'];
		$wpdb->suppress_errors( true );
		$error = Installer::ensure_table();
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $break );

		$this->assertIsString( $error );
		$this->assertNotSame( '', $error );
		$this->assertFalse( get_option( 'perfwhlog_db_version' ) );
	}

	public function test_maybe_upgrade_reruns_install_from_an_older_version() {
		update_option( 'perfwhlog_db_version', '0' );
		Installer::maybe_upgrade();
		$this->assertSame( '2', get_option( 'perfwhlog_db_version' ) );
		$this->assertTrue( $this->table_exists() );
	}

	public function test_maybe_upgrade_does_nothing_before_install() {
		Installer::maybe_upgrade();
		$this->assertFalse( $this->table_exists() );
	}

	public function test_deactivate_removes_the_event_and_keeps_the_data() {
		Installer::activate( false );
		$this->seed_options();
		Installer::deactivate( false );

		$this->assertFalse( wp_next_scheduled( Installer::CLEANUP ) );
		$this->assertTrue( $this->table_exists() );
		$this->assertSame( self::OPTIONS, $this->existing_options() );
	}

	public function test_uninstall_removes_everything() {
		Installer::activate( false );
		$this->seed_options();
		delete_option( 'perfwhlog_keep_data' );
		update_option( 'perfwhlog_keep_data', '' );
		Installer::uninstall();

		$this->assertFalse( $this->table_exists() );
		$this->assertSame( array(), $this->existing_options() );
		$this->assertFalse( wp_next_scheduled( Installer::CLEANUP ) );
	}

	public function test_uninstall_removes_the_resend_and_clean_up_transients_even_with_keep() {
		Installer::activate( false );
		$this->seed_options();
		// A send window that has expired stays in the options table until something reads it.
		set_transient( 'perfwhlog_resend_3', 1, 10 );
		update_option( '_transient_timeout_perfwhlog_resend_3', time() - 60 );
		set_transient( 'perfwhlog_cleanup_lock', 1, 60 );
		Installer::uninstall();

		$this->assertSame( array(), $this->transient_options() );
	}

	public function test_uninstall_with_keep_leaves_the_log_and_two_settings() {
		Installer::activate( false );
		$this->seed_options();
		Installer::uninstall();

		$this->assertTrue( $this->table_exists() );
		$this->assertSame( array( 'perfwhlog_bodies', 'perfwhlog_retention_days', 'perfwhlog_incoming_paths' ), $this->existing_options() );
		$this->assertFalse( wp_next_scheduled( Installer::CLEANUP ) );
	}

	/** One row of each direction, so uninstall is seen to treat incoming rows as the table's. */
	private function seed_rows(): void {
		foreach ( array( DeliveryTable::DIRECTION_OUTGOING, DeliveryTable::DIRECTION_INCOMING, DeliveryTable::DIRECTION_INCOMING ) as $direction ) {
			DeliveryTable::insert(
				array(
					'created_gmt' => '2026-12-01 10:00:00',
					'path'        => '/wc-api/wc_gateway_paypal',
					'code'        => 200,
					'direction'   => $direction,
				)
			);
		}
	}

	public function test_uninstall_drops_incoming_rows_and_the_paths_option(): void {
		Installer::activate( false );
		$this->seed_rows();
		update_option( 'perfwhlog_incoming_paths', array( '/my-hook' ), true );
		Installer::uninstall();

		$this->assertFalse( $this->table_exists() );
		$this->assertFalse( get_option( 'perfwhlog_incoming_paths' ) );
	}

	public function test_uninstall_with_keep_leaves_incoming_rows_and_the_paths_option(): void {
		Installer::activate( false );
		$this->seed_rows();
		update_option( 'perfwhlog_incoming_paths', array( '/my-hook' ), true );
		update_option( 'perfwhlog_keep_data', '1' );
		Installer::uninstall();

		$this->assertTrue( $this->table_exists() );
		$this->assertSame( 2, DeliveryTable::count_incoming() );
		$this->assertSame( array( '/my-hook' ), get_option( 'perfwhlog_incoming_paths' ) );
	}

	public function test_v01_table_upgrades_to_v02_and_keeps_its_rows(): void {
		global $wpdb;
		Installer::install_site();
		$table = DeliveryTable::name();
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX direction_created, DROP COLUMN direction, DROP COLUMN method" ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		update_option( 'perfwhlog_db_version', '1' );
		for ( $i = 1; $i <= 3; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB -- Test.
				$table,
				array(
					'created_gmt'  => "2026-01-0{$i} 10:00:00",
					'webhook_name' => "Hook $i",
					'result'       => $i,
				)
			);
		}
		$before = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.

		Installer::maybe_upgrade();

		$this->assertSame( '2', get_option( 'perfwhlog_db_version' ) );
		$this->assertContains( 'direction_created', $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ) ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		$after = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		$this->assertCount( 3, $after );
		foreach ( $after as $i => $row ) {
			$this->assertSame( '0', (string) $row['direction'] );
			$this->assertNull( $row['method'] );
			unset( $row['direction'], $row['method'] );
			$this->assertSame( $before[ $i ], $row );
		}
	}
}
