<?php
/**
 * Seeds the disposable multisite database from the Playground blueprint.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace NML_E2E;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

/**
 * Stops setup when WordPress rejects fixture data.
 *
 * @param mixed $value WordPress result.
 * @return mixed Successful result.
 */
function check( $value ) {
	if ( is_wp_error( $value ) ) {
		\WP_CLI::error( $value->get_error_message() );
	}
	return $value;
}

/**
 * Creates a user with a role on exactly one site.
 *
 * @param string $name    Username.
 * @param string $role    WordPress role.
 * @param int    $site_id Site where the role applies.
 * @return int User ID.
 */
function create_site_user( string $name, string $role, int $site_id ): int {
	$user_id = check( wpmu_create_user( $name, 'nml-e2e-password', $name . '@example.test' ) );
	check( add_user_to_blog( $site_id, $user_id, $role ) );
	return $user_id;
}

/**
 * Imports a file into the current site's media library.
 *
 * @param string $slug   Unique attachment slug.
 * @param string $title  Attachment title.
 * @param string $file   Fixture file.
 * @param int    $author User ID.
 * @param array  $overrides Post field overrides.
 * @return array Reference data for browser assertions.
 */
function import_media( string $slug, string $title, string $file, int $author, array $overrides = [] ): array {
	$temp = wp_tempnam( $file );
	copy( __DIR__ . '/fixtures/' . $file, $temp );
	$id = check(
		media_handle_sideload(
			[
				'name'     => $slug . '.' . pathinfo( $file, PATHINFO_EXTENSION ),
				'tmp_name' => $temp,
			],
			0,
			null,
			$overrides + [
				'post_name'    => $slug,
				'post_title'   => $title,
				'post_author'  => $author,
				'post_excerpt' => "$title caption",
			]
		)
	);

	update_post_meta( $id, '_wp_attachment_image_alt', "$title alt" );

	return [
		'id'      => $id,
		'slug'    => $slug,
		'title'   => $title,
		'url'     => wp_get_attachment_url( $id ),
		'alt'     => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		'caption' => wp_get_attachment_caption( $id ),
	];
}

wp_set_current_user( 1 );
wp_set_password( 'nml-e2e-password', 1 );
update_site_option( 'classic-editor-replace', 'block' );
$users = [
	'editor'        => create_site_user( 'news-editor', 'editor', 3 ),
	'author'        => create_site_user( 'news-author', 'author', 3 ),
	'contributor'   => create_site_user( 'news-contributor', 'contributor', 3 ),
	'media-author'  => create_site_user( 'media-author', 'author', 2 ),
	'media-contrib' => create_site_user( 'media-contributor', 'contributor', 2 ),
];

// Keep the multisite domain portless for site resolution. Browser URLs use the CLI's listener.
foreach ( [ 1, 2, 3 ] as $site ) {
	switch_to_blog( $site );
	$browser_url = 'http://127.0.0.1:9420' . untrailingslashit( get_site()->path );
	update_option( 'siteurl', $browser_url );
	update_option( 'home', $browser_url );
	switch_theme( 'twentytwentyfive' );
	update_option( 'permalink_structure', '/%postname%/' );
	// Start in the editor without the onboarding and starter-pattern dialogs.
	foreach ( array_merge( [ 1 ], $users ) as $user_id ) {
		update_user_option(
			$user_id,
			'persisted_preferences',
			[
				'core'           => [ 'enableChoosePatternModal' => false ],
				'core/edit-post' => [ 'welcomeGuide' => false ],
			]
		);
	}
	restore_current_blog();
}

switch_to_blog( 2 );
$draft_id = check( wp_insert_post( [ 'post_title' => 'Draft parent for media' ], true ) );
$fixtures = [
	'landscape'         => import_media( 'shared-canola', 'Shared Canola', 'canola.jpg', 1, [ 'import_id' => 500 ] ),
	'portrait'          => import_media( 'shared-portrait', 'Shared Portrait', 'test-image-large.jpg', 1 ),
	'file'              => import_media( 'shared-document', 'Shared Document', 'test-alpha.pdf', 1 ),
	'authorItem'        => import_media( 'news-author-media', 'News Author Media', 'sugarloaf-mountain.jpg', $users['author'] ),
	'coreItem'          => import_media( 'media-author-item', 'Media Author Item', 'sugarloaf-mountain.jpg', $users['media-author'] ),
	'privateItem'       => import_media( 'shared-private', 'Shared Private', 'sugarloaf-mountain.jpg', 1, [ 'post_status' => 'private' ] ),
	'draftItem'         => import_media( 'shared-draft', 'Shared Draft', 'sugarloaf-mountain.jpg', 1, [ 'post_parent' => $draft_id ] ),
	'creditItem'        => import_media( 'shared-credit', 'Shared Credit', 'sugarloaf-mountain.jpg', 1 ),
	'classicItem'       => import_media( 'classic-insert', 'Classic Insert', 'test-image-large.jpg', 1 ),
	'classicParentItem' => import_media( 'classic-parent', 'Classic Parent Test', 'sugarloaf-mountain.jpg', 1 ),
];
restore_current_blog();

switch_to_blog( 3 );
$fixtures['collision'] = check(
	wp_insert_post(
		[
			'import_id'    => $fixtures['landscape']['id'],
			'post_title'   => 'Local collision sentinel',
			'post_content' => 'This is an unrelated content-site post.',
			'post_status'  => 'publish',
			'post_author'  => 1,
		],
		true
	)
);
restore_current_blog();

update_site_option( 'nml_e2e_fixtures', $fixtures );
\WP_CLI::success( 'Seeded the Media and News sites.' );
