<?php
/**
 * Tests for the REST media hooks.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use WP_REST_Request;
use WP_REST_Server;

/**
 * REST media tests.
 */
class Test_REST extends Multisite_Test_Case {

	/**
	 * A real REST media request switches and clears the local parent post.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_media_route_pre_dispatch_switches_to_media_site() {
		define( 'REST_REQUEST', true );

		$request = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$request->set_query_params( [ 'post' => 123 ] );

		$result = apply_filters( 'rest_pre_dispatch', null, new WP_REST_Server(), $request );

		try {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
			$this->assertNull( $request->get_param( 'post' ) );
			$this->assertNull( $result );
		} finally {
			restore_current_blog();
		}
	}
}
