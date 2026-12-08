<?php
/**
 * Attachment images, featured images, galleries, and content images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WeakReference;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;
use WP_Widget_Media_Audio;
use WP_Widget_Media_Gallery;
use WP_Widget_Media_Image;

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
	return get_site_id() !== get_current_blog_id() && is_media_site_attachment( $attachment_id );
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
 * Returns whether `$callback` is the only registered callback on `$hook_name`.
 *
 * @param string   $hook_name WordPress filter or action hook name.
 * @param callable $callback  Callback expected to be registered.
 * @return bool True when no other callbacks are registered on the hook.
 */
function is_sole_filter_callback( string $hook_name, $callback ): bool {
	$hook = $GLOBALS['wp_filter'][ $hook_name ] ?? null;
	if ( ! $hook || empty( $hook->callbacks ) ) {
		return true;
	}

	$count = 0;
	foreach ( $hook->callbacks as $priority_callbacks ) {
		$count += count( $priority_callbacks );
		if ( $count > 1 ) {
			return false;
		}
	}

	return 1 === $count && false !== has_filter( $hook_name, $callback );
}

/**
 * Filters the image src result so it comes from the network media library site.
 *
 * This applies the `wp_get_attachment_image_src` filter again on the media site, so its callbacks that read the
 * attachment run there too. It reuses the media site result of the `image_downsize` call just before it, and
 * skips the extra site switch when no other callback is registered on the filter. It also covers attachments that
 * aren't images: core falls back to the local site when `image_downsize()` finds nothing, where it can find a
 * different attachment with the same ID or a generic icon.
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

	if ( null !== $downsized && ( $downsized[0] || ! $icon )
		&& is_sole_filter_callback( 'wp_get_attachment_image_src', __NAMESPACE__ . '\filter_wp_get_attachment_image_src' ) ) {
		return $downsized[0];
	}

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
add_filter( 'wp_get_attachment_image_src', __NAMESPACE__ . '\filter_wp_get_attachment_image_src', PHP_INT_MAX, 4 );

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
 * attributes on the replacement. Each render carries its own marker to skip the second loading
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
	if ( ! is_string( $html ) || '' === $html || ! should_switch_for_attachment( $post_thumbnail_id ) ) {
		return $html;
	}

	$size_class     = is_array( $size ) ? implode( 'x', $size ) : $size;
	$attr           = wp_parse_args( $attr, [ 'class' => "attachment-$size_class size-$size_class" ] );
	$attr['class'] .= ' wp-post-image';

	return with_media_site(
		static function () use ( $html, $post_thumbnail_id, $size, $attr ) {
			return render_post_thumbnail( $html, (int) $post_thumbnail_id, $size, $attr );
		}
	);
}
add_filter( 'post_thumbnail_html', __NAMESPACE__ . '\filter_post_thumbnail_html', PHP_INT_MIN, 5 );

/**
 * Renders the media site's attachment with the loading attributes from the first fetch.
 *
 * @param string       $html          Core's initial thumbnail HTML.
 * @param int          $attachment_id Image attachment ID.
 * @param string|int[] $size          Image size.
 * @param array        $attr          Image attributes.
 * @return string Thumbnail HTML.
 */
function render_post_thumbnail( string $html, int $attachment_id, $size, array $attr ): string {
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
	if ( ! $query instanceof WP_Query || get_site_id() === get_current_blog_id() ) {
		return;
	}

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
	if ( ! $query instanceof WP_Query ) {
		return;
	}

	running_loops( $query, false );
}
add_action( 'loop_end', __NAMESPACE__ . '\end_loop' );

/**
 * Adds or removes a running loop, and returns the running loops.
 *
 * Weak references prevent loops aborted with `break` from pinning `WP_Query` objects in memory
 * for the remainder of the request.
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
				return $loop['ref']->get() !== $query;
			}
		);

		if ( $running ) {
			$loops[] = [
				'ref'  => WeakReference::create( $query ),
				'site' => get_current_blog_id(),
			];
		}
	}

	$active = [];
	$kept   = [];
	foreach ( $loops as $loop ) {
		$instance = $loop['ref']->get();
		if ( $instance instanceof WP_Query && $instance->in_the_loop ) {
			$kept[]   = $loop;
			$active[] = [
				'query' => $instance,
				'site'  => $loop['site'],
			];
		}
	}
	$loops = $kept;

	return $active;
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
 * Runs core's enabled Image block lightbox renderer on the attachment's site.
 *
 * @param string   $content  Rendered block HTML.
 * @param array    $block    Parsed block.
 * @param WP_Block $instance Block instance.
 * @return mixed Rendered block HTML.
 */
