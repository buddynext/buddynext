<?php
/**
 * An untouched email template follows the site language; an owner's edit stays as written.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Admin\EmailEditor;
use BuddyNext\Core\Installer;
use BuddyNext\Notifications\EmailDefaults;
use BuddyNext\Notifications\EmailSender;
use BuddyNext\Notifications\NotificationPrefCatalogue;
use BuddyNext\Notifications\NotificationPrefService;
use WP_UnitTestCase;

/**
 * Defaults are rendered from the translation, not stored.
 *
 * @covers \BuddyNext\Notifications\EmailDefaults::template
 * @covers \BuddyNext\Notifications\EmailDefaults::refresh_unedited
 * @covers \BuddyNext\Admin\EmailEditor::save
 */
class EmailDefaultFollowsLanguageTest extends WP_UnitTestCase {

	private const TYPE = 'bn.new_follower';

	/**
	 * Mail handed to wp_mail.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mails = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_email_templates" );
		add_filter( 'buddynext_notification_force_on_site', '__return_true' );
		add_filter(
			'pre_wp_mail',
			function ( $short, array $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		unload_textdomain( 'buddynext' );
		parent::tear_down();
	}

	/** The German catalogue BuddyNext ships, as the site language. */
	private function site_in_german(): void {
		load_textdomain( 'buddynext', BUDDYNEXT_DIR . 'languages/buddynext-de_DE.mo' );
	}

	private function stored_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_email_templates WHERE type = %s", self::TYPE ) );
	}

	private function send_follow(): string {
		$user        = self::factory()->user->create();
		$actor       = self::factory()->user->create( array( 'display_name' => 'Jonas' ) );
		$this->mails = array(); // A new account's own mail is not this test's.
		( new EmailSender( new NotificationPrefService(), new NotificationPrefCatalogue() ) )->send_now(
			$user,
			self::TYPE,
			array(
				'type'      => self::TYPE,
				'sender_id' => $actor,
			)
		);
		$this->assertCount( 1, $this->mails );
		return (string) $this->mails[0]['subject'];
	}

	public function test_a_fresh_site_switched_to_german_sends_german(): void {
		Installer::run();
		$this->assertSame( 0, $this->stored_count(), 'A fresh install stores no default.' );

		$english = (string) EmailDefaults::in_english( static fn() => EmailDefaults::template( self::TYPE ) )->subject;
		$this->site_in_german();
		$german = (string) EmailDefaults::template( self::TYPE )->subject;
		$this->assertNotSame( $english, $german, 'The German catalogue translates the subject.' );

		$this->assertSame( str_replace( array( '{{actor_name}}', '{{site_name}}' ), array( 'Jonas', wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ) ), $german ), $this->send_follow() );
	}

	public function test_an_old_stored_default_is_deleted_and_an_edit_is_kept(): void {
		global $wpdb;
		$english = EmailDefaults::in_english( static fn() => EmailDefaults::template( self::TYPE ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert( $wpdb->prefix . 'bn_email_templates', array( 'type' => self::TYPE, 'subject' => $english->subject, 'preview_text' => $english->preview_text, 'body_html' => $english->body_html ) );

		$this->assertSame( 1, EmailDefaults::refresh_unedited(), 'The repair reports the stored default it removed.' );
		$this->assertSame( 0, $this->stored_count() );

		$editor = new EmailEditor();
		$this->assertTrue( $editor->save( self::TYPE, (string) $english->subject, (string) $english->preview_text, (string) $english->body_html, true ) );
		$this->assertSame( 0, $this->stored_count(), 'Saving the unchanged default stores nothing.' );

		$this->assertTrue( $editor->save( self::TYPE, 'Our words: {{actor_name}} follows you', (string) $english->preview_text, (string) $english->body_html, true ) );
		$this->site_in_german();
		EmailDefaults::refresh_unedited();
		$this->assertSame( 'Our words: Jonas follows you', $this->send_follow(), "The owner's edit stays as written." );
	}
}
