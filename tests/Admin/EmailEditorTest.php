<?php
/**
 * Tests for the BuddyNext Email Template Editor.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\EmailEditor;

/**
 * Verifies the email editor catalogue and save/reset logic.
 *
 * @covers \BuddyNext\Admin\EmailEditor
 */
class EmailEditorTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var EmailEditor
	 */
	private EmailEditor $editor;

	/**
	 * DB table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Set up before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->editor = new EmailEditor();
		$this->table  = $wpdb->prefix . 'bn_email_templates';

		// The table name is built from $wpdb->prefix, not user input. A one-line ignore does
		// not work here: it covers only the next line, and the violation is reported on the
		// SQL string itself. An ignore placed INSIDE the SQL is just SQL, so PHPCS never sees it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$this->table} (
				id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				type         VARCHAR(100) NOT NULL UNIQUE,
				subject      TEXT NOT NULL,
				preview_text TEXT NOT NULL,
				body_html    LONGTEXT NOT NULL,
				enabled      TINYINT(1) NOT NULL DEFAULT 1,
				created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id)
			) {$wpdb->get_charset_collate()}"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Clean up table after each test.
	 */
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down();
	}

	// ── Catalogue ─────────────────────────────────────────────────────────────

	/**
	 * The catalogue returns the six template categories. Jetonomy "Forum Reply"
	 * (bug #10062150983) and Gamification (card 10344441224) were removed: BN
	 * never emails on a partner's behalf; Jetonomy and WB Gamification own them.
	 */
	public function test_catalogue_has_six_categories(): void {
		$catalogue = $this->editor->get_catalogue();
		$this->assertCount( 6, $catalogue );
	}

	/**
	 * The catalogue includes the bn.new_follower template.
	 */
	public function test_catalogue_contains_new_follower(): void {
		$catalogue = $this->editor->get_catalogue();
		$found     = false;
		foreach ( $catalogue as $templates ) {
			if ( isset( $templates['bn.new_follower'] ) ) {
				$found = true;
				break;
			}
		}
		$this->assertTrue( $found );
	}

	/**
	 * The catalogue includes all 28 templates across the seven categories.
	 *
	 * Was 29, then 28, now 40.
	 *
	 * bn.connection_declined was retired at 29->28: nothing ever created that
	 * notification, so the owner was being offered an email to customise that could
	 * never send. An email in this catalogue must have a sender behind it.
	 *
	 * 28->40 is the same rule applied in the other direction. Twelve emailable
	 * notification types had NO template, so they could not send at all - every
	 * moderation message among them - and they are now here so an owner can edit
	 * them and the installer can seed them. A thirteenth,
	 * bn.unsuspension_confirmation, was renamed rather than added: it was seeded and
	 * editable and nothing ever sent it, while bn.user_unsuspended - the type that
	 * actually fires when a suspension is lifted - had no template. Same message,
	 * two names, each missing the other half. A rename does not move this count,
	 * which is why 12 additions take 28 to 40.
	 */
	public function test_catalogue_has_all_templates(): void {
		$catalogue = $this->editor->get_catalogue();
		$total     = 0;
		foreach ( $catalogue as $templates ) {
			$total += count( $templates );
		}
		// 37: the two reaction templates went when reactions became bell-only.
		// 38: the sub-space moved to the top level notice (1.3.3).
		$this->assertSame( 38, $total );
	}

	/**
	 * Each catalogue entry has the required keys, and each email has ONE default:
	 * the seed list's wording, or the catalogue's when the seed list does not name
	 * the type. Two sources drifted (card 10435746911): the catalogue's welcome copy
	 * linked to the login page while the email sent linked to the site home.
	 */
	public function test_each_template_has_required_keys(): void {
		$seeds = array();
		foreach ( \BuddyNext\Core\Installer::email_template_seeds() as $seed ) {
			$seeds[ $seed['type'] ] = $seed;
		}

		$catalogue = $this->editor->get_catalogue();
		foreach ( $catalogue as $templates ) {
			foreach ( $templates as $slug => $def ) {
				$this->assertArrayHasKey( 'name', $def, "Template {$slug} missing 'name'" );
				$this->assertArrayHasKey( 'trigger', $def, "Template {$slug} missing 'trigger'" );
				$this->assertArrayHasKey( 'tokens', $def, "Template {$slug} missing 'tokens'" );
				$this->assertNotSame( '', (string) ( $seeds[ $slug ]['subject'] ?? '' ), "Template {$slug} has no default subject" );
				$this->assertNotSame( '', (string) ( $seeds[ $slug ]['body_html'] ?? '' ), "Template {$slug} has no default body" );
				if ( isset( $def['body'] ) ) {
					$this->assertSame( wpautop( (string) $def['body'] ), $seeds[ $slug ]['body_html'], "Template {$slug} carries wording the seed list overrides" );
				}
			}
		}
	}

	/**
	 * A test send fills every token the shipped templates carry. An unfilled one
	 * reaches the owner as raw {{braces}} and the template reads as broken.
	 */
	public function test_send_test_fills_every_shipped_token(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sent = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short, array $atts ) use ( &$sent ) {
				$sent[] = (string) $atts['subject'] . ' ' . (string) $atts['message'];
				return true;
			},
			10,
			2
		);

		$raw = array();
		foreach ( $this->editor->get_catalogue() as $templates ) {
			foreach ( array_keys( $templates ) as $slug ) {
				$sent = array();
				$this->editor->send_test( (string) $slug, 'owner@example.org' );
				if ( preg_match_all( '/\{\{[a-z_]+\}\}/', implode( ' ', $sent ), $m ) ) {
					$raw[ $slug ] = array_values( array_unique( $m[0] ) );
				}
			}
		}

		$this->assertSame( array(), $raw );
	}

	// ── save() + get_saved() ──────────────────────────────────────────────────

	/**
	 * Save() inserts a new row and get_saved() retrieves it.
	 */
	public function test_save_inserts_and_get_saved_retrieves(): void {
		$saved = $this->editor->save( 'new_follower', 'Subject test', 'Preview test', '<p>Body</p>', true );
		$this->assertTrue( $saved );

		$row = $this->editor->get_saved( 'new_follower' );
		$this->assertNotNull( $row );
		$this->assertSame( 'Subject test', $row->subject );
		$this->assertSame( 'Preview test', $row->preview_text );
		$this->assertSame( '<p>Body</p>', $row->body_html );
		$this->assertSame( '1', (string) $row->enabled );
	}

	/**
	 * Save() updates an existing row on the second call.
	 */
	public function test_save_updates_existing_row(): void {
		$this->editor->save( 'new_follower', 'Original', 'Original preview', 'Original body', true );
		$this->editor->save( 'new_follower', 'Updated', 'Updated preview', 'Updated body', false );

		$row = $this->editor->get_saved( 'new_follower' );
		$this->assertSame( 'Updated', $row->subject );
		$this->assertSame( '0', (string) $row->enabled );
	}

	/**
	 * Get_saved() returns null when no row exists for the slug.
	 */
	public function test_get_saved_returns_null_for_unknown_slug(): void {
		$result = $this->editor->get_saved( 'nonexistent_slug' );
		$this->assertNull( $result );
	}

	// ── register() ───────────────────────────────────────────────────────────

	/**
	 * Register() adds the admin_menu hook.
	 */
	public function test_register_adds_admin_menu_hook(): void {
		$this->editor->register();
		// The email template editor is now an AdminHub tab (settings:templates,
		// placed in the notifications section), not a direct admin_menu hook.
		$this->assertArrayHasKey( 'templates', \BuddyNext\Admin\AdminHub::get_tabs( 'notifications' ) );
	}

	/**
	 * Register() adds the admin_post_buddynext_email_save hook.
	 */
	public function test_register_adds_save_hook(): void {
		$this->editor->register();
		$this->assertNotFalse( has_action( 'admin_post_buddynext_email_save', array( $this->editor, 'handle_save' ) ) );
	}

	/**
	 * Register() adds the admin_post_buddynext_email_test hook.
	 */
	public function test_register_adds_test_hook(): void {
		$this->editor->register();
		$this->assertNotFalse( has_action( 'admin_post_buddynext_email_test', array( $this->editor, 'handle_test' ) ) );
	}

	/**
	 * Register() adds the admin_post_buddynext_email_reset hook.
	 */
	public function test_register_adds_reset_hook(): void {
		$this->editor->register();
		$this->assertNotFalse( has_action( 'admin_post_buddynext_email_reset', array( $this->editor, 'handle_reset' ) ) );
	}

	/**
	 * Capture test sends without sending anything.
	 *
	 * @return \ArrayObject Each captured wp_mail() call.
	 */
	private function capture_mail(): \ArrayObject {
		$sent = new \ArrayObject();
		add_filter(
			'pre_wp_mail',
			static function ( $short, array $atts ) use ( $sent ) {
				$sent->append( $atts );
				return true;
			},
			10,
			2
		);
		return $sent;
	}

	/**
	 * A typed address that is not valid sends nothing, and never reroutes to the admin.
	 */
	public function test_send_test_refuses_an_invalid_recipient(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sent = $this->capture_mail();

		foreach ( array( 'not-an-email', 'owner@localhost' ) as $typed ) {
			$this->assertFalse( $this->editor->send_test( 'bn.new_follower', $typed ) );
		}
		$this->assertCount( 0, $sent );
	}

	/**
	 * A blank recipient still means the admin email, as the modal's hint says.
	 */
	public function test_send_test_blank_recipient_uses_admin_email(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sent = $this->capture_mail();

		$this->assertTrue( $this->editor->send_test( 'bn.new_follower', '  ' ) );
		$this->assertSame( get_option( 'admin_email' ), $sent[0]['to'] );
	}

	/**
	 * A draft goes out instead of the saved text, tokens filled; no draft sends the saved text.
	 */
	public function test_send_test_uses_the_draft_when_given(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sent = $this->capture_mail();

		$this->editor->send_test( 'bn.new_follower', 'owner@example.org', array( 'subject' => 'Draft {{actor_name}}', 'body' => 'Draft body' ) );
		$this->editor->send_test( 'bn.new_follower', 'owner@example.org' );

		$this->assertSame( '[Test] Draft Test Member', $sent[0]['subject'] );
		$this->assertStringContainsString( 'Draft body', $sent[0]['message'] );
		$this->assertStringNotContainsString( 'Draft', $sent[1]['subject'] );
		$this->assertStringNotContainsString( 'Draft body', $sent[1]['message'] );
	}
}
