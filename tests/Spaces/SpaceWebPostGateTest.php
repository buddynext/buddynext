<?php
/**
 * The web space surfaces decide "may this member post here" through the same
 * rule POST /posts applies (SpacePostGuard::can_create_post()).
 *
 * A suspended member is read-only everywhere, so a space must not offer them
 * "Start a discussion", and the feed panel must not tell them "You can still
 * react and reply" (the suspended banner explains instead).
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Tests\Support\JetonomyShadowTables;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Bridges\JetonomyBridge::render_space_discussions_panel
 */
class SpaceWebPostGateTest extends \WP_UnitTestCase {

	use JetonomyShadowTables;

	private int $space_id;

	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->create_jetonomy_shadow_tables();
		Installer::run();
		$owner          = self::factory()->user->create();
		$this->member   = self::factory()->user->create();
		$this->space_id = (int) ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Web gate',
				'slug' => 'web-gate-' . wp_rand( 1000, 99999 ),
				'type' => 'open',
			)
		);
		( new SpaceMemberService() )->join( $this->space_id, $this->member );
	}

	/** A linked (empty) forum, so the panel offers its "Start a discussion" CTA. */
	private function link_forum(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$wpdb->prefix}jt_spaces" );
		$wpdb->query( "CREATE TEMPORARY TABLE {$wpdb->prefix}jt_spaces ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, slug VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (id) )" );
		$wpdb->insert( $wpdb->prefix . 'jt_spaces', array( 'slug' => 'web-gate' ) );
		// phpcs:enable
		update_space_meta( $this->space_id, 'jetonomy_forum_id', (int) $wpdb->insert_id );
	}

	private function discussions_html( int $viewer ): string {
		wp_set_current_user( $viewer );
		wp_cache_flush();
		ob_start();
		( new JetonomyBridge() )->render_space_discussions_panel( $this->space_id, $viewer );
		return (string) ob_get_clean();
	}

	public function test_a_member_is_offered_start_a_discussion(): void {
		$this->link_forum();
		$this->assertStringContainsString( '/s/web-gate/new/', $this->discussions_html( $this->member ) );
	}

	public function test_a_suspended_member_is_not_offered_start_a_discussion(): void {
		$this->link_forum();
		buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
		$this->assertStringNotContainsString( '/new/', $this->discussions_html( $this->member ) );
	}

	public function test_the_feed_panel_shows_a_suspended_member_no_composer_and_no_false_notice(): void {
		buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
		wp_set_current_user( $this->member );
		wp_cache_flush();
		$method = new \ReflectionMethod( \BuddyNext\Nav\Providers\SpaceNav::class, 'render_feed_panel' );
		ob_start();
		$method->invoke( new \BuddyNext\Nav\Providers\SpaceNav(), $this->space_id, $this->member );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'buddynext/post-composer', $html );
		$this->assertStringNotContainsString( 'You can still react and reply', $html );
	}

	/**
	 * Drop the stand-in Jetonomy tables.
	 */
	public function tear_down(): void {
		$this->drop_jetonomy_shadow_tables();
		parent::tear_down();
	}
}
