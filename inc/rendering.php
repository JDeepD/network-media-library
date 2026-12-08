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
 * Downsizes images from the network media library site on the media site.
 *
 * Returning the media site's result stops core from looking up the attachment URL and metadata on the local site,
 * where the attachment doesn't exist. Callbacks that preempt `image_downsize`, such as the WordPress VIP resizer
 * (priority 5) and Jetpack's image CDN (priority 10), run inside this on the media site. They have also run once on
 * the local site, because a filter can't stop the callbacks before or after it. The VIP resizer ignores the value
 * it's given and returns false for an image it can't find locally, so this runs last and replaces the local result.
 *
 * Core has already called `wp_attachment_is_image()` on the local site before this filter, and offers no hook to
 * avoid that lookup.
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

	return with_media_site(
		static function () use ( $id, $size ) {
			// This filter runs again on the media site, where it returns early.
			return image_downsize( $id, $size );
		}
	);
}
add_filter( 'image_downsize', __NAMESPACE__ . '\filter_image_downsize', PHP_INT_MAX, 3 );

/**
 * Filters the image src result so it comes from the network media library site.
 *
 * This gets the image src again on the media site, so `wp_get_attachment_image_src` callbacks that read the
 * attachment run there too. It also covers attachments that aren't images: core falls back to the local site when
 * `image_downsize()` finds nothing, where it can find a different attachment with the same ID or a generic icon.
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

	return with_media_site(
		static function () use ( $attachment_id, $size, $icon ) {
			// This filter runs again on the media site, where it returns early.
			return wp_get_attachment_image_src( $attachment_id, $size, $icon );
		}
	);
}
add_filter( 'wp_get_attachment_image_src', __NAMESPACE__ . '\filter_wp_get_attachment_image_src', 999, 4 );

/**
 * Switches to the network media library site while core renders a featured image from it.
 *
 * Core fires `begin_fetch_post_thumbnail_html` and `end_fetch_post_thumbnail_html` around `wp_get_attachment_image()`
 * in `get_the_post_thumbnail()`, so the alt text, srcset, sizes and attributes come from the media site. This runs
 * last so other callbacks on the action run on the local site. Before switching, the featured images of the
 * running loop are loaded in one batch.
 *
 * @param int $post_id      The post ID.
 * @param int $thumbnail_id The post thumbnail ID.
 */
function begin_post_thumbnail( $post_id, $thumbnail_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the action callback signature.
	$switch = should_switch_for_attachment( $thumbnail_id );

	if ( $switch ) {
		foreach ( get_running_loops() as $query ) {
			prime_post_thumbnail_caches( $query );
		}

		switch_to_media_site();
	}

	post_thumbnail_switched( $switch );
}
add_action( 'begin_fetch_post_thumbnail_html', __NAMESPACE__ . '\begin_post_thumbnail', PHP_INT_MAX, 2 );

/**
 * Restores the site after core renders a featured image, if its start switched to the media site.
 */
function end_post_thumbnail() {
	if ( post_thumbnail_switched() ) {
		restore_current_blog();
	}
}
add_action( 'end_fetch_post_thumbnail_html', __NAMESPACE__ . '\end_post_thumbnail', PHP_INT_MIN, 0 );

/**
 * Records whether a featured image that starts rendering switched, or takes the record of the latest one.
 *
 * Featured images can nest, so the records form a stack. Finishing a featured image that never started
 * reports no switch.
 *
 * @param bool|null $switched Whether the featured image that starts rendering switched, or null when one finishes.
 * @return bool Whether the featured image switched.
 */
function post_thumbnail_switched( $switched = null ): bool {
	static $stack = [];

	if ( null === $switched ) {
		return (bool) array_pop( $stack );
	}

	$stack[] = $switched;

	return $switched;
}

/**
 * Remembers the query whose loop started last, so its featured images can be loaded together.
 *
 * @param WP_Query $query The query.
 */
function remember_loop( $query ) {
	latest_loop( $query );
}
add_action( 'loop_start', __NAMESPACE__ . '\remember_loop' );

/**
 * Stores or returns the query whose loop started last.
 *
 * @param WP_Query|null $query The query to store, or null to return the stored one.
 * @return WP_Query|null The query whose loop started last.
 */
function latest_loop( $query = null ) {
	static $latest = null;

	if ( $query instanceof WP_Query ) {
		$latest = $query;
	}

	return $latest;
}

/**
 * Returns the queries whose loops are running.
 *
 * Core only loads featured images for the main loop. This also covers the latest custom loop, such as the
 * Query Loop and Latest Posts blocks.
 *
 * @return WP_Query[] Running queries.
 */
