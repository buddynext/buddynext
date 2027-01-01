<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Native messaging data layer.
 *
 * BuddyNext renders its own /messages/ UI (the dm-* partials) and consumes the
 * WPMediaVerse messaging engine at the API level only — via MediaClient (the
 * in-process service) for server-render, and mvs/v1 REST for live interactions.
 * This class maps the engine's conversation/message rows into the exact shapes
 * the dm-* partials expect, and supplies the small helper callables they need.
 *
 * Mirrors the includes/Media/ pattern (Client → domain → renderer); no MVS
 * screens are embedded anywhere.
 *
 * @package BuddyNext\Messages
 */

declare( strict_types=1 );

namespace BuddyNext\Messages;

use BuddyNext\Media\MediaClient;

defined( 'ABSPATH' ) || exit;

/**
 * Maps WPMediaVerse messaging data into BuddyNext-native shapes.
 */
class MessagesData {

	/**
	 * Whether the messaging engine is available.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		$svc = MediaClient::messaging();

		return is_object( $svc ) && method_exists( $svc, 'get_conversations' );
	}

	/**
	 * Whether a member-facing messaging entry point (profile Message button,
	 * Messages nav item, directory/space "Message" actions, the /messages/ hub)
	 * should render at all.
	 *
	 * WPMediaVerse owns the one messaging switch (Settings > Social > Messages):
	 * off, its engine does not boot, so available() is false and every entry
	 * point hides. BuddyNext has no switch of its own; a second one only hid
	 * BuddyNext's screens while the API kept sending (card 10344001598).
	 *
	 * When this returns false the entry point must be HIDDEN, not rendered and
	 * then 404'd, and never with an "install the plugin" notice (that is an admin
	 * concern; community members should not see installation instructions).
	 *
	 * @return bool
	 */
	public static function entry_enabled(): bool {
		return self::available();
	}

	/**
	 * Whether WPMediaVerse is installed but its Messages switch is off, so the
	 * owner is pointed at that switch rather than told to install the plugin.
	 *
	 * @return bool
	 */
	public static function switched_off(): bool {
		$enabled = array( '\\WPMediaVerse\\Core\\Plugin', 'messaging_enabled' );
		return is_callable( $enabled ) && ! call_user_func( $enabled );
	}

	/**
	 * One-click "Turn on" for an owner while WPMediaVerse messaging is off, or
	 * an empty string when there is nothing to turn on (on already, or a
	 * WPMediaVerse without the switch door - then settings_url() is the way).
	 *
	 * @return string
	 */
	public static function turn_on_url(): string {
		if ( ! self::switched_off() || ! is_callable( array( '\\WPMediaVerse\\Core\\Plugin', 'set_messaging_enabled' ) ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'admin-post.php?action=bn_turn_on_messages' ), 'bn_turn_on_messages' );
	}

	/**
	 * Where the owner turns messaging on or off.
	 *
	 * @return string
	 */
	public static function settings_url(): string {
		return MediaClient::settings_url( 'social' );
	}

	/**
	 * Whether group conversations are available — i.e. WPMediaVerse Pro (which
	 * REST-exposes the group lifecycle at mvs-pro/v1/groups) is active. Group
	 * chat is a Pro capability; the BN UI hides every group affordance when this
	 * is false, so the feature degrades cleanly to 1-to-1 DMs.
	 *
	 * @return bool
	 */
	public static function groups_enabled(): bool {
		return class_exists( '\WPMediaVersePro\Groups\GroupController' );
	}

	/**
	 * Whether this member may START a group (the "New group" switch). Being in a group needs only groups_enabled().
	 *
	 * MediaVerse 2.8.0 answers per member (a plan without group messages says no); older engines only know
	 * whether groups exist.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_create_group( int $user_id ): bool {
		$engine = array( '\WPMediaVerse\Messaging\MessagingController', 'can_create_group' );
		return is_callable( $engine ) ? (bool) call_user_func( $engine, $user_id ) : self::groups_enabled();
	}

	/**
	 * Is this conversation row a group (vs a 1-to-1 direct message)?
	 *
	 * @param mixed $conv Conversation row.
	 * @return bool
	 */
	private static function is_group( $conv ): bool {
		return 'group' === (string) self::val( $conv, 'type', 'direct' );
	}

