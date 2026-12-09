<?php
/**
 * Distributor compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

use Distributor\DistributorPost;
use Distributor\ExternalConnection;
use Distributor\InternalConnections\NetworkSiteConnection;
use WP_HTML_Tag_Processor;
use WP_Post;

use function Distributor\Utils\format_media_post;
use function Distributor\Utils\get_settings as get_distributor_settings;
use function Distributor\Utils\set_media;

defined( 'ABSPATH' ) || exit;

/**
 * Returns whether the request can distribute posts with Distributor.
 *
 * Distributor collects a post's media in the admin, AJAX, REST, cron and WP-CLI requests that push, pull or send
 * subscription updates, and when a post is saved, trashed or deleted. A visitor's front-end page view does none of
 * these, so it skips the call stack check in `is_distributor_collecting_media()`.
 *
 * @return bool Whether Distributor can collect a post's media in this request.
 */
function is_distributor_request(): bool {
	return is_admin()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( defined( 'WP_CLI' ) && WP_CLI )
		|| wp_doing_ajax()
		|| wp_doing_cron()
		|| ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() )
		|| doing_action( 'wp_after_insert_post' )
		|| doing_action( 'before_delete_post' )
		|| doing_action( 'wp_trash_post' );
}

/**
 * Returns whether Distributor is looking up the featured image of a post whose media it collects.
 *
 * @return bool Whether the caller runs inside `DistributorPost::get_post_thumbnail_id()`, called by
 *              `DistributorPost::get_media()`.
 */
function is_distributor_collecting_media(): bool {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Distributor has no hook around its media lookup.
	$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );

	foreach ( $frames as $index => $frame ) {
		if ( 'get_post_thumbnail_id' !== ( $frame['function'] ?? '' ) || DistributorPost::class !== ( $frame['class'] ?? '' ) ) {
			continue;
		}

		$caller = $frames[ $index + 1 ] ?? [];

		return 'get_media' === ( $caller['function'] ?? '' ) && DistributorPost::class === ( $caller['class'] ?? '' );
	}

	return false;
}

/**
 * Hides a shared featured image from Distributor's media lookup on a content site.
 *
 * Distributor formats a featured image that isn't among the post's media with `get_post()` on the source site. There a
 * media site ID finds nothing, which raises PHP warnings, or an unrelated local post. Network connections set the
 * shared featured image on the target post in `distributor_set_network_media()`, and external connections get the
 * media site's file from `add_shared_featured_image_to_payload()`.
 *
 * @param int $thumbnail_id Featured image ID.
 * @return int Featured image ID.
 */
function distributor_filter_post_thumbnail_id( $thumbnail_id ) {
	if ( ! $thumbnail_id || ! is_distributor_request() || ! should_switch_for_attachment( $thumbnail_id ) || ! is_distributor_collecting_media() ) {
		return $thumbnail_id;
	}

	return 0;
}

/**
 * Formats a media site attachment for Distributor on the media site.
 *
 * @param int  $media_id      Media site attachment ID.
 * @param bool $apply_filters Whether to run the `dt_media_item_formatted` callbacks. Pass false while those callbacks
 *                            run for the item on the current site, so that each runs once.
 * @return array|null Media item, or null if the media site has no attachment with the ID.
 */
function format_shared_media_item( int $media_id, bool $apply_filters = true ): ?array {
	return with_media_site(
		static function () use ( $media_id, $apply_filters ) {
			$attachment = get_post( $media_id );
			if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
				return null;
			}

			$callbacks = $apply_filters ? null : ( $GLOBALS['wp_filter']['dt_media_item_formatted'] ?? null );
			if ( null !== $callbacks ) {
				unset( $GLOBALS['wp_filter']['dt_media_item_formatted'] );
			}

			try {
				$item = format_media_post( $attachment );
			} finally {
				if ( null !== $callbacks ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the callbacks detached above.
					$GLOBALS['wp_filter']['dt_media_item_formatted'] = $callbacks;
				}
			}

			return is_array( $item ) ? $item : null;
		}
	);
}

/**
 * Returns the media item sent for a shared ID that the media site has no attachment for.
 *
 * It carries no file, so the receiving site copies nothing, and none of the data of the unrelated local post that has
 * the same ID.
 *
 * @param int $media_id Media ID.
 * @return array Media item.
 */
