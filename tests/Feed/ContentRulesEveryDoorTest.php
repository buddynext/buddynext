<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Content rules hold on every door a post can come through (card 10570367998).
 *
 * A repost note skipped the safeguard and mention parsing that a post runs, so a
 * banned word in the note published and a member named in it was never told. An
 * unknown privacy value was coerced to the site default (public), so a post the
 * author meant to restrict became readable by guests. Now the note runs the same
 * content checks and mention seam, and an unknown audience is refused with 400.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Feed\ShareService;
use WP_UnitTestCase;

/**
 * Repost note safeguard + mentions; privacy validation on create and edit.
 *
 * @covers \BuddyNext\Feed\ShareService::share
 * @covers \BuddyNext\Feed\PostService::create
 * @covers \BuddyNext\Feed\PostService::update
 */
class ContentRulesEveryDoorTest extends WP_UnitTestCase {

	/**
	 * Author of the original post.
	 *
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Member who reposts.
	 *
	 * @var int
	 */
	private int $sharer = 0;

	/**
	 * Member named in the repost note.
	 *
	 * @var int
	 */
	private int $named = 0;

	/**
	 * The original post.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	/**
	 * Recorded buddynext_user_mentioned calls: [ mentioned, mentioner, context ].
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $fired = array();

	/**
	 * Members, an original post and a recorder on the mention action.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author  = self::factory()->user->create();
		$this->sharer  = self::factory()->user->create();
		$this->named   = self::factory()->user->create( array( 'user_login' => 'repost_named' ) );
		$this->post_id = ( new PostService() )->create( $this->author, array( 'content' => 'Original post' ) );

		$this->fired = array();
		add_action(
			'buddynext_user_mentioned',
			function ( int $mentioned, int $mentioner, int $context ): void {
				$this->fired[] = array( $mentioned, $mentioner, $context );
			},
			5,
			3
		);
	}

	/**
	 * Rows in a BuddyNext table matching a WHERE clause.
	 *
	 * @param string $sql Query with the table already prefixed.
	 * @return int
	 */
	private function rows( string $sql ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test fixture query.
	}

