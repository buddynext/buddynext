<?php
/**
 * Tests for the app licence gate at every door that mints an app credential.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\App\AppConfigController;
use BuddyNext\App\AppConnectService;
use BuddyNext\Core\Installer;

/**
 * Rule book 14a: the app connects only where AppConfigController::app_enabled() says yes (Pro active
 * plus a valid licence). `/app/config` reports it, and every credential door refuses with the same
 * 403 and `disabled.code`. Web sign-in never reads it. The password field takes the account password
 * only, for every member.
 *
 * @covers \BuddyNext\App\AppConfigController::app_enabled
 * @covers \BuddyNext\Auth\AuthController::login
 * @covers \BuddyNext\Auth\AuthController::issue_app_password
 * @covers \BuddyNext\Auth\AuthController::connect_app
 */
class AppAccessGateTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	/**
	 * Member signing in.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->user_id = (int) self::factory()->user->create(
			array(
				'role'      => 'subscriber',
				'user_pass' => self::PASSWORD,
			)
		);
		// The harness is plain HTTP in 'production'; core would refuse app passwords on transport alone.
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'buddynext_app_enabled' );
		remove_all_filters( 'application_password_is_api_request' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Turn the app on, as Pro does on a valid licence.
	 */
	private function app_on(): void {
		add_filter( 'buddynext_app_enabled', '__return_true' );
	}

	private function login( string $password, bool $issue ): \WP_REST_Response {
		wp_set_current_user( 0 );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
		$request->set_param( 'user', get_userdata( $this->user_id )->user_login );
		$request->set_param( 'password', $password );
		if ( $issue ) {
			$request->set_param( 'issue_app_password', true );
			$request->set_param( 'device_name', 'BuddyNext on iOS' );
		}

		return rest_do_request( $request );
	}

	private function mint(): \WP_REST_Response {
		wp_set_current_user( $this->user_id );

		return rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/auth/app-password' ) );
	}

	private function connect(): \WP_REST_Response {
		wp_set_current_user( $this->user_id );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/app-connect' );
		$request->set_param( 'scheme', 'buddynextapp' );
		$request->set_param( 'bridge_token', AppConnectService::issue_bridge_token() );

		return rest_do_request( $request );
	}

	private function rows(): int {
		return count( \WP_Application_Passwords::get_user_application_passwords( $this->user_id ) );
	}

	private function assert_refused( \WP_REST_Response $response, string $door ): void {
		$this->assertSame( 403, $response->get_status(), $door );
		$this->assertSame( 'app_disabled_no_license', $response->get_data()['code'] ?? '', $door );
		$this->assertSame( 0, $this->rows(), "$door must not mint a credential while the app is off." );
	}

	/**
	 * The helper fails closed and only `true` opens it.
	 */
	public function test_helper_fails_closed(): void {
		$this->assertFalse( AppConfigController::app_enabled() );
		add_filter( 'buddynext_app_enabled', static fn() => 1 );
		$this->assertFalse( AppConfigController::app_enabled(), 'Truthy is not true.' );
	}

	/**
	 * Every door refuses with the config's own code while the app is off.
	 */
	public function test_every_credential_door_refuses_while_the_app_is_off(): void {
		$this->assert_refused( $this->login( self::PASSWORD, true ), 'login + issue_app_password' );
		$this->assert_refused( $this->mint(), 'POST /auth/app-password' );
		$this->assert_refused( $this->connect(), 'POST /auth/app-connect' );

		$config = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$this->assertFalse( $config['app_enabled'] );
		$this->assertSame( 'app_disabled_no_license', $config['disabled']['code'], 'The door and the config give one code.' );
	}

	/**
	 * Every door mints while the app is on.
	 */
	public function test_every_credential_door_mints_while_the_app_is_on(): void {
		$this->app_on();

		$login = $this->login( self::PASSWORD, true );
		$this->assertSame( 200, $login->get_status() );
		$this->assertNotEmpty( $login->get_data()['app_password']['password'] ?? '' );

		$this->assertSame( 201, $this->mint()->get_status() );
		$this->assertSame( 201, $this->connect()->get_status() );

		$config = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$this->assertTrue( $config['app_enabled'] );
		$this->assertNull( $config['disabled'] );
	}

	/**
	 * Web sign-in never reads the gate.
	 */
	public function test_web_sign_in_is_unchanged_while_the_app_is_off(): void {
		$response = $this->login( self::PASSWORD, false );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertArrayNotHasKey( 'app_password', $response->get_data() );
	}

	/**
	 * The config cannot say yes while the doors say no: the helper is the only source.
	 */
	public function test_config_filter_cannot_override_the_helper(): void {
		add_filter(
			'buddynext_app_config',
			static function ( array $data ): array {
				$data['app_enabled'] = true;
				$data['disabled']    = null;
				return $data;
			}
		);

		$config = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$this->assertFalse( $config['app_enabled'] );
		$this->assertSame( 'app_disabled_no_license', $config['disabled']['code'] );
	}

	private function render_connect_screen(): string {
		wp_set_current_user( $this->user_id );
		$_GET['scheme'] = 'buddynextapp';
		ob_start();
		buddynext_get_template( 'auth/connect-app.php', array() );
		unset( $_GET['scheme'] );

		return (string) ob_get_clean();
	}

	/**
	 * The connect screen gives the config's refusal and no Connect button while the app is off.
	 */
	public function test_connect_screen_refuses_without_a_button_while_the_app_is_off(): void {
		$off = $this->render_connect_screen();
		$this->assertStringContainsString( 'data-refusal="app_disabled_no_license"', $off );
		$this->assertStringContainsString( esc_html( AppConfigController::disabled_reason()['message'] ), $off );
		$this->assertStringNotContainsString( 'actions.approve', $off, 'No Connect button while the app is off.' );

		$this->app_on();
		$on = $this->render_connect_screen();
		$this->assertStringContainsString( 'actions.approve', $on );
		$this->assertStringNotContainsString( 'data-refusal', $on );
	}

	/**
	 * An application password typed into the password field is refused, for every member, as wp-login.php
	 * refuses it; it must not open a session or mint a new credential that outlives a revoke.
	 */
	public function test_an_app_password_in_the_password_field_is_refused(): void {
		$this->app_on();
		// A live REST request (REST_REQUEST is not defined under PHPUnit).
		add_filter( 'application_password_is_api_request', '__return_true' );
		$device = \WP_Application_Passwords::create_new_application_password( $this->user_id, array( 'name' => 'phone' ) );

		$response = $this->login( (string) $device[0], true );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_login_failed', $response->get_data()['code'] );
		$this->assertSame( 1, $this->rows(), 'No credential is minted from a credential.' );

		$this->assertSame( 200, $this->login( self::PASSWORD, false )->get_status(), 'The account password still signs in.' );
	}
}
