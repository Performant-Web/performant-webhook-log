<?php
/**
 * The nightly clean-up: age, the row cap and the 7-day bodies.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Store;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;

/**
 * Runs in small batches and, when it runs out of time, continues in a follow-up event (SPEC §10).
 */
final class Retention {

	public const BATCH       = 500;
	public const BODY_DAYS   = 7;
	public const LOCK        = 'perfwhlog_cleanup_lock';
	public const LOCK_EXPIRY = 60;

	/**
	 * Seconds the run started at.
	 *
	 * @var float
	 */
	private static float $started = 0.0;

	/**
	 * Batches sent in this run.
	 *
	 * @var int
	 */
	private static int $batches = 0;

	/**
	 * Clean up. The cron callback passes no arguments.
	 *
	 * @param float     $time_limit         Seconds after which no new batch starts.
	 * @param bool|null $woocommerce_active Null means check for WooCommerce.
	 */
	public static function run( float $time_limit = 20.0, ?bool $woocommerce_active = null ): void {
		$active = $woocommerce_active ?? class_exists( 'WooCommerce' );
		// Without WooCommerce nothing is deleted; the next run catches up (SPEC §12).
		if ( ! $active || get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, self::LOCK_EXPIRY );
		self::$started = microtime( true );
		self::$batches = 0;

		try {
			$now   = time();
			$steps = array(
				static fn() => DeliveryTable::delete_older_than( gmdate( 'Y-m-d H:i:s', $now - Settings::retention_days() * DAY_IN_SECONDS ), self::BATCH ),
				static fn() => DeliveryTable::clear_bodies( gmdate( 'Y-m-d H:i:s', $now - self::BODY_DAYS * DAY_IN_SECONDS ), self::BATCH ),
				static fn() => DeliveryTable::delete_over_cap( DeliveryTable::ROW_CAP, self::BATCH ),
			);
			foreach ( $steps as $step ) {
				if ( ! self::drain( $step, $time_limit ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Installer::CLEANUP );
					return;
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Repeat a batch while it changes a full batch of rows.
	 *
	 * @param callable $step       Returns the rows changed.
	 * @param float    $time_limit Seconds.
	 * @return bool False when it stopped for time with work possibly left.
	 */
	private static function drain( callable $step, float $time_limit ): bool {
		do {
			if ( self::$batches > 0 && microtime( true ) - self::$started >= $time_limit ) {
				return false;
			}
			++self::$batches;
		} while ( $step() >= self::BATCH );
		return true;
	}
}
