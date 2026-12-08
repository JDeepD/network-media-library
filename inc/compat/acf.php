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
 * Replaces ACF's own callback for a field type at its registered priority.
 *
 * @param string   $type          ACF field type.
 * @param string   $method        Hook suffix and native method name.
 * @param callable $wrapper       Receives the native callback followed by the hook arguments.
 * @param int      $accepted_args Number of hook arguments.
 */
function wrap_acf_field_callback( string $type, string $method, callable $wrapper, int $accepted_args ) {
	$hook     = "acf/{$method}/type={$type}";
	$native   = [ acf_get_field_type( $type ), $method ];
	$priority = $native[0] ? has_filter( $hook, $native ) : false;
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
 * Groups consecutive attachment IDs by site, preserving selection order.
 *
 * @param array $ids Attachment IDs.
 * @return array[] Groups of IDs and their owning site.
 */
function acf_attachment_groups( array $ids ): array {
	$current_site = get_current_blog_id();
	$media_site   = get_site_id();
	$groups       = [];

	foreach ( $ids as $id ) {
		$site = is_numeric( $id ) && is_media_site_attachment( $id ) ? $media_site : $current_site;
		if ( ! $groups || end( $groups )['site'] !== $site ) {
			$groups[] = [
				'site' => $site,
				'ids'  => [],
			];
		}
		$groups[ count( $groups ) - 1 ]['ids'][] = $id;
	}

	return $groups;
}

/**
 * Formats Image, File and Gallery values on the sites that own the attachments.
 *
 * @param callable   $format      ACF's formatter.
 * @param mixed      $value       Raw value.
 * @param int|string $post_id     ACF post or block ID.
 * @param array      $field       Field definition.
 * @param bool       $escape_html Whether to escape.
 * @return mixed Formatted value.
 */
function acf_format_value_on_owner( callable $format, $value, $post_id, array $field, $escape_html = false ) {
	$gallery = 'gallery' === $field['type'];
	if ( empty( $value ) || get_site_id() === get_current_blog_id() || ( ! $gallery && ( ! is_numeric( $value ) || 'id' === strtolower( $field['return_format'] ) ) ) ) {
		return $format( $value, $post_id, $field, $escape_html );
	}

	if ( ! is_array( $value ) ) {
		return with_attachment_site( is_numeric( $value ) ? (int) $value : 0, static function () use ( $format, $value, $post_id, $field, $escape_html ) {
			return $format( $value, $post_id, $field, $escape_html );
		} );
	}

	$items = [];
	foreach ( acf_attachment_groups( array_unique( $value, SORT_REGULAR ) ) as $group ) {
		$batch = with_blog( $group['site'], static function () use ( $format, $group, $post_id, $field, $escape_html ) {
			return $format( $group['ids'], $post_id, $field, $escape_html );
		} );
		if ( $batch ) {
			array_push( $items, ...$batch );
		}
	}
	return $items ? $items : false;
}

/**
 * Formats Image and File values for ACF's default REST format on the media site.
 *
 * @param mixed      $formatted Value formatted on the current site.
 * @param int|string $post_id   ACF post ID.
 * @param array      $field     Field definition.
 * @param mixed      $raw       Raw value.
 * @param string     $format    REST format.
 * @return mixed Formatted value.
 */
function acf_format_light_rest_value( $formatted, $post_id, array $field, $raw, $format ) {
	if ( 'standard' === $format || ! is_numeric( $raw ) || get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $raw ) ) {
		return $formatted;
	}

	return with_media_site( static function () use ( $raw, $post_id, $field ) {
		$value = acf_get_field_type( $field['type'] )->format_value_for_rest( $raw, $post_id, $field );
		// Apply SCF's reference check before exposing expanded shared media.
		return function_exists( 'acf_rest_reduce_reference' ) ? acf_rest_reduce_reference( $value, $raw, $field ) : $value;
	} );
}

/**
 * Validates editor and REST submissions on the sites that own the attachments.
 *
 * @param callable $validate ACF's validator.
 * @param mixed    $valid    Validation result so far.
 * @param mixed    $value    Submitted value.
 * @param array    $field    Field definition.
 * @param mixed    ...$args  Input name for form validation.
 * @return mixed Validation result.
 */
function acf_validate_value_on_owner( callable $validate, $valid, $value, array $field, ...$args ) {
	if ( true !== $valid || empty( $value ) || get_site_id() === get_current_blog_id() ) {
		return $validate( $valid, $value, $field, ...$args );
	}

	if ( 'gallery' !== $field['type'] || ! is_array( $value ) ) {
		return with_attachment_site( is_numeric( $value ) ? (int) $value : 0, static function () use ( $validate, $valid, $value, $field, $args ) {
			return $validate( $valid, $value, $field, ...$args );
		} );
	}

	$groups = acf_attachment_groups( $value );
	if ( $args && count( $groups ) > 1 ) {
		// The form minimum applies to the full selection.
		if ( count( $value ) < $field['min'] ) {
			return $validate( $valid, [], $field, ...$args );
		}
		$field['min'] = 0;
	}

	foreach ( $groups as $group ) {
		$valid = with_blog( $group['site'], static function () use ( $validate, $valid, $group, $field, $args ) {
			return $validate( $valid, $group['ids'], $field, ...$args );
		} );
		if ( true !== $valid ) {
			break;
		}
	}

	return $valid;
}

