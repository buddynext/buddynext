<?php
/**
 * The private-community REST gate.
 *
 * Private mode must lock the buddynext(-pro)/v1 data surface for guests while
 * keeping the two surfaces a BROWSER (not a member) has to fetch reachable:
 * the /auth/ surface so a guest can log in at all, and the /pwa/ app shell,
 * which the browser requests without credentials (manifest) or without a
 * nonce (service worker) — so a session gate 401s it even for logged-in
 * members (Basecamp 10180597390).
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PrivateCommunity;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Core\PrivateCommunity
 */
class PrivateCommunityGateTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( PrivateCommunity::OPTION );
		remove_all_filters( 'buddynext_private_community_can_access' );
		parent::tear_down();
	}

	/**
	 * Gate off: guests pass everywhere.
	 */
	public function test_gate_off_passes_guests(): void {
		wp_set_current_user( 0 );

		$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/members' ) );
		$this->assertNull( $result );
	}

	/**
	 * Gate on: guests are blocked on the data surface.
	 */
	public function test_gate_on_blocks_guest_data_routes(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/members' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'buddynext_private_community', $result->get_error_code() );
	}

	/**
	 * Gate on: a theme that asks the search and hashtag services directly gets nothing for a guest.
	 */
	public function test_gate_on_closes_direct_search_for_guests_only(): void {
		\BuddyNext\Core\Installer::run();
		$member = self::factory()->user->create();
		buddynext_service( 'search' )->index( 'post', 9901, 'Quillwort notes', 'Quillwort', $member );
		buddynext_service( 'hashtags' )->register( 'quillwort' );
		wp_cache_flush();
		$found = static fn(): array => array(
			array() !== buddynext_service( 'search' )->grouped_search( 'Quillwort', get_current_user_id() )['types'],
			array() !== buddynext_service( 'hashtags' )->autocomplete( 'quillwort' ),
		);
		wp_set_current_user( 0 );
		$this->assertSame( array( true, true ), $found(), 'an open community answers a guest' );

		update_option( PrivateCommunity::OPTION, true );
		$this->assertSame( array( false, false ), $found() );

		// A background job that runs a member's saved search has no signed-in visitor.
		$this->assertGreaterThan( 0, buddynext_service( 'search' )->search( 'Quillwort', 'post', 5, 1, $member )['total'] );
		wp_set_current_user( $member );
		$this->assertSame( array( true, true ), $found() );
	}

	/**
	 * Gate on: members pass.
	 */
	public function test_gate_on_passes_members(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( self::factory()->user->create() );

		$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/members' ) );
		$this->assertNull( $result );
	}

	/**
	 * Gate on: the auth surface stays reachable so a guest can log in.
	 */
	public function test_gate_on_keeps_auth_surface_open(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'POST', '/buddynext/v1/auth/login' ) );
		$this->assertNull( $result );
	}

	/**
	 * Gate on: the PWA app shell stays reachable — the browser fetches the
	 * manifest with NO credentials and the service worker with no nonce, so
	 * these requests are always anonymous to the gate. Blocking them logs a
	 * 401 console error on EVERY page for EVERY visitor, members included,
	 * and kills add-to-home-screen (Basecamp 10180597390). The routes serve
	 * only app-shell assets (name, icons, offline page), no member data.
	 */
	public function test_gate_on_keeps_pwa_app_shell_open(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		foreach ( array( '/buddynext/v1/pwa/manifest', '/buddynext/v1/pwa/sw', '/buddynext/v1/pwa/offline' ) as $route ) {
			$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', $route ) );
			$this->assertNull( $result, "{$route} must stay publicly fetchable under private mode." );
		}
	}

	/**
	 * Gate on: the native app's pre-sign-in handshake stays reachable. Both
	 * routes are documented public (developer guide, REST contract): the app
	 * themes its sign-in screen from them before it has credentials. Other /app
	 * routes stay gated.
	 */
	public function test_gate_on_keeps_the_app_handshake_open(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		$this->assertNull( PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) ) );
		$this->assertNull( PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'POST', '/buddynext/v1/app/strings' ) ) );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_status(), 'the real route answers a guest' );

		$other = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/app/configx' ) );
		$this->assertInstanceOf( \WP_Error::class, $other, 'a lookalike route stays gated' );
	}

	/**
	 * Gate on: a guest cannot bypass it by changing the route's case.
	 *
	 * WordPress dispatches routes case-insensitively (WP_REST_Server matches with
	 * the `i` flag), so /BuddyNext/v1/Spaces reaches the same __return_true
	 * controller /buddynext/v1/spaces does. A case-sensitive namespace test let the
	 * mixed-case path through as "not ours" — anonymous read of a private community
	 * (Zoho #41763). Every case variant must be gated.
	 */
	public function test_gate_on_blocks_mixed_case_data_routes(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		foreach ( array( '/BuddyNext/v1/Spaces', '/BUDDYNEXT/V1/SPACES', '/buddynext/v1/Spaces/Fields', '/BuddyNext-Pro/v1/Members' ) as $route ) {
			$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', $route ) );
			$this->assertInstanceOf( \WP_Error::class, $result, "{$route} (a case variant of a data route) must be gated." );
			$this->assertSame( 'buddynext_private_community', $result->get_error_code() );
		}
	}

	/**
	 * Gate on: an exempt surface stays open in ANY case — normalising the route
	 * without normalising the exempt prefixes would wrongly gate /BuddyNext/v1/Auth
	 * and lock a guest out of logging in.
	 */
	public function test_gate_on_keeps_mixed_case_auth_surface_open(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		foreach ( array( '/BuddyNext/v1/Auth/Login', '/BUDDYNEXT/V1/AUTH/NONCE', '/BuddyNext/v1/PWA/manifest' ) as $route ) {
			$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', $route ) );
			$this->assertNull( $result, "{$route} (a case variant of an exempt route) must stay reachable." );
		}
	}

	/**
	 * The exemption is the /pwa/ segment exactly — a lookalike prefix in the
	 * same namespace is still gated.
	 */
	public function test_pwa_lookalike_routes_stay_gated(): void {
		update_option( PrivateCommunity::OPTION, true );
		wp_set_current_user( 0 );

		$result = PrivateCommunity::gate_rest( null, null, new WP_REST_Request( 'GET', '/buddynext/v1/pwafake' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	/**
	 * A namespace owner can declare its own public routes.
	 *
	 * This is the seam Pro uses for its payment webhooks and guest-facing
	 * membership routes. Before it existed the exempt list was hardcoded in
	 * Free, which could never know what Pro registers — so a paid signup on a
	 * private community was 401'd at the gate and silently provisioned nothing.
	 */
	public function test_declared_routes_are_exempt(): void {
		update_option( PrivateCommunity::OPTION, true );

		$declare = static function ( array $exempt ): array {
			$exempt[] = '/buddynext-pro/v1/stripe/membership-webhook';

			return $exempt;
		};
		add_filter( 'buddynext_private_community_exempt_routes', $declare );

		$this->assertNull(
			PrivateCommunity::gate_rest( null, null, new \WP_REST_Request( 'POST', '/buddynext-pro/v1/stripe/membership-webhook' ) ),
			'A declared route must reach its own signature check.'
		);
		$this->assertInstanceOf(
			\WP_Error::class,
			PrivateCommunity::gate_rest( null, null, new \WP_REST_Request( 'GET', '/buddynext-pro/v1/members' ) ),
			'Declaring one route must not open the rest of the namespace.'
		);

		remove_filter( 'buddynext_private_community_exempt_routes', $declare );
	}

	/**
	 * Learnomy's private-academy toggle survives BuddyNext: the filter adds the
	 * community gate to Learnomy's value instead of replacing it.
	 */
	public function test_learnomy_gate_keeps_its_own_toggle(): void {
		$this->assertFalse( PrivateCommunity::require_login_for_learnomy( false ), 'Both off: public.' );
		$this->assertTrue( PrivateCommunity::require_login_for_learnomy( true ), 'Learnomy on, community public: gated.' );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertTrue( PrivateCommunity::require_login_for_learnomy( false ), 'Community private: gated.' );
	}

	/**
	 * Eventonomy 2.0.0 has the same two-filter wall as Learnomy and MediaVerse. One Private Community switch
	 * closes event pages, lists, REST, ICS and the embed through it, and adds to (never replaces) the
	 * wall Eventonomy's own setting can raise.
	 */
	public function test_eventonomy_wall_follows_the_switch_and_keeps_its_own(): void {
		PrivateCommunity::register();

		$this->assertFalse( (bool) apply_filters( 'evnm_require_login_for_content', false ), 'Both off: events stay public.' );
		$this->assertTrue( (bool) apply_filters( 'evnm_require_login_for_content', true ), 'Eventonomy\'s own wall is kept.' );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertTrue( (bool) apply_filters( 'evnm_require_login_for_content', false ), 'Private community: events are walled.' );
	}

	/**
	 * @dataProvider partner_walls
	 */
	public function test_partner_wall_follows_the_switch( string $partner ): void {
		PrivateCommunity::register();
		$member = self::factory()->user->create();

		$this->assertFalse( (bool) apply_filters( "{$partner}_require_login_for_content", false ), 'Both off: stays public.' );
		$this->assertTrue( (bool) apply_filters( "{$partner}_require_login_for_content", true ), 'The partner\'s own wall is kept.' );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertTrue( (bool) apply_filters( "{$partner}_require_login_for_content", false ), 'Private community: walled.' );

		wp_set_current_user( 0 );
		$this->assertFalse( (bool) apply_filters( "{$partner}_content_can_access", false, 0 ), 'A guest is refused.' );
		wp_set_current_user( $member );
		$this->assertTrue( (bool) apply_filters( "{$partner}_content_can_access", true, $member ), 'A member passes.' );
		add_filter( 'buddynext_private_community_can_access', '__return_false' );
		$this->assertFalse( (bool) apply_filters( "{$partner}_content_can_access", true, $member ), 'A membership plugin can still refuse.' );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function partner_walls(): array {
		return array(
			'Career Board' => array( 'wcb' ),
			'Listora'      => array( 'wb_listora' ),
		);
	}

	/**
	 * The apps end the session on a 401, so a signed-in member who is refused must get a 403.
	 */
	public function test_a_refused_member_gets_403_and_a_guest_401(): void {
		update_option( PrivateCommunity::OPTION, 1 );
		add_filter( 'buddynext_private_community_can_access', '__return_false' );
		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/spaces' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, PrivateCommunity::gate_rest( null, rest_get_server(), $request )->get_error_data()['status'] );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 403, PrivateCommunity::gate_rest( null, rest_get_server(), $request )->get_error_data()['status'] );
	}

	public function test_eventonomy_wall_lets_a_member_in_and_keeps_a_guest_out(): void {
		PrivateCommunity::register();
		update_option( PrivateCommunity::OPTION, 1 );
		$member = self::factory()->user->create();

		wp_set_current_user( 0 );
		$this->assertFalse( (bool) apply_filters( 'evnm_content_can_access', false, 0 ), 'A guest is refused.' );
		wp_set_current_user( $member );
		$this->assertTrue( (bool) apply_filters( 'evnm_content_can_access', true, $member ), 'A signed-in member passes.' );

		add_filter( 'buddynext_private_community_can_access', '__return_false' );
		$this->assertFalse( (bool) apply_filters( 'evnm_content_can_access', true, $member ), 'A membership plugin can still refuse.' );
	}

	public function test_a_held_member_is_kept_out_of_event_pages_while_the_community_is_private(): void {
		PrivateCommunity::register();
		$held   = self::factory()->user->create();
		$active = self::factory()->user->create();
		add_filter( 'buddynext_member_hold', static fn( $hold, $uid ) => (int) $uid === $held ? array( 'url' => home_url( '/hold/' ), 'code' => 'x', 'message' => 'x' ) : $hold, 10, 2 );

		update_option( PrivateCommunity::OPTION, 1 );
		wp_set_current_user( $held );
		$this->assertFalse( (bool) apply_filters( 'evnm_content_can_access', true, $held ), 'Held: events stay closed.' );
		$this->assertFalse( (bool) apply_filters( 'learnomy_content_can_access', true, $held ), 'Held: Learnomy stays closed too.' );
		wp_set_current_user( $active );
		$this->assertTrue( (bool) apply_filters( 'evnm_content_can_access', true, $active ), 'Not held: passes.' );

		delete_option( PrivateCommunity::OPTION );
		wp_set_current_user( $held );
		$this->assertTrue( (bool) apply_filters( 'evnm_content_can_access', true, $held ), 'A public community is not walled for anyone.' );
	}

	public function test_a_member_held_by_an_unverified_email_is_kept_out_of_event_pages_while_private(): void {
		PrivateCommunity::register();
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		update_option( PrivateCommunity::OPTION, 1 );
		$unverified = self::factory()->user->create();
		delete_user_meta( $unverified, 'buddynext_email_verified' );
		wp_update_user( array( 'ID' => $unverified, 'user_registered' => gmdate( 'Y-m-d H:i:s' ) ) );

		wp_set_current_user( $unverified );
		$this->assertFalse( (bool) apply_filters( 'evnm_content_can_access', true, $unverified ), 'An unverified email is a hold too.' );

		$verified = self::factory()->user->create();
		wp_set_current_user( $verified );
		update_user_meta( $verified, 'buddynext_email_verified', 1 );
		$this->assertTrue( (bool) apply_filters( 'evnm_content_can_access', true, $verified ), 'A verified member passes.' );

		delete_option( 'buddynext_email_verify' );
		delete_option( 'buddynext_verify_enforcement' );
	}

	/**
	 * WordPress's own user list and sitemap name blog writers only. A member who published another type stays hidden.
	 */
	public function test_core_user_lists_hide_members_who_do_not_write_the_blog(): void {
		register_post_type( 'bn_test_job', array( 'public' => true, 'show_in_rest' => true ) );
		$writer = self::factory()->user->create();
		$member = self::factory()->user->create();
		self::factory()->post->create( array( 'post_author' => $writer ) );
		self::factory()->post->create( array( 'post_author' => $member, 'post_type' => 'bn_test_job' ) );
		PrivateCommunity::register();
		wp_set_current_user( 0 );
		$listed  = static fn(): array => wp_list_pluck( rest_do_request( '/wp/v2/users' )->get_data(), 'id' );
		$status  = static fn( int $id ): int => rest_do_request( "/wp/v2/users/{$id}" )->get_status();
		$sitemap = static fn(): string => (string) wp_json_encode( ( new \WP_Sitemaps_Users() )->get_url_list( 1 ) );
		$address = wp_json_encode( get_author_posts_url( $member ) );

		$this->assertContains( $member, $listed(), 'Positive control: an open community lists the member.' );
		$this->assertStringContainsString( $address, $sitemap() );
		$this->assertSame( 200, $status( $member ) );

		update_option( PrivateCommunity::OPTION, true );
		$this->assertNotContains( $member, $listed() );
		$this->assertContains( $writer, $listed(), 'The blog stays public, with its writers.' );
		$this->assertStringNotContainsString( $address, $sitemap() );
		$this->assertSame( 401, $status( $member ) );
		$this->assertSame( 200, $status( $writer ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertContains( $member, $listed(), 'A signed-in member sees them.' );
		$this->assertSame( 200, $status( $member ) );
		unregister_post_type( 'bn_test_job' );
	}

	/**
	 * Link previews and feeds name the site, not the member, to a visitor. A blog writer keeps their name.
	 */
	public function test_link_previews_and_feeds_do_not_name_members(): void {
		register_post_type( 'bn_test_job', array( 'public' => true ) );
		$writer = self::factory()->user->create( array( 'display_name' => 'Wanda Writer' ) );
		$member = self::factory()->user->create( array( 'display_name' => 'Mia Member', 'user_url' => 'https://mia.example' ) );
		$blog   = self::factory()->post->create( array( 'post_author' => $writer ) );
		$job    = self::factory()->post->create( array( 'post_author' => $member, 'post_type' => 'bn_test_job' ) );
		PrivateCommunity::register();
		wp_set_current_user( 0 );
		$preview = static fn( int $id ): array => (array) get_oembed_response_data( $id, 600 );
		$feed    = function ( int $id ): string {
			$this->go_to( get_feed_link() );
			setup_postdata( $GLOBALS['post'] = get_post( $id ) );
			return (string) get_the_author();
		};

		$this->assertSame( 'Mia Member', $preview( $job )['author_name'], 'Positive control: an open community names the member.' );
		$this->assertSame( 'Mia Member', $feed( $job ) );
		$this->assertSame( 'https://mia.example', get_the_author_meta( 'url' ) );

		update_option( PrivateCommunity::OPTION, true );
		$this->assertSame( get_bloginfo( 'name' ), $preview( $job )['author_name'] );
		$this->assertSame( get_home_url(), $preview( $job )['author_url'] );
		$this->assertSame( get_bloginfo( 'name' ), $feed( $job ) );
		$this->assertSame( '', get_the_author_meta( 'url' ), 'The Atom feed prints the website.' );
		$this->assertSame( 'Wanda Writer', $preview( $blog )['author_name'], 'The blog stays public, with its writers.' );
		$this->assertSame( 'Wanda Writer', $feed( $blog ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'Mia Member', $preview( $job )['author_name'], 'A signed-in member sees them.' );
		wp_reset_postdata();
		unregister_post_type( 'bn_test_job' );
	}
}
