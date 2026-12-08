<?php
/**
 * Attachment images, featured images, galleries, and content images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;
use WP_Query;

/**
 * Returns whether rendering an attachment should switch to the network media library site.
 *
 * Requests on the media site never switch, so rendering there is unchanged.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool Whether to switch to the media site.
 */
function should_switch_for_attachment( $attachment_id ): bool {
	return ! is_media_site() && get_site_id() !== get_current_blog_id() && is_media_site_attachment( $attachment_id );
}

/**
 * Returns how many hooks are running.
 *
 * The filters and actions that core applies directly in one function call all run at the same depth, and the hooks
 * that their callbacks trigger run deeper. A hook at the same depth after an earlier one belongs to the same call.
 *
 * @return int Number of hooks running.
 */
function get_hook_depth(): int {
	return count( $GLOBALS['wp_current_filter'] );
}

/**
 * Downsizes images from the network media library site on the media site.
 *
 * Returning the media site's result stops core from looking up the attachment URL and metadata on the local site,
 * where the attachment doesn't exist. Callbacks that preempt `image_downsize`, such as the WordPress VIP resizer
 * (priority 5) and Jetpack's image CDN (priority 10), run inside this on the media site. Those that run before this
 * have also run once on the local site, because a filter can't stop the callbacks before it. The VIP resizer ignores
 * the value it's given and returns false for an image it can't find locally, so this runs last and replaces the
 * local result.
 *
 * Core has already called `wp_attachment_is_image()` on the local site before this filter, and offers no hook to
 * avoid that lookup.
 *
 * When the media site has no image to return, such as for a PDF without a preview, this returns false and core goes on
 * to downsize the ID on the local site, where it can find an unrelated attachment with the same ID.
 * `wp_get_attachment_image_src()` replaces that result afterwards; code that calls `image_downsize()` directly should
 * call `downsize_image()` instead.
 *
 * @param array|false  $downsize Whether to short-circuit the image downsize.
 * @param int          $id       Attachment ID for image.
 * @param string|int[] $size     Requested image size.
 * @return array|false Array of image data, or the unchanged value.
 */
function filter_image_downsize( $downsize, $id, $size ) {
	if ( ! should_switch_for_attachment( $id ) ) {
		return $downsize;
	}

	if ( advance_post_thumbnail_render( 'downsize', $id, $size ) ) {
		// The plugin renders this featured image on the media site, so core's local fetch only needs to finish quickly.
		return [ '', 0, 0, false ];
	}

	$image = with_media_site(
		static function () use ( $id, $size ) {
			// This filter runs again on the media site, where it returns early.
			return image_downsize( $id, $size );
		}
	);

	downsized_image( 'store', $id, $size, $image );

	return $image;
}
add_filter( 'image_downsize', __NAMESPACE__ . '\filter_image_downsize', PHP_INT_MAX, 3 );

/**
 * Stores the media site result of the latest `image_downsize()` call, or takes it back.
 *
 * `wp_get_attachment_image_src()` applies its filter right after `image_downsize()` returns, at the same hook depth,
 * so the filter can reuse the result for the same attachment and size instead of downsizing a second time.
 *
 * @param string       $action        Either `store` or `take`.
 * @param int          $attachment_id Attachment ID.
 * @param string|int[] $size          Image size.
 * @param array|false  $image         The downsized image to store.
 * @return array|null The stored image in an array, when taking one that matches; otherwise null.
 */
function downsized_image( string $action, $attachment_id, $size, $image = false ) {
	static $stored = null;

	$key = [ get_current_blog_id(), (int) $attachment_id, $size, get_hook_depth() ];

	if ( 'store' === $action ) {
		$stored = [
			'key'   => $key,
			'image' => $image,
		];

		return null;
	}

	$taken  = ( null !== $stored && $key === $stored['key'] ) ? [ $stored['image'] ] : null;
	$stored = null;

	return $taken;
}

/**
 * Filters the image src result so it comes from the network media library site.
 *
 * This applies the `wp_get_attachment_image_src` filter again on the media site, so its callbacks that read the
 * attachment run there too. It reuses the media site result of the `image_downsize` call just before it. It also
 * covers attachments that aren't images: core falls back to the local site when `image_downsize()` finds nothing,
 * where it can find a different attachment with the same ID or a generic icon.
 *
 * @param array|false  $image         Either array with src, width & height, icon src, or false.
 * @param int          $attachment_id Image attachment ID.
 * @param string|array $size          Size of image. Image size or array of width and height values.
 * @param bool         $icon          Whether the image should be treated as an icon.
 * @return array|false Either array with src, width & height, icon src, or false.
 */
