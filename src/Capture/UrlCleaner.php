<?php
/**
 * Reduces a delivery URL to scheme, host and path (SPEC §6 Must never 3, §9 component 3).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Capture;

/**
 * A query string, credentials or a fragment can carry a secret (`?key=abc`), so they are
 * dropped before anything is stored. Pure: no hooks, no storage, no WordPress state.
 */
final class UrlCleaner {

	/** Size of the `path` column (SPEC §9). */
	public const PATH_MAX = 255;

	/** An http(s) URL inside a text: runs until whitespace, a quote or an angle bracket. */
	private const URL_IN_TEXT = '#https?://[^\s"\'<>]*#i';

	/**
	 * Scheme, host (with its port) and path of a URL; three empty strings when it is not a usable http(s) URL.
	 *
	 * @param string $url A delivery URL.
	 * @return array{scheme: string, host: string, path: string}
	 */
	public static function clean( string $url ): array {
		$empty = array(
			'scheme' => '',
			'host'   => '',
			'path'   => '',
		);

		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return $empty;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return $empty;
		}

		$host = strtolower( $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}

		$path = empty( $parts['path'] ) ? '/' : $parts['path'];

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'path'   => mb_substr( $path, 0, self::PATH_MAX ),
		);
	}

	/**
	 * Replaces every http(s) URL in a text with its scheme, host and path, so an error
	 * message cannot store a query string or credentials.
	 *
	 * @param string $text Free text, such as WooCommerce's delivery error.
	 * @return string
	 */
	public static function clean_text( string $text ): string {
		$cleaned = preg_replace_callback(
			self::URL_IN_TEXT,
			static function ( array $matches ): string {
				$parts = self::clean( $matches[0] );
				if ( '' === $parts['host'] ) {
					// Unusable URL: keep only the scheme, which holds no secret.
					return strtolower( substr( $matches[0], 0, (int) strpos( $matches[0], '://' ) ) ) . '://';
				}
				return $parts['scheme'] . '://' . $parts['host'] . $parts['path'];
			},
			$text
		);

		// If the regex engine fails, store nothing rather than a text that may hold a secret.
		return is_string( $cleaned ) ? $cleaned : '';
	}
}
