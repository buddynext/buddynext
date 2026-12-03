<?php
/**
 * An owner can turn any profile field Off, Core fields included (card 10335979674).
 *
 * Off is bn_profile_fields.is_active = 0. It hides the field from every member
 * surface (edit, register, profile, directory filter, search, suggestions,
 * onboarding, public REST) and keeps every stored value, so turning the field
 * back On restores exactly what members had (Rule book 2: a setting is not a
 * delete).
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Onboarding\OnboardingService;
use BuddyNext\Profile\MemberDirectoryService;
use BuddyNext\Profile\ProfileService;
use BuddyNext\SocialGraph\FollowService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Profile\ProfileService
 */
class CoreFieldOffTest extends WP_UnitTestCase {

	/**
	 * Profile service under test.
	 *
	 * @var ProfileService
	 */
	private ProfileService $service;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new ProfileService();
	}

	/**
	 * Id of a seeded field.
	 *
	 * @param string $key Field key.
	 */
	private function field_id( string $key ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_profile_fields WHERE field_key = %s", $key ) );
	}

	/**
	 * Turn a field on or off through the one write door.
	 *
	 * @param string $key Field key.
	 * @param bool   $on  On or off.
	 */
	private function set_on( string $key, bool $on ): void {
		$result = $this->service->update_field( $this->field_id( $key ), array( 'is_active' => $on ? 1 : 0 ) );
		$this->assertTrue( true === $result, "update_field must accept is_active for {$key}." );
	}

	/**
	 * Every field key in a group tree.
	 *
	 * @param array<int, array<string, mixed>> $groups Group tree.
	 * @return string[]
	 */
	private static function keys_in( array $groups ): array {
		$keys = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$keys[] = (string) ( $field['field_key'] ?? '' );
			}
		}
		return $keys;
	}

	/**
	 * Stored value of a flat field, read straight from the table.
	 *
	 * @param int    $user_id Member.
	 * @param string $key     Field key.
	 */
	private function stored( int $user_id, string $key ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT value FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id = %d AND entry_index = 0",
				$user_id,
				$this->field_id( $key )
			)
		);
		return null === $value ? null : (string) $value;
	}

	/**
	 * Off leaves the edit, register and profile surfaces, the value stays stored,
	 * and On brings it back unchanged.
	 */
	public function test_off_field_leaves_member_surfaces_and_keeps_its_value(): void {
		$user = self::factory()->user->create();
		$this->service->update_field( $this->field_id( 'pronouns' ), array( 'show_on_register' => 1 ) );
		$this->service->save_profile( $user, array( 'pronouns' => 'she/her' ) );

		$this->set_on( 'pronouns', false );

		$this->assertNotContains( 'pronouns', self::keys_in( $this->service->get_fields() ), 'Members never see an Off field.' );
		$this->assertContains( 'pronouns', self::keys_in( $this->service->get_fields( true ) ), 'The admin list still shows it, so it can be turned back On.' );
		$this->assertNotContains( 'pronouns', array_column( $this->service->get_registration_fields(), 'field_key' ), 'Off beats show_on_register.' );
		$this->assertNotContains( 'pronouns', array_column( $this->service->get_flat_fields(), 'field_key' ) );
		$this->assertNotContains( 'pronouns', self::keys_in( (array) ( $this->service->get_profile( $user, $user )['groups'] ?? array() ) ), 'The profile does not render it.' );
		$this->assertSame( 'she/her', $this->stored( $user, 'pronouns' ), 'Turning a field Off deletes nothing.' );

		$this->set_on( 'pronouns', true );
		$this->assertContains( 'pronouns', self::keys_in( (array) ( $this->service->get_profile( $user, $user )['groups'] ?? array() ) ) );
		$this->assertSame( 'she/her', $this->stored( $user, 'pronouns' ) );
	}

	/**
	 * A save that carries an Off field (a stale form, an old app build) is accepted
	 * and leaves the stored value alone.
	 */
	public function test_save_never_overwrites_an_off_field(): void {
		$user = self::factory()->user->create();
		$this->service->save_profile( $user, array( 'location' => 'Lucknow' ) );
		$this->set_on( 'location', false );

		$result = $this->service->save_profile( $user, array( 'location' => 'Paris' ) );

		$this->assertTrue( true === $result );
		$this->assertSame( 'Lucknow', $this->stored( $user, 'location' ) );
	}

	/**
	 * The directory's location filter is ignored while Location is Off: an owner
	 * who hid the field must not leave members filterable by it.
	 */
	public function test_directory_ignores_location_filter_when_off(): void {
		$viewer = self::factory()->user->create();
		$here   = self::factory()->user->create();
		$there  = self::factory()->user->create();
		update_user_meta( $here, 'bn_field_location', 'Lucknow' );
		update_user_meta( $there, 'bn_field_location', 'Paris' );

		$directory = new MemberDirectoryService();
		$ids       = static fn( array $r ): array => array_map( 'intval', array_column( $r['items'], 'user_id' ) );

		$on = $ids( $directory->list_members( $viewer, null, 50, array( 'location' => 'Lucknow' ) ) );
		$this->assertContains( $here, $on );
		$this->assertNotContains( $there, $on );

		$this->set_on( 'location', false );
		$off = $ids( $directory->list_members( $viewer, null, 50, array( 'location' => 'Lucknow' ) ) );
		$this->assertContains( $there, $off, 'With Location Off the filter must not narrow the list.' );
	}

	/**
	 * Member cards read headline and bio by key, with a usermeta fallback. Off
	 * must win over both.
	 */
	public function test_card_identity_is_empty_for_off_headline_and_bio(): void {
		$member = self::factory()->user->create();
		$this->service->save_profile( $member, array( 'headline' => 'Chess coach', 'bio' => 'Plays at dawn.' ) );
		update_user_meta( $member, 'bn_headline', 'Chess coach' );
		update_user_meta( $member, 'description', 'Plays at dawn.' );

		$this->set_on( 'headline', false );
		$this->set_on( 'bio', false );

		$identity = $this->service->card_identity_for( $member, array( $member ) );
		$this->assertSame( '', (string) ( $identity[ $member ]['headline'] ?? '' ) );
		$this->assertSame( '', (string) ( $identity[ $member ]['bio'] ?? '' ) );
	}

	/**
	 * The hero meta row skips an Off field even when it is flagged for the header.
	 */
	public function test_hero_meta_row_skips_off_field(): void {
		$this->assertContains( 'location', ProfileService::hero_meta_field_keys() );
		$this->set_on( 'location', false );
		$this->assertNotContains( 'location', ProfileService::hero_meta_field_keys() );
	}

	/**
	 * Interests Off: onboarding drops its step and the follow engine loses the
	 * interest signal (it already copes with a missing field).
	 */
	public function test_interests_off_drops_onboarding_step_and_suggestion_signal(): void {
		( new \BuddyNext\Spaces\SpaceCategoryService() )->create( array( 'name' => 'Core Off Chess' ) );
		wp_cache_flush();
		$onboarding = new OnboardingService();
		$this->assertContains( 'interests', array_column( $onboarding->step_list(), 'key' ) );

		$this->set_on( 'interests', false );
		wp_cache_flush();

		$this->assertNotContains( 'interests', array_column( $onboarding->step_list(), 'key' ) );

		$method = new \ReflectionMethod( FollowService::class, 'interests_field_id' );
		$this->assertSame( 0, $method->invoke( new FollowService() ) );
	}

	/**
	 * Removing a repeater entry removes that entry's Off sub-field value too, or a
	 * stale hidden end date would come back on the next entry at that index. The
	 * kept entry's Off value survives.
	 */
	public function test_repeater_prune_covers_off_subfield(): void {
		$user = self::factory()->user->create();
		$this->service->save_profile(
			$user,
			array(
				'work_experience' => array(
					0 => array( 'work_company' => 'Acme', 'work_end_date' => '2020-01-01' ),
					1 => array( 'work_company' => 'Globex', 'work_end_date' => '2022-01-01' ),
				),
			)
		);
		$this->set_on( 'work_end_date', false );

		$this->service->save_profile( $user, array( 'work_experience' => array( 0 => array( 'work_company' => 'Acme' ) ) ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexes = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT entry_index FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id = %d ORDER BY entry_index",
				$user,
				$this->field_id( 'work_end_date' )
			)
		);
		$this->assertSame( array( '0' ), $indexes, 'Entry 1 went, with its hidden end date; entry 0 kept its own.' );
	}

	/**
	 * A searchable repeater sub-field turned Off leaves member search once the
	 * queued reindex runs, without the member saving again. Repeater sub-fields
	 * have no per-field mirror rebuild, so the flip has to queue the full reindex.
	 */
	public function test_off_repeater_subfield_leaves_search_after_reindex(): void {
		global $wpdb;
		$this->service->update_field( $this->field_id( 'work_company' ), array( 'is_searchable' => 1, 'visibility' => 'public' ) );
		$user = self::factory()->user->create();
		$this->service->save_profile( $user, array( 'work_experience' => array( 0 => array( 'work_company' => 'Zyxquorp' ) ) ) );
		$this->service->index_user( $user );

		$indexed = static fn(): string => (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT content FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'user' AND object_id = %d", $user )
		);
		$this->assertStringContainsString( 'Zyxquorp', $indexed(), 'Precondition: the On sub-field is searchable.' );

		// Installer::run() in set_up queues its own reindex; clear it so only the flip can queue one.
		as_unschedule_all_actions( 'buddynext_reindex_all' );
		$this->set_on( 'work_company', false );

		$this->assertNotFalse( as_next_scheduled_action( 'buddynext_reindex_all', array(), 'buddynext' ), 'Turning a searchable sub-field Off queues the reindex.' );
		do_action( 'buddynext_reindex_all' );
		$this->assertStringNotContainsString( 'Zyxquorp', $indexed(), 'After the reindex the Off value is not searchable.' );
		$this->assertSame( 'Zyxquorp', (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT value FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id = %d", $user, $this->field_id( 'work_company' ) )
		), 'The stored answer is kept.' );
	}

	/**
	 * A reader whose query fails (a request that lost the lock while the v80 ALTER
	 * adds is_active) must not cache its empty answer: the next request reads again.
	 */
	public function test_failed_definition_reads_are_not_cached(): void {
		global $wpdb;
		$user = self::factory()->user->create();
		( new \BuddyNext\Spaces\SpaceCategoryService() )->create( array( 'name' => 'Cache Fail Cat' ) );
		$cat = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_space_categories" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->service->save_profile( $user, array( 'pronouns' => 'they/them', 'interests' => (string) $cat ) );
		wp_cache_flush();

		$break = static fn( string $q ): string => str_replace( 'is_active', 'is_active_not_there_yet', $q );
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		$onboard  = new OnboardingService();
		$follow   = new \ReflectionMethod( FollowService::class, 'interests_field_id' );
		$this->service->get_fields();
		$this->service->get_profile( $user, $user );
		$this->service->get_completion_score( $user );
		$onboard->get_interest_ids( $user );
		$follow->invoke( new FollowService() );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );

		$this->assertNotEmpty( $this->service->get_fields(), 'The field tree is read again, not served empty from cache.' );
		$this->assertContains( 'pronouns', self::keys_in( (array) ( $this->service->get_profile( $user, $user )['groups'] ?? array() ) ), 'The profile is read again.' );
		$this->assertGreaterThan( 0, (int) $this->service->get_completion_score( $user )['recommended_total'] + (int) $this->service->get_completion_score( $user )['required_total'], 'Completion is scored again.' );
		$this->assertSame( array( $cat ), $onboard->get_interest_ids( $user ), 'Interest picks are read again.' );
		$this->assertGreaterThan( 0, $follow->invoke( new FollowService() ), 'The interests field id is read again.' );
	}

	/**
	 * The paired end-date / "currently here" Core fields can each be Off: a required
	 * Off sub-field never blocks a save, the entry still saves and renders, and the
	 * Off values are kept.
	 */
	public function test_date_pair_core_fields_off_keep_entries_working(): void {
		$user = self::factory()->user->create();
		$this->service->save_profile(
			$user,
			array( 'work_experience' => array( 0 => array( 'work_company' => 'Acme', 'work_start_date' => '2020-01-01', 'work_current' => '1' ) ) )
		);
		$this->service->update_field( $this->field_id( 'work_end_date' ), array( 'is_required' => 1 ) );
		foreach ( array( 'work_current', 'work_end_date', 'edu_current', 'edu_end_year', 'pronouns' ) as $key ) {
			$this->set_on( $key, false );
		}

		$result = $this->service->save_profile(
			$user,
			array( 'work_experience' => array( 0 => array( 'work_company' => 'Acme Labs', 'work_start_date' => '2020-01-01' ) ) )
		);
		$this->assertTrue( true === $result, 'A required Off sub-field is not required of the member.' );

		$work = array();
		foreach ( (array) ( $this->service->get_profile( $user, $user )['groups'] ?? array() ) as $group ) {
			if ( 'work_experience' === ( $group['group_key'] ?? '' ) ) {
				$work = $group;
			}
		}
		$keys = wp_json_encode( $work );
		$this->assertStringContainsString( 'Acme Labs', (string) $keys, 'The entry renders with its On fields.' );
		$this->assertStringNotContainsString( 'work_current', (string) $keys, 'Off sub-fields are not rendered.' );
		$this->assertSame( '1', $this->stored( $user, 'work_current' ), 'The Off "currently here" answer is kept.' );
	}

	/**
	 * Core fields can be turned Off; they still cannot be deleted.
	 */
	public function test_core_field_can_be_off_but_not_deleted(): void {
		$this->set_on( 'location', false );
		$this->assertTrue( is_wp_error( $this->service->delete_field( $this->field_id( 'location' ) ) ) );
	}

	/**
	 * A primed profile cache must not keep showing a field the owner just turned Off.
	 */
	public function test_profile_cache_follows_a_definition_change(): void {
		$user = self::factory()->user->create();
		$this->service->save_profile( $user, array( 'pronouns' => 'they/them' ) );
		$viewer = self::factory()->user->create();

		$this->assertContains( 'pronouns', self::keys_in( (array) ( $this->service->get_profile( $user, $viewer )['groups'] ?? array() ) ) );

		$this->set_on( 'pronouns', false );

		$this->assertNotContains( 'pronouns', self::keys_in( (array) ( $this->service->get_profile( $user, $viewer )['groups'] ?? array() ) ) );
	}

	/**
	 * Completion never counts a field the member cannot fill.
	 */
	public function test_completion_skips_off_required_field(): void {
		$user = self::factory()->user->create();
		$this->service->update_field( $this->field_id( 'pronouns' ), array( 'is_required' => 1 ) );
		$before = (int) $this->service->get_completion_score( $user )['required_total'];

		$this->set_on( 'pronouns', false );

		$this->assertSame( $before - 1, (int) $this->service->get_completion_score( $user )['required_total'] );
	}
}
