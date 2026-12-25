<?php
/**
 * Tests for the disabled listener.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Store\DeliveryTable;
use WC_Webhook;

/**
 * A "Disabled" row when WooCommerce switches a webhook off (SPEC F4).
 */
class DisabledListenerTest extends WebhookLabTestCase {

	/**
	 * Deliver failing requests.
	 *
	 * @param WC_Webhook $webhook The webhook.
	 * @param int        $times  How many.
	 */
	private function deliver_failing( WC_Webhook $webhook, int $times ): void {
		$order = wc_create_order();
		for ( $i = 0; $i < $times; $i++ ) {
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
		}
	}

	/**
	 * The Disabled rows, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function disabled_rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . DeliveryTable::name() . ' WHERE result = ' . DeliveryTable::RESULT_DISABLED . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/** Five failures disable the webhook and write one row. */
	public function test_row_written_when_disabled(): void {
		perfwhlog_lab_max_failures( 3 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook?key=abc', 'active', 'ERP orders' );
		$this->deliver_failing( $webhook, 5 );

		$this->assertSame( 'disabled', wc_get_webhook( $webhook->get_id() )->get_status() );
		$rows = $this->disabled_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'ERP orders', $rows[0]['webhook_name'] );
		$this->assertSame( 'fail.lab.test', $rows[0]['host'] );
		$this->assertSame( '/hook', $rows[0]['path'] );
		$this->assertNull( $rows[0]['code'] );
		$this->assertSame( '5 failed deliveries', $rows[0]['error'] );
		$this->assertSame( 'Disabled', DeliveryTable::result_label( $rows[0] ) );
	}

	/** Re-enabled and failing again writes a second row. */
	public function test_second_disable_writes_second_row(): void {
		perfwhlog_lab_max_failures( 3 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook?key=abc', 'active', 'ERP orders' );
		$this->deliver_failing( $webhook, 5 );
		$fresh = wc_get_webhook( $webhook->get_id() );
		$fresh->set_status( 'active' );
		$fresh->set_failure_count( 0 ); // Reactivating from the admin screen starts the count again.
		$fresh->save();
		$this->deliver_failing( wc_get_webhook( $webhook->get_id() ), 5 );

		$this->assertCount( 2, $this->disabled_rows() );
	}

	/** Four failures are not enough. */
	public function test_four_failures_write_nothing(): void {
		perfwhlog_lab_max_failures( 3 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook' );
		$this->deliver_failing( $webhook, 4 );

		$this->assertCount( 0, $this->disabled_rows() );
	}

	/** A broken INSERT changes nothing for WooCommerce. */
	public function test_insert_failure_is_swallowed(): void {
		perfwhlog_lab_max_failures( 3 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook' );
		add_filter(
			'query',
			static fn( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . DeliveryTable::name() . '`' ) ? 'INSERT INTO nonexistent_table_x VALUES (1)' : $sql
		);
		$this->expectOutputString( '' );
		$this->deliver_failing( $webhook, 5 );

		$this->assertSame( 'disabled', wc_get_webhook( $webhook->get_id() )->get_status() );
	}
}
