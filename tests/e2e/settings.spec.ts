import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// F6, Settings tab main flow (P2): untick "Pages", save and rebuild, and a search for "sourdough" lists post 1 only.
test.beforeAll( () => {
	testsCli( 'wp plugin activate performant-site-search' );
	testsCli( 'wp option delete perfsearch_settings perfsearch_state' );
	// Lifecycle (activation) is not built yet; the jobs and the search hook wait for this option.
	testsCli( 'wp option update perfsearch_db_version 1' );
	searchFixture();
	// Creating the posts may have queued a build; start from a clean state so ours is the one that runs.
	testsCli( 'wp option delete perfsearch_state' );
	testsCli( 'wp performant-search build' );
} );

test.afterAll( () => {
	testsCli( 'wp option delete perfsearch_settings' );
} );

test( 'unticking Pages rebuilds and the search drops pages', async ( { admin, page } ) => {
	await admin.visitAdminPage( 'options-general.php', 'page=performant-site-search&tab=settings' );
	await page.getByLabel( /Pages \(page\)/ ).uncheck();
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( page.getByText( 'Saving will rebuild the index.' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Save and rebuild' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await expect( async () => {
		runDueCron();
		await page.reload();
		// The notice only: the screen-reader live region repeats its text once the page's script has polled.
		await expect( page.locator( '[data-perfsearch-notice]' ).getByText( /Search is on\./ ) ).toBeVisible( { timeout: 2000 } );
	} ).toPass( { timeout: 120000 } );

	await page.goto( '/?s=sourdough' );
	// The theme's navigation may list pages, so look in the results only.
	const results = page.locator( 'main' );
	await expect( results.getByText( 'Sourdough bread for beginners' ).first() ).toBeVisible();
	await expect( results.getByText( 'About the bakery' ) ).toHaveCount( 0 );
} );
