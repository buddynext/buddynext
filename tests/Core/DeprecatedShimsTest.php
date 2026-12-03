<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Public methods retired in 1.3.0 and 1.3.1 still answer, with a deprecation
 * notice, for two major versions (card 10570368561 for the 1.3.1 set).
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use WP_UnitTestCase;

class DeprecatedShimsTest extends WP_UnitTestCase {

	public function test_auth_client_ip_delegates_to_the_safeguard_reader(): void {
		$this->setExpectedDeprecated( 'BuddyNext\Auth\AuthController::client_ip' );
		$this->assertSame( \BuddyNext\Moderation\SafeguardService::client_ip(), \BuddyNext\Auth\AuthController::client_ip() );
	}

	public function test_members_csv_returns_the_real_escaped_export(): void {
		$id = self::factory()->user->create( array( 'display_name' => '=HYPERLINK("x")' ) );
		$this->setExpectedDeprecated( 'BuddyNext\Admin\Members::export_members_csv' );
		$csv = ( new \BuddyNext\Admin\Members() )->export_members_csv();
		$this->assertStringStartsWith( 'ID,Login,Email', $csv, 'Not an empty string: the header row comes first.' );
		$this->assertStringContainsString( (string) $id . ',', $csv, 'Members are listed.' );
		$this->assertStringContainsString( "'=HYPERLINK", $csv, 'Member-controlled cells are defused.' );
	}

	public function test_removed_methods_still_exist(): void {
		$this->assertTrue( method_exists( \BuddyNext\Admin\Members::class, 'export_members_csv' ) );
		$this->assertTrue( method_exists( \BuddyNext\Bridges\JetonomyBridge::class, 'rest_provision_permission' ) );
	}

	public function test_check_shadow_ban_answers_like_is_shadow_banned(): void {
		$moderation = new \BuddyNext\Moderation\ModerationService();
		$user       = self::factory()->user->create();
		update_user_meta( $user, 'bn_shadow_banned', '1' );
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::check_shadow_ban' );
		$this->assertTrue( $moderation->check_shadow_ban( $user ) );
	}

	public function test_remove_shadow_ban_still_clears_the_flag(): void {
		$moderation = new \BuddyNext\Moderation\ModerationService();
		$user       = self::factory()->user->create();
		update_user_meta( $user, 'bn_shadow_banned', '1' );
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::remove_shadow_ban' );
		$this->assertTrue( $moderation->remove_shadow_ban( $user ) );
		$this->assertFalse( $moderation->is_shadow_banned( $user ) );
	}

	public function test_shadow_unban_still_lifts_through_unshadow_ban(): void {
		$moderation = new \BuddyNext\Moderation\ModerationService();
		$admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user       = self::factory()->user->create();
		update_user_meta( $user, 'bn_shadow_banned', '1' );
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::shadow_unban' );
		$this->assertTrue( $moderation->shadow_unban( $admin, $user ) );
		$this->assertFalse( $moderation->is_shadow_banned( $user ) );
	}

	public function test_extract_from_text_delegates_to_extract(): void {
		$hashtags = new \BuddyNext\Hashtags\HashtagService();
		$this->setExpectedDeprecated( 'BuddyNext\Hashtags\HashtagService::extract_from_text' );
		$this->assertSame( $hashtags->extract( 'Hi #one and #two' ), $hashtags->extract_from_text( 'Hi #one and #two' ) );
	}

	public function test_toggle_reaction_toggles_and_returns_counts(): void {
		\BuddyNext\Core\Installer::run();
		$post = (int) ( new \BuddyNext\Feed\PostService() )->create( self::factory()->user->create(), array( 'content' => 'x', 'type' => 'text' ) );
		$this->setExpectedDeprecated( 'BuddyNext\Reactions\ReactionService::toggle_reaction' );
		$counts = ( new \BuddyNext\Reactions\ReactionService() )->toggle_reaction( self::factory()->user->create(), 'post', $post, 'like' );
		$this->assertSame( 1, (int) ( $counts['like'] ?? 0 ) );
	}

	public function test_has_active_suspension_answers_like_is_suspended(): void {
		$moderation = new \BuddyNext\Moderation\ModerationService();
		$user       = self::factory()->user->create();
		$moderation->suspend( $user, 'x', 3, false, 0 );
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::has_active_suspension' );
		$this->assertSame( $moderation->is_suspended( $user ), $moderation->has_active_suspension( $user ) );
		$this->assertTrue( $moderation->has_active_suspension( $user ) );
	}

	public function test_queue_stats_still_returns_the_counters(): void {
		\BuddyNext\Core\Installer::run();
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::queue_stats' );
		$stats = ( new \BuddyNext\Moderation\ModerationService() )->queue_stats();
		$this->assertSame( array( 'pending', 'resolved_today', 'total_all_time', 'suspended', 'urgent' ), array_keys( $stats ) );
	}
}
