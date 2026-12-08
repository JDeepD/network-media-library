<?php
/**
 * Tests saving featured images from the classic editor on a content site.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library\Tests;

use function Network_Media_Library\with_media_site;

/**
 * The classic edit screen submits `_thumbnail_id` with the post form. Core validates it
 * against the content site's own attachments and drops a media site ID, so the plugin
 * re-saves it after core's check.
 */
class Test_Classic_Editor extends Multisite_Test_Case {

	/**
	 * Logs in an editor on the content site.
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
	}

	/**
	 * Core alone rejects a media site attachment, but a classic save keeps it.
	 */
	public function test_classic_save_keeps_media_site_featured_image() {
		$attachment_id = $this->create_media_image();
		$post_id       = self::factory()->post->create();

		$this->assertFalse( set_post_thumbnail( $post_id, $attachment_id ), 'Core should not find the media site attachment locally.' );

		wp_update_post(
			[
				'ID'            => $post_id,
				'_thumbnail_id' => $attachment_id,
			]
		);

		$this->assertSame( $attachment_id, (int) get_post_thumbnail_id( $post_id ) );
	}

	/**
	 * Post types without REST support always use the classic edit screen.
	 */
	public function test_classic_save_works_for_post_type_without_rest_support() {
		register_post_type(
			'nml_classic',
			[
				'public'       => true,
				'show_in_rest' => false,
				'supports'     => [ 'title', 'editor', 'thumbnail' ],
			]
		);

		try {
			$this->assertFalse( use_block_editor_for_post_type( 'nml_classic' ) );

			$attachment_id = $this->create_media_image();
			$post_id       = self::factory()->post->create( [ 'post_type' => 'nml_classic' ] );

			wp_update_post(
				[
					'ID'            => $post_id,
					'_thumbnail_id' => $attachment_id,
				]
			);

			$this->assertSame( $attachment_id, (int) get_post_thumbnail_id( $post_id ) );
		} finally {
			unregister_post_type( 'nml_classic' );
		}
	}

	/**
	 * The meta box submits -1 when the featured image is removed.
	 */
	public function test_classic_save_with_minus_one_removes_featured_image() {
		$attachment_id = $this->create_media_image();
		$post_id       = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		wp_update_post(
			[
				'ID'            => $post_id,
				'_thumbnail_id' => -1,
			]
		);

		$this->assertSame( 0, (int) get_post_thumbnail_id( $post_id ) );
	}

	/**
	 * Saves that don't submit a featured image leave the existing one alone.
	 */
	public function test_save_without_thumbnail_field_keeps_existing_featured_image() {
		$attachment_id = $this->create_media_image();
		$post_id       = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			]
		);

		$this->assertSame( $attachment_id, (int) get_post_thumbnail_id( $post_id ) );
	}

	/**
	 * Creates an image attachment on the media site with an ID no content site post uses.
	 *
	 * @return int The attachment ID.
	 */
	private function create_media_image(): int {
		return with_media_site(
			function () {
				$id = self::factory()->attachment->create(
					[
						'import_id'      => 5000,
						'post_mime_type' => 'image/jpeg',
						'file'           => 'canola.jpg',
					]
				);
				$this->assertIsInt( $id );
				wp_update_attachment_metadata(
					$id,
					[
						'width'  => 300,
						'height' => 200,
						'file'   => 'canola.jpg',
					]
				);

				return $id;
			}
		);
	}
}
