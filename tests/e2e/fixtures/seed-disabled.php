<?php
/**
 * Seeds the disabled-notice spec: `wp eval-file <this file> 1` makes a webhook that WooCommerce switched off
 * (status disabled, one failed row, one "Disabled" row); `... 0` removes it and empties the table.
 *
 * @package Performant\WebhookLog
 */

// phpcs:ignoreFile

global $wpdb;
$table = $wpdb->prefix . 'perfwhlog_deliveries';
$wpdb->query( "DELETE FROM {$table}" );
delete_option( 'perfwhlog_dismissed_disabled' );
foreach ( array_map( 'intval', $wpdb->get_col( "SELECT webhook_id FROM {$wpdb->prefix}wc_webhooks WHERE name = 'Lab webhook'" ) ) as $stale ) {
	wc_get_webhook( $stale )->delete( true );
}
if ( 0 === (int) ( $args[0] ?? 0 ) ) {
	return;
}

$hook = new WC_Webhook();
$hook->set_name( 'Lab webhook' );
$hook->set_topic( 'order.created' );
$hook->set_delivery_url( 'https://fail.lab.test/hook' );
$hook->set_status( 'disabled' );
$hook->save();

$base = array(
	'webhook_id'   => $hook->get_id(),
	'webhook_name' => 'Lab webhook',
	'topic'        => 'order.created',
	'host'         => 'fail.lab.test',
	'path'         => '/hook',
);
$wpdb->insert( $table, array_merge( $base, array( 'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ), 'code' => 500, 'duration_ms' => 5, 'result' => 2, 'error' => '' ) ) );
$wpdb->insert( $table, array_merge( $base, array( 'created_gmt' => gmdate( 'Y-m-d H:i:s' ), 'code' => null, 'duration_ms' => 0, 'result' => 3, 'error' => '6 failed deliveries' ) ) );
