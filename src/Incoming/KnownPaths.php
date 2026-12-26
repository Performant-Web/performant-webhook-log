<?php
/**
 * The paths whose incoming calls are logged: WooCommerce's known ones and the owner's own.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Incoming;

use Performant\WebhookLog\Settings\Settings;
use WP_Error;

/**
 * Holds, cleans and checks paths (SPEC §9 component 17, F10, F12). Exact match only, no prefixes (§15.9).
 * Reads memory only: the owner's option is autoloaded, so the check costs no query.
 */
final class KnownPaths {

	/** Known paths, from SPEC §15.8. Never stored. */
	private const KNOWN = array(
		'/wp-json/wc/v3/paypal-webhooks',
		'/wc-api/wc_gateway_paypal/',
	);

	/** The path column is varchar(255) (SPEC §9). */
	private const MAX_LENGTH = 255;

	/** Most paths the owner can add. */
	private const MAX_PATHS = 20;

	/**
	 * Known paths plus any added through the `perfwhlog_known_paths` filter. The filter can only add.
	 *
	 * @return string[]
	 */
	public static function known(): array {
		$paths = self::KNOWN;
		/**
		 * Add paths to the known list. Invalid values are dropped.
		 *
		 * @param string[] $extra Paths to add; empty by default.
		 */
		/**
		 * Whatever a callback returned: each value is checked below.
		 *
		 * @var mixed $extra
		 */
		$extra = apply_filters( 'perfwhlog_known_paths', array() );
		foreach ( (array) $extra as $path ) {
			$clean = is_string( $path ) ? self::clean( $path ) : null;
			if ( is_string( $clean ) ) {
				$paths[] = $clean;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * The paths the owner added.
	 *
	 * @return string[]
	 */
	public static function owner(): array {
		return Settings::incoming_paths();
	}

	/**
	 * Whether a request's path is watched. Exact match, `/a` and `/a/` the same, no query.
	 *
	 * @param string $request_path The request's path (a full URL is accepted too).
	 */
	public static function is_watched( string $request_path ): bool {
		$request = self::for_matching( self::strip_home( $request_path ) );
		foreach ( array_merge( self::known(), self::owner() ) as $path ) {
			if ( self::for_matching( $path ) === $request ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Clean a path the owner typed (shape only; duplicates and the limit are checked by add()).
	 *
	 * @param string $input What was typed.
	 * @return string|WP_Error The path to store, or the refusal.
	 */
	public static function clean( string $input ) {
		$path = trim( $input );
		if ( '' === $path ) {
			return self::refuse( 'empty', __( 'Type a path, like /my-callback/.', 'performant-webhook-log' ) );
		}
		if ( str_contains( $path, '://' ) || str_starts_with( $path, '//' ) ) {
			return self::refuse( 'url', __( 'Type only the path, like /my-callback/, not the whole address.', 'performant-webhook-log' ) );
		}
		$path = substr( $path, 0, strcspn( $path, '?#' ) );
		if ( ! str_starts_with( $path, '/' ) ) {
			return self::refuse( 'url', __( 'The path must start with a slash, like /my-callback/.', 'performant-webhook-log' ) );
		}
		if ( in_array( '..', explode( '/', rawurldecode( $path ) ), true ) ) {
			return self::refuse( 'dots', __( 'A path cannot contain "..".', 'performant-webhook-log' ) );
		}
		$path = self::normalise( $path );
		if ( strlen( $path ) > self::MAX_LENGTH ) {
			return self::refuse( 'long', __( 'A path can be at most 255 characters.', 'performant-webhook-log' ) );
		}
		return $path;
	}

	/**
	 * Add a path to the owner's list. Nothing is saved on a refusal.
	 *
	 * @param string $input What was typed.
	 * @return true|WP_Error
	 */
	public static function add( string $input ) {
		$path = self::clean( $input );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$have = array_merge( self::known(), self::owner() );
		foreach ( $have as $existing ) {
			if ( self::for_matching( $existing ) === self::for_matching( $path ) ) {
				return self::refuse( 'duplicate', __( 'That path is already watched.', 'performant-webhook-log' ) );
			}
		}
		$owner = self::owner();
		if ( count( $owner ) >= self::MAX_PATHS ) {
			return self::refuse( 'limit', __( 'You can add at most 20 paths. Remove one first.', 'performant-webhook-log' ) );
		}
		$owner[] = $path;
		Settings::set_incoming_paths( $owner );
		return true;
	}

	/**
	 * Remove one of the owner's paths. Rows already written stay until retention.
	 *
	 * @param string $path The path as stored.
	 * @return bool Whether it was in the list.
	 */
	public static function remove( string $path ): bool {
		$owner = self::owner();
		$left  = array_values( array_diff( $owner, array( $path ) ) );
		if ( count( $left ) === count( $owner ) ) {
			return false;
		}
		Settings::set_incoming_paths( $left );
		return true;
	}

	/**
	 * Decode unreserved characters only and lower-case the hex of the rest.
	 *
	 * @param string $path A path without query.
	 */
	private static function normalise( string $path ): string {
		$path = preg_replace_callback(
			'/%([0-9A-Fa-f]{2})/',
			static function ( array $m ): string {
				$char = chr( (int) hexdec( $m[1] ) );
				return preg_match( '/^[A-Za-z0-9\-._~]$/', $char ) ? $char : '%' . strtolower( $m[1] );
			},
			$path
		);
		return (string) $path;
	}

	/**
	 * The form two paths are compared in: normalised, no query, no trailing slash.
	 *
	 * @param string $path A path.
	 */
	private static function for_matching( string $path ): string {
		$path = substr( $path, 0, strcspn( $path, '?#' ) );
		return rtrim( self::normalise( $path ), '/' );
	}

	/**
	 * Remove the scheme, host and the site's home path (a subfolder install).
	 *
	 * @param string $request_path A path or URL.
	 */
	private static function strip_home( string $request_path ): string {
		$path = str_contains( $request_path, '://' ) ? (string) wp_parse_url( $request_path, PHP_URL_PATH ) : $request_path;
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home && ( $path === $home || str_starts_with( $path, $home . '/' ) ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return $path;
	}

	/**
	 * Build a refusal.
	 *
	 * @param string $code    The code suffix.
	 * @param string $message One plain sentence.
	 */
	private static function refuse( string $code, string $message ): WP_Error {
		return new WP_Error( 'perfwhlog_path_' . $code, $message );
	}
}
