<?php
/**
 * Tests for the member-facing Media + Albums REST controller.
 *
 * These exercise the 1.0.3 profile media uploads + albums feature against the
 * STUBBED WPMediaVerse engine that tests/bootstrap.php aliases in. With the stub
 * the engine container resolves nothing, so MediaClient::upload()/repo()/albums()/
 * privacy() all return null and every endpoint must hit its graceful-degradation
 * path rather than fatal. Engine-backed success paths are intentionally NOT
 * asserted here because they require a real engine.
 *
 * @package BuddyNext\Tests\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\Galleries;
use BuddyNext\Media\MediaController;
use BuddyNext\REST\Router;
use ReflectionMethod;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Media + Albums controller behaviour against the stubbed engine.
 *
 * @covers \BuddyNext\Media\MediaController
 */
class MediaControllerTest extends \WP_UnitTestCase {

	/**
	 * Controller under test.
	 *
	 * @var MediaController
	 */
	private MediaController $controller;

	/**
	 * A logged-in member id.
	 *
	 * @var int
	 */
	private int $member;

	/**
	 * Fresh controller + member per test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->controller = new MediaController();
		$this->member     = self::factory()->user->create();
	}

	/**
	 * The Space albums route says whether another page exists, so the Load more button reaches every album.
	 */
	public function test_space_albums_report_whether_another_page_exists(): void {
		if ( ! post_type_exists( 'mvs_album' ) ) {
			register_post_type( 'mvs_album', array( 'public' => true ) ); // The engine owns this type; the route only reads it.
		}
		$space = buddynext_service( 'spaces' )->create( $this->member, array( 'name' => 'Album Space', 'slug' => 'album-space-paging', 'type' => 'open' ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_title' => 'A' . $i ) );
			update_post_meta( $album, Galleries::SPACE_META, $space );
		}
		wp_set_current_user( $this->member );

		$page = function ( int $n ) use ( $space ): array {
			$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space . '/albums' );
			$request->set_param( 'id', $space );
			$request->set_param( 'page', $n );
			$request->set_param( 'per_page', 2 );
			return $this->controller->list_space_albums( $request )->get_data();
		};

		$this->assertCount( 2, $page( 1 )['albums'] );
		$this->assertTrue( $page( 1 )['has_more'], 'Five albums, two a page: more follow page 1.' );
		$this->assertTrue( $page( 2 )['has_more'] );
		$this->assertCount( 1, $page( 3 )['albums'] );
		$this->assertFalse( $page( 3 )['has_more'], 'The last page says so.' );
	}

