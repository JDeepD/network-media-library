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
		return with_restricted_cross_site_parent_read( static function () use ( $raw, $post_id, $field ) {
			$value = acf_get_field_type( $field['type'] )->format_value_for_rest( $raw, $post_id, $field );
			// Apply SCF's reference check before exposing expanded shared media.
			return function_exists( 'acf_rest_reduce_reference' ) ? acf_rest_reduce_reference( $value, $raw, $field ) : $value;
		} );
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
		return with_restricted_cross_site_parent_read( static function () use ( $id, $field ) {
			return acf_rest_reference_is_exposable( $id, $field );
		} );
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

	// Load media settings for the editor's site before switching when using the WP media modal.
	if ( 'wp' === acf_get_setting( 'uploader' ) && ( empty( $field['uploader'] ) || 'wp' === $field['uploader'] ) ) {
		acf_enqueue_uploader();
	}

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
 * Loads DB-stored or local ACF field definitions on the current site before switching to the media site.
 *
 * @param string[] $keys Field keys to preload.
 * @return array<string, array> Resolved field arrays keyed by field key.
 */
function acf_preload_fields_on_current_site( array $keys ): array {
	$fields = [];
	foreach ( array_unique( $keys ) as $key ) {
		if ( '' === $key ) {
			continue;
		}
		$field = acf_get_field( $key );
		if ( is_array( $field ) ) {
			$fields[ $key ] = $field;
		}
	}

	return $fields;
}

/**
 * Temporarily seeds preloaded content-site fields into the active media-site ACF field store.
 *
 * Caller must already be switched to the media site so `acf_switch_stores()` has selected its store.
 * Invoke the returned cleanup callback before `acf_switch_stores()` swaps away from the media site.
 *
 * @param array<string, array> $fields Field definitions keyed by field key.
 * @return callable Cleanup callback restoring the previous media-site store entries.
 */
function acf_seed_media_site_fields( array $fields ): callable {
	if ( ! $fields || ! function_exists( 'acf_get_store' ) ) {
		return static function (): void {};
	}

	$store = acf_get_store( 'fields' );
	if ( ! $store ) {
		return static function (): void {};
	}

	$existing_data = $store->get_data();
	$previous      = [];
	foreach ( $fields as $key => $field ) {
		if ( array_key_exists( $key, $existing_data ) ) {
			$previous[ $key ] = [ true, $existing_data[ $key ] ];
		} else {
			$previous[ $key ] = [ false, null ];
		}
		$store->set( $key, $field );
	}

	return static function () use ( $store, $previous ): void {
		foreach ( $previous as $key => $entry ) {
			if ( $entry[0] ) {
				$store->set( $key, $entry[1] );
			} else {
				$store->remove( $key );
			}
		}
	};
}

/**
 * Recursively extracts leaf field keys from a basic uploader `$_FILES['acf']['name']` tree.
 *
 * @param mixed $names Nested filename map or scalar filename.
 * @return string[] Unique leaf field keys.
 */
function acf_collect_uploaded_field_keys( $names ): array {
	if ( ! is_array( $names ) ) {
		return [];
	}

	$keys = [];
	foreach ( $names as $key => $value ) {
		if ( is_array( $value ) ) {
			array_push( $keys, ...acf_collect_uploaded_field_keys( $value ) );
		} elseif ( is_string( $key ) && '' !== $key ) {
			$keys[] = sanitize_text_field( $key );
		}
	}

	return array_values( array_unique( $keys ) );
}

/**
 * Reads the active ACF uploader field key for media modal queries and uploads.
 *
 * @return string Sanitized field key, or empty string if absent.
 */
