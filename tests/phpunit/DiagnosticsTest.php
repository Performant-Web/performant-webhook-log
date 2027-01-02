<?php
/**
 * Copy diagnostics (CORE C8).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\Diagnostics;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Rest\Routes;
use Performant\WebhookLog\Store\DeliveryTable;
use WC_Webhook;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends WebhookLabTestCase {

	/**
	 * Calls made through the HTTP API.
	 *
	 * @var array<int,int>
	 */
	private array $http = array();

	/** A fresh REST server with our routes. */
	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's hook.
		$this->http = array();
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				$this->http[] = 1;
				return $pre;
			}
		);
	}

	/** Drop the server. */
	public function tear_down(): void {
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	/** Each heading is there. */
	public function test_headings(): void {
		$text = Diagnostics::text();
		foreach ( array( 'Environment', 'Settings', 'Active plugins and theme', 'Scheduling', 'Webhooks', 'Log', 'Last 20 rows', 'Problems detected' ) as $heading ) {
			$this->assertStringContainsString( "== $heading ==", $text );
		}
	}

	/** A disabled webhook is a problem with its fix. */
	public function test_disabled_webhook_is_listed(): void {
		$webhook = new WC_Webhook();
		$webhook->set_name( 'ERP orders' );
		$webhook->set_topic( 'order.created' );
		$webhook->set_delivery_url( 'https://erp.example.net/secret-path' );
		$webhook->set_status( 'disabled' );
		$webhook->set_user_id( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$webhook->save();

		$text = Diagnostics::text();
		$this->assertStringContainsString( 'disabled: 1', $text );
		$this->assertStringContainsString( 'WooCommerce switched off a webhook after failed deliveries', $text );
	}

	/** No clean-up event means a problem with its fix. */
	public function test_unscheduled_cleanup_is_a_problem(): void {
		wp_clear_scheduled_hook( Installer::CLEANUP );

		$this->assertStringContainsString( 'The nightly clean-up is not scheduled. Deactivate and activate the plugin.', Diagnostics::text() );
	}

	/**
	 * Without WooCommerce the problem is named. WooCommerce is always loaded in this suite,
	 * so the private problems() gets null directly, the value webhook_counts() returns without it.
	 */
	public function test_missing_woocommerce_is_a_problem(): void {
		$problems = perfwhlog_accessible( new \ReflectionMethod( Diagnostics::class, 'problems' ) )->invoke( null, null );

		$this->assertContains( 'WooCommerce is not active, so nothing is logged.', $problems );
	}

	/** Nothing identifying, no request made. */
	public function test_nothing_personal_and_no_http(): void {
		$admin_email = 'boss-admin@example.org';
		update_option( 'admin_email', $admin_email );
		DeliveryTable::insert(
			array(
				'webhook_id'   => 1,
				'webhook_name' => 'ERP orders',
				'topic'        => 'order.created',
				'resource_id'  => 5,
				'host'         => 'erp.example.net',
				'path'         => '/secret-path',
				'code'         => 500,
				'duration_ms'  => 12,
				'result'       => DeliveryTable::RESULT_FAILED,
				'request_body' => '{"email":"ann@example.com"}',
			)
		);
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'erp.example.net', $text );
		foreach ( array( '/secret-path', 'ERP orders', 'ann@example.com', $admin_email ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		preg_match_all( '/https?:\/\/[^\s\/]+(\/\S*)?/', $text, $urls );
		$this->assertSame( array(), array_filter( $urls[1] ), 'No URL has a path.' );
		$this->assertSame( array(), $this->http );
	}

	/** Site Health gets the section. */
	public function test_site_health_section(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's hook.
		$this->assertArrayHasKey( 'performant-webhook-log', $info );
		$this->assertNotEmpty( $info['performant-webhook-log']['fields'] );
	}

	/** Customers get 403, shop managers the text. */
	public function test_route_access(): void {
		$call = static function (): \WP_REST_Response {
			return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . Routes::NAMESPACE . '/diagnostics' ) );
		};
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( 403, $call()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$response = $call();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '== Environment ==', $response->get_data()['text'] );
	}

	/** Total rows is the whole table; incoming rows get their own line. */
	public function test_counts_incoming_rows(): void {
		Installer::install_site();
		DeliveryTable::insert( array( 'result' => 1 ) );
		DeliveryTable::insert( array( 'result' => 1 ) );
		DeliveryTable::insert( array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) );
		DeliveryTable::insert( array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) );

		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Total rows: 4', $text );
		$this->assertStringContainsString( 'Incoming rows: 2', $text );
	}

	public function test_incoming_paths_counted_but_not_printed(): void {
		update_option( 'perfwhlog_incoming_paths', array( '/private-one/', '/private-two/' ) );
		$text = Diagnostics::text();
		delete_option( 'perfwhlog_incoming_paths' );
		$this->assertMatchesRegularExpression( '/Incoming paths watched: \d+ known, 2 added/', $text );
		$this->assertStringNotContainsString( 'private-one', $text );
		$this->assertStringNotContainsString( 'private-two', $text );
	}

	/** The "Failed in the last 24 hours" line matches a direct count on the same rows, at the window's edge. */
	public function test_failed_24h_line_matches_a_direct_count_at_the_window_edge(): void {
		$rows = array(
			array( 23 * HOUR_IN_SECONDS + 59 * MINUTE_IN_SECONDS, DeliveryTable::RESULT_FAILED ),
			array( 24 * HOUR_IN_SECONDS + MINUTE_IN_SECONDS, DeliveryTable::RESULT_FAILED ),
			array( HOUR_IN_SECONDS, DeliveryTable::RESULT_DELIVERED ),
		);
		foreach ( $rows as [ $seconds_ago, $result ] ) {
			DeliveryTable::insert(
				array(
					'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - $seconds_ago ),
					'result'      => $result,
					'topic'       => 'order.created',
					'direction'   => DeliveryTable::DIRECTION_OUTGOING,
				)
			);
		}

		global $wpdb;
		$since  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$direct = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DeliveryTable::name() . ' WHERE result = %d AND created_gmt >= %s AND direction = %d', DeliveryTable::RESULT_FAILED, $since, DeliveryTable::DIRECTION_OUTGOING ) ); // phpcs:ignore WordPress.DB -- Test counts rows directly; the table name is ours.

		$this->assertSame( 1, $direct, 'only the failed row at 23h59m counts' );
		$this->assertStringContainsString( "Failed in the last 24 hours: $direct", Diagnostics::text() );
	}
}
