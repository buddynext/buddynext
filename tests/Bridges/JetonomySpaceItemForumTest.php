<?php
/**
 * The single-space REST item says whether a forum exists and who may start one, without making one.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceService;

/**
 * JetonomyBridge::add_forum_to_space_item().
 *
 * @covers \BuddyNext\Bridges\JetonomyBridge
 */
class JetonomySpaceItemForumTest extends \WP_UnitTestCase {

	private int $owner;
	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner    = self::factory()->user->create();
		$this->space_id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Forum facts',
				'slug' => 'forum-facts-' . wp_rand( 1000, 9999 ),
				'type' => 'open',
			)
		);
	}

	/**
	 * A linked forum is reported by id; a space with none reads 0 and gains nothing by being viewed.
	 */
	public function test_the_item_reports_the_forum_and_never_creates_one(): void {
		$bridge = new JetonomyBridge();

		update_space_meta( $this->space_id, 'discussion_enabled', '1' );
		$item = $bridge->add_forum_to_space_item( array( 'id' => $this->space_id ), $this->owner );
		$this->assertSame( 0, $item['forum_id'] );
		$this->assertSame( 0, (int) get_space_meta( $this->space_id, 'jetonomy_forum_id', true ), 'Viewing made no forum.' );

		update_space_meta( $this->space_id, 'jetonomy_forum_id', 77 );
		$this->assertSame( 77, $bridge->add_forum_to_space_item( array( 'id' => $this->space_id ), $this->owner )['forum_id'] );
	}

	/**
	 * can_provision follows the create rule: Discussions on, the space's own switch, a moderator.
	 */
	public function test_can_provision_follows_the_owner_switch_and_the_role(): void {
		$bridge = new JetonomyBridge();
		$facts  = fn( int $viewer ): bool => $bridge->add_forum_to_space_item( array( 'id' => $this->space_id ), $viewer )['can_provision'];
		update_space_meta( $this->space_id, 'discussion_enabled', '1' );

		$this->assertFalse( $facts( self::factory()->user->create() ), 'A plain member may not start one.' );
		$this->assertSame( JetonomyBridge::usable(), $facts( $this->owner ), 'The space owner may, while Jetonomy is usable.' );

		update_option( 'buddynext_integration_jetonomy_nav', '0' );
		$this->assertFalse( $facts( $this->owner ), 'Owner switched Discussions off.' );
		delete_option( 'buddynext_integration_jetonomy_nav' );

		update_space_meta( $this->space_id, 'discussion_enabled', '0' );
		$this->assertFalse( $facts( $this->owner ), 'The space has Discussion off.' );
	}

	/**
	 * The owner's Jetonomy switch off: no forum id leaks, even for a space with a linked forum.
	 * Old code sent forum_id 77 here.
	 */
	public function test_forum_id_is_null_while_the_owner_switched_jetonomy_off(): void {
		$bridge = new JetonomyBridge();
		update_space_meta( $this->space_id, 'discussion_enabled', '1' );
		update_space_meta( $this->space_id, 'jetonomy_forum_id', 77 );

		update_option( 'buddynext_integration_jetonomy_nav', '0' );
		$item = $bridge->add_forum_to_space_item( array( 'id' => $this->space_id ), $this->owner );
		wp_set_current_user( $this->owner );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $this->space_id . '/forum' );
		$request->set_param( 'id', $this->space_id );
		$posted = $bridge->rest_provision_forum( $request )->get_data();
		delete_option( 'buddynext_integration_jetonomy_nav' );

		$this->assertNull( $item['forum_id'] );
		$this->assertFalse( $item['can_provision'] );
		$this->assertSame( 0, $posted['forum_id'], 'POST /spaces/{id}/forum gives the zero-state too.' );
		$this->assertFalse( $posted['can_provision'] );
	}
}
