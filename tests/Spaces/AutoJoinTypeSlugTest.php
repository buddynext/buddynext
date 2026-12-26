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

	/**
	 * Write a filter the sanitizer would refuse: what older builds left behind.
	 *
	 * @param int    $space Space ID.
	 * @param string $value Raw stored value.
	 * @return void
	 */
	private function store_raw( int $space, string $value ): void {
		global $wpdb;
		$wpdb->update( $wpdb->bn_spacemeta, array( 'meta_value' => $value ), array( 'bn_space_id' => $space, 'meta_key' => 'auto_join_member_types' ) );
		wp_cache_flush();
	}

	public function test_delete_leaving_only_dead_types_switches_auto_join_off(): void {
		$keep  = $this->type( 'keeper' );
		$space = $this->space( 'ghost-left', 'keeper' );
		$this->store_raw( $space, 'keeper,ghost' );

		$this->assertTrue( $this->types->delete( $keep ) );

		$this->assertSame( '', (string) get_space_meta( $space, 'auto_join_member_types', true ), 'No live type is left in the filter.' );
		$this->assertSame( '0', get_space_meta( $space, 'auto_join_on_signup', true ) );
	}

	/** A site admin: the only role that may set auto-join. */
	private function admin(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function test_only_a_site_admin_sets_auto_join(): void {
		$this->type( 'keeper' );
		$space    = $this->space( 'hands-off', 'keeper' );
		$registry = \BuddyNext\Spaces\SpaceFieldRegistry::instance();

		foreach ( array( 'auto_join_on_signup' => '0', 'auto_join_member_types' => array() ) as $key => $value ) {
			$this->assertArrayHasKey( $key, $registry->save_for_space( $space, array( $key => $value ), $this->owner )['errors'], $key );
			$this->assertSame( array(), $registry->save_for_space( $space, array( $key => $value ), $this->admin() )['errors'], $key );
		}
		$this->assertSame( array(), $registry->save_for_space( $space, array( 'who_can_post' => 'mods' ), $this->owner )['errors'], 'The owner keeps the other settings.' );
	}

	public function test_settings_save_naming_only_dead_types_switches_auto_join_off(): void {
		$this->type( 'keeper' );
		$space = $this->space( 'stale-form', 'keeper' );

		// The settings form (or the REST fields route) posts a type deleted meanwhile.
		$result = \BuddyNext\Spaces\SpaceFieldRegistry::instance()->save_for_space(
			$space,
			array(
				'auto_join_on_signup'    => '1',
				'auto_join_member_types' => array( 'ghost' ),
			),
			$this->admin()
		);

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( '0', (string) get_space_meta( $space, 'auto_join_on_signup', true ) );
		$this->assertNotContains( $space, ( new AutoJoinService() )->spaces_for_signup(), 'A filter of deleted types must not widen to every new member.' );
	}

	public function test_rest_fields_route_naming_only_dead_types_switches_auto_join_off(): void {
		$this->type( 'keeper' );
		$space = $this->space( 'stale-rest', 'keeper' );
		wp_set_current_user( $this->admin() );

		$request = new \WP_REST_Request( 'POST', "/buddynext/v1/spaces/{$space}/fields" );
		$request->set_param(
			'fields',
			array(
				'auto_join_on_signup'    => '1',
				'auto_join_member_types' => 'ghost',
			)
		);
		$response = rest_do_request( $request );

		$this->assertLessThan( 300, $response->get_status() );
		$this->assertSame( '0', (string) get_space_meta( $space, 'auto_join_on_signup', true ) );
	}

	public function test_an_admin_who_clears_the_filter_still_auto_joins_everyone(): void {
		$this->type( 'keeper' );
		$space = $this->space( 'open-door', 'keeper' );

		\BuddyNext\Spaces\SpaceFieldRegistry::instance()->save_for_space(
			$space,
			array(
				'auto_join_on_signup'    => '1',
				'auto_join_member_types' => array(),
			),
			$this->admin()
		);

		$this->assertSame( '1', (string) get_space_meta( $space, 'auto_join_on_signup', true ) );
		$this->assertContains( $space, ( new AutoJoinService() )->spaces_for_signup(), 'An empty filter chosen on purpose still means every new member.' );
	}

	public function test_reader_adds_nobody_from_a_filter_of_only_dead_types(): void {
		$this->type( 'keeper' );
		$space = $this->space( 'dead-reader', 'keeper' );
		$this->store_raw( $space, 'ghost' );

		$service = new AutoJoinService();
		$this->assertNotContains( $space, $service->spaces_for_signup(), 'Types configured but none live is nobody, not everyone.' );
		$this->assertNotContains( $space, $service->spaces_for_type( 'keeper' ) );
	}

	public function test_rename_keeps_auto_join_on_even_before_live_list_is_refreshed(): void {
		global $wpdb;
		$this->type( 'pupil' );
		$space = $this->space( 'class-room', 'pupil' );
		$this->assertContains( 'pupil', AutoJoinService::live_slugs(), 'The type list is cached with the old slug.' );

		// The new slug exists in the table, but nothing has asked for the type list again yet.
		$wpdb->update( "{$wpdb->prefix}bn_member_types", array( 'slug' => 'learner' ), array( 'slug' => 'pupil' ) );
		( new AutoJoinService() )->rewrite_type_slug( 'pupil', 'learner' );

		$this->assertSame( 'learner', (string) get_space_meta( $space, 'auto_join_member_types', true ) );
		$this->assertSame( '1', (string) get_space_meta( $space, 'auto_join_on_signup', true ) );
	}

	public function test_a_filter_the_sanitizer_refuses_fails_closed(): void {
		$id    = $this->type( 'tutor' );
		$space = $this->space( 'study-hall', 'tutor' );

		$refuse = static fn(): string => '';
		add_filter( 'sanitize_bn_space_meta_auto_join_member_types', $refuse, 99 );
		$this->types->update( $id, array( 'name' => 'Tutor', 'slug' => 'coach' ) );
		remove_filter( 'sanitize_bn_space_meta_auto_join_member_types', $refuse, 99 );

		$this->assertSame( '', (string) get_space_meta( $space, 'auto_join_member_types', true ) );
		$this->assertSame( '0', (string) get_space_meta( $space, 'auto_join_on_signup', true ), 'A filter stored empty by the sanitizer must not open the Space to everyone.' );
	}
}
