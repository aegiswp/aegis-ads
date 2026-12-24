const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const NS = '/aegis-ads/v1';

test.describe( 'Whole ad is a link', () => {
	let adId = 0;
	let pageId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const ad = await requestUtils.rest( {
			path: `${ NS }/ads`,
			method: 'POST',
			data: {
				type: 'html',
				title: 'E2E whole-ad link',
				settings: {
					html: '<div style="padding:24px"><a href="https://example.com/e2e">E2E button</a></div>',
					link_all: '1',
				},
			},
		} );
		adId = ad.id;

		await requestUtils.rest( { path: `${ NS }/ads/${ adId }`, method: 'POST', data: { status: 'publish' } } );

		const created = await requestUtils.createPage( {
			title: 'E2E whole-ad link page',
			status: 'publish',
			content: `[aegis_ad id="${ adId }"]`,
		} );
		pageId = created.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { path: `/wp/v2/pages/${ pageId }`, method: 'DELETE', params: { force: true } } );
		}

		if ( adId ) {
			await requestUtils.rest( { path: `${ NS }/ads/${ adId }`, method: 'DELETE' } );
		}
	} );

	test( 'the ad form offers the option', async ( { page, admin } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=aegis-ads&tab=ads' );
		await page.getByText( 'E2E whole-ad link', { exact: true } ).first().click();

		await expect( page.getByLabel( 'Make the Whole Ad a Link' ) ).toBeChecked();
	} );

	test( 'a cover link fills the ad and stays out of keyboard and reader reach', async ( { page } ) => {
		await page.goto( `/?page_id=${ pageId }` );

		const ad = page.locator( `[data-aegis-ad="${ adId }"]` );
		const cover = ad.locator( '.aegis-ad__cover' );

		await expect( cover ).toHaveAttribute( 'href', 'https://example.com/e2e' );
		await expect( cover ).toHaveAttribute( 'tabindex', '-1' );
		await expect( cover ).toHaveAttribute( 'aria-hidden', 'true' );
		await expect( cover ).toHaveAttribute( 'rel', /sponsored/ );

		const inner = await ad.locator( '.aegis-ad__inner' ).boundingBox();
		const box = await cover.boundingBox();

		expect( Math.round( box.width ) ).toBe( Math.round( inner.width ) );
		expect( Math.round( box.height ) ).toBe( Math.round( inner.height ) );
	} );
} );
