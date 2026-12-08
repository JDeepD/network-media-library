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
	 * A media-site editor receives editLink for another user's attachment.
	 */
	public function test_prepare_attachment_keeps_edit_link_for_media_site_editor() {
		$editor_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$other_id  = self::factory()->user->create( [ 'role' => 'author' ] );
		add_user_to_blog( $this->media_site_id, $editor_id, 'editor' );

		$attachment_id = $this->create_media_attachment( [ 'post_author' => $other_id ] );

		wp_set_current_user( $editor_id );

		$response = $this->prepare_media_attachment_for_js( $attachment_id );

		$this->assertNotEmpty( $response['editLink'] );
		$this->assertStringContainsString( 'post=' . $attachment_id, $response['editLink'] );
		$this->assertArrayNotHasKey( 'delete', $response['nonces'] );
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
			$this->assertStringContainsString( 'Shared Banner', $rows_html );
			$this->assertStringContainsString( 'shared-banner.jpg', $rows_html );
			$this->assertStringNotContainsString( 'action=delete', $rows_html );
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
}
