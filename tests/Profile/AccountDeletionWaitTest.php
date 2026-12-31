<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName,Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Delete my account: the password or email proof, the paused wait, Cancel, and the paged job.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\CronScheduler;
use BuddyNext\Core\Installer;
use BuddyNext\Profile\AccountDeletionService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Profile\AccountDeletionService
 */
class AccountDeletionWaitTest extends \WP_UnitTestCase {

	private const PASSWORD = 'Correct-Horse-Battery-9!';

	private int $member;

	private int $admin;

	private int $other;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		do_action( 'rest_api_init' );
		reset_phpmailer_instance();

		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create(
			array(
				'role'      => 'subscriber',
				'user_pass' => self::PASSWORD,
			)
		);
		$this->other  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
		CronScheduler::cancel( AccountDeletionService::STEP_HOOK );
	}

	public function tear_down(): void {
		CronScheduler::cancel( AccountDeletionService::STEP_HOOK );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * @param string              $method HTTP method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Params.
	 * @return \WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function pending_steps(): int {
		return count(
			CronScheduler::find(
				array(
					'hook'     => AccountDeletionService::STEP_HOOK,
					'args'     => array( $this->member, get_current_blog_id() ),
					'status'   => 'pending',
					'per_page' => 10,
				)
			)
		);
	}

	private function user_exists( int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE ID = %d", $user_id ) ) > 0;
	}

	private function count_rows( string $sql ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $sql );
	}

	private function schedule(): void {
		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'password' => self::PASSWORD ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Run every due step the way the queue would, until none is due.
	 *
	 * @return int Steps run.
	 */
	private function run_due_steps( int $max = 200 ): int {
		$runs = 0;
		while ( $runs < $max ) {
			$ids = CronScheduler::find(
				array(
					'hook'     => AccountDeletionService::STEP_HOOK,
					'status'   => 'pending',
					'per_page' => 5,
				)
			);
			$this->assertLessThanOrEqual( 1, count( $ids ), 'Never more than one pending step per member.' );
			if ( ! $ids ) {
				break;
			}
			\ActionScheduler::runner()->process_action( (int) $ids[0], 'phpunit' );
			++$runs;
		}
		return $runs;
	}

	private function last_mail_subject(): string {
		$mailer = tests_retrieve_phpmailer_instance();
		$count  = count( $mailer->mock_sent );
		return $count ? (string) $mailer->get_sent( $count - 1 )->subject : '';
	}

	// ── Proof ──────────────────────────────────────────────────────────────────────

	public function test_a_wrong_password_is_refused_and_nothing_pauses(): void {
		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'password' => 'nope' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'buddynext_bad_password', $response->get_data()['code'] );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
	}

	public function test_password_tries_are_limited_before_the_check(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->call( 'POST', '/buddynext/v1/account/delete', array( 'password' => 'nope' ) );
		}
		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'password' => self::PASSWORD ) );

		$this->assertSame( 429, $response->get_status(), 'The sixth try in an hour is refused even with the right password.' );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
	}

	public function test_a_legacy_confirm_field_proves_nothing(): void {
		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'confirm' => true ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
	}

	public function test_the_password_pauses_files_a_confirmed_request_and_queues_one_step(): void {
		$this->schedule();

		$status = $this->call( 'GET', '/buddynext/v1/account/delete' )->get_data();
		$this->assertSame( 'scheduled', $status['status'] );
		$this->assertTrue( $status['can_cancel'] );
		$this->assertTrue( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 1, $this->pending_steps() );

		$job     = AccountDeletionService::job( $this->member );
		$request = wp_get_user_request( (int) $job['request'] );
		$this->assertSame( 'request-confirmed', $request->status, 'Tools > Erase Personal Data shows a confirmed request.' );
		$this->assertTrue( (bool) $request->request_data[ AccountDeletionService::REQUEST_FLAG ] );
		$this->assertStringContainsString( 'will be deleted', $this->last_mail_subject(), 'One email with the date and a Cancel link.' );
	}

	public function test_the_email_path_waits_for_the_link(): void {
		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'method' => 'email' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pending', $response->get_data()['status'] );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ), 'Nothing changes until the link is opened.' );

		$request_id = (int) get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		)[0];
		_wp_privacy_account_request_confirmed( $request_id );
		do_action( 'user_request_action_confirmed', $request_id );

		$this->assertTrue( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 1, $this->pending_steps() );
	}

	/** Files the member's own email-link request and returns its id (still pending). */
	private function file_email_request(): int {
		$this->call( 'POST', '/buddynext/v1/account/delete', array( 'method' => 'email' ) );
		return (int) get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		)[0];
	}

	public function test_the_link_opened_signed_out_asks_to_sign_in_and_starts_nothing(): void {
		$request_id = $this->file_email_request();
		wp_set_current_user( 0 );

		try {
			do_action( 'user_request_action_confirmed', $request_id );
			$this->fail( 'The link must stop at the sign-in message.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'Sign in', $e->getMessage() );
		}
		$this->assertSame( 'request-pending', get_post_status( $request_id ), 'The link must still work after sign-in.' );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 0, $this->pending_steps() );
	}

	public function test_the_link_opened_as_someone_else_starts_nothing(): void {
		$request_id = $this->file_email_request();
		wp_set_current_user( $this->other );

		try {
			do_action( 'user_request_action_confirmed', $request_id );
			$this->fail( 'The link must stop at the sign-in message.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'Sign in', $e->getMessage() );
		}
		$this->assertSame( 'request-pending', get_post_status( $request_id ) );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
		$this->assertFalse( AccountDeletionService::is_paused( $this->other ) );
	}

	public function test_the_link_opened_signed_in_as_the_member_starts_the_wait(): void {
		$request_id = $this->file_email_request();

		do_action( 'user_request_action_confirmed', $request_id );

		$this->assertTrue( AccountDeletionService::is_paused( $this->member ) );
	}

	public function test_a_link_sent_before_an_email_change_starts_nothing(): void {
		$this->call( 'POST', '/buddynext/v1/account/delete', array( 'method' => 'email' ) );
		$request_id = (int) get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		)[0];

		// Confirmed after a change: the address on the request is no longer the account's.
		$this->set_email_without_hooks( 'moved@example.org' );
		_wp_privacy_account_request_confirmed( $request_id );
		do_action( 'user_request_action_confirmed', $request_id );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ), 'An old address cannot start the wait.' );

		// The change itself removes the member's pending requests.
		$this->set_email_without_hooks( get_userdata( $this->member )->user_email );
		$this->call( 'POST', '/buddynext/v1/account/delete', array( 'method' => 'email' ) );
		wp_update_user( array( 'ID' => $this->member, 'user_email' => 'again@example.org' ) );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'user_request', 'post_status' => 'request-pending', 'fields' => 'ids' ) ) );
	}

	private function set_email_without_hooks( string $email ): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_email' => $email ), array( 'ID' => $this->member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		clean_user_cache( $this->member );
	}

	public function test_an_owner_filed_request_is_never_adopted(): void {
		$email      = get_userdata( $this->member )->user_email;
		$request_id = wp_create_user_request( $email, 'remove_personal_data' );
		_wp_privacy_account_request_confirmed( $request_id );

		$response = $this->call( 'POST', '/buddynext/v1/account/delete', array( 'method' => 'email' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 0, $this->pending_steps() );

		do_action( 'user_request_action_confirmed', $request_id );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ), 'Confirming the owner\'s request never starts the wait.' );
	}

	public function test_the_legacy_routes_wait_instead_of_deleting(): void {
		$response = $this->call( 'DELETE', '/buddynext/v1/me/account', array( 'password' => self::PASSWORD ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['deleted'] );
		$this->assertSame( 'scheduled', $response->get_data()['status'] );
		$this->assertTrue( $this->user_exists( $this->member ) );
	}

	// ── Paused ─────────────────────────────────────────────────────────────────────

	public function test_a_paused_member_reads_but_writes_only_to_deletion_and_sign_out(): void {
		$this->schedule();

		$this->assertSame( 'buddynext_account_paused', $this->call( 'POST', '/buddynext/v1/users/' . $this->other . '/follow' )->get_data()['code'] ?? '' );
		$this->assertSame( 200, $this->call( 'GET', '/wp/v2/users/me' )->get_status(), 'Reads stay open.' );
		$this->assertSame( 200, $this->call( 'GET', '/buddynext/v1/account/delete' )->get_status() );

		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$created = \WP_Application_Passwords::create_new_application_password( $this->member, array( 'name' => 'phone' ) );
		$uuid    = $created[1]['uuid'];
		$this->assertSame( 200, $this->call( 'DELETE', '/wp/v2/users/me/application-passwords/' . $uuid )->get_status(), 'Signing the app out still works.' );

		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/account/delete/cancel' )->get_status() );
		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/users/' . $this->other . '/follow' )->get_status(), 'Cancel gives the writes back.' );
	}

	public function test_a_pause_in_buddynext_holds_only_buddynext_routes(): void {
		$ok = static fn() => array( 'ok' => true );
		foreach ( array( 'other-plugin/v1', 'buddynext-pro/v1' ) as $namespace ) {
			register_rest_route(
				$namespace,
				'/pause-probe',
				array(
					'methods'             => 'POST',
					'callback'            => $ok,
					'permission_callback' => '__return_true',
				)
			);
		}
		$this->schedule();

		// Another plugin on the same site, and core, are not BuddyNext's to hold.
		$this->assertSame( 200, $this->call( 'POST', '/other-plugin/v1/pause-probe' )->get_status() );
		$this->assertSame( 200, $this->call( 'POST', '/wp/v2/users/me', array( 'name' => 'Still mine' ) )->get_status() );
		// BuddyNext Free and Pro writes stay refused, whatever the case of the route.
		$this->assertSame( 'buddynext_account_paused', $this->call( 'POST', '/buddynext-pro/v1/pause-probe' )->get_data()['code'] ?? '' );
		$this->assertSame( 'buddynext_account_paused', $this->call( 'POST', '/BuddyNext/v1/users/' . $this->other . '/follow' )->get_data()['code'] ?? '' );
	}

	public function test_a_paused_member_who_never_finished_onboarding_is_not_held_in_it(): void {
		update_option( 'buddynext_onboarding_gate_since', time() - HOUR_IN_SECONDS );
		$this->assertTrue( buddynext_service( 'onboarding' )->is_required_for( $this->member ), 'Precondition: the wizard is still due.' );
		$this->schedule();

		$this->assertFalse( buddynext_service( 'onboarding' )->is_required_for( $this->member ), 'The website no longer sends them to the wizard.' );
		$this->assertTrue( $this->call( 'GET', '/buddynext/v1/auth/verify/status' )->get_data()['onboarding_completed'], 'The app no longer opens the wizard.' );
		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/me/onboarding/skip' )->get_status(), 'Skip from an open wizard still works.' );
		$this->assertSame( 403, $this->call( 'POST', '/buddynext/v1/me/onboarding/complete', array( 'bio' => 'x' ) )->get_status(), 'The wizard\'s profile writes stay refused.' );
		delete_option( 'buddynext_onboarding_gate_since' );
	}

	public function test_a_paused_member_joins_no_invited_space_until_cancel(): void {
		$space   = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $this->other, array( 'name' => 'Invited', 'slug' => 'invited', 'type' => 'private' ) );
		$link    = ( new \BuddyNext\Spaces\SpaceInviteLinkService() )->create( $space, $this->other, '7d', 0 );
		$pending = array( array( 'space_id' => $space, 'token' => $link['token'], 'primed_at' => time() ) );
		update_user_meta( $this->member, \BuddyNext\Spaces\SpaceInviteLinkService::PENDING_KEY, $pending );
		$members = new \BuddyNext\Spaces\SpaceMemberService();
		$this->schedule();

		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/me/onboarding/skip' )->get_status() );
		$this->assertNotSame( 'active', $members->get_status( $space, $this->member ), 'Skipping the wizard while paused joins nothing.' );
		$this->assertSame( $pending, get_user_meta( $this->member, \BuddyNext\Spaces\SpaceInviteLinkService::PENDING_KEY, true ), 'The invite waits.' );

		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/account/delete/cancel' )->get_status() );
		$this->assertSame( 'active', $members->get_status( $space, $this->member ), 'After Cancel the invite settles.' );
	}

	public function test_a_suspended_member_joins_no_invited_space_on_cancel(): void {
		$space = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $this->other, array( 'name' => 'Held', 'slug' => 'held', 'type' => 'private' ) );
		$link  = ( new \BuddyNext\Spaces\SpaceInviteLinkService() )->create( $space, $this->other, '7d', 0 );
		update_user_meta( $this->member, \BuddyNext\Spaces\SpaceInviteLinkService::PENDING_KEY, array( array( 'space_id' => $space, 'token' => $link['token'], 'primed_at' => time() ) ) );
		$this->schedule();
		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/me/onboarding/skip' )->get_status() );
		$this->assertTrue( true === buddynext_service( 'moderation' )->suspend( $this->member, 'spam', 7, false, $this->admin ) );

		// The site owner cancels from Users > Deletion pending (the member's own REST cancel is refused while suspended).
		$this->assertIsArray( ( new AccountDeletionService() )->cancel( $this->member ) );
		$this->assertNotSame( 'active', ( new \BuddyNext\Spaces\SpaceMemberService() )->get_status( $space, $this->member ), 'A suspended member joins nothing.' );
		$this->assertNotEmpty( get_user_meta( $this->member, \BuddyNext\Spaces\SpaceInviteLinkService::PENDING_KEY, true ), 'The invite waits.' );
	}

	public function test_a_paused_member_is_hidden_and_gets_no_notices(): void {
		$this->schedule();
		$privacy = buddynext_service( 'privacy' );

		$this->assertFalse( $privacy->can_view_profile( $this->other, $this->member ) );
		$this->assertTrue( $privacy->can_view_profile( $this->member, $this->member ), 'The member still sees their own profile.' );
		$this->assertContains( $this->member, $privacy->hidden_member_ids( $this->other ) );
		$this->assertContains( $this->member, $privacy->hidden_member_ids( $this->other, array( $this->member ) ) );
		$this->assertFalse( buddynext_service( 'blocks' )->is_user_online_at( $this->other, $this->member, time() ) );
		$this->assertSame(
			0,
			( new \BuddyNext\Notifications\NotificationService() )->create(
				array(
					'recipient_id' => $this->member,
					'sender_id'    => $this->other,
					'type'         => 'bn.new_follower',
				)
			)
		);
	}

	public function test_message_notices_reach_and_come_from_a_member_paused_in_buddynext(): void {
		// WPMediaVerse messaging on, so message rows count in the bell.
		add_filter(
			'buddynext_media_service',
			static fn( $svc, $key ) => 'messaging' === $key ? new class() {
				public function get_conversations(): array {
					return array();
				}
			} : $svc,
			10,
			2
		);
		$this->schedule();
		$notices = new \BuddyNext\Notifications\NotificationService();
		$message = static fn( int $to, int $from, int $conv ): array => array(
			'recipient_id' => $to,
			'sender_id'    => $from,
			'type'         => 'bn.new_message',
			'group_key'    => "dm_{$conv}_{$to}",
		);

		// Messages are WPMediaVerse's: their bell reaches the paused member, and theirs reaches others.
		$this->assertGreaterThan( 0, $notices->create( $message( $this->member, $this->other, 1 ) ) );
		$this->assertGreaterThan( 0, $notices->create( $message( $this->other, $this->member, 2 ) ) );
		$this->assertSame( 1, $notices->unread_count( $this->other ) );
		$this->assertContains( 'bn.new_message', array_column( $notices->list_for_user( $this->other )['items'], 'type' ) );

		// So does the email, both ways.
		reset_phpmailer_instance();
		$emails = buddynext_service( 'email_sender' );
		$emails->send( $this->member, 'bn.new_message', array( 'sender_id' => $this->other, 'object_id' => 1 ), false );
		$emails->send( $this->other, 'bn.new_message', array( 'sender_id' => $this->member, 'object_id' => 2 ), false );
		$this->assertCount( 2, tests_retrieve_phpmailer_instance()->mock_sent );

		// Everything else of BuddyNext's stays silent.
		$this->assertSame( 0, $notices->create( array( 'recipient_id' => $this->member, 'sender_id' => $this->other, 'type' => 'bn.new_follower' ) ) );
		$this->assertSame( 0, $notices->create( array( 'recipient_id' => $this->other, 'sender_id' => $this->member, 'type' => 'bn.new_follower' ) ) );
	}

	public function test_a_paused_sender_who_is_also_hidden_otherwise_gets_no_message_bell(): void {
		add_filter(
			'buddynext_media_service',
			static fn( $svc, $key ) => 'messaging' === $key ? new class() {
				public function get_conversations(): array {
					return array();
				}
			} : $svc,
			10,
			2
		);
		$notices = new \BuddyNext\Notifications\NotificationService();
		$third   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$message = fn( int $to, int $conv ): int => $notices->create(
			array(
				'recipient_id' => $to,
				'sender_id'    => $this->member,
				'type'         => 'bn.new_message',
				'group_key'    => "dm_{$conv}_{$to}",
			)
		);
		// Rows written before anything hides the sender.
		$this->assertGreaterThan( 0, $message( $this->other, 1 ) );
		$this->assertGreaterThan( 0, $message( $third, 2 ) );

		$this->schedule();
		update_user_meta( $this->member, 'bn_shadow_banned', '1' );
		buddynext_service( 'blocks' )->block( $third, $this->member );
		wp_cache_flush();

		// Paused and shadow-banned: the shadow ban still hides them.
		$this->assertSame( 0, $message( $this->other, 3 ) );
		$this->assertSame( 0, $notices->unread_count( $this->other ) );
		$this->assertSame( array(), $notices->list_for_user( $this->other )['items'] );

		// Paused and blocked: the block still hides them.
		delete_user_meta( $this->member, 'bn_shadow_banned' );
		wp_cache_flush();
		$this->assertSame( 0, $message( $third, 4 ) );
		$this->assertSame( 0, $notices->unread_count( $third ) );
		$this->assertSame( array(), $notices->list_for_user( $third )['items'] );
		$this->assertSame( 1, $notices->unread_count( $this->other ), 'Paused only: the message bell shows again.' );
	}

	public function test_others_cannot_follow_connect_mention_or_send_kudos_to_a_paused_member(): void {
		$this->schedule();
		wp_set_current_user( $this->other );

		// The same answer as for a member who does not exist.
		foreach ( array( 'follow', 'connect' ) as $action ) {
			$response = $this->call( 'POST', '/buddynext/v1/users/' . $this->member . '/' . $action );
			$this->assertSame( 404, $response->get_status(), $action . ': ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'buddynext_user_not_found', $response->get_data()['code'] );
		}
		$this->assertWPError( buddynext_service( 'follows' )->follow( $this->other, $this->member ) );
		$this->assertWPError( buddynext_service( 'connections' )->send_request( $this->other, $this->member ) );
		$this->assertFalse( buddynext_service( 'privacy' )->can_mention( $this->other, $this->member ) );
		// Messages are WPMediaVerse's: a pause in BuddyNext does not hold them.
		$this->assertTrue( ( new \BuddyNext\Bridges\WPMediaVerseBridge() )->check_block( true, $this->other, $this->member ) );

		// Kudos: the same code, status and words as for a member who does not exist.
		$paused  = \BuddyNext\Profile\GamificationKudos::refusal( $this->other, $this->member );
		$missing = \BuddyNext\Profile\GamificationKudos::refusal( $this->other, 999999 );
		$this->assertWPError( $paused );
		$this->assertWPError( $missing );
		$this->assertSame( 'invalid_receiver', $paused->get_error_code() );
		$this->assertSame( array( $missing->get_error_code(), $missing->get_error_data(), $missing->get_error_message() ), array( $paused->get_error_code(), $paused->get_error_data(), $paused->get_error_message() ) );

		// Cancel: reachable again.
		wp_set_current_user( $this->member );
		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/account/delete/cancel' )->get_status() );
		wp_set_current_user( $this->other );
		$this->assertSame( 200, $this->call( 'POST', '/buddynext/v1/users/' . $this->member . '/follow' )->get_status() );
		$this->assertTrue( buddynext_service( 'privacy' )->can_mention( $this->other, $this->member ) );
	}

	public function test_a_paused_members_author_pages_lists_and_feeds_answer_not_found_or_leave_them_out(): void {
		$cat    = self::factory()->category->create();
		$mine   = self::factory()->post->create(
			array(
				'post_author'   => $this->member,
				'post_status'   => 'publish',
				'post_category' => array( $cat ),
			)
		);
		$theirs = self::factory()->post->create(
			array(
				'post_author'   => $this->other,
				'post_status'   => 'publish',
				'post_category' => array( $cat ),
			)
		);
		$this->schedule();

		$single = array( '/?author=' . $this->member, '/?author=' . $this->member . '&cat=' . $cat );
		$list   = '/?author=' . $this->other . ',' . $this->member;
		foreach ( array( $this->other, 0 ) as $viewer ) {
			foreach ( array( '', '&feed=rss2' ) as $feed ) {
				foreach ( $single as $url ) {
					$this->visit( $viewer, $url . $feed );
					$this->assertTrue( is_404(), $url . $feed . ' served to ' . $viewer );
					$this->assertFalse( is_feed() );
					$this->assertSame( array(), $GLOBALS['wp_query']->posts );
				}
				$this->visit( $viewer, $list . $feed );
				$ids = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
				$this->assertNotContains( $mine, $ids, $list . $feed . ' listed the paused member to ' . $viewer );
				$this->assertContains( $theirs, $ids );
			}
		}
		foreach ( array( $this->member, $this->admin ) as $viewer ) {
			$this->visit( $viewer, '/?author=' . $this->member . '&cat=' . $cat );
			$this->assertFalse( is_404(), 'Hidden from ' . $viewer );
			$this->visit( $viewer, $list );
			$this->assertContains( $mine, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'Left out for ' . $viewer );
		}
	}

	/**
	 * Open a front-end URL as a viewer and run the author-page gate, as template_redirect would.
	 *
	 * @param int    $viewer Viewer.
	 * @param string $url    URL.
	 */
	private function visit( int $viewer, string $url ): void {
		wp_set_current_user( $viewer );
		$this->go_to( $url );
		AccountDeletionService::hide_paused_author_page();
	}

	public function test_a_paused_member_leaves_the_users_sitemap(): void {
		self::factory()->post->create( array( 'post_author' => $this->member ) );
		self::factory()->post->create( array( 'post_author' => $this->other ) );
		$this->schedule();

		$urls = array_column( wp_sitemaps_get_server()->registry->get_provider( 'users' )->get_url_list( 1 ), 'loc' );
		$this->assertNotContains( get_author_posts_url( $this->member ), $urls, 'A paused member is hidden from search engines too.' );
		$this->assertContains( get_author_posts_url( $this->other ), $urls );
	}

	public function test_a_paused_member_leaves_core_rest_users_but_not_for_themselves_or_admins(): void {
		self::factory()->post->create( array( 'post_author' => $this->member ) );
		self::factory()->post->create( array( 'post_author' => $this->other ) );
		$this->schedule();
		$ids = fn() => array_column( $this->call( 'GET', '/wp/v2/users', array( 'per_page' => 100 ) )->get_data(), 'id' );

		wp_set_current_user( $this->other );
		$this->assertNotContains( $this->member, $ids() );
		$this->assertContains( $this->other, $ids() );
		$this->assertSame( 404, $this->call( 'GET', '/wp/v2/users/' . $this->member )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', '/wp/v2/users/' . $this->other )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/wp/v2/users/' . $this->other, array( 'id' => $this->member ) )->get_status(), 'A ?id= query cannot fetch them through another path.' );
		$this->assertSame( 404, $this->call( 'HEAD', '/wp/v2/users/' . $this->member )->get_status() );
		$this->assertSame( array(), array_column( $this->call( 'GET', '/wp/v2/users', array( 'include' => array( $this->member ) ) )->get_data(), 'id' ), 'include= cannot name them.' );

		wp_set_current_user( 0 );
		$this->assertNotContains( $this->member, $ids() );
		$this->assertSame( 404, $this->call( 'GET', '/wp/v2/users/' . $this->member )->get_status() );

		wp_set_current_user( $this->member );
		$this->assertSame( 200, $this->call( 'GET', '/wp/v2/users/' . $this->member )->get_status(), 'The member still reads their own account.' );
		$this->assertSame( 200, $this->call( 'GET', '/wp/v2/users/me' )->get_status() );

		wp_set_current_user( $this->admin );
		$this->assertContains( $this->member, $ids(), 'An administrator still lists them.' );
		$this->assertSame( 200, $this->call( 'GET', '/wp/v2/users/' . $this->member )->get_status() );
	}

	// ── Cancel ─────────────────────────────────────────────────────────────────────

	public function test_cancel_unpauses_drops_the_job_and_request_and_emails_the_member(): void {
		$this->schedule();
		$request_id = (int) AccountDeletionService::job( $this->member )['request'];

		$response = $this->call( 'POST', '/buddynext/v1/account/delete/cancel' );

		$this->assertSame( 'active', $response->get_data()['status'] );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 0, $this->pending_steps() );
		$this->assertNull( get_post( $request_id ) );
		$this->assertStringContainsString( 'deletion was cancelled', $this->last_mail_subject() );
		$this->assertStringContainsString( 'change your password', (string) tests_retrieve_phpmailer_instance()->get_sent( count( tests_retrieve_phpmailer_instance()->mock_sent ) - 1 )->body );
	}

	public function test_the_email_link_only_cancels_on_post(): void {
		$this->schedule();
		parse_str( (string) wp_parse_url( AccountDeletionService::cancel_url( $this->member ), PHP_URL_QUERY ), $query );
		wp_set_current_user( 0 );
		$_REQUEST = $query;
		$_GET     = $query;
		$service  = new AccountDeletionService();
		add_filter( 'wp_die_handler', static fn() => static function ( $message ) {
			throw new \RuntimeException( is_string( $message ) ? $message : 'died' );
		} );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		try {
			$service->handle_cancel_post();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( '<form method="post"', $e->getMessage() );
		}
		$this->assertTrue( AccountDeletionService::is_paused( $this->member ), 'A mail scanner opening the link cancels nothing.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		try {
			$service->handle_cancel_post();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'cancelled', $e->getMessage() );
		}
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ) );
		$this->assertStringContainsString( 'deletion was cancelled', $this->last_mail_subject() );
		$_REQUEST                  = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	// ── The job ────────────────────────────────────────────────────────────────────

	private function seed_member_content( int $posts, int $follows, int $spaces ): array {
		global $wpdb;
		$p = $wpdb->prefix;
		for ( $i = 0; $i < $posts; $i++ ) {
			$wpdb->insert( $p . 'bn_posts', array( 'user_id' => $this->member, 'content' => 'post ' . $i, 'status' => 'published' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		$peers = self::factory()->user->create_many( $follows );
		foreach ( $peers as $peer ) {
			$wpdb->insert( $p . 'bn_follows', array( 'follower_id' => $this->member, 'following_id' => $peer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		$space_ids = array();
		for ( $i = 0; $i < $spaces; $i++ ) {
			$wpdb->insert( $p . 'bn_spaces', array( 'name' => 'S' . $i, 'slug' => 's-' . $i . '-' . wp_generate_password( 6, false ), 'owner_id' => $this->other, 'member_count' => 5 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$space_ids[] = (int) $wpdb->insert_id;
			$wpdb->insert( $p . 'bn_space_members', array( 'space_id' => (int) $wpdb->insert_id, 'user_id' => $this->member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
		return $space_ids;
	}

	public function test_nothing_is_deleted_before_the_wait_ends(): void {
		$this->seed_member_content( 3, 2, 0 );
		$this->schedule();

		$this->run_due_steps( 1 );

		$this->assertTrue( $this->user_exists( $this->member ) );
		$this->assertSame( 3, $this->count_rows( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE user_id = {$this->member}" ) );
		$this->assertSame( 1, $this->pending_steps(), 'The step re-arms for the end of the wait.' );
	}

	public function test_after_the_wait_the_job_pages_through_everything_then_deletes_the_member(): void {
		global $wpdb;
		add_filter( 'buddynext_account_delete_wait', '__return_zero' );
		add_filter( 'buddynext_account_delete_gap', '__return_zero' );
		add_filter( 'buddynext_account_delete_batch', static fn(): int => 10 );
		$space_ids = $this->seed_member_content( 25, 23, 21 );
		$article   = self::factory()->post->create( array( 'post_author' => $this->member ) );
		$this->schedule();
		$request_id = (int) AccountDeletionService::job( $this->member )['request'];

		// A step killed midway: its retry is already queued, so the chain carries on.
		$first = CronScheduler::find( array( 'hook' => AccountDeletionService::STEP_HOOK, 'status' => 'pending', 'per_page' => 1 ) );
		\ActionScheduler::store()->mark_failure( (int) $first[0] );
		( new AccountDeletionService() )->run_step( $this->member, get_current_blog_id() );

		$steps = $this->run_due_steps();

		$this->assertSame( 2, $steps, '25 posts, 23 follows and 21 spaces in batches of 10 take three steps: the retried one and two more.' );
		$this->assertFalse( $this->user_exists( $this->member ) );
		$this->assertSame( 0, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = {$this->member}" ) );
		$this->assertSame( 0, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows WHERE follower_id = {$this->member}" ) );
		$this->assertSame( 0, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE user_id = {$this->member}" ) );
		$this->assertSame( 4 * count( $space_ids ), $this->count_rows( "SELECT SUM(member_count) FROM {$wpdb->prefix}bn_spaces WHERE id IN (" . implode( ',', $space_ids ) . ')' ), 'Each space loses the member exactly once.' );
		$first_admin = (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) )[0];
		$this->assertSame( $first_admin, (int) get_post( $article )->post_author, 'Site content goes to the first administrator.' );
		$this->assertSame( 'request-completed', get_post_status( $request_id ) );
		$this->assertNull( AccountDeletionService::job( $this->member ) );
	}

	public function test_a_relation_bigger_than_the_batch_needs_more_than_one_slice(): void {
		add_filter( 'buddynext_account_delete_batch', static fn(): int => 10 );
		$this->seed_member_content( 0, 15, 0 );

		$slice = ( new \BuddyNext\Profile\MemberCleanupService() )->purge_slice( $this->member, 'delete' );

		$this->assertFalse( $slice['done'] );
		$this->assertSame( 5, $this->count_rows( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}bn_follows WHERE follower_id = {$this->member}" ) );
	}

	public function test_erase_during_the_wait_waits_and_the_job_still_deletes_later(): void {
		global $wpdb;
		$this->seed_member_content( 2, 0, 0 );
		$this->schedule();
		$request_id = (int) AccountDeletionService::job( $this->member )['request'];

		$erased = ( new \BuddyNext\Privacy\PrivacyTools() )->erase( get_userdata( $this->member )->user_email );
		$this->assertTrue( $erased['done'] );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertSame( 2, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = {$this->member}" ), 'Cancel must still find everything.' );
		_wp_privacy_completed_request( $request_id ); // What core does after the erasers.

		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		add_filter( 'buddynext_account_delete_gap', '__return_zero' );
		$this->run_due_steps();

		$this->assertFalse( $this->user_exists( $this->member ), 'The wait ended: the member is deleted, never unpaused.' );
	}

	public function test_a_request_removed_behind_the_job_keeps_the_member_paused(): void {
		$this->schedule();
		wp_delete_post( (int) AccountDeletionService::job( $this->member )['request'], true );
		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );

		$this->run_due_steps();

		$this->assertTrue( $this->user_exists( $this->member ) );
		$this->assertTrue( AccountDeletionService::is_paused( $this->member ), 'Never unpause an account whose data other plugins may have erased.' );
	}

	// ── Entry points ───────────────────────────────────────────────────────────────

	public function test_app_config_carries_the_wait_contract(): void {
		$account = $this->call( 'GET', '/buddynext/v1/app/config' )->get_data()['account'];

		$this->assertSame( 'wait', $account['deletion_mode'] );
		$this->assertSame( '/buddynext/v1/account/delete', $account['deletion_path'] );
		$this->assertStringContainsString( 'paused', $account['deletion_notice'] );
	}

	public function test_the_website_row_shows_the_form_then_the_date_and_cancel(): void {
		$render = static function (): string {
			ob_start();
			buddynext_get_template( 'parts/settings-privacy-fields.php' );
			return (string) ob_get_clean();
		};

		$before = $render();
		$this->assertStringContainsString( 'id="bn-delete-password"', $before );
		$this->assertStringContainsString( 'actions.sendDeletionLink', $before );

		$this->schedule();
		$after = $render();
		$this->assertStringContainsString( 'actions.cancelAccountDeletion', $after );
		$this->assertStringNotContainsString( 'bn-delete-password', $after );
	}

	public function test_wp_admin_lists_pending_members_with_cancel(): void {
		$this->schedule();
		wp_set_current_user( $this->admin );
		$admin_view = new \BuddyNext\Admin\PendingDeletions();

		$this->assertSame( array( $this->member ), AccountDeletionService::paused_members()['ids'] );
		$actions = $admin_view->row_actions( array(), get_userdata( $this->member ) );
		$this->assertArrayHasKey( 'bn_cancel_deletion', $actions );
		$this->assertArrayNotHasKey( 'bn_cancel_deletion', $admin_view->row_actions( array(), get_userdata( $this->other ) ) );
	}

	private function end_the_wait(): void {
		$this->schedule();
		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		add_filter( 'buddynext_account_delete_gap', '__return_zero' );
	}

	public function test_a_member_made_administrator_keeps_the_account_and_everything_in_it(): void {
		global $wpdb;
		$this->seed_member_content( 3, 2, 0 );
		$this->end_the_wait();
		get_userdata( $this->member )->set_role( 'administrator' );
		$unpaused = did_action( 'buddynext_account_unpaused' );

		$this->run_due_steps();

		$this->assertTrue( $this->user_exists( $this->member ) );
		$this->assertSame( 3, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = {$this->member}" ) );
		$this->assertFalse( AccountDeletionService::is_paused( $this->member ), 'A paused administrator would have no way back.' );
		$this->assertSame( $unpaused + 1, did_action( 'buddynext_account_unpaused' ) );
	}

	public function test_with_no_administrator_nothing_is_erased_and_the_job_waits_a_day(): void {
		global $wpdb;
		$this->seed_member_content( 3, 2, 0 );
		$this->end_the_wait();
		foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
			$admin->set_role( 'editor' );
		}
		foreach ( range( 1, 5 ) as $unused ) {
			do_action( AccountDeletionService::STEP_HOOK, $this->member, get_current_blog_id() );
		}

		$this->assertSame( 3, $this->count_rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = {$this->member}" ) );
		$this->assertTrue( AccountDeletionService::is_paused( $this->member ) );
		$this->assertSame( 1, $this->pending_steps(), 'It is never given up.' );

		get_userdata( $this->admin )->set_role( 'administrator' );
		$this->run_due_steps();
		$this->assertFalse( $this->user_exists( $this->member ), 'It finishes once there is an administrator.' );
	}

	public function test_a_cancel_link_used_too_late_does_not_say_it_worked(): void {
		$this->schedule();
		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		parse_str( (string) wp_parse_url( AccountDeletionService::cancel_url( $this->member ), PHP_URL_QUERY ), $query );
		wp_set_current_user( 0 );
		$_REQUEST                  = $query;
		$_GET                      = $query;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$said                      = '';
		try {
			( new AccountDeletionService() )->handle_cancel_post();
		} catch ( \WPDieException $e ) {
			$said = $e->getMessage();
		}
		$_REQUEST                  = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertTrue( AccountDeletionService::is_paused( $this->member ) );
		$this->assertStringContainsString( 'can no longer be cancelled', $said );
	}
}
