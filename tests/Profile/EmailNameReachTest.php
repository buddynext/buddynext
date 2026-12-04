<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A member whose login is an email address, with no name, never has that
 * address shown or matched on any surface a guest or another member reaches
 * (card 10571499654).
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Notifications\EmailSender;
use BuddyNext\Profile\HandleRepair;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * The reach matrix: every reader, for a guest and for another member.
 *
 * @covers \BuddyNext\Profile\Handle::hide_email_name
 * @covers \BuddyNext\Profile\Handle::keep_email_out_of_name
 * @covers \BuddyNext\Spaces\SpaceMemberService::get_members
 * @covers \BuddyNext\Spaces\SpaceMemberService::count_members
 */
class EmailNameReachTest extends \WP_UnitTestCase {

	private const EMAIL = 'leak.reach131@example.com';

	/**
	 * The email-login member with no names.
	 *
	 * @var int
	 */
	private int $member;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_cache_flush();
		$this->member = (int) wp_insert_user(
			array(
				'user_login' => self::EMAIL,
				'user_email' => self::EMAIL,
				'user_pass'  => 'x' . wp_generate_password(),
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Viewers: a guest and another member.
	 *
	 * @return array<string,int>
	 */
	private function viewers(): array {
		return array(
			'guest'  => 0,
			'member' => (int) self::factory()->user->create(),
		);
	}

	/**
	 * Assert a payload never carries the address.
	 *
	 * @param mixed  $payload Anything a reader returns.
	 * @param string $where   Surface and viewer, for the failure message.
	 * @return void
	 */
	private function assert_no_address( $payload, string $where ): void {
		$this->assertStringNotContainsString( 'leak.reach131@', (string) wp_json_encode( $payload ), $where . ' shows the address' );
	}

	public function test_rest_and_ability_readers_never_carry_the_address(): void {
		$name = (string) get_userdata( $this->member )->display_name;
		$this->assertFalse( (bool) is_email( $name ), 'stored display name' );

		$routes = array(
			array( '/buddynext/v1/members', array() ),
			array( '/buddynext/v1/members', array( 'search' => $name ) ),
			array( '/buddynext/v1/users/' . $this->member . '/profile', array() ),
			array( '/buddynext/v1/search', array( 'q' => $name ) ),
			array( '/buddynext/v1/search/members', array( 'q' => $name ) ),
			array( '/buddynext/v1/search/suggest', array( 'q' => $name ) ),
			array( '/wp/v2/users/' . $this->member, array() ),
		);
		foreach ( $this->viewers() as $who => $viewer ) {
			wp_set_current_user( $viewer );
			foreach ( $routes as $route ) {
				$request = new WP_REST_Request( 'GET', $route[0] );
				$request->set_query_params( $route[1] );
				$this->assert_no_address( rest_do_request( $request )->get_data(), $route[0] . ' for ' . $who );
			}
			if ( function_exists( 'wp_get_ability' ) && wp_get_ability( 'buddynext-members/get-profile' ) ) {
				$this->assert_no_address( wp_get_ability( 'buddynext-members/get-profile' )->execute( array( 'id' => $this->member ) ), 'get-profile ability for ' . $who );
			}
		}
	}

	public function test_a_later_save_never_makes_the_address_the_name(): void {
		// profile.php offers the username as a "display name publicly as" choice.
		wp_update_user(
			array(
				'ID'           => $this->member,
				'display_name' => self::EMAIL,
			)
		);
		$this->assertSame( 'user-' . $this->member, get_userdata( $this->member )->display_name );

		update_user_meta( $this->member, 'first_name', 'Lena' );
		update_user_meta( $this->member, 'last_name', 'Reach' );
		wp_update_user(
			array(
				'ID'           => $this->member,
				'display_name' => self::EMAIL,
			)
		);
		$this->assertSame( 'Lena Reach', get_userdata( $this->member )->display_name );

		wp_update_user(
			array(
				'ID'           => $this->member,
				'display_name' => 'Lena R.',
			)
		);
		$this->assertSame( 'Lena R.', get_userdata( $this->member )->display_name, 'a real name is kept' );
	}

	public function test_upgrade_clears_the_address_from_the_search_index(): void {
		global $wpdb;
		// A member from before the fix: the address is their name and their index title.
		$wpdb->update( $wpdb->users, array( 'display_name' => self::EMAIL ), array( 'ID' => $this->member ) );
		clean_user_cache( $this->member );
		buddynext_service( 'profiles' )->index_user( $this->member );
		$title = "SELECT title FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'user' AND object_id = %d";
		$this->assertSame( self::EMAIL, $wpdb->get_var( $wpdb->prepare( $title, $this->member ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		( new HandleRepair() )->rename_email_shaped( $this->member - 1 );

		$this->assertSame( 'user-' . $this->member, get_userdata( $this->member )->display_name );
		$this->assertSame( 'user-' . $this->member, $wpdb->get_var( $wpdb->prepare( $title, $this->member ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_space_member_search_never_matches_the_login(): void {
		$owner = (int) self::factory()->user->create();
		$space = ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Email Reach Space',
				'slug' => 'email-reach-space',
				'type' => 'open',
			)
		);
		$service = new SpaceMemberService();
		$service->join( $space, $this->member );

		foreach ( $this->viewers() as $who => $viewer ) {
			foreach ( array( 'leak.reach131', 'example.com' ) as $term ) {
				$ids = array_map( static fn( $row ): int => (int) ( is_array( $row ) ? $row['user_id'] : $row->user_id ), $service->get_members( $space, $viewer, 20, 0, array( 'search' => $term ) ) );
				$this->assertNotContains( $this->member, $ids, "roster search '{$term}' for {$who}" );
				$this->assertSame( 0, $service->count_members( $space, $viewer, array( 'search' => $term ) ), "roster count '{$term}' for {$who}" );
			}
		}
		$across = $service->list_members_across_spaces(
			array(
				'space_ids' => array( $space ),
				'search'    => 'leak.reach131',
			)
		);
		$this->assert_no_address( $across, 'members across spaces' );
		$this->assertSame( 0, (int) ( $across['total'] ?? 0 ), 'members across spaces search' );
	}

	public function test_email_to_another_member_never_names_the_login(): void {
		global $wpdb;
		// Only a raw write can leave the name empty; the sender then falls back.
		$wpdb->update( $wpdb->users, array( 'display_name' => '' ), array( 'ID' => $this->member ) );
		clean_user_cache( $this->member );

		$method = new \ReflectionMethod( EmailSender::class, 'get_display_name' );
		$sender = ( new \ReflectionClass( EmailSender::class ) )->newInstanceWithoutConstructor();
		$this->assert_no_address( $method->invoke( $sender, $this->member ), 'email sender name' );
	}
}
