<?php
/**
 * A module switched off leaves no secondary surface behind.
 *
 * @package BuddyNext\Tests\Features
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Features;

use BuddyNext\Core\Installer;
use BuddyNext\Nav\NavContext;
use BuddyNext\Nav\NavRegistry;
use BuddyNext\Nav\Providers\ProfileNav;
use BuddyNext\Spaces\SpaceService;

class ModuleSwitchSurfacesTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	public function tear_down(): void {
		delete_option( 'buddynext_features' );
		delete_option( 'buddynext_space_allow_sub' );
		parent::tear_down();
	}

	private function off( string ...$slugs ): void {
		update_option( 'buddynext_features', array_fill_keys( $slugs, false ) );
	}

	public function test_trending_hashtags_are_gone_at_the_source_block_and_widget(): void {
		$this->off( 'hashtags' );
		$this->assertSame( array(), buddynext_service( 'hashtags' )->get_trending( 10, 720 ) );
		$this->assertSame( '', ( new \BuddyNext\Blocks\BlockRegistrar() )->render_trending_hashtags( array() ) );

		ob_start();
		( new \BuddyNext\Widgets\TrendingHashtagsWidget() )->widget(
			array( 'before_widget' => '<section>', 'after_widget' => '</section>', 'before_title' => '<h2>', 'after_title' => '</h2>' ),
			array( 'title' => 'Trending' )
		);
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_scheduled_tab_needs_the_feature_or_a_queued_post(): void {
		$uid = self::factory()->user->create();
		$reg = NavRegistry::instance();
		// The registry memoizes per request; reset so each check resolves afresh.
		$ids = static function () use ( $reg, $uid ): array {
			$reg->reset();
			remove_all_actions( 'buddynext_register_nav' );
			( new ProfileNav() )->register();
			return array_map( static fn( $n ) => $n->id, $reg->resolve( new NavContext( 'profile', $uid, $uid ) )->layer( 'primary' ) );
		};

		$this->off( 'scheduled-posts' );
		$this->assertNotContains( 'scheduled', $ids() );

		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'bn_posts', array( 'user_id' => $uid, 'status' => 'scheduled', 'content' => 'later', 'type' => 'text', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertContains( 'scheduled', $ids(), 'A member with a queued post can still manage it.' );
	}

	public function test_sub_spaces_off_has_one_reader_and_no_toggle(): void {
		update_option( 'buddynext_space_allow_sub', '0' );
		$this->assertFalse( SpaceService::sub_spaces_enabled() );
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( BUDDYNEXT_DIR . $dir ) );
			foreach ( $it as $file ) {
				if ( 'php' !== $file->getExtension() || in_array( $file->getFilename(), array( 'SpaceService.php', 'Settings.php', 'Plugin.php' ), true ) ) {
					continue;
				}
				$this->assertStringNotContainsString( "get_option( 'buddynext_space_allow_sub'", (string) file_get_contents( $file->getPathname() ), $file->getPathname() );
			}
		}
		$data = (array) rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$this->assertFalse( $data['spaces']['sub_spaces'] );
	}

	public function test_dm_actions_have_no_react_with_reactions_off(): void {
		$this->off( 'reactions' );
		ob_start();
		buddynext_get_template( 'parts/dm-msg-actions.php', array() );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'data-bn-action="react"', $html );
		$this->assertStringContainsString( 'data-bn-action="reply"', $html );
		$types = (array) rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/reactions/types' ) )->get_data();
		$this->assertSame( array(), $types['reactions'] );
	}

	public function test_this_week_counts_only_enabled_features(): void {
		$uid = self::factory()->user->create();
		$this->off( 'comments' );
		$html = $this->this_week( $uid );
		$this->assertStringNotContainsString( 'comments', $html );

		$this->off( 'comments', 'reactions' );
		$this->assertNull( buddynext_service( 'sidebar_widgets' )->weekly_stats( $uid )['engagement'] );
		$this->assertStringNotContainsString( 'reactions', $this->this_week( $uid ) );
	}

	public function test_free_alone_has_no_profile_views_row(): void {
		if ( defined( 'BUDDYNEXTPRO_VERSION' ) ) {
			$this->markTestSkipped( 'Free-only check.' );
		}
		wp_set_current_user( self::factory()->user->create() );
		ob_start();
		buddynext_get_template( 'parts/settings-privacy-fields.php', array() );
		$this->assertStringNotContainsString( 'Hide my profile views', (string) ob_get_clean() );
	}

	public function test_integration_rows_are_live_only_with_their_switch(): void {
		update_option( 'buddynext_integration_media_nav', '0' );
		$this->assertFalse( SpaceService::integration_row_live( 'media', 1 ) );
		$this->assertFalse( SpaceService::integration_row_live( 'documents', 1 ) );
		$this->assertFalse( SpaceService::integration_row_live( 'nope', 1 ) );
		delete_option( 'buddynext_integration_media_nav' );
	}

	private function this_week( int $uid ): string {
		wp_set_current_user( $uid );
		ob_start();
		buddynext_get_template( 'parts/sidebar-this-week-stats.php', array( 'stats' => buddynext_service( 'sidebar_widgets' )->weekly_stats( $uid ) ) );
		return (string) ob_get_clean();
	}
}
