import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F14, F15: the Rules tab's main flow.
test.beforeAll( () => {
	testsCli( 'wp plugin activate performant-site-search' );
	testsCli( 'wp option delete perfsearch_settings' );
	testsCli( 'wp option update perfsearch_db_version 1' );
} );

// Clear both kinds through the plugin's own code, so the rules table and the settings flags stay in step
// for the specs that run after this one (the flags are set false by the save).
test.afterAll( () => {
	testsCli( "wp eval \"\\Performant\\SiteSearch\\Rules::save( array( 'synonyms' => array(), 'redirects' => array() ) );\"" );
	testsCli( 'wp option delete perfsearch_settings' );
} );

test( 'saves a synonym group and a redirect, and refuses another host', async ( { admin, page } ) => {
	await admin.visitAdminPage( 'options-general.php', 'page=performant-site-search&tab=rules' );
	await page.getByLabel( 'Synonyms', { exact: true } ).fill( 'car, automobile' );
	await page.getByLabel( 'Redirects', { exact: true } ).fill( 'opening hours → /contact/' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await expect( page.getByLabel( 'Synonyms', { exact: true } ) ).toHaveValue( 'car, automobile' );
	await expect( page.getByLabel( 'Redirects', { exact: true } ) ).toHaveValue( 'opening hours → /contact/' );

	await page.getByLabel( 'Redirects', { exact: true } ).fill( 'x → https://example.org/' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Use a page on this site.' ).first() ).toBeVisible();
	await expect( page.getByLabel( 'Redirects', { exact: true } ) ).toHaveAttribute( 'aria-invalid', 'true' );
} );
