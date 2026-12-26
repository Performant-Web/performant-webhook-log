<?php
/**
 * The list table of incoming calls.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Admin;

use Performant\WebhookLog\Store\DeliveryTable;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * A native WordPress table of incoming rows, rendered by PHP from DeliveryTable::query() (SPEC §9 component 19).
 */
final class IncomingListTable extends WP_List_Table {

	/**
	 * The filters, as DeliveryTable::query() takes them.
	 *
	 * @var array<string,mixed>
	 */
	private array $filters;

	/**
	 * Whether any filter is set.
	 *
	 * @var bool
	 */
	private bool $filtered;

	/**
	 * The watched paths, for the empty state.
	 *
	 * @var string[]
	 */
	private array $watched;

	/**
	 * Set up the table.
	 *
	 * @param array<string,mixed> $filters The filters, including page.
	 * @param string[]            $watched The watched paths.
	 */
	public function __construct( array $filters, array $watched ) {
		parent::__construct(
			array(
				'singular' => 'incoming call',
				'plural'   => 'incoming calls',
				'ajax'     => false,
			)
		);
		$this->filters  = $filters;
		$this->watched  = $watched;
		$this->filtered = array() !== array_diff_key(
			$filters,
			array(
				'page'      => 1,
				'direction' => 1,
			)
		);
	}

	/**
	 * Column slug => title.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'time'     => __( 'Time', 'performant-webhook-log' ),
			'method'   => __( 'Method', 'performant-webhook-log' ),
			'path'     => __( 'Path', 'performant-webhook-log' ),
			'code'     => __( 'Code', 'performant-webhook-log' ),
			'duration' => __( 'Duration', 'performant-webhook-log' ),
			'result'   => __( 'Result', 'performant-webhook-log' ),
		);
	}

	/**
	 * Load one page of rows.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$found       = DeliveryTable::query( $this->filters );
		$this->items = $found['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $found['total'],
				'per_page'    => DeliveryTable::PER_PAGE,
			)
		);
	}

	/**
	 * The Time cell links to the one-call view.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_time( $item ): string {
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $item['created_gmt'] . ' UTC' ) );
		$url  = add_query_arg( array_merge( IncomingTab::url_args(), array( 'call' => (int) $item['id'] ) ), IncomingTab::url() );
		return '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $time ) . '</a>';
	}

	/**
	 * Method.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_method( $item ): string {
		return esc_html( (string) ( $item['method'] ?? '' ) );
	}

	/**
	 * Path.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_path( $item ): string {
		return esc_html( (string) $item['path'] );
	}

	/**
	 * The code this site answered with.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_code( $item ): string {
		return empty( $item['code'] ) ? esc_html__( 'No answer', 'performant-webhook-log' ) : esc_html( (string) (int) $item['code'] );
	}

	/**
	 * Duration in milliseconds.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_duration( $item ): string {
		/* translators: %d: milliseconds. */
		return esc_html( sprintf( __( '%d ms', 'performant-webhook-log' ), (int) $item['duration_ms'] ) );
	}

	/**
	 * The result wording (rows are incoming, so "Answered" or "Failed").
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_result( $item ): string {
		$item['direction'] = DeliveryTable::DIRECTION_INCOMING;
		return esc_html( DeliveryTable::result_label( $item ) );
	}

	/**
	 * Only pagination: no bulk actions, and no nonce field in the GET URL.
	 *
	 * @param 'top'|'bottom' $which Which tablenav.
	 */
	protected function display_tablenav( $which ): void {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
		$this->pagination( $which );
		echo '</div>';
	}

	/**
	 * The empty states (SPEC F11).
	 */
	public function no_items(): void {
		if ( $this->filtered ) {
			esc_html_e( 'No calls match these filters.', 'performant-webhook-log' );
			echo ' <a href="' . esc_url( IncomingTab::url() ) . '">' . esc_html__( 'Clear filters', 'performant-webhook-log' ) . '</a>';
			return;
		}
		/* translators: %s: the watched paths, comma separated. */
		echo esc_html( sprintf( __( 'Watching these paths: %s. No calls have arrived yet.', 'performant-webhook-log' ), implode( ', ', $this->watched ) ) );
		echo ' <a href="' . esc_url( SettingsTab::url() ) . '">' . esc_html__( 'Add a path in Settings', 'performant-webhook-log' ) . '</a>';
	}
}
