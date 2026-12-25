import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// F2 main flow: the Log tab under WooCommerce → Webhook Log.
const SCREEN = '/wp-admin/admin.php?page=perfwhlog';
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-deliveries.php';

test.describe( 'Log tab', () => {
	test.afterAll( () => {
		testsCli( `${ SEED } 0` );
	} );

	test( 'lists newest first, counts failures, filters through the URL', async ( { page } ) => {
		const webhookId = testsCli( `${ SEED } 30` ).trim();

		await page.goto( SCREEN );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 25 );
		await expect( page.locator( 'table.wp-list-table tbody tr' ).first() ).toContainText( 'Failed (500)' );
		await expect( page.getByText( '3 failed in the last 24 hours' ) ).toBeVisible();
		await expect( page.locator( '.tablenav-pages .next-page' ).first() ).toBeVisible();

		await page.locator( '#perfwhlog-result' ).selectOption( 'failed' );
		await page.locator( '#perfwhlog-webhook' ).selectOption( webhookId );
		await page.getByRole( 'button', { name: 'Filter' } ).click();

		await expect( page ).toHaveURL( /result=failed/ );
		await expect( page ).toHaveURL( new RegExp( `webhook=${ webhookId }` ) );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 3 );
		await expect( page.locator( 'table.wp-list-table tbody tr', { hasText: 'Delivered' } ) ).toHaveCount( 0 );
	} );

	test( 'opens a failed row, shows cause and fix, deletes it', async ( { page } ) => {
		testsCli( `${ SEED } 5` );
		await page.goto( SCREEN );
		await page.locator( 'table.wp-list-table tbody tr', { hasText: 'Failed (500)' } ).first().getByRole( 'link' ).click();
		await expect( page.getByText( 'How to fix it:' ) ).toBeVisible();
		await expect( page.getByRole( 'link', { name: 'Learn more' } ) ).toHaveAttribute( 'href', /performantweb\.com\/guides\/webhook-log\// );

		await page.getByRole( 'button', { name: 'Delete this entry' } ).click();
		await expect( page ).toHaveURL( /page=perfwhlog$/ );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 4 );
	} );

	test( 'shows the empty state with a link to WooCommerce webhooks', async ( { page } ) => {
		testsCli( `${ SEED } 0` );
		await page.goto( SCREEN );
		await expect( page.getByText( 'Nothing has been sent yet.' ) ).toBeVisible();
		await expect( page.getByRole( 'link', { name: 'Go to WooCommerce webhooks' } ) ).toHaveAttribute( 'href', /section=webhooks/ );
	} );

	test( 'refuses a customer with 403', async ( { browser, requestUtils } ) => {
		const login = `customer${ Date.now() }`;
		await requestUtils.createUser( { username: login, email: `${ login }@example.com`, password: 'customer-pass-1', roles: [ 'customer' ] } );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, 'customer-pass-1' );
		const response = await page.goto( SCREEN );
		expect( response?.status() ).toBe( 403 );
		await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		await context.close();
	} );
} );