function get_missing_media_item( int $media_id ): array {
	return [
		'id'            => $media_id,
		'featured'      => false,
		'title'         => '',
		'description'   => [
			'raw'      => '',
			'rendered' => '',
		],
		'caption'       => [ 'raw' => '' ],
		'alt_text'      => '',
		'media_type'    => 'file',
		'mime_type'     => '',
		'media_details' => false,
		'post'          => 0,
		'source_url'    => '',
		'source_file'   => '',
		'meta'          => [],
	];
}

/**
 * Formats a shared media item on the media site.
 *
 * On a content site, Distributor formats a media site ID from the post content with the unrelated local post that has
 * the same ID, such as a private post or an external connection that stores credentials in its meta. A connection to
 * another WordPress site would then download the wrong file. Other `dt_media_item_formatted` callbacks run once, after
 * this one, with the media site's item.
 *
 * @param mixed $media_item Media item formatted on the current site.
 * @param mixed $media_id   Media ID.
 * @return mixed Media item.
 */
function distributor_format_shared_media_item( $media_item, $media_id ) {
	if ( ! is_array( $media_item ) || ! is_numeric( $media_id ) || ! should_switch_for_attachment( $media_id ) ) {
		return $media_item;
	}

	$shared_item = format_shared_media_item( (int) $media_id, false );
	if ( null === $shared_item ) {
		return get_missing_media_item( (int) $media_id );
	}

	$shared_item['featured'] = ! empty( $media_item['featured'] );

	return $shared_item;
}

/**
 * Marks the media item of a shared featured image as featured, or adds the media site's item for it.
 *
 * @param array $media        Media items.
 * @param int   $thumbnail_id Shared featured image ID.
 * @return array Media items.
 */
function add_shared_featured_media_item( array $media, int $thumbnail_id ): array {
	foreach ( $media as $key => $item ) {
		if ( is_array( $item ) && (int) ( $item['id'] ?? 0 ) === $thumbnail_id ) {
			// A shared image in the content. Without a file, the media site has no attachment with the ID.
			if ( ! empty( $item['source_url'] ) ) {
				$media[ $key ]['featured'] = true;
			}

			return $media;
		}
	}

	if ( in_array( true, array_column( $media, 'featured' ), true ) ) {
		return $media;
	}

	$featured_item = format_shared_media_item( $thumbnail_id );
	if ( null !== $featured_item ) {
		$featured_item['featured'] = true;
		$media[]                   = $featured_item;
	}

	return $media;
}

/**
 * Adds a post's shared featured image to the data that Distributor sends to a site outside the network.
 *
 * On a content site, Distributor's media list leaves out a shared featured image, see
 * `distributor_filter_post_thumbnail_id()`. This adds the media site's item for it, so the receiving site copies the
 * media site's file and sets it as the featured image. The shared ID is removed from the sent meta, like network
 * connections do: on the receiving site it refers to an unrelated attachment, and a pulled post without media keeps it.
 *
 * @param array  $data      Post data.
 * @param string $media_key Key of the media items.
 * @param string $meta_key  Key of the post meta.
 * @param int    $post_id   Source post ID.
 * @return array Post data.
 */
function add_shared_featured_image_to_payload( array $data, string $media_key, string $meta_key, int $post_id ): array {
	if ( ! array_key_exists( $media_key, $data ) ) {
		return $data;
	}

	$thumbnail_id = (int) get_post_thumbnail_id( $post_id );
	if ( ! $thumbnail_id || ! should_switch_for_attachment( $thumbnail_id ) ) {
		return $data;
	}

	if ( isset( $data[ $meta_key ] ) && is_array( $data[ $meta_key ] ) ) {
		unset( $data[ $meta_key ]['_thumbnail_id'] );
	}

	$media              = is_array( $data[ $media_key ] ) ? array_values( $data[ $media_key ] ) : [];
	$data[ $media_key ] = add_shared_featured_media_item( $media, $thumbnail_id );

	return $data;
}

/**
 * Adds a shared featured image to a post pushed to a site outside the network.
 *
 * @param mixed $post_body  Request body.
 * @param mixed $post       Pushed post.
 * @param mixed $args       Push arguments.
 * @param mixed $connection Distributor connection.
 * @return mixed Request body.
 */
