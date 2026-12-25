<?php
/**
 * The list table of deliveries.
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
 * A native WordPress table, rendered by PHP from DeliveryTable::query() (SPEC §9 component 11).
 */
final class DeliveryListTable extends WP_List_Table {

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
	 * Set up the table.
	 *
	 * @param array<string,mixed> $filters The filters, including page.
	 */
	public function __construct( array $filters ) {
		parent::__construct(
			array(
				'singular' => 'delivery',
				'plural'   => 'deliveries',
				'ajax'     => false,
			)
		);
		$this->filters  = $filters;
		$this->filtered = array() !== array_diff_key( $filters, array( 'page' => 1 ) );
	}

	/**
	 * Column slug => title.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'time'        => __( 'Time', 'performant-webhook-log' ),
			'webhook'     => __( 'Webhook', 'performant-webhook-log' ),
			'topic'       => __( 'Topic', 'performant-webhook-log' ),
			'destination' => __( 'Destination', 'performant-webhook-log' ),
			'result'      => __( 'Result', 'performant-webhook-log' ),
			'duration'    => __( 'Duration', 'performant-webhook-log' ),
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
	 * The Time cell links to the detail view.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_time( $item ): string {
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $item['created_gmt'] . ' UTC' ) );
		$url  = add_query_arg(
			array(
				'page'     => ListScreen::SLUG,
				'delivery' => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);
		return '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $time ) . '</a>';
	}

	/**
	 * Webhook name.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_webhook( $item ): string {
		$name = (string) $item['webhook_name'];
		return esc_html( '' === $name ? __( '(no name)', 'performant-webhook-log' ) : $name );
	}

	/**
	 * Topic.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_topic( $item ): string {
		return esc_html( (string) $item['topic'] );
	}

	/**
	 * Host and path.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_destination( $item ): string {
		return esc_html( $item['host'] . $item['path'] );
	}

	/**
	 * The result wording, and a mark on a resend.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_result( $item ): string {
		$label = DeliveryTable::result_label( $item );
		if ( ! empty( $item['resend_of'] ) ) {
			$label .= ' · ' . __( 'Resend', 'performant-webhook-log' );
		}
		return esc_html( $label );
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
	 * The empty states (SPEC F2).
	 */
	public function no_items(): void {
		if ( $this->filtered ) {
			esc_html_e( 'No items found.', 'performant-webhook-log' );
			echo ' <a href="' . esc_url( ListScreen::url() ) . '">' . esc_html__( 'Clear filters', 'performant-webhook-log' ) . '</a>';
			return;
		}
		esc_html_e( 'Each webhook WooCommerce sends is listed here: when, where, the answer and how long it took. Nothing has been sent yet.', 'performant-webhook-log' );
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks' ) ) . '">' . esc_html__( 'Go to WooCommerce webhooks', 'performant-webhook-log' ) . '</a>';
	}
}
