<?php
/**
 * On the Plugins screen the licence failure sits in BuddyNext's own row, not above every plugin.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PresetActivation;

/**
 * @covers \BuddyNext\Core\PresetActivation::maybe_render_notice
 * @covers \BuddyNext\Core\PresetActivation::render_plugin_row_notice
 */
class PresetActivationRowNoticeTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( PresetActivation::OPT_ACTIVATED );
		update_option( PresetActivation::OPT_GAVE_UP, time() - HOUR_IN_SECONDS );
		$GLOBALS['hook_suffix'] = 'plugins.php';
	}

	public function tear_down(): void {
		unset( $GLOBALS['hook_suffix'] );
		delete_option( PresetActivation::OPT_GAVE_UP );
		parent::tear_down();
	}

	private function capture( callable $fn ): string {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}

	public function test_plugins_screen_prints_the_row_not_the_banner(): void {
		$this->assertSame( '', $this->capture( array( PresetActivation::class, 'maybe_render_notice' ) ) );

		$row = $this->capture( array( PresetActivation::class, 'render_plugin_row_notice' ) );
		$this->assertStringContainsString( '<tr class="plugin-update-tr active">', $row );
		$this->assertStringContainsString( 'Retry activation now', $row );
		$this->assertSame( 1, substr_count( $row, '<p>' ), 'One paragraph, so WordPress draws one icon.' );
	}

	public function test_nothing_once_activated(): void {
		update_option( PresetActivation::OPT_ACTIVATED, 1 );
		$this->assertSame( '', $this->capture( array( PresetActivation::class, 'render_plugin_row_notice' ) ) );
		delete_option( PresetActivation::OPT_ACTIVATED );
	}
}