/**
 * Checks REST visibility against the attachment on the media site.
 *
 * @param bool  $exposable Whether ACF can expose the target.
 * @param int   $id        Target ID.
 * @param array $field     Field definition.
 * @return bool Whether to expose the target.
 */
function acf_can_expose_attachment( $exposable, $id, array $field ): bool {
	if ( get_site_id() === get_current_blog_id() || ! in_array( $field['type'], [ 'image', 'file', 'gallery' ], true ) || ! is_media_site_attachment( $id ) ) {
		return $exposable;
	}

	// The filter runs again on the media site, where it returns early.
	return with_media_site( static function () use ( $id, $field ) {
		return acf_rest_reference_is_exposable( $id, $field );
	} );
}

/**
 * Renders the native control with its attachment lookups on the owning site.
 *
 * @param callable $render ACF's renderer.
 * @param array    $field  Field with its raw value.
 */
function acf_render_field_on_owner( callable $render, array $field ) {
	if ( empty( $field['value'] ) || get_site_id() === get_current_blog_id() ) {
		$render( $field );
		return;
	}

	// Load media settings for the editor's site before switching.
	acf_enqueue_uploader();

	$groups = acf_attachment_groups( array_unique( (array) $field['value'], SORT_REGULAR ) );
	if ( 1 === count( $groups ) ) {
		with_blog( $groups[0]['site'], static function () use ( $render, $field ) {
			$render( $field );
		} );
		return;
	}

	// Preserve the selection in a gallery that mixes local and shared attachments.
	$render( [ 'value' => [] ] + $field );
	foreach ( $field['value'] as $id ) {
		acf_hidden_input( [
			'name'  => $field['name'] . '[]',
			'value' => $id,
		] );
	}
}

/**
 * Routes verified Gallery requests to the attachment owner before ACF reads or writes.
 */
function acf_switch_gallery_ajax() {
	if ( get_site_id() === get_current_blog_id() ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- ACF verified the field and nonce before firing this action.
	if ( doing_action( 'wp_ajax_acf/fields/gallery/get_attachment' ) ) {
		$ids = [ (int) acf_request_arg( 'id', 0 ) ];
	} elseif ( doing_action( 'wp_ajax_acf/fields/gallery/update_attachment' ) ) {
		$ids = array_map( 'intval', array_keys( (array) wp_unslash( $_POST['attachments'] ?? [] ) ) );
	} elseif ( doing_action( 'wp_ajax_acf/fields/gallery/get_sort_order' ) ) {
		$ids = array_map( 'absint', (array) ( $_POST['ids'] ?? [] ) );
	} else {
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification
	$shared = array_filter( $ids, __NAMESPACE__ . '\is_media_site_attachment' );
	if ( $shared ) {
		if ( count( $shared ) !== count( $ids ) ) {
			wp_send_json_error();
		}
		// Like the core media AJAX handlers, ACF terminates the request.
		switch_to_media_site();
	}
}

add_action( 'acf/init', static function () {
	foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
		wrap_acf_field_callback( $type, 'format_value', __NAMESPACE__ . '\acf_format_value_on_owner', 4 );
		wrap_acf_field_callback( $type, 'validate_value', __NAMESPACE__ . '\acf_validate_value_on_owner', 4 );
		wrap_acf_field_callback( $type, 'validate_rest_value', __NAMESPACE__ . '\acf_validate_value_on_owner', 3 );
		wrap_acf_field_callback( $type, 'render_field', __NAMESPACE__ . '\acf_render_field_on_owner', 1 );
	}

	add_filter( 'acf/rest/format_value_for_rest/type=image', __NAMESPACE__ . '\acf_format_light_rest_value', 10, 5 );
	add_filter( 'acf/rest/format_value_for_rest/type=file', __NAMESPACE__ . '\acf_format_light_rest_value', 10, 5 );
	add_filter( 'acf/rest/expose_reference_target', __NAMESPACE__ . '\acf_can_expose_attachment', 0, 3 );
	add_action( 'acf/verify_ajax', __NAMESPACE__ . '\acf_switch_gallery_ajax' );
	add_filter( 'acf/connect_attachment_to_post', static function ( $connect, $attachment_id ) {
		return $connect && ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $attachment_id ) );
	}, 10, 2 );
}, 0 );
