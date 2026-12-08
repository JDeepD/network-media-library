<?php
/**
 * Tests for the admin media hooks.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

/**
 * Admin media tests.
 */
class Test_Admin extends Multisite_Test_Case {

	/**
	 * The media modal attachment query switches to the media site.
	 */
	public function test_query_attachments_ajax_action_switches_to_media_site() {
		do_action( 'wp_ajax_query-attachments' );

		try {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The image subsize retry AJAX action switches to the media site.
	 */
	public function test_media_create_image_subsizes_ajax_action_switches_to_media_site() {
		$this->assertSame( 0, has_action( 'wp_ajax_media-create-image-subsizes', 'Network_Media_Library\\switch_ajax_to_media_site' ) );

		do_action( 'wp_ajax_media-create-image-subsizes' );

		try {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
		} finally {
			if ( ms_is_switched() ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The AJAX list is customizable after the mu-plugin has loaded.
	 */
	public function test_late_ajax_filter_and_header_crop_registration() {
		$callback = 'Network_Media_Library\\switch_ajax_to_media_site';

		$this->assertSame( 0, has_action( 'wp_ajax_nml-test-extension', $callback ) );
		$this->assertSame( 0, has_action( 'wp_ajax_custom-header-crop', $callback ) );
		$this->assertSame( 0, has_action( 'wp_ajax_custom-header-add', $callback ) );
		$this->assertSame( 0, has_action( 'wp_ajax_custom-header-remove', $callback ) );
		$this->assertSame( 0, has_action( 'wp_ajax_custom-background-add', $callback ) );
		$this->assertFalse( has_action( 'wp_ajax_assign_wp_user_avatars_media', $callback ) );
	}

	/**
	 * Header cropping requires the originating site's theme permission.
	 */
	public function test_header_crop_uses_content_site_theme_permission() {
		$editor = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		add_user_to_blog( $this->media_site_id, $reader, 'administrator' );
		$check = function () use ( $editor, $reader ) {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
			$this->assertTrue( user_can( $editor, 'edit_theme_options' ) );
			$this->assertFalse( user_can( $reader, 'edit_theme_options' ) );
		};

		add_action( 'wp_ajax_custom-header-crop', $check );
		try {
			do_action( 'wp_ajax_custom-header-crop' );
		} finally {
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
			remove_action( 'wp_ajax_custom-header-crop', $check );
		}
	}

	/**
	 * The media modal does not query by a parent ID from the content site.
	 */
	public function test_query_attachments_ajax_ignores_local_parent() {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $user_id );
		$_REQUEST['query'] = [ 'post_parent' => 999 ];
		$query             = $this->get_ajax_attachment_query();

		$this->assertArrayNotHasKey( 'post_parent', $query );
	}

	/**
	 * Core's AJAX library exposes private media only to roles that can query it.
	 *
	 * @dataProvider data_ajax_attachment_query_roles
	 * @param string $role   User role on the content site.
	 * @param bool   $can_read_private Whether the site's role can query private media.
	 */
	public function test_ajax_attachment_query_uses_role_to_include_private_media( string $role, bool $can_read_private ) {
		$user_id = self::factory()->user->create( [ 'role' => $role ] );
		$this->assertFalse( is_user_member_of_blog( $user_id, $this->media_site_id ) );
		wp_set_current_user( $user_id );

		$query = $this->get_ajax_attachment_query();

		$this->assertSame( $can_read_private ? 'inherit,private' : 'inherit', $query['post_status'] );
	}

	/**
	 * Supplies uploader roles for the AJAX library.
	 *
	 * @return array Content site roles and whether they can query private media.
	 */
	public static function data_ajax_attachment_query_roles(): array {
		return [
			'author' => [ 'author', false ],
			'editor' => [ 'editor', true ],
		];
	}

	/**
	 * An HTML upload uses the shared library and drops the cross-site parent.
	 */
	public function test_browser_uploader_handles_file_on_media_site() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$_REQUEST['_wpnonce']   = wp_create_nonce( 'media-form' );
		$_REQUEST['post_id']    = 99;
		$_POST['html-upload']   = 'Upload';
		$_FILES['async-upload'] = [ 'name' => 'browser-upload.jpg' ];
		$verify                 = function () {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Inspect the simulated upload request.
			$this->assertArrayNotHasKey( 'post_id', $_REQUEST );
			throw new \RuntimeException( 'Upload reached the media site' );
		};
		add_filter( 'wp_handle_upload_prefilter', $verify );

		try {
			$this->expectExceptionMessage( 'Upload reached the media site' );
			do_action( 'load-media-new.php' );
		} finally {
			unset( $_POST['html-upload'], $_REQUEST['_wpnonce'], $_REQUEST['post_id'], $_FILES['async-upload'] );
			remove_filter( 'wp_handle_upload_prefilter', $verify );
		}
	}

	/**
	 * Mixed local-post and media-site AJAX actions are not switched.
	 */
	public function test_mixed_context_ajax_actions_are_not_switched() {
		$unsupported_actions = [
			'set-post-thumbnail',
			'get-post-thumbnail-html',
			'save-attachment-order',
			'parse-media-shortcode',
		];

		foreach ( $unsupported_actions as $action ) {
			$this->assertFalse(
				has_action( 'wp_ajax_' . $action, 'Network_Media_Library\\switch_ajax_to_media_site' ),
				sprintf( 'AJAX action "%s" should not use a plain media-site switch.', $action )
			);
		}
	}

	/**
	 * A content-site author without media-site access does not receive editLink.
	 */
	public function test_prepare_attachment_removes_edit_link_for_non_member() {
		$user_id       = self::factory()->user->create( [ 'role' => 'author' ] );
		$attachment_id = $this->create_media_attachment( [ 'post_author' => $user_id ] );

		$this->assertFalse( is_user_member_of_blog( $user_id, $this->media_site_id ) );
		wp_set_current_user( $user_id );

		$response = $this->prepare_media_attachment_for_js( $attachment_id );

		$this->assertArrayNotHasKey( 'editLink', $response );
		$this->assertArrayNotHasKey( 'delete', $response['nonces'] );
		$this->assertNotEmpty( $response['nonces']['update'] );
		$this->assertNotEmpty( $response['nonces']['edit'] );
	}

	/**
	 * A content-site editor who is only a subscriber on the media site does not receive editLink.
	 */
	public function test_prepare_attachment_removes_edit_link_for_media_site_subscriber() {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		add_user_to_blog( $this->media_site_id, $user_id, 'subscriber' );
		$attachment_id = $this->create_media_attachment( [ 'post_author' => $user_id ] );

		wp_set_current_user( $user_id );

		$response = $this->prepare_media_attachment_for_js( $attachment_id );

		$this->assertArrayNotHasKey( 'editLink', $response );
		$this->assertArrayNotHasKey( 'delete', $response['nonces'] );
		$this->assertSame( 10, has_filter( 'map_meta_cap', 'Network_Media_Library\\allow_media_library_access' ) );
	}

	/**
	 * A media-site author receives editLink only for their own attachments.
	 */
	public function test_prepare_attachment_edit_link_respects_media_site_author_ownership() {
		$author_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other_id  = self::factory()->user->create( [ 'role' => 'author' ] );
		add_user_to_blog( $this->media_site_id, $author_id, 'author' );

		$own_attachment_id   = $this->create_media_attachment( [ 'post_author' => $author_id ] );
		$other_attachment_id = $this->create_media_attachment( [ 'post_author' => $other_id ] );

		wp_set_current_user( $author_id );

		$own_response   = $this->prepare_media_attachment_for_js( $own_attachment_id );
		$other_response = $this->prepare_media_attachment_for_js( $other_attachment_id );

		$this->assertNotEmpty( $own_response['editLink'] );
		$this->assertStringContainsString( 'post=' . $own_attachment_id, $own_response['editLink'] );
		$this->assertArrayNotHasKey( 'editLink', $other_response );
	}

	/**
	 * Keeping editLink for another user's attachment requires both cross-site and media-site edit permission.
	 */
	public function test_prepare_attachment_keeps_edit_link_for_media_site_editor() {
		$dual_editor_id         = self::factory()->user->create( [ 'role' => 'editor' ] );
		$author_media_editor_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$other_id               = self::factory()->user->create( [ 'role' => 'author' ] );
		add_user_to_blog( $this->media_site_id, $dual_editor_id, 'editor' );
		add_user_to_blog( $this->media_site_id, $author_media_editor_id, 'editor' );

		$attachment_id = $this->create_media_attachment( [ 'post_author' => $other_id ] );

		wp_set_current_user( $dual_editor_id );

		$response = $this->prepare_media_attachment_for_js( $attachment_id );

		$this->assertNotEmpty( $response['nonces']['update'] );
		$this->assertNotEmpty( $response['editLink'] );
		$this->assertStringContainsString( 'post=' . $attachment_id, $response['editLink'] );
		$this->assertArrayNotHasKey( 'delete', $response['nonces'] );

		// When the user can edit directly on the media site but has only a limited role on the content site,
		// editLink follows the combined rule: it is present if and only if cross-site edit_post also passes.
		wp_set_current_user( $author_media_editor_id );
		$this->assertTrue( \Network_Media_Library\current_user_can_edit_on_media_site( $attachment_id ) );

		switch_to_blog( $this->media_site_id );
		try {
			$can_edit_cross_site = current_user_can( 'edit_post', $attachment_id );
		} finally {
			restore_current_blog();
		}

		$author_response = $this->prepare_media_attachment_for_js( $attachment_id );
		if ( $can_edit_cross_site ) {
			$this->assertNotEmpty( $author_response['nonces']['update'] );
			$this->assertStringContainsString( 'post=' . $attachment_id, $author_response['editLink'] );
		} else {
			$this->assertFalse( $author_response['nonces']['update'] );
			$this->assertArrayNotHasKey( 'editLink', $author_response );
		}
		$this->assertArrayNotHasKey( 'delete', $author_response['nonces'] );
	}

	/**
	 * Filtering get_edit_post_link strips inaccessible media-site attachment edit URLs without touching local posts.
	 */
	public function test_get_edit_post_link_filters_media_site_attachments_only() {
		$subsite_editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$media_author   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$media_editor   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$super_admin    = self::factory()->user->create( [ 'role' => 'administrator' ] );
		add_user_to_blog( $this->media_site_id, $media_author, 'author' );
		add_user_to_blog( $this->media_site_id, $media_editor, 'editor' );
		grant_super_admin( $super_admin );

		$local_post_id       = self::factory()->post->create( [ 'post_title' => 'Local Post' ] );
		$local_attachment_id = self::factory()->attachment->create_object(
			[
				'file'           => 'local.jpg',
				'post_mime_type' => 'image/jpeg',
			]
		);
		$own_media_id        = $this->create_media_attachment( [ 'post_author' => $media_author ] );
		$other_media_id      = $this->create_media_attachment( [ 'post_author' => $media_editor ] );

		switch_to_blog( $this->media_site_id );
		try {
			$media_post_id = self::factory()->post->create( [ 'post_title' => 'Media Site Post' ] );
		} finally {
			restore_current_blog();
		}

		try {
			// Local posts and unswitched local attachments keep their local edit links.
			wp_set_current_user( $subsite_editor );
			$this->assertStringContainsString( 'post=' . $local_post_id, (string) get_edit_post_link( $local_post_id, 'raw' ) );
			$this->assertStringContainsString( 'post=' . $local_attachment_id, (string) get_edit_post_link( $local_attachment_id, 'raw' ) );

			switch_to_blog( $this->media_site_id );
			try {
				// Non-member content-site editor gets an empty edit link for media-site attachments.
				$this->assertSame( '', get_edit_post_link( $other_media_id, 'raw' ) );
				// Post ID 0 does not fall back to global $post.
				$this->assertSame( 'https://example.org/keep', apply_filters( 'get_edit_post_link', 'https://example.org/keep', 0, 'raw' ) );

				// Media-site author only gets an edit link for their own attachment.
				wp_set_current_user( $media_author );
				$this->assertStringContainsString( 'post=' . $own_media_id, (string) get_edit_post_link( $own_media_id, 'raw' ) );
				$this->assertSame( '', get_edit_post_link( $other_media_id, 'raw' ) );

				// Dual editor gets edit links for attachments and regular media-site posts.
				wp_set_current_user( $media_editor );
				$this->assertStringContainsString( 'post=' . $own_media_id, (string) get_edit_post_link( $own_media_id, 'raw' ) );
				$this->assertStringContainsString( 'post=' . $media_post_id, (string) get_edit_post_link( $media_post_id, 'raw' ) );

				// Super admin keeps edit links without direct media-site membership.
				wp_set_current_user( $super_admin );
				$this->assertStringContainsString( 'post=' . $other_media_id, (string) get_edit_post_link( $other_media_id, 'raw' ) );
			} finally {
				restore_current_blog();
			}

			// Media-site requests remain untouched.
			wp_set_current_user( $subsite_editor );
			$local_link = $this->as_media_site_request(
				static function () use ( $local_attachment_id ) {
					return get_edit_post_link( $local_attachment_id, 'raw' );
				}
			);
			$this->assertStringContainsString( 'post=' . $local_attachment_id, (string) $local_link );
		} finally {
			revoke_super_admin( $super_admin );
		}
	}


	/**
	 * A super admin receives editLink even without direct membership on the media site.
	 */
	public function test_prepare_attachment_keeps_edit_link_for_super_admin() {
		$super_admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $super_admin_id );
		$this->assertFalse( is_user_member_of_blog( $super_admin_id, $this->media_site_id ) );

		$attachment_id = $this->create_media_attachment();

		wp_set_current_user( $super_admin_id );

		try {
			$response = $this->prepare_media_attachment_for_js( $attachment_id );
			$this->assertNotEmpty( $response['editLink'] );
			$this->assertStringContainsString( 'post=' . $attachment_id, $response['editLink'] );
			$this->assertArrayNotHasKey( 'delete', $response['nonces'] );
		} finally {
			revoke_super_admin( $super_admin_id );
		}
	}

	/**
	 * Attachment JS data on the media site itself keeps editLink and the delete nonce.
	 */
	public function test_prepare_attachment_is_unchanged_on_media_site() {
		$admin_id      = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$attachment_id = self::factory()->attachment->create_object(
			[
				'file'           => 'local.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Local Media',
				'post_author'    => $admin_id,
			]
		);

		wp_set_current_user( $admin_id );

		$response = $this->as_media_site_request(
			static function () use ( $attachment_id ) {
				return wp_prepare_attachment_for_js( $attachment_id );
			}
		);

		$this->assertNotEmpty( $response['editLink'] );
		$this->assertNotEmpty( $response['nonces']['delete'] );
	}

	/**
	 * Direct unswitched filter calls handle logged-out users, ID 0, and media-site editors safely.
	 */
	public function test_prepare_attachment_filter_handles_edge_cases_and_unswitched_calls() {
		$editor_id = self::factory()->user->create( [ 'role' => 'author' ] );
		add_user_to_blog( $this->media_site_id, $editor_id, 'editor' );
		$attachment_id = $this->create_media_attachment(
			[
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			]
		);

		switch_to_blog( $this->media_site_id );
		try {
			$attachment = get_post( $attachment_id );
		} finally {
			restore_current_blog();
		}

		$raw = [
			'editLink' => 'https://example.org/media/wp-admin/post.php?post=' . $attachment_id . '&action=edit',
			'nonces'   => [
				'update' => 'upd',
				'delete' => 'del',
			],
		];

		// Logged-out request strips editLink without switching.
		wp_set_current_user( 0 );
		$logged_out = apply_filters( 'wp_prepare_attachment_for_js', $raw, $attachment, false );
		$this->assertArrayNotHasKey( 'editLink', $logged_out );
		$this->assertArrayNotHasKey( 'delete', $logged_out['nonces'] );

		// Zero attachment ID strips editLink even for a media-site editor.
		wp_set_current_user( $editor_id );
		$zero_post = new \WP_Post( (object) [ 'ID' => 0 ] );
		$zero      = apply_filters( 'wp_prepare_attachment_for_js', $raw, $zero_post, false );
		$this->assertArrayNotHasKey( 'editLink', $zero );

		// Unswitched call for a valid non-image attachment preserves editLink for a media-site editor and restores cleanly.
		$kept = apply_filters( 'wp_prepare_attachment_for_js', $raw, $attachment, false );
		$this->assertSame( $raw['editLink'], $kept['editLink'] );
		$this->assertFalse( ms_is_switched() );
	}

	/**
	 * Media screen requests for list mode, or for an action core runs on the local site, redirect to grid mode.
	 *
	 * The redirect exits before `upload.php` reads the request, so the local posts are left alone.
	 */
	public function test_upload_screen_redirects_list_and_action_requests_to_grid() {
		$local_page_id       = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$local_trashed_media = self::factory()->attachment->create_object(
			[
				'file'           => 'local-trashed.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'trash',
			]
		);
		$media               = [ (string) $local_trashed_media ];
		$grid_url            = admin_url( 'upload.php?mode=grid' );

		$action_payloads = [
			[
				'action' => 'delete',
				'media'  => $media,
			],
			[
				'action' => 'trash',
				'media'  => [ (string) $local_page_id ],
			],
			[
				'action' => 'untrash',
				'ids'    => (string) $local_trashed_media,
			],
			[
				'action' => 'custom_plugin_action',
				'media'  => $media,
			],
			[ 'delete_all' => 'Empty Trash' ],
			[ 'delete_all2' => 'Empty Trash' ],
			[
				'found_post_id' => (string) $local_page_id,
				'media'         => $media,
			],
			[
				'parent_post_id' => (string) $local_page_id,
				'media'          => $media,
			],
		];

		$list_table       = _get_list_table( 'WP_Media_List_Table', [ 'screen' => 'upload' ] );
		$previous_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Restored after the check.

		try {
			foreach ( $action_payloads as $payload ) {
				$_REQUEST = $payload;
				$this->assertNotEmpty( $list_table->current_action(), 'Core does not act on ' . wp_json_encode( $payload ) );
				$this->assertSame( $grid_url, $this->load_upload_screen( $payload ), wp_json_encode( $payload ) );
			}
		} finally {
			$_REQUEST = $previous_request;
		}

		// List mode, and parameters core reads only together with others.
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'mode' => 'list' ] ) );
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'mode' => [ 'grid' ] ] ) );
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'action2' => 'delete' ] ) );
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'found_post_id' => '0' ] ) );
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'parent_post_id' => '0' ] ) );

		// A POST body can't hide list mode or an action from the check.
		$this->assertSame( $grid_url, $this->load_upload_screen( [ 'mode' => 'list' ], [ 'mode' => 'grid' ] ) );
		$this->assertSame(
			$grid_url,
			$this->load_upload_screen(
				[],
				[
					'action' => 'delete',
					'media'  => $media,
				]
			)
		);

		$this->assertSame( 'publish', get_post_status( $local_page_id ) );
		$this->assertSame( 'trash', get_post_status( $local_trashed_media ) );
	}

	/**
	 * Plain grid-mode Media screen requests are not redirected.
	 */
	public function test_upload_screen_leaves_grid_requests_alone() {
		$payloads = [
			[],
			[ 'mode' => 'grid' ],
			[ 'item' => '5' ],
			[
				'action'  => '-1',
				'action2' => '-1',
			],
			[
				's'                 => 'canola',
				'attachment-filter' => 'post_mime_type:image',
			],
		];

		foreach ( $payloads as $payload ) {
			$this->assertNull( $this->load_upload_screen( $payload ), wp_json_encode( $payload ) );
		}
	}

	/**
	 * The Media screen on the media site keeps list mode and its actions.
	 */
	public function test_upload_screen_is_unchanged_on_media_site() {
		$redirect = $this->as_media_site_request(
			function () {
				return $this->load_upload_screen(
					[
						'mode'       => 'list',
						'action'     => 'trash',
						'media'      => [ '1' ],
						'delete_all' => 'Empty Trash',
					]
				);
			}
		);

		$this->assertNull( $redirect );
	}

	/**
	 * A saved list mode reads as grid mode on non-media sites, and as saved on the media site.
	 */
	public function test_media_library_mode_is_grid_on_non_media_sites() {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_user_option( $user_id, 'media_library_mode', 'list' );

		$this->assertSame( 'grid', get_user_option( 'media_library_mode', $user_id ) );
		$this->assertSame(
			'list',
			$this->as_media_site_request(
				static function () use ( $user_id ) {
					return get_user_option( 'media_library_mode', $user_id );
				}
			)
		);
	}

	/**
	 * The featured image meta box shows a media-site thumbnail with its alt text, srcset and remove link.
	 */
	public function test_featured_image_meta_box_renders_media_site_thumbnail() {
		$post_id = self::factory()->post->create();

		switch_to_blog( $this->media_site_id );
		try {
			// Start the media site's IDs after the local post, so core can't find a local post with the thumbnail's ID.
			self::factory()->post->create( [ 'import_id' => $post_id + 1 ] );
			$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Canola field' );
			$image_url = wp_get_attachment_url( $attachment_id );
		} finally {
			restore_current_blog();
		}

		$this->assertNull( get_post( $attachment_id ) );

		$html = _wp_post_thumbnail_html( $attachment_id, $post_id );

		$this->assertStringContainsString( 'src="' . $image_url . '"', $html );
		$this->assertStringContainsString( 'alt="Canola field"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( 'id="remove-post-thumbnail" role="button">Remove featured image</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( get_upload_iframe_src( 'image', $post_id ) ) . '"', $html );
		$this->assertStringContainsString( 'name="_thumbnail_id" value="' . $attachment_id . '"', $html );

		// A local post with the same ID doesn't change the image.
		$this->assertSame( $attachment_id, self::factory()->post->create( [ 'import_id' => $attachment_id ] ) );
		$this->assertStringContainsString( 'alt="Canola field"', _wp_post_thumbnail_html( $attachment_id, $post_id ) );
	}

	/**
	 * The featured image meta box keeps core's markup on the media site, for local attachments, and without an image.
	 */
	public function test_featured_image_meta_box_keeps_core_markup_otherwise() {
		$post_id = self::factory()->post->create();
		$filter  = static function ( $for_post_id, $thumbnail_id ) {
			return apply_filters( 'admin_post_thumbnail_html', 'core', $for_post_id, $thumbnail_id );
		};

		switch_to_blog( $this->media_site_id );
		try {
			$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		} finally {
			restore_current_blog();
		}

		$this->assertNotSame( 'core', $filter( $post_id, $attachment_id ) );
		$this->assertSame( 'core', $filter( $post_id, null ) );
		$this->assertSame( 'core', $filter( $post_id, PHP_INT_MAX ) );
		$this->assertSame(
			'core',
			$this->as_media_site_request(
				static function () use ( $filter, $post_id, $attachment_id ) {
					return $filter( $post_id, $attachment_id );
				}
			)
		);

		add_filter( 'network-media-library/is_media_site_attachment', '__return_false' );
		$this->assertSame( 'core', $filter( $post_id, $attachment_id ) );
	}

	/**
	 * Runs the core AJAX handler far enough to inspect its media query.
	 *
	 * @return array The final query arguments.
	 */
	private function get_ajax_attachment_query(): array {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		$query = [];
		$stop  = static function ( $args ) use ( &$query ) {
			$query = $args;
			throw new \RuntimeException( 'Attachment query captured' );
		};

		add_filter( 'ajax_query_attachments_args', $stop, PHP_INT_MAX );
		add_action( 'wp_ajax_query-attachments', 'wp_ajax_query_attachments', 1 );
		try {
			do_action( 'wp_ajax_query-attachments' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Attachment query captured', $exception->getMessage() );
		} finally {
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
			remove_action( 'wp_ajax_query-attachments', 'wp_ajax_query_attachments', 1 );
			remove_filter( 'ajax_query_attachments_args', $stop, PHP_INT_MAX );
			unset( $_REQUEST['query'] );
		}

		return $query;
	}

	/**
	 * Fires `load-upload.php` for a request and returns where it redirects.
	 *
	 * @param array $query Query string parameters.
	 * @param array $body  Optional. POST body parameters.
	 * @return string|null Redirect location, or null when the request isn't redirected.
	 */
	private function load_upload_screen( array $query, array $body = [] ) {
		$previous = [ $_GET, $_POST, $_REQUEST ]; // phpcs:ignore WordPress.Security.NonceVerification -- Restored after the request.
		$location = null;
		$redirect = static function ( $to ) use ( &$location ) {
			$location = $to;
			throw new \RuntimeException( 'Redirected.' );
		};

		$_GET     = $query;
		$_POST    = $body;
		$_REQUEST = array_merge( $query, $body );
		add_filter( 'wp_redirect', $redirect );

		try {
			do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin load hook.
			return null;
		} catch ( \RuntimeException $e ) {
			return $location;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			$_GET     = $previous[0];
			$_POST    = $previous[1];
			$_REQUEST = $previous[2];
		}
	}


	/**
	 * Creates an attachment record on the media site.
	 *
	 * @param array $args Optional attachment arguments.
	 * @return int Attachment ID.
	 */
	private function create_media_attachment( array $args = [] ) {
		$defaults = [
			'file'           => 'network-file.jpg',
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'Network File',
		];

		switch_to_blog( $this->media_site_id );
		try {
			$attachment_id = self::factory()->attachment->create_object( array_merge( $defaults, $args ) );
			$this->assertIsInt( $attachment_id );

			return $attachment_id;
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Prepares a media-site attachment for JS inside a switched context.
	 *
	 * @param int $attachment_id Attachment ID on the media site.
	 * @return array Prepared JS response.
	 */
	private function prepare_media_attachment_for_js( $attachment_id ) {
		switch_to_blog( $this->media_site_id );
		try {
			return wp_prepare_attachment_for_js( $attachment_id );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Runs a callback with the current request site acting as the media site.
	 *
	 * @param callable $callback Callback to execute.
	 * @return mixed Callback result.
	 */
	private function as_media_site_request( callable $callback ) {
		$site_id_filter = function () {
			return $this->content_site_id;
		};

		add_filter( 'network-media-library/site_id', $site_id_filter, 20 );
		try {
			return $callback();
		} finally {
			remove_filter( 'network-media-library/site_id', $site_id_filter, 20 );
		}
	}
}
