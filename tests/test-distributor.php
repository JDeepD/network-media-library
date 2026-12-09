<?php
/**
 * Tests for Distributor compatibility.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use Distributor\InternalConnections\NetworkSiteConnection;
use WP_HTML_Tag_Processor;
use function Distributor\Utils\prepare_media;
use function Network_Media_Library\is_media_site_attachment;
use function Network_Media_Library\with_blog;
use function Network_Media_Library\with_media_site;

/**
 * Distributes posts from the content site to a second content site over Distributor's network connection.
 */
class Test_Distributor extends Multisite_Test_Case {

	/**
	 * The site that receives distributed posts.
	 *
	 * @var int
	 */
	private $target_site_id;

	/**
	 * Creates the target site and logs in a super admin.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! class_exists( NetworkSiteConnection::class ) ) {
			$this->markTestSkipped( 'Distributor is missing. Run bin/install-wp-tests.sh.' );
		}

		$this->target_site_id = self::factory()->blog->create();

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
	}

	/**
	 * Removes registered Distributor data.
	 */
	public function tear_down() {
		unset( $GLOBALS['distributor_registered_data']['nml_hero_image'] );

		parent::tear_down();
	}

	/**
	 * Data provider of distribution directions.
	 *
	 * @return array[] Directions.
	 */
	public function data_directions() {
		return [
			'push' => [ 'push' ],
			'pull' => [ 'pull' ],
		];
	}

	/**
	 * A shared featured image keeps its ID on the target post.
	 *
	 * @dataProvider data_directions
	 *
	 * @param string $direction Push or pull.
	 */
	public function test_keeps_shared_featured_image( string $direction ) {
		$this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );

		$target_id = $this->distribute( $direction, $post_id );

		$this->assertSame( 5000, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
		$this->assertSame( 5000, get_post_thumbnail_id( $post_id ), 'Featured image lookups outside Distributor should be unchanged.' );
	}

	/**
	 * A shared featured image isn't confused with a local attachment that has the same ID on the source site.
	 *
	 * @dataProvider data_directions
	 *
	 * @param string $direction Push or pull.
	 */
	public function test_keeps_shared_featured_image_with_colliding_local_attachment( string $direction ) {
		$id = $this->create_upload();
		$this->create_media_image( $id );
		$post_id = $this->create_post( '', $id );

		$target_id = $this->distribute( $direction, $post_id );

		$this->assertSame( $id, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments(), 'The local file should not be copied to the target site.' );
	}

