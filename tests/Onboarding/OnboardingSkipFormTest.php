<?php
/**
 * The no-JS "Skip" form ends onboarding on the same destination as the REST finish and skip.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Auth\AuthController;
use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;
use BuddyNext\Core\RedirectSettings;
use BuddyNext\Onboarding\OnboardingListener;
use BuddyNext\Spaces\SpaceInviteLinkService;
use BuddyNext\Spaces\SpaceService;

/**
 * Cards 10549957108 / 10550079463 review: one rule for every way out of onboarding.
 *
 * @covers \BuddyNext\Onboarding\OnboardingListener::handle_skip
 * @covers \BuddyNext\Onboarding\OnboardingService::completion_destination
 */
class OnboardingSkipFormTest extends \WP_UnitTestCase {

	/**
	 * After onboarding set to /welcome/.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		update_option( RedirectSettings::OPT_ONBOARDING, home_url( '/welcome/' ) );
	}

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	/**
	 * Submit the skip form as a member and return where it redirects.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	private function skip_as( int $user_id ): string {
		wp_set_current_user( $user_id );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bn_onboarding_skip' );
		$throw                = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $throw );
		try {
			( new OnboardingListener() )->handle_skip();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $throw );
		}

		return '';
	}

	/**
	 * Nothing remembered: the After onboarding setting.
	 *
	 * @return void
	 */
	public function test_skip_uses_the_after_onboarding_setting(): void {
		$this->assertSame( home_url( '/welcome/' ), $this->skip_as( self::factory()->user->create() ) );
	}

	/**
	 * A generic remembered page gives way to the setting.
	 *
	 * @return void
	 */
	public function test_skip_from_a_generic_page_uses_the_setting(): void {
		$u = self::factory()->user->create();
		AuthController::remember_signup_return( $u, PageRouter::people_url() );
		$this->assertSame( home_url( '/welcome/' ), $this->skip_as( $u ) );
	}

	/**
	 * A specific remembered page wins.
	 *
	 * @return void
	 */
	public function test_skip_from_a_deep_link_goes_back_there(): void {
		$u = self::factory()->user->create();
		AuthController::remember_signup_return( $u, home_url( '/spaces/book-club/' ) );
		$this->assertSame( home_url( '/spaces/book-club/' ), $this->skip_as( $u ) );
	}

	/**
	 * A pending Space invite comes first: the member is joined and lands in the Space.
	 *
	 * @return void
	 */
	public function test_skip_settles_a_pending_space_invite_first(): void {
		$owner    = self::factory()->user->create();
		$space_id = (int) ( new SpaceService() )->create( $owner, array( 'name' => 'Skip Space', 'slug' => 'skip-space', 'type' => 'private' ) );
		$token    = (string) ( new SpaceInviteLinkService() )->create( $space_id, $owner, '7d', 0 )['token'];
		$u        = self::factory()->user->create();
		update_user_meta( $u, SpaceInviteLinkService::PENDING_KEY, array( array( 'space_id' => $space_id, 'token' => $token, 'primed_at' => time() ) ) );
		AuthController::remember_signup_return( $u, home_url( '/spaces/book-club/' ) );

		$this->assertSame( PageRouter::space_url( $space_id ), $this->skip_as( $u ) );
		$this->assertSame( '', (string) get_user_meta( $u, SpaceInviteLinkService::PENDING_KEY, true ) );
	}
}
