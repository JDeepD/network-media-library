<?php
/**
 * Tests for WordPress VIP Files compatibility.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use A8C_Files;
use A8C_Files_Utils;
use Automattic\VIP\Files\ImageSizes;
use WP_HTML_Tag_Processor;
use function Network_Media_Library\setup_vip_files_compat;
use function Network_Media_Library\with_media_site;

require_once __DIR__ . '/vip/class-a8c-files.php';
require_once __DIR__ . '/vip/class-a8c-files-utils.php';
require_once __DIR__ . '/vip/class-image-sizes.php';
require_once __DIR__ . '/vip/functions.php';

/**
 * VIP generates image sizes from attachment metadata and caches them by attachment ID. These tests register stand-ins
 * for VIP's callbacks the way VIP does, then let the plugin replace them.
 */
class Test_VIP extends Multisite_Test_Case {

	/**
	 * The attachment ID used on both sites.
	 */
	const ID = 5000;

	/**
	 * Registers the VIP callbacks and the plugin's replacements.
	 */
	public function set_up() {
		parent::set_up();

		ImageSizes::$sizes                    = null;
		$GLOBALS['nml_test_vip_cached_sizes'] = [];

		$files = new A8C_Files();
		add_filter( 'image_downsize', [ $files, 'image_resize' ], 5, 3 );
		add_filter( 'render_block_core/image', [ $files, 'fix_img_block_sizes' ] );
		add_filter( 'wp_get_attachment_metadata', 'a8c_files_maybe_inject_image_sizes', 20, 2 );
		add_filter( 'jetpack_photon_domain', [ 'A8C_Files_Utils', 'filter_photon_domain' ], 10, 2 );

		setup_vip_files_compat();
	}

	/**
	 * Clears VIP's request caches.
	 */
	public function tear_down() {
		ImageSizes::$sizes                    = null;
		$GLOBALS['nml_test_vip_cached_sizes'] = [];

		parent::tear_down();
	}

	/**
	 * The plugin replaces VIP's callbacks at their priorities.
	 */
	public function test_replaces_vip_callbacks() {
		$this->assertFalse( has_filter( 'wp_get_attachment_metadata', 'a8c_files_maybe_inject_image_sizes' ) );
		$this->assertSame( 20, has_filter( 'wp_get_attachment_metadata', 'Network_Media_Library\vip_inject_image_sizes' ) );
		$this->assertSame( 11, has_filter( 'jetpack_photon_domain', 'Network_Media_Library\vip_filter_photon_domain' ) );

		foreach ( $GLOBALS['wp_filter']['render_block_core/image']->callbacks[10] as $callback ) {
			$this->assertFalse( is_array( $callback['function'] ) && $callback['function'][0] instanceof A8C_Files, 'VIP\'s block callback should be wrapped.' );
		}
	}

	/**
	 * Without the plugin, VIP gives a media site attachment the sizes of a local attachment read first.
	 *
	 * This checks that the stand-in behaves like VIP, which the other tests rely on.
	 */
	public function test_vip_alone_caches_local_sizes_for_media_site_attachment() {
		remove_filter( 'wp_get_attachment_metadata', 'Network_Media_Library\vip_inject_image_sizes', 20 );
		add_filter( 'wp_get_attachment_metadata', 'a8c_files_maybe_inject_image_sizes', 20, 2 );
		$this->create_media_image();
		$this->create_local_image();

		wp_get_attachment_metadata( self::ID );

		$this->assertSame( 'local.jpg?resize=300,225', $this->get_media_site_sizes()['medium']['file'] );
	}

	/**
	 * Data provider of code that reads attachment metadata on a content site before the plugin switches.
	 *
	 * @return array[] Path names.
	 */
	public function data_unswitched_paths() {
		return [
			'VIP Image block size fix'  => [ 'fix_img_block_sizes' ],
			'VIP image_downsize filter' => [ 'image_downsize' ],
			'featured image'            => [ 'get_the_post_thumbnail' ],
			'content tag filter'        => [ 'wp_filter_content_tags' ],
		];
	}