	/**
	 * A shared featured image isn't confused with another local post that has the same ID on the source site.
	 *
	 * @dataProvider data_directions
	 *
	 * @param string $direction Push or pull.
	 */
	public function test_keeps_shared_featured_image_with_colliding_local_post( string $direction ) {
		$this->create_media_image( 5000 );
		self::factory()->post->create( [ 'import_id' => 5000 ] );
		$post_id = $this->create_post( '', 5000 );

		$target_id = $this->distribute( $direction, $post_id );

		$this->assertSame( 5000, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * A post pushed from the media site keeps its featured image ID.
	 */
	public function test_push_from_media_site_keeps_featured_image() {
		$this->create_media_image( 5000 );

		$target_id = with_media_site(
			function () {
				$post_id = $this->create_post( '', 5000 );

				return $this->distribute( 'push', $post_id );
			}
		);

		$this->assertSame( 5000, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * Updating a distributed post replaces or removes its shared featured image.
	 */
	public function test_update_changes_and_removes_shared_featured_image() {
		$this->create_media_image( 5000 );
		$this->create_media_image( 5001 );
		$post_id   = $this->create_post( '', 5000 );
		$target_id = $this->distribute( 'push', $post_id );

		update_post_meta( $post_id, '_thumbnail_id', 5001 );
		$this->distribute( 'push', $post_id, $target_id );
		$this->assertSame( 5001, $this->get_target_thumbnail_id( $target_id ) );

		delete_post_meta( $post_id, '_thumbnail_id' );
		$this->distribute( 'push', $post_id, $target_id );
		$this->assertSame( 0, $this->get_target_thumbnail_id( $target_id ) );
	}

	/**
	 * With attached media handling, shared images in the content keep their IDs and URLs.
	 *
	 * @dataProvider data_directions
	 *
	 * @param string $direction Push or pull.
	 */
	public function test_attached_media_keeps_shared_image_block( string $direction ) {
		$this->set_target_media_handling( 'attached' );
		$id      = $this->create_upload();
		$url     = $this->create_media_image( $id );
		$content = sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
			$id,
			esc_url( $url )
		);
		$post_id = $this->create_post( $content, $id );

		$target_id = $this->distribute( $direction, $post_id );

		$this->assertSame( $content, $this->get_target_content( $target_id ) );
		$this->assertSame( $id, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * With attached media handling, shared images in classic content keep their IDs and URLs.
	 */
	public function test_attached_media_keeps_shared_classic_image() {
		$this->set_target_media_handling( 'attached' );
		$id      = $this->create_upload();
		$url     = $this->create_media_image( $id );
		$content = sprintf( '<p><img src="%1$s" alt="" class="alignnone size-large wp-image-%2$d" /></p>', esc_url( $url ), $id );
		$post_id = $this->create_post( $content );

		$target_id = $this->distribute( 'push', $post_id );

		// Distributor sends classic content rendered, with the shared image's dimensions.
		$image = new WP_HTML_Tag_Processor( $this->get_target_content( $target_id ) );
		$this->assertTrue( $image->next_tag( 'IMG' ) );
		$this->assertSame( $url, $image->get_attribute( 'src' ) );
		$this->assertSame( "alignnone size-large wp-image-$id", $image->get_attribute( 'class' ) );
		$this->assertSame( [ '1200', '800' ], [ $image->get_attribute( 'width' ), $image->get_attribute( 'height' ) ] );
		$this->assertSame( 0, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * Distributor copies a legacy local featured image to the target site as usual.
	 */
	public function test_copies_legacy_local_featured_image() {
		$local_id = $this->create_upload();
		$this->create_media_image( $local_id );
		add_filter(
			'network-media-library/is_media_site_attachment',
			function ( $is_media, $attachment_id, $site_id ) use ( $local_id ) {
				if ( $this->content_site_id === $site_id && $local_id === $attachment_id ) {
					return false;
				}

				// Copies on the target site are that site's own attachments.
				if ( $this->target_site_id === $site_id && get_post_meta( $attachment_id, 'dt_original_media_id', true ) ) {
					return false;
				}

				return $is_media;
			},
			10,
			3
		);
		$post_id = $this->create_post( '', $local_id );

		$target_id = $this->distribute( 'push', $post_id );

		$attachments = $this->get_target_attachments();
		$this->assertCount( 1, $attachments );
		$this->assertSame( $attachments[0], $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame(
			(string) $local_id,
			with_blog(
				$this->target_site_id,
				static function () use ( $attachments ) {
					return get_post_meta( $attachments[0], 'dt_original_media_id', true );
				}
			)
		);
	}

	/**
	 * A shared featured image that the target site treats as its own attachment ID is copied from the media site.
	 */
	public function test_copies_shared_featured_image_that_target_site_treats_as_local() {
		$id = with_media_site(
			function () {
				return $this->create_upload();
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			function ( $is_media, $attachment_id, $site_id ) use ( $id ) {
				if ( $this->target_site_id !== $site_id ) {
					return $is_media;
				}

				return $is_media && $id !== $attachment_id && ! get_post_meta( $attachment_id, 'dt_original_media_id', true );
			},
			10,
			3
		);
		$post_id = $this->create_post( '', $id );

		$target_id = $this->distribute( 'push', $post_id );

		$attachments = $this->get_target_attachments();
		$this->assertCount( 1, $attachments );
		$this->assertSame( $attachments[0], $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame(
			(string) $id,
			with_blog(
				$this->target_site_id,
				static function () use ( $attachments ) {
					return get_post_meta( $attachments[0], 'dt_original_media_id', true );
				}
			)
		);
	}

	/**
	 * Distributor's media items describe the media site's file for a shared ID, and leave out a shared featured image.
	 */
	public function test_media_items_use_media_site_file() {
		$id      = $this->create_upload();
		$url     = $this->create_media_image( $id );
		$post_id = $this->create_post( sprintf( '<!-- wp:image {"id":%d} --><figure class="wp-block-image"><img src="" alt=""/></figure><!-- /wp:image -->', $id ), $id );

		$media = prepare_media( $post_id );

		$this->assertCount( 1, $media );
		$this->assertSame( $id, $media[0]['id'] );
		$this->assertSame( $url, $media[0]['source_url'] );
		$this->assertFalse( $media[0]['featured'] );
	}

	/**
	 * Distributor doesn't look up a shared featured image on the source site.
	 */
	public function test_media_items_leave_out_shared_featured_image() {
		$this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );

		$this->assertSame( [], prepare_media( $post_id ) );
	}

	/**
	 * Registered data that keeps shared IDs, as described in the documentation, keeps a shared ID in post meta.
	 */
	public function test_registered_media_data_can_keep_shared_id() {
		distributor_register_data(
			'nml_hero_image',
			[
				'location'           => 'post_meta',
				'attributes'         => [ 'meta_key' => 'hero_image_id' ],
				'pre_distribute_cb'  => static function ( $media_id, $source_post_id ) {
					if ( is_media_site_attachment( $media_id ) ) {
						return [];
					}

					return distributor_media_pre_distribute_callback( $media_id, $source_post_id );
				},
				'post_distribute_cb' => 'distributor_media_post_distribute_callback',
			]
		);
		$id = $this->create_upload();
		$this->create_media_image( $id );
		$post_id = $this->create_post( '' );
		update_post_meta( $post_id, 'hero_image_id', $id );

		$target_id = $this->distribute( 'push', $post_id );

		$this->assertSame(
			(string) $id,
			with_blog(
				$this->target_site_id,
				static function () use ( $target_id ) {
					return get_post_meta( $target_id, 'hero_image_id', true );
				}
			)
		);
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * Pushes a post to the target site, or pulls it from there.
	 *
	 * @param string $direction Push or pull.
	 * @param int    $post_id   Source post ID.
	 * @param int    $target_id Target post ID to update.
	 * @return int Target post ID.
	 */
	private function distribute( string $direction, int $post_id, int $target_id = 0 ): int {
		if ( 'push' === $direction ) {
			$connection = new NetworkSiteConnection( get_site( $this->target_site_id ) );
			$result     = $connection->push( $post_id, $target_id ? [ 'remote_post_id' => $target_id ] : [] );
			$this->assertIsArray( $result );

			return (int) $result['id'];
		}

		return with_blog(
			$this->target_site_id,
			function () use ( $post_id ) {
				$connection = new NetworkSiteConnection( get_site( $this->content_site_id ) );
				$result     = $connection->pull( [ [ 'remote_post_id' => $post_id ] ] );
				$this->assertIsInt( $result[0] );

				return $result[0];
			}
		);
	}

	/**
	 * Creates a published post on the content site.
	 *
	 * @param string $content      Post content.
	 * @param int    $thumbnail_id Featured image ID.
	 * @return int Post ID.
	 */
	private function create_post( string $content, int $thumbnail_id = 0 ): int {
		$post_id = self::factory()->post->create(
			[
				'post_content' => $content,
				'post_status'  => 'publish',
			]
		);
		if ( $thumbnail_id ) {
			update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
		}

		return $post_id;
	}

	/**
	 * Uploads an image to the current site, so Distributor can copy its file.
	 *
	 * @return int Attachment ID.
	 */
	private function create_upload(): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Creates an image attachment on the media site.
	 *
	 * @param int $id Attachment ID.
	 * @return string Image URL.
	 */
	private function create_media_image( int $id ): string {
		return with_media_site(
			function () use ( $id ) {
				$attachment_id = self::factory()->attachment->create(
					[
						'import_id'      => $id,
						'post_mime_type' => 'image/jpeg',
						'file'           => "2024/01/shared-$id.jpg",
					]
				);
				$this->assertSame( $id, $attachment_id );
				wp_update_attachment_metadata(
					$attachment_id,
					[
						'width'  => 1200,
						'height' => 800,
						'file'   => "2024/01/shared-$id.jpg",
					]
				);

				return wp_get_attachment_url( $attachment_id );
			}
		);
	}

	/**
	 * Sets Distributor's media handling on the target site.
	 *
	 * @param string $handling Either `featured` or `attached`.
	 */
	private function set_target_media_handling( string $handling ) {
		update_blog_option( $this->target_site_id, 'dt_settings', [ 'media_handling' => $handling ] );
	}

	/**
	 * Returns the featured image ID stored on a target post.
	 *
	 * @param int $post_id Target post ID.
	 * @return int Featured image ID.
	 */
	private function get_target_thumbnail_id( int $post_id ): int {
		return (int) with_blog(
			$this->target_site_id,
			static function () use ( $post_id ) {
				return get_post_meta( $post_id, '_thumbnail_id', true );
			}
		);
	}

	/**
	 * Returns the content of a target post.
	 *
	 * @param int $post_id Target post ID.
	 * @return string Post content.
	 */
	private function get_target_content( int $post_id ): string {
		return with_blog(
			$this->target_site_id,
			static function () use ( $post_id ) {
				return get_post_field( 'post_content', $post_id, 'raw' );
			}
		);
	}

	/**
	 * Returns the IDs of the attachments on the target site.
	 *
	 * @return int[] Attachment IDs.
	 */
	private function get_target_attachments(): array {
		return with_blog(
			$this->target_site_id,
			static function () {
				return array_map(
					'intval',
					get_posts(
						[
							'post_type'   => 'attachment',
							'post_status' => 'any',
							'fields'      => 'ids',
							'numberposts' => -1,
						]
					)
				);
			}
		);
	}
}
