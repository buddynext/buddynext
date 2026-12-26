<?php
/**
 * Who wins when several plugins can answer for the same member's face.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Profile\AvatarService;

/**
 * Three plugins in this suite hook `pre_get_avatar_data`, and the answer has to be
 * the same on every surface WordPress renders an avatar - the rail, the member
 * directory, a comment, the admin user list, a REST payload. Two rules decide it:
 *
 *   1. A member's BuddyNext upload outranks a sibling plugin's (owner directive,
 *      2026-08-29). BuddyNext is the account's home in this suite.
 *   2. A placeholder from us - the configured default image, or generated initials
 *      - never outranks anyone's real photograph.
 *
 * Both were true only by accident before. Rule 1 held because BuddyNext boots at
 * plugins_loaded:15 and so happened to be the last of three callbacks registered at
 * priority 10; a sibling that moved its boot would have flipped it silently. Rule 2
 * held for initials (moved to priority 99 in 49552a60) but NOT for the configured
 * default image, which was still overwriting a real photo from a sibling.
 *
 * These tests assert the ORDER, not the implementation, so the next person to touch
 * a priority finds out from a named failure.
 *
 * @covers \BuddyNext\Profile\AvatarService::filter_avatar_data
 * @covers \BuddyNext\Profile\AvatarService::filter_avatar_fallback
 */
