<?php
/**
 * The deliveries table's reads and writes, the row cap and the list query.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers DeliveryTable.
 */
class DeliveryTableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real table: the cap test needs ids that keep growing and DDL.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( 'perfwhlog_db_version' );
		parent::tear_down();
	}

	/**
	 * Build an args array from key, value pairs.
	 *
	 * @param mixed ...$pairs Key, value, key, value.
	 * @return array<string,mixed>
	 */
	private function args( ...$pairs ): array {
		return array_combine( array_filter( $pairs, static fn( $k ) => 0 === $k % 2, ARRAY_FILTER_USE_KEY ), array_filter( $pairs, static fn( $k ) => 1 === $k % 2, ARRAY_FILTER_USE_KEY ) );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test cleanup.
	}

	/**
	 * Insert many rows in one statement.
	 *
	 * @param int                 $count    Rows.
	 * @param array<string,mixed> $override Column values for every row.
	 */
	private function bulk( int $count, array $override = array() ): void {
		global $wpdb;
		$gmt    = gmdate( 'Y-m-d H:i:s' );
		$result = $override['result'] ?? 1;
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %d)', $override['created_gmt'] ?? $gmt, $result );
		}
		$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test setup.
	}

	public function test_insert_and_get(): void {
		$fired = array();
		add_action(
			'perfwhlog_row_written',
			static function ( $id, $row ) use ( &$fired ) {
				$fired[] = array( $id, $row );
			},
			10,
			2
		);
		$id = DeliveryTable::insert(
			array(
				'webhook_id'   => 7,
				'webhook_name' => 'ERP',
				'topic'        => 'order.created',
				'host'         => 'erp.example.com',
				'code'         => 200,
				'result'       => DeliveryTable::RESULT_DELIVERED,
				'bogus'        => 'ignored',
			)
		);
		$this->assertGreaterThan( 0, $id );
		$row = DeliveryTable::get( $id );
		$this->assertSame( 'ERP', $row['webhook_name'] );
		$this->assertSame( '200', (string) $row['code'] );
		$this->assertNull( $row['resend_of'] );
		$this->assertCount( 18, $row );
		$this->assertLessThanOrEqual( 2, abs( time() - strtotime( $row['created_gmt'] . ' UTC' ) ) );
		$this->assertCount( 1, $fired );
		$this->assertSame( $id, $fired[0][0] );
		$this->assertSame( 'ERP', $fired[0][1]['webhook_name'] );
		$this->assertArrayNotHasKey( 'bogus', $fired[0][1] );
		$this->assertNull( DeliveryTable::get( $id + 100 ) );
	}

	public function test_rows_with_the_same_time_list_newest_id_first(): void {
		$same = '2026-01-01 12:00:00';
		$ids  = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = DeliveryTable::insert(
				array(
					'created_gmt' => $same,
					'result'      => DeliveryTable::RESULT_DELIVERED,
				)
			);
		}
		$listed = array_map( 'intval', wp_list_pluck( DeliveryTable::query( array() )['rows'], 'id' ) );
		$this->assertSame( array_reverse( $ids ), $listed );
	}

	public function test_cap_costs_one_count_and_at_most_two_deletes(): void {
		global $wpdb;
		$this->bulk( DeliveryTable::ROW_CAP );
		$first = (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB -- Test.
		$log   = array();
		$spy   = static function ( $sql ) use ( &$log ) {
			$log[] = $sql;
			return $sql;
		};
		add_filter( 'query', $spy );
		DeliveryTable::insert( array( 'result' => 1 ) );
		remove_filter( 'query', $spy );

		$this->assertSame( DeliveryTable::ROW_CAP, DeliveryTable::count() );
		$this->assertNull( DeliveryTable::get( $first ) );
		$kinds = array_map( static fn( $s ) => strtoupper( strtok( ltrim( $s ), ' ' ) ), $log );
		$this->assertSame( array( 'INSERT', 'SELECT', 'DELETE', 'DELETE' ), $kinds );
	}

	private function seed_list(): int {
		update_option( 'timezone_string', 'America/Toronto' );
		$webhook = 5;
		for ( $i = 0; $i < 30; $i++ ) {
			DeliveryTable::insert(
				array(
					'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 - $i ),
					'webhook_id'  => $i < 3 ? $webhook : 9,
					'host'        => 2 === $i ? 'special.example.org' : 'erp.example.com',
					'result'      => $i < 3 ? DeliveryTable::RESULT_FAILED : DeliveryTable::RESULT_DELIVERED,
				)
			);
		}
		return $webhook;
	}

	public function test_list_paging_order_filters_and_query_count(): void {
		global $wpdb;
		$webhook = $this->seed_list();

		$before = $wpdb->num_queries;
		$all    = DeliveryTable::query( array() );
		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertCount( 25, $all['rows'] );
		$this->assertSame( 30, $all['total'] );
		$times  = wp_list_pluck( $all['rows'], 'created_gmt' );
		$sorted = $times;
		rsort( $sorted );
		$this->assertSame( $sorted, $times );
		$this->assertArrayNotHasKey( 'request_body', $all['rows'][0] );
		$this->assertArrayHasKey( 'has_bodies', $all['rows'][0] );

		$this->assertCount( 5, DeliveryTable::query( array( 'page' => 2 ) )['rows'] );

		$failed = DeliveryTable::query( $this->args( 'result', 'failed', 'webhook_id', $webhook ) );
		$this->assertSame( 3, $failed['total'] );
		$this->assertSame( 1, DeliveryTable::query( array( 'search' => 'special' ) )['total'] );

		$this->assertSame( 3, DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	public function test_date_filters_use_the_site_timezone_in_whole_days(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		// 2026-03-10 03:30 UTC is 2026-03-09 23:30 in Toronto (EDT, UTC-4).
		DeliveryTable::insert( array( 'created_gmt' => '2026-03-10 03:30:00' ) );
		// 2026-03-10 04:30 UTC is 2026-03-10 00:30 in Toronto.
		DeliveryTable::insert( array( 'created_gmt' => '2026-03-10 04:30:00' ) );

		$this->assertSame( 1, DeliveryTable::query( $this->args( 'from', '2026-03-10', 'to', '2026-03-10' ) )['total'] );
		$this->assertSame( 1, DeliveryTable::query( $this->args( 'from', '2026-03-09', 'to', '2026-03-09' ) )['total'] );
		$this->assertSame( 2, DeliveryTable::query( $this->args( 'from', '2026-03-09', 'to', '2026-03-10' ) )['total'] );
		$this->assertSame( 2, DeliveryTable::query( array( 'from' => 'nonsense' ) )['total'] );
	}

	public function test_list_on_a_full_table_takes_three_queries_with_the_failed_count(): void {
		global $wpdb;
		$this->bulk( DeliveryTable::ROW_CAP - 100 );
		$this->bulk( 100, array( 'result' => 2 ) );
		$before = $wpdb->num_queries;
		$list   = DeliveryTable::query( $this->args( 'result', 'failed', 'page', 2 ) );
		DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$this->assertSame( 3, $wpdb->num_queries - $before );
		$this->assertSame( 100, $list['total'] );
		$this->assertCount( 25, $list['rows'] );
	}

	public function test_delete_over_cap_changes_at_most_the_limit_lowest_id_first(): void {
		$this->bulk( 15 );
		$ids = $this->all_ids();
		$this->assertSame( 2, DeliveryTable::delete_over_cap( 10, 2 ) );
		$this->assertSame( array_slice( $ids, 2 ), $this->all_ids() );
	}

	public function test_delete_one(): void {
		$id = DeliveryTable::insert( array( 'result' => 1 ) );
		$this->assertTrue( DeliveryTable::delete( $id ) );
		$this->assertFalse( DeliveryTable::delete( $id ) );
	}

	public function test_batched_deletes_and_clearing(): void {
		$ids = array();
		for ( $i = 0; $i < 15; $i++ ) {
			$ids[] = DeliveryTable::insert(
				array(
					'created_gmt'  => '2020-01-01 00:00:00',
					'request_body' => $i < 4 ? 'body' : null,
				)
			);
		}
		$this->assertSame( 2, DeliveryTable::clear_bodies( null, 2 ) );
		$this->assertSame( 2, DeliveryTable::clear_bodies( '2021-01-01 00:00:00', 500 ) );
		$this->assertSame( 0, DeliveryTable::clear_bodies( null, 500 ) );
		$this->assertNull( DeliveryTable::get( $ids[0] )['request_body'] );

		$this->assertSame( 0, DeliveryTable::delete_over_cap( 15, 500 ) );
		$this->assertSame( 5, DeliveryTable::delete_over_cap( 10, 500 ) );
		$this->assertSame( array_slice( $ids, 5 ), $this->all_ids() );

		$this->assertSame( 3, DeliveryTable::delete_older_than( '2021-01-01 00:00:00', 3 ) );
		$this->assertSame( array_slice( $ids, 8 ), $this->all_ids() );
		$this->assertSame( 0, DeliveryTable::delete_older_than( '2019-01-01 00:00:00', 3 ) );
	}

	/**
	 * All row ids, ascending.
	 *
	 * @return int[]
	 */
	private function all_ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . DeliveryTable::name() . ' ORDER BY id' ) ); // phpcs:ignore WordPress.DB -- Test.
	}

	public function test_result_labels(): void {
		$this->assertSame( 'Delivered (200)', DeliveryTable::result_label( $this->args( 'result', 1, 'code', 200 ) ) );
		$this->assertSame( 'Failed (500)', DeliveryTable::result_label( $this->args( 'result', 2, 'code', 500 ) ) );
		$this->assertSame( 'Failed', DeliveryTable::result_label( $this->args( 'result', 2, 'code', null ) ) );
		$this->assertSame( 'Delivered', DeliveryTable::result_label( $this->args( 'result', 1, 'code', null ) ) );
		$this->assertSame( 'Disabled', DeliveryTable::result_label( $this->args( 'result', 3, 'code', null ) ) );
	}

	/**
	 * Incoming rows say "Answered" and "Failed" (SPEC F10); outgoing rows keep the v0.1 words.
	 */
	public function test_incoming_result_labels(): void {
		$this->assertSame( 'Answered (200)', DeliveryTable::result_label( self::incoming( 1, 200 ) ) );
		$this->assertSame( 'Answered (302)', DeliveryTable::result_label( self::incoming( 1, 302 ) ) );
		$this->assertSame( 'Failed (401)', DeliveryTable::result_label( self::incoming( 2, 401 ) ) );
		$this->assertSame( 'Failed (500)', DeliveryTable::result_label( self::incoming( 2, 500 ) ) );
		$this->assertSame( 'Failed', DeliveryTable::result_label( self::incoming( 2, null ) ) );
		$this->assertSame( 'Answered', DeliveryTable::result_label( self::incoming( 1, null ) ) );
		$this->assertSame( 'Delivered (200)', DeliveryTable::result_label( self::outgoing( 1, 200 ) ) );
	}

	/**
	 * A row of the given direction.
	 *
	 * @param int      $result    The result column.
	 * @param int|null $code      The response code.
	 * @param int      $direction The direction column.
	 * @return array<string,mixed>
	 */
	private static function row_of( int $result, ?int $code, int $direction ): array {
		return array(
			'result'    => $result,
			'code'      => $code,
			'direction' => $direction,
		);
	}

	/**
	 * An incoming row.
	 *
	 * @param int      $result The result column.
	 * @param int|null $code   The response code.
	 * @return array<string,mixed>
	 */
	private static function incoming( int $result, ?int $code ): array {
		return self::row_of( $result, $code, DeliveryTable::DIRECTION_INCOMING );
	}

	/**
	 * An outgoing row.
	 *
	 * @param int      $result The result column.
	 * @param int|null $code   The response code.
	 * @return array<string,mixed>
	 */
	private static function outgoing( int $result, ?int $code ): array {
		return self::row_of( $result, $code, DeliveryTable::DIRECTION_OUTGOING );
	}

	/**
	 * The result an incoming call is stored with: below 400 is delivered; 400 and up, or no code, is failed.
	 */
	public function test_incoming_result_mapping(): void {
		$this->assertSame( DeliveryTable::RESULT_DELIVERED, DeliveryTable::incoming_result( 200 ) );
		$this->assertSame( DeliveryTable::RESULT_DELIVERED, DeliveryTable::incoming_result( 302 ) );
		$this->assertSame( DeliveryTable::RESULT_FAILED, DeliveryTable::incoming_result( 401 ) );
		$this->assertSame( DeliveryTable::RESULT_FAILED, DeliveryTable::incoming_result( 404 ) );
		$this->assertSame( DeliveryTable::RESULT_FAILED, DeliveryTable::incoming_result( 500 ) );
		$this->assertSame( DeliveryTable::RESULT_FAILED, DeliveryTable::incoming_result( null ) );
	}

	public function test_a_missing_table_is_quiet(): void {
		$this->drop_table();
		$this->expectOutputString( '' );
		$this->assertSame( 0, DeliveryTable::insert( array( 'result' => 1 ) ) );
		$empty = DeliveryTable::query( array() );
		$this->assertSame( 0, $empty['total'] );
		$this->assertSame( array(), $empty['rows'] );
		$this->assertNull( DeliveryTable::get( 1 ) );
		$this->assertSame( 0, DeliveryTable::failed_since( '2020-01-01 00:00:00' ) );
		$this->assertSame( 0, DeliveryTable::delete_over_cap( 10, 10 ) );
	}

	public function test_readers_see_outgoing_rows_only(): void {
		$failed = DeliveryTable::RESULT_FAILED;
		$in     = array(
			'direction' => DeliveryTable::DIRECTION_INCOMING,
			'method'    => 'POST',
		);
		$old    = DeliveryTable::insert( $this->timed( '2026-01-01 10:00:00', $failed ) );
		$new    = DeliveryTable::insert( $this->timed( '2026-01-02 10:00:00', $failed ) );
		$in1    = DeliveryTable::insert( array_merge( $in, $this->timed( '2026-01-03 10:00:00', $failed ) ) );
		DeliveryTable::insert( array_merge( $in, $this->timed( '2026-01-04 10:00:00', 1 ) ) );

		$found = DeliveryTable::query( array( 'page' => 1 ) );
		$this->assertSame( array( $new, $old ), array_map( 'intval', array_column( $found['rows'], 'id' ) ) );
		$this->assertSame( 2, $found['total'] );
		$this->assertSame( 2, DeliveryTable::failed_since( '2026-01-01 00:00:00' ) );
		$this->assertNull( DeliveryTable::get( $in1 ) );
		$this->assertSame( $in1, (int) DeliveryTable::get( $in1, DeliveryTable::DIRECTION_INCOMING )['id'] );
		$this->assertFalse( DeliveryTable::delete( $in1 ) );
		$this->assertSame( 4, DeliveryTable::count() );
		$this->assertSame( 2, DeliveryTable::count_incoming() );
	}

	/**
	 * Row columns for a time and a result.
	 *
	 * @param string $gmt    The time.
	 * @param int    $result The result.
	 * @return array<string,mixed>
	 */
	private function timed( string $gmt, int $result ): array {
		return array(
			'created_gmt' => $gmt,
			'result'      => $result,
		);
	}

	/**
	 * Put the table back to its v0.1 shape: no direction or method column, and no direction_created index.
	 */
	private function make_v01_table(): void {
		global $wpdb;
		$wpdb->query( 'ALTER TABLE ' . DeliveryTable::name() . ' DROP INDEX direction_created, DROP COLUMN direction, DROP COLUMN method' ); // phpcs:ignore WordPress.DB -- Test setup: simulates a failed v0.2 upgrade.
	}

	/**
	 * Every reader and writer runs on a table without the v0.2 columns: no database error, and the v0.1 rows stay.
	 */
	public function test_a_failed_upgrade_does_not_empty_the_log(): void {
		global $wpdb;
		$this->make_v01_table();
		update_option( 'perfwhlog_db_version', '1' );
		try {
			$old = DeliveryTable::insert( $this->timed( '2026-01-01 10:00:00', DeliveryTable::RESULT_FAILED ) );
			$this->assertSame( '', $wpdb->last_error );
			$new = DeliveryTable::insert( $this->timed( '2026-01-02 10:00:00', DeliveryTable::RESULT_FAILED ) );
			$this->assertSame( '', $wpdb->last_error );
			$this->assertGreaterThan( 0, $old );

			$found = DeliveryTable::query( array() );
			$this->assertSame( '', $wpdb->last_error );
			$this->assertSame( 2, $found['total'] );
			$this->assertSame( $new, (int) $found['rows'][0]['id'] );
			$this->assertSame( 0, DeliveryTable::query( array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) )['total'] );
			$this->assertSame( '', $wpdb->last_error );

			$this->assertSame( $new, (int) DeliveryTable::get( $new )['id'] );
			$this->assertNull( DeliveryTable::get( $new, DeliveryTable::DIRECTION_INCOMING ) );
			$this->assertSame( '', $wpdb->last_error );

			$this->assertSame( 2, DeliveryTable::failed_since( '2026-01-01 00:00:00' ) );
			$this->assertSame( 2, DeliveryTable::count() );
			$this->assertSame( 0, DeliveryTable::count_incoming() );
			$this->assertSame( array(), DeliveryTable::latest_disabled() );
			$this->assertSame( array(), DeliveryTable::with_body_matching( 'x', 1, 10 ) );
			$this->assertSame( 0, DeliveryTable::clear_bodies( null, 10 ) );
			$this->assertSame( '', $wpdb->last_error );

			$this->assertSame( 1, DeliveryTable::delete_over_cap( 1, 10 ) );
			$this->assertSame( array( $new ), $this->all_ids() );
			$this->assertSame( 0, DeliveryTable::delete_older_than( '2020-01-01 00:00:00', 10 ) );
			$this->assertTrue( DeliveryTable::delete( $new ) );
			$this->assertFalse( DeliveryTable::delete( $new ) );
			$this->assertSame( '', $wpdb->last_error );
		} finally {
			// ALTER TABLE commits implicitly, so put the v0.2 columns back for the tests that follow.
			$this->assertNull( Installer::install_site() );
		}
		$this->assertSame( Installer::DB_VERSION, get_option( 'perfwhlog_db_version' ) );
	}
}
