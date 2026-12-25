import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Locator, Page } from '@playwright/test';
import { outboundLogger, outboundRequests, testsCli, wpCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';
import { setPluginStatus } from './utils/main-flow';

// P2 (SPEC §2, §12): after a fresh activation nothing asks for an account, an email address, a licence key
// or a card, on any admin page the spec visits, and search works with nothing more than the build.
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';
const TABS = [ '', '&tab=searches', '&tab=settings' ];
const OURS = 'plugins/performant-site-search/';
// What a page asking for an account, a key or a card says. (Our own description says "no account".)
const ASKS = /licen[cs]e|sign[ -]?up|create an account|your account|log in to|register|api key|credit card|card number|payment|upgrade to|go pro|pricing|subscribe/i;
// A field that would take an email address, a key or a card.
const FIELDS = 'input[type=email], input[name*=key i], input[name*=licen i], input[name*=email i], input[name*=card i], input[autocomplete^=cc-]';

/** Nothing in these areas asks for an account, a key or a card. */
async function asksNothing( page: Page, areas: Locator, where: string ): Promise< void > {
	expect( await page.locator( FIELDS ).count(), `${ where }: a field for an email, a key or a card` ).toBe( 0 );
	for ( const text of await areas.allInnerTexts() ) {
		expect( text, where ).not.toMatch( ASKS );
	}
}

test.describe( 'Fresh install (P2)', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		// A first activation: our tables and options gone, as on a site that never had the plugin.
		expect( wpCli( 'plugin uninstall performant-site-search --skip-delete' ) ).toContain( 'Success' );
		searchFixture();
		outboundLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		outboundLogger( 'off' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'activation asks for nothing, and search works once the header is green', async ( { browser, page } ) => {
		outboundRequests();
		await page.goto( '/wp-admin/plugins.php' );
		// Activation creates the tables before the page comes back, which can outlast a click's own wait.
		await page.locator( '#activate-performant-site-search' ).click( { noWaitAfter: true } );
		await expect( page.locator( '#message' ) ).toContainText( 'Plugin activated.', { timeout: 60_000 } );
		const row = page.locator( 'tr[data-slug="performant-site-search"]' );
		await expect( row ).toHaveClass( /\bactive\b/ );
		await asksNothing( page, page.locator( '#wpbody-content .notice, #wpbody-content .update-nag' ).or( row ), 'Plugins' );

		await page.goto( '/wp-admin/' );
		await asksNothing( page, page.locator( '#wpbody-content .notice, #wpbody-content .update-nag' ), 'Dashboard' );

		for ( const tab of TABS ) {
			await page.goto( SCREEN + tab );
			await asksNothing( page, page.locator( '#wpbody-content' ), `Settings → Site Search ${ tab || 'Overview' }` );
		}

		// The build activation asked for runs in the background; the test stands in for the visits that would start it.
		await page.goto( SCREEN );
		await expect( async () => {
			testsCli( 'wp cron event run --due-now; wp action-scheduler run --force 2>/dev/null || true' );
			await page.reload();
			await expect( page.locator( '[data-perfsearch-notice]' ).first() ).toHaveClass( /notice-success/, { timeout: 2000 } );
		} ).toPass( { timeout: 120_000 } );

		// "sourdouhg" (swapped letters) is found only by our search, not by WordPress's LIKE.
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const search = await visitor.newPage();
		await search.goto( '/?s=sourdouhg' );
		const main = search.locator( 'main' );
		await expect( main ).toContainText( 'Sourdough bread for beginners' );
		await expect( main ).toContainText( 'About the bakery' );
		await visitor.close();

		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'outbound requests from our files (Must never 1)' ).toEqual( [] );
	} );
} );
