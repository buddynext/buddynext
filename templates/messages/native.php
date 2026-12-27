<?php
/**
 * Native messaging two-pane (BuddyNext-owned, consumes WPMediaVerse via mvs/v1).
 *
 * Renders the conversation rail + the active thread (or empty state) using the
 * dm-* partials and BuddyNext's own `buddynext/messages` Interactivity store.
 * No WPMediaVerse screens are embedded — data only.
 *
 * @package BuddyNext
 *
 * @var int    $active_conv_id Optional. Conversation to open. Default 0.
 * @var string $active_tab     Optional. Rail tab (all|unread|requests). Default 'all'.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Messages\MessagesData;
use BuddyNext\Core\PageRouter;

$active_conv_id = isset( $active_conv_id ) ? (int) $active_conv_id : 0;
$active_tab     = isset( $active_tab ) ? (string) $active_tab : 'all';

/*
 * Messaging unavailable — the route now ARRIVES here instead of redirecting to
 * the activity hub, so this notice is what the visitor sees (PageRouter).
 *
 * There are two ways messaging can be off and they are not the same thing:
 *
 *   - WPMediaVerse is absent                 -> the owner must install it
 *   - WPMediaVerse's Messages switch is off  -> the owner turned it off there
 *
 * WPMediaVerse owns the one switch (card 10344001598), so the admin copy names
 * the actual cause and links to it; "install WPMediaVerse" is wrong advice to an
 * owner who switched Messages off. Members get a plain statement, not an outage
 * ("check back later") - which of the two it is, is not their problem.
 */
$bn_dm_switched_off = MessagesData::switched_off();

if ( ! MessagesData::entry_enabled() ) :
	?>
	<div class="bn-messages-content" data-bn-main-edge="true">
		<div class="bn-card bn-dm-dep-notice" role="status">
			<div class="bn-dm-dep-notice__head">
				<span class="bn-dm-dep-notice__icon" aria-hidden="true"><?php buddynext_icon( 'message-circle' ); ?></span>
				<?php if ( $bn_dm_switched_off ) : ?>
					<span class="bn-badge" data-tone="neutral"><?php esc_html_e( 'Off', 'buddynext' ); ?></span>
				<?php endif; ?>
			</div>
			<?php if ( current_user_can( 'manage_options' ) && $bn_dm_switched_off ) : ?>
				<h2 class="bn-dm-dep-notice__title"><?php esc_html_e( 'Messages are turned off', 'buddynext' ); ?></h2>
				<p class="bn-dm-dep-notice__body">
					<?php esc_html_e( 'Messages are switched off in MediaVerse. Existing conversations are kept and come back when you turn it on. (This notice is only shown to administrators.)', 'buddynext' ); ?>
				</p>
				<p class="bn-dm-dep-notice__body"><a class="bn-btn" data-variant="primary" href="<?php echo esc_url( MessagesData::settings_url() ); ?>"><?php esc_html_e( 'Open MediaVerse Messages settings', 'buddynext' ); ?></a></p>
			<?php elseif ( current_user_can( 'manage_options' ) ) : ?>
				<h2 class="bn-dm-dep-notice__title"><?php esc_html_e( 'Direct messaging requires MediaVerse', 'buddynext' ); ?></h2>
				<p class="bn-dm-dep-notice__body">
					<?php esc_html_e( 'Install and activate the MediaVerse plugin to enable direct messaging in BuddyNext. (This notice is only shown to administrators.)', 'buddynext' ); ?>
				</p>
				<p class="bn-dm-dep-notice__body"><a class="bn-btn" data-variant="primary" href="<?php echo esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'integrations' ) ); ?>"><?php esc_html_e( 'Install MediaVerse', 'buddynext' ); ?></a></p>
			<?php else : ?>
				<?php if ( $bn_dm_switched_off ) : ?>
					<h2 class="bn-dm-dep-notice__title"><?php esc_html_e( 'Messages are turned off', 'buddynext' ); ?></h2>
					<p class="bn-dm-dep-notice__body"><?php esc_html_e( 'Messages are turned off on this community.', 'buddynext' ); ?></p>
				<?php else : ?>
					<?php // The provider is missing, not switched off by the owner. ?>
					<h2 class="bn-dm-dep-notice__title"><?php esc_html_e( 'This community does not have messages', 'buddynext' ); ?></h2>
				<?php endif; ?>
				<p class="bn-dm-dep-notice__body"><a class="bn-btn" data-variant="primary" href="<?php echo esc_url( PageRouter::activity_url() ); ?>"><?php esc_html_e( 'Go to the activity feed', 'buddynext' ); ?></a></p>
			<?php endif; ?>
		</div>
	</div>
	<?php
	return;
