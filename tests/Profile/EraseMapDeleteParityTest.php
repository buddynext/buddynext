<?php
/**
 * Both ways a member leaves (account delete, erasure request) empty every erase-map table.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Profile\MemberCleanupService;

/**
 * Class check, not an instance check: a row is planted in EVERY table the erase map
 * names (Free's, plus whatever an add-on registers through `buddynext_member_erase_map`),
 * then the member goes through one exit path, and residue() must read zero everywhere.
 *
 * The apps now delete an account through WordPress's erasure request, which keeps the
 * user row; the web and wp-admin delete it. Both must leave nothing behind, so a table
 * one path cleans and the other forgets fails here by name.
 *
 * @covers \BuddyNext\Profile\MemberCleanupService
 */
class EraseMapDeleteParityTest extends \WP_UnitTestCase {

	/**
	 * Account delete (wp-admin, WP-CLI, self-delete) leaves no row in any erase-map table.
	 *
	 * @return void
	 */
	public function test_deleting_the_account_empties_every_erase_map_table(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$user_id = (int) self::factory()->user->create();
		$this->plant_everywhere( $user_id );

		wp_delete_user( $user_id );

		$this->assertSame( array(), $this->leftovers( $user_id ) );
	}

	/**
	 * The erasure request (what the apps send) leaves no row in any erase-map table.
	 *
	 * @return void
	 */
	public function test_the_erasure_request_empties_every_erase_map_table(): void {
		$user_id = (int) self::factory()->user->create();
		$email   = get_userdata( $user_id )->user_email;
		$this->plant_everywhere( $user_id );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertArrayHasKey( 'buddynext', $erasers, 'BuddyNext registers a personal-data eraser.' );
		$page = 1;
		do {
			$result = call_user_func( $erasers['buddynext']['callback'], $email, $page++ );
		} while ( empty( $result['done'] ) && $page < 100 );

		$this->assertTrue( (bool) $result['done'], 'The eraser finishes.' );
		$this->assertSame( array(), $this->leftovers( $user_id ) );
	}

	/**
	 * Tables still holding the member's rows, by name.
	 *
	 * @param int $user_id Member.
	 * @return array<string,int>
	 */
	private function leftovers( int $user_id ): array {
		return array_filter( ( new MemberCleanupService() )->residue( $user_id ) );
	}

	/**
	 * Plant one row naming the member in every erase-map table, and prove residue() sees each.
	 *
	 * The keyed column is the first one the table's predicate names; every other required
	 * column gets a throwaway value of its type, so a table added to the map tomorrow is
	 * covered without editing this test.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private function plant_everywhere( int $user_id ): void {
		global $wpdb;

		foreach ( MemberCleanupService::erase_map() as $table => $spec ) {
			$this->assertSame( 1, preg_match( '/^\W*(\w+)\s*=\s*%d/', (string) $spec['where'], $m ), "{$table}: predicate names a column." );
			$key  = $m[1];
			$full = $wpdb->prefix . $table;
			$row  = array( $key => $user_id );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test fixture; table from the registry.
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$full}", ARRAY_A ) as $col ) {
				$name = (string) $col['Field'];
				if ( isset( $row[ $name ] ) || 'NO' !== $col['Null'] || null !== $col['Default'] || str_contains( (string) $col['Extra'], 'auto_increment' ) ) {
					continue;
				}
				$row[ $name ] = $this->dummy( (string) $col['Type'] );
			}

			$this->assertNotFalse( $wpdb->insert( $full, $row ), "{$table}: fixture row inserts ({$wpdb->last_error})." );
		}

		// The planted rows are visible, so a zero afterwards means erased, not unseen.
		$counts = ( new MemberCleanupService() )->residue( $user_id );
		unset( $counts['usermeta(bn_*)'] ); // Not a table; a new member may or may not have bn_* meta yet.
		$this->assertSame( array(), array_keys( array_filter( $counts, static fn( int $n ): bool => 0 === $n ) ), 'Every erase-map table holds the planted row.' );
	}

	/**
	 * A throwaway value for a required column of this SQL type.
	 *
	 * @param string $type Column type from SHOW COLUMNS.
	 * @return string|int
	 */
	private function dummy( string $type ) {
		if ( preg_match( "/^enum\('([^']*)'/", $type, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/int|decimal|float|double/', $type ) ) {
			return wp_rand( 100000, 999999999 );
		}
		if ( preg_match( '/date|time/', $type ) ) {
			return gmdate( 'Y-m-d H:i:s' );
		}
		return 'fx' . wp_generate_password( 12, false );
	}
}
