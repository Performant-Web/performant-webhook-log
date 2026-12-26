<?php
/**
 * Seeds the free-features spec: `wp eval-file <this file>` empties the log, makes an order and an active
 * order.created webhook to the lab's ok.lab.test, delivers it once through WooCommerce and prints the new
 * row's id. `wp eval-file <this file> 0` only cleans up. Needs the webhook lab as an mu-plugin (tests/e2e/utils/lab.ts).
 *
 * @package Performant\WebhookLog
 */

// phpcs:ignoreFile

global $wpdb;
$table = $wpdb->prefix . 'perfwhlog_deliveries';
$wpdb->query( "DELETE FROM {$table}" );
foreach ( $wpdb->get_col( "SELECT webhook_id FROM {$wpdb->prefix}wc_webhooks WHERE name = 'E2E Free features'" ) as $stale ) {
	wc_get_webhook( (int) $stale )->delete( true );
}
if ( '0' === ( $args[0] ?? '' ) ) {
	return;
}

$order = wc_create_order();
$order->save();
$hook = perfwhlog_lab_webhook( 'order.created', 'https://ok.lab.test/hook', 'active', 'E2E Free features' );
perfwhlog_lab_deliver( $hook, $order->get_id() );
echo (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
