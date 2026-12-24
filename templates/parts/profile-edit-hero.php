<?php
/**
 * BuddyNext template part: profile-edit-hero.
 *
 * Renders the edit-profile hero card that mirrors the view.php visual
 * language — cover image with "Change cover" trigger, avatar with edit
 * trigger, and editable display-name + headline fields plus the @handle
 * badge. Used by `templates/profile/edit.php`.
 *
 * The two file-inputs for avatar/cover upload live inside the hero card
 * (see the bottom of the markup) so the section stays self-contained.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var int    $profile_user_id Required. ID of the profile being edited.
 * @var string $display_name    Required. Current display-name value.
 * @var string $headline        Optional. Current headline value.
 * @var bool   $show_headline   Optional. False when the owner turned the Headline field Off. Default true.
 * @var string $username        Required. The member's public handle (bn_profile_slug ?: user_nicename) for the @handle badge - never user_login.
 * @var string $avatar_url      Optional. Resolved avatar URL.
 * @var string $cover_url       Optional. Resolved cover URL.
 * @var string $initials        Optional. Fallback initials shown when no avatar URL.
 * @var array  $classes         Optional. Extra CSS classes appended to `.bn-pf-hero`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_profile_edit_hero_before', $args )
 *   - do_action( 'buddynext_part_profile_edit_hero_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_profile_edit_hero_args',    array $args )
 *   - apply_filters( 'buddynext_part_profile_edit_hero_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'profile_user_id'      => isset( $profile_user_id ) ? (int) $profile_user_id : 0,
	'display_name'         => isset( $display_name ) ? (string) $display_name : '',
	'headline'             => isset( $headline ) ? (string) $headline : '',
	// Admin-configured headline field strings (bn_profile_fields row). Empty
	// values fall back to the translated defaults at render time — so renames
	// in the field manager show here, and a fresh install stays translatable.
	'headline_label'       => isset( $headline_label ) ? (string) $headline_label : '',
	'headline_placeholder' => isset( $headline_placeholder ) ? (string) $headline_placeholder : '',
	'headline_hint'        => isset( $headline_hint ) ? (string) $headline_hint : '',
	'show_headline'        => isset( $show_headline ) ? (bool) $show_headline : true,
	'username'             => isset( $username ) ? (string) $username : '',
	'avatar_url'           => isset( $avatar_url ) ? (string) $avatar_url : '',
	'cover_url'            => isset( $cover_url ) ? (string) $cover_url : '',
	'initials'             => isset( $initials ) ? (string) $initials : '',
	'has_custom_avatar'    => isset( $has_custom_avatar ) ? (bool) $has_custom_avatar : false,
	'classes'              => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_profile_edit_hero_args', $args );

if ( $args['profile_user_id'] <= 0 ) {
	return;
}

$bn_classes = array_merge( array( 'bn-pf-hero', 'bn-card', 'bn-ep-hero' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_profile_edit_hero_classes', $bn_classes, $args );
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

$bn_ep_name       = (string) $args['display_name'];
$bn_ep_headline   = (string) $args['headline'];
$bn_ep_hl_label   = '' !== (string) $args['headline_label'] ? (string) $args['headline_label'] : __( 'Headline', 'buddynext' );
$bn_ep_hl_ph      = '' !== (string) $args['headline_placeholder'] ? (string) $args['headline_placeholder'] : __( 'For example: Software Engineer at Acme Co.', 'buddynext' );
$bn_ep_hl_hint    = '' !== (string) $args['headline_hint'] ? (string) $args['headline_hint'] : __( 'Shown under your name across the community.', 'buddynext' );
$bn_ep_login      = (string) $args['username'];
$bn_ep_avatar     = (string) $args['avatar_url'];
$bn_ep_cover      = (string) $args['cover_url'];
$bn_ep_init       = (string) $args['initials'];
$bn_ep_has_avatar = (bool) $args['has_custom_avatar'];

do_action( 'buddynext_part_profile_edit_hero_before', $args );
?>
<section class="<?php echo esc_attr( $bn_class ); ?>">
	<?php
	// Same reposition contract as the public hero (object-position + scale).
	$bn_ep_focal = (array) get_user_meta( $args['profile_user_id'], 'buddynext_cover_focal', true );
	$bn_ep_fx    = isset( $bn_ep_focal['x'] ) ? max( 0.0, min( 100.0, (float) $bn_ep_focal['x'] ) ) : 50.0;
	$bn_ep_fy    = isset( $bn_ep_focal['y'] ) ? max( 0.0, min( 100.0, (float) $bn_ep_focal['y'] ) ) : 50.0;
	$bn_ep_zoom  = isset( $bn_ep_focal['zoom'] ) ? max( 1.0, min( 3.0, (float) $bn_ep_focal['zoom'] ) ) : 1.0;
	?>
	<div class="bn-pf-cover<?php echo '' !== $bn_ep_cover ? ' bn-pf-cover--has-image' : ''; ?>" data-wp-bind--aria-busy="context.coverUploading">
		<img class="bn-pf-cover__img"
			data-bn-cover-preview
			data-focal-x="<?php echo esc_attr( (string) $bn_ep_fx ); ?>"
			data-focal-y="<?php echo esc_attr( (string) $bn_ep_fy ); ?>"
			data-focal-zoom="<?php echo esc_attr( (string) $bn_ep_zoom ); ?>"
			src="<?php echo esc_url( $bn_ep_cover ); ?>"
			alt=""
			style="object-position:<?php echo esc_attr( (string) $bn_ep_fx ); ?>% <?php echo esc_attr( (string) $bn_ep_fy ); ?>%;transform:scale(<?php echo esc_attr( (string) $bn_ep_zoom ); ?>);<?php echo '' === $bn_ep_cover ? 'display:none;' : ''; ?>" />
		<span class="bn-pf-cover__spinner" aria-hidden="true" hidden data-wp-bind--hidden="!context.coverUploading"></span>
		<div class="bn-pf-cover__actions">
			<button class="bn-pf-cover__remove bn-ep-cover-remove"
				type="button"
				data-bn-cover-remove
				aria-label="<?php esc_attr_e( 'Remove cover photo', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Remove cover photo', 'buddynext' ); ?>"
				<?php echo '' !== $bn_ep_cover ? '' : 'hidden'; ?>
				data-wp-on--click="actions.removeCover">
				<?php buddynext_icon( 'trash' ); ?>
			</button>
			<button class="bn-pf-cover__edit bn-ep-cover-btn"
				type="button"
				data-wp-bind--disabled="context.coverUploading"
				aria-label="<?php esc_attr_e( 'Change cover photo', 'buddynext' ); ?>"
				data-wp-on--click="actions.triggerCoverUpload">
				<?php buddynext_icon( 'camera' ); ?>
				<span><?php esc_html_e( 'Change cover', 'buddynext' ); ?></span>
			</button>
			<?php // Frames the cover that is already set; shown only while there is a cover (assets/js/profile/store.js keeps it in step). ?>
			<button class="bn-pf-cover__edit bn-ep-cover-btn"
				type="button"
				data-bn-cover-reposition
				data-wp-bind--disabled="context.coverUploading"
				<?php echo '' !== $bn_ep_cover ? '' : 'hidden'; ?>
				aria-label="<?php esc_attr_e( 'Reposition cover photo', 'buddynext' ); ?>"
				data-wp-on--click="actions.repositionCover">
				<?php buddynext_icon( 'move' ); ?>
				<span><?php esc_html_e( 'Reposition', 'buddynext' ); ?></span>
			</button>
		</div>
	</div>

	<div class="bn-pf-head bn-ep-hero-head">
		<div class="bn-pf-avatar-wrap bn-ep-avatar-wrap" data-wp-bind--aria-busy="context.avatarUploading">
			<span class="bn-avatar bn-ep-avatar-preview" data-size="2xl" data-bn-initials="<?php echo esc_attr( $bn_ep_init ); ?>">
				<?php if ( '' !== $bn_ep_avatar ) : ?>
					<img src="<?php echo esc_url( $bn_ep_avatar ); ?>"
						alt="<?php echo esc_attr( $bn_ep_name ); ?>" />
				<?php else : ?>
					<?php echo esc_html( $bn_ep_init ); ?>
				<?php endif; ?>
				<span class="bn-ep-avatar-spinner" aria-hidden="true" hidden data-wp-bind--hidden="!context.avatarUploading"></span>
			</span>
			<button class="bn-ep-avatar-btn"
				type="button"
				aria-label="<?php esc_attr_e( 'Change profile photo', 'buddynext' ); ?>"
				data-wp-bind--disabled="context.avatarUploading"
				data-wp-on--click="actions.triggerAvatarUpload">
				<?php buddynext_icon( 'edit' ); ?>
			</button>
			<button class="bn-ep-avatar-remove"
				type="button"
				data-bn-avatar-remove
				aria-label="<?php esc_attr_e( 'Remove profile photo', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Remove profile photo', 'buddynext' ); ?>"
				<?php echo $bn_ep_has_avatar ? '' : 'hidden'; ?>
				data-wp-on--click="actions.removeAvatar">
				<?php buddynext_icon( 'trash' ); ?>
			</button>
		</div>

		<div class="bn-pf-id bn-ep-hero-id">
			<div class="bn-ep-hero-field"
				<?php
				// Controlled value: this is the only field that carries BOTH a reactive
				// directive (the error class bound to context.errors) AND a pre-filled
				// value. Without a reactive value binding, the Interactivity re-render
				// fired when validateField touches context.errors on blur would reset
				// this uncontrolled input back to its server-rendered value (the login),
				// so the name appeared un-editable. Seeding the value into context and
				// binding data-wp-bind--value makes the re-render preserve what the
				// member typed.
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context() returns an escaped data-wp-context attribute.
				echo wp_interactivity_data_wp_context( array( 'nameValue' => \BuddyNext\Profile\FieldType::plain_text( (string) $bn_ep_name ) ) );
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			>
				<label class="bn-ep-hero-label" for="bn-ep-name">
					<?php esc_html_e( 'Display name', 'buddynext' ); ?>
					<span class="bn-ep-required" aria-hidden="true">*</span>
				</label>
				<input class="bn-input bn-ep-hero-name"
					type="text"
					id="bn-ep-name"
					name="display_name"
					value="<?php echo esc_attr( $bn_ep_name ); ?>"
					data-wp-bind--value="context.nameValue"
					placeholder="<?php esc_attr_e( 'Your full name', 'buddynext' ); ?>"
					required
					aria-required="true"
					aria-describedby="bn-ep-error-display_name"
					data-wp-class--bn-input--error="context.errors.display_name"
					data-wp-on--input="actions.syncNameField"
					data-wp-on--blur="actions.validateField" />
				<span class="bn-ep-field-error"
					id="bn-ep-error-display_name"
					role="alert"
					data-wp-text="context.errors.display_name"
					data-wp-bind--hidden="!context.errors.display_name"></span>
			</div>
			<?php if ( $args['show_headline'] ) : ?>
			<div class="bn-ep-hero-field">
				<label class="bn-ep-hero-label" for="bn-ep-headline">
					<?php echo esc_html( $bn_ep_hl_label ); ?>
				</label>
				<input class="bn-input bn-ep-hero-headline"
					type="text"
					id="bn-ep-headline"
					name="headline"
					maxlength="<?php echo (int) \BuddyNext\Profile\FieldType::TEXT_CAPS['headline']; ?>"
					value="<?php echo esc_attr( $bn_ep_headline ); ?>"
					placeholder="<?php echo esc_attr( $bn_ep_hl_ph ); ?>"
					aria-describedby="bn-ep-headline-hint"
					data-wp-on--blur="actions.autosave" />
				<span class="bn-ep-hint" id="bn-ep-headline-hint">
					<?php echo esc_html( $bn_ep_hl_hint ); ?>
				</span>
			</div>
			<?php endif; ?>
			<div class="bn-ep-hero-handle">
				<span class="bn-badge" data-tone="accent"><bdi dir="ltr">@<?php echo esc_html( $bn_ep_login ); ?></bdi></span>
			</div>
		</div>
	</div>

	<?php
	// The visible "Change photo" / "Change cover" buttons are the real controls;
	// these inputs exist only to be .click()ed by triggerAvatarUpload() /
	// triggerCoverUpload() and by the #avatar / #cover deep-link.
	//
	// .bn-ep-file-hidden is the clip pattern, NOT display:none - so without the
	// two attributes below each input stays focusable and stays in the
	// accessibility tree: a keyboard user hits an unnamed tab stop that silently
	// opens the same dialog the button above already opens. Removed from both,
	// which is safe precisely because nothing ever focuses them - only .click().
	?>
	<input
		type="file"
		id="bn-ep-avatar-file"
		data-bn-autosave
		accept="image/jpeg,image/png,image/gif,image/webp"
		class="bn-ep-file-hidden"
		tabindex="-1"
		aria-hidden="true"
		data-wp-on--change="actions.handleAvatarFileChange"
	/>
	<input
		type="file"
		id="bn-ep-cover-file"
		accept="image/jpeg,image/png,image/webp"
		class="bn-ep-file-hidden"
		tabindex="-1"
		aria-hidden="true"
		data-wp-on--change="actions.handleCoverFileChange"
	/>
</section>
<?php
do_action( 'buddynext_part_profile_edit_hero_after', $args );
