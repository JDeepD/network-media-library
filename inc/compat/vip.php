<?php
/**
 * WordPress VIP Files compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use Automattic\VIP\Files\ImageSizes;

defined( 'ABSPATH' ) || exit;

/**
 * Adds VIP's generated image sizes to attachment metadata, cached for each site.
 *
 * This replaces VIP's `a8c_files_maybe_inject_image_sizes()` and generates the same sizes with VIP's `ImageSizes`.
 * VIP caches the sizes by attachment ID alone, so the first site that reads an ID decides its sizes for the rest of
 * the request. Core and VIP read media site attachment IDs on a content site before this plugin switches, for example
 * in VIP's `image_downsize` resizer, `wp_get_attachment_image()` and `wp_filter_content_tags()`. When the content site
 * has an unrelated attachment with the same ID, the media site attachment then gets that attachment's sizes, which
 * breaks its `srcset`, and the reverse happens for a local attachment read after a media site attachment.
 *
 * On a content site, local metadata for an ID that refers to the media site belongs to an unrelated attachment, so it's
 * returned unchanged.
 *
 * @param array|false $data          Attachment metadata.
 * @param int         $attachment_id Attachment ID.
 * @return array|false Attachment metadata.
 */
function vip_inject_image_sizes( $data, $attachment_id ) {
	static $cached_sizes = [];

	if ( empty( $data ) || ! isset( $data['file'], $data['width'], $data['height'] ) || should_switch_for_attachment( $attachment_id ) ) {
		return $data;
	}

	$site_id       = get_current_blog_id();
	$attachment_id = (int) $attachment_id;

	if ( isset( $cached_sizes[ $site_id ][ $attachment_id ] ) ) {
		$data['sizes'] = $cached_sizes[ $site_id ][ $attachment_id ];
		return $data;
	}

	$mime_type = get_post_mime_type( $attachment_id );
	if ( ! is_string( $mime_type ) || 0 !== strpos( $mime_type, 'image/' ) ) {
		return $data;
	}

	if ( ! isset( $data['sizes'] ) || ! is_array( $data['sizes'] ) ) {
		$data['sizes'] = [];
	}

	$additional_sizes = $GLOBALS['_wp_additional_image_sizes'] ?? null;
	if ( is_array( $additional_sizes ) ) {
		$missing_sizes = array_diff( array_keys( $additional_sizes ), array_keys( $data['sizes'] ) );

		// Like VIP, keep metadata that already has every theme size.
		if ( $data['sizes'] && ! $missing_sizes ) {
			return $data;
		}

		// VIP passes the theme sizes in the metadata it hands to `intermediate_image_sizes_advanced`.
		foreach ( $missing_sizes as $size ) {
			$data['sizes'][ $size ] = [
				'file'      => wp_basename( $data['file'] ),
				'width'     => (int) $additional_sizes[ $size ]['width'],
				'height'    => (int) $additional_sizes[ $size ]['height'],
				'mime_type' => $mime_type,
			];
		}
	}

	$image_sizes   = new ImageSizes( $attachment_id, $data );
	$data['sizes'] = $image_sizes->generate_sizes_meta();

	$cached_sizes[ $site_id ][ $attachment_id ] = $data['sizes'];

	return $data;
}

/**
 * Runs VIP's Image block size fix on the site that stores the attachment.
 *
 * `A8C_Files::fix_img_block_sizes()` sets the image's width and height from the size in its metadata. On a content
 * site it reads the metadata of an unrelated local attachment or finds none, so the block keeps no VIP dimensions and
 * core later adds the full image's width and height.
 *
 * @param callable $native        VIP's callback.
 * @param mixed    $block_content Rendered block HTML.
 * @param mixed    $block         Parsed block.
 * @return mixed Rendered block HTML.
 */
function vip_fix_image_block_sizes( callable $native, $block_content, $block ) {
	$attachment_id = is_array( $block ) ? (int) ( $block['attrs']['id'] ?? 0 ) : 0;

	if ( ! should_switch_for_attachment( $attachment_id ) ) {
		return $native( $block_content );
	}

	return with_media_site(
		static function () use ( $native, $block_content ) {
			return $native( $block_content );
		}
	);
}

/**
 * Returns the media site's home and site URLs.
 *
 * @return string[] The media site's home and site URLs.
 */
function get_media_site_urls(): array {
	static $urls = [];

	$site_id = get_site_id();
	if ( ! isset( $urls[ $site_id ] ) ) {
		$urls[ $site_id ] = with_media_site(
			static function () {
				return [ home_url(), site_url() ];
			}
		);
	}

	return $urls[ $site_id ];
}

/**
 * Serves media site images through the VIP files service on the media site's domain.
 *
 * VIP points Jetpack's image CDN at the current site's domain for that site's images. On a content site with its own
 * domain, a media site image outside a switch, such as in post content, falls back to the public Jetpack CDN.
 *
 * @param string $photon_url Image CDN domain.
 * @param string $image_url  Image URL.
 * @return string Image CDN domain.
 */
function vip_filter_photon_domain( $photon_url, $image_url ) {
	if ( get_site_id() === get_current_blog_id() || ! is_string( $image_url ) ) {
		return $photon_url;
	}

	$image_host = wp_parse_url( $image_url, PHP_URL_HOST );
	if ( ! is_string( $image_host ) || ( is_string( $photon_url ) && wp_parse_url( $photon_url, PHP_URL_HOST ) === $image_host ) ) {
		return $photon_url;
	}

	foreach ( get_media_site_urls() as $url ) {
		if ( wp_parse_url( $url, PHP_URL_HOST ) === $image_host ) {
			return $url;
		}
	}

	return $photon_url;
}

/**
 * Wraps VIP's `A8C_Files::fix_img_block_sizes()` callback at its registered priority.
 */
function wrap_vip_fix_img_block_sizes() {
	$hook = 'render_block_core/image';

	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$native = $callback['function'];
			if ( ! is_array( $native ) || ! ( $native[0] instanceof \A8C_Files ) || 'fix_img_block_sizes' !== $native[1] ) {
				continue;
			}

			remove_filter( $hook, $native, $priority );
			add_filter(
				$hook,
				static function ( $block_content, $block = null ) use ( $native ) {
					return vip_fix_image_block_sizes( $native, $block_content, $block );
				},
				$priority,
				2
			);

			return;
		}
	}
}

/**
 * Replaces VIP Files callbacks that read attachments on the current site.
 *
 * VIP registers its image size filter on `init` at the default priority, so this runs later on `init`.
 */
function setup_vip_files_compat() {
	$priority = has_filter( 'wp_get_attachment_metadata', 'a8c_files_maybe_inject_image_sizes' );
	if ( false !== $priority && class_exists( ImageSizes::class ) ) {
		remove_filter( 'wp_get_attachment_metadata', 'a8c_files_maybe_inject_image_sizes', $priority );
		add_filter( 'wp_get_attachment_metadata', __NAMESPACE__ . '\vip_inject_image_sizes', $priority, 2 );
	}

	wrap_vip_fix_img_block_sizes();

	$priority = has_filter( 'jetpack_photon_domain', [ 'A8C_Files_Utils', 'filter_photon_domain' ] );
	if ( false !== $priority ) {
		add_filter( 'jetpack_photon_domain', __NAMESPACE__ . '\vip_filter_photon_domain', $priority + 1, 2 );
	}
}
add_action( 'init', __NAMESPACE__ . '\setup_vip_files_compat', 20 );
