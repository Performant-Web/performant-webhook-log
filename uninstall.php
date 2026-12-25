<?php
/**
 * Uninstall: the table, options and event go unless "keep" is ticked (SPEC §9, §14, F9).
 *
 * @package Performant\WebhookLog
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never booted when the requirements are not met: nothing was created.
if ( ! Performant\WebhookLog\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\WebhookLog\Autoloader::register( __DIR__ . '/src' );

Performant\WebhookLog\Lifecycle\Installer::uninstall();
