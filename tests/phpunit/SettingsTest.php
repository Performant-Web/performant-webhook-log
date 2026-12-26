<?php
/**
 * The plugin's options: reads, writes, validation and defaults.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Settings\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings.
 */
class SettingsTest extends WP_UnitTestCase {

	private const OPTIONS = array(
		'perfwhlog_bodies',
		'perfwhlog_retention_days',
		'perfwhlog_keep_data',
		'perfwhlog_dismissed_disabled',
		'perfwhlog_incoming_paths',
	);

	public function set_up() {
		parent::set_up();
		$this->delete_options();
	}

	public function tear_down() {
		$this->delete_options();
		parent::tear_down();
	}

	private function delete_options(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		wp_cache_flush();
	}

	public function test_defaults_on_a_fresh_site(): void {
		$this->assertSame( array(), Settings::bodies_topics() );
		$this->assertFalse( Settings::bodies_on( 'order.created' ) );
		$this->assertSame( 30, Settings::retention_days() );
		$this->assertFalse( Settings::keep_data() );
		$this->assertSame( array(), Settings::dismissed_disabled() );
	}

	public function test_bodies_topics_are_sanitized_lowercased_unique_and_sorted(): void {
		Settings::set_bodies_topics( array( 'Order.Created', 'order.created', '', 42, 'product.updated' ) );

		$this->assertSame( array( 'order.created', 'product.updated' ), Settings::bodies_topics() );
		$this->assertTrue( Settings::bodies_on( 'order.created' ) );
		$this->assertFalse( Settings::bodies_on( 'Order.Created' ) );
	}

	public function test_bodies_topics_drop_topics_longer_than_the_column(): void {
		$long = str_repeat( 'a', 101 );
		Settings::set_bodies_topics( array( $long, str_repeat( 'b', 100 ) ) );

		$this->assertSame( array( str_repeat( 'b', 100 ) ), Settings::bodies_topics() );
	}

	public function test_bodies_option_is_autoloaded_and_the_others_are_not(): void {
		Settings::set_bodies_topics( array( 'order.created' ) );
		Settings::set_retention_days( 7 );
		Settings::set_keep_data( true );
		Settings::dismiss_disabled( 1 );
		wp_cache_flush();

		$alloptions = wp_load_alloptions();
		$this->assertArrayHasKey( 'perfwhlog_bodies', $alloptions );
		$this->assertArrayNotHasKey( 'perfwhlog_retention_days', $alloptions );
		$this->assertArrayNotHasKey( 'perfwhlog_keep_data', $alloptions );
		$this->assertArrayNotHasKey( 'perfwhlog_dismissed_disabled', $alloptions );
	}

	public function test_incoming_paths_default_empty_and_autoloaded(): void {
		$this->assertSame( array(), Settings::incoming_paths() );
		Settings::set_incoming_paths( array( '/a/' ) );
		wp_cache_flush();
		$this->assertArrayHasKey( 'perfwhlog_incoming_paths', wp_load_alloptions() );
		$this->assertSame( array( '/a/' ), Settings::incoming_paths() );
	}

	public function test_retention_accepts_only_seven_thirty_and_ninety(): void {
		$this->assertTrue( Settings::set_retention_days( 7 ) );
		$this->assertSame( 7, Settings::retention_days() );
		$this->assertTrue( Settings::set_retention_days( 90 ) );
		$this->assertSame( 90, Settings::retention_days() );
		$this->assertTrue( Settings::set_retention_days( 30 ) );
		$this->assertSame( 30, Settings::retention_days() );

		foreach ( array( 0, -1, 1, 365, PHP_INT_MAX ) as $days ) {
			$this->assertFalse( Settings::set_retention_days( $days ), "days {$days}" );
			$this->assertSame( 30, Settings::retention_days(), "days {$days} must leave the value" );
		}
	}

	public function test_a_stored_retention_that_is_not_allowed_reads_as_thirty(): void {
		// No "keep forever" value exists (SPEC §12 retention).
		update_option( 'perfwhlog_retention_days', '0' );

		$this->assertSame( 30, Settings::retention_days() );
	}

	public function test_keep_data_is_true_only_for_a_stored_one(): void {
		Settings::set_keep_data( true );
		$this->assertTrue( Settings::keep_data() );

		Settings::set_keep_data( false );
		$this->assertFalse( Settings::keep_data() );

		update_option( 'perfwhlog_keep_data', 'yes' );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_dismissed_disabled_keeps_the_hundred_highest_ids(): void {
		for ( $id = 1; $id <= 105; $id++ ) {
			Settings::dismiss_disabled( $id );
		}

		$dismissed = Settings::dismissed_disabled();
		$this->assertCount( 100, $dismissed );
		$this->assertSame( 6, min( $dismissed ) );
		$this->assertSame( 105, max( $dismissed ) );
	}

	public function test_dismissing_the_same_id_twice_stores_it_once(): void {
		Settings::dismiss_disabled( 9 );
		Settings::dismiss_disabled( 9 );

		$this->assertSame( array( 9 ), Settings::dismissed_disabled() );
	}
}
