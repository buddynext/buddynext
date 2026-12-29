<?php
/**
 * Every query arg BuddyNext adds to a URL is classed as one-shot or as content.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;

/**
 * A one-shot flag left off PageRouter::ONE_SHOT_ARGS makes a hub page look specific, so
 * it beats the owner's After login / After onboarding page (card 10553075011).
 *
 * @covers \BuddyNext\Core\PageRouter::without_noise_args
 * @covers \BuddyNext\Core\PageRouter::is_generic_destination
 */
class OneShotArgsTest extends \WP_UnitTestCase {

	/**
	 * Args that choose what a page shows (a filter, a tab, a page number, a recipient).
	 * They keep a URL specific.
	 */
	private const CONTENT_ARGS = array(
		'page', 'paged', 'mpage', 'filter', 'tab', 'subtab', 'type', 'sort', 'status', 'role', 'q', 's',
		'cursor', 'to', 'with', 'recipient', 'mention', 'member_type', 'post_id', 'edit_post', 'edit_cat',
		'v', 'ver', 'convs', 'log_status', 'log_page', 'inv_status', 'sus_page', 'jt_after',
		'bn_mtab', 'bn_stab', 'bn_cat', 'bn_admin', 'bn_folder', 'bn_files_page', 'bn_folder_page',
		'bn_space', 'bn_page', 'bn_trash', 'bn_subspaces', 'bn_sf_q', 'bn_section', 'bn_modlog',
		'bn_doc', 'bn_media', 'bn_after', 'step', 'orderby', 'space_id',
		'user_id', 'view', 'order', 'add_group', 'edit_type', 'period', 'date', 'bn_role', 'conversation', 'bn_q', 'invite_id', 'return_to',
		'utm_source', 'utm_medium', 'utm_campaign', // Links to our own store, never a hub page.
		'request_id', 'confirm_key', // Core's privacy confirmation link on wp-login.php, never a hub page.
	);

	/**
	 * Scan the plugin for keys passed to add_query_arg() and *_ARG constants.
	 *
	 * Shortcut: catches literal keys only (first arg or array keys); a key built at runtime is missed, so name new flags as literals.
	 *
	 * @return string[]
	 */
	private function added_args(): array {
		$keys = array();
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( BUDDYNEXT_DIR . 'includes' ) );
		$dirs = array( $it, new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( BUDDYNEXT_DIR . 'templates' ) ) );
		foreach ( $dirs as $files ) {
			foreach ( $files as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$src = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source scan.
				preg_match_all( "/add_query_arg\\(\\s*'([a-z_]+)'/", $src, $m );
				$keys = array_merge( $keys, $m[1] );
				preg_match_all( "/add_query_arg\\(\\s*array\\(([^)]*)\\)/", $src, $arr );
				foreach ( $arr[1] as $body ) {
					preg_match_all( "/'([a-z_]+)'\\s*=>/", $body, $k );
					$keys = array_merge( $keys, $k[1] );
				}
				preg_match_all( "/_ARG\\s*=\\s*'([a-z_]+)'/", $src, $c );
				$keys = array_merge( $keys, $c[1] );
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * A new arg must be classed, so it cannot silently make a URL non-generic.
	 *
	 * @return void
	 */
	public function test_every_added_arg_is_classed(): void {
		$unclassed = array_diff( $this->added_args(), PageRouter::ONE_SHOT_ARGS, self::CONTENT_ARGS );
		$this->assertSame( array(), array_values( $unclassed ), 'Add each to PageRouter::ONE_SHOT_ARGS (a flag) or CONTENT_ARGS here (chooses what the page shows).' );
	}

	/**
	 * No one-shot arg makes a hub page specific; a content arg still does.
	 *
	 * @return void
	 */
	public function test_one_shot_args_leave_a_hub_generic(): void {
		foreach ( PageRouter::ONE_SHOT_ARGS as $arg ) {
			$this->assertTrue( PageRouter::is_generic_destination( add_query_arg( $arg, 'x', PageRouter::activity_url() ) ), $arg );
		}
		$this->assertFalse( PageRouter::is_generic_destination( add_query_arg( 'type', 'coach', PageRouter::people_url() ) ) );
	}
}
