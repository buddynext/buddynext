<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member visibility matrix: members, discovery and profile (1.3.1).
 *
 * The same read rule as the content matrix, asked of every surface that lists
 * or opens a member: a block either way, or the member's hide-posts suspension
 * or shadow ban, hides them; never from themself or from site staff; a plain
 * suspension changes nothing, except that a suspended member stays off the
 * leaderboard (owner decision 2026-11-26).
 *
 * @package BuddyNext\Tests\Privacy
 * @since 1.3.1
 */

declare(strict_types=1);

namespace BuddyNext\Tests\Privacy;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;
use WP_UnitTestCase;

/**
 * Table-driven: states of author A to viewer V, by viewer, one test per surface.
 */
class MemberVisibilityMembersMatrixTest extends WP_UnitTestCase {

	private const STATES  = array( 'none', 'viewer_blocks_author', 'author_blocks_viewer', 'plain_suspension', 'hide_posts', 'shadow_ban' );
	private const VIEWERS = array( 'viewer', 'guest', 'author', 'moderator', 'administrator' );

	/**
	 * Site staff, shared by every state.
	 *
	 * @var array<string,int>
	 */
	private array $staff = array();

	/**
	 * Fresh tables and staff for each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->staff = array(
			'moderator'     => $this->member( 'moderator' ),
			'administrator' => $this->member( 'administrator' ),
		);
	}

	/**
	 * Leave no current user behind.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A member holding a community role.
	 *
	 * @param string $role  Community role.
	 * @param string $login Optional login (also the display name, for search).
	 * @return int
	 */
	private function member( string $role = 'member', string $login = '' ): int {
		$args = array( 'role' => 'administrator' === $role ? 'administrator' : 'subscriber' );
		if ( '' !== $login ) {
			$args['user_login']   = $login;
			$args['display_name'] = $login;
		}
		$id = self::factory()->user->create( $args );
		if ( 'administrator' !== $role && 'member' !== $role ) {
			update_user_meta( $id, 'bn_community_role', $role );
		}
		update_user_meta( $id, 'bn_email_verified', '1' );
		return $id;
	}

	/**
	 * Put author A into one state towards viewer V.
	 *
	 * @param string $state  State name.
	 * @param int    $author Author A.
	 * @param int    $viewer Viewer V.
	 * @return void
	 */
	private function apply_state( string $state, int $author, int $viewer ): void {
		$blocks     = buddynext_service( 'blocks' );
		$moderation = new ModerationService();
		switch ( $state ) {
			case 'viewer_blocks_author':
				$this->assertTrue( $blocks->block( $viewer, $author ) );
				break;
			case 'author_blocks_viewer':
				$this->assertTrue( $blocks->block( $author, $viewer ) );
				break;
			case 'plain_suspension':
				$this->assertTrue( $moderation->suspend( $author, 'Spam links in comments.', 7, false ) );
				break;
			case 'hide_posts':
				$this->assertTrue( $moderation->suspend( $author, 'Repeated harassment.', 7, true ) );
				break;
			case 'shadow_ban':
				update_user_meta( $author, 'bn_shadow_banned', '1' );
				break;
		}
		wp_cache_flush();
	}

	/**
	 * The read rule, written out once for the table.
	 *
	 * @param string $state  State name.
	 * @param string $viewer Viewer role in the table.
	 * @return bool
	 */
	private function expected_hidden( string $state, string $viewer ): bool {
		if ( in_array( $state, array( 'viewer_blocks_author', 'author_blocks_viewer' ), true ) ) {
			return 'viewer' === $viewer;
		}
		if ( in_array( $state, array( 'hide_posts', 'shadow_ban' ), true ) ) {
			return in_array( $viewer, array( 'viewer', 'guest' ), true );
		}
		return false;
	}

