<?php
/**
 * The integration notification contract: a plugin passes one payload as the
 * last argument of its own notification hook and BuddyNext shows it.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;
use BuddyNext\Notifications\IntegrationNotificationListener;
use BuddyNext\Notifications\NotificationMessageService;
use BuddyNext\Notifications\NotificationPrefCatalogue;

/**
 * @covers \BuddyNext\Notifications\IntegrationNotificationListener
 */
class IntegrationNotificationContractTest extends \WP_UnitTestCase {

	private int $recipient;
	private int $actor;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->recipient = self::factory()->user->create();
		$this->actor     = self::factory()->user->create( array( 'display_name' => 'Aisha' ) );
		add_filter( 'jetonomy_community_notification_types', array( $this, 'declare_types' ) );
	}

	/**
	 * Jetonomy has adopted the contract.
	 *
	 * @param array<string,mixed> $types Types.
	 * @return array<string,mixed>
	 */
	public function declare_types( array $types ): array {
		$types['reply_to_post'] = array(
			'label'      => 'Replies to your topics',
			'default_on' => true,
		);
		return $types;
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_community_notification_types' );
		remove_all_filters( 'jetonomy_community_notification_visible' );
		delete_option( 'buddynext_integration_jetonomy_nav' );
		parent::tear_down();
	}

	/**
	 * Fire Jetonomy's real hook: its seven existing arguments, then the payload.
	 *
	 * @param array<string,mixed> $overrides Payload overrides.
	 */
	private function fire( array $overrides = array() ): void {
		$payload = array_merge(
			array(
				'recipient_id'    => $this->recipient,
				'type'            => 'reply_to_post',
				'actor_id'        => $this->actor,
				'object_type'     => 'post',
				'object_id'       => 1153,
				'message'         => 'Aisha replied to "Welcome thread".',
				'message_grouped' => '{actor} and {others} replied to "Welcome thread".',
				'url'             => 'https://example.org/t/welcome/#reply-88',
				'group_key'       => 'reply_to_post_1153',
			),
			$overrides
		);
		do_action( 'jetonomy_notification_created', 991, $this->recipient, 'reply_to_post', 'post', 1153, 'legacy', 'https://example.org/legacy', $payload );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'jetonomy.reply_to_post'", $this->recipient ), ARRAY_A );
	}

	public function test_a_title_with_an_encoded_bracket_reads_as_typed_and_stays_text(): void {
		$this->fire(
			array(
				'message'         => 'Aisha replied to "QA &lt;3 & more &lt;b&gt;x&lt;/b&gt;" <b>now</b>.',
				'message_grouped' => '{actor} and {others} replied to "QA &lt;3".',
			)
		);
		$rows     = $this->rows();
		$composed = ( new NotificationMessageService() )->compose( $rows[0] );
		$this->assertSame( 'Aisha replied to "QA <3 & more <b>x</b>" now.', $composed['message'] );
		$this->assertStringContainsString( 'QA <3', json_decode( $rows[0]['data'], true )['message_grouped'] );

		$notif_row     = (object) $rows[0];
		$payload       = $composed;
		$render_avatar = static fn(): string => '';
		$time_ago      = static fn(): string => '';
		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/parts/notification-row.php';
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'QA &lt;3 &amp; more &lt;b&gt;x&lt;/b&gt;', $html, 'The bell row escapes the sentence.' );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
	}

	public function test_payload_as_last_argument_creates_one_namespaced_row(): void {
		$this->fire();
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'jetonomy_post', $rows[0]['object_type'] );
		$this->assertSame( 1153, (int) $rows[0]['object_id'] );

		$composed = ( new NotificationMessageService() )->compose( $rows[0] );
		$this->assertSame( 'Aisha replied to "Welcome thread".', $composed['message'] );
		$this->assertSame( 'https://example.org/t/welcome/#reply-88', $composed['url'] );
		$this->assertSame( 'Discussions', $composed['label'] );
	}

	/**
	 * A type declared with 'email' => true (or opted in by the filter) emails;
	 * an undeclared-email type stays bell-only.
	 *
	 * @return void
	 */
	public function test_email_opt_in_composes_an_email_from_the_plugins_words(): void {
		$sent = array();
		$grab = static function ( $id, $recipient, $data ) use ( &$sent ) {
			$sent[] = $data;
		};
		add_action( 'buddynext_notification_created', $grab, 1, 3 );

		$this->fire(
			array(
				'object_id' => 1201,
				'group_key' => '',
			)
		);
		$this->assertArrayNotHasKey( 'subject', end( $sent ), 'Bell-only by default.' );
		$catalogue = apply_filters( 'buddynext_notification_prefs_catalogue', array() );
		$this->assertFalse( $catalogue['jetonomy.reply_to_post']['can_email'] );

		$opt_in = static fn( $emails, $source, $slug ) => 'jetonomy' === $source && 'reply_to_post' === $slug ? true : $emails;
		add_filter( 'buddynext_notification_type_email', $opt_in, 10, 3 );
		$this->fire(
			array(
				'object_id' => 1202,
				'group_key' => '',
			)
		);
		remove_filter( 'buddynext_notification_type_email', $opt_in, 10 );
		remove_action( 'buddynext_notification_created', $grab, 1 );

		$last = end( $sent );
		$this->assertSame( 'Aisha replied to "Welcome thread".', $last['subject'] );
		$this->assertStringContainsString( 'https://example.org/t/welcome/#reply-88', $last['body_html'], 'body_html is the key EmailSender::send_now reads.' );
		add_filter( 'buddynext_notification_type_email', $opt_in, 10, 3 );
		$catalogue = apply_filters( 'buddynext_notification_prefs_catalogue', array() );
		remove_filter( 'buddynext_notification_type_email', $opt_in, 10 );
		$this->assertTrue( $catalogue['jetonomy.reply_to_post']['can_email'] );
		$this->assertSame( 'immediate', $catalogue['jetonomy.reply_to_post']['default_email_freq'], 'On by default once a type emails.' );
	}

	public function test_hook_without_payload_writes_nothing(): void {
		do_action( 'jetonomy_notification_created', 991, $this->recipient, 'reply_to_post', 'post', 1153, 'legacy', 'https://example.org/legacy' );
		$this->assertCount( 0, $this->rows() );
	}

	public function test_grouped_rows_use_the_plugins_grouped_sentence(): void {
		$this->fire();
		$second = self::factory()->user->create( array( 'display_name' => 'Ben' ) );
		$this->fire( array( 'actor_id' => $second ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 2, (int) $rows[0]['group_count'] );
		$composed = ( new NotificationMessageService() )->compose( $rows[0] );
		$this->assertSame( 'Ben and 1 other replied to "Welcome thread".', $composed['message'] );
	}

	/**
	 * A partner that sends no "X and N others" sentence: the row speaks about its newest event, so the
	 * person it names is its sender and leaves with their account.
	 *
	 * @return void
	 */
	public function test_a_shared_row_without_a_grouped_sentence_names_its_newest_person(): void {
		$plain = array( 'message_grouped' => '' );
		$this->fire( $plain );
		$ben = self::factory()->user->create( array( 'display_name' => 'Ben' ) );
		$this->fire( $plain + array( 'actor_id' => $ben, 'message' => 'Ben replied to "Welcome thread".', 'url' => 'https://example.org/t/welcome/#reply-89' ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( $ben, 2 ), array( (int) $rows[0]['sender_id'], (int) $rows[0]['group_count'] ) );
		$composed = ( new NotificationMessageService() )->compose( $rows[0] );
		$this->assertSame( array( 'Ben replied to "Welcome thread".', 'https://example.org/t/welcome/#reply-89' ), array( $composed['message'], $composed['url'] ) );

		// The partner's next version sends the sentence: the row it already has uses it.
		$cem = self::factory()->user->create( array( 'display_name' => 'Cem' ) );
		$this->fire( array( 'actor_id' => $cem, 'message' => 'Cem replied to "Welcome thread".' ) );
		$this->assertSame( 'Cem and 1 other replied to "Welcome thread".', ( new NotificationMessageService() )->compose( $this->rows()[0] )['message'] );

		( new \BuddyNext\Profile\MemberCleanupService() )->purge_user_relations( $cem );
		$this->assertCount( 1, $this->rows(), 'Ben is still in it.' );
		$this->assertStringNotContainsString( 'Cem', $this->rows()[0]['data'], 'The newest person leaves no name behind.' );

		wp_delete_user( $this->actor );
		$this->assertStringNotContainsString( 'Aisha', (string) wp_json_encode( $this->rows() ) );
	}

	public function test_dropped_for_self_and_block_but_not_for_hidden_tab(): void {
		$this->fire( array( 'actor_id' => $this->recipient ) );
		buddynext_service( 'blocks' )->block( $this->recipient, $this->actor );
		$this->fire();
		$this->assertCount( 0, $this->rows() );
		buddynext_service( 'blocks' )->unblock( $this->recipient, $this->actor );

		// Hiding the integration's tab only hides the tab; its notifications still arrive.
		update_option( 'buddynext_integration_jetonomy_nav', '0' );
		$this->fire();
		$this->assertCount( 1, $this->rows() );
	}

	public function test_plugin_answers_visibility_and_removal_deletes(): void {
		$this->fire();
		$service = buddynext_service( 'notifications' );
		$this->assertCount( 1, $this->contract_rows( $service->list_for_user( $this->recipient ) ) );

		add_filter(
			'jetonomy_community_notification_visible',
			static function ( array $visible, int $viewer, array $targets ): array {
				foreach ( $targets as $key => $target ) {
					$visible[ $key ] = 1153 !== $target['object_id'] || 'post' !== $target['object_type'];
				}
				return $visible;
			},
			10,
			3
		);
		$this->assertCount( 0, $this->contract_rows( $service->list_for_user( $this->recipient ) ) );

		do_action( 'jetonomy_community_notification_removed', 'post', 1153 );
		$this->assertCount( 0, $this->rows() );
	}

	/**
	 * A member reading the object in the plugin marks THEIR bell row read, and
	 * nobody else's (Basecamp 10375330894: a Jetonomy DM stayed unread in the
	 * bell after the member read the conversation).
	 *
	 * @return void
	 */
	public function test_read_marks_only_that_members_row(): void {
		global $wpdb;
		$other = self::factory()->user->create();
		$this->fire();
		$this->fire( array( 'recipient_id' => $other ) );
		$unread  = static function ( int $user ) use ( $wpdb ): int {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'jetonomy.reply_to_post' AND is_read = 0", $user ) );
		};
		$service = buddynext_service( 'notifications' );
		$this->assertSame( 1, $unread( $this->recipient ) );
		$this->assertSame( 1, $unread( $other ) );
		$badge      = $service->unread_count( $this->recipient );
		$bell       = $service->unseen_count( $this->recipient );
		$other_bell = $service->unseen_count( $other );

		do_action( 'jetonomy_community_notification_read', 'post', 1153, $this->recipient );

		$this->assertSame( 0, $unread( $this->recipient ), 'the reader' );
		$this->assertSame( 1, $unread( $other ), 'another recipient of the same object' );
		$this->assertSame( $badge - 1, $service->unread_count( $this->recipient ), 'the badge follows' );
		// The number on the bell is "new since last opened AND still unread": read at
		// its source, it leaves the bell at once; the other recipient's bell is untouched.
		$this->assertSame( $bell - 1, $service->unseen_count( $this->recipient ), 'the bell number drops' );
		$this->assertSame( $other_bell, $service->unseen_count( $other ) );

		// A read for an object with no row, or another object, changes nothing.
		do_action( 'jetonomy_community_notification_read', 'post', 999999, $other );
		$this->assertSame( 1, $unread( $other ) );
	}

	public function test_declared_types_get_a_section(): void {
		$this->assertTrue( IntegrationNotificationListener::adopted( 'jetonomy' ) );

		$catalogue = new NotificationPrefCatalogue();
		$all       = $catalogue->all();
		$this->assertSame( 'jetonomy', $all['jetonomy.reply_to_post']['group'] );
		$this->assertFalse( $all['jetonomy.reply_to_post']['can_email'] );
		$this->assertSame( 'Discussions', $catalogue->group_label( 'jetonomy' ) );

		$this->fire();
		$this->assertCount( 1, $this->rows() );
	}

	public function test_a_payload_is_ignored_until_the_plugin_declares_its_types(): void {
		remove_all_filters( 'jetonomy_community_notification_types' );
		$this->assertFalse( IntegrationNotificationListener::adopted( 'jetonomy' ) );
		$this->fire();
		$this->assertCount( 0, $this->rows() );
	}

	public function test_renotify_false_refreshes_the_row_quietly(): void {
		$sent = 0;
		$spy  = static function () use ( &$sent ): void {
			++$sent;
		};
		add_action( 'buddynext_notification_created', $spy );
		$this->fire(
			array(
				'renotify' => false,
				'message'  => 'Best week: 12 points.',
			)
		);
		$service = buddynext_service( 'notifications' );
		$service->mark_all_read( $this->recipient );
		$this->fire(
			array(
				'renotify' => false,
				'message'  => 'Best week: 30 points.',
			)
		);
		remove_action( 'buddynext_notification_created', $spy );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 1, $sent, 'The repeat must not alert again.' );
		$this->assertSame( 1, (int) $rows[0]['group_count'] );
		$this->assertSame( 1, (int) $rows[0]['is_read'], 'The repeat keeps the read state.' );
		$this->assertSame( 'Best week: 30 points.', json_decode( $rows[0]['data'], true )['message'] );
	}

	/**
	 * A bridge can regroup a payload so repeats refresh one row.
	 *
	 * The partner keys each event on its own object id (a certificate); the
	 * bridge knows they are the same thing (one course) and says so.
	 *
	 * @return void
	 */
	public function test_bridge_can_regroup_a_payload_into_one_row(): void {
		$regroup = static function ( array $payload, string $source ): array {
			if ( 'jetonomy' === $source ) {
				$payload['group_key'] = 'one_thing';
				$payload['renotify']  = false;
			}
			return $payload;
		};
		add_filter( 'buddynext_integration_notification_payload', $regroup, 10, 2 );
		$this->fire(
			array(
				'group_key' => 'object_1',
				'message'   => 'First issue.',
			)
		);
		$this->fire(
			array(
				'group_key' => 'object_2',
				'message'   => 'Second issue.',
			)
		);
		remove_filter( 'buddynext_integration_notification_payload', $regroup, 10 );

		$rows = $this->rows();
		$this->assertCount( 1, $rows, 'Two partner objects, one bell row.' );
		$this->assertSame( 'Second issue.', json_decode( $rows[0]['data'], true )['message'] );
	}

	/**
	 * @param array<string,mixed> $page list_for_user() result.
	 * @return array<int,array<string,mixed>>
	 */
	private function contract_rows( array $page ): array {
		$items = $page['items'] ?? $page;
		return array_values( array_filter( (array) $items, static fn( $r ) => 'jetonomy.reply_to_post' === ( $r['type'] ?? '' ) ) );
	}

	/**
	 * A work notice (a sale, a quiz to grade) reaches a reader who blocked the
	 * member it names, and stays listed and counted; a social one does not.
	 */
	public function test_a_block_hides_a_social_notice_but_never_a_work_one(): void {
		add_filter(
			'jetonomy_community_notification_types',
			static fn( array $types ): array => $types + array(
				'sale'  => array( 'label' => 'Sale', 'audience' => 'owner' ),
				'grade' => array( 'label' => 'To grade', 'work' => true ),
			)
		);
		buddynext_service( 'blocks' )->block( $this->recipient, $this->actor );

		$this->fire();
		$this->fire( array( 'type' => 'sale', 'group_key' => 'sale_1' ) );
		$this->fire( array( 'type' => 'grade', 'group_key' => 'grade_1' ) );

		$service = new \BuddyNext\Notifications\NotificationService();
		$types   = array_column( $service->list_for_user( $this->recipient )['items'], 'type' );
		sort( $types );
		$this->assertSame( array( 'jetonomy.grade', 'jetonomy.sale' ), $types );
		$this->assertSame( 2, $service->unread_count( $this->recipient ) );
	}
}
