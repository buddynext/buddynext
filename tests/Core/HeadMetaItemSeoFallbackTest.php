<?php
/**
 * An item with no description or image of its own (a hashtag page) hands Yoast and Rank Math the same
 * community description and site image BuddyNext prints without an SEO plugin; the owner's default image
 * set in the SEO plugin wins over BuddyNext's.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;

/**
 * @covers \BuddyNext\Core\HeadMeta::emit
 * @covers \BuddyNext\Core\HeadMeta::site_description
 */
class HeadMetaItemSeoFallbackTest extends \WP_UnitTestCase {

	private const HOOKS = array( 'wpseo_metadesc', 'rank_math/frontend/description', 'wpseo_add_opengraph_additional_images', 'rank_math/opengraph/facebook/add_additional_images', 'rank_math/opengraph/facebook/image', 'buddynext_head_meta_image' );

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
		array_map( 'remove_all_filters', self::HOOKS );
		update_option( 'buddynext_description', 'A community for weekend hikers.' );
		add_filter( 'buddynext_head_meta_image', static fn(): string => 'https://example.org/site-icon.png' );
	}

	public function tear_down(): void {
		HeadMeta::reset();
		array_map( 'remove_all_filters', self::HOOKS );
		delete_option( 'buddynext_description' );
		delete_option( 'wpseo_social' );
		delete_option( 'rank-math-options-titles' );
		parent::tear_down();
	}

	private function emit_hashtag(): void {
		HeadMeta::emit(
			array(
				'url'   => home_url( '/activity/hashtag/hiking/' ),
				'title' => '#hiking',
				'item'  => true,
			)
		);
	}

	/** A stand-in for Yoast's image container. */
	private function yoast_images(): object {
		return new class() {
			/** @var string[] */
			public array $urls = array();
			public function has_images(): bool {
				return array() !== $this->urls;
			}
			public function add_image_by_url( string $url ): void {
				$this->urls[] = $url;
			}
		};
	}

	/** A stand-in for Rank Math's image list: add_image() takes its URL from the image filter. */
	private function rank_math_images(): object {
		return new class() {
			/** @var string[] */
			public array $urls = array();
			public function has_images(): bool {
				return array() !== $this->urls;
			}
			public function add_image(): void {
				$url = (string) apply_filters( 'rank_math/opengraph/facebook/image', '' );
				if ( '' !== $url ) {
					$this->urls[] = $url;
				}
			}
		};
	}

	public function test_an_item_with_no_description_hands_over_the_community_description(): void {
		$this->emit_hashtag();
		$this->assertSame( 'A community for weekend hikers.', apply_filters( 'wpseo_metadesc', '' ) );
		$this->assertSame( 'A community for weekend hikers.', apply_filters( 'rank_math/frontend/description', '' ) );
	}

	public function test_an_item_with_no_image_hands_over_the_site_image(): void {
		$this->emit_hashtag();

		$yoast = $this->yoast_images();
		apply_filters( 'wpseo_add_opengraph_additional_images', $yoast );
		$this->assertSame( array( 'https://example.org/site-icon.png' ), $yoast->urls );

		$rank_math = $this->rank_math_images();
		do_action( 'rank_math/opengraph/facebook/add_additional_images', $rank_math );
		$this->assertSame( array( 'https://example.org/site-icon.png' ), $rank_math->urls );
	}

	public function test_the_owners_default_image_in_the_seo_plugin_wins(): void {
		update_option( 'wpseo_social', array( 'og_default_image_id' => 42 ) );
		update_option( 'rank-math-options-titles', array( 'open_graph_image_id' => 42 ) );
		$this->emit_hashtag();

		$yoast = $this->yoast_images();
		apply_filters( 'wpseo_add_opengraph_additional_images', $yoast );
		$this->assertSame( array(), $yoast->urls );

		$rank_math = $this->rank_math_images();
		do_action( 'rank_math/opengraph/facebook/add_additional_images', $rank_math );
		$this->assertSame( array(), $rank_math->urls );
	}

	public function test_a_card_the_seo_plugin_already_filled_is_left_alone(): void {
		$this->emit_hashtag();
		$yoast = $this->yoast_images();
		$yoast->add_image_by_url( 'https://example.org/hub-cover.jpg' );
		apply_filters( 'wpseo_add_opengraph_additional_images', $yoast );
		$this->assertSame( array( 'https://example.org/hub-cover.jpg' ), $yoast->urls );
	}
}
