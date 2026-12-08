<?php
/**
 * Tests for network media rendering.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use RuntimeException;
use WP_Query;
use WP_REST_Request;
use function Network_Media_Library\attachment_is_image;
use function Network_Media_Library\downsize_image;
use function Network_Media_Library\filter_post_gallery;
use function Network_Media_Library\get_attachment_caption;
use function Network_Media_Library\get_attachment_image;
use function Network_Media_Library\get_attachment_url;
use function Network_Media_Library\has_custom_logo;
use function Network_Media_Library\is_media_site_attachment;
use function Network_Media_Library\prime_post_thumbnail_caches;
use function Network_Media_Library\with_blog;

/**
 * Attachment and gallery rendering tests.
 */
class Test_Rendering extends Multisite_Test_Case {

	/**
	 * An attachment image lookup returns the media site's URL on a content site.
	 */
	public function test_attachment_image_src_uses_media_site_url() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$image = wp_get_attachment_image_src( $attachment_id, 'full' );

		$this->assertSame( $url, $image[0] );
	}

	/**
	 * Gallery shortcode output includes images from the media site.
	 */
	public function test_post_gallery_renders_media_site_image() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$gallery = gallery_shortcode(
			[
				'ids'  => (string) $attachment_id,
				'link' => 'file',
				'size' => 'full',
			]
		);

		$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $gallery );
	}

	/**
	 * An exception while rendering leaves the gallery filter installed and restores the blog.
	 */
	public function test_post_gallery_restores_context_and_filter_after_exception() {
		$callback = static function () {
			throw new RuntimeException( 'Gallery render failed.' );
		};

		add_filter( 'post_gallery', $callback, 10 );
		$caught = null;
		try {
			filter_post_gallery( '', [ 'include' => '123' ], 1 );
		} catch ( RuntimeException $exception ) {
			$caught = $exception;
		} finally {
			remove_filter( 'post_gallery', $callback, 10 );
		}

		$this->assertInstanceOf( RuntimeException::class, $caught, 'The rendering exception did not propagate.' );
		$this->assertSame( 'Gallery render failed.', $caught->getMessage() );

		$this->assertSame( $this->content_site_id, get_current_blog_id() );
		$this->assertSame( 0, has_filter( 'post_gallery', 'Network_Media_Library\\filter_post_gallery' ) );
	}

	/**
	 * A gallery of attachments the site marks as local is rendered from the local site.
	 */
	public function test_post_gallery_renders_local_attachments_locally() {
		list( $media_id )             = $this->create_media_image();
		list( $local_id, $local_url ) = $this->create_local_image( $media_id );
		$filter                       = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};
		$switches                     = new \MockAction();

		add_filter( 'network-media-library/is_media_site_attachment', $filter, 10, 2 );
		add_action( 'switch_blog', [ $switches, 'action' ] );
		$gallery = gallery_shortcode(
			[
				'ids'  => (string) $local_id,
				'link' => 'file',
				'size' => 'full',
			]
		);
		remove_action( 'switch_blog', [ $switches, 'action' ] );
		remove_filter( 'network-media-library/is_media_site_attachment', $filter, 10 );

		$this->assertStringContainsString( 'src="' . esc_url( $local_url ) . '"', $gallery );
		$this->assertSame( 0, $switches->get_call_count() );
	}

	/**
	 * Galleries with custom output from an earlier filter keep that output.
	 */
	public function test_post_gallery_keeps_earlier_output() {
		$gallery_filter = static function () {
			return '<p>Custom gallery</p>';
		};
		add_filter(
			'post_gallery',
			function ( $output ) use ( $gallery_filter ) {
				return get_current_blog_id() === $this->content_site_id ? $gallery_filter() : $output;
			},
			-1
		);

		$this->assertSame( '<p>Custom gallery</p>', gallery_shortcode( [ 'include' => '123' ] ) );
	}

	/**
	 * A gallery with no IDs queries the local post's children.
	 */
	public function test_post_gallery_with_no_ids_uses_local_parent() {
		$parent_id = self::factory()->post->create( [ 'import_id' => 5000 ] );
		$local_id  = self::factory()->attachment->create(
			[
				'post_parent'    => $parent_id,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'local-gallery.jpg',
			]
		);
		with_blog(
			$this->media_site_id,
			static function () use ( $parent_id ) {
				self::factory()->post->create( [ 'import_id' => $parent_id ] );
				self::factory()->attachment->create(
					[
						'post_parent'    => $parent_id,
						'post_mime_type' => 'image/jpeg',
						'file'           => 'wrong-gallery.jpg',
					]
				);
			}
		);
		add_filter(
			'network-media-library/is_media_site_attachment',
			static function ( $shared, $id ) use ( $local_id ) {
				return $local_id !== $id && $shared;
			},
			10,
			2
		);

		$html = gallery_shortcode( [
			'id'   => $parent_id,
			'link' => 'none',
		] );

		$this->assertStringContainsString( 'local-gallery.jpg', $html );
		$this->assertStringNotContainsString( 'wrong-gallery.jpg', $html );
	}

	/**
	 * An empty shared gallery cannot render an unrelated content-site image.
	 */
	public function test_empty_shared_gallery_does_not_fall_back_to_local_ids() {
		$id = self::factory()->attachment->create(
			[
				'import_id'      => 5000,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'local-gallery.jpg',
			]
		);

		$this->assertSame( '', trim( gallery_shortcode( [
			'ids'  => (string) $id,
			'link' => 'none',
		] ) ) );
	}

	/**
	 * Core renders galleries directly when the caller is already on the media site.
	 */
	public function test_post_gallery_on_media_site_does_not_switch() {
		list( $id, $url ) = $this->create_media_image();
		$this->on_media_site_request(
			function () use ( $id, $url ) {
				$switches = new \MockAction();
				add_action( 'switch_blog', [ $switches, 'action' ] );
				try {
					$html = gallery_shortcode( [
						'ids'  => (string) $id,
						'link' => 'none',
						'size' => 'full',
					] );
					$this->assertStringContainsString( $url, $html );
					$this->assertSame( 0, $switches->get_call_count() );
				} finally {
					remove_action( 'switch_blog', [ $switches, 'action' ] );
				}
			}
		);
	}

	/**
	 * The Image block lightbox publishes the shared image's full-size URL.
	 */
	public function test_image_block_lightbox_uses_shared_attachment_metadata() {
		list( $id, $url ) = $this->create_media_image();
		$block            = sprintf(
			'<!-- wp:image {"id":%d,"lightbox":{"enabled":true}} --><figure class="wp-block-image"><img src="%s" class="wp-image-%d" /></figure><!-- /wp:image -->',
			$id,
			esc_url( $url ),
			$id
		);

		do_blocks( $block );
		$state  = wp_interactivity_state( 'core/image' );
		$images = $state['metadata'] ?? [];

		$this->assertNotEmpty( $images );
		$this->assertSame( $url, end( $images )['uploadedSrc'] );
	}

	/**
	 * Returns the content hooks on which core filters img tags.
	 *
	 * @return array[] Hook names.
	 */
	public function data_content_hooks() {
		return [
			'the_content'          => [ 'the_content' ],
			'the_excerpt'          => [ 'the_excerpt' ],
			'widget_text_content'  => [ 'widget_text_content' ],
			'widget_block_content' => [ 'widget_block_content' ],
		];
	}

	/**
	 * Content images from the media site get srcset, sizes, width and height on every content hook.
	 *
	 * @dataProvider data_content_hooks
	 *
	 * @param string $hook Content hook name.
	 */
	public function test_content_images_get_media_site_attributes( $hook ) {
		list( $attachment_id, $url ) = $this->create_media_image();
		$medium_url                  = $this->get_media_image_url( $attachment_id, 'medium' );
		$tag_filter                  = new \MockAction();

		add_filter( 'wp_content_img_tag', [ $tag_filter, 'filter' ] );
		$html = apply_filters( $hook, '<p><img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" /></p>' );

		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( esc_url( $medium_url ) . ' 300w', $html );
		$this->assertStringContainsString( 'sizes="', $html );
		$this->assertSame( 1, $tag_filter->get_call_count(), 'Each content image should be filtered once.' );
	}

	/**
	 * A block of five content images loads media posts and metadata in two cold queries.
	 */
	public function test_content_images_load_in_one_media_site_batch() {
		$content = '';
		$ids     = [];

		for ( $index = 0; $index < 5; ++$index ) {
			list( $id, $url ) = $this->create_media_image();
			$ids[]            = $id;
			$class            = ( 0 === $index ? 'WP-IMAGE-' : 'wp-image-' ) . $id;
			$content         .= '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( $url ) . '" alt="" class="' . $class . '" /></figure><!-- /wp:image -->';
		}

		with_blog(
			$this->media_site_id,
			static function () use ( $ids ) {
				foreach ( $ids as $id ) {
					wp_cache_delete( $id, 'posts' );
					wp_cache_delete( $id, 'post_meta' );
				}
			}
		);

		$html    = '';
		$queries = $this->count_queries(
			static function () use ( $content, &$html ) {
				$html = apply_filters( 'the_content', $content );
			}
		);

		$this->assertSame( 5, substr_count( $html, 'srcset="' ) );
		$this->assertSame( 2, $queries['media'] );
	}

	/**
	 * Images uploaded to the content site before the plugin keep their own srcset next to media site images.
	 */
	public function test_content_images_from_the_local_site_use_local_attributes() {
		list( $media_id, $media_url )    = $this->create_media_image();
		list( $local_id, $local_url )    = $this->create_local_image( $media_id );
		$media_medium_url                = $this->get_media_image_url( $media_id, 'medium' );
		$is_media_site_attachment_filter = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};

		add_filter( 'network-media-library/is_media_site_attachment', $is_media_site_attachment_filter, 10, 2 );
		$local_medium_url = wp_get_attachment_image_url( $local_id, 'medium' );
		$html             = apply_filters(
			'the_content',
			'<img src="' . esc_url( $local_url ) . '" alt="" class="wp-image-' . $local_id . '" />' .
			'<img src="' . esc_url( $media_url ) . '" alt="" class="wp-image-' . $media_id . '" />'
		);
		remove_filter( 'network-media-library/is_media_site_attachment', $is_media_site_attachment_filter, 10 );

		$this->assertNotFalse( $local_medium_url );
		$this->assertStringContainsString( esc_url( $local_medium_url ) . ' 300w', $html );
		$this->assertStringContainsString( esc_url( $media_medium_url ) . ' 300w', $html );
		$this->assertSame( 2, substr_count( $html, 'width="640" height="480"' ) );
	}

	/**
	 * Building an excerpt from content skips img tag filtering, as core does.
	 */
	public function test_excerpt_from_content_skips_content_tags() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$post_id                     = self::factory()->post->create(
			[
				'post_content' => '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" /> Words.',
				'post_excerpt' => '',
			]
		);
		$tag_filter                  = new \MockAction();

		add_filter( 'wp_content_img_tag', [ $tag_filter, 'filter' ] );
		$excerpt = get_the_excerpt( $post_id );

		$this->assertSame( 'Words.', trim( $excerpt ) );
		$this->assertSame( 0, $tag_filter->get_call_count() );
	}

	/**
	 * Calling wp_trim_excerpt() directly doesn't look up or filter the images it strips.
	 */
	public function test_direct_excerpt_trim_skips_content_images() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$post_id                     = self::factory()->post->create(
			[
				'post_content' => '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" /> Words.',
				'post_excerpt' => '',
			]
		);
		$switches                    = new \MockAction();
		$tag_filter                  = new \MockAction();
		$srcset_filter               = new \MockAction();

		add_action( 'switch_blog', [ $switches, 'action' ] );
		add_filter( 'wp_content_img_tag', [ $tag_filter, 'filter' ] );
		add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', [ $srcset_filter, 'filter' ] );
		$excerpt = wp_trim_excerpt( '', $post_id );
		remove_action( 'switch_blog', [ $switches, 'action' ] );

		$this->assertSame( 'Words.', trim( $excerpt ) );
		$this->assertSame( 0, $switches->get_call_count() );
		$this->assertSame( 0, $tag_filter->get_call_count() );
		$this->assertSame( 0, $srcset_filter->get_call_count() );
		$this->assertSame( 12, has_filter( 'the_content', 'wp_filter_content_tags' ) );
	}

	/**
	 * Core's content tag filter stays in place, so callbacks next to it keep their order.
	 */
	public function test_core_content_tags_filter_keeps_its_place() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$seen                        = '';
		$after_core                  = static function ( $content ) use ( &$seen ) {
			$seen = $content;

			return $content;
		};

		foreach ( [ 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ] as $hook ) {
			$this->assertSame( 12, has_filter( $hook, 'wp_filter_content_tags' ), $hook );
		}

		add_filter( 'the_content', $after_core, 12 );
		apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' );

		$this->assertStringContainsString( 'srcset="', $seen, 'A callback added after core at the same priority sees filtered images.' );
	}

	/**
	 * Removing core's content tag filter late turns off media site image attributes too.
	 */
	public function test_removing_core_content_tags_filter_skips_media_images() {
		list( $attachment_id, $url )  = $this->create_media_image();
		list( $other_id, $other_url ) = $this->create_media_image();
		$switches                     = new \MockAction();

		remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
		add_action( 'switch_blog', [ $switches, 'action' ] );
		$html = apply_filters(
			'the_content',
			'<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' .
			'<img src="' . esc_url( $other_url ) . '" alt="" class="wp-image-' . $other_id . '" />'
		);
		remove_action( 'switch_blog', [ $switches, 'action' ] );

		$this->assertStringNotContainsString( 'srcset=', $html );
		$this->assertStringNotContainsString( 'width=', $html );
		$this->assertSame( 0, $switches->get_call_count() );
	}

	/**
	 * Adding core's content tag filter again late still filters each image once.
	 */
	public function test_re_adding_core_content_tags_filter_filters_images_once() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$tag_filter                  = new \MockAction();

		remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
		add_filter( 'the_content', 'wp_filter_content_tags', 12 );
		add_filter( 'wp_content_img_tag', [ $tag_filter, 'filter' ] );
		$html = apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' );

		$this->assertSame( 1, $tag_filter->get_call_count() );
		$this->assertSame( 1, substr_count( $html, 'srcset="' ) );
		$this->assertStringContainsString( esc_url( $this->get_media_image_url( $attachment_id, 'medium' ) ) . ' 300w', $html );
	}

	/**
	 * In mixed content, tag hooks run once per image on the content site, in document order.
	 *
	 * Only the attachment lookups of media site images run on the media site.
	 */
	public function test_mixed_content_runs_tag_hooks_on_the_content_site() {
		list( $media_id, $media_url )    = $this->create_media_image();
		list( $local_id, $local_url )    = $this->create_local_image( $media_id );
		$media_medium_url                = $this->get_media_image_url( $media_id, 'medium' );
		$is_media_site_attachment_filter = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};
		$srcset_calls                    = [];
		$srcset_filter                   = static function ( $add, $image, $context, $attachment_id ) use ( $local_id, &$srcset_calls ) {
			$srcset_calls[] = [ get_current_blog_id(), $attachment_id, $context ];

			// Turn off srcset for the local image.
			return $local_id === $attachment_id ? false : $add;
		};
		$tag_calls                       = [];
		$tag_filter                      = static function ( $image, $context, $attachment_id ) use ( &$tag_calls ) {
			$tag_calls[] = [ get_current_blog_id(), $attachment_id, $context ];

			return $image;
		};
		$loading_calls                   = [];
		$loading_filter                  = static function ( $pre, $tag_name ) use ( &$loading_calls ) {
			$loading_calls[] = [ get_current_blog_id(), $tag_name ];

			return $pre;
		};

		add_filter( 'network-media-library/is_media_site_attachment', $is_media_site_attachment_filter, 10, 2 );
		add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', $srcset_filter, 10, 4 );
		add_filter( 'wp_content_img_tag', $tag_filter, 10, 3 );
		add_filter( 'pre_wp_get_loading_optimization_attributes', $loading_filter, 10, 2 );
		$local_medium_url = wp_get_attachment_image_url( $local_id, 'medium' );
		$html             = apply_filters(
			'the_content',
			'<p><img src="' . esc_url( $local_url ) . '" alt="" class="wp-image-' . $local_id . '" /></p>' .
			'<p><img src="' . esc_url( $media_url ) . '" alt="" class="wp-image-' . $media_id . '" /></p>' .
			'<p><iframe src="https://example.org/" width="560" height="315"></iframe></p>'
		);
		remove_filter( 'network-media-library/is_media_site_attachment', $is_media_site_attachment_filter, 10 );

		$this->assertSame(
			[
				[ $this->content_site_id, $local_id, 'the_content' ],
				[ $this->content_site_id, $media_id, 'the_content' ],
				[ $this->media_site_id, $media_id, 'the_content' ],
			],
			$srcset_calls,
			'The shared image skips the local lookup and gets a srcset from the media site.'
		);
		$this->assertSame(
			[
				[ $this->content_site_id, $local_id, 'the_content' ],
				[ $this->content_site_id, $media_id, 'the_content' ],
			],
			$tag_calls
		);
		$this->assertSame(
			[
				[ $this->content_site_id, 'img' ],
				[ $this->content_site_id, 'img' ],
				[ $this->content_site_id, 'iframe' ],
			],
			$loading_calls
		);
		$this->assertStringNotContainsString( esc_url( $local_medium_url ), $html );
		$this->assertStringContainsString( esc_url( $media_medium_url ) . ' 300w', $html );
		$this->assertSame( 2, substr_count( $html, 'width="640" height="480"' ), 'Both images get their width and height.' );
	}

	/**
	 * An earlier core content tag filter still adds dimensions, loading attributes, and srcset to shared images.
	 */
	public function test_content_images_get_attributes_when_core_runs_before_cache_priming() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$seen                        = [];
		$tag_filter                  = static function ( $image ) use ( &$seen ) {
			$seen[] = $image;

			return $image;
		};

		remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
		add_filter( 'the_content', 'wp_filter_content_tags', 10 );
		add_filter( 'wp_content_img_tag', $tag_filter );
		$html = apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' );

		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html, 'Core adds loading attributes after dimensions are resolved.' );
		$this->assertCount( 1, $seen );
		$this->assertStringContainsString( 'srcset="', $seen[0], 'wp_content_img_tag sees the media site attributes.' );
	}

	/**
	 * When core's content tag filter moves to a later priority, media site images get their attributes right before it.
	 */
	public function test_content_images_get_attributes_before_core_at_a_later_priority() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$image                       = '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />';
		$insert                      = static function ( $content ) use ( $image ) {
			return $content . $image;
		};

		remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
		add_filter( 'the_content', 'wp_filter_content_tags', 20 );
		add_filter( 'the_content', $insert, 15 );
		$html = apply_filters( 'the_content', '<p>Text.</p>' );

		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html );
	}

	/**
	 * An image that a callback adds just before core's content tag filter gets media site attributes.
	 */
	public function test_content_image_added_just_before_core_gets_attributes() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$image                       = '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />';
		$insert                      = static function ( $content ) use ( $image ) {
			return $content . $image;
		};

		add_filter( 'the_content', $insert, 11 );
		$html = apply_filters( 'the_content', '<p>Text.</p>' );

		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
	}

	/**
	 * Core matches the image class without regard to case, so the plugin does too.
	 */
	public function test_content_image_class_in_upper_case_gets_attributes() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$html = apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="WP-IMAGE-' . $attachment_id . '" />' );

		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
	}

	/**
	 * Removing core's content tag filter while the content is filtered skips media site image attributes.
	 */
	public function test_removing_core_content_tags_filter_during_the_hook_skips_media_images() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$switches                    = new \MockAction();
		$remove                      = static function ( $content ) {
			remove_filter( 'the_content', 'wp_filter_content_tags', 12 );

			return $content;
		};

		add_filter( 'the_content', $remove, 5 );
		add_action( 'switch_blog', [ $switches, 'action' ] );
		$html = apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' );
		remove_action( 'switch_blog', [ $switches, 'action' ] );

		$this->assertStringNotContainsString( 'srcset=', $html );
		$this->assertSame( 0, $switches->get_call_count() );
	}

	/**
	 * A direct content tag pass adds shared attributes in a block template.
	 */
	public function test_direct_content_tag_filtering_adds_media_attributes() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$medium_url                  = $this->get_media_image_url( $attachment_id, 'medium' );
		$image                       = '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />';

		$html = wp_filter_content_tags( $image, 'template' );

		$this->assertStringContainsString( esc_url( $medium_url ) . ' 300w', $html );
		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * A generated Latest Posts excerpt leaves the surrounding article's image filtering intact.
	 */
	public function test_latest_posts_excerpt_keeps_surrounding_image_attributes() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$medium_url                  = $this->get_media_image_url( $attachment_id, 'medium' );
		$latest_post                 = self::factory()->post->create(
			[
				'post_content' => 'Generated latest post excerpt.',
				'post_excerpt' => '',
			]
		);
		$category                    = $this->create_category_for_posts( [ $latest_post ] );
		$block                       = '<!-- wp:latest-posts {"displayPostContent":true,"displayPostContentRadio":"excerpt","categories":[{"id":' . $category . '}]} /-->';
		$image                       = '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />';

		$html = apply_filters( 'the_content', $block . '<p>' . $image . '</p>' );

		$this->assertStringContainsString( 'Generated latest post excerpt.', $html );
		$this->assertStringContainsString( esc_url( $medium_url ) . ' 300w', $html );
		$this->assertStringContainsString( 'sizes="auto, ', $html );
		$this->assertStringContainsString( 'width="640" height="480"', $html );
	}

	/**
	 * The REST API's content.rendered field includes responsive media site images.
	 */
	public function test_rest_rendered_content_adds_media_attributes() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$medium_url                  = $this->get_media_image_url( $attachment_id, 'medium' );
		$post_id                     = self::factory()->post->create(
			[ 'post_content' => '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' ]
		);
		$request                     = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_query_params( [ '_fields' => 'content' ] );

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$html = $response->get_data()['content']['rendered'];
		$this->assertStringContainsString( esc_url( $medium_url ) . ' 300w', $html );
		$this->assertStringContainsString( 'width="640" height="480"', $html );
	}

	/**
	 * A request on the media site filters content images as core does, without switching.
	 */
	public function test_content_images_on_the_media_site_do_not_switch() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$html = $this->on_media_site_request(
			function () use ( $attachment_id, $url ) {
				$switches = new \MockAction();
				add_action( 'switch_blog', [ $switches, 'action' ] );
				$html = apply_filters( 'the_content', '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $attachment_id . '" />' );
				remove_action( 'switch_blog', [ $switches, 'action' ] );
				$this->assertSame( 0, $switches->get_call_count() );

				return $html;
			}
		);

		$this->assertStringContainsString( 'srcset="', $html );
	}

	/**
	 * A featured image from the media site gets its alt text, srcset and sizes.
	 */
	public function test_post_thumbnail_uses_media_site_attributes() {
		list( $attachment_id ) = $this->create_media_image();
		$medium_url            = $this->get_media_image_url( $attachment_id, 'medium' );
		$full_url              = $this->get_media_image_url( $attachment_id, 'full' );
		$post_id               = self::factory()->post->create();

		$this->update_media_meta( $attachment_id, '_wp_attachment_image_alt', 'A canola field' );
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		$html = get_the_post_thumbnail( $post_id, 'medium', [ 'class' => 'custom' ] );

		$this->assertStringContainsString( 'src="' . esc_url( $medium_url ) . '"', $html );
		$this->assertStringContainsString( 'alt="A canola field"', $html );
		$this->assertStringContainsString( 'srcset="' . esc_url( $medium_url ) . ' 300w, ' . esc_url( $full_url ) . ' 640w"', $html );
		$this->assertStringContainsString( '(max-width: 300px) 100vw, 300px"', $html );
		$this->assertStringContainsString( 'class="custom wp-post-image"', $html );
	}

	/**
	 * A shared attachment wins over a local attachment with the same ID in content and featured images.
	 */
	public function test_image_attributes_use_the_media_site_when_attachment_ids_collide() {
		list( $media_id, $url ) = $this->create_media_image();
		$this->update_media_meta( $media_id, '_wp_attachment_image_alt', 'Shared alt' );

		$local_id = wp_insert_attachment(
			[
				'post_mime_type' => 'image/jpeg',
				'import_id'      => $media_id,
			],
			'local.jpg'
		);
		$this->assertSame( $media_id, $local_id );
		update_post_meta( $local_id, '_wp_attachment_image_alt', 'Local alt' );
		wp_update_attachment_metadata(
			$local_id,
			[
				'file'   => wp_basename( $url ),
				'width'  => 120,
				'height' => 90,
			]
		);

		$image = '<img src="' . esc_url( $url ) . '" alt="" class="wp-image-' . $media_id . '" />';
		$html  = wp_filter_content_tags( $image, 'the_content' );
		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( esc_url( $this->get_media_image_url( $media_id, 'medium' ) ) . ' 300w', $html );

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_thumbnail_id', $media_id );
		$html = get_the_post_thumbnail( $post_id, 'full' );
		$this->assertStringContainsString( 'alt="Shared alt"', $html );
		$this->assertStringContainsString( 'width="640" height="480"', $html );
		$this->assertStringContainsString( 'srcset=', $html );
	}

	/**
	 * A featured image the site marks as local is rendered from the local site without switching.
	 */
	public function test_post_thumbnail_marked_local_renders_locally() {
		list( $media_id )             = $this->create_media_image();
		list( $local_id, $local_url ) = $this->create_local_image( $media_id );
		$post_id                      = self::factory()->post->create();
		$filter                       = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};
		$switches                     = new \MockAction();

		update_post_meta( $local_id, '_wp_attachment_image_alt', 'A local field' );
		update_post_meta( $post_id, '_thumbnail_id', $local_id );

		add_filter( 'network-media-library/is_media_site_attachment', $filter, 10, 2 );
		add_action( 'switch_blog', [ $switches, 'action' ] );
		$html = get_the_post_thumbnail( $post_id, 'full' );
		remove_action( 'switch_blog', [ $switches, 'action' ] );
		remove_filter( 'network-media-library/is_media_site_attachment', $filter, 10 );

		$this->assertStringContainsString( 'src="' . esc_url( $local_url ) . '"', $html );
		$this->assertStringContainsString( 'alt="A local field"', $html );
		$this->assertSame( 0, $switches->get_call_count() );
	}

	/**
	 * An exception while a featured image renders on the media site leaves the request on its own site.
	 */
	public function test_post_thumbnail_exception_while_rendering_restores_the_site() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$media_site_id         = $this->media_site_id;
		$throw                 = static function ( $attr ) use ( $media_site_id ) {
			if ( get_current_blog_id() === $media_site_id ) {
				throw new RuntimeException( 'Attributes failed.' );
			}

			return $attr;
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		add_filter( 'wp_get_attachment_image_attributes', $throw );
		$caught = null;
		try {
			get_the_post_thumbnail( $post_id, 'medium' );
		} catch ( RuntimeException $exception ) {
			$caught = $exception;
		} finally {
			remove_filter( 'wp_get_attachment_image_attributes', $throw );
		}

		$this->assertInstanceOf( RuntimeException::class, $caught, 'The rendering exception did not propagate.' );
		$this->assertSame( 'Attributes failed.', $caught->getMessage() );

		$this->assertFalse( ms_is_switched() );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
		$this->assertSame( get_option( 'home' ), get_home_url( $this->content_site_id ), 'The next lookup reads the content site.' );

		$html = get_the_post_thumbnail( $post_id, 'medium' );
		$this->assertStringContainsString( esc_url( $this->get_media_image_url( $attachment_id, 'medium' ) ), $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertSame( $this->get_media_image_url( $attachment_id, 'medium' ), wp_get_attachment_image_src( $attachment_id, 'medium' )[0] );
	}

	/**
	 * An exception before the media site render doesn't change later image lookups.
	 */
	public function test_post_thumbnail_exception_before_rendering_leaves_later_lookups_alone() {
		list( $attachment_id ) = $this->create_media_image();
		$medium_url            = $this->get_media_image_url( $attachment_id, 'medium' );
		$post_id               = self::factory()->post->create();
		$throw                 = static function () {
			throw new RuntimeException( 'Image src failed.' );
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		add_filter( 'wp_get_attachment_image_src', $throw, 10 );
		$caught = null;
		try {
			get_the_post_thumbnail( $post_id, 'medium' );
		} catch ( RuntimeException $exception ) {
			$caught = $exception;
		} finally {
			remove_filter( 'wp_get_attachment_image_src', $throw, 10 );
		}

		$this->assertInstanceOf( RuntimeException::class, $caught, 'The exception did not propagate.' );
		$this->assertSame( 'Image src failed.', $caught->getMessage() );

		$this->assertFalse( ms_is_switched() );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );

		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		$this->assertIsArray( $image );
		$this->assertSame( $medium_url, $image[0] );
		$this->assertStringContainsString( 'srcset="', get_the_post_thumbnail( $post_id, 'medium' ) );
	}

	/**
	 * A featured image rendered while another one starts is looked up on the content site.
	 */
	public function test_nested_post_thumbnail_resolves_its_post_on_the_content_site() {
		list( $outer_attachment_id ) = $this->create_media_image();
		list( $inner_attachment_id ) = $this->create_media_image();
		$outer_post_id               = self::factory()->post->create();
		$inner_post_id               = self::factory()->post->create();
		$inner_html                  = null;
		$nested                      = static function ( $post_id ) use ( $outer_post_id, $inner_post_id, &$inner_html ) {
			if ( $outer_post_id === $post_id && null === $inner_html ) {
				$inner_html = get_the_post_thumbnail( $inner_post_id, 'medium' );
			}
		};

		$this->update_media_meta( $outer_attachment_id, '_wp_attachment_image_alt', 'Outer' );
		$this->update_media_meta( $inner_attachment_id, '_wp_attachment_image_alt', 'Inner' );
		update_post_meta( $outer_post_id, '_thumbnail_id', $outer_attachment_id );
		update_post_meta( $inner_post_id, '_thumbnail_id', $inner_attachment_id );

		// The last callback on the action, where this plugin used to switch to the media site.
		add_action( 'begin_fetch_post_thumbnail_html', $nested, PHP_INT_MAX );
		$outer_html = get_the_post_thumbnail( $outer_post_id, 'medium' );
		remove_action( 'begin_fetch_post_thumbnail_html', $nested, PHP_INT_MAX );

		$this->assertStringContainsString( esc_url( $this->get_media_image_url( $inner_attachment_id, 'medium' ) ), $inner_html );
		$this->assertStringContainsString( 'alt="Inner"', $inner_html );
		$this->assertStringContainsString( esc_url( $this->get_media_image_url( $outer_attachment_id, 'medium' ) ), $outer_html );
		$this->assertStringContainsString( 'alt="Outer"', $outer_html );
	}

	/**
	 * Returns priorities for a callback on the action that starts a featured image: before and after the plugin's.
	 *
	 * @return array[] Priorities.
	 */
	public function data_begin_fetch_priorities() {
		return [
			'before the plugin' => [ 10 ],
			'after the plugin'  => [ PHP_INT_MAX ],
		];
	}

	/**
	 * A nested featured image that ends with a caught exception leaves the outer featured image intact.
	 *
	 * WordPress leaves the hook whose callback threw on the list of running hooks, so the count of running hooks is
	 * one higher for the rest of the outer featured image.
	 *
	 * @dataProvider data_begin_fetch_priorities
	 *
	 * @param int $priority Priority of the callback that starts the nested featured image.
	 */
	public function test_caught_exception_in_a_nested_post_thumbnail_leaves_the_outer_one_intact( $priority ) {
		list( $outer_attachment_id ) = $this->create_media_image();
		list( $inner_attachment_id ) = $this->create_media_image();
		$outer_post_id               = self::factory()->post->create();
		$inner_post_id               = self::factory()->post->create();
		$caught                      = null;
		$throw                       = static function ( $image, $attachment_id ) use ( $inner_attachment_id ) {
			if ( $inner_attachment_id === $attachment_id ) {
				throw new RuntimeException( 'Inner image src failed.' );
			}

			return $image;
		};
		$nested                      = static function ( $post_id ) use ( $outer_post_id, $inner_post_id, &$caught ) {
			if ( $outer_post_id !== $post_id || null !== $caught ) {
				return;
			}

			try {
				get_the_post_thumbnail( $inner_post_id, 'medium' );
				$caught = false;
			} catch ( RuntimeException $exception ) {
				$caught = true;
			}
		};

		$this->update_media_meta( $outer_attachment_id, '_wp_attachment_image_alt', 'Outer' );
		update_post_meta( $outer_post_id, '_thumbnail_id', $outer_attachment_id );
		update_post_meta( $inner_post_id, '_thumbnail_id', $inner_attachment_id );

		add_filter( 'wp_get_attachment_image_src', $throw, 10, 2 );
		add_action( 'begin_fetch_post_thumbnail_html', $nested, $priority );
		$outer_html = get_the_post_thumbnail( $outer_post_id, 'medium' );
		remove_action( 'begin_fetch_post_thumbnail_html', $nested, $priority );
		remove_filter( 'wp_get_attachment_image_src', $throw, 10 );

		$this->assertTrue( $caught, 'The nested featured image threw.' );
		$this->assertFalse( ms_is_switched() );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
		$this->assertStringContainsString( 'src="' . esc_url( $this->get_media_image_url( $outer_attachment_id, 'medium' ) ) . '"', $outer_html );
		$this->assertStringContainsString( 'alt="Outer"', $outer_html );
		$this->assertStringContainsString( 'srcset="', $outer_html );
		$this->assertStringContainsString( 'sizes="', $outer_html );
		$this->assertStringContainsString( 'wp-post-image', $outer_html );

		$image = wp_get_attachment_image_src( $inner_attachment_id, 'medium' );
		$this->assertIsArray( $image, 'A later lookup of the nested image works.' );
		$this->assertSame( $this->get_media_image_url( $inner_attachment_id, 'medium' ), $image[0] );
		$this->assertStringContainsString( 'srcset="', get_the_post_thumbnail( $inner_post_id, 'medium' ) );
	}

	/**
	 * Filters scoped to the core fetch run on the content site during that fetch.
	 */
	public function test_post_thumbnail_fetch_runs_filters_added_for_the_fetch() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$sites                 = [];
		$attributes            = static function ( $attr ) use ( &$sites ) {
			$sites[]           = get_current_blog_id();
			$attr['data-site'] = get_current_blog_id();

			return $attr;
		};
		$begin                 = static function () use ( $attributes ) {
			add_filter( 'wp_get_attachment_image_attributes', $attributes );
		};
		$end                   = static function () use ( $attributes ) {
			remove_filter( 'wp_get_attachment_image_attributes', $attributes );
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		add_action( 'begin_fetch_post_thumbnail_html', $begin );
		add_action( 'end_fetch_post_thumbnail_html', $end );
		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertSame( [ $this->content_site_id ], $sites );
		$this->assertStringNotContainsString( 'data-site=', $html );
		$this->assertFalse( has_filter( 'wp_get_attachment_image_attributes', $attributes ) );
	}

	/**
	 * The core fetch, media render, and final HTML each expose their own site to callbacks.
	 */
	public function test_post_thumbnail_hooks_run_on_the_expected_sites() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$calls                 = [];
		$hooks                 = [
			'begin_fetch_post_thumbnail_html',
			'end_fetch_post_thumbnail_html',
			'wp_get_attachment_image',
			'post_thumbnail_html',
			'wp_get_loading_optimization_attributes',
		];

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		foreach ( $hooks as $hook ) {
			$calls[ $hook ] = [];
			add_filter(
				$hook,
				static function ( $value ) use ( $hook, &$calls ) {
					$calls[ $hook ][] = [ get_current_blog_id(), $value ];

					return $value;
				}
			);
		}

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertSame( [ [ $this->content_site_id, $post_id ] ], $calls['begin_fetch_post_thumbnail_html'] );
		$this->assertSame( [ [ $this->content_site_id, $post_id ] ], $calls['end_fetch_post_thumbnail_html'] );
		$this->assertSame( [ $this->content_site_id, $this->media_site_id ], array_column( $calls['wp_get_attachment_image'], 0 ) );
		$this->assertStringNotContainsString( 'srcset=', $calls['wp_get_attachment_image'][0][1] );
		$this->assertSame( $html, $calls['wp_get_attachment_image'][1][1] );
		$this->assertStringNotContainsString( 'data-nml-thumbnail-render', $html );
		$this->assertSame( [ [ $this->content_site_id, $html ] ], $calls['post_thumbnail_html'] );
		$this->assertCount( 1, $calls['wp_get_loading_optimization_attributes'] );
		$this->assertSame( $this->content_site_id, $calls['wp_get_loading_optimization_attributes'][0][0] );
	}

	/**
	 * Suppressing the content-site fetch keeps the featured image hidden.
	 */
	public function test_post_thumbnail_respects_content_site_suppression() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$content_site_id       = $this->content_site_id;
		$sites                 = [];

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter(
			'wp_get_attachment_image',
			static function ( $html ) use ( $content_site_id, &$sites ) {
				$site_id = get_current_blog_id();
				$sites[] = $site_id;

				return $content_site_id === $site_id ? '' : $html;
			}
		);

		$this->assertSame( '', get_the_post_thumbnail( $post_id, 'medium' ) );
		$this->assertSame( [ $content_site_id ], $sites );
	}

	/**
	 * Attachment image filters added and removed inside the media render take effect immediately.
	 */
	public function test_post_thumbnail_render_respects_filter_changes() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$media_site_id         = $this->media_site_id;
		$removed               = null;
		$calls                 = [];
		$old                   = static function ( $html ) {
			return $html . '<!-- old -->';
		};
		$added                 = static function ( $html ) use ( &$calls ) {
			$calls[] = get_current_blog_id();

			return $html . '<!-- added -->';
		};
		$attributes            = static function ( $attr ) use ( $media_site_id, $old, $added, &$removed ) {
			if ( get_current_blog_id() === $media_site_id ) {
				$removed = remove_filter( 'wp_get_attachment_image', $old );
				add_filter( 'wp_get_attachment_image', $added );
			}

			return $attr;
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter( 'wp_get_attachment_image', $old );
		add_filter( 'wp_get_attachment_image_attributes', $attributes );

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertTrue( $removed );
		$this->assertFalse( has_filter( 'wp_get_attachment_image', $old ) );
		$this->assertSame( 10, has_filter( 'wp_get_attachment_image', $added ) );
		$this->assertSame( [ $media_site_id ], $calls );
		$this->assertSame( 1, substr_count( $html, '<!-- added -->' ) );
		$this->assertStringNotContainsString( '<!-- old -->', $html );
	}

	/**
	 * Removing all attachment image filters in the media render stays in effect.
	 */
	public function test_post_thumbnail_render_respects_remove_all_image_filters() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$media_site_id         = $this->media_site_id;
		$calls                 = [];
		$mark                  = static function ( $html ) use ( &$calls ) {
			$calls[] = get_current_blog_id();

			return $html . '<!-- marked -->';
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter( 'wp_get_attachment_image', $mark );
		add_filter(
			'wp_get_attachment_image_attributes',
			static function ( $attr ) use ( $media_site_id ) {
				if ( get_current_blog_id() === $media_site_id ) {
					remove_all_filters( 'wp_get_attachment_image' );
				}

				return $attr;
			}
		);

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertFalse( has_filter( 'wp_get_attachment_image', $mark ) );
		$this->assertSame( [ $this->content_site_id ], $calls );
		$this->assertStringNotContainsString( '<!-- marked -->', $html );
	}

	/**
	 * Removing the attachment attribute filters mid-render cannot leak the loading marker.
	 */
	public function test_post_thumbnail_removes_marker_when_attribute_filters_are_removed() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$media_site_id         = $this->media_site_id;

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter(
			'wp_get_attachment_image_context',
			static function ( $context ) use ( $media_site_id ) {
				if ( get_current_blog_id() === $media_site_id ) {
					remove_all_filters( 'wp_get_attachment_image_attributes' );
				}

				return $context;
			}
		);

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringNotContainsString( 'data-nml-thumbnail-render', $html );
	}

	/**
	 * A same-image render nested inside a featured image runs its own image filters.
	 */
	public function test_post_thumbnail_same_attachment_can_render_inside_its_image_filter() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$media_site_id         = $this->media_site_id;
		$inner_html            = null;
		$mark                  = static function ( $html ) {
			return $html . '<!-- marked -->';
		};
		$attributes            = static function ( $attr ) use ( $media_site_id, $attachment_id, &$inner_html ) {
			if ( get_current_blog_id() === $media_site_id && ! isset( $attr['data-nested'] ) ) {
				$inner_html = wp_get_attachment_image( $attachment_id, 'medium', false, [ 'data-nested' => '1' ] );
			}

			return $attr;
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter( 'wp_get_attachment_image', $mark );
		add_filter( 'wp_get_attachment_image_attributes', $attributes );

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertSame( 1, substr_count( $html, '<!-- marked -->' ) );
		$this->assertStringEndsWith( '<!-- marked -->', $inner_html );
		$this->assertStringNotContainsString( 'wp-post-image', $inner_html );
	}

	/**
	 * A nested attachment rendered before featured image attributes uses its own loading policy.
	 */
	public function test_post_thumbnail_nested_image_keeps_its_loading_policy() {
		list( $attachment_id )       = $this->create_media_image();
		list( $other_attachment_id ) = $this->create_media_image();
		$post_id                     = self::factory()->post->create();
		$media_site_id               = $this->media_site_id;
		$content_site_id             = $this->content_site_id;
		$other_html                  = null;

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
		add_filter(
			'get_post_metadata',
			static function ( $value, $id, $key ) use ( $media_site_id, $attachment_id, $other_attachment_id, &$other_html ) {
				if ( get_current_blog_id() === $media_site_id && $attachment_id === $id && '_wp_attachment_image_alt' === $key ) {
					$other_html = wp_get_attachment_image( $other_attachment_id, 'medium' );
				}

				return $value;
			},
			10,
			3
		);
		add_filter(
			'wp_get_loading_optimization_attributes',
			static function ( $attr, $tag, $image, $context ) use ( $media_site_id, $content_site_id ) {
				if ( get_current_blog_id() === $content_site_id && 'the_post_thumbnail' === $context ) {
					return [ 'fetchpriority' => 'high' ];
				}
				if ( get_current_blog_id() === $media_site_id && 'wp_get_attachment_image' === $context ) {
					return [ 'loading' => 'lazy' ];
				}

				return [];
			},
			10,
			4
		);

		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertStringContainsString( 'fetchpriority="high"', $html );
		$this->assertStringNotContainsString( 'loading=', $html );
		$this->assertStringContainsString( 'loading="lazy"', $other_html );
		$this->assertStringNotContainsString( 'fetchpriority=', $other_html );
	}

	/**
	 * Loading attributes for a featured image come from the content site.
	 */
	public function test_post_thumbnail_loading_attributes_come_from_the_content_site() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$content_site_id       = $this->content_site_id;
		$eager                 = static function ( $loading_attrs ) use ( $content_site_id ) {
			// A theme setting on the content site loads this image eagerly.
			if ( get_current_blog_id() === $content_site_id ) {
				unset( $loading_attrs['loading'] );
				$loading_attrs['fetchpriority'] = 'high';
				$loading_attrs['decoding']      = 'sync';
			}

			return $loading_attrs;
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		add_filter( 'wp_get_loading_optimization_attributes', $eager );
		$html = get_the_post_thumbnail( $post_id, 'medium' );

		$this->assertStringContainsString( 'fetchpriority="high"', $html );
		$this->assertStringContainsString( 'decoding="sync"', $html );
		$this->assertStringNotContainsString( 'loading=', $html );
	}

	/**
	 * The first featured images in the main loop load eagerly, the first with high priority, and the rest lazily.
	 */
	public function test_main_loop_loads_only_the_first_featured_images_eagerly() {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the main query.
		$GLOBALS['wp_the_query'] = new WP_Query( $this->get_query_args( $this->create_posts_with_media_thumbnails( 4 ) ) );
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
		// phpcs:enable
		$this->reset_loading_optimization();

		$images = [];
		try {
			while ( have_posts() ) {
				the_post();
				$images[] = get_the_post_thumbnail( null, 'medium' );
			}
		} finally {
			wp_reset_postdata();
			$this->reset_loading_optimization();
		}

		$this->assertCount( 4, $images );
		$this->assertStringContainsString( 'fetchpriority="high"', $images[0] );
		$this->assertStringNotContainsString( 'loading=', $images[0] );
		$this->assertStringNotContainsString( 'loading=', $images[1] );
		$this->assertStringNotContainsString( 'fetchpriority=', $images[1] );
		$this->assertStringNotContainsString( 'loading=', $images[2] );
		$this->assertStringContainsString( 'loading="lazy"', $images[3] );
	}

	/**
	 * The initial fetch downsizes once on each site and the replacement downsizes on the media site.
	 */
	public function test_post_thumbnail_downsizes_on_expected_sites() {
		list( $attachment_id ) = $this->create_media_image();
		$post_id               = self::factory()->post->create();
		$passes                = [];
		$resizer               = static function ( $downsize, $id, $size ) use ( &$passes ) {
			$passes[] = get_current_blog_id();

			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 300, 225, true ];
		};

		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		add_filter( 'image_downsize', $resizer, 5, 3 );
		$html = get_the_post_thumbnail( $post_id, 'medium' );
		remove_filter( 'image_downsize', $resizer, 5 );

		$this->assertStringContainsString( 'src="https://resizer.example/' . $this->media_site_id . '/' . $attachment_id . '/medium"', $html );
		$this->assertSame( [ $this->content_site_id, $this->media_site_id, $this->media_site_id ], $passes );
	}

	/**
	 * A request on the media site renders featured images without switching.
	 */
	public function test_post_thumbnail_on_the_media_site_does_not_switch() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$this->on_media_site_request(
			function () use ( $attachment_id, $url ) {
				$post_id  = self::factory()->post->create();
				$switches = new \MockAction();
				set_post_thumbnail( $post_id, $attachment_id );

				add_action( 'switch_blog', [ $switches, 'action' ] );
				$html = get_the_post_thumbnail( $post_id, 'full' );
				remove_action( 'switch_blog', [ $switches, 'action' ] );

				$this->assertSame( 0, $switches->get_call_count() );
				$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $html );
			}
		);
	}

	/**
	 * Image downsizing for a media site ID runs on the media site without local lookups.
	 */
	public function test_image_downsize_runs_switched_and_skips_local_lookups() {
		global $wpdb;

		list( $attachment_id ) = $this->create_media_image();
		$medium_url            = $this->get_media_image_url( $attachment_id, 'medium' );
		$local_tables          = '/\b' . preg_quote( $wpdb->get_blog_prefix( $this->content_site_id ), '/' ) . '(posts|postmeta)\b/';
		$local_queries         = [];
		$query_logger          = static function ( $query ) use ( $local_tables, &$local_queries ) {
			if ( preg_match( $local_tables, $query ) ) {
				$local_queries[] = $query;
			}

			return $query;
		};

		add_filter( 'query', $query_logger );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'query', $query_logger );

		$this->assertSame( $medium_url, $image[0] );
		// Core checks wp_attachment_is_image() on the local site before any filter runs; nothing else may look locally.
		$this->assertLessThanOrEqual( 1, count( $local_queries ), implode( "\n", $local_queries ) );
	}

	/**
	 * A host resizer that preempts image_downsize builds the image on the media site.
	 *
	 * The resizer mimics the WordPress VIP one: it ignores the preempted value and returns false for
	 * anything that isn't an image on the current site.
	 */
	public function test_image_downsize_uses_host_resizer_on_media_site() {
		list( $attachment_id ) = $this->create_media_image();
		$resizer               = static function ( $downsize, $id, $size ) {
			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 300, 225, true ];
		};

		add_filter( 'image_downsize', $resizer, 5, 3 );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'image_downsize', $resizer, 5 );

		$this->assertSame( 'https://resizer.example/' . $this->media_site_id . '/' . $attachment_id . '/medium', $image[0] );
	}

	/**
	 * Image src callbacks that read the attachment run on the media site.
	 */
	public function test_image_src_callbacks_read_the_media_site() {
		list( $attachment_id ) = $this->create_media_image();
		$callback              = static function ( $image, $id ) {
			if ( $image && 'image/jpeg' === get_post_mime_type( $id ) ) {
				$image[0] = add_query_arg( 'mime', 'jpeg', $image[0] );
			}

			return $image;
		};

		add_filter( 'wp_get_attachment_image_src', $callback, 10, 2 );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'wp_get_attachment_image_src', $callback, 10 );

		$this->assertStringEndsWith( '-300x225.jpg?mime=jpeg', $image[0] );
	}

	/**
	 * A media site attachment that isn't an image falls back to its mime type icon from the media site.
	 */
	public function test_non_image_attachment_returns_media_site_icon() {
		$attachment_id = $this->create_media_document();
		$expected      = with_blog(
			$this->media_site_id,
			static function () use ( $attachment_id ) {
				return wp_get_attachment_image_src( $attachment_id, 'thumbnail', true );
			}
		);

		$this->assertNotFalse( $expected );
		$this->assertSame( $expected, wp_get_attachment_image_src( $attachment_id, 'thumbnail', true ) );
		$this->assertFalse( wp_get_attachment_image_src( $attachment_id, 'thumbnail' ) );
	}

	/**
	 * A local image that shares its ID with a media site document isn't returned for the media site ID.
	 */
	public function test_non_image_attachment_ignores_local_image_with_same_id() {
		$attachment_id = $this->create_media_document();
		$local_id      = self::factory()->attachment->create_object(
			[
				'file'           => '2020/01/local-image.jpg',
				'post_mime_type' => 'image/jpeg',
				'import_id'      => $attachment_id,
			]
		);

		$this->assertSame( $attachment_id, $local_id );
		$this->assertFalse( wp_get_attachment_image_src( $attachment_id, 'full' ) );
		$this->assertFalse( downsize_image( $attachment_id, 'full' ) );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * The downsizing helper downsizes an image on the site that stores it.
	 */
	public function test_downsize_image_uses_the_attachment_site() {
		list( $media_id )             = $this->create_media_image();
		list( $local_id, $local_url ) = $this->create_local_image( $media_id );
		$media_medium_url             = $this->get_media_image_url( $media_id, 'medium' );
		$filter                       = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};

		$media_image = downsize_image( $media_id, 'medium' );

		add_filter( 'network-media-library/is_media_site_attachment', $filter, 10, 2 );
		$local_image = downsize_image( $local_id, 'full' );
		remove_filter( 'network-media-library/is_media_site_attachment', $filter, 10 );

		$this->assertSame( $media_medium_url, $media_image[0] );
		$this->assertSame( $local_url, $local_image[0] );
		$this->assertFalse( downsize_image( 0 ) );
	}

	/**
	 * An image src lookup downsizes once on the content site, before any filter can stop it, and once on the media site.
	 *
	 * The VIP resizer ignores the value it gets, so the plugin's image_downsize callback runs last and the
	 * wp_get_attachment_image_src callback reuses its result.
	 */
	public function test_image_src_downsizes_once_on_each_site() {
		list( $attachment_id ) = $this->create_media_image();
		$passes                = [];
		$resizer               = static function ( $downsize, $id, $size ) use ( &$passes ) {
			$passes[] = get_current_blog_id();

			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 300, 225, true ];
		};
		$src_calls             = [];
		$src_filter            = static function ( $image ) use ( &$src_calls ) {
			$src_calls[] = get_current_blog_id();

			return $image;
		};

		add_filter( 'image_downsize', $resizer, 5, 3 );
		add_filter( 'wp_get_attachment_image_src', $src_filter );
		$image = wp_get_attachment_image_src( $attachment_id, 'medium' );
		remove_filter( 'wp_get_attachment_image_src', $src_filter );
		remove_filter( 'image_downsize', $resizer, 5 );

		$this->assertSame( 'https://resizer.example/' . $this->media_site_id . '/' . $attachment_id . '/medium', $image[0] );
		$this->assertSame( [ $this->content_site_id, $this->media_site_id ], $passes );
		$this->assertSame( [ $this->content_site_id, $this->media_site_id ], $src_calls );
	}

	/**
	 * The icon of a media site document downsizes once on the content site and twice on the media site.
	 *
	 * The plugin's image_downsize callback finds no image on the media site, and the image src callback calls
	 * wp_get_attachment_image_src() there for the icon, which downsizes again.
	 */
	public function test_document_icon_downsizes_once_on_the_content_site_and_twice_on_the_media_site() {
		$attachment_id = $this->create_media_document();
		$passes        = [];
		$resizer       = static function ( $downsize, $id, $size ) use ( &$passes ) {
			$passes[] = get_current_blog_id();

			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 150, 150, true ];
		};

		add_filter( 'image_downsize', $resizer, 5, 3 );
		$image = wp_get_attachment_image_src( $attachment_id, 'thumbnail', true );
		remove_filter( 'image_downsize', $resizer, 5 );

		$this->assertIsArray( $image );
		$this->assertSame( [ $this->content_site_id, $this->media_site_id, $this->media_site_id ], $passes );
	}

	/**
	 * Returns whether a resizer like the WordPress VIP one runs, and the content site queries per featured image.
	 *
	 * @return array[] Arguments.
	 */
	public function data_post_thumbnail_content_site_queries() {
		return [
			'without a resizer' => [ false, 2 ],
			'with a resizer'    => [ true, 3 ],
		];
	}

	/**
	 * Core looks up the missing attachment twice on a warm cache and a VIP-style resizer checks it again.
	 *
	 * @dataProvider data_post_thumbnail_content_site_queries
	 *
	 * @param bool $resize        Whether a resizer runs.
	 * @param int  $local_queries Expected content site queries.
	 */
	public function test_post_thumbnail_queries_on_a_warm_cache( $resize, $local_queries ) {
		list( $attachment_id ) = $this->create_media_image();
		$resizer               = static function ( $downsize, $id, $size ) {
			if ( ! wp_attachment_is_image( $id ) ) {
				return false;
			}

			return [ 'https://resizer.example/' . get_current_blog_id() . '/' . $id . '/' . $size, 300, 225, true ];
		};

		// Keep the post ID apart from the attachment ID, so the content site has no post with the attachment's ID.
		$post_id = self::factory()->post->create( [ 'import_id' => $attachment_id + 100000 ] );
		update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

		if ( $resize ) {
			add_filter( 'image_downsize', $resizer, 5, 3 );
		}

		get_the_post_thumbnail( $post_id, 'medium' );
		$queries = $this->count_queries(
			static function () use ( $post_id ) {
				get_the_post_thumbnail( $post_id, 'medium' );
			}
		);

		$this->assertSame(
			[
				'media' => 0,
				'local' => $local_queries,
			],
			$queries
		);
	}

	/**
	 * Featured images in the main loop are loaded from the media site in one batch.
	 */
	public function test_main_loop_featured_images_load_in_one_batch() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_main_loop' ] );
	}

	/**
	 * Featured images in a custom loop are loaded in one batch, even after core primed them on the local site.
	 */
	public function test_custom_loop_featured_images_load_in_one_batch() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_custom_loop' ] );
	}

	/**
	 * An outer loop's featured images are loaded in one batch when a child loop ends before the first one renders.
	 */
	public function test_outer_loop_featured_images_load_in_one_batch_after_a_child_loop() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_loop_with_child_loop' ] );
	}

	/**
	 * Featured images in a loop are loaded in one batch after its query runs again with other posts.
	 */
	public function test_loop_featured_images_load_in_one_batch_after_the_query_runs_again() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_loop_after_query_runs_again' ] );
	}

	/**
	 * Featured images of two loops running on one site load in one batch.
	 */
	public function test_running_loops_on_one_site_load_featured_images_in_one_batch() {
		$outer          = new WP_Query( $this->get_query_args( $this->create_posts_with_media_thumbnails( 2 ) ) );
		$inner          = new WP_Query( $this->get_query_args( $this->create_posts_with_media_thumbnails( 2 ) ) );
		$media_site_id  = $this->media_site_id;
		$media_switches = 0;
		$count          = static function ( $new_site_id, $old_site_id, $context ) use ( $media_site_id, &$media_switches ) {
			if ( 'switch' === $context && $media_site_id === (int) $new_site_id ) {
				++$media_switches;
			}
		};

		add_action( 'switch_blog', $count, 10, 3 );
		$html = '';
		while ( $outer->have_posts() ) {
			$outer->the_post();

			if ( 0 === $outer->current_post ) {
				while ( $inner->have_posts() ) {
					$inner->the_post();
					$html .= get_the_post_thumbnail( null, 'medium' );
				}
				$outer->reset_postdata();
			}

			$html .= get_the_post_thumbnail( null, 'medium' );
		}
		wp_reset_postdata();
		remove_action( 'switch_blog', $count );

		$this->assertSame( 4, substr_count( $html, 'alt="Alt ' ) );
		$this->assertSame( 9, $media_switches, 'One switch loads both loops, plus two switches per featured image.' );
	}

	/**
	 * A running loop is loaded only for featured images rendered on the site it runs on.
	 */
	public function test_running_loop_loads_only_on_its_own_site() {
		$query                 = new WP_Query( $this->get_query_args( $this->create_posts_with_media_thumbnails( 2 ) ) );
		$other_site_id         = self::factory()->blog->create();
		list( $attachment_id ) = $this->create_media_image();

		$query->the_post();

		$html = with_blog(
			$other_site_id,
			static function () use ( $attachment_id ) {
				$post_id = self::factory()->post->create();
				update_post_meta( $post_id, '_thumbnail_id', $attachment_id );

				return get_the_post_thumbnail( $post_id, 'medium' );
			}
		);

		$primed_elsewhere = ! empty( $query->network_media_library_thumbnail_post_ids );
		get_the_post_thumbnail( null, 'medium' );
		$primed_here = ! empty( $query->network_media_library_thumbnail_post_ids );

		while ( $query->have_posts() ) {
			$query->the_post();
		}
		wp_reset_postdata();

		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertFalse( $primed_elsewhere, 'A featured image on another site must not load the loop with that site\'s data.' );
		$this->assertTrue( $primed_here );
	}

	/**
	 * Featured images in a Query Loop block are loaded in one batch.
	 */
	public function test_query_loop_block_featured_images_load_in_one_batch() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_query_loop_block' ] );
	}

	/**
	 * Featured images in a Latest Posts block are loaded in one batch.
	 */
	public function test_latest_posts_block_featured_images_load_in_one_batch() {
		if ( ! is_wp_version_compatible( '7.1' ) ) {
			$this->markTestSkipped( 'The Latest Posts block renders through a loop from WordPress 7.1; earlier releases use foreach.' );
		}

		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_latest_posts_block' ] );
	}

	/**
	 * The public helper loads featured images for a list of posts in one batch.
	 */
	public function test_prime_post_thumbnail_caches_loads_posts_in_one_batch() {
		$this->assert_featured_images_load_in_one_batch( [ $this, 'render_primed_posts' ] );
	}

	/**
	 * Attachment helpers look up media site attachments on the media site.
	 */
	public function test_attachment_helpers_use_media_site() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$document_id                 = $this->create_media_document();

		with_blog(
			$this->media_site_id,
			static function () use ( $attachment_id ) {
				wp_update_post(
					[
						'ID'           => $attachment_id,
						'post_excerpt' => 'Canola in bloom',
					]
				);
			}
		);

		$this->assertFalse( wp_get_attachment_url( $attachment_id ), 'Core has no hook before its local lookup.' );
		$this->assertSame( $url, get_attachment_url( $attachment_id ) );
		$this->assertSame( 'Canola in bloom', get_attachment_caption( $attachment_id ) );
		$this->assertTrue( attachment_is_image( $attachment_id ) );
		$this->assertFalse( attachment_is_image( $document_id ) );
		$this->assertStringContainsString( 'srcset="', get_attachment_image( $attachment_id, 'medium' ) );
		$this->assertFalse( get_attachment_url( 0 ) );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );
	}

	/**
	 * Attachment helpers look up attachments the site marks as local on the local site.
	 */
	public function test_attachment_helpers_respect_local_attachments() {
		list( $media_id )             = $this->create_media_image();
		list( $local_id, $local_url ) = $this->create_local_image( $media_id );
		$filter                       = static function ( $is_media, $attachment_id ) use ( $local_id ) {
			return $local_id === $attachment_id ? false : $is_media;
		};

		$this->assertTrue( is_media_site_attachment( $local_id ) );

		add_filter( 'network-media-library/is_media_site_attachment', $filter, 10, 2 );
		$is_media = is_media_site_attachment( $local_id );
		$url      = get_attachment_url( $local_id );
		remove_filter( 'network-media-library/is_media_site_attachment', $filter, 10 );

		$this->assertFalse( $is_media );
		$this->assertSame( $local_url, $url );
		$this->assertFalse( is_media_site_attachment( 0 ) );
	}

	/**
	 * A custom logo from the media site is rendered on a content site.
	 */
	public function test_custom_logo_from_media_site() {
		list( $attachment_id, $url ) = $this->create_media_image();

		$this->update_media_meta( $attachment_id, '_wp_attachment_image_alt', 'Network logo' );
		set_theme_mod( 'custom_logo', $attachment_id );

		$html = get_custom_logo();

		$this->assertTrue( has_custom_logo() );
		$this->assertStringContainsString( '<a href="' . esc_url( home_url( '/' ) ) . '" class="custom-logo-link" rel="home">', $html );
		$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $html );
		$this->assertStringContainsString( 'class="custom-logo"', $html );
		$this->assertStringContainsString( 'alt="Network logo"', $html );
		$this->assertStringNotContainsString( 'loading=', $html );
	}

	/**
	 * A content site's custom logo renders from the media site when a media site request asks for it.
	 */
	public function test_custom_logo_of_a_content_site_from_a_media_site_request() {
		list( $attachment_id, $url ) = $this->create_media_image();
		$content_site_id             = $this->content_site_id;

		set_theme_mod( 'custom_logo', $attachment_id );

		$html = $this->on_media_site_request(
			static function () use ( $content_site_id ) {
				return get_custom_logo( $content_site_id );
			}
		);

		$this->assertStringContainsString( 'src="' . esc_url( $url ) . '"', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( get_home_url( $content_site_id, '/' ) ) . '"', $html );
	}

	/**
	 * A custom logo without alt text falls back to the content site's name.
	 */
	public function test_custom_logo_alt_falls_back_to_local_site_name() {
		list( $attachment_id ) = $this->create_media_image();

		update_option( 'blogname', 'Content Site' );
		set_theme_mod( 'custom_logo', $attachment_id );

		$this->assertStringContainsString( 'alt="Content Site"', get_custom_logo() );
	}

	/**
	 * A custom logo that isn't an image on the media site isn't rendered.
	 */
	public function test_custom_logo_that_is_not_an_image() {
		set_theme_mod( 'custom_logo', $this->create_media_document() );

		$this->assertFalse( has_custom_logo() );
		$this->assertSame( '', get_custom_logo() );
	}

	/**
	 * A PDF ID must not display a local image with the same ID.
	 */
	public function test_non_image_custom_logo_does_not_use_colliding_local_image() {
		$id = $this->create_media_document();
		$this->assertSame(
			$id,
			self::factory()->attachment->create(
				[
					'import_id'      => $id,
					'post_mime_type' => 'image/jpeg',
					'file'           => 'local-logo.jpg',
				]
			)
		);
		set_theme_mod( 'custom_logo', $id );

		// Isolate the logo filter from the image-source filter's own collision handling.
		$source_filter = 'Network_Media_Library\\filter_wp_get_attachment_image_src';
		remove_filter( 'wp_get_attachment_image_src', $source_filter, PHP_INT_MAX );
		try {
			$this->assertSame( '', get_custom_logo() );
		} finally {
			add_filter( 'wp_get_attachment_image_src', $source_filter, PHP_INT_MAX, 4 );
		}
	}

	/**
	 * An unusable shared logo keeps the preview target in the Customizer.
	 */
	public function test_unusable_shared_logo_keeps_customizer_placeholder() {
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		$manager = $GLOBALS['wp_customize'] ?? null;
		$preview = new \WP_Customize_Manager();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the Customizer preview.
		$GLOBALS['wp_customize'] = $preview;
		list( $id )              = $this->create_media_image();
		set_theme_mod( 'custom_logo', $id );
		add_filter( 'wp_get_attachment_image', '__return_empty_string' );
		$preview->start_previewing_theme();

		try {
			$this->assertStringContainsString( 'style="display:none;"', get_custom_logo() );
		} finally {
			$preview->stop_previewing_theme();
			remove_filter( 'wp_get_attachment_image', '__return_empty_string' );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the preview fixture.
			$GLOBALS['wp_customize'] = $manager;
		}
	}

	/**
	 * Asserts that rendering featured images loads them from the media site in one batch.
	 *
	 * Core can query the content site for a missing attachment twice and for its metadata once.
	 *
	 * @param callable $render Renders featured images for a list of posts; see render_main_loop().
	 */
	private function assert_featured_images_load_in_one_batch( callable $render ) {
		$two  = $this->count_featured_image_queries( $render, 2 );
		$five = $this->count_featured_image_queries( $render, 5 );

		$this->assertSame( $two['media'], $five['media'], 'Media site queries should not grow with the number of featured images.' );
		$this->assertLessThanOrEqual( 9, $five['local'] - $two['local'], 'Each featured image costs at most three content site queries.' );
	}

	/**
	 * Counts the media site and content site queries made while rendering featured images.
	 *
	 * @param callable $render Renders featured images for a list of posts.
	 * @param int      $count  Number of posts.
	 * @return int[] Number of queries, keyed by site: media or local.
	 */
	private function count_featured_image_queries( callable $render, $count ) {
		$post_ids = $this->create_posts_with_media_thumbnails( $count );
		$queries  = [];
		$measure  = function ( callable $callback ) use ( &$queries ) {
			$html = null;

			$queries = $this->count_queries(
				static function () use ( $callback, &$html ) {
					$html = $callback();
				}
			);

			return $html;
		};

		$html = $render( $post_ids, $measure );

		$this->assertSame( $count, substr_count( $html, 'alt="Alt ' ) );
		$this->assertSame( $this->content_site_id, get_current_blog_id() );

		return $queries;
	}

	/**
	 * Counts the media site and content site queries made while a callback runs.
	 *
	 * @param callable $callback Callback.
	 * @return int[] Number of queries, keyed by site: media or local.
	 */
	private function count_queries( callable $callback ) {
		global $wpdb;

		$prefixes = [
			'media' => $wpdb->get_blog_prefix( $this->media_site_id ),
			'local' => $wpdb->get_blog_prefix( $this->content_site_id ),
		];
		$queries  = [
			'media' => 0,
			'local' => 0,
		];
		$logger   = static function ( $query ) use ( $prefixes, &$queries ) {
			foreach ( $prefixes as $site => $prefix ) {
				if ( preg_match( '/\b' . preg_quote( $prefix, '/' ) . '[a-z_]+\b/', $query ) ) {
					++$queries[ $site ];
				}
			}

			return $query;
		};

		add_filter( 'query', $logger );
		try {
			$callback();
		} finally {
			remove_filter( 'query', $logger );
		}

		return $queries;
	}

	/**
	 * Resets the counters that core keeps for loading optimization attributes during a request.
	 */
	private function reset_loading_optimization() {
		wp_increase_content_media_count( - wp_increase_content_media_count( 0 ) );
		wp_high_priority_element_flag( true );
		wp_omit_loading_attr_threshold( true );
	}

	/**
	 * Renders featured images in the main loop.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_main_loop( array $post_ids, callable $measure ) {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the main query.
		$GLOBALS['wp_the_query'] = new WP_Query( $this->get_query_args( $post_ids ) );
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
		// phpcs:enable

		$html = $measure(
			static function () {
				$html = '';
				while ( have_posts() ) {
					the_post();
					$html .= get_the_post_thumbnail( null, 'medium' );
				}

				return $html;
			}
		);
		wp_reset_postdata();

		return $html;
	}

	/**
	 * Renders featured images in a custom loop that core primed on the local site, as blocks do.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_custom_loop( array $post_ids, callable $measure ) {
		$query = new WP_Query( $this->get_query_args( $post_ids ) );

		$html = $measure(
			static function () use ( $query ) {
				update_post_thumbnail_cache( $query );

				$html = '';
				while ( $query->have_posts() ) {
					$query->the_post();
					$html .= get_the_post_thumbnail( null, 'medium' );
				}

				return $html;
			}
		);
		wp_reset_postdata();

		return $html;
	}

	/**
	 * Renders featured images in a custom loop, after a child loop that ends before the first one.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_loop_with_child_loop( array $post_ids, callable $measure ) {
		$outer = new WP_Query( $this->get_query_args( $post_ids ) );
		// Keep the child post's ID away from the IDs that create_posts_with_media_thumbnails() picks.
		$child = new WP_Query( $this->get_query_args( [ self::factory()->post->create( [ 'import_id' => 900000 + count( $post_ids ) ] ) ] ) );

		$html = $measure(
			static function () use ( $outer, $child ) {
				$html = '';
				while ( $outer->have_posts() ) {
					$outer->the_post();

					if ( 0 === $outer->current_post ) {
						while ( $child->have_posts() ) {
							$child->the_post();
						}
						$outer->reset_postdata();
					}

					$html .= get_the_post_thumbnail( null, 'medium' );
				}

				return $html;
			}
		);
		wp_reset_postdata();

		return $html;
	}

	/**
	 * Renders featured images in a loop whose query ran and rendered other posts before.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_loop_after_query_runs_again( array $post_ids, callable $measure ) {
		$query = new WP_Query( $this->get_query_args( $this->create_posts_with_media_thumbnails( 2 ) ) );

		while ( $query->have_posts() ) {
			$query->the_post();
			get_the_post_thumbnail( null, 'medium' );
		}

		$query->query( $this->get_query_args( $post_ids ) );

		$html = $measure(
			static function () use ( $query ) {
				$html = '';
				while ( $query->have_posts() ) {
					$query->the_post();
					$html .= get_the_post_thumbnail( null, 'medium' );
				}

				return $html;
			}
		);
		wp_reset_postdata();

		return $html;
	}

	/**
	 * Renders featured images with the Query Loop block.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_query_loop_block( array $post_ids, callable $measure ) {
		$markup = sprintf(
			'<!-- wp:query {"queryId":1,"query":{"perPage":10,"postType":"post","order":"asc","orderBy":"date","inherit":false,"taxQuery":{"category":[%d]}}} -->' .
			'<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-featured-image {"sizeSlug":"medium"} /--><!-- /wp:post-template --></div>' .
			'<!-- /wp:query -->',
			$this->create_category_for_posts( $post_ids )
		);

		return $measure(
			static function () use ( $markup ) {
				return do_blocks( $markup );
			}
		);
	}

	/**
	 * Renders featured images with the Latest Posts block.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_latest_posts_block( array $post_ids, callable $measure ) {
		$markup = sprintf(
			'<!-- wp:latest-posts {"categories":[{"id":%d}],"postsToShow":10,"displayFeaturedImage":true,"featuredImageSizeSlug":"medium"} /-->',
			$this->create_category_for_posts( $post_ids )
		);

		return $measure(
			static function () use ( $markup ) {
				return do_blocks( $markup );
			}
		);
	}

	/**
	 * Renders featured images for posts primed with the public helper, outside a loop.
	 *
	 * @param int[]    $post_ids Post IDs.
	 * @param callable $measure  Runs a callback while counting queries.
	 * @return string Rendered HTML.
	 */
	private function render_primed_posts( array $post_ids, callable $measure ) {
		$posts = get_posts( $this->get_query_args( $post_ids ) );

		return $measure(
			static function () use ( $posts ) {
				prime_post_thumbnail_caches( $posts );

				$html = '';
				foreach ( $posts as $post ) {
					$html .= get_the_post_thumbnail( $post, 'medium' );
				}

				return $html;
			}
		);
	}

	/**
	 * Puts posts in a new category.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return int Category ID.
	 */
	private function create_category_for_posts( array $post_ids ) {
		$category_id = self::factory()->category->create();

		foreach ( $post_ids as $post_id ) {
			wp_set_post_categories( $post_id, [ $category_id ] );
		}

		return $category_id;
	}

	/**
	 * Returns query arguments that fetch the given posts in order.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return array Query arguments.
	 */
	private function get_query_args( array $post_ids ) {
		return [
			'post__in'       => $post_ids,
			'orderby'        => 'post__in',
			'posts_per_page' => -1,
		];
	}

	/**
	 * Creates content site posts whose featured images are uncached media site attachments.
	 *
	 * @param int $count Number of posts.
	 * @return int[] Post IDs.
	 */
	private function create_posts_with_media_thumbnails( $count ) {
		$attachment_ids = with_blog(
			$this->media_site_id,
			static function () use ( $count ) {
				$attachment_ids = [];
				for ( $i = 0; $i < $count; $i++ ) {
					$file          = '2024/01/batch-' . wp_generate_password( 8, false ) . '.jpg';
					$attachment_id = self::factory()->attachment->create_object(
						[
							'file'           => $file,
							'post_mime_type' => 'image/jpeg',
						]
					);
					wp_update_attachment_metadata(
						$attachment_id,
						[
							'width'  => 640,
							'height' => 480,
							'file'   => $file,
							'sizes'  => [
								'medium' => [
									'file'      => wp_basename( $file, '.jpg' ) . '-300x225.jpg',
									'width'     => 300,
									'height'    => 225,
									'mime-type' => 'image/jpeg',
								],
							],
						]
					);
					update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Alt ' . $i );
					clean_post_cache( $attachment_id );
					$attachment_ids[] = $attachment_id;
				}

				return $attachment_ids;
			}
		);

		$post_ids = [];
		foreach ( $attachment_ids as $attachment_id ) {
			// Keep post IDs apart from attachment IDs, so priming posts on the wrong site can't load the attachments.
			$post_id = self::factory()->post->create( [ 'import_id' => $attachment_id + 100000 ] );
			$this->assertSame( $attachment_id + 100000, $post_id );
			update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
			$post_ids[] = $post_id;
		}

		return $post_ids;
	}

	/**
	 * Runs a callback as if the request had started on the media site.
	 *
	 * @param callable $callback Callback.
	 * @return mixed The callback result.
	 */
	private function on_media_site_request( callable $callback ) {
		$content_site = $GLOBALS['current_blog'];

		switch_to_blog( $this->media_site_id );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a request on the media site.
		$GLOBALS['current_blog'] = get_site( $this->media_site_id );
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the simulated request site.
			$GLOBALS['current_blog'] = $content_site;
			restore_current_blog();
		}
	}

	/**
	 * Updates post meta on the media site.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @param mixed  $value    Meta value.
	 */
	private function update_media_meta( $post_id, $meta_key, $value ) {
		with_blog(
			$this->media_site_id,
			static function () use ( $post_id, $meta_key, $value ) {
				update_post_meta( $post_id, $meta_key, $value );
			}
		);
	}

	/**
	 * Returns an image URL computed on the media site.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $size          Image size.
	 * @return string Image URL.
	 */
	private function get_media_image_url( $attachment_id, $size ) {
		return with_blog(
			$this->media_site_id,
			static function () use ( $attachment_id, $size ) {
				return wp_get_attachment_image_url( $attachment_id, $size );
			}
		);
	}

	/**
	 * Creates an image attachment on the media site.
	 *
	 * @return array The attachment ID and its upload URL.
	 */
	private function create_media_image() {
		switch_to_blog( $this->media_site_id );
		try {
			$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			$this->assertIsInt( $attachment_id );

			return [ $attachment_id, wp_get_attachment_url( $attachment_id ) ];
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Creates a PDF attachment on the media site.
	 *
	 * @return int The attachment ID.
	 */
	private function create_media_document() {
		return with_blog(
			$this->media_site_id,
			static function () {
				return self::factory()->attachment->create_object(
					[
						'file'           => '2024/01/document.pdf',
						'post_mime_type' => 'application/pdf',
					]
				);
			}
		);
	}

	/**
	 * Creates an image attachment on the content site with an ID that differs from a media site ID.
	 *
	 * @param int $media_id Media site attachment ID to avoid.
	 * @return array The attachment ID and its upload URL.
	 */
	private function create_local_image( $media_id ) {
		do {
			$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			$this->assertIsInt( $attachment_id );
		} while ( $media_id === $attachment_id );

		return [ $attachment_id, wp_get_attachment_url( $attachment_id ) ];
	}
}
