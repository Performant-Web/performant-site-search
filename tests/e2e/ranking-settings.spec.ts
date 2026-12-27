import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { searchFixtureV2 } from './utils/lab';

// F9, Ranking tab main flow (P2): title weight 1 and content weight 5 put V4 (Garden notes, leeks in the body) before V5 (Leeks, in the title).
test.beforeAll( () => {
	testsCli( 'wp plugin activate performant-site-search' );
	testsCli( 'wp option delete perfsearch_settings perfsearch_state' );
	testsCli( 'wp option update perfsearch_db_version 1' );
	searchFixtureV2();
	// Creating the posts may have queued a build; start from a clean state so ours is the one that runs.
	testsCli( 'wp option delete perfsearch_state' );
	testsCli( 'wp performant-search build' );
} );

// The test above starts a build with comments on. Put the settings back and finish a plain build, so the next spec sees `ready`.
test.afterAll( () => {
	testsCli( 'wp option delete perfsearch_settings' );
	testsCli( 'wp cron event run --due-now' );
	testsCli( 'wp option delete perfsearch_state' );
	testsCli( 'wp performant-search build' );
} );

test( 'weighting content over title reorders a search', async ( { admin, page } ) => {
	await admin.visitAdminPage( 'options-general.php', 'page=performant-site-search&tab=ranking' );
	await page.getByLabel( 'Title', { exact: true } ).fill( '1' );
	await page.getByLabel( 'Content', { exact: true } ).fill( '5' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

	await page.goto( '/?s=leeks' );
	const titles = await page.locator( 'main' ).getByRole( 'heading' ).allTextContents();
	const text = titles.join( '|' );
	expect( text.indexOf( 'Garden notes' ) ).toBeGreaterThanOrEqual( 0 );
	expect( text.indexOf( 'Garden notes' ) ).toBeLessThan( text.indexOf( 'Leeks' ) );
} );

// F10, F1: ticking "Search comments" asks for a confirmation, then starts a build.
test( 'searching comments asks to rebuild, then builds', async ( { admin, page } ) => {
	await admin.visitAdminPage( 'options-general.php', 'page=performant-site-search&tab=ranking' );
	await page.getByLabel( 'Search comments' ).check();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Saving will rebuild the index.' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Save and rebuild' } ).click();
	await expect( page.locator( '[data-perfsearch-notice="building"]' ) ).toContainText( 'Building the index' );
} );
