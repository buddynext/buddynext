<?php
/**
 * A member-type rename or delete reaches Space auto-join filters.
 *
 * Card 10570367781: the filter stores type slugs, and MemberTypeService never
 * rewrote them, so a renamed type stopped auto-joining and a deleted type left
 * a filter that matched nobody (and one save away from "everyone").
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\CacheService;
use BuddyNext\MemberTypes\MemberTypeService;
use BuddyNext\Spaces\AutoJoinService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Spaces\AutoJoinService
 * @covers \BuddyNext\MemberTypes\MemberTypeService
 */
class AutoJoinTypeSlugTest extends \WP_UnitTestCase {

	/**
	 * Member types.
	 *
	 * @var MemberTypeService
	 */
	private MemberTypeService $types;

	/**
	 * A Space owner.
	 *
	 * @var int
	 */
	private int $owner;

	/**
	 * Services.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->types = new MemberTypeService( new CacheService() );
		$this->owner = (int) self::factory()->user->create();
	}

	/**
	 * A Space with auto-join on, limited to the given type slugs.
	 *
	 * @param string $slug  Space slug.
	 * @param string $types Comma-joined type slugs.
	 * @return int
	 */
	private function space( string $slug, string $types ): int {
		$id = ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => $slug,
				'slug' => $slug,
			)
		);
		$this->assertIsInt( $id );
		update_space_meta( $id, 'auto_join_on_signup', '1' );
		update_space_meta( $id, 'auto_join_member_types', $types );
		$this->assertSame( $types, get_space_meta( $id, 'auto_join_member_types', true ) );
		return $id;
	}

	/**
	 * A member type.
	 *
	 * @param string $slug Slug.
	 * @return int
	 */
	private function type( string $slug ): int {
		$id = $this->types->create(
			array(
				'name' => ucfirst( $slug ),
				'slug' => $slug,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_rename_carries_into_the_filter(): void {
		$student = $this->type( 'student' );
		$this->type( 'mentor' );
		$space = $this->space( 'cohort', 'student,mentor' );

		$this->assertTrue( $this->types->update( $student, array( 'name' => 'Learner', 'slug' => 'learner' ) ) );

		$this->assertSame( 'learner,mentor', get_space_meta( $space, 'auto_join_member_types', true ) );
		$this->assertContains( $space, ( new AutoJoinService() )->spaces_for_type( 'learner' ) );
		$this->assertSame( '1', get_space_meta( $space, 'auto_join_on_signup', true ) );
	}

	public function test_delete_of_one_type_keeps_the_others(): void {
		$this->type( 'student' );
		$mentor = $this->type( 'mentor' );
		$space  = $this->space( 'cohort-two', 'student,mentor' );

		$this->assertTrue( $this->types->delete( $mentor ) );

		$this->assertSame( 'student', get_space_meta( $space, 'auto_join_member_types', true ) );
		$this->assertSame( '1', get_space_meta( $space, 'auto_join_on_signup', true ) );
	}

	public function test_delete_of_the_last_type_switches_auto_join_off(): void {
		$alumni = $this->type( 'alumni' );
		$space  = $this->space( 'alumni-club', 'alumni' );

		$this->assertTrue( $this->types->delete( $alumni ) );

		$this->assertSame( '', (string) get_space_meta( $space, 'auto_join_member_types', true ) );
		$this->assertSame( '0', get_space_meta( $space, 'auto_join_on_signup', true ) );
		$this->assertNotContains( $space, ( new AutoJoinService() )->spaces_for_signup(), 'An emptied filter must not auto-join every new member.' );
	}

	public function test_a_slug_that_only_contains_the_old_one_is_untouched(): void {
		$this->type( 'crewmate' );
		$st    = $this->type( 'crew' );
		$space = $this->space( 'crew-room', 'crewmate' );

		$this->assertTrue( $this->types->delete( $st ) );

		$this->assertSame( 'crewmate', get_space_meta( $space, 'auto_join_member_types', true ) );
	}

	public function test_upgrade_step_drops_slugs_left_by_older_builds(): void {
		global $wpdb;
		$this->type( 'student' );
		$mixed = $this->space( 'mixed-left', 'student' );
		$dead  = $this->space( 'dead-left', 'student' );
		// What an older build left: slugs of types that no longer exist, written past the sanitizer.
		$wpdb->update( $wpdb->bn_spacemeta, array( 'meta_value' => 'student,gone' ), array( 'bn_space_id' => $mixed, 'meta_key' => 'auto_join_member_types' ) );
		$wpdb->update( $wpdb->bn_spacemeta, array( 'meta_value' => 'gone' ), array( 'bn_space_id' => $dead, 'meta_key' => 'auto_join_member_types' ) );
		wp_cache_flush();

		$service = new AutoJoinService();
		$cursor  = 0;
		do {
			$cursor = $service->drop_unknown_type_slugs( $cursor );
		} while ( $cursor > 0 );

		$this->assertSame( 'student', get_space_meta( $mixed, 'auto_join_member_types', true ) );
		$this->assertSame( '1', get_space_meta( $mixed, 'auto_join_on_signup', true ) );
		$this->assertSame( '', (string) get_space_meta( $dead, 'auto_join_member_types', true ) );
		$this->assertSame( '0', get_space_meta( $dead, 'auto_join_on_signup', true ) );
	}
}
