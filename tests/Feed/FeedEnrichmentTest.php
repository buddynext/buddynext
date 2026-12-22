<?php
/**
 * Every feed surface must return an app-renderable shape, not raw rows.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\REST\Router;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Enrichment parity across /feed/home, /feed/explore, /users/{id}/feed and
 * /spaces/{id}/feed.
 *
 * The asymmetry these pin: enrich_items_for_rest() had exactly one call site
 * (home_feed), so three of the four feed surfaces returned raw hydrate() rows —
 * a bare author user_id, no content_html, no viewer_state. A native client had to
 * make N author lookups per screen and a second viewer-state round trip, and
 * could not render the post overflow menu at all. The method's own docblock
 * describes the fix in general terms while its @param quietly scoped it to
 * home_feed.
 *
 * It survived because nothing asserted shape. The suite covered status codes and
 * visibility; no test read an item's keys. So these assert the contract itself,
 * on every surface, rather than trusting one call site to stay put.
 *
 * @covers \BuddyNext\Feed\FeedController
 */
class FeedEnrichmentTest extends \WP_UnitTestCase {

	/**
	 * REST server for the request under test.
	 *
	 * @var WP_REST_Server
	 */
	private WP_REST_Server $server;

	/**
	 * The post author.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * A space the author posts into.
	 *
	 * @var int
	 */
	private int $space_id;

	/**
	 * Boot REST, create an author and a post on every surface.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		( new Router() )->register();
		do_action( 'rest_api_init' );

		$this->author = self::factory()->user->create();
		wp_set_current_user( $this->author );

		$posts = new PostService();
		$posts->create(
			$this->author,
			array(
				'content' => 'Hello **world**',
				'type'    => 'text',
			)
		);

		$spaces         = new SpaceService();
		$this->space_id = (int) $spaces->create(
			$this->author,
			array(
				'name' => 'Enrichment Space',
				'slug' => 'enrichment-space',
				'type' => 'open',
			)
		);
		$posts->create(
			$this->author,
			array(
				'content'  => 'In a space',
				'type'     => 'text',
				'space_id' => $this->space_id,
			)
		);
	}

	/**
	 * Reset the server.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Dispatch a feed route and return its items.
	 *
	 * @param string $route Route path.
	 * @return array<int,array<string,mixed>>
	 */
	private function items( string $route ): array {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', $route ) );

		$this->assertSame( 200, $response->get_status(), $route . ' must answer 200.' );

		$data  = (array) $response->get_data();
		$items = (array) ( $data['items'] ?? array() );

		$this->assertNotEmpty( $items, $route . ' returned no items — the fixture, not the contract, is wrong.' );

		return $items;
	}

	/**
	 * Assert one item carries the shape a native client renders from.
	 *
	 * @param array<string,mixed> $item  A feed item.
	 * @param string              $route The route it came from, for the message.
	 * @return void
	 */
	private function assertEnriched( array $item, string $route ): void {
		$this->assertArrayHasKey( 'author', $item, $route . ' must expand the author; a bare user_id forces N lookups per screen.' );
		$this->assertIsArray( $item['author'], $route . ' author must be an object.' );
		$this->assertArrayHasKey( 'display_name', $item['author'], $route . ' author needs a display_name.' );
		$this->assertArrayHasKey( 'avatar_url', $item['author'], $route . ' author needs an avatar_url.' );

		$this->assertArrayHasKey( 'content_html', $item, $route . ' must return formatted content; the app cannot run buddynext_format_content().' );

		$this->assertArrayHasKey( 'viewer_state', $item, $route . ' must carry viewer_state, or the app needs a second round trip per screen.' );
		foreach ( array( 'my_reaction', 'is_bookmarked', 'my_voted_option_id', 'can_edit', 'can_delete', 'can_pin', 'can_interact', 'can_comment' ) as $key ) {
			$this->assertArrayHasKey( $key, $item['viewer_state'], $route . ' viewer_state needs ' . $key . '.' );
		}
	}

	/**
	 * The surface that already worked — the baseline.
	 *
	 * @return void
	 */
	public function test_home_feed_is_enriched(): void {
		$this->assertEnriched( $this->items( '/buddynext/v1/feed/home' )[0], '/feed/home' );
	}

	/**
	 * Explore returned raw rows — the highest-traffic public surface.
	 *
	 * @return void
	 */
	public function test_explore_feed_is_enriched(): void {
		$this->assertEnriched( $this->items( '/buddynext/v1/feed/explore' )[0], '/feed/explore' );
	}

