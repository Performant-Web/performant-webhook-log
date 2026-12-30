<?php
/**
 * Measures real WooCommerce webhook payload sizes and the stored row size (SPEC §15.4).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\Redactor;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * The sizes go to STDERR (like DeliveryCaptureTest::test_budget); the assertions keep them honest.
 */
class PayloadSizeTest extends WebhookLabTestCase {

	/**
	 * The request body as WC_Webhook::deliver() sends it.
	 *
	 * @param string $topic Topic.
	 * @param int    $id    Resource id.
	 * @return string
	 */
	private function body( string $topic, int $id ): string {
		$webhook = perfwhlog_lab_webhook( $topic, 'https://ok.lab.test/hook' );
		return trim( (string) wp_json_encode( $webhook->build_payload( $id ) ) );
	}

	/**
	 * An order with addresses and some line items.
	 *
	 * @param int $items Number of line items.
	 * @return int Order id.
	 */
	private function order( int $items ): int {
		$order = wc_create_order();
		for ( $i = 1; $i <= $items; $i++ ) {
			$product = new \WC_Product_Simple();
			$product->set_name( "Lab product {$i}" );
			$product->set_regular_price( '19.99' );
			$product->save();
			$order->add_product( $product, 2 );
		}
		$address = array(
			'first_name' => 'Ada',
			'last_name'  => 'Lovelace',
			'company'    => 'Analytical Engines Ltd',
			'address_1'  => '12 Example Street',
			'address_2'  => 'Flat 3',
			'city'       => 'London',
			'state'      => 'LND',
			'postcode'   => 'N1 1AA',
			'country'    => 'GB',
		);

		$billing          = $address;
		$billing['email'] = 'ada@example.com';
		$billing['phone'] = '+44 20 7946 0000';
		$order->set_address( $billing, 'billing' );
		$order->set_address( $address, 'shipping' );
		$order->calculate_totals();
		$order->save();
		return $order->get_id();
	}

	/** Each payload is valid JSON; the sizes are printed against the cap. */
	public function test_payload_sizes(): void {
		$customer = new \WC_Customer();
		$customer->set_email( 'ada-lab@example.com' );
		$customer->set_username( 'ada-lab' );
		$customer->set_password( 'lab-password-not-a-secret' );
		$customer->set_billing_first_name( 'Ada' );
		$customer->set_billing_address_1( '12 Example Street' );
		$customer->set_billing_city( 'London' );
		$customer->set_billing_country( 'GB' );
		$customer->set_shipping_first_name( 'Ada' );
		$customer->set_shipping_address_1( '12 Example Street' );
		$customer->save();
		$product = new \WC_Product_Simple();
		$product->set_name( 'Lab simple product' );
		$product->set_regular_price( '19.99' );
		$product->save();

		$bodies = array(
			'order.created, 1 line item'   => $this->body( 'order.created', $this->order( 1 ) ),
			'order.created, 10 line items' => $this->body( 'order.created', $this->order( 10 ) ),
			'customer.created'             => $this->body( 'customer.created', $customer->get_id() ),
			'product.created (simple)'     => $this->body( 'product.created', $product->get_id() ),
		);
		foreach ( $bodies as $label => $body ) {
			json_decode( $body, true );
			$this->assertNotSame( '', $body, $label );
			$this->assertSame( JSON_ERROR_NONE, json_last_error(), $label );
			fwrite( STDERR, sprintf( "\npayload %s: %d bytes (cap %d)\n", $label, strlen( $body ), Redactor::BODY_CAP ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/** A delivered order.created row without bodies is a few hundred bytes (SPEC §9). */
	public function test_row_size_without_bodies(): void {
		update_option( 'perfwhlog_bodies', array() );
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook', 'active', 'Order created' );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$row = DeliveryTable::query( array() )['rows'][0];
		$row = DeliveryTable::get( (int) $row['id'] );
		$this->assertIsArray( $row );
		$this->assertNull( $row['request_body'] );
		$size = 0;
		foreach ( $row as $value ) {
			$size += null === $value ? 0 : strlen( (string) $value );
		}
		fwrite( STDERR, sprintf( "\nstored row without bodies: %d bytes\n", $size ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertGreaterThan( 0, $size );
		$this->assertLessThan( 1024, $size );
	}
}
