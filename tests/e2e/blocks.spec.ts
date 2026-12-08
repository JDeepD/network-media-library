import type { Locator } from '@playwright/test';
import {
	edit, editorBlock, expect, json, mediaFrame, newBlockPost, NEWS,
	pickMedia, post, postId, postTypes, readyEditor, rest, SHARED_UPLOADS, test,
} from './support';

async function expectImage( image: Locator, alt: string ) {
	await expect( image ).toHaveAttribute( 'src', SHARED_UPLOADS );
	await expect( image ).toHaveAttribute( 'srcset', SHARED_UPLOADS );
	await expect( image ).toHaveAttribute( 'sizes', /\d/ );
	await expect( image ).toHaveAttribute( 'alt', alt );
	await expect.poll( () => image.evaluate( ( img: HTMLImageElement ) => img.naturalWidth ) ).toBeGreaterThan( 0 );
}

for ( const { name, type, route } of postTypes ) {
	test( `shared blocks and featured image survive a saved ${ name }`, async ( { page, control, editor, fixtures, signIn } ) => {
		await signIn( 'editor' );
		await newBlockPost( page, type, `Shared blocks in a ${ name }` );
		const { landscape, portrait } = fixtures;
		expect( fixtures.collision ).toBe( landscape.id );

		await editor.insertBlock( { name: 'core/image' } );
		const imageBlock = editorBlock( editor, 'image' ).first();
		await imageBlock.getByRole( 'button', { name: 'Media Library' } ).click();
		await pickMedia( page, portrait, 'Select' );
		await expect( imageBlock.locator( 'img' ) ).toHaveAttribute( 'alt', portrait.alt );
		// Core exposes the attachment caption for insertion when choosing an image.
		await expect( imageBlock.locator( 'figcaption' ) ).toHaveText( portrait.caption );

		await editor.insertBlock( { name: 'core/gallery' } );
		const gallery = editorBlock( editor, 'gallery' );
		await gallery.getByRole( 'button', { name: 'Media Library' } ).click();
		await pickMedia( page, [ landscape, portrait ], 'Create a new gallery' );
		await mediaFrame( page ).getByRole( 'button', { name: 'Insert gallery', exact: true } ).click();

		await editor.insertBlock( { name: 'core/cover' } );
		const cover = editorBlock( editor, 'cover' );
		await cover.getByRole( 'button', { name: 'Media Library' } ).click();
		await pickMedia( page, portrait, 'Select' );

		await editor.insertBlock( { name: 'core/media-text' } );
		const mediaText = editorBlock( editor, 'media-text' );
		await mediaText.getByRole( 'button', { name: 'Media Library' } ).click();
		await pickMedia( page, landscape, 'Select' );

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: new RegExp( `^${ name }$`, 'i' ) } ).click();
		await page.getByRole( 'button', { name: 'Set featured image', exact: true } ).click();
		await pickMedia( page, landscape, 'Set featured image' );

		await editor.publishPost();
		const id = postId( page );
		const saved = await post( control, route, id );
		expect( saved.featured_media ).toBe( landscape.id );
		expect( saved.content.raw ).toContain( `<!-- wp:image {"id":${ portrait.id }` );
		expect( saved.content.raw ).toMatch( new RegExp( `<!-- wp:cover {[^}]*"id":${ portrait.id }` ) );
		expect( saved.content.raw ).toMatch( new RegExp( `<!-- wp:media-text {[^}]*"mediaId":${ landscape.id }` ) );
		expect( saved.content.raw ).toContain( '<!-- wp:gallery' );
		expect( saved.content.raw ).toContain( `<!-- wp:image {"id":${ landscape.id }` );

		await edit( page, id );
		await readyEditor( page );
		await expect( imageBlock.locator( 'img' ) ).toHaveAttribute( 'alt', portrait.alt );
		await expect( gallery.locator( 'img' ) ).toHaveCount( 2 );
		await expect( gallery.locator( 'img' ).first() ).toHaveAttribute( 'src', SHARED_UPLOADS );
		await expect( cover.locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
		await expect( mediaText.locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );

		await page.goto( saved.link );
		const standalone = page.locator( '.wp-block-image:not(.wp-block-gallery .wp-block-image)' ).first();
		await expectImage( standalone.locator( 'img' ), portrait.alt );
		await expect( standalone.locator( 'figcaption' ) ).toHaveText( portrait.caption );
		await expectImage( page.locator( `.wp-block-gallery img.wp-image-${ portrait.id }` ), portrait.alt );
		await expect( page.locator( `.wp-block-gallery img.wp-image-${ landscape.id }` ) ).toHaveAttribute( 'alt', landscape.alt );
		await expect( page.locator( '.wp-block-cover img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
		await expect( page.locator( '.wp-block-media-text__media img' ) ).toHaveAttribute( 'alt', landscape.alt );
		await expectImage( page.getByTestId( 'featured-image' ).locator( 'img' ), landscape.alt );
		await expect( page.getByTestId( 'featured-image' ).locator( 'img' ) ).toHaveAttribute( 'src', new RegExp( `/sites/2/.+/${ landscape.slug }` ) );
	} );
}

test( 'the Image block lightbox opens the full shared image', async ( { page, control, editor, fixtures, signIn } ) => {
	await signIn( 'editor' );
	await newBlockPost( page, 'post', 'Shared lightbox' );
	await editor.insertBlock( { name: 'core/image' } );
	await editorBlock( editor, 'image' ).getByRole( 'button', { name: 'Media Library' } ).click();
	await pickMedia( page, fixtures.portrait, 'Select' );
	await page.getByRole( 'button', { name: 'Link', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: /Enlarge on click/ } ).click();
	await editor.publishPost();

	const saved = await post( control, 'posts', postId( page ) );
	expect( saved.content.raw ).toContain( '"lightbox":{"enabled":true}' );
	await page.goto( saved.link );
	await page.getByRole( 'button', { name: 'Enlarge', exact: true } ).click();
	const lightbox = page.getByRole( 'dialog', { name: /enlarged image/i } );
	await expect( lightbox ).toBeVisible();
	const image = lightbox.locator( 'img[data-wp-bind--src="state.enlargedSrc"]' );
	await expect( image ).toHaveAttribute( 'src', fixtures.portrait.url );
	await expect.poll( () => image.evaluate( ( img: HTMLImageElement ) => img.naturalWidth ) ).toBeGreaterThan( 0 );
} );

test( 'the Site Logo block saves a shared image for the News site', async ( { page, control, editor, fixtures, signIn } ) => {
	await signIn( 'admin' );
	const draft = await json( await rest( control, NEWS, 'wp/v2/pages', {
		method: 'POST',
		data: { title: 'Shared News logo', status: 'draft', content: '<!-- wp:site-logo /-->' },
	} ) );
	await edit( page, draft.id );
	await readyEditor( page );
	const block = editorBlock( editor, 'site-logo' );
	await block.click();
	await block.getByRole( 'button', { name: 'Choose logo' } ).click();
	await pickMedia( page, fixtures.landscape, 'Select' );
	await expect( block.locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
	await editor.publishPost();
	const settings = await json( await rest( control, NEWS, 'wp/v2/settings' ) );
	expect( settings.site_logo ).toBe( fixtures.landscape.id );

	const saved = await post( control, 'pages', draft.id );
	await page.goto( saved.link );
	const logo = page.locator( 'main .wp-block-site-logo img' ).first();
	await expect( logo ).toHaveAttribute( 'src', SHARED_UPLOADS );
	await expect( logo ).toHaveAttribute( 'alt', fixtures.landscape.alt );
} );
