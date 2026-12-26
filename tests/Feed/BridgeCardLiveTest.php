<?php
/**
 * A bridge card shows live facts and buttons, for old and new cards alike.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Feed\IntegrationActivity;

/**
 * @covers \BuddyNext\Feed\IntegrationActivity::prime_live
 * @covers \BuddyNext\Feed\IntegrationActivity::actions
 * @covers \BuddyNext\Feed\IntegrationActivity::enrich_item
 * @covers \BuddyNext\Feed\IntegrationActivity::render_bridge_card
 */
class BridgeCardLiveTest extends \WP_UnitTestCase {

	/**
	 * Register a card type and clear the per-request live answers.
	 */
	public function set_up(): void {
		parent::set_up();
		$prop = new \ReflectionProperty( IntegrationActivity::class, 'live' );
		$prop->setValue( null, array() );
		add_filter(
			'buddynext_integration_card_types',
			static fn( array $t ): array => $t + array(
				'widget' => array(
					'label' => 'Widget',
					'icon'  => 'link',
				),
			)
		);
	}

	/**
	 * Render a card the way the post body does.
	 *
	 * @param int   $id        Post id.
	 * @param array $link_meta Stored link meta.
	 * @return string
	 */
	private function render( int $id, array $link_meta ): string {
		return IntegrationActivity::render_bridge_card(
			array(
				'bn_post_id'   => $id,
				'bn_post_type' => 'widget',
				'link_preview' => array(
					'url'   => 'https://example.test/w/' . $id,
					'title' => 'Widget ' . $id,
				),
				'link_meta'    => $link_meta,
			)
		);
	}

	/**
	 * Buttons: at most two, real addresses, the first is the main one.
	 */
	public function test_actions_are_cleaned_and_capped(): void {
		$out = IntegrationActivity::actions(
			array(
				array(
					'label' => '<b>Open</b>',
					'url'   => 'https://example.test/a',
				),
				array(
					'label' => 'Bad',
					'url'   => 'javascript:alert(1)',
				),
				array(
					'label' => '',
					'url'   => 'https://example.test/empty',
				),
				array(
					'label' => str_repeat( 'x', 50 ),
					'url'   => 'https://example.test/b',
				),
				array(
					'label' => 'Third',
					'url'   => 'https://example.test/c',
				),
			)
		);
		$this->assertCount( 2, $out );
		$this->assertSame( 'Open', $out[0]['label'] );
		$this->assertSame( 30, mb_strlen( $out[1]['label'] ) );
	}

	/**
	 * A card with no live answer and no actions renders exactly as it did: no button row.
	 */
	public function test_old_card_renders_as_before(): void {
		$html = $this->render(
			1,
			array(
				'facts' => array(
					array(
						'icon' => 'tag',
						'text' => 'Stored fact',
					),
				),
			)
		);
		$this->assertStringContainsString( 'Stored fact', $html );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-actions', $html );
	}

	/**
	 * A page is asked once per type, the answer wins over the stored facts, and an unanswered card keeps its own.
	 */
	public function test_live_answer_wins_and_the_page_is_one_call(): void {
		$calls = 0;
		add_filter(
			'buddynext_card_live',
			static function ( array $answers, string $type, array $cards ) use ( &$calls ): array {
				++$calls;
				$answers[10] = array(
					'facts'   => array(
						array(
							'icon' => 'tag',
							'text' => 'Live fact',
						),
					),
					'actions' => array(
						array(
							'label' => 'Open widget',
							'url'   => 'https://example.test/open',
						),
						array(
							'label' => 'Preview',
							'url'   => 'https://example.test/preview',
						),
					),
				);
				return $answers;
			},
			10,
			3
		);

		$stored = array(
			'facts' => array(
				array(
					'icon' => 'tag',
					'text' => 'Stored fact',
				),
			),
		);
		IntegrationActivity::prime_live(
			array(
				array(
					'id'        => 10,
					'type'      => 'widget',
					'link_meta' => $stored,
				),
				array(
					'id'        => 11,
					'type'      => 'widget',
					'link_meta' => wp_json_encode( $stored ),
				),
				array(
					'id'   => 12,
					'type' => 'text',
				),
			),
			0
		);

		$this->assertSame( 1, $calls, 'One call for the whole page of widget cards.' );

		$live = $this->render( 10, $stored );
		$this->assertStringContainsString( 'Live fact', $live );
		$this->assertStringNotContainsString( 'Stored fact', $live );
		$this->assertStringContainsString( 'Open widget', $live );
		$this->assertStringContainsString( 'data-variant="primary"', $live );
		$this->assertSame( 1, substr_count( $live, 'data-variant="primary"' ), 'Only the first button is the main one.' );
		$this->assertSame( 1, substr_count( $live, 'data-variant="secondary"' ) );

		$unanswered = $this->render( 11, $stored );
		$this->assertStringContainsString( 'Stored fact', $unanswered );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-actions', $unanswered );
	}

