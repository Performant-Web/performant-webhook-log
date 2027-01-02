<?php
/**
 * Tests for the "switched off" notice.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\DisabledNotice;
use Performant\WebhookLog\Admin\ListScreen;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use WC_Webhook;
use WPDieException;

/**
 * SPEC §8 F4.
 */
class DisabledNoticeTest extends WebhookLabTestCase {

	public function tear_down(): void {
		delete_option( Settings::DISMISSED );
		perfwhlog_accessible( new \ReflectionProperty( ListScreen::class, 'webhooks' ) )->setValue( null, null );
		unset( $_GET['row'], $_REQUEST['_wpnonce'], $_GET['_wpnonce'] );
		parent::tear_down();
	}

	/** A webhook that failed until WooCommerce switched it off. */
	private function disabled_webhook(): WC_Webhook {
		perfwhlog_lab_max_failures( 3 );
		$webhook = perfwhlog_lab_webhook( 'order.created', 'https://fail.lab.test/hook', 'active', 'Lab webhook' );
		$order   = wc_create_order();
		for ( $i = 0; $i < 5; $i++ ) {
			perfwhlog_lab_deliver( $webhook, $order->get_id() );
		}
		return $webhook;
	}

	/** The notice's HTML, with a fresh webhook map. */
	private function notice(): string {
		perfwhlog_accessible( new \ReflectionProperty( ListScreen::class, 'webhooks' ) )->setValue( null, null );
		ob_start();
		DisabledNotice::render();
		return (string) ob_get_clean();
	}

	/** The id of the only "Disabled" row. */
	private function row_id(): int {
		$rows = DeliveryTable::latest_disabled();
		$this->assertCount( 1, $rows );
		return (int) $rows[0]['id'];
	}

	/**
	 * Dismiss as the current user with the given nonce.
	 *
	 * @param int    $row   The row id.
	 * @param string $nonce The nonce.
	 */
	private function dismiss( int $row, string $nonce ): void {
		$_GET['row']          = (string) $row;
		$_REQUEST['_wpnonce'] = $nonce;
		DisabledNotice::handle_dismiss( false );
	}

	public function test_notice_text(): void {
		$this->disabled_webhook();
		$html = $this->notice();
		$this->assertStringContainsString( 'WooCommerce switched off Lab webhook after 5 failed deliveries. Last answer: 500.', $html );
		$this->assertStringContainsString( 'notice notice-warning inline', $html );
		$this->assertStringContainsString( 'Edit in WooCommerce', $html );
	}

	public function test_dismiss_hides_it(): void {
		$this->disabled_webhook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$row = $this->row_id();
		$this->dismiss( $row, wp_create_nonce( 'perfwhlog_dismiss_' . $row ) );
		$this->assertSame( array( $row ), Settings::dismissed_disabled() );
		$this->assertSame( '', $this->notice() );
	}

	public function test_active_again_hides_it(): void {
		$webhook = $this->disabled_webhook();
		$webhook->set_status( 'active' );
		$webhook->save();
		$this->assertSame( '', $this->notice() );
	}

	public function test_bad_nonce_changes_nothing(): void {
		$this->disabled_webhook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->expectException( WPDieException::class );
		try {
			$this->dismiss( $this->row_id(), 'bad' );
		} finally {
			$this->assertSame( array(), Settings::dismissed_disabled() );
		}
	}

	public function test_customer_changes_nothing(): void {
		$this->disabled_webhook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$row = $this->row_id();
		try {
			$this->dismiss( $row, wp_create_nonce( 'perfwhlog_dismiss_' . $row ) );
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), Settings::dismissed_disabled() );
		}
	}

	public function test_nothing_on_admin_notices(): void {
		$this->disabled_webhook();
		set_current_screen( 'dashboard' );
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's hook.
		$this->assertStringNotContainsString( 'switched off', (string) ob_get_clean() );
		$this->assertFalse( has_action( 'admin_notices', array( DisabledNotice::class, 'render' ) ) );
	}

	public function test_query_budget_with_many_rows(): void {
		$this->disabled_webhook();
		global $wpdb;
		$table = DeliveryTable::name();
		$wpdb->query( "INSERT INTO {$table} (created_gmt, webhook_id, webhook_name, topic, host, path, code, duration_ms, result, error) SELECT created_gmt, webhook_id, webhook_name, topic, host, path, 500, 1, 2, '' FROM {$table} a JOIN (SELECT 1 n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10) b LIMIT 100" ); // phpcs:ignore WordPress.DB
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['page'] = ListScreen::SLUG;
		// A real install has the autoloaded version option, which the readers consult without a query.
		add_option( 'perfwhlog_db_version', \Performant\WebhookLog\Lifecycle\Installer::DB_VERSION, '', true );
		get_option( 'perfwhlog_db_version' );
		$before = $wpdb->num_queries;
		ob_start();
		ListScreen::render( true );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'switched off', $html );
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}
}
