<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * The delete-space confirmation says what happens to the space's Discussions, the way
 * JetonomyBridge::forum_fate_on_delete() will treat them (card 10611944307).
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SpaceDeleteForumNoteTest extends \WP_UnitTestCase {

	private int $space_id = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		if ( ! class_exists( 'Jetonomy\Jetonomy' ) ) {
			eval( 'namespace Jetonomy; class Jetonomy {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for the partner plugin the bridge guards on.
		}
		$this->space_id = (int) ( new \BuddyNext\Spaces\SpaceService() )->create(
			self::factory()->user->create(),
			array(
				'name' => 'Forum fate',
				'slug' => 'forum-fate-' . wp_rand( 1000, 9999 ),
				'type' => 'open',
			)
		);
	}

	private function modal(): string {
		ob_start();
		buddynext_get_template(
			'partials/space-delete-confirm-modal.php',
			array(
				'space_id'   => $this->space_id,
				'space_name' => 'Forum fate',
			)
		);
		return (string) ob_get_clean();
	}

	public function test_no_forum_says_nothing_about_discussions(): void {
		$this->assertSame( '', JetonomyBridge::space_delete_note( $this->space_id ) );
		$this->assertStringNotContainsString( 'Discussions', $this->modal() );
	}

	public function test_each_fate_has_its_own_sentence_in_the_confirmation(): void {
		update_space_meta( $this->space_id, 'jetonomy_forum_id', 41 );
		update_space_meta( $this->space_id, 'jetonomy_forum_provisioned', 41 );
		$purge = JetonomyBridge::space_delete_note( $this->space_id );
		$this->assertStringContainsString( 'deleted', $purge );
		$this->assertStringContainsString( esc_html( $purge ), $this->modal(), 'the confirmation names what happens' );

		update_space_meta( $this->space_id, 'jetonomy_forum_provisioned', 0 );
		$hide = JetonomyBridge::space_delete_note( $this->space_id );
		$this->assertStringContainsString( 'hidden', $hide );
		$this->assertStringContainsString( esc_html( $hide ), $this->modal() );

		add_filter( 'buddynext_space_forum_claimed', '__return_true' );
		$keep = JetonomyBridge::space_delete_note( $this->space_id );
		$this->assertStringContainsString( 'stay', $keep );
		$this->assertStringContainsString( esc_html( $keep ), $this->modal() );

		$this->assertCount( 3, array_unique( array( $purge, $hide, $keep ) ) );
	}

	public function test_an_integration_can_word_the_note(): void {
		add_filter(
			'buddynext_space_delete_note',
			static fn( string $note, int $space_id, string $fate ): string => 'none' === $fate ? "Its shared files are deleted too ($space_id)." : $note,
			10,
			3
		);
		$this->assertSame( "Its shared files are deleted too ({$this->space_id}).", JetonomyBridge::space_delete_note( $this->space_id ) );
		$this->assertStringContainsString( 'Its shared files are deleted too', $this->modal() );
	}
}
