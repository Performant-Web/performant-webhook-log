<?php
/**
 * Maps a failed or disabled delivery to its cause, fix and "Learn more" link (SPEC F1, F3, §9 component 7).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Diagnosis;

use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Pure: no hooks, no queries, no WooCommerce call. The first class that matches wins, so the order of
 * the checks below is the order of the table in issue #25.
 */
final class CauseMap {

	/** One constant holds the guide address, so one change moves every "Learn more" link (design-guidance 14). */
	public const GUIDES = 'https://performantweb.com/guides/webhook-log/';

	/** Response codes that have a class of their own; any other 4xx is client_other, any other 5xx is server. */
	private const CODE_KEYS = array(
		401 => 'auth',
		403 => 'auth',
		404 => 'gone',
		410 => 'gone',
		405 => 'method',
		400 => 'rejected',
		422 => 'rejected',
		413 => 'too_large',
		408 => 'busy',
		429 => 'busy',
	);

	/** Error text (lower case, regex) => class, checked only when the row has no response code. */
	private const ERROR_KEYS = array(
		'timeout'    => '/curl error 28\b|timed out/',
		'dns'        => '/curl error 6\b|could not resolve host/',
		'connect'    => '/curl error 7\b|failed to connect|connection refused/',
		'tls'        => '/ssl|certificate|curl error (35|51|60)\b/',
		'unsafe_url' => '/a valid url was not provided/',
	);

	/**
	 * The cause, the fix and the link for a row; null when the delivery went through.
	 *
	 * @param array<string, mixed> $row A stored delivery row: uses `result`, `code` and `error`.
	 * @return array{key: string, cause: string, fix: string, url: string}|null
	 */
	public static function for_row( array $row ): ?array {
		$result = isset( $row['result'] ) ? (int) $row['result'] : 0;
		if ( DeliveryTable::RESULT_DELIVERED === $result ) {
			return null;
		}

		$key   = self::key_for( $result, $row );
		$texts = self::texts() + self::incoming_texts();

		return array(
			'key'   => $key,
			'cause' => $texts[ $key ][0],
			'fix'   => $texts[ $key ][1],
			'url'   => self::GUIDES . $key . '/',
		);
	}

	/**
	 * The class of a non-delivered row.
	 *
	 * @param int                  $result The `result` column; 0 when the row has none.
	 * @param array<string, mixed> $row    The stored row.
	 */
	private static function key_for( int $result, array $row ): string {
		if ( DeliveryTable::RESULT_DISABLED === $result ) {
			return 'disabled';
		}
		if ( 0 === $result ) {
			return 'unknown';
		}

		$code = (int) ( $row['code'] ?? 0 );
		if ( DeliveryTable::DIRECTION_INCOMING === (int) ( $row['direction'] ?? DeliveryTable::DIRECTION_OUTGOING ) ) {
			return self::key_for_incoming( $code );
		}
		if ( 0 === $code ) {
			return self::key_for_error( strtolower( (string) ( $row['error'] ?? '' ) ) );
		}

		return self::key_for_code( $code );
	}

	/**
	 * The class of a failed incoming row: this site sent the code, so the cause and fix are about this site.
	 *
	 * @param int $code The response code this site sent; 0 for none.
	 */
	private static function key_for_incoming( int $code ): string {
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return 'in_auth';
		}
		if ( 404 === $code || 410 === $code ) {
			return 'in_not_found';
		}
		if ( $code >= 400 && $code <= 499 ) {
			return 'in_client';
		}
		if ( $code >= 500 && $code <= 599 ) {
			return 'in_server';
		}

