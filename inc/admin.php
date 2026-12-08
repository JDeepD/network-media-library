<?php
/**
 * Media uploads, the admin media library, and thumbnail controls.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use stdClass;
use WP;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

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
 * Core image-size option names synchronized from the network media library site.
 *
 * Theme- and plugin-registered sizes created with `add_image_size()` live in memory
 * per request and are not affected by these options.
 *
 * @var string[]
 */
const IMAGE_SIZE_OPTIONS = [
	'thumbnail_size_w',
	'thumbnail_size_h',
	'thumbnail_crop',
	'medium_size_w',
	'medium_size_h',
	'medium_crop',
	'medium_large_size_w',
	'medium_large_size_h',
	'medium_large_crop',
	'large_size_w',
	'large_size_h',
	'large_crop',
];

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
 * Returns whether the current admin request is rendering the Media Library screen (`upload.php`).
 *
 * @return bool Whether the current screen is the `upload` admin screen.
 */
function is_upload_screen(): bool {
	if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
		return false;
	}

	$screen = get_current_screen();

	return ( $screen && 'upload' === $screen->id );
}

/**
 * Tracks whether Network Media Library currently holds a query switch for `upload.php` list mode.
 *
 * Prevents double-switching when `parse_request` fires more than once (where WordPress
 * deduplicates named callbacks).
 *
 * @param bool|null $set Optional new state to store.
 * @return bool Current (or newly stored) query switch state.
 */
function media_list_query_switched( $set = null ): bool {
	static $switched = false;

	if ( is_bool( $set ) ) {
		$switched = $set;
	}

	return $switched;
}

/**
 * Tracks the exact `WP_Query` instance holding an active `upload.php` list-table loop switch.
 *
 * Matching on object identity ensures `loop_end` / `loop_no_results` restores the exact query
 * that switched even if `$GLOBALS['wp_the_query']` changes mid-loop, and prevents unmatched
 * restores when `loop_no_results` fires repeatedly on an empty table.
 *
 * @param string        $action One of `get`, `set`, or `clear`.
 * @param WP_Query|null $query  Query instance when `$action` is `set`.
 * @return WP_Query|null Active switched query instance, or null when unswitched.
 */
function media_list_loop_query( string $action = 'get', $query = null ) {
	static $active_query = null;

	if ( 'set' === $action && $query instanceof WP_Query ) {
		$active_query = $query;
	} elseif ( 'clear' === $action ) {
		$active_query = null;
	}

	return $active_query;
}

/**
 * Switches to the media site for the duration of the `upload.php` list-mode main query.
 *
 * Hooked late on `parse_request` so earlier callbacks (such as default priority-10 plugin hooks)
 * still see the local site and can update `$wp->query_vars` before the switch runs.
 *
 * Keeping the switch active through the entire `WP_Query::get_posts()` call ensures SQL building,
 * split queries, `post-queries` caching (keyed by the media site's `last_changed`), and `WP_Query`'s
 * own post, term, and postmeta cache priming (`_prime_post_caches()`) execute on the media site.
 * Restoring happens right after `WP::query_posts()` returns on `pre_handle_404` (with `wp` as a
 * fallback). Post-query helpers invoked outside `wp()` — `update_post_thumbnail_cache()` and
 * `update_post_parent_caches()` in `WP_Media_List_Table::prepare_items()`, and
 * `get_pending_comments_num()` in `WP_Media_List_Table::display_rows()` — still run on the local site.
 *
 * @param WP|null $wp Current WordPress environment instance.
 */
function switch_for_media_list( $wp = null ) {
	if ( is_media_site() || ! is_upload_screen() ) {
		return;
	}

	if ( $wp instanceof WP && isset( $wp->query_vars['post_type'] ) && 'attachment' !== $wp->query_vars['post_type'] ) {
		return;
	}

	add_action( 'loop_start', __NAMESPACE__ . '\switch_for_media_list_loop', 0 );
	add_action( 'loop_end', __NAMESPACE__ . '\restore_after_media_list_loop', 999 );
	add_action( 'loop_no_results', __NAMESPACE__ . '\restore_after_media_list_loop', 999 );

	if ( media_list_query_switched() ) {
		return;
	}

	media_list_query_switched( true );
	switch_to_media_site();

	add_filter( 'pre_handle_404', __NAMESPACE__ . '\restore_after_media_list_query', 0 );
	add_action( 'wp', __NAMESPACE__ . '\restore_after_media_list_wp', 0 );
}
add_action( 'parse_request', __NAMESPACE__ . '\switch_for_media_list', 9999 );

/**
 * Restores the blog context immediately after `WP::query_posts()` finishes for the media list.
 *
 * @param bool $preempt Whether to short-circuit default 404 handling.
 * @return bool The unchanged `$preempt` value.
 */
function restore_after_media_list_query( $preempt = false ) {
	restore_after_media_list_wp();

	return $preempt;
}

/**
 * Restores the blog context and unhooks the one-shot media list query restore callbacks.
 */
