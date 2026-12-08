<?php
/**
 * Template functions for attachments on the network media library site.
 *
 * Several core functions look up an attachment with `get_post()` on the current site before they run any filter,
 * so they return false or wrong data on other sites for an attachment on the media site. The plugin can't fix them
 * with hooks. Use the functions below, or call the core function inside `with_media_site()`:
 *
 * - `wp_get_attachment_url()`: use `get_attachment_url()`.
 * - `wp_get_attachment_caption()` and `get_the_post_thumbnail_caption()`: use `get_attachment_caption()`.
 * - `wp_attachment_is_image()` and `wp_attachment_is()`: use `attachment_is_image()`.
 * - `wp_get_attachment_image()` called directly, for alt text, srcset and sizes: use `get_attachment_image()`.
 * - `wp_get_attachment_link()`, `wp_get_attachment_metadata()`, `get_attached_file()`, `wp_mime_type_icon()`,
 *   and `get_post()` or `get_post_meta()` for an attachment.
 *
 * These work without help: `wp_get_attachment_image_src()`, `wp_get_attachment_image_url()`,
 * `get_the_post_thumbnail()`, `the_post_thumbnail()`, `get_the_post_thumbnail_url()`, content images, and the
 * gallery shortcode.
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
