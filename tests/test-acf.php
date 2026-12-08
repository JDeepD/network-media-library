<?php
/**
 * Integration tests for Advanced Custom Fields using Secure Custom Fields.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use WP_REST_Request;

use function Network_Media_Library\with_media_site;

/**
 * Tests the same fields and forms used by WordPress and ACF.
 */
class ACF_Test extends Multisite_Test_Case {

	/**
	 * Clear ACF's request caches between tests.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Secure Custom Fields is missing. Run bin/install-wp-tests.sh.' );
		}

		acf_get_store( 'values' )->reset();
	}

	/**
	 * Unregister the local test group and clear the current screen.
	 */
	public function tear_down() {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_nml_test' );
			acf_reset_validation_errors();
		}

		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Registers the supplied fields on posts, attachments or an ACF block.
	 *
	 * @param array  $fields  ACF field definitions.
	 * @param string $param   Location rule type.
	 * @param string $value   Location rule value.
	 */
	private function register_fields( array $fields, string $param = 'post_type', string $value = 'post' ) {
		acf_add_local_field_group(
			[
				'key'          => 'group_nml_test',
				'title'        => 'NML fields',
				'show_in_rest' => true,
				'fields'       => $fields,
				'location'     => [
					[
						[
							'param'    => $param,
							'operator' => '==',
							'value'    => $value,
						],
					],
				],
			]
		);
	}

	/**
	 * Returns a test field definition.
	 *
	 * @param string $name Name and key suffix.
	 * @param string $type Field type.
	 * @param array  $args Additional field settings.
	 * @return array
	 */
	private function field( string $name, string $type, array $args = [] ): array {
		return [
			'key'   => 'field_nml_' . $name,
			'name'  => $name,
			'label' => ucfirst( $name ),
			'type'  => $type,
		] + $args;
	}

	/**
	 * Creates an attachment with a realistic URL and preview metadata.
	 *
	 * @param string $name Attachment filename.
	 * @param array  $args Additional post properties.
	 * @return int
	 */
	private function attachment( string $name, array $args = [] ): int {
		$is_image = '.jpg' === substr( $name, -4 );
		$id       = self::factory()->attachment->create(
			$args + [
				'post_title'     => $name,
				'post_mime_type' => $is_image ? 'image/jpeg' : 'application/pdf',
				'guid'           => home_url( '/uploads/' . $name ),
			]
		);
		update_post_meta( $id, '_wp_attached_file', $name );

		if ( $is_image ) {
			wp_update_attachment_metadata( $id, [
				'file'   => $name,
				'width'  => 320,
				'height' => 240,
				'sizes'  => [],
			] );
			update_post_meta( $id, '_wp_attachment_image_alt', $name . ' alt text' );
		}

		return $id;
	}

	/**
	 * Image, File and Gallery format real attachments the same way on both sites.
	 *
	 * @dataProvider data_media_formats
	 * @param string $type   ACF field type.
	 * @param string $format ACF return format.
	 */
	public function test_media_field_formats( string $type, string $format ) {
		$name = 'file' === $type ? 'document.pdf' : 'photo.jpg';
		$this->register_fields( [ $this->field( 'media', $type, [ 'return_format' => $format ] ) ] );
		$this->set_request_site( get_site( $this->media_site_id ) );
		try {
			$id   = $this->attachment( $name );
			$post = self::factory()->post->create();
			update_field( 'field_nml_media', 'gallery' === $type ? [ $id ] : $id, $post );

			switch ( $format ) {
				case 'url':
					$expected = wp_get_attachment_url( $id );
					break;
				case 'array':
					$expected = acf_get_attachment( $id );
					break;
				default:
					$expected = $id;
			}

			$this->assertSame( 'gallery' === $type ? [ $expected ] : $expected, get_field( 'media', $post ) );
			$this->assertFalse( ms_is_switched() );
		} finally {
			$this->set_request_site( get_site( $this->content_site_id ) );
			acf_get_store( 'values' )->reset();
		}

		$post = self::factory()->post->create();
		update_field( 'field_nml_media', 'gallery' === $type ? [ $id ] : $id, $post );
		$this->assertSame( 'gallery' === $type ? [ $expected ] : $expected, get_field( 'media', $post ) );
		$raw = get_field( 'media', $post, false );
		$this->assertSame( 'gallery' === $type ? [ (string) $id ] : (string) $id, $raw );
	}

