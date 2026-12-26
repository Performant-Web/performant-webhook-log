<?php
/**
 * WP-CLI: list deliveries and run the clean-up now (SPEC §9 component 15).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Cli;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use Performant\WebhookLog\Store\Retention;
use WP_CLI;

/**
 * Registered only when WP_CLI is defined, so no web request loads it (SPEC §6.6).
 * No capability check: WP-CLI runs as the server user. Bodies and headers are never printed (SPEC §13).
 */
final class Command {

	private const FIELDS = array( 'id', 'created_gmt', 'webhook_name', 'topic', 'host', 'path', 'code', 'duration_ms', 'result', 'resend_of' );

	/**
	 * Null means check for WooCommerce; WP-CLI always passes null.
	 *
	 * @var bool|null
	 */
	private ?bool $woocommerce_active;

	/**
	 * Constructor.
	 *
	 * @param bool|null $woocommerce_active Test seam.
	 */
	public function __construct( ?bool $woocommerce_active = null ) {
		$this->woocommerce_active = $woocommerce_active;
	}

	/**
	 * List logged deliveries, newest first, 25 to a page.
	 *
	 * ## OPTIONS
	 *
	 * [--webhook=<id>]
	 * : Only this webhook.
	 *
	 * [--result=<result>]
	 * : delivered, failed or disabled.
	 *
	 * [--from=<date>]
	 * : First day, Y-m-d, site time zone.
	 *
	 * [--to=<date>]
	 * : Last day, Y-m-d, site time zone, inclusive.
	 *
	 * [--search=<text>]
	 * : Webhook name, topic, host or path contains this text.
	 *
	 * [--page=<n>]
	 * : Page number. Default 1.
	 *
	 * [--format=<format>]
	 * : table, csv, json or count. Default table.
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$this->require_ready();
		$query  = $this->filters( $assoc_args );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, array( 'table', 'csv', 'json', 'count' ), true ) ) {
			WP_CLI::error( 'Invalid --format: use table, csv, json or count.' );
		}

		$found = DeliveryTable::query( $query );
		if ( 'count' === $format ) {
			WP_CLI::line( (string) $found['total'] );
			return;
		}

		$items = array();
		foreach ( $found['rows'] as $row ) {
			$items[] = array(
				'id'           => (int) $row['id'],
				'created_gmt'  => $row['created_gmt'],
				'webhook_name' => $row['webhook_name'],
				'topic'        => $row['topic'],
				'host'         => $row['host'],
				'path'         => $row['path'],
				'code'         => $row['code'],
				'duration_ms'  => $row['duration_ms'],
				'result'       => DeliveryTable::result_label( $row ),
				'resend_of'    => $row['resend_of'],
			);
		}
		\WP_CLI\Utils\format_items( $format, $items, self::FIELDS );
	}

	/**
	 * Run the nightly clean-up now: old rows, bodies older than 7 days, rows over the cap.
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Options (none).
	 */
	public function purge( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$this->require_ready();
		if ( get_transient( Retention::LOCK ) ) {
			WP_CLI::warning( 'A clean-up is already running.' );
			return;
		}
		Retention::run( 20.0, true );
		WP_CLI::success( sprintf( 'Cleaned up: %d rows left.', DeliveryTable::count() ) );
	}

	/**
	 * Stop unless WooCommerce is active and the table exists.
	 */
	private function require_ready(): void {
		if ( ! ( $this->woocommerce_active ?? class_exists( 'WooCommerce' ) ) ) {
			WP_CLI::error( 'WooCommerce is not active.' );
		}
		$problem = Installer::ensure_table();
		if ( null !== $problem ) {
			WP_CLI::error( $problem );
		}
	}

	/**
	 * Validate the options and turn them into DeliveryTable::query() filters.
	 *
	 * @param array<string,mixed> $assoc Options.
	 * @return array<string,mixed>
	 */
	private function filters( array $assoc ): array {
		$query = array();
		if ( isset( $assoc['webhook'] ) ) {
			$query['webhook_id'] = (int) $assoc['webhook'];
		}
		if ( isset( $assoc['result'] ) ) {
			if ( ! in_array( $assoc['result'], array( 'delivered', 'failed', 'disabled' ), true ) ) {
				WP_CLI::error( 'Invalid --result: use delivered, failed or disabled.' );
			}
			$query['result'] = $assoc['result'];
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			if ( isset( $assoc[ $key ] ) ) {
				if ( ! is_string( $assoc[ $key ] ) || ! $this->is_date( $assoc[ $key ] ) ) {
					WP_CLI::error( "Invalid --{$key}: use a date as Y-m-d." );
				}
				$query[ $key ] = $assoc[ $key ];
			}
		}
		if ( isset( $assoc['search'] ) ) {
			$query['search'] = (string) $assoc['search'];
		}
		if ( isset( $assoc['page'] ) ) {
			if ( ! ctype_digit( (string) $assoc['page'] ) || (int) $assoc['page'] < 1 ) {
				WP_CLI::error( 'Invalid --page: use a whole number from 1.' );
			}
			$query['page'] = (int) $assoc['page'];
		}
		return $query;
	}

	/**
	 * Whether a string is a real Y-m-d date.
	 *
	 * @param string $value The text.
	 */
	private function is_date( string $value ): bool {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}
}
