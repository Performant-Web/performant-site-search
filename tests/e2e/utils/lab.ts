import { testsCli } from './debug-log';

const LAB_MU = 'wp-content/mu-plugins/perfsearch-lab.php';

/**
 * Test-only site-search lab (tests/e2e/fixtures/search-lab.php, SPEC §12): `on` copies it into the tests
 * site's mu-plugins, `off` clears every switch and removes it.
 */
export function lab( action: 'on' | 'off' ): void {
	if ( action === 'on' ) {
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-site-search/tests/e2e/fixtures/search-lab.php ${ LAB_MU }` );
		return;
	}
	testsCli( `if [ -f ${ LAB_MU } ]; then wp perfsearch-lab off; fi; rm -f ${ LAB_MU }` );
}

/** `wp perfsearch-lab <args>`, for arguments the spec builds from its own constants. */
export function labCommand( args: string ): string {
	return testsCli( `wp perfsearch-lab ${ args }` );
}

/** Creates the search fixture; row number (1 to 17) → post ID. */
export function searchFixture(): Record< number, number > {
	const out = testsCli( 'wp eval-file wp-content/plugins/performant-site-search/tests/fixtures/search/create.php' );
	return JSON.parse( out.trim().split( '\n' ).pop() ?? '{}' );
}

/** Creates the v0.2 search fixture; row number (1 to 14, V1 to V14) → post ID. */
export function searchFixtureV2(): Record< number, number > {
	const out = testsCli( 'wp eval-file wp-content/plugins/performant-site-search/tests/fixtures/search-v2/create.php' );
	return JSON.parse( out.trim().split( '\n' ).pop() ?? '{}' );
}
