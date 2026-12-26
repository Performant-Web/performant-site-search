import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { outboundLogger, testsCli } from './utils/debug-log';
import { searchFixtureV2 } from './utils/lab';

// F8, the results page's main flow with operators (SPEC §8): a phrase lists only the posts with the words side by side.
const SCREEN = '/wp-admin/options-general.php?page=performant-site-search';

test.describe( 'Phrases and operators', () => {
	test.beforeAll( () => {
		searchFixtureV2();
		testsCli( 'wp option update perfsearch_db_version 1' );
		outboundLogger( 'on' );
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
	} );

	test( 'A phrase finds the posts with the words side by side', async ( { page, browser } ) => {
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Build index' } ).first().click();
		await expect( async () => {
			testsCli( 'wp action-scheduler run --force' );
			await expect( page.locator( '[data-perfsearch-notice]' ) ).toContainText( /Search is on\. \d+ posts indexed\./, { timeout: 6000 } );
		} ).toPass( { timeout: 90000 } );

		const visitor = await browser.newContext( { baseURL: 'http://localhost:8888' } );
		const front = await visitor.newPage();
		await front.goto( '/?s=' + encodeURIComponent( '"red fox"' ) );
		await expect( front.locator( 'main' ) ).toContainText( 'Red fox' );
		await expect( front.locator( 'main' ) ).not.toContainText( 'Fox red' );
		await visitor.close();

		const form = page.locator( '[data-perfsearch-test]' );
		await form.getByRole( 'textbox' ).fill( '"red fox"' );
		await form.getByRole( 'button', { name: 'Test' } ).click();
		await expect( form.locator( '[data-perfsearch-test-result]' ) ).toContainText( 'Phrases are checked by word pairs.' );
	} );
} );
