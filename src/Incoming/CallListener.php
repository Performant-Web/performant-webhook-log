<?php
/**
 * Logs each call to a watched path.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Incoming;

use Performant\WebhookLog\Store\DeliveryTable;
use Throwable;

/**
 * Reads the response code and the time of a request to a watched path and writes one row (SPEC F10, §9
 * component 18, §15.7). It only reads: every callback returns its input unchanged and swallows every error
 * (Must never 7), it makes no request (Must never 4) and it stores no query string, header, body, address or
 * user (Must never 1 to 3). On other requests the only work is `KnownPaths::is_watched()`, which runs no query.
 */
final class CallListener {

	/** The path column and the method column are this long (SPEC §9). */
	private const PATH_MAX   = 255;
	private const METHOD_MAX = 10;

	/**
	 * When the watched REST request started, or null.
	 *
	 * @var float|null
	 */
	private static ?float $rest_started = null;

	/**
	 * The path of the watched `wc-api` request, or null.
	 *
	 * @var string|null
	 */
	private static ?string $wc_api_path = null;

	/**
	 * When the watched `wc-api` request started.
	 *
	 * @var float
	 */
	private static float $wc_api_started = 0.0;

	/**
	 * The last code `status_header()` set during the watched `wc-api` request.
	 *
	 * @var int|null
	 */
	private static ?int $wc_api_code = null;

	/**
	 * Filter `rest_pre_dispatch`: note the start of a watched route. Returns its input unchanged.
	 *
	 * @param mixed $result  The short-circuit value.
	 * @param mixed $server  The REST server (unused).
	 * @param mixed $request The request.
	 * @return mixed
	 */
	public static function start_rest( $result = null, $server = null, $request = null ) {
		try {
			self::$rest_started = null;
			if ( $request instanceof \WP_REST_Request && KnownPaths::is_watched( '/' . rest_get_url_prefix() . $request->get_route() ) ) {
				self::$rest_started = microtime( true );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach the request.
			unset( $e );
		}
		return $result;
	}

	/**
	 * Filter `rest_post_dispatch`, late: the code is decided, write the row. Returns its input unchanged.
	 *
	 * @param mixed $response The response.
	 * @param mixed $server   The REST server (unused).
	 * @param mixed $request  The request.
	 * @return mixed
	 */
	public static function finish_rest( $response = null, $server = null, $request = null ) {
		if ( null === self::$rest_started ) {
			return $response;
		}
		try {
			$started            = self::$rest_started;
			self::$rest_started = null;
			if ( $request instanceof \WP_REST_Request && $response instanceof \WP_HTTP_Response ) {
				self::write( $request->get_method(), '/' . rest_get_url_prefix() . $request->get_route(), $response->get_status(), $started );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach the request.
			unset( $e );
		}
		return $response;
	}

	/**
	 * Action `woocommerce_api_request`: a `wc-api` callback is about to run. Watches it when its path is watched.
	 *
	 * @param mixed $name The callback name (lower case).
	 */
	public static function start_wc_api( $name = '' ): void {
		try {
			$path = '/wc-api/' . strtolower( (string) $name ) . '/';
			if ( ! KnownPaths::is_watched( $path ) ) {
				return;
			}
			self::$wc_api_path    = $path;
			self::$wc_api_started = microtime( true );
			self::$wc_api_code    = null;
			// The handler ends with die(), so no hook runs after the callback: `shutdown` still does.
			add_filter( 'status_header', array( self::class, 'note_status' ), 9999, 2 );
			add_action( 'shutdown', array( self::class, 'finish_wc_api' ), 10, 0 );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach the request.
			unset( $e );
		}
	}

	/**
	 * Filter `status_header`, added only for a watched `wc-api` request: the last call wins. Returns the header unchanged.
	 *
	 * @param mixed $header The status header.
	 * @param mixed $code   The code.
	 * @return mixed
	 */
	public static function note_status( $header = '', $code = 0 ) {
		self::$wc_api_code = (int) $code;
		return $header;
	}

	/**
	 * Action `shutdown`: write the row for the watched `wc-api` request. A callback that set the code with
	 * `http_response_code()` is read first (SPEC §15.7).
	 */
	public static function finish_wc_api(): void {
		if ( null === self::$wc_api_path ) {
			return;
		}
		try {
			$path              = self::$wc_api_path;
			self::$wc_api_path = null;
			$php_code          = http_response_code();
			$code              = is_int( $php_code ) && $php_code > 0 ? $php_code : self::$wc_api_code;
			$method            = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
			self::write( $method, $path, $code, self::$wc_api_started );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach the request.
			unset( $e );
		}
	}

	/**
	 * Build and store one row. Takes only what is stored, so nothing else can reach the table.
	 *
	 * @param string   $method  The HTTP method.
	 * @param string   $path    The path, without query.
	 * @param int|null $code    The response code, or null when none was set.
	 * @param float    $started When the request started (microtime).
	 */
	private static function write( string $method, string $path, ?int $code, float $started ): void {
		$result = DeliveryTable::incoming_result( $code );
		DeliveryTable::insert(
			array(
				'direction'   => DeliveryTable::DIRECTION_INCOMING,
				'created_gmt' => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'webhook_id'  => 0,
				'host'        => '',
				'method'      => substr( strtoupper( $method ), 0, self::METHOD_MAX ),
				'path'        => substr( self::stored_path( $path ), 0, self::PATH_MAX ),
				'code'        => $code,
				'duration_ms' => max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ),
				'result'      => $result,
				'error'       => null === $code ? __( 'No response code was set.', 'performant-webhook-log' ) : '',
			)
		);
	}

	/**
	 * The path in the form stored: no query, no fragment, encoding normalised as KnownPaths matches it.
	 *
	 * @param string $path A path.
	 */
	private static function stored_path( string $path ): string {
		$clean = KnownPaths::clean( substr( $path, 0, strcspn( $path, '?#' ) ) );
		return is_string( $clean ) ? $clean : substr( $path, 0, strcspn( $path, '?#' ) );
	}
}
