<?php
/**
 * Tests for network media rendering.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use RuntimeException;
use function Network_Media_Library\filter_post_gallery;
use function Network_Media_Library\with_blog;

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
	 * Image downsizing for a media site ID runs on the media site without local lookups.
	 */
	public function test_image_downsize_runs_switched_and_skips_local_lookups() {
		global $wpdb;

		list( $attachment_id ) = $this->create_media_image();
		$medium_url            = $this->get_media_image_url( $attachment_id, 'medium' );
		$local_tables          = '/\b' . preg_quote( $wpdb->get_blog_prefix( $this->content_site_id ), '/' ) . '(posts|postmeta)\b/';
		$local_queries         = [];
		$query_logger          = static function ( $query ) use ( $local_tables, &$local_queries ) {
			if ( preg_match( $local_tables, $query ) ) {
				$local_queries[] = $query;
			}

			return $query;
		};

		add_filter( 'query', $query_logger );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'query', $query_logger );

		$this->assertSame( $medium_url, $image[0] );
		// Core checks wp_attachment_is_image() on the local site before any filter runs; nothing else may look locally.
		$this->assertLessThanOrEqual( 1, count( $local_queries ), implode( "\n", $local_queries ) );
	}

	/**
	 * A host resizer that preempts image_downsize builds the image on the media site.
	 *
	 * The resizer mimics the WordPress VIP one: it ignores the preempted value and returns false for
	 * anything that isn't an image on the current site.
	 */
	public function test_image_downsize_uses_host_resizer_on_media_site() {
		list( $attachment_id ) = $this->create_media_image();
		$resizer               = static function ( $downsize, $id, $size ) {
			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 300, 225, true ];
		};

		add_filter( 'image_downsize', $resizer, 5, 3 );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'image_downsize', $resizer, 5 );

		$this->assertSame( 'https://resizer.example/' . $this->media_site_id . '/' . $attachment_id . '/medium', $image[0] );
	}

	/**
	 * Image src callbacks that read the attachment run on the media site.
	 */
	public function test_image_src_callbacks_read_the_media_site() {
		list( $attachment_id ) = $this->create_media_image();
		$callback              = static function ( $image, $id ) {
			if ( $image && 'image/jpeg' === get_post_mime_type( $id ) ) {
				$image[0] = add_query_arg( 'mime', 'jpeg', $image[0] );
			}

			return $image;
		};

		add_filter( 'wp_get_attachment_image_src', $callback, 10, 2 );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'wp_get_attachment_image_src', $callback, 10 );

		$this->assertStringEndsWith( '-300x225.jpg?mime=jpeg', $image[0] );
	}

	/**
	 * A media site attachment that isn't an image falls back to its mime type icon from the media site.
	 */
	public function test_non_image_attachment_returns_media_site_icon() {
		$attachment_id = $this->create_media_document();
		$expected      = with_blog(
			$this->media_site_id,
			static function () use ( $attachment_id ) {
				return wp_get_attachment_image_src( $attachment_id, 'thumbnail', true );
			}
		);

		$this->assertNotFalse( $expected );
		$this->assertSame( $expected, wp_get_attachment_image_src( $attachment_id, 'thumbnail', true ) );
		$this->assertFalse( wp_get_attachment_image_src( $attachment_id, 'thumbnail' ) );
	}

	/**
	 * A local image that shares its ID with a media site document isn't returned for the media site ID.
	 */
	public function test_non_image_attachment_ignores_local_image_with_same_id() {
		$attachment_id = $this->create_media_document();
		$local_id      = self::factory()->attachment->create_object(
			[
				'file'           => '2020/01/local-image.jpg',
				'post_mime_type' => 'image/jpeg',
				'import_id'      => $attachment_id,
			]
		);

		$this->assertSame( $attachment_id, $local_id );
		$this->assertFalse( wp_get_attachment_image_src( $attachment_id, 'full' ) );
	}

	/**
	 * Returns an image URL computed on the media site.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $size          Image size.
	 * @return string Image URL.
	 */
	private function get_media_image_url( $attachment_id, $size ) {
		return with_blog(
			$this->media_site_id,
			static function () use ( $attachment_id, $size ) {
				return wp_get_attachment_image_url( $attachment_id, $size );
			}
		);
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

	/**
	 * Creates a PDF attachment on the media site.
	 *
	 * @return int The attachment ID.
	 */
	private function create_media_document() {
		return with_blog(
			$this->media_site_id,
			static function () {
				return self::factory()->attachment->create_object(
					[
						'file'           => '2024/01/document.pdf',
						'post_mime_type' => 'application/pdf',
					]
				);
			}
		);
	}
}
