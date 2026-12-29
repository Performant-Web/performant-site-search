import { request, expect, type APIRequestContext } from '@playwright/test';
import { test as wpTest } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds one (a REST
// route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous, a
// subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for
// an action (`nonce_for`).
const NAMESPACE_INDEX = '/performant-search/v1'; // WordPress's own, read-only route list: no data of ours.
const ROUTES: { method: 'GET' | 'POST'; path: string; query?: Record< string, string >; data?: Record< string, unknown > }[] = [
	{ method: 'GET', path: '/performant-search/v1/status' },
	{ method: 'POST', path: '/performant-search/v1/build' },
	{ method: 'POST', path: '/performant-search/v1/update' },
	{ method: 'POST', path: '/performant-search/v1/jobs/cancel' },
	{ method: 'POST', path: '/performant-search/v1/settings', data: { keep_data: true, post_types: [ 'post' ] } },
	{ method: 'POST', path: '/performant-search/v1/ranking', data: { recency: 'off' } }, // added by #184 (the Ranking tab's form)
	{ method: 'POST', path: '/performant-search/v1/rules', data: { synonyms: 'couch sofa' } }, // added by #223 (F14, F15)
	{ method: 'POST', path: '/performant-search/v1/log/clear' }, // added by #115/#117 (the Searches tab's Clear counts)
	{ method: 'GET', path: '/performant-search/v1/test', query: { q: 'bread' } },
];
const REST: string[] = [ NAMESPACE_INDEX, ...ROUTES.map( ( route ) => route.path ) ];
const AJAX: string[] = [];
// The Settings tab's form (nonce action perfsearch_settings), the Ranking tab's form (perfsearch_ranking, added by #184)
// and the Rules tab's form (perfsearch_rules, added by #223).
const ADMIN_POST: string[] = [ 'admin_post_perfsearch_ranking', 'admin_post_perfsearch_rules', 'admin_post_perfsearch_settings' ];

const SUBSCRIBER = { username: 'perfsearch_subscriber', password: 'Sub-scriber-1-pass!' };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };
type Route = ( typeof ROUTES )[ number ];

/** Everything of ours that a refused request must not have changed. */
function ourState(): string {
	return (
		wpCli( 'option get perfsearch_settings --format=json' ) +
		wpCli( 'option get perfsearch_state --format=json' ) +
		wpCli( 'db query "SELECT kind, COUNT(*) FROM wp_perfsearch_rules GROUP BY kind" --skip-column-names' )
	);
}

const FORMS = {
	settings: { action: 'perfsearch_settings', tab: 'settings', 'post_types[]': 'post', keep_data: '1', confirm: '1' },
	ranking: { action: 'perfsearch_ranking', tab: 'ranking', recency: 'mild' },
	rules: { action: 'perfsearch_rules', tab: 'rules', synonyms: 'couch sofa' },
} as const;

/** A tab's form post, as it would save. Anonymous users have no admin-post hook (400). */
async function sendForm( context: APIRequestContext, form: keyof typeof FORMS, nonce: string ) {
	return context.post( '/wp-admin/admin-post.php', { maxRedirects: 0, form: { ...FORMS[ form ], _wpnonce: nonce } } );
}

async function send( context: APIRequestContext, route: Route, headers: Record< string, string > = {} ) {
	return context.fetch( '/index.php', {
		method: route.method,
		params: { rest_route: route.path, ...route.query },
		headers,
		data: route.method === 'POST' ? route.data ?? {} : undefined,
	} );
}

wpTest.describe( 'Org pain suite: our entry points', () => {
	wpTest.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	wpTest.afterAll( () => securityProbe( 'off' ) );

	wpTest( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	wpTest( 'refuse anonymous users, subscribers and a missing or wrong nonce', async ( { page, browser, baseURL, requestUtils } ) => {
		const created = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { ...SUBSCRIBER, email: 'perfsearch-subscriber@example.com', roles: [ 'subscriber' ] },
		} ) ) as { id: number };
		const anonymous = await request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const subscriberBrowser = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const subscriberPage = await subscriberBrowser.newPage();
			await submitLoginForm( subscriberPage, SUBSCRIBER.username, SUBSCRIBER.password );
			const probe = await subscriberPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const subscriberNonce = ( ( await probe.json() ) as Probe ).nonce;
			expect( subscriberNonce, "the subscriber's own REST nonce" ).not.toBe( '' );
			const formProbe = await subscriberPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfsearch_settings' );
			const subscriberFormNonce = ( ( await formProbe.json() ) as Probe ).nonce;
			const rankingProbe = await subscriberPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfsearch_ranking' );
			const subscriberRankingNonce = ( ( await rankingProbe.json() ) as Probe ).nonce;
			const rulesProbe = await subscriberPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfsearch_rules' );
			const subscriberRulesNonce = ( ( await rulesProbe.json() ) as Probe ).nonce;

			const before = ourState();
			for ( const route of ROUTES ) {
				const label = `${ route.method } ${ route.path }`;
				const refused = [
					[ `${ label } as anonymous`, await send( anonymous, route ) ],
					[ `${ label } as a subscriber, with their own valid nonce`, await send( subscriberPage.request, route, { 'X-WP-Nonce': subscriberNonce } ) ],
					[ `${ label } as the administrator, without a nonce`, await send( page.request, route ) ],
					[ `${ label } as the administrator, with a wrong nonce`, await send( page.request, route, { 'X-WP-Nonce': 'wrong00nonce' } ) ],
				] as const;
				for ( const [ what, response ] of refused ) {
					expect( [ 401, 403 ], `${ what } is refused (got ${ response.status() })` ).toContain( response.status() );
				}
			}
			for ( const [ form, nonce ] of [ [ 'settings', subscriberFormNonce ], [ 'ranking', subscriberRankingNonce ], [ 'rules', subscriberRulesNonce ] ] as const ) {
				const formRefused = [
					[ `the ${ form } form as anonymous`, await sendForm( anonymous, form, 'anything' ) ],
					[ `the ${ form } form as a subscriber, with their own valid nonce`, await sendForm( subscriberPage.request, form, nonce ) ],
					[ `the ${ form } form as the administrator, without a nonce`, await sendForm( page.request, form, '' ) ],
					[ `the ${ form } form as the administrator, with a wrong nonce`, await sendForm( page.request, form, 'wrong00nonce' ) ],
				] as const;
				for ( const [ what, response ] of formRefused ) {
					expect( [ 400, 401, 403 ], `${ what } is refused (got ${ response.status() })` ).toContain( response.status() );
				}
			}
			expect( ourState(), 'refused requests changed nothing' ).toBe( before );
		} finally {
			await anonymous.dispose();
			await subscriberBrowser.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ created.id }`, params: { force: true, reassign: 1 } } );
		}
	} );
} );
