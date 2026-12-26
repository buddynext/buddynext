<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing -- concise, self-describing test methods.
/**
 * The /me/drafts slot the web composer and the app share keeps a draft's link,
 * poll options and content warning, and refuses values a post could not carry.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use WP_REST_Request;

class ComposerDraftSlotTest extends \WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
		wp_set_current_user( $this->member );
	}

	private function call( string $method, array $payload = array(), ?int $space_id = null ): array {
		$req = new WP_REST_Request( $method, '/buddynext/v1/me/drafts' );
		if ( null !== $space_id ) {
			$req->set_query_params( array( 'space_id' => $space_id ) );
		}
		if ( 'POST' === $method ) {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( array( 'payload' => $payload ) ) );
		}
		$res = rest_get_server()->dispatch( $req );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return (array) $res->get_data();
	}

	public function test_full_draft_round_trips(): void {
		$this->call(
			'POST',
			array(
				'content'            => "Line one\nLine two",
				'privacy'            => 'followers',
				'spaceId'            => 12,
				'savedAt'            => 1734700000000,
				'linkUrl'            => 'https://example.com/read',
				'pollOptions'        => array( 'Yes', ' ', 'No' ),
				'contentWarning'     => true,
				'contentWarningType' => 'spoilers',
			)
		);
		$this->assertSame(
			array(
				'content'            => "Line one\nLine two",
				'composerType'       => 'text',
				'privacy'            => 'followers',
				'spaceId'            => 12,
				'savedAt'            => 1734700000000,
				'linkUrl'            => 'https://example.com/read',
				'pollOptions'        => array( 'Yes', 'No' ),
				'contentWarningType' => 'spoilers',
				'contentWarning'     => true,
			),
			$this->call( 'GET' )['payload']
		);
	}

	public function test_invalid_warning_type_is_rejected_and_the_warning_dropped(): void {
		$this->call(
			'POST',
			array(
				'content'            => 'x',
				'contentWarning'     => true,
				'contentWarningType' => 'gore<script>',
			)
		);
		$got = $this->call( 'GET' )['payload'];
		$this->assertSame( '', $got['contentWarningType'] );
		$this->assertFalse( $got['contentWarning'] );
	}

	public function test_unsafe_link_and_excess_poll_options_are_not_stored(): void {
		$this->call(
			'POST',
			array(
				'content'     => 'x',
				'linkUrl'     => 'javascript:alert(1)',
				'pollOptions' => array( 'a', 'b', 'c', 'd', 'e', 'f', array( 'nested' ), str_repeat( 'z', 200 ) ),
			)
		);
		$got = $this->call( 'GET' )['payload'];
		$this->assertSame( '', $got['linkUrl'] );
		$this->assertSame( array( 'a', 'b', 'c', 'd', 'e' ), $got['pollOptions'] );
	}

	public function test_draft_saved_before_the_new_keys_reads_with_empty_ones(): void {
		update_user_meta( $this->member, 'bn_composer_draft', array( 'content' => 'old', 'privacy' => 'public', 'spaceId' => 0, 'savedAt' => 1 ) );
		$got = $this->call( 'GET' )['payload'];
		$this->assertSame( 'old', $got['content'] );
		$this->assertSame( '', $got['linkUrl'] );
		$this->assertSame( array(), $got['pollOptions'] );
		$this->assertFalse( $got['contentWarning'] );
	}

	public function test_empty_slot_stays_empty_and_delete_clears(): void {
		$this->assertSame( array(), $this->call( 'GET' )['payload'] );
		$this->call( 'POST', array( 'content' => 'x' ) );
		$this->call( 'DELETE' );
		$this->assertSame( array(), $this->call( 'GET' )['payload'] );
	}

	/** Card 10634795790: posting in a space emptied the one slot, and the home draft went with it. */
	public function test_a_draft_in_one_place_survives_saving_and_posting_in_another(): void {
		$this->call( 'POST', array( 'content' => 'home', 'spaceId' => 0 ) );
		$this->call( 'POST', array( 'content' => 'space', 'spaceId' => 7 ) );
		$this->assertSame( 'home', $this->call( 'GET', array(), 0 )['payload']['content'] );
		$this->assertSame( 'space', $this->call( 'GET', array(), 7 )['payload']['content'] );
		$this->call( 'DELETE', array(), 7 );
		$this->assertSame( array(), $this->call( 'GET', array(), 7 )['payload'] );
		$this->assertSame( 'home', $this->call( 'GET', array(), 0 )['payload']['content'] );
		$this->call( 'DELETE', array(), 0 );
		$this->assertSame( '', get_user_meta( $this->member, 'bn_composer_draft', true ), 'No empty row is left.' );
	}

	public function test_without_a_place_the_last_saved_draft_is_meant(): void {
		$this->call( 'POST', array( 'content' => 'space', 'spaceId' => 7 ) );
		$this->call( 'POST', array( 'content' => 'home', 'spaceId' => 0 ) );
		$this->call( 'POST', array( 'content' => 'space again', 'spaceId' => 7 ) );
		$this->assertSame( 'space again', $this->call( 'GET' )['payload']['content'] );
		$this->call( 'DELETE' );
		$this->assertSame( 'home', $this->call( 'GET' )['payload']['content'] );
	}

	public function test_a_draft_from_before_places_is_kept_when_another_is_saved(): void {
		update_user_meta( $this->member, 'bn_composer_draft', array( 'content' => 'old', 'privacy' => 'public', 'spaceId' => 7, 'savedAt' => 1 ) );
		$this->call( 'POST', array( 'content' => 'home', 'spaceId' => 0 ) );
		$this->assertSame( 'old', $this->call( 'GET', array(), 7 )['payload']['content'] );
	}

	public function test_backslashes_survive_saves_elsewhere(): void {
		$this->call( 'POST', array( 'content' => 'C:\\\\temp', 'spaceId' => 7 ) );
		$this->call( 'POST', array( 'content' => 'home', 'spaceId' => 0 ) );
		$this->call( 'POST', array( 'content' => 'home 2', 'spaceId' => 0 ) );
		$this->assertSame( 'C:\\\\temp', $this->call( 'GET', array(), 7 )['payload']['content'] );
	}

	public function test_only_the_most_recent_places_are_kept(): void {
		for ( $i = 1; $i <= 51; $i++ ) {
			$this->call( 'POST', array( 'content' => 'd' . $i, 'spaceId' => $i ) );
		}
		$this->assertSame( array(), $this->call( 'GET', array(), 1 )['payload'] );
		$this->assertSame( 'd2', $this->call( 'GET', array(), 2 )['payload']['content'] );
	}

	public function test_logged_out_is_refused(): void {
		wp_set_current_user( 0 );
		$res = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/me/drafts' ) );
		$this->assertSame( 401, $res->get_status() );
	}
}
