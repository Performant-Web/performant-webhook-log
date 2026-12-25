<?php
/**
 * The REST routes: list, view, delete and delete-bodies (SPEC §9 component 14, F2, F3, F5).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Rest\Routes;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Covers Routes through WP_REST_Server dispatch.
 */
class RestRoutesTest extends WebhookLabTestCase {

	/** A fresh REST server with our routes. */
	public function set_up(): void {
		parent::set_up();
		// ensure_table() finds tables with SHOW TABLES, which does not list temporary ones: use a real table.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global and hook.
		global $wpdb, $wp_rest_server;
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Installer::install_site();
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->assertArrayHasKey( '/' . Routes::NAMESPACE . '/deliveries', $wp_rest_server->get_routes() );
		// phpcs:enable
	}

	/** Drop the server. */
	public function tear_down(): void {
		global $wpdb, $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method GET or DELETE.
	 * @param string              $path   Path under the namespace.
	 * @param array<string,mixed> $params Query parameters.
	 */
	private function call( string $method, string $path, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Routes::NAMESPACE . $path );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Store a row.
	 *
	 * @param array<string,mixed> $extra Columns to set.
	 */
	private function row( array $extra = array() ): int {
		return DeliveryTable::insert(
			array_merge(
				array(
					'webhook_id'   => 1,
					'webhook_name' => 'Hook',
					'topic'        => 'order.updated',
					'resource_id'  => 5,
					'host'         => 'example.test',
					'path'         => '/hook',
					'code'         => 200,
					'duration_ms'  => 10,
					'result'       => DeliveryTable::RESULT_DELIVERED,
				),
				$extra
			)
		);
	}

	/** Users that may manage WooCommerce. */
	public function managers(): array {
		return array(
			'administrator' => array( 'administrator' ),
			'shop_manager'  => array( 'shop_manager' ),
		);
	}

	/**
	 * Listing, filtering and paging.
	 *
	 * @dataProvider managers
	 * @param string $role The user's role.
	 */
	public function test_list_filters_and_pages( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		for ( $i = 0; $i < 30; $i++ ) {
			$failed = $i < 3;
			$this->row(
				array(
					'webhook_id'   => $failed ? 7 : 1,
					'result'       => $failed ? DeliveryTable::RESULT_FAILED : DeliveryTable::RESULT_DELIVERED,
					'code'         => $failed ? 500 : 200,
					'request_body' => 'secret-ish',
				)
			);
		}

		$data = $this->call( 'GET', '/deliveries' )->get_data();
		$this->assertCount( 25, $data['rows'] );
		$this->assertSame( 30, $data['total'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertSame( 3, $data['failed_24h'] );
		$this->assertGreaterThan( $data['rows'][1]['id'], $data['rows'][0]['id'] );
		$this->assertTrue( $data['rows'][0]['has_bodies'] );
		$this->assertSame( 'delivered', $data['rows'][0]['result'] );
		foreach ( $data['rows'] as $row ) {
			$this->assertArrayNotHasKey( 'request_body', $row );
			$this->assertArrayNotHasKey( 'response_body', $row );
		}

		$failed = $this->call(
			'GET',
			'/deliveries',
			array(
				'result'     => 'failed',
				'webhook_id' => 7,
			)
		)->get_data();
		$this->assertSame( 3, $failed['total'] );

		$this->assertCount( 5, $this->call( 'GET', '/deliveries', array( 'page' => 2 ) )->get_data()['rows'] );
	}

	/** Bad filters are 400s. */
	public function test_bad_filters_are_400(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 400, $this->call( 'GET', '/deliveries', array( 'result' => 'bogus' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/deliveries', array( 'from' => '2026-13-01' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/deliveries', array( 'page' => 0 ) )->get_status() );
	}

	/** A customer or a visitor can read and change nothing. */
	public function test_without_the_capability_nothing_works(): void {
		$id = $this->row( array( 'request_body' => 'x' ) );
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'customer' ) ) ) as $user ) {
			wp_set_current_user( $user );
			foreach ( array(
				array( 'GET', '/deliveries' ),
				array( 'GET', "/deliveries/$id" ),
				array( 'DELETE', "/deliveries/$id" ),
				array( 'DELETE', '/bodies' ),
			) as $call ) {
				$this->assertContains( $this->call( $call[0], $call[1] )->get_status(), array( 401, 403 ), implode( ' ', $call ) );
			}
		}
		$this->assertNotNull( DeliveryTable::get( $id ) );
		$this->assertSame( 'x', DeliveryTable::get( $id )['request_body'] );
	}

	/** One row: cause, bodies note, deleted webhook. */
	public function test_view_one_row(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$gone = $this->row(
			array(
				'result'  => DeliveryTable::RESULT_FAILED,
				'code'    => 410,
				'headers' => wp_json_encode( array( 'X-A' => 'b' ) ),
			)
		);

		$data = $this->call( 'GET', "/deliveries/$gone" )->get_data();
		$this->assertSame( 'gone', $data['cause']['key'] );
		$this->assertSame( 'Not stored: bodies are off for this topic', $data['bodies_note'] );
		$this->assertSame( 'deleted', $data['webhook_status'] );
		$this->assertFalse( $data['resend']['allowed'] );
		$this->assertSame( 'b', $data['headers']->{'X-A'} );

		Settings::set_bodies_topics( array( 'order.updated' ) );
		$this->assertNull( $this->call( 'GET', "/deliveries/$gone" )->get_data()['bodies_note'] );

		$this->assertSame( 404, $this->call( 'GET', '/deliveries/999999' )->get_status() );
	}

	/** Delete removes one row; delete-bodies keeps rows. */
	public function test_delete_row_and_bodies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$a = $this->row( array( 'request_body' => 'a' ) );
		$b = $this->row( array( 'response_body' => 'b' ) );
		$c = $this->row( array( 'request_body' => 'c' ) );

		$this->assertSame( 404, $this->call( 'DELETE', '/deliveries/999999' )->get_status() );
		$this->assertSame( 200, $this->call( 'DELETE', "/deliveries/$a" )->get_status() );
		$this->assertNull( DeliveryTable::get( $a ) );
		$this->assertNotNull( DeliveryTable::get( $b ) );

		$this->row( array( 'request_body' => 'd' ) );
		$data = $this->call( 'DELETE', '/bodies' )->get_data();
		$this->assertSame( 3, $data['cleared'] );
		$this->assertTrue( $data['done'] );
		$this->assertSame( 3, DeliveryTable::count() );
		$this->assertNull( DeliveryTable::get( $c )['request_body'] );
	}

	/** A dropped table is brought back. */
	public function test_missing_table_is_recreated(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		$response = $this->call( 'GET', '/deliveries' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['rows'] );
	}
}
