import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { webhookLab } from './utils/lab';

// F5 main flow: bodies per topic, and "Delete stored bodies now" (SPEC §12 `settings`).
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-resend.php';
const SETTINGS = '/wp-admin/admin.php?page=perfwhlog&tab=settings';

test.describe( 'Settings', () => {
	test.beforeAll( () => {
		webhookLab( 'on' );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perfwhlog_bodies' );
		testsCli( `${ SEED } 0` );
		webhookLab( 'off' );
	} );

	test( 'turns bodies on and off per topic and deletes stored bodies', async ( { page } ) => {
		// The seed delivers an order.updated webhook, so that topic is the one switched here.
		const box = page.getByRole( 'checkbox', { name: /order\.updated/ } );
		const save = page.getByRole( 'button', { name: 'Save Changes' } );

		await page.goto( SETTINGS );
		await box.check();
		await save.click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( box ).toBeChecked();

		const first = testsCli( SEED ).trim();
		const entry = `/wp-admin/admin.php?page=perfwhlog&delivery=${ first }`;
		await page.goto( entry );
		await expect( page.getByText( 'Not stored: bodies' ) ).toHaveCount( 0 );
		await expect( page.locator( 'pre' ).first() ).toBeVisible();

		await page.goto( SETTINGS );
		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await page.getByRole( 'button', { name: 'Delete stored bodies now' } ).click();
		await expect( page.getByRole( 'status' ).filter( { hasText: 'Deleted the bodies of' } ) ).toBeVisible();
		await page.goto( entry );
		await expect( page.getByRole( 'heading', { name: /./ } ).first() ).toBeVisible();
		await expect( page.locator( 'pre' ) ).toHaveCount( 0 );

		await page.goto( SETTINGS );
		await box.uncheck();
		await save.click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( box ).not.toBeChecked();
		const second = testsCli( SEED ).trim();
		await page.goto( `/wp-admin/admin.php?page=perfwhlog&delivery=${ second }` );
		await expect( page.getByText( 'Not stored: bodies are off for this topic' ).first() ).toBeVisible();
	} );
} );
