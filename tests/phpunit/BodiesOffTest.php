<?php
/**
 * Tests for the delivery listener.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\Redactor;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Bodies are stored only for topics switched on (SPEC §6.2, F5).
 */
class BodiesOffTest extends WebhookLabTestCase {

	/**
	 * Deliver and return the newest row.
	 *
	 * @param string $host Lab host.
	 * @param object $order Order.
	 * @return array<string,mixed>
	 */
	private function deliver( string $host, $order ): array {
		perfwhlog_lab_deliver( perfwhlog_lab_webhook( 'order.created', "https://{$host}/hook" ), $order->get_id() );
		return DeliveryTable::query( array() )['rows'][0];
	}

	/** Off by default, on per topic, off again. */
	public function test_bodies(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_customer_note( str_repeat( 'word ', 4000 ) );
		$order->save();

		$off = $this->deliver( 'ok.lab.test', $order );
		$this->assertNull( DeliveryTable::get( (int) $off['id'] )['request_body'] );
		$this->assertNull( DeliveryTable::get( (int) $off['id'] )['response_body'] );

		Settings::set_bodies_topics( array( 'order.created' ) );
		$on  = DeliveryTable::get( (int) $this->deliver( 'ok.lab.test', $order )['id'] );
		$req = $on['request_body'];
		$this->assertStringNotContainsString( 'buyer@example.com', $req );
		$this->assertStringContainsString( '[email]', $req );
		$this->assertStringEndsWith( Redactor::CUT_MARK, $req );
		$this->assertLessThanOrEqual( Redactor::BODY_CAP + strlen( Redactor::CUT_MARK ), strlen( $req ) );
		$big = DeliveryTable::get( (int) $this->deliver( 'big.lab.test', $order )['id'] );
		$this->assertStringContainsString( '[email]', $big['response_body'] );
		$this->assertStringNotContainsString( 'lab-reply@example.com', $big['response_body'] );

		Settings::set_bodies_topics( array() );
		$again = DeliveryTable::get( (int) $this->deliver( 'ok.lab.test', $order )['id'] );
		$this->assertNull( $again['request_body'] );
		$this->assertNull( $again['response_body'] );
		$this->assertNotNull( DeliveryTable::get( (int) $on['id'] )['request_body'] );
	}
}
