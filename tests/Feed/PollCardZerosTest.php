<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A new poll card hides its zeros until the first vote.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;

/**
 * Poll card zeros.
 */
class PollCardZerosTest extends \WP_UnitTestCase {

	/**
	 * Admin author.
	 *
	 * @var int
	 */
	private $author = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		update_option( 'buddynext_features', array( 'polls' => 1 ) );
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->author );
	}

	private function card( int $post_id ): \DOMXPath {
		ob_start();
		buddynext_get_template(
			'partials/post-card.php',
			array(
				'post'            => buddynext_service( 'post_service' )->get( $post_id ),
				'current_user_id' => $this->author,
				'context'         => 'home',
			)
		);
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . (string) ob_get_clean() );
		libxml_clear_errors();
		return new \DOMXPath( $doc );
	}

	public function test_a_new_poll_card_hides_its_zeros_until_the_first_vote(): void {
		$post = (int) buddynext_service( 'post_service' )->create( $this->author, array( 'type' => 'poll', 'content' => 'Lunch?', 'options' => array( 'Soup', 'Salad' ) ) );
		$pct  = '//span[contains(@class, "bn-post-card__poll-pct")]';

		$fresh = $this->card( $post );
		$this->assertSame( 2, $fresh->query( $pct )->length );
		$this->assertSame( 2, $fresh->query( $pct . '[@hidden][@data-wp-bind--hidden="!state.pollHasVotes"]' )->length, 'No 0% before the first vote.' );
		$this->assertStringContainsString( 'Be the first to vote', $fresh->document->textContent );

		global $wpdb;
		$option = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_poll_options WHERE post_id = %d ORDER BY id LIMIT 1", $post ) );
		$this->assertTrue( ( new \BuddyNext\Feed\PollService() )->vote( $this->author, $post, $option ) );

		$voted = $this->card( $post );
		$this->assertSame( 0, $voted->query( $pct . '[@hidden]' )->length, 'The share shows once someone voted.' );
		$this->assertStringNotContainsString( 'Be the first to vote', $voted->document->textContent );
	}
}
