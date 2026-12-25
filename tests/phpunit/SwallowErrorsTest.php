<?php
/**
 * Tests for the delivery listener.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use RuntimeException;

/**
 * A failure to log never changes a delivery (SPEC §6.7).
 */
class SwallowErrorsTest extends WebhookLabTestCase {

	/**
	 * Five failing deliveries; the webhook's state afterwards.
	 *
	 * @return array{0:int,1:string}
	 */
	private function run_five(): array {
		perfwhlog_lab_max_failures( 10 );
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook' );
		for ( $i = 0; $i < 5; $i++ ) {
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
		}
		$fresh = wc_get_webhook( $webhook->get_id() );
		return array( $fresh->get_failure_count(), $fresh->get_status() );
	}

	/** Baseline without our listener, then each failure mode. */
	public function test_failures_are_swallowed(): void {
		remove_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10 );
		$baseline = $this->run_five();
		add_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10, 5 );

		Settings::set_bodies_topics( array( 'order.created' ) );
		add_filter(
			'perfwhlog_redact',
			static function () {
				throw new RuntimeException( 'boom' );
			}
		);
		$this->expectOutputString( '' );
		$this->assertSame( $baseline, $this->run_five() );
		remove_all_filters( 'perfwhlog_redact' );

		add_filter(
			'query',
			static fn( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . DeliveryTable::name() . '`' ) ? 'INSERT INTO nonexistent_table_x VALUES (1)' : $sql
		);
		$this->assertSame( $baseline, $this->run_five() );
	}
}
