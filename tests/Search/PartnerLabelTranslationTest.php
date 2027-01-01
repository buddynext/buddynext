<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming.
/**
 * Labels the plugin prints for a stored word go through translation.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Tests\Support\JetonomyShadowTables;

/**
 * Search result badges.
 */
class PartnerLabelTranslationTest extends \WP_UnitTestCase {

	use JetonomyShadowTables;

	/**
	 * Render one result of a type with every text marked as translated.
	 *
	 * @param string $type  Object type.
	 * @param string $label Section label.
	 * @return string
	 */
	private function render( string $type, string $label ): string {
		$mark = static fn( string $text ): string => 'T:' . $text;
		add_filter( 'gettext_buddynext', $mark );
		ob_start();
		buddynext_get_template(
			'parts/search-result-section-generic.php',
			array(
				'items'       => array(
					array(
						'object_id' => 1,
						'title'     => 'Harbour walk',
						'content'   => '',
					),
				),
				'type'        => $type,
				'label'       => $label,
				'total_count' => 1,
			)
		);
		remove_filter( 'gettext_buddynext', $mark );
		return (string) ob_get_clean();
	}

	/**
	 * Every type our own partners add has a translated name on its badge.
	 *
	 * @dataProvider types
	 * @param string $type Object type.
	 * @param string $name English name.
	 */
	public function test_the_badge_of_our_partner_types_is_translated( string $type, string $name ): void {
		$this->assertStringContainsString( '>T:' . $name . '</span>', $this->render( $type, 'Section' ) );
	}

	/**
	 * Our partner types.
	 *
	 * @return array<int, array{0:string,1:string}>
	 */
	public static function types(): array {
		return array( array( 'discussion', 'Discussion' ), array( 'job', 'Job' ), array( 'listing', 'Listing' ), array( 'event', 'Event' ), array( 'course', 'Course' ) );
	}

	/**
	 * A type another plugin registers shows the label it gave, never its internal word.
	 */
	public function test_an_unknown_type_shows_the_label_it_was_given(): void {
		$html = $this->render( 'my_recipe', 'Rezepte' );
		$this->assertStringContainsString( '>Rezepte</span>', $html );
		$this->assertStringNotContainsString( '>My recipe<', $html );
	}

	/**
	 * The discussion badge links its topic, which reads the stand-in Jetonomy tables.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->create_jetonomy_shadow_tables();
	}

	/**
	 * Drop the stand-in Jetonomy tables.
	 */
	public function tear_down(): void {
		$this->drop_jetonomy_shadow_tables();
		parent::tear_down();
	}
}
