import {
	assertSharedUpload, editorBlock, expect, imageFile, json, MEDIA, mediaFrame, mediaTile,
	newBlockPost, NEWS, pickMedia, post, rest, SHARED_UPLOADS, test,
} from './support';

test( 'REST creates and lists shared media with requesting-site links and a shared file URL', async ( { page, control, fixtures, signIn } ) => {
	await signIn( 'editor' );
	const slug = 'news-rest-upload';
	const response = await rest( page, NEWS, 'wp/v2/media', {
		method: 'POST',
		multipart: { file: imageFile( slug ), post: fixtures.collision },
	} );
	expect( response.status() ).toBe( 201 );
	const created = await json( response );
	const restPath = `${ NEWS }/wp-json/wp/v2/media/${ created.id }`;
	expect( new URL( response.headers().location ).pathname ).toBe( restPath );
	expect( new URL( created._links.self[ 0 ].href ).pathname ).toBe( restPath );
	expect( new URL( created._links.collection[ 0 ].href ).pathname ).toBe( NEWS + '/wp-json/wp/v2/media' );
	expect( new URL( created._links.author[ 0 ].href ).pathname ).toMatch( /^\/news\/wp-json\/wp\/v2\/users\/\d+$/ );
	expect( created.post ).toBeNull();
	await assertSharedUpload( control, slug, created.id );

	const items = await json( await rest( page, NEWS, 'wp/v2/media', {
		params: { include: [ created.id, fixtures.landscape.id ].join( ',' ), context: 'edit' },
	} ) );
	expect( items.map( ( item: { id: number } ) => item.id ) ).toEqual( [ created.id, fixtures.landscape.id ] );
	expect( items[ 1 ].source_url ).toBe( fixtures.landscape.url );
} );

