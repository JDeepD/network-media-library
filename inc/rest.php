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
 * Gets the media REST route prefixes.
 *
 * @return string[] Literal route prefixes.
 */
function get_media_rest_routes(): array {
	/**
	 * Filters the REST route prefixes that switch to the media site.
	 *
	 * Each prefix matches a registered route or its descendants at a slash
	 * boundary. Use literal paths without regex syntax. Case and trailing
	 * slashes are ignored.
	 *
	 * @param string[] $media_routes Media REST route prefixes.
	 */
	return apply_filters( 'network-media-library/rest_routes', [ '/wp/v2/media', '/regenerate-thumbnails/' ] );
}

/**
 * Checks whether a route is covered by the media REST prefixes.
 *
 * @param string   $route        A registered or requested route.
 * @param string[] $media_routes Literal route prefixes.
 * @return bool Whether the route is in the media library.
 */
function matches_media_rest_route( string $route, array $media_routes ): bool {
	foreach ( $media_routes as $prefix ) {
		$prefix = rtrim( $prefix, '/' );

		if ( '' !== $prefix && ( 0 === strcasecmp( $route, $prefix ) || 0 === stripos( $route, $prefix . '/' ) ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Clears the content site's parent post before WordPress validates media requests.
 *
 * @param mixed           $result  Pre-calculated dispatch result, if any.
 * @param WP_REST_Server  $server  REST server.
 * @param WP_REST_Request $request REST request.
 * @return mixed The pre-calculated dispatch result.
 */
function clear_rest_media_parent( $result, WP_REST_Server $server, WP_REST_Request $request ) {
	if ( null === $result && isset( $request['post'] ) && ! is_media_site()
		&& matches_media_rest_route( $request->get_route(), get_media_rest_routes() ) ) {
		unset( $request['post'] );
	}

	return $result;
}
add_filter( 'rest_pre_dispatch', __NAMESPACE__ . '\clear_rest_media_parent', 0, 3 );

/**
 * Wraps a media callback in the media site's context.
 *
 * @param callable $callback     Endpoint, permission, or parameter callback.
 * @param bool     $clear_parent Whether to remove the content site's parent post.
 * @return callable Scoped callback.
 */
function wrap_rest_media_callback( callable $callback, bool $clear_parent ): callable {
	return static function ( ...$args ) use ( $callback, $clear_parent ) {
		if ( $clear_parent ) {
			// Batch handlers receive a different request object than pre-dispatch.
			unset( $args[0]['post'] );
		}

		return with_media_site(
			static function () use ( $callback, $args ) {
				return $callback( ...$args );
			}
		);
	};
}

/**
 * Runs media endpoint callbacks and permission checks in the media library.
 *
 * A dispatch can return before invoking any callback. Scoping each switch to
 * the callable also covers batch requests and the Allow header's permission checks.
 *
 * @param array $endpoints Registered REST routes and handlers.
 * @return array REST routes with scoped media callbacks.
 */
function filter_rest_media_endpoints( array $endpoints ): array {
	if ( is_media_site() ) {
		return $endpoints;
	}

	$media_routes = get_media_rest_routes();

	foreach ( $endpoints as $route => $handlers ) {
		if ( ! matches_media_rest_route( $route, $media_routes ) ) {
			continue;
		}

		if ( isset( $handlers['callback'] ) ) {
			$handlers = [ $handlers ];
		}

		foreach ( $handlers as $index => $handler ) {
			if ( ! is_numeric( $index ) ) {
				continue;
			}

			foreach ( [ 'permission_callback', 'callback' ] as $key ) {
				if ( is_callable( $handler[ $key ] ?? null ) ) {
					$handlers[ $index ][ $key ] = wrap_rest_media_callback( $handler[ $key ], true );
				}
			}

			foreach ( $handler['args'] ?? [] as $param => $options ) {
				foreach ( [ 'validate_callback', 'sanitize_callback' ] as $key ) {
					$callback = $options[ $key ] ?? null;

					// Core's schema validation and sanitization do not require site data.
					if ( is_callable( $callback ) && ! in_array( $callback, [ 'rest_validate_request_arg', 'rest_sanitize_request_arg' ], true ) ) {
						$handlers[ $index ]['args'][ $param ][ $key ] = wrap_rest_media_callback( $callback, false );
					}
				}
			}
		}

		$endpoints[ $route ] = $handlers;
	}

	return $endpoints;
}
add_filter( 'rest_endpoints', __NAMESPACE__ . '\filter_rest_media_endpoints', PHP_INT_MAX );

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
