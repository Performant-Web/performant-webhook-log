<?php
/**
 * Must never 4 (SPEC §6, §12): no HTTP request is made unless the resend route is called.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\DetailView;
use Performant\WebhookLog\Admin\ListScreen;
use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Capture\DisabledListener;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Plugin;
use Performant\WebhookLog\Rest\Routes;
use Performant\WebhookLog\Store\DeliveryTable;
use Performant\WebhookLog\Store\Retention;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Every request is recorded; the only ones are WooCommerce's own deliveries and the one resend.
 */
class NoOutsideCallsTest extends WebhookLabTestCase {

	/**
	 * Every URL asked for, in order.
	 *
	 * @var string[]
	 */
	private array $urls = array();

	/** A real table, a REST server, the capture listener, and the recorder. */
	public function set_up(): void {
		parent::set_up();
		wp_cache_flush();
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global.
		global $wpdb, $wp_rest_server;
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Installer::install_site();
		$wp_rest_server = new WP_REST_Server();
		// phpcs:enable
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own hook.
		add_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10, 5 );
		add_filter( 'pre_http_request', array( $this, 'record' ), 5, 3 );
		add_filter( 'pre_http_request', array( $this, 'answer_anything' ), 20, 1 );
	}

	/** Remove the recorder and the table. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'record' ), 5 );
		remove_filter( 'pre_http_request', array( $this, 'answer_anything' ), 20 );
		remove_action( 'woocommerce_webhook_delivery', array( DeliveryListener::class, 'on_delivery' ), 10 );
		global $wpdb, $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB
		wp_cache_flush();
		parent::tear_down();
	}

	/**
	 * Record the request.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function record( $pre, $args, $url ) {
		unset( $args );
		$this->urls[] = (string) $url;
		return $pre;
	}

	/**
	 * Answer a request nobody else did, so nothing leaves the machine.
	 *
	 * @param mixed $pre Short-circuit value.
	 * @return mixed
	 */
	public function answer_anything( $pre ) {
		return false === $pre ? perfwhlog_lab_response( 200, 'OK', '' ) : $pre;
	}

	/**
	 * Dispatch a REST request as a manager.
	 *
	 * @param string $method Method.
	 * @param string $route  Route after the namespace.
	 * @return int The status.
	 */
	private function rest( string $method, string $route ): int {
		$request = new WP_REST_Request( $method, '/' . Routes::NAMESPACE . $route );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		return rest_get_server()->dispatch( $request )->get_status();
	}

	/** A watched incoming call is logged and makes no HTTP request. */
	public function test_a_watched_incoming_call_makes_no_request(): void {
		perfwhlog_lab_incoming_on();
		add_filter(
			'perfwhlog_known_paths',
			static function ( $paths ) {
				$paths[] = '/wp-json/perfwhlog-lab/v1/answer';
				return $paths;
			}
		);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global.
		$GLOBALS['wp_rest_server'] = null;
		ob_start();
		rest_get_server()->serve_request( '/perfwhlog-lab/v1/answer' );
		ob_end_clean();
		$this->assertSame( 1, DeliveryTable::count_incoming() );
		$this->assertSame( array(), $this->urls );
	}

	/** Everything except the resend adds no request; the resend adds exactly one, to the webhook's URL. */
	public function test_only_the_resend_makes_a_request(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		Installer::activate( false );
		Plugin::boot();

		$webhook    = perfwhlog_lab_webhook( 'order.updated', 'https://ok.lab.test/hook' );
		$order      = wc_create_order();
		$deliveries = 0;
		foreach ( array( 1, 2 ) as $unused ) {
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
			++$deliveries;
		}
		$id    = (int) DeliveryTable::query( array() )['rows'][0]['id'];
		$other = (int) DeliveryTable::query( array() )['rows'][1]['id'];

		DisabledListener::on_disabled( $webhook->get_id() );
		Retention::run( 20.0, true );
		$this->assertSame( 200, $this->rest( 'GET', '/deliveries' ) );
		$this->assertSame( 200, $this->rest( 'GET', "/deliveries/$id" ) );
		$this->assertSame( 200, $this->rest( 'DELETE', "/deliveries/$other" ) );
		$this->assertSame( 200, $this->rest( 'DELETE', '/bodies' ) );
		ob_start();
		ListScreen::render( true );
		DetailView::render( $id );
		ob_end_clean();
		Installer::deactivate( false );
		$this->assertCount( $deliveries, $this->urls, 'Only WooCommerce\'s own deliveries.' );

		delete_transient( 'perfwhlog_resend_' . $id );
		$this->urls = array();
		$this->assertSame( 200, $this->rest( 'POST', "/deliveries/$id/resend" ) );
		$this->assertSame( array( 'https://ok.lab.test/hook' ), $this->urls );

		$this->urls = array();
		update_option( 'perfwhlog_keep_data', '' );
		Installer::uninstall();
		$this->assertSame( array(), $this->urls );
	}
}
