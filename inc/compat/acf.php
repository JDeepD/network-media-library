<?php
/**
 * Advanced Custom Fields compatibility.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace Network_Media_Library;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Share the hook utilities between the compatibility classes.

/**
 * Wraps ACF's own type callback at its registered priority.
 *
 * @param string   $type          ACF field type.
 * @param string   $method        ACF hook suffix and native method name.
 * @param callable $wrapper       Receives the native callback followed by the hook arguments.
 * @param int      $accepted_args Number of hook arguments passed to the wrapper.
 */
function wrap_acf_field_callback( string $type, string $method, callable $wrapper, int $accepted_args ) {
	$field_type = acf_get_field_type( $type );
	if ( ! $field_type ) {
		return;
	}

	$hook     = "acf/{$method}/type={$type}";
	$native   = [ $field_type, $method ];
	$priority = has_filter( $hook, $native );

	if ( false === $priority ) {
		return;
	}

	remove_filter( $hook, $native, $priority );
	add_filter(
		$hook,
		static function ( ...$args ) use ( $native, $wrapper ) {
			return $wrapper( $native, ...$args );
		},
		$priority,
		$accepted_args
	);
}

/**
 * Groups consecutive references by their owning site, preserving selection order.
 *
 * @param array $values Attachment IDs.
 * @return array Groups of IDs and the site on which to resolve each group.
 */
function acf_attachment_groups( array $values ): array {
	$current_site = get_current_blog_id();
	$media_site   = get_site_id();
	$groups       = [];
	$previous     = null;

	foreach ( $values as $value ) {
		$site = $current_site;
		if ( $current_site !== $media_site && is_numeric( $value ) && is_media_site_attachment( $value ) ) {
			$site = $media_site;
		}

		if ( $site !== $previous ) {
			$groups[] = [
				'site' => $site,
				'ids'  => [],
			];
			$previous = $site;
		}

		$groups[ count( $groups ) - 1 ]['ids'][] = $value;
	}

	return $groups;
}

/**
 * Runs the native callback without switching if already on the requested site.
 *
 * @param int      $site_id  Site which owns the attachments.
 * @param callable $callback Native ACF callback.
 * @param mixed    ...$args  Native callback arguments.
 * @return mixed The native callback result.
 */
function call_acf_on_site( int $site_id, callable $callback, ...$args ) {
	if ( get_current_blog_id() === $site_id ) {
		return $callback( ...$args );
	}

	return with_blog(
		$site_id,
		static function () use ( $callback, $args ) {
			return $callback( ...$args );
		}
	);
}

/**
 * Keeps ACF's raw IDs on the content site and resolves them when ACF formats or validates them.
 */
class ACF_Value_Filter {

	/**
	 * Registers the wrappers after ACF has registered its built-in field types.
	 */
	public function register() {
		foreach ( [ 'image', 'file', 'gallery', 'relationship', 'post_object' ] as $type ) {
			wrap_acf_field_callback( $type, 'format_value', [ $this, 'format_value' ], 4 );
		}

		foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
			wrap_acf_field_callback( $type, 'validate_value', [ $this, 'validate_value' ], 4 );
			wrap_acf_field_callback( $type, 'validate_rest_value', [ $this, 'validate_value' ], 3 );
		}

		add_filter( 'acf/connect_attachment_to_post', [ $this, 'can_connect_attachment' ], 10, 2 );

