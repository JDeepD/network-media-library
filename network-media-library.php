<?php
/**
 * Network Media Library plugin for WordPress
 *
 * This plugin originally started life as a fork of the Multisite Global Media plugin by Frank Bültge and Dominik
 * Schilling, but has since diverged entirely and retains little of the original functionality. If the Network Media
 * Library plugin doesn't suit your needs, try these alternatives:
 *
 * - [Multisite Global Media](https://github.com/bueltge/multisite-global-media)
 * - [Network Shared Media](https://wordpress.org/plugins/network-shared-media/)
 *
 * @package   network-media-library
 * @link      https://github.com/humanmade/network-media-library
 * @author    John Blackbourn <john@johnblackbourn.com>, Dominik Schilling <d.schilling@inpsyde.com>, Frank Bültge <f.bueltge@inpsyde.com>
 * @copyright 2019 Human Made
 * @license   https://opensource.org/licenses/MIT
 *
 * Plugin Name: Network Media Library
 * Description: Network Media Library provides a central media library that's shared across all sites on the Multisite network.
 * Network:     true
 * Plugin URI:  https://github.com/humanmade/network-media-library
 * Version:     1.6.0
 * Author:      John Blackbourn, Dominik Schilling, Frank Bültge
 * Author URI:  https://github.com/humanmade/network-media-library/graphs/contributors
 * License:     MIT
 * License URI: ./LICENSE
 * Text Domain: network-media-library
 * Domain Path: /languages
 * Requires at least: 5.5
 * Requires PHP: 7.0
 */

declare( strict_types=1 );

namespace Network_Media_Library;

/**
 * Don't call this file directly.
 */
defined( 'ABSPATH' ) || die();

/**
 * Don't run if multisite not enabled
 */
if ( ! is_multisite() ) {
	return;
}

require_once __DIR__ . '/inc/core.php';
require_once __DIR__ . '/inc/admin.php';
require_once __DIR__ . '/inc/rendering.php';
require_once __DIR__ . '/inc/template.php';
require_once __DIR__ . '/inc/capabilities.php';
require_once __DIR__ . '/inc/rest.php';
require_once __DIR__ . '/inc/xmlrpc.php';
require_once __DIR__ . '/inc/compat/acf.php';
require_once __DIR__ . '/inc/compat/classic-editor.php';
require_once __DIR__ . '/inc/compat/multilingualpress.php';
