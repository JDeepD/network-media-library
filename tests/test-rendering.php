<?php
/**
 * Tests for network media rendering.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use RuntimeException;
use function Network_Media_Library\filter_post_gallery;

/**
 * Attachment and gallery rendering tests.
 */
class Test_Rendering extends Multisite_Test_Case {

	/**
	 * An attachment image lookup returns the media site's URL on a content site.
	 */
	public function test_attachment_image_src_uses_media_site_url() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$image = wp_get_attachment_image_src( $attachment_id, 'full' );

		$this->assertSame( $url, $image[0] );
	}

	/**
	 * Gallery shortcode output includes images from the media site.
	 */
	public function test_post_gallery_renders_media_site_image() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$gallery = gallery_shortcode(
			[
				'ids'  => (string) $attachment_id,
				'link' => 'file',
				'size' => 'full',
			]
		);

		$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $gallery );
	}

	/**
	 * An exception while rendering leaves the gallery filter installed and restores the blog.
	 */
	public function test_post_gallery_restores_context_and_filter_after_exception() {
		$callback = static function () {
			throw new RuntimeException( 'Gallery render failed.' );
		};

		add_filter( 'post_gallery', $callback, 10 );
		try {
			filter_post_gallery( '', [], 1 );
			$this->fail( 'The rendering exception did not propagate.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Gallery render failed.', $exception->getMessage() );
		} finally {
			remove_filter( 'post_gallery', $callback, 10 );
		}

		$this->assertSame( $this->content_site_id, get_current_blog_id() );
		$this->assertSame( 0, has_filter( 'post_gallery', 'Network_Media_Library\\filter_post_gallery' ) );
	}

	/**
	 * Creates an image attachment on the media site.
	 *
	 * @return array The attachment ID and its upload URL.
	 */
	private function create_media_image() {
		switch_to_blog( $this->media_site_id );
		try {
			$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			$this->assertIsInt( $attachment_id );

			return [ $attachment_id, wp_get_attachment_url( $attachment_id ) ];
		} finally {
			restore_current_blog();
		}
	}
}