function restore_after_media_list_wp() {
	remove_filter( 'pre_handle_404', __NAMESPACE__ . '\restore_after_media_list_query', 0 );
	remove_action( 'wp', __NAMESPACE__ . '\restore_after_media_list_wp', 0 );

	if ( ! media_list_query_switched() ) {
		return;
	}

	media_list_query_switched( false );
	restore_current_blog();
}

/**
 * Switches to the media site when the `upload.php` list-table main loop begins.
 *
 * Secondary `WP_Query` loops are ignored so nested or later queries do not double-switch
 * or query the wrong site.
 *
 * @param WP_Query $query The query instance starting its loop.
 */
function switch_for_media_list_loop( $query ) {
	if ( is_media_site() || ! is_upload_screen() ) {
		return;
	}

	if ( ! ( $query instanceof WP_Query ) || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
		return;
	}

	if ( null !== media_list_loop_query() ) {
		return;
	}

	media_list_loop_query( 'set', $query );
	switch_to_media_site();
}

/**
 * Restores the blog context when the `upload.php` list-table main loop ends.
 *
 * @param WP_Query $query The query instance ending its loop.
 */
function restore_after_media_list_loop( $query ) {
	if ( ! ( $query instanceof WP_Query ) || media_list_loop_query() !== $query ) {
		return;
	}

	media_list_loop_query( 'clear' );
	restore_current_blog();
}

/**
 * Returns the dedicated attachment-metadata `last_changed` salt for the current (media) blog.
 *
 * Scoped to `CACHE_GROUP` and bumped only when an attachment is added, deleted, or has its
 * `post_date`, `post_status`, or `post_mime_type` modified, avoiding cache churn on alt-text,
 * title, caption, description, or non-attachment post edits.
 *
 * @return string Last-changed salt string.
 */
function get_media_site_cache_last_changed(): string {
	return (string) wp_cache_get_last_changed( CACHE_GROUP );
}

/**
 * Bumps the dedicated attachment-metadata `last_changed` salt when on the media site.
 *
 * Appends a monotonic counter if a second bump occurs within the same microsecond so rapid
 * consecutive updates never reuse an identical salt.
 *
 * @return string New salt string, or empty string when not on the media site.
 */
function bump_media_site_cache_last_changed(): string {
	static $counter = 0;

	if ( get_current_blog_id() !== get_site_id() ) {
		return '';
	}

	$previous = wp_cache_get( 'last_changed', CACHE_GROUP );
	if ( false !== $previous ) {
		$previous = (string) $previous;
	}

	$time = function_exists( 'wp_cache_set_last_changed' )
		? (string) wp_cache_set_last_changed( CACHE_GROUP )
		: microtime();

	if ( false !== $previous && ( $time === $previous || 0 === strpos( $previous, $time . ':' ) ) ) {
		++$counter;
		$time .= ':' . $counter;
		wp_cache_set( 'last_changed', $time, CACHE_GROUP );
	} elseif ( ! function_exists( 'wp_cache_set_last_changed' ) ) {
		wp_cache_set( 'last_changed', $time, CACHE_GROUP );
	}

	return $time;
}

/**
 * Tracks attachment IDs currently being deleted on the media site.
 *
 * Lets `handle_deleted_attachment()` invalidate reliably after `$wpdb->delete()` completes even
 * on WordPress versions prior to 5.5 where `deleted_post` did not pass the `$post` object.
 *
 * @param string $action  One of `add`, `remove`, or `clear`.
 * @param int    $post_id Attachment ID for `add` or `remove`.
 * @return bool True when `remove` found a tracked ID, false otherwise.
 */
function deleting_media_attachment_ids( string $action, int $post_id = 0 ): bool {
	static $ids = [];

	if ( 'add' === $action && $post_id > 0 ) {
		$ids[ $post_id ] = true;
		return true;
	}

	if ( 'remove' === $action && isset( $ids[ $post_id ] ) ) {
		unset( $ids[ $post_id ] );
		return true;
	}

	if ( 'clear' === $action ) {
		$ids = [];
	}

	return false;
}

/**
 * Invalidates media-site metadata caches when an attachment is added.
 */
function handle_added_attachment() {
	bump_media_site_cache_last_changed();
}
add_action( 'add_attachment', __NAMESPACE__ . '\handle_added_attachment' );

/**
 * Invalidates media-site metadata caches only when attachment date, status, or MIME type changes.
 *
 * @param int          $post_id     Attachment ID.
 * @param WP_Post|null $post_after  Attachment object after the update.
 * @param WP_Post|null $post_before Attachment object before the update.
 */
function handle_updated_attachment( $post_id, $post_after, $post_before ) {
	if ( get_current_blog_id() !== get_site_id() ) {
		return;
	}

	if ( ! ( $post_after instanceof WP_Post ) || ! ( $post_before instanceof WP_Post ) ) {
		bump_media_site_cache_last_changed();
		return;
	}

	if (
		$post_after->post_date !== $post_before->post_date
		|| $post_after->post_status !== $post_before->post_status
		|| $post_after->post_mime_type !== $post_before->post_mime_type
	) {
		bump_media_site_cache_last_changed();
	}
}
add_action( 'attachment_updated', __NAMESPACE__ . '\handle_updated_attachment', 10, 3 );

