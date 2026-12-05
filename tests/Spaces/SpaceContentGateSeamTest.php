<?php
/**
 * The gate card tells a partner which Space is gated, so a partner can add what a viewer outside may still see
 * (the Space's event teasers); and the Explore teaser line carries the time beside the date.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

/**
 * @coversNothing
 */
class SpaceContentGateSeamTest extends \WP_UnitTestCase {

	public function test_the_gate_card_fires_its_action_with_the_space_and_the_viewer(): void {
		$seen = array();
		add_action(
			'buddynext_space_content_gate_after',
			static function ( $space_id, $viewer ) use ( &$seen ): void {
				$seen[] = array( $space_id, $viewer );
			},
			10,
			2
		);
		$viewer = self::factory()->user->create();
		wp_set_current_user( $viewer );
		ob_start();
		buddynext_get_template( 'partials/space-content-gate.php', array( 'space_id' => 42 ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'bn-sh-gate', $html );
		$this->assertSame( array( array( 42, $viewer ) ), $seen );
	}

	public function test_an_explore_teaser_card_shows_the_time_beside_the_date_and_nothing_else_of_the_event(): void {
		$post = array(
			'id'        => 9,
			'type'      => 'event',
			'content'   => 'scheduled an event',
			'link_url'  => 'https://example.test/space/',
			'link_meta' => array(
				'teaser'     => true,
				'title'      => 'Seed swap',
				'date_label' => 'December 16, 2026',
				'time_label' => '7:00 pm',
				'month'      => 'Dec',
				'day'        => '16',
				'city'       => 'Secretville',
				'url'        => 'https://example.test/space/',
				'space'      => array( 'id' => 1, 'name' => 'Garden Club', 'url' => 'https://example.test/space/' ),
				'join'       => array( 'state' => 'none', 'url' => '' ),
			),
		);
		add_filter( 'buddynext_integration_card_types', static fn( $t ) => $t + array( 'event' => array( 'label' => 'Event', 'icon' => 'calendar' ) ) );
		ob_start();
		buddynext_get_template( 'partials/explore-card.php', array( 'card' => array( 'kind' => 'post-integration', 'post' => $post ), 'current_user_id' => 0 ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'December 16, 2026 · 7:00 pm', $html );
		$this->assertStringContainsString( 'Garden Club', $html );
		$this->assertStringNotContainsString( 'Secretville', $html );
	}
}
