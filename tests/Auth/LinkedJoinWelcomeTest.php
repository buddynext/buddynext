<?php
/**
 * A partner's order that joins a linked community sends the partner's email, not BuddyNext's welcome.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\RegistrationEmailListener;
use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceLinkService;
use BuddyNext\Spaces\SpaceService;

/**
 * The welcome waits for the end of the request while a link source covers it.
 *
 * @covers \BuddyNext\Auth\RegistrationEmailListener::maybe_welcome_on_register
 * @covers \BuddyNext\Auth\RegistrationEmailListener::flush_held_welcomes
 * @covers \BuddyNext\Auth\RegistrationEmailListener::welcome_or_hold
 * @covers \BuddyNext\Spaces\SpaceLinkService::join_from_source
 * @covers \BuddyNext\Spaces\SpaceLinkService::source_joins
 */
class LinkedJoinWelcomeTest extends \WP_UnitTestCase {

	/**
	 * Recipients of every mail sent in the test.
	 *
	 * @var string[]
	 */
	private array $sent = array();

	/**
	 * Open registration, no verification, mail captured, and Learnomy as a covering source.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		delete_option( 'buddynext_reg_mode' );
		update_option( 'buddynext_email_verify', false );
		$this->sent = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, array $atts ) {
				$this->sent = array_merge( $this->sent, (array) $atts['to'] );
				return true;
			},
			10,
			2
		);
		add_filter( 'buddynext_welcome_covered_by_sources', static fn(): array => array( 'learnomy' ) );
	}

	/**
	 * A community linked to a partner object.
	 *
	 * @return int
	 */
	private function space(): int {
		$id = ( new SpaceService() )->create(
			self::factory()->user->create(),
			array(
				'name' => 'Linked ' . wp_generate_password( 6, false ),
				'slug' => 'ln-' . strtolower( wp_generate_password( 8, false ) ),
				'type' => 'open',
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Emails sent to one member.
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	private function mails_to( int $user_id ): int {
		$email = (string) get_userdata( $user_id )->user_email;
		return count( array_filter( $this->sent, static fn( $to ): bool => $email === $to ) );
	}

	public function test_an_order_that_joins_a_linked_community_sends_no_welcome(): void {
		$space  = $this->space();
		$member = self::factory()->user->create();
		$this->assertSame( 0, $this->mails_to( $member ), 'The welcome waits for the end of the request.' );

		$this->assertTrue( ( new SpaceLinkService() )->join_from_source( $space, $member, 'learnomy' ) );
		$this->assertSame( array( 'learnomy' => array( $space ) ), SpaceLinkService::source_joins( $member ) );
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( 0, $this->mails_to( $member ), 'BuddyNext sent its welcome beside the partner email.' );
		$this->assertSame( '1', (string) get_user_meta( $member, 'bn_welcome_sent', true ), 'A later path would welcome the member again.' );
	}

	public function test_a_member_who_signs_up_on_their_own_is_welcomed(): void {
		$member = self::factory()->user->create();
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( 1, $this->mails_to( $member ) );
		$this->assertSame( '1', (string) get_user_meta( $member, 'bn_welcome_sent', true ) );
	}

	public function test_a_join_from_a_source_that_does_not_cover_it_keeps_the_welcome(): void {
		$space  = $this->space();
		$member = self::factory()->user->create();
		( new SpaceLinkService() )->join_from_source( $space, $member, 'other' );
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( 1, $this->mails_to( $member ) );
	}

	public function test_the_filter_turns_the_welcome_back_on_for_linked_joins(): void {
		add_filter( 'buddynext_linked_join_welcome_email', '__return_true' );
		$space  = $this->space();
		$member = self::factory()->user->create();
		( new SpaceLinkService() )->join_from_source( $space, $member, 'learnomy' );
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( 1, $this->mails_to( $member ) );
	}

	public function test_with_no_covering_source_the_welcome_sends_at_sign_up(): void {
		remove_all_filters( 'buddynext_welcome_covered_by_sources' );
		$member = self::factory()->user->create();

		$this->assertSame( 1, $this->mails_to( $member ) );
	}

	public function test_an_account_verified_on_creation_waits_for_the_linked_join(): void {
		update_option( 'buddynext_email_verify', true );
		$space  = $this->space();
		$member = self::factory()->user->create();
		$before = $this->mails_to( $member ); // The verify-address email.
		( new \BuddyNext\Auth\VerificationService() )->mark_verified( $member );
		$this->assertSame( $before, $this->mails_to( $member ), 'Verification sent the welcome past the hold.' );

		( new SpaceLinkService() )->join_from_source( $space, $member, 'learnomy' );
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( $before, $this->mails_to( $member ), 'BuddyNext sent its welcome beside the partner email.' );
	}

	public function test_a_member_who_verifies_on_their_own_is_welcomed(): void {
		update_option( 'buddynext_email_verify', true );
		$member = self::factory()->user->create();
		$before = $this->mails_to( $member );
		( new \BuddyNext\Auth\VerificationService() )->mark_verified( $member );
		( new RegistrationEmailListener() )->flush_held_welcomes();

		$this->assertSame( $before + 1, $this->mails_to( $member ) );
	}
}
