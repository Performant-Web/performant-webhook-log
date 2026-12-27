<?php
/**
 * SPEC §15.7: the hooks that read a watched request's response code and time without changing the response.
 * Nothing here is the listener (that is v0.2 F10); the probe is a callback that only reads.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Automattic\WooCommerce\Internal\Utilities\LegacyRestApiStub;
use RuntimeException;
use Throwable;

/**
 * Chosen hooks: REST `rest_pre_dispatch` (start) and `rest_post_dispatch` (code, last); wc-api
 * `woocommerce_api_request` (start) and the last `status_header` call, read at `shutdown`.
 */
class IncomingHookProbeTest extends WebhookLabTestCase {

	/**
	 * What the probe saw: start time (float), code (int|null).
	 *
	 * @var array<string, mixed>
	 */
	private array $seen = array();

	/**
	 * The last code and headers the caller would get, seen by the test's own observer (not the probe).
	 *
	 * @var array<string, mixed>
	 */
	private array $observed = array();

	/** Turn the lab's route and callback on, with a fresh REST server. */
	public function set_up(): void {
		parent::set_up();
		perfwhlog_lab_incoming_on();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		rest_get_server();
		$this->seen     = array();
		$this->observed = array();
		unset( $GLOBALS['perfwhlog_lab_wc_api_throw'] );
	}

