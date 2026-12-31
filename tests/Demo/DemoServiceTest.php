<?php
/**
 * describe and the demo abilities: a demo built in steps is complete, quiet and dated in
 * the past, a second run adds nothing, and removing it leaves the site as it was.
 *
 * @package BuddyNext\Tests\Demo
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Demo;

use BuddyNext\Demo\DemoDataService;
use BuddyNext\Demo\DemoService;
use BuddyNext\Media\MediaClient;
use BuddyNext\Tests\Abilities\AbilityParityTestCase;

/**
 * @covers \BuddyNext\Demo\DemoService
 * @covers \BuddyNext\Demo\DemoDataService
 * @covers \BuddyNext\Demo\DemoController
 */
class DemoServiceTest extends AbilityParityTestCase {

	private const TABLES = array( 'bn_posts', 'bn_comments', 'bn_reactions', 'bn_poll_options', 'bn_poll_votes', 'bn_bookmarks', 'bn_shares', 'bn_follows', 'bn_connections', 'bn_spaces', 'bn_space_members', 'bn_space_categories', 'bn_profile_values', 'bn_hashtags', 'bn_post_hashtags', 'bn_hashtag_follows', 'bn_reports', 'bn_notifications', 'users' );

	/** The administrator. */
	private int $owner;

	/** Outside requests made while a test ran. */
	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();
		$this->owner = $this->admin();
		wp_set_current_user( $this->owner );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $url;
				return new \WP_Error( 'no_network', 'No network in this test.' );
			},
			10,
			3
		);
		reset_phpmailer_instance();
	}

	/** Rows per table. */
	private function counts(): array {
		global $wpdb;
		$counts = array();
		$media  = null === MediaClient::upload() ? array() : array( 'mvs_media_index', 'mvs_album_items', 'mvs_conversations', 'mvs_conversation_participants', 'mvs_messages', 'posts' );
		foreach ( array_merge( self::TABLES, $media ) as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" );
		}
		return $counts;
	}

	/** Run the background jobs in which WPMediaVerse clears a deleted member's messages and media. */
	private function run_media_cleanup(): void {
		$due = array( 'hook' => 'mvs_erase_user', 'status' => 'pending', 'per_page' => 50 );
		for ( $i = 0; $i < 10 && $ids = as_get_scheduled_actions( $due, 'ids' ); $i++ ) {
			foreach ( $ids as $id ) {
				\ActionScheduler::runner()->process_action( (int) $id, 'phpunit' );
			}
		}
	}

	/** Call seed-demo until it is done, as an AI client does. */
	private function build( array $input = array() ): array {
		$steps = array();
		do {
			$answer = $this->run_ability( $this->owner, 'buddynext/seed-demo', $input );
			$this->assertIsArray( $answer, is_wp_error( $answer ) ? $answer->get_error_message() : '' );
			$steps[] = $answer;
			$input   = array( 'step' => $answer['next_step'] );
			$this->assertLessThan( 30, count( $steps ) );
		} while ( null !== $answer['next_step'] );
		return $steps;
	}

	public function test_the_demo_comes_and_goes_without_a_trace(): void {
		global $wpdb;
		$before = $this->counts();

		$dry = $this->run_ability( $this->owner, 'buddynext/seed-demo', array( 'dry_run' => true ) );
		$this->assertSame( 12, $dry['counts']['members'] );
		$this->assertSame( $before, $this->counts() );

		$steps = $this->build();
		$state = $this->run_ability( $this->owner, 'buddynext/get-demo-state', array() );
		$this->assertTrue( $state['complete'] );
		foreach ( array( 'members', 'spaces', 'posts' ) as $kind ) {
			$this->assertSame( $dry['counts'][ $kind ], $state['counts'][ $kind ], $kind );
		}
		if ( null === MediaClient::upload() ) {
			$this->assertStringContainsString( 'WPMediaVerse', implode( ' ', end( $steps )['notes'] ) );
		} else {
			$this->assertSame( array( 12, 3, 6 ), array( $state['counts']['photos'], $state['counts']['albums'], $state['counts']['conversations'] ) );
		}

		$dates = $wpdb->get_row( "SELECT MIN(created_at) oldest, MAX(created_at) newest FROM {$wpdb->prefix}bn_posts", ARRAY_A );
		$this->assertLessThan( time() - 60 * DAY_IN_SECONDS, strtotime( $dates['oldest'] . ' UTC' ) );
		$this->assertLessThanOrEqual( time(), strtotime( $dates['newest'] . ' UTC' ) );
		$this->assertSame( 12, (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}bn_poll_votes" ) );

		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_email_log WHERE status = 'failed'" ), 'the owner is not told that email is broken' );

		// Every feature has something in it.
		$rows = static fn( string $sql ): int => (int) $wpdb->get_var( str_replace( 'bn_', $wpdb->prefix . 'bn_', $sql ) );
		$this->assertSame( null === MediaClient::upload() ? 1 : 2, $rows( 'SELECT COUNT(*) FROM bn_posts WHERE is_pinned = 1' ), 'one of the two is a photo' );
		$this->assertGreaterThan( 2, $rows( 'SELECT COUNT(*) FROM bn_comments c JOIN bn_comments q ON q.id = c.parent_id WHERE c.created_at > q.created_at' ) );
		$this->assertSame( 2, $rows( "SELECT COUNT(*) FROM bn_notifications WHERE type = 'bn.mention'" ) );
		$this->assertSame( 1, $rows( "SELECT COUNT(*) FROM bn_reports WHERE status = 'pending'" ) );
		$this->assertSame( 36, $rows( 'SELECT COUNT(*) FROM bn_hashtag_follows' ) );

		// A new owner opens no empty space, and nothing but their own greeting reads "just now".
		$demo_spaces = "space_id IN ( SELECT id FROM {$wpdb->prefix}bn_spaces WHERE slug <> 'open-discussion' )";
		$this->assertSame( 14, (int) $wpdb->get_var( "SELECT COUNT(DISTINCT space_id) FROM {$wpdb->prefix}bn_posts WHERE $demo_spaces" ) );
		$old = gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE status = 'active' AND joined_at > %s AND $demo_spaces", $old ) ) );
		$this->assertSame( array( '3', '7' ), array_map( 'strval', array( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE status = 'pending' AND $demo_spaces" ), $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE role = 'moderator' AND $demo_spaces" ) ) ) );
		$this->assertSame( array(), $this->requests );
		$this->assertCount( 0, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d", $this->owner ) ) );

		$full  = $this->counts();
		$again = $this->run_ability( $this->owner, 'buddynext/seed-demo', array() );
		$this->assertSame( array(), (array) $again['created'] );
		$this->assertStringContainsString( 'Already loaded', $again['notes'][0] );
		$this->assertSame( $full, $this->counts() );

		$this->assertWPError( $this->ability( $this->owner, 'buddynext/remove-demo' )->execute( array() ), 'Removing needs confirm.' );
		$removed = $this->run_ability( $this->owner, 'buddynext/remove-demo', array( 'confirm' => true ) );
		$this->assertFalse( $removed['present'] );
		$this->assertSame( 12, $removed['removed']['members'] );
		$this->run_media_cleanup();
		$this->assertSame( $before, $this->counts() );
	}

	public function test_people_take_part_and_keep_their_account(): void {
		$people = self::factory()->user->create_many( 3 );
		$before = $this->counts();
		$steps  = $this->build( array( 'people' => $people, 'kinds' => array( 'members' => 0, 'spaces' => 4, 'posts' => 5 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$state = ( new DemoService() )->state();
		$this->assertSame( array( 0, 4, 5 ), array( $state['counts']['members'], $state['counts']['spaces'], $state['counts']['posts'] ), wp_json_encode( array_column( $steps, 'notes' ) ) );
		$this->assertGreaterThan( $before['bn_follows'], $this->counts()['bn_follows'] );
		$this->assertSame( $before['bn_notifications'], $this->counts()['bn_notifications'], 'A real account got a notice.' );

		( new DemoService() )->remove();
		$this->run_media_cleanup();
		$this->assertSame( $before, $this->counts() );
	}

	public function test_an_interrupted_build_goes_on_without_doubles_and_can_be_removed(): void {
		$before = $this->counts();
		$first  = ( new DemoService() )->seed( array() );
		$this->assertSame( 'spaces', $first['next_step'] );
		$this->assertCount( 12, $first['created']['members'] );

		// The first call stopped before it could move on: the same step runs again.
		$record              = get_option( 'bn_demo_manifest' );
		$record['next_step'] = 'members';
		update_option( 'bn_demo_manifest', $record );
		$this->assertSame( array(), ( new DemoService() )->seed( array( 'step' => 'members' ) )['created'] );

		$wrong = ( new DemoService() )->seed( array( 'step' => 'albums' ) );
		$this->assertWPError( $wrong );
		( new DemoDataService() )->cleanup();
		$this->run_media_cleanup();
		$this->assertSame( $before, $this->counts() );
	}

	/**
	 * @dataProvider recipients
	 */
	public function test_no_demo_member_of_any_plugin_gets_mail( $to, bool $skipped ): void {
		$this->assertSame( $skipped ? true : null, \BuddyNext\Demo\DemoDataService::skip_demo_mail( null, array( 'to' => $to ) ) );
	}

	public static function recipients(): array {
		return array(
			'ours'               => array( 'a@buddynext-demo.invalid', true ),
			'another plugin'     => array( 'Demo <a@wb-gam-demo.invalid>', true ),
			'event guest'        => array( array( 'a@example.test' ), true ),
			'a member'           => array( 'a@example.com', false ),
			'one real among two' => array( 'a@x.invalid, b@example.com', false ),
			'looks like it'      => array( 'a@invalid.com', false ),
		);
	}

	public function test_wrong_input_adds_nothing(): void {
		$before = $this->counts();
		foreach ( array(
			array( 'kinds' => array( 'cars' => 2 ) ),
			array( 'kinds' => array( 'posts' => -1 ) ),
			array( 'kinds' => array( 'members' => 0 ) ),
			array( 'start_date' => 'soon' ),
			array( 'people' => array( 99999999 ) ),
			array( 'step' => 'posts' ),
		) as $input ) {
			$this->assertWPError( ( new DemoService() )->seed( $input ), wp_json_encode( $input ) );
		}
		$this->run_media_cleanup();
		$this->assertSame( $before, $this->counts() );
		$this->assertFalse( get_option( 'bn_demo_manifest' ) );
	}

	/** Card 10634795830: removing while a step is being built left what that step made. */
	public function test_a_removal_waits_for_the_build(): void {
		$this->build( array( 'kinds' => array( 'members' => 2, 'spaces' => 0, 'posts' => 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		global $wpdb;
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $wpdb->prefix . 'bn_demo' ) ) );

		wp_set_current_user( $this->owner );
		$busy = rest_do_request( new \WP_REST_Request( 'DELETE', '/buddynext/v1/admin/demo' ) );
		$this->assertSame( array( 409, 'buddynext_demo_busy' ), array( $busy->get_status(), $busy->get_data()['code'] ) );
		$this->assertTrue( ( new DemoService() )->state()['present'] );

		$other->close();
		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'DELETE', '/buddynext/v1/admin/demo' ) )->get_status() );
		$this->assertFalse( ( new DemoService() )->state()['present'] );
	}

	public function test_a_content_pack_words_the_demo(): void {
		add_filter(
			'wbcom_demo_content',
			static function ( $own, $product, $profile ) {
				if ( 'buddynext' === $product && 'bakery' === ( $profile['business'] ?? '' ) ) {
					$own['posts'] = array( array( 'content' => 'Fresh sourdough at seven.' ) );
				}
				return $own;
			},
			10,
			3
		);
		$this->build( array( 'profile' => array( 'business' => 'bakery' ), 'kinds' => array( 'members' => 2, 'spaces' => 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		global $wpdb;
		$this->assertSame( array( 'Fresh sourdough at seven.' ), $wpdb->get_col( "SELECT content FROM {$wpdb->prefix}bn_posts WHERE type = 'text'" ) );
	}

	public function test_describe_names_the_kinds_and_settings_groups(): void {
		$about = $this->run_ability( $this->owner, 'buddynext/describe', array() );
		$this->assertSame( 'BuddyNext', $about['name'] );
		$this->assertContains( 'members', array_column( $about['demo_kinds'], 'id' ) );
		$this->assertContains( 'registration', array_column( $about['settings_sections'], 'id' ) );
		$viewer = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( 'describe', 'get-demo-state', 'seed-demo' ) as $ability ) {
			$this->assertWPError( $this->run_ability( $viewer, 'buddynext/' . $ability, array() ) );
		}
		$this->assertWPError( $this->run_ability( $viewer, 'buddynext/remove-demo', array( 'confirm' => true ) ) );
	}
}
