<?php
/**
 * The safeguard filter tells a paid check (AI moderation) when Free will hold the post anyway.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

/**
 * @covers \BuddyNext\Moderation\SafeguardService::check
 */
class SafeguardHeldFlagTest extends \WP_UnitTestCase {

	public function tearDown(): void {
		remove_all_filters( 'buddynext_safeguard_check' );
		delete_option( 'buddynext_duplicate_post_window' );
		parent::tearDown();
	}

	public function test_a_duplicate_is_flagged_held_a_fresh_post_is_not(): void {
		update_option( 'buddynext_duplicate_post_window', 60 );
		$author = self::factory()->user->create();
		buddynext_service( 'post_service' )->create( $author, array( 'content' => 'same words', 'privacy' => 'public', 'type' => 'text' ) );

		$seen = array();
		add_filter(
			'buddynext_safeguard_check',
			static function ( $result, $uid, $content, $url, $context, $label, $held = null ) use ( &$seen ) {
				$seen[ $content ] = $held;
				return $result;
			},
			10,
			7
		);
		$guard = buddynext_service( 'safeguard' );

		$dupe = $guard->check( $author, 'same words' );
		$new  = $guard->check( $author, 'something different' );

		$this->assertTrue( $seen['same words'], 'A duplicate must be flagged held.' );
		$this->assertFalse( $seen['something different'], 'A fresh post must not be flagged held.' );
		$this->assertWPError( $dupe, 'The duplicate is still held.' );
		$this->assertTrue( $new );
	}

	public function test_a_block_rule_still_outranks_a_hold(): void {
		update_option( 'buddynext_duplicate_post_window', 60 );
		$author = self::factory()->user->create();
		buddynext_service( 'post_service' )->create( $author, array( 'content' => 'same words', 'privacy' => 'public', 'type' => 'text' ) );
		add_filter( 'buddynext_safeguard_check', static fn() => new \WP_Error( 'blocked_by_rule', 'x', array( 'status' => 422 ) ), 10, 7 );

		$this->assertSame( 'blocked_by_rule', buddynext_service( 'safeguard' )->check( $author, 'same words' )->get_error_code() );
	}
}
