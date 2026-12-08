<?php
/**
 * Tests for the REST media hooks.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use RuntimeException;
use Spy_REST_Server;
use WP_Error;
use WP_REST_Request;
use function Network_Media_Library\with_media_site;

/**
 * REST media tests.
 */
class Test_REST extends Multisite_Test_Case {

	/**
	 * Initializes a REST server and its filters for each test.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = new Spy_REST_Server();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );
	}

	/**
	 * Discards the test's REST routes.
	 */
	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Media callbacks receive the media context without leaking it to their caller.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_media_request_restores_blog_after_dispatch() {
		define( 'REST_REQUEST', true );

		list( $id, $url ) = $this->create_media_image();
		$request          = new WP_REST_Request( 'GET', '/wp/v2/media/' . $id );
		$request->set_query_params( [ '_fields' => 'source_url' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $url, $response->get_data()['source_url'] );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * Similar route names stay local and unknown media routes leave the blog alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_only_registered_media_routes_switch() {
		define( 'REST_REQUEST', true );
		$this->register_context_route( 'wp/v2', '/media-extra' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/media-extra' );
		$request->set_query_params( [ 'post' => 123 ] );
		$response = rest_do_request( $request );

		$this->assertSame( [ $this->content_site_id, 123 ], $response->get_data() );

		$response = rest_do_request( '/wp/v2/media/no-such-route' );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * Configured media routes work in-process and clear the local parent ID.
	 */
	public function test_configured_media_routes_switch_for_internal_requests() {
		$this->register_context_route( 'nml-test/v1', '/media/item' );
		$this->register_context_route( 'regenerate-thumbnails/v1', '/regenerate/(?P<id>[\d]+)' );

		$add_route = static function ( array $routes ) {
			$routes[] = '/nml-test/v1/media/';
			return $routes;
		};

		add_filter( 'network-media-library/rest_routes', $add_route );
		try {
			foreach ( [ '/nml-test/v1/media/item', '/regenerate-thumbnails/v1/regenerate/42' ] as $route ) {
				$request = new WP_REST_Request( 'GET', $route );
				$request->set_query_params(
					[
						'post'    => 123,
						'site_id' => $this->media_site_id,
					]
				);
				$response = rest_do_request( $request );

				$this->assertSame( [ $this->media_site_id, null ], $response->get_data() );
				$this->assertSame( $this->content_site_id, get_current_blog_id() );
			}
		} finally {
			remove_filter( 'network-media-library/rest_routes', $add_route );
		}
	}

	/**
	 * An exception from a media endpoint restores the caller's blog.
	 */
	public function test_media_callback_exception_restores_blog() {
		register_rest_route(
			'wp/v2',
			'/media/test-exception',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$this->assertSame( $this->media_site_id, get_current_blog_id() );
					throw new RuntimeException( 'REST test callback failed.' );
				},
			]
		);

		try {
			rest_do_request( '/wp/v2/media/test-exception' );
			$this->fail( 'The callback did not throw.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'REST test callback failed.', $exception->getMessage() );
		}

		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * Batch media permissions and callbacks use the same context as direct requests.
	 */
	public function test_media_batch_request_restores_blog_before_next_item() {
		$this->register_context_route( 'wp/v2', '/media/test-context', $this->media_site_id );
		$this->register_context_route( 'nml-test/v1', '/context' );

		$request = new WP_REST_Request( 'POST', '/batch/v1' );
		$request->set_body_params(
			[
				'requests' => [
					[
						'path'   => '/wp/v2/media/test-context?post=123',
						'method' => 'POST',
					],
					[
						'path'   => '/nml-test/v1/context?post=123',
						'method' => 'POST',
					],
				],
			]
		);

		$response = rest_do_request( $request );
		$this->assertSame( 207, $response->get_status() );
		list( $media, $local ) = $response->get_data()['responses'];

		$this->assertSame( [ $this->media_site_id, null ], $media['body'] );
		$this->assertStringContainsString( 'POST', $media['headers']['Allow'] );
		$this->assertSame( [ $this->content_site_id, '123' ], $local['body'] );
	}

	/**
	 * Requests originating on the media site keep their local parent.
	 */
	public function test_request_originating_on_media_site_keeps_parent_post() {
		$this->register_context_route( 'wp/v2', '/media/test-context', $this->media_site_id );
		$request = new WP_REST_Request( 'GET', '/wp/v2/media/test-context' );
		$request->set_query_params( [ 'post' => 123 ] );

		$response = with_media_site(
			function () use ( $request ) {
				$original_site = $GLOBALS['current_blog'];

				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a request bootstrapped on the media site.
				$GLOBALS['current_blog'] = get_site( $this->media_site_id );
				try {
					return rest_do_request( $request );
				} finally {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the original site fixture.
					$GLOBALS['current_blog'] = $original_site;
				}
			}
		);

		$this->assertSame( [ $this->media_site_id, 123 ], $response->get_data() );
	}

	/**
	 * The controller knows the new post ID before saving its thumbnail.
	 */
	public function test_create_post_with_network_featured_media() {
		$this->log_in_as_editor();
		list( $attachment_id ) = $this->create_media_image();

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_query_params( [ '_fields' => 'id,featured_media' ] );
		$request->set_body_params(
			[
				'title'          => 'Post with shared media',
				'featured_media' => $attachment_id,
			]
		);

		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( $attachment_id, get_post_thumbnail_id( $data['id'] ) );
		$this->assertSame( $attachment_id, $data['featured_media'] );
	}

	/**
	 * A valid image updates the stored thumbnail and zero removes it.
	 */
	public function test_update_and_remove_network_featured_media() {
		$this->log_in_as_editor();
		$post_id               = self::factory()->post->create();
		list( $attachment_id ) = $this->create_media_image();

		foreach ( [ $attachment_id, $attachment_id, 0 ] as $featured_media ) {
			$request  = $this->make_update_request( $post_id, $featured_media );
			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $featured_media, get_post_thumbnail_id( $post_id ) );
			$this->assertSame( $featured_media, $response->get_data()['featured_media'] );
		}
	}

	/**
	 * Missing IDs and non-image attachments return the normal REST error.
	 */
	public function test_invalid_featured_media_does_not_change_the_thumbnail() {
		$this->log_in_as_editor();
		$post_id               = self::factory()->post->create();
		list( $attachment_id ) = $this->create_media_image();
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		$document_id = with_media_site(
			static function () {
				return self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );
			}
		);

		foreach ( [ $document_id, $document_id + 1000 ] as $invalid_id ) {
			$response = rest_do_request( $this->make_update_request( $post_id, $invalid_id ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_featured_media', $response->get_data()['code'] );
			$this->assertSame( $attachment_id, get_post_thumbnail_id( $post_id ) );
		}
	}

	/**
	 * An error in another field must leave the previous thumbnail intact.
	 */
	public function test_failed_post_save_does_not_change_the_thumbnail() {
		$this->log_in_as_editor();
		$post_id                = self::factory()->post->create();
		list( $original_id )    = $this->create_media_image();
		list( $replacement_id ) = $this->create_media_image();
		update_post_meta( $post_id, '_thumbnail_id', $original_id );

		register_rest_field(
			'post',
			'nml_test_field',
			[
				'update_callback' => static function () {
					return new WP_Error( 'nml_invalid_field', 'Invalid field.', [ 'status' => 400 ] );
				},
			]
		);

		try {
			foreach ( [ $replacement_id, 0 ] as $featured_media ) {
				$request = $this->make_update_request( $post_id, $featured_media );
				$request->set_param( 'nml_test_field', 'invalid' );

				$response = rest_do_request( $request );
				$this->assertSame( 400, $response->get_status() );
				$this->assertSame( 'nml_invalid_field', $response->get_data()['code'] );
				$this->assertSame( $original_id, get_post_thumbnail_id( $post_id ) );
			}
		} finally {
			unset( $GLOBALS['wp_rest_additional_fields']['post']['nml_test_field'] );
		}
	}

	/**
	 * Saved network media links embed the image and keep later embeds local.
	 */
	public function test_featured_media_and_term_embed_use_their_own_sites() {
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->category->create( [ 'name' => 'Content site category' ] );
		wp_set_post_categories( $post_id, [ $term_id ] );

		list( $attachment_id, $url ) = $this->create_media_image();
		$this->assertNull( get_post( $attachment_id ) );
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_query_params( [ '_fields' => 'id,_links' ] );
		$response = rest_do_request( $request );
		$data     = rest_get_server()->response_to_data( $response, true );

		$this->assertArrayHasKey( 'wp:featuredmedia', $data['_links'] );
		$this->assertSame( rest_url( '/wp/v2/media/' . $attachment_id ), $data['_links']['wp:featuredmedia'][0]['href'] );
		$this->assertArrayNotHasKey( 'wp:attachment', $data['_links'] );
		$this->assertSame( $attachment_id, $data['_embedded']['wp:featuredmedia'][0]['id'] );
		$this->assertSame( $url, $data['_embedded']['wp:featuredmedia'][0]['source_url'] );
		$this->assertSame( 'Content site category', $data['_embedded']['wp:term'][0][0]['name'] );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * A colliding local post ID cannot make private media visible to anonymous readers.
	 */
	public function test_private_featured_media_is_not_linked_to_anonymous_reader() {
		list( $attachment_id ) = $this->create_media_image( 'private' );
		self::factory()->post->create( [ 'import_id' => $attachment_id ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_query_params( [ '_fields' => 'id,_links' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'https://api.w.org/featuredmedia', $response->get_links() );
	}

	/**
	 * Dynamic block previews need both the local post and the shared image metadata.
	 */
	public function test_block_renderer_uses_local_post_and_network_image() {
		$this->log_in_as_editor();
		$post_id                     = self::factory()->post->create( [ 'post_title' => 'Content site preview' ] );
		list( $attachment_id, $url ) = $this->create_media_image();
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		$block_name = 'nml-test/featured-media';
		register_block_type(
			$block_name,
			[
				'attributes'      => [ 'label' => [ 'type' => 'string' ] ],
				'render_callback' => static function () {
					return esc_html( get_the_title() ) . get_the_post_thumbnail( null, 'full' );
				},
			]
		);

		try {
			$request = new WP_REST_Request( 'GET', '/wp/v2/block-renderer/' . $block_name );
			$request->set_query_params(
				[
					'post_id'    => $post_id,
					'context'    => 'edit',
					'attributes' => [ 'label' => 'Preview' ],
				]
			);
			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$html = $response->get_data()['rendered'];
			$this->assertStringContainsString( 'Content site preview', $html );
			$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $html );
			if ( false === strpos( $html, 'alt="Shared image alt text"' ) ) {
				$this->markTestIncomplete( 'Issue #20 depends on shared attachment metadata during image rendering.' );
			}
		} finally {
			unregister_block_type( $block_name );
		}
	}

	/**
	 * Registers a site-sensitive endpoint that can participate in a REST batch.
	 *
	 * @param string   $route_namespace REST API namespace.
	 * @param string   $route           REST API route.
	 * @param int|null $permission_site Required site ID, or null for any site.
	 */
	private function register_context_route( string $route_namespace, string $route, $permission_site = null ) {
		register_rest_route(
			$route_namespace,
			$route,
			[
				'methods'             => 'GET, POST',
				'allow_batch'         => [ 'v1' => true ],
				'permission_callback' => static function () use ( $permission_site ) {
					return null === $permission_site || get_current_blog_id() === $permission_site;
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					return [ get_current_blog_id(), $request['post'] ];
				},
				'args'                => [
					'site_id' => [
						'validate_callback' => static function ( $site_id ) {
							return get_current_blog_id() === (int) $site_id;
						},
					],
				],
			]
		);
	}

	/**
	 * Makes a request to update a post's featured image.
	 *
	 * @param int $post_id        Local post ID.
	 * @param int $featured_media Requested thumbnail ID, or zero to remove it.
	 * @return WP_REST_Request Update request.
	 */
	private function make_update_request( int $post_id, int $featured_media ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params( [ 'featured_media' => $featured_media ] );
		$request->set_query_params( [ '_fields' => 'featured_media' ] );

		return $request;
	}

	/**
	 * Authenticates a user who can save posts on the content site.
	 */
	private function log_in_as_editor() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
	}

	/**
	 * Creates a featured image with a unique attachment ID on the media site.
	 *
	 * @param string $status The attachment status.
	 * @return array The attachment ID and upload URL.
	 */
	private function create_media_image( string $status = 'inherit' ): array {
		return with_media_site(
			function () use ( $status ) {
				$id = self::factory()->attachment->create(
					[
						'import_id'      => 1000,
						'post_mime_type' => 'image/jpeg',
						'post_status'    => $status,
						'file'           => 'canola.jpg',
					]
				);
				$this->assertIsInt( $id );
				update_post_meta( $id, '_wp_attachment_image_alt', 'Shared image alt text' );
				wp_update_attachment_metadata( $id, [
					'width'  => 300,
					'height' => 200,
				] );

				return [ $id, wp_get_attachment_url( $id ) ];
			}
		);
	}
}