function filter_image_block_lightbox( $content, $block, $instance ) {
	if ( ! is_string( $content ) || ! is_array( $block ) || ! $instance instanceof WP_Block ) {
		return $content;
	}

	$attachment_id = (int) ( $block['attrs']['id'] ?? 0 );

	// Core registers its callback for each Image block with an enabled lightbox.
	if ( should_switch_for_attachment( $attachment_id )
		&& remove_filter( 'render_block_core/image', 'block_core_image_render_lightbox', 15 ) ) {
		return with_media_site(
			static function () use ( $content, $block, $instance ) {
				return block_core_image_render_lightbox( $content, $block, $instance );
			}
		);
	}

	return $content;
}
add_filter( 'render_block_core/image', __NAMESPACE__ . '\filter_image_block_lightbox', 14, 3 );

/**
 * Replaces the alt text on `core/media-text` blocks using a shared featured image.
 *
 * Core reads `_wp_attachment_image_alt` on the content site instead of switching to the media site.
 *
 * @param mixed $content Rendered block HTML.
 * @param mixed $block   Parsed block array.
 * @return mixed Rendered block HTML.
 */
function filter_media_text_block_alt( $content, $block ) {
	if ( ! is_string( $content ) || ! is_array( $block ) || empty( $block['attrs']['useFeaturedImage'] ) ) {
		return $content;
	}

	$thumb_id = (int) get_post_thumbnail_id();
	if ( ! should_switch_for_attachment( $thumb_id ) ) {
		return $content;
	}

	prime_running_loop_thumbnails( (int) get_the_ID(), $thumb_id );

	$alt = with_media_site(
		static function () use ( $thumb_id ): string {
			return trim( wp_strip_all_tags( (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) ) );
		}
	);

	$processor    = new WP_HTML_Tag_Processor( $content );
	$figure_query = [
		'tag_name'   => 'FIGURE',
		'class_name' => 'wp-block-media-text__media',
	];

	if ( 'right' === ( $block['attrs']['mediaPosition'] ?? null ) ) {
		while ( $processor->next_tag( $figure_query ) ) {
			$processor->set_bookmark( 'media_figure' );
		}
		if ( ! $processor->has_bookmark( 'media_figure' ) ) {
			return $content;
		}
		$processor->seek( 'media_figure' );
	} elseif ( ! $processor->next_tag( $figure_query ) ) {
		return $content;
	}

	$image_class = 'wp-image-' . $thumb_id;
	while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
		if ( 'FIGURE' === $processor->get_tag() && $processor->is_tag_closer() ) {
			break;
		}
		if ( 'IMG' === $processor->get_tag() && ! $processor->is_tag_closer() && $processor->has_class( $image_class ) ) {
			$processor->set_attribute( 'alt', $alt );
			return $processor->get_updated_html();
		}
	}

	return $content;
}
add_filter( 'render_block_core/media-text', __NAMESPACE__ . '\filter_media_text_block_alt', 10, 2 );

/**
 * Replaces `role="img"` and `aria-label` on `core/cover` parallax/repeated blocks using a shared featured image.
 *
 * Core reads `_wp_attachment_image_alt` on the content site for the background `<div>` branch.
 *
 * @param mixed $content Rendered block HTML.
 * @param mixed $block   Parsed block array.
 * @return mixed Rendered block HTML.
 */
