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
		$this->generate_sizes();
	}

	/**
	 * Reads theme sizes and the size settings of the current site, like VIP copies from `wp_generate_attachment_metadata()`.
	 *
	 * @return array[] Size settings keyed by name.
	 */
	protected function generate_sizes() {
		if ( null !== static::$sizes ) {
			return static::$sizes;
		}

		$additional_sizes = wp_get_additional_image_sizes();
		$sizes            = [];

		foreach ( get_intermediate_image_sizes() as $size ) {
			$sizes[ $size ] = [
				'width'  => isset( $additional_sizes[ $size ]['width'] ) ? intval( $additional_sizes[ $size ]['width'] ) : get_option( "{$size}_size_w" ),
				'height' => isset( $additional_sizes[ $size ]['height'] ) ? intval( $additional_sizes[ $size ]['height'] ) : get_option( "{$size}_size_h" ),
				'crop'   => isset( $additional_sizes[ $size ]['crop'] ) ? $additional_sizes[ $size ]['crop'] : get_option( "{$size}_crop" ),
			];
		}

		static::$sizes = $sizes;

		return $sizes;
	}

	/**
	 * Returns the sizes for the attachment metadata.
	 *
	 * @return array[] Sizes keyed by name.
	 */
	public function generate_sizes_meta() {
		$sizes = (array) apply_filters( 'intermediate_image_sizes_advanced', static::$sizes, $this->data, $this->attachment_id );
		$meta  = [];

		foreach ( $sizes as $name => $size ) {
			$dimensions = image_resize_dimensions( $this->data['width'], $this->data['height'], (int) $size['width'], (int) $size['height'], (bool) $size['crop'] );
			if ( ! $dimensions ) {
				continue;
			}

			$meta[ $name ] = [
				'file'      => add_query_arg( 'resize', $dimensions[4] . ',' . $dimensions[5], wp_basename( $this->data['file'] ) ),
				'width'     => $dimensions[4],
				'height'    => $dimensions[5],
				'mime-type' => get_post_mime_type( $this->attachment_id ),
				'filesize'  => $this->data['filesize'] ?? 0,
			];
		}

		return $meta;
	}
}
