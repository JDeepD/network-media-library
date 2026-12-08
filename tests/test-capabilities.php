<?php
/**
 * Tests for cross-site media capabilities.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

/**
 * Media capability tests.
 */
class Test_Capabilities extends Multisite_Test_Case {

	/**
	 * A content site author can upload on the media site for this request.
	 */
	public function test_map_meta_cap_grants_upload_files_to_content_site_author() {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->assertFalse( is_user_member_of_blog( $user_id, $this->media_site_id ) );

		switch_to_blog( $this->media_site_id );
		try {
			$this->assertSame( [ 'exist' ], map_meta_cap( 'upload_files', $user_id ) );
			$this->assertTrue( user_can( $user_id, 'upload_files' ) );
		} finally {
			restore_current_blog();
		}
	}
}
