<?php
/**
 * SPEC §12 incoming-paths, logic half: Incoming\KnownPaths.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Incoming\KnownPaths;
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
}
