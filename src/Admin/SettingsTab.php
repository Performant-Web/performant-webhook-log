<?php
/**
 * The Settings tab: bodies per topic, retention, keep data (SPEC §9 component 12, F5, F6, F9).
 *
 * @package Performant\WebhookLog
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WooCommerce's own table, one query, no user input.

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Settings\Settings;

/**
 * Reads and writes only through Settings. One form, one admin-post handler.
 */
final class SettingsTab {

	public const ACTION = 'perfwhlog_save_settings';
	public const NONCE  = 'perfwhlog_settings';

	/**
	 * The tab's URL.
	 */
	public static function url(): string {
		return add_query_arg( 'tab', 'settings', ListScreen::url() );
	}

	/**
	 * WooCommerce's own topics, in the order it lists them. It keeps them in an admin view, not in a function.
	 */
	private const WOOCOMMERCE_TOPICS = array(
		'coupon.created',
		'coupon.updated',
		'coupon.deleted',
		'coupon.restored',
		'customer.created',
		'customer.updated',
		'customer.deleted',
		'order.created',
		'order.updated',
		'order.deleted',
		'order.restored',
		'product.created',
		'product.updated',
		'product.deleted',
		'product.restored',
		'product.published',
	);

	/**
	 * The topics to list (F5): WooCommerce's (not the generic "action"), then the topic of every existing webhook
	 * and any topic already switched on, alphabetically.
	 *
	 * @return string[]
	 */
	public static function topics(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		$topics = array_keys( (array) apply_filters( 'woocommerce_webhook_topics', array_fill_keys( self::WOOCOMMERCE_TOPICS, '' ) ) );
		$topics = array_diff( array_map( 'strval', $topics ), array( '', 'action' ) );

		$rest = array_diff( array_unique( array_merge( self::webhook_topics(), Settings::bodies_topics() ) ), $topics );
		sort( $rest );
		return array_merge( $topics, $rest );
	}

	/**
	 * The topic of every webhook.
	 *
	 * @return string[]
	 */
	private static function webhook_topics(): array {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$topics = $wpdb->get_col( "SELECT DISTINCT topic FROM {$wpdb->prefix}wc_webhooks WHERE topic <> ''" );
		$wpdb->suppress_errors( false );
		return array_map( 'strval', is_array( $topics ) ? $topics : array() );
	}

	/**
	 * Print the tab.
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'performant-webhook-log' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::NONCE );
		self::bodies_section();
		self::retention_section();
		echo '<h2>' . esc_html__( 'When the plugin is deleted', 'performant-webhook-log' ) . '</h2>';
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( Settings::keep_data(), true, false ) . '> '
			. esc_html__( 'Keep the log and settings when the plugin is deleted', 'performant-webhook-log' ) . '</label></p>';
		submit_button();
		echo '</form>';
	}

	/**
	 * The warning, one box per topic and the delete button.
	 */
	private static function bodies_section(): void {
		echo '<h2>' . esc_html__( 'Message bodies', 'performant-webhook-log' ) . '</h2>';
		echo '<p>' . esc_html__( 'Message bodies can hold names, addresses and email addresses. When stored, email addresses, long numbers such as card numbers, and token-like strings are masked, and bodies are cut to 8 KB and cleared after 7 days. Masking is best-effort: names and addresses remain.', 'performant-webhook-log' ) . '</p>';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Store bodies', 'performant-webhook-log' ) . '</legend>';
		foreach ( self::topics() as $topic ) {
			echo '<p><label><input type="checkbox" name="bodies[]" value="' . esc_attr( $topic ) . '"' . checked( Settings::bodies_on( $topic ), true, false ) . '> '
				. esc_html__( 'Store bodies', 'performant-webhook-log' ) . ': <code>' . esc_html( $topic ) . '</code></label></p>';
		}
		echo '</fieldset>';
		echo '<p><button type="button" class="button" id="perfwhlog-delete-bodies" hidden>' . esc_html__( 'Delete stored bodies now', 'performant-webhook-log' ) . '</button> <span id="perfwhlog-delete-bodies-result" role="status"></span></p>';
	}

	/**
	 * The retention choice.
	 */
	private static function retention_section(): void {
		echo '<h2>' . esc_html__( 'Retention', 'performant-webhook-log' ) . '</h2>';
		echo '<p><label for="perfwhlog-retention">' . esc_html__( 'Keep the log for', 'performant-webhook-log' ) . '</label> <select name="retention" id="perfwhlog-retention">';
		foreach ( Settings::RETENTION_CHOICES as $days ) {
			/* translators: %d: number of days. */
			$text = sprintf( _n( '%d day', '%d days', $days, 'performant-webhook-log' ), $days );
			echo '<option value="' . esc_attr( (string) $days ) . '"' . selected( Settings::retention_days(), $days, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p><p class="description">' . esc_html__( 'Never more than the newest 10,000 deliveries.', 'performant-webhook-log' ) . '</p>';
	}

	/**
	 * The admin-post handler: capability, nonce, save, back to the tab.
	 *
	 * @param bool $redirect Whether to redirect and exit (tests pass false).
	 */
	public static function handle_save( bool $redirect = true ): void {
		if ( ! current_user_can( ListScreen::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-webhook-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$bodies = isset( $_POST['bodies'] ) && is_array( $_POST['bodies'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['bodies'] ) ) : array();
		Settings::set_bodies_topics( $bodies );
		Settings::set_retention_days( absint( $_POST['retention'] ?? 0 ) );
		Settings::set_keep_data( ! empty( $_POST['keep_data'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $redirect ) {
			wp_safe_redirect( add_query_arg( 'saved', '1', self::url() ) );
			exit;
		}
	}
}
