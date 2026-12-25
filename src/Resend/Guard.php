<?php
/**
 * Says whether a stored delivery may be sent again, and why not (SPEC F7, §9 component 9). Sends nothing.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Resend;

use Performant\WebhookLog\Store\DeliveryTable;
use WP_Error;

/**
 * Static checks in a fixed order: the first failing reason wins. No hooks, no HTTP request, no option.
 */
final class Guard {

	/** Seconds before the same row may be sent again (SPEC F7). */
	public const WINDOW = 10;

	/** The resources a topic can name; any other topic is not a delivery about one resource. */
	private const RESOURCES = array( 'order', 'product', 'customer', 'coupon' );

	/**
	 * Null when the row may be sent again; otherwise the first reason it may not.
	 *
	 * @param array<string, mixed> $row A stored delivery row: uses `id`, `webhook_id`, `topic`, `resource_id` and `result`.
	 * @return WP_Error|null
	 */
	public static function check( array $row ): ?WP_Error {
		if ( ! self::is_resendable( $row ) ) {
			return self::error( 'perfwhlog_not_resendable', __( 'Only a delivery about one order, product, customer or coupon can be sent again.', 'performant-webhook-log' ), 409 );
		}

		$webhook = self::webhook( (int) $row['webhook_id'] );
		if ( null === $webhook || 0 === (int) $webhook->get_id() ) {
			return self::error( 'perfwhlog_webhook_deleted', __( 'This webhook was deleted, so it cannot be sent again.', 'performant-webhook-log' ), 409 );
		}

		$status = (string) $webhook->get_status();
		if ( 'active' !== $status ) {
			return self::error( 'perfwhlog_webhook_inactive', self::inactive_message( $status ), 409 );
		}

		if ( self::was_sent_recently( (int) $row['id'] ) ) {
			return self::error( 'perfwhlog_too_soon', __( 'Already sent just now', 'performant-webhook-log' ), 429 );
		}

		return self::resource_gone( $row );
	}

	/**
	 * Records a send of this row, so a second press within WINDOW seconds is refused.
	 *
	 * @param int $row_id The delivery row's id.
	 */
	public static function mark_sent( int $row_id ): void {
		set_transient( self::key( $row_id ), 1, self::WINDOW );
	}

	/**
	 * Disabled rows, pings, actions, rows without a resource and unknown resources cannot be sent again.
	 *
	 * @param array<string, mixed> $row The stored row.
	 */
	private static function is_resendable( array $row ): bool {
		$topic  = (string) ( $row['topic'] ?? '' );
		$result = (int) ( $row['result'] ?? 0 );

		return DeliveryTable::RESULT_DISABLED !== $result
			&& 'ping' !== $topic
			&& 0 !== strpos( $topic, 'action.' )
			&& (int) ( $row['resource_id'] ?? 0 ) > 0
			&& in_array( self::resource_of( $topic ), self::RESOURCES, true );
	}

	/**
	 * The webhook, or null when WooCommerce is not active (then nothing can be sent).
	 *
	 * @param int $webhook_id The webhook's id.
	 * @return mixed A WC_Webhook, or null.
	 */
	private static function webhook( int $webhook_id ) {
		return function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $webhook_id ) : null;
	}

	/**
	 * The message for a paused or disabled webhook.
	 *
	 * @param string $status The webhook's status.
	 */
	private static function inactive_message( string $status ): string {
		if ( 'paused' === $status ) {
			return __( 'This webhook is paused in WooCommerce. Set it to Active there to send again.', 'performant-webhook-log' );
		}
		return __( 'This webhook is disabled in WooCommerce. Set it to Active there to send again.', 'performant-webhook-log' );
	}

	/**
	 * True while the row's send window is open.
	 *
	 * @param int $row_id The delivery row's id.
	 */
	private static function was_sent_recently( int $row_id ): bool {
		return false !== get_transient( self::key( $row_id ) );
	}

	/**
	 * Null when the resource exists or the event is `deleted` (its payload carries only the id).
	 *
	 * @param array<string, mixed> $row The stored row.
	 */
	private static function resource_gone( array $row ): ?WP_Error {
		$topic = (string) $row['topic'];
		$name  = self::resource_of( $topic );

		if ( 'deleted' === self::event_of( $topic ) || self::exists( $name, (int) $row['resource_id'] ) ) {
			return null;
		}

		return self::error( 'perfwhlog_resource_gone', self::gone_message( $name ), 410 );
	}

	/**
	 * The sentence for a resource that no longer exists (SPEC F7).
	 *
	 * @param string $name The resource: order, product, customer or coupon.
	 */
	private static function gone_message( string $name ): string {
		switch ( $name ) {
			case 'order':
				return __( 'That order no longer exists', 'performant-webhook-log' );
			case 'product':
				return __( 'That product no longer exists', 'performant-webhook-log' );
			case 'customer':
				return __( 'That customer no longer exists', 'performant-webhook-log' );
			default:
				return __( 'That coupon no longer exists', 'performant-webhook-log' );
		}
	}

	/**
	 * Whether the resource still exists in WooCommerce or WordPress.
	 *
	 * @param string $name The resource: order, product, customer or coupon.
	 * @param int    $id   The resource's id.
	 */
	private static function exists( string $name, int $id ): bool {
		switch ( $name ) {
			case 'order':
				return function_exists( 'wc_get_order' ) && (bool) wc_get_order( $id );
			case 'product':
				return function_exists( 'wc_get_product' ) && (bool) wc_get_product( $id );
			case 'customer':
				// On multisite a deleted customer still exists network-wide, so the check is membership of this site.
				return (bool) get_userdata( $id ) && is_user_member_of_blog( $id );
			default:
				$post = get_post( $id );
				return $post && 'shop_coupon' === $post->post_type && 'trash' !== $post->post_status;
		}
	}

	/**
	 * The resource part of a topic, such as `order` for `order.updated`.
	 *
	 * @param string $topic The topic.
	 */
	private static function resource_of( string $topic ): string {
		return explode( '.', $topic, 2 )[0];
	}

	/**
	 * The event part of a topic, such as `deleted` for `order.deleted`.
	 *
	 * @param string $topic The topic.
	 */
	private static function event_of( string $topic ): string {
		return explode( '.', $topic, 2 )[1] ?? '';
	}

	/**
	 * The transient name for a row's send window.
	 *
	 * @param int $row_id The delivery row's id.
	 */
	private static function key( int $row_id ): string {
		return 'perfwhlog_resend_' . $row_id;
	}

	/**
	 * A WP_Error with the HTTP status in its data, as the REST route reads it.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
