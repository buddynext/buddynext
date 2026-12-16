<?php
/**
 * An email whose template row is missing still sends, from its default text.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;
use BuddyNext\Notifications\EmailSender;
use BuddyNext\Notifications\NotificationPrefCatalogue;
use BuddyNext\Notifications\NotificationPrefService;
use WP_UnitTestCase;

/**
 * A build that adds an email type without an installer run has no row for it yet.
 *
 * @covers \BuddyNext\Notifications\EmailSender::send_now
 */
class MissingTemplateRowTest extends WP_UnitTestCase {

	private const TYPE = 'bn.space_parent_deleted';

	/**
	 * Mail handed to wp_mail.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mails = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		Installer::reseed_email_templates();
		$wpdb->delete( $wpdb->prefix . 'bn_email_templates', array( 'type' => self::TYPE ) );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		parent::tear_down();
	}

	/**
	 * Keep the mail instead of sending it.
	 *
	 * @param mixed               $short Short-circuit value.
	 * @param array<string,mixed> $atts  wp_mail arguments.
	 * @return bool
	 */
	public function catch_mail( $short, array $atts ): bool {
		$this->mails[] = $atts;
		return true;
	}

	public function test_the_email_sends_from_its_default_and_the_row_is_seeded(): void {
		global $wpdb;
		$user        = self::factory()->user->create();
		$sender      = new EmailSender( new NotificationPrefService(), new NotificationPrefCatalogue() );
		$this->mails = array(); // A new account's own welcome mail is not this test's.

		$sent = $sender->send_now(
			$user,
			self::TYPE,
			array(
				'type'    => self::TYPE,
				'message' => 'The space your sub-space was in has been deleted, so Room is now a top-level space.',
			)
		);

		$this->assertTrue( $sent, 'A missing row must not drop the email.' );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'is now a top-level space', (string) $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'so Room is now a top-level space', (string) $this->mails[0]['message'] );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_email_templates WHERE type = %s", self::TYPE ) ), 'The missing row is seeded.' );
	}

	public function test_a_type_with_no_default_still_sends_nothing(): void {
		$user        = self::factory()->user->create();
		$sender      = new EmailSender( new NotificationPrefService(), new NotificationPrefCatalogue() );
		$this->mails = array();
		$this->assertFalse( $sender->send_now( $user, 'x.no_such_email', array( 'type' => 'x.no_such_email' ) ) );
		$this->assertSame( array(), $this->mails );
	}
}
