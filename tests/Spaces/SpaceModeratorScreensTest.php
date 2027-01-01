<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * What a space moderator sees on the screens they run a space from.
 *
 * @package BuddyNext\Tests\Spaces
 * @since 1.3.6
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;
use WP_UnitTestCase;

/**
 * Reports say what was reported, waiting requests are one tap away, and an archived space offers
 * nothing the reader cannot do.
 *
 * @coversNothing
 */
class SpaceModeratorScreensTest extends WP_UnitTestCase {

	private int $owner;
	private int $moderator;
	private int $member;
	private int $space_id;

	/**
	 * A private space with an owner, a moderator, a member, and one person waiting.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner     = self::factory()->user->create();
		$this->moderator = self::factory()->user->create();
		$this->member    = self::factory()->user->create();
		$this->space_id  = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Run By Two',
				'slug' => 'run-by-two',
				'type' => 'private',
			)
		);
		$this->join( $this->moderator, 'moderator', 'active' );
		$this->join( $this->member, 'member', 'active' );
		$this->join( self::factory()->user->create(), 'member', 'pending' );
	}

	/**
	 * Clear the request between tests.
	 */
	public function tear_down(): void {
		unset( $_GET['bn_mtab'] );
		parent::tear_down();
	}

	/**
	 * Put a user in the roster.
	 *
	 * @param int    $user_id User.
	 * @param string $role    Space role.
	 * @param string $status  Roster status.
	 */
	private function join( int $user_id, string $role, string $status ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $this->space_id,
				'user_id'   => $user_id,
				'role'      => $role,
				'status'    => $status,
				'joined_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Render a template as a user.
	 *
	 * @param int                  $user_id  Viewer.
	 * @param string               $template Template path.
	 * @param array<string, mixed> $args     Template context.
	 */
	private function render( int $user_id, string $template, array $args ): string {
		wp_set_current_user( $user_id );
		ob_start();
		buddynext_get_template( $template, $args );
		return (string) ob_get_clean();
	}

	/**
	 * The report row quotes the post and links to it.
	 */
	public function test_a_reported_post_shows_its_words_and_a_link(): void {
		$post_id = ( new PostService() )->create(
			$this->owner,
			array(
				'type'     => 'text',
				'content'  => 'Cheap watches for everyone here',
				'space_id' => $this->space_id,
			)
		);
		$this->assertIsInt( $post_id );
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_reports',
			array(
				'reporter_id' => $this->member,
				'object_type' => 'post',
				'object_id'   => $post_id,
				'reason'      => 'spam',
				'status'      => 'pending',
				'space_id'    => $this->space_id,
			)
		);
		$_GET['bn_mtab'] = 'reports';
		$html            = $this->render( $this->moderator, 'spaces/moderation.php', array( 'space_id' => $this->space_id ) );

		preg_match( '#<blockquote class="bn-space-mod__report-quote">(.*?)</blockquote>#s', $html, $quote );
		$this->assertStringContainsString( 'Cheap watches for everyone here', $quote[1] ?? '' );
		$this->assertStringContainsString( '<a href=', $quote[1] ?? '' );
	}

	/**
	 * Whoever answers join requests is led to them from Members; a member is not.
	 */
	public function test_members_screen_leads_to_the_waiting_requests(): void {
		$args = array( 'space_id' => $this->space_id );

		$this->assertStringContainsString( '1 join request', $this->render( $this->moderator, 'parts/space-members-body.php', $args + array( 'viewer_id' => $this->moderator ) ) );
		$this->assertStringNotContainsString( 'join request', $this->render( $this->member, 'parts/space-members-body.php', $args + array( 'viewer_id' => $this->member ) ) );
	}

	/**
	 * Restoring an archived space is the owner's, so only the owner is offered it.
	 */
	public function test_only_the_owner_is_offered_restore(): void {
		$spaces = new SpaceService();
		$this->assertTrue( $spaces->archive( $this->space_id, $this->owner ) );

		foreach ( array( $this->owner, $this->moderator ) as $viewer ) {
			$html = $this->render(
				$viewer,
				'parts/space-feed-panel.php',
				array(
					'space'       => (object) $spaces->get( $this->space_id ),
					'space_id'    => $this->space_id,
					'viewer_id'   => $viewer,
					'is_archived' => true,
				)
			);
			$this->assertStringContainsString( 'This space is archived.', $html );
			$this->assertSame( $viewer === $this->owner, str_contains( $html, 'Restore this space' ) );
		}
	}
}
