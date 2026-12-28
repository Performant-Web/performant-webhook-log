<?php
/**
 * The REST routes: read, delete and delete-bodies (SPEC §9 component 14, "Hooks and REST").
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Rest;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Resend\Guard;
use Performant\WebhookLog\Resend\Resender;
use Performant\WebhookLog\Settings\Settings;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Every route needs `manage_woocommerce` (and WordPress's own cookie nonce check). No route takes a URL
 * or a payload to send.
 */
final class Routes {

	public const NAMESPACE = 'performant-webhook-log/v1';

	/** Rows changed per query, and seconds allowed, when clearing bodies (SPEC §10). */
	private const BODY_BATCH   = 500;
	private const BODY_SECONDS = 20;

	/**
	 * Register the routes (on rest_api_init).
	 */
	public static function register(): void {
		$can   = array( self::class, 'can_manage' );
		$write = array( self::class, 'can_resend' );

		register_rest_route(
			self::NAMESPACE,
			'/deliveries',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_deliveries' ),
				'permission_callback' => $can,
				'args'                => self::list_args(),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/deliveries/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_delivery' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_delivery' ),
					'permission_callback' => $write,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/bodies',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'delete_bodies' ),
				'permission_callback' => $write,
			)
		);
		// The only route that sends anything: it takes a row id and nothing else (SPEC §13).
		register_rest_route(
			self::NAMESPACE,
			'/deliveries/(?P<id>\d+)/resend',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'resend_delivery' ),
				'permission_callback' => array( self::class, 'can_resend' ),
			)
		);
	}

	/**
	 * Permission callback for every write (resend and both deletes): the capability, then a REST nonce, so a
	 * request that is not cookie-authenticated (such as an application password) cannot change anything.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_resend( WP_REST_Request $request ) {
		$allowed = self::can_manage();
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( false === wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new WP_Error(
				'perfwhlog_bad_nonce',
				__( 'The page has expired. Reload it and try again.', 'performant-webhook-log' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * POST /deliveries/<id>/resend: send that delivery again, once (SPEC F7).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function resend_delivery( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$sent = Resender::resend( (int) $request['id'] );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return new WP_REST_Response(
			$sent + array(
				'note' => __( "Sent with today's data, not the stored copy.", 'performant-webhook-log' ),
			)
		);
	}

	/**
	 * Permission callback for every route.
	 *
	 * @return true|WP_Error
	 */
	public static function can_manage() {
		if ( current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to see the webhook log.', 'performant-webhook-log' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /deliveries.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_deliveries( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}

		$args   = array_intersect_key( $request->get_params(), array_flip( array( 'webhook_id', 'result', 'from', 'to', 'search', 'page' ) ) );
		$found  = DeliveryTable::query( $args );
		$total  = $found['total'];
		$failed = DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );

		return new WP_REST_Response(
			array(
				'rows'       => array_map( array( self::class, 'present' ), $found['rows'] ),
				'total'      => $total,
				'pages'      => (int) ceil( $total / DeliveryTable::PER_PAGE ),
				'per_page'   => DeliveryTable::PER_PAGE,
				'failed_24h' => $failed,
			)
		);
	}

	/**
	 * GET /deliveries/<id>.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_delivery( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$row = DeliveryTable::get( (int) $request['id'] );
		if ( null === $row ) {
			return self::not_found();
		}

		$headers = null === $row['headers'] ? null : json_decode( (string) $row['headers'] );

		$data                   = self::present( $row );
		$data['headers']        = is_object( $headers ) ? $headers : new \stdClass();
		$data['request_body']   = $row['request_body'];
		$data['response_body']  = $row['response_body'];
		$data['bodies_note']    = ( null === $row['request_body'] && null === $row['response_body'] && ! Settings::bodies_on( (string) $row['topic'] ) )
			? __( 'Not stored: bodies are off for this topic', 'performant-webhook-log' )
			: null;
		$data['cause']          = CauseMap::for_row( $row );
		$data['webhook_status'] = self::webhook_status( (int) $row['webhook_id'] );
		$data['resend']         = self::resend_state( $row );

		return new WP_REST_Response( $data );
	}

	/**
	 * DELETE /deliveries/<id>.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_delivery( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$id = (int) $request['id'];
		if ( ! DeliveryTable::delete( $id ) ) {
			return self::not_found();
		}
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * DELETE /bodies: clear every stored body, in batches, within a time limit (SPEC F5).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_bodies() {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}

		$deadline = microtime( true ) + self::BODY_SECONDS;
		$cleared  = 0;
		$done     = false;
		do {
			$changed  = DeliveryTable::clear_bodies( null, self::BODY_BATCH );
			$cleared += $changed;
			$done     = $changed < self::BODY_BATCH;
		} while ( ! $done && microtime( true ) < $deadline );

		return new WP_REST_Response(
			array(
				'cleared' => $cleared,
				'done'    => $done,
			)
		);
	}

	/**
	 * The list route's arguments; WordPress answers 400 for a bad one.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function list_args(): array {
		$date = array(
			'type'              => 'string',
			'validate_callback' => array( self::class, 'validate_date' ),
		);
		return array(
			'webhook_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'result'     => array(
				'type' => 'string',
				'enum' => array( 'delivered', 'failed', 'disabled' ),
			),
			'from'       => $date,
			'to'         => $date,
			'search'     => array(
				'type'              => 'string',
				'maxLength'         => 100,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'page'       => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
		);
	}

	/**
	 * A real Y-m-d date.
	 *
	 * @param mixed $value The value.
	 * @return true|WP_Error
	 */
	public static function validate_date( $value ) {
		if ( is_string( $value ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return true;
		}
		return new WP_Error( 'rest_invalid_param', __( 'Use a date as YYYY-MM-DD.', 'performant-webhook-log' ), array( 'status' => 400 ) );
	}

	/**
	 * The list fields of one row; never a body.
	 *
	 * @param array<string, mixed> $row A row from DeliveryTable.
	 * @return array<string, mixed>
	 */
	private static function present( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'created_gmt'  => $row['created_gmt'],
			'created'      => wp_date( 'c', (int) strtotime( $row['created_gmt'] . ' UTC' ) ),
			'webhook_id'   => (int) $row['webhook_id'],
			'webhook_name' => $row['webhook_name'],
			'topic'        => $row['topic'],
			'resource_id'  => null === $row['resource_id'] ? null : (int) $row['resource_id'],
			'host'         => $row['host'],
			'path'         => $row['path'],
			'code'         => null === $row['code'] ? null : (int) $row['code'],
			'duration_ms'  => null === $row['duration_ms'] ? null : (int) $row['duration_ms'],
			'result'       => array_search( (int) $row['result'], self::result_names(), true ),
			'label'        => DeliveryTable::result_label( $row ),
			'error'        => $row['error'],
			'resend_of'    => empty( $row['resend_of'] ) ? null : (int) $row['resend_of'],
			'has_bodies'   => isset( $row['has_bodies'] )
				? (bool) (int) $row['has_bodies']
				: ( null !== ( $row['request_body'] ?? null ) || null !== ( $row['response_body'] ?? null ) ),
		);
	}

	/**
	 * Result name => stored value.
	 *
	 * @return array<string, int>
	 */
	private static function result_names(): array {
		return array(
			'delivered' => DeliveryTable::RESULT_DELIVERED,
			'failed'    => DeliveryTable::RESULT_FAILED,
			'disabled'  => DeliveryTable::RESULT_DISABLED,
		);
	}

	/**
	 * Active, paused, disabled, or deleted when WooCommerce cannot load the webhook.
	 *
	 * @param int $webhook_id The webhook's id.
	 */
	private static function webhook_status( int $webhook_id ): string {
		$webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $webhook_id ) : null;
		if ( ! $webhook || 0 === (int) $webhook->get_id() ) {
			return 'deleted';
		}
		return (string) $webhook->get_status();
	}

	/**
	 * Whether the resend button may work; the "already sent just now" reason still shows the button.
	 *
	 * @param array<string, mixed> $row The stored row.
	 * @return array<string, mixed>
	 */
	private static function resend_state( array $row ): array {
		$error = Guard::check( $row );
		if ( null === $error || 'perfwhlog_too_soon' === $error->get_error_code() ) {
			return array( 'allowed' => true );
		}
		return array(
			'allowed' => false,
			'reason'  => $error->get_error_message(),
		);
	}

	/**
	 * Bring a missing table back; an error when it cannot be.
	 */
	private static function table_error(): ?WP_Error {
		$error = Installer::ensure_table();
		return null === $error ? null : new WP_Error( 'perfwhlog_no_table', $error, array( 'status' => 500 ) );
	}

	/**
	 * The 404 for an id that is not in the log.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'perfwhlog_not_found', __( 'That log entry no longer exists.', 'performant-webhook-log' ), array( 'status' => 404 ) );
	}
}
