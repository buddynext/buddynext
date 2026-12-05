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

	private function gate_html( array $args ): string {
		ob_start();
		buddynext_get_template( 'partials/space-content-gate.php', $args );
		return (string) ob_get_clean();
	}

	public function test_a_plan_gated_open_space_shows_one_card_and_no_private_wording_to_a_guest(): void {
		add_filter( 'buddynext_space_gate_plan_name', static fn() => 'Studio Plan' );
		wp_set_current_user( 0 );
		$space = array( 'id' => 42, 'type' => 'open' );

		// On the Space page the paywall is the one card; the gate prints nothing of its own.
		$page = $this->gate_html( array( 'space_id' => 42, 'gate_space' => $space, 'gate_paywalled' => true ) );
		$this->assertStringNotContainsString( 'bn-sh-gate', $page );
		$this->assertStringNotContainsString( 'private space', $page );

		// Without the paywall (the public feed entry) the one card names the plan, not "private".
		$feed = $this->gate_html( array( 'space_id' => 42, 'gate_space' => $space ) );
		$this->assertSame( 1, substr_count( $feed, 'class="bn-card bn-sh-gate"' ) );
		$this->assertStringContainsString( 'Studio Plan', $feed );
		$this->assertStringNotContainsString( 'private space', $feed );
	}

	public function test_the_about_page_of_a_gated_open_space_has_the_partner_extras_once_and_no_gate_card(): void {
		$owner    = self::factory()->user->create();
		$space_id = (int) buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Gated About', 'slug' => 'gated-about-' . wp_generate_password( 6, false, false ), 'type' => 'open' ) );
		add_filter( 'buddynext_can_view_space_content', '__return_false' );
		add_filter( 'buddynext_space_gate_plan_name', static fn() => 'Studio Plan' );
		$fired = 0;
		add_action( 'buddynext_space_content_gate_after', static function () use ( &$fired ): void { ++$fired; } );
		wp_set_current_user( 0 );

		foreach ( array( 'about', 'feed' ) as $tab ) {
			$fired = 0;
			set_query_var( 'bn_space_action', $tab );
			ob_start();
			buddynext_get_template( 'spaces/home.php', array( 'space_id' => $space_id ) );
			$html = (string) ob_get_clean();

			$this->assertSame( 1, $fired, "The partner extras fire once on the $tab tab." );
			$this->assertStringNotContainsString( 'private space', $html );
			// The paywall is Pro's card; Free prints no gate card of its own for an open plan-gated Space.
			$this->assertSame( 0, substr_count( $html, 'class="bn-card bn-sh-gate"' ) );
		}
	}

	public function test_a_private_space_keeps_its_private_copy_even_when_a_plan_is_named(): void {
		add_filter( 'buddynext_space_gate_plan_name', static fn() => 'Studio Plan' );
		wp_set_current_user( 0 );

		$html = $this->gate_html( array( 'space_id' => 7, 'gate_space' => array( 'id' => 7, 'type' => 'private' ), 'gate_paywalled' => true ) );

		$this->assertSame( 1, substr_count( $html, 'class="bn-card bn-sh-gate"' ) );
		$this->assertStringContainsString( 'This is a private space', $html );
		$this->assertStringNotContainsString( 'Studio Plan', $html );
	}

	public function test_an_open_space_with_no_plan_gate_keeps_the_generic_copy(): void {
		wp_set_current_user( 0 );
		$html = $this->gate_html( array( 'space_id' => 7, 'gate_space' => array( 'id' => 7, 'type' => 'open' ), 'gate_paywalled' => true ) );

		$this->assertStringContainsString( 'This is a private space', $html );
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
