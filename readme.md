# Network Media Library Extended

<a href="https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/JDeepD/network-media-library-extended/master/.wordpress-org/blueprints/blueprint.json"><img src="https://raw.githubusercontent.com/WordPress/action-wp-playground-pr-preview/refs/heads/main/assets/playground-preview-button.svg" alt="Try it in WordPress Playground" width="220"></a>

The demo is a multisite network with a Media Library site (ID 2), a News site, and two sample images; it opens on the News site's Media screen.

Network Media Library Extended is a fork of [Network Media Library](https://github.com/humanmade/network-media-library) by [Human Made](https://humanmade.com/). It is a WordPress Multisite plugin that gives every site on the network one shared media library.

All media is stored on one central site, the media site. Other sites upload to it and use its attachments directly. Nothing is copied or synchronised, so each file exists once.

Details on rendering, template functions, performance and compatibility are in [doc.md](doc.md).

## Requirements

* PHP 7.4 or later
* WordPress 7.0 or later, Multisite

## Installation

Install it with Composer from this repository:

    composer config repositories.network-media-library-extended vcs https://github.com/JDeepD/network-media-library-extended
    composer require jdeepd/network-media-library-extended

Without Composer, copy the plugin folder into `wp-content/plugins` and network-activate it. To load it as a mu-plugin instead, put the folder in `wp-content/mu-plugins` and require `network-media-library.php` from a loader file there. It can't be activated on a single site.

## Configuration

Site ID `2` is the media site by default. Set your own:

```php
add_filter( 'network-media-library/site_id', function () {
	return 123;
} );
```

If some sites still have media uploaded to them before the plugin was installed, tell the plugin which attachment IDs are local. Otherwise every attachment ID is treated as a media-site attachment:

```php
add_filter( 'network-media-library/is_media_site_attachment', function ( $is_media, $attachment_id, $site_id ) {
	return $attachment_id >= 100000; // Media-site attachment IDs start at 100000 on this network.
}, 10, 3 );
```

Other filters (`network-media-library/allow_delete`, `network-media-library/ajax_actions`, `network-media-library/rest_routes`) are described in [doc.md](doc.md).

## Usage

Use the media library as usual on any site. Uploads go to the media site, and the media modal, the Media screen, featured images and images in posts all use its attachments.

* Change core image sizes (Settings → Media) on the media site. Other sites use its values.
* Shared attachments can be deleted only from the media site, unless `network-media-library/allow_delete` allows it.
* In theme code, use the plugin's template functions where core functions read attachments from the current site. See [doc.md](doc.md#template-functions).

## Development

```sh
composer install
bin/install-wp-tests.sh nml_tests root root 127.0.0.1:3306 latest
composer test
composer lint
```

Use a dedicated test database for each checkout; the test runner resets its tables.

## License and credits

MIT. See [LICENSE](LICENSE).

This plugin is a fork of [Network Media Library](https://github.com/humanmade/network-media-library) by Human Made, which itself started as a fork of [Multisite Global Media](https://github.com/bueltge/multisite-global-media) by Frank Bültge and Dominik Schilling.
