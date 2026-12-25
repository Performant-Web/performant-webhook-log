<?php
/**
 * Guard says whether a stored row may be sent again, and why not (SPEC F7, §9 component 9).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Resend\Guard;
use Performant\WebhookLog\Store\DeliveryTable;
use WC_Product_Simple;
use WP_Error;

/**
 * Covers Guard::check() and Guard::mark_sent(): one test per reason, in the order the Guard checks them.
 */
class ResendGuardTest extends WebhookLabTestCase {

	/**
	 * A stored row, as DeliveryTable returns it.
	 *
	 * @param int    $id          Row id.
	 * @param int    $webhook_id  Webhook id.
	 * @param string $topic       Topic.
	 * @param int    $resource_id Resource id.
	 * @param int    $result      Result code.
	 * @return array<string, mixed>
	 */
	private function row( int $id, int $webhook_id, string $topic, int $resource_id, int $result = DeliveryTable::RESULT_FAILED ): array {
		return array(
			'id'          => $id,
			'webhook_id'  => $webhook_id,
			'topic'       => $topic,
			'resource_id' => $resource_id,
			'result'      => $result,
		);
	}

	/** An active `order.updated` webhook and an existing order: a row that may be sent again. */
	public function test_active_webhook_and_existing_order_may_be_resent(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();

		$this->assertNull( Guard::check( $this->row( 1, $webhook->get_id(), 'order.updated', $order->get_id() ) ) );
		$this->assertSame( array(), perfwhlog_lab_requests(), 'Guard must not send anything.' );
	}

	/** A paused or disabled webhook is refused, and the message says which. */
	public function test_paused_and_disabled_webhooks_are_refused_with_the_reason(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();
		$row     = $this->row( 1, $webhook->get_id(), 'order.updated', $order->get_id() );

		$webhook->set_status( 'paused' );
		$webhook->save();
		$error = Guard::check( $row );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'perfwhlog_webhook_inactive', $error->get_error_code() );
		$this->assertStringContainsString( 'paused', $error->get_error_message() );
		$this->assertSame( 409, $error->get_error_data()['status'] );

		$webhook->set_status( 'disabled' );
		$webhook->save();
		$error = Guard::check( $row );
		$this->assertSame( 'perfwhlog_webhook_inactive', $error->get_error_code() );
		$this->assertStringContainsString( 'disabled', $error->get_error_message() );
	}

	/** A deleted webhook cannot be sent again (SPEC F3). */
	public function test_deleted_webhook_is_refused(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();
		$id      = $webhook->get_id();
		$webhook->delete( true );

		$error = Guard::check( $this->row( 1, $id, 'order.updated', $order->get_id() ) );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'perfwhlog_webhook_deleted', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 'This webhook was deleted, so it cannot be sent again.', $error->get_error_message() );
	}

	/** Ping, action, resource 0 and a "Disabled" row are not deliveries about one resource. */
	public function test_rows_that_are_not_resendable_are_refused(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();
		$id      = $webhook->get_id();

		$rows = array(
			'ping'             => $this->row( 1, $id, 'ping', 0 ),
			'action'           => $this->row( 2, $id, 'action.woocommerce_add_to_cart', 0 ),
			'resource 0'       => $this->row( 3, $id, 'order.updated', 0 ),
			'disabled row'     => $this->row( 4, $id, 'order.updated', $order->get_id(), DeliveryTable::RESULT_DISABLED ),
			'unknown resource' => $this->row( 5, $id, 'widget.updated', $order->get_id() ),
		);
		foreach ( $rows as $label => $row ) {
			$error = Guard::check( $row );
			$this->assertInstanceOf( WP_Error::class, $error, $label );
			$this->assertSame( 'perfwhlog_not_resendable', $error->get_error_code(), $label );
			$this->assertSame( 409, $error->get_error_data()['status'], $label );
		}
	}

	/** The same row is limited for 10 seconds; another row is not. */
	public function test_second_send_of_the_same_row_within_ten_seconds_is_refused(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order   = wc_create_order();
		$id      = $webhook->get_id();
		$first   = $this->row( 1, $id, 'order.updated', $order->get_id() );
		$other   = $this->row( 2, $id, 'order.updated', $order->get_id() );

		Guard::mark_sent( 1 );

		$error = Guard::check( $first );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'perfwhlog_too_soon', $error->get_error_code() );
		$this->assertSame( 'Already sent just now', $error->get_error_message() );
		$this->assertSame( 429, $error->get_error_data()['status'] );
		$this->assertNull( Guard::check( $other ) );

		$expiry = (int) get_option( '_transient_timeout_perfwhlog_resend_1' );
		$this->assertEqualsWithDelta( time() + 10, $expiry, 2, 'The limit lasts 10 seconds.' );
		$this->assertSame( 10, Guard::WINDOW );
	}

	/** A deleted order, product, customer or coupon: nothing is sent and the message names the resource. */
	public function test_deleted_resource_is_refused_with_its_own_word(): void {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$id      = $webhook->get_id();

		$order    = wc_create_order();
		$order_id = $order->get_id();
		$order->delete( true );
		$this->assert_gone( $this->row( 1, $id, 'order.updated', $order_id ), 'That order no longer exists' );

		$product = new WC_Product_Simple();
		$product->set_name( 'Gone product' );
		$product->save();
		$product_id = $product->get_id();
		$product->delete( true );
		$this->assert_gone( $this->row( 2, $id, 'product.updated', $product_id ), 'That product no longer exists' );

		$customer_id = wp_insert_user(
			array(
				'user_login' => 'perfwhlog-gone-customer',
				'user_pass'  => wp_generate_password(),
				'role'       => 'customer',
			)
		);
		wp_delete_user( $customer_id );
		$this->assert_gone( $this->row( 3, $id, 'customer.updated', $customer_id ), 'That customer no longer exists' );

		$coupon_id = wp_insert_post(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'publish',
				'post_title'  => 'GONE',
			)
		);
		wp_delete_post( $coupon_id, true );
		$this->assert_gone( $this->row( 4, $id, 'coupon.updated', $coupon_id ), 'That coupon no longer exists' );
	}

	/** An order.deleted row passes: the resource is gone by design (the payload carries only the id). */
	public function test_deleted_event_skips_the_existence_check(): void {
		$webhook = perfwhlog_lab_webhook( 'order.deleted', 'https://ok.lab.test/hook' );

		$order    = wc_create_order();
		$order_id = $order->get_id();
		$order->delete( true );

		$this->assertNull( Guard::check( $this->row( 1, $webhook->get_id(), 'order.deleted', $order_id ) ) );
	}

	/**
	 * Asserts that the row is refused as a resource that no longer exists (410).
	 *
	 * @param array<string, mixed> $row     The stored row.
	 * @param string               $message The expected sentence.
	 */
	private function assert_gone( array $row, string $message ): void {
		$error = Guard::check( $row );
		$this->assertInstanceOf( WP_Error::class, $error, $message );
		$this->assertSame( 'perfwhlog_resource_gone', $error->get_error_code(), $message );
		$this->assertSame( $message, $error->get_error_message() );
		$this->assertSame( 410, $error->get_error_data()['status'] );
	}
}