/**
 * Records an attachment ID before deletion begins on the media site.
 *
 * @param int $post_id Attachment ID being deleted.
 */
function track_deleting_attachment( $post_id ) {
	if ( get_current_blog_id() !== get_site_id() ) {
		return;
	}

	deleting_media_attachment_ids( 'add', (int) $post_id );
}
add_action( 'delete_attachment', __NAMESPACE__ . '\track_deleting_attachment' );

/**
 * Invalidates media-site metadata caches immediately after an attachment row is deleted.
 *
 * @param int          $post_id Deleted post ID.
 * @param WP_Post|null $post    Deleted post object (available since WordPress 5.5).
 */
function handle_deleted_attachment( $post_id, $post = null ) {
	if ( get_current_blog_id() !== get_site_id() ) {
		return;
	}

	$post_id     = (int) $post_id;
	$was_tracked = deleting_media_attachment_ids( 'remove', $post_id );

	if ( $was_tracked || ( $post instanceof WP_Post && 'attachment' === $post->post_type ) ) {
		bump_media_site_cache_last_changed();
	}
}
add_action( 'deleted_post', __NAMESPACE__ . '\handle_deleted_attachment', 10, 2 );

/**
 * Retrieves a salted value from `CACHE_GROUP`, keeping fixed keys on WordPress 6.9+.
 *
 * Callers must store non-false, non-null values (e.g. arrays or integers) because `false`
 * signals a cache miss or salt mismatch.
 *
 * @param string $cache_key Base cache key.
 * @param string $salt      Last-changed salt.
 * @return mixed Cached data, or false on miss/stale salt.
 */
function get_salted_media_cache( string $cache_key, string $salt ) {
	if ( function_exists( 'wp_cache_get_salted' ) ) {
		return wp_cache_get_salted( $cache_key, CACHE_GROUP, $salt );
	}

	$found  = false;
	$cached = wp_cache_get( $cache_key . ':' . str_replace( ' ', ':', $salt ), CACHE_GROUP, false, $found );

	return $found ? $cached : false;
}

/**
 * Stores a salted value in `CACHE_GROUP`, overwriting the fixed key on WordPress 6.9+.
 *
 * @param string $cache_key Base cache key.
 * @param mixed  $data      Non-false, non-null data to cache.
 * @param string $salt      Last-changed salt.
 * @return bool True on success, false on failure.
 */
function set_salted_media_cache( string $cache_key, $data, string $salt ): bool {
	if ( function_exists( 'wp_cache_set_salted' ) ) {
		return (bool) wp_cache_set_salted( $cache_key, $data, CACHE_GROUP, $salt );
	}

	return (bool) wp_cache_set( $cache_key . ':' . str_replace( ' ', ':', $salt ), $data, CACHE_GROUP );
}

/**
 * Filters available attachment MIME types in `upload.php` list mode on non-media sites.
 *
 * Cached with a fixed salted key (on WordPress 6.9+) against the dedicated media-site
 * attachment `last_changed` salt.
 *
 * @param string[]|null $mime_types Precomputed MIME types, or null to query core's default.
 * @param string        $type       Post type name.
 * @return string[]|null Available MIME types from the media site, or original value.
 */
function filter_pre_get_available_post_mime_types( $mime_types, $type ) {
	if ( is_array( $mime_types ) || 'attachment' !== $type || is_media_site() || ! is_upload_screen() ) {
		return $mime_types;
	}

	$fetch = static function () {
		$salt   = get_media_site_cache_last_changed();
		$cached = get_salted_media_cache( 'media_library_available_mime_types', $salt );

		if ( ! is_array( $cached ) ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches get_available_post_mime_types(); cached via set_salted_media_cache().
			$cached = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_mime_type FROM {$wpdb->posts} WHERE post_type = %s AND post_mime_type != ''",
					'attachment'
				)
			);

			set_salted_media_cache( 'media_library_available_mime_types', $cached, $salt );
		}

		return $cached;
	};

	if ( get_current_blog_id() === get_site_id() ) {
		return $fetch();
	}

	return with_media_site( $fetch );
}
add_filter( 'pre_get_available_post_mime_types', __NAMESPACE__ . '\filter_pre_get_available_post_mime_types', 999, 2 );

/**
 * Filters the list-table months dropdown query for attachments on non-media sites.
 *
 * @param \stdClass[]|false $months    Precomputed months list, or false to run core's query.
 * @param string            $post_type Post type name.
 * @return \stdClass[]|false Media-site month objects, or original value.
 */