class AvatarPrecedenceTest extends \WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		( new AvatarService() )->init();
		$this->member = self::factory()->user->create();
	}

	/**
	 * Stand in for a sibling plugin answering at the priority they all use.
	 *
	 * @param string $url URL the sibling would supply.
	 * @return void
	 */
	private function sibling_plugin_supplies( string $url ): void {
		add_filter(
			'pre_get_avatar_data',
			static function ( array $args ) use ( $url ): array {
				$args['url']          = $url;
				$args['found_avatar'] = true;
				return $args;
			},
			10,
			2
		);
	}

	public function test_a_buddynext_upload_outranks_a_sibling_plugins_avatar(): void {
		$this->sibling_plugin_supplies( 'https://example.test/sibling.jpg' );
		update_user_meta( $this->member, 'bn_avatar', 'https://example.test/buddynext.webp' );

		$this->assertStringContainsString(
			'buddynext.webp',
			(string) get_avatar_url( $this->member ),
			'BuddyNext is the account home in this suite - its upload wins.'
		);
	}

	public function test_a_configured_default_image_does_not_outrank_a_real_photo(): void {
		update_option( 'bn_avatar_style', 'default_image' );
		update_option( 'bn_default_avatar_url', 'https://example.test/site-placeholder.png' );
		$this->sibling_plugin_supplies( 'https://example.test/real-photo.jpg' );

		$this->assertStringContainsString(
			'real-photo.jpg',
			(string) get_avatar_url( $this->member ),
			'A site-wide placeholder must never replace a member\'s actual photograph.'
		);
	}

	public function test_generated_initials_do_not_outrank_a_real_photo(): void {
		update_option( 'bn_avatar_style', 'initials' );
		$this->sibling_plugin_supplies( 'https://example.test/real-photo.jpg' );

		$this->assertStringContainsString( 'real-photo.jpg', (string) get_avatar_url( $this->member ) );
	}

	public function test_the_default_image_still_shows_when_nobody_has_a_photo(): void {
		update_option( 'bn_avatar_style', 'default_image' );
		update_option( 'bn_default_avatar_url', 'https://example.test/site-placeholder.png' );

		$this->assertStringContainsString( 'site-placeholder.png', (string) get_avatar_url( $this->member ) );
	}

	public function test_initials_still_show_when_nobody_has_a_photo(): void {
		update_option( 'bn_avatar_style', 'initials' );

		$this->assertStringContainsString( 'data:image/svg', (string) get_avatar_url( $this->member ) );
	}

	public function test_the_upload_runs_before_our_placeholders(): void {
		global $wp_filter;

		$priorities = array();
		foreach ( ( $wp_filter['pre_get_avatar_data']->callbacks ?? array() ) as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$object = $callback['function'][0] ?? null;
				if ( $object instanceof AvatarService ) {
					$priorities[ (string) ( $callback['function'][1] ?? '' ) ] = (int) $priority;
				}
			}
		}

		$this->assertArrayHasKey( 'filter_avatar_data', $priorities );
		$this->assertArrayHasKey( 'filter_avatar_fallback', $priorities );
		$this->assertGreaterThan(
			10,
			$priorities['filter_avatar_data'],
			'The upload must run AFTER the priority siblings use, or precedence is decided by plugin load order.'
		);
		$this->assertGreaterThan(
			$priorities['filter_avatar_data'],
			$priorities['filter_avatar_fallback'],
			'Our placeholders must run after our real avatar, and after everyone else.'
		);
	}

	public function test_an_upload_whose_file_is_gone_falls_back_to_initials(): void {
		update_option( 'bn_avatar_style', 'initials' );
		$uploads = wp_get_upload_dir();
		update_user_meta( $this->member, 'bn_avatar', $uploads['baseurl'] . '/bn-avatars/' . $this->member . '/full-gone.webp?v=1' );
		$service = new AvatarService();

		$this->assertStringContainsString( 'data:image/svg', (string) get_avatar_url( $this->member ), 'A deleted file must not render as a broken image.' );
		$this->assertStringContainsString( 'data:image/svg', $service->get_avatar_url( get_userdata( $this->member ) ) );
		$this->assertFalse( $service->has_custom_avatar( $this->member ), 'Profile completion asks for a photo again.' );
		$this->assertSame( '', $service->stored_avatar( $this->member ), 'Previews and share images read the same checked URL.' );
	}

	/**
	 * Every surface that shows the uploaded photo (share images, the admin member form,
	 * profile edit, onboarding) reads it through AvatarService::stored_avatar(), so a
	 * deleted file is never shown. Social sign-in only checks whether to adopt the
	 * provider picture, which must not replace a stored URL whose file can be restored.
	 *
	 * @return void
	 */
	public function test_no_surface_reads_the_raw_avatar_meta(): void {
		$raw = array();
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( BUDDYNEXT_DIR . $dir ) );
			foreach ( $files as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$rel = str_replace( BUDDYNEXT_DIR, '', $file->getPathname() );
				if ( in_array( $rel, array( 'includes/Profile/AvatarService.php', 'includes/Auth/SocialLogin.php' ), true ) ) {
					continue;
				}
				if ( preg_match( "/get_user_meta\\(\\s*\\\$[a-z_]+\\s*,\\s*'bn_avatar'/", (string) file_get_contents( $file->getPathname() ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- scans the plugin's own source.
					$raw[] = $rel;
				}
			}
		}
		$this->assertSame( array(), $raw, 'These read bn_avatar directly and would show a deleted file.' );
	}

	public function test_an_upload_whose_file_is_there_still_shows(): void {
		$uploads = wp_get_upload_dir();
		$dir     = $uploads['basedir'] . '/bn-avatars/' . $this->member;
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/full-here.webp', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$url = $uploads['baseurl'] . '/bn-avatars/' . $this->member . '/full-here.webp';
		update_user_meta( $this->member, 'bn_avatar', $url );

		$this->assertSame( $url, ( new AvatarService() )->get_avatar_url( get_userdata( $this->member ) ) );
		$this->assertTrue( ( new AvatarService() )->has_custom_avatar( $this->member ) );
		wp_delete_file( $dir . '/full-here.webp' );
	}

	public function test_an_external_avatar_url_is_not_checked(): void {
		update_user_meta( $this->member, 'bn_avatar', 'https://cdn.example.test/' . $this->member . '/social.jpg' );

		$this->assertStringContainsString( 'social.jpg', (string) get_avatar_url( $this->member ) );
	}

	public function test_a_site_serving_uploads_elsewhere_can_say_the_file_is_there(): void {
		add_filter( 'buddynext_avatar_file_exists', '__return_true' );
		$uploads = wp_get_upload_dir();
		update_user_meta( $this->member, 'bn_avatar', $uploads['baseurl'] . '/bn-avatars/' . $this->member . '/offloaded.webp' );

		$this->assertStringContainsString( 'offloaded.webp', (string) get_avatar_url( $this->member ) );
		remove_filter( 'buddynext_avatar_file_exists', '__return_true' );
	}

	/**
	 * The phone app's SVG renderer on iOS ignores dominant-baseline, so initials are centred with dy.
	 */
	public function test_initials_are_centred_without_dominant_baseline(): void {
		$url = ( new AvatarService() )->get_avatar_url( get_userdata( $this->member ) );
		$svg = (string) base64_decode( (string) preg_replace( '#^data:image/svg\+xml;base64,#', '', $url ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertStringContainsString( 'dy="0.35em"', $svg );
		$this->assertStringNotContainsString( 'dominant-baseline', $svg );
	}

	/**
	 * A lesson or media comment gets no avatar, as WordPress decides; a normal comment keeps it.
	 */
	public function test_only_the_comment_types_wordpress_allows_get_an_avatar(): void {
		$make = fn( string $type ) => get_comment(
			self::factory()->comment->create(
				array(
					'user_id'         => $this->member,
					'comment_type'    => $type,
					'comment_post_ID' => 0,
				)
			)
		);
		$this->assertNotEmpty( get_avatar( $make( 'comment' ), 50 ), 'Positive control: a normal comment.' );
		$this->assertFalse( get_avatar( $make( 'learnomy' ), 50 ) );

		add_filter(
			'pre_get_avatar_data',
			static fn( $args ) => array( 'url' => 'https://example.org/photo.jpg' ) + $args,
			10
		);
		$this->assertFalse( get_avatar( $make( 'mvs_comment' ), 50 ), 'A sibling plugin\'s photo does not come through either.' );
	}
}