	/**
	 * Run one surface over every state and the given viewers.
	 *
	 * @param string   $row     Matrix row id.
	 * @param callable $setup   fn( int $author, int $viewer, array $staff ): array context, run before the state.
	 * @param callable $visible fn( int $author, int $viewer_id, array $ctx ): bool, whether the surface shows A.
	 * @param string[] $viewers Viewer roles that apply to this surface.
	 * @param bool     $shared  A list shared by every viewer: staff get the guest form too.
	 * @return void
	 */
	private function run_row( string $row, callable $setup, callable $visible, array $viewers = self::VIEWERS, bool $shared = false ): void {
		$n = 0;
		foreach ( self::STATES as $state ) {
			$author = $this->member( 'member', 'zorvexa' . $state );
			$viewer = $this->member();
			$ctx    = (array) $setup( $author, $viewer, $this->staff );
			$this->apply_state( $state, $author, $viewer );

			foreach ( $viewers as $who ) {
				$viewer_id = match ( $who ) {
					'viewer' => $viewer,
					'guest'  => 0,
					'author' => $author,
					default  => $this->staff[ $who ],
				};
				wp_set_current_user( $viewer_id );
				$hidden = $this->expected_hidden( $state, $who ) || ( $shared && isset( $this->staff[ $who ] ) && $this->expected_hidden( $state, 'guest' ) );
				$this->assertSame( ! $hidden, (bool) $visible( $author, $viewer_id, $ctx ), "{$row}: {$state} / {$who}" );
				++$n;
			}
			wp_set_current_user( 0 );
		}
		$this->assertGreaterThan( 0, $n );
	}

	/**
	 * No setup.
	 *
	 * @return array
	 */
	private static function none(): array {
		return array();
	}

	/**
	 * S:profile.view - the profile opens (REST and template gate share can_view_profile)
	 * and is the real profile, never a "Suspended member" stub.
	 *
	 * @return void
	 */
	public function test_profile_view(): void {
		$this->run_row(
			'S:profile.view',
			array( self::class, 'none' ),
			static function ( int $author, int $viewer_id ): bool {
				$can     = buddynext_service( 'privacy' )->can_view_profile( $viewer_id, $author );
				$profile = buddynext_service( 'profiles' )->get_profile( $author, $viewer_id );
				$real    = is_array( $profile ) && get_userdata( $author )->display_name === $profile['display_name'] && ! isset( $profile['is_suspended'] );
				$rest    = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/users/' . $author . '/profile' ) );
				return $can && $real && 200 === $rest->get_status();
			}
		);
	}

	/**
	 * S:directory.list - the REST list (search) and the server-rendered grid both list A.
	 *
	 * @return void
	 */
	public function test_directory_list(): void {
		$this->run_row(
			'S:directory.list',
			array( self::class, 'none' ),
			static function ( int $author, int $viewer_id ): bool {
				$directory = new \BuddyNext\Profile\MemberDirectoryService();
				$login     = get_userdata( $author )->user_login;
				$listed    = array_map( static fn( array $i ): int => (int) $i['user_id'], $directory->list_members( $viewer_id, null, 50, array( 'search' => $login ) )['items'] );

				$callback = $directory->pre_user_query_callback( $viewer_id, array() );
				add_action( 'pre_user_query', $callback );
				$ssr = ( new \WP_User_Query(
					array(
						'include' => array( $author ),
						'fields'  => 'ID',
					)
				) )->get_results();
				remove_action( 'pre_user_query', $callback );

				$in_rest = in_array( $author, $listed, true );
				$in_ssr  = in_array( $author, array_map( 'intval', $ssr ), true );
				return $in_rest && $in_ssr;
			},
			array( 'viewer', 'guest', 'moderator', 'administrator' )
		);
	}

	/**
	 * S:directory.counts - the shared type counts follow the guest form: hidden
	 * members drop out, a plain suspension and a block do not.
	 *
	 * @return void
	 */
	public function test_directory_type_counts(): void {
		$types = buddynext_service( 'member_types' );
		$type  = $types->create(
			array(
				'name' => 'Zorvexa type',
				'slug' => 'zorvexa-type',
			)
		);
		$this->assertIsInt( $type );

		foreach ( self::STATES as $state ) {
			$author = $this->member();
			$viewer = $this->member();
			$this->assertTrue( $types->assign_type( $author, $type ) );
			wp_cache_flush();
			$before = ( new \BuddyNext\Profile\MemberDirectoryService() )->type_member_counts( 0 )[ $type ] ?? 0;
			$this->apply_state( $state, $author, $viewer );
			$after = ( new \BuddyNext\Profile\MemberDirectoryService() )->type_member_counts( 0 )[ $type ] ?? 0;

			$this->assertSame( $this->expected_hidden( $state, 'guest' ) ? $before - 1 : $before, $after, "S:directory.counts: {$state}" );
		}
	}

