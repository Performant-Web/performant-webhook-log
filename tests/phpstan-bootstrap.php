<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\WebhookLog
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-webhook-log/performant-webhook-log.php' );

require_once __DIR__ . '/stubs/wp-cli.php';
