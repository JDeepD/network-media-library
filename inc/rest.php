<?php
/**
 * REST API media routes and featured images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_REST_Request;
use WP_REST_Server;

/**
 * Filters the pre-dispatch value of REST API requests in order to switch to the network media library site when querying media.
 *
 * @param mixed           $result  Response to replace the requested version with. Can be anything
 *                                 a normal endpoint can return, or null to not hijack the request.
 * @param WP_REST_Server  $server  Server instance.
 * @param WP_REST_Request $request Request used to generate the response.
 * @return mixed The pre-dispatch result.
 */
function filter_rest_pre_dispatch( $result, WP_REST_Server $server, WP_REST_Request $request ) {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return $result;
	}

	if ( is_media_site() ) {
		return $result;
	}

	/**
	 * Filters the REST route prefixes that switch to the media site.
	 *
	 * @param string[] $media_routes Prefixes matched against the requested route.
	 */
	$media_routes = apply_filters( 'network-media-library/rest_routes', [ '/wp/v2/media', '/regenerate-thumbnails/' ] );

	foreach ( $media_routes as $route ) {
		if ( 0 === strpos( $request->get_route(), $route ) ) {
			$request->set_param( 'post', null );
			switch_to_media_site();
			break;
		}
	}

	return $result;
}
add_filter( 'rest_pre_dispatch', __NAMESPACE__ . '\filter_rest_pre_dispatch', 0, 3 );

/**
 * Filter REST API responses for post saves which include featured_media
 * field and force the post meta update even if the id doesn't exist on the
 * current site.
 *
 * @param \WP_HTTP_Response|\WP_Error $response REST response.
 * @param array                       $handler  Route handler.
 * @param WP_REST_Request             $request  REST request.
 *
 * @return \WP_HTTP_Response|\WP_Error
 *
 * @wp-hook rest_request_after_callbacks
 */
function filter_rest_request_after_callbacks( $response, array $handler, WP_REST_Request $request ) {
	if ( is_media_site() ) {
		return $response;
	}

	$featured_image = (int) $request['featured_media'] ?? null;

	if ( $featured_image ) {
		$attachment = with_media_site(
			static function () use ( $featured_image ) {
				return get_post( $featured_image );
			}
		);

		$post_id = (int) $request['id'] ?? null;

		if ( $attachment ) {
			update_post_meta( $post_id, '_thumbnail_id', $featured_image );
		} else {
			delete_post_meta( $post_id, '_thumbnail_id' );
		}

		$data                   = $response->get_data();
		$data['featured_media'] = $featured_image;
		$response->set_data( $data );
	}

	return $response;
}
add_filter( 'rest_request_after_callbacks', __NAMESPACE__ . '\filter_rest_request_after_callbacks', 0, 3 );
