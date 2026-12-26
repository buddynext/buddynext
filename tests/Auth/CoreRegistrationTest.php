<?php
/**
 * Tests for the WordPress core registration form under BuddyNext's policy.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\CoreRegistration;
use BuddyNext\Core\Installer;

/**
 * BuddyNext force-enabled wp-login.php?action=register and protected none of it,
 * while also overwriting the owner's own users_can_register flag on every save.
 *
 * @covers \BuddyNext\Auth\CoreRegistration
 */
class CoreRegistrationTest extends \WP_UnitTestCase {

	/**
	 * Fresh schema per case, with the policy wired.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_set_current_user( 0 );
		( new CoreRegistration() )->register();
	}

	/**
	 * We are a plugin, not a SaaS: an owner who closes registration must find it
	 * still closed. `closed` used to be unreachable in the UI, so every save of
	 * our own tab forced users_can_register back to 1 — an owner literally could
	 * not turn registration off, and turning it off in Settings -> General was
	 * silently undone by us.
	 */
	public function test_closed_mode_disables_core_registration_and_stays_disabled(): void {
		update_option( 'buddynext_reg_mode', 'closed' );
		$this->assertSame( '0', (string) get_option( 'users_can_register' ) );

		// Saving the tab again must not silently re-open it.
		update_option( 'buddynext_reg_mode', 'closed' );
		$this->assertSame( '0', (string) get_option( 'users_can_register' ) );
	}

	/**
	 * The other modes still mirror through, so registration works out of the box.
	 */
	public function test_open_mode_enables_core_registration(): void {
		update_option( 'buddynext_reg_mode', 'open' );
		$this->assertSame( '1', (string) get_option( 'users_can_register' ) );
	}

	/**
	 * The core form is off by default — BuddyNext is the one front door.
	 */
	public function test_core_form_is_not_allowed_by_default(): void {
		$this->assertFalse( CoreRegistration::is_allowed() );
	}

	/**
	 * When the owner re-enables the core form, their allowlist still binds on it.
	 * Choosing a different signup UI must never mean opting out of the access
	 * policy and spam protection they configured.
	 */
	public function test_core_form_enforces_the_allowed_domain_allowlist(): void {
		update_option( 'buddynext_reg_mode', 'open' );
		update_option( 'users_can_register', '1' );
		update_option( CoreRegistration::OPT_ALLOW, '1' );
		update_option( 'buddynext_allowed_domains', "acme.com\n" );

		$rejected = apply_filters( 'registration_errors', new \WP_Error(), 'someone', 'someone@gmail.com' );
		$this->assertTrue( $rejected->has_errors() );
		$this->assertNotEmpty( $rejected->get_error_message( 'bn_reg_domain' ) );

		$allowed = apply_filters( 'registration_errors', new \WP_Error(), 'someone', 'someone@acme.com' );
		$this->assertFalse( $allowed->has_errors(), 'an allowed domain must pass' );
	}

	/**
	 * And a closed community rejects the core form too.
	 */
	public function test_core_form_rejects_when_registration_is_closed(): void {
		update_option( CoreRegistration::OPT_ALLOW, '1' );
		update_option( 'buddynext_reg_mode', 'closed' );

		$errors = apply_filters( 'registration_errors', new \WP_Error(), 'someone', 'someone@example.com' );

		$this->assertTrue( $errors->has_errors() );
		$this->assertNotEmpty( $errors->get_error_message( 'bn_reg_closed' ) );
	}

	/**
	 * The desync warning survives on BuddyNext's OWN screens.
	 *
	 * AdminHub clears admin_notices on every BuddyNext screen so third-party setup
	 * nags do not crowd the settings UI. remove_all_actions() cannot tell a foreign
	 * nag from one of ours, so this warning vanished on the exact screen that owns
	 * the setting — and the Setup Checklist links the owner there, so the guidance
	 * disappeared at the moment they acted on it.
	 *
	 * The inline renderer is what fixes that without touching the suppression. If
	 * this fails, the owner is back to configuring invite-only with no warning.
	 *
	 * @return void
	 */
	public function test_desync_warning_renders_inline_for_the_settings_panel(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '0' );

		$this->assertTrue( CoreRegistration::is_desynced(), 'Fixture must actually be desynced.' );

