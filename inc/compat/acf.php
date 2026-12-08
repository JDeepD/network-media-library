<?php
/**
 * Advanced Custom Fields compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

defined( 'ABSPATH' ) || exit;

/**
 * A class which encapsulates the filtering of ACF field values.
 */
class ACF_Value_Filter {

	/**
	 * Stores the value of the field.
	 *
	 * @var mixed Field value.
	 */
	protected $value = [];

	/**
	 * Sets up the necessary action and filter callbacks.
	 */
	public function __construct() {
		$field_types = [
			'image',
			'file',
		];

		foreach ( $field_types as $type ) {
			add_filter( "acf/load_value/type={$type}", [ $this, 'filter_acf_attachment_load_value' ], 0, 3 );
			add_filter( "acf/format_value/type={$type}", [ $this, 'filter_acf_attachment_format_value' ], 9999, 3 );
		}
	}

	/**
	 * Fiters the return value when using field retrieval functions in Advanced Custom Fields.
	 *
	 * @param mixed      $value   The field value.
	 * @param int|string $post_id The post ID for this value.
	 * @param array      $field   The field array.
	 * @return mixed The updated value.
	 */
	public function filter_acf_attachment_load_value( $value, $post_id, array $field ) {
		$image = $value;

		if ( ! is_media_site() && ! is_admin() ) {
			$image = with_media_site(
				static function () use ( $value, $field ) {
					switch ( $field['return_format'] ) {
						case 'url':
							return wp_get_attachment_url( $value );
						case 'array':
							return acf_get_attachment( $value );
					}

					return $value;
				}
			);
		}

		$this->value[ $field['name'] ] = $image;

		return $image;
	}

	/**
	 * Fiters the optionally formatted value when using field retrieval functions in Advanced Custom Fields.
	 *
	 * @param mixed      $value   The field value.
	 * @param int|string $post_id The post ID for this value.
	 * @param array      $field   The field array.
	 * @return mixed The updated value.
	 */
	public function filter_acf_attachment_format_value( $value, $post_id, array $field ) {
		return $this->value[ $field['name'] ];
	}
}

new ACF_Value_Filter();

/**
 * A class which encapsulates the rendering of ACF field controls.
 */
class ACF_Field_Rendering {

	/**
	 * Stored the site switching state between instances of fields.
	 *
	 * @var bool Whether the previous field triggered a switch to the central media site.
	 */
	protected $switched = false;

	/**
	 * Sets up the necessary action and filter callbacks.
	 */
	public function __construct() {
		add_action( 'acf/render_field', [ $this, 'maybe_restore_current_blog' ], -999 );
		add_action( 'acf/render_field/type=file', [ $this, 'maybe_switch_to_media_site' ], 0 );
	}

	/**
	 * Switches to the central media site.
	 */
	public function maybe_switch_to_media_site() {
		$this->switched = true;

		switch_to_media_site();
	}

	/**
	 * Switches back to the current site if the previous field triggered a switch to the central media site.
	 */
	public function maybe_restore_current_blog() {
		if ( ! empty( $this->switched ) ) {
			restore_current_blog();
		}

		$this->switched = false;
	}
}

new ACF_Field_Rendering();
