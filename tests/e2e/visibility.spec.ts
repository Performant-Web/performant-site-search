import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// Must never 4 (SPEC §6.4, §12) and the F2 trash and password criteria, end to end: posts 13 to 17 (a draft,
// a password-protected post, a private post, a post type left out of search, a trashed post) are never in
// the index nor in the results, for a logged-out visitor or for an administrator. The hidden product is
// woocommerce.spec's (#91).
const POST_1 = 'Sourdough bread for beginners';
const PAGE_3 = 'About the bakery';
const NEVER = [ 'Secret sourdough starter', 'Sourdough for members', 'Sourdough staff rota', 'Sourdough notes', 'Old sourdough post' ];
const OURS = 'plugins/performant-site-search/';

let ids: Record< number, number > = {};

/** The IDs our index answers "sourdough" with, from `wp performant-search search` (the index, not WordPress). */
function indexed(): number[] {
	const out = testsCli( 'wp performant-search search sourdough --format=ids' ).trim();
	return out ? out.split( ' ' ).map( Number ).sort( ( a, b ) => a - b ) : [];
}

/** The results area's text for "sourdough". The theme's navigation may list pages, so the main area only. */
async function results( page: Page ): Promise< string > {
	await page.goto( '/?s=sourdough' );
	return page.locator( 'main' ).innerText();
}

/** What a logged-out visitor and the administrator (the test's own page) each see for "sourdough". */
async function bothSee( browser: Browser, admin: Page ): Promise< { visitor: string; administrator: string } > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const visitor = await results( await context.newPage() );
	await context.close();
	return { visitor, administrator: await results( admin ) };
}

function expectOnly( seen: { visitor: string; administrator: string }, listed: string[], absent: string[] ): void {
	for ( const [ who, text ] of Object.entries( seen ) ) {
		for ( const title of listed ) {
			expect( text, `${ who } sees ${ title }` ).toContain( title );
		}
		for ( const title of [ ...absent, ...NEVER ] ) {
			expect( text, `${ who } never sees ${ title }` ).not.toContain( title );
		}
	}
}

/** A build from the CLI, from any state (on a fresh stack, activation's build may be waiting to run). */
function build(): void {
	testsCli( 'wp option delete perfsearch_state || true; wp performant-search build' );
}

test.describe( 'Visibility (Must never 4, F2)', () => {
	test.describe.configure( { timeout: 200_000 } );

	test.beforeAll( () => {
		outboundLogger( 'on' );
	} );

	test.beforeEach( () => {
		ids = searchFixture();
		build();
		outboundRequests();
	} );

	test.afterEach( () => {
		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'outbound requests from our files (Must never 1)' ).toEqual( [] );
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
	} );

	test( 'posts 13 to 17 are never in the index or in the results', async ( { browser, page } ) => {
		expect( indexed(), 'the index holds post 1 and page 3 only' ).toEqual( [ ids[ 1 ], ids[ 3 ] ].sort( ( a, b ) => a - b ) );
		expectOnly( await bothSee( browser, page ), [ POST_1, PAGE_3 ], [] );
	} );

	test( 'post 1 in the trash: page 3 only, before and after the update', async ( { browser, page } ) => {
		testsCli( `wp post delete ${ ids[ 1 ] }` );
		expectOnly( await bothSee( browser, page ), [ PAGE_3 ], [ POST_1 ] );

		testsCli( 'wp performant-search update' );
		expect( indexed(), 'post 1 has left the index' ).toEqual( [ ids[ 3 ] ] );
		expectOnly( await bothSee( browser, page ), [ PAGE_3 ], [ POST_1 ] );
	} );

	test( 'page 3 given a password: post 1 only, before and after the update', async ( { browser, page } ) => {
		testsCli( `wp post update ${ ids[ 3 ] } --post_password=lab` );
		expectOnly( await bothSee( browser, page ), [ POST_1 ], [ PAGE_3 ] );

		testsCli( 'wp performant-search update' );
		expect( indexed(), 'page 3 has left the index' ).toEqual( [ ids[ 1 ] ] );
		expectOnly( await bothSee( browser, page ), [ POST_1 ], [ PAGE_3 ] );
	} );
} );
