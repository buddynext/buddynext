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
}
