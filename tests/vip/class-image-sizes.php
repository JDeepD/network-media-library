<?php
/**
 * Stand-in for VIP's image size generator.
 *
 * @package network-media-library
 */

namespace Automattic\VIP\Files;

/**
 * Generates intermediate sizes the way the VIP files service names them.
 *
 * Like VIP's class, it reads the size settings once per request from the site that first uses it.
 */
class ImageSizes {

	/**
	 * Intermediate size settings.
	 *
	 * @var array|null
	 */
	public static $sizes = null;

	/**
	 * Attachment metadata.
	 *
	 * @var array
	 */
	public $data;

	/**
	 * Attachment ID.
	 *
	 * @var int
	 */
	public $attachment_id;

	/**
	 * Reads the size settings.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $data          Attachment metadata.
	 */
	public function __construct( $attachment_id, $data ) {
		$this->attachment_id = $attachment_id;
		$this->data          = $data;

		if ( null !== static::$sizes ) {
			return;
		}

		static::$sizes = [];
		foreach ( get_intermediate_image_sizes() as $size ) {
			static::$sizes[ $size ] = [
				'width'  => (int) get_option( "{$size}_size_w" ),
				'height' => (int) get_option( "{$size}_size_h" ),
				'crop'   => (bool) get_option( "{$size}_crop" ),
			];
		}
	}

	/**
	 * Returns the sizes for the attachment metadata.
	 *
	 * @return array[] Sizes keyed by name.
	 */
	public function generate_sizes_meta() {
		$sizes = apply_filters( 'intermediate_image_sizes_advanced', static::$sizes, $this->data, $this->attachment_id );
		$meta  = [];

		foreach ( $sizes as $name => $size ) {
			$dimensions = image_resize_dimensions( $this->data['width'], $this->data['height'], $size['width'], $size['height'], $size['crop'] );
			if ( ! $dimensions ) {
				continue;
			}

			$meta[ $name ] = [
				'file'      => add_query_arg( 'resize', $dimensions[4] . ',' . $dimensions[5], wp_basename( $this->data['file'] ) ),
				'width'     => $dimensions[4],
				'height'    => $dimensions[5],
				'mime-type' => get_post_mime_type( $this->attachment_id ),
				'filesize'  => 0,
			];
		}

		return $meta;
	}
}
