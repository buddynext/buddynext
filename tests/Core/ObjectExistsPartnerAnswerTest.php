<?php
/**
 * A partner answer to buddynext_object_exists changes only what a definite "gone" should.
 *
 * Search orphans (card 10550472008) made Jetonomy, Career Board, Listora and Eventonomy
 * answer for their types through ObjectLabels::answer_for(). Every other reader of that
 * answer now sees it too, so each is pinned here for the three answers an owner can give:
 * null (partner off, cannot tell) and true leave behaviour as it was; false makes the one
 * intended change.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Admin\ModerationQueue;
use BuddyNext\Core\Installer;
use BuddyNext\Core\ObjectLabels;

/**
 * @covers \BuddyNext\Core\ObjectLabels::answer_for
 * @covers \BuddyNext\Core\ObjectLabels::prime
 * @covers \BuddyNext\Core\ObjectLabels::exists
 */
class ObjectExistsPartnerAnswerTest extends \WP_UnitTestCase {

	private const TYPE = 'qa_partner_thing';
	private const ID   = 4242;

	/**
	 * Lookup calls made, to prove the page is read once.
	 *
	 * @var int
	 */
	private int $lookups = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		ObjectLabels::flush();
		$this->lookups = 0;
	}

	public function tear_down(): void {
		ObjectLabels::flush();
		parent::tear_down();
	}

	/**
	 * The three answers: null = cannot tell, true = alive, false = gone.
	 *
	 * @return array<string, array{0: ?bool}>
	 */
	public function answers(): array {
		return array(
			'null (partner off)' => array( null ),
			'true (alive)'       => array( true ),
			'false (gone)'       => array( false ),
		);
	}

	/**
	 * Register an answerer that gives one fixed answer for every id.
	 *
	 * @param bool|null $answer Answer.
	 */
	private function answer( ?bool $answer ): void {
		ObjectLabels::answer_for(
			self::TYPE,
			function ( array $ids ) use ( $answer ): ?array {
				++$this->lookups;
				return null === $answer ? null : ( $answer ? $ids : array() );
			}
		);
	}

	/**
	 * exists() returns the answer; a primed page is read once, not once per id.
	 *
	 * @dataProvider answers
	 */
	public function test_exists_returns_the_answer_from_one_read( ?bool $answer ): void {
		$this->answer( $answer );
		ObjectLabels::prime( array( array( self::TYPE, self::ID ), array( self::TYPE, self::ID + 1 ) ) );
		$reads = $this->lookups;

		$this->assertSame( $answer, ObjectLabels::exists( self::TYPE, self::ID ) );
		$this->assertSame( $answer, buddynext_object_exists( self::TYPE, self::ID + 1 ) );
		$this->assertSame( 1, $reads, 'The page is resolved by one lookup.' );
		if ( null !== $answer ) {
			$this->assertSame( 1, $this->lookups, 'A primed id is not looked up again.' );
		}
	}

	/**
	 * Consumer 1: NotificationService::filter_resolvable drops a bell row only on false.
	 *
	 * @dataProvider answers
	 */
	public function test_bell_row_dropped_only_when_gone( ?bool $answer ): void {
		$this->answer( $answer );
		$rows = array(
			array(
				'id'          => 1,
				'object_type' => self::TYPE,
				'object_id'   => self::ID,
				'actor_id'    => 0,
				'type'        => 'qa_partner_event',
			),
		);

		$kept = buddynext_service( 'notifications' )->filter_resolvable( $rows );

		$this->assertCount( false === $answer ? 0 : 1, $kept );
	}

	/**
	 * Consumer 2: the shared write guard (reports, comments, reactions) refuses only a gone target.
	 *
	 * @dataProvider answers
	 */
	public function test_write_target_refused_only_when_gone( ?bool $answer ): void {
		$this->answer( $answer );

		$result = buddynext_validate_object_target( self::TYPE, self::ID, array( self::TYPE ) );

		if ( false === $answer ) {
			$this->assertWPError( $result );
			$this->assertSame( 'object_not_found', $result->get_error_code() );
			$this->assertSame( 404, $result->get_error_data()['status'] );
		} else {
			$this->assertTrue( $result );
		}
	}

	/**
	 * Consumer 3: the admin report queue offers "Remove content" unless the target is gone.
	 *
	 * @dataProvider answers
	 */
	public function test_admin_queue_remove_button_hidden_only_when_gone( ?bool $answer ): void {
		$this->answer( $answer );
		add_filter( 'buddynext_removable_object_types', static fn( array $t ): array => array_merge( $t, array( self::TYPE ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$row = new \ReflectionMethod( ModerationQueue::class, 'render_report_row' );
		ob_start();
		$row->invoke(
			new ModerationQueue(),
			array(
				'id'          => 7,
				'object_type' => self::TYPE,
				'object_id'   => self::ID,
				'reason'      => 'spam',
				'reporter_id' => 0,
				'status'      => 'pending',
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$html = (string) ob_get_clean();

		if ( false === $answer ) {
			$this->assertStringNotContainsString( 'Remove content', $html );
		} else {
			$this->assertStringContainsString( 'Remove content', $html );
		}
	}

	/**
	 * Consumers 4 and 5: the front moderation "View" link and the label, excerpt and
	 * view URL are unchanged by any answer for a partner type (no page and no tombstone
	 * are claimed for a type BuddyNext does not own).
	 *
	 * @dataProvider answers
	 */
	public function test_labels_and_view_link_unchanged( ?bool $answer ): void {
		$this->answer( $answer );
		$view = false === ObjectLabels::exists( self::TYPE, self::ID ) ? '' : ObjectLabels::view_url( self::TYPE, self::ID );

		$this->assertSame( '', $view, 'A partner type has no BuddyNext view URL, gone or not.' );
		$this->assertSame( 'Qa_partner_thing #' . self::ID, ObjectLabels::label( self::TYPE, self::ID ) );
		$this->assertSame( '', ObjectLabels::excerpt( self::TYPE, self::ID ) );
	}

	/**
	 * An answer another listener already gave is left alone.
	 */
	public function test_existing_answer_wins(): void {
		add_filter( 'buddynext_object_exists', static fn( $e, $t ) => self::TYPE === $t ? true : $e, 5, 2 );
		$this->answer( false );

		$this->assertTrue( ObjectLabels::exists( self::TYPE, self::ID ) );
	}
}