function filter_wp_get_attachment_image_src( $image, $attachment_id, $size, $icon ) {
	if ( ! should_switch_for_attachment( $attachment_id ) ) {
		return $image;
	}

	if ( advance_post_thumbnail_render( 'src', $attachment_id, $size ) ) {
		// Core's local fetch of the featured image renders nothing; the plugin renders it on the media site.
		return false;
	}

	$downsized = downsized_image( 'take', $attachment_id, $size );

	return with_media_site(
		static function () use ( $attachment_id, $size, $icon, $downsized ) {
			// Core only changes the downsized image when there's none and an icon is wanted.
			if ( null !== $downsized && ( $downsized[0] || ! $icon ) ) {
				/** This filter is documented in wp-includes/media.php */
				return apply_filters( 'wp_get_attachment_image_src', $downsized[0], $attachment_id, $size, $icon );
			}

			// This filter runs again on the media site, where it returns early.
			return wp_get_attachment_image_src( $attachment_id, $size, $icon );
		}
	);
}
add_filter( 'wp_get_attachment_image_src', __NAMESPACE__ . '\filter_wp_get_attachment_image_src', 999, 4 );

/**
 * Starts rendering a featured image from the network media library site.
 *
 * Core reads the post and its `_thumbnail_id`, fires `begin_fetch_post_thumbnail_html`, and fetches the image with
 * `wp_get_attachment_image()` on the current site before it fires `end_fetch_post_thumbnail_html`. For an image on the
 * media site, the plugin lets that fetch skip its lookups and renders the image on the media site from the
 * `wp_get_attachment_image` filter, inside a callback that restores the site even when a callback throws. Everything
 * else, including the post lookups and the callbacks on both actions, runs on the current site.
 *
 * Before the first featured image of a running loop renders, the featured images of the loops running on the site
 * load in one batch.
 *
 * @param int          $post_id      The post ID.
 * @param int          $thumbnail_id The post thumbnail ID.
 * @param string|int[] $size         Requested image size.
 */
function begin_post_thumbnail( $post_id, $thumbnail_id, $size ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the action callback signature.
	if ( ! should_switch_for_attachment( $thumbnail_id ) ) {
		return;
	}

	prime_query_thumbnail_caches( get_running_loops() );

	$renders = post_thumbnail_renders();
	$depth   = get_hook_depth();

	// A render at this depth belongs to a fetch that ended with an exception.
	while ( $renders && end( $renders )['depth'] >= $depth ) {
		array_pop( $renders );
	}

	$renders[] = [
		'id'    => (int) $thumbnail_id,
		'size'  => $size,
		'site'  => get_current_blog_id(),
		'depth' => $depth,
		'step'  => 'downsize',
	];

	post_thumbnail_renders( $renders );
}
add_action( 'begin_fetch_post_thumbnail_html', __NAMESPACE__ . '\begin_post_thumbnail', PHP_INT_MAX, 3 );

/**
 * Renders a featured image from the network media library site in place of core's local fetch.
 *
 * This runs last, so other callbacks see the empty result of core's local fetch first and then run again with the
 * real image inside the media site render.
 *
 * @param string       $html          HTML img element or empty string on failure.
 * @param int          $attachment_id Image attachment ID.
 * @param string|int[] $size          Requested image size.
 * @param bool         $icon          Whether the image should be treated as an icon.
 * @param string|array $attr          Attributes for the image markup.
 * @return string HTML img element or empty string on failure.
 */
function filter_wp_get_attachment_image( $html, $attachment_id, $size, $icon, $attr ) {
	if ( ! advance_post_thumbnail_render( 'render', $attachment_id, $size ) ) {
		return $html;
	}

	return render_media_site_image( (int) $attachment_id, $size, (bool) $icon, $attr );
}
add_filter( 'wp_get_attachment_image', __NAMESPACE__ . '\filter_wp_get_attachment_image', PHP_INT_MAX, 5 );

/**
 * Notes the end of core's featured image fetch.
 *
 * A render that is still waiting for the `wp_get_attachment_image` filter, which WordPress 5.5 doesn't have, renders
 * from `post_thumbnail_html` instead. Any other render at this depth can't finish and is dropped.
 *
 * @param int          $post_id      The post ID.
 * @param int          $thumbnail_id The post thumbnail ID.
 * @param string|int[] $size         Requested image size.
 */
