<?php
/**
 * Media library access across sites.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;

/**
 * Gets the originating site ID when a request has switched to the shared media site.
 *
 * @return int Originating site ID, or zero outside cross-site media operations.
 */
function get_cross_site_media_origin(): int {
	$site_id        = get_current_blog_id();
	$origin_site_id = (int) $GLOBALS['current_blog']->blog_id;

	return $site_id !== $origin_site_id && get_site_id() === $site_id ? $origin_site_id : 0;
}

/**
 * Checks whether the deletion policy permits removing a shared attachment from another site.
 *
 * Returns false if a policy callback re-enters this check.
 *
 * @param int $attachment_id The attachment ID on the media site.
 * @param int $user_id       The user ID.
 * @param int $origin_site_id The originating site ID.
 * @return bool Whether the cross-site deletion policy allows the operation.
 */
function allows_cross_site_attachment_deletion( int $attachment_id, int $user_id, int $origin_site_id ): bool {
	static $checking = false;

	if ( $checking ) {
		return false;
	}

	$checking = true;
	try {
		/**
		 * Filters whether to allow deleting or trashing a shared attachment from another site.
		 *
		 * Runs in the media-site context. A capability check still requires the user's
		 * WordPress deletion capabilities on the originating site.
		 *
		 * @param bool $allowed        Whether to allow removal. Default false.
		 * @param int  $attachment_id  The attachment ID on the media site.
		 * @param int  $user_id        The user being checked, or the current user for direct deletion. Zero when logged out.
		 * @param int  $origin_site_id The originating site ID.
		 */
		return true === apply_filters( 'network-media-library/allow_delete', false, $attachment_id, $user_id, $origin_site_id );
	} finally {
		$checking = false;
	}
}

/**
 * Checks the mapped media capabilities against the role on the originating site.
 *
 * @param string[] $caps    Capabilities for the meta capability.
 * @param string   $cap     Capability name.
 * @param int      $user_id The user ID.
 * @param array    $args    Adds the context to the cap. Typically the object ID.
 * @return string[] Updated capabilities.
 */
function allow_media_library_access( array $caps, string $cap, int $user_id, array $args ): array {
	if ( ! in_array( $cap, [ 'edit_post', 'delete_post', 'upload_files' ], true ) || in_array( 'do_not_allow', $caps, true ) ) {
		return $caps;
	}

	$origin_site_id = get_cross_site_media_origin();
	if ( ! $origin_site_id ) {
		return $caps;
	}

	if ( 'upload_files' !== $cap ) {
		$attachment = isset( $args[0] ) ? get_post( $args[0] ) : null;
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $caps;
		}

		if ( 'delete_post' === $cap && ! allows_cross_site_attachment_deletion( $attachment->ID, $user_id, $origin_site_id ) ) {
			return [ 'do_not_allow' ];
		}

		if ( 'edit_post' === $cap ) {
			// Keep the existing requirement that users can upload media before they can edit it.
			$post_type = get_post_type_object( 'attachment' );
			if ( ! $post_type ) {
				return [ 'do_not_allow' ];
			}

			$caps[] = $post_type->cap->create_posts;
		}
	}

	// Core has already mapped the object capability on the media site.
	$allowed = with_blog(
		$origin_site_id,
		static function () use ( $user_id, $caps ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return false;
			}

			foreach ( $caps as $required_cap ) {
				if ( ! user_can( $user, $required_cap ) ) {
					return false;
				}
			}

			return true;
		}
	);

	return $allowed ? [ 'exist' ] : [ 'do_not_allow' ];
}
add_filter( 'map_meta_cap', __NAMESPACE__ . '\\allow_media_library_access', 10, 4 );

/**
 * Protects shared attachments when callers delete or trash without a capability check.
 *
 * @param WP_Post|false|null $result The result of an earlier filter, or null to proceed.
 * @param WP_Post            $post   The post being deleted or trashed.
 * @return WP_Post|false|null The deletion result, or null to proceed.
 */
function protect_shared_attachment( $result, WP_Post $post ) {
	if ( 'attachment' !== $post->post_type ) {
		return $result;
	}

	$origin_site_id = get_cross_site_media_origin();
	if ( $origin_site_id && ! allows_cross_site_attachment_deletion( $post->ID, get_current_user_id(), $origin_site_id ) ) {
		return false;
	}

	return $result;
}
add_filter( 'pre_delete_attachment', __NAMESPACE__ . '\\protect_shared_attachment', 0, 2 );
add_filter( 'pre_trash_post', __NAMESPACE__ . '\\protect_shared_attachment', 0, 2 );

/**
 * Preserves the stored status when a cross-site update tries to remove an attachment.
 *
 * @param array $data    Processed attachment data to write.
 * @param array $postarr Sanitized input, including the ID for an update.
 * @return array Attachment data to write.
 */
function protect_shared_attachment_status( array $data, array $postarr ): array {
	if ( empty( $postarr['ID'] ) || ! in_array( $data['post_status'], [ 'auto-draft', 'trash' ], true ) ) {
		return $data;
	}

	$origin_site_id = get_cross_site_media_origin();
	if ( ! $origin_site_id ) {
		return $data;
	}

	$attachment = get_post( (int) $postarr['ID'] );
	if ( ! $attachment || 'attachment' !== $attachment->post_type || $attachment->post_status === $data['post_status'] ) {
		return $data;
	}

	if ( 'auto-draft' === $data['post_status'] || ! allows_cross_site_attachment_deletion( $attachment->ID, get_current_user_id(), $origin_site_id ) ) {
		$data['post_status'] = $attachment->post_status;
	}

	return $data;
}
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\\protect_shared_attachment_status', 10, 2 );
