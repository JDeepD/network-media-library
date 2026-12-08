import {
	assertSharedUpload, edit, editorBlock, expect, imageFile, json, MEDIA, mediaFrame, mediaTile,
	newBlockPost, NEWS, pickMedia, post, postId, readyEditor, rest, SHARED_UPLOADS, test, uploadFromChooser,
} from './support';

test( 'a non-member Editor uses the Image block upload button', async ( { page, editor, control, signIn } ) => {
	await signIn( 'editor' );
	await newBlockPost( page, 'post', 'Image block upload' );
	await editor.insertBlock( { name: 'core/image' } );

	const slug = 'news-image-block-upload';
	const block = editorBlock( editor, 'image' );
	const upload = page.waitForResponse( ( response ) =>
		response.request().method() === 'POST' &&
		response.url().includes( '/news/wp-json/wp/v2/media' ),
		{ timeout: 30_000 }
	);
	await block.locator( 'input[type="file"]' ).setInputFiles( imageFile( slug ) );
	expect( ( await upload ).status() ).toBe( 201 );
	await expect( block.locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );

	await editor.publishPost();
	const saved = await post( control, 'posts', postId( page ) );
	const uploaded = await assertSharedUpload( control, slug );
	expect( saved.content.raw ).toContain( `"id":${ uploaded.id }` );
	await page.goto( saved.link );
	await expect( page.locator( `img.wp-image-${ uploaded.id }` ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
} );

test( 'a non-member Editor uploads from the media modal and inserts the image', async ( { page, editor, control, signIn } ) => {
	await signIn( 'editor' );
	await newBlockPost( page, 'post', 'Media modal upload' );
	await editor.insertBlock( { name: 'core/image' } );
	await editorBlock( editor, 'image' ).getByRole( 'button', { name: 'Media Library' } ).click();

	const slug = 'news-modal-upload';
	const modal = mediaFrame( page );
	await modal.getByRole( 'tab', { name: 'Upload files' } ).click();
	await uploadFromChooser( page, modal.getByRole( 'button', { name: 'Select Files' } ), slug );
	await modal.getByRole( 'button', { name: 'Select', exact: true } ).click();
	await expect( editorBlock( editor, 'image' ).locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );

	await editor.publishPost();
	const id = postId( page );
	const uploaded = await assertSharedUpload( control, slug );
	const saved = await post( control, 'posts', id );
	expect( saved.content.raw ).toContain( `"id":${ uploaded.id }` );
	await edit( page, id );
	await readyEditor( page );
	await expect( editorBlock( editor, 'image' ).locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
} );

test( 'a non-member Editor uploads from the News Media grid', async ( { page, control, signIn } ) => {
	await signIn( 'editor' );
	await page.goto( NEWS + '/wp-admin/upload.php?mode=grid' );
	await page.getByRole( 'button', { name: 'Add Media File', exact: true } ).click();

	const slug = 'news-grid-upload';
	await uploadFromChooser( page, page.getByRole( 'button', { name: 'Select Files' } ), slug );
	await expect( page.locator( '.attachment img[src*="' + slug + '"]' ) ).toBeVisible();
	await assertSharedUpload( control, slug );
} );

test( 'a non-member Editor uploads through the browser uploader form', async ( { page, control, signIn } ) => {
	await signIn( 'editor' );
	await page.goto( NEWS + '/wp-admin/media-new.php?browser-uploader' );
	const slug = 'news-browser-form-upload';
	await page.locator( '#async-upload' ).setInputFiles( imageFile( slug ) );
	await page.locator( '#html-upload' ).click();
	await expect( page ).toHaveURL( new RegExp( NEWS + '/wp-admin/upload.php' ) );
	await assertSharedUpload( control, slug );
} );

test( 'News forces grid mode and searches the shared library in both views', async ( { page, editor, fixtures, signIn } ) => {
	await signIn( 'editor' );
	await page.goto( NEWS + '/wp-admin/upload.php?mode=list' );
	await expect( page ).toHaveURL( /\/news\/wp-admin\/upload\.php\?mode=grid$/ );
	const grid = page.locator( '.media-frame' );
	await expect( mediaTile( grid, fixtures.landscape ) ).toBeVisible();
	await grid.getByRole( 'searchbox' ).fill( fixtures.landscape.title );
	await expect( mediaTile( grid, fixtures.portrait ) ).toHaveCount( 0 );
	await expect( mediaTile( grid, fixtures.landscape ) ).toBeVisible();

	await newBlockPost( page, 'post', 'Search shared media' );
	await editor.insertBlock( { name: 'core/image' } );
	await editorBlock( editor, 'image' ).getByRole( 'button', { name: 'Media Library' } ).click();
	const modal = mediaFrame( page );
	await expect( mediaTile( modal, fixtures.landscape ) ).toBeVisible();
	await modal.getByRole( 'searchbox' ).fill( fixtures.landscape.title );
	await expect( mediaTile( modal, fixtures.portrait ) ).toHaveCount( 0 );
	await pickMedia( page, fixtures.landscape, 'Select' );
	await expect( editorBlock( editor, 'image' ).locator( 'img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
} );

test( 'the media site keeps its list view and regular upload behavior', async ( { page, control, signIn } ) => {
	await signIn( 'mediaAuthor' );
	await page.goto( MEDIA + '/wp-admin/upload.php?mode=list' );
	await expect( page.locator( 'table.media' ) ).toBeVisible();
	await page.locator( '#wpbody-content' ).getByRole( 'link', { name: 'Add Media File', exact: true } ).click();
	await page.getByRole( 'button', { name: 'browser uploader', exact: true } ).click();

	const slug = 'media-stock-upload';
	await page.locator( '#async-upload' ).setInputFiles( imageFile( slug ) );
	await page.locator( '#html-upload' ).click();
	await expect( page ).toHaveURL( /\/media\/wp-admin\/upload\.php/ );
	const uploaded = await assertSharedUpload( control, slug );
	const me = await json( await rest( page, MEDIA, 'wp/v2/users/me' ) );
	expect( uploaded.author ).toBe( me.id );
} );
