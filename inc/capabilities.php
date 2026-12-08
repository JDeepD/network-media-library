<?php
/**
 * Media library access across sites.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;

defined( 'ABSPATH' ) || exit;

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
 * Checks whether WordPress is cleaning up a failed image upload for its uploader.
 *
 * @param int $attachment_id The attachment ID on the media site.
 * @param int $user_id       The user ID.
 * @return bool Whether this attachment is eligible for cleanup.
 */
function is_failed_image_upload_cleanup( int $attachment_id, int $user_id ): bool {
	if ( ! doing_action( 'wp_ajax_media-create-image-subsizes' ) || ! wp_doing_ajax() ) {
		return false;
	}

	if ( $attachment_id < 1 || ! $user_id || get_current_user_id() !== $user_id ) {
		return false;
	}

	// Core verifies the media-form nonce before checking the delete capability.
	// phpcs:disable WordPress.Security.NonceVerification.Missing
	if ( empty( $_POST['_wp_upload_failed_cleanup'] ) || ! is_numeric( $_POST['attachment_id'] ?? null ) || $attachment_id !== (int) $_POST['attachment_id'] ) {
		return false;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$attachment = get_post( $attachment_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type || $user_id !== (int) $attachment->post_author ) {
		return false;
	}

	// Match the ten-minute window in wp_ajax_media_create_image_subsizes().
	$uploaded_at = strtotime( $attachment->post_date_gmt . ' UTC' );
	$age         = time() - $uploaded_at;

	return false !== $uploaded_at && $age >= 0 && $age < 10 * MINUTE_IN_SECONDS && wp_attachment_is_image( $attachment );
}

/**
 * Checks whether the deletion policy permits removing a shared attachment from another site.
 *
 * Returns false if a policy callback re-enters this check.
 *
 * @param int  $attachment_id        The attachment ID on the media site.
 * @param int  $user_id              The user ID.
 * @param int  $origin_site_id       The originating site ID.
 * @param bool $allow_upload_cleanup Whether to consider the failed-upload exception for permanent deletion.
 * @return bool Whether the cross-site deletion policy allows the operation.
 */
function allows_cross_site_attachment_deletion( int $attachment_id, int $user_id, int $origin_site_id, bool $allow_upload_cleanup = false ): bool {
	static $checking = false;

	if ( $checking ) {
		return false;
	}

	$checking = true;
	try {
		$allowed = $allow_upload_cleanup && is_failed_image_upload_cleanup( $attachment_id, $user_id );

		/**
		 * Filters whether to allow deleting or trashing a shared attachment from another site.
		 *
		 * Runs in the media-site context. A capability check still requires the user's
		 * WordPress deletion capabilities on the originating site.
		 *
		 * @param bool $allowed        Whether to allow removal. Defaults to allowing failed-upload cleanup only.
		 * @param int  $attachment_id  The attachment ID on the media site.
		 * @param int  $user_id        The user being checked, or the current user for direct deletion. Zero when logged out.
		 * @param int  $origin_site_id The originating site ID.
		 */
		return true === apply_filters( 'network-media-library/allow_delete', $allowed, $attachment_id, $user_id, $origin_site_id );
	} finally {
		$checking = false;
	}
}

/**
 * Checks the mapped media capabilities against the role on the originating site.
 *
 * @param string[] $caps             Capabilities for the meta capability.
 * @param string   $cap              Capability name.
 * @param int      $user_id          The user ID.
 * @param array    $args             Adds the context to the cap. Typically the object ID.
 * @param bool     $media_collection Whether core is checking the REST media collection's edit context.
 * @return string[] Updated capabilities.
 */
function allow_media_library_access( array $caps, string $cap, int $user_id, array $args, bool $media_collection = false ): array {
	$attachment_cap = in_array( $cap, [ 'read_post', 'edit_post', 'delete_post' ], true );
	$media_cap      = 'upload_files' === $cap
		|| ( 'edit_posts' === $cap && $media_collection )
		|| ( 'read_private_posts' === $cap && doing_action( 'wp_ajax_query-attachments' ) )
		|| ( 'edit_theme_options' === $cap && doing_action( 'wp_ajax_custom-header-crop' ) );

	if ( ( ! $attachment_cap && ! $media_cap ) || in_array( 'do_not_allow', $caps, true ) ) {
		return $caps;
	}

	$origin_site_id = get_cross_site_media_origin();
	if ( ! $origin_site_id ) {
		return $caps;
	}

	if ( $attachment_cap ) {
		$attachment = isset( $args[0] ) ? get_post( $args[0] ) : null;
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $caps;
		}

		if ( 'delete_post' === $cap && ! allows_cross_site_attachment_deletion( $attachment->ID, $user_id, $origin_site_id, true ) ) {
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

	// Core mapped the requirements on the media site. Evaluate them on the originating site.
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
 * @param WP_Post|false|null $result       The result of an earlier filter, or null to proceed.
 * @param WP_Post            $post         The post being deleted or trashed.
 * @param bool               $force_delete Whether to bypass the Trash. Passed only by pre_delete_attachment.
 * @return WP_Post|false|null The deletion result, or null to proceed.
 */
function protect_shared_attachment( $result, WP_Post $post, bool $force_delete = false ) {
	if ( 'attachment' !== $post->post_type ) {
		return $result;
	}

	$origin_site_id = get_cross_site_media_origin();
	if ( ! $origin_site_id ) {
		return $result;
	}

	// Require the normal delete capability for cleanup even when a caller skips the check.
	$allow_upload_cleanup = $force_delete && doing_action( 'wp_ajax_media-create-image-subsizes' ) && current_user_can( 'delete_post', $post->ID );

	return allows_cross_site_attachment_deletion( $post->ID, get_current_user_id(), $origin_site_id, $allow_upload_cleanup ) ? $result : false;
}
add_filter( 'pre_delete_attachment', __NAMESPACE__ . '\\protect_shared_attachment', 0, 3 );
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
