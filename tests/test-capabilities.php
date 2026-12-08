<?php
/**
 * Tests for cross-site media capabilities.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use WP_REST_Request;
use function Network_Media_Library\with_media_site;

/**
 * Media capability tests.
 */
class Test_Capabilities extends Multisite_Test_Case {

	/**
	 * Users without a media-site role keep the limits of their content-site role.
	 *
	 * @dataProvider data_content_site_roles
	 * @param string $role        Role on the content site.
	 * @param bool   $can_upload  Whether the role can upload.
	 * @param bool   $can_edit    Whether the role can edit its own attachments.
	 * @param bool   $edit_others Whether the role can edit other users' attachments.
	 */
	public function test_content_site_attachment_capabilities( string $role, bool $can_upload, bool $can_edit, bool $edit_others ) {
		$user_id  = self::factory()->user->create( [ 'role' => $role ] );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->assertFalse( is_user_member_of_blog( $user_id, $this->media_site_id ) );

		with_media_site(
			function () use ( $user_id, $other_id, $can_upload, $can_edit, $edit_others ) {
				$own   = self::factory()->attachment->create( [ 'post_author' => $user_id ] );
				$other = self::factory()->attachment->create( [ 'post_author' => $other_id ] );

				$this->assertSame( $can_upload, user_can( $user_id, 'upload_files' ) );
				$this->assertSame( $can_edit, user_can( $user_id, 'edit_post', $own ) );
				$this->assertSame( $edit_others, user_can( $user_id, 'edit_post', $other ) );
				$this->assertFalse( user_can( $user_id, 'delete_post', $own ) );
				$this->assertFalse( user_can( $user_id, 'delete_post', $other ) );
			}
		);
	}

	/**
	 * Supplies the default content-site roles and their media permissions.
	 *
	 * @return array Test cases.
	 */
	public static function data_content_site_roles(): array {
		return [
			'administrator' => [ 'administrator', true, true, true ],
			'editor'        => [ 'editor', true, true, true ],
			'author'        => [ 'author', true, true, false ],
			'contributor'   => [ 'contributor', false, false, false ],
			'subscriber'    => [ 'subscriber', false, false, false ],
		];
	}

	/**
	 * A higher role on the media site does not override the originating role.
	 */
	public function test_content_site_permissions_take_precedence_over_media_site_role() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		add_user_to_blog( $this->media_site_id, $user_id, 'editor' );

