<?php
/**
 * Seeds the Log tab spec: `wp eval-file <this file> <count>` inserts <count> rows for a webhook
 * (the first 3 failed, newest first) and prints the webhook's id; `wp eval-file <this file> 0`
 * only empties the table. Uses the plugin's own table through $wpdb.
 *
 * @package Performant\WebhookLog
 */

// phpcs:ignoreFile

global $wpdb;
$table = $wpdb->prefix . 'perfwhlog_deliveries';
$count = (int) ( $args[0] ?? 0 );
$wpdb->query( "DELETE FROM {$table}" );
foreach ( wc_get_webhooks_ids_for_e2e() as $stale ) {
	wc_get_webhook( $stale )->delete( true );
}
if ( 0 === $count ) {
	return;
}

$hook = new WC_Webhook();
$hook->set_name( 'E2E Hook' );
$hook->set_topic( 'order.created' );
$hook->set_delivery_url( 'https://e2e.lab.test/hook' );
$hook->set_status( 'active' );
$hook->save();

for ( $i = 0; $i < $count; $i++ ) {
	$wpdb->insert(
		$table,
		array(
			'created_gmt'  => gmdate( 'Y-m-d H:i:s', time() - $i * 60 ),
			'webhook_id'   => $hook->get_id(),
			'webhook_name' => 'E2E Hook',
			'topic'        => 'order.created',
			'host'         => 'e2e.lab.test',
			'path'         => '/hook',
			'code'         => $i < 3 ? 500 : 200,
			'duration_ms'  => 12,
			'result'       => $i < 3 ? 2 : 1,
		)
	);
}
echo $hook->get_id();

/** Ids of the webhooks this fixture made earlier. */
function wc_get_webhooks_ids_for_e2e(): array {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( "SELECT webhook_id FROM {$wpdb->prefix}wc_webhooks WHERE name = 'E2E Hook'" ) );
}