	/**
	 * S:suggestions - friends-of-friends "who to follow".
	 *
	 * @return void
	 */
	public function test_follow_suggestions(): void {
		$this->run_row(
			'S:suggestions',
			static function ( int $author, int $viewer, array $staff ): array {
				$follows = buddynext_service( 'follows' );
				$friend  = self::factory()->user->create();
				$follows->follow( $friend, $author );
				foreach ( array( $viewer, $staff['moderator'], $staff['administrator'] ) as $who ) {
					$follows->follow( $who, $friend );
				}
				return array();
			},
			static fn( int $author, int $viewer_id ): bool => in_array( $author, array_map( 'intval', (array) buddynext_service( 'follows' )->suggestions( $viewer_id ) ), true ),
			array( 'viewer', 'moderator', 'administrator' )
		);
	}

	/**
	 * S:sidebar.suggest - the sidebar's random discovery fill.
	 *
	 * @return void
	 */
	public function test_sidebar_suggestions(): void {
		$fill = new \ReflectionMethod( \BuddyNext\Sidebar\WidgetService::class, 'random_discovery_fill' );
		$this->run_row(
			'S:sidebar.suggest',
			array( self::class, 'none' ),
			static fn( int $author, int $viewer_id ): bool => in_array( $author, array_map( 'intval', (array) $fill->invoke( null, $viewer_id, 500, array( $viewer_id ) ) ), true ),
			array( 'viewer', 'moderator', 'administrator' )
		);
	}

	/**
	 * S:sidebar.suggest.mute - no member in a mute or restrict relation with the viewer,
	 * either way, is suggested to them.
	 *
	 * @return void
	 */
	public function test_sidebar_suggestions_skip_muted(): void {
		$fill   = new \ReflectionMethod( \BuddyNext\Sidebar\WidgetService::class, 'random_discovery_fill' );
		$viewer = self::factory()->user->create();
		$muted  = self::factory()->user->create();
		$muter  = self::factory()->user->create();
		$restr  = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$blocks = buddynext_service( 'blocks' );
		$this->assertTrue( $blocks->mute( $viewer, $muted ) );
		$this->assertTrue( $blocks->mute( $muter, $viewer ) );
		$this->assertTrue( $blocks->restrict( $viewer, $restr ) );

		$ids = array_map( 'intval', (array) $fill->invoke( null, $viewer, 500, array( $viewer ) ) );
		$this->assertNotContains( $muted, $ids, 'S:sidebar.suggest.mute: a muted member was suggested' );
		$this->assertNotContains( $muter, $ids, 'S:sidebar.suggest.mute: a member who muted the viewer was suggested' );
		$this->assertNotContains( $restr, $ids, 'S:sidebar.suggest.mute: a restricted member was suggested' );
		$this->assertContains( $other, $ids, 'S:sidebar.suggest.mute: control member missing' );
	}

	/**
	 * S:explore.people - the Explore "new members" aside. Its pool is cached for every
	 * viewer in the guest form, so staff do not see hidden members there.
	 *
	 * @return void
	 */
	public function test_explore_people(): void {
		$this->run_row(
			'S:explore.people',
			array( self::class, 'none' ),
			static fn( int $author ): bool => in_array( $author, ( new \BuddyNext\Feed\ExploreService() )->suggested_member_ids( 200 ), true ),
			array( 'viewer', 'guest', 'moderator', 'administrator' ),
			true
		);
	}

	/**
	 * S:social.lists - a third member's followers list.
	 *
	 * @return void
	 */
	public function test_follower_list(): void {
		$this->run_row(
			'S:social.lists',
			static function ( int $author ): array {
				$target = self::factory()->user->create();
				buddynext_service( 'follows' )->follow( $author, $target );
				return array( 'target' => $target );
			},
			static function ( int $author, int $viewer_id, array $ctx ): bool {
				$request = new \WP_REST_Request( 'GET', '/buddynext/v1/users/' . $ctx['target'] . '/followers' );
				$request->set_param( 'per_page', 50 );
				$data = rest_do_request( $request )->get_data();
				return in_array( $author, array_map( 'intval', (array) ( $data['ids'] ?? array() ) ), true );
			}
		);
	}