		if ( function_exists( 'acf_rest_reference_is_exposable' ) ) {
			add_filter( 'acf/rest/expose_reference_target', [ $this, 'can_expose_attachment' ], 0, 3 );
		}
	}

	/**
	 * Formats the value with the native callback, including on admin and REST requests.
	 *
	 * @param callable   $format      ACF's native formatter.
	 * @param mixed      $value       Raw field value.
	 * @param int|string $post_id     ACF's post or block ID.
	 * @param array      $field       Field definition.
	 * @param bool       $escape_html Whether ACF requested HTML-safe output.
	 * @return mixed Formatted field value.
	 */
	public function format_value( callable $format, $value, $post_id, array $field, bool $escape_html = false ) {
		if ( empty( $value ) || get_site_id() === get_current_blog_id() ) {
			return $format( $value, $post_id, $field, $escape_html );
		}

		if ( ! $this->targets_attachments( $field ) ) {
			return $format( $value, $post_id, $field, $escape_html );
		}

		$single_media = in_array( $field['type'], [ 'image', 'file' ], true );
		if ( $single_media && ( ! is_numeric( $value ) || 'id' === strtolower( $field['return_format'] ) ) ) {
			return $format( $value, $post_id, $field, $escape_html );
		}

		if ( ! is_array( $value ) ) {
			return with_attachment_site(
				is_numeric( $value ) ? (int) $value : 0,
				static function () use ( $format, $value, $post_id, $field, $escape_html ) {
					return $format( $value, $post_id, $field, $escape_html );
				}
			);
		}

		if ( 'gallery' === $field['type'] || 'object' === $field['return_format'] ) {
			// ACF's native post query returns each attachment only once.
			$value = array_unique( $value, SORT_REGULAR );
		}

		$groups = acf_attachment_groups( $value );
		$single = 'post_object' === $field['type'] && empty( $field['multiple'] );
		$result = [];

		foreach ( $groups as $group ) {
			$items = call_acf_on_site( $group['site'], $format, $group['ids'], $post_id, $field, $escape_html );

			if ( 1 === count( $groups ) || ( $single && $items ) ) {
				return $items;
			}

			if ( $items ) {
				$result = array_merge( $result, $items );
			}
		}

		if ( ! $result && ( 'gallery' === $field['type'] || $single ) ) {
			return false;
		}

		return $result;
	}

	/**
	 * Validates editor and REST submissions on the sites that own the attachments.
	 *
	 * @param callable              $validate Native ACF validator.
	 * @param bool|string|\WP_Error $valid    Validation result so far.
	 * @param mixed                 $value    Submitted value.
	 * @param array                 $field    Field definition.
	 * @param mixed                 ...$args  Input name for form validation.
	 * @return bool|string|\WP_Error Validation result.
	 */
	public function validate_value( callable $validate, $valid, $value, array $field, ...$args ) {
		if ( true !== $valid || empty( $value ) || get_site_id() === get_current_blog_id() ) {
			return $validate( $valid, $value, $field, ...$args );
		}

		if ( 'gallery' === $field['type'] && is_array( $value ) ) {
			$groups = acf_attachment_groups( $value );

			if ( $args && count( $groups ) > 1 ) {
				// The form minimum applies to the whole selection. Let ACF report its usual error.
				if ( count( $value ) < $field['min'] ) {
					return $validate( $valid, [], $field, ...$args );
				}
				$field['min'] = 0;
			}

			foreach ( $groups as $group ) {
				$valid = call_acf_on_site( $group['site'], $validate, $valid, $group['ids'], $field, ...$args );
				if ( true !== $valid ) {
					break;
				}
			}
			return $valid;
		}

		return with_attachment_site(
			is_numeric( $value ) ? (int) $value : 0,
			static function () use ( $validate, $valid, $value, $field, $args ) {
				return $validate( $valid, $value, $field, ...$args );
			}
		);
	}

	/**
	 * Repeats ACF's standard REST visibility check against the real target.
	 *
	 * @param bool  $exposable Whether ACF can expose the target.
	 * @param int   $id        Reference target ID.
	 * @param array $field     Field definition.
	 * @return bool Whether to expose expanded attachment data.
	 */
	public function can_expose_attachment( $exposable, $id, array $field ): bool {
		if ( get_site_id() === get_current_blog_id() || ! $this->targets_attachments( $field ) || ! is_media_site_attachment( $id ) ) {
			return $exposable;
		}

		// This calls the same filter on the media site and returns through the guard above.
		return (bool) call_acf_on_site( get_site_id(), 'acf_rest_reference_is_exposable', $id, $field );
	}

	/**
	 * Checks whether an ACF field exclusively references attachments.
	 *
	 * @param array $field Field definition.
	 * @return bool Whether all references can be routed with the ownership filter.
	 */
	private function targets_attachments( array $field ): bool {
		if ( in_array( $field['type'], [ 'image', 'file', 'gallery' ], true ) ) {
			return true;
		}

		return in_array( $field['type'], [ 'relationship', 'post_object' ], true )
			&& [ 'attachment' ] === array_values( (array) ( $field['post_type'] ?? [] ) );
	}

	/**
	 * Lets ACF set post_parent only when the post and attachment live on the same site.
	 *
	 * @param bool $connect       Whether ACF should set the parent.
	 * @param int  $attachment_id ID of the selected attachment.
	 * @return bool Whether ACF should set the parent.
	 */
	public function can_connect_attachment( $connect, $attachment_id ): bool {
		return $connect && ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $attachment_id ) );
	}
}

