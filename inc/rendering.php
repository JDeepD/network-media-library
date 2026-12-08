<?php
/**
 * Attachment images, galleries, and content images.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

/**
 * Filters the image src result so its URL points to the network media library site.
 *
 * @param array|false  $image         Either array with src, width & height, icon src, or false.
 * @param int          $attachment_id Image attachment ID.
 * @param string|array $size          Size of image. Image size or array of width and height values.
 * @param bool         $icon          Whether the image should be treated as an icon.
 * @return array|false Either array with src, width & height, icon src, or false.
 */
function filter_wp_get_attachment_image_src( $image, $attachment_id, $size, bool $icon ) {
	static $switched = false;

	if ( $switched ) {
		return $image;
	}

	if ( is_media_site() ) {
		return $image;
	}

	return with_media_site(
		static function () use ( $attachment_id, $size, $icon, &$switched ) {
			$switched = true;
			try {
				return wp_get_attachment_image_src( $attachment_id, $size, $icon );
			} finally {
				$switched = false;
			}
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