	/**
	 * A colliding local attachment read on a content site doesn't change the media site attachment's sizes.
	 *
	 * @dataProvider data_unswitched_paths
	 *
	 * @param string $path Code that reads the metadata.
	 */
	public function test_local_read_does_not_change_media_site_sizes( string $path ) {
		$url = $this->create_media_image();
		$this->create_local_image();

		$html = $this->run_unswitched_path( $path, $url );

		$sizes = $this->get_media_site_sizes();
		$this->assertSame( 'hub.jpg?resize=300,150', $sizes['medium']['file'] );
		$this->assertSame( [ 300, 150 ], [ $sizes['medium']['width'], $sizes['medium']['height'] ] );
		$this->assertArrayNotHasKey( 'sizes', wp_get_attachment_metadata( self::ID ), 'The local metadata of a media site ID should not get VIP sizes.' );

		if ( 'get_the_post_thumbnail' === $path ) {
			$this->assertStringContainsString( 'hub.jpg?resize=300,150 300w', $html );
			$this->assertStringNotContainsString( 'local.jpg', $html );
		}
	}

	/**
	 * A legacy local attachment keeps its own sizes after the media site attachment with the same ID is read.
	 */
	public function test_legacy_local_attachment_keeps_its_sizes() {
		$this->create_media_image();
		$this->create_local_image();
		$this->mark_local( self::ID );

		$this->assertSame( 'hub.jpg?resize=300,150', $this->get_media_site_sizes()['medium']['file'] );

		$sizes = wp_get_attachment_metadata( self::ID )['sizes'];
		$this->assertSame( 'local.jpg?resize=300,225', $sizes['medium']['file'] );
		$this->assertSame( [ 300, 225 ], [ $sizes['medium']['width'], $sizes['medium']['height'] ] );
	}

	/**
	 * Data provider of Image block sizes and their dimensions for a 2000×1000 media site image.
	 *
	 * @return array[] Size name, width and height.
	 */
	public function data_block_sizes() {
		return [
			'thumbnail' => [ 'thumbnail', 150, 150 ],
			'medium'    => [ 'medium', 300, 150 ],
			'large'     => [ 'large', 1024, 512 ],
		];
	}

	/**
	 * VIP's Image block size fix reads a media site image's sizes on a content site.
	 *
	 * @dataProvider data_block_sizes
	 *
	 * @param string $size   Image size.
	 * @param int    $width  Expected width.
	 * @param int    $height Expected height.
	 */
	public function test_image_block_gets_media_site_size( string $size, int $width, int $height ) {
		$url = $this->create_media_image();

		$html = do_blocks( $this->image_block( self::ID, $size, $url ) );

		$this->assertSame( [ self::ID => [ $width, $height ] ], $this->get_image_dimensions( $html ) );
	}

	/**
	 * VIP's Image block size fix doesn't use a colliding local attachment's sizes.
	 */
	public function test_image_block_ignores_colliding_local_attachment() {
		$url = $this->create_media_image();
		$this->create_local_image();

		$html = do_blocks( $this->image_block( self::ID, 'medium', $url ) );

		$this->assertSame( [ self::ID => [ 300, 150 ] ], $this->get_image_dimensions( $html ) );
	}

	/**
	 * Image blocks in a Gallery block get the media site images' sizes.
	 */
	public function test_gallery_image_blocks_get_media_site_sizes() {
		$first  = $this->create_media_image();
		$second = $this->create_media_image( self::ID + 1, '2024/01/wide.jpg', 3000, 1000 );

		$html = do_blocks(
			'<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">'
			. $this->image_block( self::ID, 'medium', $first )
			. $this->image_block( self::ID + 1, 'large', $second )
			. '</figure><!-- /wp:gallery -->'
		);

		$this->assertSame(
			[
				self::ID     => [ 300, 150 ],
				self::ID + 1 => [ 1024, 341 ],
			],
			$this->get_image_dimensions( $html )
		);
	}

