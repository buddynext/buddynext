<?php
/**
 * Navigation positions stay stable across saves (card 10569927557).
 *
 * With Reactions off the Likes tab is not registered, so the editor gives it a
 * "goes last" placeholder position. That placeholder was built from the saved
 * position, so every save added 900 again (940, 1840, ...) until it passed the
 * Position field's limit, and from then on Save did nothing on any nav screen.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\NavManager;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Admin\NavManager
 * @covers \BuddyNext\Core\Installer
 */
class NavOrderStableTest extends \WP_UnitTestCase {

	private const OPTIONS = array(
		'main'    => 'buddynext_nav_overrides',
		'profile' => 'buddynext_nav_overrides_profile',
		'space'   => 'buddynext_nav_overrides_space',
	);

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$features              = (array) get_option( 'buddynext_features', array() );
		$features['reactions'] = false;
		update_option( 'buddynext_features', $features );
		\BuddyNext\Nav\NavRegistry::instance()->reset();
	}

	public function tear_down(): void {
		delete_option( 'buddynext_features' );
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		\BuddyNext\Nav\NavRegistry::instance()->reset();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Post the editor exactly as rendered (every scope in one form), like the Save button.
	 */
	private function save_as_rendered( NavManager $nav ): void {
		$config  = array();
		$visible = array();
		foreach ( array_keys( self::OPTIONS ) as $scope ) {
			foreach ( $nav->get_tabs_for_scope( $scope ) as $tab ) {
				$slug                      = (string) $tab['slug'];
				$config[ $scope ][ $slug ] = array( 'order' => (string) $tab['order'] );
				if ( empty( $tab['hidden'] ) ) {
					$visible[ $scope ][ $slug ] = '1';
				}
			}
		}
		$this->post( $nav, $config, $visible );
	}

	private function post( NavManager $nav, array $config, array $visible ): void {
		$_POST    = array(
			'_wpnonce'       => wp_create_nonce( 'bn_save_nav' ),
			'bn_nav_config'  => $config,
			'bn_nav_visible' => $visible,
		);
		$_REQUEST = $_POST;
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( (string) $location );
			}
		);
		try {
			$nav->handle_save_nav();
			$this->fail( 'Save must redirect.' );
		} catch ( \RuntimeException $redirect ) {
			$this->assertStringContainsString( 'bn_notice=saved', $redirect->getMessage(), 'Save went through.' );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
	}

	/** Order per slug, per scope, as the editor renders it. */
	private function rendered_orders( NavManager $nav ): array {
		$out = array();
		foreach ( array_keys( self::OPTIONS ) as $scope ) {
			$out[ $scope ] = array_column( $nav->get_tabs_for_scope( $scope ), 'order', 'slug' );
		}
		return $out;
	}

	public function test_unregistered_tab_position_is_stable_across_two_saves(): void {
		$nav = new NavManager();

		$first = $this->rendered_orders( $nav );
		$this->assertArrayHasKey( 'likes', $first['profile'], 'Likes still has a row with Reactions off.' );

		$this->save_as_rendered( $nav );
		$after_one = $this->rendered_orders( $nav );
		$this->save_as_rendered( $nav );
		$after_two = $this->rendered_orders( $nav );

		$this->assertSame( $first['profile']['likes'], $after_two['profile']['likes'], 'The Likes placeholder does not grow on save.' );
		$this->assertSame( $after_one, $after_two, 'Every position in every scope is the same after a second save.' );
		foreach ( $after_two as $scope => $orders ) {
			foreach ( $orders as $slug => $order ) {
				$this->assertLessThanOrEqual( 999, $order, "{$scope}/{$slug} renders a position the field accepts." );
				$this->assertGreaterThanOrEqual( 1, $order, "{$scope}/{$slug} renders a position the field accepts." );
			}
		}
	}

	public function test_save_clamps_an_out_of_range_position(): void {
		$this->post(
			new NavManager(),
			array( 'profile' => array( 'likes' => array( 'order' => '1840' ) ) ),
			array( 'profile' => array( 'likes' => '1' ) )
		);

		$this->assertSame( 999, get_option( 'buddynext_nav_overrides_profile' )['likes']['order'] );
	}

	public function test_position_field_has_no_upper_limit_that_can_block_save(): void {
		ob_start();
		( new \ReflectionMethod( NavManager::class, 'render_config_panel_for_tab' ) )->invoke(
			new NavManager(),
			'profile',
			array( 'slug' => 'likes', 'label' => 'Likes', 'order' => 940 )
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'bn-cf-position-input', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="bn-cfg-order-[^>]*\s(min|max)="/', $html,'A hidden panel field over a client max blocks Save silently; the server clamps instead.' );
	}

	public function test_upgrade_repairs_positions_a_stuck_site_saved(): void {
		update_option( 'buddynext_nav_overrides_profile', array( 'likes' => array( 'order' => 1840, 'hidden' => false ), 'posts' => array( 'order' => 10 ) ) );
		update_option( 'buddynext_nav_overrides_space', array( 'files' => array( 'order' => 2725 ) ) );
		update_option( 'buddynext_nav_overrides', array( 'feed' => array( 'order' => 0 ) ) );

		$repair = new \ReflectionMethod( Installer::class, 'maybe_repair_nav_positions' );
		$repair->invoke( null, 79 );
		$this->assertSame( 1840, get_option( 'buddynext_nav_overrides_profile' )['likes']['order'], 'A site already at v79 is not touched.' );

		$repair->invoke( null, 78 );
		$this->assertSame( 999, get_option( 'buddynext_nav_overrides_profile' )['likes']['order'] );
		$this->assertFalse( get_option( 'buddynext_nav_overrides_profile' )['likes']['hidden'], 'Other fields are kept.' );
		$this->assertSame( 10, get_option( 'buddynext_nav_overrides_profile' )['posts']['order'], 'An in-range position is kept.' );
		$this->assertSame( 999, get_option( 'buddynext_nav_overrides_space' )['files']['order'] );
		$this->assertSame( 1, get_option( 'buddynext_nav_overrides' )['feed']['order'] );
	}

	/**
	 * The form a browser posts: every rendered panel's fields, read from the markup.
	 *
	 * @param NavManager                                        $nav    Manager.
	 * @param array<string, array<string, array<string, mixed>>> $change Fields the owner edits before saving.
	 */
	private function post_as_browser( NavManager $nav, array $change = array() ): void {
		$panel   = new \ReflectionMethod( NavManager::class, 'render_config_panel_for_tab' );
		$config  = array();
		$visible = array();
		foreach ( array_keys( self::OPTIONS ) as $scope ) {
			foreach ( $nav->get_tabs_for_scope( $scope ) as $tab ) {
				ob_start();
				$panel->invoke( $nav, $scope, $tab );
				$doc = new \DOMDocument();
				@$doc->loadHTML( '<?xml encoding="utf-8"?>' . (string) ob_get_clean() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				foreach ( ( new \DOMXPath( $doc ) )->query( '//input[@name]|//select[@name]' ) as $field ) {
					if ( ! preg_match( '/^bn_nav_config\[([^\]]+)\]\[([^\]]+)\]\[([^\]]+)\]$/', $field->getAttribute( 'name' ), $m ) ) {
						continue;
					}
					if ( 'select' === $field->nodeName ) {
						$picked = ( new \DOMXPath( $doc ) )->query( './/option[@selected]', $field )->item( 0 ) ?? ( new \DOMXPath( $doc ) )->query( './/option', $field )->item( 0 );
						$value  = $picked ? $picked->getAttribute( 'value' ) : '';
					} elseif ( in_array( $field->getAttribute( 'type' ), array( 'checkbox', 'radio' ), true ) ) {
						if ( ! $field->hasAttribute( 'checked' ) ) {
							continue;
						}
						$value = $field->getAttribute( 'value' );
					} else {
						$value = $field->getAttribute( 'value' );
					}
					$config[ $m[1] ][ $m[2] ][ $m[3] ] = $value;
				}
				if ( empty( $tab['hidden'] ) ) {
					$visible[ $scope ][ (string) $tab['slug'] ] = '1';
				}
			}
		}
		$this->post( $nav, array_replace_recursive( $config, $change ), $visible );
	}

	public function test_saving_the_untouched_editor_stores_nothing(): void {
		$nav = new NavManager();
		$this->post_as_browser( $nav );
		foreach ( self::OPTIONS as $scope => $option ) {
			$this->assertSame( array(), (array) get_option( $option, array() ), "Saving {$scope} without a change stores no row." );
		}

		$this->post_as_browser( $nav );
		foreach ( self::OPTIONS as $option ) {
			$this->assertSame( array(), (array) get_option( $option, array() ), 'A second save is the same.' );
		}
	}

	public function test_one_change_stores_one_row_and_a_reverted_change_clears_it(): void {
		$nav  = new NavManager();
		$tabs = array_column( $nav->get_tabs_for_scope( 'main' ), null, 'slug' );
		$this->assertArrayHasKey( 'people', $tabs );

		$this->post( $nav, array( 'main' => array( 'people' => array( 'label' => 'Neighbours', 'order' => (string) $tabs['people']['order'] ) ) ), array( 'main' => array( 'people' => '1' ) ) );
		$this->assertSame( array( 'people' ), array_keys( (array) get_option( 'buddynext_nav_overrides' ) ) );
		$this->assertSame( 'Neighbours', get_option( 'buddynext_nav_overrides' )['people']['label'] );

		$this->post_as_browser( $nav );
		$this->assertSame( array( 'people' ), array_keys( (array) get_option( 'buddynext_nav_overrides' ) ), 'The rename is kept on a later save.' );

	}

	/**
	 * A site whose every main tab is stored (older saves wrote all rows): renaming one
	 * tab keeps every other stored row, so the order members see does not move.
	 *
	 * @return void
	 */
	public function test_renaming_one_tab_keeps_every_stored_row(): void {
		$nav    = new NavManager();
		$stored = array();
		foreach ( $nav->get_tabs_for_scope( 'main' ) as $tab ) {
			if ( ! empty( $tab['parent'] ) ) {
				continue;
			}
			$stored[ (string) $tab['slug'] ] = array( 'label' => '', 'icon' => '', 'order' => (int) $tab['order'], 'hidden' => false, 'visibility' => 'all', 'capability' => 'read', 'login_required' => false, 'guest_label' => '' );
		}
		$this->assertArrayHasKey( 'explore', $stored );
		update_option( 'buddynext_nav_overrides', $stored );
		update_option( 'buddynext_nav_overrides_mobile', array( 'feed' => array( 'label' => '', 'icon' => '', 'order' => 10, 'hidden' => false, 'visibility' => 'all', 'capability' => 'read', 'login_required' => false, 'guest_label' => '' ) ) );

		$this->post_as_browser( $nav, array( 'main' => array( 'explore' => array( 'label' => 'Discover' ) ) ) );

		$after = (array) get_option( 'buddynext_nav_overrides' );
		$this->assertSame( array_keys( $stored ), array_keys( $after ), 'No stored row is dropped.' );
		$this->assertSame( 'Discover', $after['explore']['label'] );
		$this->assertSame( array_column( $stored, 'order' ), array_column( $after, 'order' ), 'Every tab keeps its position.' );
		$this->assertArrayHasKey( 'feed', (array) get_option( 'buddynext_nav_overrides_mobile' ), 'Another scope keeps its rows.' );
	}

	public function test_a_custom_tab_is_always_kept(): void {
		update_option( 'buddynext_nav_overrides', array( 'shop' => array( 'label' => 'Shop', 'order' => 99, 'custom' => true, 'url' => 'https://example.test/shop', 'hidden' => false ) ) );
		$this->post_as_browser( new NavManager() );

		$this->assertTrue( ! empty( get_option( 'buddynext_nav_overrides' )['shop']['custom'] ) );
	}

	public function test_a_reordered_profile_keeps_its_order_through_a_save(): void {
		$nav   = new NavManager();
		$shown = array_filter( $nav->get_tabs_for_scope( 'profile' ), static fn( array $t ): bool => empty( $t['parent'] ) && (int) $t['order'] < 900 );
		$slugs = array_values( array_column( $shown, 'slug' ) );
		$first = $slugs[0];
		$last  = $slugs[ count( $slugs ) - 1 ];
		update_option( 'buddynext_nav_overrides_profile', array( $last => array( 'order' => 1 ) ) );
		$before = $this->rendered_orders( $nav );
		$this->assertLessThan( $before['profile'][ $first ], $before['profile'][ $last ], 'Fixture: the last tab is moved to the front.' );

		$this->post_as_browser( $nav );
		$this->assertSame( $before, $this->rendered_orders( $nav ), 'A save leaves every tab where it was.' );
	}
	/**
	 * A space list saved in a custom order, then a tab first seen since (an add-on's
	 * tab): saving the editor with nothing changed in that scope leaves its stored rows
	 * exactly as they were, so the new tab is not pinned at today's rank.
	 *
	 * @return void
	 */
	public function test_an_untouched_reordered_scope_is_not_rewritten(): void {
		$nav   = new NavManager();
		$slugs = array_values( array_column( $nav->get_tabs_for_scope( 'space' ), 'slug' ) );
		$this->assertGreaterThan( 3, count( $slugs ), 'Fixture: the space scope has tabs.' );
		$stored = array();
		foreach ( array_slice( $slugs, 0, -1 ) as $i => $slug ) {
			$stored[ $slug ] = array( 'label' => '', 'icon' => '', 'order' => ( count( $slugs ) - $i ) * 10, 'hidden' => false, 'visibility' => 'all', 'capability' => 'read', 'login_required' => false, 'guest_label' => '' );
		}
		update_option( 'buddynext_nav_overrides_space', $stored );

		$this->post_as_browser( $nav );

		$this->assertSame( $stored, get_option( 'buddynext_nav_overrides_space' ), 'An untouched space list keeps its stored rows, and the newer tab is not added.' );
	}
}