		ob_start();
		CoreRegistration::render_desync_inline();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'invitations are not working', $html );
		$this->assertStringContainsString( 'bn-alert', $html, 'Must use the in-panel alert, not .notice (which AdminHub clears).' );
		$this->assertStringContainsString( 'bn-alert__icon', $html, 'Severity is carried by an icon, not by colouring every word.' );
		$this->assertStringContainsString( '<svg', $html, 'The icon must actually render.' );
		$this->assertStringContainsString(
			'options-general.php',
			$html,
			'Must say where users_can_register lives — it is core\'s, not on this screen.'
		);
	}

	/**
	 * The inline and global warnings say the SAME thing.
	 *
	 * They are rendered from one source for exactly this reason: an owner meeting
	 * two different explanations of one problem is worse off than meeting none.
	 *
	 * @return void
	 */
	public function test_inline_and_global_desync_warnings_share_one_source(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '0' );

		$state = CoreRegistration::desync_state();
		$this->assertIsArray( $state );

		ob_start();
		CoreRegistration::render_desync_inline();
		$inline = (string) ob_get_clean();

		ob_start();
		( new CoreRegistration() )->render_desync_notice();
		$global = (string) ob_get_clean();

		// Both are escaped output, so entities have to be decoded before the copy
		// can be compared against its own source string.
		$plain = static function ( string $html ): string {
			return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		};

		// Each surface uses its own length of copy from the SAME state, so they
		// cannot describe different problems.
		$this->assertStringContainsString( $state['title'], $plain( $inline ) );
		$this->assertStringContainsString( $state['summary'], $plain( $inline ) );
		$this->assertStringContainsString( $state['headline'], $plain( $global ) );
		$this->assertStringContainsString( $state['explain'], $plain( $global ) );

		// And the inline one stays SHORT. Three lines of prose inside a settings
		// panel reads as documentation and gets skimmed past, which is how this
		// warning became invisible in the first place.
		$this->assertLessThan(
			strlen( $state['explain'] ),
			strlen( $state['summary'] ),
			'The inline summary must be shorter than the full explanation.'
		);
		$this->assertStringNotContainsString(
			$state['explain'],
			$plain( $inline ),
			'The long explanation belongs to the global notice, not the panel.'
		);
	}

	/**
	 * Nothing is rendered when the settings agree.
	 *
	 * @return void
	 */
	public function test_no_desync_warning_when_settings_agree(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '1' );

		$this->assertNull( CoreRegistration::desync_state() );

		ob_start();
		CoreRegistration::render_desync_inline();
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	/**
	 * A member without manage_options is never shown owner configuration warnings.
	 *
	 * @return void
	 */
	public function test_desync_warning_is_owner_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '0' );

		ob_start();
		CoreRegistration::render_desync_inline();
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	/**
	 * The Registration tab itself prints both inline warnings beside its controls.
	 *
	 * @return void
	 */
	public function test_registration_panel_renders_both_inline_warnings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '0' );
		update_option( 'buddynext_require_terms', true );
		update_option( 'buddynext_terms_page_id', 0 );

		ob_start();
		( new \ReflectionMethod( \BuddyNext\Admin\Settings::class, 'render_tab_registration' ) )->invoke( new \BuddyNext\Admin\Settings() );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'invitations are not working', $html, 'The registration panel must render the desync warning.' );
		$this->assertStringContainsString( 'no Terms page is set', $html, 'The registration panel must render the consent warning.' );
	}

	/**
	 * The consent warning renders inline, and does NOT link to the screen it is on.
	 *
	 * The global version's button pointed at the registration tab — the very screen
	 * where the notice is suppressed — so following it made the message disappear.
	 * Inline, the setting is right there, so a link would send the owner in a circle.
	 *
	 * @return void
	 */
	public function test_terms_warning_renders_inline_without_a_circular_link(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'buddynext_require_terms', true );
		update_option( 'buddynext_terms_page_id', 0 );

		$this->assertTrue( CoreRegistration::has_terms_gap() );

		ob_start();
		CoreRegistration::render_terms_inline();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'no Terms page is set', $html );
		$this->assertStringNotContainsString( 'tab=registration', $html, 'Must not link back to the screen it is rendered on.' );

		// A chosen page that is only a draft is still a gap: visitors cannot open it.
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		update_option( 'buddynext_terms_page_id', $page );
		$this->assertTrue( CoreRegistration::has_terms_gap() );
		ob_start();
		CoreRegistration::render_terms_inline();
		$this->assertStringContainsString( 'Terms page is not published', (string) ob_get_clean() );

		// Resolved once the page is published.
		wp_publish_post( $page );
		$this->assertFalse( CoreRegistration::has_terms_gap() );
	}

	/**
	 * The global notices stand down on the Registration tab, which shows them inline.
	 *
	 * @return void
	 */
	public function test_global_notices_are_not_repeated_on_the_registration_tab(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'buddynext_require_terms', true );
		update_option( 'buddynext_terms_page_id', 0 );
		update_option( 'buddynext_reg_mode', 'invite' );
		update_option( 'users_can_register', '0' );

		$render = static function (): string {
			ob_start();
			$registration = new CoreRegistration();
			$registration->render_terms_notice();
			$registration->render_desync_notice();
			return (string) ob_get_clean();
		};

		$_GET['page'] = 'buddynext-members';
		$this->assertStringContainsString( 'no Terms page is set', $render(), 'Other Members tabs keep the global notice.' );

		$_GET['tab'] = 'registration';
		$this->assertSame( '', $render() );

		// The inline copies on that tab are the ones that remain.
		ob_start();
		CoreRegistration::render_terms_inline();
		CoreRegistration::render_desync_inline();
		$inline = (string) ob_get_clean();
		$this->assertStringContainsString( 'no Terms page is set', $inline );
		$this->assertNotSame( '', trim( wp_strip_all_tags( str_replace( 'no Terms page is set', '', $inline ) ) ) );

		unset( $_GET['page'], $_GET['tab'] );
	}

	/**
	 * Sign up the way the core form and a partner plugin's own form do.
	 *
	 * @param string $login Username.
	 * @param string $box   The address before the @; the username when empty.
	 * @return int User id.
	 */
	private function sign_up( string $login, string $box = '' ): int {
		$email = ( $box ?: $login ) . '@Example.com';
		$this->assertSame( array(), apply_filters( 'registration_errors', new \WP_Error(), $login, $email )->get_error_messages() );
		return (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'x', 'user_email' => $email ) );
	}

	/**
	 * With admin approval on, a sign-up through any form that asks the policy waits for the owner.
	 */
	public function test_approval_mode_holds_a_partner_signup_once(): void {
		update_option( 'buddynext_reg_mode', 'approval' );
		$before = did_action( 'buddynext_registration_pending' );
		$user   = $this->sign_up( 'jobseeker' );

		$this->assertTrue( \BuddyNext\Auth\ApprovalGuard::is_held( $user ) );
		$this->assertSame( $before + 1, did_action( 'buddynext_registration_pending' ) );

		add_filter( 'buddynext_register_rate_limit', static fn() => 99 );
		// WordPress stores this one as "a&amp;b@example.com".
		$this->assertTrue( \BuddyNext\Auth\ApprovalGuard::is_held( $this->sign_up( 'odd', 'a&b' ) ) );
		$this->assertTrue( \BuddyNext\Auth\ApprovalGuard::is_held( $this->sign_up( 'irish', "o'brien" ) ) );
	}

	/**
	 * An account nobody signed up for (admin, import, order) is not held, and open mode holds no one.
	 */
	public function test_only_signups_are_held_and_only_in_approval_mode(): void {
		update_option( 'buddynext_reg_mode', 'approval' );
		$this->sign_up( 'first' );
		$this->assertFalse( \BuddyNext\Auth\ApprovalGuard::is_held( self::factory()->user->create() ) );

		update_option( 'buddynext_reg_mode', 'open' );
		$this->assertFalse( \BuddyNext\Auth\ApprovalGuard::is_held( $this->sign_up( 'second' ) ) );
	}

	/**
	 * What Learnomy's sign-up asks before it makes an account.
	 *
	 * @param string $login   Username.
	 * @param string $context The form.
	 * @return mixed
	 */
	private function learnomy_asks( string $login, string $context = 'registration_student' ) {
		$request = new \WP_REST_Request( 'POST', '/learnomy/v1/auth/register' );
		$request->set_param( 'username', $login );
		$request->set_param( 'email', $login . '@example.com' );
		return apply_filters( 'learnomy_account_fields_validate', true, $request, $context );
	}

	/**
	 * Learnomy's sign-up is independent of the community's rules (owner rule), until the owner hands it over.
	 */
	public function test_learnomy_signup_follows_our_rules_only_when_the_owner_says_so(): void {
		require_once dirname( __DIR__ ) . '/stubs/learnomy-community-flow.php';
		add_filter( 'buddynext_register_rate_limit', static fn() => 99 );

		update_option( 'buddynext_reg_mode', 'closed' );
		$this->assertTrue( $this->learnomy_asks( 'alone' ) );
		$this->assertTrue( apply_filters( 'learnomy_student_registration_enabled', true ) );
		update_option( 'buddynext_reg_mode', 'approval' );
		$this->assertTrue( $this->learnomy_asks( 'free' ) );
		$this->assertFalse( \BuddyNext\Auth\ApprovalGuard::is_held( self::factory()->user->create( array( 'user_email' => 'free@example.com' ) ) ) );

		add_filter( 'learnomy_follow_community_flow', '__return_true' );
		$this->assertTrue( $this->learnomy_asks( 'asked', 'registration_instructor' ) );
		$this->assertTrue( \BuddyNext\Auth\ApprovalGuard::is_held( self::factory()->user->create( array( 'user_email' => 'asked@example.com' ) ) ) );
		$this->assertTrue( apply_filters( 'learnomy_student_registration_enabled', true ) );
		$this->assertFalse( apply_filters( 'learnomy_student_registration_enabled', false ), 'Learnomy\'s own Off stays off.' );

		foreach ( array( 'closed' => 'bn_reg_closed', 'invite' => 'bn_reg_invite' ) as $mode => $code ) {
			update_option( 'buddynext_reg_mode', $mode );
			$this->assertSame( $code, $this->learnomy_asks( $mode )->get_error_code() );
			$this->assertFalse( apply_filters( 'learnomy_instructor_registration_enabled', true ) );
			$this->assertTrue( $this->learnomy_asks( $mode, 'account' ), 'Saving account details is not a sign-up.' );
		}

		update_option( 'buddynext_reg_mode', 'open' );
		$this->assertTrue( $this->learnomy_asks( 'fine' ) );
		update_option( 'buddynext_allowed_domains', "acme.com\n" );
		$this->assertWPError( $this->learnomy_asks( 'elsewhere' ) );
	}
}
