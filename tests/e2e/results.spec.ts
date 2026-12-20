import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearDebugLog, ourLogLines, outboundLogger, outboundRequests, readDebugLog, testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// F3, first criterion, end to end (SPEC §8, §11 Themes): a visitor's search for "sourdough" lists post 1 then
// page 3, drawn by the theme's own template, and the page holds nothing of ours (Must never 3).
// The block theme is the newest default block theme of the dev image's WordPress (SPEC §11); the classic
// theme is Twenty Twenty-One. A theme missing from the image is installed from wordpress.org; if that
// fails the theme's test skips with that reason.
const BLOCK_THEME = 'twentytwentyfive';
const CLASSIC_THEME = 'twentytwentyone';
const OURS = 'plugins/performant-site-search/';

const FIRST = 'Sourdough bread for beginners';
const SECOND = 'About the bakery';
// Every other visible fixture title (SPEC §12), none of which may appear for "sourdough".
const OTHERS = [
	'Banana bread',
	'Gardening in spring',
	'Tomato soup',
	'Winter soup',
	'Café opening hours',
	'Compost for beginners',
	'Autumn planting',
	'Flatbread',
	'Newsletter',
	'Secret sourdough starter',
	'Sourdough for members',
	'Sourdough staff rota',
	'Sourdough notes',
	'Old sourdough post',
];

function themeAvailable( theme: string ): boolean {
	const installed = testsCli( 'wp theme list --field=name' ).split( '\n' ).map( ( name ) => name.trim() );
	if ( installed.includes( theme ) ) {
		return true;
	}
	try {
		testsCli( `wp theme install ${ theme }` );
		return true;
	} catch {
		return false;
	}
}

/**
 * The main area's text up to the theme's own "More posts" block (Twenty Twenty-Five adds a second query of
 * recent posts under the results; it is the theme's, not the search's).
 */
async function resultsText( page: Page ): Promise< string > {
	const text = await page.locator( 'main' ).innerText();
	const more = text.search( /more posts/i );
	return more >= 0 ? text.slice( 0, more ) : text;
}

test.describe( 'Results page (F3)', () => {
	test.describe.configure( { timeout: 300_000 } );

	let originalTheme = '';
	const available: Record< string, boolean > = {};

	test.beforeAll( () => {
		originalTheme = testsCli( 'wp option get stylesheet' ).trim();
		for ( const theme of [ BLOCK_THEME, CLASSIC_THEME ] ) {
			available[ theme ] = themeAvailable( theme );
		}
		searchFixture();
		testsCli( 'wp performant-search build' );
		clearDebugLog();
		outboundLogger( 'on' );
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
		if ( originalTheme ) {
			testsCli( `wp theme activate ${ originalTheme }` );
		}
	} );

	for ( const theme of [ BLOCK_THEME, CLASSIC_THEME ] ) {
		test( `${ theme }: the theme's own template lists the matches, with nothing of ours`, async ( { browser } ) => {
			test.skip( ! available[ theme ], `${ theme } is not in the image and could not be installed from wordpress.org` );
			testsCli( `wp theme activate ${ theme }` );
			outboundRequests();

			const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			const page = await visitor.newPage();

			await page.goto( '/?s=sourdough' );
			const results = await resultsText( page );
			const first = results.indexOf( FIRST );
			const second = results.indexOf( SECOND );
			expect( first, 'post 1 is listed' ).toBeGreaterThanOrEqual( 0 );
			expect( second, 'page 3 is listed after post 1' ).toBeGreaterThan( first );
			for ( const title of OTHERS ) {
				expect( results, title ).not.toContain( title );
			}
			const html = await page.content();
			expect( html ).not.toContain( 'perfsearch' );
			expect( html ).not.toContain( 'performant-site-search' );

			await page.goto( '/?s=starter' );
			const none = await resultsText( page );
			for ( const title of [ FIRST, SECOND, ...OTHERS ] ) {
				expect( none, title ).not.toContain( title );
			}

			await visitor.close();

			const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( OURS ) ) );
			expect( ours, 'outbound requests from our files (Must never 1)' ).toEqual( [] );
			expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
		} );
	}
} );
