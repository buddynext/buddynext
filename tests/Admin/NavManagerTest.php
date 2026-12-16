<?php
/**
 * Tests for the BuddyNext admin navigation manager.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\NavManager;

/**
 * Verifies hook-based tab management via the buddynext_nav_tabs filter.
 *
 * @covers \BuddyNext\Admin\NavManager
 */
class NavManagerTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var NavManager
	 */
	private NavManager $nav;

	/**
	 * Create a fresh instance before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->nav = new NavManager();
	}

	/**
	 * Hiding an account item must NOT remove it from the admin editor — the owner
	 * has to be able to toggle it back on. The frontend header still drops it.
	 * Card 10286076480: hiding an item deleted it from the editor forever.
	 *
	 * @return void
	 */
	public function test_hidden_account_item_stays_toggleable_in_the_editor(): void {
		( new \BuddyNext\Nav\NavOverrides() )->register(); // Hooks apply_user_links.
		update_option( 'buddynext_nav_overrides_account', array( 'edit-profile' => array( 'hidden' => true ) ) );

		$tabs = $this->nav->get_tabs_for_scope( 'account' );
		$edit = array_values( array_filter( $tabs, static fn( array $t ): bool => 'edit-profile' === ( $t['slug'] ?? '' ) ) );

		$this->assertNotEmpty( $edit, 'A hidden account item must still appear in the admin editor.' );
		$this->assertTrue( (bool) ( $edit[0]['hidden'] ?? false ), 'It must be marked hidden so the toggle reads OFF.' );

		// The frontend header (catalogue with no argument) still drops the hidden item.
		$front = \BuddyNext\Nav\UserLinks::catalogue();
		$present = (bool) array_filter( $front, static fn( array $i ): bool => '#bn-edit-profile' === ( $i['token'] ?? '' ) );
		$this->assertFalse( $present, 'The frontend header must still drop a hidden item.' );

		delete_option( 'buddynext_nav_overrides_account' );
	}

	/**
	 * The visibility switch has one fixed name, "Show <tab> tab", whatever its
	 * state: checked means shown. A name chosen from the state ("Hide tab" on a
	 * checked switch) told screen readers the opposite and went stale on toggle.
	 *
	 * @return void
	 */
	public function test_visibility_switch_name_does_not_depend_on_its_state(): void {
		$render = new \ReflectionMethod( NavManager::class, 'render_nav_row' );

		foreach ( array( false, true ) as $hidden ) {
			ob_start();
			$render->invoke( $this->nav, 'profile', array( 'slug' => 'posts', 'label' => 'Posts', 'hidden' => $hidden ) );
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'Show Posts tab', $html, 'The switch is named for what checked means.' );
			$this->assertStringNotContainsString( 'Hide tab', $html, 'No action label that reverses the checked state.' );
			$this->assertMatchesRegularExpression( '/<input type="checkbox"\s+class="bn-toggle-input[^"]*"\s+role="switch"/', $html, 'The focusable input is the switch, so it is announced on or off.' );
			$this->assertSame( $hidden ? 0 : 1, preg_match( '/name="bn_nav_visible\[profile\]\[posts\]"\s+value="1"\s+checked/', $html ), 'Checked means the tab is shown.' );
		}
	}

	/**
	 * Register() adds the admin_menu hook.
	 */
	public function test_register_adds_admin_menu_hook(): void {
		$this->nav->register();
		// The nav editor is now an AdminHub tab (settings:navigation), not a direct
		// admin_menu/add_submenu hook.
		$this->assertArrayHasKey( 'navigation', \BuddyNext\Admin\AdminHub::get_tabs( 'settings' ) );
	}

	/**
	 * Get_tabs() returns a non-empty array.
	 */
	public function test_get_tabs_returns_array(): void {
		$tabs = $this->nav->get_tabs();
		$this->assertIsArray( $tabs );
		$this->assertNotEmpty( $tabs );
	}

	/**
	 * Get_tabs() includes a 'slug' key in every entry.
	 */
	public function test_get_tabs_entries_have_slug(): void {
		foreach ( $this->nav->get_tabs() as $tab ) {
			$this->assertArrayHasKey( 'slug', $tab );
		}
	}

	/**
	 * Get_tabs() includes a 'label' key in every entry.
	 */
	public function test_get_tabs_entries_have_label(): void {
		foreach ( $this->nav->get_tabs() as $tab ) {
			$this->assertArrayHasKey( 'label', $tab );
		}
	}

	/**
	 * Buddynext_nav_tabs filter can add a custom tab.
	 */
	public function test_filter_can_add_tab(): void {
		add_filter(
			'buddynext_nav_tabs',
			function ( array $tabs ): array {
				$tabs[] = array(
					'slug'  => 'test-tab',
					'label' => 'Test Tab',
					'order' => 99,
				);
				return $tabs;
			}
		);

		$slugs = array_column( $this->nav->get_tabs(), 'slug' );
		$this->assertContains( 'test-tab', $slugs );

		remove_all_filters( 'buddynext_nav_tabs' );
	}

	/**
	 * Buddynext_nav_tabs filter can remove a tab by slug.
	 */
	public function test_filter_can_remove_tab(): void {
		$tabs = $this->nav->get_tabs();
		if ( empty( $tabs ) ) {
			$this->markTestSkipped( 'No default tabs to remove.' );
		}
		$first_slug = $tabs[0]['slug'];

		add_filter(
			'buddynext_nav_tabs',
			function ( array $tabs ) use ( $first_slug ): array {
				return array_values(
					array_filter(
						$tabs,
						fn( $t ) => $t['slug'] !== $first_slug
					)
				);
			}
		);

		$slugs = array_column( $this->nav->get_tabs(), 'slug' );
		$this->assertNotContains( $first_slug, $slugs );

		remove_all_filters( 'buddynext_nav_tabs' );
	}

	/**
	 * Get_tabs() returns tabs sorted by 'order' key ascending.
	 */
	public function test_get_tabs_are_sorted_by_order(): void {
		add_filter(
			'buddynext_nav_tabs',
			function (): array {
				return array(
					array(
						'slug'  => 'z-tab',
						'label' => 'Z',
						'order' => 50,
					),
					array(
						'slug'  => 'a-tab',
						'label' => 'A',
						'order' => 10,
					),
					array(
						'slug'  => 'm-tab',
						'label' => 'M',
						'order' => 30,
					),
				);
			}
		);

		$slugs = array_column( $this->nav->get_tabs(), 'slug' );
		$this->assertEquals( array( 'a-tab', 'm-tab', 'z-tab' ), $slugs );

		remove_all_filters( 'buddynext_nav_tabs' );
	}

	/**
	 * Get_active_tab() returns the first tab slug when none is requested.
	 */
	public function test_get_active_tab_returns_first_when_no_request(): void {
		$tabs   = $this->nav->get_tabs();
		$active = $this->nav->get_active_tab();
		$this->assertEquals( $tabs[0]['slug'], $active );
	}

	// ── Slug conflict detection ───────────────────────────────────────────────

	/**
	 * Check_slug_status() returns 'free' for an unclaimed slug.
	 */
	public function test_check_slug_returns_free_for_unused_slug(): void {
		$nav    = new \BuddyNext\Admin\NavManager();
		$result = $nav->check_slug_status( 'my-community', 'feed' );
		$this->assertSame( 'free', $result );
	}

	/**
	 * Check_slug_status() returns 'block' for a reserved WordPress keyword.
	 */
	public function test_check_slug_returns_block_for_reserved_word(): void {
		$nav    = new \BuddyNext\Admin\NavManager();
		$result = $nav->check_slug_status( 'wp-admin', 'feed' );
		$this->assertSame( 'block', $result );
	}

	/**
	 * Check_slug_status() returns 'block' when another BN hub owns the slug.
	 */
	public function test_check_slug_returns_block_for_another_bn_hub_slug(): void {
		update_option( 'buddynext_slug_spaces', 'spaces' );
		$nav    = new \BuddyNext\Admin\NavManager();
		$result = $nav->check_slug_status( 'spaces', 'feed' );
		$this->assertSame( 'block', $result );
		delete_option( 'buddynext_slug_spaces' );
	}

	/**
	 * Check_slug_status() returns 'warn' when an existing WP page uses the slug.
	 */
	public function test_check_slug_returns_warn_for_existing_wp_page(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about-us',
				'post_status' => 'publish',
			)
		);
		$nav     = new \BuddyNext\Admin\NavManager();
		$result  = $nav->check_slug_status( 'about-us', 'feed' );
		$this->assertSame( 'warn', $result );
		wp_delete_post( $page_id, true );
	}

	/**
	 * The Explore rail item must be a configurable main-scope tab, not hardcoded
	 * outside NavManager's catalogue - otherwise Settings > Navigation has no row
	 * for it and an admin can never hide/relabel/reorder/cap-gate it, even though
	 * it always renders in the left rail (ShellNavService::base_items()).
	 * Card 10351394819.
	 *
	 * @return void
	 */
	public function test_get_tabs_includes_a_configurable_explore_entry(): void {
		$slugs = array_column( $this->nav->get_tabs(), 'slug' );
		$this->assertContains( 'explore', $slugs, 'Explore must appear in Settings > Navigation like every other core rail item' );
	}

	/**
	 * Every default nav row must draw an icon. The admin rows used to read only
	 * assets/svg/admin/, so defaults such as tab-globe (Explore) and tab-bookmark
	 * rendered blank. Card 10351394819.
	 *
	 * @return void
	 */
	public function test_every_default_row_icon_resolves(): void {
		foreach ( array( 'main', 'profile', 'space', 'mobile', 'account' ) as $scope ) {
			foreach ( $this->nav->get_tabs_for_scope( $scope ) as $tab ) {
				$icon = (string) ( $tab['icon'] ?? '' );
				$this->assertNotSame( '', \BuddyNext\Core\IconService::render( $icon ), "{$scope}:{$tab['slug']} icon '{$icon}' renders nothing" );
			}
		}
	}
	/**
	 * A tab registered on the Nav API is listed in the editor, so the owner can
	 * hide, rename and reorder it, and a sub-tab lists right under its parent.
	 * GitHub #220: Portfolio (and About, Network, Discussions, space Files …)
	 * rendered on the front end but had no row in Settings → Navigation.
	 *
	 * @return void
	 */
	public function test_registered_tabs_are_listed_in_the_editor(): void {
		$registry = \BuddyNext\Nav\NavRegistry::instance();
		$registry->reset();
		$register = static function ( \BuddyNext\Nav\NavRegistry $r ): void {
			$r->register( array( 'id' => 'qa-parent', 'surface' => 'profile', 'layer' => 'primary', 'label' => 'QA Parent', 'url' => '#', 'priority' => 5, 'condition' => '__return_false' ) );
			$r->register( array( 'id' => 'qa-child', 'surface' => 'profile', 'layer' => 'primary', 'label' => 'QA Child', 'url' => '#', 'parent' => 'qa-parent', 'priority' => 10 ) );
			$r->register( array( 'id' => 'qa-metric', 'surface' => 'profile', 'layer' => 'metric', 'label' => 'QA Metric', 'priority' => 1 ) );
			// Anchored after Posts: listed where the site shows it, not by priority.
			$r->register( array( 'id' => 'qa-anchored', 'surface' => 'profile', 'layer' => 'primary', 'label' => 'QA Anchored', 'url' => '#', 'priority' => 99, 'after' => 'posts', 'integration' => 'qa-integration' ) );
		};
		add_action( 'buddynext_register_nav', $register );

		$tabs  = $this->nav->get_tabs_for_scope( 'profile' );
		$slugs = array_column( $tabs, 'slug' );
		$row   = $tabs[ array_search( 'qa-anchored', $slugs, true ) ];

		remove_action( 'buddynext_register_nav', $register );
		$registry->reset();

		$this->assertContains( 'qa-parent', $slugs, 'A registered tab must be listed even when its condition hides it for this request.' );
		$this->assertSame( array_search( 'qa-parent', $slugs, true ) + 1, array_search( 'qa-child', $slugs, true ), 'A sub-tab lists right under its parent.' );
		$this->assertNotContains( 'qa-metric', $slugs, 'Metric items are not tabs.' );
		$this->assertSame( array_search( 'posts', $slugs, true ) + 1, array_search( 'qa-anchored', $slugs, true ), 'Listed in the order the site shows: an after-anchor beats priority.' );
		$this->assertSame( 'qa-integration', $row['integration'], 'The integration key reaches the row, so it can show when Integration Settings has it off.' );
		$this->assertFalse( $row['core'], 'A tab from another plugin is not labelled Core.' );
	}

	/**
	 * A rail item another plugin adds on buddynext_rail_items is listed in the
	 * main editor, and the owner's saved label applies to it.
	 */
	public function test_registered_rail_items_are_listed_in_the_main_editor(): void {
		$add = static function ( $items ) {
			$items[] = array( 'key' => 'qa-rail', 'label' => 'Group Events', 'url' => home_url( '/' ), 'show' => true );
			return $items;
		};
		add_filter( 'buddynext_rail_items', $add );
		update_option( 'buddynext_nav_overrides', array( 'qa-rail' => array( 'label' => 'Meetups' ) ) );

		$rows = array_column( $this->nav->get_tabs_for_scope( 'main' ), null, 'slug' );

		remove_filter( 'buddynext_rail_items', $add );
		delete_option( 'buddynext_nav_overrides' );

		$this->assertArrayHasKey( 'qa-rail', $rows, 'A rail item from another plugin is manageable.' );
		$this->assertSame( 'Meetups', $rows['qa-rail']['label'] );
		$this->assertFalse( $rows['qa-rail']['core'], 'A rail item from another plugin is not labelled Core.' );
		$this->assertSame( 1, count( array_keys( array_column( $this->nav->get_tabs_for_scope( 'main' ), 'slug' ), 'feed', true ) ), 'Core rows are not listed twice.' );
	}
}
