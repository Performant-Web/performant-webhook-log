<?php
/**
 * The personal-data exporter, eraser and policy text (SPEC F8).
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use Performant\WebhookLog\Lifecycle\Installer;
use Performant\WebhookLog\Privacy\Registration;
use Performant\WebhookLog\Store\DeliveryTable;
use WP_UnitTestCase;

/**
 * Covers Privacy\Registration.
 *
 * @group privacy
 */
class PrivacyTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		Installer::install_site();
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( 'perfwhlog_db_version' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . DeliveryTable::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Test cleanup.
	}

	/**
	 * Store a row.
	 *
	 * @param string|null $request  Request body.
	 * @param string|null $response Response body.
	 */
	private function row( ?string $request, ?string $response = null ): int {
		return DeliveryTable::insert(
			array(
				'created_gmt'   => '2026-12-01 10:00:00',
				'webhook_id'    => 7,
				'webhook_name'  => 'Orders to ERP',
				'topic'         => 'order.created',
				'host'          => 'erp.example.net',
				'path'          => '/hook',
				'code'          => 200,
				'result'        => DeliveryTable::RESULT_DELIVERED,
				'request_body'  => $request,
				'response_body' => $response,
			)
		);
	}

	/**
	 * The exporter's or eraser's callback, as WordPress registers it.
	 *
	 * @param string $filter The privacy filter.
	 */
	private function registered( string $filter ): callable {
		$registered = apply_filters( $filter, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own privacy filters.
		$this->assertArrayHasKey( Registration::ID, $registered );
		$this->assertSame( 'Performant Webhook Log', $registered[ Registration::ID ][ 'wp_privacy_personal_data_exporters' === $filter ? 'exporter_friendly_name' : 'eraser_friendly_name' ] );
		return $registered[ Registration::ID ]['callback'];
	}

	/**
	 * The fields of an export item, name => value.
	 *
	 * @param array<string,mixed> $item An export item.
	 * @return array<string,string>
	 */
	private function fields( array $item ): array {
		return array_column( $item['data'], 'value', 'name' );
	}

	public function test_export_and_erase_match_only_the_row_holding_the_address(): void {
		$ann   = $this->row( '{"billing":{"email":"ann@example.com"}}', '{"ok":true}' );
		$none  = $this->row( null, null );
		$other = $this->row( '{"billing":{"email":"bob@example.com"}}' );

		$export = $this->registered( 'wp_privacy_personal_data_exporters' )( 'ann@example.com', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$item = $export['data'][0];
		$this->assertSame( 'perfwhlog-deliveries', $item['group_id'] );
		$this->assertSame( 'Webhook deliveries', $item['group_label'] );
		$this->assertSame( 'perfwhlog-delivery-' . $ann, $item['item_id'] );
		$fields = $this->fields( $item );
		$this->assertSame( '2026-12-01 10:00:00', $fields['Time (UTC)'] );
		$this->assertSame( 'Orders to ERP', $fields['Webhook'] );
		$this->assertSame( 'order.created', $fields['Topic'] );
		$this->assertSame( 'erp.example.net', $fields['Host'] );
		$this->assertSame( '{"billing":{"email":"ann@example.com"}}', $fields['Request body'] );
		$this->assertSame( '{"ok":true}', $fields['Response body'] );

		$erase  = $this->registered( 'wp_privacy_personal_data_erasers' );
		$result = $erase( 'ann@example.com', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );

		$this->assertSame( 3, DeliveryTable::count() );
		$cleared = DeliveryTable::get( $ann );
		$this->assertNull( $cleared['request_body'] );
		$this->assertNull( $cleared['response_body'] );
		$this->assertNotNull( DeliveryTable::get( $other )['request_body'] );
		$this->assertNotNull( DeliveryTable::get( $none ) );

		$again = $erase( 'ann@example.com', 1 );
		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
	}

	public function test_incoming_rows_are_never_exported_or_erased(): void {
		$incoming = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$incoming[] = DeliveryTable::insert(
				array(
					'created_gmt' => '2026-12-01 10:00:00',
					'path'        => '/wc-api/a@example.test',
					'code'        => 200,
					'direction'   => DeliveryTable::DIRECTION_INCOMING,
					'method'      => 'POST',
				)
			);
		}
		$before   = array_map( static fn( $id ) => DeliveryTable::get( $id, DeliveryTable::DIRECTION_INCOMING ), $incoming );
		$outgoing = $this->row( '{"billing":{"email":"a@example.test"}}' );

		$export = $this->registered( 'wp_privacy_personal_data_exporters' )( 'a@example.test', 1 );
		$this->assertSame( array( 'perfwhlog-delivery-' . $outgoing ), array_column( $export['data'], 'item_id' ) );

		$this->registered( 'wp_privacy_personal_data_erasers' )( 'a@example.test', 1 );
		$after = array_map( static fn( $id ) => DeliveryTable::get( $id, DeliveryTable::DIRECTION_INCOMING ), $incoming );
		$this->assertSame( $before, $after );
		$this->assertNull( DeliveryTable::get( $outgoing )['request_body'] );
	}

	public function test_an_unknown_address_finds_nothing(): void {
		$this->row( '{"email":"ann@example.com"}' );
		$export = $this->registered( 'wp_privacy_personal_data_exporters' )( 'nobody@example.org', 1 );
		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );
		$erase = $this->registered( 'wp_privacy_personal_data_erasers' )( 'nobody@example.org', 1 );
		$this->assertFalse( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
	}

	public function test_like_wildcards_in_the_address_are_literal(): void {
		$this->row( '{"email":"annXexample.com"}' );
		$export = $this->registered( 'wp_privacy_personal_data_exporters' )( 'ann_example.com', 1 );
		$this->assertSame( array(), $export['data'] );
	}

	public function test_120_matches_page_as_50_50_20_in_id_order(): void {
		$ids = array();
		for ( $i = 0; $i < 120; $i++ ) {
			$ids[] = $this->row( '{"email":"ann@example.com"}' );
		}
		$export = $this->registered( 'wp_privacy_personal_data_exporters' );
		$seen   = array();
		foreach ( array( 50, 50, 20 ) as $index => $expected ) {
			$page   = $index + 1;
			$result = $export( 'ann@example.com', $page );
			$this->assertCount( $expected, $result['data'] );
			$this->assertSame( 3 === $page, $result['done'] );
			foreach ( $result['data'] as $item ) {
				$seen[] = (int) substr( $item['item_id'], strlen( 'perfwhlog-delivery-' ) );
			}
		}
		$this->assertSame( $ids, $seen );

		$erase = $this->registered( 'wp_privacy_personal_data_erasers' );
		foreach ( array( 1, 2, 3 ) as $page ) {
			$result = $erase( 'ann@example.com', $page );
			$this->assertTrue( $result['items_removed'] );
			$this->assertSame( 3 === $page, $result['done'] );
		}
		$this->assertSame( array(), $export( 'ann@example.com', 1 )['data'] );
	}

	public function test_a_missing_table_gives_the_empty_answer(): void {
		$this->drop_table();
		$export = $this->registered( 'wp_privacy_personal_data_exporters' )( 'ann@example.com', 1 );
		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );
		$erase = $this->registered( 'wp_privacy_personal_data_erasers' )( 'ann@example.com', 1 );
		$this->assertFalse( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
	}

	public function test_policy_text_is_registered_on_admin_init(): void {
		set_current_screen( 'dashboard' );
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( Registration::class, 'add_policy_text' ) );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action.

		$this->assertTrue( class_exists( \WP_Privacy_Policy_Content::class ) );
		$ours = array_values(
			array_filter(
				\WP_Privacy_Policy_Content::get_suggested_policy_text(),
				static fn( $entry ) => 'Performant Webhook Log' === $entry['plugin_name']
			)
		);
		$this->assertCount( 1, $ours );
		$text = $ours[0]['policy_text'];
		$this->assertStringContainsString( '7 days', $text );
		$this->assertStringContainsString( '30 days', $text );
		$this->assertStringContainsString( '10,000', $text );
		$this->assertStringContainsString( 'off by default', $text );
		$this->assertStringContainsString( 'On calls this site receives at the paths it watches', $text );
		$this->assertStringContainsString( "On calls this site receives at the paths it watches, it records the time, the method, the path, the response code and how long it took; it never stores the caller's address, headers or message.", Registration::policy_text() );
	}
}
