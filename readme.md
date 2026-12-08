# Network Media Library

Network Media Library is a plugin for WordPress Multisite which provides a central media library that's shared across all sites on the Multisite network.

## Description

This small plugin transparently shares media from one central media library site to all the other sites on the network. All media that's uploaded gets transparently directed to the central media site, and subsequently made available network-wide. Nothing is copied, cloned, synchronised, or mirrored, so for each file that's uploaded there's only one attachment and one copy of the file.

## Minimum Requirements ##

**PHP:** 7.0  
**WordPress:** 5.5

## Installation

The plugin is available as a [Composer package](https://packagist.org/packages/humanmade/network-media-library).

    composer require humanmade/network-media-library

If you don't use Composer, install the plugin as you would normally.

The plugin should either be installed as a mu-plugin or network activated. It's a network plugin and therefore cannot be activated on individual sites on the network.

Site ID `2` is used by default as the central media library. You should configure your media library site ID via the filter hook `network-media-library/site_id`:

```php
add_filter( 'network-media-library/site_id', function( $site_id ) {
    return 123;
} );
```

For custom integrations, filter `network-media-library/ajax_actions` to change the list of authenticated AJAX actions (without the `wp_ajax_` prefix). Register this filter before Network Media Library loads, for example in an earlier mu-plugin loader. The `network-media-library/rest_routes` filter changes the list of route prefixes that switch to the media site during REST dispatch.

## Usage

Use the media library on the sites on your network just as you would normally. All media will be transparently stored on and served from the chosen central media library site.

By default, shared attachments can be trashed or permanently deleted from requests that start on the central media site, using the user's normal permissions on that site. From a content site, WordPress can also clean up the uploader's own failed image upload during the sub-size retry request if the attachment is less than ten minutes old and the uploader has delete permission on the content site.

The `network-media-library/allow_delete` filter lets you override the deletion policy from another site. It runs on the media site and receives the current decision, the attachment ID, the user ID, and the originating site ID. Return `true` only for the attachments, users, and sites you intend to allow. WordPress still applies the originating site's deletion capabilities on routes that check them. Direct PHP deletion calls may rely on the filter alone.

Using `__return_true` allows every content-site Editor to delete any shared file. A deletion removes the shared copy for all sites that use it.

## Compatibility

Network Media Library works transparently and seamlessly with all built-in WordPress media functionality, including uploading files, cropping images, inserting media into posts, and viewing attachments. Its functionality works with the site icon, site logo, background and header images, featured images, galleries, the audio and image widgets, and regular media management.

The plugin works with the block editor, the classic editor, the REST API, XML-RPC, and all standard Ajax endpoints for media management.

Links to media from other sites mostly work, although there are a couple of edge case bugs in WordPress core that need to be fixed (I'll get to these soon).

Compatibility with third-party plugins is good, but not guaranteed. The following plugins and libraries are explicitly supported by Network Media Library:

* [Advanced Custom Fields](https://wordpress.org/plugins/advanced-custom-fields/)
* [MultilingualPress](https://multilingualpress.org/)
* [Regenerate Thumbnails](https://wordpress.org/plugins/regenerate-thumbnails/)
* [WP User Avatars](https://wordpress.org/plugins/wp-user-avatars/)

The following plugins and libraries have been tested and confirmed as compatible out of the box:

* [BuddyPress](https://wordpress.org/plugins/buddypress/)
* [Extended CPTs](https://github.com/johnbillion/extended-cpts)
* [Gutenberg](https://wordpress.org/plugins/gutenberg/)
* [Stream](https://wordpress.org/plugins/stream/)
* [User Profile Picture](https://wordpress.org/plugins/metronet-profile-picture/)

I plan to fully test (and add support if necessary) many other plugins and libraries, including CMB2, Fieldmanager, and many gallery and media management plugins. Stay tuned for updates!

## Image sizes

On non-media sites, the core image-size options (`thumbnail_*`, `medium_*`, `medium_large_*`, and `large_*` width, height, and crop) are read-only and always resolve to the central media library site's values, including when a media-site request calls `switch_to_blog()` to a content site. On **Settings → Media**, those inputs are disabled and excluded from saved options.

Direct writes such as `update_option()` or `wp option update` on a content site write to that site's own options table and appear to succeed, but subsequent reads (`get_option()`, `wp_get_registered_image_subsizes()`) keep returning the media site's value. Change core image sizes on the central media library site instead. Theme- and plugin-registered sizes added with `add_image_size()` are configured per request and are not affected.

## Media screen on non-media sites

The Media screen lists the central library in both grid and list mode. On non-media sites, list mode shows "Uploaded to" without Attach or Detach links, hides Empty Trash, and refuses core's delete, trash, untrash, attach, and detach requests with a 403, because `upload.php` processes those on the local site before it lists media-site attachments. Bulk actions that other plugins add to `upload.php` are not blocked and also run on the local site with media-site attachment IDs; disable them on non-media sites or make them switch to the media site.

The media modal's month filter is cached on the media site and refreshed when an attachment is added, deleted, trashed, untrashed, or changes date, status, or MIME type through the usual WordPress functions. Code that changes attachments with direct database queries (including core's `set_post_type()`) does not refresh it; call `wp_cache_set_last_changed( 'network-media-library' )` on the media site afterwards.

## Development

Use PHP 7.4 or 8.3 with GD and MySQLi, Composer, curl, and a MySQL or MariaDB client. Supply a dedicated test database for each checkout. The WordPress test runner resets its test tables.

```sh
composer install
bin/install-wp-tests.sh nml_tests root root 127.0.0.1:3306 latest
composer test
composer lint
```

The installer defaults to `.wp-tests/` in the checkout. Set `WP_TESTS_DIR` for both the installer and `composer test` to use another directory. The last argument accepts a specific WordPress release in place of `latest`.

## Screenshots

There are no screenshots to show as Network Media Library operates transparently and introduces no new UI. Simply upload, manage, insert, and use your media as you would normally, and everything will operate through the central media library.

## License

Good news, this plugin is free for everyone! Since it's released under the MIT, you can use it free of charge on your personal or commercial site.

## History

This plugin originally started life as a fork of the [Multisite Global Media plugin](https://github.com/bueltge/multisite-global-media) by Frank Bültge and Dominik Schilling at [Inpsyde](https://inpsyde.com/), but has since diverged entirely and retains little of the original functionality.

The initial fork of this plugin was made as part of a client project at [Human Made](https://humanmade.com/). We build and manage high-performance WordPress websites for some of the largest publishers in the world.

Hurrah for open source!

## Alternatives

If the Network Media Library plugin doesn't suit your needs, try these alternatives:

* [Multisite Global Media](https://github.com/bueltge/multisite-global-media)
* [Network Shared Media](https://wordpress.org/plugins/network-shared-media/)
