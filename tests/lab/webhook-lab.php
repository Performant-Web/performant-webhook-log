<?php
/**
 * The webhook lab (SPEC §12): a fake receiver that answers WooCommerce's deliveries by host, records
 * them, and helpers to create a webhook and deliver it. Dev only: tests/ never ships (.distignore).
 *
 * PHPUnit loads it from tests/phpunit/bootstrap.php; Playwright copies it into the tests site's
 * mu-plugins (tests/e2e/utils/lab.ts). Only hosts ending in `.lab.test` are answered.
 *
 * @package Performant\WebhookLog
 */

if ( ! function_exists( 'perfwhlog_lab_requests' ) ) {

	/**
	 * The requests the receiver answered so far (in memory).
	 *
	 * @param array<int, array<string, mixed>>|null $replace Replace the record (used internally).
	 * @return array<int, array<string, mixed>>
	 */
	function perfwhlog_lab_requests( ?array $replace = null ): array {
		static $requests = array();
		if ( null !== $replace ) {
			$requests = $replace;
		}
		return $requests;
	}

	/** Empty the record. */
	function perfwhlog_lab_reset(): void {
		perfwhlog_lab_requests( array() );
	}

	/**
	 * A `wp_remote_*` style answer.
	 *
	 * @param int                  $code    HTTP status.
	 * @param string               $message Status message.
	 * @param string               $body    Body.
	 * @param array<string,string> $headers Headers.
	 * @return array<string, mixed>
	 */
	function perfwhlog_lab_response( int $code, string $message, string $body, array $headers = array() ): array {
		return array(
			'headers'       => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'          => $body,
			'response'      => array(
				'code'    => $code,
				'message' => $message,
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}

	/**
	 * The answer for a lab host, or null when the host is not one of ours.
	 *
	 * @param string $host Host name.
	 * @return array<string, mixed>|WP_Error|null
	 */
	function perfwhlog_lab_answer( string $host ) {
		switch ( $host ) {
			case 'ok.lab.test':
				return perfwhlog_lab_response(
					200,
					'OK',
					'{"received":true}',
					array(
						'Content-Type' => 'application/json',
						'Set-Cookie'   => 'lab=LAB-COOKIE-MARKER',
						'X-Lab-Token'  => 'LAB-TOKEN-MARKER',
					)
				);
			case 'fail.lab.test':
				return perfwhlog_lab_response( 500, 'Internal Server Error', 'lab failure', array( 'Content-Type' => 'text/plain' ) );
			case 'gone.lab.test':
				return perfwhlog_lab_response( 410, 'Gone', '' );
			case 'slow.lab.test':
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' );
			case 'nodns.lab.test':
				return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: nodns.lab.test' );
			case 'big.lab.test':
				$body = 'lab-reply@example.com ' . str_repeat( 'x', 20 * 1024 - 22 );
				return perfwhlog_lab_response( 200, 'OK', $body, array( 'Content-Type' => 'text/plain' ) );
			case 'binary.lab.test':
				return perfwhlog_lab_response( 200, 'OK', str_repeat( "\xff\xfe", 32 ), array( 'Content-Type' => 'application/octet-stream' ) );
		}
		return null;
	}

	/**
	 * The `pre_http_request` receiver: answers `.lab.test` hosts, leaves everything else alone.
	 *
	 * @param mixed                $preempt Previous answer.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return mixed
	 */
	function perfwhlog_lab_receiver( $preempt, $args, $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( ! str_ends_with( $host, '.lab.test' ) ) {
			return $preempt;
		}
		$answer = perfwhlog_lab_answer( $host );
		if ( null === $answer ) {
			return $preempt;
		}
		$record = array(
			'url'     => (string) $url,
			'method'  => (string) ( $args['method'] ?? 'GET' ),
			'headers' => (array) ( $args['headers'] ?? array() ),
			'body'    => $args['body'] ?? '',
		);
		perfwhlog_lab_requests( array_merge( perfwhlog_lab_requests(), array( $record ) ) );
		if ( ! defined( 'WP_TESTS_DOMAIN' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
			file_put_contents( WP_CONTENT_DIR . '/perfwhlog-lab.jsonl', wp_json_encode( $record ) . "\n", FILE_APPEND | LOCK_EX );
		}
		// WordPress fires http_api_debug after each transport answer. pre_http_request skips that, so the lab
		// fires it as the transport would (the ping is logged from it, SPEC §9).
		do_action( 'http_api_debug', $answer, 'response', 'WpOrg\Requests\Requests', $args, $url );
		return $answer;
	}

	/**
	 * Add the Authorization header.
	 *
	 * @param array<string, mixed> $args HTTP arguments.
	 * @return array<string, mixed>
	 */
	function perfwhlog_lab_add_auth_header( $args ) {
		$args['headers']['Authorization'] = 'Bearer LAB-AUTH-MARKER';
		return $args;
	}

	/** Turn the receiver on. */
	function perfwhlog_lab_on(): void {
		add_filter( 'pre_http_request', 'perfwhlog_lab_receiver', 10, 3 );
	}

	/** Turn the receiver and every switch off. */
	function perfwhlog_lab_off(): void {
		remove_filter( 'pre_http_request', 'perfwhlog_lab_receiver', 10 );
		perfwhlog_lab_auth_header( false );
		perfwhlog_lab_max_failures( null );
		perfwhlog_lab_incoming_off();
	}

	/**
	 * Add (or remove) an `Authorization: Bearer LAB-AUTH-MARKER` request header to deliveries.
	 *
	 * @param bool $on On or off.
	 */
	function perfwhlog_lab_auth_header( bool $on ): void {
		if ( $on ) {
			add_filter( 'woocommerce_webhook_http_args', 'perfwhlog_lab_add_auth_header' );
		} else {
			remove_filter( 'woocommerce_webhook_http_args', 'perfwhlog_lab_add_auth_header' );
		}
	}

	/**
	 * Set (or with null remove) WooCommerce's delivery failure limit.
	 *
	 * @param int|null $max Limit.
	 */
	function perfwhlog_lab_max_failures( ?int $max ): void {
		remove_all_filters( 'woocommerce_max_webhook_delivery_failures' );
		if ( null !== $max ) {
			add_filter(
				'woocommerce_max_webhook_delivery_failures',
				static function () use ( $max ) {
					return $max;
				}
			);
		}
	}

	/**
	 * Create and save a webhook (an administrator's, secret LAB-SECRET-MARKER).
	 *
	 * @param string $topic  Topic, e.g. `order.updated`.
	 * @param string $url    Delivery URL.
	 * @param string $status Status.
	 * @param string $name   Name.
	 */
	function perfwhlog_lab_webhook( string $topic, string $url, string $status = 'active', string $name = 'Lab webhook' ): WC_Webhook {
		$admins  = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		$user_id = $admins ? (int) $admins[0] : (int) wp_insert_user(
			array(
				'user_login' => 'perfwhlog-lab-admin',
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		$webhook = new WC_Webhook();
		$webhook->set_name( $name );
		$webhook->set_user_id( $user_id );
		$webhook->set_topic( $topic );
		$webhook->set_delivery_url( $url );
		$webhook->set_secret( 'LAB-SECRET-MARKER' );
		$webhook->set_status( $status );
		$webhook->save();
		return $webhook;
	}

	/**
	 * Deliver now (the synchronous path; no Action Scheduler queue).
	 *
	 * @param WC_Webhook $webhook Webhook.
	 * @param mixed      $arg     The resource id.
	 */
	function perfwhlog_lab_deliver( WC_Webhook $webhook, $arg ): void {
		$webhook->deliver( $arg );
	}

	/**
	 * The lab's REST route and `wc-api` callback (SPEC §15.7). Both answer with the code asked for in `?code=` (200,
	 * 401 or 500) so a test can watch a request that succeeds, is refused and fails. Off until asked for.
	 */
	function perfwhlog_lab_incoming_on(): void {
		add_action( 'rest_api_init', 'perfwhlog_lab_register_route' );
		add_action( 'woocommerce_api_perfwhlog_lab', 'perfwhlog_lab_wc_api_callback' );
	}

	/** Turn the lab's incoming route and callback off. */
	function perfwhlog_lab_incoming_off(): void {
		remove_action( 'rest_api_init', 'perfwhlog_lab_register_route' );
		remove_action( 'woocommerce_api_perfwhlog_lab', 'perfwhlog_lab_wc_api_callback' );
	}

	/** Register `perfwhlog-lab/v1/answer`. */
	function perfwhlog_lab_register_route(): void {
		register_rest_route(
			'perfwhlog-lab/v1',
			'/answer',
			array(
				'methods'             => 'GET',
				'callback'            => 'perfwhlog_lab_route_answer',
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The lab route's answer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	function perfwhlog_lab_route_answer( $request ) {
		$code = (int) $request->get_param( 'code' );
		if ( 401 === $code || 500 === $code ) {
			return new WP_Error( 'perfwhlog_lab_' . $code, 'Lab answer ' . $code, array( 'status' => $code ) );
		}
		$response = new WP_REST_Response( array( 'lab' => 'ok' ), 200 );
		$response->header( 'X-Lab-Answer', 'ok' );
		return $response;
	}

	/**
	 * The lab `wc-api` callback (`?wc-api=perfwhlog_lab` or `/wc-api/perfwhlog_lab/`). It sets the code from
	 * `?code=` the way a real callback does (status_header) and prints a body. WooCommerce's handler ends with
	 * `die( '-1' )`; the lab throws instead when `$GLOBALS['perfwhlog_lab_wc_api_throw']` is set, so a test can
	 * go on after it.
	 */
	function perfwhlog_lab_wc_api_callback(): void {
		$code = isset( $_GET['code'] ) ? (int) $_GET['code'] : 200; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a lab callback.
		status_header( 500 === $code ? 500 : 200 );
		echo 'lab wc-api body ' . (int) $code; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- an integer.
		if ( ! empty( $GLOBALS['perfwhlog_lab_wc_api_throw'] ) ) {
			throw new RuntimeException( 'perfwhlog lab: stands in for the die() that ends the wc-api handler' );
		}
	}

	// In the tests the case turns the receiver on; on a site (mu-plugin) it is on from the start.
	if ( ! defined( 'WP_TESTS_DOMAIN' ) ) {
		perfwhlog_lab_on();
	}
}
