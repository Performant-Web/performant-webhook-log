<?php
/**
 * Redactor keeps allow-listed headers and masks and cuts bodies (SPEC §6 Must never 1 and 3, F5, §9, §12).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Capture\Redactor;
use WP_UnitTestCase;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

/**
 * Covers Redactor::headers() and Redactor::body().
 */
class RedactorTest extends WP_UnitTestCase {

	/**
	 * Removes the filters a test added.
	 */
	public function tear_down() {
		remove_all_filters( 'perfwhlog_redact' );
		parent::tear_down();
	}

	/**
	 * Only the six allow-listed request names and the response Content-Type are kept (Must never 1).
	 */
	public function test_headers_keeps_only_allow_listed_names() {
		$request  = array(
			'content-type'             => 'application/json',
			'X-WC-WEBHOOK-TOPIC'       => 'order.created',
			'x-wc-webhook-event'       => 'created',
			'X-Wc-Webhook-Resource'    => 'order',
			'x-WC-webhook-id'          => '12',
			'X-WC-Webhook-Delivery-id' => 'abc-1',
			'X-WC-Webhook-Signature'   => 'c2lnbmF0dXJl',
			'X-WC-Webhook-Source'      => 'https://shop.example.com/',
			'Authorization'            => 'Bearer LAB-AUTH-MARKER',
		);
		$response = new CaseInsensitiveDictionary(
			array(
				'Content-Type' => 'text/plain',
				'Set-Cookie'   => array( 'a=1', 'b=2' ),
				'X-Lab-Token'  => 'secret-value',
			)
		);

		$json    = Redactor::headers( $request, $response );
		$decoded = json_decode( $json, true );

		$this->assertSame(
			array(
				'request'  => array(
					'Content-Type'             => 'application/json',
					'X-WC-Webhook-Topic'       => 'order.created',
					'X-WC-Webhook-Event'       => 'created',
					'X-WC-Webhook-Resource'    => 'order',
					'X-WC-Webhook-ID'          => '12',
					'X-WC-Webhook-Delivery-ID' => 'abc-1',
				),
				'response' => array( 'Content-Type' => 'text/plain' ),
			),
			$decoded
		);
		foreach ( array( 'Signature', 'Source', 'LAB-AUTH-MARKER', 'Set-Cookie', 'X-Lab-Token', 'secret-value' ) as $word ) {
			$this->assertStringNotContainsString( $word, $json );
		}
	}

	/**
	 * Both keys are always present; an array value is joined and a value is cut to 200 characters.
	 */
	public function test_headers_empty_objects_joined_and_cut_values() {
		$this->assertSame( '{"request":{},"response":{}}', Redactor::headers( array( 'Cookie' => 'a' ), array() ) );

		$decoded = json_decode(
			Redactor::headers(
				array( 'Content-Type' => str_repeat( 'é', 300 ) ),
				array( 'content-type' => array( 'text/html', 'charset=UTF-8' ) )
			),
			true
		);
		$this->assertSame( str_repeat( 'é', 200 ), $decoded['request']['Content-Type'] );
		$this->assertSame( 'text/html, charset=UTF-8', $decoded['response']['Content-Type'] );
	}