endif;

$viewer = get_current_user_id();

// /messages/?conversation={id} — open an existing conversation. The rail items
// and tab links carry the open conversation as query state on the two-pane page
// (the canonical /messages/{id}/ path route passes it as $active_conv_id instead).
if ( $active_conv_id <= 0 ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$active_conv_id = absint( $_GET['conversation'] ?? 0 );
}

// /messages/?to={user_id} — open (or start) a direct conversation with a member.
// `to` (directory/connections), `recipient` (members REST), and `with` (profile
// hero) are all in use across the site; accept every alias so every "Message"
// entry point lands correctly.
$helpers = MessagesData::helpers( $viewer );
// Inbox cap grows via the ?convs= param so a member with more than 50 conversations
// can page the rail (the "Load more" link below bumps it). phpcs:ignore below —
// read-only display param, no state change.
$bn_convs_cap = isset( $_GET['convs'] ) ? absint( wp_unslash( $_GET['convs'] ) ) : 50; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$convs        = MessagesData::conversations( $viewer, $active_tab, $bn_convs_cap );

// Resolve ?to AFTER the rail is loaded so an existing thread can be reused
// without a lookup that creates one.
$bn_blocked_recipient        = 0;
$bn_viewer_blocked_recipient = false;
$bn_block_reason             = '';
$bn_pending_recipient        = 0;
if ( $active_conv_id <= 0 ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$bn_to = absint( $_GET['to'] ?? ( $_GET['recipient'] ?? ( $_GET['with'] ?? 0 ) ) );
	if ( $bn_to > 0 ) {
		$bn_can = MessagesData::can_message_result( $viewer, $bn_to );
		if ( ! $bn_can['allowed'] ) {
			// Messaging this member is not allowed (DM access level, block, or
			// self) — surface a reason-aware notice instead of a blank thread pane.
			$bn_blocked_recipient = $bn_to;
			$bn_block_reason      = (string) $bn_can['reason'];
			// The viewer's own block: offer Unblock here too, as the open thread does,
			// so the profile Message link is not a dead end for the member who blocked.
			$bn_viewer_blocked_recipient = 'blocked' === $bn_block_reason && buddynext_service( 'blocks' )->has_blocked( $viewer, $bn_to );
		} else {
			// Reuse an existing thread with this member if the loaded rail has one
			// (no new row). Otherwise stay in a compose-pending state: the FIRST
			// send creates the thread, so merely opening a composer — a "Message"
			// button or the New-message picker — never leaves an empty ghost
			// thread in the recipient's inbox (find_or_create reuses the pair).
			foreach ( array_merge( $convs['pinned'], $convs['recent'] ) as $bn_row ) {
				if ( empty( $bn_row['is_group'] ) && (int) $bn_row['other_user_id'] === $bn_to ) {
					$active_conv_id = (int) $bn_row['id'];
					break;
				}
			}
			if ( $active_conv_id <= 0 ) {
				$bn_pending_recipient = $bn_to;
			}
		}
	}
}

// Whether THIS request explicitly asked for a conversation (?conversation / ?to).
// The mobile single-pane view keys off this: only an explicit open switches the
// pane to the thread (is-thread-open). An auto-opened default must NOT, or the
// back button — which navigates to /messages/ with no conversation — would land
// on the auto-reopened newest thread and trap the member away from the rail.
// A compose-pending recipient is an explicit open too — the member asked to
// message someone, so on mobile the composer pane must take over the rail. So is
// a refused recipient: its reason notice lives in the thread pane, and showing
// the rail instead would drop the member's tap with no explanation.
$bn_explicit_conv = ( $active_conv_id > 0 || $bn_pending_recipient > 0 || $bn_blocked_recipient > 0 );

// When the inbox is opened with no explicit conversation (and the member is not
// trying to reach a blocked/unreachable recipient), auto-open the most recent
// conversation instead of showing the empty "Your messages" placeholder. The
// rail is already ordered by last activity, so the first pinned (or, failing
// that, the first recent) row is the newest thread. With zero conversations
// both lists are empty, $active_conv_id stays 0, and the empty state still shows.
// On DESKTOP this fills the right pane; on MOBILE the rail still shows first
// (is-thread-open is withheld below because this open was not explicit).
if ( $active_conv_id <= 0 && 0 === $bn_blocked_recipient && 0 === $bn_pending_recipient ) {
	$bn_default_conv = (int) ( $convs['pinned'][0]['id'] ?? ( $convs['recent'][0]['id'] ?? 0 ) );
	if ( $bn_default_conv > 0 ) {
		$active_conv_id = $bn_default_conv;
	}
}