function filter_cover_block_alt( $content, $block ) {
	if ( ! is_string( $content ) || ! is_array( $block ) || empty( $block['attrs']['useFeaturedImage'] ) ) {
		return $content;
	}

	if ( 'image' !== ( $block['attrs']['backgroundType'] ?? 'image' ) ) {
		return $content;
	}

	if ( empty( $block['attrs']['hasParallax'] ) && empty( $block['attrs']['isRepeated'] ) ) {
		return $content;
	}

	$thumb_id = (int) get_post_thumbnail_id();
	if ( ! should_switch_for_attachment( $thumb_id ) ) {
		return $content;
	}

	prime_running_loop_thumbnails( (int) get_the_ID(), $thumb_id );

	$alt = with_media_site(
		static function () use ( $thumb_id ): string {
			return trim( wp_strip_all_tags( (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) ) );
		}
	);

	$processor   = new WP_HTML_Tag_Processor( $content );
	$image_class = 'wp-image-' . $thumb_id;

	while ( $processor->next_tag(
		[
			'tag_name'   => 'DIV',
			'class_name' => 'wp-block-cover__image-background',
		]
	) ) {
		if ( ! $processor->has_class( $image_class ) ) {
			continue;
		}

		if ( '' !== $alt ) {
			$processor->set_attribute( 'role', 'img' );
			$processor->set_attribute( 'aria-label', $alt );
		} else {
			$processor->remove_attribute( 'role' );
			$processor->remove_attribute( 'aria-label' );
		}

		return $processor->get_updated_html();
	}

	return $content;
}
add_filter( 'render_block_core/cover', __NAMESPACE__ . '\filter_cover_block_alt', 10, 2 );

/**
 * Applies media-site dimensions and aspect-ratio to `core/video` blocks referencing a shared attachment.
 *
 * @param mixed $content Rendered block HTML.
 * @param mixed $block   Parsed block array.
 * @return mixed Rendered block HTML.
 */
function filter_video_block_dimensions( $content, $block ) {
	if ( ! is_string( $content ) || ! is_array( $block ) || false === stripos( $content, '<video' ) ) {
		return $content;
	}

	$attachment_id = $block['attrs']['id'] ?? 0;
	if ( ! is_int( $attachment_id ) || ! should_switch_for_attachment( $attachment_id ) ) {
		return $content;
	}

	$metadata = with_media_site(
		static function () use ( $attachment_id ) {
			return 'attachment' === get_post_type( $attachment_id ) ? wp_get_attachment_metadata( $attachment_id ) : false;
		}
	);

	$has_dimensions = is_array( $metadata )
		&& isset( $metadata['width'], $metadata['height'] )
		&& is_int( $metadata['width'] ) && is_int( $metadata['height'] )
		&& $metadata['width'] > 0 && $metadata['height'] > 0;

	if ( ! $has_dimensions ) {
		return $content;
	}

	$processor = new WP_HTML_Tag_Processor( $content );
	if ( ! $processor->next_tag( [ 'tag_name' => 'VIDEO' ] ) ) {
		return $content;
	}

	$style = $processor->get_attribute( 'style' );
	$style = is_string( $style ) ? (string) preg_replace( '/^aspect-ratio:\s*[0-9]+\s*\/\s*[0-9]+;/', '', $style ) : '';

	$processor->set_attribute( 'width', (string) $metadata['width'] );
	$processor->set_attribute( 'height', (string) $metadata['height'] );
	$processor->set_attribute(
		'style',
		sprintf( 'aspect-ratio: %d / %d;', $metadata['width'], $metadata['height'] ) . $style
	);

	return $processor->get_updated_html();
}
add_filter( 'render_block_core/video', __NAMESPACE__ . '\filter_video_block_dimensions', 10, 2 );

/**
 * Suppresses core's local fallback query when a shared `[gallery]` shortcode renders empty.
 *
 * Returning an empty string from `post_gallery` lets `gallery_shortcode()` proceed to `shortcode_atts()`
 * and `get_posts()`. Replacing `include` with `'0,0'` forces an empty result set so core returns `''`
 * rather than falling back to colliding local attachments or requiring a whitespace sentinel.
 *
 * @param array|null $expected_attr The original `$attr` array to suppress, or null to clear pending state.
 */
function suppress_empty_gallery_fallback( ?array $expected_attr = null ): void {
	static $clear_hook = null;
	static $atts_hook  = null;

	if ( null !== $clear_hook ) {
		remove_filter( 'post_gallery', $clear_hook, PHP_INT_MAX );
		$clear_hook = null;
	}
	if ( null !== $atts_hook ) {
		remove_filter( 'shortcode_atts_gallery', $atts_hook, PHP_INT_MAX );
		$atts_hook = null;
	}

	if ( null === $expected_attr ) {
		return;
	}

	$origin_blog_id = get_current_blog_id();

	$clear_hook = static function ( $output ) {
		if ( ! empty( $output ) ) {
			suppress_empty_gallery_fallback( null );
		}

		return $output;
	};

	$atts_hook = static function ( $out, $pairs, $atts ) use ( $expected_attr, $origin_blog_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve shortcode_atts_gallery signature.
		if ( get_current_blog_id() !== $origin_blog_id || $atts !== $expected_attr ) {
			return $out;
		}

		suppress_empty_gallery_fallback( null );
		$out['include'] = '0,0';
		$out['exclude'] = '';

		return $out;
	};

	add_filter( 'post_gallery', $clear_hook, PHP_INT_MAX );
	add_filter( 'shortcode_atts_gallery', $atts_hook, PHP_INT_MAX, 3 );
}