	/**
	 * An email, a token and a card number become placeholders; sensitive keys are hidden (F5).
	 */
	public function test_json_body_is_masked() {
		$token = str_repeat( 'aB3_-', 8 );
		$body  = wp_json_encode(
			array(
				'email'       => 'a@b.com',
				'ref'         => $token,
				'card'        => '4111111111111111',
				'cvv'         => 123,
				'Password'    => 'x',
				'key'         => array( 'a' => 1 ),
				'card_number' => 'abc',
				'nested'      => array(
					array(
						'secret' => array( 1, 2 ),
						'note'   => 'Mail me at jo.smith+x@example.co.uk now',
					),
				),
				'total'       => 1234.56,
				'long_id'     => 4111111111111111,
				'empty'       => new \stdClass(),
			)
		);

		$masked = json_decode( Redactor::body( $body, 'request', 'order.created' ), true );

		$this->assertSame( '[email]', $masked['email'] );
		$this->assertSame( '[token]', $masked['ref'] );
		$this->assertSame( '[number]', $masked['card'] );
		$this->assertSame( '[hidden]', $masked['cvv'] );
		$this->assertSame( '[hidden]', $masked['Password'] );
		$this->assertSame( '[hidden]', $masked['key'] );
		$this->assertSame( 'abc', $masked['card_number'] );
		$this->assertSame( '[hidden]', $masked['nested'][0]['secret'] );
		$this->assertSame( 'Mail me at [email] now', $masked['nested'][0]['note'] );
		$this->assertSame( 1234.56, $masked['total'] );
		$this->assertSame( '[number]', $masked['long_id'] );
		$this->assertStringContainsString( '"empty":{}', Redactor::body( $body, 'request', 'order.created' ) );
	}

	/**
	 * Digit runs with spaces or dashes are numbers; a 12- and a 20-digit run are not (F5).
	 */
	public function test_text_body_number_rule() {
		$this->assertSame( 'card [number] ok', Redactor::body( 'card 4111 1111 1111 1111 ok', 'request', 't' ) );
		$this->assertSame( 'card [number] ok', Redactor::body( 'card 4111-1111-1111-1111 ok', 'request', 't' ) );
		$this->assertSame( 'id 123456789012 ok', Redactor::body( 'id 123456789012 ok', 'request', 't' ) );
		$this->assertSame( 'id 12345678901234567890 ok', Redactor::body( 'id 12345678901234567890 ok', 'request', 't' ) );
	}

	/**
	 * A non-JSON text body gets rules a–c (§12).
	 */
	public function test_text_body_gets_rules_a_to_c() {
		$token = str_repeat( 'x', 40 );
		$this->assertSame(
			'<p>[email] paid with [number], key [token] today.</p>',
			Redactor::body( "<p>a@b.com paid with 4111111111111111, key {$token} today.</p>", 'response', 'order.created' )
		);
	}

	/**
	 * A body over the cap is cut to valid UTF-8 and marked; one under the cap is not (F5).
	 */
	public function test_body_is_cut_to_the_cap() {
		$big = Redactor::body( 'a' . str_repeat( 'é ', 10240 ), 'response', 't' );
		$this->assertLessThanOrEqual( Redactor::BODY_CAP + 6, strlen( $big ) );
		$this->assertStringEndsWith( Redactor::CUT_MARK, $big );
		$this->assertTrue( mb_check_encoding( $big, 'UTF-8' ) );

		$small = str_repeat( 'abc ', 2000 );
		$this->assertSame( $small, Redactor::body( $small, 'response', 't' ) );
	}

	/**
	 * A body that is not UTF-8 is described, and an empty body stays empty (§12).
	 */
	public function test_not_text_and_empty_bodies() {
		$this->assertSame( '[not text: 64 bytes]', Redactor::body( str_repeat( "\xFF\xFE", 32 ), 'response', 't' ) );
		$this->assertSame( '', Redactor::body( '', 'response', 't' ) );
	}

	/**
	 * The perfwhlog_redact filter adds masking; a non-string return is ignored.
	 */
	public function test_redact_filter() {
		$seen = array();
		add_filter(
			'perfwhlog_redact',
			static function ( $body, $direction, $topic ) use ( &$seen ) {
				$seen = array( $direction, $topic );
				return str_replace( 'Smith', '[name]', $body );
			},
			10,
			3
		);

		$this->assertSame( '{"name":"Jo [name]"}', Redactor::body( '{"name":"Jo Smith"}', 'response', 'order.updated' ) );
		$this->assertSame( array( 'response', 'order.updated' ), $seen );

		remove_all_filters( 'perfwhlog_redact' );
		add_filter( 'perfwhlog_redact', '__return_null' );
		$this->assertSame( 'mail [email]', Redactor::body( 'mail a@b.com', 'request', 't' ) );
	}
}
