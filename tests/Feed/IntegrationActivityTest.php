<?php
/**
 * Tests for the shared integration feed-activity helper.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Core\Installer;

/**
 * Tests the shared integration feed-activity helper (publish/remove/render).
 *
 * @covers \BuddyNext\Feed\IntegrationActivity
 */
class IntegrationActivityTest extends \WP_UnitTestCase {

	/**
	 * A seeded member id used as the activity author.
	 *
	 * @var int
	 */
	private int $member_id;

	/**
	 * Install the schema and seed a member.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->member_id = self::factory()->user->create();
	}

	/**
	 * A partner's card is published for an author whose email is not verified.
	 *
	 * The partner plugin already accepted and published the content. Dropping its
	 * card left a forum topic visible in the forum and missing from the feed, with
	 * no error anywhere. The member's own posting stays gated.
	 *
	 * @return void
	 */
	public function test_publish_is_not_blocked_by_an_unverified_author(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', time() - DAY_IN_SECONDS );
		$author = self::factory()->user->create();
		$this->assertFalse( buddynext_service( 'verification' )->is_verified( $author ), 'Fixture: the author is unverified.' );

		$id = IntegrationActivity::publish( $author, 'started a discussion', 'https://example.test/s/general/t/unverified/', 'Unverified topic' );
		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );

