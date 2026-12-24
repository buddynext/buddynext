<?php
/**
 * The onboarding gate keeps the page the member asked for.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Auth\AuthController;
use BuddyNext\Core\PageRouter;
use BuddyNext\Onboarding\OnboardingListener;

/**
 * Card 10553075011: a member who logged in to reach a Space and had not finished
 * onboarding was sent to the wizard and never returned to the Space.
 *
 * @covers \BuddyNext\Onboarding\OnboardingListener::maybe_redirect_to_onboarding
 */
class OnboardingReturnTest extends \WP_UnitTestCase {

	/**
	 * Member who has not finished onboarding.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * A fresh member the gate applies to.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->user_id );
		// Grandfather cut-off before this member registered (see GatePrecedenceTest).
		update_option( 'buddynext_onboarding_gate_since', time() - HOUR_IN_SECONDS );
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
	}

	/**
	 * Restore the request.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$GLOBALS['wp']->request = '';
		set_query_var( 'bn_hub', '' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Turn the redirect into an exception so exit is never reached.
	 *
	 * @param string $location Redirect target.
	 * @return string
	 * @throws \RuntimeException Always.
	 */
	public function stop_redirect( $location ) {
		throw new \RuntimeException( (string) $location );
	}

	/**
	 * Run the gate on a page and return where it sent the member ('' = no redirect).
	 *
	 * @param string $request Request path.
	 * @return string
	 */
	private function gate_on( string $request, string $query = '' ): string {
		$GLOBALS['wp']->request = $request;
		set_query_var( 'bn_hub', strtok( $request, '/' ) ); // A real request has it from the rewrite rules.
		$saved                  = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/' . $request . '/' . ( '' !== $query ? '?' . $query : '' );
		try {
			( new OnboardingListener() )->maybe_redirect_to_onboarding();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			if ( null === $saved ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $saved;
			}
		}
		return '';
	}

	/**
	 * The page is kept through the wizard and handed back once, at the end.
	 *
	 * @return void
	 */
	public function test_the_requested_page_survives_the_wizard(): void {
		$this->assertSame( PageRouter::onboarding_url(), $this->gate_on( 'spaces/team' ), 'Fixture: the gate sends the member to the wizard.' );

		$fallback = PageRouter::activity_url();
		$this->assertSame( home_url( user_trailingslashit( 'spaces/team' ) ), AuthController::take_signup_return( $this->user_id, $fallback ) );
		$this->assertSame( $fallback, AuthController::take_signup_return( $this->user_id, $fallback ), 'Handed back once only.' );
	}

	/**
	 * The page is kept with its query: /members/?type=coach is a filtered directory, not the bare hub.
	 *
	 * @return void
	 */
	public function test_the_requested_page_keeps_its_query(): void {
		$this->gate_on( 'members', 'type=coach' );

		$this->assertSame( add_query_arg( 'type', 'coach', home_url( user_trailingslashit( 'members' ) ) ), AuthController::take_signup_return( $this->user_id, 'fallback' ) );
	}

	/**
	 * A link prefetch (instant.page, WP Rocket, Flying Pages) is not the member asking for the page.
	 *
	 * @return void
	 */
	public function test_a_prefetch_does_not_overwrite_the_destination(): void {
		AuthController::remember_signup_return( $this->user_id, home_url( '/spaces/team/' ) );
		$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
		try {
			$this->gate_on( 'members/someone' );
		} finally {
			unset( $_SERVER['HTTP_SEC_PURPOSE'] );
		}

		$this->assertSame( home_url( '/spaces/team/' ), AuthController::take_signup_return( $this->user_id, '' ) );
	}

	/**
	 * The front page is not a destination: it keeps an earlier remembered page.
	 *
	 * @return void
	 */
	public function test_the_front_page_is_not_remembered(): void {
		AuthController::remember_signup_return( $this->user_id, home_url( '/spaces/book-club/' ) );
		$this->gate_on( '' );

		$this->assertSame( home_url( '/spaces/book-club/' ), AuthController::take_signup_return( $this->user_id, '' ) );
	}

	/**
	 * The one-time "just signed in" arg does not make a hub page specific (card 10553075011):
	 * a generic first page gives way to the owner's After onboarding page.
	 *
	 * @return void
	 */
	public function test_signed_in_marker_on_a_hub_gives_way_to_the_owner_page(): void {
		$owner_page = home_url( '/welcome-aboard/' );
		update_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING, $owner_page );
		try {
			$this->gate_on( 'activity', \BuddyNext\Auth\SessionIssuer::FIRST_PAGE_ARG . '=x' );
			$this->assertSame( $owner_page, \BuddyNext\Onboarding\OnboardingService::completion_destination( $this->user_id ) );
		} finally {
			delete_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING );
		}
	}

	/**
	 * A deep link still wins with the marker on it, and the marker is not replayed.
	 *
	 * @return void
	 */
	public function test_signed_in_marker_on_a_deep_link_keeps_the_deep_link(): void {
		update_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING, home_url( '/welcome-aboard/' ) );
		try {
			$this->gate_on( 'spaces/team', \BuddyNext\Auth\SessionIssuer::FIRST_PAGE_ARG . '=x' );
			$this->assertSame( home_url( user_trailingslashit( 'spaces/team' ) ), \BuddyNext\Onboarding\OnboardingService::completion_destination( $this->user_id ) );
		} finally {
			delete_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING );
		}
	}
}
