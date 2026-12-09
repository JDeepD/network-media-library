# Network Media Library Extended: documentation

Reference material for the plugin. For installation and setup, see the [readme](readme.md).

## Filters

* `network-media-library/site_id` sets the media site ID. Default `2`.
* `network-media-library/is_media_site_attachment` decides whether an attachment ID belongs to the media site. Outside the media site, every attachment ID is treated as a media-site attachment by default. If a site still uses attachments uploaded to it before the plugin was installed, return `false` for those IDs so they're rendered from that site. This runs for every image, so keep it cheap.
* `network-media-library/allow_delete` overrides the deletion policy for requests from another site. See [Deleting attachments](#deleting-attachments).
* `network-media-library/ajax_actions` changes the list of authenticated AJAX actions that switch to the media site (without the `wp_ajax_` prefix). Register it before the default priority of `plugins_loaded`. Regular plugins can register it from their main plugin file.
* `network-media-library/rest_routes` changes the list of REST route prefixes that switch to the media site.

WP User Avatars can opt in to shared media through the AJAX switch list.

```php
add_filter( 'network-media-library/ajax_actions', static function ( $actions ) {
	$actions[] = 'assign_wp_user_avatars_media';
	return $actions;
} );
```

## Template functions

Some core functions look up an attachment on the current site before they run any filter, so they return `false` or the wrong data for an attachment on the media site: `wp_get_attachment_url()`, `wp_get_attachment_caption()`, `get_the_post_thumbnail_caption()`, `wp_attachment_is_image()`, `wp_attachment_is()`, `has_custom_logo()`, `wp_get_attachment_link()`, `wp_get_attachment_metadata()`, `get_attached_file()`, `wp_mime_type_icon()`, and `get_post()` or `get_post_meta()` for an attachment. A direct call to `wp_get_attachment_image()` gets the right `src` but no alt text, `srcset` or `sizes`. A direct call to `image_downsize()` for an attachment that has no image on the media site, such as a PDF without a preview, goes on to the current site and can return an unrelated image with the same ID.

Use these global functions instead:

| Instead of core's | Use |
| --- | --- |
| `wp_get_attachment_url( $attachment_id )` | `nml_get_attachment_url( $attachment_id )` |
| `wp_get_attachment_caption( $attachment_id )` | `nml_get_attachment_caption( $attachment_id )` |
| `get_the_post_thumbnail_caption( $post )` | `nml_get_attachment_caption( get_post_thumbnail_id( $post ) )` |
| `wp_attachment_is_image( $attachment_id )`, `wp_attachment_is( 'image', $attachment_id )` | `nml_attachment_is_image( $attachment_id )` |
| `wp_get_attachment_image( $attachment_id, $size, $icon, $attr )` | `nml_get_attachment_image( $attachment_id, $size, $icon, $attr )` |
| `image_downsize( $attachment_id, $size )` | `nml_image_downsize( $attachment_id, $size )` |
| `has_custom_logo( $blog_id )` | `nml_has_custom_logo( $blog_id )` |
| `update_post_thumbnail_cache()` for posts outside a loop | `nml_prime_post_thumbnail_caches( $posts )`, which loads the featured images of a query or a list of posts in one batch |

For the featured image caption, `get_post_thumbnail_id()` reads the thumbnail ID on the post's site first. Don't call `get_the_post_thumbnail_caption()` inside `nml_with_media_site()`, which looks up the post on the media site.

The other functions have no replacement. Call them inside `nml_with_media_site()`, which runs a callback on the media site:

```php
$metadata = nml_with_media_site(
	static function () use ( $attachment_id ) {
		return wp_get_attachment_metadata( $attachment_id );
	}
);
```

These work without changes: `wp_get_attachment_image_src()`, `wp_get_attachment_image_url()`, `get_the_post_thumbnail()`, `the_post_thumbnail()`, the Post Featured Image block, `get_the_post_thumbnail_url()`, `get_custom_logo()` (also for another site from a media site request), images in post content, excerpts and widgets, and the gallery shortcode.

### Enforcing it in a theme

To catch calls to the core functions in a theme, add PHPCS's built-in `Generic.PHP.ForbiddenFunctions` sniff to the theme's `phpcs.xml.dist`. Each `value` is the replacement PHPCS suggests; `null` means the function has no wrapper and should be called inside `nml_with_media_site()`.

```xml
<rule ref="Generic.PHP.ForbiddenFunctions">
	<properties>
		<property name="forbiddenFunctions" type="array">
			<element key="wp_get_attachment_url" value="nml_get_attachment_url"/>
			<element key="wp_get_attachment_caption" value="nml_get_attachment_caption"/>
			<element key="wp_attachment_is_image" value="nml_attachment_is_image"/>
			<element key="wp_get_attachment_image" value="nml_get_attachment_image"/>
			<element key="image_downsize" value="nml_image_downsize"/>
			<element key="has_custom_logo" value="nml_has_custom_logo"/>
			<element key="wp_get_attachment_metadata" value="null"/>
			<element key="get_attached_file" value="null"/>
			<element key="wp_get_attachment_link" value="null"/>
		</property>
	</properties>
</rule>
```

The sniff can't tell when a call already runs inside `nml_with_media_site()`, so mark those lines with `// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found`.

## Rendering behavior

* Core first fetches the featured image on the post's site. An empty result keeps the image hidden. The final featured-image markup comes from the media-site render, which reads the shared attachment's alt text and responsive sizes. Filters installed only between `begin_fetch_post_thumbnail_html` and `end_fetch_post_thumbnail_html`, and content-site-specific changes made through `wp_get_attachment_image` or `wp_get_attachment_image_attributes`, apply to the first fetch. Themes should use `post_thumbnail_html` to change the final markup on the post's site.
* The replacement preserves `loading`, `fetchpriority`, and `decoding` from the first fetch and skips core's second loading calculation.
* Direct `wp_get_attachment_image_src()` calls for a shared JPEG downsize once on each site. For attachments without an image, such as a PDF without a preview, passing `$icon = true` adds a second media-site downsize during core's icon lookup.
* Featured images load from the media site in one batch at the first featured image in the main loop, custom `WP_Query` loops (including nested loops), Query Loop, and Latest Posts from WordPress 7.1. Running loops on the same site batch together. Each loop checks its results once, including when a query runs again. Built-in REST post collection queries (`WP_REST_Posts_Controller::get_items()`) also batch-prime featured media links in one trip. Use `nml_prime_post_thumbnail_caches()` for custom REST collections, `foreach` over `get_posts()`, and other lists outside a loop.
* Shared content images get their width and height before core calculates loading attributes. The plugin then generates `srcset` and `sizes` on the media site. This also covers excerpts, widgets, REST `content.rendered`, block templates, and template parts that call `wp_filter_content_tags()`. For `core/media-text` and parallax/repeated `core/cover` blocks with `useFeaturedImage`, alt text is read from the media site. For `core/video` blocks referencing a shared attachment, `width`, `height`, and `aspect-ratio` are populated from media-site metadata.
* Sites with legacy local uploads must configure `network-media-library/is_media_site_attachment` to return `false` for those IDs. This keeps a local `wp-image-N` class pointing to the local image when the media site has an attachment with the same ID.
* The content width and height decision filter runs on the content site. For a shared image, the srcset decision filter can run on both sites. The media-site decision governs the generated srcset, and the media-site metadata lookup uses WordPress's object cache.
* A gallery shortcode with explicit attachment IDs renders from the media site unless every listed ID is marked as local. Mixed galleries omit local IDs before rendering on the media site so unrelated colliding attachments are never displayed, and empty shared galleries return an empty string (`''`). Without explicit IDs it uses the local post's attachments.
* A shared gallery shortcode can leave gaps in WordPress's generated gallery instance numbers because it calls the core shortcode renderer a second time.
* The Gallery block's dynamic **Use attached images** mode relies on the local post's attachment parents, so it cannot display shared files as attachments of a content-site post.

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

Upstream's output for these cases was also incorrect (missing alt text and responsive sizes). The table above reflects the baseline measurement prior to short-circuiting `wp_get_attachment_image_src`: when no other callback is registered on `wp_get_attachment_image_src`, the featured-image lookup skips that extra switch (2 switches per featured image instead of 3). For `the_content` and `widget_block_content`, one switch at priority 8 warms media-site caches before `do_blocks` (priority 9, covering Image block lightboxes) and `wp_filter_content_tags` (priority 12); `the_excerpt` and `widget_text_content` warm caches at priority 11 when markup contains at least two distinct shared image IDs. Each shared image can still switch for dimensions and responsive sources. Existing width and height or srcset can skip the corresponding switch.

## Deleting attachments

By default, shared attachments can be trashed or permanently deleted from requests that start on the media site, using the user's normal permissions on that site. From a content site, WordPress can also clean up the uploader's own failed image upload during the sub-size retry request if the attachment is less than ten minutes old and the uploader has delete permission on the content site.

The `network-media-library/allow_delete` filter lets you override the deletion policy from another site. It runs on the media site and receives the current decision, the attachment ID, the user ID, and the originating site ID. Return `true` only for the attachments, users, and sites you intend to allow. WordPress still applies the originating site's deletion capabilities on routes that check them. Direct PHP deletion calls may rely on the filter alone.

Using `__return_true` allows every content-site Editor to delete any shared file. A deletion removes the shared copy for all sites that use it.

For cross-site capability checks (`read_post`, `edit_post`, `delete_post`, and media capabilities), `allow_media_library_access()` returns `[ 'exist' ]` when permitted on the originating site. Because WordPress restores `exist` after running `user_has_cap`, plugins that need to deny access to specific shared attachment IDs should hook `map_meta_cap` at priority `> 10` and return `[ 'do_not_allow' ]` rather than filtering `user_has_cap`.

## Media screen and image sizes

On sites other than the media site, the Media screen shows the shared library in grid mode only. Requests for list mode, or for the bulk, delete, attach and detach actions that `upload.php` would run on the local site, redirect to the grid. Images are uploaded and rendered on the media site, so they use the image sizes set on its Settings → Media screen. The media modal's month filter lists the local site's months; use core's `media_library_months_with_files` filter if you need the media site's.

## Compatibility

The plugin works with built-in WordPress media features: uploading, cropping, inserting media into posts, the site icon and logo (including the `wp-custom-logo` body class), Customizer background and header images, featured images (including PDFs with preview images), galleries, and media management. Legacy standalone **Appearance → Header** and **Appearance → Background** classic upload forms are not supported (use the Customizer or Media Library instead). Legacy core **Image**, **Audio**, and **Gallery** media widgets work when rendered through `dynamic_sidebar()`, `the_widget()`, or the Legacy Widget block; invoking `$widget->widget()` directly bypasses WordPress's `widget_display_callback` filter. It supports the block editor, the classic editor, the REST API and the standard media AJAX endpoints. XML-RPC isn't supported: media calls over XML-RPC run on the site that receives them, so keep XML-RPC disabled (for example `add_filter( 'xmlrpc_enabled', '__return_false' );`).

Explicitly supported plugins:

* [Advanced Custom Fields](https://wordpress.org/plugins/advanced-custom-fields/)
* [Distributor](https://distributorplugin.com/) network connections. See [Distributor](#distributor).
* [Regenerate Thumbnails](https://wordpress.org/plugins/regenerate-thumbnails/)

The plugin also supports the files service on [WordPress VIP](https://wpvip.com/). See [WordPress VIP](#wordpress-vip).

ACF/SCF Image, File and Gallery fields resolve shared media, including the basic file uploader (`uploader => 'basic'`) via `acf/save_post` and database-stored content-site field definitions in media modal validation and Gallery sidebar AJAX (authenticated and unauthenticated `nopriv`). For readable attachments, REST standard uses the configured return format. In REST light, Image and File use their configured formats and Gallery returns IDs. Use the site ownership filter for older attachments stored locally. A gallery with both local and shared attachments keeps the saved IDs when edited and displays an empty control. Gallery sidebar updates and sorting operate on attachments from one site per request. SCF's `format_value_for_jsonld()` methods run outside `acf/format_value` and look up attachments on the current site.

Register Attachment field groups in PHP or Local JSON, or save them on the media site. The media modal loads fields from the media site, so groups saved only in a content site's database are unavailable there.

Reported as compatible upstream: [BuddyPress](https://wordpress.org/plugins/buddypress/), [Extended CPTs](https://github.com/johnbillion/extended-cpts), [Gutenberg](https://wordpress.org/plugins/gutenberg/), [Stream](https://wordpress.org/plugins/stream/), [User Profile Picture](https://wordpress.org/plugins/metronet-profile-picture/).

REST media requests that explicitly query non-default statuses or reassign an attachment's author still require the corresponding permissions on the media site.

When a plugin nests new post inserts on the same content site before `save_post`, it should set the shared featured image after insertion.

### WordPress VIP

VIP's files service doesn't create image files for each size. It adds the sizes to attachment metadata when the metadata is read, and its Image block filter sets an image's width and height from those sizes. The plugin adjusts both:

* VIP caches the sizes by attachment ID for the rest of the request. Core and VIP read a shared image's metadata on the content site before the plugin switches. If the content site has its own attachment with the same ID, the shared image then gets that attachment's sizes, with `srcset` and lightbox URLs to a file that doesn't exist, and a local attachment read after a shared one gets the shared image's sizes. The plugin replaces VIP's `a8c_files_maybe_inject_image_sizes()` with `Network_Media_Library\vip_inject_image_sizes()`, which generates the same sizes with VIP's `ImageSizes` and caches them per site. It generates them again when the file, dimensions or file size in the metadata change, for example after `wp_update_attachment_metadata()` in the same request. On a content site it leaves the local metadata of a shared ID without VIP sizes.
* VIP reads the thumbnail, medium and large size settings once per request (`ImageSizes::$sizes`), on the site that first generates sizes. The plugin reads them for each site, so shared images use the media site's Settings → Media sizes and a content site's own attachments use that site's. Setting `ImageSizes::$sizes` to `null` makes every site read its settings again.
* VIP's Image block filter (`A8C_Files::fix_img_block_sizes()`) runs on the media site when the block's first image has the `wp-image-{ID}` class of a shared image and the block's size isn't `full`. This includes Image blocks in a Gallery block, blocks without an `id` attribute and IDs set by Block Bindings. Thumbnail, medium, large and theme sizes get the shared image's width and height instead of core's full-size dimensions. Legacy local attachments, full-size blocks and requests on the media site are unchanged.
* With Jetpack's image CDN (`WPCOM_VIP_USE_JETPACK_PHOTON`), VIP serves a site's own images from its domain. On a content site with its own domain, a shared image in post content would go through the public Jetpack CDN. The plugin serves it from the media site's domain.

With VIP's file ACL (`VIP_FILES_ACL_ENABLED`) and the `restrict-unpublished-files` setting, a file is restricted while its attachment's parent post isn't published. Uploads from content sites are stored on the media site without a parent (`post_parent` is `0`), so they stay public. A file uploaded on the media site while editing an unpublished post there is restricted on every site until that post is published.

### Distributor

For Distributor's network connections (push and pull between sites on the network), sites that share the media library keep shared IDs instead of copying files:

* The target post gets the source post's shared featured image ID. Updating the source post updates or removes it.
* Shared images in the content keep their IDs, `wp-image-{ID}` classes and URLs with either media handling setting. Distributor doesn't copy them to the target site, including when the source site has its own post or attachment with the same ID.
* Attachments that the source site stores itself (marked local with `network-media-library/is_media_site_attachment`) are copied as usual. The copies are attachments of the target site, so mark them as local there too.
* A shared ID that the target site treats as its own attachment can't be kept. For the featured image, Distributor copies the media site's file instead. For an image in the content, it does so only with **Process the featured image and any attached images**, and then updates the content to the copy's ID and URL. With the default **Process the featured image only**, Distributor leaves the content as it is, so the ID refers to the target site's own attachment.

Connections to sites outside the network (external connections) can't keep shared IDs:

* When a content site sends a post, whether it pushes the post, the other site pulls it or Distributor sends a subscription update, the plugin adds the media site's file for a shared featured image to Distributor's media list. The receiving site copies the file and sets it as the featured image. The shared ID isn't sent in the post meta. If the media site has no attachment with that ID, the receiving post gets no featured image.
* Shared images in the content keep their media site URLs. Distributor lists a shared content image only when the source site has its own post with the same ID; the plugin then describes the media site's file, so the receiving site copies the right image. If the media site has no attachment with that ID, the plugin sends an empty item instead of the local post's title, text, meta or file.
* When a content site receives a post from an external connection, Distributor copies its media to that site's own uploads, not to the media site. Mark those attachments as local with `network-media-library/is_media_site_attachment`, like copies from network connections.

Data registered with `distributor_register_data()` and `'type' => 'media'` uses Distributor's own callbacks, which look the ID up on the source site and copy that file to the target site. If the source site has its own attachment with the same ID, the target gets a copy of that unrelated file. To keep shared IDs over network connections, register the media callbacks yourself:

```php
distributor_register_data( 'hero_image', [
	'location'           => 'post_meta',
	'attributes'         => [ 'meta_key' => 'hero_image_id' ],
	'pre_distribute_cb'  => static function ( $media_id, $source_post_id ) {
		// Without extra data, Distributor keeps the ID on the target site.
		if ( Network_Media_Library\is_media_site_attachment( $media_id ) ) {
			return [];
		}

		return distributor_media_pre_distribute_callback( $media_id, $source_post_id );
	},
	'post_distribute_cb' => 'distributor_media_post_distribute_callback',
] );
```

## Development

Use PHP 7.4 or 8.3 with GD and MySQLi, Composer, curl, unzip, and a MySQL or MariaDB client. Supply a dedicated test database for each checkout. The WordPress test runner resets its test tables. The installer downloads Secure Custom Fields 6.9.10 for the ACF integration tests and Distributor 2.3.2 for the Distributor tests. Those tests report a skip if the plugin is absent. The WordPress VIP tests use stand-ins for VIP's callbacks in `tests/vip/`.

```sh
composer install
bin/install-wp-tests.sh nml_tests root root 127.0.0.1:3306 latest
composer test
composer lint
```

The installer defaults to `.wp-tests/` in the checkout. Set `WP_TESTS_DIR` for both the installer and `composer test` to use another directory. The last argument accepts a specific WordPress release in place of `latest`.

### End-to-end tests

With Node.js 26, install the locked dependencies and Chromium, then run the suite.

```sh
npm ci
npx playwright install chromium
npm run test:e2e
```

Playwright starts a disposable path-based multisite on port 9420 with WordPress 7.0.9, the plugin from the current checkout, Secure Custom Fields, and Classic Editor. Use `npm run test:e2e -- --headed` to watch Chromium or `npx playwright show-report` to inspect the results and failure traces.

## History

Network Media Library Extended is a fork of [Network Media Library](https://github.com/humanmade/network-media-library) by [Human Made](https://humanmade.com/), maintained by Jaydeep Das.

Network Media Library originally started life as a fork of the [Multisite Global Media plugin](https://github.com/bueltge/multisite-global-media) by Frank Bültge and Dominik Schilling at [Inpsyde](https://inpsyde.com/), but has since diverged entirely and retains little of the original functionality. Its initial fork was made as part of a client project at Human Made.

### Breaking changes

* The template functions are now global functions with an `nml_` prefix, named after the core function they replace: `nml_get_attachment_url()`, `nml_get_attachment_caption()`, `nml_attachment_is_image()`, `nml_get_attachment_image()`, `nml_image_downsize()` (was `downsize_image()`), `nml_has_custom_logo()`, `nml_prime_post_thumbnail_caches()` and `nml_with_media_site()`. The `Network_Media_Library\` versions were removed without aliases. Filter and action names, `Network_Media_Library\get_site_id()` and `Network_Media_Library\switch_to_media_site()` are unchanged.

## Alternatives

* [Network Media Library](https://github.com/humanmade/network-media-library)
* [Multisite Global Media](https://github.com/bueltge/multisite-global-media)
* [Network Shared Media](https://wordpress.org/plugins/network-shared-media/)
