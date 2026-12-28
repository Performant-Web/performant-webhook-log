<?php
/**
 * The Incoming tab (SPEC F11, §10).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\ListScreen;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers Admin\IncomingTab and IncomingListTable through ListScreen::render().
 */
class IncomingTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
		delete_option( 'perfwhlog_incoming_paths' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array( 'tab' => 'incoming' );
	}

	public function tear_down() {
		$this->drop_table();
		$_GET = array();
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB -- Test cleanup.
	}

	/**
	 * Store a row; incoming by default.
	 *
	 * @param array<string,mixed> $extra Columns to set.
	 */
	private function row( array $extra = array() ): int {
		return DeliveryTable::insert(
			array_merge(
				array(
					'webhook_id'  => 0,
					'host'        => '',
					'path'        => '/wc-api/wc_gateway_paypal/',
					'method'      => 'POST',
					'direction'   => DeliveryTable::DIRECTION_INCOMING,
					'code'        => 200,
					'duration_ms' => 12,
					'result'      => DeliveryTable::RESULT_DELIVERED,
				),
				$extra
			)
		);
	}

	private function render(): string {
		ob_start();
		ListScreen::render( true );
		return (string) ob_get_clean();
	}

	public function test_lists_25_incoming_rows_newest_first_within_six_queries(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			$failed = $i < 3;
			$this->row(
				array(
					'code'        => $failed ? 500 : 200,
					'result'      => $failed ? DeliveryTable::RESULT_FAILED : DeliveryTable::RESULT_DELIVERED,
					'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( $failed ? 60 : 3 * DAY_IN_SECONDS + $i * 60 ) ),
				)
			);
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$this->row(
				array(
					'direction'    => DeliveryTable::DIRECTION_OUTGOING,
					'method'       => null,
					'webhook_id'   => 1,
					'webhook_name' => 'Outgoing hook',
					'host'         => 'example.com',
					'path'         => '/outgoing',
				)
			);
		}

		$queries = array();
		$count   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$html = $this->render();
		remove_filter( 'query', $count );

		$this->assertLessThanOrEqual( 6, count( $queries ), implode( "\n", $queries ) );
		$this->assertSame( 25, substr_count( $html, 'column-time' ) - 2, 'a header and a footer cell, then 25 body cells' );
		$this->assertStringContainsString( '3 failed in the last 24 hours', $html );
		$this->assertStringContainsString( 'Known paths only: calls to other paths are not logged', $html );
		$this->assertStringNotContainsString( '/outgoing', $html );
		$this->assertLessThan( strpos( $html, 'Answered (200)' ), strpos( $html, 'Failed (500)' ), 'newest first' );
	}

	/**
	 * The figure counts only incoming failed rows inside the window: an outgoing failed row at 23h59m and an
	 * incoming one at 24h01m are both left out, and it matches a direct count.
	 */
	public function test_failed_24h_figure_matches_a_direct_count_at_the_window_edge(): void {
		$this->row(
			array(
				'code'        => 500,
				'result'      => DeliveryTable::RESULT_FAILED,
				'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$this->row(
			array(
				'code'        => 500,
				'result'      => DeliveryTable::RESULT_FAILED,
				'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 24 * HOUR_IN_SECONDS + MINUTE_IN_SECONDS ) ),
			)
		);
		$this->row(
			array(
				'code'        => 500,
				'result'      => DeliveryTable::RESULT_FAILED,
				'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 23 * HOUR_IN_SECONDS + 59 * MINUTE_IN_SECONDS ) ),
			)
		);
		$this->row(
			array(
				'direction'   => DeliveryTable::DIRECTION_OUTGOING,
				'method'      => null,
				'webhook_id'  => 1,
				'code'        => 500,
				'result'      => DeliveryTable::RESULT_FAILED,
				'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 23 * HOUR_IN_SECONDS + 59 * MINUTE_IN_SECONDS ) ),
			)
		);

		global $wpdb;
		$since  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$direct = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() . ' WHERE result = %d AND created_gmt >= %s AND direction = %d', DeliveryTable::RESULT_FAILED, $since, DeliveryTable::DIRECTION_INCOMING ) ); // phpcs:ignore WordPress.DB -- Test counts rows directly; the table name is ours.

		$this->assertSame( 2, $direct, 'the incoming rows at 1h and 23h59m count; the outgoing one and the one at 24h01m do not' );
		$this->assertStringContainsString( sprintf( '%d failed in the last 24 hours', $direct ), $this->render() );
	}

	public function test_empty_state_names_watched_paths_and_links_to_settings(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'Watching these paths:', $html );
		$this->assertStringContainsString( 'No calls have arrived yet.', $html );
		$this->assertStringContainsString( 'tab=settings', $html );
		$this->assertStringContainsString( 'Add a path in Settings', $html );
	}

	public function test_filters_come_from_the_url(): void {
		$this->row();
		$this->row(
			array(
				'code'   => 500,
				'result' => DeliveryTable::RESULT_FAILED,
			)
		);
		$_GET = array(
			'tab'    => 'incoming',
			'result' => 'failed',
			'path'   => '/wc-api/wc_gateway_paypal/',
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Failed (500)', $html );
		$this->assertStringNotContainsString( 'Answered (200)', $html );

		$_GET['path'] = '/not-watched/';
		$this->assertArrayNotHasKey( 'path', \Performant\WebhookLog\Admin\IncomingTab::filters() );

		$_GET = array(
			'tab'    => 'incoming',
			'result' => 'answered',
			'from'   => '2001-01-01',
			'to'     => '2001-01-02',
		);
		$html = $this->render();
		$this->assertStringContainsString( 'No calls match these filters.', $html );
	}

	public function test_view_of_a_401_shows_cause_fix_and_not_stored(): void {
		$id           = $this->row(
			array(
				'code'   => 401,
				'result' => DeliveryTable::RESULT_FAILED,
			)
		);
		$_GET['call'] = (string) $id;
		$html         = $this->render();
		$this->assertStringContainsString( 'How to fix it:', $html );
		$this->assertStringContainsString( 'Learn more', $html );
		$this->assertStringContainsString( 'Not stored: bodies and headers of incoming calls are never kept', $html );
		$this->assertStringContainsString( 'Failed (401)', $html );
	}

	public function test_view_of_an_outgoing_id_says_it_no_longer_exists(): void {
		$id           = $this->row(
			array(
				'direction' => DeliveryTable::DIRECTION_OUTGOING,
				'method'    => null,
			)
		);
		$_GET['call'] = (string) $id;
		$this->assertStringContainsString( 'This entry no longer exists.', $this->render() );
	}
}
