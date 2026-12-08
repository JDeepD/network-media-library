<?php
/**
 * Common multisite test fixtures.
 *
 * @package network-media-library
 */

namespace Network_Media_Library\Tests;

use WP_Site;
use WP_UnitTestCase;

/**
 * Simulates requests originating on a content site with a separate media site.
 */
abstract class Multisite_Test_Case extends WP_UnitTestCase {

	/**
	 * The media site ID.
	 *
	 * @var int
	 */
	protected $media_site_id;

	/**
	 * The content site ID.
	 *
	 * @var int
	 */
	protected $content_site_id;

	/**
	 * The site that WordPress bootstrapped for PHPUnit.
	 *
	 * @var \WP_Site
	 */
	private $original_site;

	/**
	 * Creates two sites and sets the content site as the request origin.
	 */
	public function set_up() {
		parent::set_up();

		$this->media_site_id   = self::factory()->blog->create();
		$this->content_site_id = self::factory()->blog->create();
		$this->original_site   = $GLOBALS['current_blog'];

		$this->set_request_site( get_site( $this->content_site_id ) );

		add_filter( 'network-media-library/site_id', [ $this, 'get_media_site_id' ] );
	}

	/**
	 * Checks the request switch stack before WordPress tears down the test.
	 */
	public function tear_down() {
		remove_filter( 'network-media-library/site_id', [ $this, 'get_media_site_id' ] );

		try {
			$this->assertFalse( ms_is_switched(), 'The request left a switched blog on the stack.' );
			$this->assertSame( $this->content_site_id, get_current_blog_id(), 'The request did not return to the content site.' );
		} finally {
			$this->set_request_site( $this->original_site );
			parent::tear_down();
		}
	}

	/**
	 * Returns the test's media site ID.
	 *
	 * @return int The test's media site ID.
	 */
	public function get_media_site_id() {
		return $this->media_site_id;
	}

	/**
	 * Sets the current and original blog as if WordPress had bootstrapped on it.
	 *
	 * @param WP_Site $site The request site.
	 */
	protected function set_request_site( WP_Site $site ) {
		switch_to_blog( (int) $site->blog_id );

		// A request starts with an empty switch stack even when it starts on a subsite.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set the original blog for this simulated request.
		$GLOBALS['current_blog']       = $site;
		$GLOBALS['_wp_switched_stack'] = [];
		$GLOBALS['switched']           = false;
	}
}