	/**
	 * With "Only organisers can create albums" on, a member may still add to an album, and the read says so. Edit stays
	 * with the maker, and someone outside the Space may do neither.
	 */
	public function test_an_album_says_who_may_add_apart_from_who_may_edit(): void {
		if ( ! post_type_exists( 'mvs_album' ) ) {
			register_post_type( 'mvs_album', array( 'public' => true ) );
		}
		$owner   = self::factory()->user->create();
		$outside = self::factory()->user->create();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Curated', 'slug' => 'curated-albums', 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space, $this->member );
		\BuddyNext\Spaces\SpaceFieldRegistry::instance()->save_for_space( $space, array( 'album_creators' => 'admins' ), $owner );
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $owner ) );
		update_post_meta( $album, Galleries::SPACE_META, $space );

		$read = function ( int $user ) use ( $album ): array {
			wp_set_current_user( $user );
			$request = new WP_REST_Request( 'GET', '/buddynext/v1/albums/' . $album );
			$request->set_param( 'id', $album );
			$request->set_param( 'per_page', 1 );
			$data = $this->controller->get_album( $request )->get_data();
			return array( $data['can_add'], $data['is_owner'] );
		};

		$this->assertFalse( Galleries::can_create_space_album( $space, $this->member ), 'The switch is on.' );
		$this->assertSame( array( true, false ), $read( $this->member ), 'A member adds and does not edit.' );
		$this->assertSame( array( true, true ), $read( $owner ) );
		$this->assertSame( array( false, false ), $read( $outside ), 'Not a member of the Space.' );
	}

	/**
	 * An album title with an apostrophe or a dash reaches the screen as the characters typed, not as HTML entities.
	 */
	public function test_space_album_titles_are_plain_text_not_entities(): void {
		if ( ! post_type_exists( 'mvs_album' ) ) {
			register_post_type( 'mvs_album', array( 'public' => true ) );
		}
		$space = buddynext_service( 'spaces' )->create( $this->member, array( 'name' => 'Title Space', 'slug' => 'title-space-albums', 'type' => 'open' ) );
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_title' => "Sam's weekend - a <b>trip</b> -- done" ) );
		update_post_meta( $album, Galleries::SPACE_META, $space );

		$title = Galleries::space_albums( $space, $this->member )[0]['title'];

		$this->assertStringNotContainsString( '&#', $title );
		$this->assertStringNotContainsString( '<b>', $title );
		$this->assertStringContainsString( 'Sam', $title );
		$this->assertStringContainsString( "Sam's weekend", $title, 'The apostrophe is the one the member typed, not a curly one.' );
		$this->assertStringContainsString( ' -- done', $title, 'Two hyphens stay two hyphens, not a long dash.' );
	}

	// ── Viewer Delete and tile Remove: one trash route, one rule ───────────────

	/**
	 * The engine's two capabilities decide, for both the delete and its usage check.
	 */
	public function test_trash_follows_the_engine_capabilities(): void {
		// No role: MediaVerse grants these caps to roles, and the role table outlives a test run.
		$user = self::factory()->user->create_and_get( array( 'role' => '' ) );
		$this->assertFalse( \BuddyNext\Media\MediaClient::can_trash( $user->ID, $user->ID ), 'Own media, capability revoked.' );

		$user->add_cap( 'delete_mvs_medias' );
		$this->assertTrue( \BuddyNext\Media\MediaClient::can_trash( $user->ID, $user->ID ), 'Own media.' );
		$this->assertFalse( \BuddyNext\Media\MediaClient::can_trash( $this->member, $user->ID ), 'Somebody else\'s media.' );

		$user->add_cap( 'delete_others_mvs_medias' );
		$this->assertTrue( \BuddyNext\Media\MediaClient::can_trash( $this->member, $user->ID ), 'Delegated moderator.' );
	}

	/**
	 * A moderator must not learn the name of a secret space through the usage check.
	 */
	public function test_usage_hides_a_secret_space_from_a_moderator_outside_it(): void {
		$owner = self::factory()->user->create();
		$space = buddynext_service( 'spaces' )->create(
			$owner,
			array(
				'name' => 'Hidden Space',
				'slug' => 'hidden-space-usage',
				'type' => 'secret',
			)
		);
		$album = self::factory()->post->create( array( 'post_title' => 'Secret Album' ) );
		update_post_meta( $album, Galleries::SPACE_META, $space );

		$services = new class( $this->member, $album ) {
			/**
			 * Set up.
			 *
			 * @param int $author Media author.
			 * @param int $album  Album holding the media.
			 */
			public function __construct( private int $author, private int $album ) {}

			/**
			 * Media author.
			 *
			 * @return int
			 */
			public function get_author(): int {
				return $this->author;
			}

			/**
			 * Albums holding the media.
			 *
			 * @return int[]
			 */
			public function albums_for_media(): array {
				return array( $this->album );
			}
		};
		$swap     = static fn( $resolved, $key ) => in_array( $key, array( 'media_repository', 'albums', 'album_service' ), true ) ? $services : $resolved;
		add_filter( 'buddynext_media_service', $swap, 10, 2 );

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/me/media/5/usage' );
		$request->set_param( 'media_id', 5 );

		$author = get_user_by( 'id', $this->member );
		$author->add_cap( 'delete_mvs_medias' );
		wp_set_current_user( $this->member );
		$this->assertCount( 1, $this->controller->media_usage( $request )->get_data()['space_albums'], 'The owner is warned.' );

		$moderator = self::factory()->user->create_and_get();
		$moderator->add_cap( 'delete_others_mvs_medias' );
		wp_set_current_user( $moderator->ID );
		$this->assertSame( array(), $this->controller->media_usage( $request )->get_data()['space_albums'], 'Outside the space.' );

		remove_filter( 'buddynext_media_service', $swap, 10 );
	}

	// ── Graceful degradation: engine stubbed, services resolve to null ─────────

	/**
	 * Upload reports the engine is unavailable rather than fataling on a null
	 * upload service.
	 */
	public function test_upload_returns_503_when_engine_unavailable(): void {
		wp_set_current_user( $this->member );

		$result = $this->controller->upload_own_media( new WP_REST_Request( 'POST', '/buddynext/v1/me/media' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_media_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	/**
	 * Uploading follows the owner's "Who can upload media" choice (upload_mvs_media).
	 */
	public function test_upload_needs_the_upload_capability(): void {
		wp_set_current_user( $this->member );
		// MediaVerse grants the capability per role on activation; grant it here.
		$allow = static function ( array $caps ): array {
			$caps['upload_mvs_media'] = true;
			return $caps;
		};
		add_filter( 'user_has_cap', $allow );
		$this->assertTrue( $this->controller->require_upload(), 'A member whose role may upload is let through.' );
		remove_filter( 'user_has_cap', $allow );

		$deny = static function ( array $caps ): array {
			$caps['upload_mvs_media'] = false;
			return $caps;
		};
		add_filter( 'user_has_cap', $deny );
		$result = $this->controller->require_upload();
		remove_filter( 'user_has_cap', $deny );

		$this->assertTrue( \BuddyNext\Media\MediaClient::available(), 'The test bootstrap stubs the engine.' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'upload_not_allowed', $result->get_error_code() );
		$this->assertFalse( \BuddyNext\Media\MediaClient::can_upload( 0 ), 'Guests never upload.' );
	}

	/**
	 * Delete reports the engine is unavailable when the media repository is
	 * absent (the guard fires before any ownership check).
	 */
	public function test_delete_returns_503_when_engine_unavailable(): void {
		wp_set_current_user( $this->member );

		$request = new WP_REST_Request( 'DELETE', '/buddynext/v1/me/media/123' );
		$request->set_param( 'media_id', 123 );

		$result = $this->controller->delete_own_media( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_media_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	/**
	 * Album creation reports albums are unavailable when the album service is
	 * absent (this guard runs before the title-required validation).
	 */
	public function test_create_album_returns_503_when_engine_unavailable(): void {
		wp_set_current_user( $this->member );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/albums' );
		$request->set_param( 'title', 'My album' );

		$result = $this->controller->create_album( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_albums_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	/**
	 * The media list endpoint degrades to an empty, well-formed 200 response
	 * (no engine = no media, not an error) so the grid renders an empty state.
	 */
	public function test_list_user_media_degrades_to_empty_response(): void {
		wp_set_current_user( $this->member );

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member . '/media' );
		$request->set_param( 'id', $this->member );

		$response = $this->controller->list_user_media( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( '', $data['html'] );
		$this->assertSame( array(), $data['ids'] );
	}

	/**
	 * The album list endpoint degrades to an empty 200 response when the
	 * mvs_album CPT is not registered (engine absent).
	 */
	public function test_list_user_albums_degrades_to_empty_response(): void {
		wp_set_current_user( $this->member );

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member . '/albums' );
		$request->set_param( 'id', $this->member );

		$response = $this->controller->list_user_albums( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['albums'] );
	}

	// ── Input validation independent of the engine ────────────────────────────

	/**
	 * Adding items to an owned album with no media ids is rejected with a clear
	 * validation error. A real mvs_album post (owned by the member) clears the
	 * owner gate so the empty-media check is reached.
	 */
	public function test_add_album_items_requires_media_ids(): void {
		wp_set_current_user( $this->member );

		$album_id = self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->member,
				'post_status' => 'publish',
			)
		);

		$request = new WP_REST_Request( 'POST', "/buddynext/v1/me/albums/{$album_id}/items" );
		$request->set_param( 'id', $album_id );
		// No media_ids param.

		$result = $this->controller->add_album_items( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_album_no_media', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	// ── Album existence / ownership gates ─────────────────────────────────────

	/**
	 * GET /albums/{id} for an id that is not an mvs_album returns a privacy-safe
	 * 404 (existence is not disclosed).
	 */
	public function test_get_album_returns_404_for_non_album_id(): void {
		wp_set_current_user( $this->member );

		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );

		$request = new WP_REST_Request( 'GET', "/buddynext/v1/albums/{$post_id}" );
		$request->set_param( 'id', $post_id );

		$result = $this->controller->get_album( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_album_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	/**
	 * An album write op against an id that is not an mvs_album fails the owner
	 * gate with a 404 before any engine work.
	 */
	public function test_album_write_returns_404_for_non_album_id(): void {
		wp_set_current_user( $this->member );

		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );

		$request = new WP_REST_Request( 'POST', "/buddynext/v1/me/albums/{$post_id}/items" );
		$request->set_param( 'id', $post_id );
		$request->set_param( 'media_ids', array( 1, 2, 3 ) );

		$result = $this->controller->add_album_items( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'bn_album_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	// ── Privacy mapping (post vocabulary → engine vocabulary) ─────────────────

	/**
	 * A post's audience becomes the media level MediaVerse enforces for that same
	 * audience, never a wider one.
	 *
	 * The must-not-happen half matters most: followers-only and connections-only
	 * used to become `members` (every signed-in member), a space post's media
	 * became `public` (the upload route did not know `space_members`), and an
	 * unknown word became `public`.
	 */
	public function test_sanitize_privacy_maps_post_vocabulary_to_engine(): void {
		if ( ! is_callable( array( '\\WPMediaVerse\\Services\\PrivacyService', 'map_external_privacy' ) ) ) {
			$this->markTestSkipped( 'Needs MediaVerse 2.6.2 or later.' );
		}

		$method = new ReflectionMethod( MediaController::class, 'sanitize_privacy' );

		$this->assertSame( 'public', $method->invoke( $this->controller, 'public' ) );
		$this->assertSame( 'followers', $method->invoke( $this->controller, 'followers' ) );
		$this->assertSame( 'friends', $method->invoke( $this->controller, 'connections' ) );
		$this->assertSame( 'space', $method->invoke( $this->controller, 'space_members' ) );
		$this->assertSame( 'space', $method->invoke( $this->controller, 'space' ) );
		$this->assertSame( 'private', $method->invoke( $this->controller, 'private' ) );
		$this->assertSame( 'private', $method->invoke( $this->controller, '' ), 'No choice sent: private until its post gives it an audience.' );

		foreach ( array( 'followers', 'connections', 'space_members', 'private', 'nonsense', 'PUBLIC ' ) as $word ) {
			$level = $method->invoke( $this->controller, $word );
			$this->assertNotSame( 'members', $level, $word . ' must not open to every member.' );
			if ( 'PUBLIC ' !== $word ) {
				$this->assertNotSame( 'public', $level, $word . ' must not become public.' );
			}
		}
		$this->assertSame( 'private', $method->invoke( $this->controller, 'nonsense' ), 'An unknown word is private.' );

		// The upload route, the post-privacy sync and the repair command share one answer.
		foreach ( array( 'public', 'followers', 'connections', 'space_members', 'private', 'nonsense' ) as $word ) {
			$this->assertSame( \BuddyNext\Bridges\WPMediaVerseBridge::media_privacy_for_post( $word ), $method->invoke( $this->controller, $word ), $word );
		}
	}

	// ── Auth: unauthenticated requests are rejected by the route guard ────────

	/**
	 * Unauthenticated writes are rejected with 401 by the require_auth
	 * permission callback (verified through the real REST dispatch).
	 */
	public function test_unauthenticated_writes_are_rejected(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		( new Router() )->register();
		do_action( 'rest_api_init' );

		wp_set_current_user( 0 );

		$upload = $wp_rest_server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/me/media' ) );
		$this->assertSame( 401, $upload->get_status() );

		$album = $wp_rest_server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/me/albums' ) );
		$this->assertSame( 401, $album->get_status() );

		$wp_rest_server = null;
	}

	/**
	 * Guests can read a member's albums the way they read the member's public
	 * photos: the Albums tab used to call these routes, get 401, and say "No
	 * albums yet." Each album still answers to its own privacy in the handler,
	 * and a profile the guest may not see hides its albums (404), as
	 * /users/{id}/spaces does.
	 */
	public function test_guests_reach_album_reads_but_not_a_hidden_profile(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		( new Router() )->register();
		do_action( 'rest_api_init' );

		wp_set_current_user( 0 );

		$list = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member . '/albums' ) );
		$this->assertSame( 200, $list->get_status(), 'a guest must not get 401 on a public profile' );

		$missing = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/albums/987654' ) );
		$this->assertSame( 404, $missing->get_status(), 'the single-album read is open to guests and 404s what they may not see' );

		buddynext_service( 'privacy' )->set_preference( $this->member, 'profile_visibility', 'private' );
		$hidden = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member . '/albums' ) );
		$this->assertSame( 404, $hidden->get_status() );

		$wp_rest_server = null;
	}
}
