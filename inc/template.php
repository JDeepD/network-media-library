<?php
/**
 * Template functions for attachments on the network media library site.
 *
 * Several core functions look up an attachment with `get_post()` on the current site before they run any filter,
 * so they return false or wrong data on other sites for an attachment on the media site. The plugin can't fix them
 * with hooks. Use the functions below, or call the core function inside `with_media_site()`:
 *
 * - `wp_get_attachment_url()`: use `get_attachment_url()`.
 * - `wp_get_attachment_caption()`: use `get_attachment_caption()`.
 * - `get_the_post_thumbnail_caption()`: use `get_attachment_caption( get_post_thumbnail_id( $post ) )`, which reads
 *   the post's thumbnail ID on the current site first. Don't call it inside `with_media_site()`, which would look
 *   up the post on the media site.
 * - `wp_attachment_is_image()` and `wp_attachment_is()`: use `attachment_is_image()`.
 * - `image_downsize()` called directly: use `downsize_image()`. When the media site has no image, such as for a PDF
 *   without a preview, core goes on to downsize the ID on the current site and can return an unrelated image.
 * - `has_custom_logo()`: use `has_custom_logo()` in this namespace.
 * - `wp_get_attachment_image()` called directly, for alt text, srcset and sizes: use `get_attachment_image()`.
 * - `wp_filter_content_tags()` called directly: call `add_media_image_attributes()` on the content first. Core calls
 *   it directly for block templates, template parts and the full content in the Latest Posts block, so images from
 *   the media site there get no width, height, srcset or sizes.
 * - `wp_get_attachment_link()`, `wp_get_attachment_metadata()`, `get_attached_file()`, `wp_mime_type_icon()`,
 *   and `get_post()` or `get_post_meta()` for an attachment.
 *
 * These work without help: `wp_get_attachment_image_src()`, `wp_get_attachment_image_url()`,
 * `get_the_post_thumbnail()`, `the_post_thumbnail()`, `get_the_post_thumbnail_url()`, `get_custom_logo()`,
 * `the_custom_logo()`, images in post content, excerpts and widgets, and the gallery shortcode.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

/**
 * Retrieves the URL for an attachment from the site that stores it.
 *
 * @param int $attachment_id Attachment ID.
 * @return string|false Attachment URL, otherwise false.
 */
function get_attachment_url( $attachment_id ) {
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
function get_attachment_caption( $attachment_id ) {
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
function downsize_image( $attachment_id, $size = 'medium' ) {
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
function attachment_is_image( $attachment_id ): bool {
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
function get_attachment_image( $attachment_id, $size = 'thumbnail', $icon = false, $attr = '' ) {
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
function has_custom_logo( $blog_id = 0 ): bool {
	$callback = static function () {
		$custom_logo_id = (int) get_theme_mod( 'custom_logo' );

		return $custom_logo_id && attachment_is_image( $custom_logo_id );
	};

	if ( ! empty( $blog_id ) && get_current_blog_id() !== (int) $blog_id ) {
		return with_blog( (int) $blog_id, $callback );
	}

	return $callback();
}
