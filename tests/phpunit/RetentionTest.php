<?php
/**
 * The nightly clean-up.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use Performant\WebhookLog\Store\Retention;
use WP_UnitTestCase;

/**
 * Covers Retention.
 */
class RetentionTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
		delete_transient( Retention::LOCK );
		Settings::set_retention_days( 30 );
		wp_clear_scheduled_hook( 'perfwhlog_cleanup' );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( 'perfwhlog_db_version' );
		delete_transient( Retention::LOCK );
		wp_clear_scheduled_hook( 'perfwhlog_cleanup' );
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test cleanup.
	}

	/**
	 * Insert rows in one statement.
	 *
	 * @param int  $count Rows.
	 * @param int  $days  Age in days.
	 * @param bool $body  Whether the rows carry bodies.
	 */
	private function bulk( int $count, int $days, bool $body = false ): void {
		global $wpdb;
		$when   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $body ? $wpdb->prepare( '(%s, 1, %s, %s)', $when, 'req', 'res' ) : $wpdb->prepare( '(%s, 1, NULL, NULL)', $when );
		}
		foreach ( array_chunk( $values, 2000 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result, request_body, response_body) VALUES ' . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test setup.
		}
	}

	private function bodies_left(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() . ' WHERE request_body IS NOT NULL OR response_body IS NOT NULL' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test.
	}

	public function test_age_and_bodies(): void {
		$this->bulk( 1, 31, true );
		$this->bulk( 1, 29, true );
		$this->bulk( 1, 8, true );
		$this->bulk( 1, 6, true );
		Retention::run( 20.0, true );
		$this->assertSame( 3, DeliveryTable::count() );
		$this->assertSame( 1, $this->bodies_left() );
		$old = DeliveryTable::get( 3 );
		$this->assertNotNull( $old );
		$this->assertNull( $old['request_body'] );
		$this->assertNull( $old['response_body'] );
		$this->assertSame( 'req', DeliveryTable::get( 4 )['request_body'] );
	}

	public function test_new_retention_applies_next_run(): void {
		$this->bulk( 1, 8 );
		Retention::run( 20.0, true );
		$this->assertSame( 1, DeliveryTable::count() );
		Settings::set_retention_days( 7 );
		Retention::run( 20.0, true );
		$this->assertSame( 0, DeliveryTable::count() );
	}

	public function test_row_cap(): void {
		$this->bulk( 10500, 0 );
		Retention::run( 20.0, true );
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertNull( DeliveryTable::get( 500 ) );
		$this->assertNotNull( DeliveryTable::get( 501 ) );
	}

	public function test_cap_clean_up_deletes_a_batch_incoming_first(): void {
		global $wpdb;
		$this->bulk( 10000, 0 );
		$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result, direction) VALUES ' . implode( ',', array_fill( 0, 500, $wpdb->prepare( '(%s, 1, 1)', gmdate( 'Y-m-d H:i:s' ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test setup.
		$this->assertSame( 10500, DeliveryTable::count() );
		$this->assertSame( 500, DeliveryTable::delete_over_cap( DeliveryTable::ROW_CAP, Retention::BATCH ) );
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertSame( 0, DeliveryTable::count_incoming() );
	}

	public function test_batches_carry_limit_and_finish(): void {
		$this->bulk( 10000, 40, true );
		$queries = array();
		$spy     = static function ( $sql ) use ( &$queries ) {
			// The table name is a %i placeholder, so prepare() quotes it with backticks.
			if ( preg_match( '/^\s*(DELETE FROM|UPDATE)\s+`?' . DeliveryTable::name() . '`?\b/i', $sql ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		Retention::run( 20.0, true );
		remove_filter( 'query', $spy );
		$this->assertSame( 0, DeliveryTable::count() );
		$this->assertNotEmpty( $queries );
		foreach ( $queries as $sql ) {
			$this->assertStringContainsString( 'LIMIT 500', $sql );
		}
	}

	public function test_time_limit_schedules_follow_up(): void {
		$this->bulk( 1200, 40 );
		Retention::run( 0.0, true );
		$this->assertSame( 700, DeliveryTable::count() );
		$next = wp_next_scheduled( 'perfwhlog_cleanup' );
		$this->assertNotFalse( $next );
		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, $next, 5 );
		$this->assertFalse( get_transient( Retention::LOCK ) );
	}

	public function test_lock_blocks_a_second_run(): void {
		$this->bulk( 3, 40 );
		set_transient( Retention::LOCK, 1, 60 );
		Retention::run( 20.0, true );
		$this->assertSame( 3, DeliveryTable::count() );
	}

	public function test_nothing_without_woocommerce(): void {
		$this->bulk( 3, 40, true );
		Retention::run( 20.0, false );
		$this->assertSame( 3, DeliveryTable::count() );
		$this->assertSame( 3, $this->bodies_left() );
	}
}
