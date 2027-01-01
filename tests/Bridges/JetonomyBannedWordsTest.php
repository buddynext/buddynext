<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Banned words reach forum topics and replies through the Jetonomy bridge.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Tests\Support\JetonomyShadowTables;
use WP_UnitTestCase;

class JetonomyBannedWordsTest extends WP_UnitTestCase {

	use JetonomyShadowTables;

	public function set_up(): void {
		parent::set_up();
		update_option( 'buddynext_banned_words', 'zzbadword' );
		// An edit check looks up the topic's forum, so every test here reads jt_posts.
		$this->create_jetonomy_shadow_tables();
	}

	public function tear_down(): void {
		delete_option( 'buddynext_banned_words' );
		$this->drop_jetonomy_shadow_tables();
		parent::tear_down();
	}

	public function test_a_banned_word_in_the_title_or_body_refuses_the_topic_with_a_general_message(): void {
		$bridge = new JetonomyBridge();
		foreach ( array( array( 'title' => 'a zzbadword', 'content' => 'fine' ), array( 'title' => 'fine', 'content' => 'has zzbadword' ) ) as $topic ) {
			$result = $bridge->check_new_topic( $topic + array( 'author_id' => self::factory()->user->create() ) );
			$this->assertWPError( $result );
			$this->assertSame( 'bn_forum_content_blocked', $result->get_error_code() );
			$this->assertStringNotContainsString( 'zzbadword', $result->get_error_message() );
		}
	}

	public function test_a_banned_word_refuses_a_reply_and_clean_text_passes(): void {
		$bridge = new JetonomyBridge();
		$author = self::factory()->user->create();
		$this->assertWPError( $bridge->check_new_reply( array( 'content' => 'zzbadword', 'author_id' => $author ) ) );
		$clean = array( 'title' => 'Hello', 'content' => 'all good', 'author_id' => $author );
		$this->assertSame( $clean, $bridge->check_new_topic( $clean ) );
		$this->assertSame( array( 'content' => 'fine' ), $bridge->check_new_reply( array( 'content' => 'fine' ) ) );
	}

	public function test_editing_a_topic_or_reply_into_a_banned_one_is_refused_and_other_routes_are_left_alone(): void {
		$bridge = new JetonomyBridge();
		wp_set_current_user( self::factory()->user->create() );
		foreach ( array( '/jetonomy/v1/posts/5', '/jetonomy/v1/replies/9' ) as $route ) {
			$edit = new \WP_REST_Request( 'PATCH', $route );
			$edit->set_param( 'content', 'now zzbadword' );
			$this->assertWPError( $bridge->check_forum_edit( null, array(), $edit ), $route );

			$edit->set_param( 'content', 'a fine edit' );
			$this->assertNull( $bridge->check_forum_edit( null, array(), $edit ), 'A clean edit passes.' );
		}
		$other = new \WP_REST_Request( 'PATCH', '/jetonomy/v1/posts/5/close' );
		$other->set_param( 'content', 'zzbadword' );
		$this->assertNull( $bridge->check_forum_edit( null, array(), $other ), 'Only the edit routes are checked.' );
		$read = new \WP_REST_Request( 'GET', '/jetonomy/v1/posts/5' );
		$read->set_param( 'content', 'zzbadword' );
		$this->assertNull( $bridge->check_forum_edit( null, array(), $read ) );
	}

	public function test_an_invalid_byte_cannot_switch_the_check_off(): void {
		$bridge = new JetonomyBridge();
		$author = self::factory()->user->create();
		$result = $bridge->check_new_reply( array( 'content' => "zzbad\xC3\x28word zzbadword", 'author_id' => $author ) );
		$this->assertWPError( $result, 'A body with an invalid UTF-8 byte is still checked.' );
	}

