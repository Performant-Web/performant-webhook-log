<?php
/**
 * SPEC F10, PHPUnit `incoming-capture`: one row per call to a watched path, and nothing else stored.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Incoming\CallListener;
use Performant\WebhookLog\Incoming\KnownPaths;
use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * The lab route `/wp-json/perfwhlog-lab/v1/answer` is made a known path by the `perfwhlog_known_paths` filter.
 */
class IncomingCaptureTest extends WebhookLabTestCase {

	private const LAB_PATH = '/wp-json/perfwhlog-lab/v1/answer';

	/** Turn the lab route on with a fresh REST server and watch it. */
	public function set_up(): void {
		parent::set_up();
		perfwhlog_lab_incoming_on();
		add_filter( 'perfwhlog_known_paths', array( $this, 'lab_path' ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		rest_get_server();
	}

	/** Forget the server and the request. */
	public function tear_down(): void {
		unset( $_GET['code'], $_COOKIE['perfwhlog_cookie'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REMOTE_ADDR'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		parent::tear_down();
	}

	/**
	 * The filter that adds the lab path.
	 *
	 * @param array<int,string> $paths Paths.
	 * @return array<int,string>
	 */
	public function lab_path( $paths ) {
		$paths[] = self::LAB_PATH;
		return $paths;
	}

	/**
	 * Serve a route the way WordPress does.
	 *
	 * @param string $route  The route.
	 * @param int    $code   Code asked for.
	 * @param string $method Method.
	 */
	private function serve( string $route, int $code = 200, string $method = 'GET' ): void {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET['code']              = (string) $code;
		ob_start();
		rest_get_server()->serve_request( $route );
		ob_end_clean();
	}

	/**
	 * Every incoming row, whole.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . DeliveryTable::name() . ' WHERE direction = 1', ARRAY_A ); // phpcs:ignore WordPress.DB -- a test reading its own table.
	}

	/** A 200 call writes one answered row. */
	public function test_answered_call_is_one_row(): void {
		$this->serve( '/perfwhlog-lab/v1/answer', 200, 'get' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 1, (int) $rows[0]['direction'] );
		$this->assertSame( 'GET', $rows[0]['method'] );
		$this->assertSame( self::LAB_PATH, $rows[0]['path'] );
		$this->assertSame( 200, (int) $rows[0]['code'] );
		$this->assertGreaterThanOrEqual( 0, (int) $rows[0]['duration_ms'] );
		$this->assertSame( 0, (int) $rows[0]['webhook_id'] );
		$this->assertSame( 'Answered (200)', DeliveryTable::result_label( $rows[0] ) );
	}

	/** 401 and 500 are failed rows with a cause. */
	public function test_failed_calls_have_a_cause(): void {
		foreach ( array( 401, 500 ) as $code ) {
			$this->serve( '/perfwhlog-lab/v1/answer', $code );
		}
		$rows = $this->rows();
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( "Failed ({$row['code']})", DeliveryTable::result_label( $row ) );
			$this->assertNotNull( CauseMap::for_row( $row ) );
		}
	}

	/** A redirect is answered with its 3xx code. */
	public function test_redirect_is_answered(): void {
		$response = new \WP_REST_Response( null, 302 );
		CallListener::start_rest( null, null, $this->request() );
		CallListener::finish_rest( $response, null, $this->request() );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Answered (302)', DeliveryTable::result_label( $rows[0] ) );
	}

	/**
	 * A request for the lab route.
	 *
	 * @param string $method Method.
	 */
	private function request( string $method = 'POST' ): \WP_REST_Request {
		return new \WP_REST_Request( $method, '/perfwhlog-lab/v1/answer' );
	}

	/** The query string, headers, cookie, body and address are never stored. */
	public function test_nothing_else_is_stored(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer HEADER-SECRET-VALUE';
		$_COOKIE['perfwhlog_cookie']   = 'COOKIE-SECRET-VALUE';
		$_SERVER['REMOTE_ADDR']        = '203.0.113.77';
		$_GET['key']                   = 'abc-query-secret';
		$request                       = $this->request();
		$request->set_body( 'BODY-SECRET-VALUE' );
		$request->set_query_params( array( 'key' => 'abc-query-secret' ) );
		CallListener::start_rest( null, null, $request );
		CallListener::finish_rest( new \WP_REST_Response( 'BODY-SECRET-VALUE', 200 ), null, $request );
		unset( $_GET['key'] );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( self::LAB_PATH, $rows[0]['path'] );
		$this->assertNull( $rows[0]['headers'] );
		$this->assertNull( $rows[0]['request_body'] );
		$this->assertNull( $rows[0]['response_body'] );
		$whole = wp_json_encode( $rows[0] );
		foreach ( array( 'abc-query-secret', 'HEADER-SECRET-VALUE', 'COOKIE-SECRET-VALUE', 'BODY-SECRET-VALUE', '203.0.113.77' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, (string) $whole );
		}
	}

	/** A path that is neither known nor added writes nothing; an owner-added one is logged. */
	public function test_only_watched_paths_are_logged(): void {
		$this->serve( '/wp/v2/types' );
		$this->assertCount( 0, $this->rows() );

		remove_filter( 'perfwhlog_known_paths', array( $this, 'lab_path' ) );
		$this->serve( '/perfwhlog-lab/v1/answer' );
		$this->assertCount( 0, $this->rows() );

		$this->assertTrue( KnownPaths::add( self::LAB_PATH ) );
		$this->serve( '/perfwhlog-lab/v1/answer' );
		$this->assertCount( 1, $this->rows() );
	}

	/** A request whose finishing hook never fires writes no row. */
	public function test_unfinished_request_writes_nothing(): void {
		CallListener::start_rest( null, null, $this->request() );
		$this->assertCount( 0, $this->rows() );
		// A later, unwatched request must not inherit the unfinished start.
		CallListener::start_rest( null, null, new \WP_REST_Request( 'GET', '/wp/v2/types' ) );
		CallListener::finish_rest( new \WP_REST_Response( null, 200 ), null, new \WP_REST_Request( 'GET', '/wp/v2/types' ) );
		$this->assertCount( 0, $this->rows() );
	}

	/** A 300-character path is stored as its first 255 characters (the row builder cuts it). */
	public function test_long_path_is_cut(): void {
		$long  = '/' . str_repeat( 'a', 299 );
		$write = new \ReflectionMethod( CallListener::class, 'write' );
		$write->setAccessible( true );
		$write->invoke( null, 'POST', $long, 200, microtime( true ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( substr( $long, 0, 255 ), $rows[0]['path'] );
	}

	/** A `wc-api` call is stored as `/wc-api/<name>/`, with the last code set. */
	public function test_wc_api_call_is_stored_at_shutdown(): void {
		remove_action( 'shutdown', array( CallListener::class, 'finish_wc_api' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		CallListener::start_wc_api( 'wc_gateway_paypal' );
		status_header( 200 );
		status_header( 500 );
		CallListener::finish_wc_api();
		remove_filter( 'status_header', array( CallListener::class, 'note_status' ), 9999 );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/wc-api/wc_gateway_paypal/', $rows[0]['path'] );
		$this->assertSame( 'POST', $rows[0]['method'] );
		$this->assertSame( 500, (int) $rows[0]['code'] );
	}
}