	/**
	 * The profile feed backs a default profile tab in the app.
	 *
	 * @return void
	 */
	public function test_profile_feed_is_enriched(): void {
		$this->assertEnriched( $this->items( '/buddynext/v1/users/' . $this->author . '/feed' )[0], '/users/{id}/feed' );
	}

	/**
	 * Every space screen reads this one.
	 *
	 * @return void
	 */
	public function test_space_feed_is_enriched(): void {
		$this->assertEnriched( $this->items( '/buddynext/v1/spaces/' . $this->space_id . '/feed' )[0], '/spaces/{id}/feed' );
	}

	/**
	 * Enrichment must survive a logged-out viewer.
	 *
	 * Explore is public, so it enriches with viewer 0. The author and content must
	 * still expand; only the viewer-relative block goes empty.
	 *
	 * @return void
	 */
	public function test_explore_feed_is_enriched_for_a_logged_out_viewer(): void {
		wp_set_current_user( 0 );

		$item = $this->items( '/buddynext/v1/feed/explore' )[0];

		$this->assertEnriched( $item, '/feed/explore (logged out)' );
		$this->assertFalse( $item['viewer_state']['is_bookmarked'], 'A logged-out viewer has bookmarked nothing.' );
		$this->assertFalse( $item['viewer_state']['can_edit'], 'A logged-out viewer can edit nothing.' );
		$this->assertNull( $item['viewer_state']['my_reaction'] );
	}

	/**
	 * The batch ceiling is reported, so the app can chunk on it.
	 *
	 * @return void
	 */
	public function test_viewer_state_reports_its_ceiling(): void {
		$response = $this->server->dispatch( $this->viewer_state_request( array( 1, 2 ) ) );
		$data     = (array) $response->get_data();

		$this->assertSame( 100, $data['max_ids'] );
		$this->assertFalse( $data['truncated'] );
		$this->assertSame( 2, $data['requested'] );
	}

	/**
	 * Over-sending is admitted, not swallowed.
	 *
	 * The bug this pins: the route sliced to 100 in silence, so a client that sent
	 * 150 ids got 100 answers with no indication — and the other fifty cards
	 * rendered as un-reacted and un-bookmarked, which looks like real state rather
	 * than a missing answer. A wrong answer that admits nothing is worse than an
	 * error.
	 *
	 * @return void
	 */
	public function test_viewer_state_says_when_it_truncates(): void {
		$response = $this->server->dispatch( $this->viewer_state_request( range( 1, 150 ) ) );
		$data     = (array) $response->get_data();

		$this->assertTrue( $data['truncated'], 'A truncated batch must say so, or the app mis-renders the remainder as real state.' );
		$this->assertSame( 150, $data['requested'] );
		$this->assertSame( 100, $data['returned'] );
	}

	/**
	 * The ceiling the app is told matches the ceiling the route enforces.
	 *
	 * Two sources for one number is how the app ends up chunking at the wrong size,
	 * so /app/config reads the route's constant rather than restating it.
	 *
	 * @return void
	 */
	public function test_config_ceiling_matches_the_route_ceiling(): void {
		$config = (array) $this->server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$state  = (array) $this->server->dispatch( $this->viewer_state_request( array( 1 ) ) )->get_data();

		$this->assertSame(
			$state['max_ids'],
			$config['limits']['viewer_state_max_ids'],
			'/app/config must advertise the ceiling /feed/viewer-state actually enforces.'
		);
	}

	/**
	 * Build a viewer-state request for a set of ids.
	 *
	 * @param array<int,int> $ids Post ids.
	 * @return WP_REST_Request
	 */
	private function viewer_state_request( array $ids ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/feed/viewer-state' );
		$request->set_param( 'post_ids', implode( ',', $ids ) );

		return $request;
	}

