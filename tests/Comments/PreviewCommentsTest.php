<?php
/**
 * The comment a feed card previews: most reacted, else newest, under list()'s privacy,
 * in a constant number of queries per page.
 *
 * @package BuddyNext\Tests\Comments
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Comments;

use BuddyNext\Comments\CommentService;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Comments\CommentService::previews_for_posts
 */
class PreviewCommentsTest extends \WP_UnitTestCase {

	private int $owner  = 0;
	private int $viewer = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner  = self::factory()->user->create();
		$this->viewer = self::factory()->user->create();
	}

	private function post( ?int $owner = null ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $owner ?? $this->owner,
				'content'    => 'p',
				'type'       => 'text',
				'privacy'    => 'public',
				'status'     => 'published',
				'space_id'   => 0,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** A top-level comment, `$age` seconds old. */
	private function comment( int $post, int $author, int $age = 0, array $extra = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array_merge(
				array(
					'user_id'     => $author,
					'object_type' => 'post',
					'object_id'   => $post,
					'content'     => 'c' . $age,
					'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $age ),
					'updated_at'  => gmdate( 'Y-m-d H:i:s', time() - $age ),
				),
				$extra
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function react( int $comment, int $times ): void {
		global $wpdb;
		for ( $i = 0; $i < $times; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_reactions',
				array(
					'user_id'     => self::factory()->user->create(),
					'object_type' => 'comment',
					'object_id'   => $comment,
					'emoji'       => 'like',
				)
			);
		}
	}

	/** @return int|null The previewed comment id for one post. */
	private function preview( int $post, ?int $viewer = null ): ?int {
		wp_cache_flush();
		$map = buddynext_service( 'comments' )->previews_for_posts( array( $post => $this->owner ), $viewer ?? $this->viewer );
		return null === ( $map[ $post ] ?? null ) ? null : (int) $map[ $post ]['id'];
	}

	public function test_the_most_reacted_comment_wins_over_a_newer_one(): void {
		$post = $this->post();
		$top  = $this->comment( $post, self::factory()->user->create(), 500 );
		$this->comment( $post, self::factory()->user->create(), 10 );
		$this->react( $top, 2 );
		$this->assertSame( $top, $this->preview( $post ) );
	}

	public function test_a_tie_goes_to_the_newest(): void {
		$post  = $this->post();
		$older = $this->comment( $post, self::factory()->user->create(), 500 );
		$newer = $this->comment( $post, self::factory()->user->create(), 100 );
		$this->react( $older, 1 );
		$this->react( $newer, 1 );
		$this->assertSame( $newer, $this->preview( $post ) );
	}

	public function test_with_no_reactions_the_newest_shows(): void {
		$post = $this->post();
		$this->comment( $post, self::factory()->user->create(), 500 );
		$new = $this->comment( $post, self::factory()->user->create(), 5 );
		$this->assertSame( $new, $this->preview( $post ) );
	}

	public function test_a_post_without_comments_is_null(): void {
		$this->assertNull( $this->preview( $this->post() ) );
	}

	public function test_a_blocked_commenter_is_skipped(): void {
		$post    = $this->post();
		$blocked = self::factory()->user->create();
		$kept    = $this->comment( $post, self::factory()->user->create(), 500 );
		$bad     = $this->comment( $post, $blocked, 5 );
		$this->react( $bad, 3 );
		buddynext_service( 'blocks' )->block( $this->viewer, $blocked );
		$this->assertSame( $kept, $this->preview( $post ) );
		$this->assertSame( $bad, $this->preview( $post, self::factory()->user->create() ), 'another viewer still sees it' );
	}

	public function test_a_restricted_commenter_is_skipped_except_for_the_owner(): void {
		$post       = $this->post();
		$restricted = self::factory()->user->create();
		$kept       = $this->comment( $post, self::factory()->user->create(), 500 );
		$bad        = $this->comment( $post, $restricted, 5 );
		buddynext_service( 'blocks' )->restrict( $this->owner, $restricted );
		$this->assertSame( $kept, $this->preview( $post ), 'a stranger does not see it' );
		$this->assertSame( $bad, $this->preview( $post, $this->owner ), 'the owner does' );
		$this->assertSame( $bad, $this->preview( $post, $restricted ), 'its author does' );
	}

	public function test_a_hidden_comment_shows_only_to_its_author(): void {
		$post   = $this->post();
		$author = self::factory()->user->create();
		$kept   = $this->comment( $post, self::factory()->user->create(), 500 );
		$hidden = $this->comment( $post, $author, 5, array( 'is_hidden' => 1 ) );
		$this->assertSame( $kept, $this->preview( $post ) );
		$this->assertSame( $hidden, $this->preview( $post, $author ) );
		$mod = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( $hidden, $this->preview( $post, $mod ), 'a site moderator sees it' );
	}

	public function test_a_deleted_comment_is_never_shown(): void {
		$post = $this->post();
		$this->comment( $post, self::factory()->user->create(), 5, array( 'is_deleted' => 1 ) );
		$this->assertNull( $this->preview( $post ) );
		$author = self::factory()->user->create();
		$this->comment( $post, $author, 5, array( 'is_deleted' => 1 ) );
		$this->assertNull( $this->preview( $post, $author ), 'not even to its author' );
	}

	public function test_a_pinned_comment_does_not_override_the_rule(): void {
		$post   = $this->post();
		$pinned = $this->comment( $post, self::factory()->user->create(), 900 );
		$new    = $this->comment( $post, self::factory()->user->create(), 5 );
		update_option( 'bn_pinned_comment_post_' . $post, $pinned );
		$this->assertSame( $new, $this->preview( $post ) );
	}

	public function test_a_thread_change_drops_the_cached_preview(): void {
		$post = $this->post();
		$a    = $this->comment( $post, self::factory()->user->create(), 500 );
		$svc  = buddynext_service( 'comments' );
		$this->assertSame( $a, (int) $svc->previews_for_posts( array( $post => $this->owner ), $this->viewer )[ $post ]['id'] );
		$b = $this->comment( $post, self::factory()->user->create(), 1 );
		\BuddyNext\Core\CacheService::set_last_changed( 'buddynext_comments', "thread:post:{$post}" );
		$this->assertSame( $b, (int) $svc->previews_for_posts( array( $post => $this->owner ), $this->viewer )[ $post ]['id'] );
	}

	/** @return int Queries one cold call spends on $count posts. */
	private function queries_for( int $count, bool $reacted = true ): int {
		global $wpdb;
		$map = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$p         = $this->post( self::factory()->user->create() );
			$map[ $p ] = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = {$p}" );
			$c         = $this->comment( $p, self::factory()->user->create(), 50 );
			if ( $reacted ) {
				$this->react( $c, 1 );
			}
			$this->comment( $p, self::factory()->user->create(), 5 );
		}
		$before = $wpdb->num_queries;
		$out    = buddynext_service( 'comments' )->previews_for_posts( $map, $this->viewer );
		$spent  = $wpdb->num_queries - $before;
		$this->assertCount( $count, array_filter( $out ) );
		return $spent;
	}

	public function test_query_count_is_the_same_for_one_post_and_twenty(): void {
		$this->queries_for( 1 ); // Warms the viewer's own once-per-request lookups (block list, options).
		$one    = $this->queries_for( 1 );
		$twenty = $this->queries_for( 20 );
		$this->assertSame( $one, $twenty, "1 post: {$one} queries, 20 posts: {$twenty}" );
		fwrite( STDERR, "\nPREVIEW QUERIES cold: 1 post={$one}, 20 posts={$twenty}\n" );
	}

	public function test_the_newest_fallback_costs_the_same_at_any_page_size(): void {
		$this->queries_for( 1, false );
		$one    = $this->queries_for( 1, false );
		$twenty = $this->queries_for( 20, false );
		$this->assertSame( $one, $twenty );
		fwrite( STDERR, "\nPREVIEW QUERIES no reactions: 1 post={$one}, 20 posts={$twenty}\n" );
	}
}
