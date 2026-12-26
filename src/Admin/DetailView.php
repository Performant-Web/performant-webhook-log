<?php
/**
 * The detail view of one delivery (SPEC §9 component 11, F3).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Resend\Guard;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Prints one row: fields, cause and fix, bodies as plain text, and a Delete button that needs JS.
 */
final class DetailView {

	public const SCRIPT = 'perfwhlog-admin';

	/** Query args of the list that the back link keeps. */
	private const BACK_ARGS = array( 'paged', 'result', 'webhook', 'from', 'to', 's' );

	/**
	 * Load the script on our screen only, when it shows one entry.
	 *
	 * @param string $hook_suffix The admin page's hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( ! str_ends_with( $hook_suffix, '_page_' . ListScreen::SLUG ) || ! ( isset( $_GET['delivery'] ) || ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], array( 'settings', 'incoming' ), true ) ) || ! isset( $_GET['tab'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen choice.
			return;
		}
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/webhook-log.js', PERFWHLOG_FILE ), array( 'wp-a11y' ), PERFWHLOG_VERSION, true );
		wp_localize_script(
			self::SCRIPT,
			'perfwhlogAdmin',
			array(
				'root'      => esc_url_raw( rest_url( 'performant-webhook-log/v1/deliveries/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'listUrl'   => esc_url_raw( self::back_url() ),
				'incoming'  => array(
					'root'    => esc_url_raw( rest_url( 'performant-webhook-log/v1/incoming/' ) ),
					'listUrl' => esc_url_raw( add_query_arg( 'deleted', 1, IncomingTab::back_url() ) ),
				),
				'bodiesUrl' => esc_url_raw( rest_url( 'performant-webhook-log/v1/bodies' ) ),
				'diagUrl'   => esc_url_raw( rest_url( 'performant-webhook-log/v1/diagnostics' ) ),
				'entryUrl'  => esc_url_raw( add_query_arg( 'page', ListScreen::SLUG, admin_url( 'admin.php' ) ) ),
				'i18n'      => array(
					'delete'        => __( 'Delete this entry', 'performant-webhook-log' ),
					'tryAgain'      => __( 'Try again', 'performant-webhook-log' ),
					'failed'        => __( 'The entry could not be deleted.', 'performant-webhook-log' ),
					/* translators: %s: the receiver's host name. */
					'confirm'       => __( 'This sends this webhook again to %s. If the receiver already got it, it may create a duplicate, such as a second order.', 'performant-webhook-log' ),
					'sending'       => __( 'Sending…', 'performant-webhook-log' ),
					/* translators: %s: the result, such as "Delivered (200)". */
					'sentAgain'     => __( 'Sent again: %s.', 'performant-webhook-log' ),
					'viewNew'       => __( 'View the new entry', 'performant-webhook-log' ),
					'resendFailed'  => __( 'It could not be sent again.', 'performant-webhook-log' ),
					'confirmBodies' => __( 'Delete every stored message body now? The log entries stay.', 'performant-webhook-log' ),
					/* translators: %s: number of entries. */
					'bodiesDeleted' => __( 'Deleted the bodies of %s entries.', 'performant-webhook-log' ),
					'copied'        => __( 'Copied.', 'performant-webhook-log' ),
					'copyFailed'    => __( 'It could not be copied. Select the text below and copy it.', 'performant-webhook-log' ),
					'loadFailed'    => __( 'The diagnostics could not be loaded. Reload the page and try again.', 'performant-webhook-log' ),
					'bodiesFailed'  => __( 'The bodies could not be deleted.', 'performant-webhook-log' ),
				),
			)
		);
	}

	/**
	 * The list's URL with the filters it had.
	 */
	public static function back_url(): string {
		$args = array();
		foreach ( self::BACK_ARGS as $key ) {
			if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
				$args[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		return add_query_arg( $args, ListScreen::url() );
	}

	/**
	 * Print the view of one entry.
	 *
	 * @param int $id The row id.
	 */
	public static function render( int $id ): void {
		$back = '<p><a href="' . esc_url( self::back_url() ) . '">&larr; ' . esc_html__( 'Back to the log', 'performant-webhook-log' ) . '</a></p>';
		$row  = DeliveryTable::get( $id );
		if ( null === $row ) {
			echo '<p>' . esc_html__( 'That log entry no longer exists.', 'performant-webhook-log' ) . '</p>' . $back; // phpcs:ignore WordPress.Security.EscapeOutput -- Built above from escaped parts.
			return;
		}

		echo $back; // phpcs:ignore WordPress.Security.EscapeOutput
		self::cause( $row );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( self::fields( $row ) as $label => $html ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Each value is escaped where it is built.
		}
		echo '</tbody></table>';
		self::resend( $row );
		echo '<p id="perfwhlog-actions" data-id="' . esc_attr( (string) $id ) . '"></p>';
	}

	/**
	 * "Send again" when the Guard allows it (a press too soon still shows it: the route answers), else the
	 * Guard's reason (SPEC F7, F3). The button stays hidden until the script shows it: it needs the REST nonce.
	 *
	 * @param array<string,mixed> $row The stored row.
	 */
	private static function resend( array $row ): void {
		$error = Guard::check( $row );
		if ( null !== $error && 'perfwhlog_too_soon' !== $error->get_error_code() ) {
			echo '<div id="perfwhlog-resend"><p>' . esc_html( $error->get_error_message() ) . '</p></div>';
			return;
		}
		echo '<div id="perfwhlog-resend" data-id="' . esc_attr( (string) (int) $row['id'] ) . '" data-host="' . esc_attr( (string) $row['host'] ) . '">'
			. '<p><button type="button" class="button button-primary" id="perfwhlog-resend-button" hidden>' . esc_html__( 'Send again', 'performant-webhook-log' ) . '</button></p>'
			. '<p class="description">' . esc_html__( "Sent with today's data, not the stored copy. If it fails, WooCommerce counts it toward switching this webhook off, as it does any delivery.", 'performant-webhook-log' ) . '</p>'
			. '</div>';
	}

	/**
	 * Label => escaped HTML.
	 *
	 * @param array<string,mixed> $row The stored row.
	 * @return array<string,string>
	 */
	private static function fields( array $row ): array {
		$none = esc_html__( 'None stored', 'performant-webhook-log' );
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $row['created_gmt'] . ' UTC' ) );
		$code = empty( $row['code'] ) ? esc_html__( 'No answer', 'performant-webhook-log' ) : esc_html( (string) (int) $row['code'] );

		$fields = array(
			__( 'Time', 'performant-webhook-log' )        => esc_html( (string) $time ),
			__( 'Webhook', 'performant-webhook-log' )     => self::webhook( (int) $row['webhook_id'], (string) $row['webhook_name'] ),
			__( 'Topic', 'performant-webhook-log' )       => esc_html( (string) $row['topic'] ),
			__( 'Destination', 'performant-webhook-log' ) => esc_html( $row['host'] . $row['path'] ),
			__( 'Response code', 'performant-webhook-log' ) => $code,
			__( 'Duration', 'performant-webhook-log' )    => esc_html( sprintf( /* translators: %d: milliseconds. */ __( '%d ms', 'performant-webhook-log' ), (int) $row['duration_ms'] ) ),
			__( 'Result', 'performant-webhook-log' )      => esc_html( DeliveryTable::result_label( $row ) ),
		);
		if ( ! empty( $row['error'] ) ) {
			$fields[ __( 'Error', 'performant-webhook-log' ) ] = esc_html( (string) $row['error'] );
		}
		if ( ! empty( $row['resend_of'] ) ) {
			$url = add_query_arg(
				array(
					'page'     => ListScreen::SLUG,
					'delivery' => (int) $row['resend_of'],
				),
				admin_url( 'admin.php' )
			);
			/* translators: %d: id of the original entry. */
			$fields[ __( 'Resend of', 'performant-webhook-log' ) ] = '<a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Entry %d', 'performant-webhook-log' ), (int) $row['resend_of'] ) ) . '</a>';
		}
		$fields[ __( 'Headers', 'performant-webhook-log' ) ]       = self::headers( (string) $row['headers'], $none );
		$fields[ __( 'Request body', 'performant-webhook-log' ) ]  = self::body( $row['request_body'], $row );
		$fields[ __( 'Response body', 'performant-webhook-log' ) ] = self::body( $row['response_body'], $row );
		return $fields;
	}

	/**
	 * Stored name, WooCommerce status and an edit link.
	 *
	 * @param int    $id   Webhook id.
	 * @param string $name Stored name.
	 */
	private static function webhook( int $id, string $name ): string {
		$webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $id ) : null;
		$name    = '' === $name ? __( '(no name)', 'performant-webhook-log' ) : $name;
		if ( ! $webhook || 0 === (int) $webhook->get_id() ) {
			return esc_html( $name ) . ' (' . esc_html__( 'deleted', 'performant-webhook-log' ) . ')';
		}
		$labels = array(
			'active'   => __( 'Active', 'performant-webhook-log' ),
			'paused'   => __( 'Paused', 'performant-webhook-log' ),
			'disabled' => __( 'Disabled', 'performant-webhook-log' ),
		);
		$status = (string) $webhook->get_status();
		$edit   = admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks&edit-webhook=' . $id );
		return esc_html( $name ) . ' (' . esc_html( $labels[ $status ] ?? $status ) . ') <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit in WooCommerce', 'performant-webhook-log' ) . '</a>';
	}

	/**
	 * The stored headers as a two-column table.
	 *
	 * @param string $json The stored JSON.
	 * @param string $none Escaped text for "nothing".
	 */
	private static function headers( string $json, string $none ): string {
		$data   = json_decode( $json, true );
		$out    = '';
		$titles = array(
			'request'  => __( 'Request', 'performant-webhook-log' ),
			'response' => __( 'Response', 'performant-webhook-log' ),
		);
		foreach ( $titles as $key => $title ) {
			$list = is_array( $data ) && isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
			foreach ( $list as $name => $value ) {
				$out .= '<tr><td>' . esc_html( $title . ': ' . $name ) . '</td><td>' . esc_html( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ) . '</td></tr>';
			}
		}
		return '' === $out ? $none : '<table class="widefat striped"><tbody>' . $out . '</tbody></table>';
	}

	/**
	 * A body as escaped text in a pre, or the reason there is none.
	 *
	 * @param string|null         $body The stored body.
	 * @param array<string,mixed> $row  The row.
	 */
	private static function body( $body, array $row ): string {
		if ( null !== $body && '' !== $body ) {
			return '<pre>' . esc_html( (string) $body ) . '</pre>';
		}
		if ( ! Settings::bodies_on( (string) $row['topic'] ) ) {
			$settings = admin_url( 'admin.php?page=' . ListScreen::SLUG . '&tab=settings' );
			return esc_html__( 'Not stored: bodies are off for this topic.', 'performant-webhook-log' ) . ' <a href="' . esc_url( $settings ) . '">' . esc_html__( 'Settings', 'performant-webhook-log' ) . '</a>';
		}
		return esc_html__( 'Not stored: bodies were off when this was sent, or were cleared after 7 days.', 'performant-webhook-log' );
	}

	/**
	 * The cause, fix and Learn more link for a failed or disabled row.
	 *
	 * @param array<string,mixed> $row The row.
	 */
	private static function cause( array $row ): void {
		$cause = CauseMap::for_row( $row );
		if ( null === $cause ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $cause['cause'] ) . '</p><p><strong>' . esc_html__( 'How to fix it:', 'performant-webhook-log' ) . '</strong> '
			. esc_html( $cause['fix'] ) . ' <a href="' . esc_url( $cause['url'] ) . '">' . esc_html__( 'Learn more', 'performant-webhook-log' ) . '</a></p></div>';
	}
}
