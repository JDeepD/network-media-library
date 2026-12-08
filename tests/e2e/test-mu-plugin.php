<?php
/**
 * Post types, fields, rendering, and read-only database checks for the E2E network.
 *
 * @package network-media-library
 */

declare( strict_types=1 );

namespace NML_E2E;

defined( 'ABSPATH' ) || exit;

add_action( 'muplugins_loaded', static function () {
	// Multisite has already resolved the site using its portless domain.
	$_SERVER['HTTP_HOST'] = '127.0.0.1:9420';
} );

// Playground derives the main and network URLs from its portless multisite origin.
foreach ( [ 'site_url', 'home_url', 'network_site_url', 'network_home_url' ] as $url_filter ) {
	add_filter( $url_filter, static function ( string $url ): string {
		return preg_replace( '~^(https?://127\.0\.0\.1)(?=/|$)~', '${1}:9420', $url );
	} );
}

add_action( 'init', static function () {
	foreach ( [
		'nml_story'   => 'Story',
		'nml_classic' => 'Classic story',
	] as $type => $label ) {
		register_post_type(
			$type,
			[
				'public'       => true,
				'show_in_rest' => 'nml_story' === $type,
				'label'        => $label,
				'supports'     => [ 'title', 'editor', 'thumbnail' ],
			]
		);
	}
} );

// Place the classic editor in Text mode so tests can inspect the original markup.
add_filter( 'wp_default_editor', static function (): string {
	return 'html';
} );

add_action( 'acf/init', static function () {
	acf_add_local_field_group(
		[
			'key'          => 'group_nml_shared_media',
			'title'        => 'Shared media fields',
			'show_in_rest' => 1,
			'fields'       => [
				[
					'key'           => 'field_nml_image',
					'label'         => 'Shared image',
					'name'          => 'nml_image',
					'type'          => 'image',
					'return_format' => 'array',
				],
				[
					'key'           => 'field_nml_file',
					'label'         => 'Shared file',
					'name'          => 'nml_file',
					'type'          => 'file',
					'return_format' => 'url',
				],
				[
					'key'           => 'field_nml_gallery',
					'label'         => 'Shared gallery',
					'name'          => 'nml_gallery',
					'type'          => 'gallery',
					'return_format' => 'array',
				],
			],
			'location'     => array_map(
				static function ( string $type ): array {
					return [
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => $type,
						],
					];
				},
				[ 'post', 'page', 'nml_story' ]
			),
		]
	);

	acf_add_local_field_group(
		[
			'key'          => 'group_nml_attachment',
			'title'        => 'Shared image credit',
			'show_in_rest' => 1,
			'fields'       => [
				[
					'key'   => 'field_nml_credit',
					'label' => 'Photographer credit',
					'name'  => 'nml_credit',
					'type'  => 'text',
				],
			],
			'location'     => [
				[
					[
						'param'    => 'attachment',
						'operator' => '==',
						'value'    => 'all',
					],
				],
			],
		]
	);
} );

add_filter( 'the_content', static function ( string $content ): string {
	if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}

	$content .= '<div data-testid="featured-image">' . get_the_post_thumbnail( null, 'large' ) . '</div>';

	$image = get_field( 'nml_image' );
	if ( is_array( $image ) ) {
		$content .= sprintf( '<img data-testid="scf-image" src="%s" alt="%s">', esc_url( $image['url'] ), esc_attr( $image['alt'] ) );
	}

	$file = get_field( 'nml_file' );
	if ( is_string( $file ) && $file ) {
		$content .= '<a data-testid="scf-file" href="' . esc_url( $file ) . '">Download the shared file</a>';
	}

	$gallery = get_field( 'nml_gallery' );
	foreach ( is_array( $gallery ) ? $gallery : [] as $item ) {
		$content .= sprintf( '<img data-testid="scf-gallery" src="%s" alt="%s">', esc_url( $item['url'] ), esc_attr( $item['alt'] ) );
	}

	return $content;
}, 20 );

/**
 * Reads attachment records and disk state on the site receiving the test request.
 *
 * @param \WP_REST_Request $request The REST request.
 * @return array Attachment state.
 */
function attachment_state( \WP_REST_Request $request ): array {
	$posts = get_posts(
		[
			'post_type'      => 'attachment',
			'post_status'    => get_post_stati(),
			'post_name__in'  => [ $request['slug'] ],
			'posts_per_page' => -1,
		]
	);

	return array_map(
		static function ( \WP_Post $post ): array {
			return [
				'id'      => $post->ID,
				'author'  => (int) $post->post_author,
				'parent'  => $post->post_parent,
				'status'  => $post->post_status,
				'title'   => $post->post_title,
				'file'    => get_post_meta( $post->ID, '_wp_attached_file', true ),
				'on_disk' => is_file( (string) get_attached_file( $post->ID ) ),
				'credit'  => get_field( 'nml_credit', $post->ID ),
			];
		},
		$posts
	);
}

add_action( 'rest_api_init', static function () {
	register_rest_route(
		'nml-e2e/v1',
		'/fixtures',
		[
			'methods'             => 'GET',
			'permission_callback' => static function (): bool {
				return is_super_admin();
			},
			'callback'            => static function (): array {
				return get_site_option( 'nml_e2e_fixtures' );
			},
		]
	);
	register_rest_route(
		'nml-e2e/v1',
		'/attachments',
		[
			'methods'             => 'GET',
			'permission_callback' => static function (): bool {
				return is_super_admin();
			},
			'callback'            => __NAMESPACE__ . '\attachment_state',
			'args'                => [
				'slug' => [
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => static function ( string $slug ): string {
						return sanitize_title( $slug );
					},
				],
			],
		]
	);
} );
