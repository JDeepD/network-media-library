<?php
/**
 * Classic editor featured image saving.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A class which handles saving the post's featured image ID.
 *
 * This handling is required because `wp_insert_post()` checks the validity of the featured image
 * ID before saving it to post meta, and deletes it if it's not an image/audio/video. In order to
 * override this handling, two consecutive hooks are required to temporarily store the ID of the
 * selected featured image and then to save it again after the post has been saved.
 */
class Post_Thumbnail_Saver {

	/**
	 * Stores the featured image ID for a post ID.
	 *
	 * @var array<int, int[]> Featured image IDs keyed by site and post ID.
	 */
	protected $thumbnail_ids = [];

	/**
	 * Sets up the necessary action and filter callbacks.
	 */
	public function __construct() {
		add_filter( 'wp_insert_post_data', [ $this, 'filter_wp_insert_post_data' ], 10, 2 );
		add_action( 'transition_post_status', [ $this, 'action_transition_post_status' ], PHP_INT_MIN, 3 );
		add_action( 'post_updated', [ $this, 'action_post_updated' ], PHP_INT_MIN, 2 );
		add_action( 'save_post', [ $this, 'action_save_post' ], PHP_INT_MIN, 3 );
	}

	/**
	 * Temporarily stores the ID of the featured image for the given post ID when the post is saved.
	 *
	 * @param array $data    An array of slashed post data.
	 * @param array $postarr An array of sanitized, but otherwise unmodified post data.
	 * @return array An array of slashed post data.
	 */
	public function filter_wp_insert_post_data( array $data, array $postarr ): array {
		if ( get_current_blog_id() === get_site_id() ) {
			return $data;
		}

		$site_id = get_current_blog_id();
		$post_id = (int) ( $postarr['ID'] ?? 0 );

		unset( $this->thumbnail_ids[ $site_id ][ $post_id ] );
		$thumbnail_id = (int) ( $postarr['_thumbnail_id'] ?? 0 );
		if ( is_media_site_attachment( $thumbnail_id ) && post_type_supports( $data['post_type'], 'thumbnail' )
			&& current_theme_supports( 'post-thumbnails', $data['post_type'] ) ) {
			$this->thumbnail_ids[ $site_id ][ $post_id ] = $thumbnail_id;
		}

		return $data;
	}

	/**
	 * Persists the captured featured image ID before status-transition hooks (such as `publish_post`) run.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status (`'new'` for newly inserted posts).
	 * @param WP_Post $post       Post object.
	 */
	public function action_transition_post_status( $new_status, $old_status, $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve transition_post_status signature.
		if ( $post instanceof WP_Post ) {
			$this->persist_thumbnail( (int) $post->ID, 'new' !== $old_status );
		}
	}

	/**
	 * Fallback for updated posts whose previous status was `'new'`.
	 *
	 * @param int     $post_id    Post ID.
	 * @param WP_Post $post_after Post object following the update.
	 */
	public function action_post_updated( $post_id, $post_after ) {
		if ( $post_after instanceof WP_Post ) {
			$this->persist_thumbnail( (int) $post_id, true );
		}
	}

	/**
	 * Re-saves the featured image ID for the given post if an earlier hook did not already persist it.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post being updated or not.
	 */
	public function action_save_post( $post_id, WP_Post $post, bool $update ) {
		$this->persist_thumbnail( (int) $post->ID, $update );
	}

	/**
	 * Validates and persists a captured shared featured image ID once per post save.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $update  Whether this is an existing post being updated.
	 */
	protected function persist_thumbnail( int $post_id, bool $update ): void {
		$site_id      = get_current_blog_id();
		$captured_id  = $update ? $post_id : 0;
		$thumbnail_id = $this->thumbnail_ids[ $site_id ][ $captured_id ] ?? 0;
		unset( $this->thumbnail_ids[ $site_id ][ $captured_id ] );

		if ( $thumbnail_id && with_media_site(
			static function () use ( $thumbnail_id ) {
				return 'attachment' === get_post_type( $thumbnail_id )
					&& (bool) wp_get_attachment_image( $thumbnail_id, 'thumbnail' );
			}
		) ) {
			update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
		}
	}
}

new Post_Thumbnail_Saver();
