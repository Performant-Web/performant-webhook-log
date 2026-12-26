<?php
/**
 * The WP-CLI command.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Cli\Command;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use Performant\WebhookLog\Store\Retention;
use WP_UnitTestCase;

/**
 * Covers Cli\Command.
 */
class CliCommandTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
		delete_transient( Retention::LOCK );
		Settings::set_retention_days( 30 );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( 'perfwhlog_db_version' );
		delete_transient( Retention::LOCK );
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test cleanup.
	}

	private function seed( int $count, int $result, int $days = 0, bool $bodies = false ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			DeliveryTable::insert(
				array(
					'created_gmt'  => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS - $i ),
					'webhook_name' => 'Hook',
					'result'       => $result,
					'request_body' => $bodies ? 'secret' : null,
				)
			);
		}
	}

	public function test_list_filters_failed_as_json_without_bodies_or_headers(): void {
		$this->seed( 27, DeliveryTable::RESULT_DELIVERED, 0, true );
		$this->seed( 3, DeliveryTable::RESULT_FAILED, 0, true );

		ob_start();
		$args = array(
			'result' => 'failed',
			'format' => 'json',
		);
		( new Command( true ) )->list_( array(), $args );
		$rows = json_decode( ob_get_clean(), true );

		$this->assertCount( 3, $rows );
		$this->assertSame( 'Failed', $rows[0]['result'] );
		$times = array_column( $rows, 'created_gmt' );
		$this->assertGreaterThan( $times[1], $times[0] );
		foreach ( $rows as $row ) {
			$this->assertArrayNotHasKey( 'request_body', $row );
			$this->assertArrayNotHasKey( 'response_body', $row );
			$this->assertArrayNotHasKey( 'headers', $row );
		}
	}

	public function test_list_count_prints_the_total(): void {
		$this->seed( 30, DeliveryTable::RESULT_DELIVERED );
		ob_start();
		( new Command( true ) )->list_( array(), array( 'format' => 'count' ) );
		$this->assertSame( "30\n", ob_get_clean() );
	}

	public function test_list_rejects_bad_arguments(): void {
		foreach ( array( array( 'result' => 'bogus' ), array( 'from' => '2026-13-40' ), array( 'to' => 'x' ), array( 'page' => '0' ) ) as $assoc ) {
			try {
				( new Command( true ) )->list_( array(), $assoc );
				$this->fail( 'Expected an error for ' . wp_json_encode( $assoc ) );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( '--' . key( $assoc ), $e->getMessage() );
			}
		}
	}

	public function test_errors_without_woocommerce(): void {
		$this->expectExceptionMessage( 'WooCommerce is not active.' );
		( new Command( false ) )->purge( array(), array() );
	}

	public function test_purge_deletes_what_the_cleanup_would(): void {
		$this->seed( 5, DeliveryTable::RESULT_DELIVERED, 40 );
		$this->seed( 4, DeliveryTable::RESULT_DELIVERED, 1 );
		ob_start();
		( new Command( true ) )->purge( array(), array() );
		$out = ob_get_clean();
		$this->assertSame( 4, DeliveryTable::count() );
		$this->assertStringContainsString( 'Cleaned up: 4 rows left.', $out );
	}

	public function test_purge_warns_and_deletes_nothing_while_locked(): void {
		$this->seed( 5, DeliveryTable::RESULT_DELIVERED, 40 );
		set_transient( Retention::LOCK, 1, 60 );
		ob_start();
		( new Command( true ) )->purge( array(), array() );
		$out = ob_get_clean();
		$this->assertSame( 5, DeliveryTable::count() );
		$this->assertStringContainsString( 'A clean-up is already running.', $out );
	}

	public function test_list_prints_outgoing_rows_only(): void {
		$this->seed( 2, DeliveryTable::RESULT_DELIVERED );
		DeliveryTable::insert( array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) );

		ob_start();
		( new Command( true ) )->list_( array(), array( 'format' => 'json' ) );
		$this->assertCount( 2, json_decode( ob_get_clean(), true ) );
	}
}
