<?php
/**
 * The Settings tab (SPEC F5, F6, F9).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Admin\SettingsTab;
use Performant\WebhookLog\Settings\Settings;
use WPDieException;

/**
 * Covers SettingsTab.
 */
class SettingsTabTest extends WebhookLabTestCase {

	public function tear_down(): void {
		delete_option( Settings::BODIES );
		delete_option( Settings::RETENTION );
		delete_option( Settings::KEEP_DATA );
		$_POST = array();
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		SettingsTab::render();
		return (string) ob_get_clean();
	}

	/**
	 * Post the form as the current user.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @param bool                $nonce  Whether to send a valid nonce.
	 */
	private function save( array $fields, bool $nonce = true ): void {
		if ( $nonce ) {
			$fields['_wpnonce'] = wp_create_nonce( SettingsTab::NONCE );
		}
		$_POST    = $fields;
		$_REQUEST = $fields;
		SettingsTab::handle_save( false );
	}

	public function test_lists_topics_unticked_with_the_warning(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		perfwhlog_lab_webhook( 'action.woocommerce_add_to_cart', 'https://ok.lab.test/hook', 'active', 'Cart' );
		$html = $this->render();

		foreach ( array( 'order.created', 'order.updated', 'customer.created', 'action.woocommerce_add_to_cart' ) as $topic ) {
			$this->assertMatchesRegularExpression( '/<input type="checkbox" name="bodies\[\]" value="' . preg_quote( $topic, '/' ) . '"\s*>/', $html, $topic );
		}
		$this->assertStringNotContainsString( 'value="action"', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]+name="bodies\[\]"[^>]*\schecked/', $html );
		$this->assertStringContainsString( 'Masking is best-effort: names and addresses remain.', $html );
		$this->assertStringContainsString( 'Never more than the newest 10,000 deliveries.', $html );
	}

	public function test_retention_offers_only_7_30_and_90(): void {
		preg_match_all( '/<option value="(\d+)"/', $this->render(), $m );
		$this->assertSame( array( '7', '30', '90' ), $m[1] );
	}

	public function test_save_stores_through_settings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save(
			array(
				'bodies'    => array( 'order.created' ),
				'retention' => '90',
				'keep_data' => '1',
			)
		);
		$this->assertSame( array( 'order.created' ), Settings::bodies_topics() );
		$this->assertSame( 90, Settings::retention_days() );
		$this->assertTrue( Settings::keep_data() );

		$this->save( array( 'retention' => '365' ) );
		$this->assertSame( 90, Settings::retention_days(), 'an invalid retention leaves the stored one' );
		$this->assertSame( array(), Settings::bodies_topics() );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_nothing_changes_without_a_nonce_or_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		try {
			$this->save( array( 'bodies' => array( 'order.created' ) ), false );
			$this->fail( 'A missing nonce must stop the save.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), Settings::bodies_topics() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		try {
			$this->save( array( 'bodies' => array( 'order.created' ) ) );
			$this->fail( 'A customer must not save.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), Settings::bodies_topics() );
			$this->assertSame( 30, Settings::retention_days() );
		}
	}

	public function test_incoming_paths_section(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( Settings::INCOMING, array( '/mine/' ) );
		$html = $this->render();
		delete_option( Settings::INCOMING );

		$this->assertStringContainsString( 'Always watched', $html );
		$this->assertStringContainsString( '<code>/wc-api/wc_gateway_paypal/</code>', $html );
		$this->assertSame( 1, substr_count( $html, 'name="action" value="perfwhlog_remove_path"' ) );
		$this->assertStringContainsString( 'name="path" id="perfwhlog-new-path"', $html );
		$this->assertStringContainsString( 'Up to 20 paths. Exact paths only, beginning with /.', $html );
		$this->assertStringContainsString( 'name="keep_data"', $html );
		$this->assertStringContainsString( 'name="retention"', $html );
	}
}