function end_post_thumbnail( $post_id, $thumbnail_id, $size ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the action callback signature.
	advance_post_thumbnail_render( 'end', $thumbnail_id, $size );
}
add_action( 'end_fetch_post_thumbnail_html', __NAMESPACE__ . '\end_post_thumbnail', PHP_INT_MIN, 3 );

/**
 * Renders a featured image from the network media library site when WordPress has no `wp_get_attachment_image` filter.
 *
 * In WordPress 5.5 nothing inside `wp_get_attachment_image()` receives the image attributes once the fetch skips its
 * lookups, so the image renders here, after the fetch. Core's `wp-post-image` class is added as core would; filters
 * that other plugins add only for the duration of the fetch don't apply.
 *
 * @param string       $html              The post thumbnail HTML.
 * @param int          $post_id           The post ID.
 * @param int          $post_thumbnail_id The post thumbnail ID, or 0 if there isn't one.
 * @param string|int[] $size              Requested image size.
 * @param string|array $attr              Query string or array of attributes.
 * @return string The post thumbnail HTML.
 */
function filter_post_thumbnail_html( $html, $post_id, $post_thumbnail_id, $size, $attr ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( ! advance_post_thumbnail_render( 'html', $post_thumbnail_id, $size ) ) {
		return $html;
	}

	add_filter( 'wp_get_attachment_image_attributes', '_wp_post_thumbnail_class_filter' );

	try {
		return render_media_site_image( (int) $post_thumbnail_id, $size, false, $attr );
	} finally {
		remove_filter( 'wp_get_attachment_image_attributes', '_wp_post_thumbnail_class_filter' );
	}
}
add_filter( 'post_thumbnail_html', __NAMESPACE__ . '\filter_post_thumbnail_html', PHP_INT_MIN, 5 );

/**
 * Renders an attachment image on the network media library site.
 *
 * Callbacks inside `wp_get_attachment_image()` run on the media site. One that needs data from the site the image is
 * shown on, such as another post's featured image, has to switch back to it.
 *
 * @param int          $attachment_id Image attachment ID.
 * @param string|int[] $size          Image size.
 * @param bool         $icon          Whether the image should be treated as an icon.
 * @param string|array $attr          Attributes for the image markup.
 * @return string HTML img element or empty string on failure.
 */
function render_media_site_image( int $attachment_id, $size, bool $icon, $attr ) {
	return with_media_site(
		static function () use ( $attachment_id, $size, $icon, $attr ) {
			return wp_get_attachment_image( $attachment_id, $size, $icon, $attr );
		}
	);
}

/**
 * Returns the featured image renders in progress, or replaces them.
 *
 * Each render holds the attachment ID, size, site and hook depth of the core fetch it belongs to, and the next step of
 * that fetch: `downsize`, `src`, `render`, and `html` in WordPress 5.5. A render deeper than the running hook belongs
 * to a fetch that has ended, normally or with an exception, so it's dropped.
 *
 * @param array[]|null $renders Renders to store, or null to read them.
 * @return array[] Renders in progress, innermost last.
 */
function post_thumbnail_renders( $renders = null ): array {
	static $stack = [];

	if ( null !== $renders ) {
		$stack = $renders;
	}

	$depth = get_hook_depth();

	while ( $stack && end( $stack )['depth'] > $depth ) {
		array_pop( $stack );
	}

	return $stack;
}

/**
 * Moves the innermost featured image render past a step of core's fetch, if the running hook is that step.
 *
 * Steps of one fetch run at the depth of its render, while hooks of a fetch nested in a callback run deeper and leave
 * it alone. A step at the same depth that doesn't match means core took another path, so the render is dropped.
 *
 * @param string       $step          The running step: `downsize`, `src`, `render`, `end` or `html`.
 * @param int          $attachment_id Attachment ID the step is for.
 * @param string|int[] $size          Image size the step is for.
 * @return bool Whether the step belongs to the render.
 */
