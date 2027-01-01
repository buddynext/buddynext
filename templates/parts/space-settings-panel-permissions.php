<?php
/**
 * BuddyNext template part: space-settings-panel-permissions.
 *
 * Renders the "Permissions" panel inside the space settings shell. Self-
 * contained — emits its own `<form>`, nonce, and save row.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var object $space                Required. Space row.
 * @var array  $permissions_settings Required. Bundle:
 *   - `who_can_post`          (string) 'members'|'mods'|'owner'
 *   - `who_can_invite`        (string) 'members'|'mods'|'owner'
 *   - `require_join_approval` (bool)
 *   - `auto_join_on_signup`    (bool)   Site admin only.
 *   - `auto_join_member_types` (array)  Site admin only.
 *   - `space_id`              (int)
 *   - `space_url`             (string) Cancel-link URL.
 * @var bool   $is_space_owner       Required. Whether the viewer owns the space. On this
 *                                   panel join approval is moderator-writable, while who
 *                                   can post / invite is owner-only: a structural control,
 *                                   not moderating the people already in the space
 *                                   (card 10264293210). Auto-join is the site admin's. The
 *                                   owner-only controls are not rendered for a moderator.
 *                                   Defaults to false: a caller that forgets to pass it
 *                                   gets the safe view.
 * @var array  $classes              Optional. Extra CSS classes appended to `.bn-card`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_space_settings_panel_permissions_before', $args )
 *   - do_action( 'buddynext_part_space_settings_panel_permissions_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_space_settings_panel_permissions_args',    array $args )
 *   - apply_filters( 'buddynext_part_space_settings_panel_permissions_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'space'                => isset( $space ) ? $space : null,
	'permissions_settings' => isset( $permissions_settings ) && is_array( $permissions_settings ) ? $permissions_settings : array(),
	'is_space_owner'       => isset( $is_space_owner ) ? (bool) $is_space_owner : false,
	'classes'              => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_space_settings_panel_permissions_args', $args );

$bn_space = $args['space'];
if ( ! $bn_space ) {
	return;
}

$bn_settings              = (array) $args['permissions_settings'];
$bn_space_id              = isset( $bn_settings['space_id'] ) ? (int) $bn_settings['space_id'] : 0;
$bn_space_url             = isset( $bn_settings['space_url'] ) ? (string) $bn_settings['space_url'] : '';
$bn_who_can_post          = isset( $bn_settings['who_can_post'] ) ? (string) $bn_settings['who_can_post'] : 'members';
$bn_who_can_invite        = isset( $bn_settings['who_can_invite'] ) ? (string) $bn_settings['who_can_invite'] : 'mods';
$bn_require_join_approval = ! empty( $bn_settings['require_join_approval'] );

/*
 * "Require approval to join" only does anything on a type whose join method is `direct`
 * (stock: Open). SpaceController::join() reads the flag ONLY inside a `'direct' === $join_method`
 * branch — a private space already routes joins through a request queue, and a secret space is
 * invite-only, so on those two the toggle was read, ignored, and still shown. An owner could
 * switch it on, see it persist, and reasonably conclude approvals were now on. It changed nothing.
 *
 * Asked of the registry rather than compared against 'open', so a custom type that registers with
 * join => 'direct' gets the toggle too, and one that does not, does not.
 */
$bn_join_method         = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $bn_space->type ?? 'open' ) );
$bn_approval_is_live    = 'direct' === $bn_join_method;
$bn_auto_join_on_signup = ! empty( $bn_settings['auto_join_on_signup'] );
$bn_auto_join_types     = isset( $bn_settings['auto_join_member_types'] ) ? (array) $bn_settings['auto_join_member_types'] : array();
// Member types are resolved here (settings render only), never in the always-on
// field registration. Empty list = the filter UI is hidden (nothing to limit by).
$bn_member_types = buddynext_service( 'member_types' )->get_all();

// The thresholds above are a moderator's to set. Auto-join is not: it decides who
// gets pulled into this space automatically at signup, which is reach across the
// whole site's membership rather than moderation of the people already here.
// A moderator does not see the controls at all — showing a control that would be
// rejected on save is the dead-control bug we keep having to fix.
$bn_is_space_owner = ! empty( $args['is_space_owner'] );
$bn_is_site_admin  = \BuddyNext\Spaces\SpaceVisibility::is_site_admin( get_current_user_id() );

