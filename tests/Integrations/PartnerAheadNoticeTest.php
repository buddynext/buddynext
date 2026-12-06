<?php
/**
 * When Integration Settings tells the owner a partner is ahead of its bridge.
 *
 * @package BuddyNext\Tests\Integrations
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Integrations;

use BuddyNext\Integrations\IntegrationRegistry;
use WP_UnitTestCase;

/**
 * Cards 10549328781 and 10549249872: a partner patch release (1.6.7 -> 1.6.8,
 * 1.8.3 -> 1.8.5) showed "Built for X" to the owner although nothing a bridge
 * uses changes in a patch. The owner notice waits for a newer minor or major;
 * `wp buddynext bridge-status --strict` stays exact for the release gate.
 */
class PartnerAheadNoticeTest extends WP_UnitTestCase {

	/**
	 * Patch releases stay quiet; minor and major releases are named.
	 *
	 * @return void
	 */
	public function test_only_a_newer_minor_or_major_is_ahead(): void {
		$this->assertFalse( IntegrationRegistry::partner_ahead( '1.6.8', '1.6.7' ), 'Patch release.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '1.8.6', '1.8.3' ), 'Patch release.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '1.8.3', '1.8.3' ), 'Same release.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '1.8.0', '1.8.3' ), 'Older release.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '2.1.0.1', '2.1.0' ), 'Hotfix build.' );
		$this->assertTrue( IntegrationRegistry::partner_ahead( '1.9.0', '1.8.6' ), 'Minor release.' );
		$this->assertTrue( IntegrationRegistry::partner_ahead( '1.10.0', '1.9.4' ), 'Two-digit minor.' );
		$this->assertTrue( IntegrationRegistry::partner_ahead( '2.0.0-beta1', '1.7.0' ), 'Major pre-release.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '', '1.7.0' ), 'Unknown version: no claim.' );
		$this->assertFalse( IntegrationRegistry::partner_ahead( '1.7.0', '' ), 'No tested version: no claim.' );
	}
}
