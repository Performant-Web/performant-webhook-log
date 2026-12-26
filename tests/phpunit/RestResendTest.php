<?php
/**
 * The resend route: POST /deliveries/<id>/resend (SPEC F7, §13, §9 component 14).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Rest\Routes;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Covers the resend route through WP_REST_Server dispatch.
 */
class RestResendTest extends WebhookLabTestCase {

	/** A fresh REST server with our routes, and the capture listener hooked as in production. */
	public function set_up(): void {
		parent::set_up();
		// The object cache outlives a test's rollback: the send window (a transient) and webhook lookups would leak.
		wp_cache_flush();
		// ensure_table() finds tables with SHOW TABLES, which does not list temporary ones: use a real table.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global and hook.
		global $wpdb, $wp_rest_server;
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Installer::install_site();
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		// phpcs:enable
		add_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10, 5 );
	}

	/** Drop the server and the listener. */
	public function tear_down(): void {
		remove_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10 );
		global $wpdb, $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		wp_cache_flush();
		parent::tear_down();
	}

	/**
	 * Dispatch a POST to the resend route.
	 *
	 * @param int                 $id      The stored row's id.
	 * @param array<string,mixed> $body    Body parameters (any of them must be ignored).
	 * @param string|null         $nonce   The X-WP-Nonce header, or null to send none.
	 */
	private function resend( int $id, array $body = array(), ?string $nonce = null ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . Routes::NAMESPACE . "/deliveries/$id/resend" );
		$request->set_body_params( $body );
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A valid REST nonce for the current user.
	 */
	private function nonce(): string {
		return wp_create_nonce( 'wp_rest' );
	}

	/**
	 * A webhook, an order and one stored delivery of it.
	 *
	 * @param string $status The webhook's status.
	 * @return int The stored row's id.
	 */
	private function stored_delivery( string $status = 'active' ): int {
		$webhook = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook', $status );
		$order   = wc_create_order();
		$order->save();
		if ( 'active' === $status ) {
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
			$rows = DeliveryTable::query( array() )['rows'];
			$id   = (int) $rows[0]['id'];
		} else {
			$id = DeliveryTable::insert(
				array(
					'webhook_id'   => $webhook->get_id(),
					'webhook_name' => 'Lab webhook',
					'topic'        => 'order.updated',
					'resource_id'  => $order->get_id(),
					'host'         => 'ok.lab.test',
					'path'         => '/hook',
					'code'         => 200,
					'duration_ms'  => 10,
					'result'       => DeliveryTable::RESULT_DELIVERED,
				)
			);
		}
		// The send window is a transient, which survives the rollback: a new row starts with its window closed.
		delete_transient( 'perfwhlog_resend_' . $id );
		return $id;
	}

	/** Users that may send again: WooCommerce managers. */
	public function managers(): array {
		return array(
			'administrator' => array( 'administrator' ),
			'shop_manager'  => array( 'shop_manager' ),
		);
	}

	/**
	 * A manager with a valid nonce sends once; the new row points back at the original.
	 *
	 * @dataProvider managers
	 * @param string $role The user's role.
	 */
	public function test_manager_with_nonce_sends_once( string $role ): void {
		$row_id = $this->stored_delivery();
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		perfwhlog_lab_reset();

		$response = $this->resend( $row_id, array(), $this->nonce() );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertGreaterThan( 0, $data['row_id'] );
		$this->assertSame( $row_id, (int) DeliveryTable::get( $data['row_id'] )['resend_of'] );
		$this->assertSame( 'Delivered (200)', $data['result'] );
		$this->assertSame( 200, $data['code'] );
		$this->assertSame( "Sent with today's data, not the stored copy.", $data['note'] );
		$this->assertCount( 1, perfwhlog_lab_requests() );
	}

	/** A second press straight after is refused, and nothing is sent. */
	public function test_second_press_within_the_window_is_refused(): void {
		$row_id = $this->stored_delivery();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->resend( $row_id, array(), $this->nonce() );
		perfwhlog_lab_reset();

		$response = $this->resend( $row_id, array(), $this->nonce() );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'Already sent just now', $response->get_data()['message'] );
		$this->assertCount( 0, perfwhlog_lab_requests() );
	}

	/**
	 * A missing or wrong nonce, and a customer with a valid nonce, are refused with 403; nothing is sent.
	 *
	 * @return array<string,array{0:string,1:string|null}>
	 */
	public function refused_callers(): array {
		return array(
			'no nonce'    => array( 'shop_manager', null ),
			'wrong nonce' => array( 'shop_manager', 'not-a-nonce' ),
			'customer'    => array( 'customer', 'valid' ),
		);
	}

	/**
	 * Refused callers get 403 and the lab sees no request.
	 *
	 * @dataProvider refused_callers
	 * @param string      $role  The user's role.
	 * @param string|null $nonce 'valid' for a real nonce, otherwise the header value (null for none).
	 */
	public function test_missing_wrong_or_unprivileged_is_refused( string $role, ?string $nonce ): void {
		$row_id = $this->stored_delivery();
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		perfwhlog_lab_reset();
		$header = 'valid' === $nonce ? $this->nonce() : $nonce;

		$response = $this->resend( $row_id, array(), $header );

		$this->assertSame( 403, $response->get_status() );
		$this->assertCount( 0, perfwhlog_lab_requests() );
	}

	/** A url in the body is ignored: the request goes to the webhook's own host. */
	public function test_body_url_is_ignored(): void {
		$row_id = $this->stored_delivery();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		perfwhlog_lab_reset();

		$response = $this->resend( $row_id, array( 'url' => 'https://other.lab.test/' ), $this->nonce() );

		$this->assertSame( 200, $response->get_status() );
		$requests = perfwhlog_lab_requests();
		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'ok.lab.test', $requests[0]['url'] );
		$this->assertStringNotContainsString( 'other.lab.test', $requests[0]['url'] );
	}

	/** A paused webhook is refused with 409 and nothing is sent. */
	public function test_paused_webhook_is_refused(): void {
		$row_id = $this->stored_delivery( 'paused' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		perfwhlog_lab_reset();

		$response = $this->resend( $row_id, array(), $this->nonce() );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, perfwhlog_lab_requests() );
	}

	/** An id that is not in the log is 404. */
	public function test_unknown_id_is_not_found(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$response = $this->resend( 999999, array(), $this->nonce() );

		$this->assertSame( 404, $response->get_status() );
	}

	/** An incoming row cannot be sent again: 404, and the row stays. */
	public function test_incoming_row_is_not_found(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$id = DeliveryTable::insert( array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) );

		$this->assertSame( 404, $this->resend( $id, array(), $this->nonce() )->get_status() );
		$this->assertNotNull( DeliveryTable::get( $id, DeliveryTable::DIRECTION_INCOMING ) );
	}
}
