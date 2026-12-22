<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Erasing one member keeps the alert "X and N others" for the others, without the member's name.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Notifications\NotificationService;
use BuddyNext\Profile\MemberCleanupService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Notifications\NotificationService::remove_person
 */
class MemberPurgeGroupedAlertsTest extends WP_UnitTestCase {

	/**
	 * The host's only bell row, or null.
	 *
	 * @param int $host Recipient.
	 * @return array<string,mixed>|null
	 */
	private function row( int $host ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d", $host ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Four people in one row; the newest, the first, and at last everybody is erased.
	 */
	public function test_a_grouped_alert_stays_for_the_people_who_are_left(): void {
		$service = new NotificationService();
		$host    = self::factory()->user->create();
		$people  = array();
		foreach ( array( 'Rone', 'Anna', 'Berta', 'Rfour' ) as $i => $name ) {
			$people[ $name ] = self::factory()->user->create( array( 'display_name' => $name ) );
			$service->create(
				array(
					'recipient_id' => $host,
					'sender_id'    => $people[ $name ],
					'type'         => 'suite.events',
					'object_type'  => 'evnm_event',
					'object_id'    => 9,
					'group_key'    => 'evnm-rsvp-9',
					'data'         => array(
						'message'         => $name . ' is going to Picnic',
						'message_single'  => '{actor} is going to Picnic',
						'message_grouped' => '{actor} and {others} are going to Picnic',
					),
				)
			);
		}
		$this->assertSame( 4, (int) $this->row( $host )['group_count'] );
		$this->assertStringContainsString( 'Rone', $this->row( $host )['data'] );

		$cleanup = new MemberCleanupService();
		$cleanup->purge_user_relations( $people['Rfour'] );
		$row = $this->row( $host );
		$this->assertNotNull( $row, 'The other three still go.' );
		$this->assertSame( array( $people['Berta'], 3, 9 ), array( (int) $row['sender_id'], (int) $row['group_count'], (int) $row['object_id'] ) );

		$cleanup->purge_user_relations( $people['Rone'] );
		$row = $this->row( $host );
		$this->assertSame( array( $people['Berta'], 2 ), array( (int) $row['sender_id'], (int) $row['group_count'] ) );
		$this->assertStringNotContainsString( 'Rone', $row['data'], 'No trace of the first person.' );
		$this->assertSame( 1, $service->unread_count( $host ) );

		$cleanup->purge_user_relations( $people['Berta'] );
		$this->assertSame( array( $people['Anna'], 1 ), array( (int) $this->row( $host )['sender_id'], (int) $this->row( $host )['group_count'] ) );
		$cleanup->purge_user_relations( $people['Anna'] );
		$this->assertNull( $this->row( $host ), 'Nobody is left.' );
	}
}