function distributor_push_external_featured_image( $post_body, $post, $args, $connection ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
	if ( ! $connection instanceof ExternalConnection || ! is_array( $post_body ) || ! $post instanceof WP_Post ) {
		return $post_body;
	}

	return add_shared_featured_image_to_payload( $post_body, 'distributor_media', 'distributor_meta', $post->ID );
}

/**
 * Adds a shared featured image to a post that a site outside the network pulls.
 *
 * @param mixed $post_data Post data for the pull.
 * @return mixed Post data.
 */
function distributor_pull_external_featured_image( $post_data ) {
	if ( ! is_array( $post_data ) || empty( $post_data['ID'] ) ) {
		return $post_data;
	}

	return add_shared_featured_image_to_payload( $post_data, 'media', 'meta', (int) $post_data['ID'] );
}

/**
 * Adds a shared featured image to a subscription update sent to a site outside the network.
 *
 * @param mixed $post_body Request body.
 * @param mixed $post      Updated post.
 * @return mixed Request body.
 */
function distributor_subscription_featured_image( $post_body, $post ) {
	if ( ! is_array( $post_body ) || ! isset( $post_body['post_data'] ) || ! is_array( $post_body['post_data'] ) || ! $post instanceof WP_Post ) {
		return $post_body;
	}

	$post_body['post_data'] = add_shared_featured_image_to_payload( $post_body['post_data'], 'distributor_media', 'distributor_meta', $post->ID );

	return $post_body;
}

/**
 * Returns the media block attachment IDs in a list of blocks.
 *
 * @param array    $blocks       Parsed blocks.
 * @param string[] $media_blocks Attribute that holds the attachment ID, keyed by block name.
 * @return int[] Attachment IDs.
 */
function get_block_media_ids( array $blocks, array $media_blocks ): array {
	$ids = [];

	foreach ( $blocks as $block ) {
		if ( ! empty( $block['innerBlocks'] ) ) {
			$ids = array_merge( $ids, get_block_media_ids( $block['innerBlocks'], $media_blocks ) );
		}

		$attribute = $media_blocks[ $block['blockName'] ?? '' ] ?? null;
		if ( is_string( $attribute ) && isset( $block['attrs'][ $attribute ] ) && is_numeric( $block['attrs'][ $attribute ] ) ) {
			$ids[] = (int) $block['attrs'][ $attribute ];
		}
	}

	return $ids;
}

/**
 * Returns the attachment IDs that Distributor reads from post content.
 *
 * Like `DistributorPost::get_media()`, this reads the ID attribute of media blocks in block content, and
 * `wp-image-{ID}` classes in classic content.
 *
 * @param mixed $content Post content.
 * @return int[] Attachment IDs.
 */
