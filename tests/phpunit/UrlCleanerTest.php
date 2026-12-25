<?php
/**
 * UrlCleaner keeps only scheme, host and path of a delivery URL (SPEC §6 Must never 3, §12 url-cleaner).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\UrlCleaner;
use WP_UnitTestCase;

/**
 * Covers UrlCleaner::clean() and UrlCleaner::clean_text().
 */
class UrlCleanerTest extends WP_UnitTestCase {

	/**
	 * URLs, the host and path they reduce to, and words no part may contain.
	 *
	 * @return array<string, array{string, string, string, string, string[]}>
	 */
	public function urls(): array {
		return array(
			'query string (F1)'           => array( 'https://erp.example.com/hook?key=abc', 'https', 'erp.example.com', '/hook', array( 'key', 'abc' ) ),
			'credentials, port, fragment' => array( 'https://user:pass@ERP.example.com:8443/a/b?token=x#frag', 'https', 'erp.example.com:8443', '/a/b', array( 'user', 'pass', 'token', 'frag' ) ),
			'IPv4 with a port, no path'   => array( 'http://192.0.2.10:8080', 'http', '192.0.2.10:8080', '/', array() ),
			'IPv6'                        => array( 'https://[2001:db8::1]/x', 'https', '[2001:db8::1]', '/x', array() ),
			'IPv6 with a port'            => array( 'https://[2001:DB8::1]:8080/x', 'https', '[2001:db8::1]:8080', '/x', array() ),
			'upper-case scheme'           => array( 'HTTPS://erp.example.com/Hook', 'https', 'erp.example.com', '/Hook', array() ),
		);
	}

	/**
	 * Each part is as expected and holds none of the dropped words.
	 *
	 * @dataProvider urls
	 *
	 * @param string   $url       The delivery URL.
	 * @param string   $scheme    Expected scheme.
	 * @param string   $host      Expected host.
	 * @param string   $path      Expected path.
	 * @param string[] $forbidden Words no part may contain.
	 */
	public function test_clean_keeps_only_scheme_host_and_path( string $url, string $scheme, string $host, string $path, array $forbidden ) {
		$parts = UrlCleaner::clean( $url );

		$this->assertSame(
			array(
				'scheme' => $scheme,
				'host'   => $host,
				'path'   => $path,
			),
			$parts
		);
		foreach ( $forbidden as $word ) {
			foreach ( $parts as $part ) {
				$this->assertStringNotContainsString( $word, $part );
			}
		}
	}

	/**
	 * URLs that are not a usable delivery URL (§12 "a webhook with no delivery URL").
	 *
	 * @return array<string, array{string}>
	 */
	public function unusable_urls(): array {
		return array(
			'empty'          => array( '' ),
			'relative'       => array( '/relative' ),
			'scheme only'    => array( 'http://' ),
			'not http'       => array( 'ftp://example.com/x' ),
			'malformed port' => array( 'http://example.com:99999999/x' ),
		);
	}

	/**
	 * An unusable URL gives three empty strings and raises nothing.
	 *
	 * @dataProvider unusable_urls
	 *
	 * @param string $url The URL.
	 */
	public function test_unusable_url_gives_empty_strings_without_a_warning( string $url ) {
		$errors = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test proves no warning is raised.
		set_error_handler(
			static function ( int $errno, string $message ) use ( &$errors ): bool {
				$errors[] = $message;
				return true;
			}
		);
		try {
			$parts = UrlCleaner::clean( $url );
		} finally {
			restore_error_handler();
		}

		$this->assertSame(
			array(
				'scheme' => '',
				'host'   => '',
				'path'   => '',
			),
			$parts
		);
		$this->assertSame( array(), $errors );
	}

	public function test_long_path_is_cut_to_the_column_size() {
		$path  = '/' . str_repeat( 'é', 299 );
		$parts = UrlCleaner::clean( 'https://erp.example.com' . $path );

		$this->assertSame( 255, mb_strlen( $parts['path'] ) );
		$this->assertSame( mb_substr( $path, 0, 255 ), $parts['path'] );
	}

	public function test_clean_text_drops_query_strings_from_urls_in_a_text() {
		$this->assertSame(
			'Could not reach https://erp.example.com/hook now',
			UrlCleaner::clean_text( 'Could not reach https://erp.example.com/hook?key=abc now' )
		);
	}

	public function test_clean_text_drops_credentials_and_cleans_every_url() {
		$this->assertSame(
			'From http://a.example.com/x to https://b.example.com:8443/ failed.',
			UrlCleaner::clean_text( 'From http://u:p@a.example.com/x?s=1 to https://B.example.com:8443?t=2#f failed.' )
		);
	}

	public function test_clean_text_keeps_only_the_scheme_of_an_unparseable_url() {
		$this->assertSame(
			'Bad http:// here',
			UrlCleaner::clean_text( 'Bad HTTP://user:pass@host:99999999/x?key=abc here' )
		);
	}

	public function test_clean_text_without_a_url_is_unchanged() {
		$text = 'cURL error 28: Operation timed out after 5000 milliseconds';
		$this->assertSame( $text, UrlCleaner::clean_text( $text ) );
	}
}
