<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Commenting.DocComment.MissingShort -- concise, self-describing test methods and fixtures.
/**
 * An expired suspension is over everywhere (card 10570367781 part e): it is not
 * listed as active, and lifting it is refused with a 409 on every door instead
 * of a false success.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;

/**
 * @covers \BuddyNext\Moderation\ModerationService::get_user_suspensions
 * @covers \BuddyNext\Moderation\ModerationService::unsuspend_user
 * @covers \BuddyNext\Moderation\ModerationService::unsuspend
 * @covers \BuddyNext\Moderation\ModerationController::delete_suspension
 */
class ExpiredSuspensionTest extends \WP_UnitTestCase {

	private ModerationService $service;
	private int $admin_id;
	private int $member_id;
	private int $suspension_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wpdb;

		$this->service   = new ModerationService();
		$this->admin_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member_id = self::factory()->user->create();
		wp_set_current_user( $this->admin_id );

		$wpdb->insert(
			$wpdb->prefix . 'bn_user_suspensions',
			array(
				'user_id'       => $this->member_id,
				'suspended_by'  => $this->admin_id,
				'reason'        => 'over',
				'duration_days' => 1,
				'hide_posts'    => 0,
				'expires_at'    => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
			)
		);
		$this->suspension_id = (int) $wpdb->insert_id;
	}

	private function lifted_at(): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT lifted_at FROM {$wpdb->prefix}bn_user_suspensions WHERE id = %d", $this->suspension_id ) );
	}

	public function test_expired_suspension_is_not_listed(): void {
		$this->assertFalse( $this->service->is_suspended( $this->member_id ) );
		$this->assertSame( array(), $this->service->get_user_suspensions( $this->member_id ) );

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member_id . '/suspensions' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
	}

	public function test_service_refuses_to_lift_an_expired_suspension(): void {
		$result = $this->service->unsuspend_user( $this->member_id, $this->admin_id );
		$this->assertWPError( $result );
		$this->assertSame( 'bn_not_suspended', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertNull( $this->lifted_at(), 'The expired row is left as it was.' );
	}

	public function test_rest_delete_returns_409(): void {
		$response = rest_do_request( new \WP_REST_Request( 'DELETE', '/buddynext/v1/users/' . $this->member_id . '/suspend' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'bn_not_suspended', $response->get_data()['code'] );
	}

	public function test_admin_members_door_refuses(): void {
		$this->assertWPError( ( new \BuddyNext\Admin\Members() )->unsuspend_member( $this->member_id ) );
	}

	public function test_thin_unsuspend_does_not_report_success_or_fire_the_hook(): void {
		$fired = 0;
		add_action(
			'buddynext_user_unsuspended',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->assertFalse( $this->service->unsuspend( $this->member_id ) );
		$this->assertSame( 0, $fired );
	}

	public function test_an_active_suspension_still_lifts(): void {
		$this->assertIsInt( $this->service->suspend_user( $this->member_id, $this->admin_id, 'now', array( 'duration_days' => 3 ) ) );
		$this->assertTrue( $this->service->unsuspend_user( $this->member_id, $this->admin_id ) );
		$this->assertFalse( $this->service->is_suspended( $this->member_id ) );
		$this->assertNull( $this->lifted_at(), 'Only the active row is lifted.' );
	}

	/**
	 * Class guard: every query on the active state of a suspension, in any file,
	 * carries the expiry clause. Comments are stripped first; an alias prefix,
	 * either quote style and concatenated fragments are all covered, because the
	 * clause is looked for in the code that follows each lifted_at test.
	 *
	 * Each query spells the clause out rather than sharing one fragment: a shared
	 * constant concatenated into prepare() costs a PreparedSQL ignore on about 22
	 * queries, so this test is what keeps them in step.
	 */
	public function test_every_active_suspension_query_filters_on_expiry(): void {
		$root  = dirname( __DIR__, 2 ) . '/includes';
		$found = 0;
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = '';
			foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$code .= is_array( $token ) ? $token[1] : $token;
			}
			if ( false === strpos( $code, 'bn_user_suspensions' ) ) {
				continue;
			}
			preg_match_all( '/(\w+\.)?lifted_at IS NULL/', $code, $hits, PREG_OFFSET_CAPTURE );
			foreach ( $hits[0] as $i => $hit ) {
				++$found;
				$alias = preg_quote( (string) ( $hits[1][ $i ][0] ?? '' ), '/' );
				$after = substr( $code, (int) $hit[1], 300 );
				$this->assertMatchesRegularExpression(
					'/' . $alias . 'expires_at IS NULL OR ' . $alias . 'expires_at > UTC_TIMESTAMP\(\)/',
					$after,
					'Missing the expiry clause in ' . str_replace( $root, 'includes', $file->getPathname() ) . ': ' . substr( $after, 0, 120 )
				);
			}
		}
		$this->assertGreaterThanOrEqual( 18, $found, 'The guard still finds the suspension queries.' );
	}
}
