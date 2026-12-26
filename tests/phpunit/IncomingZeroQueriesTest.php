<?php
/**
 * Must never 6 for incoming calls (SPEC §6, §10, §12 `incoming-zero-queries`): a request to a path that is not
 * watched costs no query of ours. In one process this is proven as "no query names our table or options".
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Store\DeliveryTable;

/**
 * A REST request and a wc-api request to routes that are not watched.
 */
class IncomingZeroQueriesTest extends WebhookLabTestCase {

	/**
	 * Every query run since the recording started.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	/** Turn the lab route on with a fresh REST server. */
	public function set_up(): void {
		parent::set_up();
		perfwhlog_lab_incoming_on();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		rest_get_server();
		wp_cache_flush(); // The options are loaded from the database again, as on a new request.
		wp_load_alloptions();
		add_filter( 'query', array( $this, 'record' ), 1 );
	}

	/** Stop recording. */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'record' ), 1 );
		unset( $_GET['code'] );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress's own global.
		parent::tear_down();
	}

	/**
	 * Record a query and leave it alone.
	 *
	 * @param string $sql The SQL.
	 * @return string
	 */
	public function record( $sql ) {
		$this->queries[] = (string) $sql;
		return $sql;
	}

	/**
	 * The recorded queries that name our table or one of our options.
	 *
	 * @return string[]
	 */
	private function ours(): array {
		return array_values(
			array_filter(
				$this->queries,
				static fn( $sql ) => false !== stripos( $sql, DeliveryTable::name() ) || false !== stripos( $sql, 'perfwhlog_' )
			)
		);
	}

	/** A REST request to a route that is not watched runs none of our queries. */
	public function test_unwatched_rest_request_costs_nothing(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET['code']              = '200';
		$this->queries             = array();
		ob_start();
		rest_get_server()->serve_request( '/perfwhlog-lab/v1/answer' );
		ob_end_clean();
		$this->assertSame( array(), $this->ours() );
	}

	/** The positive control: the recording sees a query that names our table. */
	public function test_the_recording_works(): void {
		global $wpdb;
		$this->queries = array();
		$wpdb->get_var( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		$this->assertCount( 1, $this->ours() );
	}

	/** A wc-api request to a name that is not watched runs none of our queries and adds no hook. */
	public function test_unwatched_wc_api_request_costs_nothing(): void {
		$this->queries = array();
		do_action( 'woocommerce_api_request', 'perfwhlog_lab' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's hook.
		$this->assertSame( array(), $this->ours() );
		$this->assertFalse( has_filter( 'status_header', array( \Performant\WebhookLog\Incoming\CallListener::class, 'note_status' ) ) );
	}
}
