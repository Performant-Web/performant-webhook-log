<?php
/**
 * SPEC §12 incoming-paths, logic half: Incoming\KnownPaths.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\SettingsTab;
use Performant\WebhookLog\Incoming\KnownPaths;
use WPDieException;
use WP_UnitTestCase;

/**
 * Covers KnownPaths.
 */
class IncomingPathsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfwhlog_incoming_paths' );
		wp_cache_flush();
	}

	public function test_add_stores_the_cleaned_path(): void {
		$this->assertTrue( KnownPaths::add( ' /my-callback/ ' ) );
		$this->assertTrue( KnownPaths::add( '/other/?a=1#x' ) );
		$this->assertSame( array( '/my-callback/', '/other/' ), get_option( 'perfwhlog_incoming_paths' ) );
	}

	/**
	 * Each refusal has its own code and saves nothing.
	 *
	 * @dataProvider refusals
	 *
	 * @param string $input The input.
	 * @param string $code  The expected error code.
	 */
	public function test_refusals_leave_the_option_unchanged( string $input, string $code ): void {
		KnownPaths::add( '/added/' );
		$result = KnownPaths::add( $input );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( '/added/' ), get_option( 'perfwhlog_incoming_paths' ) );
	}

	/**
	 * Inputs and the code each is refused with.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function refusals(): array {
		return array(
			'url'             => array( 'https://example.test/x', 'perfwhlog_path_url' ),
			'dots'            => array( '/a/../b', 'perfwhlog_path_dots' ),
			'encoded dots'    => array( '/a/%2e%2e/b', 'perfwhlog_path_dots' ),
			'empty'           => array( '', 'perfwhlog_path_empty' ),
			'long'            => array( '/' . str_repeat( 'a', 255 ), 'perfwhlog_path_long' ),
			'duplicate added' => array( '/added', 'perfwhlog_path_duplicate' ),
			'duplicate known' => array( '/wc-api/wc_gateway_paypal/', 'perfwhlog_path_duplicate' ),
		);
	}

	public function test_a_21st_path_is_refused(): void {
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->assertTrue( KnownPaths::add( "/p{$i}/" ) );
		}
		$result = KnownPaths::add( '/p21/' );
		$this->assertSame( 'perfwhlog_path_limit', $result->get_error_code() );
		$this->assertCount( 20, get_option( 'perfwhlog_incoming_paths' ) );
	}

	public function test_is_watched(): void {
		foreach ( KnownPaths::known() as $path ) {
			$this->assertTrue( KnownPaths::is_watched( $path ), $path );
		}
		KnownPaths::add( '/my-callback/' );
		$this->assertTrue( KnownPaths::is_watched( '/my-callback/' ) );
		$this->assertTrue( KnownPaths::is_watched( '/my-callback' ) );
		$this->assertTrue( KnownPaths::is_watched( '/my-callback/?x=1' ) );
		$this->assertFalse( KnownPaths::is_watched( '/shop/' ) );
		$this->assertFalse( KnownPaths::is_watched( '/my-callback/x' ) );
	}

	public function test_is_watched_on_a_subfolder_site(): void {
		update_option( 'home', 'https://example.test/blog' );
		KnownPaths::add( '/my-callback/' );
		$this->assertTrue( KnownPaths::is_watched( '/blog/my-callback/' ) );
		$this->assertTrue( KnownPaths::is_watched( 'https://example.test/blog/my-callback/' ) );
		$this->assertFalse( KnownPaths::is_watched( '/blog/shop/' ) );
	}

	public function test_the_filter_only_adds_valid_paths(): void {
		add_filter(
			'perfwhlog_known_paths',
			static fn() => array( '/from-filter/', 'https://evil.test/', 5 )
		);
		$this->assertTrue( KnownPaths::is_watched( '/from-filter/' ) );
		$this->assertNotContains( 'https://evil.test/', KnownPaths::known() );
		$this->assertCount( 3, KnownPaths::known() );
	}

	public function test_remove(): void {
		KnownPaths::add( '/a/' );
		$this->assertTrue( KnownPaths::remove( '/a/' ) );
		$this->assertFalse( KnownPaths::remove( '/a/' ) );
		$this->assertFalse( KnownPaths::is_watched( '/a/' ) );
	}

	public function test_is_watched_runs_no_queries(): void {
		global $wpdb;
		KnownPaths::add( '/a/' );
		KnownPaths::is_watched( '/a/' );
		$before = $wpdb->num_queries;
		KnownPaths::is_watched( '/a/' );
		KnownPaths::is_watched( '/nope/' );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * Post to a handler as the given user.
	 *
	 * @param string $action The nonce action.
	 * @param string $path   The posted path.
	 * @param bool   $nonce  Whether to send a valid nonce.
	 */
	private function post( string $action, string $path, bool $nonce = true ): void {
		$fields = array( 'path' => $path );
		if ( $nonce ) {
			$fields['_wpnonce'] = wp_create_nonce( $action );
		}
		$_POST    = $fields;
		$_REQUEST = $fields;
		if ( SettingsTab::ADD_ACTION === $action ) {
			SettingsTab::handle_add_path( false );
		} else {
			SettingsTab::handle_remove_path( false );
		}
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		delete_transient( 'perfwhlog_path_flash_' . get_current_user_id() );
	}

	public function test_handler_adds_a_valid_path(): void {
		$this->as_role( 'administrator' );
		$this->post( SettingsTab::ADD_ACTION, '/my-callback/' );
		$this->assertSame( array( '/my-callback/' ), KnownPaths::owner() );
		$this->assertFalse( get_transient( 'perfwhlog_path_flash_' . get_current_user_id() ) );
	}

	/**
	 * The handler refuses, saves nothing and flashes the reason.
	 *
	 * @dataProvider handler_refusals
	 *
	 * @param string $input The typed value.
	 */
	public function test_handler_refusals_store_nothing_and_flash_the_reason( string $input ): void {
		$this->as_role( 'administrator' );
		for ( $i = 1; $i <= 19; $i++ ) {
			KnownPaths::add( "/p$i/" );
		}
		KnownPaths::add( '/dup/' );
		$before = KnownPaths::owner();
		$this->post( SettingsTab::ADD_ACTION, $input );
		$this->assertSame( $before, KnownPaths::owner() );
		$flash = get_transient( 'perfwhlog_path_flash_' . get_current_user_id() );
		$this->assertNotEmpty( $flash['error'] );
		$this->assertSame( $input, $flash['value'] );
	}

	/**
	 * Inputs the handler refuses.
	 *
	 * @return array<string,array<int,string>>
	 */
	public function handler_refusals(): array {
		return array(
			'url'       => array( 'https://x.test/a/' ),
			'dots'      => array( '/a/../b/' ),
			'empty'     => array( '' ),
			'duplicate' => array( '/dup/' ),
			'21st'      => array( '/p21/' ),
		);
	}

	public function test_handler_refuses_without_nonce_or_capability(): void {
		$this->as_role( 'shop_manager' );
		try {
			$this->post( SettingsTab::ADD_ACTION, '/x/', false );
			$this->fail( 'Expected a refusal.' );
		} catch ( \Exception $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}
		$this->as_role( 'customer' );
		try {
			$this->post( SettingsTab::ADD_ACTION, '/x/' );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}
		$this->assertSame( array(), KnownPaths::owner() );
	}

	public function test_remove_handler_removes_only_the_named_path(): void {
		$this->as_role( 'administrator' );
		KnownPaths::add( '/a/' );
		KnownPaths::add( '/b/' );
		$this->post( SettingsTab::REMOVE_ACTION, '/a/' );
		$this->assertSame( array( '/b/' ), KnownPaths::owner() );
	}
}
