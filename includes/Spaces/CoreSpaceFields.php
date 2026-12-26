<?php
/**
 * Core space fields — registers BuddyNext's own built-in per-space settings
 * through the same SpaceFieldRegistry a third party uses (no two-tier system).
 *
 * @package BuddyNext
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the built-in space options as core space fields.
 *
 * These were historically per-space wp_options (bn_space_{id}_*), which
 * autoloaded and bypassed any developer API. They are now first-class space
 * fields: stored in bn_space_meta, rendered + saved through the field engine,
 * and exposed over REST — identical to a developer-registered field. The values
 * (members|mods|owner, all|mentions_only|none, booleans) match the legacy
 * options exactly so existing data carries over unchanged.
 */
final class CoreSpaceFields {

	/**
	 * Hook the registry's collection action.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'buddynext_register_space_fields', array( $this, 'register_fields' ) );
		add_filter( 'buddynext_field_sanitize', array( $this, 'sanitize_location' ), 10, 3 );
	}

	/**
	 * The longest a Space's Location may be, in characters. The form's maxlength and the server's refusal.
	 */
	public const LOCATION_MAX = 100;

	/**
	 * Hold a Space's Location to its length on every write path (the form, REST, the field API).
	 *
	 * Only the Space field named location is judged: a profile field of the same name has its own limit, and every
	 * other field passes through.
	 *
	 * @param mixed $custom Value an earlier filter chose (null = nobody yet).
	 * @param mixed $field  The field definition (a Space field carries 'key', a profile field 'field_key').
	 * @param mixed $raw    The submitted value.
	 * @return mixed
	 */
	public function sanitize_location( $custom, $field, $raw = '' ) {
		if ( null !== $custom || ! is_array( $field ) || 'location' !== ( $field['key'] ?? '' ) || isset( $field['field_key'] ) ) {
			return $custom;
		}
		$value = sanitize_text_field( is_array( $raw ) ? '' : (string) $raw );
		if ( mb_strlen( $value ) > self::LOCATION_MAX ) {
			/* translators: %d: maximum number of characters. */
			return new \WP_Error( 'bn_location_too_long', sprintf( __( 'Location can be at most %d characters.', 'buddynext' ), self::LOCATION_MAX ) );
		}
		return $value;
	}

