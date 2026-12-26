import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// F5, Searches tab main flow (P6): a search that finds nothing is listed, and Clear counts empties the table.
test.beforeAll( () => {
	testsCli( 'wp plugin activate performant-site-search' );
	testsCli( 'wp option delete perfsearch_settings perfsearch_state' );
	testsCli( 'wp option update perfsearch_db_version 1' );
	searchFixture();
	// Creating the posts may have queued a build (the 1 to 2 migration); start from a clean state so ours is the one that runs (as ranking-settings.spec.ts).
	testsCli( 'wp option delete perfsearch_state' );
	testsCli( 'wp performant-search build' );
	testsCli( 'wp option update perfsearch_settings \'{"log":true}\' --format=json' );
} );

test.afterAll( () => {
	testsCli( 'wp option delete perfsearch_settings' );
} );

test( 'a search that finds nothing is listed, and Clear counts empties the tab', async ( { admin, page, browser } ) => {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const visitor = await context.newPage();
	await visitor.goto( '/?s=bred' );
	await context.close();
	await admin.visitAdminPage( 'options-general.php', 'page=performant-site-search&tab=searches' );
	await expect( page.getByRole( 'heading', { name: 'Found nothing' } ) ).toBeVisible();
	await expect( page.getByRole( 'cell', { name: 'bred', exact: true } ).first() ).toBeVisible();

	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await page.getByRole( 'button', { name: 'Clear counts' } ).click();
	await expect( page.getByText( 'No searches counted yet.' ) ).toBeVisible();
} );
