<?php
/**
 * The detail view (SPEC F3, §13).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\DetailView;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use WC_Webhook;
use WP_UnitTestCase;

/**
 * Covers DetailView.
 */
class DetailViewTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB -- Test cleanup.
		Installer::install_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB -- Test cleanup.
		delete_option( 'perfwhlog_db_version' );
		delete_option( Settings::BODIES );
		parent::tear_down();
	}

	/**
	 * Insert a row and render its view.
	 *
	 * @param array<string,mixed> $row Overrides.
	 */
	private function view( array $row = array() ): string {
		$id = DeliveryTable::insert(
			array_merge(
				array(
					'created_gmt'  => gmdate( 'Y-m-d H:i:s' ),
					'webhook_id'   => 999999,
					'webhook_name' => 'Gone hook',
					'topic'        => 'order.created',
					'host'         => 'example.test',
					'path'         => '/hook',
					'code'         => 200,
					'duration_ms'  => 42,
					'result'       => DeliveryTable::RESULT_DELIVERED,
				),
				$row
			)
		);
		return $this->render( $id );
	}

	private function render( int $id ): string {
		ob_start();
		DetailView::render( $id );
		return (string) ob_get_clean();
	}

	public function test_failed_row_shows_fields_cause_fix_and_link(): void {
		$hook = new WC_Webhook();
		$hook->set_name( 'Live hook' );
		$hook->set_topic( 'order.created' );
		$hook->set_delivery_url( 'https://example.test/hook' );
		$hook->set_status( 'active' );
		$hook->save();

		$html = $this->view(
			array(
				'webhook_id'   => $hook->get_id(),
				'webhook_name' => 'Live hook',
				'code'         => 410,
				'result'       => DeliveryTable::RESULT_FAILED,
			)
		);
		foreach ( array( 'Live hook', 'Active', 'order.created', 'example.test/hook', '410', '42 ms', 'Failed (410)', 'How to fix it:', 'edit-webhook=' . $hook->get_id(), 'https://performantweb.com/guides/webhook-log/gone/', 'Learn more' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
	}

	public function test_deleted_webhook_shows_name_and_no_edit_link(): void {
		$html = $this->view();
		$this->assertStringContainsString( 'Gone hook', $html );
		$this->assertStringContainsString( 'deleted', $html );
		$this->assertStringNotContainsString( 'edit-webhook', $html );
		$this->assertStringNotContainsString( 'How to fix it', $html, 'a delivered row has no cause block' );
	}

	public function test_bodies_off_names_the_setting(): void {
		$html = $this->view();
		$this->assertStringContainsString( 'Not stored: bodies are off for this topic', $html );
		$this->assertStringContainsString( 'tab=settings', $html );
	}

	public function test_stored_body_is_escaped_in_pre(): void {
		$html = $this->view( array( 'request_body' => '<script>alert(1)</script>' ) );
		$this->assertStringContainsString( '<pre>&lt;script&gt;alert(1)&lt;/script&gt;</pre>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	public function test_unknown_id_says_so(): void {
		$html = $this->render( 123456 );
		$this->assertStringContainsString( 'That log entry no longer exists.', $html );
		$this->assertStringContainsString( 'Back to the log', $html );
	}
}
