<?php
/**
 * Regression tests from the blind codebase review.
 *
 * Covers the confirmed blocker, important, minor, and nit findings from blind-review-neon.md.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use Custom_Background;
use Custom_Image_Header;
use Spy_REST_Server;
use WP_REST_Request;
use WPDieException;
use function Network_Media_Library\get_cross_site_media_origin;
use function Network_Media_Library\is_local_rest_media_item;
use function Network_Media_Library\with_media_site;

require_once __DIR__ . '/class-rest-posts-controller-without-save-hook.php';

/**
 * Reproduction suite for blind review findings.
 *
 * phpcs:disable WordPress.Security.NonceVerification
 */
class Test_Blind_Review extends Multisite_Test_Case {

	/**
	 * Temporary upload files created during a test.
	 *
	 * @var string[]
	 */
	private $temp_files = [];

	/**
	 * Initializes a fresh REST server per test.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = new Spy_REST_Server();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );
	}

	/**
	 * Cleans up request superglobals, temp files, REST server, and ACF stores.
	 */
	public function tear_down() {
		$_POST    = [];
		$_GET     = [];
		$_REQUEST = [];
		$_FILES   = [];

		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->temp_files = [];

		$GLOBALS['wp_rest_server'] = null;

		if ( function_exists( 'acf_get_store' ) ) {
			acf_get_store( 'values' )->reset();
			acf_get_store( 'fields' )->reset();
			acf_get_store( 'field-groups' )->reset();
			acf_remove_local_field_group( 'group_nml_blind_review' );
			acf_reset_validation_errors();
		}

		parent::tear_down();
	}

	/**
	 * Creates an image attachment on the media site with optional fixed ID and parent.
	 *
	 * @param int    $import_id   Optional explicit ID.
	 * @param int    $post_parent Optional parent post ID on the media site.
	 * @param string $alt         Alt text.
	 * @param string $status      Post status.
	 * @return int Attachment ID.
	 */
	private function create_media_attachment(
		int $import_id = 0,
		int $post_parent = 0,
		string $alt = 'Shared media alt',
		string $status = 'inherit'
	): int {
		return with_media_site(
			function () use ( $import_id, $post_parent, $alt, $status ) {
				$args = [
					'post_parent'    => $post_parent,
					'post_mime_type' => 'image/jpeg',
					'post_status'    => $status,
					'file'           => 'canola.jpg',
					'post_title'     => 'Media title',
					'post_excerpt'   => 'Media caption',
				];
				if ( $import_id > 0 ) {
					$args['import_id'] = $import_id;
				}
				$id = self::factory()->attachment->create( $args );
				wp_update_attachment_metadata(
					$id,
					[
						'width'  => 640,
						'height' => 480,
						'file'   => 'canola.jpg',
						'sizes'  => [
							'thumbnail' => [
								'file'      => 'canola-150x150.jpg',
								'width'     => 150,
								'height'    => 150,
								'mime-type' => 'image/jpeg',
							],
							'medium'    => [
								'file'      => 'canola-300x225.jpg',
								'width'     => 300,
								'height'    => 225,
								'mime-type' => 'image/jpeg',
							],
						],
					]
				);

				if ( '' !== $alt ) {
					update_post_meta( $id, '_wp_attachment_image_alt', $alt );
				}

				return (int) $id;
			}
		);
	}

	/**
	 * Creates a local image attachment on the current content site.
	 *
	 * @param int    $import_id Explicit attachment ID.
	 * @param string $alt       Alt text.
	 * @param string $caption   Caption.
	 * @return int Attachment ID.
	 */
	private function create_local_attachment( int $import_id, string $alt = 'Local alt', string $caption = 'Local caption' ): int {
		$id = self::factory()->attachment->create(
			[
				'import_id'      => $import_id,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'file'           => 'local-image.jpg',
				'post_title'     => 'Local title',
				'post_excerpt'   => $caption,
			]
		);
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		wp_update_attachment_metadata(
			$id,
			[
				'width'  => 400,
				'height' => 300,
				'file'   => 'local-image.jpg',
				'sizes'  => [
					'thumbnail' => [
						'file'      => 'local-image-150x150.jpg',
						'width'     => 150,
						'height'    => 150,
						'mime-type' => 'image/jpeg',
					],
				],
			]
		);

		return (int) $id;
	}

	/**
	 * Runs a callback expecting wp_die() and captures output.
	 *
	 * @param callable $callback Callable invoking wp_die().
	 * @return string Captured output.
	 */
	private function run_catching_wp_die( callable $callback ): string {
		$die_handler = static function () {
			return static function ( $message = '' ) {
				throw new WPDieException( is_scalar( $message ) ? esc_html( (string) $message ) : '' );
			};
		};

		add_filter( 'wp_die_ajax_handler', $die_handler );
		add_filter( 'wp_die_handler', $die_handler );
		ob_start();
		try {
			$callback();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			remove_filter( 'wp_die_handler', $die_handler );
		}

		return $output;
	}

	/**
	 * Restores any leaked blog switches back to the test's content site.
	 */
	private function unwind_switches(): void {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
	}

	/**
	 * B1a: AJAX switch must be restored on wp_die / shutdown so shutdown callbacks run on the content site.
	 */
	public function test_ajax_switch_is_restored_after_wp_die_and_shutdown() {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$attachment_id  = $this->create_media_attachment( 2101 );
		$_REQUEST['id'] = $attachment_id;
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_get-attachment', 'wp_ajax_get_attachment', 1 );

		$blog_at_shutdown = null;
		$switched_at_end  = null;
		$capture          = static function () use ( &$blog_at_shutdown, &$switched_at_end ) {
			$blog_at_shutdown = get_current_blog_id();
			$switched_at_end  = ms_is_switched();
		};
		add_action( 'shutdown', $capture, 10 );

		$ob_flush_priority = has_action( 'shutdown', 'wp_ob_end_flush_all' );
		if ( false !== $ob_flush_priority ) {
			remove_action( 'shutdown', 'wp_ob_end_flush_all', $ob_flush_priority );
		}

		try {
			$this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_get-attachment' );
				}
			);
			// Simulate PHP shutdown hooks firing after wp_die() exits.
			do_action( 'shutdown' );

