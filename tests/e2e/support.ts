import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test as base, expect, request as apiRequest, type APIResponse, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { Editor } from '@wordpress/e2e-test-utils-playwright';

export { expect };
export const NEWS = '/news';
export const MEDIA = '/media';
export const SHARED_UPLOADS = /\/wp-content\/uploads\/sites\/2\//;

export type Attachment = {
	id: number;
	slug: string;
	title: string;
	url: string;
	alt: string;
	caption: string;
};

export const postTypes = [
	{ name: 'post', type: 'post', route: 'posts' },
	{ name: 'page', type: 'page', route: 'pages' },
	{ name: 'story', type: 'nml_story', route: 'nml_story' },
];

type FixtureData = Record<
	'landscape' | 'portrait' | 'file' | 'authorItem' | 'coreItem' | 'privateItem' | 'draftItem' | 'creditItem' | 'classicItem' | 'classicParentItem',
	Attachment
> & { collision: number };
type State = { id: number; author: number; parent: number; status: string; title: string; file: string; on_disk: boolean; credit: string };
type StorageState = Awaited< ReturnType< BrowserContext[ 'storageState' ] > >;
type RequestOptions = NonNullable< Parameters< Page[ 'request' ][ 'fetch' ] >[ 1 ] >;

const users = {
	admin: 'admin',
	editor: 'news-editor',
	author: 'news-author',
	contributor: 'news-contributor',
	mediaAuthor: 'media-author',
	mediaContributor: 'media-contributor',
};

async function login( baseURL: string | undefined, role: Role ): Promise< StorageState > {
	const session = await apiRequest.newContext( { baseURL } );
	try {
		await session.get( '/wp-login.php' );
		const response = await session.post( '/wp-login.php', {
			form: { log: users[ role ], pwd: 'nml-e2e-password', testcookie: 1 },
			maxRedirects: 0,
		} );
		const state = await session.storageState();
		expect( state.cookies.some( ( cookie ) => cookie.name.startsWith( 'wordpress_logged_in_' ) ), `Login for ${ role } returned ${ response.status() }` ).toBeTruthy();
		return state;
	} finally {
		await session.dispose();
	}
}

export async function json< T = any >( response: APIResponse ): Promise< T > {
	expect( response.ok(), `${ response.url() } returned ${ response.status() }: ${ ( await response.text() ).slice( 0, 500 ) }` ).toBeTruthy();
	return response.json();
}

const nonces = new WeakMap< Page, Map< string, string > >();

export async function rest( page: Page, site: string, route: string, options: RequestOptions = {} ) {
	let siteNonces = nonces.get( page );
	if ( ! siteNonces ) {
		siteNonces = new Map();
		nonces.set( page, siteNonces );
	}
	if ( ! siteNonces.has( site ) ) {
		const response = await page.request.get( site + '/wp-admin/admin-ajax.php?action=rest-nonce' );
		const nonce = await response.text();
		expect( nonce, `REST nonce for ${ site }` ).toMatch( /^[a-z0-9]{10}$/ );
		siteNonces.set( site, nonce );
	}
	return page.request.fetch( site + '/wp-json/' + route, {
		...options,
		headers: { ...options.headers, 'X-WP-Nonce': siteNonces.get( site )! },
	} );
}

export async function post( page: Page, route: string, id: number ) {
	return json( await rest( page, NEWS, `wp/v2/${ route }/${ id }?context=edit` ) );
}

export function imageFile( slug: string ) {
	return {
		name: slug + '.jpg',
		mimeType: 'image/jpeg',
		buffer: readFileSync( join( __dirname, 'fixtures', 'test-image-1-100x100.jpg' ) ),
	};
}

export async function uploadFromChooser( page: Page, button: Locator, slug: string ) {
	const chooser = page.waitForEvent( 'filechooser' );
	const upload = page.waitForResponse( ( response ) =>
		response.request().method() === 'POST' &&
		response.url().includes( '/wp-admin/async-upload.php' ),
		{ timeout: 30_000 }
	);
	await button.click();
	await ( await chooser ).setFiles( imageFile( slug ) );
	expect( ( await upload ).ok() ).toBeTruthy();
}

