<?php
/**
 * The incoming REST routes: list, view, delete and paths (SPEC §9 component 20, F11, F12).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Rest\Routes;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Covers Rest\IncomingRoutes through WP_REST_Server dispatch.
 */
class RestIncomingRoutesTest extends WebhookLabTestCase {

	/** A fresh REST server with our routes, on a real table. */
	public function set_up(): void {
		parent::set_up();
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global and hook.
		global $wpdb, $wp_rest_server;
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Installer::install_site();
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		// phpcs:enable
		delete_option( 'perfwhlog_incoming_paths' );
		wp_cache_flush();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Drop the server and the table. */
	public function tear_down(): void {
		global $wpdb, $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method  The method.
	 * @param string              $path    Path under the namespace.
	 * @param array<string,mixed> $params  Query parameters.
	 * @param bool                $nonce   Whether to send a valid REST nonce.
	 * @param string              $json    A JSON body.
	 */
	private function call( string $method, string $path, array $params = array(), bool $nonce = true, string $json = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Routes::NAMESPACE . $path );
		$request->set_query_params( $params );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( '' !== $json ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $json );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Store an incoming (default) or outgoing row.
	 *
	 * @param array<string,mixed> $extra Columns to set.
	 */
	private function row( array $extra = array() ): int {
		return DeliveryTable::insert(
			array_merge(
				array(
					'webhook_id'  => 0,
					'host'        => '',
					'path'        => '/wc-api/wc_gateway_paypal/',
					'method'      => 'POST',
					'direction'   => DeliveryTable::DIRECTION_INCOMING,
					'code'        => 200,
					'duration_ms' => 12,
					'result'      => DeliveryTable::RESULT_DELIVERED,
				),
				$extra
			)
		);
	}

	public function test_list_returns_incoming_rows_newest_first_and_counts(): void {
		$old = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		for ( $i = 0; $i < 30; $i++ ) {
			$failed = $i < 3;
			$this->row(
				array(
					'code'        => $failed ? 500 : 200,
					'result'      => $failed ? DeliveryTable::RESULT_FAILED : DeliveryTable::RESULT_DELIVERED,
					'created_gmt' => $failed ? gmdate( 'Y-m-d H:i:s' ) : $old,
					'path'        => $i % 2 ? '/a/' : '/b/',
				)
			);
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$this->row(
				array(
					'direction'  => DeliveryTable::DIRECTION_OUTGOING,
					'webhook_id' => 1,
					'method'     => null,
				)
			);
		}

		global $wpdb;
		$before = $wpdb->num_queries;
		$data   = $this->call( 'GET', '/incoming' )->get_data();
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );

		$this->assertCount( 25, $data['rows'] );
		$this->assertSame( 30, $data['total'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertSame( 25, $data['per_page'] );
		$this->assertSame( 3, $data['failed_24h'] );
		$this->assertContains( '/wc-api/wc_gateway_paypal/', $data['watched'] );
		$stamps = array_column( $data['rows'], 'created_gmt' );
		$sorted = $stamps;
		rsort( $sorted );
		$this->assertSame( $sorted, $stamps );
		foreach ( $data['rows'] as $row ) {
			$this->assertSame( 'POST', $row['method'] );
			$this->assertContains( $row['result'], array( 'answered', 'failed' ) );
		}

		$this->assertSame( 15, $this->call( 'GET', '/incoming', array( 'path' => '/a/' ) )->get_data()['total'] );
		$failed = $this->call( 'GET', '/incoming', array( 'result' => 'failed' ) )->get_data();
		$this->assertSame( 3, $failed['total'] );
		$this->assertSame( 'failed', $failed['rows'][0]['result'] );
		$this->assertSame( 27, $this->call( 'GET', '/incoming', array( 'result' => 'answered' ) )->get_data()['total'] );
		$ignored = $this->call(
			'GET',
			'/incoming',
			array(
				'result' => 'nonsense',
				'from'   => 'bad',
			)
		);
		$this->assertSame( 30, $ignored->get_data()['total'] );
	}

	public function test_view_gives_cause_and_fix_and_hides_other_directions(): void {
		$id  = $this->row(
			array(
				'code'   => 401,
				'result' => DeliveryTable::RESULT_FAILED,
			)
		);
		$out = $this->row(
			array(
				'direction'  => DeliveryTable::DIRECTION_OUTGOING,
				'webhook_id' => 1,
			)
		);

		$response = $this->call( 'GET', '/incoming/' . $id );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotEmpty( $data['cause'] );
		$this->assertNotEmpty( $data['fix'] );
		$this->assertNotEmpty( $data['url'] );
		$this->assertStringContainsString( 'Not stored: bodies and headers of incoming calls are never kept', $data['not_stored'] );
		$this->assertSame( 404, $this->call( 'GET', '/incoming/' . $out )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/incoming/999999' )->get_status() );
		$this->assertSame( 'perfwhlog_not_found', $this->call( 'GET', '/incoming/999999' )->as_error()->get_error_code() );
	}

	public function test_delete_needs_the_nonce_and_removes_only_that_row(): void {
		$keep = $this->row();
		$drop = $this->row();
		$out  = $this->row(
			array(
				'direction'  => DeliveryTable::DIRECTION_OUTGOING,
				'webhook_id' => 1,
			)
		);

		$this->assertSame( 403, $this->call( 'DELETE', '/incoming/' . $drop, array(), false )->get_status() );
		$this->assertNotNull( DeliveryTable::get( $drop, DeliveryTable::DIRECTION_INCOMING ) );

		$data = $this->call( 'DELETE', '/incoming/' . $drop )->get_data();
		$this->assertSame(
			array(
				'deleted' => true,
				'id'      => $drop,
			),
			$data
		);
		$this->assertNull( DeliveryTable::get( $drop, DeliveryTable::DIRECTION_INCOMING ) );
		$this->assertNotNull( DeliveryTable::get( $keep, DeliveryTable::DIRECTION_INCOMING ) );
		$this->assertSame( 404, $this->call( 'DELETE', '/incoming/' . $out )->get_status() );
		$this->assertNotNull( DeliveryTable::get( $out ) );
	}

	public function test_a_customer_and_a_logged_out_visitor_are_refused(): void {
		$id = $this->row();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/incoming' )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/incoming/' . $id )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/incoming/paths', array(), true, '{"add":"/x/"}' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/incoming' )->get_status() );
		$this->assertSame( 401, $this->call( 'DELETE', '/incoming/' . $id )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/incoming/paths' )->get_status() );
		$this->assertNotNull( DeliveryTable::get( $id, DeliveryTable::DIRECTION_INCOMING ) );
	}

	public function test_paths_add_and_remove(): void {
		$data = $this->call( 'GET', '/incoming/paths' )->get_data();
		$this->assertSame( array(), $data['owner'] );
		$this->assertSame( 20, $data['max'] );
		$this->assertNotEmpty( $data['known'] );

		$added = $this->call( 'PUT', '/incoming/paths', array(), true, '{"add":"/my-callback/"}' );
		$this->assertSame( 200, $added->get_status() );
		$this->assertSame( array( '/my-callback/' ), $added->get_data()['owner'] );
		$this->assertSame( array( '/my-callback/' ), get_option( 'perfwhlog_incoming_paths' ) );

		$this->assertSame( 403, $this->call( 'PUT', '/incoming/paths', array(), false, '{"add":"/nope/"}' )->get_status() );

		$removed = $this->call( 'PUT', '/incoming/paths', array(), true, '{"remove":"/my-callback/"}' );
		$this->assertSame( array(), $removed->get_data()['owner'] );
		$missing = $this->call( 'PUT', '/incoming/paths', array(), true, '{"remove":"/never-added/"}' );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'perfwhlog_path_missing', $missing->as_error()->get_error_code() );
	}

	/**
	 * Each refusal answers 400 with its own code.
	 *
	 * @dataProvider refusals
	 *
	 * @param string $body The JSON body.
	 * @param string $code The expected error code.
	 */
	public function test_paths_refusals_save_nothing( string $body, string $code ): void {
		$this->call( 'PUT', '/incoming/paths', array(), true, '{"add":"/added/"}' );
		$response = $this->call( 'PUT', '/incoming/paths', array(), true, $body );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $code, $response->as_error()->get_error_code() );
		$this->assertSame( array( '/added/' ), get_option( 'perfwhlog_incoming_paths' ) );
	}

	/**
	 * Bodies and the code each is refused with.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function refusals(): array {
		return array(
			'full url'  => array( '{"add":"https://example.com/x/"}', 'perfwhlog_path_url' ),
			'dots'      => array( '{"add":"/a/../b/"}', 'perfwhlog_path_dots' ),
			'empty'     => array( '{"add":"  "}', 'perfwhlog_path_empty' ),
			'duplicate' => array( '{"add":"/added"}', 'perfwhlog_path_duplicate' ),
		);
	}

	public function test_a_21st_path_is_refused(): void {
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->assertSame( 200, $this->call( 'PUT', '/incoming/paths', array(), true, '{"add":"/p' . $i . '/"}' )->get_status() );
		}
		$response = $this->call( 'PUT', '/incoming/paths', array(), true, '{"add":"/p21/"}' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfwhlog_path_limit', $response->as_error()->get_error_code() );
		$this->assertCount( 20, get_option( 'perfwhlog_incoming_paths' ) );
	}

	public function test_a_missing_table_gives_an_empty_list(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		$response = $this->call( 'GET', '/incoming' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['total'] );
		$this->assertSame( 404, $this->call( 'GET', '/incoming/5' )->get_status() );
	}
}