	/**
	 * The my_share field rides both the feed and the refresh route.
	 *
	 * The drift this pins: enrich and the batch route built viewer_state
	 * independently, and the batch route never carried my_share — so an app that
	 * re-polled state lost the un-share affordance on every card it refreshed. They
	 * now share one builder and cannot answer differently.
	 *
	 * @return void
	 */
	public function test_my_share_is_present_on_every_surface(): void {
		foreach (
			array(
				'/buddynext/v1/feed/home',
				'/buddynext/v1/feed/explore',
				'/buddynext/v1/users/' . $this->author . '/feed',
				'/buddynext/v1/spaces/' . $this->space_id . '/feed',
			) as $route
		) {
			$this->assertArrayHasKey(
				'my_share',
				$this->items( $route )[0]['viewer_state'],
				$route . ' must report whether the viewer shared the post, or the app cannot render un-share.'
			);
		}

		$state = (array) $this->server->dispatch( $this->viewer_state_request( array( 1 ) ) )->get_data();
		$this->assertArrayHasKey( 'my_share', $state['states'][1] ?? array(), 'The refresh route must carry my_share too.' );
	}

	/**
	 * The two builders agree field-for-field on the volatile block.
	 *
	 * The can_* fields are the deliberate exception: they are stable, so they ride the initial
	 * shape only and are not re-sent on every poll.
	 *
	 * @return void
	 */
	public function test_feed_and_refresh_agree_on_the_volatile_block(): void {
		$item      = $this->items( '/buddynext/v1/feed/home' )[0];
		$post_id   = (int) $item['id'];
		$refresh   = (array) $this->server->dispatch( $this->viewer_state_request( array( $post_id ) ) )->get_data();
		$refreshed = (array) ( $refresh['states'][ $post_id ] ?? array() );

		$volatile = $item['viewer_state'];
		unset( $volatile['can_edit'], $volatile['can_delete'], $volatile['can_pin'], $volatile['can_interact'], $volatile['can_comment'] );

		$this->assertSame(
			$volatile,
			$refreshed,
			'The feed and the refresh route must produce an identical volatile block; drift here silently changes a card on refresh.'
		);
	}

