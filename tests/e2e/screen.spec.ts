import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';
import { searchFixture } from './utils/lab';

// F6, the Overview's main flow (SPEC §8): Build index, the progress announced, and "Test a search".
const OURS = 'plugins/performant-site-search/';
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';

test.describe( 'Settings → Site Search: Overview', () => {
	test.beforeAll( () => {
		searchFixture();
		// Nothing sets this yet (the activation work is not in the code), and the scheduled build job does nothing without it.
		testsCli( 'wp option update perfsearch_db_version 1' );
		outboundLogger( 'on' );
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
	} );

	test( 'Build index, then Test a search', async ( { page } ) => {
		outboundRequests();
		await page.goto( SCREEN );

		await page.getByRole( 'button', { name: 'Build index' } ).first().click();
		await expect( page.locator( '[data-perfsearch-live]' ) ).toContainText( 'Building the index' );
		// The build runs in Action Scheduler; the test stands in for the visits that would spawn it.
		await expect( async () => {
			testsCli( 'wp action-scheduler run --force' );
			await expect( page.locator( '[data-perfsearch-notice]' ) ).toContainText( /Search is on\. \d+ posts indexed\./ , { timeout: 6000 } );
		} ).toPass( { timeout: 90000 } );
		await expect( page.locator( '[data-perfsearch-notice]' ) ).toHaveClass( /notice-success/ );

		const form = page.locator( '[data-perfsearch-test]' );
		await form.getByRole( 'textbox' ).fill( 'sourdouhg' );
		await form.getByRole( 'button', { name: 'Test' } ).click();
		const result = form.locator( '[data-perfsearch-test-result]' );
		await expect( result ).toContainText( 'sourdough — swapped letters — in 2 posts' );
		await expect( result ).toContainText( 'Mode: all words' );
		await expect( result ).toContainText( 'Total: 2' );
		const titles = await result.locator( 'tbody tr td:first-child' ).allTextContents();
		expect( titles ).toEqual( [ 'Sourdough bread for beginners', 'About the bakery' ] );

		await form.getByRole( 'textbox' ).fill( '!!!' );
		await form.getByRole( 'button', { name: 'Test' } ).click();
		await expect( result ).toContainText( 'Type at least one word of two letters or more.' );

		// Requests from our files only (SPEC §13): WP-Cron's and Action Scheduler's loopbacks and core's update ping are not ours.
		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'outbound requests from our files (Must never 1)' ).toEqual( [] );
	} );
} );
