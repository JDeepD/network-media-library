import { edit, expect, json, MEDIA, mediaFrame, NEWS, pickMedia, postId, rest, SHARED_UPLOADS, test } from './support';

test( 'Classic Editor inserts shared images and a gallery shortcode', async ( { page, fixtures, signIn } ) => {
	await signIn( 'editor' );
	await page.goto( NEWS + '/wp-admin/post-new.php?post_type=nml_classic' );
	await page.locator( '#title' ).fill( 'Classic shared gallery' );
	await page.getByRole( 'button', { name: 'Add Media', exact: true } ).click();
	await pickMedia( page, fixtures.classicItem, 'Insert into post' );

	const content = page.locator( '#content' );
	await expect( content ).toHaveValue( /wp-image-\d+/ );
	const inserted = await content.inputValue();
	expect( inserted ).toContain( `wp-image-${ fixtures.classicItem.id }` );
	expect( inserted ).toMatch( SHARED_UPLOADS );
	await content.fill( `${ inserted }\n\n[gallery ids="${ fixtures.landscape.id },${ fixtures.portrait.id }" size="large"]` );
	await page.locator( '#publish' ).click();
	await expect( page.getByText( 'Post published.' ) ).toBeVisible();
	// The classic CPT has no post REST endpoint. Reopening the edit form verifies the stored shortcode.
	await expect( content ).toHaveValue( /\[gallery ids="\d+,\d+"/ );
	await page.goto( `${ NEWS }/?p=${ postId( page ) }&post_type=nml_classic` );
	await expect( page.locator( `main img.wp-image-${ fixtures.classicItem.id }` ) ).toHaveAttribute( 'alt', fixtures.classicItem.alt );
	const gallery = page.locator( '.gallery' );
	await expect( gallery.locator( 'img' ) ).toHaveCount( 2 );
	await expect( gallery.locator( 'img' ).first() ).toHaveAttribute( 'alt', fixtures.landscape.alt );
	await expect( gallery.locator( 'img' ).last() ).toHaveAttribute( 'srcset', SHARED_UPLOADS );
	await expect( gallery ).toContainText( fixtures.landscape.caption );
} );

test( 'Classic Editor saves and removes a shared featured image on an initially unsaved story', async ( { page, fixtures, signIn } ) => {
	await signIn( 'editor' );
	await page.goto( NEWS + '/wp-admin/post-new.php?post_type=nml_classic' );
	await page.locator( '#title' ).fill( 'Classic shared featured image' );

	await page.getByRole( 'button', { name: 'Set featured image' } ).click();
	await expect( mediaFrame( page ) ).toBeVisible();
	await pickMedia( page, fixtures.portrait, 'Set featured image' );
	await expect( page.locator( '#_thumbnail_id' ) ).toHaveValue( String( fixtures.portrait.id ) );
	await page.locator( '#publish' ).click();
	await expect( page.getByText( 'Post published.' ) ).toBeVisible();
	const id = postId( page );
	await edit( page, id );
	await expect( page.locator( '#postimagediv img' ) ).toHaveAttribute( 'alt', fixtures.portrait.alt );
	await expect( page.locator( '#_thumbnail_id' ) ).toHaveValue( String( fixtures.portrait.id ) );
	const view = `${ NEWS }/?p=${ id }&post_type=nml_classic`;
	await page.goto( view );
	await expect( page.getByTestId( 'featured-image' ).locator( 'img' ) ).toHaveAttribute( 'srcset', SHARED_UPLOADS );

	await edit( page, id );
	await page.locator( '#remove-post-thumbnail' ).click();
	await expect( page.locator( '#_thumbnail_id' ) ).toHaveValue( '-1' );
	await page.locator( '#publish' ).click();
	await expect( page.getByText( 'Post updated.' ) ).toBeVisible();
	await edit( page, id );
	await expect( page.locator( '#postimagediv img' ) ).toHaveCount( 0 );
	await page.goto( view );
	await expect( page.getByTestId( 'featured-image' ).locator( 'img' ) ).toHaveCount( 0 );
} );

test( 'Classic Add Media leaves the shared attachment unattached to News', async ( { page, control, fixtures, signIn } ) => {
	await signIn( 'editor' );
	const item = fixtures.classicParentItem;
	const route = `wp/v2/media/${ item.id }`;
	expect( ( await json( await rest( control, MEDIA, route ) ) ).post ).toBeNull();
	await page.goto( NEWS + '/wp-admin/post-new.php?post_type=nml_classic' );
	await page.getByRole( 'button', { name: 'Add Media', exact: true } ).click();
	await pickMedia( page, item, 'Insert into post' );
	await expect( page.locator( '#content' ) ).toHaveValue( new RegExp( `wp-image-${ item.id }` ) );

	const shared = await json( await rest( control, MEDIA, route ) );
	expect( shared.post ).toBeNull();
} );
