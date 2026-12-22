<?php
/**
 * Forum topics in community search follow the forum's access as it is now.
 *
 * A topic's search row records its forum's access when it was written. Making the
 * forum private in Jetonomy fires nothing BuddyNext hears, so a guest kept finding
 * the topic, title and opening text included (card 10588916833, part 2). Each page
 * of discussion results is now decided again from the forum.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Core\ObjectLabels;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Bridges\JetonomyBridge::search_viewable_ids
 * @covers \BuddyNext\Search\SearchService::search
 */
class DiscussionSearchAccessTest extends \WP_UnitTestCase {

	private SearchService $search;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		ObjectLabels::flush();
		if ( ! class_exists( 'Jetonomy\Models\Post' ) ) {
			eval( 'namespace Jetonomy\Models; class Post {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the partner's model class the bridge guards on.
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_posts ( id BIGINT UNSIGNED NOT NULL, space_id BIGINT UNSIGNED NOT NULL DEFAULT 0, author_id BIGINT UNSIGNED NOT NULL DEFAULT 0, title TEXT NULL, is_private TINYINT(1) NOT NULL DEFAULT 0, is_anonymous TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'publish', PRIMARY KEY (id) ) DEFAULT CHARSET=utf8mb4" );
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_spaces ( id BIGINT UNSIGNED NOT NULL, visibility VARCHAR(20) NOT NULL DEFAULT 'public', PRIMARY KEY (id) ) DEFAULT CHARSET=utf8mb4" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		( new JetonomyBridge() )->init();
		$this->search = new SearchService();
		$this->author = self::factory()->user->create();
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}jt_posts" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}jt_spaces" ); // phpcs:ignore WordPress.DB
		ObjectLabels::flush();
		parent::tear_down();
	}

	/**
	 * A published topic in a public forum, indexed public as sync_discussion() writes it.
	 *
	 * @param int    $id       Topic id.
	 * @param int    $forum_id Forum id.
	 * @param string $title    Title.
	 * @param int    $bn_space Linked BuddyNext Space (0 = none).
	 * @return void
	 */
	private function public_topic( int $id, int $forum_id, string $title, int $bn_space = 0 ): void {
		global $wpdb;
		$wpdb->replace( $wpdb->prefix . 'jt_spaces', array( 'id' => $forum_id, 'visibility' => 'public' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( $wpdb->prefix . 'jt_posts', array( 'id' => $id, 'space_id' => $forum_id, 'title' => $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$this->search->index( 'discussion', $id, $title, $title . ' opening text', $this->author, 'public', $bn_space );
	}

	/**
	 * Make a forum private in Jetonomy, the way its admin does: the row changes, no hook fires.
	 *
	 * @param int $forum_id Forum id.
	 * @return void
	 */
	private function make_private( int $forum_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jt_spaces', array( 'visibility' => 'private' ), array( 'id' => $forum_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Discussion ids found for a query.
	 *
	 * @param string $query  Search terms.
	 * @param int    $viewer Viewer.
	 * @return int[]
	 */
	private function found( string $query, int $viewer ): array {
		return array_map( 'intval', array_column( $this->search->search( $query, 'discussion', 20, 1, $viewer )['items'], 'object_id' ) );
	}

	public function test_a_forum_made_private_drops_its_topics_from_guest_search(): void {
		$this->public_topic( 7101, 21, 'Pangolinharp private forum topic' );
		$this->public_topic( 7102, 22, 'Pangolinharp open forum topic' );
		$this->assertContains( 7101, $this->found( 'Pangolinharp', 0 ), 'positive control: a public topic is found' );

		$this->make_private( 21 );

		$result = $this->search->search( 'Pangolinharp', 'discussion', 20, 1, 0 );
		$ids    = array_map( 'intval', array_column( $result['items'], 'object_id' ) );
		$this->assertNotContains( 7101, $ids, 'a guest no longer finds a topic of a private forum' );
		$this->assertContains( 7102, $ids, 'a topic of a public forum stays' );
		$this->assertSame( 1, $result['total'], 'the count does not reveal the hidden topic' );
		$this->assertNotContains( 7101, $this->found( 'Pangolinharp', $this->author ), 'nor does a member outside the linked Space' );
	}

	public function test_members_of_the_linked_space_still_find_a_private_forum_topic(): void {
		$member = self::factory()->user->create();
		$space  = (int) buddynext_service( 'spaces' )->create( $member, array( 'name' => 'Forum home', 'slug' => 'forum-home-' . wp_rand( 1000, 9999 ), 'type' => 'open' ) );
		update_space_meta( $space, 'jetonomy_forum_id', 31 );
		$this->public_topic( 7201, 31, 'Tapirlute members topic', $space );

		$this->make_private( 31 );

		$this->assertContains( 7201, $this->found( 'Tapirlute', $member ), 'a member of the Space the forum is linked to keeps finding it' );
		$this->assertNotContains( 7201, $this->found( 'Tapirlute', 0 ), 'a guest does not' );
	}
}
