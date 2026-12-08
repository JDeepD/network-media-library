import type { Locator, Page } from '@playwright/test';
import {
	edit, expect, json, MEDIA, mediaFrame, mediaTile, NEWS,
	pickMedia, post, postTypes, readyEditor, rest, SHARED_UPLOADS, test,
} from './support';

async function openMetaBoxes( page: Page, field: Locator ) {
	const toggle = page.getByRole( 'button', { name: 'Meta Boxes', exact: true } );
	await expect( toggle ).toBeVisible();
	if ( await toggle.getAttribute( 'aria-expanded' ) !== 'true' ) {
		await toggle.press( 'Enter' );
	}
	await expect( field ).toBeVisible();
}

for ( const { name, route } of postTypes ) {
	test( `SCF Image, File and Gallery selections persist on a ${ name }`, async ( { page, control, fixtures, signIn } ) => {
		await signIn( 'editor' );
		const draft = await json( await rest( control, NEWS, 'wp/v2/' + route, {
			method: 'POST',
			data: { title: `SCF on a ${ name }`, status: 'publish' },
		} ) );
		await edit( page, draft.id );
		await readyEditor( page );
		const image = page.locator( '.acf-field[data-name="nml_image"]' );
		const file = page.locator( '.acf-field[data-name="nml_file"]' );
		const gallery = page.locator( '.acf-field[data-name="nml_gallery"]' );
		await openMetaBoxes( page, image );

		await image.getByRole( 'link', { name: 'Add Image' } ).click();
		await pickMedia( page, fixtures.portrait, 'Select' );
		await expect( mediaFrame( page ) ).toBeHidden();
		await expect( image.locator( 'input[type="hidden"]' ) ).toHaveValue( String( fixtures.portrait.id ) );

		await file.getByRole( 'link', { name: 'Add File' } ).click();
		await pickMedia( page, fixtures.file, 'Select' );
		await expect( mediaFrame( page ) ).toBeHidden();
		await expect( file.locator( 'input[type="hidden"]' ) ).toHaveValue( String( fixtures.file.id ) );

		await gallery.getByRole( 'link', { name: 'Add to gallery' } ).click();
		await pickMedia( page, [ fixtures.landscape, fixtures.portrait ], 'Select' );
		await expect( mediaFrame( page ) ).toBeHidden();
		await expect( gallery.locator( '.acf-gallery-attachment' ) ).toHaveCount( 2 );

		const save = page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: 'Save', exact: true } );
		await expect( save ).toBeEnabled();
		await expect( save ).not.toHaveAttribute( 'aria-disabled', 'true' );
		const metaBoxSaved = page.waitForResponse( ( response ) =>
			response.request().method() === 'POST' &&
			response.url().includes( 'meta-box-loader=1' ) &&
			response.url().includes( `post=${ draft.id }` ),
			{ timeout: 30_000 }
		);
		await save.click();
		expect( ( await metaBoxSaved ).status() ).toBeLessThan( 400 );
		await expect.poll( async () => ( await post( control, route, draft.id ) ).acf.nml_image?.id ).toBe( fixtures.portrait.id );

		await edit( page, draft.id );
		await readyEditor( page );
		await openMetaBoxes( page, image );
		await expect( image.locator( 'input[type="hidden"]' ) ).toHaveValue( String( fixtures.portrait.id ) );
		await expect( image.locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
		await expect( file.locator( 'input[type="hidden"]' ) ).toHaveValue( String( fixtures.file.id ) );
		await expect( file.locator( 'a[data-name="filename"]' ) ).toHaveAttribute( 'href', fixtures.file.url );
		await expect( gallery.locator( '.acf-gallery-attachment' ) ).toHaveCount( 2 );
		for ( const item of [ fixtures.landscape, fixtures.portrait ] ) {
			await expect( gallery.locator( `[data-id="${ item.id }"] img` ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
		}

		const saved = await post( control, route, draft.id );
		expect( saved.acf ).toMatchObject( {
			nml_image: expect.objectContaining( { id: fixtures.portrait.id, url: fixtures.portrait.url } ),
			nml_file: fixtures.file.url,
			nml_gallery: [ fixtures.landscape.id, fixtures.portrait.id ],
		} );
		const standard = await json( await rest( control, NEWS, `wp/v2/${ route }/${ draft.id }?acf_format=standard` ) );
		expect( standard.acf.nml_gallery ).toEqual( [ fixtures.landscape, fixtures.portrait ].map(
			( item ) => expect.objectContaining( { id: item.id, url: item.url } )
		) );
		await page.goto( saved.link );
		await expect( page.getByTestId( 'scf-image' ) ).toHaveAttribute( 'src', fixtures.portrait.url );
		await expect( page.getByTestId( 'scf-file' ) ).toHaveAttribute( 'href', fixtures.file.url );
		await expect( page.getByTestId( 'scf-gallery' ) ).toHaveCount( 2 );
		await expect( page.getByTestId( 'scf-gallery' ).first() ).toHaveAttribute( 'src', fixtures.landscape.url );
		await expect( page.getByTestId( 'scf-gallery' ).last() ).toHaveAttribute( 'src', fixtures.portrait.url );
	} );
}

test( 'SCF attachment credit is edited on News and stored in the media library', async ( { page, control, fixtures, signIn } ) => {
	await signIn( 'editor' );
	const item = fixtures.creditItem;
	const grid = NEWS + '/wp-admin/upload.php?mode=grid';
	await page.goto( grid );
	await mediaTile( page.locator( '.media-frame' ), item ).click();
	const credit = mediaFrame( page ).getByLabel( 'Photographer credit' );
	await expect( credit ).toBeEditable();
	const save = page.waitForResponse( ( response ) =>
		response.url().includes( '/news/wp-admin/admin-ajax.php' ) &&
		response.request().postData()?.includes( 'action=save-attachment-compat' ) === true
	);
	await credit.fill( 'Shared assignment photographer' );
	await credit.press( 'Tab' );
	expect( ( await ( await save ).json() ).success ).toBe( true );

	const stored = await json( await rest( control, MEDIA, 'nml-e2e/v1/attachments', { params: { slug: item.slug } } ) );
	expect( stored ).toEqual( [ expect.objectContaining( { id: item.id, credit: 'Shared assignment photographer' } ) ] );
	await page.goto( grid );
	await mediaTile( page.locator( '.media-frame' ), item ).click();
	await expect( credit ).toHaveValue( 'Shared assignment photographer' );
} );
