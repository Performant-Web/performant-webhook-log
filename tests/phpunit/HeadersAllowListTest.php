<?php
/**
 * Tests for the delivery listener.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Only allow-listed headers are stored (SPEC §6.1).
 */
class HeadersAllowListTest extends WebhookLabTestCase {

	/** Secrets in headers never reach a column. */
	public function test_no_secret_headers(): void {
		perfwhlog_lab_auth_header( true );
		$order = wc_create_order();
		perfwhlog_lab_deliver( perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook' ), $order->get_id() );
		$row = DeliveryTable::query( array() )['rows'][0];
		$this->assertStringContainsString( 'X-WC-Webhook-Topic', $row['headers'] );
		$this->assertStringContainsString( 'X-WC-Webhook-Delivery-ID', $row['headers'] );
		$all = wp_json_encode( $row );
		foreach ( array( 'LAB-AUTH-MARKER', 'Signature', 'LAB-COOKIE-MARKER', 'LAB-TOKEN-MARKER', 'LAB-SECRET-MARKER' ) as $marker ) {
			$this->assertStringNotContainsString( $marker, $all );
		}
	}
}
