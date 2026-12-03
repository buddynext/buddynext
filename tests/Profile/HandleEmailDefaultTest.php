<?php
/**
 * A member whose login is an email gets a name-based handle, never one built
 * from the address (card 10553074955).
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\PageRouter;
use BuddyNext\Profile\Handle;
use BuddyNext\Profile\HandleRepair;

/**
 * New accounts at insert, existing accounts through the batched upgrade step.
 *
 * @covers \BuddyNext\Profile\Handle::default_for
 * @covers \BuddyNext\Profile\Handle::on_user_register
 * @covers \BuddyNext\Profile\HandleRepair::rename_email_shaped
 */
class HandleEmailDefaultTest extends \WP_UnitTestCase {

	/**
	 * Create an account the way wp-admin, WooCommerce or an import does.
	 *
	 * @param string $login Login (an email address here).
	 * @param array  $extra Extra userdata.
	 * @return int
	 */
	private function make( string $login, array $extra = array() ): int {
		return (int) wp_insert_user(
			array_merge(
				array(
					'user_login' => $login,
					'user_email' => $login,
					'user_pass'  => 'x' . wp_generate_password(),
				),
				$extra
			)
		);
	}

	/**
	 * Put an account back on the email-shaped nicename core wrote before this fix.
	 *
	 * @param int $user_id Member.
	 * @return string The email-shaped handle.
	 */
	private function legacy_nicename( int $user_id ): string {
		global $wpdb;
		$user   = get_userdata( $user_id );
		$legacy = sanitize_title( mb_substr( (string) $user->user_login, 0, 50 ) );
		$wpdb->update( $wpdb->users, array( 'user_nicename' => $legacy ), array( 'ID' => $user_id ) );
		delete_user_meta( $user_id, Handle::HISTORY_META );
		clean_user_cache( $user_id );
		return $legacy;
	}

	/**
	 * Run the upgrade chain to the end, the way Action Scheduler would.
	 *
	 * @return void
	 */
	private function run_upgrade(): void {
		$repair = new HandleRepair();
		$after  = 0;
		do {
			$after = $repair->rename_email_shaped( $after )['last'];
		} while ( $after > 0 );
	}

	public function test_new_email_login_gets_a_name_handle(): void {
		$id     = $this->make(
			'jp.private77@example.com',
			array(
				'first_name' => 'Jane',
				'last_name'  => 'Parker',
			)
		);
		$handle = PageRouter::member_handle( $id );

		$this->assertSame( 'jane-parker', $handle );
		$this->assertStringNotContainsString( 'private77', $handle );
		$this->assertStringNotContainsString( 'private77', PageRouter::profile_url( $id ) );
		// The default is not a member's choice, and the address never became an old handle.
		$this->assertSame( '', (string) get_user_meta( $id, 'bn_profile_slug', true ) );
		$this->assertSame( array(), Handle::history( $id ) );
		$this->assertNull( Handle::resolve( 'jp-private77example-com' ) );
	}

	public function test_new_email_login_without_a_name_falls_back_to_user_id(): void {
		// Core copies the login (the address) into display_name: that must be skipped.
		$id = $this->make( 'nobody.named@example.com' );

		$this->assertSame( 'user-' . $id, get_userdata( $id )->user_nicename );
	}

	public function test_a_name_equal_to_the_local_part_is_not_used(): void {
		$id = $this->make( 'janeparker@example.com', array( 'display_name' => 'janeparker' ) );

		$this->assertSame( 'user-' . $id, get_userdata( $id )->user_nicename );
	}

	public function test_two_members_with_one_name_get_distinct_handles(): void {
		$a = $this->make( 'a1.hidden@example.com', array( 'display_name' => 'Sam Lee' ) );
		$b = $this->make( 'b2.hidden@example.com', array( 'display_name' => 'Sam Lee' ) );

		$this->assertSame( 'sam-lee', get_userdata( $a )->user_nicename );
		$this->assertSame( 'sam-lee-2', get_userdata( $b )->user_nicename );
	}

	public function test_a_plain_username_keeps_its_handle(): void {
		$id = (int) self::factory()->user->create( array( 'user_login' => 'plain_bob' ) );

		$this->assertSame( 'plain_bob', get_userdata( $id )->user_nicename );
		$this->assertSame( 'plain_bob', Handle::default_for( get_userdata( $id ) ) );
	}

	public function test_upgrade_renames_existing_members_and_keeps_old_links(): void {
		$id     = $this->make( 'old.member@example.com', array( 'display_name' => 'Olive Member' ) );
		$legacy = $this->legacy_nicename( $id );

		$this->run_upgrade();

		$this->assertSame( 'olive-member', get_userdata( $id )->user_nicename );
		$this->assertSame( '', (string) get_user_meta( $id, 'bn_profile_slug', true ) );
		$this->assertContains( $legacy, Handle::history( $id ) );
		$this->assertSame( $id, (int) Handle::resolve( $legacy )->ID );
	}

	public function test_upgrade_leaves_a_handle_the_member_chose(): void {
		$id     = $this->make( 'chooser@example.com', array( 'display_name' => 'Chloe Chooser' ) );
		$legacy = $this->legacy_nicename( $id );
		update_user_meta( $id, 'bn_profile_slug', $legacy );

		$this->run_upgrade();

		$this->assertSame( $legacy, get_userdata( $id )->user_nicename );
	}

	public function test_upgrade_leaves_plain_usernames_alone(): void {
		$id = (int) self::factory()->user->create( array( 'user_login' => 'keepme' ) );

		$this->run_upgrade();

		$this->assertSame( 'keepme', get_userdata( $id )->user_nicename );
		$this->assertSame( array(), Handle::history( $id ) );
	}

	public function test_upgrade_batch_returns_a_keyset_cursor(): void {
		$id   = $this->make( 'cursor.check@example.com' );
		$last = ( new HandleRepair() )->rename_email_shaped( $id - 1 )['last'];

		$this->assertGreaterThanOrEqual( $id, $last );
		$this->assertSame( 0, ( new HandleRepair() )->rename_email_shaped( PHP_INT_MAX - 1 )['last'] );
	}
}