	/**
	 * S:social.mutual - A as a mutual connection of the viewer and a peer: the list,
	 * the batch, the directory card and the mutual count all agree.
	 *
	 * @return void
	 */
	public function test_mutual_connections(): void {
		$this->run_row(
			'S:social.mutual',
			static function ( int $author, int $viewer, array $staff ): array {
				$connections = buddynext_service( 'connections' );
				$peer        = self::factory()->user->create();
				foreach ( array( $viewer, $staff['moderator'], $peer ) as $who ) {
					$connections->send_request( $author, $who );
					$connections->accept_request( $who, $author );
				}
				return array( 'peer' => $peer );
			},
			static function ( int $author, int $viewer_id, array $ctx ): bool {
				$connections = buddynext_service( 'connections' );
				$list        = in_array( $author, $connections->mutual_connections( $viewer_id, $ctx['peer'] ), true );
				$batch       = in_array( $author, $connections->mutual_ids_for( $viewer_id, array( $ctx['peer'] ) )[ $ctx['peer'] ] ?? array(), true );
				$card        = in_array( $author, ( new \BuddyNext\Profile\MemberDirectoryService() )->mutual_peers_for_page( $viewer_id, array( $ctx['peer'] ) )[ $ctx['peer'] ] ?? array(), true );
				// The "N mutual" count (profile header, REST total) must agree with the list.
				\PHPUnit\Framework\Assert::assertSame( $list, $connections->mutual_count( $viewer_id, $ctx['peer'] ) > 0, 'S:social.mutual: the mutual count disagrees with the list' );
				return $list && $batch && $card;
			},
			array( 'viewer', 'moderator' )
		);
	}

	/**
	 * Degree 2 counts only mutuals the viewer can see: a hidden mutual with the
	 * lowest id must not take the single LIMIT 1 row, and a hidden mutual alone
	 * never makes a degree 2, by either the single or the batch path.
	 *
	 * @return void
	 */
	public function test_degree_counts_only_visible_mutuals(): void {
		$connections = buddynext_service( 'connections' );
		$link        = static function ( int $a, int $b ) use ( $connections ): void {
			$connections->send_request( $a, $b );
			$connections->accept_request( $b, $a );
		};
		$viewer  = $this->member();
		$hidden  = $this->member(); // Lowest id, so ORDER BY uid LIMIT 1 picks it first.
		$visible = $this->member();
		$both    = $this->member();
		$only    = $this->member();
		foreach ( array( $both, $only ) as $subject ) {
			$link( $hidden, $viewer );
			$link( $hidden, $subject );
		}
		$link( $visible, $viewer );
		$link( $visible, $both );
		// A shadow ban hides without cutting the connections (a block would cut them).
		$this->apply_state( 'shadow_ban', $hidden, $viewer );

		$this->assertSame( 2, $connections->connection_degree( $viewer, $both ), 'a visible mutual makes degree 2 even when a hidden one sorts first' );
		$this->assertSame( 3, $connections->connection_degree( $viewer, $only ), 'a hidden mutual alone is not degree 2' );
		$this->assertSame( array( $visible ), $connections->mutual_connections( $viewer, $both, 1 ) );

		$this->assertSame( array( $both => 2, $only => 3 ), $connections->degrees_for( $viewer, array( $both, $only ) ), 'the batch path agrees' );
	}

	/**
	 * S:search.members - unified member search.
	 *
	 * @return void
	 */
	public function test_member_search(): void {
		$this->run_row(
			'S:search.members',
			array( self::class, 'none' ),
			static function ( int $author, int $viewer_id ): bool {
				$items = buddynext_service( 'search' )->search( get_userdata( $author )->user_login, 'user', 50, 1, $viewer_id )['items'];
				return in_array( $author, array_map( static fn( $i ): int => (int) ( (array) $i )['object_id'], $items ), true );
			}
		);
	}