	/**
	 * Is this conversation row the chat of a Space? The Space's Chat tab is where it opens.
	 *
	 * @since 1.3.6
	 *
	 * @param mixed $conv Conversation row.
	 * @return bool
	 */
	private static function is_channel( $conv ): bool {
		return 'channel' === (string) self::val( $conv, 'type', 'direct' );
	}

	/**
	 * A human label for a group: its admin-set title, or a comma-joined list of
	 * the other members' names as a sensible fallback when untitled.
	 *
	 * @param mixed $conv   Conversation row.
	 * @param int   $viewer Viewing user ID.
	 * @return string
	 */
	private static function group_label( $conv, int $viewer ): string {
		$title = trim( (string) self::val( $conv, 'title', '' ) );
		if ( '' !== $title ) {
			return $title;
		}
		$names = array();
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( (int) self::val( $p, 'id', 0 ) === $viewer ) {
				continue;
			}
			$name = trim( (string) self::val( $p, 'display_name', '' ) );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		if ( empty( $names ) ) {
			return __( 'Group', 'buddynext' );
		}
		$shown = array_slice( $names, 0, 3 );
		$label = implode( ', ', $shown );
		if ( count( $names ) > 3 ) {
			/* translators: 1: comma-separated member names, 2: count of remaining members. */
			$label = sprintf( __( '%1$s +%2$d', 'buddynext' ), $label, count( $names ) - 3 );
		}
		return $label;
	}