export async function assertSharedUpload( control: Page, slug: string, expectedId?: number ) {
	const [ shared, local ] = await Promise.all( [
		json< State[] >( await rest( control, MEDIA, 'nml-e2e/v1/attachments', { params: { slug } } ) ),
		json< State[] >( await rest( control, NEWS, 'nml-e2e/v1/attachments', { params: { slug } } ) ),
	] );
	expect( local ).toEqual( [] );
	expect( shared ).toHaveLength( 1 );
	expect( shared[ 0 ] ).toMatchObject( { parent: 0, status: 'inherit', on_disk: true } );
	expect( shared[ 0 ].file ).toMatch( new RegExp( `/${ slug }\\.jpg$` ) );
	if ( expectedId ) {
		expect( shared[ 0 ].id ).toBe( expectedId );
	}
	const media = await json( await rest( control, MEDIA, `wp/v2/media/${ shared[ 0 ].id }` ) );
	expect( media.source_url ).toMatch( SHARED_UPLOADS );
	const file = await control.request.get( media.source_url );
	expect( file.ok(), media.source_url ).toBeTruthy();
	expect( await file.body() ).toEqual( imageFile( slug ).buffer );
	return media;
}

export function mediaFrame( page: Page ) {
	return page.locator( '.media-modal:visible' );
}

export function mediaTile( frame: Locator, item: { id: number } ) {
	return frame.locator( `.attachment[data-id="${ item.id }"]` );
}

export async function pickMedia( page: Page, items: Attachment | Attachment[], action: string | RegExp ) {
	const frame = mediaFrame( page );
	await expect( frame ).toBeVisible();
	const library = frame.getByRole( 'tab', { name: 'Media Library' } );
	if ( await library.isVisible() ) {
		await library.click();
	}
	for ( const item of [ items ].flat() ) {
		await mediaTile( frame, item ).click();
	}
	await frame.getByRole( 'button', { name: action, exact: typeof action === 'string' } ).click();
}

export function editorBlock( editor: Editor, name: string ) {
	return editor.canvas.locator( `[data-type="core/${ name }"]` );
}

export async function edit( page: Page, id: number ) {
	await page.goto( `${ NEWS }/wp-admin/post.php?post=${ id }&action=edit` );
}

export async function readyEditor( page: Page ) {
	const title = page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( '.editor-post-title__input' );
	await expect( title ).toBeAttached( { timeout: 15_000 } );
	return title;
}

export async function newBlockPost( page: Page, type: string, title: string, site = NEWS ) {
	await page.goto( `${ site }/wp-admin/post-new.php?post_type=${ type }`, { waitUntil: 'domcontentloaded' } );
	const titleInput = await readyEditor( page );
	const metaboxes = page.getByRole( 'button', { name: 'Meta Boxes', exact: true } ).and( page.locator( '[aria-expanded="true"]' ) );
	if ( await metaboxes.isVisible() ) {
		await metaboxes.press( 'Enter' );
	}
	await titleInput.fill( title );
}

export function postId( page: Page ) {
	const id = Number( new URL( page.url() ).searchParams.get( 'post' ) );
	expect( id ).toBeGreaterThan( 0 );
	return id;
}

type Role = keyof typeof users;

export const test = base.extend<
	{ control: Page; fixtures: FixtureData; editor: Editor; signIn: ( role: Role ) => Promise< void > },
	{ auth: ( role: Role ) => Promise< StorageState >; fixtureData: FixtureData }
>( {
	auth: [ async ( {}, use, worker ) => {
		const states = new Map< Role, StorageState >();
		await use( async ( role ) => {
			if ( ! states.has( role ) ) {
				states.set( role, await login( worker.project.use.baseURL, role ) );
			}
			return states.get( role )!;
		} );
	}, { scope: 'worker' } ],
	fixtureData: [ async ( { browser, auth }, use, worker ) => {
		const setup = await browser.newPage( { baseURL: worker.project.use.baseURL, storageState: await auth( 'admin' ) } );
		const data = await json< FixtureData >( await rest( setup, NEWS, 'nml-e2e/v1/fixtures' ) );
		await setup.close();
		await use( data );
	}, { scope: 'worker' } ],
	control: async ( { browser, baseURL, auth }, use ) => {
		const control = await browser.newPage( { baseURL, storageState: await auth( 'admin' ) } );
		await use( control );
		await control.close();
	},
	fixtures: async ( { fixtureData }, use ) => use( fixtureData ),
	editor: async ( { page }, use ) => use( new Editor( { page } ) ),
	signIn: async ( { page, auth }, use ) => {
		await use( async ( role ) => {
			await page.context().addCookies( ( await auth( role ) ).cookies );
		} );
	},
} );