function get_running_loops(): array {
	$queries = [];

	if ( in_the_loop() ) {
		$queries[] = $GLOBALS['wp_query'];
	}

	$latest = latest_loop();

	if ( $latest && $latest->in_the_loop && ! in_array( $latest, $queries, true ) ) {
		$queries[] = $latest;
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
	$query = null;

	if ( $posts instanceof WP_Query ) {
		if ( ! empty( $posts->network_media_library_thumbnails_cached ) ) {
			return;
		}

		$query = $posts;
		$posts = $query->posts;
	}

	$post_ids = [];

	foreach ( (array) $posts as $post ) {
		if ( is_object( $post ) && isset( $post->ID ) ) {
			$post_ids[] = (int) $post->ID;
		} elseif ( is_numeric( $post ) ) {
			$post_ids[] = (int) $post;
		}
	}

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

	if ( $query ) {
		// Core primes featured images on the current site unless this is set.
		$query->thumbnails_cached = true;

		// Blocks run update_post_thumbnail_cache() on the current site before their loop, which sets the flag above.
		$query->network_media_library_thumbnails_cached = true;
	}
}

/**
 * Filters the default gallery shortcode output so it shows media from the network media library site.
 *
 * @param string $output   The gallery output.
 * @param array  $attr     Attributes of the gallery shortcode.
 * @param int    $instance Unique numeric ID of this gallery shortcode instance.
 * @return string The gallery output.
 */
function filter_post_gallery( string $output, array $attr, int $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the filter callback signature.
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
 * Filters img and iframe tags in content, using the network media library site for its images.
 *
 * This replaces core's `wp_filter_content_tags()` callback. Images with a `wp-image-{ID}` class that refers to the
 * media site get their width, height, srcset and sizes from the media site, with one switch for the whole content.
 * Images the `network-media-library/is_media_site_attachment` filter marks as local get theirs from the local site.
 *
 * @param string      $content The HTML content to be filtered.
 * @param string|null $context Optional. Additional context to pass to the filters. Defaults to the current filter.
 * @return string Converted content with images modified.
 */
function filter_content_tags( $content, $context = null ) {
	if ( null === $context ) {
		$context = current_filter();
	}

	/*
	 * wp_trim_excerpt() unhooks wp_filter_content_tags() and do_blocks() while it renders content for an excerpt,
	 * because the excerpt strips the tags. It can't unhook this replacement, so skip that run in the same way.
	 */
	if ( 'the_content' === $context && doing_filter( 'get_the_excerpt' ) && false === has_filter( 'the_content', 'do_blocks' ) ) {
		return $content;
	}

	if ( is_media_site() || get_site_id() === get_current_blog_id() || ! is_string( $content ) || ! preg_match_all( '/<img\s[^>]+>/', $content, $matches ) ) {
		return wp_filter_content_tags( $content, $context );
	}

	$local_images     = [];
	$has_media_images = false;

	foreach ( $matches[0] as $image ) {
		$attachment_id = preg_match( '/wp-image-([0-9]+)/i', $image, $class_id ) ? absint( $class_id[1] ) : 0;

		if ( ! $attachment_id ) {
			continue;
		}

		if ( is_media_site_attachment( $attachment_id ) ) {
			$has_media_images = true;
		} else {
			$local_images[ $image ] = $attachment_id;
		}
	}

	if ( ! $has_media_images ) {
		return wp_filter_content_tags( $content, $context );
	}

	if ( $local_images ) {
		$content = add_local_image_attributes( $content, $context, $local_images );
	}

	return with_media_site(
		static function () use ( $content, $context, $local_images ) {
			if ( ! $local_images ) {
				return wp_filter_content_tags( $content, $context );
			}

			// Don't look up local images on the media site, where their IDs belong to other attachments.
			$skip_local_images = static function ( $add, $image, $context, $attachment_id ) use ( $local_images ) {
				return in_array( $attachment_id, $local_images, true ) ? false : $add;
			};

			add_filter( 'wp_img_tag_add_width_and_height_attr', $skip_local_images, PHP_INT_MAX, 4 );
			add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', $skip_local_images, PHP_INT_MAX, 4 );

			try {
				return wp_filter_content_tags( $content, $context );
			} finally {
				remove_filter( 'wp_img_tag_add_width_and_height_attr', $skip_local_images, PHP_INT_MAX );
				remove_filter( 'wp_img_tag_add_srcset_and_sizes_attr', $skip_local_images, PHP_INT_MAX );
			}
		}
	);
}

/**
 * Adds width, height, srcset and sizes attributes to images stored on the local site, as core does.
 *
 * @param string $content The HTML content.
 * @param string $context Additional context to pass to the filters.
 * @param int[]  $images  Attachment IDs of local images, keyed by img tag.
 * @return string Content with the local images modified.
 */
function add_local_image_attributes( string $content, $context, array $images ): string {
	$attachment_ids = array_unique( array_values( $images ) );

	if ( count( $attachment_ids ) > 1 ) {
		_prime_post_caches( $attachment_ids, false, true );
	}

	foreach ( $images as $image => $attachment_id ) {
		$filtered_image = $image;

		if ( false === strpos( $filtered_image, ' width=' ) && false === strpos( $filtered_image, ' height=' ) ) {
			$filtered_image = wp_img_tag_add_width_and_height_attr( $filtered_image, $context, $attachment_id );
		}

		if ( false === strpos( $filtered_image, ' srcset=' ) ) {
			$filtered_image = wp_img_tag_add_srcset_and_sizes_attr( $filtered_image, $context, $attachment_id );
		}

		if ( $filtered_image !== $image ) {
			$content = str_replace( $image, $filtered_image, $content );
		}
	}

	return $content;
}

/**
 * Replaces core's `wp_filter_content_tags()` callback with `filter_content_tags()` at the same priority.
 *
 * This runs late so that a theme or plugin which removes core's callback while loading keeps it removed. To turn
 * off content image filtering after this, remove `Network_Media_Library\filter_content_tags` instead.
 */
function replace_content_tags_filter() {
	foreach ( [ 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ] as $hook ) {
		$priority = has_filter( $hook, 'wp_filter_content_tags' );

		if ( false === $priority ) {
			continue;
		}

		remove_filter( $hook, 'wp_filter_content_tags', $priority );
		add_filter( $hook, __NAMESPACE__ . '\filter_content_tags', $priority );
	}
}
if ( did_action( 'wp_loaded' ) ) {
	replace_content_tags_filter();
} else {
	add_action( 'wp_loaded', __NAMESPACE__ . '\replace_content_tags_filter' );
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

		if ( ! should_switch_for_attachment( $custom_logo_id ) || ! attachment_is_image( $custom_logo_id ) ) {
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
