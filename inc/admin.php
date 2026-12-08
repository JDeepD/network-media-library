<?php
/**
 * Media uploads, the admin media library, and thumbnail controls.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;

/**
 * Object cache group used for cached media-site metadata.
 *
 * Kept blog-scoped (non-global) so reads and writes inside `with_media_site()`
 * share a single entry per media site across every site on the network.
 *
 * @var string
 */
const CACHE_GROUP = 'network-media-library';

/**
 * Prevents attempts to attach an attachment to a post ID during upload.
 */
function prevent_attaching() {
	unset( $_REQUEST['post_id'] );
}

add_filter( 'admin_post_thumbnail_html', __NAMESPACE__ . '\admin_post_thumbnail_html', 99, 3 );
/**
 * Filters the admin post thumbnail HTML markup to return.
 *
 * @param string   $content      Admin post thumbnail HTML markup.
 * @param int      $post_id      Post ID.
 * @param int|null $thumbnail_id Thumbnail attachment ID, or null if there isn't one.
 */
function admin_post_thumbnail_html( string $content, $post_id, $thumbnail_id ): string {
	static $switched = false;

	if ( $switched ) {
		return $content;
	}

	if ( ! $thumbnail_id ) {
		return $content;
	}

	$content = with_media_site(
		static function () use ( $thumbnail_id, &$switched ) {
			$switched = true;
			try {
				// $thumbnail_id is passed instead of post_id to avoid warning messages of nonexistent post object.
				return _wp_post_thumbnail_html( $thumbnail_id, $thumbnail_id );
			} finally {
				$switched = false;
			}
		}
	);

	$post              = get_post( $post_id );
	$post_type_object  = get_post_type_object( $post->post_type );
	$has_thumbnail_url = get_the_post_thumbnail_url( $post_id ) !== false;

	if ( false === $has_thumbnail_url ) {
		$search  = 'class="thickbox"></a>';
		$replace = 'class="thickbox">' . esc_html( $post_type_object->labels->set_featured_image ) . '</a>';
	} else {
		$search  = '<p class="hide-if-no-js"><a href="#" id="remove-post-thumbnail"></a></p>';
		$replace = '<p class="hide-if-no-js"><a href="#" id="remove-post-thumbnail">' . esc_html( $post_type_object->labels->remove_featured_image ) . '</a></p>';
	}

	$content = str_replace( $search, $replace, $content );

	return $content;
}

// Allow users to upload attachments.
add_action( 'load-async-upload.php', __NAMESPACE__ . '\switch_to_media_site', 0 );

/**
 * Registers the AJAX actions that switch to the media site.
 *
 * Intentionally omitted (unsupported for a plain site switch because they mix a local post ID
 * with media-site attachment IDs):
 * - `set-post-thumbnail`: checks `edit_post` and writes `_thumbnail_id` on the local post.
 * - `get-post-thumbnail-html`: checks `edit_post` on the local post (HTML rendering itself is
 *   switched by `admin_post_thumbnail_html()`).
 * - `save-attachment-order`: checks `edit_post` on the local post before updating `menu_order`
 *   on attachments.
 * - `parse-media-shortcode`: loads and checks `edit_post` on the local post before expanding
 *   media shortcodes.
 */
