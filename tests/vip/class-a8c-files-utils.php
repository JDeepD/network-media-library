<?php
/**
 * Stand-in for VIP's image CDN domain filter.
 *
 * @package network-media-library
 */

/**
 * The image CDN domain filter from VIP's `A8C_Files_Utils`.
 */
class A8C_Files_Utils {

	/**
	 * Serves the current site's images from its own domain and other images from the image CDN.
	 *
	 * @param string $photon_url Image CDN domain.
	 * @param string $image_url  Image URL.
	 * @return string Image CDN domain.
	 */
	public static function filter_photon_domain( $photon_url, $image_url ) {
		$image_host = wp_parse_url( $image_url, PHP_URL_HOST );

		foreach ( [ home_url(), site_url() ] as $url ) {
			if ( wp_parse_url( $url, PHP_URL_HOST ) === $image_host ) {
				return $url;
			}
		}

		return $photon_url;
	}
}
