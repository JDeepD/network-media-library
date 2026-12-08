<?php
/**
 * REST post controller fixture for custom write loops.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use WP_REST_Posts_Controller;

/**
 * Saves the post with its own write loop and omits the REST insert hooks.
 */
class REST_Posts_Controller_Without_Save_Hook extends WP_REST_Posts_Controller {

	/**
	 * Updates the post title directly.
	 *
	 * @param \WP_REST_Request $request Update request.
	 * @return \WP_REST_Response|\WP_Error Update result.
	 */
	public function update_item( $request ) {
		$post_id = wp_update_post(
			[
				'ID'         => $request['id'],
				'post_title' => wp_slash( $request['title'] ),
			],
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return rest_ensure_response( [ 'id' => $post_id ] );
	}
}
