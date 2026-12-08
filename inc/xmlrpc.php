<?php
/**
 * XML-RPC media methods.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

defined( 'ABSPATH' ) || exit;

/**
 * Fires after the XML-RPC user has been authenticated, but before the rest of the method logic begins, in order to
 * switch to the network media library site when querying media.
 *
 * @param string $name The method name.
 */
function switch_for_xmlrpc_media( string $name ) {
	$media_methods = [
		'metaWeblog.newMediaObject',
		'wp.getMediaItem',
		'wp.getMediaLibrary',
	];

	if ( in_array( $name, $media_methods, true ) ) {
		switch_to_media_site();
	}
}
add_action( 'xmlrpc_call', __NAMESPACE__ . '\switch_for_xmlrpc_media', 0 );