function advance_post_thumbnail_render( string $step, $attachment_id, $size ): bool {
	$renders = post_thumbnail_renders();
	$render  = end( $renders );

	if ( ! $render || get_hook_depth() !== $render['depth'] ) {
		return false;
	}

	// The step each step expects, and the step that follows it.
	$steps = [
		'downsize' => [ 'downsize', 'src' ],
		'src'      => [ 'src', 'render' ],
		'render'   => [ 'render', '' ],
		'end'      => [ 'render', 'html' ],
		'html'     => [ 'html', '' ],
	];

	list( $expected, $next ) = $steps[ $step ];

	$matches = ( $expected === $render['step']
		&& (int) $attachment_id === $render['id']
		&& $size === $render['size']
		&& get_current_blog_id() === $render['site'] );

	array_pop( $renders );

	if ( $matches && $next ) {
		$render['step'] = $next;
		$renders[]      = $render;
	}

	post_thumbnail_renders( $renders );

	return $matches;
}

/**
 * Tracks a loop that starts, with the site it runs on.
 *
 * @param WP_Query $query The query.
 */
function start_loop( $query ) {
	running_loops( $query, true );
}
add_action( 'loop_start', __NAMESPACE__ . '\start_loop' );

/**
 * Stops tracking a loop that ends.
 *
 * @param WP_Query $query The query.
 */
function end_loop( $query ) {
	running_loops( $query, false );
}
add_action( 'loop_end', __NAMESPACE__ . '\end_loop' );

/**
 * Adds or removes a running loop, and returns the running loops.
 *
 * A loop that is left with `break` never fires `loop_end`, so it stays until its query is no longer in the loop.
 *
 * @param WP_Query|null $query   A query whose loop starts or ends, or null to read the loops.
 * @param bool          $running Whether the query's loop starts.
 * @return array[] Running loops, each with the query and the ID of the site it runs on, innermost last.
 */
function running_loops( $query = null, bool $running = false ): array {
	static $loops = [];

	if ( $query instanceof WP_Query ) {
		$loops = array_filter(
			$loops,
			static function ( $loop ) use ( $query ) {
				return $loop['query'] !== $query;
			}
		);

		if ( $running ) {
			$loops[] = [
				'query' => $query,
				'site'  => get_current_blog_id(),
			];
		}
	}

	$loops = array_values(
		array_filter(
			$loops,
			static function ( $loop ) {
				return $loop['query']->in_the_loop;
			}
		)
	);

	return $loops;
}

/**
 * Returns the queries whose loops are running on the current site.
 *
 * This covers the main loop, custom loops, nested loops, and blocks that loop over a query, such as Query Loop and,
 * from WordPress 7.1, Latest Posts. Posts listed without a loop, such as REST API collections, aren't covered.
 *
 * @return WP_Query[] Running queries, innermost last.
 */
function get_running_loops(): array {
	$site_id = get_current_blog_id();
	$queries = [];

	foreach ( running_loops() as $loop ) {
		if ( $site_id === $loop['site'] ) {
			$queries[] = $loop['query'];
		}
	}

	return $queries;
}

/**
 * Loads the featured images of a set of posts in one batch.
 *
 * Core's `update_post_thumbnail_cache()` looks for every featured image on the current site. This loads featured
 * images from the network media library site with one switch, and local ones from the current site. Featured images
 * in the main loop and in custom loops load automatically when the first one renders. Call this for posts that
 * are rendered outside a loop.
 *
 * @param WP_Query|WP_Post[]|int[] $posts A query, or posts or post IDs on the current site.
 */
function prime_post_thumbnail_caches( $posts ) {
	if ( $posts instanceof WP_Query ) {
		prime_query_thumbnail_caches( [ $posts ] );
	} else {
		load_post_thumbnails( get_post_ids( (array) $posts ) );
	}
}

/**
 * Loads the featured images of the posts of several queries in one batch.
 *
 * A query remembers the posts whose featured images it loaded, so it loads again only when it runs again with other
 * posts.
 *
 * @param WP_Query[] $queries Queries on the current site.
 */
function prime_query_thumbnail_caches( array $queries ) {
	$post_ids = [];
	$loaded   = [];

	foreach ( $queries as $query ) {
		$query_post_ids = get_post_ids( (array) $query->posts );
		$new_post_ids   = array_diff( $query_post_ids, (array) ( $query->network_media_library_thumbnail_post_ids ?? [] ) );

		if ( $new_post_ids ) {
			$post_ids = array_merge( $post_ids, $new_post_ids );
			$loaded[] = [ $query, $query_post_ids ];
		}
	}

	if ( ! $post_ids ) {
		return;
	}

	load_post_thumbnails( array_values( array_unique( $post_ids ) ) );

	foreach ( $loaded as list( $query, $query_post_ids ) ) {
		// Core primes featured images on the current site unless this is set. Blocks run update_post_thumbnail_cache()
		// on the current site before their loop, which sets it too.
		$query->thumbnails_cached = true;

		$query->network_media_library_thumbnail_post_ids = $query_post_ids;
	}
}

