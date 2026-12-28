<?php
/**
 * BuddyNext template part: dm-message.
 *
 * Renders a single message bubble inside the thread body: optional
 * avatar, optional quoted-reply preview, the body, time + read-receipt,
 * and any emoji reactions.
 *
 * Used by: templates/parts/dm-thread-messages.php.
 *
 * @package BuddyNext
 *
 * @var array  $message         Required. MVS message row; message_type 'system' renders a centred note.
 * @var int    $current_user_id Required. Viewing user ID.
 * @var int    $thread_tone        Optional. Avatar tone slot 1..8 for the other user. Default 1.
 * @var string $thread_initials    Optional. Two-character initials for the other user. Default ''.
 * @var bool   $is_group           Optional. Group thread: incoming bubbles name their sender. Default false.
 * @var string $thread_avatar_html Optional. The other user's get_avatar() markup; rendered in the
 *                                 bubble avatar when it carries a real image (matching the thread
 *                                 header), else falls back to initials. Default ''.
 * @var array  $classes            Optional. Extra CSS classes on the message wrapper.
 *
 * Fires:
 *   - do_action( 'buddynext_part_dm_message_before', $args )
 *   - do_action( 'buddynext_part_dm_message_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_dm_message_args',    array $args )
 *   - apply_filters( 'buddynext_part_dm_message_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'message'            => isset( $message ) ? (array) $message : array(),
	'current_user_id'    => isset( $current_user_id ) ? (int) $current_user_id : 0,
	'thread_tone'        => isset( $thread_tone ) ? (int) $thread_tone : 1,
	'thread_initials'    => isset( $thread_initials ) ? (string) $thread_initials : '',
	'thread_avatar_html' => isset( $thread_avatar_html ) ? (string) $thread_avatar_html : '',
	'is_group'           => isset( $is_group ) ? (bool) $is_group : false,
	'classes'            => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_dm_message_args', $args );

if ( empty( $args['message'] ) ) {
	return;
}

$msg         = (array) $args['message'];
$viewer      = (int) $args['current_user_id'];
$th_tone     = (int) $args['thread_tone'];
$th_initials = (string) $args['thread_initials'];
$th_avatar   = (string) $args['thread_avatar_html'];

$msg_id   = absint( $msg['id'] ?? 0 );
$msg_body = wp_kses(
	nl2br( (string) preg_replace( '/<br\s*\/?>\n?/i', "\n", (string) ( $msg['body'] ?? '' ) ) ), // The lines it was written on, as messageText() in store.js.
	array(
		'br'     => array(),
		'em'     => array(),
		'strong' => array(),
	)
);
$msg_at   = $msg['created_at'] ?? '';
$msg_uid  = absint( $msg['sender_id'] ?? 0 );
$is_mine  = $msg_uid === $viewer;

// The bubble shows its own author: the message's sender name and avatar when the
// row carries them, the thread's other member otherwise (1:1 rows from older callers).
$sender_name = (string) ( $msg['sender_name'] ?? '' );
if ( '' !== $sender_name || '' !== (string) ( $msg['sender_avatar'] ?? '' ) ) {
	$bn_helpers  = \BuddyNext\Messages\MessagesData::helpers();
	$th_tone     = $bn_helpers['tone_fn']( $msg_uid );
	$th_avatar   = (string) ( $msg['sender_avatar'] ?? '' );
	$th_initials = $bn_helpers['initials_fn']( $sender_name );
}
$show_sender = ! $is_mine && (bool) $args['is_group'] && '' !== $sender_name;
// Stored reactions stay; they are not shown while the owner has Reactions off.
$reactions   = buddynext_feature_enabled( 'reactions' ) ? (array) ( $msg['reactions'] ?? array() ) : array();
$reply_to    = $msg['reply_to'] ?? null;
$media       = is_array( $msg['media'] ?? null ) ? $msg['media'] : null;
$read_by_all = ! empty( $msg['read_by_recipient'] );

$msg_ts = is_numeric( $msg_at ) ? (int) $msg_at : strtotime( (string) $msg_at );
$clock  = '' === (string) $msg_at ? '' : buddynext_date_local( (int) $msg_ts, (string) get_option( 'time_format', 'g:i A' ) );
$iso    = '' === (string) $msg_at ? '' : gmdate( 'c', $msg_ts );

// The day the line above it is drawn for, in the site zone; store.js reads it when messages come and go.
$msg_day = '' === $iso ? '' : buddynext_date_local( (int) $msg_ts, 'Y-m-d' );

// A system line ("X added Y") is the engine's note, not anyone's message: a
// centred line with no avatar, bubble, actions, reactions or receipt.
$is_system  = 'system' === (string) ( $msg['message_type'] ?? '' );
$bn_classes = array_merge( array( 'bn-dm-msg' ), array_filter( (array) $args['classes'], 'is_string' ) );
if ( $is_system ) {
	$bn_classes[] = 'bn-dm-msg--system';
} elseif ( $is_mine ) {
	$bn_classes[] = 'is-mine';
}
$is_deleted = ! empty( $msg['deleted'] );
if ( $is_deleted ) {
	$bn_classes[] = 'is-deleted';
}
if ( ! empty( $msg['can_edit'] ) ) {
	$bn_classes[] = 'is-editable';
}
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_dm_message_classes', $bn_classes, $args );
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

do_action( 'buddynext_part_dm_message_before', $args );

if ( $is_system ) :
	?>
	<div class="<?php echo esc_attr( $bn_class ); ?>" data-msg-id="<?php echo esc_attr( (string) $msg_id ); ?>" data-day="<?php echo esc_attr( $msg_day ); ?>" role="note"><?php echo $msg_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() above. ?></div>
	<?php
	do_action( 'buddynext_part_dm_message_after', $args );
	return;
endif;
?>
<div class="<?php echo esc_attr( $bn_class ); ?>" data-msg-id="<?php echo esc_attr( (string) $msg_id ); ?>" data-day="<?php echo esc_attr( $msg_day ); ?>">
	<?php if ( ! $is_mine ) : ?>
		<span class="bn-avatar bn-dm-avatar bn-dm-tone-<?php echo (int) $th_tone; ?>" data-size="sm" aria-hidden="true">
			<?php if ( false !== strpos( $th_avatar, 'src=' ) ) : ?>
				<?php
				// Same real-image branch the thread header uses, so the recipient
				// shows one consistent avatar across header, list, and every bubble.
				echo wp_kses(
					$th_avatar,
					array(
						'img' => array(
							'src'      => true,
							'class'    => true,
							'alt'      => true,
							'width'    => true,
							'height'   => true,
							'loading'  => true,
							'decoding' => true,
						),
					)
				);
				?>
			<?php else : ?>
				<span class="bn-avatar__initials"><?php echo esc_html( $th_initials ); ?></span>
			<?php endif; ?>
		</span>
	<?php endif; ?>

	<div class="bn-dm-msg__content">
		<?php if ( $show_sender ) : ?>
			<span class="bn-dm-msg__sender"><?php echo esc_html( $sender_name ); ?></span>
		<?php endif; ?>
		<?php
		// Media renders BARE (outside the text bubble): an image/video/audio/file
		// gets its own presentation — never the blue chat-bubble wrap — matching
		// how mainstream messengers show shared media. The text bubble below is
		// emitted only when there is actual text or a quoted reply.
		if ( $media ) :
			$bn_m_id    = (int) ( $media['id'] ?? 0 );
			$bn_m_type  = (string) ( $media['type'] ?? 'file' );
			$bn_m_thumb = (string) ( $media['thumbnail'] ?? '' );
			$bn_m_url   = (string) ( $media['url'] ?? '' );
			$bn_m_dl    = (string) ( $media['download'] ?? '' );
			$bn_m_title = (string) ( $media['title'] ?? '' );
			// Held for review by MediaVerse: same label and accessible name as a MediaRenderer tile.
			$bn_m_held = ! empty( $media['held'] );
			?>
			<div class="bn-dm-msg__media" data-type="<?php echo esc_attr( $bn_m_type ); ?>">
				<?php if ( 'video' === $bn_m_type && $bn_m_id > 0 && '' !== $bn_m_url ) : ?>
					<?php // Same tile as MediaRenderer: a poster only when the engine made one (a video URL is not an image), the dark no-poster surface otherwise, and the play overlay either way. ?>
					<button type="button" class="bn-media-tile bn-media-tile--video<?php echo '' === $bn_m_thumb ? ' bn-media-tile--no-poster' : ''; ?>" data-bn-media-id="<?php echo esc_attr( (string) $bn_m_id ); ?>" data-media-type="video" data-media-src="<?php echo esc_url( $bn_m_url ); ?>" data-bn-dm="1"<?php echo \BuddyNext\Media\MediaClient::downloads_allowed( $bn_m_id ) ? '' : ' data-no-download="1"'; ?><?php echo $bn_m_held ? ' data-bn-held="1"' : ''; ?> aria-label="<?php echo esc_attr( \BuddyNext\Media\MediaRenderer::held_name( __( 'Play video', 'buddynext' ), $bn_m_held ) ); ?>">
						<?php if ( '' !== $bn_m_thumb ) : ?>
							<img class="bn-media-tile__img" src="<?php echo esc_url( $bn_m_thumb ); ?>" alt="<?php echo esc_attr( $bn_m_title ); ?>" loading="lazy" decoding="async">
						<?php endif; ?>
						<span class="bn-media-tile__play" aria-hidden="true"><?php echo \BuddyNext\Core\IconService::render( 'play', 'bn-media-tile__play-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService::render() returns wp_kses()-sanitized SVG. ?></span>
						<?php echo \BuddyNext\Media\MediaRenderer::length_badge( (int) ( $media['duration'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- MediaRenderer escapes the label. ?>
						<?php echo $bn_m_held ? \BuddyNext\Media\MediaRenderer::held_label() : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- held_label() escapes its text and returns kses-sanitized SVG. ?>
					</button>
				<?php elseif ( 'image' === $bn_m_type && $bn_m_id > 0 && ( '' !== $bn_m_thumb || '' !== $bn_m_url ) ) : ?>
					<?php // Canonical BN media tile so the shared lightbox (assets/js/media/lightbox.js) opens it in-page. data-bn-dm flags it as private DM media so the lightbox hides the social chrome (reactions/comments/favorite/share). ?>
					<button type="button" class="bn-media-tile bn-media-tile--<?php echo esc_attr( $bn_m_type ); ?>" data-bn-media-id="<?php echo esc_attr( (string) $bn_m_id ); ?>" data-media-type="<?php echo esc_attr( $bn_m_type ); ?>" data-media-src="<?php echo esc_url( '' !== $bn_m_url ? $bn_m_url : $bn_m_thumb ); ?>" data-bn-dm="1"<?php echo \BuddyNext\Media\MediaClient::downloads_allowed( $bn_m_id ) ? '' : ' data-no-download="1"'; ?><?php echo $bn_m_held ? ' data-bn-held="1" aria-label="' . esc_attr( \BuddyNext\Media\MediaRenderer::held_name( '' !== $bn_m_title ? $bn_m_title : __( 'View image', 'buddynext' ), true ) ) . '"' : ''; ?>>
						<img class="bn-media-tile__img" src="<?php echo esc_url( '' !== $bn_m_thumb ? $bn_m_thumb : $bn_m_url ); ?>" alt="<?php echo esc_attr( $bn_m_title ); ?>" loading="lazy" decoding="async">
						<?php echo $bn_m_held ? \BuddyNext\Media\MediaRenderer::held_label() : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- held_label() escapes its text and returns kses-sanitized SVG. ?>
					</button>
				<?php elseif ( 'image' === $bn_m_type && ( '' !== $bn_m_thumb || '' !== $bn_m_url ) ) : ?>
					<?php // A legacy photo stored as a plain WordPress attachment has no MediaVerse id for the lightbox, so the same tile opens the full image in a new tab. ?>
					<a class="bn-media-tile bn-media-tile--image" href="<?php echo esc_url( '' !== $bn_m_url ? $bn_m_url : $bn_m_thumb ); ?>" target="_blank" rel="noopener">
						<img class="bn-media-tile__img" src="<?php echo esc_url( '' !== $bn_m_thumb ? $bn_m_thumb : $bn_m_url ); ?>" alt="<?php echo esc_attr( $bn_m_title ); ?>" loading="lazy" decoding="async">
					</a>
				<?php elseif ( 'audio' === $bn_m_type && '' !== $bn_m_url ) : ?>
					<?php echo \BuddyNext\Media\MediaRenderer::chat_audio( $bn_m_url, (int) ( $media['duration'] ?? 0 ), ! \BuddyNext\Media\MediaClient::downloads_allowed( $bn_m_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- MediaRenderer escapes every attribute. ?>
				<?php else : ?>
					<?php
					// A document opens where its engine says (a PDF in the browser), and is a plain name when it may not be opened.
					$bn_m_link = 'document' === $bn_m_type || '' === $bn_m_dl ? $bn_m_url : $bn_m_dl;
					$bn_m_tag  = '' !== $bn_m_link ? 'a' : 'span';
					?>
					<<?php echo esc_html( $bn_m_tag ); ?> class="bn-dm-msg__file"<?php echo '' !== $bn_m_link ? ' href="' . esc_url( $bn_m_link ) . '" target="_blank" rel="noopener"' : ''; ?>>
						<?php buddynext_icon( 'file-text' ); ?>
						<span class="bn-dm-msg__file-text">
							<span class="bn-dm-msg__file-name"><?php echo esc_html( '' !== $bn_m_title ? $bn_m_title : __( 'Attachment', 'buddynext' ) ); ?></span>
							<?php if ( ! empty( $media['detail'] ) ) : ?>
								<span class="bn-dm-msg__file-detail"><?php echo esc_html( (string) $media['detail'] ); ?></span>
							<?php endif; ?>
						</span>
					</<?php echo esc_html( $bn_m_tag ); ?>>
				<?php endif; ?>
			</div>
		<?php elseif ( ! empty( $msg['media_missing'] ) ) : ?>
			<div class="bn-dm-bubble bn-dm-bubble--gone<?php echo $is_mine ? ' is-mine' : ''; ?>"><?php esc_html_e( 'This attachment is no longer available.', 'buddynext' ); ?></div>
		<?php endif; ?>
		<?php
		$bn_has_quote = is_array( $reply_to ) && ! empty( $reply_to['body'] );
		$bn_has_text  = '' !== trim( (string) $msg_body );
		if ( $bn_has_quote || $bn_has_text ) :
			?>
			<div class="bn-dm-bubble<?php echo $is_deleted ? ' bn-dm-bubble--gone' : ''; ?><?php echo $is_mine ? ' is-mine' : ''; ?>">
				<?php if ( $bn_has_quote ) : ?>
					<div class="bn-dm-bubble__quoted" data-quote-id="<?php echo absint( $reply_to['id'] ?? 0 ); ?>">
						<?php echo esc_html( wp_trim_words( sanitize_text_field( $reply_to['body'] ), 15 ) ); ?>
					</div>
				<?php endif; ?>
				<?php echo $msg_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already filtered via wp_kses above. ?>
				<?php if ( ! empty( $msg['edited'] ) ) : ?>
					<span class="bn-dm-msg__edited"><?php esc_html_e( 'Edited', 'buddynext' ); ?></span>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php
		if ( ! $is_deleted ) {
			buddynext_get_template( 'parts/dm-msg-actions.php' );
		}
		?>

		<div class="bn-dm-msg__meta">
			<time class="bn-dm-msg__time" datetime="<?php echo esc_attr( $iso ); ?>"><?php echo esc_html( $clock ); ?></time>
			<?php if ( $is_mine && $read_by_all ) : ?>
				<span class="bn-dm-msg__receipt" aria-label="<?php esc_attr_e( 'Read', 'buddynext' ); ?>">
					<?php buddynext_icon( 'check-double' ); ?>
					<span><?php esc_html_e( 'Read', 'buddynext' ); ?></span>
				</span>
			<?php endif; ?>
		</div>

		<?php // Reaction chips. Container always present so the store can append the first chip client-side. ?>
		<div class="bn-dm-msg__reactions"<?php echo empty( $reactions ) ? ' hidden' : ''; ?>>
			<?php foreach ( $reactions as $bn_re ) : ?>
				<?php
				$bn_re_slug  = (string) ( $bn_re['slug'] ?? '' );
				$bn_re_count = (int) ( $bn_re['count'] ?? 0 );
				$bn_re_mine  = ! empty( $bn_re['mine'] );
				if ( '' === $bn_re_slug ) {
					continue;
				}
				// An emoji that has no reaction here is its own picture and name.
				$bn_re_named   = sanitize_key( $bn_re_slug ) === $bn_re_slug;
				$bn_re_label   = $bn_re_named ? \BuddyNext\Reactions\ReactionService::label( $bn_re_slug ) : $bn_re_slug;
				$bn_re_picture = $bn_re_named ? \BuddyNext\Core\IconService::render_emoji( $bn_re_slug, '', '' ) : '';
				?>
				<button
					type="button"
					class="bn-dm-msg__reaction<?php echo $bn_re_mine ? ' is-mine' : ''; ?>"
					data-bn-action="react-toggle"
					data-slug="<?php echo esc_attr( $bn_re_slug ); ?>"
					aria-pressed="<?php echo $bn_re_mine ? 'true' : 'false'; ?>"
					aria-label="<?php echo esc_attr( $bn_re_label . ' (' . $bn_re_count . ')' ); ?>"
				>
					<?php echo '' !== $bn_re_picture ? $bn_re_picture : esc_html( $bn_re_label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_emoji() escapes its img. ?>
					<span class="bn-dm-msg__reaction-count"><?php echo (int) $bn_re_count; ?></span>
				</button>
			<?php endforeach; ?>
		</div>
	</div>
</div>
<?php
do_action( 'buddynext_part_dm_message_after', $args );
