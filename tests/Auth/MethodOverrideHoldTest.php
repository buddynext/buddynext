<?php
/**
 * A write sent as a read (?_method=, X-HTTP-Method-Override) is still a write for a suspended member.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\RestHoldGate;
use BuddyNext\Core\PrivateCommunity;

/**
 * Core turns GET ?_method=POST (or the override header) into a POST after the
 * partner walls read the HTTP method, so the walls must count an override as a write.
 *
 * @covers \BuddyNext\Auth\RestHoldGate::current_member_is_held
 */
class MethodOverrideHoldTest extends \WP_UnitTestCase {

	/**
	 * A suspended member on a private community, with a partner-style write route.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		\BuddyNext\Core\Installer::run();
		update_option( PrivateCommunity::OPTION, 1 );
		$member = self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend_user( $member, 0, 'test', array( 'duration_days' => 30 ) );
		wp_set_current_user( $member );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'partner-test/v1',
					'/write',
					array(
						'methods'             => 'POST',
						'callback'            => static fn() => array( 'written' => true ),
						'permission_callback' => static fn() => (bool) apply_filters( 'learnomy_content_can_access', true, get_current_user_id() ),
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( PrivateCommunity::OPTION );
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'], $_GET['_method'] );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * A plain read stays open.
	 *
	 * @return void
	 */
	public function test_a_plain_read_is_not_held(): void {
		$this->assertFalse( ( new RestHoldGate() )->current_member_is_held() );
	}

	/**
	 * GET ?_method=POST is a write.
	 *
	 * @return void
	 */
	public function test_method_param_override_is_a_write(): void {
		$_GET['_method'] = 'POST';
		$this->assertTrue( ( new RestHoldGate() )->current_member_is_held() );
		$this->assertFalse( PrivateCommunity::can_access_user( true, get_current_user_id() ) );
	}

	/**
	 * GET with X-HTTP-Method-Override is a write.
	 *
	 * @return void
	 */
	public function test_method_header_override_is_a_write(): void {
		$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';
		$this->assertTrue( ( new RestHoldGate() )->current_member_is_held() );
	}

	/**
	 * A dispatched write sent as GET ?_method=POST is refused by the partner wall.
	 *
	 * @return void
	 */
	public function test_dispatched_override_write_is_refused(): void {
		$_GET['_method'] = 'POST';
		$response        = rest_do_request( new \WP_REST_Request( 'POST', '/partner-test/v1/write' ) );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	/**
	 * A write inside a /batch/v1 call is refused by the partner wall.
	 *
	 * @return void
	 */
	public function test_batch_write_is_refused(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$batch                     = new \WP_REST_Request( 'POST', '/batch/v1' );
		$batch->set_body_params( array( 'requests' => array( array( 'method' => 'POST', 'path' => '/partner-test/v1/write' ) ) ) );
		$data = rest_do_request( $batch )->get_data();
		$this->assertGreaterThanOrEqual( 400, (int) ( $data['responses'][0]['status'] ?? 0 ) );
	}
}
