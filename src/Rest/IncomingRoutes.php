<?php
/**
 * The REST routes for incoming calls: list, view, delete and watched paths (SPEC §9 component 20, F11, F12).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Rest;

use Performant\WebhookLog\Diagnosis\CauseMap;
use Performant\WebhookLog\Incoming\KnownPaths;
use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Every route needs `manage_woocommerce`; the two that change something also need the REST nonce, checked
 * in the permission callback so an application-password call cannot change anything.
 */
final class IncomingRoutes {

	/**
	 * Register the routes (on rest_api_init).
	 */
	public static function register(): void {
		$can   = array( self::class, 'can_read' );
		$write = array( self::class, 'can_write' );

		register_rest_route(
			Routes::NAMESPACE,
			'/incoming',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_calls' ),
				'permission_callback' => $can,
				'args'                => self::list_args(),
			)
		);
		register_rest_route(
			Routes::NAMESPACE,
			'/incoming/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_call' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_call' ),
					'permission_callback' => $write,
				),
			)
		);
		register_rest_route(
			Routes::NAMESPACE,
			'/incoming/paths',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_paths' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'put_paths' ),
					'permission_callback' => $write,
				),
			)
		);
	}

	/**
	 * Permission for the reading routes: the capability, then WooCommerce must be active.
	 *
	 * @return true|WP_Error
	 */
	public static function can_read() {
		$allowed = Routes::can_manage();
		if ( true !== $allowed ) {
			return $allowed;
		}
		return self::woocommerce_error() ?? true;
	}

	/**
	 * Permission for the writing routes: as reading, plus a valid REST nonce.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_write( WP_REST_Request $request ) {
		$allowed = Routes::can_resend( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return self::woocommerce_error() ?? true;
	}

	/**
	 * GET /incoming.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_calls( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$args              = array_intersect_key( $request->get_params(), array_flip( array( 'from', 'to', 'page' ) ) );
		$args['direction'] = DeliveryTable::DIRECTION_INCOMING;
		if ( 'answered' === $request['result'] ) {
			$args['result'] = 'delivered';
		} elseif ( 'failed' === $request['result'] ) {
			$args['result'] = 'failed';
		}
		if ( is_string( $request['path'] ) && '' !== $request['path'] ) {
			$clean = KnownPaths::clean( $request['path'] );
			if ( is_string( $clean ) ) {
				$args['path'] = $clean;
			}
		}

		$found = DeliveryTable::query( $args );
		return new WP_REST_Response(
			array(
				'rows'       => array_map( array( self::class, 'present' ), $found['rows'] ),
				'total'      => $found['total'],
				'pages'      => (int) ceil( $found['total'] / DeliveryTable::PER_PAGE ),
				'per_page'   => DeliveryTable::PER_PAGE,
				'failed_24h' => DeliveryTable::failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), DeliveryTable::DIRECTION_INCOMING ),
				'watched'    => array_values( array_unique( array_merge( KnownPaths::known(), KnownPaths::owner() ) ) ),
			)
		);
	}

	/**
	 * GET /incoming/<id>.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_call( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$row = DeliveryTable::get( (int) $request['id'], DeliveryTable::DIRECTION_INCOMING );
		if ( null === $row ) {
			return self::not_found();
		}
		$data               = self::present( $row );
		$cause              = CauseMap::for_row( $row );
		$data['cause']      = $cause['cause'] ?? null;
		$data['fix']        = $cause['fix'] ?? null;
		$data['url']        = $cause['url'] ?? null;
		$data['not_stored'] = __( 'Not stored: bodies and headers of incoming calls are never kept', 'performant-webhook-log' );
		return new WP_REST_Response( $data );
	}

	/**
	 * DELETE /incoming/<id>.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_call( WP_REST_Request $request ) {
		$no_table = self::table_error();
		if ( $no_table ) {
			return $no_table;
		}
		$id = (int) $request['id'];
		if ( ! DeliveryTable::delete( $id, DeliveryTable::DIRECTION_INCOMING ) ) {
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
	 * GET /incoming/paths.
	 */
	public static function get_paths(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'known' => KnownPaths::known(),
				'owner' => KnownPaths::owner(),
				'max'   => KnownPaths::MAX_PATHS,
			)
		);
	}

	/**
	 * PUT /incoming/paths: add or remove one path; nothing is saved on a refusal.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function put_paths( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : $request->get_params();

		if ( isset( $params['add'] ) && is_string( $params['add'] ) ) {
			$added = KnownPaths::add( $params['add'] );
			if ( is_wp_error( $added ) ) {
				return new WP_Error( $added->get_error_code(), $added->get_error_message(), array( 'status' => 400 ) );
			}
		} elseif ( isset( $params['remove'] ) && is_string( $params['remove'] ) ) {
			$clean = KnownPaths::clean( $params['remove'] );
			if ( ! KnownPaths::remove( $params['remove'] ) && ( ! is_string( $clean ) || ! KnownPaths::remove( $clean ) ) ) {
				return new WP_Error( 'perfwhlog_path_missing', __( 'That path is not in your list.', 'performant-webhook-log' ), array( 'status' => 404 ) );
			}
		} else {
			return new WP_Error( 'perfwhlog_path_empty', __( 'Send a path to add or to remove.', 'performant-webhook-log' ), array( 'status' => 400 ) );
		}
		return self::get_paths();
	}

	/**
	 * The list route's arguments; WordPress answers 400 for a bad one. Unknown `result` and bad dates are
	 * ignored, as on /deliveries.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function list_args(): array {
		$date = array(
			'type'              => 'string',
			'validate_callback' => array( self::class, 'ignore_bad_value' ),
		);
		return array(
			'path'   => array( 'type' => 'string' ),
			'result' => array(
				'type'              => 'string',
				'validate_callback' => array( self::class, 'ignore_bad_value' ),
			),
			'from'   => $date,
			'to'     => $date,
			'page'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
		);
	}

	/**
	 * Accept any value: a bad one is dropped by the query instead of refused.
	 */
	public static function ignore_bad_value(): bool {
		return true;
	}

	/**
	 * The fields of one incoming row; never a body or a header.
	 *
	 * @param array<string, mixed> $row A row from DeliveryTable.
	 * @return array<string, mixed>
	 */
	private static function present( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'created_gmt' => $row['created_gmt'],
			'method'      => $row['method'] ?? null,
			'path'        => $row['path'],
			'code'        => null === $row['code'] ? null : (int) $row['code'],
			'duration_ms' => null === $row['duration_ms'] ? null : (int) $row['duration_ms'],
			'label'       => DeliveryTable::result_label( $row ),
			'result'      => DeliveryTable::RESULT_DELIVERED === (int) $row['result'] ? 'answered' : 'failed',
		);
	}

	/**
	 * A 503 while WooCommerce is not active.
	 */
	private static function woocommerce_error(): ?WP_Error {
		if ( class_exists( 'WooCommerce' ) ) {
			return null;
		}
		return new WP_Error(
			'perfwhlog_no_woocommerce',
			__( 'WooCommerce is not active, so no webhooks are being sent or logged. The log is kept and nothing is deleted.', 'performant-webhook-log' ),
			array( 'status' => 503 )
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
	 * The 404 for an id that is not an incoming row.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'perfwhlog_not_found', __( 'That log entry no longer exists.', 'performant-webhook-log' ), array( 'status' => 404 ) );
	}
}