/**
 * Filters the default gallery shortcode output so it shows media from the network media library site.
 *
 * A gallery that lists its attachments renders on the local site when the `network-media-library/is_media_site_attachment`
 * filter marks every listed attachment as local. Mixed galleries filter out local IDs before rendering on the media site
 * so colliding media-site attachments are never pulled in.
 *
 * @param mixed $output   The gallery output.
 * @param mixed $attr     Attributes passed to the gallery shortcode.
 * @param mixed $instance Unique numeric ID of this gallery shortcode instance.
 * @return mixed The gallery output.
 */
function filter_post_gallery( $output, $attr, $instance ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the filter callback signature.
	if ( ! is_string( $output ) || '' !== $output || get_current_blog_id() === get_site_id() || ! is_array( $attr ) || empty( $attr['include'] ) ) {
		return $output;
	}

	suppress_empty_gallery_fallback( null );

	$attachment_ids = array_values( array_filter( wp_parse_id_list( $attr['include'] ), __NAMESPACE__ . '\is_media_site_attachment' ) );
	if ( ! $attachment_ids ) {
		return $output;
	}

	$media_attr            = $attr;
	$media_attr['include'] = implode( ',', $attachment_ids );
	unset( $media_attr['ids'] );

	$gallery = with_media_site(
		static function () use ( $media_attr ) {
			return gallery_shortcode( $media_attr );
		}
	);

	if ( '' === $gallery ) {
		suppress_empty_gallery_fallback( $attr );
	}

	return $gallery;
}
add_filter( 'post_gallery', __NAMESPACE__ . '\filter_post_gallery', 0, 3 );

/**
 * Warms shared image caches in one trip before block rendering and content tag filtering.
 *
 * @param mixed $content Content markup.
 * @return mixed Unchanged content markup.
 */
function prime_content_image_caches( $content ) {
	if ( ! is_string( $content ) || get_site_id() === get_current_blog_id() ) {
		return $content;
	}

	$hook            = (string) current_filter();
	$block_hook      = in_array( $hook, [ 'the_content', 'widget_block_content' ], true );
	$hook_priority   = $block_hook ? 8 : 11;
	$tags_priority   = has_filter( $hook, 'wp_filter_content_tags' );
	$blocks_priority = $block_hook ? has_filter( $hook, 'do_blocks' ) : false;

	// Skip passes where core already filtered the tags or temporarily removed its filter, such as excerpt generation.
	$will_filter_tags     = false !== $tags_priority && $tags_priority > $hook_priority;
	$will_render_lightbox = false !== $blocks_priority && $blocks_priority > $hook_priority
		&& false !== strpos( $content, '<!-- wp:image' ) && false !== strpos( $content, '"lightbox"' );

	if ( ! $will_filter_tags && ! $will_render_lightbox ) {
		return $content;
	}

	$raw_ids = [];
	if ( $will_filter_tags && false !== strpos( $content, 'wp-image-' )
		&& preg_match_all( '/wp-image-([0-9]+)/i', $content, $matches ) ) {
		$raw_ids = array_merge( $raw_ids, $matches[1] );
	}
	if ( $will_render_lightbox
		&& preg_match_all( '/<!--\s+wp:image\s+\{(?:(?!-->).)*?"id"\s*:\s*([0-9]+)/s', $content, $block_matches ) ) {
		$raw_ids = array_merge( $raw_ids, $block_matches[1] );
	}

	if ( count( $raw_ids ) < 2 ) {
		return $content;
	}

	$ids = array_filter( wp_parse_id_list( $raw_ids ), __NAMESPACE__ . '\is_media_site_attachment' );
	if ( count( $ids ) >= 2 ) {
		with_media_site(
			static function () use ( $ids ) {
				_prime_post_caches( $ids, false, true );
			}
		);
	}

	return $content;
}
add_filter( 'the_content', __NAMESPACE__ . '\prime_content_image_caches', 8 );
add_filter( 'the_excerpt', __NAMESPACE__ . '\prime_content_image_caches', 11 );
add_filter( 'widget_text_content', __NAMESPACE__ . '\prime_content_image_caches', 11 );
add_filter( 'widget_block_content', __NAMESPACE__ . '\prime_content_image_caches', 8 );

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
	if ( ! is_string( $image ) || false !== strpos( $image, ' srcset=' ) || ! should_switch_for_attachment( $attachment_id ) ) {
		return $image;
	}

	$filtered = with_media_site(
		static function () use ( $image, $context, $attachment_id ) {
			return wp_img_tag_add_srcset_and_sizes_attr( $image, $context, $attachment_id );
		}
	);

	// Core's auto-sizes pass ran before the newly calculated sizes were available.
	if ( $filtered !== $image && false === strpos( $image, ' sizes=' ) ) {
		$filtered = wp_img_tag_add_auto_sizes( $filtered );
	}

	return $filtered;
}

