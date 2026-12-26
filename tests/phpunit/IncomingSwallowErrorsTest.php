<?php
/**
 * Must never 7 for incoming calls (SPEC §6, §12 `incoming-swallow-errors`): a failure to log never changes the response.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Incoming\CallListener;
use Performant\WebhookLog\Store\DeliveryTable;
use RuntimeException;

/**
 * Serves the lab route with the listener off (the baseline) and on with a failing store.
 */
class IncomingSwallowErrorsTest extends WebhookLabTestCase {

	/** Turn the lab route on and watch it. */
	public function set_up(): void {
		parent::set_up();
		perfwhlog_lab_incoming_on();
		add_filter(
			'perfwhlog_known_paths',
			static function ( $paths ) {
				$paths[] = '/wp-json/perfwhlog-lab/v1/answer';
				return $paths;
			}
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
	}

	/** Forget the server. */
	public function tear_down(): void {
		unset( $_GET['code'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		parent::tear_down();
	}

	/**
	 * What the caller gets.
	 *
	 * @param int $code Code asked for.
	 * @return array{status: int, headers: array<string,string>, body: string}
	 */
	private function serve( int $code ): array {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET['code']              = (string) $code;
		$seen                      = array();
		$observe                   = static function ( $result ) use ( &$seen ) {
			$seen = array(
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
			'status'  => (int) $seen['status'],
			'headers' => $seen['headers'],
			'body'    => $body,
		);
	}

	/** The response is identical without the plugin, with a throwing callback and with the table gone. */
	public function test_response_is_unchanged_when_logging_fails(): void {
		$this->expectOutputString( '' );
		$this->remove_listener();
		$baseline = array();
		foreach ( array( 200, 401, 500 ) as $code ) {
			$baseline[ $code ] = $this->serve( $code );
		}
		$this->add_listener();

		add_action(
			'perfwhlog_row_written',
			static function () {
				throw new RuntimeException( 'boom' );
			}
		);
		foreach ( $baseline as $code => $expected ) {
			$this->assertSame( $expected, $this->serve( $code ) );
		}
		remove_all_actions( 'perfwhlog_row_written' );

		add_filter(
			'query',
			static fn( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . DeliveryTable::name() . '`' ) ? 'INSERT INTO nonexistent_table_x VALUES (1)' : $sql
		);
		foreach ( $baseline as $code => $expected ) {
			$this->assertSame( $expected, $this->serve( $code ) );
		}
	}

	/** Take the listener's REST hooks off. */
	private function remove_listener(): void {
		remove_filter( 'rest_pre_dispatch', array( CallListener::class, 'start_rest' ), 10 );
		remove_filter( 'rest_post_dispatch', array( CallListener::class, 'finish_rest' ), 9999 );
	}

	/** Put the listener's REST hooks back. */
	private function add_listener(): void {
		add_filter( 'rest_pre_dispatch', array( CallListener::class, 'start_rest' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( CallListener::class, 'finish_rest' ), 9999, 3 );
	}
}