/**
 * Returns the IDs of a list of posts.
 *
 * @param WP_Post[]|int[] $posts Posts or post IDs.
 * @return int[] Post IDs.
 */
function get_post_ids( array $posts ): array {
	$post_ids = [];

	foreach ( $posts as $post ) {
		if ( is_object( $post ) && isset( $post->ID ) ) {
			$post_ids[] = (int) $post->ID;
		} elseif ( is_numeric( $post ) ) {
			$post_ids[] = (int) $post;
		}
	}

	return $post_ids;
}

/**
 * Loads posts and their featured images, from the media site for media site attachments, with one switch.
 *
 * @param int[] $post_ids Post IDs on the current site.
 */
function load_post_thumbnails( array $post_ids ) {
	_prime_post_caches( $post_ids, false, true );

	$local_ids  = [];
	$media_ids  = [];
	$is_on_site = ( get_site_id() === get_current_blog_id() );

	foreach ( $post_ids as $post_id ) {
		$thumbnail_id = (int) get_post_thumbnail_id( $post_id );

		if ( ! $thumbnail_id ) {
			continue;
		}

		if ( ! $is_on_site && is_media_site_attachment( $thumbnail_id ) ) {
			$media_ids[] = $thumbnail_id;
		} else {
			$local_ids[] = $thumbnail_id;
		}
	}

	if ( $local_ids ) {
		_prime_post_caches( array_unique( $local_ids ), false, true );
	}

	if ( $media_ids ) {
		with_media_site(
			static function () use ( $media_ids ) {
				_prime_post_caches( array_unique( $media_ids ), false, true );
			}
		);
	}
}

/**
 * Filters the default gallery shortcode output so it shows media from the network media library site.
 *
 * A gallery that lists its attachments renders on the local site when the `network-media-library/is_media_site_attachment`
 * filter marks every listed attachment as local. Otherwise the whole gallery renders on the media site, so a gallery
 * can't mix local and media site attachments.
 *
 * @param string       $output   The gallery output.
 * @param array|string $attr     Attributes of the gallery shortcode. WordPress 5.5 passes an empty string when there are none.
 * @param int          $instance Unique numeric ID of this gallery shortcode instance.
 * @return string The gallery output.
 */
function filter_post_gallery( string $output, $attr, int $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the filter callback signature.
	if ( is_array( $attr ) && ! empty( $attr['include'] ) ) {
		$attachment_ids = array_filter( wp_parse_id_list( $attr['include'] ), __NAMESPACE__ . '\is_media_site_attachment' );

		if ( ! $attachment_ids ) {
			return $output;
		}
	}

	remove_filter( 'post_gallery', __NAMESPACE__ . '\filter_post_gallery', 0 );

	try {
		return with_media_site(
			static function () use ( $attr ) {
				return gallery_shortcode( $attr );
			}
		);
	} finally {
		add_filter( 'post_gallery', __NAMESPACE__ . '\filter_post_gallery', 0, 3 );
	}
}
add_filter( 'post_gallery', __NAMESPACE__ . '\filter_post_gallery', 0, 3 );

/**
 * Adds width, height, srcset and sizes attributes to content images from the network media library site.
 *
 * Core's `wp_filter_content_tags()` looks up each `wp-image-{ID}` image on the current site, where an attachment from
 * the media site doesn't exist. This runs core's width and height, and srcset and sizes steps for those images on the
 * media site, with one switch for the content and one query for their attachments. Core's filter then finds these
 * attributes in place and skips the steps, and adds the loading attributes and runs `wp_content_img_tag` for every
 * image on the current site, in document order. Images that the `network-media-library/is_media_site_attachment`
 * filter marks as local are left to core.
 *
 * The plugin runs this on the content hooks right before core's filter. Code that calls `wp_filter_content_tags()`
 * directly can call this first, with the same context.
 *
 * @param string      $content The HTML content.
 * @param string|null $context Optional. Context passed to core's filters. Defaults to the current filter.
 * @return string The content with the attributes added to media site images.
 */