add_action( 'acf/init', [ new ACF_Value_Filter(), 'register' ], 0 );

/**
 * Renders ACF's native field controls with their saved selections.
 */
class ACF_Field_Rendering {

	/**
	 * Registers the render wrappers once ACF has loaded the field types.
	 */
	public function register() {
		foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
			wrap_acf_field_callback( $type, 'render_field', [ $this, 'render_field' ], 1 );
		}
	}

	/**
	 * Only the native control's attachment lookups run on the media site.
	 *
	 * @param callable $render ACF's native renderer.
	 * @param array    $field  Prepared field definition carrying its raw value.
	 */
	public function render_field( callable $render, array $field ) {
		if ( empty( $field['value'] ) || get_site_id() === get_current_blog_id() ) {
			$render( $field );
			return;
		}

		$values = (array) $field['value'];
		if ( 'gallery' === $field['type'] ) {
			$values = array_unique( $values, SORT_REGULAR );
		}
		$groups = acf_attachment_groups( $values );

		// Media settings and scripts must come from the editor's site.
		$uploader = 'file' === $field['type'] ? ( $field['uploader'] ?? acf_get_setting( 'uploader' ) ) : acf_get_setting( 'uploader' );
		if ( 'gallery' === $field['type'] || 'wp' === $uploader ) {
			acf_enqueue_uploader();
		}

		if ( 'gallery' === $field['type'] && count( $groups ) > 1 ) {
			$this->render_mixed_gallery( $render, $field, $groups );
			return;
		}

		call_acf_on_site( $groups[0]['site'], $render, $field );
	}

	/**
	 * Combines the native gallery items into one control in selection order.
	 *
	 * ACF loads all previews for a control on the same site. Use its renderer
	 * for each group and retain a single copy of the control and toolbar.
	 *
	 * @param callable $render ACF's native gallery renderer.
	 * @param array    $field  Prepared Gallery field.
	 * @param array    $groups Ordered groups of attachment IDs and their sites.
	 */
	private function render_mixed_gallery( callable $render, array $field, array $groups ) {
		$before = '';
		$items  = '';
		$after  = '';

		foreach ( $groups as $group ) {
			$group_field          = $field;
			$group_field['value'] = $group['ids'];

			ob_start();
			try {
				call_acf_on_site( $group['site'], $render, $group_field );
			} finally {
				$markup = ob_get_clean();
			}

			if ( ! preg_match( '~(.*?<div class="acf-gallery-attachments">)(.*?)(</div>\s*<div class="acf-gallery-toolbar">.*)~s', $markup, $parts ) ) {
				// Preserve the saved IDs if a future ACF release changes its markup.
				$empty_field          = $field;
				$empty_field['value'] = [];
				$render( $empty_field );
				foreach ( $field['value'] as $id ) {
					acf_hidden_input(
						[
							'name'  => $field['name'] . '[]',
							'value' => $id,
						]
					);
				}
				return;
			}

			if ( '' === $before ) {
				$before = $parts[1];
				$after  = $parts[3];
			}
			$items .= $parts[2];
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The native ACF renderer escaped this HTML.
		echo $before . $items . $after;
	}
}

add_action( 'acf/init', [ new ACF_Field_Rendering(), 'register' ], 0 );