test( 'a colliding content post remains independent of the shared attachment', async ( { page, control, fixtures, signIn } ) => {
	await signIn( 'editor' );
	const { collision, landscape } = fixtures;
	const local = await post( control, 'posts', collision );
	expect( local.title.raw ).toBe( 'Local collision sentinel' );
	expect( local.id ).toBe( landscape.id );

	await page.goto( NEWS + '/wp-admin/upload.php?mode=grid' );
	await mediaTile( page.locator( '.media-frame' ), landscape ).click();
	await expect( mediaFrame( page ).locator( '.attachment-media-view img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );

	const article = await json( await rest( page, NEWS, 'wp/v2/posts', {
		method: 'POST',
		data: { title: 'Featured attachment ID collision', status: 'publish', featured_media: landscape.id },
	} ) );
	expect( article.featured_media ).toBe( landscape.id );
	const embedded = await json( await rest( page, NEWS, `wp/v2/posts/${ article.id }?_embed=wp:featuredmedia` ) );
	expect( embedded._embedded[ 'wp:featuredmedia' ][ 0 ].source_url ).toBe( landscape.url );
	await page.goto( article.link );
	await expect( page.getByTestId( 'featured-image' ).locator( 'img' ) ).toHaveAttribute( 'alt', landscape.alt );
	expect( ( await post( control, 'posts', collision ) ).content.raw ).toContain( 'unrelated content-site post' );
} );

for ( const { site, role } of [
	{ site: MEDIA, role: 'mediaContributor' as const },
	{ site: NEWS, role: 'contributor' as const },
] ) {
	test( `Contributor cannot upload in the browser or REST on ${ site }`, async ( { page, signIn } ) => {
		await signIn( role );
		await page.goto( site + '/wp-admin/media-new.php' );
		await expect( page.locator( '#error-page' ) ).toContainText( 'not allowed' );
		const upload = await rest( page, site, 'wp/v2/media', {
			method: 'POST',
			multipart: { file: imageFile( 'contributor-denied' ) },
		} );
		expect( upload.status() ).toBe( 403 );
		expect( ( await upload.json() ).code ).toBe( 'rest_cannot_create' );
	} );
}

for ( const { site, role, key } of [
	{ site: MEDIA, role: 'mediaAuthor' as const, key: 'coreItem' as const },
	{ site: NEWS, role: 'author' as const, key: 'authorItem' as const },
] ) {
	test( `Author on ${ site } can browse public media and can edit only their own items`, async ( { page, editor, control, fixtures, signIn } ) => {
		await signIn( role );
		const own = fixtures[ key ];
		await page.goto( site + '/wp-admin/upload.php?mode=grid' );
		const grid = page.locator( '.media-frame' );
		await expect( mediaTile( grid, own ) ).toBeVisible();
		await expect( mediaTile( grid, fixtures.landscape ) ).toBeVisible();
		await mediaTile( grid, fixtures.landscape ).click();
		const modal = mediaFrame( page );
		await expect( modal.getByRole( 'textbox', { name: 'Title', exact: true } ) ).not.toBeEditable();
		await modal.getByRole( 'button', { name: 'Close dialog' } ).click();
		await grid.getByRole( 'combobox', { name: 'Filter by type' } ).selectOption( 'mine' );
		await expect( mediaTile( grid, fixtures.landscape ) ).toHaveCount( 0 );
		await mediaTile( grid, own ).click();
		await expect( modal.getByRole( 'textbox', { name: 'Title', exact: true } ) ).toBeEditable();
		if ( site === MEDIA ) {
			await expect( modal.getByRole( 'link', { name: 'Edit more details' } ) ).toHaveAttribute( 'href', /\/media\/wp-admin\/post\.php/ );
		}
		await newBlockPost( page, 'post', 'Author browses media', site );
		await editor.insertBlock( { name: 'core/image' } );
		await editorBlock( editor, 'image' ).getByRole( 'button', { name: 'Media Library' } ).click();
		await expect( mediaTile( modal, own ) ).toBeVisible();
		await expect( mediaTile( modal, fixtures.landscape ) ).toBeVisible();
		await modal.getByRole( 'combobox', { name: 'Filter by type' } ).selectOption( 'mine' );
		await expect( mediaTile( modal, fixtures.landscape ) ).toHaveCount( 0 );
		await pickMedia( page, own, 'Select' );

		const updated = await json( await rest( page, site, `wp/v2/media/${ own.id }`, {
			method: 'POST',
			data: { description: 'Updated by the attachment author' },
		} ) );
		expect( updated.description.rendered ).toContain( 'Updated by the attachment author' );
		const denied = await rest( page, site, `wp/v2/media/${ fixtures.landscape.id }`, {
			method: 'POST',
			data: { title: 'Author cannot save this' },
		} );
		expect( denied.status() ).toBe( 403 );
		const original = await json( await rest( control, MEDIA, `wp/v2/media/${ fixtures.landscape.id }` ) );
		expect( original.title.rendered ).toBe( fixtures.landscape.title );
	} );
}

test( 'News Authors without media-site access get no edit-page link', async ( { page, fixtures, signIn } ) => {
	await signIn( 'author' );
	await page.goto( NEWS + '/wp-admin/upload.php?mode=grid' );
	await mediaTile( page.locator( '.media-frame' ), fixtures.authorItem ).click();
	const modal = mediaFrame( page );
	await expect( modal.getByRole( 'textbox', { name: 'Title', exact: true } ) ).toBeEditable();
	test.fail( true, 'The media-grid attachment template renders an empty Edit more details link.' );
	expect( await modal.getByRole( 'link', { name: 'Edit more details' } ).count() ).toBe( 0 );
} );

test( 'a media-site-only Author does not inherit News admin privileges', async ( { page, signIn } ) => {
	await signIn( 'mediaAuthor' );
	await page.goto( NEWS + '/wp-admin/upload.php' );
	await expect( page.locator( '#error-page' ) ).toContainText( /not allowed|do not have permission|do not currently have privileges/i );
	const denied = await rest( page, NEWS, 'wp/v2/media', {
		method: 'POST',
		multipart: { file: imageFile( 'media-member-not-news' ) },
	} );
	expect( denied.status() ).toBe( 403 );
} );

test( 'anonymous REST media reads exclude private and draft attachments', async ( { request, control, fixtures } ) => {
	const { landscape, privateItem, draftItem } = fixtures;
	const privateMedia = await json( await rest( control, MEDIA, `wp/v2/media/${ privateItem.id }?context=edit` ) );
	const draftMedia = await json( await rest( control, MEDIA, `wp/v2/media/${ draftItem.id }?context=edit` ) );
	const draftParent = await json( await rest( control, MEDIA, `wp/v2/posts/${ draftMedia.post }?context=edit` ) );
	expect( privateMedia.status ).toBe( 'private' );
	expect( draftMedia.status ).toBe( 'inherit' );
	expect( draftParent.status ).toBe( 'draft' );
	const collection = await json( await request.get( NEWS + '/wp-json/wp/v2/media', {
		params: { include: `${ landscape.id },${ privateItem.id },${ draftItem.id }` },
	} ) );
	expect( collection.map( ( item: { id: number } ) => item.id ) ).toEqual( [ landscape.id ] );

	for ( const item of [ privateItem, draftItem ] ) {
		const response = await request.get( NEWS + '/wp-json/wp/v2/media/' + item.id );
		expect( response.status() ).toBe( 401 );
		expect( await response.text() ).not.toContain( item.url );
	}
} );

test( 'News hides deletion and rejects trash and delete requests for shared files', async ( { page, control, signIn } ) => {
	await signIn( 'admin' );
	const slug = 'shared-delete-policy';
	const item = await json( await rest( control, MEDIA, 'wp/v2/media', {
		method: 'POST',
		multipart: { file: imageFile( slug ) },
	} ) );
	await page.goto( NEWS + '/wp-admin/upload.php?mode=grid' );
	await mediaTile( page.locator( '.media-frame' ), item ).click();
	const details = mediaFrame( page );
	await expect( details.locator( '.attachment-media-view img' ) ).toHaveAttribute( 'src', SHARED_UPLOADS );
	await expect( details.getByRole( 'button', { name: /trash|delete permanently/i } ) ).toHaveCount( 0 );
	for ( const force of [ false, true ] ) {
		const rejected = await rest( page, NEWS, `wp/v2/media/${ item.id }?force=${ force }`, { method: 'DELETE' } );
		expect( rejected.status() ).toBe( 403 );
	}
	await assertSharedUpload( control, slug, item.id );

	await page.goto( MEDIA + '/wp-admin/upload.php?mode=grid' );
	await mediaTile( page.locator( '.media-frame' ), item ).click();
	await expect( details.getByRole( 'button', { name: /trash|delete permanently/i } ) ).toBeVisible();
	await json( await rest( control, MEDIA, `wp/v2/media/${ item.id }`, { method: 'DELETE' } ) );
	const trashed = await json( await rest( control, MEDIA, `wp/v2/media/${ item.id }?context=edit` ) );
	expect( trashed.status ).toBe( 'trash' );
	expect( ( await control.request.get( item.source_url ) ).ok() ).toBeTruthy();
	const deleted = await json( await rest( control, MEDIA, `wp/v2/media/${ item.id }?force=true`, { method: 'DELETE' } ) );
	expect( deleted.deleted ).toBe( true );
	expect( ( await rest( control, MEDIA, `wp/v2/media/${ item.id }` ) ).status() ).toBe( 404 );
	const removed = await control.request.get( item.source_url, { maxRedirects: 0 } );
	expect( [ 301, 404 ] ).toContain( removed.status() );
	expect( removed.headers()[ 'content-type' ] ).not.toMatch( /^image\// );
} );
