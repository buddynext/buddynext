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
}
