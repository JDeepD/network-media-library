<?php
/**
 * Media site configuration and blog switching.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

/**
 * The ID of the site on the network which acts as the network media library. Change this value with the help
 * of the filter hook `network-media-library/site_id`.
 *
 * @var int The network media library site ID.
 */
const SITE_ID = 2;

/**
 * Returns the ID of the site which acts as the network media library.
 *
 * @return int The network media library site ID.
 */
function get_site_id(): int {
	$site_id = SITE_ID;

	/**
	 * Filters the ID of the site which acts as the network media library.
	 *
	 * @since 1.0.0
	 *
	 * @param int $site_id The network media library site ID.
	 */
	$site_id = (int) apply_filters( 'network-media-library/site_id', $site_id );

	/**
	 * Legacy filter which filters the ID of the site which acts as the network media library.
	 *
	 * This is provided for compatibility with the Multisite Global Media plugin.
	 *
	 * @since 0.0.3
	 *
	 * @param int $site_id The network media library site ID.
	 */
	$site_id = (int) apply_filters_deprecated( 'global_media.site_id', [ $site_id ], '1.0.0', 'network-media-library/site_id' );

	return $site_id;
}

/**
 * Switches the current site ID to the network media library site ID.
 *
 * @param mixed $value An optional value used when this function is used as a hook filter.
 * @return mixed The value of the `$value` parameter.
 */
function switch_to_media_site( $value = null ) {
	switch_to_blog( get_site_id() );

	return $value;
}

/**
 * Runs a callback in the given blog context and restores the previous context.
 *
 * @param int      $site_id  Site ID to switch to.
 * @param callable $callback Callback to run on the site.
 * @return mixed The callback result.
 */
function with_blog( $site_id, callable $callback ) {
	try {
		switch_to_blog( $site_id );

		return $callback();
	} finally {
		restore_current_blog();
	}
}

/**
 * Runs a callback in the network media library site context.
 *
 * @param callable $callback Callback to run on the media site.
 * @return mixed The callback result.
 */
function with_media_site( callable $callback ) {
	return with_blog( get_site_id(), $callback );
}

/**
 * Returns whether or not we're currently on the network media library site, regardless of any switching that's occurred.
 *
 * `$current_blog` can be used to determine the "actual" site as it doesn't change when switching sites.
 *
 * @return bool Whether we're on the network media library site.
 */
function is_media_site(): bool {
	return ( get_site_id() === (int) $GLOBALS['current_blog']->blog_id );
}
