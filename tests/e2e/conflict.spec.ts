import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearDebugLog, readDebugLog, testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// SPEC §11: runs alongside the factory conflict set. With all seven active, a visitor's search is still
// answered by our index and nothing new lands in debug.log. Opt-in (it installs plugins from wordpress.org).
// LiteSpeed Cache's page cache stays at its default; we assert nothing about cache freshness (SPEC §11).
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';
const BLOCK_THEME = 'twentytwentyfive';

// Slug → the version this spec was written against. A different version only warns.
const CONFLICT_SET: Record< string, string > = {
	'query-monitor': '4.2.0',
	'litespeed-cache': '7.9.5',
	'wp-mail-smtp': '4.11.0',
	wordfence: '9.2.1',
	jetpack: '16.5',
	elementor: '4.4.3',
	'wordpress-seo': '29.1',
};

function installedPlugins(): string[] {
	return testsCli( 'wp plugin list --field=name' ).split( '\n' ).map( ( name ) => name.trim() ).filter( Boolean );
}

// SPEC F7: build exits 1 when a build is already running (activation and the fixture's saves can start one).
// Then wait for the running one to finish; if the index never becomes ready, fail with the build's stderr.
function buildIndex(): void {
	try {
		testsCli( 'wp performant-search build' );
		return;
	} catch ( error ) {
		const deadline = Date.now() + 120_000;
		while ( Date.now() < deadline ) {
			const status = JSON.parse( testsCli( 'wp performant-search status --format=json' ) ) as { state?: string };
			if ( status.state === 'ready' ) {
				return;
			}
			testsCli( 'sleep 5' );
		}
		throw new Error( `The index never became ready after a failed build: ${ String( error ) }` );
	}
}

async function resultTitles( page: Page, term: string ): Promise< string[] > {
	await page.goto( `/?s=${ encodeURIComponent( term ) }` );
	return page.locator( 'main .wp-block-post-title, main .entry-title' ).allTextContents();
}

test.describe( 'Conflict set beside our search (SPEC §11)', () => {
	test.describe.configure( { timeout: 600_000 } );
	test.skip( process.env.PERFSEARCH_CONFLICT !== '1', 'The conflict spec runs only with PERFSEARCH_CONFLICT=1.' );

	const installedByUs: string[] = [];
	let originalTheme = '';
	const missing: string[] = [];
	let logBefore = '';

	test.beforeAll( () => {
		const present = installedPlugins();
		for ( const [ slug, version ] of Object.entries( CONFLICT_SET ) ) {
			try {
				if ( ! present.includes( slug ) ) {
					testsCli( `wp plugin install ${ slug }` );
					installedByUs.push( slug );
				}
				testsCli( `wp plugin activate ${ slug }` );
				const actual = testsCli( `wp plugin get ${ slug } --field=version` ).trim();
				if ( actual !== version ) {
					console.warn( `Conflict set: ${ slug } is ${ actual }, the spec was written against ${ version }.` );
				}
			} catch {
				missing.push( slug );
			}
		}
		originalTheme = testsCli( 'wp option get stylesheet' ).trim();
		try {
			testsCli( `wp theme is-installed ${ BLOCK_THEME } || wp theme install ${ BLOCK_THEME }` );
			testsCli( `wp theme activate ${ BLOCK_THEME }` );
		} catch {
			// The spec runs on the block theme or not at all: skip naming it, never test another theme.
			missing.push( BLOCK_THEME );
		}
		if ( missing.length ) {
			// The list reporter hides skip messages: say what is missing in the run's output too.
			console.warn( `Conflict set not run. Could not install or activate: ${ missing.join( ', ' ) }.` );
			return;
		}
		searchFixture();
		testsCli( 'wp option update perfsearch_db_version 1' );
		buildIndex();
		clearDebugLog();
		logBefore = readDebugLog();
	} );

	test.afterAll( () => {
		if ( originalTheme ) {
			testsCli( `wp theme activate ${ originalTheme }` );
		}
		for ( const slug of Object.keys( CONFLICT_SET ) ) {
			try {
				testsCli( `wp plugin deactivate ${ slug }` );
				if ( installedByUs.includes( slug ) ) {
					testsCli( `wp plugin delete ${ slug }` );
				}
			} catch {
				// Already gone: nothing to clean up.
			}
		}
	} );

	test( 'search, typo search, the screen and a rebuild hold with all seven active', async ( { page, browser, baseURL } ) => {
		test.skip( missing.length > 0, `Could not install or activate: ${ missing.join( ', ' ) }.` );

		// A logged-out visitor: a fresh context carries no admin cookies.
		const visitorContext = await browser.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
		const visitor = await visitorContext.newPage();
		expect( await resultTitles( visitor, 'sourdough' ) ).toEqual( [ 'Sourdough bread for beginners', 'About the bakery' ] );
		// A typo only matches through our index; WordPress's own LIKE finds nothing.
		expect( await resultTitles( visitor, 'sourdogh' ) ).toContain( 'Sourdough bread for beginners' );
		await visitorContext.close();

		await page.goto( SCREEN );
		await expect( page.locator( '[data-perfsearch-notice]' ).getByText( /Search is on\./ ) ).toBeVisible();
		await expect( page.locator( '[data-perfsearch-notice]' ) ).toHaveClass( /notice-success/ );

		await page.getByRole( 'button', { name: 'Build index' } ).first().click();
		await expect( async () => {
			testsCli( 'wp action-scheduler run --force' );
			await expect( page.locator( '[data-perfsearch-notice]' ) ).toContainText( /Search is on\. \d+ posts indexed\./, { timeout: 6000 } );
		} ).toPass( { timeout: 90000 } );

		const added = readDebugLog().slice( logBefore.length ).split( '\n' ).filter( ( line ) => line.trim() );
		expect( added ).toEqual( [] );
	} );
} );