	/**
	 * A banned word in the note is refused like a post, and nothing is written.
	 *
	 * @return void
	 */
	public function test_banned_word_in_repost_note_is_refused(): void {
		global $wpdb;
		update_option( 'buddynext_banned_words', "forbiddenword\n" );

		$result = ( new ShareService() )->share( $this->sharer, $this->post_id, 'look at this forbiddenword' );

		$this->assertWPError( $result, 'A repost note with a banned word was published.' );
		$this->assertSame( 0, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_shares WHERE user_id = {$this->sharer}" ), 'The refused share still wrote a bn_shares row.' );
		$this->assertSame( 0, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE type = 'share' AND user_id = {$this->sharer}" ), 'The refused share still wrote a feed card.' );
	}

	/**
	 * A repost with no note is not scanned, so a banned-word list never blocks a plain repost.
	 *
	 * @return void
	 */
	public function test_repost_without_note_is_unaffected_by_banned_words(): void {
		update_option( 'buddynext_banned_words', "forbiddenword\n" );

		$this->assertIsInt( ( new ShareService() )->share( $this->sharer, $this->post_id, '' ) );
	}

	/**
	 * A flag rule publishes the repost and files a report on the share card, as a post does.
	 *
	 * @return void
	 */
	public function test_flagged_repost_note_publishes_and_is_reported(): void {
		global $wpdb;
		add_filter(
			'buddynext_safeguard_check',
			static function ( $result, $user_id, $content ) {
				unset( $user_id );
				return str_contains( (string) $content, 'flagme' )
					? new \WP_Error( 'bnpro_keyword_flagged', 'Flagged.', array( 'status' => 202 ) )
					: $result;
			},
			10,
			3
		);

		$card_id = ( new ShareService() )->share( $this->sharer, $this->post_id, 'please flagme' );

		$this->assertIsInt( $card_id, 'A flagged repost note was rejected. A flag must publish.' );
		$this->assertSame(
			1,
			$this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_reports WHERE object_type = 'post' AND object_id = {$card_id}" ),
			'The flagged repost published but filed no report.'
		);
	}

	/**
	 * A member @mentioned in the note is told, with the share card as the context.
	 *
	 * @return void
	 */
	public function test_mention_in_repost_note_notifies(): void {
		$handle  = (string) get_userdata( $this->named )->user_nicename;
		$card_id = ( new ShareService() )->share( $this->sharer, $this->post_id, 'cc @' . $handle );

		$this->assertIsInt( $card_id );
		$this->assertContains( array( $this->named, $this->sharer, $card_id ), $this->fired, 'The member named in the repost note was never told.' );
	}

	/**
	 * An unknown privacy value is refused with 400 on create, and no row is written.
	 *
	 * @return void
	 */
	public function test_unknown_privacy_is_refused_on_create(): void {
		global $wpdb;
		$before = $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts" );

		$result = ( new PostService() )->create(
			$this->author,
			array(
				'content' => 'meant for me only',
				'privacy' => 'only_me',
			)
		);

		$this->assertWPError( $result, 'An unknown privacy value was accepted and saved.' );
		$this->assertSame( 'invalid_privacy', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] ?? 0 );
		$this->assertSame( $before, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts" ) );
	}

	/**
	 * An unknown privacy value is refused on edit, and the stored audience is unchanged.
	 *
	 * @return void
	 */
	public function test_unknown_privacy_is_refused_on_edit(): void {
		$posts   = new PostService();
		$post_id = $posts->create(
			$this->author,
			array(
				'content' => 'followers only',
				'privacy' => 'followers',
			)
		);

		$result = $posts->update( $post_id, $this->author, array( 'privacy' => 'only_me' ) );

		$this->assertWPError( $result, 'An unknown privacy value was accepted on edit.' );
		$this->assertSame( 400, $result->get_error_data()['status'] ?? 0 );
		$this->assertSame( 'followers', $posts->get( $post_id )['privacy'] ?? '' );
	}

	/**
	 * Every value a client sends today still saves: the five ENUM members, the
	 * composer's 'members' alias (public) and an empty value (site default).
	 *
	 * @return void
	 */
	public function test_known_values_still_save(): void {
		$posts = new PostService();
		foreach ( PostService::valid_privacy_values() as $value ) {
			$id = $posts->create(
				$this->author,
				array(
					'content' => 'audience ' . $value,
					'privacy' => $value,
				)
			);
			$this->assertIsInt( $id, "Valid privacy '{$value}' was refused." );
			$this->assertSame( $value, $posts->get( $id )['privacy'] ?? '' );
		}

		$members = $posts->create(
			$this->author,
			array(
				'content' => 'members alias',
				'privacy' => 'members',
			)
		);
		$this->assertSame( 'public', $posts->get( $members )['privacy'] ?? '' );

		update_option( 'buddynext_default_post_privacy', 'followers' );
		$empty = $posts->create(
			$this->author,
			array(
				'content' => 'no audience sent',
				'privacy' => '',
			)
		);
		$this->assertSame( 'followers', $posts->get( $empty )['privacy'] ?? '' );
	}

	/**
	 * An edit cannot leave a text post blank: create()'s emptiness rule holds.
	 *
	 * @return void
	 */
	public function test_edit_to_empty_content_is_refused(): void {
		$posts = new PostService();
		foreach ( array( '', '   ', '<p></p>' ) as $blank ) {
			$result = $posts->update( $this->post_id, $this->author, array( 'content' => $blank ) );
			$this->assertWPError( $result, 'Edit to ' . wp_json_encode( $blank ) . ' saved a blank card.' );
			$this->assertSame( 'empty_post', $result->get_error_code() );
		}
		$this->assertSame( 'Original post', $posts->get( $this->post_id )['content'] ?? '' );
	}

	/**
	 * A photo or poll post may drop its text, as create() allows it without any.
	 *
	 * @return void
	 */
	public function test_photo_or_poll_post_may_edit_to_no_text(): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'type'       => 'photo',
				'content'    => 'caption',
				'media_ids'  => '[100]',
				'privacy'    => 'public',
				'status'     => 'published',
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			)
		);
		$photo = (int) $wpdb->insert_id;
		$posts = new PostService();
		$this->assertTrue( $posts->update( $photo, $this->author, array( 'content' => '' ) ) );