	/**
	 * Active-participant roster for a group thread header / members panel (id,
	 * name, role + labels, presence, and the per-row manage flags).
	 *
	 * @param mixed $conv            Conversation row.
	 * @param int   $viewer          Viewing user ID.
	 * @param bool  $viewer_is_admin Whether the viewer is an admin of the group.
	 * @return array<int,array<string,mixed>>
	 */
	private static function roster( $conv, int $viewer, bool $viewer_is_admin ): array {
		$out = array();
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( 'active' !== (string) self::val( $p, 'status', 'active' ) ) {
				continue;
			}
			$uid     = (int) self::val( $p, 'id', 0 );
			$role    = (string) self::val( $p, 'role', 'member' );
			$is_self = ( $uid === $viewer );
			$out[]   = array(
				'id'                => $uid,
				'name'              => (string) self::val( $p, 'display_name', '' ),
				'role'              => $role,
				'role_label'        => 'admin' === $role ? __( 'Admin', 'buddynext' ) : __( 'Member', 'buddynext' ),
				'role_action_label' => 'admin' === $role ? __( 'Make member', 'buddynext' ) : __( 'Make admin', 'buddynext' ),
				'is_admin'          => 'admin' === $role,
				'is_online'         => ( ! empty( self::val( $p, 'is_online', false ) ) || self::is_online( $viewer, $uid ) ) && \BuddyNext\Realtime\PresenceService::can_see( $viewer, $uid ),
				'is_self'           => $is_self,
				// A group admin manages everyone but themselves (leaving is the
				// self path); non-admins manage no-one.
				'can_manage'        => ( $viewer_is_admin && ! $is_self ),
			);
		}
		return $out;
	}

	/**
	 * Count of active participants in a conversation.
	 *
	 * @param mixed $conv Conversation row.
	 * @return int
	 */
	private static function active_count( $conv ): int {
		$n = 0;
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( 'active' === (string) self::val( $p, 'status', 'active' ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * The messaging service, or null.
	 *
	 * @return object|null
	 */
	private static function svc() {
		$svc = MediaClient::messaging();

		return is_object( $svc ) ? $svc : null;
	}

	/**
	 * Whether a user is online, from the canonical presence reader.
	 *
	 * Delegates to BlockService::is_user_online() (bn_last_active within the
	 * online window, block-aware) — the same source the member directory,
	 * profile and member cards use, so presence is consistent across surfaces.
	 *
	 * @param int $viewer  Viewing user ID.
	 * @param int $user_id User whose presence is being resolved.
	 * @return bool
	 */
	private static function is_online( int $viewer, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$blocks = buddynext_service( 'blocks' );
		return is_object( $blocks ) ? (bool) $blocks->is_user_online( $viewer, $user_id ) : false;
	}

	/**
	 * Read a key from an engine row that may be an object or an associative
	 * array (the messaging service returns objects for messages but arrays for
	 * participants — normalise access here).
	 *
	 * @param mixed  $row      Object or array.
	 * @param string $key      Key/property.
	 * @param mixed  $fallback Value to return when the key is absent.
	 * @return mixed
	 */
	private static function val( $row, string $key, $fallback = '' ) {
		if ( is_array( $row ) ) {
			return $row[ $key ] ?? $fallback;
		}
		if ( is_object( $row ) ) {
			return $row->$key ?? $fallback;
		}

		return $fallback;
	}

	/**
	 * The other participant in a conversation (from the viewer's perspective).
	 *
	 * @param mixed $conv   Conversation row (object or array).
	 * @param int   $viewer Viewing user ID.
	 * @return mixed Participant (object|array) or null.
	 */
	private static function other_participant( $conv, int $viewer ) {
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( (int) self::val( $p, 'id', 0 ) !== $viewer ) {
				return $p;
			}
		}

		return null;
	}

	/**
	 * Is this a one-to-one conversation with nobody on the other end?
	 *
	 * A 1:1 thread should always have a second participant. It can lose one:
	 * a race while the conversation is being created leaves the row half-built,
	 * and an account deletion that does not cascade-clean participants leaves it
	 * behind. Either way the viewer got a row labelled "Conversation" with
	 * other_user_id = 0 — no name, no avatar, and a click that went nowhere,
	 * because there was no profile to open.
	 *
	 * Verified on the dev site: one such conversation, one participant, four
	 * messages, all from the viewer.
	 *
	 * Reported as demo-data noise, but the state is reachable in production by
	 * both routes above, and nothing in the UI handled it — so it is treated as
	 * a state to render honestly rather than a fixture to clean up.
	 *
	 * @param object $conv   Conversation row.
	 * @param int    $viewer Viewing user ID.
	 * @return bool
	 */
	private static function is_orphaned_direct( $conv, int $viewer ): bool {
		if ( self::is_group( $conv ) || self::is_channel( $conv ) ) {
			return false;
		}

		if ( null !== self::other_participant( $conv, $viewer ) ) {
			return false;
		}

		/*
		 * One more question before hiding it: is there anyone else here at all?
		 *
		 * The two ways a 1:1 thread loses its second participant are not the same
		 * situation. An account deleted without cascade-cleaning leaves a real
		 * conversation whose history the viewer should still be able to read; a
		 * race during creation leaves a row that never became a conversation.
		 *
		 * created_by separates them without a per-row query — which matters, as
		 * this runs for every row of an inbox. When the creator is someone other
		 * than the viewer, a second person WAS here, so the thread is kept and
		 * named below rather than discarded. Only a thread the viewer started,
		 * that nobody else ever joined, is dropped.
		 */
		$creator = (int) self::val( $conv, 'created_by', 0 );

		return $creator <= 0 || $creator === $viewer;
	}

	/**
	 * Map a conversation row to the dm-rail-item shape.
	 *
	 * @param object $conv   Conversation row.
	 * @param int    $viewer Viewing user ID.
	 * @return array<string,mixed>
	 */
	private static function map_conversation( $conv, int $viewer ): array {
		$base = array(
			'id'                   => (int) self::val( $conv, 'id', 0 ),
			'last_message_preview' => (string) self::val( $conv, 'last_message_preview', '' ),
			'last_message_at'      => (string) self::val( $conv, 'last_activity_at', '' ),
			'unread_count'         => (int) self::val( $conv, 'unread_count', 0 ),
			'other_user_typing'    => false,
			'is_pinned'            => ! empty( self::val( $conv, 'is_pinned', false ) ),
		);

		if ( self::is_channel( $conv ) ) {
			return array_merge(
				$base,
				array(
					'is_group'        => true,
					'member_count'    => 0,
					'other_user_id'   => 0,
					'other_user_name' => (string) self::val( $conv, 'title', '' ),
					'url'             => trailingslashit( \BuddyNext\Core\PageRouter::space_url( (int) self::val( $conv, 'container_id', 0 ) ) ) . 'chat/',
				)
			);
		}

		if ( self::is_group( $conv ) ) {
			return array_merge(
				$base,
				array(
					'is_group'        => true,
					'member_count'    => self::active_count( $conv ),
					'other_user_id'   => 0,
					'other_user_name' => self::group_label( $conv, $viewer ),
				)
			);
		}

		$other = self::other_participant( $conv, $viewer );

		if ( $other ) {
			return array_merge(
				$base,
				array(
					'is_group'        => false,
					'other_user_id'   => (int) self::val( $other, 'id', 0 ),
					'other_user_name' => (string) self::val( $other, 'display_name', '' ),
				)
			);
		}

		/*
		 * Reached only for a thread somebody else started and then left no
		 * participant row for — an account deleted without cascade-cleaning. The
		 * threads with nobody on the other end at all are dropped before this
		 * (see is_orphaned_direct), so this branch is the case worth keeping:
		 * real history the viewer should still be able to read.
		 *
		 * "Conversation" was the wrong word for it. It reads as a normal thread
		 * whose name failed to load, so the row invited a click that could not go
		 * anywhere. Naming the state tells the member what happened, and
		 * other_user_id stays 0 because there is genuinely no profile to open.
		 */
		return array_merge(
			$base,
			array(
				'is_group'        => false,
				'other_user_id'   => 0,
				'other_user_name' => __( 'Deleted member', 'buddynext' ),
			)
		);
	}

	/**
	 * Total unread direct-message count for a viewer.
	 *
	 * The single source for the rail, phone bar and header unread DM badge, and
	 * it is MediaVerse's own number (MessagingService::get_total_unread): unread
	 * MESSAGES, without muted, cleared or deleted conversations and without the
	 * viewer's own messages. BuddyNext used to count conversations by timestamp
	 * with its own query, so its badge and MediaVerse's disagreed. MediaVerse
	 * caches the number and clears it when a message arrives or is read.
	 *
	 * @param int $uid Viewing user ID.
	 * @return int Unread DM count (0 when messaging is unavailable).
	 */
	public static function unread_count( int $uid ): int {
		$messaging = $uid > 0 && \BuddyNext\Media\MediaClient::available() ? \BuddyNext\Media\MediaClient::messaging() : null;
		if ( ! is_object( $messaging ) || ! method_exists( $messaging, 'get_total_unread' ) ) {
			return 0;
		}

		return (int) $messaging->get_total_unread( $uid );
	}

	/**
	 * Conversation lists for the rail, split into pinned/recent with counts.
	 *
	 * @param int    $viewer Viewing user ID.
	 * @param string $tab    Tab filter (all|unread|requests).
	 * @param int    $limit  Conversations to fetch (clamped to 50-500).
	 * @return array{pinned:array,recent:array,unread:int,requests:int}
	 */
	public static function conversations( int $viewer, string $tab = 'all', int $limit = 50 ): array {
		$limit = max( 50, min( 500, $limit ) );
		$svc   = self::svc();
		$rows  = $svc ? (array) $svc->get_conversations( $viewer, $tab, $limit, 1 ) : array();
		// A full page means the inbox is larger than the current cap — the rail
		// offers a "Load more" that re-renders with a higher cap (server-side, so no
		// rail-item template is duplicated in JS).
		$has_more = count( $rows ) >= $limit;
		$pinned   = array();
		$recent   = array();
		$unread   = 0;
		$reqs     = 0;

		foreach ( $rows as $conv ) {
			/*
			 * A 1:1 thread with nobody on the other end is not a conversation the
			 * viewer can do anything with: no name to show, no profile to open, and
			 * nobody who could ever reply. It was still listed — as "Conversation",
			 * with a click that went nowhere — so the inbox advertised a thread that
			 * did not exist and gave no way to tell what had happened.
			 *
			 * Dropped from the list rather than rendered as a dead end. Nothing is
			 * destroyed: the row and its messages stay in the database, so a repair
			 * that restores the missing participant brings the thread straight back.
			 */
			if ( self::is_orphaned_direct( $conv, $viewer ) ) {
				continue;
			}

			$mapped  = self::map_conversation( $conv, $viewer );
			$unread += $mapped['unread_count'];
			if ( 'request_pending' === self::val( $conv, 'participant_status', 'active' ) ) {
				++$reqs;
			}
			if ( $mapped['is_pinned'] ) {
				$pinned[] = $mapped;
			} else {
				$recent[] = $mapped;
			}
		}

		// The request count must come from the requests tab, not from scanning
		// whatever the CURRENT tab returned.
		//
		// This used to work by accident: WPMediaVerse's 'all' tab selected
		// status IN ('active','request_pending'), so a pending request appeared
		// in the inbox AND could be counted from those same rows. MVS 2.3.0
		// narrowed 'all' to active only, because listing a request in both All
		// and Requests showed it twice (MVS #10153356172) — which silently
		// zeroed this badge.
		//
		// Counting from $rows was never right regardless of that: on the
		// 'unread' or 'archived' tab it also reports 0, and on a paginated
		// inbox it only ever counted the first page.
		if ( $svc && method_exists( $svc, 'count_conversations' ) ) {
			$reqs = (int) $svc->count_conversations( $viewer, 'requests' );
		}

		return array(
			'pinned'   => $pinned,
			'recent'   => $recent,
			'unread'   => $unread,
			'requests' => $reqs,
			'has_more' => $has_more,
			'limit'    => $limit,
		);
	}

	/**
	 * The active thread (header data + mapped messages), or null.
	 *
	 * @param int  $conv_id Conversation ID.
	 * @param int  $viewer  Viewing user ID.
	 * @param bool $channel The caller draws a Space's chat. Otherwise one is not a thread here: it opens in its Space.
	 * @return array<string,mixed>|null
	 */
	public static function thread( int $conv_id, int $viewer, bool $channel = false ): ?array {
		$svc = self::svc();
		if ( ! $svc || $conv_id <= 0 ) {
			return null;
		}

		$conv = $svc->get_conversation( $conv_id, $viewer );
		if ( ! $conv || self::is_channel( $conv ) !== $channel ) {
			return null;
		}

		$other = self::other_participant( $conv, $viewer );
		// WPMediaVerse leaves it out across a block and for a member who hides their online status.
		$other_read = $other && ! self::is_group( $conv ) && ! $channel ? (int) strtotime( (string) self::val( $other, 'last_read_at', '' ) ) : 0;
		$rows       = (array) $svc->get_messages( $conv_id, $viewer, 0, 50 );
		$messages   = array();

		// A conversation is a "message request" for the viewer when their own
		// participant status is still pending acceptance.
		$viewer_status = 'active';
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( (int) self::val( $p, 'id', 0 ) === $viewer ) {
				$viewer_status = (string) self::val( $p, 'status', 'active' );
				break;
			}
		}
		$is_request = ( 'request_pending' === $viewer_status );

		// Each message carries its own author (name + avatar), so a group thread
		// shows who said what. One get_avatar() per distinct sender.
		$senders = array();

		foreach ( $rows as $m ) {
			// Deleted or unsent by its sender: a note stays in its place, with nothing
			// left to read, the same as in MediaVerse's own chat.
			$deleted = 1 === (int) self::val( $m, 'is_deleted', 0 ) || 1 === (int) self::val( $m, 'deleted_for_all', 0 );

			$reactions = array();
			foreach ( $deleted ? array() : (array) self::val( $m, 'reactions', array() ) as $r ) {
				$slug = (string) self::val( $r, 'emoji', '' );
				if ( '' === $slug ) {
					continue;
				}
				$user_ids    = array_map( 'intval', (array) self::val( $r, 'user_ids', array() ) );
				$reactions[] = array(
					'slug'  => $slug,
					'count' => (int) self::val( $r, 'count', 0 ),
					'mine'  => in_array( $viewer, $user_ids, true ),
				);
			}

			$created   = strtotime( (string) self::val( $m, 'created_at', '' ) );
			$parent    = self::val( $m, 'parent_preview', null );
			$sender_id = (int) self::val( $m, 'sender_id', 0 );

			// Private media shared into the DM (mvs media_share), mapped to a
			// compact shape the bubble renders. WP-attachment fallback kept for
			// any legacy messages that used attachment_id.
			$share  = $deleted ? null : self::val( $m, 'media_share', null );
			$attach = $deleted ? null : self::val( $m, 'attachment', null );
			$media  = null;
			if ( $share ) {
				// MediaVerse signs `url`/`download_url` through its access-controlled
				// serve endpoint for the conversation viewer; `permalink` is a legacy
				// fallback only (no longer shipped for conversation-scoped 'dm' media).
				$share_url = (string) self::val( $share, 'url', self::val( $share, 'permalink', '' ) );
				$media     = array(
					'id'        => (int) self::val( $share, 'id', 0 ),
					'type'      => (string) self::val( $share, 'type', 'image' ),
					'thumbnail' => (string) self::val( $share, 'thumbnail', '' ),
					'url'       => $share_url,
					'download'  => (string) self::val( $share, 'download_url', $share_url ),
					'title'     => (string) self::val( $share, 'title', '' ),
					'detail'    => (string) self::val( $share, 'detail', '' ),
				);
				// MediaVerse's held-for-review state; its row is already in the engine's
				// per-request cache from building media_share, so this is no extra query.
				$repo          = \BuddyNext\Media\MediaClient::repo();
				$media['held'] = $repo && $media['id'] > 0 && 'pending' === (string) $repo->get( $media['id'], 'moderation_status' );
				// A clip's length for the play badge; the same cached row.
				$media['duration'] = $repo && $media['id'] > 0 && in_array( $media['type'], array( 'video', 'audio' ), true ) ? (int) $repo->get( $media['id'], 'duration' ) : 0;
			} elseif ( $attach ) {
				$media = array(
					'type'      => 0 === strpos( (string) self::val( $attach, 'mime', '' ), 'image/' ) ? 'image' : 'file',
					'thumbnail' => (string) self::val( $attach, 'thumbnail', self::val( $attach, 'url', '' ) ),
					'url'       => (string) self::val( $attach, 'url', '' ),
					'title'     => (string) self::val( $attach, 'name', '' ),
				);
			}

			if ( $sender_id > 0 && ! isset( $senders[ $sender_id ] ) ) {
				$sender_user           = get_userdata( $sender_id );
				$sender_name           = (string) self::val( $m, 'sender_name', $sender_user ? $sender_user->display_name : '' );
				$senders[ $sender_id ] = array(
					'name'   => $sender_name,
					'avatar' => (string) get_avatar( $sender_id, 40, '', $sender_name, array( 'force_display' => true ) ),
				);
			}

			$messages[] = array(
				'id'                => (int) self::val( $m, 'id', 0 ),
				'sender_name'       => (string) ( $senders[ $sender_id ]['name'] ?? '' ),
				'sender_avatar'     => (string) ( $senders[ $sender_id ]['avatar'] ?? '' ),
				'body'              => $deleted ? __( 'This message was deleted', 'buddynext' ) : (string) self::val( $m, 'content', '' ),
				'deleted'           => $deleted,
				'edited'            => '' !== (string) self::val( $m, 'edited_at_gmt', '' ),
				'can_edit'          => '' !== (string) self::val( $m, 'edit_until_gmt', '' ),
				// 'system' = the engine's own line ("X added Y"), drawn as a note, not a bubble.
				'message_type'      => (string) self::val( $m, 'message_type', 'text' ),
				'created_at'        => (string) self::val( $m, 'created_at', '' ),
				'sender_id'         => $sender_id,
				'reactions'         => $reactions,
				'reply_to'          => $parent && ! $deleted ? array(
					'id'   => (int) self::val( $parent, 'id', 0 ),
					'body' => (string) self::val( $parent, 'content', '' ),
				) : null,
				'media'             => $media,
				// The message carried media that no longer resolves (deleted): the
				// bubble says so instead of rendering an empty row.
				'media_missing'     => ! $deleted && null === $media && (int) self::val( $m, 'media_id', 0 ) > 0,
				'read_by_recipient' => false,
			);
			if ( $sender_id === $viewer && ! $deleted && $created && $other_read >= $created && 'system' !== (string) self::val( $m, 'message_type', '' ) ) {
				$last_read = array_key_last( $messages );
			}
		}
		// One Read mark, under the newest message they have read.
		if ( isset( $last_read ) ) {
			$messages[ $last_read ]['read_by_recipient'] = true;
		}

		$is_group     = self::is_group( $conv );
		$viewer_admin = $is_group && self::viewer_is_admin( $conv, $viewer );

		// A block either way closes a 1:1 thread (sending is already refused); the
		// viewer's own block is what lets them undo it from here.
		$other_id = ( ! $is_group && $other ) ? (int) self::val( $other, 'id', 0 ) : 0;
		$blocks   = $other_id > 0 ? buddynext_service( 'blocks' ) : null;

		return array(
			'conversation_id' => (int) self::val( $conv, 'id', 0 ),
			'is_muted'        => (bool) self::val( $conv, 'is_muted', false ),
			'is_pinned'       => (bool) self::val( $conv, 'is_pinned', false ),
			'is_group'        => $is_group,
			// What the viewer may do in a Space's chat (write, react, moderate).
			'can'             => (array) self::val( $conv, 'can', array() ),
			'member_count'    => $is_group ? self::active_count( $conv ) : 0,
			'participants'    => $is_group ? self::roster( $conv, $viewer, $viewer_admin ) : array(),
			'is_admin'        => $viewer_admin,
			'other_user_id'   => ( ! $is_group && $other ) ? (int) self::val( $other, 'id', 0 ) : 0,
			'display_name'    => $is_group
				? self::group_label( $conv, $viewer )
				: ( $other ? (string) self::val( $other, 'display_name', '' ) : __( 'Conversation', 'buddynext' ) ),
			'is_online'       => ( ! $is_group && $other ) ? ( ( ! empty( self::val( $other, 'is_online', false ) ) || self::is_online( $viewer, (int) self::val( $other, 'id', 0 ) ) ) && \BuddyNext\Realtime\PresenceService::can_see( $viewer, (int) self::val( $other, 'id', 0 ) ) ) : false,
			// Real avatar markup for the other user, mirroring the rail list
			// (dm-rail-item.php) so the header, bubbles, and typing indicator show
			// the SAME image the conversation list does instead of initials. Groups
			// keep '' (the header renders the group icon).
			'avatar_html'     => ( ! $is_group && $other )
				? get_avatar(
					(int) self::val( $other, 'id', 0 ),
					40,
					'',
					(string) self::val( $other, 'display_name', '' ),
					array( 'force_display' => true )
				)
				: '',
			'is_request'      => $is_request,
			'is_blocked'      => $blocks && $blocks->is_blocking_either( $viewer, $other_id ),
			'viewer_blocked'  => $blocks && $blocks->has_blocked( $viewer, $other_id ),
			'messages'        => $messages,
		);
	}

	/**
	 * What the messages store needs to run one open thread, on the Messages page and in a Space's chat.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed>|null $thread Thread from thread(), null when none is open.
	 * @param int                      $viewer Viewing user ID.
	 * @return array<string,mixed> Interactivity context.
	 */
	public static function thread_context( ?array $thread, int $viewer ): array {
		return array(
			'mvsRest'             => esc_url_raw( rest_url( 'mvs/v1' ) ),
			'mvsProRest'          => esc_url_raw( rest_url( 'mvs-pro/v1' ) ),
			'bnRest'              => esc_url_raw( rest_url( 'buddynext/v1' ) ),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'userId'              => $viewer,
			'reactionsEnabled'    => buddynext_feature_enabled( 'reactions' ),
			// MediaVerse announces edits, reactions and typing from 2.8.3; before that only the poll sees them.
			'changesAnnounced'    => defined( 'MVS_VERSION' ) && version_compare( MVS_VERSION, '2.8.3', '>=' ),
			'activeConvId'        => (int) ( $thread['conversation_id'] ?? 0 ),
			'isMuted'             => ! empty( $thread['is_muted'] ),
			'isPinned'            => ! empty( $thread['is_pinned'] ),
			'threadBlocked'       => ! empty( $thread['is_blocked'] ),
			'searchOpen'          => false,
			'infoBusy'            => false,
			'replyToId'           => 0,
			'replyToText'         => '',
			'editingId'           => 0,
			'attachmentVisible'   => false,
			'attachmentUploading' => false,
			'attachmentPercent'   => 0,
			'attachmentDuration'  => 0,
			'mediaPickerOpen'     => false,
			'attachmentId'        => 0,
			'attachmentName'      => '',
			'attachmentPreview'   => '',
			'i18n'                => array(
				'mediaEmpty' => __( 'No photos yet: upload one to share.', 'buddynext' ),
			),
		);
	}

	/**
	 * Whether the viewer is an admin of a group conversation.
	 *
	 * @param mixed $conv   Conversation row.
	 * @param int   $viewer Viewing user ID.
	 * @return bool
	 */
	private static function viewer_is_admin( $conv, int $viewer ): bool {
		foreach ( (array) self::val( $conv, 'participants', array() ) as $p ) {
			if ( (int) self::val( $p, 'id', 0 ) === $viewer ) {
				return 'admin' === (string) self::val( $p, 'role', 'member' );
			}
		}
		return false;
	}

	/**
	 * Find or create a direct conversation with another user and return its ID.
	 *
	 * Backs the /messages/?to={user_id} entry points (member directory, profile
	 * connections). Returns 0 when blocked, rate-limited, or unavailable.
	 *
	 * @param int $viewer Viewing user ID.
	 * @param int $other  Target user ID.
	 * @return int Conversation ID, or 0.
	 */
	public static function open_with( int $viewer, int $other ): int {
		return self::open_with_result( $viewer, $other )['conversation_id'];
	}

	/**
	 * Find or create a direct conversation and return BOTH the ID and the reason.
	 *
	 * Same as open_with() but preserves the engine's denial reason so the caller
	 * can show a reason-aware notice ("blocked" vs "only accepts messages from
	 * connections" vs "isn't accepting messages") instead of a single generic
	 * line. The reason mirrors MessagingService::can_message() codes: 'blocked',
	 * 'dms_disabled', 'mutual_follow_required', 'account_too_new', 'rate_limited',
	 * or '' when the conversation opened. 'unavailable' covers a missing engine or
	 * a self/invalid target.
	 *
	 * @param int $viewer Viewing user ID.
	 * @param int $other  Target user ID.
	 * @return array{conversation_id: int, reason: string}
	 */
	public static function open_with_result( int $viewer, int $other ): array {
		$svc = self::svc();
		if ( ! $svc || $other <= 0 || $other === $viewer || ! method_exists( $svc, 'find_or_create_conversation' ) ) {
			return array(
				'conversation_id' => 0,
				'reason'          => 'unavailable',
			);
		}

		$result  = $svc->find_or_create_conversation( $viewer, $other );
		$conv_id = is_array( $result ) ? (int) ( $result['conversation_id'] ?? 0 ) : 0;
		// On success the engine returns the participant status (active /
		// request_pending), not a denial — surface no reason in that case.
		$status = is_array( $result ) ? (string) ( $result['status'] ?? '' ) : '';

		return array(
			'conversation_id' => $conv_id,
			'reason'          => $conv_id > 0 ? '' : $status,
		);
	}

	/**
	 * Whether the viewer may message a member — a PURE check, no side effects.
	 *
	 * Unlike open_with_result(), this never creates a conversation: it wraps
	 * MessagingService::can_message() so a page GET (a "Message" deep-link, the
	 * New-message picker) can render the composer without materialising an empty
	 * ghost thread in the recipient's inbox. The thread is created on the first
	 * send instead (MVS create_conversation, which reuses an existing pair).
	 * Reason codes mirror can_message()/open_with_result() so the caller's
	 * reason-aware notice is unchanged; 'unavailable' covers a missing engine or
	 * a self/invalid target.
	 *
	 * @param int $viewer Viewing user ID.
	 * @param int $other  Target user ID.
	 * @return array{allowed: bool, reason: string}
	 */
	public static function can_message_result( int $viewer, int $other ): array {
		$svc = self::svc();
		if ( ! $svc || $other <= 0 || $other === $viewer || ! method_exists( $svc, 'can_message' ) ) {
			return array(
				'allowed' => false,
				'reason'  => 'unavailable',
			);
		}

		$res = (array) $svc->can_message( $viewer, $other );

		return array(
			'allowed' => ! empty( $res['allowed'] ),
			'reason'  => (string) ( $res['reason'] ?? '' ),
		);
	}

	/**
	 * The helper callables the dm-* partials require.
	 *
	 * @param int $viewer Viewing user ID (used to resolve recipient presence).
	 * @return array{initials_fn:callable,tone_fn:callable,relative_fn:callable,online_fn:callable}
	 */
	public static function helpers( int $viewer = 0 ): array {
		return array(
			'initials_fn' => static function ( $name ): string {
				$split = preg_split( '/\s+/', trim( (string) $name ) );
				$parts = is_array( $split ) ? $split : array();
				$ini   = strtoupper( (string) ( $parts[0][0] ?? '' ) . (string) ( isset( $parts[1] ) ? ( $parts[1][0] ?? '' ) : '' ) );

				return '' !== $ini ? $ini : 'U';
			},
			'tone_fn'     => static function ( $user_id ): int {
				return ( (int) $user_id % 8 ) + 1;
			},
			'relative_fn' => static function ( $when ): string {
				$ts = is_numeric( $when ) ? (int) $when : strtotime( (string) $when );
				if ( ! $ts ) {
					return '';
				}

				/* translators: %s: human-readable time difference, e.g. "3 hours". */
				return sprintf( __( '%s ago', 'buddynext' ), human_time_diff( $ts, time() ) );
			},
			// Presence is resolved from the canonical reader the rest of the
			// product uses (BlockService::is_user_online → bn_last_active), so
			// the conversation rail matches the member directory, profile and
			// member cards. The seam previously returned a hardcoded false, so
			// every recipient appeared permanently offline in Messages.
			'online_fn'   => static function ( $user_id ) use ( $viewer ): bool {
				return self::is_online( $viewer, (int) $user_id );
			},
		);
	}
}