			$this->assertSame( $this->content_site_id, $blog_at_shutdown, 'Shutdown ran on the media site instead of the content site.' );
			$this->assertFalse( $switched_at_end, 'Blog switch stack remained dirty at shutdown.' );
		} finally {
			if ( false !== $ob_flush_priority ) {
				add_action( 'shutdown', 'wp_ob_end_flush_all', $ob_flush_priority );
			}
			remove_action( 'shutdown', $capture, 10 );
			remove_action( 'wp_ajax_get-attachment', 'wp_ajax_get_attachment', 1 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$this->unwind_switches();
		}
	}

	/**
	 * B1b: On the media site itself, switch_to_media_site() must not mark ms_is_switched() true or fire switch_blog.
	 */
	public function test_ajax_switch_does_not_mark_media_site_as_switched() {
		$this->set_request_site( get_site( $this->media_site_id ) );
		$switch_count = 0;
		$counter      = static function () use ( &$switch_count ) {
			++$switch_count;
		};
		add_action( 'switch_blog', $counter );

		try {
			do_action( 'wp_ajax_query-attachments' );
			$this->assertFalse( ms_is_switched(), 'Media site should not be marked as switched.' );
			$this->assertSame( 0, $switch_count, 'switch_blog should not fire on the media site.' );
		} finally {
			remove_action( 'switch_blog', $counter );
			$this->unwind_switches();
			$this->set_request_site( get_site( $this->content_site_id ) );
		}
	}

	/**
	 * B2a: Legacy local attachment saved via wp_ajax_save-attachment must not overwrite a colliding media-site attachment.
	 */
	public function test_legacy_local_attachment_ajax_save_does_not_overwrite_media_site() {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$colliding_id = 2201;
		$this->create_media_attachment( $colliding_id, 0, 'Original media alt' );
		$this->create_local_attachment( $colliding_id, 'Original local alt', 'Original local caption' );

		$mark_local = static function ( bool $is_media, int $id ) use ( $colliding_id ): bool {
			return $id === $colliding_id ? false : $is_media;
		};
		add_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10, 2 );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$_REQUEST['id']      = (string) $colliding_id;
		$_POST['id']         = (string) $colliding_id;
		$_REQUEST['nonce']   = wp_create_nonce( 'update-post_' . $colliding_id );
		$_POST['nonce']      = $_REQUEST['nonce'];
		$_REQUEST['changes'] = [ 'caption' => 'Updated local caption' ];
		$_POST['changes']    = $_REQUEST['changes'];

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_save-attachment', 'wp_ajax_save_attachment', 1 );

		try {
			$this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_save-attachment' );
				}
			);
		} finally {
			remove_action( 'wp_ajax_save-attachment', 'wp_ajax_save_attachment', 1 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$this->unwind_switches();
			remove_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10 );
		}

		$media_caption = with_media_site(
			static function () use ( $colliding_id ) {
				return get_post_field( 'post_excerpt', $colliding_id );
			}
		);
		$local_caption = get_post_field( 'post_excerpt', $colliding_id );

		$this->assertSame( 'Media caption', $media_caption, 'Media-site attachment was overwritten by local attachment AJAX save.' );
		$this->assertSame( 'Updated local caption', $local_caption, 'Local attachment was not updated.' );
	}

	/**
	 * B2b: REST sub-routes (/edit, /post-process, /sideload, /finalize) for a legacy local attachment must stay local.
	 */
	public function test_legacy_local_attachment_rest_subroutes_stay_on_content_site() {
		$colliding_id = 2202;
		$mark_local   = static function ( bool $is_media, int $id ) use ( $colliding_id ): bool {
			return $id === $colliding_id ? false : $is_media;
		};
		add_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10, 2 );

		try {
			foreach ( [ 'edit', 'post-process', 'sideload', 'finalize' ] as $subroute ) {
				$request = new WP_REST_Request( 'POST', "/wp/v2/media/{$colliding_id}/{$subroute}" );
				$this->assertTrue(
					is_local_rest_media_item( $request ),
					"is_local_rest_media_item() returned false for /wp/v2/media/{$colliding_id}/{$subroute}."
				);
			}
		} finally {
			remove_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10 );
		}
	}

	/**
	 * B3a: wp_ajax_send-attachment-to-editor must not attach a shared attachment to a colliding private media-site post.
	 */
	public function test_send_attachment_to_editor_does_not_attach_shared_media_to_colliding_private_post() {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$private_parent_id = with_media_site(
			function () {
				return self::factory()->post->create(
					[
						'import_id'   => 2301,
						'post_status' => 'private',
						'post_title'  => 'Private media-site post',
					]
				);
			}
		);
		$attachment_id     = $this->create_media_attachment( 2302, 0 );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$nonce               = wp_create_nonce( 'media-send-to-editor' );
		$_REQUEST['nonce']   = $nonce;
		$_POST['nonce']      = $nonce;
		$_POST['post_id']    = (string) $private_parent_id;
		$_REQUEST['post_id'] = (string) $private_parent_id;
		$_POST['attachment'] = [
			'id'         => (string) $attachment_id,
			'url'        => '',
			'align'      => 'none',
			'image-size' => 'medium',
			'image_alt'  => 'Alt',
		];

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_send-attachment-to-editor', 'wp_ajax_send_attachment_to_editor', 1 );

		try {
			$this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_send-attachment-to-editor' );
				}
			);
		} finally {
			remove_action( 'wp_ajax_send-attachment-to-editor', 'wp_ajax_send_attachment_to_editor', 1 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$this->unwind_switches();
		}

		$parent_after = with_media_site(
			static function () use ( $attachment_id ) {
				return (int) get_post_field( 'post_parent', $attachment_id );
			}
		);
		$status_after = with_media_site(
			static function () use ( $attachment_id ) {
				return get_post_status( $attachment_id );
			}
		);

		$this->assertSame( 0, $parent_after, 'Shared attachment was attached to a colliding media-site post.' );
		$this->assertSame( 'publish', $status_after, 'Shared attachment inherited private status across the network.' );
	}

	/**
	 * B3b: wp_ajax_upload-attachment must not attach uploads via post_data[parent_id].
	 */
	public function test_upload_attachment_ajax_does_not_attach_via_post_data_parent_id() {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$private_parent_id = with_media_site(
			function () {
				return self::factory()->post->create(
					[
						'import_id'   => 2310,
						'post_status' => 'private',
					]
				);
			}
		);

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$tmp = wp_tempnam( 'nml-upload.jpg' );
		copy( DIR_TESTDATA . '/images/canola.jpg', $tmp );
		$this->temp_files[] = $tmp;

		$_FILES['async-upload']  = [
			'name'     => 'nml-parent-bypass.jpg',
			'type'     => 'image/jpeg',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		];
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'media-form' );
		$_REQUEST['post_data']   = [
			'post_type' => 'attachment',
			'parent_id' => $private_parent_id,
		];

		$allow_non_http_upload = static function ( array $overrides ): array {
			$overrides['upload_error_handler'] = static function ( array &$file, string $message ) {
				if ( __( 'Specified file failed upload test.' ) === $message ) {
					return wp_handle_sideload( $file, [ 'test_form' => false ] );
				}
				return wp_handle_upload_error( $file, $message );
			};
			return $overrides;
		};
		add_filter( 'wp_handle_upload_overrides', $allow_non_http_upload );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_upload-attachment', 'wp_ajax_upload_attachment', 1 );

		$output = '';
		try {
			$output = $this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_upload-attachment' );
				}
			);
		} finally {
			remove_action( 'wp_ajax_upload-attachment', 'wp_ajax_upload_attachment', 1 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_handle_upload_overrides', $allow_non_http_upload );
			$this->unwind_switches();
		}

		$decoded = json_decode( $output, true );
		$this->assertIsArray( $decoded );
		$this->assertTrue( $decoded['success'] ?? false, 'Upload failed: ' . $output );

		$created_id   = (int) $decoded['data']['id'];
		$parent_after = with_media_site(
			static function () use ( $created_id ) {
				return (int) get_post_field( 'post_parent', $created_id );
			}
		);

		$this->assertSame( 0, $parent_after, 'Uploaded attachment was attached to arbitrary media-site post via post_data[parent_id].' );
	}

	/**
	 * B4: A media-site-only Editor must not read an inherited attachment of a private media-site post via a content site's REST API.
	 */
	public function test_media_site_only_editor_cannot_read_private_parent_attachment_via_content_site_rest() {
		$private_parent_id = with_media_site(
			function () {
				return self::factory()->post->create(
					[
						'post_status' => 'private',
						'post_title'  => 'Secret media post',
					]
				);
			}
		);
		$attachment_id     = $this->create_media_attachment( 2401, $private_parent_id, 'Secret alt', 'inherit' );

		// User is Editor on the media site ONLY (not a member of the content site).
		$user_id = self::factory()->user->create();
		remove_user_from_blog( $user_id, $this->content_site_id );
		add_user_to_blog( $this->media_site_id, $user_id, 'editor' );
		wp_set_current_user( $user_id );

		$request  = new WP_REST_Request( 'GET', '/wp/v2/media/' . $attachment_id );
		$response = rest_do_request( $request );

		$this->assertContains(
			$response->get_status(),
			[ 401, 403 ],
			'Media-site-only Editor was able to read private-parent attachment through the content site REST API.'
		);
	}

	/**
	 * B5: SCF basic uploader (ACF_Media::save_files) must store uploaded files on the media site, not the content site.
	 */
	public function test_scf_basic_uploader_uploads_to_media_site() {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing.' );
		}

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$post_id = self::factory()->post->create();

		acf_add_local_field_group(
			[
				'key'      => 'group_nml_blind_review',
				'title'    => 'Basic upload test',
				'fields'   => [
					[
						'key'           => 'field_nml_basic_img',
						'label'         => 'Basic Image',
						'name'          => 'basic_image',
						'type'          => 'image',
						'uploader'      => 'basic',
						'return_format' => 'id',
					],
				],
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						],
					],
				],
			]
		);

		$tmp = wp_tempnam( 'nml-scf-basic.jpg' );
		copy( DIR_TESTDATA . '/images/canola.jpg', $tmp );
		$this->temp_files[] = $tmp;

		acf_set_form_data( 'post_id', $post_id );
		$file_nonce      = wp_create_nonce( acf_get_file_uploader_nonce_action( (string) $post_id, 'field_nml_basic_img' ) );
		$_POST['acf']    = [
			'field_nml_basic_img'            => '',
			'field_nml_basic_img_file_nonce' => $file_nonce,
		];
		$_REQUEST['acf'] = $_POST['acf'];
		$_FILES['acf']   = [
			'name'     => [ 'field_nml_basic_img' => 'scf-basic.jpg' ],
			'type'     => [ 'field_nml_basic_img' => 'image/jpeg' ],
			'tmp_name' => [ 'field_nml_basic_img' => $tmp ],
			'error'    => [ 'field_nml_basic_img' => UPLOAD_ERR_OK ],
			'size'     => [ 'field_nml_basic_img' => filesize( $tmp ) ],
		];

		$allow_sideload = static function ( array $overrides ): array {
			$overrides['upload_error_handler'] = static function ( array &$file, string $message ) {
				if ( __( 'Specified file failed upload test.' ) === $message ) {
					return wp_handle_sideload( $file, [ 'test_form' => false ] );
				}
				return wp_handle_upload_error( $file, $message );
			};
			return $overrides;
		};
		add_filter( 'wp_handle_upload_overrides', $allow_sideload );

		try {
			do_action( 'acf/save_post', $post_id );
		} finally {
			acf_set_form_data( 'post_id', 0 );
			remove_filter( 'wp_handle_upload_overrides', $allow_sideload );
		}

		$uploaded_id = (int) ( $_POST['acf']['field_nml_basic_img'] ?? 0 );
		$this->assertGreaterThan( 0, $uploaded_id, 'SCF basic uploader did not create an attachment.' );

		$exists_on_content = 'attachment' === get_post_type( $uploaded_id );
		$exists_on_media   = with_media_site(
			static function () use ( $uploaded_id ) {
				return 'attachment' === get_post_type( $uploaded_id );
			}
		);

		$this->assertFalse( $exists_on_content, 'SCF basic uploader wrote the attachment to the content site.' );
		$this->assertTrue( $exists_on_media, 'SCF basic uploader did not write the attachment to the media site.' );
	}

	/**
	 * B6: custom-header-add and custom-background-add must not write attachment post meta onto unrelated local posts.
	 */
	public function test_custom_header_and_background_ajax_do_not_write_meta_to_local_post() {
		require_once ABSPATH . 'wp-admin/includes/class-custom-image-header.php';
		require_once ABSPATH . 'wp-admin/includes/class-custom-background.php';

		$colliding_id = 2601;
		$this->create_media_attachment( $colliding_id );
		self::factory()->post->create(
			[
				'import_id'  => $colliding_id,
				'post_type'  => 'post',
				'post_title' => 'Unrelated local post',
			]
		);

		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );

		$header     = new Custom_Image_Header( '__return_null' );
		$background = new Custom_Background( '__return_null' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_custom-header-add', [ $header, 'ajax_header_add' ], 1 );
		add_action( 'wp_ajax_custom-background-add', [ $background, 'ajax_background_add' ], 1 );

		try {
			$_POST['attachment_id'] = (string) $colliding_id;
			$_REQUEST['nonce']      = wp_create_nonce( 'header-add' );
			$_POST['nonce']         = $_REQUEST['nonce'];
			$this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_custom-header-add' );
				}
			);

			$_REQUEST['nonce'] = wp_create_nonce( 'background-add' );
			$_POST['nonce']    = $_REQUEST['nonce'];
			$this->run_catching_wp_die(
				static function () {
					do_action( 'wp_ajax_custom-background-add' );
				}
			);
		} finally {
			remove_action( 'wp_ajax_custom-header-add', [ $header, 'ajax_header_add' ], 1 );
			remove_action( 'wp_ajax_custom-background-add', [ $background, 'ajax_background_add' ], 1 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$this->unwind_switches();
		}

		$this->assertSame( '', get_post_meta( $colliding_id, '_wp_attachment_is_custom_header', true ), 'custom-header-add wrote meta onto an unrelated local content-site post.' );
		$this->assertSame( '', get_post_meta( $colliding_id, '_wp_attachment_is_custom_background', true ), 'custom-background-add wrote meta onto an unrelated local content-site post.' );
	}

	/**
	 * I1: prevent_attaching() must preserve $_REQUEST['post_id'] on the media site itself.
	 */
	public function test_prevent_attaching_preserves_post_id_on_media_site() {
		$this->set_request_site( get_site( $this->media_site_id ) );
		$_REQUEST['post_id'] = 123;

		try {
			do_action( 'load-async-upload.php' );
			$this->assertSame( 123, $_REQUEST['post_id'] ?? null, 'prevent_attaching() stripped post_id on the media site itself.' );
		} finally {
			$this->unwind_switches();
			$this->set_request_site( get_site( $this->content_site_id ) );
		}
	}

	/**
	 * I2: core/media-text with useFeaturedImage must output the media-site attachment alt text.
	 */
	public function test_media_text_block_featured_image_uses_media_site_alt() {
		$thumb_id = $this->create_media_attachment( 2801, 0, 'Shared media-text alt' );
		// Also create a colliding local post with different alt meta.
		self::factory()->post->create( [ 'import_id' => 2801 ] );
		update_post_meta( 2801, '_wp_attachment_image_alt', 'Wrong local alt' );

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$markup = '<!-- wp:media-text {"mediaType":"image","useFeaturedImage":true} -->'
			. '<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img class="wp-block-media-text__featured_image"/></figure>'
			. '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph --></div></div>'
			. '<!-- /wp:media-text -->';

		try {
			$rendered = do_blocks( $markup );
		} finally {
			wp_reset_postdata();
		}

		$this->assertStringContainsString( 'alt="Shared media-text alt"', $rendered, 'core/media-text did not render the media-site alt text.' );
	}

	/**
	 * I3: core/cover with useFeaturedImage and hasParallax must output role="img" aria-label from the media site.
	 */
	public function test_cover_block_parallax_featured_image_uses_media_site_aria_label() {
		$thumb_id = $this->create_media_attachment( 2901, 0, 'Shared cover alt' );
		$post_id  = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );

		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$markup = '<!-- wp:cover {"useFeaturedImage":true,"hasParallax":true} -->'
			. '<div class="wp-block-cover has-parallax"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span>'
			. '<div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Cover</p><!-- /wp:paragraph --></div></div>'
			. '<!-- /wp:cover -->';

		try {
			$rendered = do_blocks( $markup );
		} finally {
			wp_reset_postdata();
		}

		$this->assertStringContainsString( 'aria-label="Shared cover alt"', $rendered, 'core/cover parallax did not output the media-site aria-label.' );
	}

	/**
	 * I4: DB-stored content-site SCF Gallery field group must remain resolvable during gallery ajax_get_attachment after switch.
	 */
	public function test_scf_db_gallery_field_ajax_get_attachment_works() {
		if ( ! function_exists( 'acf_update_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing.' );
		}

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$group = acf_update_field_group(
			[
				'key'      => 'group_nml_db_gallery',
				'title'    => 'DB Gallery Group',
				'active'   => true,
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						],
					],
				],
			]
		);
		$field = acf_update_field(
			[
				'key'    => 'field_nml_db_gallery',
				'label'  => 'DB Gallery',
				'name'   => 'db_gallery',
				'type'   => 'gallery',
				'parent' => $group['ID'],
			]
		);

		$attachment_id = $this->create_media_attachment( 3001 );
		$nonce         = wp_create_nonce( 'acf_field_gallery_' . $field['key'] );
		$_REQUEST      = [
			'nonce'     => $nonce,
			'field_key' => $field['key'],
			'id'        => $attachment_id,
		];
		$_POST         = $_REQUEST;

		$field_after_verify = null;
		$simulate_action    = static function () use ( $nonce, $field, &$field_after_verify ) {
			if ( acf_verify_ajax( $nonce, $field['key'], true, 'gallery' ) ) {
				// Mirrors acf_field_gallery::ajax_get_attachment() line 115.
				$field_after_verify = acf_get_field( $field['key'] );
			}
		};

		$gallery_field_type = acf_get_field_type( 'gallery' );
		$had_native         = has_action( 'wp_ajax_acf/fields/gallery/get_attachment', [ $gallery_field_type, 'ajax_get_attachment' ] );
		if ( false !== $had_native ) {
			remove_action( 'wp_ajax_acf/fields/gallery/get_attachment', [ $gallery_field_type, 'ajax_get_attachment' ], $had_native );
		}

		add_action( 'wp_ajax_acf/fields/gallery/get_attachment', $simulate_action, 5 );
		try {
			do_action( 'wp_ajax_acf/fields/gallery/get_attachment' );
		} finally {
			remove_action( 'wp_ajax_acf/fields/gallery/get_attachment', $simulate_action, 5 );
			if ( false !== $had_native ) {
				add_action( 'wp_ajax_acf/fields/gallery/get_attachment', [ $gallery_field_type, 'ajax_get_attachment' ], $had_native );
			}
			$this->unwind_switches();
		}

		$this->assertIsArray( $field_after_verify, 'acf_get_field() returned false after acf_switch_gallery_ajax() switched to the media site.' );
	}

	/**
	 * I5: DB-stored content-site SCF Image field must validate modal queries without PHP warnings and validate uploads.
	 */
	public function test_scf_db_image_field_modal_validation_and_upload_prefilter_work() {
		if ( ! function_exists( 'acf_update_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing.' );
		}

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$group = acf_update_field_group(
			[
				'key'      => 'group_nml_db_image',
				'title'    => 'DB Image Group',
				'active'   => true,
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						],
					],
				],
			]
		);
		$field = acf_update_field(
			[
				'key'        => 'field_nml_db_image',
				'label'      => 'PNG Only Image',
				'name'       => 'png_only_image',
				'type'       => 'image',
				'mime_types' => 'png',
				'min_width'  => 1000,
				'parent'     => $group['ID'],
			]
		);

		$attachment_id            = $this->create_media_attachment( 3101 );
		$_REQUEST['_acfuploader'] = $field['key'];
		$_POST['_acfuploader']    = $field['key'];

		$warnings = [];
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				$warnings[] = $errstr;
				return true;
			},
			E_WARNING | E_NOTICE
		);

		$prepared       = null;
		$filtered_file  = null;
		$media_instance = acf_get_instance( 'ACF_Media' );
		try {
			// Fires SCF's priority -1 handler on content site, then NML's priority 0 switch to media site.
			do_action( 'wp_ajax_query-attachments' );
			$prepared      = wp_prepare_attachment_for_js( $attachment_id );
			$filtered_file = $media_instance->handle_upload_prefilter(
				[
					'name'     => 'small.jpg',
					'type'     => 'image/jpeg',
					'tmp_name' => DIR_TESTDATA . '/images/canola.jpg',
					'error'    => 0,
					'size'     => filesize( DIR_TESTDATA . '/images/canola.jpg' ),
				]
			);
		} finally {
			restore_error_handler();
			remove_filter( 'wp_prepare_attachment_for_js', [ $media_instance, 'wp_prepare_attachment_for_js' ], 10 );
			$this->unwind_switches();
		}

		$this->assertSame( [], $warnings, 'PHP warnings emitted when preparing attachment for DB-stored SCF field: ' . implode( '; ', $warnings ) );
		$this->assertNotEmpty( $prepared['acf_errors'], 'SCF modal validation failed to flag JPEG image on PNG-only field.' );
		$this->assertNotEmpty( $filtered_file['error'], 'SCF upload prefilter bypassed mime_types validation on switched media site.' );
	}

	/**
	 * I6: get_cross_site_media_origin() must reflect the site switched from, not $GLOBALS['current_blog']->blog_id.
	 */
	public function test_cross_site_media_origin_uses_previous_switched_site_not_global_current_blog() {
		$site_b        = self::factory()->blog->create();
		$attachment_id = $this->create_media_attachment( 3201 );

		// User is Editor on content site A (request origin), Subscriber only on site B.
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		add_user_to_blog( $site_b, $user_id, 'subscriber' );
		wp_set_current_user( $user_id );

		switch_to_blog( $site_b );
		try {
			$result = with_media_site(
				static function () use ( $attachment_id ) {
					return [
						'origin'   => get_cross_site_media_origin(),
						'can_edit' => current_user_can( 'edit_post', $attachment_id ),
					];
				}
			);
		} finally {
			restore_current_blog();
		}

		$this->assertSame( $site_b, $result['origin'], 'Origin returned Site A instead of switched Site B.' );
		$this->assertFalse( $result['can_edit'], 'Subscriber on Site B inherited Editor edit_post capability from Site A.' );
	}

	/**
	 * I7: A media-site request that switches to a content site must still resolve that content site's shared featured image.
	 */
	public function test_media_site_request_switched_to_content_site_renders_shared_thumbnail() {
		$thumb_id = $this->create_media_attachment( 3301, 0, 'Cross-site thumb alt' );
		$post_id  = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );

		$this->set_request_site( get_site( $this->media_site_id ) );
		try {
			switch_to_blog( $this->content_site_id );
			try {
				$html = get_the_post_thumbnail( $post_id, 'thumbnail' );
				$src  = wp_get_attachment_image_src( $thumb_id, 'full' );
			} finally {
				restore_current_blog();
			}
		} finally {
			$this->set_request_site( get_site( $this->content_site_id ) );
		}

		$this->assertIsArray( $src, 'wp_get_attachment_image_src() failed when switched from media site to content site.' );
		$this->assertStringContainsString( 'alt="Cross-site thumb alt"', $html, 'get_the_post_thumbnail() returned empty HTML when switched from media site to content site.' );
	}

	/**
	 * I8: Blocked cross-site trash via wp_update_post() must not append __trashed to post_name or leave _wp_desired_post_slug.
	 */
	public function test_blocked_trash_update_does_not_append_trashed_slug_suffix() {
		$attachment_id = with_media_site(
			function () {
				return self::factory()->attachment->create(
					[
						'post_name'      => 'hero-photo',
						'post_title'     => 'Hero photo',
						'post_mime_type' => 'image/jpeg',
						'post_status'    => 'inherit',
						'file'           => 'canola.jpg',
					]
				);
			}
		);

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$after = with_media_site(
			static function () use ( $attachment_id ) {
				wp_update_post(
					[
						'ID'          => $attachment_id,
						'post_status' => 'trash',
					]
				);
				$post = get_post( $attachment_id );
				return [
					'status'  => $post->post_status,
					'slug'    => $post->post_name,
					'desired' => get_post_meta( $attachment_id, '_wp_desired_post_slug', true ),
				];
			}
		);

		$this->assertSame( 'inherit', $after['status'] );
		$this->assertSame( 'hero-photo', $after['slug'], 'Blocked trash update left __trashed suffix on post_name.' );
		$this->assertSame( '', $after['desired'], 'Blocked trash update left _wp_desired_post_slug postmeta.' );
	}

	/**
	 * I9: Classic editor featured image must be saved before publish_post / save_post_post hooks fire.
	 */
	public function test_classic_editor_thumbnail_available_during_publish_post() {
		add_theme_support( 'post-thumbnails' );
		$thumb_id = $this->create_media_attachment( 3501 );

		$seen_in_publish_post = null;
		$hook                 = static function ( int $post_id ) use ( &$seen_in_publish_post ) {
			$seen_in_publish_post = (int) get_post_thumbnail_id( $post_id );
		};
		add_action( 'publish_post', $hook );

		try {
			wp_insert_post(
				[
					'post_title'    => 'Breaking news',
					'post_status'   => 'publish',
					'post_type'     => 'post',
					'_thumbnail_id' => $thumb_id,
				]
			);
		} finally {
			remove_action( 'publish_post', $hook );
		}

		$this->assertSame( $thumb_id, $seen_in_publish_post, 'Shared featured image was missing during publish_post.' );
	}

	/**
	 * I10a: REST post collections should batch featured-media link lookups instead of switching once per post.
	 */
	public function test_rest_post_collection_batches_featured_media_link_queries() {
		$count = 5;
		for ( $i = 0; $i < $count; $i++ ) {
			$thumb_id = $this->create_media_attachment( 3600 + $i );
			$post_id  = self::factory()->post->create( [ 'post_status' => 'publish' ] );
			update_post_meta( $post_id, '_thumbnail_id', $thumb_id );
		}

		wp_cache_flush();

		$media_switches = 0;
		$media_site_id  = $this->media_site_id;
		$counter        = static function ( $new_blog_id ) use ( &$media_switches, $media_site_id ) {
			if ( (int) $new_blog_id === $media_site_id ) {
				++$media_switches;
			}
		};
		add_action( 'switch_blog', $counter );

		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		} finally {
			remove_action( 'switch_blog', $counter );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertLessThan( $count, $media_switches, "GET /wp/v2/posts performed {$media_switches} media-site switches for {$count} posts (N+1)." );
	}

	/**
	 * I10b: Lightbox core/image blocks during do_blocks() (priority 9) should have media caches primed before running.
	 */
	public function test_lightbox_images_are_primed_before_do_blocks() {
		$blocks = '';
		$ids    = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$id      = $this->create_media_attachment( 3650 + $i );
			$ids[]   = $id;
			$blocks .= sprintf(
				'<!-- wp:image {"id":%1$d,"sizeSlug":"large","lightbox":{"enabled":true}} -->'
				. '<figure class="wp-block-image size-large"><img src="http://example.org/canola.jpg" alt="" class="wp-image-%1$d"/></figure>'
				. '<!-- /wp:image -->',
				$id
			);
		}

		wp_cache_flush();

		$media_table_prefix = with_media_site(
			static function () {
				global $wpdb;
				return $wpdb->prefix;
			}
		);

		$queries_before = 0;
		$media_queries  = 0;
		$log_query      = static function ( string $sql ) use ( &$media_queries, $media_table_prefix ): string {
			if ( false !== strpos( $sql, $media_table_prefix . 'posts' ) ) {
				++$media_queries;
			}
			return $sql;
		};
		add_filter( 'query', $log_query );

		try {
			apply_filters( 'the_content', $blocks );
		} finally {
			remove_filter( 'query', $log_query );
			unset( $queries_before, $ids );
		}

		// With batch priming before do_blocks(), all 5 posts load in 1 SELECT instead of 5 separate SELECTs.
		$this->assertLessThanOrEqual( 2, $media_queries, "Expected batched media posts SELECT before lightbox rendering, got {$media_queries}." );
	}

	/**
	 * M2: filter_wp_get_attachment_image_src() at PHP_INT_MAX must run after priority > 999 callbacks so the media-site result wins without re-mutating on the content site.
	 */
	public function test_wp_get_attachment_image_src_does_not_double_run_high_priority_callbacks() {
		$thumb_id = $this->create_media_attachment( 3701 );
		$calls    = [];
		$cb       = static function ( $image ) use ( &$calls ) {
			$calls[] = get_current_blog_id();
			if ( is_array( $image ) ) {
				$image[0] .= '#seen-' . get_current_blog_id();
			}
			return $image;
		};
		add_filter( 'wp_get_attachment_image_src', $cb, 1000 );

		try {
			$src = wp_get_attachment_image_src( $thumb_id, 'full' );
		} finally {
			remove_filter( 'wp_get_attachment_image_src', $cb, 1000 );
		}

		$this->assertSame( [ $this->content_site_id, $this->media_site_id ], $calls, 'Priority 1000 callback ran on the content site after the media-site pass.' );
		$this->assertStringEndsWith( '#seen-' . $this->media_site_id, $src[0] );
		$this->assertStringNotContainsString( '#seen-' . $this->content_site_id, $src[0], 'Returned URL kept a content-site mutation.' );
	}

	/**
	 * M3: wp_prepare_attachment_for_js() on a content site must preserve delete nonce and editLink for local attachments.
	 */
	public function test_prepare_attachment_for_js_keeps_delete_nonce_and_edit_link_for_local_attachment() {
		$local_id   = $this->create_local_attachment( 3801 );
		$mark_local = static function ( bool $is_media, int $id ) use ( $local_id ): bool {
			return $id === $local_id ? false : $is_media;
		};
		add_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10, 2 );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		try {
			$prepared = wp_prepare_attachment_for_js( $local_id );
		} finally {
			remove_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10 );
		}

		$this->assertArrayHasKey( 'delete', $prepared['nonces'], 'delete nonce was stripped from a local attachment.' );
		$this->assertNotEmpty( $prepared['editLink'] ?? '', 'editLink was stripped from a local attachment.' );
	}

	/**
	 * M4: filter_rest_attachment_links() must not leave https://api.w.org/term embeddable (leaks colliding content-site post terms under plain permalinks).
	 */
	public function test_rest_attachment_term_link_is_not_embeddable_on_content_site() {
		register_taxonomy(
			'nml_media_tag',
			[ 'attachment', 'post' ],
			[
				'public'       => true,
				'show_in_rest' => true,
				'rest_base'    => 'nml_media_tags',
			]
		);
		$GLOBALS['wp_rest_server'] = new Spy_REST_Server();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );

		$colliding_id = 3901;
		$this->create_media_attachment( $colliding_id );
		$local_post_id = self::factory()->post->create(
			[
				'import_id'   => $colliding_id,
				'post_status' => 'publish',
			]
		);
		wp_set_object_terms( $local_post_id, 'wrong-local-term', 'nml_media_tag' );

		update_option( 'permalink_structure', '' );

		try {
			$request = new WP_REST_Request( 'GET', '/wp/v2/media/' . $colliding_id );
			$request->set_param( '_embed', 1 );
			$response = rest_do_request( $request );
			$links    = $response->get_links();
			$data     = rest_get_server()->response_to_data( $response, true );
		} finally {
			unregister_taxonomy( 'nml_media_tag' );
		}

		$term_links = $links['https://api.w.org/term'] ?? [];
		$this->assertNotEmpty( $term_links );
		$this->assertEmpty( $term_links[0]['attributes']['embeddable'] ?? false, 'https://api.w.org/term remained embeddable on content-site media response.' );
		$embedded_terms = wp_list_pluck( $data['_embedded']['wp:term'][0] ?? [], 'slug' );
		$this->assertNotContains( 'wrong-local-term', $embedded_terms, 'Embedded media terms leaked a colliding content-site post term.' );
	}

	/**
	 * M5a: Mixed [gallery] shortcode must not pull in an unrelated colliding media-site attachment for a local ID.
	 */
	public function test_mixed_gallery_shortcode_does_not_render_colliding_media_site_attachment() {
		$shared_id    = $this->create_media_attachment( 4001, 0, 'Shared gallery alt' );
		$colliding_id = 4002;
		$this->create_media_attachment( $colliding_id, 0, 'WRONG COLLIDING MEDIA ALT' );
		$this->create_local_attachment( $colliding_id, 'Local gallery alt' );

		$mark_local = static function ( bool $is_media, int $id ) use ( $colliding_id ): bool {
			return $id === $colliding_id ? false : $is_media;
		};
		add_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10, 2 );

		try {
			$html = gallery_shortcode( [ 'ids' => "{$shared_id},{$colliding_id}" ] );
		} finally {
			remove_filter( 'network-media-library/is_media_site_attachment', $mark_local, 10 );
		}

		$this->assertStringNotContainsString( 'WRONG COLLIDING MEDIA ALT', $html, 'Mixed gallery rendered an unrelated colliding media-site attachment.' );
	}

	/**
	 * M5b: Empty shared [gallery] shortcode returns single space ' ', breaking empty() checks such as wp_ajax_parse_media_shortcode().
	 */
	public function test_empty_shared_gallery_shortcode_returns_empty_string() {
		$html = gallery_shortcode( [ 'ids' => '999999' ] );
		$this->assertSame( '', $html, 'Empty shared gallery returned non-empty whitespace string.' );
	}

	/**
	 * M6: featured_media = 0 should not be intercepted and turned into 500 rest_featured_media_not_saved on custom controllers.
	 */
	public function test_rest_featured_media_zero_not_broken_on_custom_controller() {
		register_post_type(
			'nml_custom_cpt',
			[
				'public'                => true,
				'show_in_rest'          => true,
				'supports'              => [ 'title', 'thumbnail' ],
				'rest_controller_class' => REST_Posts_Controller_Without_Save_Hook::class,
			]
		);
		$GLOBALS['wp_rest_server'] = new Spy_REST_Server();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$post_id = self::factory()->post->create(
			[
				'post_type'   => 'nml_custom_cpt',
				'post_status' => 'publish',
				'post_title'  => 'Custom CPT',
			]
		);

		try {
			$request = new WP_REST_Request( 'POST', '/wp/v2/nml_custom_cpt/' . $post_id );
			$request->set_param( 'title', 'Updated title' );
			$request->set_param( 'featured_media', 0 );
			$response = rest_do_request( $request );
		} finally {
			unregister_post_type( 'nml_custom_cpt' );
		}

		$this->assertSame( 200, $response->get_status(), 'featured_media=0 failed with 500 on custom controller.' );
	}

	/**
	 * B4b: SCF REST (?acf_format=standard) must not expose a private-parent shared attachment to a media-site-only Editor.
	 */
	public function test_scf_rest_does_not_expose_private_parent_attachment_to_media_site_only_editor() {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing.' );
		}

		$private_parent_id = with_media_site(
			function () {
				return self::factory()->post->create(
					[
						'post_status' => 'private',
						'post_title'  => 'Secret media post',
					]
				);
			}
		);
		$attachment_id     = $this->create_media_attachment( 2402, $private_parent_id, 'Secret SCF alt', 'inherit' );

		acf_add_local_field_group(
			[
				'key'          => 'group_nml_blind_review',
				'title'        => 'REST private image test',
				'show_in_rest' => true,
				'fields'       => [
					[
						'key'           => 'field_nml_secret_img',
						'label'         => 'Secret Image',
						'name'          => 'secret_image',
						'type'          => 'image',
						'return_format' => 'array',
					],
				],
				'location'     => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						],
					],
				],
			]
		);

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_field( 'field_nml_secret_img', $attachment_id, $post_id );

		$user_id = self::factory()->user->create();
		remove_user_from_blog( $user_id, $this->content_site_id );
		add_user_to_blog( $this->media_site_id, $user_id, 'editor' );
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'acf_format', 'standard' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse(
			is_array( $data['acf']['secret_image'] ?? null ),
			'SCF REST expanded private-parent media-site attachment for a media-site-only Editor.'
		);
	}

	/**
	 * I9b: Classic editor Post_Thumbnail_Saver should accept a PDF attachment that has a generated preview image.
	 */
	public function test_classic_editor_thumbnail_supports_pdf_with_preview_image() {
		add_theme_support( 'post-thumbnails' );

		$pdf_id = with_media_site(
			function () {
				$id = self::factory()->attachment->create(
					[
						'import_id'      => 3502,
						'post_mime_type' => 'application/pdf',
						'post_status'    => 'inherit',
						'file'           => 'report.pdf',
					]
				);
				wp_update_attachment_metadata(
					$id,
					[
						'sizes' => [
							'thumbnail' => [
								'file'      => 'report-pdf-150x150.jpg',
								'width'     => 150,
								'height'    => 150,
								'mime-type' => 'image/jpeg',
							],
							'full'      => [
								'file'      => 'report-pdf.jpg',
								'width'     => 600,
								'height'    => 800,
								'mime-type' => 'image/jpeg',
							],
						],
					]
				);
				return (int) $id;
			}
		);

		$post_id = wp_insert_post(
			[
				'post_title'    => 'PDF report',
				'post_status'   => 'publish',
				'post_type'     => 'post',
				'_thumbnail_id' => $pdf_id,
			]
		);

		$this->assertSame( $pdf_id, (int) get_post_thumbnail_id( $post_id ), 'Post_Thumbnail_Saver rejected PDF with thumbnail preview.' );
	}

	/**
	 * M7: WP_Widget_Media_Gallery renders shared media-site attachments via widget_display_callback (the_widget / dynamic_sidebar).
	 */
	public function test_gallery_widget_renders_shared_attachments() {
		$shared_id = $this->create_media_attachment( 4101 );

		ob_start();
		the_widget(
			'WP_Widget_Media_Gallery',
			[
				'title' => 'Shared Gallery',
				'ids'   => [ $shared_id ],
			],
			[
				'before_widget' => '<section>',
				'after_widget'  => '</section>',
				'before_title'  => '<h2>',
				'after_title'   => '</h2>',
			]
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'gallery', $html, 'WP_Widget_Media_Gallery suppressed output for a shared attachment.' );
	}

	/**
	 * M8: Unauthenticated frontend SCF gallery AJAX actions (wp_ajax_nopriv_*) should switch to the media site.
	 */
	public function test_scf_gallery_nopriv_ajax_switches_to_media_site() {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing.' );
		}

		acf_add_local_field_group(
			[
				'key'      => 'group_nml_blind_review',
				'title'    => 'Frontend gallery',
				'fields'   => [
					[
						'key'   => 'field_nml_pub_gallery',
						'label' => 'Gallery',
						'name'  => 'pub_gallery',
						'type'  => 'gallery',
					],
				],
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$shared_id = $this->create_media_attachment( 4201 );
		$nonce     = wp_create_nonce( 'acf_field_gallery_field_nml_pub_gallery' );
		$_REQUEST  = [
			'nonce'     => $nonce,
			'field_key' => 'field_nml_pub_gallery',
			'id'        => $shared_id,
		];
		$_POST     = $_REQUEST;

		$gallery_type = acf_get_field_type( 'gallery' );
		$had_native   = has_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment', [ $gallery_type, 'ajax_get_attachment' ] );
		if ( false !== $had_native ) {
			remove_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment', [ $gallery_type, 'ajax_get_attachment' ], $had_native );
		}

		$blog_after_verify = null;
		$cb                = static function () use ( $nonce, &$blog_after_verify ) {
			if ( acf_verify_ajax( $nonce, 'field_nml_pub_gallery', true, 'gallery' ) ) {
				$blog_after_verify = get_current_blog_id();
			}
		};
		add_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment', $cb, 5 );
		try {
			do_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment' );
		} finally {
			remove_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment', $cb, 5 );
			if ( false !== $had_native ) {
				add_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment', [ $gallery_type, 'ajax_get_attachment' ], $had_native );
			}
			$this->unwind_switches();
		}

		$this->assertSame( $this->media_site_id, $blog_after_verify, 'wp_ajax_nopriv_acf/fields/gallery/get_attachment did not switch to the media site.' );
	}

	/**
	 * M9: get_body_class() omits wp-custom-logo when a content site uses a shared custom logo.
	 */
	public function test_body_class_includes_wp_custom_logo_for_shared_logo() {
		$logo_id = $this->create_media_attachment( 4301 );
		set_theme_mod( 'custom_logo', $logo_id );

		try {
			$classes = get_body_class();
		} finally {
			remove_theme_mod( 'custom_logo' );
		}

		$this->assertContains( 'wp-custom-logo', $classes, 'get_body_class() omitted wp-custom-logo for a shared custom logo.' );
	}

	/**
	 * N1: start_loop() should not attach dynamic plugin properties to WP_Query on the media site itself.
	 */
	public function test_start_loop_does_not_mutate_query_on_media_site() {
		$this->set_request_site( get_site( $this->media_site_id ) );
		try {
			self::factory()->post->create( [ 'post_status' => 'publish' ] );
			$query = new \WP_Query( [ 'post_type' => 'post' ] );
			$query->the_post();
			$has_prop = property_exists( $query, 'network_media_library_thumbnail_loop_primed' );
			wp_reset_postdata();
		} finally {
			$this->set_request_site( get_site( $this->content_site_id ) );
		}

		$this->assertFalse( $has_prop, 'start_loop() mutated WP_Query on the media site itself.' );
	}
}
