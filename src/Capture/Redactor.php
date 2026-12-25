<?php
/**
 * Keeps allow-listed headers and masks and cuts bodies (SPEC §6 Must never 1 and 3, F5, §9 component 4).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Capture;

/**
 * Pure: no storage and no decision on whether bodies are stored; its only hook is the
 * `perfwhlog_redact` filter, so a developer can add masking. Masking is best-effort.
 */
final class Redactor {

	/** Bytes a stored body may have before it is cut (SPEC §9, "each cut to 8 KB"). */
	public const BODY_CAP = 8192;

	/** Appended to a body that was cut (F5). */
	public const CUT_MARK = "\n(cut)";

	/** Bytes of a non-JSON body that are masked; the rest would be cut anyway, so it costs nothing. */
	private const TEXT_SCAN = 65536;

	/** Characters kept of a header value. */
	private const HEADER_VALUE_MAX = 200;

	/** Header names kept, lower-case => stored spelling (Must never 1). */
	private const HEADERS = array(
		'content-type'             => 'Content-Type',
		'x-wc-webhook-topic'       => 'X-WC-Webhook-Topic',
		'x-wc-webhook-event'       => 'X-WC-Webhook-Event',
		'x-wc-webhook-resource'    => 'X-WC-Webhook-Resource',
		'x-wc-webhook-id'          => 'X-WC-Webhook-ID',
		'x-wc-webhook-delivery-id' => 'X-WC-Webhook-Delivery-ID',
	);

	/** Keys whose value is hidden at any depth of a JSON body (rule d), lower-case. */
	private const HIDDEN_KEYS = array( 'password', 'secret', 'token', 'key', 'authorization', 'card', 'cvv' );

	/** Rules a–c, in order (SPEC §9). Patterns are ASCII-only, so they are safe on UTF-8 bytes. */
	private const RULES = array(
		'/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/' => '[email]',
		'/(?<![0-9])(?<![0-9][ \-])[0-9](?:[ \-]?[0-9]){12,18}(?![ \-]?[0-9])/' => '[number]',
		'/(?<![A-Za-z0-9._\-])[A-Za-z0-9._\-]{32,}+(?![A-Za-z0-9._\-])/' => '[token]',
	);

	/** Placeholders an earlier rule may leave; rule d keeps a string replaced entirely by one. */
	private const PLACEHOLDERS = array( '[email]', '[number]', '[token]' );