		with_media_site(
			function () use ( $user_id ) {
				$attachment_id = self::factory()->attachment->create( [ 'post_author' => $user_id ] );

				$this->assertFalse( user_can( $user_id, 'upload_files' ) );
				$this->assertFalse( user_can( $user_id, 'edit_post', $attachment_id ) );
			}
		);
	}

	/**
	 * A private attachment requires the extra private-post capability, even for uploaders.
	 */
	public function test_edit_checks_all_mapped_capabilities() {
		$user_id  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$user     = get_userdata( $user_id );
		$user->add_cap( 'edit_private_posts', false );

		with_media_site(
			function () use ( $user_id, $other_id ) {
				$attachment_id = self::factory()->attachment->create(
					[
						'post_author' => $other_id,
						'post_status' => 'private',
					]
				);

				$this->assertFalse( user_can( $user_id, 'edit_post', $attachment_id ) );
			}
		);
	}

	/**
	 * A hard denial from capability mapping applies even to a super admin.
	 */
	public function test_edit_respects_explicit_denial() {
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );

		$deny = static function ( $caps, $cap ) {
			return 'edit_post' === $cap ? [ 'do_not_allow' ] : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 5, 2 );
		try {
			with_media_site(
				function () use ( $user_id ) {
					$attachment_id = self::factory()->attachment->create();

					$this->assertFalse( user_can( $user_id, 'edit_post', $attachment_id ) );
				}
			);
		} finally {
			remove_filter( 'map_meta_cap', $deny, 5 );
		}
	}

	/**
	 * When WordPress uses edit access to determine readability, ownership still matters.
	 */
	public function test_read_post_respects_edit_permissions_for_nonpublic_attachment() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );

		with_media_site(
			function () use ( $author_id, $editor_id ) {
				$parent_id     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
				$attachment_id = self::factory()->attachment->create(
					[
						'post_author' => 0,
						'post_parent' => $parent_id,
					]
				);

				$this->assertFalse( user_can( $author_id, 'read_post', $attachment_id ) );
				$this->assertTrue( user_can( $editor_id, 'read_post', $attachment_id ) );
				$this->assertFalse( user_can( $editor_id, 'read' ) );
			}
		);
	}

	/**
	 * Block editor media collections use the originating site's edit context capability.
	 *
	 * @dataProvider data_rest_media_read_roles
	 * @param string $role        Role on the content site.
	 * @param int    $collection  Expected HTTP status for the edit-context collection.
	 * @param int    $own         Expected HTTP status for the user's own private media.
	 * @param int    $others      Expected HTTP status for another user's private media.
	 */
	public function test_rest_media_reads_use_originating_role( string $role, int $collection, int $own, int $others ) {
		$user_id  = self::factory()->user->create( [ 'role' => $role ] );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->assertFalse( is_user_member_of_blog( $user_id, $this->media_site_id ) );
		wp_set_current_user( $user_id );

		list( $own_id, $other_attachment_id ) = with_media_site(
			static function () use ( $user_id, $other_id ) {
				return [
					self::factory()->attachment->create( [
						'post_author' => $user_id,
						'post_status' => 'private',
					] ),
					self::factory()->attachment->create( [
						'post_author' => $other_id,
						'post_status' => 'private',
					] ),
				];
			}
		);

		$request = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$request->set_query_params( [
			'context' => 'edit',
			'_fields' => 'id',
		] );
		$this->assertSame( $collection, rest_do_request( $request )->get_status() );

		$this->assertSame( $own, rest_do_request( '/wp/v2/media/' . $own_id )->get_status() );
		$this->assertSame( $others, rest_do_request( '/wp/v2/media/' . $other_attachment_id )->get_status() );
	}

	/**
	 * Supplies the same role boundaries as single-site REST media.
	 *
	 * @return array Content site roles and expected response statuses.
	 */
	public static function data_rest_media_read_roles(): array {
		return [
			'editor'      => [ 'editor', 200, 200, 200 ],
			'author'      => [ 'author', 200, 200, 403 ],
			'contributor' => [ 'contributor', 200, 200, 403 ],
			'subscriber'  => [ 'subscriber', 403, 200, 403 ],
		];
	}

	/**
	 * The REST media update uses the permissions of the originating site.
	 *
	 * @dataProvider data_rest_media_edit_roles
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @param string $role   Role on the content site.
	 * @param int    $status Expected HTTP status.
	 */
	public function test_rest_update_of_another_users_attachment( string $role, int $status ) {
		define( 'REST_REQUEST', true );
		$user_id  = self::factory()->user->create( [ 'role' => $role ] );
		$owner_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $user_id );

		$attachment_id = with_media_site(
			static function () use ( $owner_id ) {
				return self::factory()->attachment->create( [ 'post_author' => $owner_id ] );
			}
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $attachment_id );
		$request->set_query_params( [ '_fields' => 'title' ] );
		$request->set_body_params( [ 'title' => 'Updated attachment title' ] );

		try {
			$response = rest_get_server()->dispatch( $request );
		} finally {
			// This branch's REST routing hook may leave the media site switched.
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
		}

		$this->assertSame( $status, $response->get_status() );
		if ( 403 === $status ) {
			$this->assertSame( 'rest_cannot_edit', $response->get_data()['code'] );
		} else {
			$this->assertSame( 'Updated attachment title', $response->get_data()['title']['rendered'] );
		}
	}

	/**
	 * Supplies roles and expected outcomes for the REST media update.
	 *
	 * @return array Test cases.
	 */
	public static function data_rest_media_edit_roles(): array {
		return [
			'author' => [ 'author', 403 ],
			'editor' => [ 'editor', 200 ],
		];
	}

	/**
	 * A super admin cannot delete a shared attachment from the content site's REST API.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rest_delete_is_denied_for_content_site_super_admin() {
		define( 'REST_REQUEST', true );

		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		$attachment_id = with_media_site(
			static function () use ( $user_id ) {
				return self::factory()->attachment->create(
					[
						'post_author'    => $user_id,
						'post_mime_type' => 'image/jpeg',
						'file'           => 'recent-upload.jpg',
					]
				);
			}
		);

		$request = new WP_REST_Request( 'DELETE', '/wp/v2/media/' . $attachment_id );
		$request->set_query_params( [ 'force' => true ] );

		try {
			$response = rest_get_server()->dispatch( $request );
		} finally {
			// Restore the blog if the REST routing hook left it switched.
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
		}

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_delete', $response->get_data()['code'] );
		with_media_site(
			function () use ( $attachment_id ) {
				$this->assertNotNull( get_post( $attachment_id ) );
			}
		);
	}

	/**
	 * Core's failed-subsize retry deletes only images eligible for cleanup.
	 *
	 * @dataProvider data_failed_image_upload_cleanup
	 * @param array $options Request and attachment overrides for the test case.
	 * @param bool  $deleted Whether the attachment should be permanently removed.
	 */
	public function test_failed_image_upload_cleanup( array $options, bool $deleted ) {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$user_id = self::factory()->user->create( [ 'role' => $options['role'] ?? 'author' ] );
		wp_set_current_user( $user_id );

		if ( ! empty( $options['deny_delete'] ) ) {
			wp_get_current_user()->add_cap( 'delete_posts', false );
			$this->assertTrue( current_user_can( 'upload_files' ) );
		}

		$author_id = empty( $options['different_author'] ) ? $user_id : self::factory()->user->create();

		if ( ! empty( $options['media_site_request'] ) ) {
			add_filter(
				'network-media-library/site_id',
				function () {
					return $this->content_site_id;
				},
				20
			);
		}

		list( $attachment_id, $file ) = with_media_site(
			function () use ( $author_id, $options ) {
				$date = gmdate( 'Y-m-d H:i:s', time() - ( $options['age'] ?? MINUTE_IN_SECONDS ) );
				// A readable file with no valid image data leaves sub-size generation incomplete.
				$upload = wp_upload_bits( 'failed-upload.jpg', null, str_repeat( 'Incomplete image data. ', 8 ) );
				$this->assertFalse( $upload['error'] );

				$id = self::factory()->attachment->create(
					[
						'post_author'    => $author_id,
						'post_date'      => get_date_from_gmt( $date ),
						'post_date_gmt'  => $date,
						'post_mime_type' => $options['mime_type'] ?? 'image/jpeg',
						'file'           => $upload['file'],
					]
				);

				return [ $id, $upload['file'] ];
			}
		);
		$this->assertIsInt( $attachment_id );

		$action     = $options['action'] ?? 'media-create-image-subsizes';
		$can_delete = null;
		add_action(
			'wp_ajax_' . $action,
			function () use ( $attachment_id, $options, &$can_delete ) {
				$can_delete = current_user_can( 'delete_post', $attachment_id );

				if ( ! empty( $options['deny_delete'] ) ) {
					$this->assertFalse( wp_delete_attachment( $attachment_id, true ) );
				}

				if ( $can_delete && empty( $options['media_site_request'] ) ) {
					$other_id = self::factory()->attachment->create(
						[
							'post_author'    => get_current_user_id(),
							'post_mime_type' => 'image/jpeg',
							'file'           => 'another-recent-upload.jpg',
						]
					);
					$this->assertFalse( current_user_can( 'delete_post', $other_id ) );
					$this->assertFalse( wp_delete_attachment( $other_id, true ) );
					$this->assertFalse( wp_trash_post( $attachment_id ) );
				}
			},
			1
		);
		add_action( 'wp_ajax_media-create-image-subsizes', 'wp_ajax_media_create_image_subsizes', 1 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );

		// phpcs:disable WordPress.Security.NonceVerification -- Set up the simulated request and save the previous globals.
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		$_POST            = [
			'action'        => $action,
			'_wpnonce'      => wp_create_nonce( 'media-form' ),
			'attachment_id' => (string) $attachment_id,
		];
		if ( empty( $options['without_cleanup'] ) ) {
			$_POST['_wp_upload_failed_cleanup'] = 'true';
		}
		$_REQUEST = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification

		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( \WPDieException $exception ) {
			$this->assertSame( '', $exception->getMessage() );
		} finally {
			$response = json_decode( ob_get_clean(), true );
			$removed  = ! file_exists( $file );
			if ( ! $removed ) {
				wp_delete_file( $file );
			}
			if ( ms_is_switched() ) {
				restore_current_blog();
			}
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}

		$this->assertSame(
			$deleted,
			with_media_site(
				static function () use ( $attachment_id ) {
					return null === get_post( $attachment_id );
				}
			),
			'The failed-upload cleanup must permanently remove only an eligible attachment.'
		);
		$this->assertSame( $deleted, $removed );
		$this->assertSame( $deleted, $can_delete );
		if ( $deleted ) {
			$this->assertSame( [ 'success' => true ], $response );
		}
	}

	/**
	 * Supplies failed-upload cleanup cases and expected outcomes.
	 *
	 * @return array Test cases.
	 */
	public static function data_failed_image_upload_cleanup(): array {
		return [
			'own recent image'          => [ [], true ],
			'another author'            => [
				[
					'role'             => 'editor',
					'different_author' => true,
				],
				false,
			],
			'ten minutes old'           => [ [ 'age' => 10 * MINUTE_IN_SECONDS ], false ],
			'future dated'              => [ [ 'age' => -MINUTE_IN_SECONDS ], false ],
			'no originating delete'     => [ [ 'deny_delete' => true ], false ],
			'regular subsize retry'     => [ [ 'without_cleanup' => true ], false ],
			'different AJAX action'     => [ [ 'action' => 'query-attachments' ], false ],
			'non-image attachment'      => [ [ 'mime_type' => 'application/pdf' ], false ],
			'request on the media site' => [
				[
					'role'               => 'editor',
					'different_author'   => true,
					'media_site_request' => true,
				],
				true,
			],
		];
	}

	/**
	 * Guard both core deletion functions for attachments, including non-image media.
	 */
	public function test_programmatic_cross_site_attachment_deletion_is_blocked() {
		with_media_site(
			function () {
				$attachment_id = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );

				$this->assertFalse( wp_delete_attachment( $attachment_id, true ) );
				$this->assertFalse( wp_delete_post( $attachment_id, true ) );
				$this->assertNotNull( get_post( $attachment_id ) );
			}
		);
	}

	/**
	 * Trashing an attachment from a content site is also blocked.
	 */
	public function test_media_trash_is_blocked_from_content_site() {
		with_media_site(
			function () {
				$attachment_id = self::factory()->attachment->create();

				$this->assertFalse( wp_trash_post( $attachment_id ) );
				$this->assertFalse( wp_delete_attachment( $attachment_id ) );
				$this->assertSame( 'inherit', get_post( $attachment_id )->post_status );
			}
		);
	}

	/**
	 * An update from another site preserves the stored attachment status.
	 *
	 * @dataProvider data_attachment_removal_statuses
	 * @param string $status Proposed attachment status.
	 */
	public function test_cross_site_attachment_update_preserves_status( string $status ) {
		with_media_site(
			function () use ( $status ) {
				$attachment_id = self::factory()->attachment->create( [ 'post_status' => 'private' ] );
				$this->assertSame(
					$attachment_id,
					wp_update_post(
						[
							'ID'          => $attachment_id,
							'post_status' => $status,
							'post_title'  => 'Updated attachment title',
						]
					)
				);

				$attachment = get_post( $attachment_id );
				$this->assertSame( 'private', $attachment->post_status );
				$this->assertSame( 'Updated attachment title', $attachment->post_title );
			}
		);
	}

	/**
	 * AJAX saves ignore local parent IDs and protect shared attachments from removal.
	 *
	 * @dataProvider data_ajax_attachment_changes
	 * @param string|null $status Proposed attachment status, or null for a parent-only update.
	 */
	public function test_ajax_save_preserves_shared_attachment_status( ?string $status ) {
		if ( null !== $status && ! MEDIA_TRASH ) {
			$this->markTestSkipped( 'Core only accepts AJAX attachment status changes with MEDIA_TRASH enabled.' );
		}

		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		$owner_id  = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $editor_id );

		$attachment_id = with_media_site(
			static function () use ( $owner_id ) {
				return self::factory()->attachment->create( [ 'post_author' => $owner_id ] );
			}
		);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
		add_action( 'wp_ajax_save-attachment', 'wp_ajax_save_attachment', 1 );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Save the test process state before simulating the request.
		$original_request = $_REQUEST;
		$_REQUEST         = [
			'id'      => $attachment_id,
			'nonce'   => wp_create_nonce( 'update-post_' . $attachment_id ),
			'changes' => [
				'parent' => 99999,
			],
		];

		if ( null !== $status ) {
			$_REQUEST['changes']['status'] = $status;
		}

		ob_start();
		try {
			do_action( 'wp_ajax_save-attachment' );
		} catch ( \WPDieException $exception ) {
			// wp_send_json() ends the AJAX request.
			$this->assertSame( '', $exception->getMessage() );
		} finally {
			$result = ob_get_clean();
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
			$_REQUEST = $original_request;
			remove_action( 'wp_ajax_save-attachment', 'wp_ajax_save_attachment', 1 );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		$this->assertSame( [ 'success' => true ], json_decode( $result, true ) );
		with_media_site(
			function () use ( $attachment_id ) {
				$this->assertSame( 0, (int) get_post( $attachment_id )->post_parent );
				$this->assertSame( 'inherit', get_post( $attachment_id )->post_status );
			}
		);
	}

	/**
	 * Supplies attachment statuses that remove the attachment from the library.
	 *
	 * @return array Test cases.
	 */
	public static function data_attachment_removal_statuses(): array {
		return [
			'trash'      => [ 'trash' ],
			'auto-draft' => [ 'auto-draft' ],
		];
	}

	/**
	 * Includes a parent-only AJAX save, which runs in both Trash configurations.
	 *
	 * @return array Proposed status changes.
	 */
	public static function data_ajax_attachment_changes(): array {
		return [ 'parent only' => [ null ] ] + self::data_attachment_removal_statuses();
	}

	/**
	 * The deletion policy can allow trashing while auto-draft updates stay blocked.
	 */
	public function test_trash_opt_in_only_allows_trash_status() {
		add_filter( 'network-media-library/allow_delete', '__return_true' );

		try {
			with_media_site(
				function () {
					$attachment_id = self::factory()->attachment->create();

					wp_update_post(
						[
							'ID'          => $attachment_id,
							'post_status' => 'auto-draft',
						]
					);
					$this->assertSame( 'inherit', get_post( $attachment_id )->post_status );

					$this->assertInstanceOf( \WP_Post::class, wp_trash_post( $attachment_id ) );
					$this->assertSame( 'trash', get_post( $attachment_id )->post_status );
					$this->assertSame( 'inherit', get_post_meta( $attachment_id, '_wp_trash_meta_status', true ) );
				}
			);
		} finally {
			remove_filter( 'network-media-library/allow_delete', '__return_true' );
		}
	}

	/**
	 * Early deletion guards supply the denial to other short-circuit callbacks.
	 */
	public function test_cross_site_deletion_guards_run_before_other_callbacks() {
		$results = [];
		$check   = static function ( $result ) use ( &$results ) {
			$results[] = $result;
			return $result;
		};
		add_filter( 'pre_delete_attachment', $check, 1 );
		add_filter( 'pre_trash_post', $check, 1 );

		try {
			with_media_site(
				function () {
					$attachment_id = self::factory()->attachment->create();

					$this->assertFalse( wp_delete_attachment( $attachment_id, true ) );
					$this->assertFalse( wp_trash_post( $attachment_id ) );
				}
			);
			$this->assertSame( [ false, false ], $results );
		} finally {
			remove_filter( 'pre_delete_attachment', $check, 1 );
			remove_filter( 'pre_trash_post', $check, 1 );
		}
	}

	/**
	 * A deletion policy may check a deletion capability without re-entering itself.
	 */
	public function test_delete_opt_in_fails_closed_on_reentry() {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $user_id );
		$calls = 0;
		$allow = static function ( $allowed, $attachment_id ) use ( &$calls ) {
			++$calls;
			// Bound recursion so a regression fails the assertion without hanging the test.
			return $calls > 1 || current_user_can( 'delete_post', $attachment_id );
		};
		add_filter( 'network-media-library/allow_delete', $allow, 10, 2 );

		try {
			with_media_site(
				function () use ( &$calls ) {
					$attachment_id = self::factory()->attachment->create();

					$this->assertFalse( current_user_can( 'delete_post', $attachment_id ) );
					$this->assertSame( 1, $calls );
				}
			);
		} finally {
			remove_filter( 'network-media-library/allow_delete', $allow );
		}
	}

	/**
	 * A deletion policy can exempt one attachment and still respects WordPress capabilities.
	 */
	public function test_delete_opt_in_uses_core_capabilities_on_content_site() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );

		with_media_site(
			function () use ( $author_id, $editor_id ) {
				$allowed_id = self::factory()->attachment->create( [ 'post_author' => $author_id ] );
				$blocked_id = self::factory()->attachment->create( [ 'post_author' => $author_id ] );
				$allow      = function ( $allowed, $post_id, $user_id, $origin_site_id ) use ( $allowed_id, $editor_id ) {
					$this->assertFalse( $allowed );

					return $post_id === $allowed_id && $user_id === $editor_id && $origin_site_id === $this->content_site_id;
				};

				add_filter( 'network-media-library/allow_delete', $allow, 10, 4 );
				try {
					$this->assertFalse( user_can( $editor_id, 'delete_post', $blocked_id ) );
					$this->assertTrue( user_can( $editor_id, 'delete_post', $allowed_id ) );
					$this->assertFalse( wp_delete_attachment( $blocked_id, true ) );
					$this->assertInstanceOf( \WP_Post::class, wp_delete_attachment( $allowed_id, true ) );
					$this->assertNull( get_post( $allowed_id ) );
				} finally {
					remove_filter( 'network-media-library/allow_delete', $allow, 10 );
				}
			}
		);
	}

	/**
	 * Leaving the cross-site restriction still requires the core deletion capabilities.
	 */
	public function test_delete_opt_in_does_not_grant_delete_others_posts() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$other_id  = self::factory()->user->create( [ 'role' => 'author' ] );
		add_filter( 'network-media-library/allow_delete', '__return_true' );

		try {
			with_media_site(
				function () use ( $author_id, $other_id ) {
					$own   = self::factory()->attachment->create( [ 'post_author' => $author_id ] );
					$other = self::factory()->attachment->create( [ 'post_author' => $other_id ] );

					$this->assertTrue( user_can( $author_id, 'delete_post', $own ) );
					$this->assertFalse( user_can( $author_id, 'delete_post', $other ) );
				}
			);
		} finally {
			remove_filter( 'network-media-library/allow_delete', '__return_true' );
		}
	}

	/**
	 * WordPress retains control of requests that originate on the media site.
	 */
	public function test_media_site_request_retains_core_permissions_and_deletion() {
		$author_id    = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$other_id     = self::factory()->user->create( [ 'role' => 'author' ] );
		$content_site = get_site();
		add_user_to_blog( $this->media_site_id, $author_id, 'author' );

		with_media_site(
			function () use ( $author_id, $other_id, $content_site ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a request bootstrapped on the media site.
				$GLOBALS['current_blog'] = get_site();
				try {
					$own   = self::factory()->attachment->create( [ 'post_author' => $author_id ] );
					$other = self::factory()->attachment->create( [ 'post_author' => $other_id ] );

					$this->assertTrue( user_can( $author_id, 'upload_files' ) );
					$this->assertTrue( user_can( $author_id, 'edit_post', $own ) );
					$this->assertFalse( user_can( $author_id, 'edit_post', $other ) );
					$this->assertTrue( user_can( $author_id, 'delete_post', $own ) );
					$this->assertInstanceOf( \WP_Post::class, wp_delete_attachment( $own, true ) );
					$this->assertNull( get_post( $own ) );
				} finally {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the simulated request origin.
					$GLOBALS['current_blog'] = $content_site;
				}
			}
		);
	}

	/**
	 * The media protection does not affect other post types on the media site.
	 */
	public function test_programmatic_deletion_of_regular_post_is_unchanged() {
		with_media_site(
			function () {
				$post_id = self::factory()->post->create();
				$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $post_id, true ) );
				$this->assertNull( get_post( $post_id ) );
			}
		);
	}
}
