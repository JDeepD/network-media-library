<?php
/**
 * Media uploads, admin media requests, and the featured image meta box.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Prevents attempts to attach an attachment to a content-site post ID during upload.
 */
function prevent_attaching() {
	if ( get_current_blog_id() === get_site_id() && ! get_cross_site_media_origin() ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- Strip cross-site parent IDs before core validates the upload.
	unset( $_REQUEST['post_id'], $_POST['post_id'] );

	if ( isset( $_REQUEST['post_data'] ) && is_array( $_REQUEST['post_data'] ) ) {
		unset( $_REQUEST['post_data']['parent_id'], $_REQUEST['post_data']['post_parent'] );
	}

	if ( isset( $_POST['post_data'] ) && is_array( $_POST['post_data'] ) ) {
		unset( $_POST['post_data']['parent_id'], $_POST['post_data']['post_parent'] );
	}
	// phpcs:enable WordPress.Security.NonceVerification
}

/**
 * Switches `async-upload.php` requests to the media site unless fetching a local legacy attachment.
 */
function switch_async_upload_to_media_site() {
	if ( get_current_blog_id() === get_site_id() ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Decide which site owns the target attachment before core reads it.
	if ( ! empty( $_REQUEST['fetch'] ) && ! empty( $_REQUEST['attachment_id'] ) ) {
		$attachment_id = (int) $_REQUEST['attachment_id'];
		if ( $attachment_id > 0 && ! is_media_site_attachment( $attachment_id ) ) {
			return;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	switch_to_media_site_until_shutdown();
}

// Allow users to upload attachments.
add_action( 'load-async-upload.php', __NAMESPACE__ . '\switch_async_upload_to_media_site', 0 );

/**
 * Extracts the target attachment ID for a single-item core media AJAX action.
 *
 * @param string $action AJAX action name without the `wp_ajax_` prefix.
 * @return int Positive attachment ID when present, or 0 for collection/upload/unknown actions.
 */
function get_ajax_attachment_id( string $action ): int {
	// phpcs:disable WordPress.Security.NonceVerification -- Only reads the target ID to check site ownership before core verifies the nonce.
	switch ( $action ) {
		case 'get-attachment':
		case 'save-attachment':
		case 'save-attachment-compat':
			return absint( $_REQUEST['id'] ?? 0 );

		case 'crop-image':
		case 'custom-header-crop':
			return absint( $_POST['id'] ?? 0 );

		case 'media-create-image-subsizes':
		case 'custom-header-add':
		case 'custom-header-remove':
		case 'custom-background-add':
			return absint( $_POST['attachment_id'] ?? 0 );

		case 'image-editor':
			return absint( $_POST['postid'] ?? 0 );

		case 'imgedit-preview':
			return absint( $_GET['postid'] ?? 0 );

		case 'set-attachment-thumbnail':
			return absint( $_POST['thumbnail_id'] ?? 0 );

		case 'send-attachment-to-editor':
			return is_array( $_POST['attachment'] ?? null ) ? absint( $_POST['attachment']['id'] ?? 0 ) : 0;

		default:
			return 0;
	}
	// phpcs:enable WordPress.Security.NonceVerification
}

/**
 * Switches an authenticated media AJAX action to the media site when targeting shared media.
 *
 * Skips switching for legacy local attachments and preserves the content site's active stylesheet
 * for custom header and background meta operations.
 */
function switch_ajax_to_media_site() {
	if ( get_current_blog_id() === get_site_id() ) {
		return;
	}

	$hook          = (string) current_action();
	$action        = 0 === strpos( $hook, 'wp_ajax_' ) ? substr( $hook, 8 ) : '';
	$attachment_id = get_ajax_attachment_id( $action );

	if ( $attachment_id > 0 && ! is_media_site_attachment( $attachment_id ) ) {
		return;
	}

	$preserve_stylesheet = in_array(
		$action,
		[ 'custom-header-crop', 'custom-header-add', 'custom-header-remove', 'custom-background-add' ],
		true
	);

	if ( ! $preserve_stylesheet ) {
		switch_to_media_site_until_shutdown();
		return;
	}

	$stylesheet        = get_stylesheet();
	$filter_stylesheet = static function () use ( $stylesheet ): string {
		return $stylesheet;
	};
	$on_restore        = static function () use ( $filter_stylesheet ): void {
		remove_filter( 'stylesheet', $filter_stylesheet, PHP_INT_MAX );
	};

	if ( switch_to_media_site_until_shutdown( $on_restore ) ) {
		add_filter( 'stylesheet', $filter_stylesheet, PHP_INT_MAX );
	}
}

/**
 * Registers the AJAX actions that switch to the media site.
 *
 * Intentionally omitted (unsupported for a plain site switch because they mix a local post ID
 * with media-site attachment IDs):
 * - `set-post-thumbnail`: checks `edit_post` and writes `_thumbnail_id` on the local post.
 * - `get-post-thumbnail-html`: checks `edit_post` on the local post (the meta box markup is
 *   fixed by `filter_admin_post_thumbnail_html()`).
 * - `save-attachment-order`: checks `edit_post` on the local post before updating `menu_order`
 *   on attachments.
 * - `parse-media-shortcode`: loads and checks `edit_post` on the local post before expanding
 *   media shortcodes.
 */
function register_ajax_switches() {
	/**
	 * Filters the authenticated admin-ajax actions that switch to the media site.
	 *
	 * Register the filter before plugins_loaded at the default priority.
	 *
	 * @param string[] $ajax_actions Action names without the wp_ajax_ prefix.
	 */
	$ajax_actions = apply_filters(
		'network-media-library/ajax_actions',
		[
			'upload-attachment',
			'media-create-image-subsizes',
			'get-attachment',
			'save-attachment',
			'save-attachment-compat',
			'set-attachment-thumbnail',
			'image-editor',
			'imgedit-preview',
			'crop-image',
			'custom-header-crop',
			'custom-header-add',
			'custom-header-remove',
			'custom-background-add',
			'query-attachments',
			'send-attachment-to-editor',
		]
	);

	foreach ( $ajax_actions as $ajax_action ) {
		add_action( 'wp_ajax_' . $ajax_action, __NAMESPACE__ . '\switch_ajax_to_media_site', 0 );
	}

	// Register parent strippers after the switch callbacks at priority 0, strictly before core's priority 1 handlers.
	add_action( 'wp_ajax_upload-attachment', __NAMESPACE__ . '\prevent_attaching', 0 );
	add_action( 'wp_ajax_save-attachment', __NAMESPACE__ . '\clear_ajax_attachment_parent', 0 );
	add_action( 'wp_ajax_send-attachment-to-editor', __NAMESPACE__ . '\clear_send_attachment_parent', 0 );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\register_ajax_switches' );

// Allow attachments to be uploaded without a corresponding post on the network media library site.
add_action( 'load-async-upload.php', __NAMESPACE__ . '\prevent_attaching', 0 );

/**
 * Updates `_wp_attachment_custom_header_last_used_{stylesheet}` on the media site after Customizer save.
 *
 * Prevents `Custom_Image_Header::customize_set_last_used()` from writing header meta onto an
 * unrelated colliding local post when the selected header image belongs to the media site.
 *
 * @param \WP_Customize_Manager $wp_customize Customize manager instance.
 */
function sync_custom_header_last_used_on_media_site( $wp_customize ) {
	global $custom_image_header;

	if ( get_current_blog_id() === get_site_id() || ! is_object( $custom_image_header ) || ! method_exists( $custom_image_header, 'customize_set_last_used' ) ) {
		return;
	}

	$priority = has_action( 'customize_save_after', [ $custom_image_header, 'customize_set_last_used' ] );
	if ( false === $priority ) {
		return;
	}

	$setting = $wp_customize->get_setting( 'header_image_data' );
	$data    = $setting ? $setting->post_value() : null;
	if ( ! is_array( $data ) || empty( $data['attachment_id'] ) || ! is_media_site_attachment( $data['attachment_id'] ) ) {
		return;
	}

	$attachment_id = (int) $data['attachment_id'];
	$key           = '_wp_attachment_custom_header_last_used_' . get_stylesheet();

	remove_action( 'customize_save_after', [ $custom_image_header, 'customize_set_last_used' ], $priority );
	$readd = null;
	$readd = static function () use ( $custom_image_header, $priority, &$readd ) {
		remove_action( 'customize_save_after', $readd, $priority + 1 );
		add_action( 'customize_save_after', [ $custom_image_header, 'customize_set_last_used' ], $priority );
	};
	add_action( 'customize_save_after', $readd, $priority + 1 );

	with_media_site(
		static function () use ( $attachment_id, $key ) {
			update_post_meta( $attachment_id, $key, time() );
		}
	);
}
add_action( 'customize_save_after', __NAMESPACE__ . '\sync_custom_header_last_used_on_media_site', 9 );

/**
 * Uploads a file submitted through the built-in HTML form.
 */
function handle_browser_upload() {
	// The nonce is checked before processing the upload.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Identify the upload form submission.
	if ( get_current_blog_id() === get_site_id() || ! isset( $_POST['html-upload'] ) || empty( $_FILES ) ) {
		return;
	}

	if ( ! current_user_can( 'upload_files' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to upload files.' ) );
	}

	check_admin_referer( 'media-form' );
	prevent_attaching();
	$upload_id = with_media_site(
		static function () {
			return media_handle_upload( 'async-upload', 0 );
		}
	);

	if ( is_wp_error( $upload_id ) ) {
		wp_die( esc_html( $upload_id->get_error_message() ) );
	}

	wp_safe_redirect( admin_url( 'upload.php' ) );
	exit;
}
add_action( 'load-media-new.php', __NAMESPACE__ . '\handle_browser_upload', 0 );
add_action( 'load-media-upload.php', __NAMESPACE__ . '\handle_browser_upload', 0 );

/**
 * Keeps a content site's parent ID out of attachment updates.
 */
function clear_ajax_attachment_parent() {
	// Core verifies the attachment nonce before applying the remaining changes.
	// phpcs:disable WordPress.Security.NonceVerification -- Drop the parent from the request.
	if ( ! get_cross_site_media_origin() ) {
		return;
	}

	if ( isset( $_REQUEST['changes'] ) && is_array( $_REQUEST['changes'] ) ) {
		unset( $_REQUEST['changes']['parent'] );
	}

	if ( isset( $_POST['changes'] ) && is_array( $_POST['changes'] ) ) {
		unset( $_POST['changes']['parent'] );
	}
	// phpcs:enable WordPress.Security.NonceVerification
}

/**
 * Keeps a content site's post ID from attaching shared media during classic editor insertion.
 */
function clear_send_attachment_parent() {
	if ( get_cross_site_media_origin() ) {
		// Core casts `$_POST['post_id']` directly without `isset()`, so zero it instead of unsetting.
		$_POST['post_id']    = 0;
		$_REQUEST['post_id'] = 0;
	}
}

/**
 * Keeps a content site's parent ID out of the shared attachment query.
 *
 * @param array $query Attachment query arguments.
 * @return array Attachment query arguments.
 */
function filter_ajax_attachment_query( array $query ): array {
	if ( get_cross_site_media_origin() ) {
		unset( $query['post_parent'] );
	}

	return $query;
}
add_filter( 'ajax_query_attachments_args', __NAMESPACE__ . '\filter_ajax_attachment_query' );

/**
 * Redirects Media screen requests on non-media sites to grid mode.
 *
 * Grid mode lists the media site's attachments through the switched `query-attachments` action.
 * List mode, and the bulk, delete, attach and detach actions that `upload.php` processes, run on
 * the local site, where a media-site attachment ID can refer to an unrelated local post.
 */
function redirect_upload_screen_to_grid() {
	if ( get_current_blog_id() === get_site_id() ) {
		return;
	}

	// Each parameter is allowed only when absent or set to the value grid mode uses.
	$grid_values = [
		'mode'           => 'grid',
		'action'         => '-1',
		'action2'        => '-1',
		'delete_all'     => null,
		'delete_all2'    => null,
		'found_post_id'  => null,
		'parent_post_id' => null,
	];

	// `upload.php` reads the mode from `$_GET` and the actions from `$_REQUEST`, which merges `$_POST` over `$_GET`.
	// phpcs:ignore WordPress.Security.NonceVerification -- Nothing is processed; the request is redirected.
	foreach ( [ $_GET, $_POST ] as $request ) {
		foreach ( $grid_values as $param => $grid_value ) {
			if ( isset( $request[ $param ] ) && $grid_value !== $request[ $param ] ) {
				wp_safe_redirect( admin_url( 'upload.php?mode=grid' ) );
				exit;
			}
		}
	}
}
add_action( 'load-upload.php', __NAMESPACE__ . '\redirect_upload_screen_to_grid', 0 );

/**
 * Uses grid mode for the Media screen on non-media sites, whatever mode the user last chose.
 *
 * @param mixed $mode The user's saved Media screen mode.
 * @return mixed The saved mode on the media site, otherwise `grid`.
 */
function filter_media_library_mode( $mode ) {
	return get_current_blog_id() === get_site_id() ? $mode : 'grid';
}
add_filter( 'get_user_option_media_library_mode', __NAMESPACE__ . '\filter_media_library_mode' );

/**
 * Returns whether the current user can edit an attachment directly in the media site's admin.
 *
 * Temporarily disables `allow_media_library_access()` so the check reflects the user's actual
 * capabilities on the media site rather than translated originating-site permissions.
 *
 * @param int $attachment_id Attachment post ID on the media site.
 * @return bool Whether the current user can open the attachment edit screen on the media site.
 */
function current_user_can_edit_on_media_site( int $attachment_id ): bool {
	if ( $attachment_id <= 0 || ! ( is_super_admin() || is_user_member_of_blog( 0, get_site_id() ) ) ) {
		return false;
	}

	$check = static function () use ( $attachment_id ) {
		$callback = __NAMESPACE__ . '\allow_media_library_access';
		$priority = has_filter( 'map_meta_cap', $callback );

		if ( false !== $priority ) {
			remove_filter( 'map_meta_cap', $callback, $priority );
		}

		try {
			return current_user_can( 'edit_post', $attachment_id );
		} finally {
			if ( false !== $priority ) {
				add_filter( 'map_meta_cap', $callback, $priority, 4 );
			}
		}
	};

	return (bool) ( get_current_blog_id() === get_site_id() ? $check() : with_media_site( $check ) );
}

/**
 * Empties edit links to media-site attachments that the user cannot edit on the media site.
 *
 * Runs only while a non-media-site request is switched to the media site, so local posts and
 * attachments keep their links.
 *
 * @param string $link    The edit link.
 * @param int    $post_id Post ID.
 * @return string The edit link, or an empty string.
 */
function filter_get_edit_post_link( $link, $post_id ) {
	$post_id = (int) $post_id;

	if ( ! $link || $post_id <= 0 || ! get_cross_site_media_origin() || 'attachment' !== get_post_type( $post_id ) ) {
		return $link;
	}

	return current_user_can_edit_on_media_site( $post_id ) ? $link : '';
}
add_filter( 'get_edit_post_link', __NAMESPACE__ . '\filter_get_edit_post_link', 10, 2 );

/**
 * Filters the attachment data prepared for JavaScript.
 *
 * @param array   $response   Array of prepared attachment data.
 * @param WP_Post $attachment Attachment object.
 * @return array Array of prepared attachment data.
 */
function filter_wp_prepare_attachment_for_js( array $response, WP_Post $attachment ): array {
	$attachment_id = (int) $attachment->ID;

	if ( get_current_blog_id() === get_site_id() ) {
		if ( ! get_cross_site_media_origin() ) {
			return $response;
		}
	} elseif ( $attachment_id > 0 && ! is_media_site_attachment( $attachment_id ) ) {
		return $response;
	}

	// Prevent media from being deleted from any site other than the network media library site.
	// This is needed in order to prevent incorrect posts from being deleted on the local site.
	unset( $response['nonces']['delete'] );

	// Remove the "Edit more details" link unless the user can access the edit screen on the media site.
	if ( empty( $response['editLink'] ) || ! current_user_can_edit_on_media_site( $attachment_id ) ) {
		unset( $response['editLink'] );
	}

	return $response;
}
add_filter( 'wp_prepare_attachment_for_js', __NAMESPACE__ . '\filter_wp_prepare_attachment_for_js', 0, 2 );

/**
 * Renders the classic editor's featured image meta box for a media-site thumbnail.
 *
 * Core only shows the image when `get_post()` finds the thumbnail ID on the local site, so it
 * leaves out the image and the remove link, or renders an image without its alt text and
 * `srcset`. This builds the same markup with the image rendered on the media site.
 *
 * @param string          $content      Admin post thumbnail HTML markup.
 * @param int             $post_id      Post ID.
 * @param int|string|null $thumbnail_id Thumbnail attachment ID, or null if there isn't one.
 * @return string Admin post thumbnail HTML markup.
 */
function filter_admin_post_thumbnail_html( $content, $post_id, $thumbnail_id ) {
	$post = get_post( $post_id );

	if ( ! $post || ! $thumbnail_id || ! should_switch_for_attachment( $thumbnail_id ) ) {
		return $content;
	}

	$size = has_image_size( 'post-thumbnail' ) ? 'post-thumbnail' : [ 266, 266 ];

	/** This filter is documented in wp-admin/includes/post.php */
	$size  = apply_filters( 'admin_post_thumbnail_size', $size, $thumbnail_id, $post );
	$image = nml_get_attachment_image( (int) $thumbnail_id, $size );

	if ( ! $image ) {
		return $content;
	}

	return sprintf(
		'<p class="hide-if-no-js"><a href="%1$s" id="set-post-thumbnail" aria-describedby="set-post-thumbnail-desc" class="thickbox" role="button" aria-haspopup="dialog" aria-controls="wp-media-modal">%2$s</a></p>'
		. '<p class="hide-if-no-js howto" id="set-post-thumbnail-desc">%3$s</p>'
		. '<p class="hide-if-no-js"><a href="#" id="remove-post-thumbnail" role="button">%4$s</a></p>'
		. '<input type="hidden" id="_thumbnail_id" name="_thumbnail_id" value="%5$s" />',
		esc_url( get_upload_iframe_src( 'image', $post->ID ) ),
		$image,
		// Core's string, so it uses core's translation.
		esc_html__( 'Click the image to edit or update' ),
		esc_html( get_post_type_object( $post->post_type )->labels->remove_featured_image ),
		esc_attr( (string) $thumbnail_id )
	);
}
add_filter( 'admin_post_thumbnail_html', __NAMESPACE__ . '\filter_admin_post_thumbnail_html', 0, 3 );
