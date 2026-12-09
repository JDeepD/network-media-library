<?php
/**
 * Stand-in for VIP's image size filter.
 *
 * @package network-media-library
 */

use Automattic\VIP\Files\ImageSizes;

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

	if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
		return $data;
	}

	$image_sizes   = new ImageSizes( $attachment_id, $data );
	$data['sizes'] = $image_sizes->generate_sizes_meta();

	$GLOBALS['nml_test_vip_cached_sizes'][ $attachment_id ] = $data['sizes'];

	return $data;
}