add_filter( 'wp_image_src_get_dimensions', __NAMESPACE__ . '\filter_content_image_dimensions', PHP_INT_MAX, 4 );
add_filter( 'wp_content_img_tag', __NAMESPACE__ . '\filter_content_image_tag', 0, 3 );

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
		if ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $custom_logo_id ) ) {
			return $html;
		}

		$logo = get_custom_logo_html( $custom_logo_id, $blog_id );
		if ( '' === $logo && is_customize_preview() ) {
			return sprintf(
				'<a href="%1$s" class="custom-logo-link" style="display:none;"><img class="custom-logo" alt="" /></a>',
				esc_url( home_url( '/' ) )
			);
		}

		return $logo;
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
 * This matches the markup of `get_custom_logo()` in WordPress 7.1 while performing all media-site
 * lookups inside a single `with_media_site()` call.
 *
 * @param int $custom_logo_id Custom logo attachment ID.
 * @param int $blog_id        ID of the blog to get the custom logo for.
 * @return string Custom logo markup.
 */
function get_custom_logo_html( int $custom_logo_id, $blog_id ): string {
	$unlink_homepage_logo = (bool) get_theme_support( 'custom-logo', 'unlink-homepage-logo' );
	$is_front_unpaged     = is_front_page() && ! is_paged();
	$decorative           = $unlink_homepage_logo && $is_front_unpaged;
	$site_name            = $decorative ? '' : get_bloginfo( 'name', 'display' );

	$image = with_media_site(
		static function () use ( $custom_logo_id, $blog_id, $decorative, $site_name ): string {
			if ( ! wp_attachment_is_image( $custom_logo_id ) ) {
				return '';
			}

			$custom_logo_attr = [
				'class'   => 'custom-logo',
				'loading' => false,
			];

			if ( $decorative ) {
				// The logo is decorative on the home page.
				$custom_logo_attr['alt'] = '';
			} else {
				$image_alt = get_post_meta( $custom_logo_id, '_wp_attachment_image_alt', true );
				if ( empty( $image_alt ) ) {
					$custom_logo_attr['alt'] = $site_name;
				}
			}

			/** This filter is documented in wp-includes/general-template.php */
			$custom_logo_attr = apply_filters( 'get_custom_logo_image_attributes', $custom_logo_attr, $custom_logo_id, $blog_id );

			return wp_get_attachment_image( $custom_logo_id, 'full', false, $custom_logo_attr );
		}
	);

	if ( ! $image ) {
		return '';
	}

	if ( $decorative ) {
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

/**
 * Syncs the `wp-custom-logo` body class with shared media-site custom logos.
 *
 * Core's `get_body_class()` calls the unfilterable `has_custom_logo()`, which checks the content site only.
 *
 * @param mixed $classes Body CSS classes.
 * @return mixed Filtered body CSS classes.
 */
function filter_body_class( $classes ) {
	if ( ! is_array( $classes ) || get_site_id() === get_current_blog_id() ) {
		return $classes;
	}

	$custom_logo_id = (int) get_theme_mod( 'custom_logo' );
	if ( ! is_media_site_attachment( $custom_logo_id ) ) {
		return $classes;
	}

	$has_logo = attachment_is_image( $custom_logo_id );
	if ( $has_logo && ! in_array( 'wp-custom-logo', $classes, true ) ) {
		$classes[] = 'wp-custom-logo';
	} elseif ( ! $has_logo ) {
		$classes = array_values( array_diff( $classes, [ 'wp-custom-logo' ] ) );
	}

	return $classes;
}
add_filter( 'body_class', __NAMESPACE__ . '\filter_body_class' );

/**
 * Renders legacy core Gallery, Image, and Audio widgets referencing shared media-site attachments.
 *
 * Core's `WP_Widget_Media_Gallery::has_content()` checks `get_post_type()` locally and suppresses the widget,
 * while Image and Audio widgets fall back to raw URLs or colliding local attachments.
 *
 * @param array|false $instance Widget instance settings, or false if already short-circuited.
 * @param \WP_Widget  $widget   Widget object.
 * @param array       $args     Widget display arguments.
 * @return array|false Original instance when unhandled, or false after rendering/suppressing.
 */
function filter_media_widget_display( $instance, $widget, $args ) {
	if ( ! is_array( $instance ) || ! is_array( $args ) || get_site_id() === get_current_blog_id() ) {
		return $instance;
	}

	if ( $widget instanceof WP_Widget_Media_Gallery ) {
		if ( empty( $instance['ids'] ) ) {
			return $instance;
		}

		$ids        = wp_parse_id_list( $instance['ids'] );
		$shared_ids = array_values( array_filter( $ids, __NAMESPACE__ . '\is_media_site_attachment' ) );
		if ( ! $shared_ids ) {
			return $instance;
		}

		$all_valid = with_media_site(
			static function () use ( $shared_ids ): bool {
				_prime_post_caches( $shared_ids, false, false );
				foreach ( $shared_ids as $attachment_id ) {
					if ( 'attachment' !== get_post_type( $attachment_id ) ) {
						return false;
					}
				}
				return true;
			}
		);

		if ( ! $all_valid ) {
			return false;
		}

		$parsed = wp_parse_args( $instance, wp_list_pluck( $widget->get_instance_schema(), 'default' ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
		echo $args['before_widget'] ?? '';
		/** This filter is documented in wp-includes/widgets/class-wp-widget-pages.php */
		$title = apply_filters( 'widget_title', $parsed['title'], $parsed, $widget->id_base );
		if ( $title ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
			echo ( $args['before_title'] ?? '' ) . $title . ( $args['after_title'] ?? '' );
		}
		/** This filter is documented in wp-includes/widgets/class-wp-widget-media.php */
		$parsed = apply_filters( "widget_{$widget->id_base}_instance", $parsed, $args, $widget );
		$widget->render_media( $parsed );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
		echo $args['after_widget'] ?? '';

		return false;
	}

	if ( $widget instanceof WP_Widget_Media_Image || $widget instanceof WP_Widget_Media_Audio ) {
		$attachment_id = (int) ( $instance['attachment_id'] ?? 0 );
		if ( ! is_media_site_attachment( $attachment_id ) ) {
			return $instance;
		}

		$parsed    = wp_parse_args( $instance, wp_list_pluck( $widget->get_instance_schema(), 'default' ) );
		$mime_type = $widget->widget_options['mime_type'] ?? '';
		$has_media = with_media_site(
			static function () use ( $widget, $attachment_id, $mime_type ): bool {
				return $widget->is_attachment_with_mime_type( $attachment_id, $mime_type );
			}
		);

		if ( ! $has_media && empty( $parsed['url'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
		echo $args['before_widget'] ?? '';
		/** This filter is documented in wp-includes/widgets/class-wp-widget-pages.php */
		$title = apply_filters( 'widget_title', $parsed['title'], $parsed, $widget->id_base );
		if ( $title ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
			echo ( $args['before_title'] ?? '' ) . $title . ( $args['after_title'] ?? '' );
		}
		/** This filter is documented in wp-includes/widgets/class-wp-widget-media.php */
		$parsed = apply_filters( "widget_{$widget->id_base}_instance", $parsed, $args, $widget );
		with_media_site(
			static function () use ( $widget, $parsed ): void {
				$widget->render_media( $parsed );
			}
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Matches WP_Widget_Media::widget().
		echo $args['after_widget'] ?? '';

		return false;
	}

	return $instance;
}
add_filter( 'widget_display_callback', __NAMESPACE__ . '\filter_media_widget_display', 10, 3 );