function add_media_image_attributes( $content, $context = null ) {
	if ( null === $context ) {
		$context = current_filter();
	}

	if ( is_media_site() || get_site_id() === get_current_blog_id() || ! is_string( $content ) || false === stripos( $content, 'wp-image-' ) || ! preg_match_all( '/<img\s[^>]+>/', $content, $matches ) ) {
		return $content;
	}

	$images = [];

	foreach ( $matches[0] as $image ) {
		if ( ! preg_match( '/wp-image-([0-9]+)/i', $image, $class_id ) ) {
			continue;
		}

		$attachment_id = absint( $class_id[1] );
		$add_size      = ( false === strpos( $image, ' width=' ) && false === strpos( $image, ' height=' ) );
		$add_srcset    = ( false === strpos( $image, ' srcset=' ) );

		if ( ( $add_size || $add_srcset ) && is_media_site_attachment( $attachment_id ) ) {
			$images[ $image ] = $attachment_id;
		}
	}

	if ( ! $images ) {
		return $content;
	}

	$filtered_images = with_media_site(
		static function () use ( $images, $context ) {
			$attachment_ids = array_unique( array_values( $images ) );

			if ( count( $attachment_ids ) > 1 ) {
				_prime_post_caches( $attachment_ids, false, true );
			}

			$filtered_images = [];

			foreach ( $images as $image => $attachment_id ) {
				$filtered_image = $image;

				if ( false === strpos( $filtered_image, ' width=' ) && false === strpos( $filtered_image, ' height=' ) ) {
					$filtered_image = wp_img_tag_add_width_and_height_attr( $filtered_image, $context, $attachment_id );
				}

				if ( false === strpos( $filtered_image, ' srcset=' ) ) {
					$filtered_image = wp_img_tag_add_srcset_and_sizes_attr( $filtered_image, $context, $attachment_id );
				}

				if ( $filtered_image !== $image ) {
					$filtered_images[ $image ] = $filtered_image;
				}
			}

			return $filtered_images;
		}
	);

	return $filtered_images ? strtr( $content, $filtered_images ) : $content;
}

/**
 * Adds attributes to media site images in content right before core's `wp_filter_content_tags()` filters it.
 *
 * `position_content_media_images()` hooks this right before core's filter. It does nothing once core's filter is no
 * longer hooked, for example when a callback removed it while the content was being filtered.
 *
 * @param string $content The content.
 * @return string The content with the attributes added to media site images.
 */
function filter_content_media_images( $content ) {
	$hook = current_filter();

	if ( false === has_filter( $hook, 'wp_filter_content_tags' ) ) {
		return $content;
	}

	return add_media_image_attributes( $content, $hook );
}

/**
 * Hooks `filter_content_media_images()` right before core's `wp_filter_content_tags()` when a content hook runs.
 *
 * Core hooked `wp_filter_content_tags()` to `the_content` at priority 10 in WordPress 5.5, after the other callbacks
 * at 10, and at 12 from WordPress 6.0, and sites can move or remove it. This runs first on each content hook and puts
 * the plugin's callback right before core's, at the same priority, so it sees the content that core sees and core
 * adds loading attributes after it. When core's filter isn't hooked, the plugin's callback is removed, as
 * `wp_trim_excerpt()` does with core's while it builds an excerpt.
 *
 * @param string $content The content.
 * @return string The unchanged content.
 */
function position_content_media_images( $content ) {
	global $wp_filter;

	$hook_name = current_filter();
	$callback  = __NAMESPACE__ . '\filter_content_media_images';
	$priority  = has_filter( $hook_name, 'wp_filter_content_tags' );
	$current   = has_filter( $hook_name, $callback );

	if ( false !== $current && $current !== $priority ) {
		remove_filter( $hook_name, $callback, $current );
	}

	if ( false === $priority ) {
		return $content;
	}

	// WP_Hook runs the callbacks of a priority in the order of this list, and reads it when it reaches the priority.
	$callbacks = $wp_filter[ $hook_name ]->callbacks[ $priority ];
	unset( $callbacks[ $callback ] );
	$position = (int) array_search( 'wp_filter_content_tags', array_keys( $callbacks ), true );

	$wp_filter[ $hook_name ]->callbacks[ $priority ] = array_slice( $callbacks, 0, $position, true ) + [
		$callback => [
			'function'      => $callback,
			'accepted_args' => 1,
		],
	] + array_slice( $callbacks, $position, null, true );

	return $content;
}
foreach ( [ 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ] as $content_hook ) {
	add_filter( $content_hook, __NAMESPACE__ . '\position_content_media_images', PHP_INT_MIN );
}
unset( $content_hook );

