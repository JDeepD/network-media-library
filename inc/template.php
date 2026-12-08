<?php
/**
 * Template functions for attachments on the network media library site.
 *
 * Several core functions look up an attachment with `get_post()` on the current site before they run any filter,
 * so they return false or wrong data on other sites for an attachment on the media site. The plugin can't fix them
 * with hooks. Use these functions in their place:
 *
 * - `wp_get_attachment_url()`: use `nml_get_attachment_url()`.
 * - `wp_get_attachment_caption()`: use `nml_get_attachment_caption()`.
 * - `get_the_post_thumbnail_caption()`: use `nml_get_attachment_caption( get_post_thumbnail_id( $post ) )`, which
 *   reads the post's thumbnail ID on the current site first. Don't call it inside `nml_with_media_site()`, which
 *   would look up the post on the media site.
 * - `wp_attachment_is_image()` and `wp_attachment_is()`: use `nml_attachment_is_image()`.
 * - `image_downsize()` called directly: use `nml_image_downsize()`. When the media site has no image, such as for a
 *   PDF without a preview, core goes on to downsize the ID on the current site and can return an unrelated image.
 * - `has_custom_logo()`: use `nml_has_custom_logo()`.
 * - `wp_get_attachment_image()` called directly, for alt text, srcset and sizes: use `nml_get_attachment_image()`.
 * - `update_post_thumbnail_cache()` for posts rendered outside a loop: use `nml_prime_post_thumbnail_caches()`.
 *
 * Call these core functions inside `nml_with_media_site()`: `wp_get_attachment_link()`,
 * `wp_get_attachment_metadata()`, `get_attached_file()`, `wp_mime_type_icon()`, and `get_post()` or
 * `get_post_meta()` for an attachment.
 *
 * These work without help: `wp_get_attachment_image_src()`, `wp_get_attachment_image_url()`,
 * `get_the_post_thumbnail()`, `the_post_thumbnail()`, `get_the_post_thumbnail_url()`, `get_custom_logo()`,
 * `the_custom_logo()`, images in post content, excerpts and widgets, and the gallery shortcode.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

use function Network_Media_Library\get_post_ids;
use function Network_Media_Library\load_post_thumbnails;
use function Network_Media_Library\prime_query_thumbnail_caches;
use function Network_Media_Library\with_attachment_site;
use function Network_Media_Library\with_blog;
use function Network_Media_Library\with_media_site;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a callback in the network media library site context.
 *
 * @param callable $callback Callback to run on the media site.
 * @return mixed The callback result.
 */
function nml_with_media_site( callable $callback ) {
	return with_media_site( $callback );
}

/**
 * Retrieves the URL for an attachment from the site that stores it.
 *
 * @param int $attachment_id Attachment ID.
 * @return string|false Attachment URL, otherwise false.
 */
function nml_get_attachment_url( $attachment_id ) {
	return with_attachment_site(
		$attachment_id,
		static function () use ( $attachment_id ) {
			return wp_get_attachment_url( $attachment_id );
		}
	);
}

/**
 * Retrieves the caption for an attachment from the site that stores it.
 *
 * @param int $attachment_id Attachment ID.
 * @return string|false Attachment caption on success, false on failure.
 */
function nml_get_attachment_caption( $attachment_id ) {
	return with_attachment_site(
		$attachment_id,
		static function () use ( $attachment_id ) {
			return wp_get_attachment_caption( $attachment_id );
		}
	);
}

/**
 * Downsizes an image on the site that stores it.
 *
 * Unlike a direct call to `image_downsize()`, this returns false when the media site has no image for the attachment,
 * rather than an unrelated image with the same ID on the current site.
 *
 * @param int          $attachment_id Attachment ID for image.
 * @param string|int[] $size          Optional. Image size. Default 'medium'.
 * @return array|false Array of image data, or false if there is no image.
 */
function nml_image_downsize( $attachment_id, $size = 'medium' ) {
	return with_attachment_site(
		$attachment_id,
		static function () use ( $attachment_id, $size ) {
			return image_downsize( $attachment_id, $size );
		}
	);
}

/**
 * Determines whether an attachment is an image, on the site that stores it.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool Whether the attachment is an image.
 */
function nml_attachment_is_image( $attachment_id ): bool {
	return with_attachment_site(
		$attachment_id,
		static function () use ( $attachment_id ) {
			return wp_attachment_is_image( $attachment_id );
		}
	);
}

/**
 * Gets an HTML img element for an attachment, rendered on the site that stores it.
 *
 * @param int          $attachment_id Image attachment ID.
 * @param string|int[] $size          Optional. Image size. Default 'thumbnail'.
 * @param bool         $icon          Optional. Whether the image should be treated as an icon. Default false.
 * @param string|array $attr          Optional. Attributes for the image markup. Default empty.
 * @return string HTML img element or empty string on failure.
 */
function nml_get_attachment_image( $attachment_id, $size = 'thumbnail', $icon = false, $attr = '' ) {
	return with_attachment_site(
		$attachment_id,
		static function () use ( $attachment_id, $size, $icon, $attr ) {
			return wp_get_attachment_image( $attachment_id, $size, $icon, $attr );
		}
	);
}

/**
 * Determines whether a site has a custom logo, checking the logo on the site that stores it.
 *
 * Core's `has_custom_logo()` has no filter, so it returns false for a logo on the network media library site.
 *
 * @param int $blog_id Optional. ID of the blog in question. Default is the ID of the current blog.
 * @return bool Whether the site has a custom logo or not.
 */
function nml_has_custom_logo( $blog_id = 0 ): bool {
	$callback = static function () {
		$custom_logo_id = (int) get_theme_mod( 'custom_logo' );

		return $custom_logo_id && nml_attachment_is_image( $custom_logo_id );
	};

	if ( ! empty( $blog_id ) && get_current_blog_id() !== (int) $blog_id ) {
		return with_blog( (int) $blog_id, $callback );
	}

	return $callback();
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
function nml_prime_post_thumbnail_caches( $posts ) {
	if ( $posts instanceof WP_Query ) {
		prime_query_thumbnail_caches( [ $posts ] );
	} else {
		load_post_thumbnails( get_post_ids( (array) $posts ) );
	}
}