$thread       = $active_conv_id > 0 ? MessagesData::thread( $active_conv_id, $viewer ) : null;
$messages_url = PageRouter::messages_url();

// Compose-pending recipient identity (allowed, but no thread yet). Feeds the
// composer pane's header and the JS create-on-first-send. Built with the same
// avatar/tone helpers thread() uses so the pane matches a real thread.
$bn_pending = null;
if ( $bn_pending_recipient > 0 && ! $thread ) {
	$bn_pending_user = get_userdata( $bn_pending_recipient );
	if ( $bn_pending_user ) {
		$bn_pending = array(
			'id'           => $bn_pending_recipient,
			'display_name' => (string) $bn_pending_user->display_name,
			'avatar_html'  => get_avatar( $bn_pending_recipient, 40, '', (string) $bn_pending_user->display_name, array( 'force_display' => true ) ),
			'tone'         => $helpers['tone_fn']( $bn_pending_recipient ),
			'initials'     => $helpers['initials_fn']( $bn_pending_user->display_name ),
			'is_online'    => (bool) $helpers['online_fn']( $bn_pending_recipient ),
			'profile_url'  => PageRouter::profile_url( $bn_pending_recipient ),
		);
	} else {
		$bn_pending_recipient = 0; // Recipient vanished — fall back to the empty state.
	}
}

