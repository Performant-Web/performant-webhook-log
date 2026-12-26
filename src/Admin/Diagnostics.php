<?php
/**
 * Copy diagnostics: the support text, its REST route and its Site Health section (CORE C8).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use Performant\WebhookLog\Incoming\KnownPaths;
use Performant\WebhookLog\Store\Retention;
use WP_REST_Server;

/**
 * Builds plain text with nothing personal in it: no URLs beyond the home URL's scheme and host, no names, paths,
 * headers or bodies. It makes no HTTP request.
 */
final class Diagnostics {

	private const LAST_ROWS = 20;

	/**
	 * Register the route (on rest_api_init).
	 */
	public static function register_route(): void {
		register_rest_route(
			'performant-webhook-log/v1',
			'/diagnostics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'respond' ),
				'permission_callback' => array( \Performant\WebhookLog\Rest\Routes::class, 'can_manage' ),
			)
		);
	}

	/**
	 * The route's answer.
	 *
	 * @return array{text: string}
	 */
	public static function respond(): array {
		return array( 'text' => self::text() );
	}

	/**
	 * The button, hidden until the script runs. It runs no query.
	 */
	public static function render_button(): void {
		echo '<p><button type="button" class="button" id="perfwhlog-copy-diagnostics" hidden>' . esc_html__( 'Copy diagnostics', 'performant-webhook-log' ) . '</button></p>';
		echo '<textarea id="perfwhlog-diagnostics-text" class="large-text code" rows="12" readonly hidden aria-label="' . esc_attr__( 'Diagnostics', 'performant-webhook-log' ) . '"></textarea>';
	}

	/**
	 * The Site Health → Info section.
	 *
	 * @param mixed $info The sections so far.
	 * @return mixed
	 */
	public static function site_health( $info ) {
		if ( ! is_array( $info ) || ! current_user_can( 'manage_options' ) ) {
			return $info;
		}
		$fields = array();
		foreach ( self::sections() as $heading => $lines ) {
			$fields[ sanitize_key( $heading ) ] = array(
				'label' => $heading,
				'value' => implode( "\n", $lines ),
			);
		}
		$info['performant-webhook-log'] = array(
			'label'  => __( 'Performant Webhook Log', 'performant-webhook-log' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The whole text.
	 */
	public static function text(): string {
		$out = array();
		foreach ( self::sections() as $heading => $lines ) {
			$out[] = '== ' . $heading . ' ==';
			$out   = array_merge( $out, $lines, array( '' ) );
		}
		return rtrim( implode( "\n", $out ) ) . "\n";
	}

	/**
	 * Heading => lines.
	 *
	 * @return array<string,array<int,string>>
	 */
	private static function sections(): array {
		$webhooks = self::webhook_counts();
		return array(
			'Environment'              => self::environment(),
			'Settings'                 => self::settings(),
			'Active plugins and theme' => self::plugins(),
			'Scheduling'               => self::scheduling(),
			'Webhooks'                 => null === $webhooks ? array( 'WooCommerce is not active.' ) : self::pairs( $webhooks ),
			'Log'                      => self::log(),
			'Last 20 rows'             => self::last_rows(),
			'Problems detected'        => self::problems( $webhooks ),
		);
	}

	/**
	 * Versions and the home URL's scheme and host.
	 *
	 * @return array<int,string>
	 */
	private static function environment(): array {
		global $wpdb;
		$home = (array) wp_parse_url( home_url() );
		$wc   = defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'not active';
		$srv  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		return self::pairs(
			array(
				'WordPress'        => get_bloginfo( 'version' ),
				'PHP'              => PHP_VERSION,
				'Database server'  => (string) $wpdb->db_version(),
				'Web server'       => $srv,
				'WooCommerce'      => $wc,
				'Plugin version'   => defined( 'PERFWHLOG_VERSION' ) ? PERFWHLOG_VERSION : 'unknown',
				'Database version' => (string) get_option( 'perfwhlog_db_version', 'none' ),
				'Multisite'        => self::yes_no( is_multisite() ),
				'Home URL'         => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			)
		);
	}

	/**
	 * Our settings.
	 *
	 * @return array<int,string>
	 */
	private static function settings(): array {
		$topics = Settings::bodies_topics();
		return self::pairs(
			array(
				'Retention days'         => (string) Settings::retention_days(),
				'Topics with bodies on'  => $topics ? implode( ', ', $topics ) : 'none',
				'Keep data on uninstall' => self::yes_no( Settings::keep_data() ),
				'Incoming paths watched' => count( KnownPaths::known() ) . ' known, ' . count( KnownPaths::owner() ) . ' added',
			)
		);
	}

	/**
	 * Names and versions of active plugins and the theme.
	 *
	 * @return array<int,string>
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		$lines  = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( $file, $active, true ) ) {
				$lines[] = 'Plugin: ' . $data['Name'] . ' ' . $data['Version'];
			}
		}
		$theme   = wp_get_theme();
		$lines[] = 'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
		return $lines;
	}

	/**
	 * Clean-up schedule.
	 *
	 * @return array<int,string>
	 */
	private static function scheduling(): array {
		$next = wp_next_scheduled( Installer::CLEANUP );
		return self::pairs(
			array(
				'Next clean-up (UTC)' => $next ? gmdate( 'Y-m-d H:i:s', $next ) : 'not scheduled',
				'DISABLE_WP_CRON set' => self::yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
				'Clean-up lock held'  => self::yes_no( (bool) get_transient( Retention::LOCK ) ),
			)
		);
	}

	/**
	 * WooCommerce webhooks by status, or null when WooCommerce is not active.
	 *
	 * @return array<string,string>|null
	 */
	private static function webhook_counts(): ?array {
		if ( ! class_exists( 'WC_Data_Store' ) ) {
			return null;
		}
		try {
			$store = \WC_Data_Store::load( 'webhook' );
			$out   = array();
			foreach ( array( 'active', 'paused', 'disabled' ) as $status ) {
				$ids            = $store->search_webhooks(
					array(
						'status' => $status,
						'return' => 'ids',
						'limit'  => -1,
					)
				);
				$out[ $status ] = (string) count( (array) $ids );
			}
			return $out;
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Row counts.
	 *
	 * @return array<int,string>
	 */
	private static function log(): array {
		return self::pairs(
			array(
				'Total rows'                  => (string) DeliveryTable::count(),
				'Incoming rows'               => (string) DeliveryTable::count_incoming(),
				'Failed in the last 24 hours' => (string) DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ),
				'Rows with bodies stored'     => (string) DeliveryTable::count_with_bodies(),
			)
		);
	}

	/**
	 * The newest rows, non-identifying columns only.
	 *
	 * @return array<int,string>
	 */
	private static function last_rows(): array {
		$result = DeliveryTable::query( array( 'page' => 1 ) );
		$lines  = array();
		foreach ( array_slice( $result['rows'], 0, self::LAST_ROWS ) as $row ) {
			$lines[] = sprintf(
				'#%d | %s UTC | %s | %s | code %s | %s ms | %s | %s',
				(int) $row['id'],
				$row['created_gmt'],
				$row['topic'],
				$row['host'],
				$row['code'] ?? '-',
				$row['duration_ms'] ?? '-',
				DeliveryTable::result_label( $row ),
				(string) ( $row['error'] ?? '' )
			);
		}
		return $lines ? $lines : array( 'No rows.' );
	}

	/**
	 * Known problems, each with cause and fix.
	 *
	 * @param array<string,string>|null $webhooks Counts by status, null without WooCommerce.
	 * @return array<int,string>
	 */
	private static function problems( ?array $webhooks ): array {
		$lines = array();
		if ( null === $webhooks ) {
			$lines[] = 'WooCommerce is not active, so nothing is logged.';
		} elseif ( (int) $webhooks['disabled'] > 0 ) {
			$lines[] = 'WooCommerce switched off a webhook after failed deliveries. Fix the receiver, then set the webhook to Active in WooCommerce → Settings → Advanced → Webhooks.';
		}
		if ( ! wp_next_scheduled( Installer::CLEANUP ) ) {
			$lines[] = 'The nightly clean-up is not scheduled. Deactivate and activate the plugin.';
		}
		return $lines ? $lines : array( 'None.' );
	}

	/**
	 * "Label: value" lines.
	 *
	 * @param array<string,string> $pairs Label => value.
	 * @return array<int,string>
	 */
	private static function pairs( array $pairs ): array {
		$lines = array();
		foreach ( $pairs as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		return $lines;
	}

	/**
	 * "yes" or "no".
	 *
	 * @param bool $value The flag.
	 */
	private static function yes_no( bool $value ): string {
		return $value ? 'yes' : 'no';
	}
}
