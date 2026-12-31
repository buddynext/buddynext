<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Characterisation test: PageRouter::default_slug() must return the same
 * values after the registry-sourced refactor as the legacy hardcoded map did.
 *
 * @package BuddyNext\Tests\Core
 * @since 1.0.4
 */

declare(strict_types=1);
namespace BuddyNext\Tests\Core;

use BuddyNext\Core\CoreHubs;
use BuddyNext\Core\HubRegistry;
use BuddyNext\Core\PageRouter;
use WP_UnitTestCase;

/**
 * Characterisation test for PageRouter::default_slug() registry sourcing.
 */
class HubDefaultSlugTest extends WP_UnitTestCase {

	/**
	 * The registry as it was, put back after each test.
	 *
	 * @var HubRegistry|null
	 */
	private ?HubRegistry $registry = null;

	/**
	 * Reset the shared registry singleton and populate it with core hubs
	 * so default_slug() has a clean, known state for every test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		// Reset the shared registry so prior tests cannot pollute it, then
		// populate the core hubs that default_slug() reads.
		$ref            = new \ReflectionProperty( HubRegistry::class, 'instance' );
		$this->registry = $ref->getValue();
		$ref->setValue( null, null );
		CoreHubs::register( HubRegistry::instance() );
	}

	/**
	 * Put the shared registry back, so later tests keep their hubs.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		( new \ReflectionProperty( HubRegistry::class, 'instance' ) )->setValue( null, $this->registry );
		parent::tearDown();
	}

	/**
	 * Every hub option and the two non-hub entries must return the same slug
	 * as the legacy hardcoded map.
	 *
	 * @return void
	 */
	public function test_registry_defaults_match_legacy_map(): void {
		$m = new \ReflectionMethod( PageRouter::class, 'default_slug' );
		$cases = array(
			'buddynext_slug_activity'        => 'activity',
			'buddynext_slug_people'          => 'members',
			'buddynext_slug_spaces'          => 'spaces',
			'buddynext_slug_messages'        => 'messages',
			'buddynext_slug_notifications'   => 'notifications',
			'buddynext_slug_auth'            => 'login',
			'buddynext_slug_onboarding'      => 'onboarding',
			'buddynext_slug_community_admin' => 'community-admin', // Registered hub; registry supplies the default.
		);
		foreach ( $cases as $opt => $expected ) {
			$this->assertSame( $expected, $m->invoke( null, $opt ), $opt );
		}
	}

	/**
	 * Before init the registry is empty. Themes still build login links then
	 * (the login_url filter), so core URLs must keep their default slug and log
	 * nothing (card 10435804553).
	 *
	 * @return void
	 */
	public function test_core_urls_resolve_before_the_registry_is_filled(): void {
		$ref = new \ReflectionProperty( HubRegistry::class, 'instance' );
		$ref->setValue( null, null );
		delete_option( 'buddynext_slug_auth' );

		$this->assertSame( home_url( '/login/' ), PageRouter::auth_url() );
		$this->assertSame( home_url( '/members/' ), PageRouter::hub_url( 'buddynext_slug_people', 'buddynext_page_people' ) );
	}

	/**
	 * An option no hub owns returns '' AND says so.
	 *
	 * This case used to sit in the map above expecting 'community'. PageRouter
	 * dropped that literal fallback when the registry became the only source of hub
	 * slugs - a fallback map is a second source of truth, and an unowned option is a
	 * caller bug rather than a hub that happens to live at /community/.
	 *
	 * Both halves are pinned here because either alone is the wrong contract:
	 * returning '' silently would hide the caller bug, and warning while still
	 * handing back a usable slug would let the caller carry on regardless.
	 *
	 * @return void
	 */
	public function test_an_option_no_hub_owns_returns_empty_and_warns(): void {
		$this->setExpectedIncorrectUsage( 'BuddyNext\\Core\\PageRouter::default_slug' );

		$m = new \ReflectionMethod( PageRouter::class, 'default_slug' );

		$this->assertSame( '', $m->invoke( null, 'buddynext_slug_unknown' ) );
	}
}
