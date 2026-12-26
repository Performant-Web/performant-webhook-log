<?php
/**
 * CauseMap gives a cause, a fix and a "Learn more" link for each failed or disabled delivery (SPEC F1, F3, §12 cause-map).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers CauseMap::for_row(): one class per row of the table in issue #25.
 */
class CauseMapTest extends WP_UnitTestCase {

	/**
	 * A failed row with a response code, or with an error text and no code.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function failures(): array {
		return array(
			'redirect 303'                => array( 'redirect', self::row( 303 ) ),
			'redirect 399'                => array( 'redirect', self::row( 399 ) ),
			'auth 401'                    => array( 'auth', self::row( 401 ) ),
			'auth 403'                    => array( 'auth', self::row( 403 ) ),
			'gone 404'                    => array( 'gone', self::row( 404 ) ),
			'gone 410'                    => array( 'gone', self::row( 410 ) ),
			'method 405'                  => array( 'method', self::row( 405 ) ),
			'rejected 400'                => array( 'rejected', self::row( 400 ) ),
			'rejected 422'                => array( 'rejected', self::row( 422 ) ),
			'too_large 413'               => array( 'too_large', self::row( 413 ) ),
			'busy 408'                    => array( 'busy', self::row( 408 ) ),
			'busy 429'                    => array( 'busy', self::row( 429 ) ),
			'client_other 418'            => array( 'client_other', self::row( 418 ) ),
			'server 500'                  => array( 'server', self::row( 500 ) ),
			'server 503'                  => array( 'server', self::row( 503 ) ),
			'unknown 199'                 => array( 'unknown', self::row( 199 ) ),
			'timeout (lab slow host)'     => array( 'timeout', self::row( null, 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received' ) ),
			'timeout (text only)'         => array( 'timeout', self::row( null, 'The request timed out.' ) ),
			'dns (lab nodns host)'        => array( 'dns', self::row( null, 'cURL error 6: Could not resolve host: nodns.lab.test' ) ),
			'connect (failed to connect)' => array( 'connect', self::row( null, 'cURL error 7: Failed to connect to 192.0.2.10 port 443' ) ),
			'connect (refused)'           => array( 'connect', self::row( null, 'Connection refused' ) ),
			'tls (certificate)'           => array( 'tls', self::row( null, 'cURL error 60: SSL certificate problem: unable to get local issuer certificate' ) ),
			'tls (cURL error 35)'         => array( 'tls', self::row( null, 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' ) ),
			'unsafe_url (WordPress)'      => array( 'unsafe_url', self::row( null, 'A valid URL was not provided.' ) ),
			'no_answer (unrelated text)'  => array( 'no_answer', self::row( null, 'Something else went wrong.' ) ),
			'no_answer (no error at all)' => array( 'no_answer', self::row( null ) ),
			'disabled webhook'            => array( 'disabled', self::row( 500, '', DeliveryTable::RESULT_DISABLED ) ),
			'row without a result'        => array( 'unknown', self::row( null, '', 0 ) ),
		);
	}

	/**
	 * A stored row for a failure: the result, the response code (null for none) and the error text.
	 *
	 * @param int|null $code   The response code, or null when the request got none.
	 * @param string   $error  The error text WooCommerce stored.
	 * @param int      $result The result column; a failure unless a test says otherwise.
	 * @return array<string, mixed>
	 */
	private static function row( ?int $code, string $error = '', int $result = DeliveryTable::RESULT_FAILED ): array {
		return array(
			'result' => $result,
			'code'   => $code,
			'error'  => $error,
		);
	}

	/**
	 * Each class returns its key, a non-empty cause and fix, and the guide link for that key.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $key The class the row belongs to.
	 * @param array<string, mixed> $row A stored delivery row.
	 */
	public function test_each_failure_has_a_cause_fix_and_link( string $key, array $row ): void {
		$entry = CauseMap::for_row( $row );

		$this->assertIsArray( $entry );
		$this->assertSame( $key, $entry['key'] );
		$this->assertNotSame( '', $entry['cause'] );
		$this->assertNotSame( '', $entry['fix'] );
		$this->assertSame( 'https://performantweb.com/guides/webhook-log/' . $key . '/', $entry['url'] );
	}

	/**
	 * Incoming rows (SPEC F3, F10): this site is the receiver, so the causes name this site.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function incoming_failures(): array {
		return array(
			'in_auth 401'      => array( 'in_auth', self::incoming( 401 ) ),
			'in_auth 403'      => array( 'in_auth', self::incoming( 403 ) ),
			'in_not_found 404' => array( 'in_not_found', self::incoming( 404 ) ),
			'in_not_found 410' => array( 'in_not_found', self::incoming( 410 ) ),
			'in_client 422'    => array( 'in_client', self::incoming( 422 ) ),
			'in_client 400'    => array( 'in_client', self::incoming( 400 ) ),
			'in_server 500'    => array( 'in_server', self::incoming( 500 ) ),
			'in_server 503'    => array( 'in_server', self::incoming( 503 ) ),
			'in_no_code'       => array( 'in_no_code', self::incoming( null ) ),
		);
	}

	/**
	 * A failed incoming row.
	 *
	 * @param int|null $code The response code this site sent, or null.
	 * @return array<string, mixed>
	 */
	private static function incoming( ?int $code ): array {
		return self::row( $code ) + array( 'direction' => DeliveryTable::DIRECTION_INCOMING );
	}

	/**
	 * Incoming keys have their own guide pages and plain-words texts.
	 *
	 * @dataProvider incoming_failures
	 *
	 * @param string               $key The class the row belongs to.
	 * @param array<string, mixed> $row A stored incoming row.
	 */
	public function test_each_incoming_failure_has_a_cause_fix_and_link( string $key, array $row ): void {
		$entry = CauseMap::for_row( $row );

		$this->assertIsArray( $entry );
		$this->assertSame( $key, $entry['key'] );
		$this->assertNotSame( '', $entry['cause'] );
		$this->assertNotSame( '', $entry['fix'] );
		$this->assertSame( 'https://performantweb.com/guides/webhook-log/' . $key . '/', $entry['url'] );
	}

	/**
	 * An answered incoming row has nothing to explain; an outgoing 500 keeps its v0.1 key.
	 */
	public function test_answered_incoming_returns_null_and_outgoing_keeps_its_key(): void {
		$this->assertNull( CauseMap::for_row( self::row( 302, '', DeliveryTable::RESULT_DELIVERED ) + array( 'direction' => DeliveryTable::DIRECTION_INCOMING ) ) );
		$this->assertSame( 'server', CauseMap::for_row( self::row( 500 ) + array( 'direction' => DeliveryTable::DIRECTION_OUTGOING ) )['key'] );
	}

	/**
	 * A delivered row has nothing to explain.
	 */
	public function test_a_delivered_row_returns_null(): void {
		$this->assertNull( CauseMap::for_row( self::row( 200, '', DeliveryTable::RESULT_DELIVERED ) ) );
	}

	/**
	 * The guide address is one constant, so one change moves every "Learn more" link.
	 */
	public function test_the_guide_base_is_one_constant(): void {
		$this->assertSame( 'https://performantweb.com/guides/webhook-log/', CauseMap::GUIDES );
	}
}
