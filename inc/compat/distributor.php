<?php
/**
 * Distributor compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use Distributor\InternalConnections\NetworkSiteConnection;
use WP_Post;

use function Distributor\Utils\format_media_post;
use function Distributor\Utils\set_media;

defined( 'ABSPATH' ) || exit;

/**
 * Returns whether Distributor is collecting the media of a post.
 *
 * @return bool Whether the caller runs inside `DistributorPost::get_media()`.
 */
function is_distributor_collecting_media(): bool {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Distributor has no hook around its media lookup.
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 ) as $frame ) {
		if ( 'get_media' === ( $frame['function'] ?? '' ) && 'Distributor\DistributorPost' === ( $frame['class'] ?? '' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Hides a shared featured image from Distributor's media lookup on a content site.
 *
 * Distributor formats a featured image that isn't among the post's media with `get_post()` on the source site. There a
 * media site ID finds nothing, which raises PHP warnings, or an unrelated local post. Network connections set the
 * shared featured image on the target post in `distributor_set_network_media()`.
 *
 * @param int $thumbnail_id Featured image ID.
 * @return int Featured image ID.
 */
function distributor_filter_post_thumbnail_id( $thumbnail_id ) {
	if ( ! $thumbnail_id || ! should_switch_for_attachment( $thumbnail_id ) || ! is_distributor_collecting_media() ) {
		return $thumbnail_id;
	}

	return 0;
}

/**
 * Formats a shared media item on the media site.
 *
 * On a content site, Distributor formats a media site ID from the post content with the unrelated local post that has
 * the same ID. A connection to another WordPress site would then download the wrong file.
 *
 * @param mixed $media_item Media item formatted on the current site.
 * @param mixed $media_id   Media ID.
 * @return mixed Media item.
 */
function distributor_format_shared_media_item( $media_item, $media_id ) {
	if ( ! is_array( $media_item ) || ! is_numeric( $media_id ) || ! should_switch_for_attachment( $media_id ) ) {
		return $media_item;
	}

	$shared_item = with_media_site(
		static function () use ( $media_id ) {
			$attachment = get_post( (int) $media_id );

			// This filter runs again on the media site, where it returns early.
			return $attachment instanceof WP_Post && 'attachment' === $attachment->post_type ? format_media_post( $attachment ) : null;
		}
	);

	if ( ! is_array( $shared_item ) ) {
		// The media site has no such attachment, so don't send the local file.
		$media_item['source_url']  = '';
		$media_item['source_file'] = '';

		return $media_item;
	}

	$shared_item['featured'] = ! empty( $media_item['featured'] );

	return $shared_item;
}

/**
 * Sets the shared media of a post distributed over a network connection.
 *
 * Sites that share the media library read media site attachment IDs from the same library, so the target post keeps
 * the source post's shared featured image ID, and shared images in its content keep their IDs and URLs. Distributor
 * would otherwise download them to the target site and replace their IDs in the content, and on a content site it
 * looks them up as unrelated local posts with the same IDs. Each site's own attachments are distributed as usual.
 *
 * A shared ID that the target site treats as its own attachment can't be kept, so Distributor downloads the media
 * site's file there instead.
 *
 * @param bool  $set_media      Whether Distributor should set the post's media.
 * @param int   $post_id        Target post ID.
 * @param array $media          Media items of the source post.
 * @param int   $source_post_id Source post ID.
 * @param array $args           Distribution arguments.
 * @param mixed $connection     Distributor connection.
 * @return bool Whether Distributor should set the post's media.
 */
function distributor_set_network_media( $set_media, $post_id, $media, $source_post_id, $args, $connection ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( ! $set_media || ! is_array( $media ) || ! ( $connection instanceof NetworkSiteConnection ) ) {
		return $set_media;
	}

	$post_id        = (int) $post_id;
	$source_site_id = (int) get_post_meta( $post_id, 'dt_original_blog_id', true );
	if ( ! $source_site_id ) {
		return $set_media;
	}

	$source = with_blog(
		$source_site_id,
		static function () use ( $media, $source_post_id ) {
			$shared_ids = [];
			foreach ( $media as $item ) {
				$id = (int) ( $item['id'] ?? 0 );
				if ( is_media_site_attachment( $id ) ) {
					$shared_ids[] = $id;
				}
			}

			$thumbnail_id = (int) get_post_thumbnail_id( (int) $source_post_id );

			return [
				'shared_ids'   => $shared_ids,
				'thumbnail_id' => is_media_site_attachment( $thumbnail_id ) ? $thumbnail_id : 0,
			];
		}
	);

	$thumbnail_id = $source['thumbnail_id'];
	$kept_ids     = array_filter( $source['shared_ids'], __NAMESPACE__ . '\is_media_site_attachment' );
	if ( ! $kept_ids && ! $thumbnail_id ) {
		return $set_media;
	}

	$local_media = array_values(
		array_filter(
			$media,
			static function ( $item ) use ( $kept_ids ) {
				return ! in_array( (int) ( $item['id'] ?? 0 ), $kept_ids, true );
			}
		)
	);

	$featured_image = $thumbnail_id ? with_media_site(
		static function () use ( $thumbnail_id ) {
			$attachment = get_post( $thumbnail_id );

			return $attachment instanceof WP_Post && 'attachment' === $attachment->post_type ? $attachment : null;
		}
	) : null;

	$keep_thumbnail = $featured_image && is_media_site_attachment( $thumbnail_id );

	// A content site's media list leaves out a shared featured image, but the media site's list includes it.
	if ( $featured_image && ! $keep_thumbnail && ! in_array( true, array_column( $local_media, 'featured' ), true ) ) {
		$featured_item = with_media_site(
			static function () use ( $featured_image ) {
				return format_media_post( $featured_image );
			}
		);

		$featured_item['featured'] = true;
		$local_media[]             = $featured_item;
	}

	// Distributor sets the remaining featured image, or removes the old one.
	if ( $local_media || ! $keep_thumbnail ) {
		set_media( $post_id, $local_media, [ 'use_filesystem' => true ] );
	}

	if ( $keep_thumbnail ) {
		update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
	}

	return false;
}

add_action(
	'plugins_loaded',
	static function () {
		if ( ! defined( 'DT_VERSION' ) ) {
			return;
		}

		add_filter( 'post_thumbnail_id', __NAMESPACE__ . '\distributor_filter_post_thumbnail_id', PHP_INT_MAX );
		add_filter( 'dt_media_item_formatted', __NAMESPACE__ . '\distributor_format_shared_media_item', PHP_INT_MIN, 2 );
		add_filter( 'dt_push_post_media', __NAMESPACE__ . '\distributor_set_network_media', PHP_INT_MAX, 6 );
		add_filter( 'dt_pull_post_media', __NAMESPACE__ . '\distributor_set_network_media', PHP_INT_MAX, 6 );
	}
);
