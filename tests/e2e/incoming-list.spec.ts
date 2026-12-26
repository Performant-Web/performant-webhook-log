import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// F11 main flow: the Incoming tab under WooCommerce → Webhook Log.
const SCREEN = '/wp-admin/admin.php?page=perfwhlog&tab=incoming';
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-incoming.php';
const ROWS = 'table.wp-list-table tbody tr';

test.describe( 'Incoming tab', () => {
	test.afterAll( () => {
		testsCli( `${ SEED } 0` );
	} );

	test( 'lists, filters through the URL, opens a row and deletes it', async ( { page } ) => {
		testsCli( `${ SEED } 30` );

		await page.goto( SCREEN );
		await expect( page.locator( ROWS ) ).toHaveCount( 25 );
		await expect( page.getByText( '3 failed in the last 24 hours' ) ).toBeVisible();
		await expect( page.getByText( 'Known paths only: calls to other paths are not logged' ) ).toBeVisible();

		await page.locator( '#perfwhlog-path' ).selectOption( '/wc-api/wc_gateway_paypal/' );
		await page.locator( '#perfwhlog-incoming-result' ).selectOption( 'failed' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page ).toHaveURL( /result=failed/ );
		await expect( page ).toHaveURL( /path=%2Fwc-api%2Fwc_gateway_paypal%2F/ );
		await expect( page.locator( ROWS ) ).toHaveCount( 3 );

		await page.locator( ROWS ).first().getByRole( 'link' ).click();
		await expect( page.getByText( 'How to fix it:' ) ).toBeVisible();
		await expect( page.getByText( 'Not stored: bodies and headers of incoming calls are never kept' ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Delete this entry' } ).click();
		await expect( page.getByText( 'Entry deleted.' ) ).toBeVisible();
		await expect( page.locator( ROWS ) ).toHaveCount( 2 );
	} );

	test( 'shows the empty state with the paths and a Settings link', async ( { page } ) => {
		testsCli( `${ SEED } 0` );
		await page.goto( SCREEN );
		await expect( page.getByText( /Watching these paths: .*\/wc-api\/wc_gateway_paypal\//) ).toBeVisible();
		await expect( page.getByRole( 'link', { name: 'Add a path in Settings' } ) ).toHaveAttribute( 'href', /tab=settings/ );
	} );

	test( 'refuses a customer with 403', async ( { browser, requestUtils } ) => {
		const login = `customer${ Date.now() }`;
		await requestUtils.createUser( { username: login, email: `${ login }@example.com`, password: 'customer-pass-1', roles: [ 'customer' ] } );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, 'customer-pass-1' );
		const response = await page.goto( SCREEN );
		expect( response?.status() ).toBe( 403 );
		await context.close();
	} );
} );
