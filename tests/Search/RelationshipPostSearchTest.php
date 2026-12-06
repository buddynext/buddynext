<?php
/**
 * Search follows who is searching for followers, connections and only-me posts.
 *
 * Owner ruling on card 10573597326: such a post is findable by exactly the viewers
 * the feed's audience rule (FeedService::post_audience_clause) shows it to, and the
 * count, tab count and pages agree, because the rule runs in the search SQL.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Core\Installer;
use BuddyNext\Search\SearchIndexListener;
use BuddyNext\Search\SearchService;
use BuddyNext\SocialGraph\FollowService;

/**
 * @covers \BuddyNext\Search\SearchService::search
 */
class RelationshipPostSearchTest extends \WP_UnitTestCase {

	private const VIEWERS = array( 'author', 'follower', 'connection', 'stranger', 'guest', 'admin' );

	/**
	 * Viewer ids by role (guest = 0).
	 *
	 * @var array<string,int>
	 */
	private array $users = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		SearchService::flush_viewer_space_memo();

		$this->users = array(
			'author'     => self::factory()->user->create(),
			'follower'   => self::factory()->user->create(),
			'connection' => self::factory()->user->create(),
			'stranger'   => self::factory()->user->create(),
			'guest'      => 0,
			'admin'      => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
		buddynext_service( 'follows' )->follow( $this->users['follower'], $this->users['author'] );
		$connections = buddynext_service( 'connections' );
		$connections->send_request( $this->users['connection'], $this->users['author'] );
		$connections->accept_request( $this->users['author'], $this->users['connection'] );
	}

	private function post( string $content, string $privacy ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->users['author'],
				'content'    => $content,
				'privacy'    => $privacy,
				'status'     => 'published',
				'space_id'   => 0,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new SearchIndexListener() )->async_index_post( (int) $wpdb->insert_id, $this->users['author'] );
	}

	/**
	 * Audience => [ privacy, private account, viewers who find it ].
	 *
	 * @return array<string, array{0:string,1:bool,2:string[]}>
	 */
	public function audiences(): array {
		return array(
			'followers-only'          => array( 'followers', false, array( 'author', 'follower' ) ),
			'connections-only'        => array( 'connections', false, array( 'author', 'connection' ) ),
			'only me'                 => array( 'private', false, array( 'author' ) ),
			// A private account's public post is followers-only; an admin reads it (FollowService::private_author_where).
			'public, private account' => array( 'public', true, array( 'author', 'follower', 'admin' ) ),
		);
	}

	/**
	 * Items, total and pages agree per viewer; two posts so paging has a second page.
	 *
	 * @dataProvider audiences
	 *
	 * @param string   $privacy Post privacy.
	 * @param bool     $locked  Author's account is private.
	 * @param string[] $finders Viewers who must find the posts.
	 */
	public function test_who_finds_it( string $privacy, bool $locked, array $finders ): void {
		if ( $locked ) {
			update_user_meta( $this->users['author'], FollowService::PRIVATE_META, '1' );
		}
		$word = 'Relword' . wp_rand( 1000, 9999 ) . 'x';
		$this->post( $word . ' first', $privacy );
		$this->post( $word . ' second', $privacy );

		foreach ( self::VIEWERS as $viewer ) {
			$expected = in_array( $viewer, $finders, true ) ? 2 : 0;
			$search   = new SearchService();
			$all      = $search->search( $word, 'post', 20, 1, $this->users[ $viewer ] );
			$this->assertCount( $expected, $all['items'], "$viewer: items" );
			$this->assertSame( $expected, $all['total'], "$viewer: total" );
			for ( $page = 1; $page <= 2; $page++ ) {
				$this->assertCount( $expected ? 1 : 0, $search->search( $word, 'post', 1, $page, $this->users[ $viewer ] )['items'], "$viewer: page $page" );
			}
			$tabs = array_column( $search->grouped_search( $word, $this->users[ $viewer ] )['types'], 'total', 'type' );
			$this->assertSame( $expected, (int) ( $tabs['post'] ?? 0 ), "$viewer: Posts tab" );
		}
	}
}
