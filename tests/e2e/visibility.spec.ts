import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';
import { lab, labCommand, searchFixture, searchFixtureV2 } from './utils/lab';

// Must never 4 (SPEC §6.4, §12) and the F2 trash and password criteria, end to end: posts 13 to 17 (a draft,
// a password-protected post, a private post, a post type left out of search, a trashed post) are never in
// the index nor in the results, for a logged-out visitor or for an administrator. The hidden product is
// woocommerce.spec's (#91).
const POST_1 = 'Sourdough bread for beginners';
const PAGE_3 = 'About the bakery';
const NEVER = [ 'Secret sourdough starter', 'Sourdough for members', 'Sourdough staff rota', 'Sourdough notes', 'Old sourdough post' ];
const OURS = 'plugins/performant-site-search/';

let ids: Record< number, number > = {};

/** The IDs our index answers a word with, from `wp performant-search search` (the index, not WordPress). */
function indexed( word = 'sourdough' ): number[] {
	const out = testsCli( `wp performant-search search ${ word } --format=ids` ).trim();
	return out ? out.split( ' ' ).map( Number ).sort( ( a, b ) => a - b ) : [];
}

/** The results area's text for a word. The theme's navigation may list pages, so the main area only. */
async function results( page: Page, word = 'sourdough' ): Promise< string > {
	await page.goto( `/?s=${ word }` );
	return page.locator( 'main' ).innerText();
}

/** What a logged-out visitor and the administrator (the test's own page) each see for a word. */
async function bothSee( browser: Browser, admin: Page, word = 'sourdough' ): Promise< { visitor: string; administrator: string } > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const visitor = await results( await context.newPage(), word );
	await context.close();
	return { visitor, administrator: await results( admin, word ) };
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

// Must never 4 and 8 for v0.2 (SPEC §12): comments that are not approved (and pingbacks, and the author's
// name), a post with a listed custom field (V10), a private forum's topic and reply (F18), and text a listed
// shortcode draws only for a logged-in user (V8's "Garnet") are never in the index or the results.
const V2_TITLES = [ 'Quail eggs', 'Shortcode post', 'Pantry', 'Ember topic', 'Ember reply' ];
const NOTHING = [ 'pending', 'spam', 'trashed', 'pingback', 'zed', 'garnet', 'quince', 'ember' ];
const FORUM_TYPES = 'lab_forum,lab_topic,lab_reply';

/** A private lab forum holding a published topic and reply, all three made while the lab is on. */
function privateForum(): void {
	testsCli(
		'forum=$(wp post create --post_type=lab_forum --post_status=private --post_title="Lab forum" --porcelain) && ' +
			'topic=$(wp post create --post_type=lab_topic --post_status=publish --post_title="Ember topic" --post_content="Ember glows." --post_parent=$forum --porcelain) && ' +
			'wp post create --post_type=lab_reply --post_status=publish --post_title="Ember reply" --post_content="Ember fades." --post_parent=$topic --porcelain'
	);
}

test.describe( 'Visibility, v0.2 (Must never 4 and 8)', () => {
	test.describe.configure( { timeout: 200_000 } );

	let v2: Record< number, number > = {};

	test.beforeAll( () => {
		lab( 'on' );
		v2 = searchFixtureV2();
		testsCli(
			`wp eval '\\Performant\\SiteSearch\\Core\\Settings::update( array( "comments" => true, "render" => array( "perf_lab_members" ), "skip_meta" => array( "lab_members_only" ) ) );'`
		);
		labCommand( 'forum-types on' );
		privateForum();
		build();
	} );

	test.afterAll( () => {
		testsCli( `ids=$(wp post list --post_type=${ FORUM_TYPES } --post_status=any --format=ids); [ -z "$ids" ] || wp post delete $ids --force` );
		testsCli( 'wp option delete perfsearch_settings || true' );
		lab( 'off' );
		searchFixture();
		build();
	} );

	test( 'unapproved comments, listed custom fields, a private forum and drawn members\' text stay out', async ( { browser, page } ) => {
		for ( const word of NOTHING ) {
			expect( indexed( word ), `the index holds nothing for ${ word }` ).toEqual( [] );
			for ( const [ who, text ] of Object.entries( await bothSee( browser, page, word ) ) ) {
				for ( const title of V2_TITLES ) {
					expect( text, `${ who } sees no ${ title } for ${ word }` ).not.toContain( title );
				}
			}
		}
		expect( indexed( 'delicious' ), 'comments are on: an approved one finds V7' ).toEqual( [ v2[ 7 ] ] );
		for ( const [ who, text ] of Object.entries( await bothSee( browser, page, 'delicious' ) ) ) {
			expect( text, `${ who } sees Quail eggs for delicious` ).toContain( 'Quail eggs' );
		}
	} );
} );
