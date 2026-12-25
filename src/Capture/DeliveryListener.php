<?php
/**
 * Logs each WooCommerce webhook delivery.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Capture;

use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use Throwable;
use WP_Error;

/**
 * Builds one row from `woocommerce_webhook_delivery` and stores it. Never throws and never changes the
 * delivery (SPEC §6.7); it makes no request (§6.4) and never reads the webhook's secret (§6.3).
 */
final class DeliveryListener {

	private const TEXT_MAX = 200;

	/**
	 * The id of the row being sent again, set by Resender around its one deliver() call; null otherwise.
	 *
	 * @var int|null
	 */
	public static $resend_of = null;

	/**
	 * The action callback.
	 *
	 * @param mixed $http_args  The request arguments.
	 * @param mixed $response   The response array or a WP_Error.
	 * @param mixed $duration   Seconds the request took.
	 * @param mixed $arg        The resource id (or another value for action topics).
	 * @param mixed $webhook_id The webhook's id.
	 */
	public static function on_delivery( $http_args = null, $response = null, $duration = 0, $arg = 0, $webhook_id = 0 ): void {
		try {
			DeliveryTable::insert( self::build_row( (array) $http_args, $response, (float) $duration, $arg, (int) $webhook_id ) );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach the delivery.
			unset( $e );
		}
	}

	/**
	 * The row for one delivery.
	 *
	 * @param array<string,mixed> $http_args  Request arguments.
	 * @param mixed               $response   Response or WP_Error.
	 * @param float               $duration   Seconds.
	 * @param mixed               $arg        Resource id.
	 * @param int                 $webhook_id Webhook id.
	 * @return array<string,mixed>
	 */
	private static function build_row( array $http_args, $response, float $duration, $arg, int $webhook_id ): array {
		$webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $webhook_id ) : null;
		$request = isset( $http_args['headers'] ) && is_array( $http_args['headers'] ) ? $http_args['headers'] : array();
		$topic   = $webhook ? (string) $webhook->get_topic() : (string) ( $request['X-WC-Webhook-Topic'] ?? '' );
		$url     = $webhook ? UrlCleaner::clean( (string) $webhook->get_delivery_url() ) : UrlCleaner::clean( '' );
		$failed  = is_wp_error( $response );

		$row = array(
			'webhook_id'   => $webhook_id,
			'webhook_name' => $webhook ? mb_substr( (string) $webhook->get_name(), 0, self::TEXT_MAX ) : '',
			'topic'        => $topic,
			'resource_id'  => is_numeric( $arg ) ? absint( $arg ) : 0,
			'host'         => $url['host'],
			'path'         => $url['path'],
			'duration_ms'  => (int) round( $duration * 1000 ),
			'headers'      => Redactor::headers( $request, $failed ? array() : wp_remote_retrieve_headers( $response ) ),
		) + self::outcome( $response );

		if ( null !== self::$resend_of ) {
			$row['resend_of'] = self::$resend_of;
		}

		if ( Settings::bodies_on( $topic ) ) {
			$row['request_body']  = Redactor::body( (string) ( $http_args['body'] ?? '' ), 'request', $topic );
			$row['response_body'] = $failed ? null : Redactor::body( wp_remote_retrieve_body( $response ), 'response', $topic );
		}

		return $row;
	}

	/**
	 * Code, result and error. Delivered means 200 to 302, the test WooCommerce's log_delivery() uses.
	 *
	 * @param mixed $response Response or WP_Error.
	 * @return array<string,mixed>
	 */
	private static function outcome( $response ): array {
		if ( $response instanceof WP_Error ) {
			return array(
				'code'   => null,
				'result' => DeliveryTable::RESULT_FAILED,
				'error'  => mb_substr( UrlCleaner::clean_text( $response->get_error_message() ), 0, self::TEXT_MAX ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 303 ) {
			return array(
				'code'   => $code,
				'result' => DeliveryTable::RESULT_DELIVERED,
				'error'  => '',
			);
		}
		return array(
			'code'   => $code,
			'result' => DeliveryTable::RESULT_FAILED,
			'error'  => mb_substr( UrlCleaner::clean_text( (string) wp_remote_retrieve_response_message( $response ) ), 0, self::TEXT_MAX ),
		);
	}
}
