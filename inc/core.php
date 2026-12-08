<?php
/**
 * Media site configuration and blog switching.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

defined( 'ABSPATH' ) || exit;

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
	if ( get_current_blog_id() !== get_site_id() ) {
		switch_to_blog( get_site_id() );
	}

	return $value;
}

/**
 * Switches to the network media library site and guarantees restoration on `wp_die()` or `shutdown`.
 *
 * If the caller restores the switch manually with `restore_current_blog()`, the pending
 * restoration hooks and optional `$on_restore` callback are cleaned up immediately.
 *
 * @param callable|null $on_restore Optional cleanup callback invoked while still in the media-site context before restoring.
 * @return bool True if a switch was performed, false if already on the media site.
 */
function switch_to_media_site_until_shutdown( ?callable $on_restore = null ): bool {
	if ( get_current_blog_id() === get_site_id() ) {
		return false;
	}

	switch_to_blog( get_site_id() );

	$depth     = count( $GLOBALS['_wp_switched_stack'] ?? [] );
	$active    = true;
	$on_switch = null;
	$wrap_die  = null;
	$on_exit   = null;
	$die_hooks = [ 'wp_die_ajax_handler', 'wp_die_handler', 'wp_die_json_handler' ];

	$cleanup = static function () use ( &$active, &$on_switch, &$wrap_die, &$on_exit, $die_hooks, $on_restore ): void {
		if ( ! $active ) {
			return;
		}

		$active = false;
		remove_action( 'switch_blog', $on_switch, 9 );
		remove_action( 'shutdown', $on_exit, PHP_INT_MIN );
		foreach ( $die_hooks as $hook ) {
			remove_filter( $hook, $wrap_die, PHP_INT_MAX );
		}

		if ( null !== $on_restore ) {
			$on_restore();
		}
	};

	$on_exit = static function () use ( &$active, $depth, $cleanup ): void {
		if ( ! $active ) {
			return;
		}

		$stack_depth = count( $GLOBALS['_wp_switched_stack'] ?? [] );
		while ( $stack_depth > $depth ) {
			restore_current_blog();
			--$stack_depth;
		}

		$cleanup();

		if ( count( $GLOBALS['_wp_switched_stack'] ?? [] ) === $depth ) {
			restore_current_blog();
		}
	};

	$on_switch = static function ( $new_blog_id, $prev_blog_id, $context = '' ) use ( $depth, $cleanup ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve switch_blog signature.
		if ( 'restore' === $context && count( $GLOBALS['_wp_switched_stack'] ?? [] ) < $depth ) {
			$cleanup();
		}
	};

	$wrap_die = static function ( $handler ) use ( $on_exit ) {
		if ( ! is_callable( $handler ) ) {
			return $handler;
		}

		return static function ( ...$args ) use ( $handler, $on_exit ) {
			$on_exit();

			return $handler( ...$args );
		};
	};

	// Priority 9 runs before ACF's switch_blog listener (priority 10) swaps per-site stores.
	add_action( 'switch_blog', $on_switch, 9, 3 );
	add_action( 'shutdown', $on_exit, PHP_INT_MIN );
	foreach ( $die_hooks as $hook ) {
		add_filter( $hook, $wrap_die, PHP_INT_MAX );
	}

	return true;
}

/**
 * Runs a callback in the given blog context and restores the previous context.
 *
 * @param int      $site_id  Site ID to switch to.
 * @param callable $callback Callback to run on the site.
 * @return mixed The callback result.
 */
function with_blog( $site_id, callable $callback ) {
	$site_id = (int) $site_id;
	if ( ! $site_id || get_current_blog_id() === $site_id ) {
		return $callback();
	}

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
 * Returns whether an attachment ID used on the current site refers to an attachment on the network media library site.
 *
 * Outside the media site, every attachment ID refers to the media site by default.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool Whether the attachment is on the network media library site.
 */
function is_media_site_attachment( $attachment_id ): bool {
	$attachment_id = (int) $attachment_id;

	if ( $attachment_id <= 0 ) {
		return false;
	}

	$site_id = get_current_blog_id();

	if ( get_site_id() === $site_id ) {
		return true;
	}

	/**
	 * Filters whether an attachment ID used on a site refers to an attachment on the network media library site.
	 *
	 * Return false for attachments stored on the site itself, such as uploads from before the plugin was installed,
	 * so they're looked up and rendered on that site. A network that reserves an ID range for the media site can
	 * check the range here. This runs for every image, so don't query the database.
	 *
	 * @param bool $is_media_site_attachment Whether the ID refers to a media site attachment. Default true.
	 * @param int  $attachment_id            Attachment ID.
	 * @param int  $site_id                  ID of the site that uses the attachment ID.
	 */
	return (bool) apply_filters( 'network-media-library/is_media_site_attachment', true, $attachment_id, $site_id );
}

/**
 * Runs a callback on the site that stores an attachment, and restores the previous context.
 *
 * @param int      $attachment_id Attachment ID.
 * @param callable $callback      Callback to run.
 * @return mixed The callback result.
 */
function with_attachment_site( $attachment_id, callable $callback ) {
	if ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $attachment_id ) ) {
		return $callback();
	}

	return with_media_site( $callback );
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
