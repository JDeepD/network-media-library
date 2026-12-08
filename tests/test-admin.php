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
	 * Resets list-mode static state and dynamic hooks so a failure cannot cascade.
	 */
	public function tear_down() {
		try {
			parent::tear_down();
		} finally {
			\Network_Media_Library\media_list_query_switched( false );
			\Network_Media_Library\media_list_loop_query( 'clear' );
			if ( function_exists( 'Network_Media_Library\\deleting_media_attachment_ids' ) ) {
				\Network_Media_Library\deleting_media_attachment_ids( 'clear' );
			}
			\Network_Media_Library\image_size_options_cache( 'clear', (int) $this->media_site_id );
			\Network_Media_Library\image_size_options_cache( 'clear', (int) $this->content_site_id );
			remove_filter( 'pre_handle_404', 'Network_Media_Library\\restore_after_media_list_query', 0 );
			remove_action( 'wp', 'Network_Media_Library\\restore_after_media_list_wp', 0 );
			remove_action( 'loop_start', 'Network_Media_Library\\switch_for_media_list_loop', 0 );
			remove_action( 'loop_end', 'Network_Media_Library\\restore_after_media_list_loop', 999 );
			remove_action( 'loop_no_results', 'Network_Media_Library\\restore_after_media_list_loop', 999 );
		}
	}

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
		$this->assertSame( 0, has_action( 'wp_ajax_media-create-image-subsizes', 'Network_Media_Library\\switch_to_media_site' ) );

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
				has_action( 'wp_ajax_' . $action, 'Network_Media_Library\\switch_to_media_site' ),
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
	 * Non-media sites enqueue CSS/JS fixes for empty modal edit links and list-mode title links; the media site does not.
	 */
	public function test_media_modal_and_upload_screen_hide_empty_edit_links() {
		$previous_enqueued = $GLOBALS['wp_actions']['wp_enqueue_media'] ?? null;
		unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );

		$previous_style_data  = wp_styles()->get_data( 'media-views', 'after' );
		$previous_script_data = wp_scripts()->get_data( 'media-views', 'after' );
		wp_styles()->add_data( 'media-views', 'after', [] );
		wp_scripts()->add_data( 'media-views', 'after', [] );

		try {
			// On the media site itself, nothing is added or printed.
			$media_outputs = $this->as_media_site_request(
				static function () {
					do_action( 'wp_enqueue_media' );

					ob_start();
					do_action( 'admin_head-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin screen hook.
					$head = ob_get_clean();

					ob_start();
					do_action( 'admin_footer-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin screen hook.
					$footer = ob_get_clean();

					return [
						'styles'  => wp_styles()->get_data( 'media-views', 'after' ),
						'scripts' => wp_scripts()->get_data( 'media-views', 'after' ),
						'head'    => $head,
						'footer'  => $footer,
					];
				}
			);

			$this->assertSame( [], $media_outputs['styles'] );
			$this->assertSame( [], $media_outputs['scripts'] );
			$this->assertSame( '', $media_outputs['head'] );
			$this->assertSame( '', $media_outputs['footer'] );

			// On a non-media site, wp_enqueue_media registers inline CSS and JS for modal anchors.
			unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
			wp_enqueue_media();

			$styles  = implode( "\n", (array) wp_styles()->get_data( 'media-views', 'after' ) );
			$scripts = implode( "\n", (array) wp_scripts()->get_data( 'media-views', 'after' ) );

			$this->assertStringContainsString( '.attachment-details .actions a[href=""]', $styles );
			$this->assertStringContainsString( '.links-separator', $styles );
			$this->assertStringContainsString( 'Attachment.Details', $scripts );
			$this->assertStringContainsString( 'edit-image', $scripts );
			$this->assertStringContainsString( 'a.edit-attachment', $scripts );

			// Duplicate wp_enqueue_media hook invocations do not duplicate inline CSS/JS blocks.
			$style_count_before  = count( (array) wp_styles()->get_data( 'media-views', 'after' ) );
			$script_count_before = count( (array) wp_scripts()->get_data( 'media-views', 'after' ) );
			do_action( 'wp_enqueue_media' );
			$this->assertCount( $style_count_before, (array) wp_styles()->get_data( 'media-views', 'after' ) );
			$this->assertCount( $script_count_before, (array) wp_scripts()->get_data( 'media-views', 'after' ) );

			// On upload.php, empty title anchors are neutralized for both CSS and keyboard focus.
			ob_start();
			do_action( 'admin_head-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin screen hook.
			$upload_head = ob_get_clean();

			ob_start();
			do_action( 'admin_footer-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin screen hook.
			$upload_footer = ob_get_clean();

			$this->assertStringContainsString( 'pointer-events: none', $upload_head );
			$this->assertStringContainsString( 'removeAttribute', $upload_footer );
		} finally {
			wp_styles()->add_data( 'media-views', 'after', $previous_style_data );
			wp_scripts()->add_data( 'media-views', 'after', $previous_script_data );
			if ( null === $previous_enqueued ) {
				unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the wp_enqueue_media action count after testing.
				$GLOBALS['wp_actions']['wp_enqueue_media'] = $previous_enqueued;
			}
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
	 * Month dropdown results come from the media site, are cached, ignore local writes, and invalidate on media writes.
	 */
	public function test_media_library_months_with_files_uses_cached_media_site_data() {
		global $wpdb;

		// Create a local attachment in a distinct month that must not appear.
		self::factory()->attachment->create_object(
			[
				'file'           => 'local-2020.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2020-01-15 10:00:00',
			]
		);

		$this->create_media_attachment(
			[
				'file'      => 'media-2024-03.jpg',
				'post_date' => '2024-03-10 10:00:00',
			]
		);

		$months = apply_filters( 'media_library_months_with_files', null );

		$this->assertIsArray( $months );
		$this->assertCount( 1, $months );
		$this->assertSame( 2024, (int) $months[0]->year );
		$this->assertSame( 3, (int) $months[0]->month );

		// Simulate wp_enqueue_media() mutating ->text on returned objects.
		$months[0]->text = 'Mutated Label';

		// Creating a local post must not invalidate the media site's cache.
		self::factory()->post->create( [ 'post_title' => 'Local Post' ] );

		$queries_before = $wpdb->num_queries;
		$cached_months  = apply_filters( 'media_library_months_with_files', null );

		$this->assertSame( $queries_before, $wpdb->num_queries );
		$this->assertCount( 1, $cached_months );
		$this->assertFalse( property_exists( $cached_months[0], 'text' ) );

		// Adding a media-site attachment in another month invalidates the cache.
		$this->create_media_attachment(
			[
				'file'      => 'media-2025-07.jpg',
				'post_date' => '2025-07-20 10:00:00',
			]
		);

		$updated_months = apply_filters( 'media_library_months_with_files', null );

		$this->assertCount( 2, $updated_months );
		$this->assertSame( 2025, (int) $updated_months[0]->year );
		$this->assertSame( 7, (int) $updated_months[0]->month );
		$this->assertSame( 2024, (int) $updated_months[1]->year );
		$this->assertSame( 3, (int) $updated_months[1]->month );
	}

	/**
	 * An empty media site caches an empty months array without re-querying.
	 */
	public function test_media_library_months_with_files_caches_empty_result() {
		global $wpdb;

		$first = apply_filters( 'media_library_months_with_files', null );
		$this->assertSame( [], $first );

		$queries_before = $wpdb->num_queries;
		$second         = apply_filters( 'media_library_months_with_files', null );

		$this->assertSame( [], $second );
		$this->assertSame( $queries_before, $wpdb->num_queries );
	}

	/**
	 * Media-site metadata caches use salted fixed keys and only invalidate on relevant attachment changes.
	 */
	public function test_media_library_cache_uses_salted_key_and_ignores_unrelated_writes() {
		global $wpdb;

		$attachment_id = $this->create_media_attachment(
			[
				'file'           => 'video-2024-04.mp4',
				'post_mime_type' => 'video/mp4',
				'post_date'      => '2024-04-12 09:00:00',
			]
		);

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		try {
			$months = apply_filters( 'media_library_months_with_files', null );
			$this->assertCount( 1, $months );
			$this->assertSame( 4, (int) $months[0]->month );

			$mimes = apply_filters( 'pre_get_available_post_mime_types', null, 'attachment' );
			$this->assertSame( [ 'video/mp4' ], $mimes );

			add_filter( 'media_library_show_video_playlist', '__return_null', 10 );
			try {
				$this->assertTrue( apply_filters( 'media_library_show_video_playlist', true ) );

				$initial_salt = null;
				if ( function_exists( 'wp_cache_get_salted' ) ) {
					switch_to_blog( $this->media_site_id );
					try {
						$raw_entry = wp_cache_get( 'media_library_months_with_files:all', \Network_Media_Library\CACHE_GROUP );
					} finally {
						restore_current_blog();
					}

					$this->assertIsArray( $raw_entry );
					$this->assertArrayHasKey( 'salt', $raw_entry );
					$this->assertArrayHasKey( 'data', $raw_entry );
					$initial_salt = $raw_entry['salt'];
				}

				// Alt-text edit, title/caption/description edit, and non-attachment post writes must not invalidate the cache.
				switch_to_blog( $this->media_site_id );
				try {
					update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Accessible alt text' );
					wp_update_post(
						[
							'ID'           => $attachment_id,
							'post_title'   => 'Updated Video Title',
							'post_excerpt' => 'Updated caption',
							'post_content' => 'Updated description',
						]
					);
					self::factory()->post->create( [ 'post_title' => 'Media Site Blog Post' ] );
				} finally {
					restore_current_blog();
				}

				$queries_before = $wpdb->num_queries;
				$this->assertCount( 1, apply_filters( 'media_library_months_with_files', null ) );
				$this->assertSame( [ 'video/mp4' ], apply_filters( 'pre_get_available_post_mime_types', null, 'attachment' ) );
				$this->assertTrue( apply_filters( 'media_library_show_video_playlist', true ) );
				$this->assertSame( $queries_before, $wpdb->num_queries );

				// Changing post_date invalidates the months cache and overwrites the same salted cache key.
				switch_to_blog( $this->media_site_id );
				try {
					wp_update_post(
						[
							'ID'            => $attachment_id,
							'post_date'     => '2025-10-05 12:00:00',
							'post_date_gmt' => '2025-10-05 12:00:00',
						]
					);
				} finally {
					restore_current_blog();
				}

				$moved_months = apply_filters( 'media_library_months_with_files', null );
				$this->assertCount( 1, $moved_months );
				$this->assertSame( 2025, (int) $moved_months[0]->year );
				$this->assertSame( 10, (int) $moved_months[0]->month );

				if ( function_exists( 'wp_cache_get_salted' ) ) {
					switch_to_blog( $this->media_site_id );
					try {
						$updated_entry = wp_cache_get( 'media_library_months_with_files:all', \Network_Media_Library\CACHE_GROUP );
					} finally {
						restore_current_blog();
					}

					$this->assertIsArray( $updated_entry );
					$this->assertNotSame( $initial_salt, $updated_entry['salt'] );
				}

				// Trashing and untrashing invalidates active/trash month scopes.
				$this->assertCount( 1, apply_filters( 'pre_months_dropdown_query', false, 'attachment' ) );

				add_filter( 'network-media-library/allow_delete', '__return_true' );
				switch_to_blog( $this->media_site_id );
				try {
					$this->assertNotFalse( wp_trash_post( $attachment_id ) );
				} finally {
					restore_current_blog();
					remove_filter( 'network-media-library/allow_delete', '__return_true' );
				}
				$this->assertSame( [], apply_filters( 'pre_months_dropdown_query', false, 'attachment' ) );

				$previous_post_status = $_GET['post_status'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshot query arg for trash scope test.
				$_GET['post_status']  = 'trash';
				try {
					$trashed_months = apply_filters( 'pre_months_dropdown_query', false, 'attachment' );
					$this->assertCount( 1, $trashed_months );
					$this->assertSame( 2025, (int) $trashed_months[0]->year );
					$this->assertSame( 10, (int) $trashed_months[0]->month );
				} finally {
					if ( null === $previous_post_status ) {
						unset( $_GET['post_status'] );
					} else {
						$_GET['post_status'] = $previous_post_status;
					}
				}

				switch_to_blog( $this->media_site_id );
				try {
					wp_untrash_post( $attachment_id );
				} finally {
					restore_current_blog();
				}
				$this->assertCount( 1, apply_filters( 'pre_months_dropdown_query', false, 'attachment' ) );

				// Changing post_mime_type invalidates MIME types and playlist existence caches.
				switch_to_blog( $this->media_site_id );
				try {
					wp_update_post(
						[
							'ID'             => $attachment_id,
							'post_mime_type' => 'audio/mpeg',
						]
					);
				} finally {
					restore_current_blog();
				}
				$this->assertSame( [ 'audio/mpeg' ], apply_filters( 'pre_get_available_post_mime_types', null, 'attachment' ) );
				$this->assertFalse( apply_filters( 'media_library_show_video_playlist', true ) );

				// Deleting the attachment invalidates the cache after the row is removed.
				add_filter( 'network-media-library/allow_delete', '__return_true' );
				switch_to_blog( $this->media_site_id );
				try {
					$this->assertNotFalse( wp_delete_attachment( $attachment_id, true ) );
				} finally {
					restore_current_blog();
					remove_filter( 'network-media-library/allow_delete', '__return_true' );
				}
				$this->assertSame( [], apply_filters( 'media_library_months_with_files', null ) );
				$this->assertSame( [], apply_filters( 'pre_get_available_post_mime_types', null, 'attachment' ) );
			} finally {
				remove_filter( 'media_library_show_video_playlist', '__return_null', 10 );
			}
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Third-party callbacks can precompute or override media_library_months_with_files.
	 */
	public function test_media_library_months_with_files_remains_overridable() {
		global $wpdb;

		$custom      = [
			(object) [
				'year'  => '2026',
				'month' => '11',
			],
		];
		$precompute  = static function () use ( $custom ) {
			return $custom;
		};
		$override    = [
			(object) [
				'year'  => '2023',
				'month' => '5',
			],
		];
		$late_filter = static function () use ( $override ) {
			return $override;
		};

		add_filter( 'media_library_months_with_files', $precompute, 10 );
		try {
			$queries_before = $wpdb->num_queries;
			$result         = apply_filters( 'media_library_months_with_files', null );
			$this->assertSame( $custom, $result );
			$this->assertSame( $queries_before, $wpdb->num_queries );
		} finally {
			remove_filter( 'media_library_months_with_files', $precompute, 10 );
		}

		add_filter( 'media_library_months_with_files', $late_filter, 1000 );
		try {
			$this->assertSame( $override, apply_filters( 'media_library_months_with_files', null ) );
		} finally {
			remove_filter( 'media_library_months_with_files', $late_filter, 1000 );
		}
	}

	/**
	 * Playlist existence filters preserve explicit booleans and query/cache on the media site when null.
	 */
	public function test_media_library_playlist_filters_use_cached_media_site_existence() {
		global $wpdb;

		// Local audio exists, media site audio does not; media site video exists, local video does not.
		self::factory()->attachment->create_object(
			[
				'file'           => 'local-audio.mp3',
				'post_mime_type' => 'audio/mpeg',
			]
		);
		$this->create_media_attachment(
			[
				'file'           => 'media-video.mp4',
				'post_mime_type' => 'video/mp4',
			]
		);

		// Default true and explicit false stay intact without running queries.
		$queries_before = $wpdb->num_queries;
		$this->assertTrue( apply_filters( 'media_library_show_audio_playlist', true ) );
		$this->assertFalse( apply_filters( 'media_library_show_video_playlist', false ) );
		$this->assertSame( $queries_before, $wpdb->num_queries );

		// Returning null at default priority opts into the existence check against the media site.
		add_filter( 'media_library_show_audio_playlist', '__return_null', 10 );
		add_filter( 'media_library_show_video_playlist', '__return_null', 10 );
		try {
			$this->assertFalse( apply_filters( 'media_library_show_audio_playlist', true ) );
			$this->assertTrue( apply_filters( 'media_library_show_video_playlist', true ) );

			// Both false and true outcomes are cached.
			$queries_before = $wpdb->num_queries;
			$this->assertFalse( apply_filters( 'media_library_show_audio_playlist', true ) );
			$this->assertTrue( apply_filters( 'media_library_show_video_playlist', true ) );
			$this->assertSame( $queries_before, $wpdb->num_queries );

			// Uploading an audio file on the media site invalidates the cached false result.
			$this->create_media_attachment(
				[
					'file'           => 'media-audio.mp3',
					'post_mime_type' => 'audio/mpeg',
				]
			);

			$this->assertTrue( apply_filters( 'media_library_show_audio_playlist', true ) );
		} finally {
			remove_filter( 'media_library_show_audio_playlist', '__return_null', 10 );
			remove_filter( 'media_library_show_video_playlist', '__return_null', 10 );
		}
	}

	/**
	 * Enqueuing media populates months and playlist counts from the media site on content sites.
	 */
	public function test_wp_enqueue_media_uses_media_site_months_and_playlist_counts() {
		$previous_enqueued = $GLOBALS['wp_actions']['wp_enqueue_media'] ?? null;
		unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );

		self::factory()->attachment->create_object(
			[
				'file'           => 'local-audio.mp3',
				'post_mime_type' => 'audio/mpeg',
				'post_date'      => '2021-02-01 00:00:00',
			]
		);
		$this->create_media_attachment(
			[
				'file'           => 'media-video.mp4',
				'post_mime_type' => 'video/mp4',
				'post_date'      => '2024-09-01 00:00:00',
			]
		);

		$captured = null;
		$capture  = static function ( $settings ) use ( &$captured ) {
			$captured = $settings;
			return $settings;
		};

		add_filter( 'media_library_show_audio_playlist', '__return_null' );
		add_filter( 'media_library_show_video_playlist', '__return_null' );
		add_filter( 'media_view_settings', $capture );
		try {
			wp_enqueue_media();
		} finally {
			remove_filter( 'media_library_show_audio_playlist', '__return_null' );
			remove_filter( 'media_library_show_video_playlist', '__return_null' );
			remove_filter( 'media_view_settings', $capture );
			if ( null === $previous_enqueued ) {
				unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the wp_enqueue_media action count after testing.
				$GLOBALS['wp_actions']['wp_enqueue_media'] = $previous_enqueued;
			}
		}

		$this->assertIsArray( $captured );
		$this->assertCount( 1, $captured['months'] );
		$this->assertSame( 2024, (int) $captured['months'][0]->year );
		$this->assertSame( 9, (int) $captured['months'][0]->month );
		$this->assertSame( 0, $captured['attachmentCounts']['audio'] );
		$this->assertSame( 1, $captured['attachmentCounts']['video'] );
	}

	/**
	 * Month and playlist filters leave core defaults untouched on the media site itself.
	 */
	public function test_media_library_modal_filters_are_unchanged_on_media_site() {
		$results = $this->as_media_site_request(
			static function () {
				return [
					'months' => apply_filters( 'media_library_months_with_files', null ),
					'audio'  => apply_filters( 'media_library_show_audio_playlist', null ),
					'video'  => apply_filters( 'media_library_show_video_playlist', null ),
				];
			}
		);

		$this->assertNull( $results['months'] );
		$this->assertNull( $results['audio'] );
		$this->assertNull( $results['video'] );
	}

	/**
	 * Content sites read the media site's image-size options in at most one blog switch per request.
	 */
	public function test_image_size_options_sync_from_media_site_with_single_switch() {
		update_option( 'thumbnail_size_w', 111 );
		update_option( 'thumbnail_size_h', 112 );
		update_option( 'thumbnail_crop', '1' );
		update_option( 'medium_size_w', 222 );
		update_option( 'medium_crop', '1' );
		update_option( 'large_size_w', 999 );

		switch_to_blog( $this->media_site_id );
		try {
			update_option( 'thumbnail_size_w', 200 );
			update_option( 'thumbnail_size_h', 250 );
			update_option( 'thumbnail_crop', '' );
			update_option( 'medium_size_w', 450 );
			update_option( 'medium_size_h', 400 );
			delete_option( 'medium_crop' );
			update_option( 'medium_large_size_w', 800 );
			update_option( 'medium_large_size_h', 0 );
			update_option( 'large_size_w', 1400 );
			update_option( 'large_size_h', 1200 );
			update_option( 'large_crop', '1' );
		} finally {
			restore_current_blog();
		}

		$switches     = 0;
		$count_switch = function ( $new_blog_id ) use ( &$switches ) {
			if ( (int) $new_blog_id === $this->media_site_id ) {
				++$switches;
			}
		};

		add_action( 'switch_blog', $count_switch );
		try {
			$this->assertSame( 200, (int) get_option( 'thumbnail_size_w' ) );
			$this->assertSame( 250, (int) get_option( 'thumbnail_size_h' ) );
			$this->assertSame( '', get_option( 'thumbnail_crop' ) );
			$this->assertSame( 450, (int) get_option( 'medium_size_w' ) );
			$this->assertSame( 400, (int) get_option( 'medium_size_h' ) );
			$this->assertFalse( get_option( 'medium_crop' ) );
			$this->assertSame( 'fallback', get_option( 'medium_crop', 'fallback' ) );
			$this->assertSame( 800, (int) get_option( 'medium_large_size_w' ) );
			$this->assertSame( 0, (int) get_option( 'medium_large_size_h' ) );
			$this->assertFalse( get_option( 'medium_large_crop' ) );
			$this->assertSame( 1400, (int) get_option( 'large_size_w' ) );
			$this->assertSame( 1200, (int) get_option( 'large_size_h' ) );
			$this->assertSame( '1', get_option( 'large_crop' ) );
		} finally {
			remove_action( 'switch_blog', $count_switch );
		}

		$this->assertSame( 1, $switches );

		// Per-request theme sizes remain unaffected while core sizes reflect the media site.
		add_image_size( 'nml-custom-test-size', 640, 360, true );
		try {
			$subsizes = wp_get_registered_image_subsizes();
			$this->assertSame( 200, $subsizes['thumbnail']['width'] );
			$this->assertFalse( $subsizes['thumbnail']['crop'] );
			$this->assertFalse( $subsizes['medium']['crop'] );
			$this->assertTrue( $subsizes['large']['crop'] );
			$this->assertSame( 640, $subsizes['nml-custom-test-size']['width'] );
		} finally {
			remove_image_size( 'nml-custom-test-size' );
		}
	}

	/**
	 * Updating an image-size option on the media site refreshes the cached value on content sites.
	 */
	public function test_image_size_options_cache_invalidates_on_media_site_update() {
		switch_to_blog( $this->media_site_id );
		try {
			update_option( 'thumbnail_size_w', 180 );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( 180, (int) get_option( 'thumbnail_size_w' ) );

		switch_to_blog( $this->media_site_id );
		try {
			update_option( 'thumbnail_size_w', 320 );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( 320, (int) get_option( 'thumbnail_size_w' ) );

		// Adding and deleting an optional crop option on the media site also invalidates the cache.
		$this->assertFalse( get_option( 'medium_crop' ) );

		switch_to_blog( $this->media_site_id );
		try {
			add_option( 'medium_crop', '1' );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( '1', get_option( 'medium_crop' ) );

		switch_to_blog( $this->media_site_id );
		try {
			delete_option( 'medium_crop' );
		} finally {
			restore_current_blog();
		}
		$this->assertFalse( get_option( 'medium_crop' ) );

		// Earlier pre_option filters can still override the synced value.
		$override = static function () {
			return 555;
		};
		add_filter( 'pre_option_thumbnail_size_w', $override, 5 );
		try {
			$this->assertSame( 555, get_option( 'thumbnail_size_w' ) );
		} finally {
			remove_filter( 'pre_option_thumbnail_size_w', $override, 5 );
		}
	}

	/**
	 * Settings -> Media strips image-size writes from allowed_options and shows a tailored notice on non-media sites.
	 */
	public function test_media_settings_screen_notice_and_allowed_options() {
		$allowed = apply_filters(
			'allowed_options',
			[
				'media' => [
					'thumbnail_size_w',
					'thumbnail_size_h',
					'thumbnail_crop',
					'medium_size_w',
					'medium_size_h',
					'large_size_w',
					'large_size_h',
					'image_default_size',
					'image_default_align',
					'image_default_link_type',
					'custom_plugin_media_option',
				],
			]
		);

		$this->assertSame(
			[
				'image_default_size',
				'image_default_align',
				'image_default_link_type',
				'custom_plugin_media_option',
			],
			array_values( $allowed['media'] )
		);

		$previous_screen = $GLOBALS['current_screen'] ?? null;
		set_current_screen( 'options-media' );

		$subsite_admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$super_admin   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $super_admin );

		try {
			wp_set_current_user( $subsite_admin );
			ob_start();
			do_action( 'admin_notices' );
			$subsite_notice = ob_get_clean();

			$this->assertStringContainsString( 'notice-info', $subsite_notice );
			$this->assertStringContainsString( 'add_image_size()', $subsite_notice );
			$this->assertStringNotContainsString( 'options-media.php', $subsite_notice );

			// A media-site member without manage_options also gets no link to the media site's settings.
			$media_subscriber = self::factory()->user->create( [ 'role' => 'administrator' ] );
			add_user_to_blog( $this->media_site_id, $media_subscriber, 'subscriber' );
			wp_set_current_user( $media_subscriber );
			ob_start();
			do_action( 'admin_notices' );
			$subscriber_notice = ob_get_clean();
			$this->assertStringContainsString( 'notice-info', $subscriber_notice );
			$this->assertStringNotContainsString( 'options-media.php', $subscriber_notice );

			// Use a fresh media-site option cache state by changing values before measuring switches.
			switch_to_blog( $this->media_site_id );
			try {
				update_option( 'thumbnail_size_w', 210 );
				update_option( 'medium_size_w', 420 );
				update_option( 'large_size_w', 1280 );
			} finally {
				restore_current_blog();
			}

			$switches     = 0;
			$count_switch = function ( $new_blog_id ) use ( &$switches ) {
				if ( (int) $new_blog_id === $this->media_site_id ) {
					++$switches;
				}
			};

			wp_set_current_user( $super_admin );
			add_action( 'switch_blog', $count_switch );
			try {
				ob_start();
				do_action( 'admin_notices' );
				$super_notice = ob_get_clean();

				$this->assertSame( 210, (int) get_option( 'thumbnail_size_w' ) );
				$this->assertSame( 420, (int) get_option( 'medium_size_w' ) );
				$this->assertSame( 1280, (int) get_option( 'large_size_w' ) );
			} finally {
				remove_action( 'switch_blog', $count_switch );
			}

			$this->assertSame( 1, $switches );
			$this->assertStringContainsString( 'options-media.php', $super_notice );

			ob_start();
			do_action( 'admin_footer-options-media.php' );
			$footer_script = ob_get_clean();
			$this->assertStringContainsString( 'thumbnail_size_w', $footer_script );
			$this->assertStringContainsString( 'field.disabled = true', $footer_script );

			// Other admin screens do not show the notice.
			set_current_screen( 'edit' );
			ob_start();
			do_action( 'admin_notices' );
			$this->assertSame( '', ob_get_clean() );
		} finally {
			revoke_super_admin( $super_admin );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test screen context.
			$GLOBALS['current_screen'] = $previous_screen;
		}
	}

	/**
	 * Image-size options, allowed_options, and admin notices are unchanged on the media site itself.
	 */
	public function test_media_settings_are_unchanged_on_media_site() {
		update_option( 'thumbnail_size_w', 175 );

		$previous_screen = $GLOBALS['current_screen'] ?? null;
		set_current_screen( 'options-media' );

		try {
			$result = $this->as_media_site_request(
				static function () {
					ob_start();
					do_action( 'admin_notices' );
					$notice = ob_get_clean();

					return [
						'width'   => (int) get_option( 'thumbnail_size_w' ),
						'allowed' => apply_filters( 'allowed_options', [ 'media' => [ 'thumbnail_size_w' ] ] ),
						'notice'  => $notice,
					];
				}
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test screen context.
			$GLOBALS['current_screen'] = $previous_screen;
		}

		$this->assertSame( 175, $result['width'] );
		$this->assertSame( [ 'thumbnail_size_w' ], $result['allowed']['media'] );
		$this->assertSame( '', $result['notice'] );
	}

	/**
	 * Switching to a non-media site during a media-site request still reads the media site's image-size options.
	 */
	public function test_image_size_options_sync_when_switching_to_content_site_from_media_site() {
		// Inside as_media_site_request(), content_site_id acts as the media site and media_site_id acts as a subsite.
		update_option( 'thumbnail_size_w', 275 );
		delete_option( 'medium_crop' );

		switch_to_blog( $this->media_site_id );
		try {
			update_option( 'thumbnail_size_w', 111 );
			update_option( 'medium_crop', '1' );
		} finally {
			restore_current_blog();
		}

		$subsite_id = $this->media_site_id;
		$result     = $this->as_media_site_request(
			static function () use ( $subsite_id ) {
				$origin_width = (int) get_option( 'thumbnail_size_w' );

				switch_to_blog( $subsite_id );
				try {
					return [
						'origin_width' => $origin_width,
						'sub_width'    => (int) get_option( 'thumbnail_size_w' ),
						'sub_crop'     => get_option( 'medium_crop' ),
						'sub_default'  => get_option( 'medium_crop', 'fallback' ),
					];
				} finally {
					restore_current_blog();
				}
			}
		);

		$this->assertSame( 275, $result['origin_width'] );
		$this->assertSame( 275, $result['sub_width'] );
		$this->assertFalse( $result['sub_crop'] );
		$this->assertSame( 'fallback', $result['sub_default'] );
	}

	/**
	 * Media list mode queries and caches attachments on the media site without leaking posts_pre_query or polluting local cache.
	 */
	public function test_media_list_query_loads_media_site_attachments_and_caches_correctly() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/post.php';

		$local_post_id = self::factory()->post->create(
			[
				'post_title'  => 'Local Collision Post',
				'post_status' => 'publish',
			]
		);
		self::factory()->attachment->create_object(
			[
				'file'           => 'local-only.pdf',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Local Only Attachment',
			]
		);
		$media_attachment_id = $this->create_media_attachment(
			[
				'file'           => 'media-one.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Media Attachment One',
			]
		);

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		try {
			$wpdb->last_error = '';

			list( , $avail_post_mime_types ) = wp_edit_attachments_query( [] );

			$this->assertSame( '', $wpdb->last_error );
			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );
			$this->assertSame( [ $media_attachment_id ], wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
			$this->assertSame( 'Media Attachment One', $GLOBALS['wp_query']->posts[0]->post_title );
			$this->assertSame( [ 'image/jpeg' ], $avail_post_mime_types );
			$this->assertSame( 'Local Collision Post', get_post( $local_post_id )->post_title );

			// Repeating the query hits the media site's post-queries and MIME-type caches with zero DB queries.
			$queries_before = $wpdb->num_queries;
			wp_edit_attachments_query( [] );
			$this->assertSame( $queries_before, $wpdb->num_queries );

			// Adding a new attachment on the media site must invalidate the media list query cache.
			$second_media_id = $this->create_media_attachment(
				[
					'file'           => 'media-two.png',
					'post_mime_type' => 'image/png',
					'post_title'     => 'Media Attachment Two',
				]
			);

			wp_edit_attachments_query( [] );
			$found_ids = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
			sort( $found_ids );
			$expected_ids = [ $media_attachment_id, $second_media_id ];
			sort( $expected_ids );
			$this->assertSame( $expected_ids, $found_ids );

			// A later WP_Query inside another caller's switch must not be restored by a leaked hook.
			switch_to_blog( $this->media_site_id );
			try {
				new \WP_Query( [ 'post_type' => 'post' ] );
				$this->assertSame( $this->media_site_id, get_current_blog_id() );
			} finally {
				if ( ms_is_switched() ) {
					restore_current_blog();
				}
			}
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Duplicate parse_request firings on the upload screen do not push unmatched site switches.
	 */
	public function test_media_list_duplicate_parse_request_stays_balanced() {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		try {
			do_action( 'parse_request', $GLOBALS['wp'] );
			$depth_after_first = count( $GLOBALS['_wp_switched_stack'] );

			do_action( 'parse_request', $GLOBALS['wp'] );
			$this->assertSame( $depth_after_first, count( $GLOBALS['_wp_switched_stack'] ) );

			apply_filters( 'pre_handle_404', false, $GLOBALS['wp_query'] );
			do_action( 'wp', $GLOBALS['wp'] );

			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Priority-10 parse_request callbacks see the local content site and can still steer post_type before switching.
	 */
	public function test_media_list_parse_request_runs_after_default_priority_callbacks() {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		$seen_blog_id  = null;
		$seen_switched = null;
		$observer      = static function () use ( &$seen_blog_id, &$seen_switched ) {
			$seen_blog_id  = get_current_blog_id();
			$seen_switched = ms_is_switched();
		};

		add_action( 'parse_request', $observer, 10 );
		try {
			wp_edit_attachments_query( [] );
		} finally {
			remove_action( 'parse_request', $observer, 10 );
		}

		$this->assertSame( $this->content_site_id, $seen_blog_id );
		$this->assertFalse( $seen_switched );
		$this->assertFalse( ms_is_switched() );

		// A priority-10 callback changing post_type away from attachment prevents the media-site switch.
		$rewrite_post_type = static function ( $wp ) {
			if ( $wp instanceof \WP ) {
				$wp->query_vars['post_type'] = 'post';
			}
		};

		add_action( 'parse_request', $rewrite_post_type, 10 );
		try {
			$custom_wp             = new \WP();
			$custom_wp->query_vars = [ 'post_type' => 'attachment' ];
			do_action( 'parse_request', $custom_wp );

			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );
		} finally {
			remove_action( 'parse_request', $rewrite_post_type, 10 );
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * The list-mode parent column is replaced with a read-only column showing no Attach, Detach, or edit links.
	 */
	public function test_media_list_replaces_parent_column_without_attach_detach_links() {
		$columns = [
			'cb'     => '<input type="checkbox" />',
			'title'  => 'File',
			'author' => 'Author',
			'parent' => 'Uploaded to',
			'date'   => 'Date',
		];

		$filtered = apply_filters( 'manage_upload_columns', $columns );
		$this->assertSame( [ 'cb', 'title', 'author', 'network_media_parent', 'date' ], array_keys( $filtered ) );
		$this->assertSame( 'Uploaded to', $filtered['network_media_parent'] );

		// Columns without `parent` (such as detached view) are preserved untouched.
		$detached_columns = [
			'cb'    => '<input type="checkbox" />',
			'title' => 'File',
			'date'  => 'Date',
		];
		$this->assertSame( $detached_columns, apply_filters( 'manage_upload_columns', $detached_columns ) );

		// Sortable `parent` column mirrors the custom key on non-media sites.
		$sortable          = [
			'title'  => [ 'title', false ],
			'parent' => [ 'parent', false ],
			'date'   => [ 'date', true ],
		];
		$filtered_sortable = apply_filters( 'manage_upload_sortable_columns', $sortable );
		$this->assertArrayNotHasKey( 'parent', $filtered_sortable );
		$this->assertSame( [ 'parent', false ], $filtered_sortable['network_media_parent'] );

		// Media site keeps the core `parent` column and sortable entry untouched.
		$media_columns = $this->as_media_site_request(
			static function () use ( $columns, $sortable ) {
				return [
					'columns'  => apply_filters( 'manage_upload_columns', $columns ),
					'sortable' => apply_filters( 'manage_upload_sortable_columns', $sortable ),
				];
			}
		);
		$this->assertSame( $columns, $media_columns['columns'] );
		$this->assertSame( $sortable, $media_columns['sortable'] );

		$subsite_editor   = self::factory()->user->create( [ 'role' => 'editor' ] );
		$media_subscriber = self::factory()->user->create( [ 'role' => 'editor' ] );
		$media_editor     = self::factory()->user->create( [ 'role' => 'editor' ] );
		add_user_to_blog( $this->media_site_id, $media_subscriber, 'subscriber' );
		add_user_to_blog( $this->media_site_id, $media_editor, 'editor' );

		switch_to_blog( $this->media_site_id );
		try {
			$public_parent_id  = self::factory()->post->create(
				[
					'post_title'  => 'News & Events',
					'post_status' => 'publish',
				]
			);
			$private_parent_id = self::factory()->post->create(
				[
					'post_title'  => 'Secret Media Post',
					'post_status' => 'private',
				]
			);
		} finally {
			restore_current_blog();
		}

		$attached_public_id  = $this->create_media_attachment( [ 'post_parent' => $public_parent_id ] );
		$attached_private_id = $this->create_media_attachment( [ 'post_parent' => $private_parent_id ] );
		$unattached_id       = $this->create_media_attachment( [ 'post_parent' => 0 ] );

		$render_column = static function ( $attachment_id ) {
			ob_start();
			do_action( 'manage_media_custom_column', 'network_media_parent', $attachment_id );
			return ob_get_clean();
		};

		// Media-site editor sees the escaped parent title (not double-escaped) with no links.
		wp_set_current_user( $media_editor );
		$public_html = $render_column( $attached_public_id );
		$this->assertSame( '<strong>News &amp; Events</strong>', $public_html );
		$this->assertStringNotContainsString( '<a ', $public_html );
		$this->assertStringNotContainsString( 'parent_post_id', $public_html );
		$this->assertStringNotContainsString( 'Detach', $public_html );

		// Media-site subscriber cannot see a private parent's title.
		wp_set_current_user( $media_subscriber );
		$private_html = $render_column( $attached_private_id );
		$this->assertStringContainsString( '(Private post)', $private_html );
		$this->assertStringNotContainsString( 'Secret Media Post', $private_html );
		$this->assertStringNotContainsString( '<a ', $private_html );

		// Non-member subsite editor gets no private leakage and no Attach/Detach links.
		wp_set_current_user( $subsite_editor );
		$non_member_html = $render_column( $attached_public_id );
		$this->assertStringContainsString( '(Private post)', $non_member_html );
		$this->assertStringNotContainsString( '<a ', $non_member_html );

		$unattached_html = $render_column( $unattached_id );
		$this->assertSame( '(Unattached)', $unattached_html );
		$this->assertStringNotContainsString( 'findPosts', $unattached_html );
		$this->assertStringNotContainsString( 'Attach', $unattached_html );
		$this->assertSame( '(Unattached)', $render_column( 0 ) );
	}

	/**
	 * Crafted upload.php requests carrying local-site bulk, delete, attach, or detach parameters fail with 403 on non-media sites.
	 */
	public function test_upload_screen_blocks_unsafe_actions_on_non_media_sites() {
		$local_page_id       = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Protected Local Page',
			]
		);
		$local_trashed_media = self::factory()->attachment->create_object(
			[
				'file'           => 'local-trashed.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'trash',
			]
		);

		$previous_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshot and restore request state in test.
		$die_status       = null;
		$die_handler      = static function () use ( &$die_status ) {
			return static function ( $message, $title = '', $args = [] ) use ( &$die_status ) {
				$die_status = $args['response'] ?? 500;
				throw new \WPDieException( esc_html( (string) $message ) );
			};
		};

		$blocked_payloads = [
			[
				'action' => 'delete',
				'media'  => [ $local_trashed_media ],
			],
			[ 'action' => 'delete_all' ],
			[
				'action' => 'trash',
				'media'  => [ $local_page_id ],
			],
			[
				'action' => 'untrash',
				'ids'    => (string) $local_trashed_media,
			],
			[
				'action' => 'attach',
				'media'  => [ $local_trashed_media ],
			],
			[
				'action' => 'detach',
				'media'  => [ $local_trashed_media ],
			],
			[ 'action2' => 'delete' ],
			[ 'action2' => 'delete_all' ],
			[ 'action2' => 'trash' ],
			[ 'action2' => 'untrash' ],
			[ 'action2' => 'attach' ],
			[ 'action2' => 'detach' ],
			[ 'delete_all' => '' ],
			[ 'delete_all2' => 'Empty Trash' ],
			[
				'found_post_id' => (string) $local_page_id,
				'media'         => [ $local_trashed_media ],
			],
			[
				'parent_post_id' => (string) $local_page_id,
				'media'          => [ $local_trashed_media ],
			],
			[ 'found_post_id' => '0' ],
			[ 'parent_post_id' => '0' ],
		];

		add_filter( 'wp_die_handler', $die_handler );
		try {
			foreach ( $blocked_payloads as $payload ) {
				$_REQUEST   = $payload;
				$die_status = null;
				$threw      = false;

				try {
					do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin load hook.
				} catch ( \WPDieException $e ) {
					$threw = true;
				}

				$this->assertTrue( $threw, 'Expected load-upload.php to block payload: ' . wp_json_encode( $payload ) );
				$this->assertSame( 403, $die_status, 'Expected HTTP 403 for payload: ' . wp_json_encode( $payload ) );
			}

			// Benign navigation, filtering, custom actions, and non-string action arrays are allowed.
			$allowed_payloads = [
				[],
				[
					'action'  => '-1',
					'action2' => '-1',
				],
				[ 'action' => 'custom_plugin_action' ],
				[ 'action' => [ 'trash' ] ],
			];

			foreach ( $allowed_payloads as $payload ) {
				$_REQUEST = $payload;
				do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin load hook.
			}

			// Media-site requests are never blocked by this guard.
			$this->as_media_site_request(
				static function () use ( $local_page_id ) {
					$_REQUEST = [
						'action'         => 'trash',
						'delete_all'     => '1',
						'parent_post_id' => (string) $local_page_id,
					];
					do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin load hook.
				}
			);
		} finally {
			remove_filter( 'wp_die_handler', $die_handler );
			$_REQUEST = $previous_request;
		}

		$this->assertSame( 'publish', get_post_status( $local_page_id ) );
		$this->assertSame( 'trash', get_post_status( $local_trashed_media ) );
	}

	/**
	 * The media list main loop switches to the media site, ignores nested/later loops, and restores on loop_end.
	 */
	public function test_media_list_loop_switches_and_restores_without_affecting_secondary_loops() {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$this->create_media_attachment( [ 'post_title' => 'First Media' ] );
		$this->create_media_attachment( [ 'post_title' => 'Second Media' ] );
		self::factory()->post->create( [ 'post_title' => 'Local Post' ] );

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		try {
			wp_edit_attachments_query( [] );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );

			$seen_blogs  = [];
			$seen_titles = [];

			while ( have_posts() ) {
				the_post();
				$seen_blogs[]  = get_current_blog_id();
				$seen_titles[] = get_the_title();

				// A secondary loop inside the main loop must neither double-switch nor restore early.
				$nested = new \WP_Query(
					[
						'post_type'      => 'attachment',
						'post_status'    => 'inherit',
						'posts_per_page' => 1,
					]
				);
				while ( $nested->have_posts() ) {
					$nested->the_post();
					$this->assertSame( $this->media_site_id, get_current_blog_id() );
				}
				wp_reset_postdata();

				$this->assertSame( $this->media_site_id, get_current_blog_id() );
			}

			$this->assertSame( [ $this->media_site_id, $this->media_site_id ], $seen_blogs );
			$this->assertCount( 2, $seen_titles );
			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );

			// A secondary loop after the main loop stays on the content site.
			$after = new \WP_Query( [ 'post_type' => 'post' ] );
			while ( $after->have_posts() ) {
				$after->the_post();
				$this->assertSame( $this->content_site_id, get_current_blog_id() );
			}
			wp_reset_postdata();
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * An empty media list loop firing loop_no_results repeatedly leaves the switch stack balanced.
	 */
	public function test_media_list_empty_loop_stays_balanced() {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		try {
			wp_edit_attachments_query( [] );

			$this->assertFalse( have_posts() );
			$this->assertFalse( have_posts() );
			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * List-mode dropdown months come from the media site and unsafe local-site row/bulk actions are removed.
	 */
	public function test_media_list_table_hides_unsafe_actions_and_uses_media_site_months() {
		global $wpdb;

		self::factory()->attachment->create_object(
			[
				'file'           => 'local-2020.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2020-01-15 00:00:00',
			]
		);
		$attachment_id = $this->create_media_attachment(
			[
				'file'      => 'active-2024.jpg',
				'post_date' => '2024-06-10 00:00:00',
			]
		);
		$this->create_media_attachment(
			[
				'file'        => 'trashed-2023.jpg',
				'post_date'   => '2023-02-10 00:00:00',
				'post_status' => 'trash',
			]
		);

		$state = $this->save_query_globals();
		set_current_screen( 'upload' );

		$subsite_editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$super_admin    = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $super_admin );

		try {
			$months = apply_filters( 'pre_months_dropdown_query', false, 'attachment' );
			$this->assertIsArray( $months );
			$this->assertCount( 1, $months );
			$this->assertSame( 2024, (int) $months[0]->year );
			$this->assertSame( 6, (int) $months[0]->month );

			$queries_before = $wpdb->num_queries;
			$cached         = apply_filters( 'pre_months_dropdown_query', false, 'attachment' );
			$this->assertCount( 1, $cached );
			$this->assertSame( $queries_before, $wpdb->num_queries );

			// Non-attachment post types are left alone.
			$this->assertFalse( apply_filters( 'pre_months_dropdown_query', false, 'post' ) );

			$bulk = apply_filters(
				'bulk_actions-upload', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core screen bulk-actions filter.
				[
					'delete' => 'Delete permanently',
					'trash'  => 'Move to Trash',
					'attach' => 'Attach',
					'custom' => 'Custom action',
				]
			);
			$this->assertSame( [ 'custom' => 'Custom action' ], $bulk );

			switch_to_blog( $this->media_site_id );
			try {
				$attachment = get_post( $attachment_id );
			} finally {
				restore_current_blog();
			}

			$raw_actions = [
				'edit'     => '<a href="#">Edit</a>',
				'delete'   => '<a href="#">Delete</a>',
				'trash'    => '<a href="#">Trash</a>',
				'untrash'  => '<a href="#">Restore</a>',
				'attach'   => '<a href="#">Attach</a>',
				'view'     => '<a href="#">View</a>',
				'copy'     => '<button>Copy</button>',
				'download' => '<a href="#">Download</a>',
			];

			wp_set_current_user( $subsite_editor );
			$editor_actions = apply_filters( 'media_row_actions', $raw_actions, $attachment, true );
			$this->assertSame( [ 'view', 'copy', 'download' ], array_keys( $editor_actions ) );

			wp_set_current_user( $super_admin );
			$super_actions = apply_filters( 'media_row_actions', $raw_actions, $attachment, true );
			$this->assertSame( [ 'edit', 'view', 'copy', 'download' ], array_keys( $super_actions ) );
		} finally {
			revoke_super_admin( $super_admin );
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Media list hooks do nothing on other screens or on the media site itself.
	 */
	public function test_media_list_is_unchanged_on_other_screens_and_media_site() {
		$state = $this->save_query_globals();

		try {
			set_current_screen( 'edit' );
			do_action( 'parse_request', $GLOBALS['wp'] );
			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );

			// Non-attachment wp() queries on upload.php are not switched.
			set_current_screen( 'upload' );
			$post_wp             = new \WP();
			$post_wp->query_vars = [ 'post_type' => 'post' ];
			do_action( 'parse_request', $post_wp );
			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );

			set_current_screen( 'upload' );
			$result = $this->as_media_site_request(
				static function () {
					do_action( 'parse_request', $GLOBALS['wp'] );
					return [
						'switched' => ms_is_switched(),
						'months'   => apply_filters( 'pre_months_dropdown_query', false, 'attachment' ),
						'bulk'     => apply_filters(
							'bulk_actions-upload', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core screen bulk-actions filter.
							[ 'delete' => 'Delete permanently' ]
						),
					];
				}
			);

			$this->assertFalse( $result['switched'] );
			$this->assertFalse( $result['months'] );
			$this->assertSame( [ 'delete' => 'Delete permanently' ], $result['bulk'] );
		} finally {
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Rendering WP_Media_List_Table end-to-end outputs media-site rows and restores the blog context.
	 */
	public function test_media_list_table_prepare_and_display_rows_end_to_end() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-media-list-table.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';

		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );

		$attachment_id = $this->create_media_attachment(
			[
				'file'           => '2024/06/shared-banner.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Shared Banner',
				'post_date'      => '2024-06-15 12:00:00',
			]
		);

		switch_to_blog( $this->media_site_id );
		try {
			$parent_post_id = self::factory()->post->create(
				[
					'post_title'  => 'Media Parent Post',
					'post_status' => 'publish',
				]
			);
		} finally {
			restore_current_blog();
		}

		$attached_id = $this->create_media_attachment(
			[
				'file'           => '2024/06/attached-banner.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Attached Banner',
				'post_parent'    => $parent_post_id,
				'post_date'      => '2024-06-16 12:00:00',
			]
		);

		$state          = $this->save_query_globals();
		$previous_mode  = $GLOBALS['mode'] ?? null;
		$previous_types = $GLOBALS['post_mime_types'] ?? null;
		$previous_avail = $GLOBALS['avail_post_mime_types'] ?? null;
		set_current_screen( 'upload' );

		try {
			$table = new \WP_Media_List_Table( [ 'screen' => get_current_screen() ] );
			$table->prepare_items();

			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );

			ob_start();
			$table->display_rows();
			$rows_html = ob_get_clean();

			$this->assertFalse( ms_is_switched() );
			$this->assertSame( $this->content_site_id, get_current_blog_id() );
			$this->assertStringContainsString( 'post-' . $attachment_id, $rows_html );
			$this->assertStringContainsString( 'post-' . $attached_id, $rows_html );
			$this->assertStringContainsString( 'Shared Banner', $rows_html );
			$this->assertStringContainsString( 'Attached Banner', $rows_html );
			$this->assertStringContainsString( 'column-network_media_parent', $rows_html );
			$this->assertStringContainsString( 'shared-banner.jpg', $rows_html );
			$this->assertStringNotContainsString( 'action=delete', $rows_html );
			$this->assertStringNotContainsString( 'post.php?post=', $rows_html );
			$this->assertStringNotContainsString( 'findPosts.open', $rows_html );
			$this->assertStringNotContainsString( 'detach-from-parent', $rows_html );
			$this->assertStringNotContainsString( 'parent_post_id', $rows_html );
		} finally {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore list-table globals.
			$GLOBALS['mode']                  = $previous_mode;
			$GLOBALS['post_mime_types']       = $previous_types;
			$GLOBALS['avail_post_mime_types'] = $previous_avail;
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->restore_query_globals( $state );
		}
	}

	/**
	 * Captures global screen and query variables modified by media list tests.
	 *
	 * @return array Saved global state.
	 */
	private function save_query_globals() {
		return [
			'current_screen' => $GLOBALS['current_screen'] ?? null,
			'wp'             => $GLOBALS['wp'] ?? null,
			'wp_query'       => $GLOBALS['wp_query'] ?? null,
			'wp_the_query'   => $GLOBALS['wp_the_query'] ?? null,
			'post'           => $GLOBALS['post'] ?? null,
			'posts'          => $GLOBALS['posts'] ?? null,
		];
	}

	/**
	 * Restores global screen and query variables captured by save_query_globals().
	 *
	 * @param array $state Previously captured globals.
	 */
	private function restore_query_globals( array $state ) {
		foreach ( $state as $key => $value ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore test globals after simulating upload.php.
			$GLOBALS[ $key ] = $value;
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

	/**
	 * A user's hidden "Uploaded to" column stays hidden after the column is renamed.
	 */
	public function test_media_list_hidden_parent_column_maps_to_renamed_column() {
		$screen = \WP_Screen::get( 'upload' );

		$this->assertSame(
			[ 'parent', 'network_media_parent' ],
			\Network_Media_Library\filter_media_list_hidden_columns( [ 'parent' ], $screen )
		);
		$this->assertSame( [ 'author' ], \Network_Media_Library\filter_media_list_hidden_columns( [ 'author' ], $screen ) );
		$this->assertSame( [ 'parent' ], \Network_Media_Library\filter_media_list_hidden_columns( [ 'parent' ], \WP_Screen::get( 'edit-post' ) ) );
	}
}
