const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const VIEWS = [ 'Overview', 'Ads', 'Placements', 'Groups', 'Networks', 'ads.txt', 'Advertisers', 'Packages', 'Insights', 'General' ];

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

		const sections = page.locator( '.aegis-app-sub--sections' );

		for ( const view of VIEWS ) {
			const link = sections.getByRole( 'link', { name: view, exact: true } ).first();

			await link.click();
			await expect( link ).toHaveClass( /is-active/ );
		}

		expect( problems ).toEqual( [] );
	} );
} );