function acf_get_uploader_field_key(): string {
	// phpcs:disable WordPress.Security.NonceVerification -- Field key is used only to preload validation metadata.
	$candidates = [
		is_array( $_POST['query'] ?? null ) ? ( $_POST['query']['_acfuploader'] ?? null ) : null,
		$_POST['_acfuploader'] ?? null,
		is_array( $_REQUEST['query'] ?? null ) ? ( $_REQUEST['query']['_acfuploader'] ?? null ) : null,
		$_REQUEST['_acfuploader'] ?? null,
	];
	// phpcs:enable WordPress.Security.NonceVerification

	foreach ( $candidates as $candidate ) {
		if ( is_string( $candidate ) && '' !== $candidate ) {
			return sanitize_text_field( wp_unslash( $candidate ) );
		}
	}

	return '';
}

/**
 * Stores or pops preloaded uploader fields between the pre-switch capture and post-switch seed hooks.
 *
 * @param array<string, array>|null $fields Fields to store, or null to consume and clear pending fields.
 * @return array<string, array> Pending fields when consuming, or empty array when storing.
 */
function acf_pending_uploader_fields( ?array $fields = null ): array {
	static $pending = [];

	if ( null !== $fields ) {
		$pending = $fields;
		return [];
	}

	$taken   = $pending;
	$pending = [];

	return $taken;
}

/**
 * Captures the content-site `_acfuploader` field definition before AJAX/async-upload switches to the media site.
 */
function acf_capture_uploader_field() {
	if ( get_site_id() === get_current_blog_id() ) {
		acf_pending_uploader_fields( [] );
		return;
	}

	$field_key = acf_get_uploader_field_key();
	acf_pending_uploader_fields( '' !== $field_key ? acf_preload_fields_on_current_site( [ $field_key ] ) : [] );
}

/**
 * Seeds the previously captured content-site `_acfuploader` field into the media-site ACF store until restore.
 */
function acf_seed_uploader_field() {
	$fields = acf_pending_uploader_fields( null );
	if ( ! $fields || ! get_cross_site_media_origin() ) {
		return;
	}

	$depth          = count( $GLOBALS['_wp_switched_stack'] ?? [] );
	$restore_fields = acf_seed_media_site_fields( $fields );
	$on_switch      = null;
	$on_switch      = static function ( $new_blog_id, $prev_blog_id, $context = '' ) use ( $depth, $restore_fields, &$on_switch ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve switch_blog signature.
		if ( 'restore' === $context && count( $GLOBALS['_wp_switched_stack'] ?? [] ) < $depth ) {
			remove_action( 'switch_blog', $on_switch, 9 );
			$restore_fields();
		}
	};

	// Run at priority 9 so the media-site store is cleaned up before acf_switch_stores() (priority 10).
	add_action( 'switch_blog', $on_switch, 9, 3 );
}

/**
 * Wraps SCF's basic `$_FILES` uploader (`ACF_Media::save_files`) so uploads land on the media site.
 */
