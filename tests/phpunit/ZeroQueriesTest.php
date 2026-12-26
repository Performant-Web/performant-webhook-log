<?php
/**
 * Must never 6 (SPEC §6, §10, §12): a front-end page and another admin page cost nothing from this plugin.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * In one process "+0 queries" is proven as "no query, option read or asset of ours". Whether the site with the
 * plugin active costs more than without needs two sites; the org Playwright spec `frontend-zero` does that.
 */
class ZeroQueriesTest extends WP_UnitTestCase {

	/**
	 * Option reads seen by the spies.
	 *
	 * @var string[]
	 */
	private array $reads = array();

	/**
	 * Every query run since the recording started.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	/** Spy on every option of ours and record queries. */
	public function set_up(): void {
		parent::set_up();
		$this->reads = array();
		add_filter( 'query', array( $this, 'record_query' ), 1, 1 );
		foreach ( $this->options() as $option ) {
			add_filter( "pre_option_$option", array( $this, 'spy' ), 1, 2 );
		}
	}

	/** Restore the query log setting. */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'record_query' ), 1 );
		foreach ( $this->options() as $option ) {
			remove_filter( "pre_option_$option", array( $this, 'spy' ), 1 );
		}
		parent::tear_down();
	}

	/**
	 * The options of SPEC §9's settings table.
	 *
	 * @return string[]
	 */
	private function options(): array {
		return array( Settings::BODIES, Settings::RETENTION, Settings::KEEP_DATA, Settings::DISMISSED, 'perfwhlog_db_version' );
	}

	/**
	 * Record a read and leave the value alone.
	 *
	 * @param mixed  $pre    Short-circuit value.
	 * @param string $option Option name.
	 * @return mixed
	 */
	public function spy( $pre, $option ) {
		$this->reads[] = $option;
		return $pre;
	}

	/**
	 * Record a query and leave it alone (every query passes the `query` filter).
	 *
	 * @param string $query The SQL.
	 * @return string
	 */
	public function record_query( $query ) {
		$this->queries[] = (string) $query;
		return $query;
	}

	/** Forget the queries so far. */
	private function start_recording(): void {
		$this->queries = array();
		$this->reads   = array();
	}

	/**
	 * The recorded queries that name our table or one of our options.
	 *
	 * @return string[]
	 */
	private function our_queries(): array {
		$ours = array();
		foreach ( $this->queries as $sql ) {
			if ( false !== stripos( $sql, DeliveryTable::name() ) || false !== stripos( $sql, 'perfwhlog_' ) ) {
				$ours[] = $sql;
			}
		}
		return $ours;
	}

	/** The asset handles of ours that are enqueued. */
	private function our_assets(): array {
		$handles = array();
		foreach ( array( wp_scripts(), wp_styles() ) as $assets ) {
			foreach ( array_merge( $assets->queue, array_keys( $assets->registered ) ) as $handle ) {
				if ( str_starts_with( $handle, 'perfwhlog' ) ) {
					$handles[] = $handle;
				}
			}
		}
		return $handles;
	}

	/** The positive controls: the recording sees a query, and the spy sees a read of one of the options. */
	public function test_the_recording_and_the_spy_work(): void {
		$this->start_recording();
		global $wpdb;
		$wpdb->get_var( 'SELECT 1 /* perfwhlog_control */' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		get_option( Settings::RETENTION );

		$this->assertNotEmpty( $this->our_queries() );
		$this->assertSame( array( Settings::RETENTION ), $this->reads );
	}

	/** A front-end request touches none of ours. */
	public function test_front_end_page_costs_nothing(): void {
		$this->start_recording();
		$this->go_to( home_url( '/' ) );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own hooks.
		do_action( 'wp' );
		do_action( 'template_redirect' );
		wp_enqueue_scripts();
		// phpcs:enable

		$this->assertSame( array(), $this->our_queries() );
		$this->assertSame( array(), $this->reads );
		$this->assertSame( array(), $this->our_assets() );
	}

	/**
	 * Another admin page touches none of ours. The upgrade check reads the autoloaded `perfwhlog_db_version` on
	 * every admin request by design (SPEC §9); it is served from memory, so no query names it.
	 */
	public function test_other_admin_page_costs_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		// An installed site has the version stored, and autoloaded: add it as activation does.
		add_option( 'perfwhlog_db_version', Installer::DB_VERSION );
		// WordPress's own update checks run on admin_init; nothing may leave the test.
		add_filter( 'pre_http_request', static fn() => perfwhlog_lab_response( 500, 'Test', '' ) );
		$this->start_recording();
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own hooks.
		// WordPress sends admin headers on admin_init, and a test run has output already: that notice is not ours.
		@do_action( 'admin_init' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		do_action( 'admin_enqueue_scripts', 'index.php' );
		// phpcs:enable

		$this->assertSame( array(), $this->our_queries() );
		$this->assertSame( array(), array_diff( $this->reads, array( 'perfwhlog_db_version' ) ) );
		$this->assertSame( array(), $this->our_assets() );
	}
}
