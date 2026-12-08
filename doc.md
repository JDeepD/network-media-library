# Network Media Library Extended: documentation

Reference material for the plugin. For installation and setup, see the [readme](readme.md).

## Filters

* `network-media-library/site_id` sets the media site ID. Default `2`.
* `network-media-library/is_media_site_attachment` decides whether an attachment ID belongs to the media site. Outside the media site, every attachment ID is treated as a media-site attachment by default. If a site still uses attachments uploaded to it before the plugin was installed, return `false` for those IDs so they're rendered from that site. This runs for every image, so keep it cheap.
* `network-media-library/allow_delete` overrides the deletion policy for requests from another site. See [Deleting attachments](#deleting-attachments).
* `network-media-library/ajax_actions` changes the list of authenticated AJAX actions that switch to the media site (without the `wp_ajax_` prefix). Register it before the plugin loads, for example in an earlier mu-plugin loader.
* `network-media-library/rest_routes` changes the list of REST route prefixes that switch to the media site.

## Template functions

Some core functions look up an attachment on the current site before they run any filter, so they return `false` or the wrong data for an attachment on the media site: `wp_get_attachment_url()`, `wp_get_attachment_caption()`, `get_the_post_thumbnail_caption()`, `wp_attachment_is_image()`, `wp_attachment_is()`, `has_custom_logo()`, `wp_get_attachment_link()`, `wp_get_attachment_metadata()`, `get_attached_file()`, `wp_mime_type_icon()`, and `get_post()` or `get_post_meta()` for an attachment. A direct call to `wp_get_attachment_image()` gets the right `src` but no alt text, `srcset` or `sizes`. A direct call to `image_downsize()` for an attachment that has no image on the media site, such as a PDF without a preview, goes on to the current site and can return an unrelated image with the same ID.

Use these functions instead, or call the core function inside `Network_Media_Library\with_media_site()`:

* `Network_Media_Library\get_attachment_url( $attachment_id )`
* `Network_Media_Library\get_attachment_caption( $attachment_id )`. For a featured image caption, read the thumbnail ID on the post's site first: `get_attachment_caption( get_post_thumbnail_id( $post ) )`. Calling `get_the_post_thumbnail_caption()` inside `with_media_site()` looks up the post on the media site.
* `Network_Media_Library\attachment_is_image( $attachment_id )`
* `Network_Media_Library\downsize_image( $attachment_id, $size )`
* `Network_Media_Library\get_attachment_image( $attachment_id, $size, $icon, $attr )`
* `Network_Media_Library\has_custom_logo( $blog_id )`
* `Network_Media_Library\prime_post_thumbnail_caches( $posts )` loads the featured images of a list of posts in one batch.

These work without changes: `wp_get_attachment_image_src()`, `wp_get_attachment_image_url()`, `get_the_post_thumbnail()`, `the_post_thumbnail()`, the Post Featured Image block, `get_the_post_thumbnail_url()`, `get_custom_logo()` (also for another site from a media site request), images in post content, excerpts and widgets, and the gallery shortcode.

## Rendering behavior

* Core first fetches the featured image on the post's site. An empty result keeps the image hidden. The final featured-image markup comes from the media-site render, which reads the shared attachment's alt text and responsive sizes. Filters installed only between `begin_fetch_post_thumbnail_html` and `end_fetch_post_thumbnail_html`, and content-site-specific changes made through `wp_get_attachment_image` or `wp_get_attachment_image_attributes`, apply to the first fetch. Themes should use `post_thumbnail_html` to change the final markup on the post's site.
* The replacement preserves `loading`, `fetchpriority`, and `decoding` from the first fetch and skips core's second loading calculation.
* Direct `wp_get_attachment_image_src()` calls for a shared JPEG downsize once on each site. For attachments without an image, such as a PDF without a preview, passing `$icon = true` adds a second media-site downsize during core's icon lookup.
* Featured images load from the media site in one batch at the first featured image in the main loop, custom `WP_Query` loops (including nested loops), Query Loop, and Latest Posts from WordPress 7.1. Running loops on the same site batch together. Each loop checks its results once, including when a query runs again. Use `prime_post_thumbnail_caches()` for REST collections, `foreach` over `get_posts()`, and other lists outside a loop.
* Shared content images get their width and height before core calculates loading attributes. The plugin then generates `srcset` and `sizes` on the media site. This also covers excerpts, widgets, REST `content.rendered`, block templates, and template parts that call `wp_filter_content_tags()`.
* Sites with legacy local uploads must configure `network-media-library/is_media_site_attachment` to return `false` for those IDs. This keeps a local `wp-image-N` class pointing to the local image when the media site has an attachment with the same ID.
* The content width and height decision filter runs on the content site. For a shared image, the srcset decision filter can run on both sites. The media-site decision governs the generated srcset, and the media-site metadata lookup uses WordPress's object cache.
* A gallery renders from the media site unless every attachment it lists is marked as local. Each gallery uses a single site.

## Rendering performance

Measured on WordPress 7.1.5 and PHP 8.3 with no local attachment ID collisions, against upstream Network Media Library 1.6.0. SQL counts cover `posts` and `postmeta` on the two sites. Switch counts are trips to the media site, each with a matching restore. The cold runs clear the attachment caches and keep the content post warm. The featured-image runs are outside a loop, so the cold case excludes loop priming.

| Render | Upstream content / media SQL | This plugin content / media SQL | Upstream switches | This plugin switches |
| --- | ---: | ---: | ---: | ---: |
| Featured image, cold | 4 / 2 | 3 / 2 | 1 | 3 |
| Featured image, warm | 3 / 0 | 2 / 0 | 1 | 3 |
| Featured image, warm with VIP-style resizer | 4 / 0 | 3 / 0 | 1 | 3 |
| Content block, 1 image, cold | 0 / 1 | 1 / 1 | 1 | 2 |
| Content block, 1 image, warm | 0 / 0 | 0 / 0 | 1 | 2 |
| Content block, 5 images, cold | 2 / 2 | 2 / 2 | 1 | 11 |
| Content block, 5 images, warm | 1 / 0 | 1 / 0 | 1 | 11 |

Upstream's output for these cases was also incorrect (missing alt text and responsive sizes). The featured-image replacement adds one media-site render after the two switches that resolve the image source for core's first fetch. For content, excerpts, and widgets that core filters after priority 11, one switch warms the media site caches when the markup contains at least two distinct shared image IDs. Each shared image can still switch for dimensions and responsive sources. Existing width and height or srcset can skip the corresponding switch.

## Deleting attachments

By default, shared attachments can be trashed or permanently deleted from requests that start on the media site, using the user's normal permissions on that site. From a content site, WordPress can also clean up the uploader's own failed image upload during the sub-size retry request if the attachment is less than ten minutes old and the uploader has delete permission on the content site.

The `network-media-library/allow_delete` filter lets you override the deletion policy from another site. It runs on the media site and receives the current decision, the attachment ID, the user ID, and the originating site ID. Return `true` only for the attachments, users, and sites you intend to allow. WordPress still applies the originating site's deletion capabilities on routes that check them. Direct PHP deletion calls may rely on the filter alone.

Using `__return_true` allows every content-site Editor to delete any shared file. A deletion removes the shared copy for all sites that use it.

## Image sizes

On non-media sites, the core image-size options (`thumbnail_*`, `medium_*`, `medium_large_*`, and `large_*` width, height, and crop) are read-only and always resolve to the media site's values, including when a media-site request calls `switch_to_blog()` to a content site. On **Settings → Media**, those inputs are disabled and excluded from saved options.

Direct writes such as `update_option()` or `wp option update` on a content site write to that site's own options table and appear to succeed, but subsequent reads (`get_option()`, `wp_get_registered_image_subsizes()`) keep returning the media site's value. Change core image sizes on the media site instead. Theme- and plugin-registered sizes added with `add_image_size()` are configured per request and are not affected.

## Media screen on non-media sites

The Media screen lists the central library in both grid and list mode. On non-media sites, list mode shows "Uploaded to" without Attach or Detach links, hides Empty Trash, and refuses core's delete, trash, untrash, attach, and detach requests with a 403, because `upload.php` processes those on the local site before it lists media-site attachments. Bulk actions that other plugins add to `upload.php` are not blocked and also run on the local site with media-site attachment IDs; disable them on non-media sites or make them switch to the media site.

The media modal's month filter is cached on the media site and refreshed when an attachment is added, deleted, trashed, untrashed, or changes date, status, or MIME type through the usual WordPress functions. Code that changes attachments with direct database queries (including core's `set_post_type()`) does not refresh it; call `wp_cache_set_last_changed( 'network-media-library' )` on the media site afterwards.

