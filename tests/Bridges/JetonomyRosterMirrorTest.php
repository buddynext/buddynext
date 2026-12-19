<?php
/**
 * Syncing a space and its linked forum is one join, not one per plugin.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace {
	require_once __DIR__ . '/stubs/jetonomy-membership.php';
}

namespace BuddyNext\Tests\Bridges {

	use BuddyNext\Bridges\JetonomyBridge;
	use BuddyNext\Feed\IntegrationActivity;

	/**
	 * @covers \BuddyNext\Bridges\JetonomyBridge
	 */
	class JetonomyRosterMirrorTest extends \WP_UnitTestCase {

		public function test_a_space_member_put_on_the_forum_is_a_mirror_write(): void {
			if ( ! method_exists( \Jetonomy\Models\SpaceMember::class, 'reset' ) ) {
				$this->markTestSkipped( 'Drives the in-memory SpaceMember stand-in; the real Jetonomy is loaded in this run.' );
			}
			\Jetonomy\Models\SpaceMember::reset();
			$put = new \ReflectionMethod( JetonomyBridge::class, 'put_on_forum' );
			$put->invoke( new JetonomyBridge(), 7, self::factory()->user->create(), 'member' );

			$this->assertSame( array( true ), \Jetonomy\Models\SpaceMember::$mirrored );
			$this->assertFalse( IntegrationActivity::is_mirror(), 'the flag does not outlive the write' );
		}

		/**
		 * The real forum roster sees one join, made as a mirror write.
		 *
		 * @return void
		 */
		public function test_the_real_forum_roster_takes_the_member_as_a_mirror_write(): void {
			if ( method_exists( \Jetonomy\Models\SpaceMember::class, 'reset' ) ) {
				$this->markTestSkipped( 'Needs the real Jetonomy (BUDDYNEXT_TEST_PARTNERS=jetonomy).' );
			}
			$forum = \Jetonomy\Models\Space::create(
				array(
					'title' => 'Roster forum',
					'slug'  => 'roster-forum-' . wp_generate_password( 6, false ),
				),
				0
			);
			$this->assertIsInt( $forum );
			$this->assertGreaterThan( 0, $forum );
			$member  = self::factory()->user->create();
			$mirrors = array();
			add_filter(
				'jetonomy_before_join_space',
				static function ( $proceed ) use ( &$mirrors ) {
					$mirrors[] = IntegrationActivity::is_mirror();
					return $proceed;
				}
			);

			( new \ReflectionMethod( JetonomyBridge::class, 'put_on_forum' ) )->invoke( new JetonomyBridge(), $forum, $member, 'member' );

			$this->assertSame( array( true ), $mirrors, 'Jetonomy sees one join, made as a mirror' );
			$this->assertSame( 'member', \Jetonomy\Models\SpaceMember::get_role( $forum, $member ) );
			$this->assertFalse( IntegrationActivity::is_mirror(), 'the flag does not outlive the write' );
		}
	}
}