$bn_ctx = wp_json_encode(
	array(
		'mvsRest'             => esc_url_raw( rest_url( 'mvs/v1' ) ),
		'mvsProRest'          => esc_url_raw( rest_url( 'mvs-pro/v1' ) ),
		'groupsEnabled'       => MessagesData::groups_enabled(),
		'reactionsEnabled'    => buddynext_feature_enabled( 'reactions' ),
		'canCreateGroup'      => MessagesData::can_create_group( $viewer ),
		'bnRest'              => esc_url_raw( rest_url( 'buddynext/v1' ) ),
		'nonce'               => wp_create_nonce( 'wp_rest' ),
		'userId'              => $viewer,
		'composeOpen'         => false,
		'composeMode'         => 'dm',
		'groupName'           => '',
		'groupMembers'        => array(),
		'groupBusy'           => false,
		'activeConvId'        => $thread ? (int) $thread['conversation_id'] : 0,
		// Compose-pending: no thread yet; the first send creates it for this user.
		'pendingRecipientId'  => $bn_pending ? (int) $bn_pending['id'] : 0,
		'isMuted'             => $thread ? ! empty( $thread['is_muted'] ) : false,
		'isPinned'            => $thread ? ! empty( $thread['is_pinned'] ) : false,
		'viewerBlocked'       => $thread ? ! empty( $thread['viewer_blocked'] ) : false,
		'threadBlocked'       => $thread ? ! empty( $thread['is_blocked'] ) : false,
		'searchOpen'          => false,
		'activeIsGroup'       => $thread ? ! empty( $thread['is_group'] ) : false,
		'activeIsAdmin'       => $thread ? ! empty( $thread['is_admin'] ) : false,
		'activeGroupName'     => $thread ? \BuddyNext\Profile\FieldType::plain_text( (string) $thread['display_name'] ) : '',
		'activeMembers'       => ( $thread && ! empty( $thread['is_group'] ) ) ? \BuddyNext\Core\PlainNames::decode( $thread['participants'] ) : array(),
		'memberCount'         => $thread ? (int) ( $thread['member_count'] ?? 0 ) : 0,
		'groupPanelOpen'      => false,
		'groupAddOpen'        => false,
		// Conversation info panel (1:1) — recipient identity + safety actions.
		'infoPanelOpen'       => false,
		'recipientId'         => ( $thread && empty( $thread['is_group'] ) ) ? (int) $thread['other_user_id'] : ( $bn_pending ? (int) $bn_pending['id'] : ( $bn_viewer_blocked_recipient ? $bn_blocked_recipient : 0 ) ),
		'recipientName'       => \BuddyNext\Profile\FieldType::plain_text( $thread ? (string) $thread['display_name'] : ( $bn_pending ? (string) $bn_pending['display_name'] : ( $bn_viewer_blocked_recipient ? (string) get_the_author_meta( 'display_name', $bn_blocked_recipient ) : '' ) ) ),
		'recipientUrl'        => ( $thread && ! empty( $thread['other_user_id'] ) ) ? esc_url_raw( PageRouter::profile_url( (int) $thread['other_user_id'] ) ) : ( $bn_pending ? esc_url_raw( (string) $bn_pending['profile_url'] ) : '' ),
		'infoBusy'            => false,
		'replyToId'           => 0,
		'replyToText'         => '',
		'confirmOpen'         => false,
		'attachmentVisible'   => false,
		'attachmentUploading' => false,
		'attachmentPercent'   => 0,
		'attachmentDuration'  => 0,
		'mediaPickerOpen'     => false,
		'attachmentId'        => 0,
		'attachmentName'      => '',
		'attachmentPreview'   => '',
		'messagesUrl'         => $messages_url,
		'i18n'                => array(
			'composeHint'       => __( 'Type a name to find someone to message.', 'buddynext' ),
			'composeNone'       => __( 'No members found.', 'buddynext' ),
			'mediaEmpty'        => __( 'No photos yet: upload one to share.', 'buddynext' ),
			'composeNewMessage' => __( 'New message', 'buddynext' ),
			'composeNewGroup'   => __( 'New group', 'buddynext' ),
			'groupCreateFailed' => __( 'Could not create the group. Try again.', 'buddynext' ),
			'groupActionFailed' => __( 'Something went wrong. Try again.', 'buddynext' ),
			'groupLeaveConfirm' => __( 'Leave this group?', 'buddynext' ),
			'groupLeaveBody'    => __( 'You will stop receiving messages from this conversation.', 'buddynext' ),
			'groupLeaveOk'      => __( 'Leave', 'buddynext' ),
			'groupLeft'         => __( 'You left the group.', 'buddynext' ),
			'roleAdmin'         => __( 'Admin', 'buddynext' ),
			'roleMember'        => __( 'Member', 'buddynext' ),
			'makeAdmin'         => __( 'Make admin', 'buddynext' ),
			'makeMember'        => __( 'Make member', 'buddynext' ),
		),
	)
);
?>
<div
	class="bn-messages-content bn-split bn-dm<?php echo ( ( $thread || $bn_pending || $bn_blocked_recipient > 0 ) && $bn_explicit_conv ) ? ' is-thread-open' : ''; ?>"
	data-bn-main-edge="true"
	data-wp-interactive="buddynext/messages"
	data-wp-context='<?php echo esc_attr( (string) $bn_ctx ); ?>'
	data-wp-init="callbacks.fitViewport"
