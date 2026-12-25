<?php
/**
 * Logs the moment WooCommerce switches a webhook off.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Capture;

use Performant\WebhookLog\Store\DeliveryTable;
use Throwable;

/**
 * Writes one "Disabled" row from `woocommerce_webhook_disabled_due_delivery_failures`. Never throws and never
 * changes the webhook (SPEC §6.7).
 */
final class DisabledListener {

	private const TEXT_MAX = 200;

	/**
	 * The action callback.
	 *
	 * @param mixed $webhook_id The webhook's id.
	 */
	public static function on_disabled( $webhook_id = 0 ): void {
		try {
			$webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( (int) $webhook_id ) : null;
			$url     = UrlCleaner::clean( $webhook ? (string) $webhook->get_delivery_url() : '' );
			// WooCommerce fires the hook before it counts the delivery that triggered it, so add that one.
			$count = ( $webhook ? (int) $webhook->get_failure_count() : 0 ) + 1;

			DeliveryTable::insert(
				array(
					'webhook_id'   => (int) $webhook_id,
					'webhook_name' => $webhook ? mb_substr( (string) $webhook->get_name(), 0, self::TEXT_MAX ) : '',
					'topic'        => $webhook ? (string) $webhook->get_topic() : '',
					'resource_id'  => 0,
					'host'         => $url['host'],
					'path'         => $url['path'],
					'code'         => null,
					'duration_ms'  => 0,
					'result'       => DeliveryTable::RESULT_DISABLED,
					// Untranslated on purpose: the notice reads the number back and words its own sentence.
					'error'        => $count . ' failed deliveries',
				)
			);
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failure to log must never reach WooCommerce.
			unset( $e );
		}
	}
}
