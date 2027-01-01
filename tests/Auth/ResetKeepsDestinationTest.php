<?php
/**
 * The forgot-password round trip keeps where the member was signing in to.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\App\AppConnectService;
use BuddyNext\Auth\SocialLogin;
use BuddyNext\Core\PageRouter;
use WP_REST_Request;

/**
 * An app's sign-in (the connect-app bridge as redirect_to) must survive "Forgot password?",
 * "Back to sign in", the emailed link and the reset itself, or the member never returns to
 * the app and the login page loses the Sign in with Apple rule for app sign-ins.
 *
 * @covers \BuddyNext\Core\PageRouter::reset_url
 * @covers \BuddyNext\Core\PageRouter::reset_screen_url
 * @covers \BuddyNext\Auth\AuthController::lost_password
 */
class ResetKeepsDestinationTest extends \WP_UnitTestCase {

	private string $bridge;

	public function set_up(): void {
		parent::set_up();
		$this->bridge = add_query_arg( 'scheme', 'buddynextapp', AppConnectService::connect_url() );
		set_query_var( 'bn_hub', 'auth' );
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		unset( $_GET['redirect_to'] );
		set_query_var( 'bn_hub', '' );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * The page's links, by visible text.
	 *
	 * @param string $template Template.
	 * @return array<string,string> Link text => href.
	 */
	private function links( string $template ): array {
		ob_start();
		buddynext_get_template( $template, array() );
		$html = (string) ob_get_clean();
		preg_match_all( '#<a [^>]*href="([^"]*)"[^>]*>\s*(.*?)\s*</a>#s', $html, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $link ) {
			$out[ trim( wp_strip_all_tags( $link[2] ) ) ] = html_entity_decode( $link[1] );
		}
		return $out;
	}

	private function redirect_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return (string) ( $args['redirect_to'] ?? '' );
	}

	public function test_forgot_password_and_back_to_sign_in_keep_the_app_sign_in(): void {
		$_GET['redirect_to'] = $this->bridge;

		$forgot = $this->links( 'auth/login.php' )['Forgot password?'] ?? '';
		$this->assertSame( $this->bridge, $this->redirect_of( $forgot ), 'Forgot password? keeps the app sign-in.' );

		$_GET['redirect_to'] = $this->redirect_of( $forgot );
		$back                = $this->links( 'auth/reset.php' )['Back to sign in'] ?? '';
		$this->assertSame( $this->bridge, $this->redirect_of( $back ), 'Back to sign in keeps the app sign-in.' );

		// Back on the login page, the Apple rule still applies: Google on, Apple off, no buttons.
		update_option(
			'buddynext_social_login',
			array(
				'google' => array(
					'enabled'       => true,
					'client_id'     => 'gid',
					'client_secret' => 'gsecret',
				),
			)
		);
		$_GET['redirect_to'] = $this->redirect_of( $back );
		$this->assertSame( array(), ( new SocialLogin() )->expose_providers( array() ) );
	}

	public function test_the_emailed_link_and_the_reset_keep_the_app_sign_in(): void {
		$user = self::factory()->user->create( array( 'user_login' => 'resetter' ) );
		reset_phpmailer_instance();

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/auth/lost-password' );
		$request->set_param( 'user_login', 'resetter' );
		$request->set_param( 'redirect_to', $this->bridge );
		rest_do_request( $request );
		$body = quoted_printable_decode( (string) tests_retrieve_phpmailer_instance()->get_sent( 0 )->body );
		$this->assertSame( 1, preg_match( '#href="([^"]*/reset/[^"]*)"#', $body, $m ), 'The reset email has its link.' );
		$link = html_entity_decode( $m[1] );
		$this->assertSame( $this->bridge, $this->redirect_of( $link ), 'The emailed link keeps the app sign-in.' );

		// Security plugin blocks REST: the form posts to wp-login.php, and the link still carries it.
		reset_phpmailer_instance();
		$_POST['bn_redirect_to'] = $this->bridge;
		retrieve_password( 'resetter' );
		unset( $_POST['bn_redirect_to'] );
		$body = quoted_printable_decode( (string) tests_retrieve_phpmailer_instance()->get_sent( 0 )->body );
		preg_match( '#href="([^"]*/reset/[^"]*)"#', $body, $m );
		$this->assertSame( $this->bridge, $this->redirect_of( html_entity_decode( $m[1] ?? '' ) ), 'The wp-login.php fallback keeps it too.' );
		unset( $user );
	}

	public function test_a_filtered_reset_page_gets_no_redirect_to(): void {
		$_GET['redirect_to'] = $this->bridge;
		$core                = site_url( 'wp-login.php?action=lostpassword' );
		add_filter( 'buddynext_reset_url', static fn() => $core );
		$this->assertSame( $core, PageRouter::reset_url( null ), 'redirect_to means something else on wp-login.php.' );
	}

	public function test_another_site_is_never_carried(): void {
		$_GET['redirect_to'] = 'https://elsewhere.example/phish';
		$this->assertSame( '', $this->redirect_of( PageRouter::reset_url( null ) ) );
		$this->assertSame( '', $this->redirect_of( PageRouter::reset_screen_url( 'https://elsewhere.example/phish' ) ) );

		$reset = new WP_REST_Request( 'POST', '/buddynext/v1/auth/lost-password' );
		$reset->set_param( 'user_login', 'nobody-here' );
		$reset->set_param( 'redirect_to', '//elsewhere.example/x' );
		$this->assertSame( 200, rest_do_request( $reset )->get_status() );
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url( '//elsewhere.example/x' ) ) );
	}
}
