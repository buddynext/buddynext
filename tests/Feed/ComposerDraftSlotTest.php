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

	private function call( string $method, array $payload = array() ): array {
		$req = new WP_REST_Request( $method, '/buddynext/v1/me/drafts' );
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

	public function test_logged_out_is_refused(): void {
		wp_set_current_user( 0 );
		$res = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/me/drafts' ) );
		$this->assertSame( 401, $res->get_status() );
	}
}
