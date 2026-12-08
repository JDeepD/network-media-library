<?php
/**
 * Attachment images, featured images, galleries, and content images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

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
 * `wp_get_attachment_image_src()` applies its filter right after `image_downsize()` returns, so the filter can reuse
 * the result for the same attachment and size instead of downsizing a second time. The next media site downsize
 * replaces the stored result, and a filter that finds no match downsizes on the media site itself.
 *
 * @param string       $action        Either `store` or `take`.
 * @param int          $attachment_id Attachment ID.
 * @param string|int[] $size          Image size.
 * @param array|false  $image         The downsized image to store.
 * @return array|null The stored image in an array, when taking one that matches; otherwise null.
 */
function downsized_image( string $action, $attachment_id, $size, $image = false ) {
	static $stored = null;

	$key = [ get_current_blog_id(), (int) $attachment_id, $size ];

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
 * Loads the featured images of the loops running on the current site before a featured image from the media site renders.
 *
 * @param int $post_id      The post ID.
 * @param int $thumbnail_id The post thumbnail ID.
 */
function prime_running_loop_thumbnails( $post_id, $thumbnail_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the action callback signature.
	if ( ! should_switch_for_attachment( $thumbnail_id ) ) {
		return;
	}

	$queries = array_filter(
		get_running_loops(),
		static function ( WP_Query $query ) {
			return empty( $query->network_media_library_thumbnail_loop_primed );
		}
	);

	prime_query_thumbnail_caches( $queries );

	foreach ( $queries as $query ) {
		$query->network_media_library_thumbnail_loop_primed = true;
	}
}
add_action( 'begin_fetch_post_thumbnail_html', __NAMESPACE__ . '\prime_running_loop_thumbnails', PHP_INT_MAX, 2 );

/**
 * Renders a media site featured image after core resolves the post and fetches its image on the content site.
 *
 * Core's first fetch uses the content site's loading policy and advances its media counters. Preserve its loading
 * attributes on the replacement. From WordPress 6.4, each render carries its own marker to skip the second loading
 * calculation and let nested images keep their own loading behavior.
 *
 * @param string       $html              The post thumbnail HTML.
 * @param int          $post_id           The post ID.
 * @param int          $post_thumbnail_id The post thumbnail ID, or 0 if there isn't one.
 * @param string|int[] $size              Requested image size.
 * @param string|array $attr              Query string or array of attributes.
 * @return string The post thumbnail HTML.
 */
function filter_post_thumbnail_html( $html, $post_id, $post_thumbnail_id, $size, $attr ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( '' === $html || ! should_switch_for_attachment( $post_thumbnail_id ) ) {
		return $html;
	}

	$size_class     = is_array( $size ) ? implode( 'x', $size ) : $size;
	$attr           = wp_parse_args( $attr, [ 'class' => "attachment-$size_class size-$size_class" ] );
	$attr['class'] .= ' wp-post-image';

	return with_media_site(
		static function () use ( $html, $post_thumbnail_id, $size, $attr ) {
			return render_post_thumbnail( $html, (int) $post_thumbnail_id, $size, $attr, is_wp_version_compatible( '6.4' ) );
		}
	);
}
add_filter( 'post_thumbnail_html', __NAMESPACE__ . '\filter_post_thumbnail_html', PHP_INT_MIN, 5 );

/**
 * Renders the media site's attachment with the loading attributes from the first fetch.
 *
 * WordPress 6.2 introduced the HTML tag processor. WordPress 6.4 added the hook that skips the second loading pass.
 *
 * @param string       $html                      Core's initial thumbnail HTML.
 * @param int          $attachment_id             Image attachment ID.
 * @param string|int[] $size                      Image size.
 * @param array        $attr                      Image attributes.
 * @param bool         $skip_loading_optimization Whether core can skip the second loading calculation.
 * @return string Thumbnail HTML.
 */
function render_post_thumbnail( string $html, int $attachment_id, $size, array $attr, bool $skip_loading_optimization ): string {
	if ( ! class_exists( WP_HTML_Tag_Processor::class ) ) {
		return wp_get_attachment_image( $attachment_id, $size, false, $attr );
	}

	$image = new WP_HTML_Tag_Processor( $html );
	if ( ! $image->next_tag( 'IMG' ) ) {
		return wp_get_attachment_image( $attachment_id, $size, false, $attr );
	}

	foreach ( [ 'loading', 'fetchpriority', 'decoding' ] as $name ) {
		$value = $image->get_attribute( $name );

		if ( is_string( $value ) ) {
			$attr[ $name ] = $value;
		} elseif ( 'loading' === $name || 'decoding' === $name ) {
			$attr[ $name ] = false;
		} else {
			unset( $attr[ $name ] );
		}
	}

	// On 6.2 and 6.3 the replacement uses the attachment-image context. Explicit loading=false keeps core from
	// adding lazy loading when the first pass omitted it. Copying fetchpriority preserves 6.3's high-priority image.
	if ( ! $skip_loading_optimization ) {
		return wp_get_attachment_image( $attachment_id, $size, false, $attr );
	}

	$marker                            = wp_generate_uuid4();
	$attr['data-nml-thumbnail-render'] = $marker;
	$skip_loading                      = static function ( $loading, $tag, $attributes ) use ( $marker ) {
		return ( $attributes['data-nml-thumbnail-render'] ?? null ) === $marker ? [] : $loading;
	};
	$remove_marker                     = static function ( $attributes ) use ( $marker ) {
		if ( ( $attributes['data-nml-thumbnail-render'] ?? null ) === $marker ) {
			unset( $attributes['data-nml-thumbnail-render'] );
		}

		return $attributes;
	};

	add_filter( 'pre_wp_get_loading_optimization_attributes', $skip_loading, PHP_INT_MAX, 3 );
	add_filter( 'wp_get_attachment_image_attributes', $remove_marker, PHP_INT_MIN );

	try {
		$html = wp_get_attachment_image( $attachment_id, $size, false, $attr );
	} finally {
		remove_filter( 'pre_wp_get_loading_optimization_attributes', $skip_loading, PHP_INT_MAX );
		remove_filter( 'wp_get_attachment_image_attributes', $remove_marker, PHP_INT_MIN );
	}

	// A callback can remove the attributes filter before it runs.
	if ( false === strpos( $html, $marker ) ) {
		return $html;
	}

	$image = new WP_HTML_Tag_Processor( $html );
	while ( $image->next_tag() ) {
		if ( $marker === $image->get_attribute( 'data-nml-thumbnail-render' ) ) {
			$image->remove_attribute( 'data-nml-thumbnail-render' );
		}
	}

	return $image->get_updated_html();
}

/**
 * Tracks a loop that starts, with the site it runs on.
 *
 * @param WP_Query $query The query.
 */
function start_loop( $query ) {
	$query->network_media_library_thumbnail_loop_primed = false;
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
 * Warms shared image caches in one trip before core filters the content's image tags.
 *
 * @param string $content Content markup.
 * @return string Unchanged content markup.
 */
function prime_content_image_caches( $content ) {
	// Skip passes where core already filtered the tags or temporarily removed its filter, such as excerpt generation.
	$core_priority = has_filter( current_filter(), 'wp_filter_content_tags' );
	if ( false === $core_priority || $core_priority <= 11 || is_media_site() || get_site_id() === get_current_blog_id() ) {
		return $content;
	}

	if ( preg_match_all( '/wp-image-([0-9]+)/i', $content, $matches ) < 2 ) {
		return $content;
	}

	$ids = array_filter( wp_parse_id_list( $matches[1] ), __NAMESPACE__ . '\is_media_site_attachment' );
	if ( count( $ids ) >= 2 ) {
		with_media_site(
			static function () use ( $ids ) {
				_prime_post_caches( $ids, false, true );
			}
		);
	}

	return $content;
}
add_filter( 'the_content', __NAMESPACE__ . '\prime_content_image_caches', 11 );
add_filter( 'the_excerpt', __NAMESPACE__ . '\prime_content_image_caches', 11 );
add_filter( 'widget_text_content', __NAMESPACE__ . '\prime_content_image_caches', 11 );
add_filter( 'widget_block_content', __NAMESPACE__ . '\prime_content_image_caches', 11 );

/**
 * Resolves dimensions against media site metadata before core computes loading attributes.
 *
 * The dimensions filter still fires when the content site has no metadata. Unlike a metadata override, this leaves
 * local attachment reads alone and cannot make core build a srcset using the content site's upload base URL.
 *
 * @param array|false $dimensions    Width and height calculated on the current site.
 * @param string      $image_src     The image source.
 * @param array|false $image_meta    The current site's image metadata.
 * @param int         $attachment_id The image attachment ID.
 * @return array|false Width and height, if found.
 */
function filter_content_image_dimensions( $dimensions, $image_src, $image_meta, $attachment_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( ! should_switch_for_attachment( $attachment_id ) ) {
		return $dimensions;
	}

	return with_media_site(
		static function () use ( $image_src, $attachment_id ) {
			return wp_image_src_get_dimensions( $image_src, wp_get_attachment_metadata( $attachment_id ), $attachment_id );
		}
	);
}

/**
 * Stops core from adding responsive attributes from an unrelated local attachment.
 *
 * @param bool   $add           Whether to add the attributes.
 * @param string $image         The HTML img tag.
 * @param string $context       Additional context.
 * @param int    $attachment_id The image attachment ID.
 * @return bool Whether to add the attributes.
 */
function skip_local_image_lookup( $add, $image, $context, $attachment_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	return true === $add && should_switch_for_attachment( $attachment_id ) ? false : $add;
}
add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', __NAMESPACE__ . '\skip_local_image_lookup', PHP_INT_MAX, 4 );

/**
 * Adds responsive sources to an individual content image after core has processed its loading attributes.
 *
 * @param string $image         The HTML img tag.
 * @param string $context       The context of the call to wp_filter_content_tags().
 * @param int    $attachment_id The image attachment ID.
 * @return string Image markup.
 */
function filter_content_image_tag( $image, $context, $attachment_id ) {
	if ( false !== strpos( $image, ' srcset=' ) || ! should_switch_for_attachment( $attachment_id ) ) {
		return $image;
	}

	$filtered = with_media_site(
		static function () use ( $image, $context, $attachment_id ) {
			return wp_img_tag_add_srcset_and_sizes_attr( $image, $context, $attachment_id );
		}
	);

	// Core's auto-sizes pass ran before the newly calculated sizes were available.
	if ( $filtered !== $image && false === strpos( $image, ' sizes=' ) && function_exists( 'wp_img_tag_add_auto_sizes' ) ) {
		$filtered = wp_img_tag_add_auto_sizes( $filtered );
	}

	return $filtered;
}

if ( is_wp_version_compatible( '6.0' ) ) {
	add_filter( 'wp_image_src_get_dimensions', __NAMESPACE__ . '\filter_content_image_dimensions', PHP_INT_MAX, 4 );
	add_filter( 'wp_content_img_tag', __NAMESPACE__ . '\filter_content_image_tag', 0, 3 );
} else {
	// Without wp_content_img_tag, keep explicit dimensions and srcset and skip local metadata for shared IDs.
	add_filter( 'wp_img_tag_add_width_and_height_attr', __NAMESPACE__ . '\skip_local_image_lookup', PHP_INT_MAX, 4 );
}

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