	/**
	 * Provides each supported combination of media field type and return format.
	 *
	 * @return array
	 */
	public static function data_media_formats(): array {
		$cases = [];
		foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
			foreach ( [ 'array', 'url', 'id' ] as $format ) {
				$cases[ "$type $format" ] = [ $type, $format ];
			}
		}
		return $cases;
	}

	/**
	 * The default REST format resolves shared Image and File values for anonymous readers.
	 *
	 * @dataProvider data_light_rest_attachments
	 * @param string $type      ACF field type.
	 * @param string $extension Attachment file extension.
	 * @param string $format    ACF return format.
	 * @param bool   $collision Whether the same ID belongs to a private local attachment.
	 */
	public function test_light_rest_format_resolves_shared_attachments( string $type, string $extension, string $format, bool $collision ) {
		$this->register_fields( [ $this->field( 'media', $type, [ 'return_format' => $format ] ) ] );
		list( $id, $url ) = with_media_site(
			function () use ( $extension ) {
				self::factory()->post->create();
				$id = $this->attachment( 'shared.' . $extension );
				return [ $id, wp_get_attachment_url( $id ) ];
			}
		);
		if ( $collision ) {
			$this->assertSame(
				$id,
				$this->attachment( 'local-private.' . $extension, [
					'import_id'   => $id,
					'post_status' => 'private',
				] )
			);
		}

		$post = self::factory()->post->create();
		update_field( 'field_nml_media', $id, $post );
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) );
		$this->assertSame( 200, $response->get_status() );
		$data  = $response->get_data()['acf'];
		$value = $data['media'];
		$this->assertStringNotContainsString( 'local-private', wp_json_encode( $data ) );
		$this->assertSame( $url, 'array' === $format ? ( $value['url'] ?? null ) : $value );
	}

	/**
	 * Provides Image and File return formats with and without a local ID collision.
	 *
	 * @return array
	 */
	public static function data_light_rest_attachments(): array {
		return [
			'image'                          => [ 'image', 'jpg', 'array', false ],
			'file'                           => [ 'file', 'pdf', 'url', false ],
			'image with a private collision' => [ 'image', 'jpg', 'array', true ],
			'file with a private collision'  => [ 'file', 'pdf', 'url', true ],
		];
	}

	/**
	 * REST formatting applies permissions to the shared file itself.
	 *
	 * @dataProvider data_rest_attachment_visibility
	 * @param bool $is_private Whether the attachment is private.
	 * @param bool $standard   Whether to request standard REST formatting.
	 */
	public function test_rest_format_checks_the_shared_attachment_permissions( bool $is_private, bool $standard ) {
		$this->register_fields( [ $this->field( 'photo', 'image', [ 'return_format' => 'array' ] ) ] );
		$id   = with_media_site(
			function () use ( $is_private ) {
				self::factory()->post->create();
				$id = $this->attachment( 'rest-photo.jpg' );
				if ( $is_private ) {
					wp_update_post(
						[
							'ID'          => $id,
							'post_status' => 'private',
						]
					);
				}
				return $id;
			}
		);
		$post = self::factory()->post->create();
		if ( $is_private ) {
			// A public content-site post has the same ID as the private shared file.
			self::factory()->post->create( [ 'import_id' => $id ] );
		}
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post );
		if ( $standard ) {
			$request->set_param( 'acf_format', 'standard' );
		}

		update_field( 'field_nml_photo', $id, $post );
		$response = rest_do_request( $request );
		$value    = $response->get_data()['acf']['photo'];
		$this->assertSame( 200, $response->get_status() );

		if ( $is_private ) {
			$this->assertSame( $id, $value );
		} else {
			$this->assertSame( 'rest-photo.jpg', $value['filename'] ?? null );
		}
	}

	/**
	 * Provides REST scenarios for public and private media.
	 *
	 * @return array
	 */
	public static function data_rest_attachment_visibility(): array {
		return [
			'standard public attachment'                   => [ false, true ],
			'standard private attachment with a collision' => [ true, true ],
			'light private attachment with a collision'    => [ true, false ],
		];
	}

	/**
	 * Loading later rows must not overwrite the IDs used to format the first row.
	 */
	public function test_repeater_formats_each_row() {
		$this->register_fields(
			[
				$this->field(
					'credits',
					'repeater',
					[
						'sub_fields' => [
							$this->field( 'photo', 'image', [ 'return_format' => 'array' ] ),
							$this->field( 'contract', 'file', [ 'return_format' => 'url' ] ),
							$this->field( 'outtakes', 'gallery', [ 'return_format' => 'id' ] ),
						],
					]
				),
			]
		);
		list( $first, $second, $file, $url ) = with_media_site(
			function () {
				$first  = $this->attachment( 'first.jpg' );
				$second = $this->attachment( 'second.jpg' );
				$file   = $this->attachment( 'contract.pdf' );
				return [ $first, $second, $file, wp_get_attachment_url( $file ) ];
			}
		);

		$post = self::factory()->post->create();
		update_field(
			'field_nml_credits',
			[
				[
					'photo'    => $first,
					'contract' => $file,
					'outtakes' => [ $second ],
				],
				[
					'photo'    => $second,
					'contract' => $first,
					'outtakes' => [ $first ],
				],
			],
			$post
		);
		$rows = get_field( 'credits', $post );
		$this->assertSame( [ $first, $second ], array_column( array_column( $rows, 'photo' ), 'ID' ) );
		$this->assertSame( $url, $rows[0]['contract'] );
		$this->assertStringContainsString( 'first.jpg', $rows[1]['contract'] );
		$this->assertSame( [ [ $second ], [ $first ] ], array_column( $rows, 'outtakes' ) );
	}

	/**
	 * ACF can load the same field for multiple posts before it formats either value.
	 */
	public function test_formatting_does_not_reuse_another_posts_value() {
		$this->register_fields( [ $this->field( 'photo', 'image', [ 'return_format' => 'array' ] ) ] );
		list( $first, $second ) = with_media_site(
			function () {
				return [ $this->attachment( 'first-post.jpg' ), $this->attachment( 'second-post.jpg' ) ];
			}
		);
		$first_post             = self::factory()->post->create();
		$second_post            = self::factory()->post->create();

		update_field( 'field_nml_photo', $first, $first_post );
		update_field( 'field_nml_photo', $second, $second_post );
		get_field( 'photo', $first_post, false );
		get_field( 'photo', $second_post, false );

		$this->assertSame( $first, get_field( 'photo', $first_post )['ID'] );
		$this->assertSame( $second, get_field( 'photo', $second_post )['ID'] );
	}

	/**
	 * SCF validates shared IDs on editor and REST saves and still rejects missing files.
	 *
	 * @dataProvider data_validated_media_fields
	 * @param string $type ACF field type.
	 */
	public function test_save_validates_shared_attachments( string $type ) {
		$this->register_fields( [ $this->field( 'media', $type ) ] );
		$field = acf_get_field( 'field_nml_media' );
		$id    = with_media_site(
			function () {
				return $this->attachment( 'valid.jpg' );
			}
		);

		$value   = 'gallery' === $type ? [ $id ] : $id;
		$missing = 'gallery' === $type ? [ PHP_INT_MAX ] : PHP_INT_MAX;
		$this->assertTrue( acf_validate_value( $value, $field, 'acf[field_nml_media]' ) );
		if ( 'file' !== $type ) {
			$this->assertFalse( acf_validate_value( $missing, $field, 'acf[field_nml_media]' ) );
		}

		$rest_hook = 'acf/validate_rest_value/type=' . $type;
		$this->assertTrue( apply_filters( $rest_hook, true, $value, $field ) );
		$this->assertWPError( apply_filters( $rest_hook, true, $missing, $field ) );
	}

	/**
	 * Provides the attachment field types SCF validates on save.
	 *
	 * @return array
	 */
	public static function data_validated_media_fields(): array {
		return [ [ 'image' ], [ 'file' ], [ 'gallery' ] ];
	}

	/**
	 * ACF's native callbacks are replaced by the attachment-aware wrappers.
	 */
	public function test_acf_native_callbacks_are_replaced() {
		global $wp_filter;

		foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
			foreach ( [ 'format_value', 'validate_value', 'validate_rest_value', 'render_field' ] as $method ) {
				$hook   = "acf/{$method}/type={$type}";
				$native = [ acf_get_field_type( $type ), $method ];
				$this->assertFalse( has_filter( $hook, $native ), $hook );

				$callbacks = array_merge( ...array_values( $wp_filter[ $hook ]->callbacks ?? [] ) );
				$wrappers  = array_filter( array_column( $callbacks, 'function' ), static function ( $callback ) use ( $native ) {
					if ( ! $callback instanceof \Closure ) {
						return false;
					}
					$closure        = new \ReflectionFunction( $callback );
					$wrapped_native = $closure->getStaticVariables()['native'] ?? null;
					return $native === $wrapped_native;
				} );
				$this->assertCount( 1, $wrappers, $hook );
			}
		}
	}

	/**
	 * Tests a mix of old local media and shared media, including colliding IDs.
	 */
	public function test_local_attachment_ownership() {
		$this->register_fields(
			[
				$this->field( 'photo', 'image', [ 'return_format' => 'array' ] ),
				$this->field( 'gallery', 'gallery', [ 'return_format' => 'url' ] ),
			]
		);
		$post                      = self::factory()->post->create();
		$local                     = $this->attachment( 'local.jpg' );
		$url                       = wp_get_attachment_url( $local );
		list( $media, $media_url ) = with_media_site(
			function () use ( $local ) {
				self::factory()->attachment->create( [
					'import_id'  => $local,
					'post_title' => 'Wrong owner',
				] );
				$id = $this->attachment( 'shared.jpg' );
				return [ $id, wp_get_attachment_url( $id ) ];
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			static function ( $shared, $id ) use ( $local ) {
				return $id !== $local && $shared;
			},
			10,
			2
		);

		update_field( 'field_nml_photo', $local, $post );
		update_field( 'field_nml_gallery', [ $media, $local, PHP_INT_MAX, $local ], $post );

		$this->assertSame( $url, get_field( 'photo', $post )['url'] );
		$this->assertSame( [ $media_url, $url ], get_field( 'gallery', $post ) );
	}

	/**
	 * A mixed gallery keeps the saved IDs in order when previews are unavailable.
	 */
	public function test_editor_preserves_mixed_gallery_ids() {
		$this->register_fields( [ $this->field( 'gallery', 'gallery', [ 'min' => 2 ] ) ] );
		$post  = self::factory()->post->create();
		$local = $this->attachment( 'local-preview.jpg' );
		$media = with_media_site(
			function () use ( $local ) {
				self::factory()->attachment->create( [
					'import_id'  => $local,
					'post_title' => 'Wrong owner',
				] );
				return $this->attachment( 'shared-preview.jpg' );
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			static function ( $shared, $id ) use ( $local ) {
				return $id !== $local && $shared;
			},
			10,
			2
		);
		update_field( 'field_nml_gallery', [ $media, $local ], $post );
		set_current_screen( 'post' );
		$field  = acf_get_field( 'field_nml_gallery' );
		$markup = $this->render_editor_field( $field, $post );

		$this->assertStringContainsString( 'acf-gallery-attachments', $markup );
		$this->assertStringNotContainsString( 'shared-preview.jpg', $markup );
		$this->assertStringNotContainsString( 'local-preview.jpg', $markup );
		$name         = 'acf[field_nml_gallery][]';
		$shared_input = acf_get_hidden_input( [
			'name'  => $name,
			'value' => $media,
		] );
		$local_input  = acf_get_hidden_input( [
			'name'  => $name,
			'value' => $local,
		] );
		$this->assertStringContainsString( $shared_input, $markup );
		$this->assertStringContainsString( $local_input, $markup );
		$this->assertLessThan( strpos( $markup, $local_input ), strpos( $markup, $shared_input ) );
		$this->assertTrue( acf_validate_value( [ $media, $local ], $field, 'acf[field_nml_gallery]' ) );
	}

	/**
	 * Saving a shared selection must not reparent a coincidentally matching local upload.
	 */
	public function test_saving_shared_reference_keeps_local_attachment_parent() {
		$this->register_fields( [ $this->field( 'photo', 'image' ) ] );
		$local = $this->attachment( 'local-original.jpg' );
		$post  = self::factory()->post->create();
		with_media_site(
			static function () use ( $local ) {
				self::factory()->attachment->create( [
					'import_id'      => $local,
					'post_mime_type' => 'image/jpeg',
				] );
			}
		);
		update_field( 'field_nml_photo', $local, $post );

		$this->assertSame( $local, (int) get_post_meta( $post, 'photo', true ) );
		$this->assertSame( 0, wp_get_post_parent_id( $local ) );
	}

	/**
	 * Registers a real ACF block whose render callback uses get_field().
	 *
	 * @return string Registered block name.
	 */
	private function register_media_block(): string {
		$name = 'acf/nml-test-media';
		$this->register_fields(
			[
				$this->field( 'photo', 'image', [ 'return_format' => 'array' ] ),
				$this->field( 'document', 'file', [ 'return_format' => 'url' ] ),
			],
			'block',
			$name
		);
		acf_register_block_type(
			[
				'name'              => 'nml-test-media',
				'acf_block_version' => 3,
				'title'             => 'NML test media',
				'mode'              => 'preview',
				'render_callback'   => static function () {
					$photo = get_field( 'photo' );
					echo '<img src="' . esc_url( is_array( $photo ) ? $photo['url'] : '' ) . '">';
					$file = get_field( 'document' );
					echo '<a href="' . esc_url( is_string( $file ) ? $file : '' ) . '">Document</a>';
				},
			]
		);
		return $name;
	}

	/**
	 * Returns the field data stored in a serialized ACF block.
	 *
	 * @param int $photo    Selected image.
	 * @param int $document Selected file.
	 * @return array
	 */
	private function block_data( int $photo, int $document ): array {
		return [
			'photo'     => (string) $photo,
			'_photo'    => 'field_nml_photo',
			'document'  => (string) $document,
			'_document' => 'field_nml_document',
		];
	}

	/**
	 * Block previews use ACF's formatted return types even on an admin screen.
	 */
	public function test_block_renderer_preview_formats_attachments() {
		$name                 = $this->register_media_block();
		list( $photo, $file ) = with_media_site(
			function () {
				return [ $this->attachment( 'preview.jpg' ), $this->attachment( 'preview.pdf' ) ];
			}
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );
		$request = new WP_REST_Request( 'POST', '/wp/v2/block-renderer/' . $name );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'attributes', [
			'name' => $name,
			'mode' => 'preview',
			'data' => $this->block_data( $photo, $file ),
		] );

		try {
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertStringContainsString( 'preview.jpg', $response->get_data()['rendered'] );
			$this->assertStringContainsString( 'preview.pdf', $response->get_data()['rendered'] );
		} finally {
			unregister_block_type( $name );
			acf_get_store( 'block-types' )->remove( $name );
		}
	}

	/**
	 * Identical field names in two ACF blocks retain their own values.
	 */
	public function test_repeated_blocks_keep_distinct_values() {
		$name                   = $this->register_media_block();
		list( $first, $second ) = with_media_site(
			function () {
				return [ $this->attachment( 'block-first.jpg' ), $this->attachment( 'block-second.jpg' ) ];
			}
		);

		try {
			$first_block  = '<!-- wp:' . $name . ' ' . wp_json_encode( [
				'name' => $name,
				'data' => $this->block_data( $first, $first ),
			] ) . ' /-->';
			$second_block = '<!-- wp:' . $name . ' ' . wp_json_encode( [
				'name' => $name,
				'data' => $this->block_data( $second, $second ),
			] ) . ' /-->';
			$result       = do_blocks( $first_block . $second_block );

			$this->assertStringContainsString( 'block-first.jpg', $result );
			$this->assertStringContainsString( 'block-second.jpg', $result );
			$this->assertLessThan( strpos( $result, 'block-second.jpg' ), strpos( $result, 'block-first.jpg' ) );
		} finally {
			unregister_block_type( $name );
			acf_get_store( 'block-types' )->remove( $name );
		}
	}

	/**
	 * Admin controls render selected media and stay on the content site afterwards.
	 *
	 * @dataProvider data_media_formats
	 * @param string $type   ACF field type.
	 * @param string $format ACF return format.
	 */
	public function test_editor_renders_selected_media( string $type, string $format ) {
		$name = 'file' === $type ? 'preview-file.pdf' : 'preview-image.jpg';
		$this->register_fields( [ $this->field( 'media', $type, [ 'return_format' => $format ] ) ] );
		$post = self::factory()->post->create();
		$id   = with_media_site(
			function () use ( $name ) {
				return $this->attachment( $name );
			}
		);
		update_field( 'field_nml_media', 'gallery' === $type ? [ $id ] : $id, $post );

		set_current_screen( 'post' );
		$markup = $this->render_editor_field( acf_get_field( 'field_nml_media' ), $post );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
		$this->assertStringContainsString( $name, $markup );
		$this->assertStringContainsString( 'value="' . $id . '"', $markup );
		if ( 'image' === $type ) {
			$this->assertStringContainsString( $name . ' alt text', $markup );
		}
	}

	/**
	 * Renders the real ACF control without loading editor scripts in PHPUnit.
	 *
	 * @param array $field ACF field definition.
	 * @param int   $post  Post from which to load the field.
	 * @return string
	 */
	private function render_editor_field( array $field, int $post ): string {
		acf_update_setting( 'uploader', 'basic' );
		ob_start();
		try {
			acf_render_fields( [ $field ], $post );
		} finally {
			$markup = ob_get_clean();
			acf_update_setting( 'uploader', 'wp' );
		}

		return $markup;
	}

	/**
	 * The media modal loads and saves code-registered attachment fields on the media site.
	 */
	public function test_attachment_modal_loads_and_saves_media_site_fields() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$this->register_fields( [ $this->field( 'credit', 'text' ) ], 'attachment', 'all' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$id = with_media_site(
			function () {
				$id = $this->attachment( 'credited.jpg' );
				update_field( 'field_nml_credit', 'Original Photographer', $id );
				return $id;
			}
		);

		$result   = $this->run_media_ajax( 'get-attachment', [ 'id' => $id ], 'wp_ajax_get_attachment' );
		$response = json_decode( $result, true );
		$this->assertTrue( $response['success'] );
		$this->assertStringContainsString( 'Original Photographer', $response['data']['compat']['item'] );

		$result = $this->run_media_ajax(
			'save-attachment-compat',
			[
				'id'          => $id,
				'nonce'       => $response['data']['nonces']['update'],
				'attachments' => [ $id => [ 'post_title' => 'Credited photo' ] ],
				'_acf_screen' => 'attachment',
				'_acf_nonce'  => wp_create_nonce( 'attachment' ),
				'acf'         => [ 'field_nml_credit' => 'Updated Photographer' ],
			],
			'wp_ajax_save_attachment_compat'
		);

		$response = json_decode( $result, true );
		$this->assertTrue( $response['success'] );
		$this->assertStringContainsString( 'Updated Photographer', $response['data']['compat']['item'] );
		$this->assertSame(
			'Updated Photographer',
			with_media_site(
				static function () use ( $id ) {
					return get_post_meta( $id, 'credit', true );
				}
			)
		);
		$this->assertSame( '', get_post_meta( $id, 'credit', true ) );
	}

	/**
	 * Gallery sidebar updates write post data and ACF values only to the shared attachment.
	 */
	public function test_gallery_sidebar_updates_the_shared_attachment() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$this->register_fields(
			[ $this->field( 'gallery', 'gallery' ), $this->field( 'credit', 'text' ) ],
			'attachment',
			'all'
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$id = with_media_site(
			function () {
				self::factory()->post->create();
				$id = $this->attachment( 'shared-sidebar.jpg' );
				update_field( 'field_nml_credit', 'Shared credit', $id );
				return $id;
			}
		);
		$this->assertSame( $id, $this->attachment( 'local-sidebar.jpg', [
			'import_id'    => $id,
			'post_excerpt' => 'Local caption',
		] ) );
		update_field( 'field_nml_credit', 'Local credit', $id );

		$data   = [
			'field_key'   => 'field_nml_gallery',
			'nonce'       => wp_create_nonce( 'acf_field_gallery_field_nml_gallery' ),
			'attachments' => [
				$id => [
					'title'   => 'Updated title',
					'caption' => 'Updated caption',
					'alt'     => 'Updated alt',
				],
			],
			'acf'         => [ 'field_nml_credit' => 'Updated credit' ],
		];
		$result = $this->run_media_ajax( 'acf/fields/gallery/update_attachment', $data );
		$this->assertTrue( json_decode( $result, true )['success'] );
		$this->assertSame( 'local-sidebar.jpg', get_post_field( 'post_title', $id ) );
		$this->assertSame( 'Local caption', get_post_field( 'post_excerpt', $id ) );
		$this->assertSame( 'local-sidebar.jpg alt text', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'Local credit', get_post_meta( $id, 'credit', true ) );

		with_media_site(
			function () use ( $id ) {
				$this->assertSame( 'Updated title', get_post_field( 'post_title', $id ) );
				$this->assertSame( 'Updated caption', get_post_field( 'post_excerpt', $id ) );
				$this->assertSame( 'Updated alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
				$this->assertSame( 'Updated credit', get_post_meta( $id, 'credit', true ) );
			}
		);

		$sidebar = $this->run_media_ajax( 'acf/fields/gallery/get_attachment', [ 'id' => $id ] + $data );
		$this->assertStringContainsString( 'shared-sidebar.jpg', $sidebar );
		$this->assertStringNotContainsString( 'local-sidebar.jpg', $sidebar );
	}

	/**
	 * One sidebar update cannot write attachments that belong to different sites.
	 */
	public function test_gallery_sidebar_rejects_mixed_site_updates() {
		$this->register_fields( [ $this->field( 'gallery', 'gallery' ) ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$local = $this->attachment( 'local.jpg' );
		$media = $this->attachment( 'collision.jpg' );
		with_media_site(
			function () use ( $media ) {
				$this->attachment( 'shared.jpg', [ 'import_id' => $media ] );
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			static function ( $shared, $id ) use ( $local ) {
				return $id !== $local && $shared;
			},
			10,
			2
		);

		$result = $this->run_media_ajax(
			'acf/fields/gallery/update_attachment',
			[
				'field_key'   => 'field_nml_gallery',
				'nonce'       => wp_create_nonce( 'acf_field_gallery_field_nml_gallery' ),
				'attachments' => [
					$local => [ 'title' => 'Wrong local title' ],
					$media => [ 'title' => 'Wrong shared title' ],
				],
			]
		);
		$this->assertFalse( json_decode( $result, true )['success'] );
		$this->assertSame( 'local.jpg', get_post_field( 'post_title', $local ) );
		$this->assertSame( 'collision.jpg', get_post_field( 'post_title', $media ) );
		$this->assertSame( 'shared.jpg', with_media_site( static function () use ( $media ) {
			return get_post_field( 'post_title', $media );
		} ) );
	}

	/**
	 * Gallery sorting uses the titles on the media site.
	 */
	public function test_gallery_sorts_on_the_media_site() {
		$this->register_fields( [ $this->field( 'gallery', 'gallery' ) ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$ids = with_media_site(
			function () {
				return [ $this->attachment( 'zebra.jpg' ), $this->attachment( 'ant.jpg' ) ];
			}
		);

		$result   = $this->run_media_ajax(
			'acf/fields/gallery/get_sort_order',
			[
				'field_key' => 'field_nml_gallery',
				'nonce'     => wp_create_nonce( 'acf_field_gallery_field_nml_gallery' ),
				'ids'       => $ids,
				'sort'      => 'title',
			]
		);
		$response = json_decode( $result, true );
		$this->assertTrue( $response['success'] );
		$this->assertSame( array_reverse( $ids ), $response['data'] );
	}

	/**
	 * Dispatches an authenticated media AJAX action.
	 *
	 * @param string $action   AJAX action name.
	 * @param array  $data     POST and request data.
	 * @param string $callback Core handler, when WordPress has not registered it.
	 * @return string
	 */
	private function run_media_ajax( string $action, array $data, string $callback = '' ): string {
		$hook = 'wp_ajax_' . $action;
		if ( $callback ) {
			add_action( $hook, $callback, 1 );
		}
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );

		// phpcs:disable WordPress.Security.NonceVerification -- Set up the request that core and ACF will verify.
		$previous_post    = $_POST;
		$previous_request = $_REQUEST;
		$_POST            = $data + [ 'action' => $action ];
		$_REQUEST         = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification

		ob_start();
		try {
			do_action( $hook );
		} catch ( \WPDieException $exception ) {
			$this->assertSame( '', $exception->getMessage() );
		} finally {
			$result = ob_get_clean();
			// Core terminates the AJAX request. Unwind the plugin's single dispatch switch in this test process.
			if ( get_current_blog_id() === $this->media_site_id ) {
				restore_current_blog();
			}
			$_POST    = $previous_post;
			$_REQUEST = $previous_request;
			if ( $callback ) {
				remove_action( $hook, $callback, 1 );
			}
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
		}
		$this->assertFalse( ms_is_switched() );

		return $result;
	}
}
