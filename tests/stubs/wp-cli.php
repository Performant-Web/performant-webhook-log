<?php
/**
 * Stand-ins for the WP-CLI output API, so the command can be tested and analysed without WP-CLI.
 * Loaded by the PHPUnit and PHPStan bootstraps only when WP-CLI itself is absent.
 *
 * @package Performant\WebhookLog
 */

// phpcs:ignoreFile

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ) {
		echo json_encode( $items );
	}
}

namespace {
	class WP_CLI {
		public static function add_command( $name, $callable ) {}
		public static function error( $message ) {
			throw new \RuntimeException( $message );
		}
		public static function warning( $message ) {
			echo 'Warning: ' . $message . "\n";
		}
		public static function success( $message ) {
			echo 'Success: ' . $message . "\n";
		}
		public static function line( $message = '' ) {
			echo $message . "\n";
		}
	}
}