	public function test_a_blocked_link_inside_an_anchor_is_seen(): void {
		update_option( 'buddynext_blocked_domains', "blocked.example\n" );
		$bridge = new JetonomyBridge();
		$result = $bridge->check_new_reply( array( 'content' => '<a href="https://blocked.example/x">click</a>', 'author_id' => self::factory()->user->create() ) );
		delete_option( 'buddynext_blocked_domains' );
		$this->assertWPError( $result );
	}

	/**
	 * A forum linked to a Space whose own list bans a word, and a forum linked to another Space,
	 * each with one topic and one reply in Jetonomy's tables (shadowed here; Jetonomy is not loaded).
	 *
	 * @return array{0:int,1:int} Topic ids: one in the listed Space's forum, one in the other forum.
	 */
	private function space_forums(): array {
		global $wpdb;
		if ( ! class_exists( '\\Jetonomy\\Models\\Post' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-in: the bridge only checks that the partner class exists.
			eval( 'namespace Jetonomy\\Models; class Post {}' );
		}
		\BuddyNext\Core\Installer::run();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_posts ( id BIGINT UNSIGNED NOT NULL, space_id BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (id) )" );
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_replies ( id BIGINT UNSIGNED NOT NULL, post_id BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (id) )" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner  = self::factory()->user->create();
		$topics = array();
		foreach ( array( 'zzspaceword', '' ) as $i => $list ) {
			$space = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $owner, array( 'name' => "Words $i", 'slug' => 'words-' . $i . '-' . wp_rand( 1000, 99999 ), 'type' => 'open' ) );
			$forum = 770000 + wp_rand( 1, 99999 );
			update_space_meta( $space, 'jetonomy_forum_id', (string) $forum );
			if ( '' !== $list ) {
				update_space_meta( $space, 'banned_words', $list );
			}
			$topic = 880000 + wp_rand( 1, 99999 );
			$wpdb->replace( $wpdb->prefix . 'jt_posts', array( 'id' => $topic, 'space_id' => $forum ) );
			$wpdb->replace( $wpdb->prefix . 'jt_replies', array( 'id' => $topic + 1, 'post_id' => $topic ) );
			$topics[] = $topic;
		}
		return $topics;
	}

	public function test_a_spaces_own_banned_word_refuses_a_reply_in_its_forum_only(): void {
		list( $in_space, $elsewhere ) = $this->space_forums();
		$bridge = new JetonomyBridge();
		$author = self::factory()->user->create();

		$this->assertWPError( $bridge->check_new_reply( array( 'content' => 'a zzspaceword here', 'post_id' => $in_space, 'author_id' => $author ) ), 'A reply in the Space\'s forum met the Space list.' );
		$ok = array( 'content' => 'a zzspaceword here', 'post_id' => $elsewhere, 'author_id' => $author );
		$this->assertSame( $ok, $bridge->check_new_reply( $ok ), 'Another forum does not inherit the list.' );
	}

	public function test_a_spaces_own_banned_word_refuses_a_topic_or_reply_edit_in_its_forum_only(): void {
		list( $in_space, $elsewhere ) = $this->space_forums();
		$bridge = new JetonomyBridge();
		wp_set_current_user( self::factory()->user->create() );
		$routes = array(
			"/jetonomy/v1/posts/{$in_space}"                 => true,
			'/jetonomy/v1/replies/' . ( $in_space + 1 )      => true,
			"/jetonomy/v1/posts/{$elsewhere}"                => false,
			'/jetonomy/v1/replies/' . ( $elsewhere + 1 )     => false,
		);
		foreach ( $routes as $route => $refused ) {
			$edit = new \WP_REST_Request( 'PATCH', $route );
			$edit->set_param( 'content', 'edited into zzspaceword' );
			$result = $bridge->check_forum_edit( null, array(), $edit );
			if ( $refused ) {
				$this->assertWPError( $result, $route );
				$this->assertStringNotContainsString( 'zzspaceword', $result->get_error_message() );
			} else {
				$this->assertNull( $result, $route );
			}
		}
	}
}