>
	<?php
	buddynext_get_template(
		'parts/dm-rail.php',
		array_merge(
			$helpers,
			array(
				'pinned_conversations' => $convs['pinned'],
				'recent_conversations' => $convs['recent'],
				'active_conv_id'       => $active_conv_id,
				// Distinguishes a real open from the auto-opened default, so the rail's
				// filter-tab links do not pin a conversation nobody asked for.
				'active_conv_explicit' => $bn_explicit_conv,
				'active_tab'           => $active_tab,
				'unread_count'         => $convs['unread'],
				'request_count'        => $convs['requests'],
				'current_user_id'      => $viewer,
				'compose_url'          => $messages_url,
				'convs_has_more'       => ! empty( $convs['has_more'] ),
				'convs_next_cap'       => (int) ( $convs['limit'] ?? 50 ) + 50,
			)
		)
	);
	?>

	<section class="bn-split__main bn-dm-thread">
		<?php if ( $thread ) : ?>
			<div class="bn-dm-thread__inner" data-wp-init="callbacks.initThread">
				<?php
				$bn_initials = $helpers['initials_fn']( $thread['display_name'] );
				$bn_tone     = $helpers['tone_fn']( $thread['other_user_id'] );

				buddynext_get_template(
					'parts/dm-thread-header.php',
					array(
						'display_name'  => $thread['display_name'],
						'other_user_id' => $thread['other_user_id'],
						'is_online'     => $thread['is_online'],
						'tone'          => $bn_tone,
						'initials'      => $bn_initials,
						'avatar_html'   => $thread['avatar_html'],
						'profile_url'   => $thread['other_user_id'] ? PageRouter::profile_url( $thread['other_user_id'] ) : '',
						'back_url'      => $messages_url,
						'is_group'      => ! empty( $thread['is_group'] ),
						'member_count'  => (int) ( $thread['member_count'] ?? 0 ),
					)
				);

				buddynext_get_template(
					'parts/dm-thread-messages.php',
					array(
						'messages'           => $thread['messages'],
						'current_user_id'    => $viewer,
						'thread_tone'        => $bn_tone,
						'thread_initials'    => $bn_initials,
						'thread_avatar_html' => $thread['avatar_html'],
						'is_group'           => ! empty( $thread['is_group'] ),
						'aria_label'         => __( 'Conversation messages', 'buddynext' ),
					)
				);

				if ( ! empty( $thread['is_blocked'] ) ) {
					// Blocked either way: the thread is read-only for both members.
					// The member who blocked can undo it here; the other is not told
					// they were blocked (same neutral wording Facebook uses).
					?>
					<div class="bn-dm-request" role="status">
						<p class="bn-dm-request__text">
							<?php
							echo esc_html(
								! empty( $thread['viewer_blocked'] )
									? sprintf(
										/* translators: %s: member display name. */
										__( 'You blocked %s. Unblock them to message each other again.', 'buddynext' ),
										$thread['display_name']
									)
									: __( 'You can’t reply to this conversation.', 'buddynext' )
							);
							?>
						</p>
						<?php if ( ! empty( $thread['viewer_blocked'] ) ) : ?>
							<div class="bn-dm-request__actions">
								<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-bind--disabled="context.infoBusy" data-wp-on--click="actions.unblockRecipient">
									<?php esc_html_e( 'Unblock', 'buddynext' ); ?>
								</button>
							</div>
						<?php endif; ?>
					</div>
					<?php
				} elseif ( ! empty( $thread['is_request'] ) ) {
					// Pending request: accept before replying.
					buddynext_get_template(
						'parts/dm-request-banner.php',
						array( 'display_name' => $thread['display_name'] )
					);
				} else {
					buddynext_get_template(
						'parts/dm-composer.php',
						array( 'conversation_id' => (int) $thread['conversation_id'] )
					);
				}
				?>
			</div>
		<?php elseif ( $bn_pending ) : ?>
			<?php
			// Compose-pending: the member asked to message someone we have no
			// thread with yet. Render the same header + composer a real thread
			// shows, but NO conversation is created here — the first send creates
			// it (store.js sendMessage, via pendingRecipientId). No initThread: there
			// is no conversation to poll/mark-read yet.
			?>
			<div class="bn-dm-thread__inner">
				<?php
				buddynext_get_template(
					'parts/dm-thread-header.php',
					array(
						'display_name'  => $bn_pending['display_name'],
						'other_user_id' => $bn_pending['id'],
						'is_online'     => $bn_pending['is_online'],
						'tone'          => $bn_pending['tone'],
						'initials'      => $bn_pending['initials'],
						'avatar_html'   => $bn_pending['avatar_html'],
						'profile_url'   => $bn_pending['profile_url'],
						'back_url'      => $messages_url,
						'is_group'      => false,
						'member_count'  => 0,
					)
				);

				buddynext_get_template(
					'parts/dm-thread-messages.php',
					array(
						'messages'           => array(),
						'current_user_id'    => $viewer,
						'thread_tone'        => $bn_pending['tone'],
						'thread_initials'    => $bn_pending['initials'],
						'thread_avatar_html' => $bn_pending['avatar_html'],
						'aria_label'         => __( 'Conversation messages', 'buddynext' ),
					)
				);

				// conversation_id 0 → the composer's send creates the thread first.
				buddynext_get_template(
					'parts/dm-composer.php',
					array( 'conversation_id' => 0 )
				);
				?>
			</div>
		<?php elseif ( $bn_blocked_recipient > 0 ) : ?>
			<?php
			$bn_blocked_user = get_userdata( $bn_blocked_recipient );
			$bn_blocked_name = $bn_blocked_user ? $bn_blocked_user->display_name : __( 'This member', 'buddynext' );
			// Map the engine's denial reason to a clear, member-facing sentence so
			// the sender understands WHY (blocked / restricted inbox / too new /
			// rate limited) rather than a single catch-all line. Reasons mirror
			// MessagingService::can_message(); the default covers dms_disabled and
			// any unknown/future code.
			switch ( $bn_block_reason ) {
				case 'blocked':
					$bn_block_message = sprintf(
						/* translators: %s: member display name. */
						__( 'You can no longer message %s.', 'buddynext' ),
						$bn_blocked_name
					);
					break;
				case 'mutual_follow_required':
					$bn_block_message = sprintf(
						/* translators: %s: member display name. */
						__( '%s only accepts messages from people they follow back.', 'buddynext' ),
						$bn_blocked_name
					);
					break;
				case 'account_too_new':
					$bn_block_message = __( 'Your account is too new to message this member yet. Please try again later.', 'buddynext' );
					break;
				case 'rate_limited':
					$bn_block_message = __( 'You are starting conversations too quickly. Please wait a moment and try again.', 'buddynext' );
					break;
				default:
					$bn_block_message = sprintf(
						/* translators: %s: member display name. */
						__( '%s isn’t accepting messages from you right now.', 'buddynext' ),
						$bn_blocked_name
					);
					break;
			}
			?>
			<div class="bn-dm-empty" role="status">
				<span class="bn-dm-empty__icon" aria-hidden="true"><?php buddynext_icon( 'ban' ); ?></span>
				<?php if ( $bn_viewer_blocked_recipient ) : ?>
					<h2 class="bn-dm-empty__title">
						<?php
						/* translators: %s: member display name. */
						echo esc_html( sprintf( __( 'You blocked %s', 'buddynext' ), $bn_blocked_name ) );
						?>
					</h2>
					<p class="bn-dm-empty__body"><?php esc_html_e( 'Unblock them to message each other again.', 'buddynext' ); ?></p>
					<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-bind--disabled="context.infoBusy" data-wp-on--click="actions.unblockRecipient">
						<?php esc_html_e( 'Unblock', 'buddynext' ); ?>
					</button>
				<?php else : ?>
					<h2 class="bn-dm-empty__title"><?php esc_html_e( 'You can’t message this member', 'buddynext' ); ?></h2>
					<p class="bn-dm-empty__body"><?php echo esc_html( $bn_block_message ); ?></p>
				<?php endif; ?>
				<a class="bn-btn" data-variant="ghost" data-size="sm" href="<?php echo esc_url( $messages_url ); ?>">
					<?php esc_html_e( 'Back to messages', 'buddynext' ); ?>
				</a>
			</div>
		<?php elseif ( ! empty( $convs['pinned'] ) || ! empty( $convs['recent'] ) || 'all' !== $active_tab ) : ?>
			<?php // No pane placeholder for a member with no conversations at all: the rail already carries the one empty state and its New message action. ?>
			<div class="bn-dm-empty">
				<span class="bn-dm-empty__icon" aria-hidden="true"><?php buddynext_icon( 'message-circle' ); ?></span>
				<h2 class="bn-dm-empty__title"><?php esc_html_e( 'Your messages', 'buddynext' ); ?></h2>
				<p class="bn-dm-empty__body"><?php esc_html_e( 'Select a conversation or start a new one.', 'buddynext' ); ?></p>
			</div>
		<?php endif; ?>
	</section>

	<?php buddynext_get_template( 'parts/dm-delete-modal.php' ); ?>

	<?php buddynext_get_template( 'parts/dm-compose-modal.php' ); ?>

	<?php
	if ( MessagesData::groups_enabled() ) {
		buddynext_get_template( 'parts/dm-group-panel.php' );
	}
	?>

	<?php buddynext_get_template( 'parts/dm-media-modal.php' ); ?>

	<?php
	// Conversation info panel — 1:1 threads only (groups use the group panel).
	if ( $thread && empty( $thread['is_group'] ) ) {
		buddynext_get_template(
			'parts/dm-info-panel.php',
			array(
				'display_name'  => (string) $thread['display_name'],
				'other_user_id' => (int) $thread['other_user_id'],
				'profile_url'   => $thread['other_user_id'] ? PageRouter::profile_url( (int) $thread['other_user_id'] ) : '',
				'avatar_html'   => (string) $thread['avatar_html'],
				'initials'      => $helpers['initials_fn']( $thread['display_name'] ),
				'tone'          => $helpers['tone_fn']( $thread['other_user_id'] ),
				'is_request'    => ! empty( $thread['is_request'] ),
			)
		);
	}
	?>

	<?php // Cloned by the store onto client-rendered (sent/polled) message bubbles. ?>
	<template id="bn-dm-msg-actions-tpl"><?php buddynext_get_template( 'parts/dm-msg-actions.php' ); ?></template>
</div>