		return 'in_no_code';
	}

	/**
	 * The class of a row that has a response code.
	 *
	 * @param int $code The HTTP status the receiver answered with.
	 */
	private static function key_for_code( int $code ): string {
		if ( isset( self::CODE_KEYS[ $code ] ) ) {
			return self::CODE_KEYS[ $code ];
		}
		if ( $code >= 303 && $code <= 399 ) {
			return 'redirect';
		}
		if ( $code >= 400 && $code <= 499 ) {
			return 'client_other';
		}
		if ( $code >= 500 && $code <= 599 ) {
			return 'server';
		}

		return 'unknown';
	}

	/**
	 * The class of a row with no response code, from the error text WooCommerce stored.
	 *
	 * @param string $error The error text, lower case.
	 */
	private static function key_for_error( string $error ): string {
		foreach ( self::ERROR_KEYS as $key => $pattern ) {
			if ( 1 === preg_match( $pattern, $error ) ) {
				return (string) $key;
			}
		}

		return 'no_answer';
	}

	/**
	 * Plain-words cause and fix per class (design-guidance 15). Every string is translatable.
	 *
	 * @return array<string, array{string, string}>
	 */
	private static function texts(): array {
		return array(
			'disabled'     => array(
				__( 'WooCommerce switched this webhook off after too many failed deliveries in a row.', 'performant-webhook-log' ),
				__( 'Fix the receiver, then set the webhook to Active again in WooCommerce → Settings → Advanced → Webhooks.', 'performant-webhook-log' ),
			),
			'timeout'      => array(
				__( 'The receiver did not answer in time.', 'performant-webhook-log' ),
				__( 'Check that the receiving service is up and answers quickly; ask its provider whether it is slow or overloaded.', 'performant-webhook-log' ),
			),
			'dns'          => array(
				__( "The receiver's address could not be found.", 'performant-webhook-log' ),
				__( 'Check the delivery URL in the webhook for a typo, and that the domain still exists.', 'performant-webhook-log' ),
			),
			'connect'      => array(
				__( "The receiver's server refused the connection.", 'performant-webhook-log' ),
				__( 'Check that the receiving service is running and that its firewall accepts your site.', 'performant-webhook-log' ),
			),
			'tls'          => array(
				__( 'The secure connection to the receiver failed.', 'performant-webhook-log' ),
				__( "Check the receiver's HTTPS certificate is valid and not expired.", 'performant-webhook-log' ),
			),
			'unsafe_url'   => array(
				__( 'WordPress refused the address, usually because it points to a private or local network.', 'performant-webhook-log' ),
				__( 'Use a public HTTPS address for the receiver.', 'performant-webhook-log' ),
			),
			'no_answer'    => array(
				__( 'The request did not get an answer. The error above is WooCommerce\'s own text.', 'performant-webhook-log' ),
				__( 'Check the receiver is reachable from your site; the error text says what failed.', 'performant-webhook-log' ),
			),
			'redirect'     => array(
				__( 'The receiver answered with a redirect WooCommerce does not count as delivered.', 'performant-webhook-log' ),
				__( 'Update the delivery URL to the final address.', 'performant-webhook-log' ),
			),
			'auth'         => array(
				__( 'The receiver refused the delivery as not allowed.', 'performant-webhook-log' ),
				__( "Check the receiver's settings: the secret or the access it expects from this webhook.", 'performant-webhook-log' ),
			),
			'gone'         => array(
				__( 'The address no longer exists at the receiver.', 'performant-webhook-log' ),
				__( 'Update the delivery URL, or delete the webhook if the receiver was removed.', 'performant-webhook-log' ),
			),
			'method'       => array(
				__( 'The receiver does not accept POST at this address.', 'performant-webhook-log' ),
				__( 'Check the delivery URL is the one the receiving service gives for webhooks.', 'performant-webhook-log' ),
			),
			'rejected'     => array(
				__( 'The receiver got the delivery but refused its content.', 'performant-webhook-log' ),
				__( "Check the receiver's own log for why it refused it.", 'performant-webhook-log' ),
			),
			'too_large'    => array(
				__( 'The delivery was too large for the receiver.', 'performant-webhook-log' ),
				__( "Raise the receiver's size limit or ask its provider.", 'performant-webhook-log' ),
			),
			'busy'         => array(
				__( 'The receiver was too busy or limits how often it can be called.', 'performant-webhook-log' ),
				__( "Wait and send again; if it keeps happening, ask the receiver's provider about its limits.", 'performant-webhook-log' ),
			),
			'client_other' => array(
				__( 'The receiver refused the delivery (code above).', 'performant-webhook-log' ),
				__( "Check the receiver's own log for this code.", 'performant-webhook-log' ),
			),
			'server'       => array(
				__( 'The receiver had an error of its own.', 'performant-webhook-log' ),
				__( "Check the receiver's own log or status page; the problem is on its side, not your store's.", 'performant-webhook-log' ),
			),
			'unknown'      => array(
				__( 'The receiver gave an answer WooCommerce does not count as delivered.', 'performant-webhook-log' ),
				__( "Check the receiver's own log for this code.", 'performant-webhook-log' ),
			),
		);
	}

	/**
	 * Plain-words cause and fix for incoming rows (SPEC F3). This site is the receiver here.
	 *
	 * @return array<string, array{string, string}>
	 */
	private static function incoming_texts(): array {
		return array(
			'in_auth'      => array(
				__( "This site refused the caller's credentials or signature.", 'performant-webhook-log' ),
				__( 'Check the key, secret or signature the sending service uses for this site.', 'performant-webhook-log' ),
			),
			'in_not_found' => array(
				__( 'The sending service called an address this site does not serve.', 'performant-webhook-log' ),
				__( 'Check the URL the sending service calls; it must be the listener address on this site.', 'performant-webhook-log' ),
			),
			'in_client'    => array(
				__( 'This site refused the request as sent.', 'performant-webhook-log' ),
				__( "Check what the sending service sends against the format it expects; this site's log shows the code.", 'performant-webhook-log' ),
			),
			'in_server'    => array(
				__( 'This site failed while handling the call.', 'performant-webhook-log' ),
				__( 'Look in WooCommerce → Status → Logs and the PHP error log at this time.', 'performant-webhook-log' ),
			),
			'in_no_code'   => array(
				__( 'This site did not answer the call.', 'performant-webhook-log' ),
				__( 'Check that this site is reachable and that the listener is active; the PHP error log may say why.', 'performant-webhook-log' ),
			),
		);
	}
}
