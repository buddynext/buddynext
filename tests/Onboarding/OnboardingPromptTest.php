<?php
/**
 * Onboarding invites, it does not trap (owner decision, card 10611334554).
 *
 * On a page a plugin opted out of the onboarding redirect
 * (buddynext_onboarding_should_redirect returns false) an unfinished member gets a
 * small "Finish setting up your profile" prompt with Continue and Not now instead
 * of nothing. Not now hides it for a day; a finished member never sees it. Every
 * wizard step offers "Skip for now", the notifications step included.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Onboarding\OnboardingListener;

/**
 * Finish-setup prompt and the notifications step's Skip.
 *
 * @covers \BuddyNext\Onboarding\OnboardingListener::maybe_redirect_to_onboarding
 * @covers \BuddyNext\Onboarding\OnboardingListener::handle_snooze
 */
class OnboardingPromptTest extends \WP_UnitTestCase {

	/**
	 * Member who has not finished onboarding.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * An unfinished member on a page that opted out of the redirect.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->user_id );
		update_option( 'buddynext_onboarding_gate_since', time() - HOUR_IN_SECONDS );
		update_option( 'buddynext_2fa_required', 'none' );
		add_filter( 'buddynext_onboarding_should_redirect', '__return_false' );
		remove_all_actions( 'wp_footer' );
	}

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'buddynext_onboarding_should_redirect', '__return_false' );
		delete_option( 'buddynext_2fa_required' );
		unset( $_REQUEST['_wpnonce'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Run the gate and return what the page footer prints.
	 *
	 * @return string
	 */
	private function footer(): string {
		( new OnboardingListener() )->maybe_redirect_to_onboarding();
		ob_start();
		do_action( 'wp_footer' );
		return (string) ob_get_clean();
	}

	/**
	 * The precondition: this member IS held by onboarding.
	 *
	 * @return void
	 */
	public function test_the_member_has_not_finished_onboarding(): void {
		$this->assertTrue( buddynext_service( 'onboarding' )->is_required_for( $this->user_id ) );
	}

	/**
	 * An opted-out page shows the prompt, with Continue to the wizard and Not now.
	 *
	 * @return void
	 */
	public function test_an_opted_out_page_invites_the_member_to_finish(): void {
		$html = $this->footer();

		$this->assertStringContainsString( 'Finish setting up your profile', $html );
		$this->assertStringContainsString( 'href="' . esc_url( \BuddyNext\Core\PageRouter::onboarding_url() ) . '"', $html, 'Continue opens the wizard.' );
		$this->assertStringContainsString( 'value="bn_onboarding_snooze"', $html, 'Not now is a real form post.' );
		$this->assertStringContainsString( 'aria-labelledby="bn-ob-prompt-title"', $html );
	}

	/**
	 * A page can hold the prompt (buddynext_onboarding_show_prompt); the next
	 * page shows it again.
	 *
	 * @return void
	 */
	public function test_a_page_can_hold_the_prompt(): void {
		$hold = static fn() => false;
		add_filter( 'buddynext_onboarding_show_prompt', $hold );
		$held = $this->footer();
		remove_filter( 'buddynext_onboarding_show_prompt', $hold );

		$this->assertStringNotContainsString( 'Finish setting up your profile', $held );
		$this->assertStringContainsString( 'Finish setting up your profile', $this->footer(), 'The next page shows it.' );
	}

	/**
	 * Not now hides the prompt for a day, then it comes back.
	 *
	 * @return void
	 */
	public function test_not_now_hides_the_prompt_for_a_day(): void {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bn_onboarding_snooze' );
		$throw                = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $throw );
		try {
			( new OnboardingListener() )->handle_snooze();
		} catch ( \RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage(), 'Not now goes back to a page.' );
		} finally {
			remove_filter( 'wp_redirect', $throw );
		}

		$until = (int) get_user_meta( $this->user_id, OnboardingListener::PROMPT_SNOOZE_META, true );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $until, 5 );
		$this->assertStringNotContainsString( 'Finish setting up your profile', $this->footer() );

		update_user_meta( $this->user_id, OnboardingListener::PROMPT_SNOOZE_META, time() - 1 );
		$this->assertStringContainsString( 'Finish setting up your profile', $this->footer(), 'The prompt returns once the day is over.' );
	}

	/**
	 * A member who finished onboarding never sees it.
	 *
	 * @return void
	 */
	public function test_a_finished_member_is_not_prompted(): void {
		buddynext_service( 'onboarding' )->finish( $this->user_id );
		$this->assertStringNotContainsString( 'Finish setting up your profile', $this->footer() );
	}

	/**
	 * Every core step offers "Skip for now", the notifications step included.
	 *
	 * @return void
	 */
	public function test_every_step_can_be_skipped(): void {
		\BuddyNext\Core\Installer::install_schema();
		// The Interests step shows only once the owner has authored a space category.
		( new \BuddyNext\Spaces\SpaceCategoryService() )->create( array( 'name' => 'Cooking' ) );
		update_user_meta( self::factory()->user->create(), 'bn_email_verified', '1' );
		wp_cache_flush();
		ob_start();
		buddynext_get_template( 'onboarding/index.php' );
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xp = new \DOMXPath( $doc );

		$this->assertSame( 5, $xp->query( '//*[@data-wp-on--click="actions.skipStep"]' )->length, 'Profile, interests, spaces, people and notifications each have Skip for now.' );
		$this->assertSame( 1, $xp->query( '//section[.//*[@aria-label="Notification channels"]]//*[@data-wp-on--click="actions.skipStep"]' )->length, 'The notifications step has no Skip for now.' );
	}

	/**
	 * Another plugin's page never sends the member to the wizard; BuddyNext's own page does.
	 *
	 * @return void
	 */
	public function test_only_a_buddynext_page_redirects(): void {
		$asked = array();
		$spy   = static function ( $redirect ) use ( &$asked ) {
			$asked[] = $redirect;
			return false;
		};
		add_filter( 'buddynext_onboarding_should_redirect', $spy, 1 );
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$other = $this->footer();
		set_query_var( 'bn_hub', 'activity' );
		$this->footer();
		remove_filter( 'buddynext_onboarding_should_redirect', $spy, 1 );

		$this->assertSame( array( false, true ), $asked );
		$this->assertStringContainsString( 'Finish setting up your profile', $other, 'The other page still invites them.' );
	}

	/**
	 * No card floats over a page that is a form or a payment.
	 *
	 * @return void
	 */
	public function test_a_form_page_holds_the_prompt(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => '<!-- wp:listora/listing-submission /-->' ) );
		$this->go_to( get_permalink( $page ) );
		$this->assertStringNotContainsString( 'Finish setting up your profile', $this->footer() );
	}

	/**
	 * The card can wait: it stays under every dialog, other plugins' included (the lowest sits at 100).
	 *
	 * @return void
	 */
	public function test_the_card_sits_under_dialogs(): void {
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-onboarding-prompt.css' );
		$this->assertSame( 1, preg_match( '/z-index:\s*(\d+);/', $css, $m ) );
		$this->assertLessThan( 100, (int) $m[1] );
	}
}
