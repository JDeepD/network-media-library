<?php
/**
 * Tests for the admin media hooks.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

/**
 * Admin media tests.
 */
class Test_Admin extends Multisite_Test_Case {

	/**
	 * The media modal attachment query switches to the media site.
	 */
	public function test_query_attachments_ajax_action_switches_to_media_site() {
		do_action( 'wp_ajax_query-attachments' );

		try {
			$this->assertSame( $this->media_site_id, get_current_blog_id() );
		} finally {
			restore_current_blog();
		}
	}
}
