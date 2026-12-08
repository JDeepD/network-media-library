<?php
/**
 * REST API media routes and featured images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Error;
use WP_Post;
use WP_REST_Attachments_Controller;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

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
 * Detects single-item requests for a legacy attachment stored on the content site.
 *
 * @param WP_REST_Request $request REST request.
 * @return bool Whether the core media item route should stay local.
 */
function is_local_rest_media_item( WP_REST_Request $request ): bool {
	if ( ! preg_match( '~^/wp/v2/media/([0-9]+)(?:/|$)~i', $request->get_route(), $matches ) ) {
		return false;
	}

	$attachment_id = (int) ( $request['id'] ?? $matches[1] );
	return $attachment_id > 0 && ! is_media_site_attachment( $attachment_id );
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
	if ( null === $result && get_current_blog_id() !== get_site_id()
		&& matches_media_rest_route( $request->get_route(), get_media_rest_routes() )
		&& ! is_local_rest_media_item( $request ) ) {
		unset( $request['post'] );

		if ( '/wp/v2/media' === strtolower( rtrim( $request->get_route(), '/' ) ) ) {
			unset( $request['parent'], $request['parent_exclude'] );
		}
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
	$attachment_callback = is_array( $callback ) && $callback[0] instanceof WP_REST_Attachments_Controller;

	return static function ( ...$args ) use ( $callback, $clear_parent, $attachment_callback ) {
		// Parameter callbacks receive the request as their second argument.
		$request = $clear_parent ? $args[0] : $args[1];
		if ( get_current_blog_id() === get_site_id() || is_local_rest_media_item( $request ) ) {
			return $callback( ...$args );
		}

		if ( $clear_parent ) {
			// Batch handlers receive a different request object than pre-dispatch.
			unset( $request['post'] );
			if ( $attachment_callback ) {
				unset( $request['parent'], $request['parent_exclude'] );
			}
		}

		return with_media_site(
			static function () use ( $callback, $args, $attachment_callback ) {
				return $attachment_callback ? call_shared_rest_attachment_callback( $callback, $args ) : $callback( ...$args );
			}
		);
	};
}

/**
 * Adds the filters needed only while core handles a switched attachment request.
 *
 * @param callable $callback Attachment controller callback.
 * @param array    $args     Arguments to pass to the callback.
 * @return mixed Controller result.
 */
function call_shared_rest_attachment_callback( callable $callback, array $args ) {
	return with_restricted_cross_site_parent_read(
		static function () use ( $callback, $args ) {
			if ( 'get_items_permissions_check' === $callback[1] ) {
				$edit_context = static function ( array $caps, string $cap, int $user_id, array $context ): array {
					return 'edit_posts' === $cap ? allow_media_library_access( $caps, $cap, $user_id, $context, true ) : $caps;
				};

				add_filter( 'map_meta_cap', $edit_context, 10, 4 );
				try {
					return $callback( ...$args );
				} finally {
					remove_filter( 'map_meta_cap', $edit_context );
				}
			}

			$media_url = __NAMESPACE__ . '\filter_shared_rest_attachment_url';
			if ( false !== has_filter( 'rest_url', $media_url ) ) {
				return $callback( ...$args );
			}

			add_filter( 'rest_url', $media_url, 10, 4 );
			try {
				return $callback( ...$args );
			} finally {
				remove_filter( 'rest_url', $media_url );
			}
		}
	);
}

/**
 * Generates attachment REST URLs in the requesting site's permalink format.
 *
 * @param string   $url     Generated REST URL.
 * @param string   $path    REST route.
 * @param int|null $site_id Site requested by the caller.
 * @param string   $scheme URL scheme.
 * @return string Generated REST URL.
 */
function filter_shared_rest_attachment_url( string $url, string $path, $site_id, string $scheme ): string {
	$origin_site_id = get_cross_site_media_origin();

	if ( ! $origin_site_id || ( null !== $site_id && get_site_id() !== (int) $site_id )
		|| ! preg_match( '~^/wp/v2/(?:media(?:/[0-9]+)?|types/attachment)$~', $path ) ) {
		return $url;
	}

	return with_blog(
		$origin_site_id,
		static function () use ( $path, $scheme ) {
			return rest_url( $path, $scheme );
		}
	);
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
	if ( get_current_blog_id() === get_site_id() ) {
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
 * Identifies the registered post type for a post controller.
 *
 * @param WP_REST_Posts_Controller $controller REST post controller.
 * @return string Post type name, or an empty string if the controller is unregistered.
 */
function get_rest_controller_post_type( WP_REST_Posts_Controller $controller ): string {
	foreach ( get_post_types( [ 'show_in_rest' => true ], 'objects' ) as $post_type ) {
		if ( $controller === $post_type->get_rest_controller() ) {
			return $post_type->name;
		}
	}

	return '';
}

/**
 * Saves shared featured media when a REST post write completes.
 *
 * WordPress's thumbnail handler looks up attachments locally. Validate the
 * image in the media library and let WordPress complete the post write before
 * setting the thumbnail. The controller can then prepare its response normally.
 *
 * @param mixed           $result  Pre-calculated dispatch result, if any.
 * @param WP_REST_Request $request REST request.
 * @param string          $route   Matched route pattern.
 * @param array           $handler Matched route handler.
 * @return mixed REST response, error, or the original dispatch result.
 */
function dispatch_rest_post_with_featured_media( $result, WP_REST_Request $request, string $route, array $handler ) {
	if ( null !== $result || ! isset( $request['featured_media'], $handler['args']['featured_media'] ) || get_current_blog_id() === get_site_id() ) {
		return $result;
	}

	$callback = $handler['callback'];
	if ( ! is_array( $callback ) || ! $callback[0] instanceof WP_REST_Posts_Controller
		|| ! in_array( $callback[1], [ 'create_item', 'update_item' ], true ) ) {
		return $result;
	}

	$post_type = get_rest_controller_post_type( $callback[0] );
	if ( ! $post_type ) {
		return $result;
	}

	$featured_media = (int) $request['featured_media'];
	if ( $featured_media > 0 && ! is_media_site_attachment( $featured_media ) ) {
		return $result;
	}

	// Clearing a thumbnail never touches the media site; leave custom controller subclasses alone
	// so those omitting `rest_after_insert_{$post_type}` don't fail with 500, while still deferring
	// core's `WP_REST_Posts_Controller` removal until additional-field validation succeeds.
	if ( 0 === $featured_media && WP_REST_Posts_Controller::class !== get_class( $callback[0] ) ) {
		return $result;
	}

	if ( $featured_media && ! with_media_site(
		static function () use ( $featured_media ) {
			return $featured_media > 0 && 'attachment' === get_post_type( $featured_media )
				&& wp_get_attachment_image( $featured_media, 'thumbnail' );
		}
	) ) {
		return new WP_Error( 'rest_invalid_featured_media', __( 'Invalid featured media ID.' ), [ 'status' => 400 ] );
	}

	$save_hook_ran  = false;
	$save_thumbnail = static function ( WP_Post $post, WP_REST_Request $saved_request ) use ( $request, $featured_media, &$save_hook_ran ) {
		if ( $request !== $saved_request ) {
			return;
		}

		$save_hook_ran = true;
		$request->set_param( 'featured_media', $featured_media );
		if ( $featured_media ) {
			update_post_meta( $post->ID, '_thumbnail_id', $featured_media );
		} else {
			delete_post_thumbnail( $post );
		}
	};

	$hook = 'rest_after_insert_' . $post_type;
	add_action( $hook, $save_thumbnail, 0, 2 );
	try {
		$request->set_param( 'featured_media', null );
		$response = $callback( $request ) ?? new WP_REST_Response();
	} finally {
		remove_action( $hook, $save_thumbnail, 0 );
		$request->set_param( 'featured_media', $featured_media );
	}

	if ( ! $save_hook_ran && ! is_wp_error( $response ) ) {
		$status = rest_ensure_response( $response )->get_status();
		if ( $status >= 200 && $status < 300 ) {
			return new WP_Error(
				'rest_featured_media_not_saved',
				__( 'The REST controller did not save the featured media.', 'network-media-library' ),
				[ 'status' => 500 ]
			);
		}
	}

	return $response;
}
add_filter( 'rest_dispatch_request', __NAMESPACE__ . '\dispatch_rest_post_with_featured_media', PHP_INT_MAX, 4 );

/**
 * Keeps media embeds from resolving media-site post IDs on the content site.
 *
 * @param WP_REST_Response $response Attachment response.
 * @param WP_Post          $post     Media site attachment.
 * @return WP_REST_Response Attachment response.
 */
function filter_rest_attachment_links( $response, WP_Post $post ) {
	$origin_site_id = get_cross_site_media_origin();
	if ( ! $response instanceof WP_REST_Response || ! $origin_site_id ) {
		return $response;
	}

	$links = $response->get_links();

	// Authors are network users. Core resolves the embed on the requesting site.
	if ( ! empty( $links['author'] ) && $post->post_author ) {
		$route = '/wp/v2/users/' . $post->post_author;
		$href  = rest_url( $route );

		foreach ( $links['author'] as $link ) {
			if ( $href !== $link['href'] ) {
				continue;
			}

			// Generate the URL on the originating site so its permalink settings apply.
			$content_href = with_blog(
				$origin_site_id,
				static function () use ( $route ) {
					return rest_url( $route );
				}
			);
			$response->remove_link( 'author', $href );
			$response->add_link( 'author', $content_href, $link['attributes'] );
			break;
		}
	}

	// Replies and attachment taxonomy terms belong to the media site; disable embedding so plain permalinks cannot resolve local posts.
	foreach ( [ 'replies', 'https://api.w.org/term' ] as $relation ) {
		$response->remove_link( $relation );
		foreach ( $links[ $relation ] ?? [] as $link ) {
			$link['attributes']['embeddable'] = false;
			$response->add_link( $relation, $link['href'], $link['attributes'] );
		}
	}

	// The media site's parent post has no counterpart on the content site.
	$response->remove_link( 'https://api.w.org/attached-to' );

	return $response;
}
add_filter( 'rest_prepare_attachment', __NAMESPACE__ . '\filter_rest_attachment_links', 10, 2 );

/**
 * Stores or retrieves pre-resolved featured media routes for an active REST post collection dispatch.
 *
 * @param string             $action  One of `get`, `replace`, or `merge`.
 * @param int                $site_id Content site ID.
 * @param int                $user_id Current user ID.
 * @param array<int, string> $routes  Attachment ID to REST route map.
 * @return array<int, string> Previous or current routes for the site and user pair.
 */
function rest_featured_media_route_cache( string $action, int $site_id, int $user_id, array $routes = [] ): array {
	static $cache = [];

	$key      = $site_id . ':' . $user_id;
	$previous = $cache[ $key ] ?? [];

	if ( 'replace' === $action ) {
		if ( $routes ) {
			$cache[ $key ] = $routes;
		} else {
			unset( $cache[ $key ] );
		}
	} elseif ( 'merge' === $action && $routes ) {
		$cache[ $key ] = $routes + $previous;
	}

	return $previous;
}

/**
 * Resolves the REST route for a readable attachment on the media site.
 *
 * Caller must already be switched to the media site.
 *
 * @param int $attachment_id Attachment ID on the media site.
 * @return string REST route path, or an empty string if unreadable or missing.
 */
function resolve_shared_featured_media_route( int $attachment_id ): string {
	$attachment = get_post( $attachment_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type
		|| ( 'publish' !== get_post_status( $attachment ) && ! current_user_can( 'read_post', $attachment_id ) ) ) {
		return '';
	}

	return (string) rest_get_route_for_post( $attachment );
}

/**
 * Batch-primes and resolves shared featured media links once per REST post collection query.
 *
 * @param mixed           $result  Pre-calculated dispatch result, if any.
 * @param WP_REST_Request $request REST request.
 * @param string          $route   Matched route pattern.
 * @param array           $handler Matched route handler.
 * @return mixed REST response, error, or the original dispatch result.
 */
function dispatch_rest_post_collection_with_primed_media( $result, WP_REST_Request $request, string $route, array $handler ) {
	if ( null !== $result || $request->is_method( 'HEAD' ) || get_current_blog_id() === get_site_id() ) {
		return $result;
	}

	$callback = $handler['callback'] ?? null;
	if ( ! is_array( $callback ) || ! $callback[0] instanceof WP_REST_Posts_Controller
		|| $callback[0] instanceof WP_REST_Attachments_Controller || 'get_items' !== $callback[1] ) {
		return $result;
	}

	$post_type = get_rest_controller_post_type( $callback[0] );
	if ( ! $post_type || ! post_type_supports( $post_type, 'thumbnail' ) ) {
		return $result;
	}

	$origin_site_id = get_current_blog_id();
	$user_id        = get_current_user_id();
	$previous_cache = rest_featured_media_route_cache( 'get', $origin_site_id, $user_id );
	$query_hook     = "rest_{$post_type}_query";
	$prime_posts    = null;
	$attach_primer  = null;

	$prime_posts = static function ( $posts ) use ( $origin_site_id, $user_id, &$prime_posts ) {
		if ( get_current_blog_id() !== $origin_site_id ) {
			return $posts;
		}

		remove_filter( 'the_posts', $prime_posts, 10 );

		$post_ids = is_array( $posts ) ? get_post_ids( $posts ) : [];
		if ( ! $post_ids ) {
			return $posts;
		}

		update_postmeta_cache( $post_ids );

		$media_ids = [];
		foreach ( $post_ids as $post_id ) {
			$thumbnail_id = (int) get_post_thumbnail_id( $post_id );
			if ( is_media_site_attachment( $thumbnail_id ) ) {
				$media_ids[ $thumbnail_id ] = $thumbnail_id;
			}
		}

		if ( ! $media_ids ) {
			return $posts;
		}

		$media_id_list = array_values( $media_ids );
		$routes        = with_media_site(
			static function () use ( $media_id_list ): array {
				_prime_post_caches( $media_id_list, false, true );

				$parent_ids = [];
				foreach ( $media_id_list as $media_id ) {
					$attachment = get_post( $media_id );
					if ( $attachment && 'inherit' === $attachment->post_status && $attachment->post_parent > 0 ) {
						$parent_ids[] = (int) $attachment->post_parent;
					}
				}
				if ( $parent_ids ) {
					_prime_post_caches( array_values( array_unique( $parent_ids ) ), false, false );
				}

				$resolved = [];
				foreach ( $media_id_list as $media_id ) {
					$resolved[ $media_id ] = resolve_shared_featured_media_route( $media_id );
				}

				return $resolved;
			}
		);

		rest_featured_media_route_cache( 'merge', $origin_site_id, $user_id, $routes );

		return $posts;
	};

	$attach_primer = static function ( $args, $query_request ) use ( $request, $query_hook, &$attach_primer, $prime_posts ) {
		if ( $request === $query_request ) {
			remove_filter( $query_hook, $attach_primer, PHP_INT_MAX );
			add_filter( 'the_posts', $prime_posts, 10 );
		}

		return $args;
	};

	add_filter( $query_hook, $attach_primer, PHP_INT_MAX, 2 );
	try {
		return $callback( $request ) ?? new WP_REST_Response();
	} finally {
		remove_filter( $query_hook, $attach_primer, PHP_INT_MAX );
		remove_filter( 'the_posts', $prime_posts, 10 );
		rest_featured_media_route_cache( 'replace', $origin_site_id, $user_id, $previous_cache );
	}
}
add_filter( 'rest_dispatch_request', __NAMESPACE__ . '\dispatch_rest_post_collection_with_primed_media', PHP_INT_MAX, 4 );

/**
 * Registers link filters for REST-enabled post types.
 */
function add_rest_post_link_filters() {
	foreach ( get_post_types( [ 'show_in_rest' => true ] ) as $post_type ) {
		add_filter( "rest_prepare_{$post_type}", __NAMESPACE__ . '\filter_rest_post_links', 10, 2 );
	}
}
add_action( 'rest_api_init', __NAMESPACE__ . '\add_rest_post_link_filters', 99 );

/**
 * Resolves featured media links against the media site.
 *
 * @param WP_REST_Response $response Post response.
 * @param WP_Post          $post     Content site post.
 * @return WP_REST_Response Post response.
 */
function filter_rest_post_links( $response, WP_Post $post ) {
	if ( ! $response instanceof WP_REST_Response || get_current_blog_id() === get_site_id() || ! $response->get_links() ) {
		return $response;
	}

	// An attachment parent ID belongs to the media site and can collide with a local post ID.
	$response->remove_link( 'https://api.w.org/attachment' );

	$featured_media = (int) get_post_thumbnail_id( $post );
	if ( ! is_media_site_attachment( $featured_media ) ) {
		return $response;
	}

	$relation = 'https://api.w.org/featuredmedia';
	$response->remove_link( $relation );

	$cached = rest_featured_media_route_cache( 'get', get_current_blog_id(), get_current_user_id() );
	if ( array_key_exists( $featured_media, $cached ) ) {
		$route = $cached[ $featured_media ];
	} else {
		$route = with_media_site(
			static function () use ( $featured_media ) {
				return resolve_shared_featured_media_route( $featured_media );
			}
		);
	}

	if ( $route ) {
		$response->add_link( $relation, rest_url( $route ), [ 'embeddable' => true ] );
	}

	return $response;
}
