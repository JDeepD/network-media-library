<?php
/**
 * Stand-in for the VIP files service callbacks.
 *
 * @package network-media-library
 */

/**
 * The parts of VIP's `A8C_Files` that read attachments on the current site.
 */
class A8C_Files {

	/**
	 * Resizes images through the files service, like VIP's `image_downsize` callback at priority 5.
	 *
	 * @param mixed        $ignore Unused.
	 * @param int          $id     Attachment ID.
	 * @param string|int[] $size   Image size.
	 * @return array|false Image data, or false.
	 */
	public function image_resize( $ignore, $id, $size ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the filter callback signature.
		if ( ! wp_attachment_is_image( $id ) || ! is_string( $size ) || 'full' === $size ) {
			return false;
		}

		$metadata               = wp_get_attachment_metadata( $id );
		list( $width, $height ) = wp_constrain_dimensions(
			$metadata['width'] ?? 0,
			$metadata['height'] ?? 0,
			(int) get_option( "{$size}_size_w" ),
			(int) get_option( "{$size}_size_h" )
		);

		return [ add_query_arg( 'w', $width, wp_get_attachment_url( $id ) ), $width, $height, true ];
	}

	/**
	 * Sets an Image block's width and height from the size named by its figure class.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @return string Rendered block HTML.
	 */
	public function fix_img_block_sizes( $block_content ) {
		$image = new WP_HTML_Tag_Processor( $block_content );
		if ( ! $image->next_tag( 'img' ) || ! preg_match( '/wp-image-(\d+)/', (string) $image->get_attribute( 'class' ), $id ) ) {
			return $block_content;
		}

		$figure = new WP_HTML_Tag_Processor( $block_content );
		if ( ! $figure->next_tag( 'figure' ) || ! preg_match( '/size-([^\s"]+)/', (string) $figure->get_attribute( 'class' ), $size ) || 'full' === $size[1] ) {
			return $block_content;
		}

		$metadata = wp_get_attachment_metadata( (int) $id[1] );
		if ( empty( $metadata['sizes'][ $size[1] ] ) ) {
			return $block_content;
		}

		$image->set_attribute( 'width', (string) $metadata['sizes'][ $size[1] ]['width'] );
		$image->set_attribute( 'height', (string) $metadata['sizes'][ $size[1] ]['height'] );

		return $image->get_updated_html();
	}
}
