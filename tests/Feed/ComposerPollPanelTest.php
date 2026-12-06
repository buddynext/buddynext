<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * The composer's poll panel fails closed, and the poll rules hold at the server.
 *
 * Twice a poll panel has opened by itself for every member (a stale store, a stored mode).
 * These tests pin the three things that stop it: the panel is rendered hidden, no draft
 * restores a composer mode, and the panel is absent when polls are off. The server half pins
 * 2 to 5 options, a future end time stored as UTC, and that old rows still save.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * Poll panel markup, draft restore and poll validation.
 */
class ComposerPollPanelTest extends \WP_UnitTestCase {

	/**
	 * Author.
	 *
	 * @var int
	 */
	private $author = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		update_option( 'buddynext_features', array( 'polls' => 1, 'scheduled-posts' => 1 ) );
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->author );
	}

	private function render(): string {
		ob_start();
		buddynext_get_template( 'partials/composer.php', array( 'space_id' => null, 'current_user_id' => $this->author ) );
		return (string) ob_get_clean();
	}

	private function in( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $seconds );
	}

	public function test_poll_panel_is_rendered_hidden_and_binds_negated(): void {
		$html = $this->render();
		$this->assertSame( 1, preg_match( '/<div[^>]*class="bn-composer__poll-options"[^>]*>/s', $html, $m ) );
		$this->assertMatchesRegularExpression( '/\shidden[\s>]/', $m[0], 'Server renders the panel shut.' );
		$this->assertStringContainsString( 'data-wp-bind--hidden="!state.isPoll"', $m[0] );
		$this->assertSame( 5, preg_match_all( '/class="bn-composer__poll-row"/', $html ), 'Five rows exist.' );
		// Rows 3 to 5 are shut in the HTML and open only through a negated getter.
		foreach ( array( 3, 4, 5 ) as $n ) {
			$this->assertSame( 1, preg_match( '/<div class="bn-composer__poll-row"\s+data-row="' . $n . '"\s+hidden\s+data-wp-bind--hidden="!state\.pollRow' . $n . 'Shown">/', $html ), "Row $n is rendered hidden." );
		}
		$this->assertStringContainsString( 'hidden data-wp-bind--hidden="!state.pollCustom"', preg_replace( '/\s+/', ' ', $html ), 'The date input is shut until Pick date.' );
	}

	public function test_no_poll_ui_when_polls_are_off(): void {
		update_option( 'buddynext_features', array( 'polls' => 0 ) );
		$html = $this->render();
		// The schedule and announcement panels reuse the poll panel's box classes, so check the poll's own parts.
		foreach ( array( 'bn-composer__poll-options', 'bn-composer__poll-row', 'bn-composer__poll-option', 'bn-composer__poll-add', 'bn-composer__poll-chip', 'bn-composer__poll-end-input' ) as $part ) {
			$this->assertStringNotContainsString( $part, $html, "No $part when polls are off." );
		}
		$this->assertStringNotContainsString( 'actions.togglePoll', $html );
		$this->assertStringContainsString( 'bn-composer__submit', $html, 'Posting still works.' );
	}

	public function test_context_starts_with_no_poll_open(): void {
		$ctx = html_entity_decode( $this->render() );
		$this->assertStringContainsString( '"composerType":"text"', $ctx );
		$this->assertStringContainsString( '"pollRows":2', $ctx );
	}

	/**
	 * A draft carries text and audience only. Shapes from 1.1.2 (with a stored mode), 1.3.0 and now
	 * must not reopen a panel: the restore code never reads a mode or a poll/schedule field.
	 *
	 * @return array<string, array{0: array<string,mixed>}>
	 */
	public function draft_shapes(): array {
		return array(
			'1.1.2 with poll mode'   => array( array( 'content' => 'x', 'privacy' => 'public', 'composerType' => 'poll', 'spaceId' => 0, 'savedAt' => 1 ) ),
			'1.3.0 with schedule'    => array( array( 'content' => 'x', 'privacy' => 'public', 'composerType' => 'announcement', 'scheduleOpen' => true, 'scheduledAt' => '2030-01-01 00:00:00' ) ),
			'current text only'      => array( array( 'content' => 'x', 'privacy' => 'public', 'spaceId' => 0, 'savedAt' => 1 ) ),
			'with poll fields'       => array( array( 'content' => 'x', 'pollRows' => 5, 'pollDuration' => 'custom', 'composerType' => 'poll' ) ),
		);
	}

	/**
	 * @dataProvider draft_shapes
	 *
	 * @param array<string,mixed> $draft Stored draft.
	 */
	public function test_a_stored_draft_never_restores_a_mode( array $draft ): void {
		$js    = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/composer.js' );
		$start = (int) strpos( $js, 'function restoreDraftsOnLoad' );
		$block = substr( $js, $start, (int) strpos( $js, 'onNavReady( restoreDraftsOnLoad )' ) - $start );
		$this->assertNotEmpty( $draft );
		// The restore assigns text, privacy and its own flags only.
		preg_match_all( '/ctxData\.(\w+)\s*=/', $block, $assigned );
		$this->assertSame( array(), array_diff( $assigned[1], array( 'content', 'spaceId', 'privacy', 'hasDraft', 'draftStatus' ) ), 'Restore writes text, audience and its own flags only.' );
		foreach ( array( 'draft.composerType', 'draft.scheduleOpen', 'draft.scheduledAt', 'draft.poll' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $block );
		}
	}

	public function test_each_composer_tool_getter_is_isolated(): void {
		$js = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/composer.js' );
		foreach ( array( 'pollRow3Shown', 'pollRow4Shown', 'pollRow5Shown', 'pollCustom', 'pollError', 'submitDisabled', 'promptPlaceholder' ) as $getter ) {
			$this->assertMatchesRegularExpression( '/get ' . $getter . '\(\) \{\s*try \{/', $js, "$getter must catch its own errors so one tool cannot stop the Post button." );
		}
	}

	public function test_poll_needs_two_to_five_options(): void {
		$posts = new PostService();
		$mk    = fn( array $opts ) => $posts->create( $this->author, array( 'type' => 'poll', 'content' => 'Q?', 'options' => $opts ) );

		$this->assertWPError( $mk( array( 'a' ) ), 'One option' );
		$this->assertWPError( $mk( array( 'a', '  ' ) ), 'A blank second option is not an option' );
		$this->assertWPError( $mk( array( 'a', 'b', 'c', 'd', 'e', 'f' ) ), 'Six options' );
		$this->assertIsInt( $mk( array( 'a', 'b' ) ) );
		$this->assertIsInt( $mk( array( 'a', 'b', 'c', 'd', 'e' ) ) );
		$error = $mk( array( 'a' ) );
		$this->assertSame( 400, $error->get_error_data()['status'] ?? 0 );
	}

	public function test_past_poll_end_is_refused_and_future_end_is_stored_as_utc(): void {
		$posts = new PostService();
		$past  = $posts->create( $this->author, array( 'type' => 'poll', 'content' => 'Q?', 'options' => array( 'a', 'b' ), 'poll_end_date' => $this->in( -3600 ) ) );
		$this->assertWPError( $past );

		$end = $this->in( 3 * DAY_IN_SECONDS );
		$id  = $posts->create( $this->author, array( 'type' => 'poll', 'content' => 'Q?', 'options' => array( 'a', 'b' ), 'poll_end_date' => $end ) );
		$this->assertIsInt( $id );
		$this->assertSame( $end, $posts->get( $id )['poll_options'][0]['end_date'] );
	}

	public function test_an_old_poll_with_a_past_end_still_saves_a_text_edit(): void {
		global $wpdb;
		$posts = new PostService();
		$id    = $posts->create( $this->author, array( 'type' => 'poll', 'content' => 'Old poll', 'options' => array( 'a', 'b' ), 'poll_end_date' => $this->in( 3600 ) ) );
		$wpdb->update( $wpdb->prefix . 'bn_poll_options', array( 'end_date' => $this->in( -30 * DAY_IN_SECONDS ) ), array( 'post_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertNotWPError( $posts->update( $id, $this->author, array( 'content' => 'Old poll, edited' ) ) );
		$this->assertStringContainsString( 'edited', $posts->get( $id )['content'] );
		$this->assertCount( 2, $posts->get( $id )['poll_options'], 'Options survive the edit.' );
	}

	public function test_an_old_scheduled_row_saves_edits_that_do_not_touch_its_time(): void {
		global $wpdb;
		$posts = new PostService();
		$id    = $posts->create( $this->author, array( 'content' => 'Queued', 'scheduled_at' => $this->in( DAY_IN_SECONDS ) ) );
		$this->assertSame( 'scheduled', $posts->get( $id )['status'] );
		// A row from 1.3.0 whose time has since passed without the publisher reaching it.
		$old = $this->in( -2 * DAY_IN_SECONDS );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'scheduled_at' => $old ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();

		$this->assertNotWPError( $posts->update( $id, $this->author, array( 'content' => 'Queued, edited' ) ), 'Text-only edit.' );
		$this->assertNotWPError( $posts->update( $id, $this->author, array( 'content' => 'Again', 'scheduled_at' => $old ) ), 'Edit that resends the stored time.' );
		$this->assertWPError( $posts->update( $id, $this->author, array( 'scheduled_at' => $this->in( -3600 ) ) ), 'Changing it to another past time is still refused.' );
	}
}