function get_distributor_content_media_ids( $content ): array {
	if ( ! is_string( $content ) || '' === $content ) {
		return [];
	}

	if ( has_blocks( $content ) ) {
		/** This filter is documented in Distributor's `DistributorPost::parse_blocks_for_attachment_id()`. */
		$media_blocks = apply_filters(
			'dt_parse_media_blocks',
			[
				'core/image' => 'id',
				'core/audio' => 'id',
				'core/video' => 'id',
			]
		);

		$ids = get_block_media_ids( parse_blocks( $content ), (array) $media_blocks );
	} else {
		$ids   = [];
		$image = new WP_HTML_Tag_Processor( $content );
		while ( $image->next_tag( 'img' ) ) {
			if ( preg_match( '/(?:^|\s)wp-image-(\d+)/', (string) $image->get_attribute( 'class' ), $match ) ) {
				$ids[] = (int) $match[1];
			}
		}
	}

	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Returns whether the media site has an attachment with an ID.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool Whether the media site has the attachment.
 */
function media_site_has_attachment( int $attachment_id ): bool {
	return with_media_site(
		static function () use ( $attachment_id ) {
			return 'attachment' === get_post_type( $attachment_id );
		}
	);
}

/**
 * Sets the shared media of a post distributed over a network connection.
 *
 * Sites that share the media library read media site attachment IDs from the same library, so the target post keeps
 * the source post's shared featured image ID, and shared images in its content keep their IDs and URLs. Distributor
 * would otherwise download them to the target site and replace their IDs in the content, and on a content site it
 * looks them up as unrelated local posts with the same IDs. Each site's own attachments are distributed as usual.
 *
 * A shared ID that the target site treats as its own attachment can't be kept, so Distributor copies the media site's
 * file there instead: for the featured image, and with attached media handling for images in the content.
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

	// With its default media handling, Distributor only sets the featured image.
	$attached_media = 'featured' !== ( get_distributor_settings()['media_handling'] ?? 'featured' );
	$is_shared      = __NAMESPACE__ . '\is_media_site_attachment';
	$listed_ids     = array_map( 'intval', array_column( $media, 'id' ) );

	$source = with_blog(
		$source_site_id,
		static function () use ( $listed_ids, $source_post_id, $attached_media, $is_shared ) {
			$content_ids  = $attached_media ? get_distributor_content_media_ids( get_post_field( 'post_content', (int) $source_post_id, 'raw' ) ) : [];
			$thumbnail_id = (int) get_post_thumbnail_id( (int) $source_post_id );

			return [
				'listed_ids'   => array_filter( $listed_ids, $is_shared ),
				'content_ids'  => array_filter( $content_ids, $is_shared ),
				'thumbnail_id' => is_media_site_attachment( $thumbnail_id ) ? $thumbnail_id : 0,
			];
		}
	);

	$thumbnail_id = $source['thumbnail_id'];
	$kept_ids     = array_values( array_filter( $source['listed_ids'], $is_shared ) );

	// Shared images in the content that the target site treats as its own attachment IDs. Distributor lists one only
	// when the source site has a post with the same ID.
	$copied_ids = array_diff(
		array_filter(
			$source['content_ids'],
			static function ( $id ) {
				return ! is_media_site_attachment( $id );
			}
		),
		$listed_ids
	);

	if ( ! $kept_ids && ! $thumbnail_id && ! $copied_ids ) {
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

	foreach ( $copied_ids as $id ) {
		$item = format_shared_media_item( (int) $id );
		if ( null !== $item ) {
			$item['featured'] = false;
			$local_media[]    = $item;
		}
	}

	$keep_thumbnail = false;
	if ( $thumbnail_id && is_media_site_attachment( $thumbnail_id ) ) {
		$keep_thumbnail = media_site_has_attachment( $thumbnail_id );
	} elseif ( $thumbnail_id ) {
		// A content site's media list leaves out a shared featured image, so add the media site's file.
		$local_media = add_shared_featured_media_item( $local_media, $thumbnail_id );
	}

	// Distributor sets the remaining media and featured image, or removes the old featured image. With featured image
	// handling, it would only remove the shared featured image that's kept below.
	if ( ! $keep_thumbnail || ( $attached_media && $local_media ) ) {
		set_media( $post_id, $local_media, [ 'use_filesystem' => true ] );
	}

	if ( $keep_thumbnail ) {
		update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
	}

	return false;
}

/**
 * Adjusts Distributor's media handling once Distributor has loaded.
 *
 * This runs on `init`, so it also finds Distributor when it's loaded late, for example with `wpcom_vip_load_plugin()`
 * in a theme.
 */
function setup_distributor_compat() {
	if ( ! function_exists( 'Distributor\Utils\format_media_post' ) ) {
		return;
	}

	add_filter( 'post_thumbnail_id', __NAMESPACE__ . '\distributor_filter_post_thumbnail_id', PHP_INT_MAX );
	add_filter( 'dt_media_item_formatted', __NAMESPACE__ . '\distributor_format_shared_media_item', PHP_INT_MIN, 2 );
	add_filter( 'dt_push_post_media', __NAMESPACE__ . '\distributor_set_network_media', PHP_INT_MAX, 6 );
	add_filter( 'dt_pull_post_media', __NAMESPACE__ . '\distributor_set_network_media', PHP_INT_MAX, 6 );
	add_filter( 'dt_push_post_args', __NAMESPACE__ . '\distributor_push_external_featured_image', PHP_INT_MAX, 4 );
	add_filter( 'dt_post_to_pull', __NAMESPACE__ . '\distributor_pull_external_featured_image', PHP_INT_MAX );
	add_filter( 'dt_subscription_post_args', __NAMESPACE__ . '\distributor_subscription_featured_image', PHP_INT_MAX, 2 );
}
add_action( 'init', __NAMESPACE__ . '\setup_distributor_compat', 0 );
