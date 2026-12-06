<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A merged Space-post bell opens the newest post and counts posts for one person
 * (card 10570367613; owner answer: "X posted 2 new posts in Y", "X and N others"
 * only for real others).
 *
 * Two posts by one member read "qa_ben and 1 other posted" and opened the first post.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Notifications\NotificationService;
use WP_UnitTestCase;

class SpacePostMergeLinkTest extends WP_UnitTestCase {

	private int $space;

	private int $author;

	private int $reader;

	private string $space_name;

	public function set_up(): void {
		parent::set_up();
		$owner            = self::factory()->user->create();
		$this->space_name = 'Merge ' . wp_rand();
		$this->space      = (int) buddynext_service( 'spaces' )->create( $owner, array( 'name' => $this->space_name, 'slug' => 'merge-' . wp_rand( 10000, 99999 ), 'type' => 'open' ) );
		$this->author     = self::factory()->user->create( array( 'display_name' => 'Ben Author' ) );
		$this->reader     = self::factory()->user->create();
		foreach ( array( $this->author, $this->reader ) as $member ) {
			( new \BuddyNext\Spaces\SpaceMemberService() )->join( $this->space, $member );
		}
	}

	private function post_as( int $user_id ): int {
		return (int) buddynext_service( 'post_service' )->create( $user_id, array( 'type' => 'text', 'content' => 'Post ' . wp_rand(), 'space_id' => $this->space, 'privacy' => 'public' ) );
	}

	/**
	 * The reader's space-post bell entries, composed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function bell(): array {
		$items = array_values( array_filter( ( new NotificationService() )->list_for_user( $this->reader, null, 50 )['items'], static fn( $i ) => 'bn.space_new_post' === $i['type'] ) );
		$out   = array();
		foreach ( $items as $item ) {
			$out[] = array_merge( $item, buddynext_service( 'notification_message' )->compose( $item ) );
		}
		return $out;
	}

	public function test_one_post_reads_as_one_post(): void {
		$first = $this->post_as( $this->author );
		$bell  = $this->bell();

		$this->assertCount( 1, $bell );
		$this->assertSame( $first, (int) $bell[0]['object_id'] );
		$this->assertSame( sprintf( 'Ben Author posted in %s.', $this->space_name ), $bell[0]['message'] );
	}

	public function test_two_posts_by_one_member_count_posts_and_open_the_newest(): void {
		$this->post_as( $this->author );
		$second = $this->post_as( $this->author );
		$bell   = $this->bell();

		$this->assertCount( 1, $bell, 'one merged row' );
		$this->assertSame( $second, (int) $bell[0]['object_id'], 'it points at the newer post' );
		$this->assertStringContainsString( (string) $second, $bell[0]['url'] );
		$this->assertSame( sprintf( 'Ben Author posted 2 new posts in %s.', $this->space_name ), $bell[0]['message'] );
	}

	public function test_a_real_other_person_reads_as_others(): void {
		$other = self::factory()->user->create( array( 'display_name' => 'Cleo Other' ) );
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $this->space, $other );
		$this->post_as( $this->author );
		$this->post_as( $this->author );
		$third = $this->post_as( $other );
		$bell  = $this->bell();

		$this->assertCount( 1, $bell );
		$this->assertSame( $third, (int) $bell[0]['object_id'] );
		$this->assertSame( sprintf( 'Cleo Other and 1 other posted in %s.', $this->space_name ), $bell[0]['message'] );
	}

	private function remove( int $post_id, string $how ): void {
		global $wpdb;
		if ( 'deleted' === $how ) {
			buddynext_service( 'post_service' )->delete( $post_id, $this->author );
			return;
		}
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $post_id ) );
	}

	/**
	 * @return array<int,array{0:string}>
	 */
	public static function removals(): array {
		return array(
			'deleted' => array( 'deleted' ),
			'held'    => array( 'held' ),
		);
	}

	/**
	 * @dataProvider removals
	 */
	public function test_newest_post_gone_points_at_the_older_one( string $how ): void {
		$first  = $this->post_as( $this->author );
		$second = $this->post_as( $this->author );
		$this->remove( $second, $how );
		$bell = $this->bell();

		$this->assertCount( 1, $bell, 'the bell stays while a post it stands for is live' );
		$this->assertSame( $first, (int) $bell[0]['object_id'] );
		$this->assertStringContainsString( (string) $first, $bell[0]['url'] );
		$this->assertSame( sprintf( 'Ben Author posted in %s.', $this->space_name ), $bell[0]['message'], 'counts only live posts' );
	}

	/**
	 * @dataProvider removals
	 */
	public function test_older_post_gone_counts_one( string $how ): void {
		$first  = $this->post_as( $this->author );
		$second = $this->post_as( $this->author );
		$this->remove( $first, $how );
		$bell = $this->bell();

		$this->assertCount( 1, $bell );
		$this->assertSame( $second, (int) $bell[0]['object_id'] );
		$this->assertSame( sprintf( 'Ben Author posted in %s.', $this->space_name ), $bell[0]['message'] );
	}

	/**
	 * @dataProvider removals
	 */
	public function test_every_post_gone_drops_the_row_and_the_badge_agrees( string $how ): void {
		$first  = $this->post_as( $this->author );
		$second = $this->post_as( $this->author );
		$this->remove( $second, $how );
		$this->remove( $first, $how );
		$service = new NotificationService();

		$this->assertSame( array(), $this->bell() );
		$shown_unread = count( array_filter( $service->list_for_user( $this->reader, null, 50 )['items'], static fn( $i ) => ! $i['is_read'] ) );
		$this->assertSame( $shown_unread, $service->unread_count( $this->reader ), 'the badge counts only what the list shows' );
	}

	public function test_create_merge_points_at_the_newest_object(): void {
		$service = new NotificationService();
		$base    = array(
			'recipient_id' => $this->reader,
			'sender_id'    => $this->author,
			'type'         => 'bn.post_commented',
			'object_type'  => 'post',
			'group_key'    => 'qa_merge_' . wp_rand(),
		);
		$id   = $service->create( array_merge( $base, array( 'object_id' => 11 ) ) );
		$same = $service->create( array_merge( $base, array( 'object_id' => 12 ) ) );

		$this->assertSame( $id, $same, 'merged into the same row' );
		global $wpdb;
		$this->assertSame( 12, (int) $wpdb->get_var( $wpdb->prepare( "SELECT object_id FROM {$wpdb->prefix}bn_notifications WHERE id = %d", $id ) ) );
	}
}