	/**
	 * VIP's Image block size fix runs unchanged on the media site.
	 */
	public function test_image_block_on_media_site_is_unchanged() {
		$url      = $this->create_media_image();
		$switches = $this->count_switches();

		$html = with_media_site(
			function () use ( $url ) {
				return do_blocks( $this->image_block( self::ID, 'medium', $url ) );
			}
		);

		$this->assertSame( [ self::ID => [ 300, 150 ] ], $this->get_image_dimensions( $html ) );
		$this->assertSame( 2, $switches(), 'Only the test should switch sites.' );
	}

	/**
	 * VIP's Image block size fix reads a legacy local attachment on the content site.
	 */
	public function test_image_block_with_legacy_local_attachment_is_unchanged() {
		$this->create_media_image();
		$url = $this->create_local_image();
		$this->mark_local( self::ID );
		$switches = $this->count_switches();

		$html = do_blocks( $this->image_block( self::ID, 'medium', $url ) );

		$this->assertSame( [ self::ID => [ 300, 225 ] ], $this->get_image_dimensions( $html ) );
		$this->assertSame( 0, $switches() );
	}

	/**
	 * A media site image on a content site with its own domain is served from the media site's domain.
	 */
	public function test_photon_domain_uses_media_site_domain() {
		update_blog_option( $this->media_site_id, 'home', 'http://media.example.test' );
		update_blog_option( $this->media_site_id, 'siteurl', 'http://media.example.test' );
		$image_url = 'http://media.example.test/wp-content/uploads/sites/2/2024/01/hub.jpg';

		$this->assertSame( 'http://media.example.test', apply_filters( 'jetpack_photon_domain', '', $image_url ) );
		$this->assertSame( 'http://media.example.test', apply_filters( 'jetpack_photon_domain', 'https://i0.wp.com', $image_url ) );
	}

	/**
	 * The content site's own images and external images keep VIP's domain.
	 */
	public function test_photon_domain_keeps_other_images() {
		update_blog_option( $this->media_site_id, 'home', 'http://media.example.test' );
		update_blog_option( $this->media_site_id, 'siteurl', 'http://media.example.test' );

		$this->assertSame( home_url(), apply_filters( 'jetpack_photon_domain', '', home_url( '/wp-content/uploads/local.jpg' ) ) );
		$this->assertSame( 'https://i0.wp.com', apply_filters( 'jetpack_photon_domain', 'https://i0.wp.com', 'https://images.example.net/photo.jpg' ) );
		$this->assertSame(
			'http://media.example.test',
			with_media_site(
				static function () {
					return A8C_Files_Utils::filter_photon_domain( '', 'http://media.example.test/wp-content/uploads/hub.jpg' );
				}
			)
		);
	}

	/**
	 * Runs code that reads attachment metadata on the content site.
	 *
	 * @param string $path Code to run.
	 * @param string $url  Media site image URL.
	 * @return string The code's output.
	 */
	private function run_unswitched_path( string $path, string $url ): string {
		switch ( $path ) {
			case 'fix_img_block_sizes':
				// Calls VIP's callback directly, as for a block without an `id` attribute.
				return ( new A8C_Files() )->fix_img_block_sizes( '<figure class="wp-block-image size-medium"><img src="' . esc_url( $url ) . '" class="wp-image-' . self::ID . '"/></figure>' );
			case 'image_downsize':
				return (string) image_downsize( self::ID, 'medium' )[0];
			case 'get_the_post_thumbnail':
				$post_id = self::factory()->post->create();
				update_post_meta( $post_id, '_thumbnail_id', self::ID );

				return get_the_post_thumbnail( $post_id, 'medium' );
			default:
				return wp_filter_content_tags( '<img src="' . esc_url( $url ) . '" class="size-medium wp-image-' . self::ID . '" />' );
		}
	}

