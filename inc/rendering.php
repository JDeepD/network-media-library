<?php
/**
 * Attachment images, galleries, and content images.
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
 * Filters 'img' elements in post content to add 'srcset' and 'sizes' attributes.
 *
 * @see wp_make_content_images_responsive()
 *
 * @param string $content The raw post content to be filtered.
 * @return string Converted content with 'srcset' and 'sizes' attributes added to images.
 */
function make_content_images_responsive( $content ) {
	if ( is_media_site() ) {
		return $content;
	}

	return with_media_site(
		static function () use ( $content ) {
			// phpcs:ignore WordPress.WP.DeprecatedFunctions.wp_make_content_images_responsiveFound -- Retain the existing wrapper for older WordPress versions.
			return wp_make_content_images_responsive( $content );
		}
	);
}

remove_filter( 'the_content', 'wp_make_content_images_responsive' );
add_filter( 'the_content', __NAMESPACE__ . '\make_content_images_responsive' );
