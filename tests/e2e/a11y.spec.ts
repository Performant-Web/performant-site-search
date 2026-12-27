import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { searchFixture } from './utils/lab';
import { testsCli } from './utils/debug-log';

// F6 (SPEC §8, §12): axe-core, the keyboard and the live region on each tab of Settings → Site Search.
// axe-core comes with @wordpress/scripts; it is loaded as a script, so there is no new dependency.
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';
const TABS = [ 'overview', 'searches', 'settings' ];
const CONTROLS = 'a[href], button, input:not([type="hidden"]), select, textarea';

type AxeResult = { violations: { id: string; impact: string | null; help: string; nodes: { target: unknown[] }[] }[] };

async function axeViolations( page: Page ): Promise< string[] > {
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	const result = await page.evaluate( async () => {
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		return ( window as any ).axe.run( { include: [ [ '.wrap' ] ] } );
	} ) as AxeResult;
	return result.violations
		.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' )
		.map( ( v ) => `${ v.impact } ${ v.id }: ${ v.help } (${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) })` );
}

/** The visible, enabled controls of our page, in DOM order, with an approximate accessible name. */
async function controlsOnPage( page: Page ): Promise< { index: number; name: string }[] > {
	return page.evaluate( ( selector ) => {
		const nameOf = ( el: HTMLElement ): string => {
			const labelled = el.getAttribute( 'aria-labelledby' );
			if ( labelled ) {
				return labelled.split( ' ' ).map( ( id ) => document.getElementById( id )?.textContent ?? '' ).join( ' ' ).trim();
			}
			const aria = el.getAttribute( 'aria-label' );
			if ( aria ) {
				return aria.trim();
			}
			const labels = ( el as HTMLInputElement ).labels;
			if ( labels && labels.length ) {
				return Array.from( labels ).map( ( l ) => l.textContent ?? '' ).join( ' ' ).trim();
			}
			return ( el.textContent || ( el as HTMLInputElement ).value || el.getAttribute( 'title' ) || '' ).trim();
		};
		const all = Array.from( document.querySelectorAll< HTMLElement >( `.wrap ${ selector.split( ', ' ).join( ', .wrap ' ) }` ) );
		return all
			.map( ( el, index ) => ( { el, index } ) )
			.filter( ( { el } ) => el.checkVisibility() && ! ( el as HTMLInputElement ).disabled )
			.map( ( { el, index } ) => ( { index, name: nameOf( el ) } ) );
	}, CONTROLS );
}

test.describe( 'Settings → Site Search: accessibility', () => {
	test.beforeAll( () => {
		searchFixture();
		testsCli( 'wp option update perfsearch_db_version 1' );
		// This spec runs first on a fresh site, where activation has already asked for a build that nothing has run:
		// the Build index button would get "A build is already running." Start from a site with no state, as the
		// Overview and Settings specs do.
		testsCli( 'wp option delete perfsearch_state' );
	} );

	test( 'the axe check can fail: an unnamed button is reported', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=overview` );
		await expect( page.locator( '.wrap h1' ) ).toBeVisible();
		await page.evaluate( () => {
			const bad = document.createElement( 'button' );
			bad.id = 'perfsearch-axe-selfcheck';
			document.querySelector( '.wrap' )?.appendChild( bad );
		} );
		expect( ( await axeViolations( page ) ).join( '\n' ) ).toContain( 'button-name' );
		await page.evaluate( () => document.getElementById( 'perfsearch-axe-selfcheck' )?.remove() );
		expect( await axeViolations( page ) ).toEqual( [] );
	} );

	for ( const tab of TABS ) {
		test( `axe-core finds no serious or critical violation on ${ tab }`, async ( { page } ) => {
			await page.goto( `${ SCREEN }&tab=${ tab }` );
			await expect( page.locator( '.wrap h1' ) ).toBeVisible();
			expect( await axeViolations( page ) ).toEqual( [] );
		} );

		test( `Tab reaches every named control on ${ tab }, with no trap`, async ( { page } ) => {
			await page.goto( `${ SCREEN }&tab=${ tab }` );
			await expect( page.locator( '.wrap h1' ) ).toBeVisible();
			const controls = await controlsOnPage( page );
			expect( controls.length ).toBeGreaterThan( 0 );
			for ( const control of controls ) {
				expect( control.name, `control #${ control.index } has an accessible name` ).not.toBe( '' );
			}

			// Start from the page's first control, then Tab through; each control must take focus in order.
			const all = page.locator( `.wrap ${ CONTROLS.split( ', ' ).join( ', .wrap ' ) }` );
			await all.nth( controls[ 0 ].index ).focus();
			for ( const control of controls ) {
				const focusedIndex = await page.evaluate( ( selector ) => {
					const list = Array.from( document.querySelectorAll( `.wrap ${ selector.split( ', ' ).join( ', .wrap ' ) }` ) );
					return list.indexOf( document.activeElement as Element );
				}, CONTROLS );
				expect( focusedIndex, `focus is on ${ control.name }` ).toBe( control.index );
				await page.keyboard.press( 'Tab' );
			}
			// One more Tab past the last control must leave our page content: no trap.
			const insideWrap = await page.evaluate( () => !! document.activeElement?.closest( '.wrap' ) );
			expect( insideWrap, 'focus left .wrap after the last control' ).toBe( false );
		} );
	}

	test( 'Build index with the keyboard is announced in the live region', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=overview` );
		const build = page.getByRole( 'button', { name: 'Build index' } ).first();
		await build.focus();
		await page.keyboard.press( 'Enter' );
		const live = page.locator( '[data-perfsearch-live]' );
		await expect( live ).toHaveAttribute( 'aria-live', 'polite' );
		try {
			await expect( live ).toContainText( 'Building the index' );
		} finally {
			// Leave no build running for the specs after this one.
			await expect( async () => {
				testsCli( 'wp action-scheduler run --force' );
				await expect( page.locator( '[data-perfsearch-notice]' ) ).toContainText( /Search is on\./, { timeout: 6000 } );
			} ).toPass( { timeout: 90000 } );
		}
	} );
} );
