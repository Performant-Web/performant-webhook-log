<?php
/**
 * The Log tab (SPEC F2, §10).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\ListScreen;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers ListScreen.
 */
class ListScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real table: bulk inserts and the missing-table test need it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( 'perfwhlog_db_version' );
		$_GET = array();
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB -- Test cleanup.
	}

	/**
	 * Insert rows in one statement.
	 *
	 * @param int $count  Rows.
	 * @param int $result Result for every row.
	 */
	private function bulk( int $count, int $result ): void {
		global $wpdb;
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %d, %s)', gmdate( 'Y-m-d H:i:s', time() - $i ), $result, 'order.created' );
		}
		$wpdb->query( 'INSERT INTO ' . DeliveryTable::name() . ' (created_gmt, result, topic) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB -- Test setup.
	}

	/**
	 * Render the screen.
	 *
	 * @param bool $woocommerce Whether WooCommerce counts as active.
	 */
	private function render( bool $woocommerce = true ): string {
		ob_start();
		ListScreen::render( $woocommerce );
		return (string) ob_get_clean();
	}

	public function test_ten_thousand_rows_use_at_most_six_queries(): void {
		$this->bulk( 9000, DeliveryTable::RESULT_DELIVERED );
		$this->bulk( 1000, DeliveryTable::RESULT_FAILED );
		$_GET = array(
			'result' => 'failed',
			'paged'  => '2',
		);

		$queries = array();
		$count   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$start = microtime( true );
		$html  = $this->render();
		$ms    = ( microtime( true ) - $start ) * 1000;
		remove_filter( 'query', $count );

		fwrite( STDERR, sprintf( "\nListScreen render, 10,000 rows: %d queries, %d ms\n", count( $queries ), $ms ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput -- Recorded timing.
		$this->assertLessThanOrEqual( 6, count( $queries ), implode( "\n", $queries ) );
		$this->assertSame( 25, substr_count( $html, 'column-time' ) - 2, 'a header and a footer cell, then 25 body cells' );
		$this->assertStringContainsString( '1,000 failed in the last 24 hours', $html );
	}

	public function test_failed_count_is_singular_and_hidden_at_zero(): void {
		$this->assertStringNotContainsString( 'failed in the last 24 hours', $this->render() );
		$this->bulk( 1, DeliveryTable::RESULT_FAILED );
		$this->assertStringContainsString( '1 failed in the last 24 hours', $this->render() );
	}

	/**
	 * Store a row created this many seconds ago.
	 *
	 * @param int $seconds_ago How old the row is.
	 * @param int $result      DeliveryTable::RESULT_*.
	 * @param int $direction   DeliveryTable::DIRECTION_*.
	 */
	private function row_ago( int $seconds_ago, int $result, int $direction = DeliveryTable::DIRECTION_OUTGOING ): void {
		DeliveryTable::insert(
			array(
				'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - $seconds_ago ),
				'result'      => $result,
				'topic'       => 'order.created',
				'direction'   => $direction,
			)
		);
	}

	/**
	 * The same condition as the screen's figure, counted directly.
	 *
	 * @param int $direction DeliveryTable::DIRECTION_*.
	 */
	private function direct_failed_count( int $direction = DeliveryTable::DIRECTION_OUTGOING ): int {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() . ' WHERE result = %d AND created_gmt >= %s AND direction = %d', DeliveryTable::RESULT_FAILED, $since, $direction ) ); // phpcs:ignore WordPress.DB -- Test counts rows directly; the table name is ours.
	}

	/** The window's edges: only the failed outgoing row at 23h59m counts; the others are outside it or not failed. */
	public function test_failed_24h_figure_matches_a_direct_count_at_the_window_edge(): void {
		$this->row_ago( 23 * HOUR_IN_SECONDS + 59 * MINUTE_IN_SECONDS, DeliveryTable::RESULT_FAILED );
		$this->row_ago( 24 * HOUR_IN_SECONDS + MINUTE_IN_SECONDS, DeliveryTable::RESULT_FAILED );
		$this->row_ago( HOUR_IN_SECONDS, DeliveryTable::RESULT_DELIVERED );
		$this->row_ago( HOUR_IN_SECONDS, DeliveryTable::RESULT_FAILED, DeliveryTable::DIRECTION_INCOMING );

		$direct = $this->direct_failed_count();
		$this->assertSame( 1, $direct, 'the row at 23h59m counts; the one at 24h01m does not' );
		$this->assertStringContainsString( sprintf( '%d failed in the last 24 hours', $direct ), $this->render() );
	}

	public function test_empty_state_has_text_and_link(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'Nothing has been sent yet.', $html );
		$this->assertStringContainsString( 'section=webhooks', $html );
		$this->assertStringContainsString( 'Go to WooCommerce webhooks', $html );
	}

	public function test_filter_without_match_offers_clear_filters(): void {
		$this->bulk( 2, DeliveryTable::RESULT_DELIVERED );
		$_GET = array( 'result' => 'failed' );
		$html = $this->render();
		$this->assertStringContainsString( 'No items found.', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
	}

	public function test_without_woocommerce_it_says_so_and_runs_no_query(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$html   = $this->render( false );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertStringContainsString( 'WooCommerce is not active, so no webhooks are being sent or logged. The log is kept and nothing is deleted.', $html );
	}

	public function test_invalid_filters_are_ignored(): void {
		$_GET = array(
			'result' => 'bogus',
			'from'   => 'yesterday',
			'paged'  => '2',
		);
		$this->assertSame( array( 'page' => 2 ), ListScreen::filters() );
	}

	public function test_missing_table_is_recreated(): void {
		$this->drop_table();
		$this->assertStringContainsString( 'Nothing has been sent yet.', $this->render() );
	}
}
