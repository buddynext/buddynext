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
 * @covers \BuddyNext\Profile\Handle::apply_default
 * @covers \BuddyNext\Profile\Handle::linked_previous_owner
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
		// The default is not a member's choice. The address slug stays reserved but finds nobody.
		$this->assertSame( '', (string) get_user_meta( $id, 'bn_profile_slug', true ) );
		$this->assertContains( 'jp-private77example-com', Handle::history( $id ) );
		$this->assertNull( Handle::resolve( 'jp-private77example-com' ) );
		$this->assertNull( Handle::linked_previous_owner( 'jp-private77example-com' ) );
		$this->assertFalse( PageRouter::is_slug_available( 'jp-private77example-com', (int) self::factory()->user->create() ) );
	}

	public function test_new_email_login_without_a_name_falls_back_to_user_id(): void {
		// Core copies the login (the address) into display_name: that must be skipped.
		$id = $this->make( 'nobody.named@example.com' );

		$this->assertSame( 'user-' . $id, get_userdata( $id )->user_nicename );
	}

	public function test_a_name_equal_to_the_local_part_is_used(): void {
		// Owner decision 2026-12-03: the member's own name wins even when it matches the local part.
		$id = $this->make( 'jane.doe@company.com', array( 'display_name' => 'Jane Doe' ) );

		$this->assertSame( 'jane-doe', get_userdata( $id )->user_nicename );
	}

	public function test_a_display_name_that_is_the_address_is_not_used(): void {
		$id = $this->make( 'addr.name@example.com', array( 'display_name' => 'addr.name@example.com' ) );

		$this->assertSame( 'user-' . $id, get_userdata( $id )->user_nicename );
	}

	public function test_buddynext_signup_gets_the_name_never_the_local_part(): void {
		update_option( 'users_can_register', 1 );
		$id = ( new \BuddyNext\Auth\RegistrationService() )->create(
			array(
				'email'        => 'jane.doe131@gmail.com',
				'password'     => wp_generate_password( 16 ),
				'name'         => 'Jane Doe',
				'terms_agreed' => true,
			)
		);
		$this->assertIsInt( $id );

		$user = get_userdata( $id );
		$this->assertSame( 'jane-doe131', $user->user_login, 'The login stays the local part.' );
		$this->assertSame( 'jane-doe', PageRouter::member_handle( $id ) );
		$this->assertStringNotContainsString( 'doe131', PageRouter::profile_url( $id ) );

		// The first nicename (jane-doe131) was never shown: it must not find her, yet nobody else may take it.
		$router = new \ReflectionMethod( PageRouter::class, 'resolve_user' );
		$router->setAccessible( true );
		$this->assertNull( $router->invoke( new PageRouter(), 'jane-doe131' ), '/members/jane-doe131/ is a 404' );
		$this->assertSame( $id, (int) $router->invoke( new PageRouter(), 'jane-doe' )->ID );
		$this->assertSame( $id, (int) Handle::resolve( 'jane-doe' )->ID, '@jane-doe works' );
		$this->assertNotContains( 'jane-doe131', Handle::history( $id ) );
		$other = (int) self::factory()->user->create();
		$this->assertFalse( PageRouter::is_slug_available( 'jane-doe131', $other ) );
		$this->assertInstanceOf( \WP_Error::class, Handle::set( $other, 'jane-doe131' ) );
	}

	public function test_a_handle_that_cannot_be_had_falls_back_to_user_id(): void {
		$holder = $this->make( 'holder@example.com', array( 'display_name' => 'Taken Name' ) );
		$id     = $this->make( 'second@example.com', array( 'display_name' => 'Other Person' ) );

		$this->assertSame( 'taken-name', get_userdata( $holder )->user_nicename );
		$this->assertTrue( Handle::apply_default( $id, 'taken-name' ) );
		$this->assertSame( 'user-' . $id, get_userdata( $id )->user_nicename );
		$this->assertSame( '', (string) get_user_meta( $id, 'bn_profile_slug', true ) );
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
		// Kept so nobody else takes it, but an address typed into a URL finds nobody.
		$this->assertContains( $legacy, Handle::history( $id ) );
		$this->assertNull( Handle::resolve( $legacy ) );
		$this->assertNull( Handle::linked_previous_owner( $legacy ) );
		$this->assertFalse( PageRouter::is_slug_available( $legacy, (int) self::factory()->user->create() ) );
	}

	public function test_an_ordinary_old_handle_still_resolves(): void {
		$id = (int) self::factory()->user->create( array( 'user_login' => 'renamer' ) );
		$this->assertTrue( Handle::set( $id, 'first-pick' ) );
		$this->assertTrue( Handle::set( $id, 'second-pick' ) );

		$this->assertSame( $id, (int) Handle::resolve( 'first-pick' )->ID );
		$this->assertSame( $id, (int) Handle::linked_previous_owner( 'first-pick' )->ID );
	}

	public function test_upgrade_skips_a_member_who_chose_a_handle_after_the_scan(): void {
		$a = $this->make( 'scan.first@example.com', array( 'display_name' => 'Scan First' ) );
		$b = $this->make( 'scan.second@example.com', array( 'display_name' => 'Scan Second' ) );
		$this->legacy_nicename( $a );
		$legacy_b = $this->legacy_nicename( $b );

		// While A is being renamed (after the scan read B), B picks a handle.
		$pick = static function ( $meta_id, $user_id, $key ) use ( $a, $b ) {
			if ( $a === (int) $user_id && 'bn_profile_slug' === $key ) {
				update_user_meta( $b, 'bn_profile_slug', 'b-chose-this' );
			}
		};
		add_action( 'added_user_meta', $pick, 10, 3 );
		add_action( 'updated_user_meta', $pick, 10, 3 );
		( new HandleRepair() )->rename_email_shaped( $a - 1 );
		remove_action( 'added_user_meta', $pick, 10 );
		remove_action( 'updated_user_meta', $pick, 10 );

		$this->assertSame( 'scan-first', get_userdata( $a )->user_nicename );
		// B keeps the handle they chose (now also their nicename), never the default.
		$this->assertSame( 'b-chose-this', get_userdata( $b )->user_nicename );
		$this->assertSame( 'b-chose-this', (string) get_user_meta( $b, 'bn_profile_slug', true ) );
		$this->assertNull( Handle::resolve( $legacy_b ) );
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

	public function test_a_new_email_login_never_gets_the_address_as_its_name(): void {
		$bare  = $this->make( 'bare.name131@example.com' );
		$named = $this->make(
			'named.one131@example.com',
			array(
				'first_name' => 'Nora',
				'last_name'  => 'Named',
			)
		);

		$this->assertSame( 'user-' . $bare, get_userdata( $bare )->display_name );
		$this->assertSame( 'Nora Named', get_userdata( $named )->display_name );
	}

	public function test_upgrade_replaces_an_email_display_name_of_an_existing_member(): void {
		global $wpdb;
		$id = (int) self::factory()->user->create( array( 'user_login' => 'shopper131' ) );
		$wpdb->update( $wpdb->users, array( 'display_name' => 'shopper131@example.com' ), array( 'ID' => $id ) );
		clean_user_cache( $id );

		( new HandleRepair() )->rename_email_shaped( $id - 1, true );
		$this->assertSame( 'shopper131@example.com', get_userdata( $id )->display_name, 'a dry run writes nothing' );

		$this->run_upgrade();
		$this->assertSame( 'shopper131', get_userdata( $id )->display_name );
		$this->assertSame( 'shopper131', get_userdata( $id )->user_nicename, 'the handle is untouched' );
	}

	public function test_upgrade_moves_a_pre_116_chosen_handle_off_the_address(): void {
		global $wpdb;
		$id     = $this->make( 'early.adopter131@example.com', array( 'display_name' => 'Early Adopter' ) );
		$legacy = $this->legacy_nicename( $id );
		// Before 1.1.6 a rename wrote only bn_profile_slug; the nicename stayed on the address.
		update_user_meta( $id, 'bn_profile_slug', 'early-pick' );
		$this->assertSame( $legacy, get_userdata( $id )->user_nicename );

		$this->run_upgrade();

		$this->assertSame( 'early-pick', get_userdata( $id )->user_nicename );
		$this->assertSame( 'early-pick', (string) get_user_meta( $id, 'bn_profile_slug', true ) );
		$this->assertNull( Handle::resolve( $legacy ) );
		$this->assertFalse( PageRouter::is_slug_available( $legacy, (int) self::factory()->user->create() ) );
	}

	public function test_upgrade_falls_back_to_the_default_when_a_pre_116_handle_is_taken(): void {
		$id     = $this->make( 'late.taken131@example.com', array( 'display_name' => 'Late Taken' ) );
		$legacy = $this->legacy_nicename( $id );
		update_user_meta( $id, 'bn_profile_slug', 'taken-pick131' );
		self::factory()->user->create( array( 'user_nicename' => 'taken-pick131' ) );

		$this->run_upgrade();

		$nicename = get_userdata( $id )->user_nicename;
		$this->assertNotSame( $legacy, $nicename );
		$this->assertFalse( Handle::is_email_derived( $nicename, 'late.taken131@example.com', 'late.taken131@example.com' ) );
		$this->assertNull( Handle::resolve( $legacy ) );
	}

	public function test_a_refused_display_name_write_is_a_skip_not_a_change(): void {
		global $wpdb;
		$id = (int) self::factory()->user->create( array( 'user_login' => 'refused131' ) );
		$wpdb->update( $wpdb->users, array( 'display_name' => 'refused131@example.com' ), array( 'ID' => $id ) );
		clean_user_cache( $id );
		// A nicename over 50 characters makes core refuse the update.
		$refuse = static fn() => str_repeat( 'x', 60 );
		add_filter( 'pre_user_nicename', $refuse );

		$out = ( new HandleRepair() )->rename_email_shaped( $id - 1 );

		remove_filter( 'pre_user_nicename', $refuse );
		$this->assertSame( array( $id ), array_column( $out['skips'], 'id' ) );
		$this->assertNotContains( $id, array_column( $out['changes'], 'id' ) );
		$this->assertSame( 'refused131@example.com', get_userdata( $id )->display_name );
	}
}
