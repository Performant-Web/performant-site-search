import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { testsCli, wpCli } from './utils/debug-log';

// The WooCommerce criteria of F1 and F3 (SPEC §12, the §11 row; #91). A logged-out product search sorted by
// price lists only the products matching the word, in price order (F3); a product whose catalog visibility
// is "Hidden" is in no one's results and has no row in `docs` (F1). Runs on a stack with WOOCOMMERCE=on.
const PRODUCTS: [ string, string, string ][] = [
	// Name, regular price, catalog visibility.
	[ 'Bread knife', '25', 'visible' ],
	[ 'Chef knife', '40', 'visible' ],
	[ 'Paring knife', '12', 'visible' ],
	[ 'Bread tin', '8', 'visible' ],
	[ 'Walnut cheeseboard', '30', 'hidden' ],
];
const HIDDEN = 'Walnut cheeseboard';

let ids: Record< string, number > = {};

function woocommerceActive(): boolean {
	return wpCli( 'plugin is-active woocommerce && echo yes' ).includes( 'yes' );
}

/** Products from the table above, made fresh for each test (names are this spec's own constants). */
function makeProducts(): Record< string, number > {
	const made: Record< string, number > = {};
	for ( const [ name, price, visibility ] of PRODUCTS ) {
		const id = testsCli( `wp wc product create --user=admin --name='${ name }' --regular_price=${ price } --catalog_visibility=${ visibility } --status=publish --porcelain` ).trim();
		made[ name ] = Number( id );
	}
	return made;
}

function deleteProducts(): void {
	const list = Object.values( ids ).filter( Boolean ).join( ' ' );
	if ( list ) {
		wpCli( `post delete ${ list } --force` );
	}
	ids = {};
}

/** A build from the CLI, from any state. */
function build(): void {
	testsCli( 'wp option delete perfsearch_state || true; wp performant-search build' );
}

/** Product titles in the results, in page order. */
async function productTitles( page: Page, query: string ): Promise< string[] > {
	await page.goto( `/?${ query }` );
	const names = [ ...PRODUCTS.map( ( [ name ] ) => name ), 'Carving set' ];
	const text = await page.locator( 'main' ).innerText();
	return names
		.filter( ( name ) => text.includes( name ) )
		.sort( ( a, b ) => text.indexOf( a ) - text.indexOf( b ) );
}

test.describe( 'WooCommerce (F1, F3)', () => {
	test.describe.configure( { timeout: 200_000 } );

	test.beforeEach( () => {
		test.skip( ! woocommerceActive(), 'WooCommerce is not active: run with WOOCOMMERCE=on (bin/dev up).' );
		ids = makeProducts();
		build();
	} );

	test.afterEach( () => {
		deleteProducts();
	} );

	test( 'a logged-out search sorted by price lists only matching products, in price order (F3)', async ( { browser } ) => {
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		const titles = await productTitles( visitor, 's=knife&post_type=product&orderby=price' );
		await context.close();
		expect( titles ).toEqual( [ 'Paring knife', 'Bread knife', 'Chef knife' ] );
	} );

	test( 'a hidden product is in no one\'s results and not in docs (F1)', async ( { browser, page } ) => {
		const query = 's=walnut+cheeseboard';
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		expect( await productTitles( visitor, query ), 'a visitor' ).not.toContain( HIDDEN );
		await context.close();
		expect( await productTitles( page, query ), 'the administrator' ).not.toContain( HIDDEN );

		const rows = wpCli( `db query "SELECT COUNT(*) FROM wp_perfsearch_docs WHERE post_id = ${ ids[ HIDDEN ] }" --skip-column-names` ).trim();
		expect( rows, 'rows in docs for the hidden product' ).toBe( '0' );
	} );
} );

/** PHP run in the site with WooCommerce's CRUD classes (double quotes only: the script sits in single quotes). */
function evalPhp( php: string ): string {
	return testsCli( `wp eval '${ php }'` ).trim();
}

/** Titles of the products listed for a search by a logged-out visitor (product post type). */
async function visitorTitles( browser: Browser, query: string ): Promise< string[] > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const visitor = await context.newPage();
	const titles = await productTitles( visitor, `s=${ encodeURIComponent( query ) }&post_type=product` );
	await context.close();
	return titles;
}

// F13 (SPEC §8, §12): SKUs, a variation's SKU, attribute values, and a hidden product's SKU.
test.describe( 'WooCommerce (F13)', () => {
	test.describe.configure( { timeout: 240_000 } );
	const VARIABLE = 'Carving set';
	let variationId = 0;

	test.beforeEach( () => {
		test.skip( ! woocommerceActive(), 'WooCommerce is not active: run with WOOCOMMERCE=on (bin/dev up).' );
		ids = makeProducts();
		const out = evalPhp( [
			'if ( ! taxonomy_exists( "pa_material" ) ) { wc_create_attribute( array( "name" => "Material", "slug" => "material" ) ); register_taxonomy( "pa_material", "product" ); }',
			`$bread = wc_get_product( ${ ids[ 'Bread knife' ] } ); $bread->set_sku( "BK-100" ); $bread->save();`,
			'wp_set_object_terms( $bread->get_id(), "Stainless", "pa_material" );',
			`$hidden = wc_get_product( ${ ids[ HIDDEN ] } ); $hidden->set_sku( "HID-1" ); $hidden->save();`,
			`$v = new WC_Product_Variable(); $v->set_name( "${ VARIABLE }" ); $v->set_status( "publish" ); $v->save();`,
			'$var = new WC_Product_Variation(); $var->set_parent_id( $v->get_id() ); $var->set_sku( "BK-200" ); $var->set_regular_price( "50" ); $var->set_status( "publish" ); $var->save();',
			'echo $v->get_id() . "," . $var->get_id();',
		].join( ' ' ) );
		const [ parent, variation ] = out.split( ',' ).map( Number );
		ids[ VARIABLE ] = parent;
		variationId = variation;
		build();
	} );

	test.afterEach( () => {
		deleteProducts();
	} );

	test( 'a SKU, a variation SKU, an attribute value and a hidden SKU behave as F13 says', async ( { browser } ) => {
		// Step 1: the SKU, as typed and with a space for the dash.
		expect( ( await visitorTitles( browser, 'bk-100' ) )[ 0 ], 'bk-100' ).toBe( 'Bread knife' );
		expect( ( await visitorTitles( browser, 'BK 100' ) )[ 0 ], 'BK 100' ).toBe( 'Bread knife' );

		// Step 2: a variation's SKU finds the parent once, never the variation's own title.
		const variable = await visitorTitles( browser, 'bk-200' );
		expect( variable, 'bk-200' ).toEqual( [ VARIABLE ] );

		// Step 3: an attribute value.
		expect( await visitorTitles( browser, 'stainless' ), 'stainless' ).toContain( 'Bread knife' );

		// Step 4: a hidden product's SKU lists nothing.
		expect( await visitorTitles( browser, 'hid-1' ), 'hid-1' ).toEqual( [] );

		// Step 5: a changed variation SKU, once the queue is worked.
		evalPhp( `$var = wc_get_product( ${ variationId } ); $var->set_sku( "BK-201" ); $var->save();` );
		testsCli( 'wp performant-search update' );
		expect( await visitorTitles( browser, 'bk-201' ), 'bk-201' ).toEqual( [ VARIABLE ] );
		expect( await visitorTitles( browser, 'bk-200' ), 'bk-200 after the change' ).toEqual( [] );
	} );
} );