function filter_pre_months_dropdown_query( $months, $post_type ) {
	if ( is_array( $months ) || 'attachment' !== $post_type || is_media_site() || ! is_upload_screen() ) {
		return $months;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Mirrors WP_List_Table::months_dropdown() read-only filter state.
	$scope = ( isset( $_GET['post_status'] ) && 'trash' === $_GET['post_status'] ) ? 'trash' : 'active';

	return get_media_site_attachment_months( $scope );
}
add_filter( 'pre_months_dropdown_query', __NAMESPACE__ . '\filter_pre_months_dropdown_query', 999, 2 );

/**
 * Blocks crafted `upload.php` requests that would run destructive or attach/detach actions locally.
 *
 * WordPress processes bulk actions, `delete_all`/`delete_all2`, and attach/detach parameters in
 * `upload.php` before `prepare_items()` in the unswitched local-site context.
 */
function block_unsafe_upload_actions() {
	if ( is_media_site() ) {
		return;
	}

	$blocked       = false;
	$blocked_flags = [
		'delete_all',
		'delete_all2',
		'found_post_id',
		'parent_post_id',
	];

	foreach ( $blocked_flags as $flag ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Blocking disallowed actions before upload.php processes them.
		if ( isset( $_REQUEST[ $flag ] ) ) {
			$blocked = true;
			break;
		}
	}

	if ( ! $blocked ) {
		$blocked_actions = [ 'delete', 'delete_all', 'trash', 'untrash', 'attach', 'detach' ];

		foreach ( [ 'action', 'action2' ] as $param ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Blocking disallowed actions before upload.php processes them.
			if ( ! isset( $_REQUEST[ $param ] ) || ! is_string( $_REQUEST[ $param ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact match against known core action strings after unslashing.
			$action = wp_unslash( $_REQUEST[ $param ] );

			if ( in_array( $action, $blocked_actions, true ) ) {
				$blocked = true;
				break;
			}
		}
	}

	if ( $blocked ) {
		wp_die(
			esc_html__( 'Media files cannot be deleted, trashed, restored, attached, or detached from this site. Manage them on the network media library site instead.', 'network-media-library' ),
			esc_html__( 'Action not allowed', 'network-media-library' ),
			[ 'response' => 403 ]
		);
	}
}
add_action( 'load-upload.php', __NAMESPACE__ . '\block_unsafe_upload_actions', 0 );

/**
 * Replaces the core `parent` column with a read-only column on non-media sites' `upload.php`.
 *
 * Core's `WP_Media_List_Table::column_parent()` renders unfiltered Attach/Detach links targeting
 * the local site's `upload.php`.
 *
 * @param array $columns Media list table columns keyed by column slug.
 * @return array Filtered columns.
 */
function filter_media_list_columns( array $columns ): array {
	if ( is_media_site() || ! array_key_exists( 'parent', $columns ) ) {
		return $columns;
	}

	$replaced = [];
	foreach ( $columns as $key => $label ) {
		if ( 'parent' === $key ) {
			$replaced['network_media_parent'] = $label;
		} else {
			$replaced[ $key ] = $label;
		}
	}

	return $replaced;
}
add_filter( 'manage_upload_columns', __NAMESPACE__ . '\filter_media_list_columns', 20 );

/**
 * Keeps a user's hidden "Uploaded to" column hidden after it is renamed on non-media sites.
 *
 * @param string[]  $hidden Hidden column slugs.
 * @param WP_Screen $screen Current screen.
 * @return string[] Hidden column slugs.
 */
function filter_media_list_hidden_columns( $hidden, $screen ) {
	if ( is_media_site() || ! is_array( $hidden ) || ! $screen instanceof \WP_Screen || 'upload' !== $screen->id ) {
		return $hidden;
	}

	if ( in_array( 'parent', $hidden, true ) && ! in_array( 'network_media_parent', $hidden, true ) ) {
		$hidden[] = 'network_media_parent';
	}

	return $hidden;
}
add_filter( 'hidden_columns', __NAMESPACE__ . '\filter_media_list_hidden_columns', 10, 2 );

/**
 * Mirrors the sortable `parent` column slug to `network_media_parent` on non-media sites.
 *
 * @param array $columns Sortable columns keyed by column slug.
 * @return array Filtered sortable columns.
 */
function filter_media_list_sortable_columns( array $columns ): array {
	if ( is_media_site() || ! array_key_exists( 'parent', $columns ) ) {
		return $columns;
	}

	$replaced = [];
	foreach ( $columns as $key => $value ) {
		if ( 'parent' === $key ) {
			$replaced['network_media_parent'] = $value;
		} else {
			$replaced[ $key ] = $value;
		}
	}

	return $replaced;
}
add_filter( 'manage_upload_sortable_columns', __NAMESPACE__ . '\filter_media_list_sortable_columns', 20 );

/**
 * Renders the read-only `network_media_parent` column without Attach, Detach, or edit links.
 *
 * @param string $column_name Custom column slug.
 * @param int    $post_id     Attachment post ID on the media site.
 */
function render_media_list_parent_column( $column_name, $post_id ) {
	if ( 'network_media_parent' !== $column_name || is_media_site() ) {
		return;
	}

	$attachment_id = (int) $post_id;
	if ( $attachment_id <= 0 ) {
		esc_html_e( '(Unattached)', 'network-media-library' );
		return;
	}

	$render = static function () use ( $attachment_id ) {
		$post   = get_post( $attachment_id );
		$parent = ( $post && $post->post_parent > 0 ) ? get_post( $post->post_parent ) : null;

		if ( $parent ) {
			$parent_type = get_post_type_object( $parent->post_type );

			if ( $parent_type && current_user_can( 'read_post', $parent->ID ) ) {
				$title = '' !== $parent->post_title ? $parent->post_title : __( '(no title)', 'network-media-library' );
				printf( '<strong>%s</strong>', esc_html( $title ) );
			} else {
				esc_html_e( '(Private post)', 'network-media-library' );
			}
		} else {
			esc_html_e( '(Unattached)', 'network-media-library' );
		}
	};

	if ( get_current_blog_id() === get_site_id() ) {
		$render();
		return;
	}

	with_media_site( $render );
}
add_action( 'manage_media_custom_column', __NAMESPACE__ . '\render_media_list_parent_column', 10, 2 );

/**
 * Removes delete, trash, and attach bulk actions on non-media sites' `upload.php` list screen.
 *
 * Core runs `upload.php` bulk actions on the local site, where media-site attachment IDs could
 * target unrelated local posts; attachments may only be deleted on the media site.
 *
 * @param array $actions Bulk action labels keyed by action name.
 * @return array Filtered bulk actions.
 */
function filter_bulk_actions_upload( array $actions ): array {
	if ( is_media_site() ) {
		return $actions;
	}

	unset( $actions['delete'], $actions['trash'], $actions['untrash'], $actions['attach'] );

	return $actions;
}
add_filter( 'bulk_actions-upload', __NAMESPACE__ . '\filter_bulk_actions_upload' );

/**
 * Removes unsafe local-site row actions and inaccessible edit links on non-media sites' media list.
 *
 * @param string[] $actions Row action markup keyed by action name.
 * @param WP_Post  $post    Attachment post object.
 * @return string[] Filtered row actions.
 */
function filter_media_row_actions( array $actions, WP_Post $post ): array {
	if ( is_media_site() ) {
		return $actions;
	}

	unset( $actions['delete'], $actions['trash'], $actions['untrash'], $actions['attach'] );

	if ( isset( $actions['edit'] ) && ( ! is_string( $actions['edit'] ) || false !== strpos( $actions['edit'], 'href=""' ) || ! current_user_can_edit_on_media_site( (int) $post->ID ) ) ) {
		unset( $actions['edit'] );
	}

	return $actions;
}
add_filter( 'media_row_actions', __NAMESPACE__ . '\filter_media_row_actions', 10, 2 );

/**
 * Suppresses edit post links for media-site attachments during non-media-site requests when the
 * user cannot edit directly on the media site.
 *
 * Covers `wp_prepare_attachment_for_js()` (`editLink`), `WP_Media_List_Table::column_title()`,
 * `WP_Media_List_Table::_get_row_actions()`, and any other switched `get_edit_post_link()` calls
 * while leaving unswitched local posts/attachments and media-site requests untouched.
 *
 * @param string|null $link    The edit link.
 * @param int         $post_id Post ID.
 * @param string      $context Link context (`display` or `raw`).
 * @return string|null Filtered edit link, or empty string when inaccessible.
 */
function filter_get_edit_post_link( $link, $post_id, $context = 'display' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the filter callback signature.
	if ( ! $link || is_media_site() || get_current_blog_id() !== get_site_id() ) {
		return $link;
	}

	$post_id = (int) $post_id;
	if ( $post_id <= 0 ) {
		return $link;
	}

	$post = get_post( $post_id );

	if ( ! $post || 'attachment' !== $post->post_type ) {
		return $link;
	}

	if ( ! current_user_can_edit_on_media_site( (int) $post->ID ) ) {
		return '';
	}

	return $link;
}
add_filter( 'get_edit_post_link', __NAMESPACE__ . '\filter_get_edit_post_link', 10, 3 );

/**
 * Enqueues inline CSS and JS on non-media sites to hide or normalize empty modal edit anchors.
 *
 * Core's `tmpl-attachment-details-two-column` gates "Edit more details" on `data.can.save`
 * (rendering `<a href="">` when `editLink` is unset), and `tmpl-attachment-details` renders
 * `<a class="edit-attachment" href="&image-editor" target="_blank">`. The JS hook removes
 * empty "Edit more details" anchors plus their adjacent separator, removes sidebar "Edit Image"
 * links in frames without an inline `edit-image` state, and rewrites `href` to `#` (dropping
 * `target`) when inline modal image editing is available.
 */
function enqueue_media_modal_edit_link_fixes() {
	if ( is_media_site() ) {
		return;
	}

	$css = '.attachment-details .actions a[href=""]:not(.view-attachment):not([download]),'
		. '.attachment-details .actions .links-separator:has(+ a[href=""]:not(.view-attachment):not([download]))'
		. '{display:none;}';

	$existing_styles = wp_styles()->get_data( 'media-views', 'after' );
	if ( ! is_array( $existing_styles ) || ! in_array( $css, $existing_styles, true ) ) {
		wp_add_inline_style( 'media-views', $css );
	}

	$js = <<<'JS'
( function( wp ) {
	if ( ! wp || ! wp.media || ! wp.media.view || ! wp.media.view.Attachment || ! wp.media.view.Attachment.Details ) {
		return;
	}
	var Details = wp.media.view.Attachment.Details;
	var originalRender = Details.prototype.render;
	if ( originalRender && originalRender._nmlPatched ) {
		return;
	}
	var patchedRender = function() {
		var result = originalRender.apply( this, arguments );
		var editLink = this.model && this.model.get ? this.model.get( 'editLink' ) : '';
		if ( ! editLink ) {
			this.$( '.actions a[href=""]:not(.view-attachment):not([download])' ).each( function() {
				var prev = this.previousElementSibling;
				if ( prev && prev.classList && prev.classList.contains( 'links-separator' ) && prev.parentNode ) {
					prev.parentNode.removeChild( prev );
				}
				if ( this.parentNode ) {
					this.parentNode.removeChild( this );
				}
			} );
			this.$( '.actions' ).each( function() {
				var first = this.firstElementChild;
				if ( first && first.classList && first.classList.contains( 'links-separator' ) && first.parentNode ) {
					first.parentNode.removeChild( first );
				}
			} );
			var canEditInline = !! ( window.imageEdit && this.controller && this.controller.states && this.controller.states.get( 'edit-image' ) );
			this.$( 'a.edit-attachment' ).each( function() {
				if ( canEditInline ) {
					this.setAttribute( 'href', '#' );
					this.removeAttribute( 'target' );
				} else if ( this.parentNode ) {
					this.parentNode.removeChild( this );
				}
			} );
		}
		return result;
	};
	patchedRender._nmlPatched = true;
	Details.prototype.render = patchedRender;
} )( window.wp );
JS;

	$existing_scripts = wp_scripts()->get_data( 'media-views', 'after' );
	if ( ! is_array( $existing_scripts ) || ! in_array( $js, $existing_scripts, true ) ) {
		wp_add_inline_script( 'media-views', $js, 'after' );
	}
}
add_action( 'wp_enqueue_media', __NAMESPACE__ . '\enqueue_media_modal_edit_link_fixes' );

/**
 * Removes link styling and pointer events on empty list-mode title anchors on non-media sites.
 */
function render_upload_screen_empty_edit_link_style() {
	if ( is_media_site() ) {
		return;
	}
	?>
	<style>
	.wp-list-table.media .column-title strong > a[href=""],
	.wp-list-table.media .column-title strong > a:not([href]) {
		color: inherit;
		cursor: default;
		pointer-events: none;
		text-decoration: none;
	}
	/* Empty Trash is blocked by block_unsafe_upload_actions() on non-media sites. */
	.wp-list-table.media ~ .tablenav input[name="delete_all"],
	.tablenav input[name="delete_all"] {
		display: none;
	}
	</style>
	<?php
}
add_action( 'admin_head-upload.php', __NAMESPACE__ . '\render_upload_screen_empty_edit_link_style' );

/**
 * Strips empty `href` attributes from list-mode title anchors so keyboard users skip dead links.
 */
function neutralize_upload_screen_empty_edit_links() {
	if ( is_media_site() ) {
		return;
	}
	?>
	<script>
	( function() {
		var links = document.querySelectorAll( '.wp-list-table.media .column-title strong > a[href=""]' );
		for ( var i = 0; i < links.length; i++ ) {
			links[ i ].removeAttribute( 'href' );
		}
	} )();
	</script>
	<?php
}
add_action( 'admin_footer-upload.php', __NAMESPACE__ . '\neutralize_upload_screen_empty_edit_links' );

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
 * @param string $scope Status scope: `all` (media modal), `active` (list table), or `trash` (list table trash).
 * @return \stdClass[] Array of objects with `year` and `month` properties.
 */
function get_media_site_attachment_months( string $scope = 'all' ): array {
	if ( ! in_array( $scope, [ 'all', 'active', 'trash' ], true ) ) {
		$scope = 'all';
	}

	$fetch = static function () use ( $scope ) {
		$salt      = get_media_site_cache_last_changed();
		$cache_key = 'media_library_months_with_files:' . $scope;
		$cached    = get_salted_media_cache( $cache_key, $salt );

		if ( ! is_array( $cached ) ) {
			global $wpdb;

			if ( 'active' === $scope ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches WP_List_Table::months_dropdown(); cached via set_salted_media_cache().
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DISTINCT YEAR( post_date ) AS year, MONTH( post_date ) AS month
						FROM {$wpdb->posts}
						WHERE post_type = %s
						AND post_status != 'auto-draft'
						AND post_status != 'trash'
						ORDER BY post_date DESC",
						'attachment'
					)
				);
			} elseif ( 'trash' === $scope ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches WP_List_Table::months_dropdown() trash view; cached via set_salted_media_cache().
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DISTINCT YEAR( post_date ) AS year, MONTH( post_date ) AS month
						FROM {$wpdb->posts}
						WHERE post_type = %s
						AND post_status = 'trash'
						ORDER BY post_date DESC",
						'attachment'
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches wp_enqueue_media() month lookup; cached via set_salted_media_cache().
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DISTINCT YEAR( post_date ) AS year, MONTH( post_date ) AS month
						FROM {$wpdb->posts}
						WHERE post_type = %s
						ORDER BY post_date DESC",
						'attachment'
					)
				);
			}

			$cached = [];
			foreach ( (array) $rows as $row ) {
				$cached[] = [
					'year'  => $row->year,
					'month' => $row->month,
				];
			}

			set_salted_media_cache( $cache_key, $cached, $salt );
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
		$salt      = get_media_site_cache_last_changed();
		$cache_key = 'media_library_has_' . $mime_prefix;
		$cached    = get_salted_media_cache( $cache_key, $salt );

		if ( ! is_int( $cached ) ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches wp_enqueue_media() playlist existence query; cached via set_salted_media_cache().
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
			set_salted_media_cache( $cache_key, $cached, $salt );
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

/**
 * Manages the per-request cache of media-site image-size options.
 *
 * @param string     $action  One of `get`, `set`, or `clear`.
 * @param int        $site_id Media site ID.
 * @param array|null $values  Option map when `$action` is `set`.
 * @return array|null Cached option map on `get`, or null when uncached or on write actions.
 */
function image_size_options_cache( string $action, int $site_id, $values = null ) {
	static $cache = [];

	if ( 'set' === $action && is_array( $values ) ) {
		$cache[ $site_id ] = $values;
		return null;
	}

	if ( 'clear' === $action ) {
		unset( $cache[ $site_id ] );
		return null;
	}

	return $cache[ $site_id ] ?? null;
}

/**
 * Returns all core image-size options from the media site in at most one switch per request.
 *
 * Options that do not exist on the media site are omitted from the returned array so callers
 * can distinguish absent options from stored `0`, `''`, or `false` values.
 *
 * @return array|null Associative array of existing media-site image-size options, or null if unavailable.
 */
function get_media_site_image_size_options() {
	static $loading = false;

	if ( $loading || wp_installing() ) {
		return null;
	}

	$media_site_id = get_site_id();
	$cached        = image_size_options_cache( 'get', $media_site_id );

	if ( null !== $cached ) {
		return $cached;
	}

	if ( ! get_site( $media_site_id ) ) {
		return null;
	}

	$read_options = static function () {
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( IMAGE_SIZE_OPTIONS );
		}

		$sentinel = new stdClass();
		$values   = [];

		foreach ( IMAGE_SIZE_OPTIONS as $option_name ) {
			$value = get_option( $option_name, $sentinel );

			if ( $value !== $sentinel ) {
				$values[ $option_name ] = $value;
			}
		}

		return $values;
	};

	$loading = true;
	try {
		if ( get_current_blog_id() === $media_site_id ) {
			$values = $read_options();
		} else {
			$values = with_media_site( $read_options );
		}
	} finally {
		$loading = false;
	}

	image_size_options_cache( 'set', $media_site_id, $values );

	return $values;
}

/**
 * Clears the per-request image-size option cache when a synced option changes on the media site.
 *
 * @param string $option Option name that was added, updated, or deleted.
 */
function invalidate_image_size_options_cache( $option ) {
	if ( ! in_array( $option, IMAGE_SIZE_OPTIONS, true ) ) {
		return;
	}

	$media_site_id = get_site_id();

	if ( get_current_blog_id() === $media_site_id ) {
		image_size_options_cache( 'clear', $media_site_id );
	}
}
add_action( 'added_option', __NAMESPACE__ . '\invalidate_image_size_options_cache' );
add_action( 'updated_option', __NAMESPACE__ . '\invalidate_image_size_options_cache' );
add_action( 'deleted_option', __NAMESPACE__ . '\invalidate_image_size_options_cache' );

/**
 * Short-circuits core image-size option reads on non-media sites with media-site values.
 *
 * @param mixed  $pre_option    Value to return instead of the option value, or false to continue.
 * @param string $option        Option name.
 * @param mixed  $default_value Fallback value when the option does not exist.
 * @return mixed Media-site option value, fallback default, or original `$pre_option`.
 */
function filter_pre_image_size_option( $pre_option, $option = '', $default_value = false ) {
	if ( false !== $pre_option || ! is_string( $option ) || '' === $option || get_current_blog_id() === get_site_id() ) {
		return $pre_option;
	}

	$options = get_media_site_image_size_options();

	if ( null === $options ) {
		return $pre_option;
	}

	if ( array_key_exists( $option, $options ) ) {
		// Returning `false` cannot short-circuit `get_option()`; `filter_image_size_option()` handles that case.
		return $options[ $option ];
	}

	return $default_value;
}

/**
 * Masks stale local image-size rows when the corresponding option is absent or false on the media site.
 *
 * @param mixed  $value  Local option value retrieved from the database.
 * @param string $option Option name.
 * @return mixed Media-site option value, or false if the option does not exist on the media site.
 */
function filter_image_size_option( $value, $option = '' ) {
	if ( ! is_string( $option ) || '' === $option || get_current_blog_id() === get_site_id() ) {
		return $value;
	}

	$options = get_media_site_image_size_options();

	if ( null === $options ) {
		return $value;
	}

	if ( array_key_exists( $option, $options ) ) {
		return $options[ $option ];
	}

	return false;
}

/**
 * Registers `pre_option_*` and `option_*` filters for core image-size options.
 */
function register_image_size_option_filters() {
	foreach ( IMAGE_SIZE_OPTIONS as $option ) {
		add_filter( 'pre_option_' . $option, __NAMESPACE__ . '\filter_pre_image_size_option', 10, 3 );
		add_filter( 'option_' . $option, __NAMESPACE__ . '\filter_image_size_option', 10, 2 );
	}
}
register_image_size_option_filters();

/**
 * Removes core image-size options from Settings -> Media saves on non-media sites.
 *
 * Keeps `image_default_*` and plugin-registered options editable while preventing silent
 * writes to local image-size options that are overridden by the media site.
 *
 * @param array $allowed_options Allowed option lists grouped by settings page.
 * @return array Filtered allowed options.
 */
function filter_allowed_media_options( array $allowed_options ): array {
	if ( is_media_site() || empty( $allowed_options['media'] ) || ! is_array( $allowed_options['media'] ) ) {
		return $allowed_options;
	}

	$allowed_options['media'] = array_values( array_diff( $allowed_options['media'], IMAGE_SIZE_OPTIONS ) );

	return $allowed_options;
}
add_filter( 'allowed_options', __NAMESPACE__ . '\filter_allowed_media_options' );

/**
 * Displays an admin notice on Settings -> Media for non-media sites explaining synced image sizes.
 */
function render_media_settings_notice() {
	if ( is_media_site() || ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
		return;
	}

	$screen = get_current_screen();

	if ( ! $screen || 'options-media' !== $screen->id ) {
		return;
	}

	$settings_url  = '';
	$user_id       = get_current_user_id();
	$media_site_id = get_site_id();

	if ( $user_id && get_site( $media_site_id ) && ( is_super_admin( $user_id ) || is_user_member_of_blog( $user_id, $media_site_id ) ) ) {
		$resolve_url = static function () {
			// Prime the option cache during the same switch so form_option() needs no second switch.
			get_media_site_image_size_options();

			return current_user_can( 'manage_options' ) ? admin_url( 'options-media.php' ) : '';
		};

		if ( get_current_blog_id() === $media_site_id ) {
			$settings_url = $resolve_url();
		} else {
			$settings_url = with_media_site( $resolve_url );
		}
	}

	if ( $settings_url ) {
		$message = sprintf(
			/* translators: 1: URL to the network media library site's Media Settings screen. 2: PHP function name wrapped in code tags. */
			__( 'Image sizes are synced from the <a href="%1$s">network media library site</a> and cannot be changed here. Theme-registered sizes (%2$s) are configured per request and are not affected.', 'network-media-library' ),
			esc_url( $settings_url ),
			'<code>add_image_size()</code>'
		);
	} else {
		$message = sprintf(
			/* translators: %s: PHP function name wrapped in code tags. */
			__( 'Image sizes are synced from the network media library site and cannot be changed here. Theme-registered sizes (%s) are configured per request and are not affected.', 'network-media-library' ),
			'<code>add_image_size()</code>'
		);
	}

	printf(
		'<div class="notice notice-info"><p>%s</p></div>',
		wp_kses(
			$message,
			[
				'a'    => [ 'href' => [] ],
				'code' => [],
			]
		)
	);
}
add_action( 'admin_notices', __NAMESPACE__ . '\render_media_settings_notice' );

/**
 * Disables the hardcoded core image-size inputs on Settings -> Media for non-media sites.
 */
function disable_media_settings_inputs() {
	if ( is_media_site() ) {
		return;
	}

	$input_ids = [
		'thumbnail_size_w',
		'thumbnail_size_h',
		'thumbnail_crop',
		'medium_size_w',
		'medium_size_h',
		'large_size_w',
		'large_size_h',
	];
	?>
	<script>
	( function( ids ) {
		ids.forEach( function( id ) {
			var field = document.getElementById( id );
			if ( field ) {
				field.disabled = true;
			}
		} );
	} )( <?php echo wp_json_encode( $input_ids ); ?> );
	</script>
	<?php
}
add_action( 'admin_footer-options-media.php', __NAMESPACE__ . '\disable_media_settings_inputs' );
