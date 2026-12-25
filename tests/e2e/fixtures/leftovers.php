<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\WebhookLog
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfwhlog_like  = '%' . $wpdb->esc_like( 'perfwhlog' ) . '%';
$perfwhlog_found = array();
$perfwhlog_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfwhlog_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfwhlog_found[] = $where . ':' . $name;
	}
};

$perfwhlog_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfwhlog_sites as $perfwhlog_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfwhlog_site );
	}
	$perfwhlog_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfwhlog_like ) );
	$perfwhlog_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfwhlog_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfwhlog_hooks ) {
		foreach ( array_keys( (array) $perfwhlog_hooks ) as $perfwhlog_hook ) {
			if ( false !== strpos( (string) $perfwhlog_hook, 'perfwhlog' ) ) {
				$perfwhlog_found[] = 'cron:' . $perfwhlog_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfwhlog_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfwhlog' ) . '%' ) );
	$perfwhlog_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfwhlog_groups ) ) ) ) {
		$perfwhlog_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfwhlog_groups} WHERE slug LIKE %s", $perfwhlog_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfwhlog_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfwhlog_like ) );
}
$perfwhlog_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfwhlog_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfwhlog*' ) as $perfwhlog_path ) {
	$perfwhlog_found[] = 'uploads:' . basename( (string) $perfwhlog_path );
}

$perfwhlog_found = array_values( array_unique( $perfwhlog_found ) );
sort( $perfwhlog_found );
echo wp_json_encode( $perfwhlog_found );
