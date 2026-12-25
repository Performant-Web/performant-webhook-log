<?php
/**
 * Tests for the delivery listener.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * One delivery, one row (SPEC F1, §10).
 */
class DeliveryCaptureTest extends WebhookLabTestCase {

	/**
	 * Deliver to a host and return all rows, newest first.
	 *
	 * @param string $host Lab host.
	 * @param string $path URL tail.
	 * @return array<int,array<string,mixed>>
	 */
	private function deliver( string $host, string $path = '/hook' ): array {
		$order = wc_create_order();
		perfwhlog_lab_deliver( perfwhlog_lab_webhook( 'order.created', "https://{$host}{$path}", 'active', 'My hook' ), $order->get_id() );
		$this->last_order = $order->get_id();
		return DeliveryTable::query( array() )['rows'];
	}

	/**
	 * The last order delivered.
	 *
	 * @var int
	 */
	private int $last_order = 0;

	/** A delivered webhook writes one clean row. */
	public function test_delivered_row(): void {
		$rows = $this->deliver( 'ok.lab.test', '/hook?key=abc' );
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( 'order.created', $row['topic'] );
		$this->assertSame( 'ok.lab.test', $row['host'] );
		$this->assertSame( '/hook', $row['path'] );
		$this->assertSame( 200, (int) $row['code'] );
		$this->assertGreaterThanOrEqual( 0, (int) $row['duration_ms'] );
		$this->assertSame( 'Delivered (200)', DeliveryTable::result_label( $row ) );
		$this->assertSame( $this->last_order, (int) $row['resource_id'] );
		$this->assertSame( 'My hook', $row['webhook_name'] );
		$this->assertStringNotContainsString( 'abc', implode( ' ', array_map( 'strval', $row ) ) );
	}

	/** Failed responses. */
	public function test_failed_rows(): void {
		$row = $this->deliver( 'fail.lab.test' )[0];
		$this->assertSame( 'Failed (500)', DeliveryTable::result_label( $row ) );
		$this->assertSame( 'Internal Server Error', $row['error'] );
		$row = $this->deliver( 'gone.lab.test' )[0];
		$this->assertSame( 'Failed (410)', DeliveryTable::result_label( $row ) );
	}

	/** Errors without a response. */
	public function test_error_rows(): void {
		foreach ( array( 'slow', 'nodns' ) as $host ) {
			$row = $this->deliver( "{$host}.lab.test" )[0];
			$this->assertNull( $row['code'] );
			$this->assertSame( 'Failed', DeliveryTable::result_label( $row ) );
			$this->assertNotSame( '', (string) $row['error'] );
			$this->assertLessThanOrEqual( 200, mb_strlen( $row['error'] ) );
		}
		DeliveryListener::on_delivery( array(), new \WP_Error( 'x', 'bad https://x.lab.test/a?secret=1 end' ), 0.1, 1, 0 );
		$row = DeliveryTable::query( array() )['rows'][0];
		$this->assertStringNotContainsString( 'secret=1', $row['error'] );
	}

	/** A deleted webhook keeps its row, and we make no request of our own. */
	public function test_row_survives_webhook_and_makes_no_request(): void {
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook', 'active', 'Gone soon' );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$this->assertCount( 1, perfwhlog_lab_requests() );
		$webhook->delete( true );
		$rows = DeliveryTable::query( array() )['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Gone soon', $rows[0]['webhook_name'] );
	}

	/** One INSERT per delivery, within the time budget. */
	public function test_budget(): void {
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook' );
		$inserts = 0;
		$counter = function ( $sql ) use ( &$inserts ) {
			if ( 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . DeliveryTable::name() . '`' ) ) {
				++$inserts;
			}
			return $sql;
		};
		add_filter( 'query', $counter );
		$order = wc_create_order();
		$args  = array(
			'headers' => array( 'X-WC-Webhook-Topic' => 'order.created' ),
			'body'    => str_repeat( 'a', 8192 ),
		);
		$resp  = perfwhlog_lab_response( 200, 'OK', str_repeat( 'b', 8192 ) );
		foreach ( array( false, true ) as $bodies ) {
			update_option( 'perfwhlog_bodies', $bodies ? array( 'order.created' ) : array() );
			$inserts = 0;
			$times   = array();
			for ( $i = 0; $i < 5; $i++ ) {
				$start = microtime( true );
				DeliveryListener::on_delivery( $args, $resp, 0.01, $order->get_id(), $webhook->get_id() );
				$times[] = ( microtime( true ) - $start ) * 1000;
			}
			sort( $times );
			fwrite( STDERR, sprintf( "\nlistener median bodies=%s: %.2f ms\n", $bodies ? 'on' : 'off', $times[2] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->assertSame( 5, $inserts, 'one insert per delivery' );
			$this->assertLessThanOrEqual( $bodies ? 5 : 2, $times[2] );
		}
		remove_filter( 'query', $counter );
	}
}
