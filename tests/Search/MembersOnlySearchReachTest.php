<?php
/**
 * Who finds a post in search, per audience and viewer (card 10573597326).
 *
 * A members-only post is indexed 'private' (guests must never match it), and the
 * signed-in search rule only matched 'public' rows or rows in the viewer's own
 * Spaces, so nobody could find one: not the members it is written for, not an
 * admin. Signed-in viewers now match members-only post rows, and every post row is
 * re-checked against the feed's read gate plus the members-only paywall, so a
 * locked member (a paid plan they do not hold) never gets the body either.
 *
 * Followers, connections and only-me posts follow the feed's audience rule
 * (RelationshipPostSearchTest); search never shows more than the feed.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Core\Installer;
use BuddyNext\Search\SearchIndexListener;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService::search
 */
class MembersOnlySearchReachTest extends \WP_UnitTestCase {

	private const VIEWERS = array( 'guest', 'member', 'follower', 'locked', 'admin', 'author' );

	/**
	 * Viewer ids by role in the matrix (guest = 0).
	 *
	 * @var array<string,int>
	 */
	private array $users = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		SearchService::flush_viewer_space_memo();

		$this->users = array(
			'guest'    => 0,
			'member'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'follower' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'locked'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'admin'    => self::factory()->user->create( array( 'role' => 'administrator' ) ),
			'author'   => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
		);
		buddynext_service( 'follows' )->follow( $this->users['follower'], $this->users['author'] );

		// The locked member is signed in but does not hold the plan that unlocks members-only posts.
		$locked = $this->users['locked'];
		add_filter( 'buddynext_members_only_has_access', static fn( $has, $viewer ) => $locked === (int) $viewer ? false : $has, 10, 2 );
	}

	public function tear_down(): void {
		SearchService::flush_viewer_space_memo();
		parent::tear_down();
	}

	private function space( string $type ): int {
		$id = buddynext_service( 'spaces' )->create(
			$this->users['author'],
			array(
				'name' => 'Reach ' . $type,
				'slug' => 'reach-' . $type . '-' . wp_rand(),
				'type' => $type,
			)
		);
		$this->assertIsInt( $id );
		foreach ( array( 'member', 'locked' ) as $who ) {
			buddynext_service( 'space_members' )->join( (int) $id, $this->users[ $who ] );
		}
		SearchService::flush_viewer_space_memo();

		return (int) $id;
	}

	private function post( string $word, string $privacy, int $members_only, int $space_id = 0 ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'      => $this->users['author'],
				'content'      => $word . ' kiln glaze body',
				'privacy'      => $privacy,
				'members_only' => $members_only,
				'status'       => 'published',
				'space_id'     => $space_id,
				'created_at'   => current_time( 'mysql', true ),
			)
		);
		$id = (int) $wpdb->insert_id;
		( new SearchIndexListener() )->async_index_post( $id, $this->users['author'] );

		return $id;
	}

	private function found( string $word, string $viewer ): bool {
		$result = ( new SearchService() )->search( $word, 'post', 20, 1, $this->users[ $viewer ] );
		$found  = in_array( $word, array_map( static fn( $i ) => strtok( (string) $i['content'], ' ' ), $result['items'] ), true );
		// Only this one post holds $word, so the count must not reveal a post the viewer cannot see.
		$this->assertSame( $found ? 1 : 0, $result['total'], $viewer . ': the result count matches what is shown.' );

		return $found;
	}

	/**
	 * Audience => [ space type or '', privacy, members_only, viewers who find it ].
	 *
	 * @return array<string, array{0:string,1:string,2:int,3:string[]}>
	 */
	public function audiences(): array {
		$all = self::VIEWERS;

		return array(
			'public'                     => array( '', 'public', 0, $all ),
			'members-only'               => array( '', 'public', 1, array( 'member', 'follower', 'admin', 'author' ) ),
			// Relationship audiences in full: RelationshipPostSearchTest.
			'followers'                  => array( '', 'followers', 0, array( 'follower', 'author' ) ),
			'connections'                => array( '', 'connections', 0, array( 'author' ) ),
			'only me'                    => array( '', 'private', 0, array( 'author' ) ),
			// Space content is matched only in the viewer's own Spaces; the admin is not a member here.
			'members-only, private space' => array( 'private', 'public', 1, array( 'member', 'author' ) ),
			'members-only, secret space'  => array( 'secret', 'public', 1, array( 'member', 'author' ) ),
			'public, secret space'        => array( 'secret', 'public', 0, array( 'member', 'locked', 'author' ) ),
		);
	}

	/**
	 * QA's setup: 1 public post and 2 members-only (one in a private Space). The count,
	 * the tab count and paging all agree with what the viewer can open: rows the gate
	 * would drop never reach the LIMIT, so a page is never short.
	 */
	public function test_count_tabs_and_paging_match_what_the_viewer_can_open(): void {
		$word  = 'Pagerword' . wp_rand( 1000, 9999 ) . 'x';
		$space = $this->space( 'private' ); // member and locked join it; follower does not.
		$this->post( $word, 'public', 0 );
		$this->post( $word, 'public', 1 );
		$this->post( $word, 'public', 1, $space );
		$this->post( $word, 'public', 1, $space );

		// Viewer => posts they can open: the paid member outside the Space (follower) misses the Space posts.
		foreach ( array(
			'guest'    => 1,
			'locked'   => 1,
			'follower' => 2,
			'member'   => 4,
		) as $viewer => $expected ) {
			$search = new SearchService();
			$seen   = array();
			for ( $page = 1; $page <= 5; $page++ ) {
				$result = $search->search( $word, 'post', 1, $page, $this->users[ $viewer ] );
				$this->assertSame( $expected, $result['total'], "$viewer: total on page $page" );
				$this->assertCount( $page <= $expected ? 1 : 0, $result['items'], "$viewer: page $page is full until the last result" );
				$seen = array_merge( $seen, array_column( $result['items'], 'object_id' ) );
			}
			$this->assertCount( $expected, array_unique( $seen ), "$viewer: paging reaches every result once" );

			$tabs = array_column( $search->grouped_search( $word, $this->users[ $viewer ] )['types'], null, 'type' );
			$this->assertSame( $expected, (int) ( $tabs['post']['total'] ?? 0 ), "$viewer: the Posts tab count" );
		}
	}

	/**
	 * @dataProvider audiences
	 *
	 * @param string   $space_type   '' for no Space.
	 * @param string   $privacy      Post privacy.
	 * @param int      $members_only Members-only flag.
	 * @param string[] $finders      Viewers who must find it; every other viewer must not.
	 */
	public function test_who_finds_the_post( string $space_type, string $privacy, int $members_only, array $finders ): void {
		$word = 'Reachword' . wp_rand( 1000, 9999 ) . 'x';
		$this->post( $word, $privacy, $members_only, '' === $space_type ? 0 : $this->space( $space_type ) );

		foreach ( self::VIEWERS as $viewer ) {
			$this->assertSame(
				in_array( $viewer, $finders, true ),
				$this->found( $word, $viewer ),
				$viewer . ( in_array( $viewer, $finders, true ) ? ' must find' : ' must not find' ) . ' this post.'
			);
		}
	}
}
