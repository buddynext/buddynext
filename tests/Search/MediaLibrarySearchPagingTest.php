<?php
/**
 * The search Media tab pages through the whole media library, with an exact total.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Tests\Support\MediaIndexShadowTable;

use BuddyNext\Bridges\WPMediaVerseBridge;

/**
 * Library search beyond the first matches, and the author rule both queries share.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::search_media_library
 * @covers \BuddyNext\Search\SearchService::unlisted_author_ids
 */
class MediaLibrarySearchPagingTest extends \WP_UnitTestCase {

	use MediaIndexShadowTable;

	/**
	 * The list of authors to leave out is the exact complement of the authors that may be listed.
	 *
	 * @return void
	 */
	public function test_unlisted_and_listable_authors_agree_for_every_viewer(): void {
		global $wpdb;

		$staff  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$viewer = self::factory()->user->create();
		$names  = array( 'plain', 'blocked', 'blocker', 'muted', 'muter', 'restricted', 'restricter', 'shadow', 'held', 'suspended', 'suspended_shown', 'lifted' );
		$user   = array_combine( $names, self::factory()->user->create_many( count( $names ) ) );

		foreach ( array( array( $viewer, 'blocked', 'block' ), array( $viewer, 'muted', 'mute' ), array( $viewer, 'restricted', 'restrict' ) ) as $row ) {
			$wpdb->insert( $wpdb->prefix . 'bn_blocks', array( 'blocker_id' => $row[0], 'blocked_id' => $user[ $row[1] ], 'type' => $row[2] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( array( 'blocker' => 'block', 'muter' => 'mute', 'restricter' => 'restrict' ) as $name => $type ) {
			$wpdb->insert( $wpdb->prefix . 'bn_blocks', array( 'blocker_id' => $user[ $name ], 'blocked_id' => $viewer, 'type' => $type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		update_user_meta( $user['shadow'], 'bn_shadow_banned', '1' );
		update_user_meta( $user['held'], \BuddyNext\Auth\ApprovalGuard::hold_meta_keys()[0], '1' );
		update_user_meta( $user['plain'], \BuddyNext\Auth\ApprovalGuard::hold_meta_keys()[0], '0' );
		foreach ( array( 'suspended' => array( 1, null ), 'suspended_shown' => array( 0, null ), 'lifted' => array( 1, '2026-01-02 00:00:00' ) ) as $name => $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'bn_user_suspensions',
				array(
					'user_id'      => $user[ $name ],
					'suspended_by' => $staff,
					'hide_posts'   => $row[0],
					'lifted_at'    => $row[1],
				)
			);
		}

		$search = buddynext_service( 'search' );
		$all    = array_merge( array_values( $user ), array( $viewer, $staff ) );
		$hidden = array();
		foreach ( array( 'member' => $viewer, 'guest' => 0, 'staff' => $staff, 'shadow' => $user['shadow'] ) as $who => $id ) {
			$hidden[ $who ] = array_values( array_intersect( $all, $search->unlisted_author_ids( $id ) ) );
			$this->assertEqualsCanonicalizing( array_values( array_diff( $all, $search->listable_author_ids( $all, $id ) ) ), $hidden[ $who ], "Viewer: {$who}" );
		}
		$this->assertEqualsCanonicalizing( array_values( array_diff( $all, array( $user['plain'], $user['suspended_shown'], $user['lifted'], $viewer, $staff ) ) ), $hidden['member'] );
		$this->assertEqualsCanonicalizing( array( $user['shadow'], $user['held'], $user['suspended'] ), $hidden['guest'] );
		$this->assertSame( array( $user['held'] ), $hidden['staff'] );
		$this->assertNotContains( $user['shadow'], $hidden['shadow'], 'A shadow-banned member keeps finding their own.' );

		// Card 10634795830: a source names who owns something, so a wave of waiting sign-ups is not handed over.
		$this->assertNotContains( $user['held'], $search->unlisted_author_ids( 0, 'um.user_id <> ' . $user['held'] ) );
		$this->assertContains( $user['held'], $search->unlisted_author_ids( 0, 'um.user_id = ' . $user['held'] ) );
	}

	/**
	 * A library of 230 matches is listed to the end; an item refused one by one leaves its page and the total.
	 *
	 * @return void
	 */
	public function test_every_match_is_reached_and_counted(): void {
		$author = self::factory()->user->create();
		$muted  = self::factory()->user->create();
		$viewer = self::factory()->user->create();
		buddynext_service( 'blocks' )->mute( $viewer, $muted );
		$this->create_media_index( array( 1 => $muted, 6 => $author ) );

		$repo = new class( $author, $muted ) {
			/**
			 * Rows, newest first.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			private $rows = array();

			/**
			 * Seed 230 items of one author and 5 of a muted one, all in front.
			 *
			 * @param int $author Author.
			 * @param int $muted  Muted author.
			 */
			public function __construct( int $author, int $muted ) {
				for ( $id = 1; $id <= 235; $id++ ) {
					$this->rows[] = array( 'media_id' => $id, 'post_author' => $id <= 5 ? $muted : $author, 'title' => 'Harbour ' . $id );
				}
			}

			/**
			 * MediaVerse's filter on authors.
			 *
			 * @param array<string, mixed> $args Query arguments.
			 * @return array<int, array<string, mixed>>
			 */
			private function matching( array $args ): array {
				return array_values( array_filter( $this->rows, static fn( array $row ): bool => ! in_array( $row['post_author'], $args['authors_not_in'] ?? array(), true ) ) );
			}

			/**
			 * One page.
			 *
			 * @param array<string, mixed> $args Query arguments.
			 * @return array<int, array<string, mixed>>
			 */
			public function query( array $args ): array {
				return array_slice( $this->matching( $args ), (int) $args['offset'], (int) $args['limit'] );
			}

			/**
			 * The total.
			 *
			 * @param array<string, mixed> $args Query arguments.
			 * @return int
			 */
			public function query_count( array $args ): int {
				return count( $this->matching( $args ) );
			}
		};
		$privacy = new class() {
			/**
			 * Refuses one item.
			 *
			 * @param int $id Item.
			 * @return bool
			 */
			public function can_view( int $id ): bool {
				return 30 !== $id;
			}
		};
		$swap = static fn( $service, string $name ) => array( 'media_repository' => $repo, 'privacy' => $privacy )[ $name ] ?? $service;
		add_filter( 'buddynext_media_service', $swap, 10, 2 );

		$bridge = new WPMediaVerseBridge();
		$seen   = array();
		for ( $offset = 0; $offset < 250; $offset += 50 ) {
			$page = $bridge->search_media_library( null, 'harbour', $viewer, 50, $offset );
			$seen = array_merge( $seen, array_column( $page['items'], 'object_id' ) );
			$this->assertSame( 0 === $offset ? 229 : 230, $page['total'], "From {$offset}" );
		}
		$count = $bridge->search_media_library( null, 'harbour', $viewer, 0, 0 );
		remove_filter( 'buddynext_media_service', $swap, 10 );

		$this->assertSame( array_values( array_diff( range( 6, 235 ), array( 30 ) ) ), $seen );
		$this->assertSame( array( 'items' => array(), 'total' => 230 ), $count );
	}

	/**
	 * Drop the stand-in media index.
	 */
	public function tear_down(): void {
		$this->drop_media_index();
		parent::tear_down();
	}
}
