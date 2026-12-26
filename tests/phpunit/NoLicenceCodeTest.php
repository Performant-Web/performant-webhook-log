<?php
/**
 * The free plugin ships no licence code (SPEC §12 P2, PRINCIPLES P7): log, view and resend never need a key.
 *
 * @package Performant\WebhookLog
 */

namespace Performant\WebhookLog\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Scans what ships in the package for licence-check code. Pro code lives in its own private repo.
 */
class NoLicenceCodeTest extends TestCase {

	/** Patterns that only a licence check would contain. */
	private const FORBIDDEN = array(
		'licence_key',
		'license_key',
		'activate_license',
		'edd_',
		'freemius',
		'fs_dynamic_init',
	);

	/** Folders and files of the plugin that ship, relative to the plugin root. */
	private const SHIPPED = array( 'src', 'assets', 'performant-webhook-log.php' );

	/** Nothing that ships mentions a licence check. */
	public function test_shipped_code_has_no_licence_check(): void {
		$hits = array();
		foreach ( $this->shipped_files() as $file ) {
			$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading our own files.
			foreach ( self::FORBIDDEN as $needle ) {
				if ( str_contains( strtolower( $contents ), $needle ) ) {
					$hits[] = $this->relative( $file ) . ': ' . $needle;
				}
			}
		}
		$this->assertSame( array(), $hits, 'The free plugin must not ship licence code.' );
	}

	/**
	 * Every file under the shipped folders and the main plugin file.
	 *
	 * @return string[]
	 */
	private function shipped_files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array();
		foreach ( self::SHIPPED as $item ) {
			$path = $root . '/' . $item;
			if ( is_file( $path ) ) {
				$files[] = $path;
				continue;
			}
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$files[] = $file->getPathname();
				}
			}
		}
		return $files;
	}

	/**
	 * A path shown relative to the plugin root.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	private function relative( string $file ): string {
		return ltrim( str_replace( dirname( __DIR__, 2 ), '', $file ), '/' );
	}
}