function register_ajax_switches() {
	/**
	 * Filters the authenticated admin-ajax actions that switch to the media site.
	 *
	 * Register the filter before Network Media Library loads.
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
			'query-attachments',
			'send-attachment-to-editor',
			'assign_wp_user_avatars_media',
		]
	);

	foreach ( $ajax_actions as $ajax_action ) {
		add_action( 'wp_ajax_' . $ajax_action, __NAMESPACE__ . '\switch_to_media_site', 0 );
	}
}
register_ajax_switches();

// Allow attachments to be uploaded without a corresponding post on the network media library site.
add_action( 'load-async-upload.php', __NAMESPACE__ . '\prevent_attaching', 0 );
add_action( 'wp_ajax_upload-attachment', __NAMESPACE__ . '\prevent_attaching', 0 );

/**
 * Allows access to the "List" mode on the Media screen.
 */
function switch_for_media_list() {
	if ( is_media_site() ) {
		return;
	}

	if ( ! function_exists( 'get_current_screen' ) || ! get_current_screen() ) {
		return;
	}

	if ( 'upload' !== get_current_screen()->id ) {
		return;
	}

	switch_to_media_site();

	add_filter( 'posts_pre_query', __NAMESPACE__ . '\restore_after_media_list_query' );

	add_action( 'loop_start', __NAMESPACE__ . '\switch_to_media_site', 0 );
	add_action( 'loop_stop', 'restore_current_blog', 999 );
}
add_action( 'parse_request', __NAMESPACE__ . '\switch_for_media_list', 0 );

/**
 * Restores the blog context after the media list query starts.
 *
 * @param array|null $value Posts to return instead of querying the database.
 * @return array|null The unchanged posts pre-query value.
 */
function restore_after_media_list_query( $value ) {
	restore_current_blog();

	return $value;
}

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
	if ( $attachment_id <= 0 ) {
		return false;
	}

	$user_id = get_current_user_id();

	if ( ! $user_id ) {
		return false;
	}

	$media_site_id = get_site_id();

	if ( ! is_super_admin( $user_id ) && ! is_user_member_of_blog( $user_id, $media_site_id ) ) {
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

	if ( get_current_blog_id() === $media_site_id ) {
		return (bool) $check();
	}

	return (bool) with_media_site( $check );
}

/**
 * Filters the attachment data prepared for JavaScript.
 *
 * @param array      $response   Array of prepared attachment data.
 * @param WP_Post    $attachment Attachment ID or object.
 * @param array|bool $meta       Array of attachment meta data, or boolean false if there is none.
 * @return array Array of prepared attachment data.
 */
function filter_wp_prepare_attachment_for_js( array $response, WP_Post $attachment, $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the filter callback signature.
	if ( is_media_site() ) {
		return $response;
	}

	// Prevent media from being deleted from any site other than the network media library site.
	// This is needed in order to prevent incorrect posts from being deleted on the local site.
	unset( $response['nonces']['delete'] );

	// Remove the "Edit more details" link unless the user can access the edit screen on the media site.
	if ( empty( $response['editLink'] ) || ! current_user_can_edit_on_media_site( (int) $attachment->ID ) ) {
		unset( $response['editLink'] );
	}

	return $response;
}
add_filter( 'wp_prepare_attachment_for_js', __NAMESPACE__ . '\filter_wp_prepare_attachment_for_js', 0, 3 );

/**
 * Returns the cached list of year/month pairs with attachments on the media site.
 *
 * Returns fresh `stdClass` objects on every call so callers like `wp_enqueue_media()`
 * that attach localized `text` properties cannot mutate cached entries.
 *
 * @return \stdClass[] Array of objects with `year` and `month` properties.
 */
function get_media_site_attachment_months(): array {
	$fetch = static function () {
		$last_changed = str_replace( ' ', ':', wp_cache_get_last_changed( 'posts' ) );
		$cache_key    = 'media_library_months_with_files:' . $last_changed;
		$found        = false;
		$cached       = wp_cache_get( $cache_key, CACHE_GROUP, false, $found );

		if ( ! $found || ! is_array( $cached ) ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Matches wp_enqueue_media() month lookup; cached per media-site posts last_changed.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT YEAR( post_date ) AS year, MONTH( post_date ) AS month
					FROM {$wpdb->posts}
					WHERE post_type = %s
					ORDER BY post_date DESC",
					'attachment'
				)
			);

			$cached = [];
			foreach ( (array) $rows as $row ) {
				$cached[] = [
					'year'  => $row->year,
					'month' => $row->month,
				];
			}

			wp_cache_set( $cache_key, $cached, CACHE_GROUP );
		}

		$months = [];
		foreach ( $cached as $row ) {
			$months[] = (object) $row;
		}

		return $months;
	};

	if ( get_current_blog_id() === get_site_id() ) {
		return $fetch();
	}

	return with_media_site( $fetch );
}

/**
 * Returns whether the media site has at least one attachment matching a MIME prefix.
 *
 * @param string $mime_prefix MIME type prefix such as `audio` or `video`.
 * @return bool Whether a matching attachment exists on the media site.
 */
function media_site_has_attachment_mime_prefix( string $mime_prefix ): bool {
	$fetch = static function () use ( $mime_prefix ) {
		$last_changed = str_replace( ' ', ':', wp_cache_get_last_changed( 'posts' ) );
		$cache_key    = 'media_library_has_' . $mime_prefix . ':' . $last_changed;
		$found        = false;
		$cached       = wp_cache_get( $cache_key, CACHE_GROUP, false, $found );

		if ( ! $found ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Matches wp_enqueue_media() playlist existence query; cached per media-site posts last_changed.
			$has_attachment = (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID
					FROM {$wpdb->posts}
					WHERE post_type = %s
					AND post_mime_type LIKE %s
					LIMIT 1",
					'attachment',
					$wpdb->esc_like( $mime_prefix ) . '%'
				)
			);

			$cached = $has_attachment ? 1 : 0;
			wp_cache_set( $cache_key, $cached, CACHE_GROUP );
		}

		return (bool) $cached;
	};

	if ( get_current_blog_id() === get_site_id() ) {
		return $fetch();
	}

	return with_media_site( $fetch );
}

/**
 * Filters the media modal month dropdown list on non-media sites.
 *
 * Hooked late so callbacks at default priority can supply a precomputed list without
 * triggering a media-site query, while higher-priority callbacks can still override it.
 *
 * @param \stdClass[]|null $months Precomputed month objects, or null for default lookup.
 * @return \stdClass[]|null Month objects from the media site, or existing array/value.
 */
function filter_media_library_months_with_files( $months ) {
	if ( is_media_site() || is_array( $months ) ) {
		return $months;
	}

	return get_media_site_attachment_months();
}
add_filter( 'media_library_months_with_files', __NAMESPACE__ . '\filter_media_library_months_with_files', 999 );

/**
 * Filters the audio playlist existence check on non-media sites when core is asked to query.
 *
 * @param bool|null $show Whether to show the audio playlist button, or null to run an existence query.
 * @return bool|null Cached media-site existence result when null, otherwise the original value.
 */
function filter_media_library_show_audio_playlist( $show ) {
	if ( is_media_site() || null !== $show ) {
		return $show;
	}

	return media_site_has_attachment_mime_prefix( 'audio' );
}
add_filter( 'media_library_show_audio_playlist', __NAMESPACE__ . '\filter_media_library_show_audio_playlist', 999 );

/**
 * Filters the video playlist existence check on non-media sites when core is asked to query.
 *
 * @param bool|null $show Whether to show the video playlist button, or null to run an existence query.
 * @return bool|null Cached media-site existence result when null, otherwise the original value.
 */
function filter_media_library_show_video_playlist( $show ) {
	if ( is_media_site() || null !== $show ) {
		return $show;
	}

	return media_site_has_attachment_mime_prefix( 'video' );
}
add_filter( 'media_library_show_video_playlist', __NAMESPACE__ . '\filter_media_library_show_video_playlist', 999 );
