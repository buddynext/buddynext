<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A profile group the owner's plan locks is not searchable either (card 10184485533).
 *
 * The group is hidden from every other viewer on every display surface through
 * `buddynext_profile_group_locked`. Search must give the same answer: a value in
 * a locked group must not make its owner findable, for any viewer, in either
 * index tier. The lock is simulated on the same filter Pro answers.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Profile\MemberDirectoryService;
use BuddyNext\Profile\ProfileService;
use BuddyNext\Search\SearchService;
use WP_UnitTestCase;

/**
 * Viewer x plan matrix for member search over plan-locked profile groups.
 */
class PlanLockedGroupSearchTest extends WP_UnitTestCase {

	/**
	 * Members whose plan locks the group, keyed by user id.
	 *
	 * @var array<int, bool>
	 */
	private array $locked_for = array();

	/**
	 * Profiles.
	 *
	 * @var ProfileService
	 */
	private ProfileService $profiles;

	/**
	 * Seed a non-system group holding a public and a members-visible searchable field.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->profiles = new ProfileService();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_profile_groups',
			array(
				'group_key'  => 'zz_paid_group',
				'label'      => 'ZZ Paid',
				'type'       => 'flat',
				'visibility' => 'public',
				'sort_order' => 98,
			)
		);
		$group = (int) $wpdb->insert_id;

		foreach ( array( 'zz_paid_pub' => 'public', 'zz_paid_mem' => 'members' ) as $key => $visibility ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_profile_fields',
				array(
					'group_id'      => $group,
					'field_key'     => $key,
					'label'         => $key,
					'type'          => 'text',
					'is_searchable' => 1,
					'visibility'    => $visibility,
					'sort_order'    => 1,
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_flush();
		MemberDirectoryService::flush_mirror_keys_memo();

		add_filter(
			'buddynext_profile_group_locked',
			fn( $locked, string $group_key, int $user_id ) => $locked || ( 'zz_paid_group' === $group_key && isset( $this->locked_for[ $user_id ] ) ),
			10,
			3
		);
	}

	/**
	 * A member with values in the group, locked or not.
	 *
	 * @param string $word   Unique value written to both fields.
	 * @param bool   $locked Whether their plan locks the group.
	 * @return int
	 */
	private function member( string $word, bool $locked ): int {
		$id = (int) $this->factory->user->create();
		if ( $locked ) {
			$this->locked_for[ $id ] = true;
		}
		$this->profiles->save_profile(
			$id,
			array(
				'zz_paid_pub' => $word . 'pub',
				'zz_paid_mem' => $word . 'mem',
			)
		);
		$this->profiles->index_user( $id );

		return $id;
	}

	/**
	 * Member ids a viewer finds for a term, and the reported total.
	 *
	 * @param string $term   Query.
	 * @param int    $viewer 0 = guest.
	 * @return array{0:int[],1:int}
	 */
	private function find( string $term, int $viewer ): array {
		$res = ( new SearchService() )->search( $term, 'user', 10, 1, $viewer );
		$ids = array_map( static fn( $i ) => (int) ( $i['object_id'] ?? $i['id'] ?? 0 ), (array) ( $res['items'] ?? array() ) );

		return array( $ids, (int) ( $res['total'] ?? 0 ) );
	}

	/**
	 * Every viewer x plan cell, for both index tiers.
	 *
	 * @return void
	 */
	public function test_viewer_by_plan_matrix(): void {
		$entitled = $this->member( 'zzentitledvalue', false );
		$locked   = $this->member( 'zzlockedvalue', true );
		$viewers  = array(
			'guest'  => 0,
			'member' => (int) $this->factory->user->create(),
			'admin'  => (int) $this->factory->user->create( array( 'role' => 'administrator' ) ),
		);

		foreach ( $viewers as $label => $viewer ) {
			// Locked plan: no viewer finds the member by a value in the locked group, in either tier.
			foreach ( array( 'pub', 'mem' ) as $tier ) {
				list( $ids, $total ) = $this->find( 'zzlockedvalue' . $tier, $viewer );
				$this->assertNotContains( $locked, $ids, "$label found a member by a $tier value in a group their plan locks" );
				$this->assertSame( 0, $total, "$label: the match count leaks the locked $tier value" );
			}

			// Entitled plan (positive control): public tier for everyone, members tier for logged-in viewers.
			list( $ids ) = $this->find( 'zzentitledvaluepub', $viewer );
			$this->assertContains( $entitled, $ids, "$label must still find an entitled member by a public value" );
			list( $ids ) = $this->find( 'zzentitledvaluemem', $viewer );
			$this->assertSame( 0 !== $viewer, in_array( $entitled, $ids, true ), "$label: members-tier value visibility for an entitled member" );
		}
	}

	/**
	 * A plan change re-indexed through the existing door takes effect on the next search.
	 *
	 * @return void
	 */
	public function test_plan_change_applies_on_reindex(): void {
		$m      = $this->member( 'zzupgradevalue', true );
		$viewer = (int) $this->factory->user->create();

		$this->assertNotContains( $m, $this->find( 'zzupgradevaluepub', $viewer )[0], 'locked before the upgrade' );

		unset( $this->locked_for[ $m ] );
		do_action( 'buddynext_index_user', $m );
		$this->assertContains( $m, $this->find( 'zzupgradevaluepub', $viewer )[0], 'upgrade: findable again, no value was lost' );

		$this->locked_for[ $m ] = true;
		do_action( 'buddynext_index_user', $m );
		$this->assertNotContains( $m, $this->find( 'zzupgradevaluepub', $viewer )[0], 'downgrade: hidden again' );
	}
}