	/**
	 * Register the built-in fields.
	 *
	 * @param SpaceFieldRegistry $registry The field registry.
	 * @return void
	 */
	public function register_fields( SpaceFieldRegistry $registry ): void {
		// ── Branding ─────────────────────────────────────────────────────────
		// A real, owner-set brand colour for the space. Until now the space tone
		// was derived from the space id (a fixed six-tone palette), so a space
		// owner could not brand their space and integrations (e.g. Circles) kept
		// the colour on their own meta and applied it client-side. This makes it a
		// first-class space field: stored in bn_space_meta, sanitised to a hex by
		// the `color` field type, and exposed on the space-field REST API for free.
		$registry->register(
			'brand_color',
			array(
				'label'       => __( 'Brand colour', 'buddynext' ),
				'type'        => 'color',
				'default'     => '',
				'section'     => 'general',
				'sort_order'  => 5,
				'visibility'  => 'members',
				'writable_by' => 'owner',
				'core'        => true,
			)
		);

		// Where the Space is, in the owner's own words ("Bollington, Cheshire, UK"). Plain text, optional, public, and
		// folded into the Space search index, so a member who searches for a place finds the Spaces there. It is a
		// search aid, not a directory: there are no place archives and no extra index.
		$registry->register(
			'location',
			array(
				'label'       => __( 'Location', 'buddynext' ),
				'description' => __( 'Optional. Members can find this Space by searching for a place.', 'buddynext' ),
				'type'        => 'text',
				'default'     => '',
				'section'     => 'general',
				'sort_order'  => 8,
				'visibility'  => 'public',
				'searchable'  => true,
				'writable_by' => 'owner',
				// Core: it has its own input on the General settings panel, and its own line on the About tab.
				'core'        => true,
			)
		);

		// The tab a space opens on. The tab BAR stays site-wide (Settings >
		// Navigation owns order, labels and visibility); only the STARTING tab can
		// differ per space. Empty means "use the site default" (the first tab in the
		// Navigation order). The choices are the inline tabs of the space's own nav
		// (SpaceService::landing_tab_choices): core, bridge and add-on tabs alike, so an
		// add-on tab needs no registration here. The dedicated-page tabs (Members,
		// Moderation) have their own URLs and are not landing targets. The same list is
		// the save-time check, and landing_tab() falls back to the first inline tab if
		// the stored choice is later hidden.
		$registry->register(
			'default_tab',
			array(
				'label'       => __( 'Space opens on', 'buddynext' ),
				'description' => __( 'The tab people land on when they open this space. Links to a specific tab or post are not affected.', 'buddynext' ),
				'type'        => 'select',
				'default'     => '',
				'options'     => array( '' => __( 'Site default', 'buddynext' ) ),
				'options_for' => static fn( int $space_id ): array => array( '' => __( 'Site default', 'buddynext' ) ) + ( new SpaceService() )->landing_tab_choices( $space_id ),
				'section'     => 'general',
				'sort_order'  => 6,
				'visibility'  => 'members',
				'writable_by' => 'owner',
				'core'        => true,
			)
		);

		// ── Permissions ──────────────────────────────────────────────────────
		$registry->register(
			'require_join_approval',
			array(
				'label'       => __( 'Require approval to join', 'buddynext' ),
				'type'        => 'boolean',
				'default'     => '0',
				'section'     => 'permissions',
				'sort_order'  => 10,
				'visibility'  => 'members',
				'writable_by' => 'moderator',
				'core'        => true,
			)
		);
		$registry->register(
			'who_can_post',
			array(
				'label'       => __( 'Who can post', 'buddynext' ),
				'type'        => 'select',
				'default'     => 'members',
				'options'     => array(
					'members' => __( 'All members', 'buddynext' ),
					'mods'    => __( 'Moderators and owner', 'buddynext' ),
					'owner'   => __( 'Owner only', 'buddynext' ),
				),
				'section'     => 'permissions',
				'sort_order'  => 20,
				'visibility'  => 'members',
				// Owner-only: locking posting to owner-only (or otherwise changing who
				// may post) is a structural control over the space, not a moderation
				// action. A moderator could previously lock the whole space to
				// owner-only posting (card 10264293210).
				'writable_by' => 'owner',
				'core'        => true,
			)
		);
		$registry->register(
			'who_can_invite',
			array(
				'label'       => __( 'Who can invite new members', 'buddynext' ),
				'type'        => 'select',
				'default'     => 'mods',
				'options'     => array(
					'members' => __( 'All members', 'buddynext' ),
					'mods'    => __( 'Moderators and owner', 'buddynext' ),
					'owner'   => __( 'Owner only', 'buddynext' ),
				),
				'section'     => 'permissions',
				'sort_order'  => 30,
				'visibility'  => 'members',
				// Owner-only, same class as who_can_post: who may invite members is a
				// structural control, not a moderation one (card 10264293210).
				'writable_by' => 'owner',
				'core'        => true,
			)
		);
		$registry->register(
			'auto_join_on_signup',
			array(
				'label'       => __( 'Auto-join new members', 'buddynext' ),
				'type'        => 'boolean',
				'default'     => '0',
				'section'     => 'permissions',
				'sort_order'  => 40,
				'visibility'  => 'members',
				'writable_by' => 'site_admin',
				'core'        => true,
			)
		);
		// The auto-join member-type filter. This used to be deliberately UNregistered,
		// on two objections that a live-optioned type answers:
		//
		// "registering it would bake member-type options into this always-on hook
		// (a per-request query)" — it does not. `member_type_multiselect` resolves
		// its choices at USE time, not registration time (exactly as
		// `category_multiselect` already did), so nothing is queried here.
		//
		// "saves would route through the multiselect option-validating sanitizer,
		// which strips every value when options are empty" — that is why the type
		// has its own sanitize branch, validating against the LIVE member types.
		//
		// Leaving it unregistered meant the ONLY way to set it was the front-end
		// Permissions panel: no REST read, no REST write, so the native app and every
		// integration were locked out of a real space setting. Storage is unchanged —
		// still comma-joined slugs in space meta, still read by AutoJoinService.
		$registry->register(
			'auto_join_member_types',
			array(
				'label'       => __( 'Limit auto-join to member types', 'buddynext' ),
				'description' => __( 'Leave empty to auto-join every new member. Pick types to auto-join only members assigned that type. Only applies when auto-join is on.', 'buddynext' ),
				'type'        => 'member_type_multiselect',
				'default'     => '',
				'section'     => 'permissions',
				'sort_order'  => 50,
				'visibility'  => 'members',
				// Emptying the filter means every new member, so it goes with the switch.
				'writable_by' => 'site_admin',
				'core'        => true,
			)
		);

		// ── Moderation ───────────────────────────────────────────────────────
		$registry->register(
			'banned_words',
			array(
				'label'          => __( 'Banned words', 'buddynext' ),
				'description'    => __( 'One word or phrase per line. A post using any of them is rejected.', 'buddynext' ),
				'type'           => 'textarea',
				'default'        => '',
				'section'        => 'moderation',
				'sort_order'     => 10,
				'visibility'     => 'members',
				'writable_by'    => 'moderator',
				'core'           => true,
				// This IS the banned-words config, not member prose — exclude it from the
				// safeguard scan, or saving the list scans it against itself and locks the
				// owner out of adding a second word (card 10264294340). Any future config
				// text field opts out the same way rather than being special-cased by key.
				'safeguard_scan' => false,
			)
		);

		// ── Notifications ────────────────────────────────────────────────────
		$registry->register(
			'default_notification_pref',
			array(
				'label'       => __( 'Default notifications for new members', 'buddynext' ),
				'type'        => 'select',
				// Owner ruling, 12 Oct 2026 (card 10393846811), replacing the earlier
				// "mentions only" default (card 10294398101, item 7): a member who joins
				// a space hears from it. New posts reach their bell (not their inbox:
				// the email default for that alert is off) until they turn it down, as
				// in a Facebook group. With the quiet default a new member of a quiet
				// space never heard from it again. Owners still set this per space.
				'default'     => 'all',
				'options'     => array(
					'all'           => __( 'All activity', 'buddynext' ),
					'mentions_only' => __( 'Mentions only', 'buddynext' ),
					'none'          => __( 'None', 'buddynext' ),
				),
				'section'     => 'notifications',
				'sort_order'  => 10,
				'visibility'  => 'members',
				'writable_by' => 'moderator',
				'core'        => true,
			)
		);

		// ── Integrations ─────────────────────────────────────────────────────
		$registry->register(
			'push_to_feed',
			array(
				'label'      => __( 'Push space posts to the activity feed', 'buddynext' ),
				'type'       => 'boolean',
				'default'    => '1',
				'section'    => 'integrations',
				'sort_order' => 10,
				'visibility' => 'members',
				'core'       => true,
			)
		);
		$registry->register(
			'mvs_media_tab',
			array(
				'label'      => __( 'Show the Media tab in this space', 'buddynext' ),
				'type'       => 'boolean',
				'default'    => '1',
				'section'    => 'integrations',
				'sort_order' => 20,
				'visibility' => 'members',
				'core'       => true,
			)
		);
		$registry->register(
			'gamification_leaderboard_tab',
			array(
				'label'      => __( 'Show the Leaderboard tab in this space', 'buddynext' ),
				'type'       => 'boolean',
				'default'    => '1',
				'section'    => 'integrations',
				'sort_order' => 40,
				'visibility' => 'members',
				'core'       => true,
			)
		);
		$registry->register(
			'mvs_documents_tab',
			array(
				'label'      => __( 'Show the Files tab in this space', 'buddynext' ),
				'type'       => 'boolean',
				'default'    => '1',
				'section'    => 'integrations',
				'sort_order' => 25,
				'visibility' => 'members',
				'core'       => true,
			)
		);
		$registry->register(
			'album_creators',
			array(
				'label'      => __( 'Who can create albums in this space', 'buddynext' ),
				'type'       => 'select',
				'default'    => 'members',
				'options'    => array(
					'members' => __( 'Any member', 'buddynext' ),
					'admins'  => __( 'Organisers only', 'buddynext' ),
				),
				'section'    => 'integrations',
				'sort_order' => 25,
				'visibility' => 'members',
				'core'       => true,
			)
		);
		$registry->register(
			'jetonomy_forum_id',
			array(
				'label'      => __( 'Linked forum ID', 'buddynext' ),
				'type'       => 'number',
				'default'    => '0',
				'section'    => 'integrations',
				'sort_order' => 30,
				'visibility' => 'members',
				'core'       => true,
			)
		);
	}
}