$bn_classes = array_merge( array( 'bn-card', 'bn-space-settings__panel' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_space_settings_panel_permissions_classes', $bn_classes, $args );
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

do_action( 'buddynext_part_space_settings_panel_permissions_before', $args );
?>
<form
	method="post"
	action=""
	class="bn-space-settings__form"
	data-bn-settings-permissions-form
	<?php // Join approval is the one control here a moderator can save; without it there is nothing to save. ?>
	<?php echo ( $bn_is_space_owner || $bn_approval_is_live ) ? '' : 'data-bn-readonly'; ?>
	data-space-id="<?php echo esc_attr( (string) $bn_space_id ); ?>"
	data-wp-on--input="actions.savebarMarkDirty"
	data-wp-on--change="actions.savebarMarkDirty"
>
	<?php wp_nonce_field( 'bn_space_permissions_' . $bn_space_id, 'bn_space_permissions_nonce' ); ?>

	<div class="<?php echo esc_attr( $bn_class ); ?>">
		<header class="bn-space-settings__panel-head">
			<h2 class="bn-space-settings__panel-title"><?php esc_html_e( 'Permissions', 'buddynext' ); ?></h2>
			<p class="bn-space-settings__panel-desc"><?php esc_html_e( 'Who can post, invite, and join this space.', 'buddynext' ); ?></p>
		</header>

		<?php
		// who_can_post / who_can_invite are OWNER-only (CoreSpaceFields writable_by =>
		// 'owner'), and the save path only accepts them from an owner. Render them
		// read-only + explain why for a moderator, so the control is not "live but
		// silently refused" — the dead-control the panel exists to prevent (card
		// 10264293210). A disabled select also does not submit, so it can never abort
		// a moderator's atomic save.
		$bn_owner_only_lock = ! $bn_is_space_owner;
		?>
		<div class="bn-space-settings__field">
			<label for="bn_who_can_post"><?php esc_html_e( 'Who can post', 'buddynext' ); ?></label>
			<select id="bn_who_can_post" name="who_can_post" class="bn-select" <?php disabled( $bn_owner_only_lock ); ?>>
				<option value="members" <?php selected( $bn_who_can_post, 'members' ); ?>>
					<?php esc_html_e( 'All members', 'buddynext' ); ?>
				</option>
				<option value="mods" <?php selected( $bn_who_can_post, 'mods' ); ?>>
					<?php esc_html_e( 'Moderators and owner only', 'buddynext' ); ?>
				</option>
				<option value="owner" <?php selected( $bn_who_can_post, 'owner' ); ?>>
					<?php esc_html_e( 'Owner only (announcements)', 'buddynext' ); ?>
				</option>
			</select>
			<?php if ( $bn_owner_only_lock ) : ?>
				<p class="bn-space-settings__hint"><?php esc_html_e( 'Only the space owner can change who may post.', 'buddynext' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="bn-space-settings__field">
			<label for="bn_who_can_invite"><?php esc_html_e( 'Who can invite new members', 'buddynext' ); ?></label>
			<select id="bn_who_can_invite" name="who_can_invite" class="bn-select" <?php disabled( $bn_owner_only_lock ); ?>>
				<option value="members" <?php selected( $bn_who_can_invite, 'members' ); ?>>
					<?php esc_html_e( 'All members', 'buddynext' ); ?>
				</option>
				<option value="mods" <?php selected( $bn_who_can_invite, 'mods' ); ?>>
					<?php esc_html_e( 'Moderators and owner', 'buddynext' ); ?>
				</option>
				<option value="owner" <?php selected( $bn_who_can_invite, 'owner' ); ?>>
					<?php esc_html_e( 'Owner only', 'buddynext' ); ?>
				</option>
			</select>
			<?php if ( $bn_owner_only_lock ) : ?>
				<p class="bn-space-settings__hint"><?php esc_html_e( 'Only the space owner can change who may invite new members.', 'buddynext' ); ?></p>
			<?php endif; ?>
		</div>

		<?php
		// Registered by BuddyNext Pro while Space chat is on.
		$bn_chat_field = \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_field( 'space_chat' );
		if ( $bn_chat_field ) :
			$bn_chat_value = (string) buddynext_get_space_field( $bn_space_id, 'space_chat' );
			?>
			<div class="bn-space-settings__field">
				<label for="bn_space_chat"><?php echo esc_html( $bn_chat_field['label'] ); ?></label>
				<select id="bn_space_chat" name="space_chat" class="bn-select" aria-describedby="bn_space_chat_hint" <?php disabled( $bn_owner_only_lock ); ?>>
					<?php foreach ( $bn_chat_field['options'] as $bn_chat_option => $bn_chat_label ) : ?>
						<option value="<?php echo esc_attr( (string) $bn_chat_option ); ?>" <?php selected( $bn_chat_value, (string) $bn_chat_option ); ?>><?php echo esc_html( $bn_chat_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="bn-space-settings__hint" id="bn_space_chat_hint">
					<?php echo esc_html( $bn_owner_only_lock ? __( 'Only the space owner can change the chat.', 'buddynext' ) : $bn_chat_field['description'] ); ?>
				</p>
			</div>
		<?php endif; ?>

		<?php
		/*
		 * Shown only where it acts. This is NOT a fourth space type: it is a property of an open
		 * space, and "anyone can read us, but we vet who joins" is a real and common way to run a
		 * community — so the capability stays. What goes is showing the control on the two types
		 * where it was decorative.
		 */
		?>
		<?php if ( $bn_approval_is_live ) : ?>
			<div class="bn-toggle-row">
				<div class="bn-toggle-row__copy">
					<div class="bn-toggle-row__label"><?php esc_html_e( 'Require approval to join', 'buddynext' ); ?></div>
					<div class="bn-toggle-row__desc"><?php esc_html_e( 'Anyone can read this space, but new members must be approved by the owner or a moderator.', 'buddynext' ); ?></div>
				</div>
				<label class="bn-space-settings__toggle-shell">
					<input type="checkbox" class="bn-space-settings__toggle-input" name="require_join_approval" value="1" <?php checked( $bn_require_join_approval ); ?>>
					<span class="bn-toggle" aria-hidden="true"></span>
				</label>
			</div>
		<?php else : ?>
			<?php
			// Say why it is absent, rather than leaving a silent hole where a control used to be.
			?>
			<p class="bn-space-settings__hint">
				<?php
				if ( 'request' === $bn_join_method ) {
					esc_html_e( 'This space type already sends every join through the approval queue.', 'buddynext' );
				} else {
					esc_html_e( 'This space type is invite only, so there are no join requests to approve.', 'buddynext' );
				}
				?>
			</p>
		<?php endif; ?>

		<?php // Auto-join reaches the whole site's membership, so only a site admin sets it. The owner of a Space that has it on is told so. ?>
		<?php if ( $bn_is_space_owner && $bn_auto_join_on_signup && ! $bn_is_site_admin ) : ?>
			<p class="bn-space-settings__hint"><?php esc_html_e( 'New members are added to this space automatically. A site admin manages this.', 'buddynext' ); ?></p>
		<?php elseif ( $bn_is_site_admin ) : ?>

			<div class="bn-toggle-row">
				<div class="bn-toggle-row__copy">
					<div class="bn-toggle-row__label"><?php esc_html_e( 'Auto-join new members', 'buddynext' ); ?></div>
					<div class="bn-toggle-row__desc"><?php esc_html_e( 'New members are added to this space automatically. They can leave at any time.', 'buddynext' ); ?></div>
				</div>
				<label class="bn-space-settings__toggle-shell">
					<input type="checkbox" class="bn-space-settings__toggle-input" name="auto_join_on_signup" value="1" <?php checked( $bn_auto_join_on_signup ); ?>>
					<span class="bn-toggle" aria-hidden="true"></span>
				</label>
			</div>

			<?php // Sub-option of auto-join: limit it to member types. Only meaningful when the toggle above is on. ?>
			<?php if ( ! empty( $bn_member_types ) ) : ?>
				<div class="bn-space-settings__field bn-space-settings__field--sub">
					<label><?php esc_html_e( 'Limit auto-join to member types', 'buddynext' ); ?></label>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Leave all unchecked to auto-join every new member. Tick types to auto-join only members assigned that type. Only applies when auto-join is on.', 'buddynext' ); ?></p>
					<div class="bn-checkbox-grid">
						<?php foreach ( $bn_member_types as $bn_mt ) : ?>
							<?php $bn_mt_slug = isset( $bn_mt['slug'] ) ? (string) $bn_mt['slug'] : ''; ?>
							<?php
							if ( '' === $bn_mt_slug ) {
								continue; }
							?>
							<label class="bn-checkbox-row">
								<input type="checkbox" name="auto_join_member_types[]" value="<?php echo esc_attr( $bn_mt_slug ); ?>" <?php checked( in_array( $bn_mt_slug, $bn_auto_join_types, true ) ); ?>>
								<span><?php echo esc_html( isset( $bn_mt['name'] ) ? (string) $bn_mt['name'] : $bn_mt_slug ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endif; ?>

		<?php endif; ?>

		<?php
		// Auto-join only reaches new members. A site admin can add the members who
		// signed up before it was switched on; shown only once auto-join is saved on.
		if ( $bn_auto_join_on_signup && $bn_is_site_admin ) :
			$bn_backfill         = new \BuddyNext\Spaces\AutoJoinBackfill();
			$bn_backfill_running = $bn_backfill->is_queued( $bn_space_id );
			$bn_backfill_count   = $bn_backfill_running ? 0 : $bn_backfill->count( $bn_space_id );
			?>
			<div class="bn-space-settings__field bn-space-settings__field--sub">
				<label><?php esc_html_e( 'Existing members', 'buddynext' ); ?></label>
				<?php if ( $bn_backfill_running ) : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Adding existing members now. The space owner gets a notice when it is done.', 'buddynext' ); ?></p>
				<?php elseif ( $bn_backfill_count > 0 ) : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Auto-join only adds members who sign up from now on. Add the members who joined the site before it was switched on.', 'buddynext' ); ?></p>
					<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-bn-auto-join-apply data-space-id="<?php echo esc_attr( (string) $bn_space_id ); ?>" data-wp-on--click="actions.applyAutoJoin">
						<?php
						/* translators: %s: number of members */
						echo esc_html( sprintf( _n( 'Add %s existing member now', 'Add %s existing members now', $bn_backfill_count, 'buddynext' ), number_format_i18n( $bn_backfill_count ) ) );
						?>
					</button>
				<?php else : ?>
					<p class="bn-space-settings__hint"><?php esc_html_e( 'Every existing member who matches auto-join is already in this space.', 'buddynext' ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

	</div>

	<?php // Save is handled by the shared sticky save bar in templates/spaces/settings.php. ?>
</form>
<?php
do_action( 'buddynext_part_space_settings_panel_permissions_after', $args );
