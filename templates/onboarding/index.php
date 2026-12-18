<?php
/**
 * BuddyNext — Onboarding Wizard template.
 *
 * Five-step wizard shown to new users after registration. Steps:
 *   1. Profile       — display name, username, bio.
 *   2. Interests     — space-category chip grid ("What are you into?").
 *                      Auto-skipped server-side when the owner has defined
 *                      no categories (OnboardingService::step_list() drops
 *                      it; the wizard renders four steps, no gap).
 *   3. Spaces        — suggested-spaces card list (join inline).
 *   4. People        — suggested-follows grid (follow inline).
 *   5. Notifications — delivery-channel toggles.
 *
 * Each step is fully reactive via the Interactivity API store
 * (`@buddynext/onboarding`). Continue / Back / Skip / Finish actions
 * walk the wizard without page reloads. A visual `.bn-progress` bar
 * grows step-to-step.
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

use BuddyNext\Feed\ExploreService;
use BuddyNext\Profile\AvatarService;

// Guest gate and "already completed" redirect are enforced upstream in
// PageRouter::dispatch_hub_template() so they fire before wp_head().
$ob_user_id = get_current_user_id();

$ob_user = get_userdata( $ob_user_id );
if ( ! $ob_user ) {
	wp_die( esc_html__( 'Member not found.', 'buddynext' ) );
}

$display_name  = $ob_user->display_name;
$current_login = $ob_user->user_login;
// Surface the user's BN profile slug ("handle") if they've set one, otherwise
// fall back to the PUBLIC HANDLE — user_nicename — never the raw user_login.
// The onboarding submit saves whatever the user finalises into the
// bn_profile_slug user_meta via PUT /profile-slug.
//
// The fallback used to be $current_login, which is how a member came to confirm
// a handle they never got. RegistrationService::unique_login() derives a login
// from the email local part with sanitize_user( ..., true ), which KEEPS a
// period — so shubham.qa@ produced the login "shubham.qa". The wizard then
// pre-filled that verbatim, while OnboardingService::save_slug() runs
// sanitize_title(), which STRIPS periods. The member confirmed "shubham.qa" and
// the community got "@shubham-qa".
//
// user_nicename is the right fallback on both counts: WP derives it as
// sanitize_title( user_login ), so it is already in the handle charset, and it
// is exactly what PageRouter::member_handle() falls back to when no
// bn_profile_slug is set (see :2619). What the wizard shows is now what the
// wizard saves. Handle::CHARSET excludes '.' by design, so this closes the gap
// rather than widening the charset.
$current_slug = (string) get_user_meta( $ob_user_id, 'bn_profile_slug', true );
if ( '' === $current_slug ) {
	$current_slug = (string) $ob_user->user_nicename;
}
if ( '' === $current_slug ) {
	$current_slug = sanitize_title( $current_login );
}

$initials = '' !== trim( $display_name )
	? AvatarService::initials_for( $display_name )
	: AvatarService::initials_for( $current_login );

$avatar_url = get_avatar_url( $ob_user_id, array( 'size' => 100 ) );
// Custom uploaded avatar only (empty for the generated initials fallback) — the
// live preview shows the photo when set, the initial otherwise.
$custom_avatar = buddynext_service( 'avatars' )->stored_avatar( $ob_user_id );
$bio           = (string) get_user_meta( $ob_user_id, 'bn_bio', true );

$bn_ob_service = new \BuddyNext\Onboarding\OnboardingService();

// Server-decided step list — the Interests step is present only when the
// owner has authored space categories, so an empty taxonomy renders a
// four-step wizard with contiguous numbering (no gap, no empty step).
$steps       = $bn_ob_service->step_list();
$total_steps = count( $steps );
$step_pos    = array();
foreach ( $steps as $bn_ob_step_num => $bn_ob_step_info ) {
	$step_pos[ $bn_ob_step_info['key'] ] = (int) $bn_ob_step_num;
}

$saved_step = max( 1, min( $total_steps, (int) get_user_meta( $ob_user_id, 'bn_onboarding_step', true ) ) );
// Dev-only: ?_step=N (with redo) lets the user jump to a specific step
// for testing. Requires ?redo=1 to opt in so a stray bookmarked link
// can't be used to skip past a step.
if ( isset( $_GET['redo'] ) && isset( $_GET['_step'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$saved_step = max( 1, min( $total_steps, (int) $_GET['_step'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
}

// Interests step data: the categories a member may pick (name + color) and the
// member's already-stored picks (redo / resume case). Absent step → both empty.
$bn_ob_categories   = array();
$bn_ob_interest_ids = array();
if ( isset( $step_pos['interests'] ) ) {
	$bn_ob_categories   = ( new \BuddyNext\Spaces\SpaceCategoryService() )->get_for_members();
	$bn_ob_interest_ids = $bn_ob_service->get_interest_ids( $ob_user_id );
}

$bn_ob_members = buddynext_service( 'space_members' );
$bn_ob_follows = buddynext_service( 'follows' );
$bn_ob_explore = new ExploreService();

// Spaces the user already belongs to (incl. auto-joined) — needed to exclude
// them from the recommendations AND to prefill Join states.
$joined_space_ids = array_map( 'intval', (array) $bn_ob_members->spaces_for_user( $ob_user_id ) );

// Recommended spaces (step 3) — the owner's FEATURED spaces first, then the
// ranked personal suggestions (social proof + category + popularity) fill the
// rest. Wizard step 3 promises ONE-CLICK join, so only direct-join (open) spaces
// belong here — a private space's request-to-join flow needs its own page (found
// on the 1.0.4 dist-zip journey QA: a new member "joined" a private space from
// this list with no approval). Exclude anything the member is already in
// (auto-joined spaces are NOT shown as "Joined" here), dedupe, cap at 6.
$bn_ob_featured = ( new \BuddyNext\Spaces\SpaceService() )->featured_spaces( $ob_user_id, 6, 'onboarding' );
// Ask for twice the display count: the loop below drops private and joined
// spaces, and a 6-space sample shrank to 4 or 5 after that filter.
$bn_ob_suggested = ( new \BuddyNext\Spaces\SpaceSuggestionService() )->suggest( $ob_user_id, 12 );

$recommended_spaces = array();
$bn_ob_seen         = array();
foreach ( array_merge( $bn_ob_featured, $bn_ob_suggested ) as $ob_s ) {
	$ob_id = (int) ( $ob_s['id'] ?? 0 );
	if ( $ob_id <= 0 || isset( $bn_ob_seen[ $ob_id ] ) || in_array( $ob_id, $joined_space_ids, true ) ) {
		continue;
	}
	if ( 'direct' !== \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $ob_s['type'] ?? 'open' ) ) ) {
		continue;
	}
	$bn_ob_seen[ $ob_id ] = true;
	$recommended_spaces[] = $ob_s;
	if ( count( $recommended_spaces ) >= 6 ) {
		break;
	}
}

// People the user already follows (prefill the Follow button states).
$already_following = $bn_ob_follows->following( $ob_user_id );

// Suggested people to follow — the ranked engine (interest overlap +
// friends-of-friends, same list as GET /follow-suggestions) so the picks made
// on the Interests step personalize this one; newest members remain the
// fallback when the engine has no signal (member skipped interests and
// follows nobody yet). The interests Continue reloads the page after saving,
// so a first-run wizard reaches this code AFTER the picks are stored.
$bn_ob_suggested_ids = array_slice( $bn_ob_follows->suggestions( $ob_user_id ), 0, 5 );
if ( array() === $bn_ob_suggested_ids ) {
	$bn_ob_suggested_ids = $bn_ob_explore->suggested_member_ids( 5 );
}

$bn_ob_identity  = buddynext_service( 'profiles' )->card_identity_for( $ob_user_id, $bn_ob_suggested_ids );
$suggested_users = array();
foreach ( $bn_ob_suggested_ids as $sug_uid ) {
	$sug_uid = (int) $sug_uid;
	if ( $sug_uid <= 0 || $sug_uid === $ob_user_id ) {
		continue;
	}
	$sug_wp_user = get_userdata( $sug_uid );
	if ( ! $sug_wp_user ) {
		continue;
	}
	$suggested_users[] = array(
		'id'             => $sug_uid,
		'display_name'   => $sug_wp_user->display_name,
		// Public handle (bn_profile_slug ?: user_nicename), never user_login.
		'handle'         => \BuddyNext\Core\PageRouter::member_handle( $sug_uid ),
		'headline'       => (string) ( $bn_ob_identity[ $sug_uid ]['headline'] ?? '' ),
		'follower_count' => $bn_ob_follows->follower_count( $sug_uid ),
	);
}

$rest_nonce = wp_create_nonce( 'wp_rest' );
$rest_root  = esc_url_raw( rest_url( 'buddynext/v1/' ) );

// Read the user's master channel prefs so the toggles render with the
// right initial state. Defaults mirror NotificationController::get_notification_channels:
// in-app + email default on; push defaults to whether Pro Push is installed.
$channel_prefs  = get_user_meta( $ob_user_id, 'bn_channel_prefs', true );
$channel_prefs  = is_array( $channel_prefs ) ? $channel_prefs : array();
$push_available = buddynext_push_available();
$initial_email  = array_key_exists( 'email', $channel_prefs ) ? (bool) $channel_prefs['email'] : true;
$initial_in_app = array_key_exists( 'in_app', $channel_prefs ) ? (bool) $channel_prefs['in_app'] : true;
$initial_push   = array_key_exists( 'push', $channel_prefs ) ? (bool) $channel_prefs['push'] : $push_available;
$initial_sound  = array_key_exists( 'sound', $channel_prefs ) ? (bool) $channel_prefs['sound'] : false;

$activity_url = \BuddyNext\Core\PageRouter::activity_url();
?>

<div class="bn-ob-wrap"
	data-wp-interactive="buddynext/onboarding"
	<?php
	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
	echo wp_interactivity_data_wp_context(
		array(
			'step'                => $saved_step,
			'totalSteps'          => $total_steps,
			'interestsStep'       => $step_pos['interests'] ?? 0,
			'notificationsStep'   => $step_pos['notifications'] ?? 0,
			'interestIds'         => $bn_ob_interest_ids,
			'joinedSpaces'        => $joined_space_ids,
			'followingUsers'      => $already_following,
			'displayName'         => $display_name,
			'displayNameDirty'    => false,
			'userLogin'           => $current_slug,
			'bio'                 => $bio,
			'avatarUrl'           => $custom_avatar,
			'avatarUploading'     => false,
			'usernameAvailable'   => true,
			'usernameChecking'    => false,
			'usernameStatusLabel' => '',
			'channelEmail'        => $initial_email,
			'channelInApp'        => $initial_in_app,
			'channelPush'         => $initial_push,
			'channelSound'        => $initial_sound,
			// What Skip on the notifications step puts back: the channels as they were.
			'channelDefaults'     => array(
				'email'  => $initial_email,
				'in_app' => $initial_in_app,
				'push'   => $initial_push,
				'sound'  => $initial_sound,
			),
			'pushAvailable'       => $push_available,
			'saving'              => false,
			'error'               => '',
			'restNonce'           => $rest_nonce,
			'restUrl'             => $rest_root,
			'redirectUrl'         => esc_url_raw( $activity_url ),
		)
	);
	// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	?>
>

	<div class="bn-ob-shell">

		<div class="bn-ob-form">

		<!-- Form header: brand + step counter (no separate progress bar — the
			stepper below is itself the progress indicator). -->
		<div class="bn-ob-form-head">
			<span class="bn-ob-form-head__step" data-wp-text="state.stepLabel"><?php echo esc_html( sprintf( /* translators: 1: current step number, 2: total step count. */ __( 'Step %1$d of %2$d', 'buddynext' ), $saved_step, $total_steps ) ); ?></span>
		</div>

		<!-- Numbered step header -->
		<nav class="bn-stepper bn-ob-stepper"
			aria-label="<?php esc_attr_e( 'Onboarding steps', 'buddynext' ); ?>">
			<?php
			$step_keys = array_keys( $steps );
			foreach ( $step_keys as $idx => $step_num ) :
				$step_info = $steps[ $step_num ];
				?>
				<div class="bn-stepper__item"
					data-step="<?php echo esc_attr( (string) $step_num ); ?>"
					data-wp-class--is-done="<?php echo esc_attr( 'state.isStepDone' . $step_num ); ?>"
					data-wp-class--is-active="<?php echo esc_attr( 'state.isStepActive' . $step_num ); ?>"
				>
					<span class="bn-stepper__dot" aria-hidden="true">
						<?php echo esc_html( (string) $step_num ); ?>
					</span>
					<span class="bn-ob-stepper__label"><?php echo esc_html( $step_info['label'] ); ?></span>
				</div>
				<?php if ( $idx < count( $step_keys ) - 1 ) : ?>
					<span class="bn-stepper__bar" aria-hidden="true"></span>
				<?php endif; ?>
			<?php endforeach; ?>
		</nav>

		<?php
		// The step shown first is known on the server, so every other step ships `hidden`: a script that is slow or blocked
		// leaves one step on screen instead of the whole wizard stacked. The store keeps the attribute in step afterwards.
		$bn_ob_hidden = static fn( int $position ): string => (int) $saved_step === $position ? '' : 'hidden';
		?>
		<div class="bn-ob-form-body">

		<!-- ── Step 1: Profile ── -->
		<section class="bn-ob-step"
			id="bn-ob-step-1"
			data-step="1"
			aria-labelledby="bn-ob-step-1-title"
			<?php echo esc_attr( $bn_ob_hidden( 1 ) ); ?>
			data-wp-bind--hidden="!state.isStep1"
		>

			<header class="bn-ob-step__head">
				<span class="bn-ob-step__icon" aria-hidden="true"><?php buddynext_icon( 'user' ); ?></span>
				<h1 id="bn-ob-step-1-title" class="bn-ob-step__title"><?php esc_html_e( 'Set up your profile', 'buddynext' ); ?></h1>
				<p class="bn-ob-step__sub"><?php esc_html_e( 'Help others discover you. You can change this any time.', 'buddynext' ); ?></p>
			</header>

			<div class="bn-ob-card">
				<div class="bn-ob-avatar-row">
					<button class="bn-avatar bn-ob-avatar"
						type="button"
						data-size="xl"
						aria-label="<?php esc_attr_e( 'Upload profile photo', 'buddynext' ); ?>"
						data-wp-bind--disabled="context.avatarUploading"
						data-wp-bind--aria-busy="context.avatarUploading"
						data-wp-on--click="actions.triggerAvatarUpload">
						<?php if ( $avatar_url ) : ?>
							<img src="<?php echo esc_attr( $avatar_url ); ?>"
								alt="<?php echo esc_attr( $display_name ); ?>" />
						<?php else : ?>
							<?php echo esc_html( $initials ); ?>
						<?php endif; ?>
						<span class="bn-ob-avatar__spinner" aria-hidden="true" hidden
							data-wp-bind--hidden="!context.avatarUploading"></span>
					</button>
					<input type="file"
						class="bn-ob-avatar-input"
						accept="image/jpeg,image/png"
						hidden
						data-wp-on--change="actions.handleAvatarUpload" />
					<?php
					// "Add a profile photo" has to BE the button, not describe one.
					//
					// The avatar image was the only thing wired to the file picker. The words
					// next to it — the words that literally say "Add a profile photo" — were an
					// inert <div> with cursor:auto. So the one element on the row that reads
					// like the thing you click did nothing when you clicked it, and the member
					// had to guess that the picture itself was the control. A dead affordance is
					// worse than no affordance: it teaches people the screen is broken.
					//
					// It is a <button> and not a <label for>, because the file input is driven
					// by the Interactivity store (actions.triggerAvatarUpload), the same action
					// the avatar fires. One control, two ways to hit it. The size hint stays
					// plain text — that is genuinely a description and should not look clickable.
					?>
					<div class="bn-ob-avatar-row__hint">
						<button type="button"
							class="bn-ob-avatar-row__cta"
							data-wp-bind--disabled="context.avatarUploading"
							data-wp-on--click="actions.triggerAvatarUpload">
							<?php esc_html_e( 'Add a profile photo', 'buddynext' ); ?>
						</button>
						<?php
						/*
						 * The pixel ceiling is deliberately NOT stated. It said "up to
						 * 1024x1024px", which stopped being true when the server moved to
						 * a megapixel budget, and it was the copy telling members their
						 * phone photo would be refused before they even tried.
						 *
						 * The real ceiling — 50 megapixels, 10000px a side — exists to
						 * stop a decompression bomb, not to guide a member. No photo any
						 * phone or camera produces comes close, so printing it is noise
						 * that reads as a hurdle. File type and size are the two limits
						 * a member can actually hit and act on.
						 */
						?>
						<span>
						<?php
						printf(
							/* translators: %s: maximum upload size in megabytes. */
							esc_html__( 'JPG or PNG, max %sMB.', 'buddynext' ),
							esc_html( (string) (int) round( (int) apply_filters( 'buddynext_upload_max_bytes', 4 * 1024 * 1024, 'avatar' ) / ( 1024 * 1024 ) ) )
						);
						?>
						</span>
					</div>
				</div>

				<div class="bn-ob-field">
					<label class="bn-ob-label" for="bn-ob-displayname">
						<?php esc_html_e( 'Display name', 'buddynext' ); ?>
					</label>
					<input class="bn-input"
						type="text"
						id="bn-ob-displayname"
						name="display_name"
						value="<?php echo esc_attr( $display_name ); ?>"
						placeholder="<?php esc_attr_e( 'Your full name', 'buddynext' ); ?>"
						data-wp-on--input="actions.setDisplayName" />
					<span class="bn-ob-field__msg"
						data-wp-bind--hidden="!state.displayNameError"
						data-wp-text="state.displayNameError"></span>
				</div>

				<div class="bn-ob-field">
					<label class="bn-ob-label" for="bn-ob-username">
						<?php esc_html_e( 'Username', 'buddynext' ); ?>
					</label>
					<div class="bn-ob-input-prefix"
						data-wp-class--is-checking="context.usernameChecking"
						data-wp-class--is-ok="context.usernameAvailable"
					>
						<span class="bn-ob-input-prefix__prefix" aria-hidden="true">@</span>
						<input class="bn-ob-username"
							type="text"
							id="bn-ob-username"
							name="user_login"
							value="<?php echo esc_attr( $current_slug ); ?>"
							placeholder="<?php esc_attr_e( 'username', 'buddynext' ); ?>"
							autocomplete="username"
							autocapitalize="off"
							spellcheck="false"
							aria-describedby="bn-ob-username-hint"
							data-wp-on--input="actions.checkUsername" />
						<span class="bn-ob-input-prefix__status"
							data-wp-class--tone-ok="context.usernameAvailable"
							data-wp-class--tone-bad="!context.usernameAvailable"
							data-wp-bind--hidden="!context.usernameStatusLabel"
							data-wp-text="context.usernameStatusLabel"></span>
					</div>
					<span class="bn-ob-field__hint" id="bn-ob-username-hint"><?php echo esc_html( \BuddyNext\Profile\Handle::hint() ); ?></span>
				</div>

				<?php if ( ! buddynext_service( 'profiles' )->field_is_off( 'bio' ) ) : ?>
				<div class="bn-ob-field">
					<label class="bn-ob-label" for="bn-ob-bio">
						<?php esc_html_e( 'Bio', 'buddynext' ); ?>
						<span class="bn-ob-label__hint"><?php esc_html_e( '(optional)', 'buddynext' ); ?></span>
					</label>
					<textarea class="bn-textarea"
						id="bn-ob-bio"
						name="bn_bio"
						rows="3"
						maxlength="<?php echo (int) \BuddyNext\Profile\FieldType::TEXT_CAPS['bio']; ?>"
						placeholder="<?php esc_attr_e( 'Tell the community a bit about yourself...', 'buddynext' ); ?>"
						data-wp-on--input="actions.setBio"><?php echo esc_textarea( $bio ); ?></textarea>
				</div>
				<?php endif; ?>
			</div>

			<div class="bn-ob-actions">
				<span class="bn-ob-actions__spacer" aria-hidden="true"></span>
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.skipStep">
					<?php esc_html_e( 'Skip for now', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="primary"
					data-size="lg"
					data-wp-bind--disabled="state.continueDisabledStep1"
					data-wp-on--click="actions.nextStep">
					<?php esc_html_e( 'Continue', 'buddynext' ); ?>
				</button>
			</div>

		</section>

		<?php if ( isset( $step_pos['interests'] ) ) : ?>
		<!-- ── Step <?php echo esc_html( (string) $step_pos['interests'] ); ?>: Interests ── -->
		<section class="bn-ob-step"
			id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['interests'] ); ?>"
			data-step="<?php echo esc_attr( (string) $step_pos['interests'] ); ?>"
			aria-labelledby="bn-ob-step-<?php echo esc_attr( (string) $step_pos['interests'] ); ?>-title"
			<?php echo esc_attr( $bn_ob_hidden( (int) $step_pos['interests'] ) ); ?>
			data-wp-bind--hidden="!state.isStep<?php echo esc_attr( (string) $step_pos['interests'] ); ?>"
		>

			<header class="bn-ob-step__head">
				<span class="bn-ob-step__icon" aria-hidden="true"><?php buddynext_icon( 'sparkles' ); ?></span>
				<h1 id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['interests'] ); ?>-title" class="bn-ob-step__title"><?php esc_html_e( 'What are you into?', 'buddynext' ); ?></h1>
				<p class="bn-ob-step__sub"><?php esc_html_e( 'Choose the topics you care about. You can change these on your profile any time.', 'buddynext' ); ?></p>
			</header>

			<div class="bn-ob-card">
				<div class="bn-ob-chips" role="group" aria-label="<?php esc_attr_e( 'Interest topics', 'buddynext' ); ?>">
					<?php foreach ( $bn_ob_categories as $bn_ob_cat ) : ?>
						<?php
						$bn_ob_cat_id     = (int) $bn_ob_cat['id'];
						$bn_ob_cat_picked = in_array( $bn_ob_cat_id, $bn_ob_interest_ids, true );
						?>
						<button class="bn-ob-chip<?php echo $bn_ob_cat_picked ? ' is-selected' : ''; ?>"
							type="button"
							data-cat-id="<?php echo esc_attr( (string) $bn_ob_cat_id ); ?>"
							aria-pressed="<?php echo $bn_ob_cat_picked ? 'true' : 'false'; ?>"
							data-wp-on--click="actions.toggleInterest">
							<span class="bn-ob-chip__label"><?php echo esc_html( (string) $bn_ob_cat['name'] ); ?></span>
						</button>
					<?php endforeach; ?>
				</div>
				<p class="bn-ob-chips__count"
					data-wp-bind--hidden="!state.interestsHintVisible">
					<?php esc_html_e( 'Pick a few to personalize your community.', 'buddynext' ); ?>
				</p>
			</div>

			<div class="bn-ob-actions">
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.prevStep">
					<?php esc_html_e( 'Back', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.skipStep">
					<?php esc_html_e( 'Skip for now', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="primary"
					data-size="lg"
					data-wp-bind--disabled="state.saving"
					data-wp-on--click="actions.continueInterests">
					<?php esc_html_e( 'Continue', 'buddynext' ); ?>
				</button>
			</div>

		</section>
		<?php endif; ?>

		<?php if ( isset( $step_pos['spaces'] ) ) : ?>
		<!-- ── Step <?php echo esc_html( (string) $step_pos['spaces'] ); ?>: Spaces ── -->
		<section class="bn-ob-step"
			id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['spaces'] ); ?>"
			data-step="<?php echo esc_attr( (string) $step_pos['spaces'] ); ?>"
			aria-labelledby="bn-ob-step-<?php echo esc_attr( (string) $step_pos['spaces'] ); ?>-title"
			<?php echo esc_attr( $bn_ob_hidden( (int) $step_pos['spaces'] ) ); ?>
			data-wp-bind--hidden="!state.isStep<?php echo esc_attr( (string) $step_pos['spaces'] ); ?>"
		>

			<header class="bn-ob-step__head">
				<span class="bn-ob-step__icon" aria-hidden="true"><?php buddynext_icon( 'building' ); ?></span>
				<h1 id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['spaces'] ); ?>-title" class="bn-ob-step__title"><?php esc_html_e( 'Join some spaces', 'buddynext' ); ?></h1>
				<p class="bn-ob-step__sub"><?php esc_html_e( 'Spaces are topic-focused communities. Join the ones that interest you.', 'buddynext' ); ?></p>
			</header>

			<div class="bn-ob-card">
				<?php if ( $recommended_spaces ) : ?>
					<ul class="bn-ob-spaces" role="list">
						<?php foreach ( $recommended_spaces as $space ) : ?>
							<?php
							$space_id  = (int) $space['id'];
							$is_joined = in_array( $space_id, $joined_space_ids, true );
							?>
							<li class="bn-ob-space">
								<span class="bn-avatar bn-ob-space-avatar"
									data-size="md"
									aria-hidden="true">
									<?php if ( ! empty( $space['avatar_url'] ) ) : ?>
										<img src="<?php echo esc_url( (string) $space['avatar_url'] ); ?>"
											alt="<?php echo esc_attr( (string) $space['name'] ); ?>" loading="lazy" />
									<?php else : ?>
										<?php buddynext_icon( 'home' ); ?>
									<?php endif; ?>
								</span>
								<div class="bn-ob-space__info">
									<p class="bn-ob-space__name" id="bn-ob-space-name-<?php echo esc_attr( (string) $space_id ); ?>"><?php echo esc_html( (string) $space['name'] ); ?></p>
									<p class="bn-ob-space__meta">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: formatted member count. */
												_n( '%s member', '%s members', (int) $space['member_count'], 'buddynext' ),
												number_format_i18n( (int) $space['member_count'] )
											)
										);
										?>
									</p>
								</div>
								<button class="bn-btn bn-ob-space__cta"
									type="button"
									data-variant="<?php echo $is_joined ? 'secondary' : 'primary'; ?>"
									data-size="sm"
									data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
									<?php // Named "Join <space>": the button's own text, then the space name. ?>
									id="bn-ob-space-cta-<?php echo esc_attr( (string) $space_id ); ?>"
									aria-labelledby="bn-ob-space-cta-<?php echo esc_attr( (string) $space_id ); ?> bn-ob-space-name-<?php echo esc_attr( (string) $space_id ); ?>"
									aria-pressed="<?php echo $is_joined ? 'true' : 'false'; ?>"
									data-wp-on--click="actions.joinSuggestedSpace">
									<?php echo $is_joined ? esc_html__( 'Joined', 'buddynext' ) : esc_html__( 'Join', 'buddynext' ); ?>
								</button>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="bn-ob-empty">
						<?php esc_html_e( 'No spaces available yet. You can explore spaces after setup.', 'buddynext' ); ?>
					</p>
				<?php endif; ?>
			</div>

			<div class="bn-ob-actions">
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.prevStep">
					<?php esc_html_e( 'Back', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.skipStep">
					<?php esc_html_e( 'Skip for now', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="primary"
					data-size="lg"
					data-wp-on--click="actions.nextStep">
					<?php esc_html_e( 'Continue', 'buddynext' ); ?>
				</button>
			</div>

		</section>
		<?php endif; ?>

		<?php if ( isset( $step_pos['people'] ) ) : ?>
		<!-- ── Step <?php echo esc_html( (string) $step_pos['people'] ); ?>: Follow People ── -->
		<section class="bn-ob-step"
			id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['people'] ); ?>"
			data-step="<?php echo esc_attr( (string) $step_pos['people'] ); ?>"
			aria-labelledby="bn-ob-step-<?php echo esc_attr( (string) $step_pos['people'] ); ?>-title"
			<?php echo esc_attr( $bn_ob_hidden( (int) $step_pos['people'] ) ); ?>
			data-wp-bind--hidden="!state.isStep<?php echo esc_attr( (string) $step_pos['people'] ); ?>"
		>

			<header class="bn-ob-step__head">
				<span class="bn-ob-step__icon" aria-hidden="true"><?php buddynext_icon( 'users' ); ?></span>
				<h1 id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['people'] ); ?>-title" class="bn-ob-step__title"><?php esc_html_e( 'Follow some members', 'buddynext' ); ?></h1>
				<p class="bn-ob-step__sub"><?php esc_html_e( 'Start building your feed by following members in your areas of interest.', 'buddynext' ); ?></p>
			</header>

			<div class="bn-ob-card">
				<?php if ( $suggested_users ) : ?>
					<ul class="bn-ob-people" role="list">
						<?php foreach ( $suggested_users as $sug_user ) : ?>
							<?php
							$sug_id           = (int) $sug_user['id'];
							$sug_name         = (string) $sug_user['display_name'];
							$sug_handle       = (string) $sug_user['handle'];
							$sug_headline     = ! empty( $sug_user['headline'] ) ? (string) $sug_user['headline'] : '';
							$sug_followers    = (int) $sug_user['follower_count'];
							$sug_avatar_url   = get_avatar_url( $sug_id, array( 'size' => 72 ) );
							$sug_initials     = AvatarService::initials_for( $sug_name );
							$is_following_sug = in_array( $sug_id, $already_following, true );
							?>
							<li class="bn-ob-person">
								<span class="bn-avatar" data-size="md">
									<?php if ( $sug_avatar_url ) : ?>
										<img src="<?php echo esc_attr( $sug_avatar_url ); ?>"
											alt="<?php echo esc_attr( $sug_name ); ?>" />
									<?php else : ?>
										<?php echo esc_html( $sug_initials ); ?>
									<?php endif; ?>
								</span>
								<div class="bn-ob-person__info">
									<p class="bn-ob-person__name" id="bn-ob-person-name-<?php echo esc_attr( (string) $sug_id ); ?>"><?php echo esc_html( $sug_name ); ?></p>
									<p class="bn-ob-person__meta">
										<?php if ( $sug_headline ) : ?>
											<?php echo esc_html( $sug_headline ); ?>
										<?php else : ?>
											<bdi dir="ltr">@<?php echo esc_html( $sug_handle ); ?></bdi>
											·
											<?php
											echo esc_html(
												sprintf(
													/* translators: %d: follower count */
													_n( '%d follower', '%d followers', $sug_followers, 'buddynext' ),
													$sug_followers
												)
											);
											?>
										<?php endif; ?>
									</p>
								</div>
								<button class="bn-btn bn-ob-person__cta <?php echo $is_following_sug ? 'is-following' : ''; ?>"
									type="button"
									data-variant="<?php echo $is_following_sug ? 'secondary' : 'primary'; ?>"
									data-size="sm"
									data-user-id="<?php echo esc_attr( (string) $sug_id ); ?>"
									<?php // Named "Follow <member>": the button's own text, then the member's name. ?>
									id="bn-ob-person-cta-<?php echo esc_attr( (string) $sug_id ); ?>"
									aria-labelledby="bn-ob-person-cta-<?php echo esc_attr( (string) $sug_id ); ?> bn-ob-person-name-<?php echo esc_attr( (string) $sug_id ); ?>"
									aria-pressed="<?php echo $is_following_sug ? 'true' : 'false'; ?>"
									data-wp-on--click="actions.followSuggestedUser">
									<?php echo $is_following_sug ? esc_html__( 'Following', 'buddynext' ) : esc_html__( 'Follow', 'buddynext' ); ?>
								</button>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="bn-ob-empty">
						<?php esc_html_e( 'No suggestions yet. Discover members in the member directory after setup.', 'buddynext' ); ?>
					</p>
				<?php endif; ?>
			</div>

			<div class="bn-ob-actions">
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.prevStep">
					<?php esc_html_e( 'Back', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.skipStep">
					<?php esc_html_e( 'Skip for now', 'buddynext' ); ?>
				</button>
				<button class="bn-btn"
					type="button"
					data-variant="primary"
					data-size="lg"
					data-wp-on--click="actions.nextStep">
					<?php esc_html_e( 'Continue', 'buddynext' ); ?>
				</button>
			</div>

		</section>
		<?php endif; ?>

		<!-- ── Step <?php echo esc_html( (string) $step_pos['notifications'] ); ?>: Notifications ── -->
		<section class="bn-ob-step"
			id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['notifications'] ); ?>"
			data-step="<?php echo esc_attr( (string) $step_pos['notifications'] ); ?>"
			aria-labelledby="bn-ob-step-<?php echo esc_attr( (string) $step_pos['notifications'] ); ?>-title"
			<?php echo esc_attr( $bn_ob_hidden( (int) $step_pos['notifications'] ) ); ?>
			data-wp-bind--hidden="!state.isStep<?php echo esc_attr( (string) $step_pos['notifications'] ); ?>"
		>

			<header class="bn-ob-step__head">
				<span class="bn-ob-step__icon" aria-hidden="true"><?php buddynext_icon( 'bell' ); ?></span>
				<h1 id="bn-ob-step-<?php echo esc_attr( (string) $step_pos['notifications'] ); ?>-title" class="bn-ob-step__title"><?php esc_html_e( 'How should we ping you?', 'buddynext' ); ?></h1>
				<p class="bn-ob-step__sub"><?php esc_html_e( 'Pick the channels you want to hear from. You can fine-tune which events on each channel from your settings.', 'buddynext' ); ?></p>
			</header>

			<div class="bn-ob-channels" role="group" aria-label="<?php esc_attr_e( 'Notification channels', 'buddynext' ); ?>">
				<label class="bn-ob-channel">
					<span class="bn-ob-channel__icon" aria-hidden="true"><?php buddynext_icon( 'mail' ); ?></span>
					<span class="bn-ob-channel__body">
						<span class="bn-ob-channel__name"><?php esc_html_e( 'Email', 'buddynext' ); ?></span>
						<span class="bn-ob-channel__hint"><?php \BuddyNext\Notifications\EmailSender::digests_enabled() ? esc_html_e( 'Emails when someone mentions you, comments or replies, plus a digest of what you missed.', 'buddynext' ) : esc_html_e( 'Emails when someone mentions you, comments or replies.', 'buddynext' ); ?></span>
					</span>
					<input type="checkbox"
						class="bn-ob-channel__toggle"
						data-channel="email"
						data-wp-bind--checked="context.channelEmail"
						data-wp-on--change="actions.toggleChannel" />
				</label>

				<label class="bn-ob-channel">
					<span class="bn-ob-channel__icon" aria-hidden="true"><?php buddynext_icon( 'bell' ); ?></span>
					<span class="bn-ob-channel__body">
						<span class="bn-ob-channel__name"><?php esc_html_e( 'In-app', 'buddynext' ); ?></span>
						<span class="bn-ob-channel__hint"><?php esc_html_e( 'Bell badge and notification panel inside this community.', 'buddynext' ); ?></span>
					</span>
					<input type="checkbox"
						class="bn-ob-channel__toggle"
						data-channel="in_app"
						data-wp-bind--checked="context.channelInApp"
						data-wp-on--change="actions.toggleChannel" />
				</label>

				<label class="bn-ob-channel"
					data-wp-bind--hidden="!context.pushAvailable">
					<span class="bn-ob-channel__icon" aria-hidden="true"><?php buddynext_icon( 'zap' ); ?></span>
					<span class="bn-ob-channel__body">
						<span class="bn-ob-channel__name"><?php esc_html_e( 'Push', 'buddynext' ); ?></span>
						<span class="bn-ob-channel__hint"><?php esc_html_e( 'Real-time alerts on your browser or device.', 'buddynext' ); ?></span>
					</span>
					<input type="checkbox"
						class="bn-ob-channel__toggle"
						data-channel="push"
						data-wp-bind--checked="context.channelPush"
						data-wp-on--change="actions.toggleChannel" />
				</label>

				<label class="bn-ob-channel">
					<span class="bn-ob-channel__icon" aria-hidden="true"><?php buddynext_icon( 'volume-2' ); ?></span>
					<span class="bn-ob-channel__body">
						<span class="bn-ob-channel__name"><?php esc_html_e( 'Sound', 'buddynext' ); ?></span>
						<span class="bn-ob-channel__hint"><?php esc_html_e( 'Play a short sound when a new notification arrives.', 'buddynext' ); ?></span>
					</span>
					<input type="checkbox"
						class="bn-ob-channel__toggle"
						data-channel="sound"
						data-wp-bind--checked="context.channelSound"
						data-wp-on--change="actions.toggleChannel" />
				</label>
			</div>

			<div class="bn-ob-actions">
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.prevStep">
					<?php esc_html_e( 'Back', 'buddynext' ); ?>
				</button>
				<?php // Skipping keeps the channels the member already had (the defaults). ?>
				<button class="bn-btn"
					type="button"
					data-variant="ghost"
					data-size="lg"
					data-wp-on--click="actions.skipStep">
					<?php esc_html_e( 'Skip for now', 'buddynext' ); ?>
				</button>
				<?php if ( ( $step_pos['notifications'] ?? 0 ) === $total_steps ) : ?>
					<button class="bn-btn"
						type="button"
						data-variant="primary"
						data-size="lg"
						data-wp-bind--disabled="state.saving"
						data-wp-on--click="actions.finish">
						<span data-wp-bind--hidden="state.saving"><?php esc_html_e( 'Finish', 'buddynext' ); ?></span>
						<span data-wp-bind--hidden="!state.saving" hidden><?php esc_html_e( 'Saving…', 'buddynext' ); ?></span>
					</button>
				<?php else : ?>
					<?php // An addon appended a step after this one, so this is no longer the finish line. ?>
					<button class="bn-btn"
						type="button"
						data-variant="primary"
						data-size="lg"
						data-wp-on--click="actions.nextStep">
						<?php esc_html_e( 'Continue', 'buddynext' ); ?>
					</button>
				<?php endif; ?>
			</div>

		</section>

		<?php
		/**
		 * Render sections for steps appended via the buddynext_onboarding_steps
		 * filter. Each addon renders its own <section class="bn-ob-step"> bound
		 * to its position (see $step_pos) with the same hidden/active bindings
		 * the core sections use.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int,array{key:string,label:string,icon:string}> $steps      Steps keyed 1..N.
		 * @param array<string,int>                                     $step_pos   Step key => 1-based position.
		 * @param int                                                   $ob_user_id Member being onboarded.
		 * @param int                                                   $saved_step The step shown first (1-based): every other step ships `hidden`.
		 */
		do_action( 'buddynext_onboarding_render_extra_steps', $steps, $step_pos, $ob_user_id, $saved_step );
		?>

		<div class="bn-ob-error" role="alert" aria-live="polite" hidden
			data-wp-bind--hidden="!state.error"
			data-wp-text="state.error"></div>
		<noscript>
			<p class="bn-ob-noscript"><?php esc_html_e( 'JavaScript is needed to move between the steps. Turn it on in your browser to finish setting up, or skip setup for now.', 'buddynext' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-ob-noscript">
				<input type="hidden" name="action" value="bn_onboarding_skip">
				<?php wp_nonce_field( 'bn_onboarding_skip' ); ?>
				<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Skip setup', 'buddynext' ); ?></button>
			</form>
		</noscript>

		</div><!-- /.bn-ob-form-body -->

		</div><!-- /.bn-ob-form -->

		<aside class="bn-ob-canvas" aria-label="<?php esc_attr_e( 'Live profile preview', 'buddynext' ); ?>">
			<div class="bn-ob-canvas__inner">
				<div class="bn-ob-canvas__eyebrow">
					<?php esc_html_e( 'Preview', 'buddynext' ); ?>
				</div>

				<div class="bn-ob-preview-card">
					<div class="bn-ob-preview-card__head">
						<div class="bn-ob-preview-card__avatar" aria-hidden="true">
							<img class="bn-ob-preview-card__avatar-img"
								data-wp-bind--src="state.previewAvatar"
								data-wp-bind--hidden="!state.previewAvatar"
								<?php echo '' !== $custom_avatar ? 'src="' . esc_url( $custom_avatar ) . '"' : 'hidden'; ?>
								alt="" />
							<span data-wp-bind--hidden="state.previewAvatar" data-wp-text="state.previewInitial"><?php echo esc_html( \BuddyNext\Profile\AvatarService::initials_for( (string) $display_name ) ); ?></span>
						</div>
						<div class="bn-ob-preview-card__id">
							<div class="bn-ob-preview-card__name" data-wp-text="state.previewName">
								<?php echo esc_html( '' !== (string) $display_name ? $display_name : __( 'Your name', 'buddynext' ) ); ?>
							</div>
							<div class="bn-ob-preview-card__handle" data-wp-text="state.previewHandle">
								<?php echo esc_html( '@' . $current_slug ); ?>
							</div>
						</div>
					</div>
					<?php if ( ! buddynext_service( 'profiles' )->field_is_off( 'bio' ) ) : ?>
						<p class="bn-ob-preview-card__bio" data-wp-text="state.previewBio">
							<?php echo esc_html( '' !== (string) $bio ? $bio : __( "Add a short bio so people know what you're into.", 'buddynext' ) ); ?>
						</p>
					<?php endif; ?>
				</div>

				<p class="bn-ob-canvas__caption">
					<?php esc_html_e( 'This is how other members will see you. Update anything from your profile later.', 'buddynext' ); ?>
				</p>
			</div>
		</aside>

	</div>

</div>