	/** Forget the lab's server and switches. */
	public function tear_down(): void {
		unset( $GLOBALS['perfwhlog_lab_wc_api_throw'], $_GET['code'], $_GET['wc-api'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		parent::tear_down();
	}

	/**
	 * The REST routes and the codes the issue names.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function rest_codes(): array {
		return array(
			'200' => array( 200 ),
			'401' => array( 401 ),
			'500' => array( 500 ),
		);
	}

	/**
	 * Serve the lab route as WordPress does and return what the caller gets.
	 *
	 * @param int $code Code the route is asked to answer with.
	 * @return array{status: int, body: string, headers: array<string, string>}
	 */
	private function serve_route( int $code ): array {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET['code']              = (string) $code;
		$observe                   = function ( $result ) {
			$this->observed = array(
				'status'  => $result->get_status(),
				'headers' => $result->get_headers(),
			);
			return $result;
		};
		add_filter( 'rest_post_dispatch', $observe, 10000 );
		ob_start();
		rest_get_server()->serve_request( '/perfwhlog-lab/v1/answer' );
		$body = (string) ob_get_clean();
		remove_filter( 'rest_post_dispatch', $observe, 10000 );
		return array(
			'status'  => (int) $this->observed['status'],
			'body'    => $body,
			'headers' => $this->observed['headers'],
		);
	}

	/**
	 * Attach the read-only probe to the REST hooks, wrapped as the listener will be.
	 *
	 * @param bool $fails Whether the probe throws after reading.
	 */
	private function attach_rest_probe( bool $fails ): void {
		add_filter(
			'rest_pre_dispatch',
			function ( $result ) use ( $fails ) {
				try {
					$this->seen['start'] = microtime( true );
					if ( $fails ) {
						throw new RuntimeException( 'probe failure' );
					}
				} catch ( Throwable $e ) {
					unset( $e );
				}
				return $result;
			},
			10,
			1
		);
		add_filter(
			'rest_post_dispatch',
			function ( $result ) use ( $fails ) {
				try {
					$this->seen['code'] = $result->get_status();
					if ( $fails ) {
						throw new RuntimeException( 'probe failure' );
					}
				} catch ( Throwable $e ) {
					unset( $e );
				}
				return $result;
			},
			9999,
			1
		);
	}

	/**
	 * A route's response is the same with and without the probe, and the probe saw the caller's code.
	 *
	 * @dataProvider rest_codes
	 * @param int $code Code asked for.
	 */
	public function test_rest_response_is_unchanged_by_the_probe( int $code ): void {
		$without = $this->serve_route( $code );
		$this->assertSame( $code, $without['status'] );

		$before = microtime( true );
		$this->attach_rest_probe( false );
		$with = $this->serve_route( $code );

		$this->assertSame( $without, $with );
		$this->assertSame( $code, $this->seen['code'], 'the probe sees the code the caller gets' );
		$this->assertGreaterThanOrEqual( $before, $this->seen['start'] );
		$this->assertLessThanOrEqual( microtime( true ), $this->seen['start'] );
	}

	/**
	 * A probe that throws changes nothing (Must never 7).
	 *
	 * @dataProvider rest_codes
	 * @param int $code Code asked for.
	 */
	public function test_rest_response_is_unchanged_when_the_probe_throws( int $code ): void {
		$without = $this->serve_route( $code );
		$this->attach_rest_probe( true );
		$this->assertSame( $without, $this->serve_route( $code ) );
		$this->assertSame( $code, $this->seen['code'] );
	}

	/**
	 * Run WooCommerce's wc-api handling for the lab callback and return what the caller gets.
	 *
	 * @param int  $code     Code asked for (200 or 500).
	 * @param bool $pretty   True for `/wc-api/<name>/` (a query var), false for `?wc-api=<name>`.
	 * @return array{status: int, body: string}
	 */
	private function run_wc_api( int $code, bool $pretty ): array {
		global $wp;
		// Fail, never skip: the plugin's WooCommerce floor (11.2) has this class, so its absence is a broken setup.
		$this->assertTrue( class_exists( LegacyRestApiStub::class ), 'WooCommerce has no wc-api handler class.' );
		$GLOBALS['perfwhlog_lab_wc_api_throw'] = true; // Stands in for the handler's die().
		$_GET['code']                          = (string) $code;
		unset( $_GET['wc-api'], $wp->query_vars['wc-api'] );
		if ( $pretty ) {
			$wp->query_vars['wc-api'] = 'perfwhlog_lab';
		} else {
			$_GET['wc-api'] = 'perfwhlog_lab';
		}
		$last    = 0;
		$observe = static function ( $header, $status ) use ( &$last ) {
			$last = (int) $status;
			return $header;
		};
		add_filter( 'status_header', $observe, 10000, 2 );
		$level = ob_get_level();
		try {
			LegacyRestApiStub::parse_legacy_rest_api_request();
			$this->fail( 'The handler should have reached the lab callback.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'stands in for the die()', $e->getMessage() );
		}
		$body = '';
		while ( ob_get_level() > $level ) {
			$body .= (string) ob_get_clean();
		}
		remove_filter( 'status_header', $observe, 10000 );
		return array(
			'status' => $last,
			'body'   => $body,
		);
	}

	/**
	 * Attach the read-only probe to the wc-api hooks.
	 *
	 * @param bool $fails Whether the probe throws after reading.
	 */
	private function attach_wc_api_probe( bool $fails ): void {
		add_action(
			'woocommerce_api_request',
			function () use ( $fails ) {
				try {
					$this->seen['start'] = microtime( true );
					if ( $fails ) {
						throw new RuntimeException( 'probe failure' );
					}
				} catch ( Throwable $e ) {
					unset( $e );
				}
			}
		);
		add_filter(
			'status_header',
			function ( $header, $code ) use ( $fails ) {
				try {
					// The last call wins: read at `shutdown`, this is what the caller gets.
					$this->seen['code'] = (int) $code;
					if ( $fails ) {
						throw new RuntimeException( 'probe failure' );
					}
				} catch ( Throwable $e ) {
					unset( $e );
				}
				return $header;
			},
			9999,
			2
		);
	}

	/**
	 * The two ways to reach the lab callback, with the two codes the issue names.
	 *
	 * @return array<string, array{0: int, 1: bool}>
	 */
	public static function wc_api_cases(): array {
		return array(
			'200 by query'      => array( 200, false ),
			'500 by query'      => array( 500, false ),
			'200 by pretty URL' => array( 200, true ),
			'500 by pretty URL' => array( 500, true ),
		);
	}

	/**
	 * A wc-api callback's response is the same with and without the probe, and the probe saw the caller's code.
	 * Compares code and body only: headers sent by header() cannot be read under PHPUnit's CLI (SPEC §15.7).
	 *
	 * @dataProvider wc_api_cases
	 * @param int  $code   Code asked for.
	 * @param bool $pretty Which URL form.
	 */
	public function test_wc_api_response_is_unchanged_by_the_probe( int $code, bool $pretty ): void {
		$without = $this->run_wc_api( $code, $pretty );
		$this->assertSame( $code, $without['status'] );
		$this->assertSame( 'lab wc-api body ' . $code, $without['body'] );

		$before = microtime( true );
		$this->attach_wc_api_probe( false );
		$with = $this->run_wc_api( $code, $pretty );

		$this->assertSame( $without, $with );
		$this->assertSame( $code, $this->seen['code'] );
		$this->assertGreaterThanOrEqual( $before, $this->seen['start'] );
	}

	/**
	 * A wc-api probe that throws changes nothing.
	 *
	 * @dataProvider wc_api_cases
	 * @param int  $code   Code asked for.
	 * @param bool $pretty Which URL form.
	 */
	public function test_wc_api_response_is_unchanged_when_the_probe_throws( int $code, bool $pretty ): void {
		$without = $this->run_wc_api( $code, $pretty );
		$this->attach_wc_api_probe( true );
		$this->assertSame( $without, $this->run_wc_api( $code, $pretty ) );
		$this->assertSame( $code, $this->seen['code'] );
	}
}
