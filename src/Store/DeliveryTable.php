<?php
/**
 * The deliveries table.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Store;

/**
 * Knows where the log lives. Queries on it are added with the Store (#10).
 */
final class DeliveryTable {

	public const SUFFIX = 'perfwhlog_deliveries';

	/**
	 * The current site's table name.
	 */
	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . self::SUFFIX;
	}
}
