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
	 * Serves the current site's images and VIP convenience domain images from their own domain, and other images from
	 * the image CDN.
	 *
	 * @param string $photon_url Image CDN domain.
	 * @param string $image_url  Image URL.
	 * @return string Image CDN domain.
	 */
	public static function filter_photon_domain( $photon_url, $image_url ) {
		$home_url = home_url();
		$site_url = site_url();

		$image_url_parsed = wp_parse_url( $image_url );
		$home_url_parsed  = wp_parse_url( $home_url );
		$site_url_parsed  = wp_parse_url( $site_url );

		if ( $image_url_parsed['host'] === $home_url_parsed['host'] ) {
			return $home_url;
		}

		if ( $image_url_parsed['host'] === $site_url_parsed['host'] ) {
			return $site_url;
		}

		if ( is_vip_convenience_domain( $image_url_parsed['host'] ?? '' ) ) {
			return $image_url_parsed['scheme'] . '://' . $image_url_parsed['host'];
		}

		return $photon_url;
	}
}
