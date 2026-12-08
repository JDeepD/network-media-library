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
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_enqueue_media_uses_media_site_months_and_playlist_counts() {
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