		$poll = $posts->create(
			$this->author,
			array(
				'type'    => 'poll',
				'content' => 'Which day?',
				'options' => array( 'Monday', 'Friday' ),
			)
		);
		$this->assertIsInt( $poll );
		$this->assertTrue( $posts->update( $poll, $this->author, array( 'content' => '' ) ) );
	}

	/**
	 * A deleted comment's placeholder and a removed post cannot be reported.
	 *
	 * @return void
	 */
	public function test_removed_content_cannot_be_reported(): void {
		global $wpdb;
		$comment = ( new \BuddyNext\Comments\CommentService() )->create( $this->author, 'post', $this->post_id, 'a comment' );
		$this->assertIsInt( $comment );
		$wpdb->update( $wpdb->prefix . 'bn_comments', array( 'is_deleted' => 1 ), array( 'id' => $comment ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		\BuddyNext\Core\ObjectLabels::flush();

		$mod    = new \BuddyNext\Moderation\ModerationService();
		$result = $mod->report( $this->sharer, 'comment', $comment, 'spam' );
		$this->assertWPError( $result, 'A deleted comment placeholder was reported.' );
		$this->assertSame( 'object_not_found', $result->get_error_code() );

		$removed = ( new PostService() )->create( $this->author, array( 'content' => 'taken down' ) );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'deleted' ), array( 'id' => $removed ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		wp_cache_flush();
		$result = $mod->report( $this->sharer, 'post', $removed, 'spam' );
		$this->assertWPError( $result, 'A removed post was reported.' );
		$this->assertSame( 'object_not_found', $result->get_error_code() );

		// Content the reporter cannot see answers exactly like an id that does not exist.
		$missing = $mod->report( $this->sharer, 'post', 999999, 'spam' );
		$this->assertWPError( $missing );
		$posts   = new PostService();
		$private = $posts->create(
			$this->author,
			array(
				'content' => 'only me',
				'privacy' => 'private',
			)
		);
		$held    = $posts->create( $this->author, array( 'content' => 'held for review' ) );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		wp_cache_flush();
		foreach ( array( 'private' => $private, 'held' => $held ) as $label => $hidden ) {
			$result = $mod->report( $this->sharer, 'post', (int) $hidden, 'spam' );
			$this->assertWPError( $result, "A {$label} post the reporter cannot see was reported." );
			$this->assertSame( $missing->get_error_code(), $result->get_error_code(), "A {$label} post answers unlike a missing id." );
			$this->assertSame( $missing->get_error_data(), $result->get_error_data() );
		}

		$this->assertIsInt( $mod->report( $this->sharer, 'post', $this->post_id, 'spam' ), 'A live post can no longer be reported.' );
	}

	/**
	 * A block-listed IP cannot publish text through a repost note; a plain repost is not text.
	 *
	 * @return void
	 */
	public function test_blocked_ip_cannot_publish_a_repost_note(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		update_option( 'buddynext_blocked_ips', "203.0.113.9\n" );

		$result = ( new ShareService() )->share( $this->sharer, $this->post_id, 'my words' );
		$this->assertWPError( $result, 'A blocked IP published a repost note.' );
		$this->assertSame( 'blocked_ip', $result->get_error_code() );

		unset( $_SERVER['REMOTE_ADDR'] );
		delete_option( 'buddynext_blocked_ips' );
	}

	/**
	 * A flag on edit files the same reason and note as a flag on create.
	 *
	 * @return void
	 */
	public function test_flag_on_edit_files_the_same_reason_as_on_create(): void {
		global $wpdb;
		add_filter(
			'buddynext_safeguard_check',
			static function ( $result, $user_id, $content ) {
				unset( $user_id );
				return str_contains( (string) $content, 'flagme' )
					? new \WP_Error(
						'bnpro_keyword_flagged',
						'Flagged.',
						array(
							'status'        => 202,
							'rule_name'     => 'Watchlist',
							'matched_term'  => 'flagme',
							'report_reason' => 'spam',
						)
					)
					: $result;
			},
			10,
			3
		);
		$posts   = new PostService();
		$created = $posts->create( $this->author, array( 'content' => 'created flagme' ) );
		$edited  = $posts->create( $this->author, array( 'content' => 'clean words' ) );
		$this->assertTrue( $posts->update( $edited, $this->author, array( 'content' => 'edited flagme' ) ) );

		$row = static fn( int $id ) => $wpdb->get_row( $wpdb->prepare( "SELECT reason, notes FROM {$wpdb->prefix}bn_reports WHERE object_type = 'post' AND object_id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( array( 'reason' => 'spam', 'notes' => 'Flagged. (rule: Watchlist, matched: flagme)' ), $row( (int) $created ) );
		$this->assertSame( $row( (int) $created ), $row( (int) $edited ), 'A flag on edit filed a different reason or note than on create.' );
	}

	/**
	 * A block either way never stops a report, and only the block test is skipped:
	 * every other refusal still answers like a missing id while a block exists, and
	 * the blocked pair still cannot see or engage with each other's posts.
	 *
	 * @return void
	 */
	public function test_block_never_stops_a_report_but_other_refusals_hold(): void {
		global $wpdb;
		update_option( 'buddynext_report_rate_limit', 0 );
		$mod    = new \BuddyNext\Moderation\ModerationService();
		$posts  = new PostService();
		$blocks = new \BuddyNext\SocialGraph\BlockService();

		// Author blocks reporter: the post and a comment on it still reach the queue.
		$this->assertTrue( $blocks->block( $this->author, $this->sharer ) );
		$this->assertIsInt( $mod->report( $this->sharer, 'post', $this->post_id, 'harassment' ), 'The author blocking the target kept the abuse out of the queue.' );
		$comment = ( new \BuddyNext\Comments\CommentService() )->create( $this->author, 'post', $this->post_id, 'abusive comment' );
		$this->assertIsInt( $comment );
		$this->assertIsInt( $mod->report( $this->sharer, 'comment', $comment, 'harassment' ), 'A comment by a member who blocked the reporter could not be reported.' );

		// The block still hides the post everywhere else.
		$this->assertWPError( $posts->visibility_error( $this->post_id, $this->sharer ), 'A blocked pair can now see each other\'s posts.' );
		$this->assertWPError( \BuddyNext\Moderation\InteractionGuard::check( $this->sharer, 'post', $this->post_id ), 'A blocked pair can now engage with each other\'s posts.' );

		// Every other refusal holds while the block exists.
		$missing = $mod->report( $this->sharer, 'post', 999999, 'spam' );
		$this->assertWPError( $missing );
		$make = function ( array $args, array $row = array() ) use ( $posts, $wpdb ): int {
			$id = $posts->create( $this->author, $args + array( 'content' => 'refusal case' ) );
			$this->assertIsInt( $id );
			if ( $row ) {
				$wpdb->update( $wpdb->prefix . 'bn_posts', $row, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			}
			return (int) $id;
		};
		$space = ( new \BuddyNext\Spaces\SpaceService() )->create(
			$this->author,
			array(
				'name' => 'Hidden room',
				'slug' => 'hidden-room-' . wp_generate_password( 6, false, false ),
				'type' => 'secret',
			)
		);
		$this->assertIsInt( $space );
		$deleted_comment = ( new \BuddyNext\Comments\CommentService() )->create( $this->author, 'post', $this->post_id, 'gone soon' );
		$wpdb->update( $wpdb->prefix . 'bn_comments', array( 'is_deleted' => 1 ), array( 'id' => $deleted_comment ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$cases = array(
			'private'         => array( 'post', $make( array( 'privacy' => 'private' ) ) ),
			'followers-only'  => array( 'post', $make( array( 'privacy' => 'followers' ) ) ),
			'held'            => array( 'post', $make( array(), array( 'status' => 'pending' ) ) ),
			'draft'           => array( 'post', $make( array(), array( 'status' => 'draft' ) ) ),
			'taken down'      => array( 'post', $make( array(), array( 'status' => 'deleted' ) ) ),
			'secret space'    => array( 'post', $make( array( 'space_id' => $space ) ) ),
			'deleted comment' => array( 'comment', (int) $deleted_comment ),
		);
		wp_cache_flush();
		\BuddyNext\Core\ObjectLabels::flush();

		foreach ( array( 'author blocks reporter', 'reporter blocks author' ) as $direction ) {
			foreach ( $cases as $label => list( $type, $id ) ) {
				$result = $mod->report( $this->sharer, $type, $id, 'spam' );
				$this->assertWPError( $result, "{$direction}: a {$label} item was reported." );
				$this->assertSame( $missing->get_error_code(), $result->get_error_code(), "{$direction}: a {$label} item answers unlike a missing id." );
				$this->assertSame( $missing->get_error_data(), $result->get_error_data() );
			}
			$this->assertWPError( $mod->report( $this->sharer, 'post', 999999, 'spam' ) );
			// Swap the block direction for the second pass.
			$blocks->unblock( $this->author, $this->sharer );
			$blocks->block( $this->sharer, $this->author );
		}

		// Reporter blocks author: a live post still reports (the earlier report on it was by the same member, so use a fresh one).
		$fresh = $make( array() );
		$this->assertIsInt( $mod->report( $this->sharer, 'post', $fresh, 'harassment' ), 'Blocking the author stopped the reporter reporting the abuse.' );
		$this->assertWPError( $posts->visibility_error( $fresh, $this->sharer ) );
	}
}
