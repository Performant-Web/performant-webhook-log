<?php
/**
 * The notice that WooCommerce switched a webhook off, on our screen only (SPEC §8 F4, §9 component 11).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Never hooked to admin_notices: ListScreen calls render() above its table.
 */
final class DisabledNotice {

	public const ACTION = 'perfwhlog_dismiss_disabled';

	/**
	 * Print one notice per webhook that is switched off now and whose newest "Disabled" row isn't dismissed.
	 */
	public static function render(): void {
		$webhooks  = ListScreen::webhooks();
		$dismissed = Settings::dismissed_disabled();
		$seen      = array();
		$rows      = array();
		foreach ( DeliveryTable::latest_disabled( 20 ) as $row ) {
			$id = (int) $row['webhook_id'];
			if ( isset( $seen[ $id ] ) ) {
				continue; // Only the newest row per webhook counts.
			}
			$seen[ $id ] = true;
			if ( isset( $webhooks[ $id ] ) && 'disabled' === $webhooks[ $id ]['status'] && ! in_array( (int) $row['id'], $dismissed, true ) ) {
				$rows[ $id ] = $row;
			}
		}
		if ( array() === $rows ) {
			return;
		}
		foreach ( $rows as $id => $row ) {
			self::print_notice( $row, $webhooks[ $id ]['name'], null === $row['last_code'] ? null : (int) $row['last_code'] );
		}
	}

	/**
	 * One notice.
	 *
	 * @param array<string,mixed> $row  The "Disabled" row.
	 * @param string              $name The webhook's current name.
	 * @param int|null            $code The last failed answer.
	 */
	private static function print_notice( array $row, string $name, ?int $code ): void {
		$count = (int) $row['error'];
		$last  = null === $code ? __( 'no answer', 'performant-webhook-log' ) : (string) $code;
		/* translators: 1: webhook name, 2: number of failed deliveries, 3: response code or "no answer". */
		$text  = sprintf( __( 'WooCommerce switched off %1$s after %2$s failed deliveries. Last answer: %3$s.', 'performant-webhook-log' ), $name, number_format_i18n( $count ), $last );
		$edit  = admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks&edit-webhook=' . (int) $row['webhook_id'] );
		$guide = CauseMap::GUIDES . 'disabled/';
		$out   = esc_html( $text ) . ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit in WooCommerce', 'performant-webhook-log' ) . '</a>'
			. ' | <a href="' . esc_url( $guide ) . '">' . esc_html__( 'Learn more', 'performant-webhook-log' ) . '</a>'
			. ' | <a href="' . esc_url( self::dismiss_url( (int) $row['id'] ) ) . '">' . esc_html__( 'Dismiss', 'performant-webhook-log' ) . '</a>';
		echo '<div class="notice notice-warning inline perfwhlog-disabled"><p>' . $out . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Every part is escaped above.
	}

	/**
	 * The dismiss link for a row.
	 *
	 * @param int $row_id The "Disabled" row's id.
	 */
	public static function dismiss_url( int $row_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&row=' . $row_id ), 'perfwhlog_dismiss_' . $row_id );
	}

	/**
	 * The admin-post handler: check the nonce and capability, remember the dismissal, go back to our screen.
	 *
	 * @param bool $redirect Whether to redirect and exit (tests pass false).
	 */
	public static function handle_dismiss( bool $redirect = true ): void {
		$row = absint( $_GET['row'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked below.
		if ( ! current_user_can( ListScreen::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'performant-webhook-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'perfwhlog_dismiss_' . $row );
		if ( $row > 0 ) {
			Settings::dismiss_disabled( $row );
		}
		if ( $redirect ) {
			wp_safe_redirect( ListScreen::url() );
			exit;
		}
	}
}
