<?php
/**
 * An email subject is plain text: "<" is kept as typed and a subject saved before 1.3.1 as "&lt;" arrives as "<".
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Notifications\EmailSender;

/**
 * The one subject cleaner and the one sender.
 *
 * @covers \BuddyNext\Notifications\EmailSender::clean_subject
 * @covers \BuddyNext\Notifications\EmailSender::send_with_identity
 */
class EmailSubjectPlainTextTest extends \WP_UnitTestCase {

	/**
	 * The cleaner keeps "<" and ">" and makes one line.
	 *
	 * @return void
	 */
	public function test_clean_subject_keeps_typed_characters_on_one_line(): void {
		$this->assertSame( 'I <3 BN -> great', EmailSender::clean_subject( "  I <3 BN ->\n great " ) );
	}

	/**
	 * The sender hands wp_mail() the subject as typed, even for a row saved with the old encoding.
	 *
	 * @return void
	 */
	public function test_sender_delivers_the_subject_as_typed(): void {
		$sent = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short, array $atts ) use ( &$sent ) {
				$sent[] = $atts['subject'];
				return true;
			},
			10,
			2
		);

		EmailSender::send_with_identity( 'a@example.com', 'I &lt;3 BN', '<p>x</p>', array() );
		EmailSender::send_with_identity( 'a@example.com', 'I <3 BN', '<p>x</p>', array() );

		$this->assertSame( array( 'I <3 BN', 'I <3 BN' ), $sent );
	}
}