	/**
	 * Returns the media site attachment's sizes.
	 *
	 * @return array[] Sizes keyed by name.
	 */
	private function get_media_site_sizes(): array {
		return with_media_site(
			static function () {
				return wp_get_attachment_metadata( self::ID )['sizes'];
			}
		);
	}

	/**
	 * Returns an Image block.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $size Image size.
	 * @param string $url  Image URL.
	 * @return string Block markup.
	 */
	private function image_block( int $id, string $size, string $url ): string {
		return sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"%2$s"} --><figure class="wp-block-image size-%2$s"><img src="%3$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
			$id,
			$size,
			esc_url( $url )
		);
	}

	/**
	 * Returns the width and height of each image, keyed by attachment ID.
	 *
	 * @param string $html Markup.
	 * @return array[] Width and height keyed by attachment ID.
	 */
	private function get_image_dimensions( string $html ): array {
		$dimensions = [];
		$image      = new WP_HTML_Tag_Processor( $html );
		while ( $image->next_tag( 'IMG' ) ) {
			preg_match( '/wp-image-(\d+)/', (string) $image->get_attribute( 'class' ), $id );
			$width  = $image->get_attribute( 'width' );
			$height = $image->get_attribute( 'height' );

			$dimensions[ (int) $id[1] ] = [ is_string( $width ) ? (int) $width : null, is_string( $height ) ? (int) $height : null ];
		}

		return $dimensions;
	}

	/**
	 * Counts site switches from now on.
	 *
	 * @return callable Returns the number of switches so far.
	 */
	private function count_switches(): callable {
		$count = 0;
		add_action(
			'switch_blog',
			static function () use ( &$count ) {
				++$count;
			}
		);

		return static function () use ( &$count ) {
			return $count;
		};
	}

	/**
	 * Marks an attachment ID as a local attachment on the content site.
	 *
	 * @param int $id Attachment ID.
	 */
	private function mark_local( int $id ) {
		add_filter(
			'network-media-library/is_media_site_attachment',
			function ( $is_media, $attachment_id, $site_id ) use ( $id ) {
				return $this->content_site_id === $site_id && $id === $attachment_id ? false : $is_media;
			},
			10,
			3
		);
	}

	/**
	 * Creates an image attachment on the media site, with metadata like the VIP files service stores.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $file   File path.
	 * @param int    $width  Image width.
	 * @param int    $height Image height.
	 * @return string Image URL.
	 */
	private function create_media_image( int $id = self::ID, string $file = '2024/01/hub.jpg', int $width = 2000, int $height = 1000 ): string {
		return with_media_site(
			function () use ( $id, $file, $width, $height ) {
				return $this->create_image( $id, $file, $width, $height );
			}
		);
	}

	/**
	 * Creates a 600×450 image attachment on the content site with the media site image's ID.
	 *
	 * @return string Image URL.
	 */
	private function create_local_image(): string {
		return $this->create_image( self::ID, '2024/01/local.jpg', 600, 450 );
	}

	/**
	 * Creates an image attachment on the current site.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $file   File path.
	 * @param int    $width  Image width.
	 * @param int    $height Image height.
	 * @return string Image URL.
	 */
	private function create_image( int $id, string $file, int $width, int $height ): string {
		$attachment_id = self::factory()->attachment->create(
			[
				'import_id'      => $id,
				'post_mime_type' => 'image/jpeg',
				'file'           => $file,
			]
		);
		$this->assertSame( $id, $attachment_id );
		wp_update_attachment_metadata(
			$attachment_id,
			[
				'width'  => $width,
				'height' => $height,
				'file'   => $file,
			]
		);

		return wp_get_attachment_url( $attachment_id );
	}
}
