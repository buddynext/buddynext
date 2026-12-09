<?php
/**
 * Reposition and Edit cover sit on the cover a member and a Space manager look at.
 *
 * Reposition used to live only on Edit Profile and in Space settings, so people
 * looking at their own cover concluded it did not exist. The cover itself now
 * carries Reposition (while a cover is set) next to Edit cover, for exactly the
 * people the cover routes let save.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * Cover buttons on the profile hero and the Space hero.
 *
 * @coversNothing
 */
class HeroCoverButtonsTest extends \WP_UnitTestCase {

	/**
	 * Render the profile hero.
	 *
	 * @param int    $owner  Profile owner.
	 * @param int    $viewer Viewer.
	 * @param string $cover  Cover URL ('' for none).
	 * @return string
	 */
	private function profile_hero( int $owner, int $viewer, string $cover ): string {
		wp_set_current_user( $viewer );
		ob_start();
		buddynext_get_template(
			'parts/profile-hero.php',
			array(
				'profile_user_id' => $owner,
				'viewer_id'       => $viewer,
				'is_owner'        => $owner === $viewer,
				'display_name'    => 'Cover Test',
				'username'        => 'covertest',
				'cover_url'       => $cover,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * The owner gets both buttons, with the saved framing on the picture.
	 *
	 * @return void
	 */
	public function test_owner_with_a_cover_gets_reposition_and_edit_cover(): void {
		$owner = self::factory()->user->create();
		update_user_meta( $owner, 'buddynext_cover_focal', array( 'x' => 20.0, 'y' => 70.0, 'zoom' => 1.5 ) );

		$html = $this->profile_hero( $owner, $owner, 'https://example.org/cover.webp' );

		$this->assertStringContainsString( 'actions.repositionHeroCover', $html );
		$this->assertStringContainsString( 'actions.pickPhoto', $html );
		$this->assertStringContainsString( 'data-focal-x="20"', $html );
		$this->assertStringContainsString( 'data-focal-zoom="1.5"', $html );
	}

	/**
	 * With no cover there is nothing to reposition; Edit cover stays.
	 *
	 * @return void
	 */
	public function test_owner_without_a_cover_gets_edit_cover_only(): void {
		$owner = self::factory()->user->create();

		$html = $this->profile_hero( $owner, $owner, '' );

		$this->assertStringNotContainsString( 'actions.repositionHeroCover', $html );
		$this->assertStringContainsString( 'actions.pickPhoto', $html );
	}

	/**
	 * Another member sees neither button.
	 *
	 * @return void
	 */
	public function test_a_visitor_gets_no_cover_buttons(): void {
		$owner  = self::factory()->user->create();
		$viewer = self::factory()->user->create();

		$html = $this->profile_hero( $owner, $viewer, 'https://example.org/cover.webp' );

		$this->assertStringNotContainsString( 'actions.repositionHeroCover', $html );
		$this->assertStringNotContainsString( 'data-bn-photo="cover"', $html );
	}

	/**
	 * The Space hero shows the buttons to the owner and moderators only.
	 *
	 * @return void
	 */
	public function test_space_hero_shows_cover_buttons_to_its_managers_only(): void {
		Installer::run();
		$owner     = self::factory()->user->create();
		$moderator = self::factory()->user->create();
		$member    = self::factory()->user->create();
		$space_id  = ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Cover Buttons',
				'slug' => 'cover-buttons',
				'type' => 'open',
			)
		);
		$members = new SpaceMemberService();
		$members->join( $space_id, $member );
		$members->join( $space_id, $moderator );
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'bn_space_members',
			array( 'role' => 'moderator' ),
			array(
				'space_id' => $space_id,
				'user_id'  => $moderator,
			)
		);
		wp_cache_flush();

		$render = static function ( int $user_id ) use ( $space_id ): string {
			wp_set_current_user( $user_id );
			wp_cache_flush();
			ob_start();
			buddynext_get_template( 'parts/space-header.php', array( 'space_id' => $space_id ) );
			return (string) ob_get_clean();
		};

		// No cover yet: managers can add one; there is nothing to reposition.
		$owner_html = $render( $owner );
		$this->assertStringContainsString( 'actions.pickHeroCover', $owner_html );
		$this->assertStringNotContainsString( 'actions.repositionHeroCover', $owner_html );

		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'cover_image_url' => 'https://example.org/space-cover.webp' ), array( 'id' => $space_id ) );

		foreach ( array( $owner, $moderator ) as $manager ) {
			$html = $render( $manager );
			$this->assertStringContainsString( 'actions.pickHeroCover', $html );
			$this->assertStringContainsString( 'actions.repositionHeroCover', $html );
		}

		foreach ( array( $member, 0 ) as $outsider ) {
			$html = $render( $outsider );
			$this->assertStringNotContainsString( 'actions.pickHeroCover', $html );
			$this->assertStringNotContainsString( 'actions.repositionHeroCover', $html );
		}
	}
}
