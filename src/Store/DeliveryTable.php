<?php
/**
 * The deliveries table: every read and write on it, except creating it.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Store;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Insert (with the row cap), get, list, count and delete deliveries.
 *
 * Errors are suppressed around our queries: logging never prints anything during a delivery (SPEC §6.7).
 *
 * Each direct query carries its own phpcs:ignore: the table name goes in as a %i placeholder, and the only SQL
 * text that is not prepared is a fragment built here from class constants, self::direction_sql() or a fixed
 * WHERE clause. No caller's value is ever interpolated.
 */
final class DeliveryTable {

	public const SUFFIX = 'perfwhlog_deliveries';

	public const ROW_CAP  = 10000;
	public const PER_PAGE = 25;

	public const RESULT_DELIVERED = 1;
	public const RESULT_FAILED    = 2;
	public const RESULT_DISABLED  = 3;

	public const DIRECTION_OUTGOING = 0;
	public const DIRECTION_INCOMING = 1;

	private const RESULTS = array(
		'delivered' => self::RESULT_DELIVERED,
		'failed'    => self::RESULT_FAILED,
		'disabled'  => self::RESULT_DISABLED,
	);

	/** Column => format for insert. Nulls are written as NULL. */
	private const COLUMNS = array(
		'created_gmt'   => '%s',
		'webhook_id'    => '%d',
		'webhook_name'  => '%s',
		'topic'         => '%s',
		'resource_id'   => '%d',
		'host'          => '%s',
		'path'          => '%s',
		'code'          => '%d',
		'duration_ms'   => '%d',
		'result'        => '%d',
		'error'         => '%s',
		'resend_of'     => '%d',
		'headers'       => '%s',
		'request_body'  => '%s',
		'response_body' => '%s',
		'direction'     => '%d',
		'method'        => '%s',
	);

	private const LIST_COLUMNS = 'id, created_gmt, webhook_id, webhook_name, topic, resource_id, host, path, code, duration_ms, result, error, resend_of, headers, ( request_body IS NOT NULL OR response_body IS NOT NULL ) AS has_bodies';

