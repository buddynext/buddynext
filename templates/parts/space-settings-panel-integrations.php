<?php
/**
 * BuddyNext template part: space-settings-panel-integrations.
 *
 * Renders the "Integrations" panel (Jetonomy forum link, push-to-feed toggle,
 * WPMediaVerse media tab toggle). Lives inside the outer general-settings form
 * — the form wrapper is owned by the composer.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var object $space                 Required. Space row.
 * @var array  $integrations_settings Required. Bundle:
 *   - `jetonomy_forum_id` (int)   Legacy linked-forum id (kept for BC).
 *   - `push_to_feed`      (bool)
 *   - `discussion_status` (array) {linked:bool, forum_id:int, name:string, url:string}
 *     The link picker is a REST typeahead (discussion-search), not a prefetched
 *     list — role-scoped server-side (site admin: all; space owner: their own).
 * @var bool   $mvs_media_tab         Required. Current value of the media-tab toggle.
 * @var bool   $mvs_documents_tab     Optional. Current value of the Files (documents) tab toggle.
 * @var bool   $leaderboard_tab       Optional. Current value of the Leaderboard tab toggle (WB Gamification).
 * @var string $album_creators        Optional. 'members' (default) or 'admins' - who may
 *                                    create albums in this space. Uploading INTO an
 *                                    existing album stays open to members either way.
 * @var bool   $articles_tab          Optional. Current value of the Articles-tab toggle (WB Member Blog). Renders only
 *                                    when MemberBlogBridge has registered the field.
 * @var bool   $events_tab            Optional. Current value of the Events-tab toggle.
 * @var bool   $meetings_tab          Optional. Current value of the Meetings-tab toggle (ConnectPress).
 * @var string $meeting_schedulers    Optional. '' (as the meeting style sets), 'admins' or 'members' - who may schedule meetings.
 * @var string $meeting_style         Optional. The meeting style slug, '' for the site default.
 * @var bool   $meetings_notify       Optional. Email members when a meeting is scheduled.
 * @var string $event_creators        Optional. 'members' (default) or 'admins' - who may
 *                                    add events to this space. Rows render only when the
 *                                    Eventonomy bridge (Pro) has registered the field.
 * @var bool   $listora_listings_tab  Optional. Current value of the Businesses-tab toggle.
 *                                    Renders only when the Listora space-showcase bridge
 *                                    (Pro) has registered the field.
 * @var string $listing_creators      Optional. 'members' (default) or 'admins' - who may
 *                                    submit businesses to this space. Rows render only when
 *                                    the Listora space-showcase bridge (Pro) has registered
 *                                    the field.
 * @var bool   $is_space_owner        Required. Whether the viewer owns the space. This
 *                                    panel is owner-only (it decides whether the space
 *                                    has a discussion, a media tab, and whether its
 *                                    activity reaches the main feed — the last is a
 *                                    privacy control). A moderator can reach the settings
 *                                    screen, so the controls render DISABLED with an
 *                                    explanation rather than appearing live and then
 *                                    being rejected on save. Defaults to false: a caller
 *                                    that forgets to pass it gets the safe, read-only view.
 * @var array  $classes               Optional. Extra CSS classes appended to `.bn-card`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_space_settings_panel_integrations_before', $args )
 *   - do_action( 'buddynext_part_space_settings_panel_integrations_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_space_settings_panel_integrations_args',    array $args )
 *   - apply_filters( 'buddynext_part_space_settings_panel_integrations_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'space'                 => isset( $space ) ? $space : null,
	'integrations_settings' => isset( $integrations_settings ) && is_array( $integrations_settings ) ? $integrations_settings : array(),
	'mvs_media_tab'         => isset( $mvs_media_tab ) ? (bool) $mvs_media_tab : false,
	'mvs_documents_tab'     => isset( $mvs_documents_tab ) ? (bool) $mvs_documents_tab : false,
	'leaderboard_tab'       => isset( $leaderboard_tab ) ? (bool) $leaderboard_tab : false,
	'album_creators'        => isset( $album_creators ) ? (string) $album_creators : 'members',
	'articles_tab'          => isset( $articles_tab ) ? (bool) $articles_tab : true,
	'events_tab'            => isset( $events_tab ) ? (bool) $events_tab : false,
	'event_creators'        => isset( $event_creators ) ? (string) $event_creators : 'members',
	'listora_listings_tab'  => isset( $listora_listings_tab ) ? (bool) $listora_listings_tab : false,
	'listing_creators'      => isset( $listing_creators ) ? (string) $listing_creators : 'members',
	'meetings_tab'          => isset( $meetings_tab ) ? (bool) $meetings_tab : false,
	'meeting_schedulers'    => isset( $meeting_schedulers ) ? (string) $meeting_schedulers : '',
	'meeting_style'         => isset( $meeting_style ) ? (string) $meeting_style : '',
	'meetings_notify'       => isset( $meetings_notify ) ? (bool) $meetings_notify : true,
	'is_space_owner'        => isset( $is_space_owner ) ? (bool) $is_space_owner : false,
	'classes'               => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_space_settings_panel_integrations_args', $args );

$bn_space = $args['space'];
if ( ! $bn_space ) {
	return;
}

$bn_jetonomy_forum_id = isset( $args['integrations_settings']['jetonomy_forum_id'] ) ? (int) $args['integrations_settings']['jetonomy_forum_id'] : 0;
$bn_push_to_feed      = ! empty( $args['integrations_settings']['push_to_feed'] );
$bn_mvs_media_tab     = (bool) $args['mvs_media_tab'];
$bn_mvs_documents_tab = (bool) $args['mvs_documents_tab'];
$bn_documents_ready   = \BuddyNext\Bridges\WPMediaVerseBridge::documents_available();

// Events (Eventonomy) toggles render only when the field is registered — i.e.
// the Eventonomy bridge (BuddyNext Pro) is active. No hard dependency on Pro:
// absent the field, the rows simply do not appear, and the composer skips them.
$bn_events_available = null !== \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( 'events_tab' );
$bn_events_tab       = (bool) $args['events_tab'];
$bn_event_creators   = (string) $args['event_creators'];

// Businesses (WB Listora). Same shape as Events/Media: the toggle renders only
// when the field is registered — i.e. the Listora space-showcase bridge (Pro)
// is active. Absent the field the row does not appear and the composer skips it.
$bn_biz_available    = null !== \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( 'listora_listings_tab' );
$bn_biz_tab          = (bool) $args['listora_listings_tab'];
$bn_listing_creators = (string) $args['listing_creators'];

// An integration the site admin switched off (Integration Settings > Show in
// navigation) shows no tab in any space, so its switches render disabled with the
// reason instead of doing nothing. The save skips them (templates/spaces/settings.php),
// so the space keeps its choice for when the integration is switched back on.
$bn_site_on  = static fn( string $key ): bool => buddynext_integration_enabled( $key, 'nav' );
$bn_off_note = static function ( string $key ) use ( $bn_site_on ): void {
	if ( ! $bn_site_on( $key ) ) {
		echo '<p class="bn-space-settings__hint">' . esc_html__( 'Turned off for the whole site by the site admin.', 'buddynext' ) . '</p>';
	}
};

// Discussion (Jetonomy) — opt-in per Space, never mandatory. A Space owns ONE
// dedicated discussion for its lifetime: before it exists the owner sees a picker
// (create new / link existing); once it exists the panel shows WHICH discussion
// is linked and the toggle only enables/disables it. BuddyNext always calls this
// "Discussion" regardless of Jetonomy's own configurable label.
$bn_disc_status   = isset( $args['integrations_settings']['discussion_status'] ) && is_array( $args['integrations_settings']['discussion_status'] )
	? $args['integrations_settings']['discussion_status']
	: array(
		'has_discussion' => false,
		'enabled'        => false,
		'forum_id'       => 0,
		'name'           => '',
		'url'            => '',
	);
$bn_disc_has      = ! empty( $bn_disc_status['has_discussion'] );
$bn_disc_enabled  = ! empty( $bn_disc_status['enabled'] );
$bn_disc_url      = isset( $bn_disc_status['url'] ) ? (string) $bn_disc_status['url'] : '';
$bn_disc_name     = isset( $bn_disc_status['name'] ) ? (string) $bn_disc_status['name'] : '';
$bn_disc_space_id = isset( $bn_space->id ) ? (int) $bn_space->id : 0;
// The discussion this space unlinked earlier, offered back before a new one is made.
$bn_disc_prev = isset( $bn_disc_status['previous'] ) && is_array( $bn_disc_status['previous'] ) ? $bn_disc_status['previous'] : null;

$bn_classes = array_merge( array( 'bn-card', 'bn-space-settings__panel' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_space_settings_panel_integrations_classes', $bn_classes, $args );
$bn_class   = trim(
	implode(
		' ',
		array_unique(
			array_filter(
				$bn_classes,
				static function ( $c ) {
					return is_string( $c ) && '' !== $c;
				}
			)
		)
	)
);

do_action( 'buddynext_part_space_settings_panel_integrations_before', $args );
?>
<div class="<?php echo esc_attr( $bn_class ); ?>">
	<header class="bn-space-settings__panel-head">
		<h2 class="bn-space-settings__panel-title"><?php esc_html_e( 'Integrations', 'buddynext' ); ?></h2>
		<p class="bn-space-settings__panel-desc"><?php esc_html_e( 'Turn on optional features for this space.', 'buddynext' ); ?></p>
	</header>

	<?php
	// Owner-only panel: it decides whether the Space has a discussion at all, whether
	// it has a media tab, and whether its content reaches the public feed. A moderator
	// is told plainly that this is not theirs, instead of being shown live controls
	// whose save would be rejected.
	if ( ! $args['is_space_owner'] ) :
		?>
		<p class="bn-space-settings__hint bn-space-settings__hint--locked">
			<?php esc_html_e( 'Only the space owner can change these. They decide whether this space has a discussion, a media tab, an articles tab, and whether its activity reaches the main feed.', 'buddynext' ); ?>
		</p>
	<?php endif; ?>

	<?php
	// No row at all without Jetonomy: a switch-less "turn the switch on" line
	// told the owner to do something they could not.
	if ( \BuddyNext\Bridges\JetonomyBridge::usable() ) :
		?>
	<div class="bn-toggle-row">
		<div class="bn-toggle-row__copy">
			<div class="bn-toggle-row__label"><?php esc_html_e( 'Discussions', 'buddynext' ); ?></div>
			<div class="bn-toggle-row__desc">
				<?php
				if ( $bn_disc_has ) {
					esc_html_e( 'This space has its own discussion area for topics and replies.', 'buddynext' );
				} else {
					esc_html_e( 'Give this space its own discussion area. Turn the switch on and a discussion is created for it automatically.', 'buddynext' );
				}
				?>
			</div>
			<?php $bn_off_note( 'jetonomy' ); ?>
				<?php if ( $bn_disc_has ) : ?>
					<?php
					// This Space already owns its one dedicated discussion. Show WHICH
					// one is linked (permanent — it is never swapped or duplicated);
					// the toggle beside this row only enables/disables it.
					?>
					<p class="bn-space-settings__hint bn-space-settings__discussion-linked">
						<?php
						printf(
							/* translators: %s: the linked Discussions area's name. */
							esc_html__( 'Linked Discussions: %s', 'buddynext' ),
							'<strong>' . esc_html( '' !== $bn_disc_name ? $bn_disc_name : __( 'Discussions', 'buddynext' ) ) . '</strong>'
						);
						?>
						<?php if ( '' !== $bn_disc_url ) : ?>
							&middot; <a href="<?php echo esc_url( $bn_disc_url ); ?>"><?php esc_html_e( 'View Discussions', 'buddynext' ); ?></a>
						<?php endif; ?>
						<?php
						// Unlink is the owner's, like the toggle beside it: the route refuses
						// a moderator, so a moderator gets no button that can only fail.
						if ( $args['is_space_owner'] ) :
							?>
							&middot;
							<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-space-id="<?php echo esc_attr( (string) $bn_disc_space_id ); ?>" data-wp-on--click="actions.unlinkDiscussion"><?php esc_html_e( 'Unlink', 'buddynext' ); ?></button>
						<?php endif; ?>
					</p>
				<?php endif; ?>
		</div>
		<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Discussions', 'buddynext' ); ?>">
			<input type="checkbox" class="bn-space-settings__toggle-input" name="bn_discussion_enabled" value="1" <?php checked( $bn_disc_enabled ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'jetonomy' ) ); ?>>
			<span class="bn-toggle" aria-hidden="true"></span>
		</label>
	</div>
	<?php endif; ?>

	<?php if ( \BuddyNext\Bridges\JetonomyBridge::usable() && ! $bn_disc_has && $bn_site_on( 'jetonomy' ) && $args['is_space_owner'] ) : ?>
		<?php
		// First-time setup only: create a new dedicated discussion (default)
		// or link an existing one. The typeahead search scopes results by
		// role server-side (site admin: all; space owner: their own), so it
		// scales past a bounded <select> on sites with thousands of
		// discussions. Once set, this picker is replaced by the line above.
		?>
		<div class="bn-space-settings__discussion-picker" data-bn-discussion-picker data-space-id="<?php echo esc_attr( (string) $bn_disc_space_id ); ?>">
			<input type="hidden" name="bn_discussion_link_id" value="<?php echo esc_attr( (string) ( null !== $bn_disc_prev ? (int) $bn_disc_prev['id'] : 0 ) ); ?>" data-bn-discussion-link-id>
			<label class="bn-space-settings__discussion-picker-label" for="bn_discussion_search"><?php echo esc_html( null !== $bn_disc_prev ? __( 'This space’s earlier discussion comes back when you turn Discussion on. Clear it to create a new one, or search for another:', 'buddynext' ) : __( 'Already have a discussion? Link it instead (optional):', 'buddynext' ) ); ?></label>
			<div class="bn-space-settings__discussion-field">
				<input
					type="text"
					id="bn_discussion_search"
					class="bn-input bn-space-settings__discussion-search"
					value="<?php echo esc_attr( null !== $bn_disc_prev ? (string) $bn_disc_prev['name'] : '' ); ?>"
					placeholder="<?php esc_attr_e( 'Search your discussions to link one…', 'buddynext' ); ?>"
					autocomplete="off"
					role="combobox"
					aria-expanded="false"
					aria-controls="bn_discussion_results"
					data-bn-discussion-search
					data-wp-on--input="actions.discussionSearch"
					data-wp-on--focus="actions.discussionSearch">
				<button type="button" class="bn-space-settings__discussion-clear" data-bn-discussion-clear <?php echo null === $bn_disc_prev ? 'hidden' : ''; ?> data-wp-on--click="actions.discussionClear" aria-label="<?php esc_attr_e( 'Clear: create a new discussion instead', 'buddynext' ); ?>"><?php buddynext_icon( 'x' ); ?></button>
			</div>
			<ul id="bn_discussion_results" class="bn-space-settings__discussion-results" data-bn-discussion-results role="listbox" hidden></ul>
		</div>
	<?php endif; ?>

	<div class="bn-toggle-row">
		<div class="bn-toggle-row__copy">
			<div class="bn-toggle-row__label"><?php esc_html_e( 'Share activity to the main feed', 'buddynext' ); ?></div>
			<div class="bn-toggle-row__desc"><?php esc_html_e( 'When on, new posts and discussion topics from this space also appear in the main activity feed. When off, they stay inside this space.', 'buddynext' ); ?></div>
		</div>
		<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Share activity to the main feed', 'buddynext' ); ?>">
			<input type="checkbox" class="bn-space-settings__toggle-input" name="push_to_feed" value="1" <?php checked( $bn_push_to_feed ); ?> <?php disabled( ! $args['is_space_owner'] ); ?>>
			<span class="bn-toggle" aria-hidden="true"></span>
		</label>
	</div>

	<div class="bn-toggle-row">
		<div class="bn-toggle-row__copy">
			<div class="bn-toggle-row__label"><?php esc_html_e( 'Media tab', 'buddynext' ); ?></div>
			<div class="bn-toggle-row__desc"><?php esc_html_e( 'Show a Media tab so members can share photos and videos in this space.', 'buddynext' ); ?></div>
			<?php $bn_off_note( 'media' ); ?>
			<?php if ( ! class_exists( 'WPMediaVerse\\Core\\Plugin' ) ) : ?>
				<p class="bn-space-settings__hint">
					<?php esc_html_e( 'Media sharing is unavailable on this site right now.', 'buddynext' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php if ( class_exists( 'WPMediaVerse\\Core\\Plugin' ) ) : ?>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Media tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="mvs_media_tab" value="1" <?php checked( $bn_mvs_media_tab ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'media' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		<?php endif; ?>
	</div>

	<?php // The Files (documents) drive needs WPMediaVerse Pro 2.4.0 - render the toggle only when it is present. ?>
	<?php if ( $bn_documents_ready ) : ?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Files tab', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'Show a Files tab so members can browse and download documents shared with this space.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'media' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Files tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="mvs_documents_tab" value="1" <?php checked( $bn_mvs_documents_tab ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'media' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>

	<?php // Leaderboard: only while WB Gamification can rank a space and the site-wide switch is on. ?>
	<?php if ( \BuddyNext\Bridges\GamificationBridge::space_leaderboards_available() ) : ?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Leaderboard tab', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc">
				<?php
				/* translators: %s: the site's name for points, e.g. "Points" or "Coins". */
				echo esc_html( sprintf( __( 'Show a Leaderboard tab ranking this space\'s members by their %s across the community.', 'buddynext' ), \BuddyNext\Bridges\GamificationBridge::points_label() ) );
				?>
				</div>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Leaderboard tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="gamification_leaderboard_tab" value="1" <?php checked( (bool) $args['leaderboard_tab'] ); ?> <?php disabled( ! $args['is_space_owner'] ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>

	<?php
	/*
	 * Articles tab (WB Member Blog). The row exists only while the bridge has registered
	 * the field. It is disabled, with the reason, when the site admin switched articles in
	 * Spaces off or the Space is private or secret (articles are only written for an open
	 * Space). The save skips a disabled row, so the Space keeps its own choice.
	 */
	?>
	<?php if ( null !== \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD ) ) : ?>
		<?php
		$bn_articles_site_off = ! buddynext_integration_enabled( \BuddyNext\Bridges\MemberBlogBridge::INTEGRATION, 'nav', 'spaces' );
		$bn_articles_closed   = ! \BuddyNext\Bridges\MemberBlogBridge::space_is_open( (int) $bn_space->id );
		?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Articles tab', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'Show an Articles tab so members can write and read articles for this space.', 'buddynext' ); ?></div>
				<?php if ( $bn_articles_site_off ) : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Turned off for the whole site by the site admin.', 'buddynext' ); ?></p>
				<?php elseif ( $bn_articles_closed ) : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Private spaces do not have an Articles tab.', 'buddynext' ); ?></p>
				<?php elseif ( ! (bool) $args['articles_tab'] ) : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Nothing is deleted. Articles already written for this space show in the site feed instead, and turning this back on restores them.', 'buddynext' ); ?></p>
				<?php endif; ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Articles tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="articles_tab" value="1" <?php checked( (bool) $args['articles_tab'] && ! $bn_articles_site_off && ! $bn_articles_closed ); ?> <?php disabled( ! $args['is_space_owner'] || $bn_articles_site_off || $bn_articles_closed ); ?> role="switch">
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>

	<?php
	/*
	 * Who may START an album here. Off by default: any member can, which is the
	 * same line the space already draws for posting. A curated space can turn it
	 * on and keep album creation with its organisers - adding photos to an album
	 * that already exists stays open to members either way, because an album only
	 * its creator can fill is not a shared album.
	 */
	?>
	<?php if ( class_exists( 'WPMediaVerse\\Core\\Plugin' ) ) : ?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Only organisers can create albums', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'When off, any member can create an album in this space. Members can always add photos to an album that already exists.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'media' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Only organisers can create albums', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="album_creators_admins" value="1" <?php checked( 'admins' === $args['album_creators'] ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'media' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>

	<?php
	// Events (Eventonomy). The Events tab is on by default per Space, the
	// same shape as Media/Files. "Only organisers can add events" is the space's
	// moderation lever: because editing an event stays with its author, an owner
	// who wants a curated calendar controls it at the door instead.
	?>
	<?php if ( $bn_events_available ) : ?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Events tab', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'Show an Events tab so members can see and add events for this space.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'eventonomy' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Events tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="events_tab" value="1" <?php checked( $bn_events_tab ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'eventonomy' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Only organisers can add events', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'When off, any member can add an event to this space. When on, only organisers can.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'eventonomy' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Only organisers can add events', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="event_creators_admins" value="1" <?php checked( 'admins' === $bn_event_creators ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'eventonomy' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>

	<?php
	// Meetings (ConnectPress). Video meetings, separate from Events. The style and
	// who-schedules choices are the fields the bridge registers, options and all.
	?>
	<?php if ( null !== \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( 'meetings_tab' ) ) : ?>
		<?php
		foreach ( array( 'meeting_style', 'meeting_schedulers' ) as $bn_meet_key ) :
			$bn_meet_field = \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( $bn_meet_key );
			if ( null === $bn_meet_field || empty( $bn_meet_field['options'] ) ) {
				continue;
			}
			?>
			<div class="bn-space-settings__field">
				<label for="bn_<?php echo esc_attr( $bn_meet_key ); ?>"><?php echo esc_html( $bn_meet_field['label'] ); ?></label>
				<select name="<?php echo esc_attr( $bn_meet_key ); ?>" id="bn_<?php echo esc_attr( $bn_meet_key ); ?>" class="bn-select" <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'wpconnectpress' ) ); ?>>
					<?php foreach ( (array) $bn_meet_field['options'] as $bn_meet_value => $bn_meet_option ) : ?>
						<option value="<?php echo esc_attr( (string) $bn_meet_value ); ?>" <?php selected( (string) $bn_meet_value, (string) $args[ $bn_meet_key ] ); ?>><?php echo esc_html( (string) $bn_meet_option ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php if ( '' !== (string) $bn_meet_field['description'] ) : ?>
					<p class="bn-space-settings__hint"><?php echo esc_html( (string) $bn_meet_field['description'] ); ?></p>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		<?php
		foreach (
			array(
				array( 'meetings_tab', (bool) $args['meetings_tab'], __( 'Meetings tab', 'buddynext' ), __( 'Show a Meetings tab where members see, sign up for and join this space\'s video meetings.', 'buddynext' ) ),
				array( 'meetings_notify', (bool) $args['meetings_notify'], __( 'Email members about new meetings', 'buddynext' ), __( 'Send members an email when a meeting is scheduled in this space.', 'buddynext' ) ),
			) as list( $bn_meet_name, $bn_meet_on, $bn_meet_label, $bn_meet_desc )
		) :
			?>
			<div class="bn-toggle-row">
				<div class="bn-toggle-row__copy">
					<div class="bn-toggle-row__label"><?php echo esc_html( $bn_meet_label ); ?></div>
					<div class="bn-toggle-row__desc"><?php echo esc_html( $bn_meet_desc ); ?></div>
					<?php $bn_off_note( 'wpconnectpress' ); ?>
				</div>
				<label class="bn-space-settings__toggle-shell" aria-label="<?php echo esc_attr( $bn_meet_label ); ?>">
					<input type="checkbox" class="bn-space-settings__toggle-input" name="<?php echo esc_attr( $bn_meet_name ); ?>" value="1" <?php checked( $bn_meet_on ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'wpconnectpress' ) ); ?>>
					<span class="bn-toggle" aria-hidden="true"></span>
				</label>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>

	<?php
	// Businesses (WB Listora). On by default per Space, same shape as
	// Media/Files/Events. Members submit a listing they own and the space team
	// approves it before it shows in the Businesses tab.
	?>
	<?php if ( $bn_biz_available ) : ?>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Businesses tab', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'Show a Businesses tab so members can submit a listing they own for the team to approve and showcase.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'listora' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Enable Businesses tab', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="listora_listings_tab" value="1" <?php checked( $bn_biz_tab ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'listora' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
		<div class="bn-toggle-row">
			<div class="bn-toggle-row__copy">
				<div class="bn-toggle-row__label"><?php esc_html_e( 'Only organisers can submit businesses', 'buddynext' ); ?></div>
				<div class="bn-toggle-row__desc"><?php esc_html_e( 'When off, any member can submit a business listing to this space. When on, only organisers can.', 'buddynext' ); ?></div>
				<?php $bn_off_note( 'listora' ); ?>
			</div>
			<label class="bn-space-settings__toggle-shell" aria-label="<?php esc_attr_e( 'Only organisers can submit businesses', 'buddynext' ); ?>">
				<input type="checkbox" class="bn-space-settings__toggle-input" name="listing_creators_admins" value="1" <?php checked( 'admins' === $bn_listing_creators ); ?> <?php disabled( ! $args['is_space_owner'] || ! $bn_site_on( 'listora' ) ); ?>>
				<span class="bn-toggle" aria-hidden="true"></span>
			</label>
		</div>
	<?php endif; ?>
</div>
<?php
do_action( 'buddynext_part_space_settings_panel_integrations_after', $args );