## Compatibility

The plugin works with built-in WordPress media features: uploading, cropping, inserting media into posts, the site icon and logo, background and header images, featured images, galleries, the audio and image widgets, and media management. It supports the block editor, the classic editor, the REST API and the standard media AJAX endpoints. XML-RPC isn't supported: media calls over XML-RPC run on the site that receives them, so keep XML-RPC disabled (for example `add_filter( 'xmlrpc_enabled', '__return_false' );`).

Explicitly supported plugins:

* [Advanced Custom Fields](https://wordpress.org/plugins/advanced-custom-fields/)
* [MultilingualPress](https://multilingualpress.org/)
* [Regenerate Thumbnails](https://wordpress.org/plugins/regenerate-thumbnails/)
* [WP User Avatars](https://wordpress.org/plugins/wp-user-avatars/)

Reported as compatible upstream: [BuddyPress](https://wordpress.org/plugins/buddypress/), [Extended CPTs](https://github.com/johnbillion/extended-cpts), [Gutenberg](https://wordpress.org/plugins/gutenberg/), [Stream](https://wordpress.org/plugins/stream/), [User Profile Picture](https://wordpress.org/plugins/metronet-profile-picture/).

## Development

Use PHP 7.4 or 8.3 with GD and MySQLi, Composer, curl, and a MySQL or MariaDB client. Supply a dedicated test database for each checkout. The WordPress test runner resets its test tables.

```sh
composer install
bin/install-wp-tests.sh nml_tests root root 127.0.0.1:3306 latest
composer test
composer lint
```

The installer defaults to `.wp-tests/` in the checkout. Set `WP_TESTS_DIR` for both the installer and `composer test` to use another directory. The last argument accepts a specific WordPress release in place of `latest`.

## History

Network Media Library Extended is a fork of [Network Media Library](https://github.com/humanmade/network-media-library) by [Human Made](https://humanmade.com/), maintained by Jaydeep Das.

Network Media Library originally started life as a fork of the [Multisite Global Media plugin](https://github.com/bueltge/multisite-global-media) by Frank Bültge and Dominik Schilling at [Inpsyde](https://inpsyde.com/), but has since diverged entirely and retains little of the original functionality. Its initial fork was made as part of a client project at Human Made.

## Alternatives

* [Network Media Library](https://github.com/humanmade/network-media-library)
* [Multisite Global Media](https://github.com/bueltge/multisite-global-media)
* [Network Shared Media](https://wordpress.org/plugins/network-shared-media/)