	/**
	 * The allow-listed request and response headers as JSON `{"request":{…},"response":{…}}`.
	 *
	 * @param array<string, mixed> $request_headers  Headers WooCommerce sent.
	 * @param iterable             $response_headers An array or a CaseInsensitiveDictionary.
	 * @phpstan-param iterable<string, mixed> $response_headers
	 * @return string
	 */
	public static function headers( array $request_headers, iterable $response_headers ): string {
		$json = wp_json_encode(
			array(
				'request'  => self::keep_headers( $request_headers ),
				'response' => self::keep_headers( $response_headers ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $json ) ? $json : '{"request":{},"response":{}}';
	}

	/**
	 * A body masked by rules a–d and the `perfwhlog_redact` filter, then cut to BODY_CAP.
	 *
	 * @param string $body      The request or response body.
	 * @param string $direction `request` or `response`.
	 * @param string $topic     The webhook topic, such as `order.created`.
	 * @return string
	 */
	public static function body( string $body, string $direction, string $topic ): string {
		if ( '' === $body ) {
			return '';
		}
		if ( ! mb_check_encoding( $body, 'UTF-8' ) ) {
			return sprintf( '[not text: %d bytes]', strlen( $body ) );
		}

		$masked = self::mask_body( $body );

		$filtered = apply_filters( 'perfwhlog_redact', $masked, $direction, $topic );
		if ( is_string( $filtered ) ) {
			$masked = $filtered;
		}

		if ( strlen( $masked ) > self::BODY_CAP ) {
			$masked = mb_strcut( $masked, 0, self::BODY_CAP, 'UTF-8' ) . self::CUT_MARK;
		}

		return $masked;
	}

	/**
	 * Masks a JSON object or array value by value, and any other body as text.
	 *
	 * @param string $body A non-empty UTF-8 body.
	 * @return string
	 */
	private static function mask_body( string $body ): string {
		$data = json_decode( $body, false );
		if ( is_object( $data ) || is_array( $data ) ) {
			$json = wp_json_encode( self::mask_value( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			// Store nothing rather than a body that may be unmasked.
			return is_string( $json ) ? $json : '';
		}

		return self::mask_text( mb_strcut( $body, 0, self::TEXT_SCAN, 'UTF-8' ) );
	}

	/**
	 * Applies rules a–d to a decoded JSON value, at any depth.
	 *
	 * @param mixed $value A value from json_decode().
	 * @return mixed
	 */
	private static function mask_value( $value ) {
		if ( is_string( $value ) ) {
			return self::mask_text( $value );
		}
		if ( ( is_int( $value ) || is_float( $value ) ) && self::is_long_number( $value ) ) {
			return '[number]';
		}
		if ( ! is_object( $value ) && ! is_array( $value ) ) {
			return $value;
		}

		$is_object = is_object( $value );
		$masked    = array();
		foreach ( (array) $value as $key => $item ) {
			$masked[ $key ] = self::mask_member( (string) $key, $item );
		}

		// Cast back so `{}` and `{"0":…}` stay objects when encoded.
		return $is_object ? (object) $masked : $masked;
	}

	/**
	 * Masks one member; a sensitive key hides its value unless rules a–c made it a placeholder (rule d).
	 *
	 * @param string $key  The member's key.
	 * @param mixed  $item The member's value.
	 * @return mixed
	 */
	private static function mask_member( string $key, $item ) {
		$masked = self::mask_value( $item );
		if ( ! in_array( strtolower( $key ), self::HIDDEN_KEYS, true ) ) {
			return $masked;
		}
		if ( is_string( $item ) && in_array( $masked, self::PLACEHOLDERS, true ) ) {
			return $masked;
		}
		return '[hidden]';
	}

	/**
	 * Whether a JSON number has 13 to 19 digits in its whole part, like a card number.
	 * The fraction is ignored so that a price such as 1234.56 is kept.
	 *
	 * @param int|float $number A number from json_decode().
	 * @return bool
	 */
	private static function is_long_number( $number ): bool {
		$whole  = is_int( $number ) ? (string) $number : sprintf( '%.0f', floor( abs( $number ) ) );
		$digits = strlen( ltrim( $whole, '-' ) );
		return $digits >= 13 && $digits <= 19;
	}

	/**
	 * Applies rules a–c to a text.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	private static function mask_text( string $text ): string {
		$masked = preg_replace( array_keys( self::RULES ), array_values( self::RULES ), $text );

		// If the regex engine fails, store nothing rather than a text that may hold a secret.
		return is_string( $masked ) ? $masked : '';
	}

	/**
	 * The allow-listed headers of one direction, with their stored spelling.
	 *
	 * @param iterable $headers Name => value (a string or a list of strings).
	 * @phpstan-param iterable<string, mixed> $headers
	 * @return object
	 */
	private static function keep_headers( iterable $headers ): object {
		$kept = array();
		foreach ( $headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( ! isset( self::HEADERS[ $lower ] ) ) {
				continue;
			}
			$values = array_filter( (array) $value, 'is_scalar' );
			$joined = implode( ', ', array_map( 'strval', $values ) );

			$kept[ self::HEADERS[ $lower ] ] = mb_substr( $joined, 0, self::HEADER_VALUE_MAX, 'UTF-8' );
		}

		// An object, so that no headers encode as `{}`, not `[]`.
		return (object) $kept;
	}
}
