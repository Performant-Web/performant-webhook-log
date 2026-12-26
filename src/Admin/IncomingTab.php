<?php
/**
 * The Incoming tab: list, filters and the one-call view (SPEC §9 component 19, F11).
 *
 * @package Performant\WebhookLog
 */

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters in the URL (F11).

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Incoming\KnownPaths;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Reads DeliveryTable directly in PHP, as the Log tab does. Delete goes through the REST route (needs JS).
 */
final class IncomingTab {

	/** Query args the one-call view's back link keeps. */
	public const KEEP_ARGS = array( 'path', 'result', 'from', 'to', 'paged' );

	/**
	 * The tab's URL.
	 */
	public static function url(): string {
		return add_query_arg( 'tab', 'incoming', ListScreen::url() );
	}

	/**
	 * The paths this site watches.
	 *
	 * @return string[]
	 */
	public static function watched(): array {
		return array_values( array_unique( array_merge( KnownPaths::known(), KnownPaths::owner() ) ) );
	}

	/**
	 * Print the tab's content (inside the screen's wrap).
	 */
	public static function render(): void {
		$call = absint( $_GET['call'] ?? 0 );
		if ( $call > 0 ) {
			self::render_call( $call );
			return;
		}

		$filters = self::filters();
		$table   = new IncomingListTable( $filters, self::watched() );
		$failed  = DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), DeliveryTable::DIRECTION_INCOMING );
		$table->prepare_items();

		// A missing table shows up as a database error on our own queries: only then look for it.
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			$error = Installer::ensure_table();
			if ( null !== $error ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Try again', 'performant-webhook-log' ) . '</a></p></div>';
				return;
			}
		}

		if ( isset( $_GET['deleted'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Entry deleted.', 'performant-webhook-log' ) . '</p></div>';
		}
		if ( $failed > 0 ) {
			/* translators: %s: number of failed incoming calls. */
			$text = _n( '%s failed in the last 24 hours', '%s failed in the last 24 hours', $failed, 'performant-webhook-log' );
			echo '<p><strong>' . esc_html( sprintf( $text, number_format_i18n( $failed ) ) ) . '</strong></p>';
		}
		echo '<p class="description">' . esc_html__( 'Known paths only: calls to other paths are not logged', 'performant-webhook-log' ) . '</p>';
		self::filter_form( $filters );
		$table->display();
	}

	/**
	 * The valid filters from the URL, plus the page and the direction. Invalid values are ignored.
	 *
	 * @return array<string,mixed>
	 */
	public static function filters(): array {
		$filters = array(
			'page'      => max( 1, absint( $_GET['paged'] ?? 1 ) ),
			'direction' => DeliveryTable::DIRECTION_INCOMING,
		);

		$result = isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
		if ( 'answered' === $result ) {
			$filters['result'] = 'delivered';
		} elseif ( 'failed' === $result ) {
			$filters['result'] = 'failed';
		}
		$path = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '';
		if ( in_array( $path, self::watched(), true ) ) {
			$filters['path'] = $path;
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				$filters[ $key ] = $value;
			}
		}
		return $filters;
	}

	/**
	 * The URL's own filter values (the table's `result` is the stored word, the URL's is `answered`).
	 *
	 * @return array<string,string>
	 */
	public static function url_args(): array {
		$args = array();
		foreach ( self::KEEP_ARGS as $key ) {
			if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
			}
		}
		return $args;
	}

	/**
	 * The list's URL with the filters it had.
	 */
	public static function back_url(): string {
		return add_query_arg( self::url_args(), self::url() );
	}

	/**
	 * The GET form: every filter ends up in the URL.
	 *
	 * @param array<string,mixed> $filters The current filters.
	 */
	private static function filter_form( array $filters ): void {
		$current = isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
		$results = array(
			''         => __( 'All results', 'performant-webhook-log' ),
			'answered' => __( 'Answered', 'performant-webhook-log' ),
			'failed'   => __( 'Failed', 'performant-webhook-log' ),
		);

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( ListScreen::SLUG ) . '"><input type="hidden" name="tab" value="incoming">';
		echo '<div class="tablenav top"><div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="perfwhlog-path">' . esc_html__( 'Path', 'performant-webhook-log' ) . '</label><select name="path" id="perfwhlog-path">';
		echo '<option value="">' . esc_html__( 'All paths', 'performant-webhook-log' ) . '</option>';
		foreach ( self::watched() as $path ) {
			echo '<option value="' . esc_attr( $path ) . '"' . selected( $filters['path'] ?? '', $path, false ) . '>' . esc_html( $path ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="perfwhlog-incoming-result">' . esc_html__( 'Result', 'performant-webhook-log' ) . '</label><select name="result" id="perfwhlog-incoming-result">';
		foreach ( $results as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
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

	/**
	 * The one-call view.
	 *
	 * @param int $id The row id.
	 */
	private static function render_call( int $id ): void {
		$back = '<p><a href="' . esc_url( self::back_url() ) . '">&larr; ' . esc_html__( 'Back to incoming calls', 'performant-webhook-log' ) . '</a></p>';
		$row  = DeliveryTable::get( $id, DeliveryTable::DIRECTION_INCOMING );
		if ( null === $row ) {
			echo '<p>' . esc_html__( 'This entry no longer exists.', 'performant-webhook-log' ) . '</p>' . $back; // phpcs:ignore WordPress.Security.EscapeOutput -- Built above from escaped parts.
			return;
		}
		echo $back; // phpcs:ignore WordPress.Security.EscapeOutput

		$cause = CauseMap::for_row( $row );
		if ( null !== $cause ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $cause['cause'] ) . '</p><p><strong>' . esc_html__( 'How to fix it:', 'performant-webhook-log' ) . '</strong> '
				. esc_html( $cause['fix'] ) . ' <a href="' . esc_url( $cause['url'] ) . '">' . esc_html__( 'Learn more', 'performant-webhook-log' ) . '</a></p></div>';
		}
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $row['created_gmt'] . ' UTC' ) );
		$code = empty( $row['code'] ) ? __( 'No answer', 'performant-webhook-log' ) : (string) (int) $row['code'];
		/* translators: %d: milliseconds. */
		$ms     = sprintf( __( '%d ms', 'performant-webhook-log' ), (int) $row['duration_ms'] );
		$fields = array(
			array( __( 'Time', 'performant-webhook-log' ), (string) $time ),
			array( __( 'Method', 'performant-webhook-log' ), (string) ( $row['method'] ?? '' ) ),
			array( __( 'Path', 'performant-webhook-log' ), (string) $row['path'] ),
			array( __( 'Response code', 'performant-webhook-log' ), $code ),
			array( __( 'Duration', 'performant-webhook-log' ), $ms ),
			array( __( 'Result', 'performant-webhook-log' ), DeliveryTable::result_label( $row ) ),
		);

		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $fields as $field ) {
			echo '<tr><th scope="row">' . esc_html( $field[0] ) . '</th><td>' . esc_html( $field[1] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Not stored: bodies and headers of incoming calls are never kept', 'performant-webhook-log' ) . '</p>';
		echo '<p id="perfwhlog-actions" data-id="' . esc_attr( (string) $id ) . '" data-incoming="1"></p>';
	}
}