	/**
	 * S:search.posts - a post by A in search results.
	 *
	 * @return void
	 */
	public function test_post_search(): void {
		$this->run_row(
			'S:search.posts',
			static function ( int $author ): array {
				wp_set_current_user( $author );
				$post = buddynext_service( 'post_service' )->create(
					$author,
					array(
						'content' => 'Quillbrook harbour notes ' . $author,
						'privacy' => 'public',
					)
				);
				wp_set_current_user( 0 );
				return array( 'post' => $post );
			},
			static function ( int $author, int $viewer_id, array $ctx ): bool {
				$items = buddynext_service( 'search' )->search( 'Quillbrook harbour notes ' . $author, 'post', 50, 1, $viewer_id )['items'];
				return in_array( (int) $ctx['post'], array_map( static fn( $i ): int => (int) ( (array) $i )['object_id'], $items ), true );
			}
		);
	}

	/**
	 * S:widget.online - the Online Members widget.
	 *
	 * @return void
	 */
	public function test_online_members_widget(): void {
		$this->run_row(
			'S:widget.online',
			static function ( int $author ): array {
				\BuddyNext\Realtime\PresenceService::write( $author, time() );
				return array();
			},
			static function ( int $author ): bool {
				wp_cache_flush();
				ob_start();
				( new \BuddyNext\Widgets\OnlineMembersWidget() )->widget(
					array(
						'before_widget' => '',
						'after_widget'  => '',
						'before_title'  => '',
						'after_title'   => '',
					),
					array( 'limit' => 50 )
				);
				return str_contains( (string) ob_get_clean(), '>' . get_userdata( $author )->display_name . '<' );
			},
			array( 'viewer', 'author', 'moderator', 'administrator' ) // Presence is never shown to guests.
		);
	}

	/**
	 * S:directory.online - the directory's "Online now" strip.
	 *
	 * @return void
	 */
	public function test_directory_online_strip(): void {
		$this->run_row(
			'S:directory.online',
			static function ( int $author ): array {
				\BuddyNext\Realtime\PresenceService::write( $author, time() );
				return array();
			},
			static fn( int $author, int $viewer_id ): bool => in_array( $author, array_map( static fn( array $r ): int => (int) $r['ID'], ( new \BuddyNext\Profile\MemberDirectoryService() )->online_now( $viewer_id, 50 ) ), true ),
			array( 'viewer', 'moderator', 'administrator' )
		);
	}

	/**
	 * S:profile.media - the profile Media tab withholds a member only when the rule hides them.
	 *
	 * @return void
	 */
	public function test_profile_media(): void {
		$hidden = new \ReflectionMethod( \BuddyNext\Media\Galleries::class, 'owner_hidden' );
		$this->run_row(
			'S:profile.media',
			array( self::class, 'none' ),
			static fn( int $author, int $viewer_id ): bool => ! $hidden->invoke( null, $author, $viewer_id )
		);
	}

	/**
	 * S:leaderboard - viewer-independent: a suspension of any kind, a hide-posts
	 * suspension and a shadow ban keep a member off; a block between two members
	 * does not.
	 *
	 * @return void
	 */
	public function test_leaderboard(): void {
		global $wpdb;

		foreach ( self::STATES as $state ) {
			$author = $this->member();
			$viewer = $this->member();
			$this->apply_state( $state, $author, $viewer );

			[ $sql, $values ] = ( new \BuddyNext\Bridges\GamificationBridge() )->leaderboard_skips_hidden( array( ' AND 1 = 1', array() ), 'lb' );
			$this->assertSame( array(), $values );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$ids = array_map( 'intval', $wpdb->get_col( "SELECT lb.user_id FROM ( SELECT ID AS user_id FROM {$wpdb->users} WHERE ID IN ( {$author}, {$viewer} ) ) lb WHERE 1 = 1 {$sql}" ) );

			$off = in_array( $state, array( 'plain_suspension', 'hide_posts', 'shadow_ban' ), true );
			$this->assertSame( ! $off, in_array( $author, $ids, true ), "S:leaderboard: {$state}" );
			$this->assertContains( $viewer, $ids, "S:leaderboard keeps the other member: {$state}" );
		}
	}
}
