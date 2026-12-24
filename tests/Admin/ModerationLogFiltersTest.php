<?php
/**
 * The moderation log finds a member and a Space by name.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\ModerationQueue;

/**
 * @covers \BuddyNext\Admin\ModerationQueue::log_filters
 */
class ModerationLogFiltersTest extends \WP_UnitTestCase {

	/**
	 * Clear the request.
	 */
	public function tear_down(): void {
		unset( $_GET['log_actor'], $_GET['log_target'], $_GET['log_space'] );
		parent::tear_down();
	}

	/**
	 * The query a filter field produces.
	 *
	 * @param string $param Field.
	 * @param string $text  Typed text.
	 * @return array<string,mixed>
	 */
	private function query( string $param, string $text ): array {
		$_GET = array( $param => $text );
		$run  = new \ReflectionMethod( ModerationQueue::class, 'log_filters' );
		return $run->invoke( null )['query'];
	}

	/**
	 * Names, usernames, emails and IDs all find the row; a name nobody has finds nothing.
	 */
	public function test_names_find_members_and_spaces(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sam   = self::factory()->user->create( array( 'user_login' => 'sam_h', 'display_name' => 'Sam Hollis', 'user_email' => 'sam@example.org' ) );
		$space = (int) buddynext_service( 'spaces' )->create( $sam, array( 'name' => 'Trail Runners', 'slug' => 'trail-runners-x' ) );

		foreach ( array( 'Sam Hollis', 'sam hol', 'sam_h', '@sam_h', 'sam@example.org', (string) $sam, 'Sam Hollis (@sam_h)' ) as $typed ) {
			$this->assertSame( array( 'user_id' => $sam ), $this->query( 'log_target', $typed ), $typed );
		}
		foreach ( array( 'Trail Runners', 'trail-runners-x', 'trail', (string) $space ) as $typed ) {
			$this->assertSame( array( 'space_id' => $space ), $this->query( 'log_space', $typed ), $typed );
		}
		$this->assertSame( array( 'actor_id' => 0 ), $this->query( 'log_actor', 'System' ) );
		$this->assertSame( array( 'actor_id' => 0 ), $this->query( 'log_actor', '0' ) );
		$this->assertSame( array( 'user_id' => PHP_INT_MAX ), $this->query( 'log_target', 'Nobody Here' ), 'No match lists nothing, never everything.' );
		$this->assertSame( array(), $this->query( 'log_target', '' ) );
	}

	/**
	 * A moderator with no site-admin rights learns neither whose email it is nor that a secret Space exists.
	 */
	public function test_a_moderator_cannot_look_up_emails_or_secret_spaces(): void {
		$sam    = self::factory()->user->create( array( 'user_login' => 'sam_login', 'user_nicename' => 'sam-handle', 'display_name' => 'Sam Hollis', 'user_email' => 'sam@example.org' ) );
		$secret = (int) buddynext_service( 'spaces' )->create( $sam, array( 'name' => 'Quiet Room', 'slug' => 'quiet-room-x', 'type' => 'secret' ) );
		$label  = new \ReflectionMethod( ModerationQueue::class, 'log_field_value' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( array( 'sam@example.org', 'sam_login' ) as $typed ) {
			$this->assertSame( array( 'user_id' => PHP_INT_MAX ), $this->query( 'log_target', $typed ), $typed );
		}
		$this->assertSame( array( 'user_id' => $sam ), $this->query( 'log_target', '@sam-handle' ) );
		foreach ( array( 'Quiet Room', 'quiet-room-x' ) as $typed ) {
			$this->assertSame( array( 'space_id' => PHP_INT_MAX ), $this->query( 'log_space', $typed ), $typed );
		}
		$_GET = array( 'log_space' => (string) $secret );
		$this->assertSame( (string) $secret, $label->invoke( null, 'log_space', $secret ), 'The name of a secret Space is not printed.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'space_id' => $secret ), $this->query( 'log_space', 'Quiet Room' ) );
	}
}
