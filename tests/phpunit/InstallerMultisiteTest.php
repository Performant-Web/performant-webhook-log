<?php
/**
 * The deliveries table on a network: every site has its own.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use WP_UnitTestCase;

/**
 * Covers Installer on multisite; skipped on a single site.
 */
class InstallerMultisiteTest extends WP_UnitTestCase {

	/**
	 * The plugin's basename.
	 *
	 * @var string
	 */
	private string $plugin;

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite run covers it.' );
		}
		// Real tables, so SHOW TABLES sees them.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->plugin = plugin_basename( PERFWHLOG_FILE );
	}

	public function tear_down() {
		if ( is_multisite() ) {
			delete_site_option( 'active_sitewide_plugins' );
		}
		parent::tear_down();
	}

	private function table_exists( int $site_id ): bool {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $site_id ) . 'perfwhlog_deliveries';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test.
	}

	private function has_event( int $site_id ): bool {
		switch_to_blog( $site_id );
		$found = false !== wp_next_scheduled( Installer::CLEANUP );
		restore_current_blog();
		return $found;
	}

	public function test_network_activation_creates_a_table_on_every_site() {
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Installer::activate( true );

		foreach ( array( 1, $one, $two ) as $id ) {
			$this->assertTrue( $this->table_exists( $id ), "site $id" );
			$this->assertTrue( $this->has_event( $id ), "event on $id" );
		}
		Installer::uninstall();
		$this->assertFalse( $this->table_exists( $one ) );
	}

	public function test_uninstall_removes_the_paths_option_on_every_site(): void {
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Installer::activate( true );
		foreach ( array( $one, $two ) as $id ) {
			switch_to_blog( $id );
			update_option( 'perfwhlog_incoming_paths', array( '/hook-' . $id ), true );
			restore_current_blog();
		}
		Installer::uninstall();

		foreach ( array( $one, $two ) as $id ) {
			switch_to_blog( $id );
			$found = get_option( 'perfwhlog_incoming_paths' );
			restore_current_blog();
			$this->assertFalse( $found, "site $id" );
		}
	}

	public function test_a_new_site_gets_its_table_and_event_and_loses_the_table_on_delete() {
		update_site_option( 'active_sitewide_plugins', array( $this->plugin => time() ) );
		$id = wp_insert_site(
			array(
				'domain' => 'perfwhlog-new.example.org',
				'path'   => '/',
			)
		);
		$this->assertIsInt( $id );
		$this->assertTrue( $this->table_exists( $id ) );
		$this->assertTrue( $this->has_event( $id ) );

		wp_delete_site( $id );
		$this->assertFalse( $this->table_exists( $id ) );
	}
}
