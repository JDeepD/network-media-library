<?php
/**
 * WordPress VIP Files compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use Automattic\VIP\Files\ImageSizes;
use WP_HTML_Tag_Processor;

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
 * The cached sizes are regenerated when the file, dimensions or file size in the metadata change, for example after
 * `wp_update_attachment_metadata()` in the same request. VIP also reads the size settings once per request, in
 * `ImageSizes::$sizes`, on the site that first generates sizes. They're read for each site instead, so each
 * attachment gets the Settings → Media sizes of the site that stores it. Setting `ImageSizes::$sizes` to `null` makes
 * every site read its settings again and clears the cached sizes.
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
	static $site_sizes   = [];
	static $vip_sizes    = null;

	if ( ! is_array( $data ) || ! isset( $data['file'], $data['width'], $data['height'] ) || should_switch_for_attachment( $attachment_id ) ) {
		return $data;
	}

	// Something reset VIP's size settings since sizes were last generated.
	if ( null === ImageSizes::$sizes && null !== $vip_sizes ) {
		$cached_sizes = [];
		$site_sizes   = [];
		$vip_sizes    = null;
	}

	$site_id       = get_current_blog_id();
	$attachment_id = (int) $attachment_id;
	$fingerprint   = wp_json_encode( [ $data['file'], $data['width'], $data['height'], $data['filesize'] ?? null ] );

	if ( isset( $cached_sizes[ $site_id ][ $attachment_id ] ) && $fingerprint === $cached_sizes[ $site_id ][ $attachment_id ]['fingerprint'] ) {
		$data['sizes'] = $cached_sizes[ $site_id ][ $attachment_id ]['sizes'];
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

	// `ImageSizes` reads the current site's settings when they're `null`.
	ImageSizes::$sizes = $site_sizes[ $site_id ] ?? null;

	$image_sizes   = new ImageSizes( $attachment_id, $data );
	$data['sizes'] = $image_sizes->generate_sizes_meta();

	$site_sizes[ $site_id ] = ImageSizes::$sizes;
	$vip_sizes              = ImageSizes::$sizes;

	$cached_sizes[ $site_id ][ $attachment_id ] = [
		'fingerprint' => $fingerprint,
		'sizes'       => $data['sizes'],
	];

	return $data;
}

/**
 * Returns the attachment ID whose metadata VIP's Image block size fix reads.
 *
 * Like `A8C_Files::fix_img_block_sizes()`, this reads the `wp-image-{ID}` class of the first image in the rendered
 * block, which also has an ID set by Block Bindings. VIP leaves a block unchanged when its first figure has no size
 * class or `size-full`, so this returns 0 for those.
 *
 * @param mixed $block_content Rendered block HTML.
 * @return int Attachment ID, or 0.
 */
function get_vip_image_block_attachment_id( $block_content ): int {
	if ( ! is_string( $block_content ) || false === strpos( $block_content, 'wp-image-' ) ) {
		return 0;
	}

	$figure = new WP_HTML_Tag_Processor( $block_content );
	if ( ! $figure->next_tag( 'figure' ) || ! preg_match( '/size-([^\s"]+)/', (string) $figure->get_attribute( 'class' ), $size ) || 'full' === $size[1] ) {
		return 0;
	}

	$image = new WP_HTML_Tag_Processor( $block_content );
	if ( ! $image->next_tag( 'img' ) || ! preg_match( '/wp-image-(\d+)/', (string) $image->get_attribute( 'class' ), $id ) ) {
		return 0;
	}

	return (int) $id[1];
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
 * @param mixed    ...$args       Other arguments of the filter.
 * @return mixed Rendered block HTML.
 */
function vip_fix_image_block_sizes( callable $native, $block_content, ...$args ) {
	if ( ! should_switch_for_attachment( get_vip_image_block_attachment_id( $block_content ) ) ) {
		return $native( $block_content, ...$args );
	}

	return with_media_site(
		static function () use ( $native, $block_content, $args ) {
			return $native( $block_content, ...$args );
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
 * Returns whether two hostnames are the same, which ignores case.
 *
 * @param mixed  $host  Hostname.
 * @param string $other Other hostname.
 * @return bool Whether the hostnames are the same.
 */
function is_same_host( $host, string $other ): bool {
	return is_string( $host ) && 0 === strcasecmp( $host, $other );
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
	if ( ! is_string( $image_host ) || ( is_string( $photon_url ) && is_same_host( wp_parse_url( $photon_url, PHP_URL_HOST ), $image_host ) ) ) {
		return $photon_url;
	}

	foreach ( get_media_site_urls() as $url ) {
		if ( is_same_host( wp_parse_url( $url, PHP_URL_HOST ), $image_host ) ) {
			return $url;
		}
	}

	return $photon_url;
}

/**
 * Wraps each of VIP's `A8C_Files::fix_img_block_sizes()` callbacks at its registered priority.
 */
function wrap_vip_fix_img_block_sizes() {
	$hook = 'render_block_core/image';

	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$native = $callback['function'];
			if ( ! is_array( $native ) || ! isset( $native[0], $native[1] ) || ! ( $native[0] instanceof \A8C_Files ) || 'fix_img_block_sizes' !== $native[1] ) {
				continue;
			}

			remove_filter( $hook, $native, $priority );
			add_filter(
				$hook,
				static function ( $block_content, ...$args ) use ( $native ) {
					return vip_fix_image_block_sizes( $native, $block_content, ...$args );
				},
				$priority,
				$callback['accepted_args']
			);
		}
	}
}

/**
 * Replaces VIP Files callbacks that read attachments on the current site.
 *
 * VIP registers its image size and image CDN filters on `init` at the default priority, so this runs right after.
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
add_action( 'init', __NAMESPACE__ . '\setup_vip_files_compat', 11 );