/**
 * Stops core from looking up a content image from the network media library site on the current site.
 *
 * `add_media_image_attributes()` adds these attributes on the media site. When it couldn't, the current site has no
 * such attachment, or an unrelated one with the same ID.
 *
 * @param bool   $add           Whether to add the attributes.
 * @param string $image         The HTML `img` tag.
 * @param string $context       Additional context.
 * @param int    $attachment_id The image attachment ID.
 * @return bool Whether to add the attributes.
 */
function skip_local_image_lookup( $add, $image, $context, $attachment_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( true === $add && should_switch_for_attachment( $attachment_id ) ) {
		return false;
	}

	return $add;
}
add_filter( 'wp_img_tag_add_width_and_height_attr', __NAMESPACE__ . '\skip_local_image_lookup', PHP_INT_MAX, 4 );
add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', __NAMESPACE__ . '\skip_local_image_lookup', PHP_INT_MAX, 4 );

/**
 * Filters the custom logo output so a logo from the network media library site is shown.
 *
 * `get_custom_logo()` renders nothing when `has_custom_logo()` is false, and `has_custom_logo()` checks
 * `wp_attachment_is_image()` on the local site, which has no hook. This renders the logo with core's markup.
 *
 * @param string $html    Custom logo HTML output.
 * @param int    $blog_id ID of the blog to get the custom logo for.
 * @return string Custom logo HTML output.
 */
function filter_get_custom_logo( $html, $blog_id ) {
	$callback = static function () use ( $html, $blog_id ) {
		$custom_logo_id = (int) get_theme_mod( 'custom_logo' );

		// This checks the site whose logo it is, so it also works when a media site request renders another site's logo.
		if ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $custom_logo_id ) || ! attachment_is_image( $custom_logo_id ) ) {
			return $html;
		}

		return get_custom_logo_html( $custom_logo_id, $blog_id );
	};

	if ( ! empty( $blog_id ) && get_current_blog_id() !== (int) $blog_id ) {
		return with_blog( (int) $blog_id, $callback );
	}

	return $callback();
}
add_filter( 'get_custom_logo', __NAMESPACE__ . '\filter_get_custom_logo', 0, 2 );

/**
 * Returns the custom logo markup for an image on the network media library site.
 *
 * This matches the markup of `get_custom_logo()` in WordPress 7.1.
 *
 * @param int $custom_logo_id Custom logo attachment ID.
 * @param int $blog_id        ID of the blog to get the custom logo for.
 * @return string Custom logo markup.
 */
function get_custom_logo_html( int $custom_logo_id, $blog_id ): string {
	$custom_logo_attr = [
		'class'   => 'custom-logo',
		'loading' => false,
	];

	$unlink_homepage_logo = (bool) get_theme_support( 'custom-logo', 'unlink-homepage-logo' );

	if ( $unlink_homepage_logo && is_front_page() && ! is_paged() ) {
		// The logo is decorative on the home page.
		$custom_logo_attr['alt'] = '';
	} else {
		$image_alt = with_media_site(
			static function () use ( $custom_logo_id ) {
				return get_post_meta( $custom_logo_id, '_wp_attachment_image_alt', true );
			}
		);

		if ( empty( $image_alt ) ) {
			$custom_logo_attr['alt'] = get_bloginfo( 'name', 'display' );
		}
	}

	/** This filter is documented in wp-includes/general-template.php */
	$custom_logo_attr = apply_filters( 'get_custom_logo_image_attributes', $custom_logo_attr, $custom_logo_id, $blog_id );

	$image = get_attachment_image( $custom_logo_id, 'full', false, $custom_logo_attr );

	if ( ! $image ) {
		return '';
	}

	if ( $unlink_homepage_logo && is_front_page() && ! is_paged() ) {
		return sprintf( '<span class="custom-logo-link">%1$s</span>', $image );
	}

	$is_current   = is_front_page() || ( is_home() && ( (int) get_option( 'page_for_posts' ) !== get_queried_object_id() ) );
	$aria_current = ( ! is_paged() && $is_current ) ? ' aria-current="page"' : '';

	return sprintf(
		'<a href="%1$s" class="custom-logo-link" rel="home"%2$s>%3$s</a>',
		esc_url( home_url( '/' ) ),
		$aria_current,
		$image
	);
}