	/**
	 * The current site's table name.
	 */
	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . self::SUFFIX;
	}

	/**
	 * Store a row and keep the table at or under the row cap.
	 *
	 * @param array<string,mixed> $row The columns except id; unknown keys are ignored.
	 * @return int The new id, or 0 on failure.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$row = array_intersect_key( $row, self::COLUMNS );
		if ( empty( $row['created_gmt'] ) ) {
			$row['created_gmt'] = current_time( 'mysql', true );
		}
		$formats = array();
		foreach ( array_keys( $row ) as $column ) {
			$formats[] = self::COLUMNS[ $column ];
		}

		$id = (int) self::quietly(
			static function () use ( $wpdb, $row, $formats ) {
				return $wpdb->insert( self::name(), $row, $formats ) ? (int) $wpdb->insert_id : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- insert() prepares every column value; the table name is ours.
			}
		);
		if ( 0 === $id ) {
			return 0;
		}

		// Past the cap, incoming rows go first, so a busy callback path never pushes out the outgoing log (SPEC F13).
		if ( $id > self::ROW_CAP ) {
			self::delete_over_cap( self::ROW_CAP, 100 );
		}

		do_action( 'perfwhlog_row_written', $id, $row );
		return $id;
	}

	/**
	 * One row with every column.
	 *
	 * @param int $id        The row id.
	 * @param int $direction DIRECTION_OUTGOING (default) or DIRECTION_INCOMING; a row of the other direction is not found.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id, int $direction = self::DIRECTION_OUTGOING ): ?array {
		global $wpdb;
		if ( self::DIRECTION_INCOMING === $direction && ! self::has_direction() ) {
			return null;
		}
		$row = self::quietly(
			static function () use ( $wpdb, $id, $direction ) {
				$filter = self::direction_sql( $direction );
				return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d{$filter}", self::name(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $filter is direction_sql(): a constant clause from has_direction() and the cast int $direction.
			}
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * One page of rows, newest first, and the total that match.
	 *
	 * Args: webhook_id, result (delivered|failed|disabled), from and to (Y-m-d, site timezone, inclusive), search, page,
	 * path (exact match) and direction (DIRECTION_OUTGOING by default; incoming needs the v0.2 upgrade, else no rows).
	 *
	 * @param array<string,mixed> $args The filters.
	 * @return array{rows: array<int,array<string,mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$page  = max( 1, (int) ( $args['page'] ?? 1 ) );
		$table = self::name();

		list( $where, $values ) = self::where( $args );
		$columns                = self::LIST_COLUMNS . ( self::DIRECTION_INCOMING === (int) ( $args['direction'] ?? 0 ) ? ', method' : '' );

		$page_sql    = 'SELECT ' . $columns . " FROM {$table} WHERE {$where} ORDER BY created_gmt DESC, id DESC LIMIT %d OFFSET %d";
		$page_values = array_merge( $values, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		$rows        = self::quietly(
			static function () use ( $wpdb, $page_sql, $page_values ) {
				return $wpdb->get_results( $wpdb->prepare( $page_sql, $page_values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $page_sql is LIST_COLUMNS, a constant, the table name and where(): constant clauses with their values prepared.
			}
		);

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = self::quietly(
			static function () use ( $wpdb, $count_sql, $values ) {
				return $wpdb->get_var( $values ? $wpdb->prepare( $count_sql, $values ) : $count_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Same fragments as the page query above; the values are prepared.
			}
		);

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => (int) $total,
		);
	}

	/**
	 * Failed deliveries since a time.
	 *
	 * @param string $gmt       A GMT datetime, Y-m-d H:i:s.
	 * @param int    $direction DIRECTION_OUTGOING (default) or DIRECTION_INCOMING.
	 */
	public static function failed_since( string $gmt, int $direction = self::DIRECTION_OUTGOING ): int {
		global $wpdb;
		if ( self::DIRECTION_INCOMING === $direction && ! self::has_direction() ) {
			return 0;
		}
		return (int) self::quietly(
			static function () use ( $wpdb, $gmt, $direction ) {
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE result = %d AND created_gmt >= %s' . self::direction_sql( $direction ), self::name(), self::RESULT_FAILED, $gmt ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- direction_sql() is a constant clause from has_direction() and the cast int $direction.
			}
		);
	}

	/**
	 * The newest "Disabled" rows, newest first (list columns only), each with `last_code`: the response code of
	 * its webhook's newest failed delivery (null: no answer). One query, so the Log tab stays at SPEC §10's budget.
	 *
	 * @param int $limit How many at most.
	 * @return array<int,array<string,mixed>>
	 */
	public static function latest_disabled( int $limit = 20 ): array {
		global $wpdb;
		$sql  = 'SELECT d.id, d.webhook_id, d.webhook_name, d.error, ( SELECT f.code FROM %i f WHERE f.webhook_id = d.webhook_id AND f.result = %d' . self::direction_sql( self::DIRECTION_OUTGOING, 'f.' ) . ' ORDER BY f.id DESC LIMIT 1 ) AS last_code FROM %i d WHERE d.result = %d' . self::direction_sql( self::DIRECTION_OUTGOING, 'd.' ) . ' ORDER BY d.id DESC LIMIT %d';
		$rows = self::quietly(
			static function () use ( $wpdb, $sql, $limit ) {
				return $wpdb->get_results( $wpdb->prepare( $sql, self::name(), self::RESULT_FAILED, self::name(), self::RESULT_DISABLED, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql's fragments are constant: direction_sql() with the outgoing constant and the table name.
			}
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Incoming rows (SPEC F10); 0 until the v0.2 table upgrade has run.
	 */
	public static function count_incoming(): int {
		global $wpdb;
		if ( ! self::has_direction() ) {
			return 0;
		}
		return (int) self::quietly(
			static function () use ( $wpdb ) {
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE direction = %d', self::name(), self::DIRECTION_INCOMING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table name is a %i placeholder.
			}
		);
	}

	/**
	 * Rows with a stored request or response body.
	 */
	public static function count_with_bodies(): int {
		global $wpdb;
		return (int) self::quietly(
			static function () use ( $wpdb ) {
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE request_body IS NOT NULL OR response_body IS NOT NULL', self::name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table name is a %i placeholder.
			}
		);
	}

	/**
	 * All rows.
	 */
	public static function count(): int {
		global $wpdb;
		return (int) self::quietly(
			static function () use ( $wpdb ) {
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table name is a %i placeholder.
			}
		);
	}

	/**
	 * Delete one row of a direction.
	 *
	 * @param int $id        The row id.
	 * @param int $direction DIRECTION_OUTGOING (default) or DIRECTION_INCOMING.
	 * @return bool True when a row was deleted.
	 */
	public static function delete( int $id, int $direction = self::DIRECTION_OUTGOING ): bool {
		global $wpdb;
		if ( self::DIRECTION_INCOMING === $direction && ! self::has_direction() ) {
			return false;
		}
		return 1 === (int) self::quietly(
			static function () use ( $wpdb, $id, $direction ) {
				return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d' . self::direction_sql( $direction ), self::name(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- direction_sql() is a constant clause from has_direction() and the cast int $direction.
			}
		);
	}

	/**
	 * Delete up to $limit rows older than a time, lowest id first.
	 *
	 * @param string $gmt   A GMT datetime.
	 * @param int    $limit The most rows to delete.
	 * @return int Rows deleted.
	 */
	public static function delete_older_than( string $gmt, int $limit ): int {
		global $wpdb;
		return self::changed(
			static function () use ( $wpdb, $gmt, $limit ) {
				return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s ORDER BY id ASC LIMIT %d', self::name(), $gmt, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table name is a %i placeholder.
			}
		);
	}

	/**
	 * Set both bodies to NULL on up to $limit rows that have one, lowest id first.
	 *
	 * @param string|null $before_gmt Only rows older than this GMT datetime, or all when null.
	 * @param int         $limit      The most rows to change.
	 * @return int Rows changed.
	 */
	public static function clear_bodies( ?string $before_gmt, int $limit ): int {
		global $wpdb;
		return self::changed(
			static function () use ( $wpdb, $before_gmt, $limit ) {
				$sql    = 'UPDATE %i SET request_body = NULL, response_body = NULL WHERE ( request_body IS NOT NULL OR response_body IS NOT NULL )';
				$values = array( self::name() );
				if ( null !== $before_gmt ) {
					$sql     .= ' AND created_gmt < %s';
					$values[] = $before_gmt;
				}
				$values[] = $limit;
				return $wpdb->query( $wpdb->prepare( $sql . ' ORDER BY id ASC LIMIT %d', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $sql is a constant statement with only placeholders added above.
			}
		);
	}

	/**
	 * One page of rows whose stored request or response body contains $needle, lowest id first (SPEC F8).
	 * Rows without bodies never match.
	 *
	 * @param string $needle   The literal text to find; LIKE wildcards in it are escaped.
	 * @param int    $page     The page, from 1.
	 * @param int    $per_page Rows per page.
	 * @return array<int,array<string,mixed>> Every column; empty when nothing matches or the table is missing.
	 */
	public static function with_body_matching( string $needle, int $page, int $per_page ): array {
		global $wpdb;
		$rows = self::quietly(
			static function () use ( $wpdb, $needle, $page, $per_page ) {
				$like = '%' . $wpdb->esc_like( $needle ) . '%';
				return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE request_body LIKE %s OR response_body LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d', self::name(), $like, $like, $per_page, ( max( 1, $page ) - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our table name is a %i placeholder.
			}
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Set both bodies to NULL on the given rows.
	 *
	 * @param array<int,int> $ids Row ids.
	 * @return int Rows changed.
	 */
	public static function clear_bodies_of( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		return self::changed(
			static function () use ( $wpdb, $ids ) {
				$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				return $wpdb->query( $wpdb->prepare( "UPDATE %i SET request_body = NULL, response_body = NULL WHERE id IN ( {$in} )", array_merge( array( self::name() ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$in} is one %d per int id, built only here; the ids are bound.
			}
		);
	}

	/**
	 * When the table holds more than $cap rows, delete the excess, at most $limit rows: the oldest incoming rows
	 * first, and only when none is left the oldest outgoing rows (SPEC F13). Lowest id first.
	 *
	 * @param int $cap   Rows to keep.
	 * @param int $limit The most rows to delete.
	 * @return int Rows deleted; 0 when there are at most $cap rows.
	 */
	public static function delete_over_cap( int $cap, int $limit ): int {
		$excess = self::count() - max( 0, $cap );
		$want   = min( $excess, $limit );
		if ( $want <= 0 ) {
			return 0;
		}
		if ( ! self::has_direction() ) {
			return self::delete_oldest( '', $want );
		}
		$deleted = self::delete_oldest( ' WHERE direction = ' . self::DIRECTION_INCOMING, $want );
		if ( $deleted < $want ) {
			$deleted += self::delete_oldest( '', $want - $deleted );
		}
		return $deleted;
	}

	/**
	 * Delete the $limit lowest-id rows that match a fixed WHERE fragment.
	 *
	 * @param string $where Our own constant fragment, or an empty string.
	 * @param int    $limit The most rows to delete.
	 * @return int Rows deleted.
	 */
	private static function delete_oldest( string $where, int $limit ): int {
		global $wpdb;
		return self::changed(
			static function () use ( $wpdb, $where, $limit ) {
				return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i' . $where . ' ORDER BY id ASC LIMIT %d', self::name(), $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $where is one of two constant clauses written in delete_over_cap().
			}
		);
	}

	/**
	 * The wording for a row's result (SPEC F1).
	 *
	 * @param array<string,mixed> $row A row with result and code.
	 */
	public static function result_label( array $row ): string {
		$result = (int) ( $row['result'] ?? 0 );
		$code   = $row['code'] ?? null;
		$has    = null !== $code && '' !== $code && 0 !== (int) $code;

		// This site is the receiver for an incoming row, so "Delivered" would be the wrong word (SPEC F10).
		if ( self::RESULT_DELIVERED === $result && self::is_incoming( $row ) ) {
			/* translators: %d: HTTP response code this site sent. */
			return $has ? sprintf( __( 'Answered (%d)', 'performant-webhook-log' ), (int) $code ) : __( 'Answered', 'performant-webhook-log' );
		}
		if ( self::RESULT_DELIVERED === $result && $has ) {
			/* translators: %d: HTTP response code. */
			return sprintf( __( 'Delivered (%d)', 'performant-webhook-log' ), (int) $code );
		}
		if ( self::RESULT_DELIVERED === $result ) {
			return __( 'Delivered', 'performant-webhook-log' );
		}
		if ( self::RESULT_FAILED === $result && $has ) {
			/* translators: %d: HTTP response code. */
			return sprintf( __( 'Failed (%d)', 'performant-webhook-log' ), (int) $code );
		}
		if ( self::RESULT_FAILED === $result ) {
			return __( 'Failed', 'performant-webhook-log' );
		}
		return __( 'Disabled', 'performant-webhook-log' );
	}

	/**
	 * The result an incoming call is stored with (SPEC F10): this site's answer below 400 counts as answered;
	 * 400 and up, or no answer at all, counts as failed.
	 *
	 * @param int|null $code The response code this site sent, or null when it sent none.
	 */
	public static function incoming_result( ?int $code ): int {
		return null !== $code && $code > 0 && $code < 400 ? self::RESULT_DELIVERED : self::RESULT_FAILED;
	}

	/**
	 * Whether a row is an incoming one; rows without the column are outgoing (the v0.1 log).
	 *
	 * @param array<string,mixed> $row A row.
	 */
	private static function is_incoming( array $row ): bool {
		return self::DIRECTION_INCOMING === (int) ( $row['direction'] ?? self::DIRECTION_OUTGOING );
	}

	/**
	 * The WHERE clause and its values for the list filters.
	 *
	 * @param array<string,mixed> $args The filters.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private static function where( array $args ): array {
		global $wpdb;
		$clauses = array();
		$values  = array();

		if ( self::has_direction() ) {
			$clauses[] = 'direction = %d';
			$values[]  = self::DIRECTION_INCOMING === (int) ( $args['direction'] ?? 0 ) ? self::DIRECTION_INCOMING : self::DIRECTION_OUTGOING;
		} elseif ( self::DIRECTION_INCOMING === (int) ( $args['direction'] ?? 0 ) ) {
			$clauses[] = '1 = 0';
		}
		if ( isset( $args['path'] ) && is_string( $args['path'] ) && '' !== $args['path'] ) {
			$clauses[] = 'path = %s';
			$values[]  = $args['path'];
		}
		if ( ! empty( $args['webhook_id'] ) ) {
			$clauses[] = 'webhook_id = %d';
			$values[]  = (int) $args['webhook_id'];
		}
		if ( isset( $args['result'] ) && isset( self::RESULTS[ $args['result'] ] ) ) {
			$clauses[] = 'result = %d';
			$values[]  = self::RESULTS[ $args['result'] ];
		}
		$from = self::day_start_gmt( $args['from'] ?? '', 0 );
		if ( null !== $from ) {
			$clauses[] = 'created_gmt >= %s';
			$values[]  = $from;
		}
		$to = self::day_start_gmt( $args['to'] ?? '', 1 );
		if ( null !== $to ) {
			$clauses[] = 'created_gmt < %s';
			$values[]  = $to;
		}
		if ( ! empty( $args['search'] ) && is_string( $args['search'] ) ) {
			$like      = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$clauses[] = '( webhook_name LIKE %s OR topic LIKE %s OR host LIKE %s OR path LIKE %s )';
			array_push( $values, $like, $like, $like, $like );
		}

		return array( $clauses ? implode( ' AND ', $clauses ) : '1=1', $values );
	}

	/**
	 * Whether the v0.2 upgrade has added the direction column. A failed upgrade leaves the stored version at 1, and
	 * then the v0.1 readers run unfiltered, so the log never goes empty (SPEC F2, §14). No query: the option autoloads.
	 */
	private static function has_direction(): bool {
		$stored = get_option( 'perfwhlog_db_version' );
		return false === $stored || version_compare( (string) $stored, '2', '>=' );
	}

	/**
	 * An ` AND direction = n` fragment, or nothing while the column is missing.
	 *
	 * @param int    $direction The direction.
	 * @param string $alias     A table alias with its dot.
	 */
	private static function direction_sql( int $direction, string $alias = '' ): string {
		return self::has_direction() ? ' AND ' . $alias . 'direction = ' . (int) $direction : '';
	}

	/**
	 * Midnight of a site-timezone day, plus some days, as a GMT datetime.
	 *
	 * @param mixed $date     A Y-m-d string.
	 * @param int   $add_days Days to add.
	 */
	private static function day_start_gmt( $date, int $add_days ): ?string {
		if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( false === $day ) {
			return null;
		}
		return $day->modify( "+{$add_days} day" )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Run a write and return the rows it changed (0 on error).
	 *
	 * @param callable $run The query.
	 */
	private static function changed( callable $run ): int {
		return (int) self::quietly( $run );
	}

	/**
	 * Run a query with database errors suppressed, so nothing is printed.
	 *
	 * @param callable $run The query.
	 * @return mixed
	 */
	private static function quietly( callable $run ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return $run();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
