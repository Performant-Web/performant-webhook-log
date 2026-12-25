import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F4 main flow: a switched-off webhook shows a notice on our screen and nowhere else.
const SCREEN = '/wp-admin/admin.php?page=perfwhlog';
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-disabled.php';

test.describe( 'Disabled notice', () => {
	test.afterAll( () => {
		testsCli( `${ SEED } 0` );
	} );

	test( 'shows on our screen, never elsewhere, and can be dismissed', async ( { page } ) => {
		testsCli( `${ SEED } 1` );

		for ( const url of [ '/wp-admin/index.php', '/wp-admin/admin.php?page=wc-settings&tab=advanced&section=webhooks' ] ) {
			await page.goto( url );
			await expect( page.getByText( 'switched off Lab webhook' ) ).toHaveCount( 0 );
			await expect( page.locator( '.perfwhlog-disabled, #adminmenu a[href*="perfwhlog"] .update-plugins, #adminmenu a[href*="perfwhlog"] .awaiting-mod' ) ).toHaveCount( 0 );
		}

		await page.goto( SCREEN );
		await expect( page.locator( '.perfwhlog-disabled' ) ).toContainText( 'WooCommerce switched off Lab webhook after 6 failed deliveries. Last answer: 500.' );

		await page.getByRole( 'link', { name: 'Dismiss' } ).click();
		await expect( page ).toHaveURL( /page=perfwhlog/ );
		await expect( page.locator( '.perfwhlog-disabled' ) ).toHaveCount( 0 );
	} );
} );
