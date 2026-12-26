<?php
/**
 * Retention and the row cap for incoming rows (SPEC F13).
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
 * Covers the incoming-first cap and age retention of both kinds.
 */
class IncomingRetentionTest extends WP_UnitTestCase {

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
	 * Bulk insert rows.
	 *
	 * @param int $count     Rows.
	 * @param int $direction Direction.
	 * @param int $days      Age in days.
	 */
	private function bulk( int $count, int $direction, int $days = 0 ): void {
		global $wpdb;
		$when = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$one  = $wpdb->prepare( '(%s, 1, %d)', $when, $direction );
		foreach ( array_chunk( array_fill( 0, $count, $one ), 2000 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result, direction) VALUES ' . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test setup.
		}
	}

	private function count_of( int $direction ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() . ' WHERE direction = %d', $direction ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test.
	}

	private function exists( int $id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . DeliveryTable::name() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test.
	}

	public function test_age_deletes_both_kinds(): void {
		$this->bulk( 1, 0, 31 );
		$this->bulk( 1, 1, 31 );
		$this->bulk( 1, 0, 1 );
		$this->bulk( 1, 1, 1 );
		Retention::run( 20.0, true );
		$this->assertSame( 2, DeliveryTable::count() );
		$this->assertSame( 1, $this->count_of( 0 ) );
		$this->assertSame( 1, $this->count_of( 1 ) );
		$this->assertFalse( $this->exists( 1 ) );
		$this->assertFalse( $this->exists( 2 ) );
	}

	public function test_insert_at_the_cap_deletes_the_oldest_incoming_row(): void {
		global $wpdb;
		$when = gmdate( 'Y-m-d H:i:s' );
		$rows = array();
		for ( $i = 0; $i < 10000; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, 1, %d)', $when, $i % 2 );
		}
		foreach ( array_chunk( $rows, 2000 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result, direction) VALUES ' . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test setup.
		}
		// Ids 2, 4, ... are incoming (odd index), id 2 is the lowest.
		DeliveryTable::insert( array( 'result' => 1 ) );
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertFalse( $this->exists( 2 ) );
		$this->assertTrue( $this->exists( 1 ) );
		$this->assertTrue( $this->exists( 4 ) );
	}

	public function test_outgoing_goes_only_when_no_incoming_is_left(): void {
		$this->bulk( 10000, 0 );
		DeliveryTable::insert( array( 'result' => 1 ) );
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertFalse( $this->exists( 1 ) );
		$this->assertTrue( $this->exists( 2 ) );
	}

	public function test_a_busy_day_keeps_every_outgoing_row(): void {
		$this->bulk( 2000, 0 );
		$this->bulk( 50000, 1 );
		Retention::run( 60.0, true );
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertSame( 2000, $this->count_of( 0 ) );

		for ( $i = 0; $i < 1000; $i++ ) {
			DeliveryTable::insert(
				array(
					'result'    => 1,
					'direction' => DeliveryTable::DIRECTION_INCOMING,
				)
			);
		}
		$this->assertSame( 10000, DeliveryTable::count() );
		$this->assertSame( 2000, $this->count_of( 0 ) );
	}
}
