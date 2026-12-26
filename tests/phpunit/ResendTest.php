<?php
/**
 * Resender sends one stored delivery again through WooCommerce's own delivery (SPEC F7, §15.5).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Resend\Resender;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_Error;

/**
 * Covers Resender::resend().
 */
class ResendTest extends WebhookLabTestCase {

	/** Capture is hooked by the plugin in production; the test suite hooks it itself. */
	public function set_up(): void {
		parent::set_up();
		add_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10, 5 );
	}

	/** Unhook the listener. */
	public function tear_down(): void {
		remove_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10 );
		parent::tear_down();
	}

	/**
	 * One webhook, one order, one stored delivery.
	 *
	 * @param string $url   Delivery URL.
	 * @param string $topic Topic.
	 * @return array{0:\WC_Webhook,1:\WC_Order,2:int}
	 */
	private function delivered( string $url, string $topic = 'order.updated' ): array {
		$webhook = perfwhlog_lab_webhook( $topic, $url );
		$order   = wc_create_order();
		$order->save();
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$rows = DeliveryTable::query( array() )['rows'] ?? array();
		$this->assertNotEmpty( $rows, 'The first delivery must be logged.' );
		return array( $webhook, $order, (int) $rows[0]['id'] );
	}

	/** A resend carries the resource's current data and marks the new row. */
	public function test_resend_sends_current_data_and_marks_the_row(): void {
		list( $webhook, $order, $row_id ) = $this->delivered( 'https://ok.lab.test/hook' );
		$order->set_billing_first_name( 'Zebediah' );
		$order->save();
		perfwhlog_lab_reset();

		$result = Resender::resend( $row_id );

		$this->assertIsArray( $result );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'ok.lab.test', $requests[0]['url'] );
		$this->assertStringContainsString( 'Zebediah', (string) $requests[0]['body'] );
		$new = DeliveryTable::get( $result['row_id'] );
		$this->assertSame( $row_id, (int) $new['resend_of'] );
		$this->assertSame( $webhook->get_id(), (int) $new['webhook_id'] );
		$this->assertSame( $order->get_id(), (int) $new['resource_id'] );
		$this->assertSame( 'Delivered (200)', $result['result'] );
		$this->assertSame( 200, $result['code'] );
	}

	/** A failing receiver is reported and counted by WooCommerce as for any delivery. */
	public function test_failed_resend_counts_as_a_failure(): void {
		list( $webhook, , $row_id ) = $this->delivered( 'https://fail.lab.test/hook' );
		$before                     = wc_get_webhook( $webhook->get_id() )->get_failure_count();

		$result = Resender::resend( $row_id );

		$this->assertSame( 'Failed (500)', $result['result'] );
		$this->assertSame( $before + 1, wc_get_webhook( $webhook->get_id() )->get_failure_count() );
	}

	/** A second press at once is refused and sends nothing. */
	public function test_second_resend_is_too_soon(): void {
		list( , , $row_id ) = $this->delivered( 'https://ok.lab.test/hook' );
		Resender::resend( $row_id );
		perfwhlog_lab_reset();

		$result = Resender::resend( $row_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfwhlog_too_soon', $result->get_error_code() );
		$this->assertSame( array(), perfwhlog_lab_requests() );
	}

	/** Paused webhook, deleted order and unknown row each return their error and send nothing. */
	public function test_refusals_send_nothing(): void {
		list( $webhook, $order, $row_id ) = $this->delivered( 'https://ok.lab.test/hook' );
		perfwhlog_lab_reset();

		$unknown = Resender::resend( 999999 );
		$this->assertSame( 'perfwhlog_not_found', $unknown->get_error_code() );
		$this->assertSame( 404, $unknown->get_error_data()['status'] );

		$order->delete( true );
		$this->assertSame( 'perfwhlog_resource_gone', Resender::resend( $row_id )->get_error_code() );

		$webhook->set_status( 'paused' );
		$webhook->save();
		$this->assertSame( 'perfwhlog_webhook_inactive', Resender::resend( $row_id )->get_error_code() );

		$this->assertSame( array(), perfwhlog_lab_requests() );
	}

	/** A webhook deleted after logging: its row offers no resend, and nothing is sent (SPEC F3, F7). */
	public function test_deleted_webhook_is_refused_and_sends_nothing(): void {
		list( $webhook, , $row_id ) = $this->delivered( 'https://ok.lab.test/hook' );
		$webhook->delete( true );
		perfwhlog_lab_reset();

		$result = Resender::resend( $row_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfwhlog_webhook_deleted', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array(), perfwhlog_lab_requests() );
		$this->assertCount( 1, DeliveryTable::query( array() )['rows'] );
	}

	/** A `deleted` event whose resource is gone is sent with only the id. */
	public function test_deleted_event_sends_the_id_only(): void {
		$webhook = perfwhlog_lab_webhook( 'order.deleted', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();
		$order->save();
		$id = $order->get_id();
		perfwhlog_lab_deliver( $webhook, $id );
		$row_id = (int) DeliveryTable::query( array() )['rows'][0]['id'];
		$order->delete( true );
		perfwhlog_lab_reset();

		$result = Resender::resend( $row_id );

		$this->assertIsArray( $result );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( array( 'id' => $id ), json_decode( (string) $requests[0]['body'], true ) );
	}

	/** An ordinary delivery after a resend is not marked, and the plugin's hooks alone send nothing. */
	public function test_static_is_reset_and_hooks_alone_send_nothing(): void {
		list( $webhook, $order, $row_id ) = $this->delivered( 'https://ok.lab.test/hook' );
		$this->assertEmpty( DeliveryTable::get( $row_id )['resend_of'] );
		Resender::resend( $row_id );
		$this->assertNull( DeliveryListener::$resend_of );

		perfwhlog_lab_reset();
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$rows = DeliveryTable::query( array() )['rows'];
		$this->assertEmpty( $rows[0]['resend_of'] );

		perfwhlog_lab_reset();
		do_action( 'perfwhlog_row_written', 1, array() );
		DeliveryListener::on_delivery( array(), array( 'response' => array( 'code' => 200 ) ), 0.1, $order->get_id(), $webhook->get_id() );
		$this->assertSame( array(), perfwhlog_lab_requests() );
	}
}
