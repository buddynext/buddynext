<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Commenting.DocComment.MissingShort -- concise, self-describing test methods and fixtures.
/**
 * Tests for SearchService.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Tests\Support\MediaIndexShadowTable;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService
 */
class SearchServiceTest extends \WP_UnitTestCase {

	use MediaIndexShadowTable;

	private SearchService $service;
	private ModerationService $moderation;
	private int $author_id;
	private int $admin_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service    = new SearchService();
		$this->moderation = new ModerationService();
		$this->author_id  = self::factory()->user->create();
		$this->admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function test_index_creates_record(): void {
		global $wpdb;

		$this->service->index( 'post', 42, 'Hello World', 'Some content', $this->author_id );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'post' AND object_id = %d",
				42
			),
			ARRAY_A
		);

		$this->assertNotNull( $row );
		$this->assertSame( 'Hello World', $row['title'] );
		$this->assertSame( 'public', $row['visibility'] );
	}

	public function test_type_filter_accepts_plural_and_singular(): void {
		$this->service->index( 'user', $this->author_id, 'Zephyrine Searchable', 'bio', $this->author_id );
		$this->service->index( 'post', 601, 'Zephyrine Article', 'body', $this->author_id );

		$singular = $this->service->search( 'Zephyrine', 'user' );
		$plural   = $this->service->search( 'Zephyrine', 'users' );

		$this->assertSame( 1, $singular['total'] );
		$this->assertSame( $singular['total'], $plural['total'], 'Plural type must match singular' );
		$this->assertSame( $this->author_id, $plural['items'][0]['object_id'] );

		// Plural for posts resolves too, and does not bleed the user record.
		$posts = $this->service->search( 'Zephyrine', 'posts' );
		$this->assertSame( 1, $posts['total'] );
		$this->assertSame( 601, $posts['items'][0]['object_id'] );
	}

	public function test_index_upserts_on_duplicate(): void {
		global $wpdb;

		$this->service->index( 'post', 10, 'Original Title', 'Original content', $this->author_id );
		$this->service->index( 'post', 10, 'Updated Title', 'Updated content', $this->author_id );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'post' AND object_id = %d",
				10
			)
		);

		$this->assertSame( 1, $count );

		$title = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT title FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'post' AND object_id = %d",
				10
			)
		);

		$this->assertSame( 'Updated Title', $title );
	}

	public function test_deindex_removes_record(): void {
		global $wpdb;

		$this->service->index( 'post', 99, 'To Delete', '', $this->author_id );
		$this->service->deindex( 'post', 99 );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'post' AND object_id = %d",
				99
			)
		);

		$this->assertSame( 0, $count );
	}

	public function test_search_returns_matching_records(): void {
		$this->service->index( 'post', 1, 'WordPress Development', 'Building plugins for WordPress', $this->author_id );
		$this->service->index( 'post', 2, 'JavaScript Tips', 'Front-end development guide', $this->author_id );

		$results = $this->service->search( 'WordPress' );

		$this->assertArrayHasKey( 'items', $results );
		$this->assertArrayHasKey( 'total', $results );

		$object_ids = array_column( $results['items'], 'object_id' );
		$this->assertContains( 1, $object_ids );
	}

	/**
	 * Run the private grouped-row decorator on one raw index row.
	 *
	 * @param array<string,mixed> $item Raw row.
	 * @return array<string,mixed>
	 */
	private function decorate( array $item ): array {
		$method = new \ReflectionMethod( $this->service, 'decorate_grouped_item' );

		return $method->invoke( $this->service, $item, 'post' );
	}

	public function test_untitled_feed_post_is_titled_by_its_opening_words(): void {
		$row = $this->decorate(
			array(
				'object_id' => 5,
				'title'     => '',
				'content'   => '<p>Shipped a new prototype today &amp; spent way too long polishing the onboarding flow copy</p>',
			)
		);

		$this->assertSame( "Shipped a new prototype today & spent way too long\xE2\x80\xA6", $row['title'] );
	}

	public function test_row_with_no_text_stays_untitled_and_a_real_title_is_kept(): void {
		$this->assertSame( 'Untitled', $this->decorate( array( 'object_id' => 6, 'title' => '', 'content' => '  ' ) )['title'] );
		$this->assertSame( 'My title', $this->decorate( array( 'object_id' => 7, 'title' => 'My title', 'content' => 'Body text' ) )['title'] );
	}

	public function test_search_filters_by_type(): void {
		$this->service->index( 'post', 5, 'Post about PHP', '', $this->author_id );
		$this->service->index( 'user', 6, 'PHP Developer', '', $this->author_id );

		$results = $this->service->search( 'PHP', 'post' );

		$types = array_column( $results['items'], 'object_type' );
		$this->assertNotContains( 'user', $types );
	}

	public function test_search_excludes_private_records(): void {
		$this->service->index( 'post', 7, 'Secret Post', 'Hidden content', $this->author_id, 'private' );
		$this->service->index( 'post', 8, 'Public Post', 'Public content', $this->author_id, 'public' );

		$results = $this->service->search( 'content' );

		$object_ids = array_column( $results['items'], 'object_id' );
		$this->assertNotContains( 7, $object_ids );
		$this->assertContains( 8, $object_ids );
	}

	public function test_search_returns_empty_for_no_match(): void {
		$this->service->index( 'post', 20, 'Completely Unrelated', 'Nothing here', $this->author_id );

		$results = $this->service->search( 'xyznotfound12345' );

		$this->assertSame( 0, $results['total'] );
		$this->assertEmpty( $results['items'] );
	}

	// ── Suspension + shadow-ban filtering ──────────────────────────────────

	public function test_search_keeps_a_plain_suspension_and_drops_a_hide_posts_one(): void {
		$suspended_user = self::factory()->user->create();
		$hidden_user    = self::factory()->user->create();
		$this->service->index( 'post', 99, 'Suspended Content', 'visible test', $suspended_user );
		$this->service->index( 'post', 98, 'Hidden Content', 'visible test', $hidden_user );

		wp_set_current_user( $this->admin_id );
		$this->moderation->suspend_user( $suspended_user, $this->admin_id, 'test', array() );
		$this->moderation->suspend_user( $hidden_user, $this->admin_id, 'test', array( 'hide_posts' => true ) );
		wp_set_current_user( 0 );

		$results = $this->service->search( 'visible test' );

		$object_ids = array_map( 'intval', array_column( $results['items'], 'object_id' ) );
		$this->assertContains( 99, $object_ids, 'A plain suspension locks actions only (1.3.1).' );
		$this->assertNotContains( 98, $object_ids );
	}

	public function test_search_excludes_shadow_banned_user_content(): void {
		$shadow_user = self::factory()->user->create();
		$this->service->index( 'post', 88, 'Shadow Content', 'shadow test', $shadow_user );

		update_user_meta( $shadow_user, 'bn_shadow_banned', '1' );

		$results = $this->service->search( 'shadow test' );

		$object_ids = array_column( $results['items'], 'object_id' );
		$this->assertNotContains( 88, $object_ids );
	}

	/**
	 * Every integration type authored by someone the viewer blocked, or who blocked
	 * the viewer, is hidden; an unblocked author's row still lists.
	 *
	 * @dataProvider integration_types
	 */
	public function test_search_hides_integration_rows_by_blocked_author( string $type ): void {
		// A partner plugin that is active renders its own card; without one the type is orphaned and hidden.
		$noop = static fn( $html ) => $html;
		add_filter( 'buddynext_render_post_body_' . $type, $noop );
		add_filter( 'buddynext_discussion_card_url', $noop );
		// These ids have no partner row; only the block rule is under test.
		remove_all_actions( 'buddynext_object_exists_prime' );
		remove_all_filters( 'buddynext_object_exists' );
		remove_all_filters( 'buddynext_search_viewable_ids' );
		$this->assertNotContains( $type, \BuddyNext\Search\SearchService::orphaned_object_types() );

		$viewer   = self::factory()->user->create();
		$blocked  = self::factory()->user->create();
		$blocker  = self::factory()->user->create();
		$friend   = self::factory()->user->create();
		$block_id = 900000 + (int) $blocked; // Object id that is not a user id.

		// Object ids deliberately collide with a user id to prove the author decides.
		$this->service->index( $type, $block_id, 'Zebracorn hidden one', 'zebracorn', $blocked );
		$this->service->index( $type, $block_id + 1, 'Zebracorn hidden two', 'zebracorn', $blocker );
		$this->service->index( $type, (int) $friend, 'Zebracorn shown', 'zebracorn', $friend );

		$svc = new \BuddyNext\SocialGraph\BlockService();
		$this->assertTrue( $svc->block( $viewer, $blocked ) );
		$this->assertTrue( $svc->block( $blocker, $viewer ) );

		$rows = $this->service->search( 'zebracorn', $type, 20, 1, $viewer );
		$ids  = array_map( 'intval', array_column( $rows['items'], 'object_id' ) );

		$this->assertContains( (int) $friend, $ids, 'Unblocked author must still list.' );
		$this->assertNotContains( $block_id, $ids, 'Blocked author row leaked into search.' );
		$this->assertNotContains( $block_id + 1, $ids, 'Row by someone who blocked the viewer leaked.' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function integration_types(): array {
		return array(
			'job'        => array( 'job' ),
			'discussion' => array( 'discussion' ),
			'event'      => array( 'event' ),
			'listing'    => array( 'listing' ),
		);
	}

	/**
	 * A member deleted outside BuddyNext's delete path is not shown, and leaves the index.
	 *
	 * @return void
	 */
	public function test_search_drops_and_deindexes_missing_members(): void {
		global $wpdb;
		$live = self::factory()->user->create( array( 'display_name' => 'Marigold Fenwick' ) );
		$gone = 9000001;
		$this->service->index( 'user', $live, 'Marigold Fenwick', '', $live );
		$this->service->index( 'user', $gone, 'Marigold Ashby', '', $gone );

		$ids = array_map( 'intval', array_column( $this->service->search( 'Marigold', 'user' )['items'], 'object_id' ) );

		$this->assertContains( $live, $ids );
		$this->assertNotContains( $gone, $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read-back.
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'user' AND object_id = %d", $gone ) ) );
	}

	/**
	 * A member held back (awaiting approval, or held by a partner plugin) is not found by name, and is found again once released.
	 *
	 * @return void
	 */
	public function test_search_does_not_find_a_held_member(): void {
		$held = self::factory()->user->create( array( 'display_name' => 'Quillon Heldname' ) );
		$free = self::factory()->user->create( array( 'display_name' => 'Quillon Freename' ) );
		$this->service->index( 'user', $held, 'Quillon Heldname', '', $held );
		$this->service->index( 'user', $free, 'Quillon Freename', '', $free );
		$ids = static fn( $r ) => array_map( 'intval', array_column( $r['items'], 'object_id' ) );

		update_user_meta( $held, 'bn_pending_approval', '1' );
		$found = $ids( $this->service->search( 'Quillon', 'user' ) );
		$this->assertContains( $free, $found, 'Fixture is wrong: the unheld member is found.' );
		$this->assertNotContains( $held, $found, 'A held member was found by name.' );

		// A plugin's own hold key counts too.
		delete_user_meta( $held, 'bn_pending_approval' );
		add_filter( 'buddynext_member_hold_meta_keys', static fn( $k ) => array_merge( $k, array( '_plugin_unverified' ) ) );
		update_user_meta( $held, '_plugin_unverified', '1' );
		$this->assertNotContains( $held, $ids( $this->service->search( 'Quillon', 'user' ) ), 'A plugin-held member was found by name.' );

		delete_user_meta( $held, '_plugin_unverified' );
		$this->assertContains( $held, $ids( $this->service->search( 'Quillon', 'user' ) ), 'A released member is not found again.' );
	}

	/**
	 * The Media tab finds MediaVerse items by their own title, through MediaVerse's
	 * own query and its per-item can_view(), and drops authors search hides. MediaVerse
	 * is not loaded in the suite, so a stand-in repository applies a public /
	 * followers-only split and a stand-in privacy service refuses one item; the real
	 * privacy rules are MediaVerse's and are covered there.
	 */
	public function test_media_tab_finds_library_media_by_title_under_mediaverse_privacy(): void {
		$owner    = $this->author_id;
		$stranger = self::factory()->user->create();
		$banned   = self::factory()->user->create();
		$muted    = self::factory()->user->create();
		$held     = self::factory()->user->create();
		update_user_meta( $banned, 'bn_shadow_banned', '1' );
		update_user_meta( $held, 'bn_pending_approval', '1' );
		buddynext_service( 'blocks' )->mute( $stranger, $muted );
		$this->create_media_index( array( 701 => $owner, 703 => $banned, 704 => $muted, 705 => $held ) );

		$row     = static fn( int $id, int $author, string $title, string $privacy = 'public' ): array => array( 'media_id' => $id, 'post_author' => $author, 'title' => $title, 'description' => '', 'privacy' => $privacy, 'created_at' => '2026-12-01 10:00:00' );
		$library = array(
			$row( 701, $owner, 'Meadow' ),
			$row( 702, $owner, 'Meadow at dusk', 'followers' ),
			$row( 703, $banned, 'Meadow too' ),
			$row( 704, $muted, 'Meadow muted' ),
			$row( 705, $held, 'Meadow held' ),
			$row( 706, $owner, 'Meadow refused' ),
		);
		$asked   = array();
		$repo    = new class( $library, $asked ) {
			public function __construct( private array $rows, private array &$asked ) {}
			public function query( array $args ): array {
				$this->asked[] = $args;
				$found         = array_values(
					array_filter(
						$this->rows,
						static fn( array $r ): bool => false !== stripos( $r['title'], (string) $args['search'] )
							&& ( 'public' === $r['privacy'] || (int) $args['viewer_id'] === $r['post_author'] )
					)
				);
				return array_slice( $found, (int) ( $args['offset'] ?? 0 ), (int) ( $args['limit'] ?? 1000 ) );
			}
			public function query_count( array $args ): int {
				return count( $this->query( $args ) );
			}
			public function get( int $media_id, string $field ): string {
				return 'media_type' === $field ? 'image' : '';
			}
			public function get_permalink( int $media_id ): string {
				return home_url( '/media/' . $media_id . '/' );
			}
		};
		$privacy = new class() {
			public function can_view( int $media_id, int $viewer_id ): bool {
				return 706 !== $media_id;
			}
		};
		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) use ( $repo, $privacy ) {
				if ( 'media_repository' === $key ) {
					return $repo;
				}
				return 'privacy' === $key ? $privacy : $service;
			},
			10,
			2
		);

		$found = static fn( array $res ): array => array_map( 'intval', array_column( wp_list_filter( $res['items'], array( 'object_type' => 'media' ) ), 'object_id' ) );

		$member = $this->service->search( 'Meadow', 'media', 12, 1, $stranger );
		$this->assertSame( array( 701 ), $found( $member ), 'Only the public item: not followers-only, shadow-banned, muted, held or refused by can_view().' );
		$this->assertSame( 1, $member['total'], 'Hidden items are not counted either.' );
		$this->assertSame( home_url( '/media/701/' ), $member['items'][0]['url'] );
		$_GET = array( 'q' => 'Meadow', 'type' => 'media' );
		wp_set_current_user( $stranger );
		ob_start();
		buddynext_get_template( 'search/results.php' );
		$page = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'class="bn-search-row__title bn-search-row__open" href="' . home_url( '/media/701/' ) . '"', $page, 'A search result opens the item.' );
		$this->assertSame( 'visible', $asked[0]['privacy'], 'MediaVerse\'s member privacy rule decides.' );
		$this->assertSame( $stranger, $asked[0]['viewer_id'] );

		$this->assertSame( array( 701, 704 ), $found( $this->service->search( 'Meadow', 'media', 12, 1, 0 ) ), 'A guest finds the public items (a mute is the stranger\'s own).' );
		$this->assertSame( array( 701, 702, 704 ), $found( $this->service->search( 'Meadow', 'media', 12, 1, $owner ) ), 'The owner finds their own followers-only item.' );

		add_filter( 'buddynext_media_service', static fn( $service, string $key ) => 'privacy' === $key ? null : $service, 20, 2 );
		$closed = $this->service->search( 'Meadow', 'media', 12, 1, $stranger );
		$this->assertSame( array(), $found( $closed ), 'No privacy service: nothing listed.' );
		$this->assertSame( 0, $closed['total'] );
	}

	public function test_a_space_name_is_plain_text_in_a_grouped_and_a_typed_search(): void {
		$owner = self::factory()->user->create();
		wp_set_current_user( $owner );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_body_params( array( 'name' => 'Lanterns a<b club' ) );
		$id = (int) rest_do_request( $request )->get_data()['id'];

		$titles = array_column( $this->service->search( 'Lanterns', 'space', 10, 1, $owner )['items'], 'title', 'object_id' );
		$this->assertSame( 'Lanterns a<b club', $titles[ $id ] );
	}

	public function test_titles_from_other_plugins_are_plain_text(): void {
		$author = self::factory()->user->create();
		foreach ( array( 'job', 'event', 'listing' ) as $i => $type ) {
			add_filter( 'buddynext_render_post_body_' . $type, static fn( $html ) => $html ); // The partner plugin is active.
			$this->service->index( $type, 990 + $i, 'Lanterns if 5k&lt;30 &amp; more', 'lanterns', $author );
			$titles = array_column( $this->service->search( 'lanterns', $type, 10, 1, $author )['items'], 'title' );
			$this->assertSame( array( 'Lanterns if 5k<30 & more' ), $titles, $type );
		}
	}

	/**
	 * Drop the stand-in media index.
	 */
	public function tear_down(): void {
		$this->drop_media_index();
		parent::tear_down();
	}
}
