<?php
/**
 * One slug rule for Pages & URLs: the save and the live probe agree.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\NavManager;
use BuddyNext\Core\Installer;

/**
 * Card 10580057308 (Zoho #43163): assigning an owner's own page to a hub retired the
 * old page as a draft that KEPT the hub slug. WordPress then gave the new page "-2",
 * and every later save found the draft through get_page_by_path() and aborted with a
 * notice that named nothing.
 *
 * A draft cannot serve an address (WordPress treats a draft's slug as provisional),
 * so it is not a conflict and is moved off the slug. A private, scheduled or pending
 * page is the owner's and IS a conflict: it is named, never renamed.
 *
 * @covers \BuddyNext\Admin\NavManager
 */
class HubSlugConflictTest extends \WP_UnitTestCase {

	private NavManager $nav;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->nav = new NavManager();
	}

	/**
	 * @param string $method Private method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		$m = new \ReflectionMethod( NavManager::class, $method );
		return $m->invoke( $this->nav, ...$args );
	}

	/**
	 * @param string $slug   Page slug.
	 * @param string $status Post status.
	 * @return int
	 */
	private function make_page( string $slug, string $status = 'publish' ): int {
		$args = array(
			'post_type'   => 'page',
			'post_name'   => $slug,
			'post_title'  => ucfirst( $slug ),
			'post_status' => $status,
		);
		if ( 'future' === $status ) {
			$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		}
		if ( 'pending' === $status ) {
			// WordPress clears the slug of a page CREATED as pending; the case that
			// holds one is a published page sent back for review.
			$args['post_status'] = 'publish';
		}
		$id = (int) self::factory()->post->create( $args );
		if ( 'pending' === $status ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'pending' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		return $id;
	}

	public function test_swapping_a_hub_page_gives_the_new_page_the_hub_slug(): void {
		$old = $this->make_page( 'crew-feed' );
		$new = $this->make_page( 'my-own-feed' );

		$this->call( 'reconcile_backing_page', $new, $old, 'crew-feed' );
		clean_post_cache( $new );
		clean_post_cache( $old );

		$this->assertSame( 'crew-feed', get_post( $new )->post_name, 'The new page must take the hub slug, not "crew-feed-2".' );
		$this->assertSame( 'draft', get_post( $old )->post_status );
		$this->assertNotSame( 'crew-feed', get_post( $old )->post_name, 'The retired page must give the slug up.' );
	}

	public function test_a_retired_page_that_never_held_the_slug_keeps_its_name(): void {
		$old = $this->make_page( 'about-us' );
		$new = $this->make_page( 'our-feed' );

		$this->call( 'reconcile_backing_page', $new, $old, 'crew-feed' );
		clean_post_cache( $old );

		$this->assertSame( 'about-us', get_post( $old )->post_name );
		$this->assertSame( 'draft', get_post( $old )->post_status );
	}

	public function test_a_save_after_the_swap_finds_no_conflict(): void {
		$old = $this->make_page( 'crew-feed' );
		$new = $this->make_page( 'my-own-feed' );
		$this->call( 'reconcile_backing_page', $new, $old, 'crew-feed' );

		$this->assertNull( $this->call( 'slug_conflict', 'crew-feed', 'feed', $new, $new, array() ) );
	}

	public function test_a_legacy_retired_draft_on_the_slug_is_released(): void {
		// The state 1.3.0/1.3.1 left behind: a retired draft still holding the slug.
		$legacy = $this->make_page( 'crew-people', 'draft' );
		$new    = $this->make_page( 'our-members' );

		$this->assertNull( $this->call( 'slug_conflict', 'crew-people', 'people', 0, $new, array() ), 'A draft cannot serve the address, so it is not a conflict.' );

		$this->call( 'reconcile_backing_page', $new, 0, 'crew-people' );
		clean_post_cache( $new );
		clean_post_cache( $legacy );

		$this->assertSame( 'crew-people', get_post( $new )->post_name );
		$this->assertNotSame( 'crew-people', get_post( $legacy )->post_name );
		$this->assertSame( 'draft', get_post( $legacy )->post_status, 'Released, not published or deleted.' );
	}

	/**
	 * @dataProvider owner_held_statuses
	 *
	 * @param string $status A status whose page belongs to the owner's live or planned site.
	 */
	public function test_a_private_scheduled_or_pending_page_is_a_named_conflict_and_never_renamed( string $status ): void {
		$held = $this->make_page( 'crew-spaces', $status );

		$conflict = $this->call( 'slug_conflict', 'crew-spaces', 'spaces', 0, 0, array() );

		$this->assertIsArray( $conflict );
		$this->assertSame( 'page', $conflict['kind'] );
		$this->assertSame( $held, $conflict['post_id'] );

		$this->call( 'release_slug', 'crew-spaces', 0 );
		clean_post_cache( $held );
		$this->assertSame( 'crew-spaces', get_post( $held )->post_name, 'Only drafts are released.' );
		$this->assertSame( $status, get_post( $held )->post_status );
	}

	/** @return array<string, array{0:string}> */
	public function owner_held_statuses(): array {
		return array(
			'private' => array( 'private' ),
			'future'  => array( 'future' ),
			'pending' => array( 'pending' ),
		);
	}

	public function test_a_published_page_is_a_conflict_unless_it_is_the_hubs_or_the_one_chosen(): void {
		$page = $this->make_page( 'crew-msgs' );

		$this->assertSame( 'page', $this->call( 'slug_conflict', 'crew-msgs', 'messages', 0, 0, array() )['kind'] );
		$this->assertNull( $this->call( 'slug_conflict', 'crew-msgs', 'messages', $page, 0, array() ), 'Already the hub page.' );
		$this->assertNull( $this->call( 'slug_conflict', 'crew-msgs', 'messages', 0, $page, array() ), 'Chosen as the hub page in this save.' );
	}

	public function test_another_hub_and_reserved_words_are_conflicts(): void {
		$this->assertSame( 'reserved', $this->call( 'slug_conflict', 'wp-admin', 'feed', 0, 0, array() )['kind'] );

		$hub = $this->call( 'slug_conflict', 'crew-x', 'feed', 0, 0, array( 'people' => 'crew-x' ) );
		$this->assertSame( 'hub', $hub['kind'] );
		$this->assertSame( 'people', $hub['hub'] );
	}

	public function test_the_probe_and_the_save_agree(): void {
		$this->make_page( 'crew-draft', 'draft' );
		$this->make_page( 'crew-future', 'future' );

		$this->assertSame( 'free', $this->nav->check_slug_status( 'crew-draft', 'feed' ), 'Save accepts a draft holder, so the probe says free.' );
		$this->assertSame( 'warn', $this->nav->check_slug_status( 'crew-future', 'feed' ), 'Save refuses a scheduled page, so the probe warns.' );
	}

	public function test_the_notice_names_only_a_page_or_post_the_admin_may_read(): void {
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page  = $this->make_page( 'crew-named' );
		$other = (int) self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_title'  => 'Secret pattern',
				'post_status' => 'publish',
			)
		);

		$_GET = array(
			'bn_conflict_hub'  => 'feed',
			'bn_conflict_kind' => 'page',
			'bn_conflict_slug' => 'crew-named',
			'bn_conflict_page' => (string) $page,
		);
		$this->assertStringContainsString( 'Crew-named', $this->call( 'conflict_message' ) );

		$_GET['bn_conflict_page'] = (string) $other;
		$this->assertStringNotContainsString( 'Secret pattern', $this->call( 'conflict_message' ), 'A crafted id never prints another post type\'s title.' );
		$_GET = array();
	}

	public function test_the_probe_reads_every_registered_hub_not_a_fixed_list(): void {
		// The old probe checked six hard-coded hubs; any other hub's slug read as free.
		$catalogue = ( new \ReflectionMethod( NavManager::class, 'page_hub_catalogue' ) )->invoke( $this->nav );
		$hubs      = array_filter(
			$catalogue,
			static function ( $cfg ): bool {
				return '' !== $cfg['slug_opt'];
			}
		);
		$other     = array_key_last( $hubs );
		update_option( $hubs[ $other ]['slug_opt'], 'crew-addon' );

		$this->assertSame( 'block', $this->nav->check_slug_status( 'crew-addon', array_key_first( $hubs ) ) );
	}
}
