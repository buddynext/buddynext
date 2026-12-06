<?php
/**
 * Deleting or renaming a member type with thousands of holders.
 *
 * @package BuddyNext\Tests\MemberTypes
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\MemberTypes;

use BuddyNext\Core\CacheService;
use BuddyNext\Core\CronScheduler;
use BuddyNext\Core\Installer;
use BuddyNext\MemberTypes\MemberTypeService;

/**
 * The request does one batch; the rest runs as background batches that every holder reaches.
 */
class MemberTypeLargeDeleteTest extends \WP_UnitTestCase {

	private const HOLDERS = 2000;

	private MemberTypeService $service;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new MemberTypeService( new CacheService() );
	}

	/**
	 * Seed holders the way a bulk import leaves them: one assigned_at for all.
	 *
	 * @param int    $type_id Type.
	 * @param string $slug    Its slug.
	 * @param int    $count   Holders.
	 * @return int[] User IDs.
	 */
	private function seed_holders( int $type_id, string $slug, int $count ): array {
		global $wpdb;
		$first = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->users}" ) + 1;
		$now   = gmdate( 'Y-m-d H:i:s' );
		for ( $c = 0; $c < $count; $c += 500 ) {
			$u = array();
			$m = array();
			$a = array();
			for ( $i = $c; $i < min( $count, $c + 500 ); $i++ ) {
				$id  = $first + $i;
				$u[] = $wpdb->prepare( '(%d,%s,%s,%s,%s)', $id, "mtl_$id", "mtl_$id", "mtl_$id@example.invalid", $now );
				$m[] = $wpdb->prepare( '(%d,%s,%s)', $id, 'bn_member_type', $slug );
				$a[] = $wpdb->prepare( '(%d,%d,0,%s)', $id, $type_id, $now );
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "INSERT INTO {$wpdb->users} (ID,user_login,user_nicename,user_email,user_registered) VALUES " . implode( ',', $u ) );
			$wpdb->query( "INSERT INTO {$wpdb->usermeta} (user_id,meta_key,meta_value) VALUES " . implode( ',', $m ) );
			$wpdb->query( "INSERT INTO {$wpdb->prefix}bn_member_type_assignments (user_id,type_id,assigned_by,assigned_at) VALUES " . implode( ',', $a ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		wp_cache_flush();
		return range( $first, $first + $count - 1 );
	}

	/**
	 * Run queued batches until none is pending (the runner's job).
	 *
	 * @param int    $type_id Type.
	 * @param string $slug    Slug passed to the job.
	 * @return int Runs taken.
	 */
	private function drain( int $type_id, string $slug ): int {
		$runs = 0;
		while ( CronScheduler::has_pending( MemberTypeService::HOLDERS_HOOK, array( $type_id, $slug ) ) && $runs < 50 ) {
			as_unschedule_action( MemberTypeService::HOLDERS_HOOK, array( $type_id, $slug ), CronScheduler::GROUP );
			do_action( MemberTypeService::HOLDERS_HOOK, $type_id, $slug );
			++$runs;
		}
		return $runs;
	}

	private function meta_count( string $slug ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'bn_member_type' AND meta_value = %s", $slug ) );
	}

	public function test_delete_does_one_batch_in_the_request_and_the_jobs_reach_every_holder(): void {
		global $wpdb;
		$type_id = (int) $this->service->create( array( 'slug' => 'mtl-big', 'name' => 'Big' ) );
		$users   = $this->seed_holders( $type_id, 'mtl-big', self::HOLDERS );

		$removed = array();
		$spy     = static function ( $user_id, $slug ) use ( &$removed ): void {
			$removed[] = array( (int) $user_id, (string) $slug );
		};
		add_action( 'buddynext_member_type_removed', $spy, 10, 2 );

		$before = $wpdb->num_queries;
		$this->assertTrue( $this->service->delete( $type_id ) );
		$queries = $wpdb->num_queries - $before;

		// One batch of holders in the request, not all 2,000 (two queries a holder before).
		$this->assertLessThan( 3 * MemberTypeService::HOLDERS_BATCH, $queries, 'delete() worked every holder in the request.' );
		$this->assertNull( $this->service->get_by_id( $type_id ), 'The type is gone at once.' );
		$this->assertTrue( CronScheduler::has_pending( MemberTypeService::HOLDERS_HOOK, array( $type_id, 'mtl-big' ) ), 'The rest is queued.' );
		$this->assertNull( $this->service->get_user_type( end( $users ) ), 'An unreached holder already reads as typeless.' );

		$this->drain( $type_id, 'mtl-big' );
		remove_action( 'buddynext_member_type_removed', $spy, 10 );

		$this->assertSame( 0, $this->meta_count( 'mtl-big' ), 'Every holder lost the meta.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_member_type_assignments WHERE type_id = %d", $type_id ) ) );
		$this->assertCount( self::HOLDERS, $removed, 'The removed hook fired once per holder.' );
		$this->assertCount( self::HOLDERS, array_unique( array_column( $removed, 0 ) ) );
		$this->assertSame( array( 'mtl-big' ), array_values( array_unique( array_column( $removed, 1 ) ) ) );
		$this->assertFalse( CronScheduler::has_pending( MemberTypeService::HOLDERS_HOOK, array( $type_id, 'mtl-big' ) ) );
	}

	public function test_a_batch_that_dies_is_redone_by_the_queued_continuation(): void {
		$type_id = (int) $this->service->create( array( 'slug' => 'mtl-crash', 'name' => 'Crash' ) );
		$this->seed_holders( $type_id, 'mtl-crash', 1200 );

		$this->service->delete( $type_id ); // First 500 handled.
		as_unschedule_action( MemberTypeService::HOLDERS_HOOK, array( $type_id, 'mtl-crash' ), CronScheduler::GROUP );

		$calls = 0;
		$bomb  = static function () use ( &$calls ): void {
			if ( 10 === ++$calls ) {
				throw new \RuntimeException( 'listener failed mid-batch' );
			}
		};
		add_action( 'buddynext_member_type_removed', $bomb );
		try {
			do_action( MemberTypeService::HOLDERS_HOOK, $type_id, 'mtl-crash' );
			$this->fail( 'The listener should have thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'listener failed mid-batch', $e->getMessage() );
		}
		remove_action( 'buddynext_member_type_removed', $bomb );

		$this->assertTrue( CronScheduler::has_pending( MemberTypeService::HOLDERS_HOOK, array( $type_id, 'mtl-crash' ) ), 'The continuation was queued before the batch ran.' );
		$this->drain( $type_id, 'mtl-crash' );
		$this->assertSame( 0, $this->meta_count( 'mtl-crash' ) );
	}

	public function test_rename_reaches_every_holder_even_when_all_share_one_assigned_at(): void {
		$type_id = (int) $this->service->create( array( 'slug' => 'mtl-old', 'name' => 'Old' ) );
		$users   = $this->seed_holders( $type_id, 'mtl-old', 5600 );

		$this->assertTrue( $this->service->update( $type_id, array( 'slug' => 'mtl-new', 'name' => 'New' ) ) );

		// An unreached holder already reads the renamed type, never typeless.
		$late = $this->service->get_user_type( end( $users ) );
		$this->assertIsArray( $late );
		$this->assertSame( 'mtl-new', $late['slug'] );

		$this->drain( $type_id, 'mtl-old' );
		$this->assertSame( 0, $this->meta_count( 'mtl-old' ), 'Holders left on the old slug.' );
		$this->assertSame( 5600, $this->meta_count( 'mtl-new' ) );
	}

	public function test_a_small_type_finishes_in_the_request_with_no_job(): void {
		$type_id = (int) $this->service->create( array( 'slug' => 'mtl-small', 'name' => 'Small' ) );
		$this->seed_holders( $type_id, 'mtl-small', 12 );

		$this->service->delete( $type_id );

		$this->assertSame( 0, $this->meta_count( 'mtl-small' ) );
		$this->assertFalse( CronScheduler::has_pending( MemberTypeService::HOLDERS_HOOK, array( $type_id, 'mtl-small' ) ) );
	}

	/**
	 * A holder the first batch does not reach, read through a warm per-user cache that
	 * survives the write (a persistent object cache): it must not keep the old type.
	 */
	public function test_a_cached_holder_past_the_first_batch_reads_the_change_at_once(): void {
		$type_id = (int) $this->service->create( array( 'slug' => 'mtl-cache', 'name' => 'Cached' ) );
		$users   = $this->seed_holders( $type_id, 'mtl-cache', MemberTypeService::HOLDERS_BATCH + 100 );
		$late    = end( $users ); // Holder 501+ in assignment order: left to the queued job.
		$this->assertSame( 'mtl-cache', $this->service->get_user_type( $late )['slug'] ?? '', 'warm the cache' );

		$this->service->update( $type_id, array( 'slug' => 'mtl-cache-new' ) );
		$this->assertSame( 'mtl-cache', (string) get_user_meta( $late, 'bn_member_type', true ), 'the holder is still waiting for its batch' );
		$this->assertSame( 'mtl-cache-new', $this->service->get_user_type( $late )['slug'] ?? '', 'after a rename the cached holder reads the new slug' );

		$this->service->delete( $type_id );
		$this->assertNull( $this->service->get_user_type( $late ), 'after a delete the cached holder reads as typeless' );
	}
}