	/**
	 * REST carries the same facts and buttons the page shows.
	 */
	public function test_rest_item_carries_the_card(): void {
		add_filter(
			'buddynext_card_actions',
			static fn( array $a ): array => array(
				array(
					'label' => 'Go',
					'url'   => 'https://example.test/go',
				),
			)
		);
		$item = IntegrationActivity::enrich_item(
			array(
				'id'        => 20,
				'type'      => 'widget',
				'link_meta' => array(
					'facts' => array(
						array(
							'icon' => '',
							'text' => 'From REST',
						),
					),
				),
			),
			0
		);
		$this->assertSame( 'From REST', $item['card']['facts'][0]['text'] );
		$this->assertSame( 'Go', $item['card']['actions'][0]['label'] );

		$plain = IntegrationActivity::enrich_item(
			array(
				'id'   => 21,
				'type' => 'text',
			),
			0
		);
		$this->assertArrayNotHasKey( 'card', $plain );
	}

	/**
	 * A button that goes where the title goes is never drawn; one that goes elsewhere is.
	 */
	public function test_a_button_to_the_titles_own_address_is_dropped(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_id'   => 30,
				'bn_post_type' => 'widget',
				'link_preview' => array(
					'url'   => 'https://example.test/w/30/#anchor',
					'title' => 'Widget',
				),
				'link_meta'    => array(
					'actions' => array(
						array(
							'label' => 'Open',
							'url'   => 'https://example.test/w/30',
						),
						array(
							'label' => 'Download',
							'url'   => 'https://example.test/w/30/file',
						),
					),
				),
			)
		);
		$this->assertStringNotContainsString( '>Open<', $html );
		$this->assertStringContainsString( '>Download<', $html );
		$this->assertSame( 1, substr_count( $html, 'data-variant="primary"' ), 'The one action left is the main one.' );
	}

	/**
	 * A button to the title's own address is left out before the cut to two, so the third button still shows.
	 */
	public function test_a_third_button_shows_when_one_of_the_first_two_repeats_the_title(): void {
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_id'   => 31,
				'bn_post_type' => 'widget',
				'link_preview' => array(
					'url'   => 'https://example.test/w/31/',
					'title' => 'Widget',
				),
				'link_meta'    => array(
					'actions' => array(
						array(
							'label' => 'Open',
							'url'   => 'https://example.test/w/31/',
						),
						array(
							'label' => 'Apply',
							'url'   => 'https://example.test/w/31/apply/',
						),
						array(
							'label' => 'Download',
							'url'   => 'https://example.test/w/31/file',
						),
					),
				),
			)
		);
		$this->assertStringNotContainsString( '>Open<', $html );
		$this->assertStringContainsString( '>Apply<', $html );
		$this->assertStringContainsString( '>Download<', $html );
	}

	/**
	 * A live answer may name a better title and the right destination; a button to the old address then survives.
	 */
	public function test_a_live_title_and_address_replace_the_stored_ones(): void {
		add_filter(
			'buddynext_card_live',
			static function ( array $answers, string $type, array $cards ): array {
				foreach ( array_keys( $cards ) as $id ) {
					$answers[ $id ] = array(
						'title'   => 'Better title',
						'text'    => 'Better text',
						'url'     => 'https://example.test/course/1/',
						'actions' => array(
							array(
								'label' => 'View certificate',
								'url'   => 'https://example.test/verify/abc/',
							),
						),
					);
				}
				return $answers;
			},
			10,
			3
		);
		$stored = array( 'url' => 'https://example.test/verify/abc/' );
		IntegrationActivity::prime_live(
			array(
				array(
					'id'        => 40,
					'type'      => 'widget',
					'link_meta' => $stored,
				),
			),
			0
		);

		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_id'   => 40,
				'bn_post_type' => 'widget',
				'link_preview' => array(
					'url'   => 'https://example.test/verify/abc/',
					'title' => 'Old title',
				),
				'link_meta'    => $stored,
			)
		);

		$this->assertStringContainsString( 'Better title', $html );
		$this->assertStringNotContainsString( 'Old title', $html );
		$this->assertStringContainsString( 'Better text', $html );
		$this->assertStringContainsString( 'href="https://example.test/course/1/"', $html );
		$this->assertStringContainsString( '>View certificate<', $html, 'Different from the title now, so it stays.' );
	}

	/**
	 * The REST card names the object the bridge answered for, so an app routes without parsing URLs.
	 * Old code dropped object_type/object_id from the card.
	 */
	public function test_rest_card_names_the_object_the_bridge_answered_for(): void {
		add_filter(
			'buddynext_card_live',
			static fn( array $answers, string $type, array $cards ): array => 'widget' === $type
				? array(
					40 => array(
						'object_type' => 'widget',
						'object_id'   => (int) $cards[40]['widget_id'],
					),
				)
				: $answers,
			10,
			3
		);
		$items = array(
			array(
				'id'        => 40,
				'type'      => 'widget',
				'link_meta' => array( 'widget_id' => 9 ),
			),
			array(
				'id'        => 41,
				'type'      => 'widget',
				'link_meta' => array(),
			),
		);
		IntegrationActivity::prime_live( $items, 0 );

		$named = IntegrationActivity::enrich_item( $items[0], 0 )['card'];
		$this->assertSame( 'widget', $named['object_type'] );
		$this->assertSame( 9, $named['object_id'] );

		$unnamed = IntegrationActivity::enrich_item( $items[1], 0 )['card'];
		$this->assertNull( $unnamed['object_type'], 'No answer: no object, the app opens the web link.' );
		$this->assertNull( $unnamed['object_id'] );
	}

	/**
	 * A clip the bridge answered for carries what plays it; a card without one carries no `media`.
	 */
	public function test_rest_card_carries_the_playable_clip(): void {
		add_filter(
			'buddynext_card_live',
			static fn( array $answers, string $type ): array => 'widget' === $type
				? array(
					50 => array(
						'media' => array(
							'kind'     => 'video',
							'src'      => 'https://example.test/clip.mp4',
							'poster'   => 'https://example.test/clip.jpg',
							'duration' => 12,
						),
					),
					51 => array(
						'media' => array(
							'kind' => 'file',
							'src'  => 'https://example.test/doc.pdf',
						),
					),
				)
				: $answers,
			10,
			2
		);
		$items = array(
			array(
				'id'   => 50,
				'type' => 'widget',
			),
			array(
				'id'   => 51,
				'type' => 'widget',
			),
		);
		IntegrationActivity::prime_live( $items, 0 );

		$clip = IntegrationActivity::enrich_item( $items[0], 0 )['card'];
		$this->assertSame(
			array(
				'kind'     => 'video',
				'src'      => 'https://example.test/clip.mp4',
				'poster'   => 'https://example.test/clip.jpg',
				'duration' => 12,
			),
			$clip['media']
		);
		$this->assertArrayNotHasKey( 'media', IntegrationActivity::enrich_item( $items[1], 0 )['card'], 'Only video and audio play in a card.' );
	}

	/**
	 * A viewer locked out of a members-only card gets no live answer: no clip, no title, no address.
	 */
	public function test_a_locked_card_carries_no_live_answer(): void {
		add_filter(
			'buddynext_card_live',
			static fn( array $answers, string $type ): array => 'widget' === $type
				? array(
					60 => array(
						'title' => 'Members clip',
						'media' => array(
							'kind' => 'video',
							'src'  => 'https://example.test/members.mp4',
						),
					),
				)
				: $answers,
			10,
			2
		);
		$item = array(
			'id'   => 60,
			'type' => 'widget',
		);
		IntegrationActivity::prime_live( array( $item ), 0 );

		$locked = IntegrationActivity::enrich_item( $item + array( 'is_locked' => true ), 0 );
		$this->assertArrayNotHasKey( 'card', $locked, 'The playable src must not reach a locked viewer.' );
		$this->assertSame( 'https://example.test/members.mp4', IntegrationActivity::enrich_item( $item, 0 )['card']['media']['src'], 'Unlocked, the same card plays.' );
	}
}
