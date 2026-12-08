<?php
/**
 * Attachment images, featured images, galleries, and content images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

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
 * last so other callbacks on the action run on the local site.
 *
 * @param int $post_id      The post ID.
 * @param int $thumbnail_id The post thumbnail ID.
 */
function begin_post_thumbnail( $post_id, $thumbnail_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the action callback signature.
	$switch = should_switch_for_attachment( $thumbnail_id );

	if ( $switch ) {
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
