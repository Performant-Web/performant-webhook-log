<?php
/**
 * Base class for tests that use the webhook lab (tests/lab/webhook-lab.php).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use WC_Install;
use WP_UnitTestCase;

/**
 * Base for lab tests.
 */
abstract class WebhookLabTestCase extends WP_UnitTestCase {

	/** Skip without WooCommerce; otherwise turn the lab on with an empty record. */
	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Webhook' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		// The test suite's roles lack WooCommerce's capabilities, which a webhook's user needs to build payloads.
		WC_Install::create_roles();
		wp_roles()->for_site();
		// A real deliveries table: latest_disabled() reads it twice in one query, which MySQL refuses on a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_deliveries_table();
		\Performant\WebhookLog\Lifecycle\Installer::install_site();
		perfwhlog_lab_on();
		perfwhlog_lab_reset();
	}

	/**
	 * Remove the lab's filters, then the webhooks the test saved and the deliveries table. The set-up's DDL commits the
	 * test's transaction, so a saved webhook outlives the rollback; the delete runs after the rollback, or the rollback
	 * would undo it.
	 */
	public function tear_down(): void {
		perfwhlog_lab_off();
		parent::tear_down();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_webhooks" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test-only cleanup of the table name.
		$this->drop_deliveries_table();
		wp_cache_flush();
	}

	private function drop_deliveries_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . \Performant\WebhookLog\Store\DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test cleanup.
	}
}