function acf_wrap_basic_uploader() {
	$media = function_exists( 'acf_get_instance' ) ? acf_get_instance( 'ACF_Media' ) : null;
	if ( ! $media ) {
		return;
	}

	$native   = [ $media, 'save_files' ];
	$priority = has_action( 'acf/save_post', $native );
	if ( false === $priority ) {
		return;
	}

	remove_action( 'acf/save_post', $native, $priority );
	add_action(
		'acf/save_post',
		static function ( $post_id = 0 ) use ( $native ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- SCF verifies per-field uploader nonces inside acf_upload_files().
			if ( get_site_id() === get_current_blog_id() || empty( $_FILES['acf']['name'] ) ) {
				$native( $post_id );
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only leaf field keys are inspected for preloading.
			$keys   = acf_collect_uploaded_field_keys( $_FILES['acf']['name'] );
			$fields = acf_preload_fields_on_current_site( $keys );

			with_media_site(
				static function () use ( $native, $post_id, $fields ) {
					$restore_fields = acf_seed_media_site_fields( $fields );
					try {
						$native( $post_id );
					} finally {
						$restore_fields();
					}
				}
			);
		},
		$priority,
		1
	);
}

/**
 * Routes verified Gallery requests to the attachment owner before ACF reads or writes.
 */
function acf_switch_gallery_ajax() {
	if ( get_site_id() === get_current_blog_id() ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- ACF verified the field and nonce before firing this action.
	if ( doing_action( 'wp_ajax_acf/fields/gallery/get_attachment' ) || doing_action( 'wp_ajax_nopriv_acf/fields/gallery/get_attachment' ) ) {
		$ids = [ (int) acf_request_arg( 'id', 0 ) ];
	} elseif ( doing_action( 'wp_ajax_acf/fields/gallery/update_attachment' ) || doing_action( 'wp_ajax_nopriv_acf/fields/gallery/update_attachment' ) ) {
		$ids = array_map( 'intval', array_keys( (array) wp_unslash( $_POST['attachments'] ?? [] ) ) );
	} elseif ( doing_action( 'wp_ajax_acf/fields/gallery/get_sort_order' ) || doing_action( 'wp_ajax_nopriv_acf/fields/gallery/get_sort_order' ) ) {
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

		$field_key      = sanitize_text_field( (string) acf_request_arg( 'field_key', '' ) );
		$fields         = '' !== $field_key ? acf_preload_fields_on_current_site( [ $field_key ] ) : [];
		$restore_fields = null;
		$parent_guard   = __NAMESPACE__ . '\restrict_cross_site_parent_read';
		$added_guard    = false;

		$on_restore = static function () use ( &$restore_fields, $parent_guard, &$added_guard ): void {
			if ( null !== $restore_fields ) {
				$restore_fields();
			}
			if ( $added_guard ) {
				remove_filter( 'map_meta_cap', $parent_guard, 10 );
			}
		};

		if ( switch_to_media_site_until_shutdown( $on_restore ) ) {
			$restore_fields = acf_seed_media_site_fields( $fields );
			if ( false === has_filter( 'map_meta_cap', $parent_guard ) ) {
				add_filter( 'map_meta_cap', $parent_guard, 10, 4 );
				$added_guard = true;
			}
		}
	}
}

add_action( 'acf/init', static function () {
	foreach ( [ 'image', 'file', 'gallery' ] as $type ) {
		wrap_acf_field_callback( $type, 'format_value', __NAMESPACE__ . '\acf_format_value_on_owner', 4 );
		wrap_acf_field_callback( $type, 'validate_value', __NAMESPACE__ . '\acf_validate_value_on_owner', 4 );
		wrap_acf_field_callback( $type, 'validate_rest_value', __NAMESPACE__ . '\acf_validate_value_on_owner', 3 );
		wrap_acf_field_callback( $type, 'render_field', __NAMESPACE__ . '\acf_render_field_on_owner', 1 );
	}

	acf_wrap_basic_uploader();

	foreach ( [ 'wp_ajax_query-attachments', 'wp_ajax_upload-attachment', 'load-async-upload.php' ] as $hook ) {
		add_action( $hook, __NAMESPACE__ . '\acf_capture_uploader_field', -2 );
		// Registered on acf/init (init:5), so this runs after NML's priority-0 site switch and before core's priority-1 handler.
		add_action( $hook, __NAMESPACE__ . '\acf_seed_uploader_field', 0 );
	}

	add_filter( 'acf/rest/format_value_for_rest/type=image', __NAMESPACE__ . '\acf_format_light_rest_value', 10, 5 );
	add_filter( 'acf/rest/format_value_for_rest/type=file', __NAMESPACE__ . '\acf_format_light_rest_value', 10, 5 );
	add_filter( 'acf/rest/expose_reference_target', __NAMESPACE__ . '\acf_can_expose_attachment', 0, 3 );
	add_action( 'acf/verify_ajax', __NAMESPACE__ . '\acf_switch_gallery_ajax' );
	add_filter( 'acf/connect_attachment_to_post', static function ( $connect, $attachment_id ) {
		return $connect && ( get_site_id() === get_current_blog_id() || ! is_media_site_attachment( $attachment_id ) );
	}, 10, 2 );
}, 0 );
