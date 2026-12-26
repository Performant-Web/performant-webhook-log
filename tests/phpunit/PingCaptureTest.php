<?php
/**
 * Tests for logging WooCommerce's ping (SPEC F1, last criterion).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * WooCommerce's deliver_ping() fires no woocommerce_webhook_delivery, so the ping is logged from two hooks
 * (SPEC §9): the request arguments filter and http_api_debug.
 */
class PingCaptureTest extends WebhookLabTestCase {

	/**
	 * Send a ping and return all rows, newest first.
	 *
	 * @param string $url Delivery URL.
	 * @return array<int,array<string,mixed>>
	 */
	private function ping( string $url ): array {
		$webhook = perfwhlog_lab_webhook( 'order.created', $url, 'active', 'My hook' );
		$webhook->deliver_ping();
		return DeliveryTable::query( array() )['rows'];
	}

	/** A ping writes one row with topic "ping", the destination and the answer. */
	public function test_ping_row(): void {
		$rows = $this->ping( 'https://ok.lab.test/hook?key=abc' );
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( 'ping', $row['topic'] );
		$this->assertSame( 'ok.lab.test', $row['host'] );
		$this->assertSame( '/hook', $row['path'] );
		$this->assertSame( 200, (int) $row['code'] );
		$this->assertSame( 'Delivered (200)', DeliveryTable::result_label( $row ) );
		$this->assertSame( 0, (int) $row['resource_id'] );
		$this->assertSame( 'My hook', $row['webhook_name'] );
		$this->assertStringNotContainsString( 'abc', implode( ' ', array_map( 'strval', $row ) ) );
	}

	/** A failing answer is recorded as a failure. */
	public function test_failed_ping_row(): void {
		$rows = $this->ping( 'https://fail.lab.test/hook' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'ping', $rows[0]['topic'] );
		$this->assertSame( 'Failed (500)', DeliveryTable::result_label( $rows[0] ) );
	}

	/** An ordinary delivery still writes exactly one row, with its own topic. */
	public function test_ordinary_delivery_is_not_counted_twice(): void {
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook', 'active', 'My hook' );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$rows = DeliveryTable::query( array() )['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( 'order.created', $rows[0]['topic'] );
	}

	/** An unrelated request to the same host writes no row. */
	public function test_unrelated_request_is_not_logged(): void {
		wp_remote_post( 'https://ok.lab.test/other', array( 'body' => 'x' ) );
		$this->assertSame( array(), DeliveryTable::query( array() )['rows'] );
	}

	/** The ping's return value is the same with and without our hooks. */
	public function test_return_value_is_unchanged(): void {
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook' );
		$with    = $webhook->deliver_ping();

		remove_filter( 'woocommerce_webhook_http_args', array( DeliveryListener::class, 'start_ping' ), 10 );
		remove_filter( 'http_api_debug', array( DeliveryListener::class, 'finish_ping' ), 10 );
		$without = $webhook->deliver_ping();

		$this->assertSame( $without, $with );
	}
}