		$own = ( new \BuddyNext\Feed\PostService() )->create(
			$author,
			array(
				'type'    => 'text',
				'content' => 'My own post',
			)
		);
		$this->assertWPError( $own );
		$this->assertSame( 'email_unverified', $own->get_error_code() );
	}

	/**
	 * An owner can keep unverified members' partner cards out with one filter.
	 *
	 * @return void
	 */
	public function test_partner_card_verification_can_be_required_by_filter(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', time() - DAY_IN_SECONDS );
		$author = self::factory()->user->create();
		add_filter( 'buddynext_partner_card_requires_verification', '__return_true' );

		$result = IntegrationActivity::publish( $author, 'started a discussion', 'https://example.test/s/general/t/held/', 'Held topic' );

		remove_filter( 'buddynext_partner_card_requires_verification', '__return_true' );
		$this->assertWPError( $result );
		$this->assertSame( 'email_unverified', $result->get_error_code() );
	}

	/**
	 * A bare publish() records a public link post for the member.
	 *
	 * @return void
	 */
	public function test_publish_creates_a_link_post(): void {
		global $wpdb;

		$url = 'https://example.test/discussions/55/';
		$id  = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url, 'Welcome thread' );

		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT user_id, type, link_url FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ),
			ARRAY_A
		);
		$this->assertSame( (int) $this->member_id, (int) $row['user_id'] );
		$this->assertSame( 'link', $row['type'] );
		$this->assertSame( $url, $row['link_url'] );
	}

	/**
	 * set_space_by_meta() moves every card of a partner id, keeps the card, and
	 * gives it the audience publish() would; a withdraw and restore still find it.
	 *
	 * @return void
	 */
	public function test_set_space_by_meta_moves_cards_and_their_audience(): void {
		global $wpdb;
		$id  = IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/event/9/', 'Meetup', 'event', '', 3, array( 'event_id' => 9 ) );
		$row = static fn() => $wpdb->get_row( $wpdb->prepare( "SELECT space_id, privacy, status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );

		$this->assertSame( 1, IntegrationActivity::set_space_by_meta( 'event', 'event_id', 9, 4 ) );
		$this->assertSame( 4, (int) $row()->space_id );
		$this->assertSame( 'space_members', $row()->privacy );
		$this->assertSame( 0, IntegrationActivity::set_space_by_meta( 'event', 'event_id', 9, 4 ), 'already there: untouched' );

		$this->assertSame( 1, IntegrationActivity::set_space_by_meta( 'event', 'event_id', 9, 0 ) );
		$this->assertNull( $row()->space_id );
		$this->assertSame( 'public', $row()->privacy );
		$this->assertSame( 'published', $row()->status );
	}

	/**
	 * refresh_by_meta() brings every card of a partner id up to date and leaves
	 * each card's own fields, and other partner ids, alone.
	 *
	 * @return void
	 */
	public function test_refresh_by_meta_updates_every_card_of_the_id(): void {
		$attendee  = self::factory()->user->create();
		$facts     = array(
			'event_id' => 9,
			'day'      => '20',
			'month'    => 'Sep',
		);
		$organiser = IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/event/9/', 'Meetup', 'event', '', 0, $facts + array( 'relation' => 'organizing' ) );
		$going     = IntegrationActivity::publish( $attendee, 'is attending', 'https://example.test/event/9/?going=' . $attendee, 'Meetup', 'event', '', 0, $facts + array( 'relation' => 'attending' ) );
		$other     = IntegrationActivity::publish(
			$attendee,
			'is attending',
			'https://example.test/event/10/',
			'Other',
			'event',
			'',
			0,
			array(
				'event_id' => 10,
				'day'      => '20',
			)
		);
		$meta      = static fn( int $id ): array => (array) ( new \BuddyNext\Feed\PostService() )->get( $id )['link_meta'];

		$this->assertSame(
			2,
			IntegrationActivity::refresh_by_meta(
				'event',
				'event_id',
				9,
				array(
					'day'   => '18',
					'month' => 'Oct',
					'title' => 'Meetup, moved',
				)
			)
		);

		$this->assertSame( array( '18', 'Oct', 'Meetup, moved', 'attending' ), array( $meta( $going )['day'], $meta( $going )['month'], $meta( $going )['title'], $meta( $going )['relation'] ) );
		$this->assertSame( array( '18', 'organizing' ), array( $meta( $organiser )['day'], $meta( $organiser )['relation'] ) );
		$this->assertSame( '20', $meta( $other )['day'], 'Another event is not touched.' );
		$this->assertStringContainsString( 'going=', (string) $meta( $going )['url'], 'The attendee link is kept.' );
	}

	/**
	 * A partner rename reaches the cards in place: new title, text, picture and address, the card's own
	 * moment and members untouched, withdrawn cards skipped on request, a member's cards alone on request.
	 *
	 * @return void
	 */
	public function test_refresh_by_meta_renames_cards_in_place_and_follows_a_new_address(): void {
		global $wpdb;
		$other = self::factory()->user->create();
		$facts = array( 'course_id' => 7, 'title' => 'Old', 'description' => 'old text', 'image' => 'https://example.test/old.jpg' );
		$mine  = IntegrationActivity::publish( $this->member_id, 'completed a course', 'https://example.test/course/old/?bn_learner=' . $this->member_id, 'Old', 'course', 'old text', 0, $facts );
		$theirs = IntegrationActivity::publish( $other, 'completed a course', 'https://example.test/course/old/?bn_learner=' . $other, 'Old', 'course', 'old text', 0, $facts );
		$cert  = IntegrationActivity::publish( $other, 'earned a certificate', 'https://example.test/verify/abc/', 'Old', 'course', 'old text', 0, $facts );
		$date  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $mine ) );
		IntegrationActivity::withdraw( 'https://example.test/course/old/?bn_learner=' . $other, 'course' );

		$fields = array( 'title' => 'New', 'description' => 'new text', 'image' => 'https://example.test/new.jpg' );
		$opts   = array( 'published_only' => true, 'link_url' => 'https://example.test/course/new/', 'link_arg' => 'bn_learner' );
		$this->assertSame( 1, IntegrationActivity::refresh_cards_by_meta( 'course', 'course_id', 7, $fields, $opts + array( 'user_id' => $this->member_id ) ), 'Only that member\'s published card.' );

		$post = ( new \BuddyNext\Feed\PostService() )->get( $mine );
		$this->assertSame( 'New', $post['link_meta']['title'] );
		$this->assertSame( 'new text', $post['link_meta']['description'] );
		$this->assertSame( 'https://example.test/new.jpg', $post['link_meta']['thumbnail'] );
		$this->assertSame( 'https://example.test/course/new/?bn_learner=' . $this->member_id, $post['link_url'] );
		$this->assertSame( $post['link_url'], $post['link_meta']['url'] );
		$this->assertSame( $date, (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $mine ) ), 'The moment is kept.' );
		$this->assertSame( 'Old', ( new \BuddyNext\Feed\PostService() )->get( $theirs )['link_meta']['title'], 'Withdrawn card and other members are skipped.' );

		// Every published card of the course; the certificate card keeps its own address.
		IntegrationActivity::refresh_cards_by_meta( 'course', 'course_id', 7, $fields, $opts );
		$this->assertSame( 'New', ( new \BuddyNext\Feed\PostService() )->get( $cert )['link_meta']['title'] );
		$this->assertSame( 'https://example.test/verify/abc/', ( new \BuddyNext\Feed\PostService() )->get( $cert )['link_url'] );
	}

	/**
	 * A batch stops at its size and hands back where to carry on.
	 *
	 * @return void
	 */
	public function test_refresh_by_meta_batches_with_a_cursor(): void {
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = IntegrationActivity::publish( self::factory()->user->create(), 'x', 'https://example.test/c/' . $i . '/', 'T', 'course', '', 0, array( 'course_id' => 8 ) );
		}
		$next  = null;
		$total = IntegrationActivity::refresh_cards_by_meta( 'course', 'course_id', 8, array( 'title' => 'N' ), array( 'batch' => 2 ), $next );
		$this->assertSame( 2, $total );
		$this->assertNotNull( $next );
		$total += IntegrationActivity::refresh_cards_by_meta( 'course', 'course_id', 8, array( 'title' => 'N' ), array( 'batch' => 2, 'after_id' => $next ), $next );
		$this->assertSame( 3, $total );
		$this->assertNull( $next );
	}

	/**
	 * rewrite_by_meta() changes a card's text and link in place, never its moment,
	 * and refuses a link another card already owns.
	 *
	 * @return void
	 */
	public function test_rewrite_by_meta_keeps_the_card_and_its_moment(): void {
		global $wpdb;
		$id     = IntegrationActivity::publish( $this->member_id, 'earned a certificate', 'https://example.test/verify/a/', 'Go', 'course', '', 0, array( 'certificate_id' => 5 ) );
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT created_at, last_activity_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );

		$this->assertSame( 1, IntegrationActivity::rewrite_by_meta( 'course', 'certificate_id', 5, 'completed a course', 'https://example.test/course/go/', 'Go', '', array( 'course_id' => 2 ) ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT content, link_url, link_meta, created_at, last_activity_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
		$this->assertSame( 'completed a course', $row->content );
		$this->assertSame( 'https://example.test/course/go/', $row->link_url );
		$this->assertSame( $before->created_at, $row->created_at );
		$this->assertSame( $before->last_activity_at, $row->last_activity_at, 'never bumped' );
		$meta = json_decode( (string) $row->link_meta, true );
		$this->assertSame( 2, (int) $meta['course_id'] );
		$this->assertArrayNotHasKey( 'certificate_id', $meta, 'the snapshot is replaced, not merged' );

		IntegrationActivity::publish( $this->member_id, 'earned a certificate', 'https://example.test/verify/b/', 'Go', 'course', '', 0, array( 'certificate_id' => 6 ) );
		$this->assertSame( 0, IntegrationActivity::rewrite_by_meta( 'course', 'certificate_id', 6, 'completed a course', 'https://example.test/course/go/' ), 'one card per link: the target is taken' );
	}

	/**
	 * rewrite() upgrades the card that has a link, in place, and leaves another
	 * member's card of the same course alone.
	 *
	 * @return void
	 */
	public function test_rewrite_by_link_upgrades_only_that_card(): void {
		global $wpdb;
		$other = self::factory()->user->create();
		$mine  = IntegrationActivity::publish( $this->member_id, 'completed a course', 'https://example.test/course/go/?bn_learner=1', 'Go', 'course', '', 0, array( 'course_id' => 2 ) );
		$their = IntegrationActivity::publish( $other, 'completed a course', 'https://example.test/course/go/?bn_learner=2', 'Go', 'course', '', 0, array( 'course_id' => 2 ) );
		$when  = $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $mine ) );

		$this->assertSame(
			1,
			IntegrationActivity::rewrite(
				'https://example.test/course/go/?bn_learner=1',
				'course',
				'earned a certificate',
				'https://example.test/verify/a/',
				'Go',
				'',
				array(
					'course_id'      => 2,
					'certificate_id' => 9,
				)
			)
		);

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT content, link_url, link_meta, created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $mine ) );
		$this->assertSame( 'earned a certificate', $row->content );
		$this->assertSame( 'https://example.test/verify/a/', $row->link_url );
		$this->assertSame( $when, $row->created_at );
		$this->assertSame( 9, (int) json_decode( (string) $row->link_meta, true )['certificate_id'] );
		$this->assertSame( 'completed a course', $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}bn_posts WHERE id = %d", $their ) ) );

		$this->assertSame( 0, IntegrationActivity::rewrite( 'https://example.test/course/none/', 'course', 'x', 'https://example.test/verify/z/' ), 'no card has that link' );
		$this->assertSame( 0, IntegrationActivity::rewrite( 'https://example.test/course/go/?bn_learner=2', 'course', 'x', 'https://example.test/verify/a/' ), 'one card per link: the target is taken' );
	}

	/**
	 * A typed publish() records the type and merges the meta into link_meta.
	 *
	 * @return void
	 */
	public function test_publish_accepts_a_typed_type_and_merges_meta_into_link_meta(): void {
		global $wpdb;

		$url = 'https://example.test/event/88/';
		$id  = IntegrationActivity::publish(
			$this->member_id,
			'is attending',
			$url,
			'Scale Test Event',
			'event',
			'',
			0,
			array(
				'image'    => 'https://example.test/cover.jpg',
				'event_id' => 88,
				'city'     => 'Lagos',
				'relation' => 'attending',
			)
		);

		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT type, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ),
			ARRAY_A
		);
		$this->assertSame( 'event', $row['type'], 'the event type is accepted (was rejected as invalid_post_type before)' );

		$meta = json_decode( (string) $row['link_meta'], true );
		$this->assertSame( 'Scale Test Event', $meta['title'], 'defaults preserved' );
		$this->assertSame( 'https://example.test/cover.jpg', $meta['image'], 'meta overrides the default image' );
		$this->assertSame( 88, $meta['event_id'], 'typed payload carried' );
		$this->assertSame( 'Lagos', $meta['city'] );
		$this->assertSame( 'attending', $meta['relation'] );
	}

	/**
	 * A second identical publish() does not create a duplicate card.
	 *
	 * @return void
	 */
	public function test_publish_is_idempotent(): void {
		$url    = 'https://example.test/discussions/56/';
		$first  = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url );
		$second = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url );

		$this->assertGreaterThan( 0, $first );
		$this->assertSame( 0, $second, 'a second identical card is not created' );
	}

	/**
	 * Rejects a missing member id or link url.
	 *
	 * @return void
	 */
	public function test_publish_rejects_invalid_input(): void {
		$this->assertInstanceOf( \WP_Error::class, IntegrationActivity::publish( 0, 'x', 'https://x/' ) );
		$this->assertInstanceOf( \WP_Error::class, IntegrationActivity::publish( $this->member_id, 'x', '' ) );
	}

	/**
	 * withdraw() then restore() brings back the SAME card — same id, same original
	 * date — instead of the delete + re-create that resurfaced the thread as new.
	 *
	 * This is the core of card 10320560928: an unpublish → republish round trip must
	 * not mint a new card. withdraw() hides the card ('draft', kept out of feeds);
	 * restore() brings it back 'published'.
	 *
	 * @return void
	 */
	public function test_withdraw_then_restore_preserves_the_same_card(): void {
		global $wpdb;

		$url = 'https://example.test/discussions/221/';
		$id  = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url, 'Critique thread', 'discussion' );
		$this->assertGreaterThan( 0, $id );

		$before = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status, created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ),
			ARRAY_A
		);
		$this->assertSame( 'published', $before['status'] );

		// Unpublish → the card is withdrawn, not deleted: the SAME row survives,
		// hidden from feeds ('draft').
		$this->assertTrue( IntegrationActivity::withdraw( $url, 'discussion' ) );
		$withdrawn = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status, created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ),
			ARRAY_A
		);
		$this->assertNotNull( $withdrawn, 'the card row is preserved, not deleted' );
		$this->assertSame( 'draft', $withdrawn['status'], 'a withdrawn card is hidden from every feed' );

		// Republish → the SAME card comes back published, with its original date.
		$this->assertTrue( IntegrationActivity::restore( $url, 'discussion' ) );
		$after = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status, created_at FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ),
			ARRAY_A
		);
		$this->assertSame( (int) $before['id'], (int) $after['id'], 'same card id, not a new one' );
		$this->assertSame( 'published', $after['status'] );
		$this->assertSame( $before['created_at'], $after['created_at'], 'the original date is kept — the thread does not resurface as new' );
	}

	/**
	 * A comment on the card survives the round trip because the card id — which the
	 * comment's object_id points at — never changes. The delete + re-create bug left
	 * comments pointing at a post that no longer existed.
	 *
	 * @return void
	 */
	public function test_comments_are_not_orphaned_by_a_withdraw_restore_round_trip(): void {
		global $wpdb;

		$url = 'https://example.test/discussions/222/';
		$id  = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url, 'Thread with replies', 'discussion' );
		$this->assertGreaterThan( 0, $id );

		// A member reply on the feed card, keyed on the card id.
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'user_id'     => $this->member_id,
				'object_type' => 'post',
				'object_id'   => $id,
				'content'     => 'a reply',
			),
			array( '%d', '%s', '%d', '%s' )
		);

		IntegrationActivity::withdraw( $url, 'discussion' );
		IntegrationActivity::restore( $url, 'discussion' );

		$still_valid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments c
				 JOIN {$wpdb->prefix}bn_posts p ON p.id = c.object_id
				 WHERE c.object_id = %d",
				$id
			)
		);
		$this->assertSame( 1, $still_valid, 'the reply still points at a card that exists — never orphaned' );
	}

	/**
	 * withdraw()/restore() never fight moderation: a card a moderator hid to
	 * under_review is neither withdrawn (it is not 'published') nor restored (it is
	 * not 'draft'), so an author toggling the source cannot un-hide reported content.
	 *
	 * @return void
	 */
	public function test_withdraw_and_restore_leave_a_moderated_card_alone(): void {
		global $wpdb;

		$url = 'https://example.test/discussions/223/';
		$id  = IntegrationActivity::publish( $this->member_id, 'started a discussion', $url, 'Reported thread', 'discussion' );

		// A moderator hid it.
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'under_review' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );

		$this->assertFalse( IntegrationActivity::withdraw( $url, 'discussion' ), 'withdraw only touches a published card' );
		$this->assertFalse( IntegrationActivity::restore( $url, 'discussion' ), 'restore only touches a withdrawn (draft) card' );

		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
		$this->assertSame( 'under_review', $status, 'the moderator hold is untouched' );
	}

	/**
	 * Builds a linked bridge card from the post-body args.
	 *
	 * @return void
	 */
	/**
	 * A text-only type (a job, a discussion) never draws a picture, even from a card stored before that rule.
	 */
	public function test_a_text_only_card_type_ignores_a_stored_picture(): void {
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['job'] = array(
					'label'   => 'Job Listing',
					'icon'    => 'briefcase',
					'picture' => false,
				);
				return $types;
			}
		);
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'job',
				'post_content' => 'posted a new job',
				'link_preview' => array(
					'url'   => 'https://example.test/jobs/baker/',
					'title' => 'Baker',
					'thumb' => 'https://example.test/old-job-image.jpg',
				),
			)
		);
		remove_all_filters( 'buddynext_integration_card_types' );

		$this->assertStringContainsString( 'Baker', $html );
		$this->assertStringNotContainsString( '<img', $html, 'no picture for a text-only card' );
		$this->assertStringNotContainsString( 'has-cover', $html );
		$this->assertTrue( IntegrationActivity::is_text_only( 'discussion' ) );
	}

	/**
	 * Every read of a discussion card drops its stored picture; the stored row is left alone.
	 */
	public function test_a_discussion_card_read_drops_a_stored_picture(): void {
		global $wpdb;

		$id = IntegrationActivity::publish( $this->member_id, 'started a discussion', 'https://example.test/discussions/77/', 'Old thread', 'discussion', '', 0, array( 'image' => 'https://example.test/old.jpg' ) );
		$this->assertGreaterThan( 0, (int) $id );

		$meta = (array) ( new \BuddyNext\Feed\PostService() )->get( (int) $id )['link_meta'];
		$this->assertArrayNotHasKey( 'image', $meta );
		$this->assertArrayNotHasKey( 'thumbnail', $meta );
		$this->assertStringContainsString( 'old.jpg', (string) $wpdb->get_var( $wpdb->prepare( "SELECT link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d", (int) $id ) ), 'the stored data is untouched' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_render_bridge_card_builds_a_linked_card(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'course',
				'post_content' => 'completed a course',
				'link_preview' => array(
					'url'   => 'https://example.test/courses/php-101/',
					'title' => 'PHP 101',
				),
			),
			'graduation-cap',
			'Course'
		);

		$this->assertStringContainsString( 'bn-post-card__bridge-card--course', $html, 'the type modifier is applied' );
		$this->assertStringContainsString( 'Course', $html, 'the source label renders' );
		$this->assertStringContainsString( 'href="https://example.test/courses/php-101/"', $html, 'the card links OUT to the partner page' );
		$this->assertStringContainsString( 'PHP 101', $html, 'the linked title is the content title' );
	}

	/**
	 * Every partner card type (the renderer all bridges share) is the one feed block: box, icon + label kicker, title.
	 *
	 * @dataProvider shared_block_types
	 *
	 * @param string $type Card post type.
	 */
	public function test_every_card_type_renders_the_shared_block( string $type ): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => $type,
				'link_preview' => array(
					'url'   => 'https://example.test/item/',
					'title' => 'An item',
				),
			),
			'link',
			'Kind'
		);

		$this->assertStringContainsString( 'bn-post-card__bridge-card', $html, "$type: the shared box" );
		$this->assertStringContainsString( 'bn-post-card__bridge-kind', $html, "$type: the kicker row" );
		$this->assertStringContainsString( 'bn-post-card__bridge-icon', $html, "$type: the kicker icon" );
		$this->assertStringContainsString( 'bn-post-card__bridge-source', $html, "$type: the kicker label" );
		$this->assertStringContainsString( 'bn-post-card__bridge-title', $html, "$type: the title" );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function shared_block_types(): array {
		$types = array( 'job', 'resume', 'listing', 'course', 'certificate', 'course_completed', 'badge', 'media', 'video', 'audio', 'album', 'document', 'file' );
		return array_combine( $types, array_map( static fn( string $t ): array => array( $t ), $types ) );
	}

	public function test_a_description_that_repeats_the_title_is_dropped(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'course',
				'link_preview' => array(
					'url'   => 'https://example.test/courses/php-101/',
					'title' => 'Senior PHP developer',
					'desc'  => 'Senior PHP Developer',
				),
			),
			'graduation-cap',
			'Course'
		);
		$this->assertStringNotContainsString( 'bridge-text', $html );
	}

	/**
	 * Returns an empty string with no url so the seam uses plain text.
	 *
	 * @return void
	 */
	public function test_render_bridge_card_without_a_url_falls_back_to_text(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'badge',
				'post_content' => 'earned a badge',
				'link_preview' => array( 'url' => '' ),
			),
			'award',
			'Badge'
		);

		$this->assertSame( '', $html, 'no link → empty so the seam falls back to the plain-text body' );
	}

	/**
	 * Uses the trimmed verb when the card has no title.
	 *
	 * @return void
	 */
	public function test_render_bridge_card_falls_back_to_trimmed_verb_when_untitled(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'listing',
				'post_content' => 'added a new listing',
				'link_preview' => array( 'url' => 'https://example.test/l/9/' ),
			),
			'store',
			'Listing'
		);

		$this->assertStringContainsString( 'added a new listing', $html, 'a titleless card shows the trimmed verb' );
	}

	/**
	 * The verb belongs in the post header ("Alice added a new listing"), never
	 * inside the card body, and is not printed again over a title that is the verb.
	 *
	 * @return void
	 */
	public function test_action_line_moves_the_verb_out_of_the_card_body(): void {
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['listing'] = array(
					'label' => 'Listing',
					'icon'  => 'store',
				);
				return $types;
			}
		);

		$this->assertSame( 'added a new listing', IntegrationActivity::action_line( 'listing', ' added a new listing ', 'Corner Cafe' ) );
		$this->assertSame( '', IntegrationActivity::action_line( 'listing', 'added a new listing', 'added a new listing' ), 'a verb that is the title is not said twice' );
		$this->assertSame( '', IntegrationActivity::action_line( 'text', 'hello there', 'Corner Cafe' ), 'a member\'s own post has no action line' );

		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'listing',
				'post_content' => 'added a new listing',
				'link_preview' => array(
					'url'   => 'https://example.test/l/9/',
					'title' => 'Corner Cafe',
				),
			),
			'store',
			'Listing'
		);
		$this->assertStringNotContainsString( 'added a new listing', $html, 'the card body shows the item only; the header names the action' );
		$this->assertStringContainsString( 'Corner Cafe', $html );
	}

	/**
	 * Deletes the card for a partner page.
	 *
	 * @return void
	 */
	public function test_remove_deletes_the_card(): void {
		global $wpdb;

		$url = 'https://example.test/discussions/77/';
		IntegrationActivity::publish( $this->member_id, 'started a discussion', $url );

		$removed = IntegrationActivity::remove( $url );
		$this->assertGreaterThan( 0, $removed );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE link_url = %s", $url )
		);
		$this->assertSame( 0, $count );
	}

	/**
	 * Removes every card for one partner id, and a different id whose value merely
	 * shares a digit prefix (60 vs 600) is NOT matched.
	 *
	 * @return void
	 */
	public function test_remove_by_meta_matches_the_exact_id_only(): void {
		global $wpdb;

		// Two cards for entity 60 (an organizer card + an attendee card).
		IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/event/a/', 'A', 'event', '', 0, array( 'event_id' => 60 ) );
		IntegrationActivity::publish( $this->member_id, 'is attending', 'https://example.test/event/a/?bn_rsvp=5', 'A', 'event', '', 0, array( 'event_id' => 60 ) );
		// A different entity whose id shares a prefix — must survive a 60 removal.
		IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/event/b/', 'B', 'event', '', 0, array( 'event_id' => 600 ) );

		$removed = IntegrationActivity::remove_by_meta( 'event', 'event_id', 60 );
		$this->assertSame( 2, $removed, 'both event-60 cards are removed by the stamped id' );

		$survives = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE type = 'event' AND link_url = %s", 'https://example.test/event/b/' )
		);
		$this->assertSame( 1, $survives, 'event 600 is not matched by a 60 removal (exact id, not a LIKE)' );
	}

	/**
	 * withdraw_by_meta()/restore_by_meta() move every card for one partner id between
	 * hidden and live WITHOUT deleting — an event's organizer + attendee cards
	 * withdrawn together when it is cancelled and restored together when reinstated,
	 * same ids and comments. A different id sharing a digit prefix is untouched.
	 *
	 * @return void
	 */
	public function test_withdraw_and_restore_by_meta_move_the_whole_set_reversibly(): void {
		global $wpdb;

		IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/ev/a/', 'A', 'event', '', 0, array( 'event_id' => 70 ) );
		IntegrationActivity::publish( $this->member_id, 'is attending', 'https://example.test/ev/a/?bn_rsvp=5', 'A', 'event', '', 0, array( 'event_id' => 70 ) );
		IntegrationActivity::publish( $this->member_id, 'scheduled an event', 'https://example.test/ev/b/', 'B', 'event', '', 0, array( 'event_id' => 700 ) );

		$published_70 = static function () use ( $wpdb ): int {
			return (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts p
				 WHERE type = 'event' AND status = 'published'
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.event_id' ) ) AS UNSIGNED ) = 70"
			);
		};
		$ids_70       = static function () use ( $wpdb ): array {
			return array_map(
				'intval',
				(array) $wpdb->get_col(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					 WHERE type = 'event'
					   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.event_id' ) ) AS UNSIGNED ) = 70
					 ORDER BY id"
				)
			);
		};

		$this->assertSame( 2, $published_70(), 'both event-70 cards start on the feed' );
		$before = $ids_70();

		// Withdraw the whole event-70 set.
		$this->assertSame( 2, IntegrationActivity::withdraw_by_meta( 'event', 'event_id', 70 ) );
		$this->assertSame( 0, $published_70(), 'both event-70 cards leave the feed' );
		$this->assertSame( $before, $ids_70(), 'the rows are preserved, not deleted' );
		// A prefix-sharing id (700) is untouched by a 70 withdrawal.
		$status_700 = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE type = 'event' AND link_url = %s", 'https://example.test/ev/b/' ) );
		$this->assertSame( 'published', $status_700, 'event 700 is not touched by a 70 withdrawal (exact id, not a LIKE)' );

		// Restore the set — same ids, back on the feed.
		$this->assertSame( 2, IntegrationActivity::restore_by_meta( 'event', 'event_id', 70 ) );
		$this->assertSame( 2, $published_70(), 'both event-70 cards are back on the feed' );
		$this->assertSame( $before, $ids_70(), 'the SAME card ids — no duplicates, no orphaned comments' );
	}

	/**
	 * remove() (the URL path) cascades the card's comments and their child rows, not
	 * just the bn_posts row. A permanent bridge delete — a listing/course/event/
	 * discussion purged upstream — used to drop the card and leave every commenter's
	 * bn_comments row (and its reactions/notifications/reports) dangling. delete_by_link
	 * now routes through the same cascade delete_by_link_meta_int already used.
	 *
	 * @return void
	 */
	public function test_remove_by_link_cascades_the_cards_comments(): void {
		global $wpdb;

		$url = 'https://example.test/listing/42/';
		$id  = IntegrationActivity::publish( $this->member_id, 'listed a business', $url, 'Cafe', 'listing' );
		$this->assertIsInt( $id );

		$other = self::factory()->user->create();
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'object_type' => 'post',
				'object_id'   => $id,
				'user_id'     => $other,
				'content'     => 'nice',
			),
			array( '%s', '%d', '%d', '%s' )
		);
		$comment_id = (int) $wpdb->insert_id;
		$this->assertGreaterThan( 0, $comment_id );
		$wpdb->insert(
			$wpdb->prefix . 'bn_reactions',
			array(
				'object_type' => 'comment',
				'object_id'   => $comment_id,
				'user_id'     => $other,
				'emoji'       => 'like',
			),
			array( '%s', '%d', '%d', '%s' )
		);

		$this->assertSame( 1, IntegrationActivity::remove( $url, 'listing' ), 'the card is removed' );

		$card_left    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
		$comment_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d", $id ) );
		$react_left   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_reactions WHERE object_type = 'comment' AND object_id = %d", $comment_id ) );

		$this->assertSame( 0, $card_left, 'the card row is gone' );
		$this->assertSame( 0, $comment_left, 'the comment is cascaded, not orphaned' );
		$this->assertSame( 0, $react_left, 'the comment reaction is cascaded, not orphaned' );
	}

	/**
	 * is_mirror() is true only inside as_mirror(), survives nesting, and resets
	 * when the write throws.
	 */
	public function test_mirror_flag_is_scoped_to_the_write(): void {
		$this->assertFalse( IntegrationActivity::is_mirror() );

		$seen = IntegrationActivity::as_mirror(
			static function (): array {
				$inner = IntegrationActivity::as_mirror( static fn() => IntegrationActivity::is_mirror() );
				return array( $inner, IntegrationActivity::is_mirror() );
			}
		);
		$this->assertSame( array( true, true ), $seen, 'true inside, and still true after a nested mirror returns' );
		$this->assertFalse( IntegrationActivity::is_mirror() );

		try {
			IntegrationActivity::as_mirror(
				static function (): void {
					throw new \RuntimeException( 'boom' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$this->assertFalse( IntegrationActivity::is_mirror(), 'a throwing write does not leave the flag stuck' );
	}
	/**
	 * Store a card the way a 1.0.x integration did: no type, so a plain `link`.
	 *
	 * @param string $url Partner page.
	 * @return int Card id.
	 */
	private function legacy_card( string $url ): int {
		return (int) IntegrationActivity::publish( $this->member_id, 'added a new listing', $url, 'Old listing' );
	}

	/**
	 * Rows for a link, by type.
	 *
	 * @param string $url Partner page.
	 * @return array<string,int>
	 */
	private function cards_for( string $url ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, COUNT(*) AS n FROM {$wpdb->prefix}bn_posts WHERE link_url = %s GROUP BY type", $url ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ $row['type'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * A listing re-saved after the 1.1.0 type change becomes the old card, not a
	 * second one (card 10516739330).
	 *
	 * @return void
	 */
	public function test_publish_adopts_the_legacy_link_card_instead_of_duplicating_it(): void {
		$url = 'https://example.test/listing/legacy-one/';
		$old = $this->legacy_card( $url );

		$this->assertSame( 0, IntegrationActivity::publish( $this->member_id, 'added a new listing', $url, 'Old listing', 'listing' ), 'no second card' );
		$this->assertSame( array( 'listing' => 1 ), $this->cards_for( $url ) );
		$this->assertSame( 'listing', ( new \BuddyNext\Feed\PostService() )->get( $old )['type'], 'same card, now typed' );

		$this->assertTrue( IntegrationActivity::refresh( $url, 'listing', array( 'image' => 'https://example.test/cover.jpg' ) ), 'and it takes the typed snapshot' );
	}

	public function test_withdraw_and_remove_reach_the_legacy_card(): void {
		$url = 'https://example.test/listing/legacy-two/';
		$this->legacy_card( $url );
		$this->assertTrue( IntegrationActivity::withdraw( $url, 'listing' ), 'an unpublished item hides its old card' );

		$this->assertSame( 1, IntegrationActivity::remove( $url, 'listing' ) );
		$this->assertSame( array(), $this->cards_for( $url ), 'a deleted item leaves no old card behind' );
	}

	/**
	 * A site that already has the duplicate: removing the item removes both cards.
	 *
	 * @return void
	 */
	public function test_remove_deletes_an_existing_legacy_duplicate_too(): void {
		global $wpdb;
		$url = 'https://example.test/listing/legacy-three/';
		$this->legacy_card( $url );
		// The duplicate an earlier re-save made, written past the adoption.
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->member_id,
				'type'       => 'listing',
				'content'    => 'added a new listing',
				'status'     => 'published',
				'privacy'    => 'public',
				'link_url'   => $url,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$this->assertSame( 2, IntegrationActivity::remove( $url, 'listing' ) );
		$this->assertSame( array(), $this->cards_for( $url ) );
	}

	/**
	 * A member's own link post to the same page is theirs, not the integration's.
	 *
	 * @return void
	 */
	public function test_a_members_own_link_post_is_never_adopted(): void {
		$url  = 'https://example.test/listing/shared-by-hand/';
		$mine = ( new \BuddyNext\Feed\PostService() )->create(
			$this->member_id,
			array(
				'type'      => 'link',
				'content'   => 'Look at this place',
				'link_url'  => $url,
				'link_meta' => array(
					'title'       => 'A place',
					'description' => '',
					'thumbnail'   => '',
				),
			)
		);
		$this->assertIsInt( $mine );

		IntegrationActivity::remove( $url, 'listing' );
		$this->assertSame( array( 'link' => 1 ), $this->cards_for( $url ) );
	}
}
