<?php
/**
 * A post with photos keeps to the audience the site owner set for uploads.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * With "members may choose" off in WPMediaVerse, the file was stored at the owner's default but its
 * post went out at whatever the browser sent, and the post-to-file sync then opened the file again.
 *
 * @covers \BuddyNext\Feed\PostService::create
 * @covers \BuddyNext\Feed\PostService::update
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::media_post_audience
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class MediaPostAudienceTest extends \WP_UnitTestCase {

	private PostService $service;
	private int $author = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( '\WPMediaVerse\Services\PrivacyService' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-ins for the two settings readers, in the child process.
			eval(
				'namespace WPMediaVerse\Services; class PrivacyService { public static function user_may_choose_privacy( int $u = 0 ): bool { return (bool) get_option( "mvs_allow_user_privacy", true ); } }
				namespace WPMediaVerse\Core; class SettingsHelper { public static function get_default_privacy(): string { return (string) get_option( "mvs_default_privacy", "public" ); } }'
			);
		}
		Installer::run();
		$this->service = new PostService();
		$this->author  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$author        = $this->author;
		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) use ( $author ) {
				return 'media_repository' !== $key ? $service : new class( $author ) {
					private int $owner;
					public function __construct( int $owner ) {
						$this->owner = $owner;
					}
					public function get_author( int $id ): int {
						return $this->owner;
					}
					public function get( int $id, string $field ): string {
						return (string) get_option( "bn_test_media_{$id}_{$field}", '' );
					}
					public function set_many( int $id, array $fields ): void {
						foreach ( $fields as $field => $value ) {
							update_option( "bn_test_media_{$id}_{$field}", $value );
						}
					}
				};
			},
			10,
			2
		);
		wp_set_current_user( $author );
	}

	/**
	 * Create a post and return the audience it was stored at.
	 *
	 * @param array<string,mixed> $data Post data.
	 */
	private function stored( array $data ): string {
		$id = $this->service->create( $this->author, $data );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		return (string) $this->service->get( $id )['privacy'];
	}

	/**
	 * Default audience, what the browser sent, what is stored.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function locked(): array {
		return array(
			'only me beats public'               => array( 'private', 'public', 'private' ),
			'members beats public'               => array( 'members', 'public', 'members' ),
			'followers beats public'             => array( 'followers', 'public', 'followers' ),
			'connections beats public'           => array( 'friends', 'public', 'connections' ),
			'a member may still ask for less'    => array( 'public', 'private', 'private' ),
			'connections stay under members'     => array( 'members', 'connections', 'connections' ),
			'two different crowds: neither gets' => array( 'followers', 'connections', 'private' ),
		);
	}

	/**
	 * The owner's default is the widest a photo post can be.
	 *
	 * @dataProvider locked
	 *
	 * @param string $default Site default.
	 * @param string $sent    Audience sent.
	 * @param string $stored  Audience stored.
	 */
	public function test_the_owners_default_caps_a_photo_post( string $default, string $sent, string $stored ): void {
		update_option( 'mvs_allow_user_privacy', 0 );
		update_option( 'mvs_default_privacy', $default );

		$this->assertSame(
			$stored,
			$this->stored(
				array(
					'type'      => 'photo',
					'media_ids' => array( 100 ),
					'privacy'   => $sent,
				)
			)
		);
	}

	public function test_a_text_post_and_an_open_choice_are_left_alone(): void {
		update_option( 'mvs_default_privacy', 'private' );
		$photo = array(
			'type'      => 'photo',
			'media_ids' => array( 100 ),
			'privacy'   => 'public',
		);
		$this->assertSame( 'public', $this->stored( $photo ), 'Members may choose.' );
		// Its own file: a file already in a public post is not narrowed by a second post.
		$this->assertSame( 'members', $this->stored( array( 'privacy' => 'members', 'media_ids' => array( 101 ) ) + $photo ), 'The box offers Members as a real level.' );

		update_option( 'mvs_allow_user_privacy', 0 );
		$this->assertSame(
			'public',
			$this->stored(
				array(
					'content' => 'Words only',
					'privacy' => 'public',
				)
			)
		);
	}

	public function test_an_edit_cannot_open_a_photo_post_again(): void {
		update_option( 'mvs_allow_user_privacy', 0 );
		update_option( 'mvs_default_privacy', 'private' );

		$photo = $this->service->create(
			$this->author,
			array(
				'type'      => 'photo',
				'media_ids' => array( 100 ),
				'privacy'   => 'public',
			)
		);
		$this->service->update( $photo, $this->author, array( 'privacy' => 'public' ) );
		$this->assertSame( 'private', $this->service->get( $photo )['privacy'] );

		$text = $this->service->create(
			$this->author,
			array(
				'content' => 'Words first',
				'privacy' => 'public',
			)
		);
		$this->assertTrue( $this->service->update( $text, $this->author, array( 'media_ids' => array( 100 ) ) ) );
		$this->assertSame( 'private', $this->service->get( $text )['privacy'], 'Adding a photo brings the post in.' );
	}

	public function test_the_upload_box_starts_at_the_default_and_takes_what_a_post_takes(): void {
		update_option( 'mvs_default_privacy', 'private' );
		add_filter( 'buddynext_max_media_per_post', static fn() => 6 );

		ob_start();
		buddynext_get_template( 'partials/media-upload-composer.php', array( 'bn_mu_owner_id' => $this->author ) );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/value="private"\s+selected/', $html );
		$this->assertStringContainsString( 'up to 6 at once', $html );
		$this->assertSame( 'private', WPMediaVerseBridge::default_media_audience() );
	}
}
