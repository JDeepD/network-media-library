<?php
/**
 * Media library access across sites.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

add_filter( 'map_meta_cap', __NAMESPACE__ . '\allow_media_library_access', 10, 4 );
/**
 * Apply the current site's `upload_files` capability to the network media site.
 *
 * This grants a user access to the network media site's library, if that user has access to
 * the media library of the current site (whichever site the request has been made from).
 *
 * @param string[] $caps    Capabilities for meta capability.
 * @param string   $cap     Capability name.
 * @param int      $user_id The user ID.
 * @param array    $args    Adds the context to the cap. Typically the object ID.
 *
 * @return string[] Updated capabilities.
 */
function allow_media_library_access( array $caps, string $cap, int $user_id, array $args ): array {
	if ( get_current_blog_id() !== get_site_id() ) {
		return $caps;
	}

	if ( ! in_array( $cap, [ 'edit_post', 'upload_files' ], true ) ) {
		return $caps;
	}

	if ( 'edit_post' === $cap ) {
		$content = get_post( $args[0] );
		// Return if the post is null.
		if ( ! $content ) {
			return $caps;
		}
		if ( 'attachment' !== $content->post_type ) {
			return $caps;
		}

		// Substitute edit_post because the attachment exists only on the network media site.
		$cap = get_post_type_object( $content->post_type )->cap->create_posts;
	}

	/*
	 * By the time this function is called, we've already switched context to the network media site.
	 * Switch back to the original site -- where the initial request came in from.
	 */
	$user_has_permission = with_blog(
		(int) $GLOBALS['current_blog']->blog_id,
		static function () use ( $user_id, $cap ) {
			remove_filter( 'map_meta_cap', __NAMESPACE__ . '\allow_media_library_access', 10 );

			try {
				return user_can( $user_id, $cap );
			} finally {
				add_filter( 'map_meta_cap', __NAMESPACE__ . '\allow_media_library_access', 10, 4 );
			}
		}
	);

	return ( $user_has_permission ? [ 'exist' ] : $caps );
}