	/**
	 * The author may delete a post whose edit window has closed; another member may not.
	 * The app read Delete off can_edit, so a member lost it after an hour.
	 *
	 * @return void
	 */
	public function test_can_delete_outlives_the_edit_window(): void {
		global $wpdb;
		update_option( 'buddynext_post_edit_window', 60 );
		$route = '/buddynext/v1/users/' . $this->author . '/feed';
		$id    = (int) $this->items( $route )[0]['id'];
		$state = fn(): array => array_column( $this->items( $route ), 'viewer_state', 'id' )[ $id ];
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'id' => $id ) );
		wp_cache_flush();

		$this->assertFalse( $state()['can_edit'] );
		$this->assertTrue( $state()['can_delete'] );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( $state()['can_delete'] );
		$delete = new WP_REST_Request( 'DELETE', '/buddynext/v1/posts/' . $id );
		$this->assertSame( 403, $this->server->dispatch( $delete )->get_status() );

		wp_set_current_user( $this->author );
		$this->assertLessThan( 300, $this->server->dispatch( $delete )->get_status() );
	}

	/**
	 * The can_pin field answers what the pin route answers, on every surface.
	 *
	 * The author's own profile post: true, and the route pins it. The same post seen
	 * by another member: false, and the route refuses. A space post (profile-only
	 * pinning): false for its own author, and the route refuses.
	 *
	 * @return void
	 */
	public function test_can_pin_matches_the_pin_route(): void {
		$profile = $this->items( '/buddynext/v1/users/' . $this->author . '/feed' );
		$own     = current( array_filter( $profile, static fn( $i ) => empty( $i['space_id'] ) ) );
		$this->assertTrue( $own['viewer_state']['can_pin'], 'The author may pin their own profile post.' );

		$single = (array) $this->server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/posts/' . (int) $own['id'] ) )->get_data();
		$single = (array) ( $single['post'] ?? $single );
		$this->assertTrue( $single['viewer_state']['can_pin'] ?? null, 'The single-post read carries the same can_pin.' );

		$space = $this->items( '/buddynext/v1/spaces/' . $this->space_id . '/feed' )[0];
		$this->assertFalse( $space['viewer_state']['can_pin'], 'A space post is never pinnable.' );
		$refused = $this->server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/posts/' . (int) $space['id'] . '/pin' ) );
		$this->assertSame( 403, $refused->get_status(), 'The route refuses the space post the flag hid.' );

		$pinned = $this->server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/posts/' . (int) $own['id'] . '/pin' ) );
		$this->assertSame( 200, $pinned->get_status(), 'The route pins the post the flag offered.' );

		wp_set_current_user( self::factory()->user->create() );
		$other = current( array_filter( $this->items( '/buddynext/v1/users/' . $this->author . '/feed' ), static fn( $i ) => (int) $i['id'] === (int) $own['id'] ) );
		$this->assertFalse( $other['viewer_state']['can_pin'], 'Another member may not pin the author\'s post.' );
		$stranger = $this->server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/posts/' . (int) $own['id'] . '/pin' ) );
		$this->assertSame( 403, $stranger->get_status(), 'The route refuses the member the flag refused.' );
	}

	/**
	 * An administrator (a moderator of everything) on another member's post, and the
	 * author on a post that is not published, are refused by the flag and the route alike.
	 *
	 * @return void
	 */
	public function test_can_pin_is_false_for_an_admin_and_an_unpublished_post(): void {
		$own = current( array_filter( $this->items( '/buddynext/v1/users/' . $this->author . '/feed' ), static fn( $i ) => empty( $i['space_id'] ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$seen = current( array_filter( $this->items( '/buddynext/v1/users/' . $this->author . '/feed' ), static fn( $i ) => (int) $i['id'] === (int) $own['id'] ) );
		$this->assertFalse( $seen['viewer_state']['can_pin'], 'An admin may not pin a member\'s post.' );
		$this->assertSame( 403, $this->server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/posts/' . (int) $own['id'] . '/pin' ) )->get_status() );

		foreach ( array( 'draft', 'pending', 'scheduled' ) as $status ) {
			$this->assertNotNull( PostService::pin_refusal( array( 'status' => $status ) + $own, $this->author ), $status . ' is not pinnable.' );
		}
		$this->assertNull( PostService::pin_refusal( $own, $this->author ) );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'draft' ), array( 'id' => (int) $own['id'] ) );
		wp_cache_flush();
		wp_set_current_user( $this->author );
		$this->assertSame( 409, $this->server->dispatch( new WP_REST_Request( 'POST', '/buddynext/v1/posts/' . (int) $own['id'] . '/pin' ) )->get_status(), 'The route refuses the draft the flag refused.' );
	}

	/**
	 * A member banned from an open space reads its posts, and can_interact and can_comment
	 * say what the reaction and comment routes answer: yes before the ban, no after it.
	 *
	 * @return void
	 */
	public function test_can_interact_and_can_comment_match_the_routes_for_a_banned_member(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$route = '/buddynext/v1/spaces/' . $this->space_id . '/feed';
		$id    = (int) $this->items( $route )[0]['id'];
		$react = function () use ( $id ): int {
			$request = new WP_REST_Request( 'POST', '/buddynext/v1/reactions/toggle' );
			$request->set_body_params(
				array(
					'object_type' => 'post',
					'object_id'   => $id,
					'emoji'       => 'like',
				)
			);
			return $this->server->dispatch( $request )->get_status();
		};

		$state = $this->items( $route )[0]['viewer_state'];
		$this->assertTrue( $state['can_interact'] );
		$this->assertTrue( $state['can_comment'] );
		$this->assertLessThan( 300, $react() );

		buddynext_service( 'space_members' )->ban_from_space( $this->space_id, $member, $this->author );
		$state = $this->items( $route )[0]['viewer_state'];
		$this->assertFalse( $state['can_interact'] );
		$this->assertFalse( $state['can_comment'] );
		$this->assertSame( 403, $react() );

		// The ban is for that space only: the author's profile post keeps its buttons.
		$own = current( array_filter( $this->items( '/buddynext/v1/users/' . $this->author . '/feed' ), static fn( $i ) => empty( $i['space_id'] ) ) );
		$this->assertTrue( $own['viewer_state']['can_interact'] );

		// Nobody takes part in a post that is not published, and a guest never does.
		$this->assertFalse( PostService::viewer_can_interact( array( 'status' => 'pending' ), $this->author ) );
		$this->assertFalse( PostService::viewer_can_interact( $own, 0 ) );
	}

	/**
	 * The ban answer costs two queries for the page (memberships, bans), not one or two per space.
	 *
	 * @return void
	 */
	public function test_ban_lookup_does_not_grow_with_the_spaces_on_the_page(): void {
		$posts = new PostService();
		foreach ( array( 'a', 'b', 'c' ) as $slug ) {
			$space = (int) ( new SpaceService() )->create(
				$this->author,
				array(
					'name' => 'Ban ' . $slug,
					'slug' => 'ban-' . $slug,
					'type' => 'open',
				)
			);
			$posts->create(
				$this->author,
				array(
					'content'  => 'Post ' . $slug,
					'type'     => 'text',
					'space_id' => $space,
				)
			);
		}
		wp_set_current_user( self::factory()->user->create() );
		wp_cache_flush();

		$asked = 0;
		$count = static function ( $sql ) use ( &$asked ) {
			$asked += (int) str_contains( (string) $sql, 'bn_space_bans' );
			return $sql;
		};
		add_filter( 'query', $count );
		$items = $this->items( '/buddynext/v1/feed/explore' );
		remove_filter( 'query', $count );

		$this->assertGreaterThan( 2, count( array_unique( array_filter( array_column( $items, 'space_id' ) ) ) ), 'The page needs posts from several spaces.' );
		$this->assertSame( 2, $asked );
	}

	/**
	 * The my_share field is true once the viewer actually shares.
	 *
	 * Guards against a field that is present but always false — the shape
	 * assertions above would pass on a hardcoded default.
	 *
	 * @return void
	 */
	public function test_my_share_becomes_true_after_sharing(): void {
		$post_id = (int) $this->items( '/buddynext/v1/feed/home' )[0]['id'];

		$sharer = self::factory()->user->create();
		wp_set_current_user( $sharer );
		( new \BuddyNext\Feed\ShareService() )->share( $sharer, $post_id );

		$state = (array) $this->server->dispatch( $this->viewer_state_request( array( $post_id ) ) )->get_data();

		$this->assertTrue( $state['states'][ $post_id ]['my_share'], 'A shared post must report my_share true.' );
	}

	/**
	 * Pagination is DECLARED, not just read.
	 *
	 * The openapi.json document is generated from the route registry, so undeclared args are
	 * invisible: the feeds read cursor/per_page in their handlers while advertising
	 * nothing, and an app team reading route truth concludes they are unpaginated.
	 *
	 * @return void
	 */
	public function test_feed_routes_declare_their_pagination(): void {
		$routes = $this->server->get_routes( 'buddynext/v1' );

		foreach (
			array(
				'/buddynext/v1/feed/home',
				'/buddynext/v1/feed/explore',
				'/buddynext/v1/users/(?P<id>[\\d]+)/feed',
				'/buddynext/v1/spaces/(?P<id>[\\d]+)/feed',
			) as $route
		) {
			$this->assertArrayHasKey( $route, $routes, $route . ' must exist.' );
			$args = $routes[ $route ][0]['args'] ?? array();
			$this->assertArrayHasKey( 'cursor', $args, $route . ' must declare cursor, or the spec says it is unpaginated.' );
			$this->assertArrayHasKey( 'per_page', $args, $route . ' must declare per_page.' );
		}
	}

	/**
	 * A negative per_page is refused at the route, not passed to SQL.
	 *
	 * The min($per_page, 50) clamp had no floor, so a negative arrived at the query as a
	 * negative LIMIT.
	 *
	 * @return void
	 */
	public function test_negative_per_page_is_rejected(): void {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/feed/home' );
		$request->set_param( 'per_page', -5 );

		$this->assertSame( 400, $this->server->dispatch( $request )->get_status(), 'A negative per_page must be refused.' );
	}

	/**
	 * An over-large per_page is refused rather than silently reshaped.
	 *
	 * @return void
	 */
	public function test_oversized_per_page_is_rejected(): void {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/feed/home' );
		$request->set_param( 'per_page', 5000 );

		$this->assertSame( 400, $this->server->dispatch( $request )->get_status() );
	}

	/**
	 * The author object is real, not a placeholder.
	 *
	 * Guards against an enrichment that runs but resolves nothing — the shape
	 * assertions above would pass on empty strings.
	 *
	 * @return void
	 */
	public function test_enriched_author_resolves_the_real_member(): void {
		$expected = get_userdata( $this->author )->display_name;

		foreach (
			array(
				'/buddynext/v1/feed/home',
				'/buddynext/v1/feed/explore',
				'/buddynext/v1/users/' . $this->author . '/feed',
				'/buddynext/v1/spaces/' . $this->space_id . '/feed',
			) as $route
		) {
			$item = $this->items( $route )[0];
			$this->assertSame( $expected, $item['author']['display_name'], $route . ' must resolve the real author.' );
			$this->assertSame( $this->author, $item['author']['id'], $route . ' author id must match.' );
		}
	}
}
