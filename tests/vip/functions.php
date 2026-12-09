<?php
/**
 * Stand-ins for VIP's image size filter and helpers.
 *
 * @package network-media-library
 */

use Automattic\VIP\Files\ImageSizes;

/**
 * Returns whether a domain is a VIP convenience domain.
 *
 * @param string $domain Domain.
 * @return bool Whether the domain is a VIP convenience domain.
 */
function is_vip_convenience_domain( string $domain ): bool {
	$domain = strtolower( $domain );

	return str_ends_with( $domain, '.go-vip.co' ) || str_ends_with( $domain, '.go-vip.net' );
}

/**
 * Adds VIP image sizes to attachment metadata, caching them by attachment ID alone like VIP does.
 *
 * The cache lives in a global so that each test starts empty.
 *
 * @param array|false $data          Attachment metadata.
 * @param int         $attachment_id Attachment ID.
 * @return array|false Attachment metadata.
 */
function a8c_files_maybe_inject_image_sizes( $data, $attachment_id ) {
	if ( empty( $data ) || ! isset( $data['file'], $data['width'], $data['height'] ) ) {
		return $data;
	}

	if ( isset( $GLOBALS['nml_test_vip_cached_sizes'][ $attachment_id ] ) ) {
		$data['sizes'] = $GLOBALS['nml_test_vip_cached_sizes'][ $attachment_id ];
		return $data;
	}

	$mime_type = get_post_mime_type( $attachment_id );
	if ( 1 !== preg_match( '!^image/!', (string) $mime_type ) ) {
		return $data;
	}

	if ( ! isset( $data['sizes'] ) || ! is_array( $data['sizes'] ) ) {
		$data['sizes'] = [];
	}

	$sizes_already_exist = ! empty( $data['sizes'] );

	if ( is_array( $GLOBALS['_wp_additional_image_sizes'] ?? null ) ) {
		$additional_sizes = $GLOBALS['_wp_additional_image_sizes'];
		$missing_sizes    = array_diff( array_keys( $additional_sizes ), array_keys( $data['sizes'] ) );

		if ( $sizes_already_exist && empty( $missing_sizes ) ) {
			return $data;
		}

		foreach ( $missing_sizes as $size ) {
			$data['sizes'][ $size ] = [
				'file'      => basename( $data['file'] ),
				'width'     => (int) $additional_sizes[ $size ]['width'],
				'height'    => (int) $additional_sizes[ $size ]['height'],
				'mime_type' => $mime_type,
			];
		}
	}

	$image_sizes   = new ImageSizes( $attachment_id, $data );
	$data['sizes'] = $image_sizes->generate_sizes_meta();

	$GLOBALS['nml_test_vip_cached_sizes'][ $attachment_id ] = $data['sizes'];

	return $data;
}
