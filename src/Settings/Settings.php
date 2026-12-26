<?php
/**
 * Reads and writes the plugin's options, with their defaults and validation.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Settings;

/**
 * The options from SPEC §9 Data. No screen and no REST route here.
 */
final class Settings {

	public const BODIES    = 'perfwhlog_bodies';
	public const RETENTION = 'perfwhlog_retention_days';
	public const KEEP_DATA = 'perfwhlog_keep_data';
	public const DISMISSED = 'perfwhlog_dismissed_disabled';
	public const INCOMING  = 'perfwhlog_incoming_paths';

	public const RETENTION_CHOICES = array( 7, 30, 90 );
	public const RETENTION_DEFAULT = 30;

	/** The topic column is varchar(100) (SPEC §9). */
	private const TOPIC_MAX_LENGTH = 100;

	/**
	 * Only the highest ids are kept, so the option cannot grow without bound.
	 */
	private const DISMISSED_MAX = 100;

	/**
	 * Topics whose request and response bodies are stored.
	 *
	 * @return string[]
	 */
	public static function bodies_topics(): array {
		$topics = get_option( self::BODIES, array() );
		return is_array( $topics ) ? array_values( $topics ) : array();
	}

	/**
	 * Whether bodies are stored for this topic. The comparison is exact.
	 *
	 * @param string $topic The topic, as the delivery reports it.
	 */
	public static function bodies_on( string $topic ): bool {
		return in_array( $topic, self::bodies_topics(), true );
	}

	/**
	 * Replace the list of topics whose bodies are stored.
	 *
	 * Autoloaded: the delivery listener reads it on every delivery (SPEC §10).
	 *
	 * @param array<int,mixed> $topics Anything; only non-empty strings of at most 100 characters are kept.
	 */
	public static function set_bodies_topics( array $topics ): void {
		$clean = array();
		foreach ( $topics as $topic ) {
			if ( ! is_string( $topic ) ) {
				continue;
			}
			$topic = strtolower( sanitize_text_field( $topic ) );
			if ( '' !== $topic && mb_strlen( $topic ) <= self::TOPIC_MAX_LENGTH ) {
				$clean[ $topic ] = $topic;
			}
		}
		$clean = array_values( $clean );
		sort( $clean );
		update_option( self::BODIES, $clean, true );
	}

	/**
	 * Days to keep rows. Only 7, 30 and 90 exist: there is no "keep forever" (SPEC §12).
	 */
	public static function retention_days(): int {
		$days = (int) get_option( self::RETENTION, self::RETENTION_DEFAULT );
		return in_array( $days, self::RETENTION_CHOICES, true ) ? $days : self::RETENTION_DEFAULT;
	}

	/**
	 * Store the retention. Returns false, and leaves the stored value, for any other number.
	 *
	 * @param int $days One of RETENTION_CHOICES.
	 */
	public static function set_retention_days( int $days ): bool {
		if ( ! in_array( $days, self::RETENTION_CHOICES, true ) ) {
			return false;
		}
		update_option( self::RETENTION, $days, false );
		return self::retention_days() === $days;
	}

	/**
	 * Whether the data is kept when the plugin is uninstalled (SPEC §8 uninstall).
	 */
	public static function keep_data(): bool {
		return '1' === get_option( self::KEEP_DATA, '0' );
	}

	/**
	 * Store the keep-data choice.
	 *
	 * @param bool $keep Whether to keep the data on uninstall.
	 */
	public static function set_keep_data( bool $keep ): void {
		update_option( self::KEEP_DATA, $keep ? '1' : '0', false );
	}

	/**
	 * Ids of "Disabled" rows the user has dismissed (SPEC §8 F4).
	 *
	 * @return int[]
	 */
	public static function dismissed_disabled(): array {
		$ids = get_option( self::DISMISSED, array() );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * Remember that the user dismissed this "Disabled" row.
	 *
	 * @param int $row_id The row's id.
	 */
	public static function dismiss_disabled( int $row_id ): void {
		$ids = array_unique( array_merge( self::dismissed_disabled(), array( $row_id ) ) );
		sort( $ids );
		$ids = array_slice( $ids, -self::DISMISSED_MAX );
		update_option( self::DISMISSED, $ids, false );
	}

	/**
	 * Paths the owner added for incoming calls (SPEC §9 v0.2 data). Already cleaned by KnownPaths.
	 *
	 * @return string[]
	 */
	public static function incoming_paths(): array {
		// Unset (the default) is answered from the autoloaded options in memory: get_option() would run one query
		// on every request for an option that does not exist (SPEC §10).
		if ( ! array_key_exists( self::INCOMING, wp_load_alloptions() ) ) {
			return array();
		}
		$paths = get_option( self::INCOMING, array() );
		if ( ! is_array( $paths ) ) {
			return array();
		}
		return array_values( array_filter( $paths, 'is_string' ) );
	}

	/**
	 * Replace the owner's paths. Autoloaded: the path check runs on every request and may cost no query (SPEC §10).
	 *
	 * @param string[] $paths Paths already cleaned and limited by KnownPaths.
	 */
	public static function set_incoming_paths( array $paths ): void {
		update_option( self::INCOMING, array_values( $paths ), true );
	}
}
