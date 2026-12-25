import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';
import { lab, labCommand, searchFixture } from './utils/lab';

// Must never 5 and F3's failure path (SPEC §6.5, §8 F3, §12), end to end: a dropped table and a failing
// ranking statement each give WordPress's own results, never an empty page or a printed database error;
// the state, `stopped_by`, `search_failures`, the event log and the status header are as F3 and F6 say.
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';
const POST_1 = 'Sourdough bread for beginners';
const PAGE_3 = 'About the bakery';
// The ranking statement (Ranker), and nothing else of ours.
const RANKING = 'SUM\\(r\\.s\\) AS score';
const OURS = 'plugins/performant-site-search/';

type State = { index: string; stopped_by?: string; search_failures?: number };
type Entry = { kind: string; type: string };

function state(): State {
	return JSON.parse( testsCli( 'wp option get perfsearch_state --format=json' ) );
}

function searchFailures(): number {
	const out = testsCli( 'wp option get perfsearch_events --format=json 2>/dev/null || echo "[]"' ).trim();
	const entries: Entry[] = Object.values( JSON.parse( out || '[]' ) );
	return entries.filter( ( entry ) => 'failure' === entry.kind && 'search' === entry.type ).length;
}

/** A logged-out search for "sourdough": the results area's text, after checking the page shows no database error. */
async function visitorSearch( browser: Browser, text = 'sourdough' ): Promise< string > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	const response = await page.goto( `/?s=${ text }` );
	expect( response?.status(), 'the search page answers' ).toBe( 200 );
	const html = await page.content();
	expect( html, 'no database error on the page' ).not.toMatch( /database error|perfsearch_lab_missing|SQL syntax/i );
	const main = await page.locator( 'main' ).innerText();
	await context.close();
	return main;
}

function expectBoth( text: string ): void {
	expect( text, 'post 1 is listed' ).toContain( POST_1 );
	expect( text, 'page 3 is listed' ).toContain( PAGE_3 );
}

/** Press "Build index" on our screen and run the background jobs until the header is green. */
async function rebuildFromScreen( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Build index' } ).first().click();
	await expect( async () => {
		testsCli( 'wp cron event run --due-now; wp action-scheduler run --force 2>/dev/null || true' );
		await page.reload();
		await expect( page.locator( '[data-perfsearch-notice]' ).first() ).toHaveClass( /notice-success/, { timeout: 2000 } );
	} ).toPass( { timeout: 120_000 } );
	await expect( page.locator( '[data-perfsearch-notice]' ).first() ).toContainText( /Search is on\. \d+ posts indexed\./ );
}

/** A build from the CLI, from any state (on a fresh stack, activation's build may be waiting to run). */
function build(): void {
	testsCli( 'wp option delete perfsearch_state || true; wp performant-search build' );
}

test.describe( 'Failure path (Must never 5, F3)', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		lab( 'on' );
		outboundLogger( 'on' );
		searchFixture();
	} );

	test.beforeEach( () => {
		labCommand( 'off' );
		build();
		testsCli( 'wp option delete perfsearch_events || true' );
		outboundRequests();
	} );

	test.afterEach( () => {
		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'outbound requests from our files (Must never 1)' ).toEqual( [] );
	} );

	test.afterAll( () => {
		lab( 'off' );
		outboundLogger( 'off' );
		// Whatever a failed run left, the next spec finds the six tables and a ready index.
		build();
	} );

	test( 'a dropped table: WordPress answers, the header is red, and Build index restores search', async ( { browser, page } ) => {
		expect( state().index ).toBe( 'ready' );
		labCommand( 'drop postings' );

		expectBoth( await visitorSearch( browser ) );
		expect( state() ).toMatchObject( { index: 'stopped', stopped_by: 'table_missing' } );
		expect( searchFailures(), 'one search failure in the event log' ).toBe( 1 );

		await page.goto( SCREEN );
		const header = page.locator( '[data-perfsearch-notice]' ).first();
		await expect( header ).toHaveClass( /notice-error/ );
		await expect( header ).toContainText( "One of the plugin's tables was missing, so WordPress's own search is in use." );

		await rebuildFromScreen( page );
		expect( state().index ).toBe( 'ready' );
		// "sourdouhg" (swapped letters) is found only by our search, so it answers again.
		expectBoth( await visitorSearch( browser, 'sourdouhg' ) );
	} );

	test( 'a failing ranking statement: 5 searches answered by WordPress, then search stops', async ( { browser, page } ) => {
		labCommand( `fail '${ RANKING }'` );

		for ( let n = 1; n <= 5; n++ ) {
			expectBoth( await visitorSearch( browser ) );
			if ( 4 === n ) {
				expect( state(), 'after the 4th' ).toMatchObject( { index: 'ready', search_failures: 4 } );
			}
		}
		expect( state(), 'after the 5th' ).toMatchObject( { index: 'stopped', stopped_by: 'search_failed' } );
		expect( searchFailures(), 'one search failure in the event log for the hour' ).toBe( 1 );

		await page.goto( SCREEN );
		const header = page.locator( '[data-perfsearch-notice]' ).first();
		await expect( header ).toHaveClass( /notice-error/ );
		await expect( header ).toContainText( 'Searches stopped after 5 database errors in a row:' );
		await expect( header ).toContainText( "WordPress's own search is in use." );
	} );
} );
