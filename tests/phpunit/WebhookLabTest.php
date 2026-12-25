<?php
/**
 * The webhook lab, and a record of how the WooCommerce under test behaves (SPEC §12, §15.5).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use WP_Error;
use WP_UnitTestCase;

/**
 * The webhook lab and what WooCommerce does.
 */
class WebhookLabTest extends WebhookLabTestCase {

	/**
	 * Hook arguments collected.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $deliveries = array();

	/**
	 * Hook order.
	 *
	 * @var array<int, string>
	 */
	private array $order = array();

	/** Each lab host answers as SPEC §12 says. */
	public function test_each_host_answers_as_documented(): void {
		$expected = array(
			'ok.lab.test'     => 200,
			'fail.lab.test'   => 500,
			'gone.lab.test'   => 410,
			'big.lab.test'    => 200,
			'binary.lab.test' => 200,
		);
		foreach ( $expected as $host => $code ) {
			$response = wp_remote_post( "https://{$host}:8443/hook", array( 'body' => 'x' ) );
			$this->assertSame( $code, wp_remote_retrieve_response_code( $response ), $host );
		}
		$ok = wp_remote_get( 'https://ok.lab.test/' );
		$this->assertSame( '{"received":true}', wp_remote_retrieve_body( $ok ) );
		$this->assertSame( 'LAB-COOKIE-MARKER', explode( '=', wp_remote_retrieve_header( $ok, 'set-cookie' ) )[1] );
		$this->assertSame( 'LAB-TOKEN-MARKER', wp_remote_retrieve_header( $ok, 'X-Lab-Token' ) );
		$this->assertSame( 'Gone', wp_remote_retrieve_response_message( wp_remote_get( 'https://gone.lab.test/' ) ) );
		$this->assertSame( '', wp_remote_retrieve_body( wp_remote_get( 'https://gone.lab.test/' ) ) );

		$big = wp_remote_retrieve_body( wp_remote_get( 'https://big.lab.test/' ) );
		$this->assertSame( 20 * 1024, strlen( $big ) );
		$this->assertStringContainsString( 'lab-reply@example.com', $big );

		$binary = wp_remote_retrieve_body( wp_remote_get( 'https://binary.lab.test/' ) );
		$this->assertSame( 64, strlen( $binary ) );
		$this->assertFalse( mb_check_encoding( $binary, 'UTF-8' ) );

		$slow = wp_remote_get( 'https://slow.lab.test/' );
		$this->assertWPError( $slow );
		$this->assertStringContainsString( 'cURL error 28', $slow->get_error_message() );
		$nodns = wp_remote_get( 'https://nodns.lab.test/' );
		$this->assertWPError( $nodns );
		$this->assertStringContainsString( 'cURL error 6', $nodns->get_error_message() );
	}

	/** Other hosts are left alone, and the record can be emptied. */
	public function test_other_hosts_are_untouched_and_reset_empties_the_record(): void {
		$this->assertFalse( perfwhlog_lab_receiver( false, array(), 'https://example.org/' ) );
		$this->assertSame( array(), perfwhlog_lab_requests() );

		wp_remote_post( 'https://ok.lab.test/a', array( 'body' => 'abc' ) );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( 'POST', $requests[0]['method'] );
		$this->assertSame( 'abc', $requests[0]['body'] );
		perfwhlog_lab_reset();
		$this->assertSame( array(), perfwhlog_lab_requests() );
	}

