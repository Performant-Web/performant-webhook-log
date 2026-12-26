<?php
/**
 * WordPress's privacy tools: exporter, eraser and suggested policy text.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Privacy;

use Performant\WebhookLog\Store\DeliveryTable;

/**
 * Finds a person in stored bodies by email address, exports those rows and clears their bodies (SPEC F8, §13).
 * Rows without bodies hold no personal data, so they are never matched and every row stays.
 */
final class Registration {

	/** The key in WordPress's exporter and eraser lists. */
	public const ID = 'performant-webhook-log';

	public const PER_PAGE = 50;

	private const GROUP_ID = 'perfwhlog-deliveries';

	private const ITEM_PREFIX = 'perfwhlog-delivery-';

	/**
	 * Add our exporter to WordPress's list.
	 *
	 * @param mixed $exporters The registered exporters.
	 * @return array<string,mixed>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => self::friendly_name(),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser to WordPress's list.
	 *
	 * @param mixed $erasers The registered erasers.
	 * @return array<string,mixed>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => self::friendly_name(),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of the rows whose stored body holds the address.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  The page, from 1.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$rows = self::matching( $email, (int) $page );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'Webhook deliveries', 'performant-webhook-log' ),
				'item_id'     => self::ITEM_PREFIX . (int) $row['id'],
				'data'        => self::fields( $row ),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Clear both bodies of the next rows whose stored body holds the address. Cleared rows stop matching, so
	 * every call takes the first page, whatever page WordPress asks for.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  The page WordPress asks for; unused, see above.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int,string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes it.
		$rows    = self::matching( $email, 1 );
		$changed = DeliveryTable::clear_bodies_of( array_map( 'intval', array_column( $rows, 'id' ) ) );
		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Suggest our policy text on the Privacy Policy guide. Runs on admin_init.
	 */
	public static function add_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( self::friendly_name(), wp_kses_post( wpautop( self::policy_text(), false ) ) );
		}
	}

	/**
	 * The suggested policy text (SPEC §13).
	 */
	public static function policy_text(): string {
		return implode(
			"\n\n",
			array(
				__( 'When this site sends a WooCommerce webhook, Performant Webhook Log records the delivery: the time, the webhook, the topic, the destination host and path, the response code, how long it took and whether it was delivered.', 'performant-webhook-log' ),
				__( 'On calls this site receives at the paths it watches, it records the time, the method, the path, the response code and how long it took; it never stores the caller\'s address, headers or message.', 'performant-webhook-log' ),
				__( 'Message bodies are off by default. They are stored only for the topics the site owner switches on. A stored body can hold names, addresses and email addresses; email addresses, long numbers and token-like strings are masked before it is saved, so an email address is rarely found in it.', 'performant-webhook-log' ),
				__( 'Stored bodies are cleared after 7 days. Rows are deleted after the retention the site owner picks (30 days by default, or 7 or 90 days), and the log never keeps more than 10,000 rows.', 'performant-webhook-log' ),
				__( 'Nothing is sent to us or to anyone else.', 'performant-webhook-log' ),
			)
		);
	}

	/**
	 * Rows on a page whose stored body holds the address; none for an empty address.
	 *
	 * @param mixed $email The address.
	 * @param int   $page  The page, from 1.
	 * @return array<int,array<string,mixed>>
	 */
	private static function matching( $email, int $page ): array {
		$email = is_string( $email ) ? trim( $email ) : '';
		if ( '' === $email ) {
			return array();
		}
		return DeliveryTable::with_body_matching( $email, max( 1, $page ), self::PER_PAGE );
	}

	/**
	 * A row's export fields; bodies only when stored.
	 *
	 * @param array<string,mixed> $row A full row.
	 * @return array<int,array{name: string, value: string}>
	 */
	private static function fields( array $row ): array {
		$fields = array(
			array( __( 'Time (UTC)', 'performant-webhook-log' ), $row['created_gmt'] ),
			array( __( 'Webhook', 'performant-webhook-log' ), $row['webhook_name'] ),
			array( __( 'Topic', 'performant-webhook-log' ), $row['topic'] ),
			array( __( 'Host', 'performant-webhook-log' ), $row['host'] ),
			array( __( 'Request body', 'performant-webhook-log' ), $row['request_body'] ),
			array( __( 'Response body', 'performant-webhook-log' ), $row['response_body'] ),
		);
		$data   = array();
		foreach ( $fields as list( $name, $value ) ) {
			if ( null !== $value ) {
				$data[] = array(
					'name'  => (string) $name,
					'value' => (string) $value,
				);
			}
		}
		return $data;
	}

	/**
	 * The name shown in WordPress's privacy tools.
	 */
	private static function friendly_name(): string {
		return __( 'Performant Webhook Log', 'performant-webhook-log' );
	}
}
