<?php
/**
 * Seeds the Incoming tab spec: `wp eval-file <this file> <count>` empties the table and inserts <count>
 * incoming rows (the first 3 failed with 500 on /wc-api/wc_gateway_paypal/, the rest answered 200 on
 * /wp-json/wc/v3/paypal-webhooks); `wp eval-file <this file> 0` only empties it. Also clears the owner's paths.
 *
 * @package Performant\WebhookLog
 */

// phpcs:ignoreFile

global $wpdb;
$table = $wpdb->prefix . 'perfwhlog_deliveries';
$count = (int) ( $args[0] ?? 0 );
$wpdb->query( "DELETE FROM {$table}" );
delete_option( 'perfwhlog_incoming_paths' );

for ( $i = 0; $i < $count; $i++ ) {
	$wpdb->insert(
		$table,
		array(
			'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - $i * 60 ),
			'direction'   => 1,
			'method'      => 'POST',
			'path'        => $i < 3 ? '/wc-api/wc_gateway_paypal/' : '/wp-json/wc/v3/paypal-webhooks',
			'code'        => $i < 3 ? 500 : 200,
			'duration_ms' => 12,
			'result'      => $i < 3 ? 2 : 1,
		)
	);
}