	/** The woocommerce_webhook_delivery hook: once per delivery, five arguments. */
	public function test_delivery_hook_arguments(): void {
		add_action( 'woocommerce_webhook_delivery', array( $this, 'collect_delivery' ), 10, 5 );
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook' );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$this->assertCount( 1, $this->deliveries );
		list( $http_args, $response, $duration, $arg, $webhook_id ) = $this->deliveries[0];
		foreach ( array( 'Topic', 'Resource', 'Event', 'Signature', 'ID', 'Delivery-ID' ) as $name ) {
			$this->assertArrayHasKey( "X-WC-Webhook-{$name}", $http_args['headers'] );
		}
		$this->assertIsString( $http_args['body'] );
		$this->assertIsArray( json_decode( $http_args['body'], true ) );
		$this->assertIsArray( $response );
		$this->assertIsFloat( $duration );
		$this->assertSame( $order->get_id(), $arg );
		$this->assertSame( $webhook->get_id(), $webhook_id );

		$this->deliveries = array();
		foreach ( array( 'slow', 'nodns' ) as $host ) {
			perfwhlog_lab_deliver( perfwhlog_lab_webhook( 'order.created', "https://{$host}.lab.test/hook" ), $order->get_id() );
		}
		$this->assertCount( 2, $this->deliveries );
		$this->assertInstanceOf( WP_Error::class, $this->deliveries[0][1] );
		$this->assertInstanceOf( WP_Error::class, $this->deliveries[1][1] );
	}

	/**
	 * Collect a delivery's hook arguments.
	 *
	 * @param mixed ...$args Hook arguments.
	 */
	public function collect_delivery( ...$args ): void {
		$this->deliveries[] = $args;
		$this->order[]      = 'delivery';
	}

	/**
	 * Collect the disabled hook's arguments.
	 *
	 * @param mixed ...$args Hook arguments.
	 */
	public function collect_disabled( ...$args ): void {
		$this->deliveries[] = $args;
		$this->order[]      = 'disabled';
	}

	/** The fifth failing delivery disables the webhook (limit 3), before that delivery's hook. */
	public function test_failures_disable_the_webhook(): void {
		perfwhlog_lab_max_failures( 3 );
		add_action( 'woocommerce_webhook_delivery', array( $this, 'collect_delivery' ), 10, 5 );
		add_action( 'woocommerce_webhook_disabled_due_delivery_failures', array( $this, 'collect_disabled' ), 10, 1 );
		$order   = wc_create_order();
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook' );
		$counts  = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( 'active', $webhook->get_status(), "before delivery {$i}" );
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
			$counts[] = $webhook->get_failure_count();
		}
		$fresh = wc_get_webhook( $webhook->get_id() );
		$this->assertSame( 'disabled', $fresh->get_status() );
		$this->assertSame(
			array( 'delivery', 'delivery', 'delivery', 'delivery', 'disabled', 'delivery' ),
			$this->order
		);
		$disabled = array_values( array_filter( $this->deliveries, static fn( $d ) => 1 === count( $d ) ) );
		$this->assertCount( 1, $disabled );
		$this->assertSame( $webhook->get_id(), $disabled[0][0] );
		$this->assertSame( 4, $counts[3] );
	}

	/** A resend rebuilds the payload from the resource's current state. */
	public function test_resend_rebuilds_the_payload(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'before@example.com' );
		$order->save();
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );

		$order->set_billing_email( 'after@example.com' );
		$order->save();
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 2, $requests );
		$this->assertStringContainsString( 'before@example.com', $requests[0]['body'] );
		$this->assertStringContainsString( 'after@example.com', $requests[1]['body'] );

		$order->delete( true );
		perfwhlog_lab_deliver( $webhook, $order->get_id() );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 3, $requests );
		// Recorded, not assumed: what a deliver() of a deleted order sends.
		$this->assertStringNotContainsString( 'after@example.com', $requests[2]['body'] );
		// What WooCommerce 11.4 sends: an error object, which is what Resend\Guard must recognise.
		$this->assertStringContainsString( 'woocommerce_rest_shop_order_invalid_id', $requests[2]['body'] );
	}

	/** A ping sends the webhook id and fires no delivery hook. */
	public function test_ping(): void {
		add_action( 'woocommerce_webhook_delivery', array( $this, 'collect_delivery' ), 10, 5 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook' );
		$webhook->deliver_ping();
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( 'webhook_id=' . $webhook->get_id(), $requests[0]['body'] );
		$this->assertSame( array(), $this->deliveries );
	}
}
