<?php
/**
 * Integration Settings renders one table row per integration.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\IntegrationControlsAdmin;

/**
 * @covers \BuddyNext\Admin\IntegrationControlsAdmin
 */
class IntegrationControlsAdminTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'buddynext_integrations',
			static function ( array $items ): array {
				$items['qaint'] = array(
					'label'    => 'QA Integration',
					'has_nav'  => true,
					'has_feed' => true,
					'subtabs'  => array( 'one' => 'One', 'opt' => 'Option' ),
					'subtab_options' => array( 'opt' => 'An option card that needs Navigation.' ),
				);
				return $items;
			}
		);
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();
	}

	public function tear_down(): void {
		remove_all_filters( 'buddynext_integrations' );
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();
		parent::tear_down();
	}

	/**
	 * Each surface is a switch on its card, a missing surface says so, and
	 * the field names the save handler reads are unchanged.
	 */
	public function test_each_integration_is_one_row_with_a_switch_per_surface(): void {
		ob_start();
		( new IntegrationControlsAdmin() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="bn-int-card"', $html );
		$this->assertStringContainsString( 'name="nav[qaint]"', $html );
		$this->assertStringContainsString( 'name="feed[qaint]"', $html );
		$this->assertStringNotContainsString( 'name="search[qaint]"', $html, 'No search surface, so no search switch.' );
		$this->assertStringContainsString( 'Not offered by this integration.', $html, 'The missing surface says so.' );
		$this->assertStringContainsString( 'name="subtab[qaint][one]"', $html );
		$this->assertSame( 1, substr_count( $html, 'bn-int-card__title">QA Integration' ), 'One card per integration.' );
	}

	/**
	 * A row backed by an active Wbcom companion shows its bundled mark; an
	 * integration that declares no icon keeps the letter tile.
	 */
	public function test_row_shows_product_icon_or_letter(): void {
		add_filter(
			'buddynext_integrations',
			static function ( array $items ): array {
				$items['qafam'] = array( 'label' => 'QA Family', 'has_feed' => true );
				return $items;
			}
		);
		add_filter(
			'buddynext_companions',
			static fn( array $all ): array => array(
				'jetonomy' => array(
					'label'       => 'Jetonomy',
					'integration' => 'qafam',
					'detect'      => static fn(): bool => true,
				),
			) + $all
		);
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();

		ob_start();
		( new IntegrationControlsAdmin() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'assets/img/companions/jetonomy.svg', $html, 'First-party product shows its mark.' );
		$this->assertStringContainsString( '<span class="bn-int-tile" aria-hidden="true">Q</span>', $html, 'Unknown integration keeps the letter tile.' );
		$this->assertStringNotContainsString( 'style="background:', $html, 'No hashed colour tiles.' );
	}

	/**
	 * Post the Integration Settings form as an admin and return.
	 *
	 * @param array<string,mixed> $post Fields the browser would submit.
	 * @return void
	 */
	private function save_form( array $post ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST                = $post;
		$_POST['_wpnonce']    = wp_create_nonce( 'bn_integration_controls_save' );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		$stop                 = static function (): never {
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			( new IntegrationControlsAdmin() )->handle_save();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $stop );
		$_POST = array();
	}

	/**
	 * "Show in the main feed" is offered only to an integration that puts cards in the feed, saves both ways, and
	 * is not one of the places the card's master switch and Connected chip follow.
	 */
	public function test_the_main_feed_switch_belongs_to_integrations_with_cards(): void {
		$page = static function (): string {
			ob_start();
			( new IntegrationControlsAdmin() )->render_page();
			return (string) ob_get_clean();
		};
		$this->assertStringNotContainsString( 'name="main_feed[qaint]"', $page() );
		$this->assertStringContainsString( 'name="main_feed[blog]"', $page(), 'BuddyNext posts article cards itself, so their switch needs no partner.' );
		$this->save_form( array( 'nav' => array( 'qaint' => '1' ), 'feed' => array( 'qaint' => '1' ) ) );
		$this->assertFalse( get_option( 'buddynext_integration_qaint_main_feed' ), 'No cards, so nothing is stored.' );

		add_filter(
			'buddynext_integration_card_types',
			static fn( array $types ): array => $types + array( 'qacard' => array( 'label' => 'QA Card', 'icon' => 'link', 'integration' => 'qaint' ) )
		);
		$this->assertMatchesRegularExpression( '/<input[^>]*name="main_feed\[qaint\]"[^>]*>/', $page() );
		preg_match( '/<input[^>]*name="main_feed\[qaint\]"[^>]*>/', $page(), $input );
		$this->assertStringContainsString( 'checked', $input[0], 'On by default.' );
		$this->assertStringNotContainsString( 'data-bn-int-area-input', $input[0] );
		$this->assertStringContainsString( 'Cards: QA Card.', $page() );

		$this->save_form( array( 'nav' => array( 'qaint' => '1' ), 'feed' => array( 'qaint' => '1' ) ) );
		$this->assertFalse( buddynext_integration_enabled( 'qaint', 'main_feed' ) );
		$this->assertTrue( buddynext_integration_enabled( 'qaint', 'feed' ) );
		$this->save_form( array( 'feed' => array( 'qaint' => '1' ), 'main_feed' => array( 'qaint' => '1' ) ) );
		$this->assertTrue( buddynext_integration_enabled( 'qaint', 'main_feed' ) );
	}

	/**
	 * Navigation off, save, then on, save: the option card that was drawn disabled (and so not submitted) keeps its
	 * stored choice instead of being switched off.
	 *
	 * @return void
	 */
	public function test_turning_navigation_back_on_keeps_a_disabled_option_card(): void {
		update_option( 'buddynext_integration_qaint_subtab_opt', '1' );

		// Navigation turned off; the card was enabled (Navigation was on), so its box is submitted checked.
		$this->save_form( array( 'nav' => array(), 'feed' => array( 'qaint' => '1' ), 'subtab' => array( 'qaint' => array( 'one' => '1', 'opt' => '1' ) ) ) );
		$this->assertSame( '1', (string) get_option( 'buddynext_integration_qaint_subtab_opt' ), 'Switching Navigation off changed the option card.' );

		// Navigation turned back on; the card was drawn disabled, so the browser does not send it.
		$this->save_form( array( 'nav' => array( 'qaint' => '1' ), 'feed' => array( 'qaint' => '1' ), 'subtab' => array( 'qaint' => array( 'one' => '1' ) ) ) );
		$this->assertSame( '1', (string) get_option( 'buddynext_integration_qaint_subtab_opt' ), 'Turning Navigation back on silently switched the option card off.' );

		// With Navigation on the card is enabled again: unticking it is honoured.
		$this->save_form( array( 'nav' => array( 'qaint' => '1' ), 'feed' => array( 'qaint' => '1' ), 'subtab' => array( 'qaint' => array( 'one' => '1' ) ) ) );
		$this->assertSame( '0', (string) get_option( 'buddynext_integration_qaint_subtab_opt' ), 'An enabled card that is left unticked must switch off.' );
	}

	/**
	 * Navigation switched off in the browser disables the option card, so it is not submitted: the save keeps its
	 * stored choice rather than reading the missing box as off.
	 *
	 * @return void
	 */
	public function test_switching_navigation_off_keeps_the_option_card_the_browser_disabled(): void {
		update_option( 'buddynext_integration_qaint_subtab_opt', '1' );
		$this->save_form( array( 'nav' => array(), 'feed' => array( 'qaint' => '1' ), 'subtab' => array( 'qaint' => array( 'one' => '1' ) ) ) );
		$this->assertSame( '1', (string) get_option( 'buddynext_integration_qaint_subtab_opt' ) );
	}

	/**
	 * The option card carries what the screen needs to follow the Navigation switch live.
	 *
	 * @return void
	 */
	public function test_the_option_card_is_drawn_to_follow_navigation(): void {
		$render = static function (): string {
			ob_start();
			( new IntegrationControlsAdmin() )->render_page();
			return (string) ob_get_clean();
		};

		$html = $render();
		$this->assertMatchesRegularExpression( '/name="subtab\[qaint\]\[opt\]"[^>]*checked[^>]*data-bn-int-needs-nav data-bn-int-saved="1"/', $html, 'enabled, with its choice' );
		$this->assertStringContainsString( 'data-bn-int-nav-reason hidden>', $html, 'the reason is there, hidden' );
		$this->assertDoesNotMatchRegularExpression( '/name="subtab\[qaint\]\[one\]"[^>]*data-bn-int-needs-nav/', $html, 'a plain sub-tab does not follow it' );

		update_option( 'buddynext_integration_qaint_nav', '0' );
		$html = $render();
		$this->assertMatchesRegularExpression( '/name="subtab\[qaint\]\[opt\]"[^>]*disabled[^>]*data-bn-int-needs-nav data-bn-int-saved="1"/', $html, 'disabled, its stored choice kept for the switch back' );
		$this->assertStringContainsString( 'data-bn-int-nav-reason>', $html, 'the reason shows' );
	}

	/**
	 * An integration's own hint replaces the default Navigation help, escaped;
	 * Articles without Member Blog says what its switch governs.
	 */
	public function test_nav_hint_replaces_the_default_navigation_help(): void {
		add_filter(
			'buddynext_integrations',
			static function ( array $items ): array {
				$items['qahint'] = array(
					'label'    => 'QA Hint',
					'has_nav'  => true,
					'nav_hint' => 'Shows <b>the</b> composer tab.',
				);
				return $items;
			}
		);
		add_filter( 'buddynext_integrations', array( new \BuddyNext\Bridges\MemberBlogBridge(), 'register_integration' ), 20 );
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();

		ob_start();
		( new IntegrationControlsAdmin() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Shows &lt;b&gt;the&lt;/b&gt; composer tab.', $html, 'the hint is escaped' );
		$this->assertStringContainsString( 'Shows the Article tab in the feed composer.', $html, 'Articles without Member Blog says what its switch does' );
		$this->assertStringContainsString( 'Adds its tab to member menus.', $html, 'an integration without a hint keeps the default' );
	}
}
