<?php
/**
 * Plugin entry point.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle\Installer::register();

		add_action( Lifecycle\Installer::CLEANUP, array( Store\Retention::class, 'run' ), 10, 0 );

		// A class-name callback: nothing of ours loads on requests that deliver nothing (SPEC §6.6).
		add_action( 'woocommerce_webhook_delivery', array( Capture\DeliveryListener::class, 'on_delivery' ), 10, 5 );

		// WooCommerce's ping fires no delivery hook, so it is logged from these two (SPEC §9). Both return at once
		// for every other request.
		add_filter( 'woocommerce_webhook_http_args', array( Capture\DeliveryListener::class, 'start_ping' ), 10, 2 );
		add_action( 'http_api_debug', array( Capture\DeliveryListener::class, 'finish_ping' ), 10, 5 );

		add_action( 'woocommerce_webhook_disabled_due_delivery_failures', array( Capture\DisabledListener::class, 'on_disabled' ), 10, 1 );

		// Incoming calls to watched paths (SPEC F10). Each callback returns at once for any other request.
		add_filter( 'rest_pre_dispatch', array( Incoming\CallListener::class, 'start_rest' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( Incoming\CallListener::class, 'finish_rest' ), 9999, 3 );
		add_action( 'woocommerce_api_request', array( Incoming\CallListener::class, 'start_wc_api' ), 10, 1 );

		add_action( 'admin_menu', array( Admin\ListScreen::class, 'register_menu' ), 60, 0 );

		add_action( 'admin_post_' . Admin\DisabledNotice::ACTION, array( Admin\DisabledNotice::class, 'handle_dismiss' ), 10, 0 );

		add_action( 'admin_post_' . Admin\SettingsTab::ACTION, array( Admin\SettingsTab::class, 'handle_save' ), 10, 0 );
		add_action( 'admin_post_' . Admin\SettingsTab::ADD_ACTION, array( Admin\SettingsTab::class, 'handle_add_path' ), 10, 0 );
		add_action( 'admin_post_' . Admin\SettingsTab::REMOVE_ACTION, array( Admin\SettingsTab::class, 'handle_remove_path' ), 10, 0 );

		add_action( 'admin_enqueue_scripts', array( Admin\DetailView::class, 'enqueue' ), 10, 1 );

		add_action( 'rest_api_init', array( Rest\Routes::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\IncomingRoutes::class, 'register' ) );

		add_action( 'rest_api_init', array( Admin\Diagnostics::class, 'register_route' ) );
		add_filter( 'debug_information', array( Admin\Diagnostics::class, 'site_health' ), 10, 1 );

		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy\Registration::class, 'register_exporter' ), 10, 1 );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy\Registration::class, 'register_eraser' ), 10, 1 );
		add_action( 'admin_init', array( Privacy\Registration::class, 'add_policy_text' ), 10, 0 );

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-webhook-log', Cli\Command::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfwhlog_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFWHLOG_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFWHLOG_FILE, true );
		}
	}
}
