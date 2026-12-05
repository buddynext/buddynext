<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * An add-on can tag a Features row, and the retired Campaigns > AI Feed tab is no longer placed.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\AdminHub;
use BuddyNext\Core\FeatureRegistry;

/**
 * @coversNothing
 */
class FeatureTagAndAiTabTest extends \WP_UnitTestCase {

	public function test_a_tag_from_the_labels_filter_reaches_the_row(): void {
		add_filter(
			'buddynext_features',
			static function ( array $c ): array {
				$c['tagged-demo'] = array(
					'slug'       => 'tagged-demo',
					'tier'       => 'opt_in',
					'group'      => 'demo',
					'depends_on' => array(),
				);
				return $c;
			}
		);
		add_filter(
			'buddynext_feature_labels',
			static function ( array $l ): array {
				$l['tagged-demo'] = array(
					'label'       => 'Demo',
					'description' => 'Demo row.',
					'tag'         => array(
						'text' => 'Uses AI key',
						'tone' => 'warn',
					),
				);
				return $l;
			}
		);
		$groups = ( new FeatureRegistry() )->by_group();
		$this->assertSame( 'Uses AI key', $groups['demo'][0]['tag']['text'] );
	}

	public function test_the_ai_feed_tab_is_no_longer_placed(): void {
		$map = (array) ( new \ReflectionClass( AdminHub::class ) )->getConstant( 'TAB_PLACEMENT' );
		$this->assertArrayNotHasKey( 'growth:ai-feed', $map );
	}
}
