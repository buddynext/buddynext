<?php
/**
 * BuddyNext never deletes MediaVerse content itself (owner, 2026-12-04).
 *
 * An album delete - a member's own, or the albums of a deleted Space - goes
 * through MediaVerse's door, DELETE /mvs/v1/albums/{id}, so MediaVerse's
 * permission rules, item cleanup and hooks apply. The tests stand in a
 * recording route for the engine and fail if BuddyNext calls wp_delete_post()
 * on the album itself.
 *
 * @package BuddyNext\Tests\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\Galleries;
use BuddyNext\Media\MediaController;
use WP_Error;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Media\MediaClient::delete_album
 * @covers \BuddyNext\Media\MediaController::delete_album
 * @covers \BuddyNext\Media\SpaceAlbumListener
 */
class MediaVerseDeleteDoorTest extends \WP_UnitTestCase {

	/**
	 * Calls the stand-in MediaVerse route received: [ album id, acting user ].
	 *
	 * @var array<int,array{0:int,1:int}>
	 */
	private array $door_calls = array();

	/**
	 * Post ids BuddyNext tried to wp_delete_post().
	 *
	 * @var int[]
	 */
	private array $wp_deletes = array();

	/**
	 * Users MediaVerse refuses.
	 *
	 * @var int[]
	 */
	private array $refuse = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! post_type_exists( 'mvs_album' ) ) {
			register_post_type( 'mvs_album', array( 'public' => true ) );
		}
		add_filter( 'pre_delete_post', array( $this, 'record_wp_delete' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_delete_post', array( $this, 'record_wp_delete' ), 10 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Record, and block, any wp_delete_post() on an album.
	 *
	 * @param mixed    $check Short-circuit value.
	 * @param \WP_Post $post  Post.
	 * @return mixed
	 */
	public function record_wp_delete( $check, $post ) {
		if ( 'mvs_album' === $post->post_type ) {
			$this->wp_deletes[] = (int) $post->ID;
			return false;
		}
		return $check;
	}

	/**
	 * Stand in MediaVerse's album route. It records and does not delete, so any
	 * wp_delete_post() seen is BuddyNext's own.
	 */
	private function install_door(): void {
		$GLOBALS['wp_rest_server'] = null;
		add_action(
			'rest_api_init',
			function (): void {
				register_rest_route(
					'mvs/v1',
					'/albums/(?P<id>[\d]+)',
					array(
						'methods'             => 'DELETE',
						'permission_callback' => '__return_true',
						'callback'            => function ( WP_REST_Request $r ) {
							$this->door_calls[] = array( (int) $r['id'], get_current_user_id() );
							if ( in_array( get_current_user_id(), $this->refuse, true ) ) {
								return new WP_Error( 'mvs_forbidden', 'You do not have permission to delete this album.', array( 'status' => 403 ) );
							}
							return new \WP_REST_Response( null, 204 );
						},
					)
				);
			}
		);
		rest_get_server();
	}

	private function delete_request( int $album_id ) {
		$request = new WP_REST_Request( 'DELETE', '/buddynext/v1/me/albums/' . $album_id );
		$request->set_param( 'id', $album_id );
		return ( new MediaController() )->delete_album( $request );
	}

	public function test_member_album_delete_goes_through_mediaverse(): void {
		$this->install_door();
		$member = self::factory()->user->create();
		$album  = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $member ) );
		wp_set_current_user( $member );

		$response = $this->delete_request( $album );

		$this->assertNotWPError( $response );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertSame( array( array( $album, $member ) ), $this->door_calls, 'MediaVerse was asked, as the member.' );
		$this->assertSame( array(), $this->wp_deletes, 'BuddyNext must not wp_delete_post a MediaVerse album.' );
	}

	public function test_mediaverse_refusal_reaches_the_member(): void {
		$this->install_door();
		$member       = self::factory()->user->create();
		$album        = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $member ) );
		$this->refuse = array( $member );
		wp_set_current_user( $member );

		$response = $this->delete_request( $album );

		$this->assertWPError( $response );
		$this->assertSame( 'mvs_forbidden', $response->get_error_code() );
		$this->assertSame( array(), $this->wp_deletes );
	}

	public function test_without_the_mediaverse_route_the_delete_is_refused_not_done(): void {
		$GLOBALS['wp_rest_server'] = null;
		$member = self::factory()->user->create();
		$album  = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $member ) );
		wp_set_current_user( $member );

		$response = $this->delete_request( $album );

		$this->assertWPError( $response );
		$this->assertSame( 'bn_album_delete_unavailable', $response->get_error_code() );
		$this->assertSame( 503, $response->get_error_data()['status'] );
		$this->assertSame( array(), $this->wp_deletes );
		$this->assertNotNull( get_post( $album ) );
	}

	public function test_deleting_a_space_asks_mediaverse_for_its_albums_as_the_deleter(): void {
		$this->install_door();
		$owner   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$creator = self::factory()->user->create();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Door Space', 'slug' => 'door-space', 'type' => 'open' ) );
		$album   = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $creator ) );
		update_post_meta( $album, Galleries::SPACE_META, $space );
		wp_set_current_user( 0 ); // A background job: no current user.

		do_action( 'buddynext_space_deleted', $space, $owner );

		$this->assertSame( array( array( $album, $owner ) ), $this->door_calls, 'MediaVerse judged the member who deleted the Space.' );
		$this->assertSame( 0, get_current_user_id(), 'The acting user is restored.' );
		$this->assertSame( array(), $this->wp_deletes );
	}

	public function test_a_space_owner_deleting_their_space_gets_mediaverse_to_remove_its_albums(): void {
		$this->install_door();
		$owner   = self::factory()->user->create();
		$creator = self::factory()->user->create();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Owner Space', 'slug' => 'owner-space', 'type' => 'open' ) );
		$album   = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $creator ) );
		update_post_meta( $album, Galleries::SPACE_META, $space );
		wp_set_current_user( $owner );

		$this->assertTrue( buddynext_service( 'spaces' )->delete( $space, $owner ) );

		$this->assertSame( array( array( $album, $owner ) ), $this->door_calls, 'MediaVerse was asked as the owner, never as user 0.' );
		$this->assertSame( array(), $this->wp_deletes );
	}

	private function get_album_as( int $album, int $viewer ) {
		wp_set_current_user( $viewer );
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/albums/' . $album );
		$request->set_param( 'id', $album );
		return ( new MediaController() )->get_album( $request );
	}

	public function test_an_album_mediaverse_keeps_is_untied_and_closed(): void {
		$this->install_door();
		$owner   = self::factory()->user->create();
		$creator = self::factory()->user->create();
		$former  = self::factory()->user->create();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Kept Space', 'slug' => 'kept-space', 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space, $former );
		$album        = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $creator ) );
		$this->refuse = array( $owner );
		update_post_meta( $album, Galleries::SPACE_META, $space );
		wp_set_current_user( $owner );

		$this->assertTrue( buddynext_service( 'spaces' )->delete( $space, $owner ) );

		$this->assertNotNull( get_post( $album ), 'MediaVerse kept it; BuddyNext did not delete it.' );
		$this->assertSame( array(), $this->wp_deletes );
		$this->assertSame( 0, Galleries::album_space( $album ), 'Untied from the dead space id, so no later space inherits it.' );
		$this->assertTrue( metadata_exists( 'post', $album, Galleries::SPACE_META ), 'Still marked a space album.' );
		$this->assertSame( array(), Galleries::space_albums( $space, $owner ), 'A space with the old id lists nothing.' );
		$this->assertSame( array(), Galleries::user_albums( $creator, $creator ), 'Never lands on the creator profile.' );
		foreach ( array( 0 => 'guest', $former => 'former member', $owner => 'former owner', $creator => 'creator' ) as $viewer => $who ) {
			$this->assertFalse( Galleries::can_view_album( $album, (int) $viewer ), "Closed to the $who." );
		}
		foreach ( array( 0, $former, $owner ) as $viewer ) {
			$this->assertWPError( $this->get_album_as( $album, $viewer ), 'The album route 404s.' );
		}
		$this->assertNotWPError( $this->get_album_as( $album, $creator ), 'Its creator still reaches their own album, as MediaVerse lets them.' );
	}

	/**
	 * Static guard: BuddyNext code deletes no post, attachment or MediaVerse row
	 * it does not own. Demo data (its own) and the installer (its own pages) are
	 * the only callers allowed.
	 */
	public function test_no_bn_code_deletes_partner_posts_or_rows(): void {
		$allow = array( 'Demo/DemoDataService.php', 'Core/Installer.php' );
		$roots = array_filter(
			array(
				dirname( __DIR__, 2 ) . '/includes',
				dirname( __DIR__, 3 ) . '/buddynext-pro/includes',
			),
			'is_dir'
		);

		$hits = array();
		foreach ( $roots as $root ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$rel = ltrim( substr( $file->getPathname(), strlen( $root ) ), '/' );
				foreach ( file( $file->getPathname() ) as $n => $line ) {
					$code = preg_replace( '#^\s*(//|\*|/\*).*#', '', $line );
					$bad  = preg_match( '/\bwp_(delete_post|delete_attachment|trash_post)\s*\(/', $code ) && ! in_array( $rel, $allow, true );
					// Raw SQL against a MediaVerse table.
					$bad = $bad || preg_match( '/\b(DELETE|UPDATE|TRUNCATE)\b[^;]*\bmvs_/i', $code );
					// Meta deletes on MediaVerse posts may only remove BuddyNext's own keys.
					$bad = $bad || ( preg_match( '/\bdelete_(post_meta|metadata)\s*\(/', $code ) && preg_match( '/\$album|mvs_/', $code ) && ! preg_match( '/SPACE_META|[\'"]_?bn_/', $code ) );
					if ( $bad ) {
						$hits[] = basename( $root ) . ':' . $rel . ':' . ( $n + 1 );
					}
				}
			}
		}

		$this->assertSame( array(), $hits, 'BuddyNext must delete partner content through the partner door (MediaClient::delete_album, the repo trash), never directly.' );
	}
}
