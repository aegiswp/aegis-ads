const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const VIEWS = [ 'Overview', 'Delivery', 'Supply', 'Direct Sales', 'Insights', 'Settings' ];

test.describe( 'Ads Manager', () => {
	test( 'every view loads without a console error', async ( { page, admin } ) => {
		const problems = [];

		page.on( 'console', ( message ) => {
			if ( [ 'error', 'warning' ].includes( message.type() ) ) {
				problems.push( message.text() );
			}
		} );
		page.on( 'pageerror', ( error ) => problems.push( error.message ) );

		await admin.visitAdminPage( 'admin.php', 'page=aegis-ads' );

		const rail = page.locator( '.aad-rail' );

		for ( const view of VIEWS ) {
			const tool = rail.getByRole( 'button', { name: view, exact: true } );

			await tool.click();
			await expect( tool ).toHaveClass( /is-active/ );
		}

		expect( problems ).toEqual( [] );
	} );
} );
