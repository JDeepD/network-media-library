<?php
/**
 * Tests for Distributor compatibility.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use Distributor\Authentications\WordPressBasicAuth;
use Distributor\ExternalConnections\WordPressExternalConnection;
use Distributor\InternalConnections\NetworkSiteConnection;
use WP_HTML_Tag_Processor;
use WP_REST_Request;
use function Distributor\RestApi\get_pull_content_list;
use function Distributor\RestApi\process_distributor_attributes;
use function Distributor\Subscriptions\create_subscription;
use function Distributor\Subscriptions\send_notifications;
use function Distributor\Utils\prepare_media;
use function Network_Media_Library\get_missing_media_item;
use function Network_Media_Library\is_distributor_request;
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
	 * Media URLs that the stubbed HTTP requests downloaded.
	 *
	 * @var string[]
	 */
	private $downloads = [];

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
		$this->mark_local( $this->content_site_id, $local_id );
		$this->mark_target_copies_local();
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
		$this->mark_local( $this->target_site_id, $id );
		$this->mark_target_copies_local();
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
	 * Distributor's media items describe the media site's file for a shared ID, and mark a shared featured image that's
	 * also in the content as featured.
	 */
	public function test_media_items_use_media_site_file() {
		$id      = $this->create_upload();
		$url     = $this->create_media_image( $id );
		$post_id = $this->create_post( $this->image_block( $id, $url ), $id );

		$media = prepare_media( $post_id );

		$this->assertCount( 1, $media );
		$this->assertSame( $id, $media[0]['id'] );
		$this->assertSame( $url, $media[0]['source_url'] );
		$this->assertTrue( $media[0]['featured'] );
	}

	/**
	 * Data provider of what the media site has for an ID that a content site's own post also has.
	 *
	 * @return array[] Whether the media site has a post that isn't an attachment.
	 */
	public function data_missing_media_site_attachment() {
		return [
			'no post'                   => [ false ],
			'a post, not an attachment' => [ true ],
		];
	}

	/**
	 * A shared ID that the media site has no attachment for sends no data of the source site's post with the same ID.
	 *
	 * @dataProvider data_missing_media_site_attachment
	 *
	 * @param bool $media_site_post Whether the media site has a post that isn't an attachment with the ID.
	 */
	public function test_media_items_leave_out_local_post_missing_on_media_site( bool $media_site_post ) {
		$id = self::factory()->post->create(
			[
				'post_title'   => 'Connection credentials',
				'post_content' => 'Secret',
				'post_excerpt' => 'Secret',
				'post_status'  => 'private',
			]
		);
		update_post_meta( $id, 'dt_external_connection_auth', 'secret' );
		if ( $media_site_post ) {
			with_media_site(
				static function () use ( $id ) {
					self::factory()->post->create( [ 'import_id' => $id ] );
				}
			);
		}
		$post_id = $this->create_post( $this->image_block( $id, 'http://example.org/secret.jpg' ) );

		$this->assertSame( [ get_missing_media_item( $id ) ], prepare_media( $post_id ) );
	}

	/**
	 * Other `dt_media_item_formatted` callbacks run once for a shared item, with the media site's item.
	 */
	public function test_media_item_callbacks_run_once_for_shared_item() {
		$id   = $this->create_upload();
		$url  = $this->create_media_image( $id );
		$seen = [];
		add_filter(
			'dt_media_item_formatted',
			static function ( $media_item ) use ( &$seen ) {
				$seen[] = $media_item['source_url'];

				return $media_item;
			},
			10
		);
		$post_id = $this->create_post( $this->image_block( $id, $url ) );

		prepare_media( $post_id );

		$this->assertSame( [ $url ], $seen );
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
	 * Distributor's media lookup runs in the requests that distribute posts, and not in a visitor's page view.
	 */
	public function test_distributor_request_contexts() {
		$post_id = $this->create_post( '' );
		wp_set_current_user( 0 );
		$this->assertFalse( is_distributor_request(), 'A visitor\'s front-end request doesn\'t distribute posts.' );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertTrue( is_distributor_request(), 'Cron runs scheduled auto-distribution.' );
		remove_filter( 'wp_doing_cron', '__return_true' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertTrue( is_distributor_request(), 'The push menu pushes over AJAX.' );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$during_save = null;
		add_action(
			'wp_after_insert_post',
			static function () use ( &$during_save ) {
				$during_save = is_distributor_request();
			},
			1
		);
		do_action( 'wp_after_insert_post', $post_id, get_post( $post_id ), true, null );
		$this->assertTrue( $during_save, 'Saving a post updates its distributed copies and subscriptions.' );

		set_current_screen( 'edit-post' );
		$this->assertTrue( is_distributor_request(), 'The pull screen runs in the admin.' );
		set_current_screen( 'front' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertTrue( is_distributor_request(), 'A logged-in user can push from the front end.' );
	}

	/**
	 * A cron request without a user still hides a shared featured image from Distributor's media lookup.
	 */
	public function test_cron_media_lookup_leaves_out_shared_featured_image() {
		$this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->assertSame( [], prepare_media( $post_id ) );
	}

	/**
	 * Data provider of media handling settings.
	 *
	 * @return array[] Media handling setting.
	 */
	public function data_media_handling() {
		return [
			'featured' => [ 'featured' ],
			'attached' => [ 'attached' ],
		];
	}

	/**
	 * A shared featured image that's also in the content and that the target site treats as its own attachment ID is
	 * copied once.
	 *
	 * @dataProvider data_media_handling
	 *
	 * @param string $handling Media handling setting.
	 */
	public function test_copies_shared_featured_image_in_content_once_when_target_site_treats_it_as_local( string $handling ) {
		$this->set_target_media_handling( $handling );
		$id  = $this->create_media_upload();
		$url = $this->get_media_url( $id );
		$this->assertSame( $id, self::factory()->post->create( [ 'import_id' => $id ] ) );
		$this->mark_local( $this->target_site_id, $id );
		$this->mark_target_copies_local();
		$post_id = $this->create_post( $this->image_block( $id, $url ), $id );
		$sets    = [];
		add_filter(
			'dt_set_media_args',
			static function ( $args, $target_id, $media ) use ( &$sets ) {
				$sets[] = array_column( $media, 'featured', 'id' ) + [ 'count' => count( $media ) ];

				return $args;
			},
			10,
			3
		);

		$target_id = $this->distribute( 'push', $post_id );

		$this->assertSame( [ [ $id => true ] + [ 'count' => 1 ] ], $sets, 'Distributor should get one featured item for the image.' );
		$attachments = $this->get_target_attachments();
		$this->assertCount( 1, $attachments );
		$this->assertSame( $attachments[0], $this->get_target_thumbnail_id( $target_id ) );
	}

	/**
	 * With attached media handling, a shared image in the content that the target site treats as its own attachment ID
	 * is copied from the media site, also when the source site has no post with that ID.
	 *
	 * @dataProvider data_directions
	 *
	 * @param string $direction Push or pull.
	 */
	public function test_copies_shared_content_image_that_target_site_treats_as_local( string $direction ) {
		$this->set_target_media_handling( 'attached' );
		$id  = $this->create_media_upload();
		$url = $this->get_media_url( $id );
		$this->assertNull( get_post( $id ), 'The source site should have no post with the shared ID.' );
		$this->mark_local( $this->target_site_id, $id );
		$this->mark_target_copies_local();
		$post_id = $this->create_post( $this->image_block( $id, $url ) );

		$target_id = $this->distribute( $direction, $post_id );

		$attachments = $this->get_target_attachments();
		$this->assertCount( 1, $attachments );
		$content = $this->get_target_content( $target_id );
		$this->assertStringContainsString( sprintf( '"id":%d', $attachments[0] ), $content );
		$this->assertStringContainsString( 'wp-image-' . $attachments[0], $content );
		$this->assertStringNotContainsString( 'wp-image-' . $id . '"', $content );
		$this->assertSame( 0, $this->get_target_thumbnail_id( $target_id ) );
	}

	/**
	 * With featured image media handling, keeping a shared featured image doesn't remove and add it again.
	 */
	public function test_keeps_shared_featured_image_without_removing_it_first() {
		$this->create_media_image( 5000 );
		$local_id = self::factory()->attachment->create(
			[
				'post_mime_type' => 'image/jpeg',
				'file'           => '2024/01/local.jpg',
			]
		);
		$this->mark_local( $this->content_site_id, $local_id );
		$post_id   = $this->create_post( $this->image_block( $local_id, 'http://example.org/local.jpg' ), 5000 );
		$target_id = $this->distribute( 'push', $post_id );
		$deleted   = [];
		add_action(
			'deleted_post_meta',
			static function ( $meta_ids, $object_id, $meta_key ) use ( &$deleted ) {
				$deleted[] = $meta_key;
			},
			10,
			3
		);

		$this->distribute( 'push', $post_id, $target_id );

		$this->assertSame( 5000, $this->get_target_thumbnail_id( $target_id ) );
		$this->assertNotContains( '_thumbnail_id', $deleted );
	}

	/**
	 * Data provider of distributions to or from the media site.
	 *
	 * @return array[] Direction, and whether the media site is the source or the target.
	 */
	public function data_media_site_distributions() {
		return [
			'push from media site' => [ 'push', 'source' ],
			'pull from media site' => [ 'pull', 'source' ],
			'push to media site'   => [ 'push', 'target' ],
			'pull to media site'   => [ 'pull', 'target' ],
		];
	}

	/**
	 * A post distributed to or from the media site keeps its shared featured image ID.
	 *
	 * @dataProvider data_media_site_distributions
	 *
	 * @param string $direction Push or pull.
	 * @param string $role      Whether the media site is the source or the target.
	 */
	public function test_media_site_distribution_keeps_featured_image( string $direction, string $role ) {
		$this->create_media_image( 5000 );
		$source_site_id = 'source' === $role ? $this->media_site_id : $this->content_site_id;
		$target_site_id = 'target' === $role ? $this->media_site_id : $this->target_site_id;
		$post_id        = with_blog(
			$source_site_id,
			function () {
				return $this->create_post( '', 5000 );
			}
		);

		$target_id = $this->distribute( $direction, $post_id, 0, $source_site_id, $target_site_id );

		$this->assertSame( 5000, $this->get_target_thumbnail_id( $target_id, $target_site_id ) );
		$this->assertSame( [ 5000 ], $this->get_target_attachments( $this->media_site_id ) );
		$this->assertSame( [], $this->get_target_attachments() );
	}

	/**
	 * A post pushed to a site outside the network sends the media site's file for its shared featured image.
	 */
	public function test_external_push_sends_shared_featured_image() {
		$url     = $this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );
		$sent    = [];
		$this->mark_target_copies_local();
		$this->stub_external_site(
			function ( $args, $url ) use ( &$sent ) {
				if ( 'http://external.test/wp-json/wp/v2/types' === $url ) {
					return $this->http_response( [ 'post' => [ '_links' => [ 'wp:items' => [ [ 'href' => 'http://external.test/wp-json/wp/v2/posts' ] ] ] ] ] );
				}

				if ( 'http://external.test/wp-json/wp/v2/posts' === $url ) {
					$sent = $args['body'];

					return $this->http_response( [ 'id' => $this->receive_external_push( $args['body'] ) ] );
				}

				return false;
			}
		);

		$result = $this->get_external_connection( 'http://external.test/wp-json' )->push( $post_id );

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( '_thumbnail_id', $sent['distributor_meta'] );
		$this->assertCount( 1, $sent['distributor_media'] );
		$this->assertSame( $url, $sent['distributor_media'][0]['source_url'] );
		$this->assertTrue( $sent['distributor_media'][0]['featured'] );
		$this->assertSame( [ $url ], $this->downloads );
		$this->assert_target_featured_image_copied_from( (int) $result['id'], $url );
	}

	/**
	 * A post that a site outside the network pulls gets the media site's file for its shared featured image.
	 */
	public function test_external_pull_gets_shared_featured_image() {
		$url     = $this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );
		$this->mark_target_copies_local();
		$this->stub_pull_list();

		$target_id = $this->pull_from_external_connection( $post_id );

		$this->assertSame( [ $url ], $this->downloads );
		$this->assert_target_featured_image_copied_from( $target_id, $url );
	}

	/**
	 * A shared featured image that the media site doesn't have leaves a post pulled by a site outside the network
	 * without a featured image, instead of the shared ID.
	 */
	public function test_external_pull_leaves_out_missing_shared_featured_image() {
		$post_id = $this->create_post( '', 5000 );
		$this->stub_pull_list();

		$target_id = $this->pull_from_external_connection( $post_id );

		$this->assertSame( [], $this->downloads );
		$this->assertSame( 0, $this->get_target_thumbnail_id( $target_id ) );
	}

	/**
	 * A subscription update to a site outside the network sends the media site's file for a shared featured image.
	 */
	public function test_subscription_update_sends_shared_featured_image() {
		$url     = $this->create_media_image( 5000 );
		$post_id = $this->create_post( '', 5000 );
		$sent    = null;
		create_subscription( $post_id, 123, 'http://external.test/wp-json', 'signature' );
		$this->stub_external_site(
			function ( $args, $url ) use ( &$sent ) {
				if ( 'http://external.test/wp-json/wp/v2/dt_subscription/receive' !== $url ) {
					return false;
				}

				$sent = json_decode( $args['body'], true );

				return $this->http_response( [ 'updated' => true ] );
			}
		);

		send_notifications( $post_id );

		$this->assertArrayNotHasKey( '_thumbnail_id', $sent['post_data']['distributor_meta'] );
		$this->assertCount( 1, $sent['post_data']['distributor_media'] );
		$this->assertSame( $url, $sent['post_data']['distributor_media'][0]['source_url'] );
		$this->assertTrue( $sent['post_data']['distributor_media'][0]['featured'] );
	}

	/**
	 * Returns a connection to a WordPress site outside the network.
	 *
	 * @param string $url REST API root of the site.
	 * @return WordPressExternalConnection Connection.
	 */
	private function get_external_connection( string $url ): WordPressExternalConnection {
		return new WordPressExternalConnection( 'External site', $url, 123, new WordPressBasicAuth( [] ) );
	}

	/**
	 * Stubs HTTP requests to sites outside the network, and serves an image for media downloads.
	 *
	 * @param callable $handler Returns the response to a request, or false to make the request.
	 */
	private function stub_external_site( callable $handler ) {
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $handler ) {
				if ( ! empty( $args['filename'] ) && preg_match( '/\.jpg$/', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
					$this->downloads[] = $url;
					copy( DIR_TESTDATA . '/images/canola.jpg', $args['filename'] );

					return [
						'headers'  => [],
						'body'     => '',
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
						'cookies'  => [],
						'filename' => $args['filename'],
					];
				}

				$stubbed = $handler( $args, $url );

				return false === $stubbed ? $response : $stubbed;
			},
			10,
			3
		);
	}

	/**
	 * Returns an HTTP response with a JSON body.
	 *
	 * @param mixed $data Response data.
	 * @return array HTTP response.
	 */
	private function http_response( $data ): array {
		return [
			'headers'  => [],
			'body'     => wp_json_encode( $data ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Returns a request body as the receiving site decodes it.
	 *
	 * @param array $body Request body.
	 * @return array Decoded request body.
	 */
	private function decode_form_body( array $body ): array {
		// Distributor sends terms as `WP_Term` objects.
		parse_str( http_build_query( json_decode( wp_json_encode( $body ), true ) ), $decoded );

		return $decoded;
	}

	/**
	 * Handles a pushed post on the target site like Distributor's REST endpoint on a site outside the network.
	 *
	 * @param array $body Request body.
	 * @return int Target post ID.
	 */
	private function receive_external_push( array $body ): int {
		$params = $this->decode_form_body( $body );

		return with_blog(
			$this->target_site_id,
			static function () use ( $params ) {
				$post_id = self::factory()->post->create( [ 'post_title' => $params['title'] ?? '' ] );
				$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
				$request->set_body_params( $params );
				process_distributor_attributes( get_post( $post_id ), $request, true );

				return $post_id;
			}
		);
	}

	/**
	 * Stubs the pull list of the content site as a site outside the network.
	 */
	private function stub_pull_list() {
		$this->stub_external_site(
			function ( $args, $url ) {
				if ( 'http://content.test/wp-json/wp/v2/distributor/list-pull-content' !== $url ) {
					return false;
				}

				$params = $this->decode_form_body( $args['body'] );

				return with_blog(
					$this->content_site_id,
					function () use ( $params ) {
						$request = new WP_REST_Request( 'POST', '/wp/v2/distributor/list-pull-content' );
						$request->set_body_params( $params );

						return $this->http_response( get_pull_content_list( $request )->get_data() );
					}
				);
			}
		);
	}

	/**
	 * Pulls a post from the content site to the target site over an external connection.
	 *
	 * @param int $post_id Source post ID.
	 * @return int Target post ID.
	 */
	private function pull_from_external_connection( int $post_id ): int {
		return with_blog(
			$this->target_site_id,
			function () use ( $post_id ) {
				$result = $this->get_external_connection( 'http://content.test/wp-json' )->pull(
					[
						[
							'remote_post_id' => $post_id,
							'post_type'      => 'post',
						],
					]
				);
				$this->assertIsInt( $result[0] );

				return $result[0];
			}
		);
	}

	/**
	 * Asserts that a target post's featured image is a copy of a media site image.
	 *
	 * @param int    $target_id Target post ID.
	 * @param string $url       Media site image URL.
	 */
	private function assert_target_featured_image_copied_from( int $target_id, string $url ) {
		$attachments = $this->get_target_attachments();
		$this->assertCount( 1, $attachments );
		$this->assertSame( $attachments[0], $this->get_target_thumbnail_id( $target_id ) );
		$this->assertSame(
			[ $url, '5000' ],
			with_blog(
				$this->target_site_id,
				static function () use ( $attachments ) {
					return [ get_post_meta( $attachments[0], 'dt_original_media_url', true ), get_post_meta( $attachments[0], 'dt_original_media_id', true ) ];
				}
			)
		);
	}

	/**
	 * Marks an attachment ID as a site's own attachment.
	 *
	 * @param int $site_id       Site ID.
	 * @param int $attachment_id Attachment ID.
	 */
	private function mark_local( int $site_id, int $attachment_id ) {
		add_filter(
			'network-media-library/is_media_site_attachment',
			static function ( $is_media, $id, $current_site_id ) use ( $site_id, $attachment_id ) {
				return $site_id === $current_site_id && $attachment_id === $id ? false : $is_media;
			},
			10,
			3
		);
	}

	/**
	 * Marks the attachments that Distributor copies to the target site as that site's own attachments.
	 */
	private function mark_target_copies_local() {
		$copies = [];
		add_action(
			'add_attachment',
			function ( $attachment_id ) use ( &$copies ) {
				if ( get_current_blog_id() === $this->target_site_id ) {
					$copies[] = (int) $attachment_id;
				}
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			function ( $is_media, $attachment_id, $site_id ) use ( &$copies ) {
				return $this->target_site_id === $site_id && in_array( $attachment_id, $copies, true ) ? false : $is_media;
			},
			10,
			3
		);
	}

	/**
	 * Returns an Image block.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $url Image URL.
	 * @return string Block markup.
	 */
	private function image_block( int $id, string $url ): string {
		return sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
			$id,
			esc_url( $url )
		);
	}

	/**
	 * Pushes a post to the target site, or pulls it from there.
	 *
	 * @param string $direction      Push or pull.
	 * @param int    $post_id        Source post ID.
	 * @param int    $target_id      Target post ID to update.
	 * @param int    $source_site_id Source site ID. Default the content site.
	 * @param int    $target_site_id Target site ID. Default the target site.
	 * @return int Target post ID.
	 */
	private function distribute( string $direction, int $post_id, int $target_id = 0, int $source_site_id = 0, int $target_site_id = 0 ): int {
		if ( ! $source_site_id ) {
			$source_site_id = $this->content_site_id;
		}

		if ( ! $target_site_id ) {
			$target_site_id = $this->target_site_id;
		}

		if ( 'push' === $direction ) {
			return with_blog(
				$source_site_id,
				function () use ( $post_id, $target_id, $target_site_id ) {
					$connection = new NetworkSiteConnection( get_site( $target_site_id ) );
					$result     = $connection->push( $post_id, $target_id ? [ 'remote_post_id' => $target_id ] : [] );
					$this->assertIsArray( $result );

					return (int) $result['id'];
				}
			);
		}

		return with_blog(
			$target_site_id,
			function () use ( $post_id, $source_site_id ) {
				$connection = new NetworkSiteConnection( get_site( $source_site_id ) );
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
	 * Uploads an image to the media site, with an ID that no post on the other sites has.
	 *
	 * @return int Attachment ID.
	 */
	private function create_media_upload(): int {
		return with_media_site(
			function () {
				self::factory()->post->create( [ 'import_id' => 6000 ] );

				return $this->create_upload();
			}
		);
	}

	/**
	 * Returns the URL of a media site attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string Attachment URL.
	 */
	private function get_media_url( int $id ): string {
		return with_media_site(
			static function () use ( $id ) {
				return wp_get_attachment_url( $id );
			}
		);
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
	 * @param int $site_id Target site ID. Default the target site.
	 * @return int Featured image ID.
	 */
	private function get_target_thumbnail_id( int $post_id, int $site_id = 0 ): int {
		return (int) with_blog(
			$site_id ? $site_id : $this->target_site_id,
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
	 * @param int $site_id Site ID. Default the target site.
	 * @return int[] Attachment IDs.
	 */
	private function get_target_attachments( int $site_id = 0 ): array {
		return with_blog(
			$site_id ? $site_id : $this->target_site_id,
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
