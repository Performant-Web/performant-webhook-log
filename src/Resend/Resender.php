<?php
/**
 * Sends one stored delivery again through WooCommerce's own delivery (SPEC F7, §9 component 8).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Resend;

use Performant\WebhookLog\Capture\DeliveryListener;
use Performant\WebhookLog\Store\DeliveryTable;
use Throwable;
use WP_Error;

/**
 * The plugin's only path to an outside request. Nothing schedules it, retries it or loops over it (SPEC §6.4, §6.5).
 * It accepts only a row id: the URL, secret, payload and headers are WooCommerce's own.
 */
final class Resender {

	private const MESSAGE_MAX = 200;

	/**
	 * Sends the row's webhook again for the row's resource.
	 *
	 * @param int $row_id The delivery row's id.
	 * @return array{row_id:int,result:string,code:int|null}|WP_Error
	 */
	public static function resend( int $row_id ) {
		$row = DeliveryTable::get( $row_id );
		if ( null === $row ) {
			return new WP_Error( 'perfwhlog_not_found', __( 'That log entry no longer exists.', 'performant-webhook-log' ), array( 'status' => 404 ) );
		}

		$error = Guard::check( $row );
		if ( null !== $error ) {
			return $error;
		}

		$webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( (int) $row['webhook_id'] ) : null;
		if ( ! $webhook ) {
			return new WP_Error( 'perfwhlog_webhook_deleted', __( 'This webhook was deleted, so it cannot be sent again.', 'performant-webhook-log' ), array( 'status' => 409 ) );
		}

		Guard::mark_sent( $row_id );

		$new_id   = 0;
		$catcher  = static function ( $id ) use ( &$new_id ): void {
			$new_id = (int) $id;
		};
		$previous = DeliveryListener::$resend_of;

		add_action( 'perfwhlog_row_written', $catcher );
		DeliveryListener::$resend_of = $row_id;
		try {
			$webhook->deliver( (int) $row['resource_id'] );
		} catch ( Throwable $e ) {
			return new WP_Error( 'perfwhlog_resend_failed', mb_substr( $e->getMessage(), 0, self::MESSAGE_MAX ), array( 'status' => 502 ) );
		} finally {
			DeliveryListener::$resend_of = $previous;
			remove_action( 'perfwhlog_row_written', $catcher );
		}

		return self::outcome( $new_id );
	}

	/**
	 * The return value for the new row.
	 *
	 * @param int $new_id The new row's id, or 0 when it could not be written.
	 * @return array{row_id:int,result:string,code:int|null}
	 */
	private static function outcome( int $new_id ): array {
		$new = $new_id > 0 ? DeliveryTable::get( $new_id ) : null;
		if ( null === $new ) {
			return array(
				'row_id' => 0,
				'result' => __( 'Sent; the result could not be logged.', 'performant-webhook-log' ),
				'code'   => null,
			);
		}
		return array(
			'row_id' => $new_id,
			'result' => DeliveryTable::result_label( $new ),
			'code'   => null === $new['code'] ? null : (int) $new['code'],
		);
	}
}
