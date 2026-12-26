<?php
/**
 * The Log tab: WooCommerce → Webhook Log (SPEC §9 component 11, F2).
 *
 * @package Performant\WebhookLog
 */

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters in the URL (F2).
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WooCommerce's own table, one query, no user input.

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Menu entry, filters and the table. Nothing loads on other screens: only the menu callback is hooked.
 */
final class ListScreen {

	public const SLUG       = 'perfwhlog';
	public const CAPABILITY = 'manage_woocommerce';

	/**
	 * Webhook id => name and status, for the rest of the request.
	 *
	 * @var array<int,array{name:string,status:string}>|null
	 */
	private static ?array $webhooks = null;

	/**
	 * The screen's URL.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Add the menu entry: under WooCommerce, or under Tools when WooCommerce is not active.
	 */
	public static function register_menu(): void {
		$title = __( 'Webhook Log', 'performant-webhook-log' );
		if ( self::woocommerce_active() ) {
			add_submenu_page( 'woocommerce', $title, $title, self::CAPABILITY, self::SLUG, array( self::class, 'render_page' ) );
			return;
		}
		add_management_page( $title, $title, 'manage_options', self::SLUG, array( self::class, 'render_page' ) );
	}

	/**
	 * Whether WooCommerce is loaded.
	 */
	private static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Id => name and status of every webhook, from one query on WooCommerce's table.
	 *
	 * @return array<int,array{name:string,status:string}>
	 */
	public static function webhooks(): array {
		if ( null === self::$webhooks ) {
			global $wpdb;
			$wpdb->suppress_errors( true );
			$rows = $wpdb->get_results( "SELECT webhook_id, name, status FROM {$wpdb->prefix}wc_webhooks ORDER BY name", ARRAY_A );
			$wpdb->suppress_errors( false );

			self::$webhooks = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				self::$webhooks[ (int) $row['webhook_id'] ] = array(
					'name'   => (string) $row['name'],
					'status' => (string) $row['status'],
				);
			}
		}
		return self::$webhooks;
	}

	/**
	 * The menu callback. WordPress passes an empty string through do_action(), so it can't call render() directly.
	 */
	public static function render_page(): void {
		self::render();
	}

	/**
	 * Print the screen.
	 *
	 * @param bool|null $woocommerce Whether WooCommerce is active; null to detect (tests pass it).
	 */
	public static function render( ?bool $woocommerce = null ): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Webhook Log', 'performant-webhook-log' ) . '</h1>';
		$tab      = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$settings = 'settings' === $tab;
		$incoming = 'incoming' === $tab;
		$tabs     = array(
			array( __( 'Log', 'performant-webhook-log' ), self::url(), ! $settings && ! $incoming ),
			array( __( 'Incoming', 'performant-webhook-log' ), IncomingTab::url(), $incoming ),
			array( __( 'Settings', 'performant-webhook-log' ), SettingsTab::url(), $settings ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $item ) {
			echo '<a class="nav-tab' . ( $item[2] ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $item[1] ) . '">' . esc_html( $item[0] ) . '</a>';
		}
		echo '</nav>';

		if ( ! ( $woocommerce ?? self::woocommerce_active() ) ) {
			echo '<p>' . esc_html__( 'WooCommerce is not active, so no webhooks are being sent or logged. The log is kept and nothing is deleted.', 'performant-webhook-log' ) . '</p></div>';
			return;
		}

		if ( $incoming ) {
			IncomingTab::render();
			echo '</div>';
			return;
		}

		if ( $settings ) {
			SettingsTab::render();
			echo '</div>';
			return;
		}

		$delivery = absint( $_GET['delivery'] ?? 0 );
		if ( $delivery > 0 ) {
			DisabledNotice::render();
			DetailView::render( $delivery );
			echo '</div>';
			return;
		}

		$filters = self::filters();
		$table   = new DeliveryListTable( $filters );
		$failed  = DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$table->prepare_items();

		// A missing table shows up as a database error on our own queries: only then look for it (no extra query otherwise).
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			$error = Installer::ensure_table();
			if ( null !== $error ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Try again', 'performant-webhook-log' ) . '</a></p></div></div>';
				return;
			}
		}

		DisabledNotice::render();
		self::failed_count( $failed );
		self::filter_form( $filters );
		$table->display();
		Diagnostics::render_button();
		echo '</div>';
	}

	/**
	 * "<n> failed in the last 24 hours", hidden when 0.
	 *
	 * @param int $failed The count.
	 */
	private static function failed_count( int $failed ): void {
		if ( $failed > 0 ) {
			/* translators: %s: number of failed deliveries. */
			$text = _n( '%s failed in the last 24 hours', '%s failed in the last 24 hours', $failed, 'performant-webhook-log' );
			echo '<p><strong>' . esc_html( sprintf( $text, number_format_i18n( $failed ) ) ) . '</strong></p>';
		}
	}

	/**
	 * The valid filters from the URL, plus the page. Invalid values are ignored.
	 *
	 * @return array<string,mixed>
	 */
	public static function filters(): array {
		$filters = array( 'page' => max( 1, absint( $_GET['paged'] ?? 1 ) ) );

		$result = isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
		if ( in_array( $result, array( 'delivered', 'failed', 'disabled' ), true ) ) {
			$filters['result'] = $result;
		}
		$webhook = absint( $_GET['webhook'] ?? 0 );
		if ( $webhook > 0 ) {
			$filters['webhook_id'] = $webhook;
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				$filters[ $key ] = $value;
			}
		}
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		if ( '' !== $search ) {
			$filters['search'] = $search;
		}
		return $filters;
	}

	/**
	 * The GET form: every filter ends up in the URL.
	 *
	 * @param array<string,mixed> $filters The current filters.
	 */
	private static function filter_form( array $filters ): void {
		$results = array(
			''          => __( 'All results', 'performant-webhook-log' ),
			'delivered' => __( 'Delivered', 'performant-webhook-log' ),
			'failed'    => __( 'Failed', 'performant-webhook-log' ),
			'disabled'  => __( 'Disabled', 'performant-webhook-log' ),
		);

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<p class="search-box"><label class="screen-reader-text" for="perfwhlog-search">' . esc_html__( 'Search', 'performant-webhook-log' ) . '</label>';
		echo '<input type="search" id="perfwhlog-search" name="s" value="' . esc_attr( (string) ( $filters['search'] ?? '' ) ) . '"></p>';

		echo '<div class="tablenav top"><div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="perfwhlog-result">' . esc_html__( 'Result', 'performant-webhook-log' ) . '</label><select name="result" id="perfwhlog-result">';
		foreach ( $results as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $filters['result'] ?? '', $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';

		echo '<label class="screen-reader-text" for="perfwhlog-webhook">' . esc_html__( 'Webhook', 'performant-webhook-log' ) . '</label><select name="webhook" id="perfwhlog-webhook">';
		echo '<option value="0">' . esc_html__( 'All webhooks', 'performant-webhook-log' ) . '</option>';
		foreach ( self::webhooks() as $id => $webhook ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $filters['webhook_id'] ?? 0, $id, false ) . '>' . esc_html( $webhook['name'] ) . '</option>';
		}
		echo '</select>';

		foreach ( array(
			'from' => __( 'From', 'performant-webhook-log' ),
			'to'   => __( 'To', 'performant-webhook-log' ),
		) as $key => $label ) {
			echo '<label for="perfwhlog-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label> ';
			echo '<input type="date" id="perfwhlog-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) ( $filters[ $key ] ?? '' ) ) . '"> ';
		}
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Filter', 'performant-webhook-log' ) . '">';
		echo '</div></div></form>';
	}
}
