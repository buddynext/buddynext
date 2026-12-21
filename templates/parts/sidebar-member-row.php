<?php
/**
 * BuddyNext template part: sidebar-member-row.
 *
 * ONE canonical member row for every sidebar widget that lists people —
 * People to Follow, People to discover, Online now. Avatar + display name +
 * handle (two lines), with an optional trailing Follow action. Styled by the
 * globally-loaded `.bn-member-row` rules in bn-base.css, so it looks identical
 * on every surface (feed / members / profile / explore) — before this, each
 * widget hand-rolled its own row classes (.bn-sbar-row, .bn-ex-person,
 * .bn-md-sidebar-item) and only one carried the polished styling, and only on
 * its own surface.
 *
 * @package BuddyNext
 *
 * @var int    $row_user_id  Member ID.
 * @var string $row_name     Display name.
 * @var string $row_handle   @handle (nicename/login, WITHOUT the leading @).
 * @var string $row_url      Profile URL.
 * @var string $row_avatar   Avatar URL ('' → initials fallback).
 * @var string $row_tone     Optional avatar tone token (e.g. 'violet').
 * @var bool   $row_online   Optional — render the online presence dot.
 * @var bool   $row_follow   Optional — render the Follow button (partials/follow-button.php).
 * @var string $row_meta     Optional — override the secondary line (defaults to @handle).
 * @var bool   $row_dismiss  Optional — render a "Not now" button that skips this member in who-to-follow (follow-store.js, buddynext/follow-suggestions).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$row_user_id = isset( $row_user_id ) ? (int) $row_user_id : 0;
$row_name    = isset( $row_name ) ? (string) $row_name : '';
$row_handle  = isset( $row_handle ) ? (string) $row_handle : '';
$row_url     = isset( $row_url ) ? (string) $row_url : '';
$row_avatar  = isset( $row_avatar ) ? (string) $row_avatar : '';
$row_tone    = isset( $row_tone ) ? (string) $row_tone : '';
$row_online  = ! empty( $row_online );
$row_follow  = ! empty( $row_follow );
$row_dismiss = ! empty( $row_dismiss ) && get_current_user_id() > 0;
// Only the @handle default is set in mono; a caller's words ("Followed by Maya") read as text.
$row_meta_is_text = isset( $row_meta ) && '' !== (string) $row_meta;
$row_meta         = $row_meta_is_text
	? (string) $row_meta
	: ( '' !== $row_handle ? '@' . $row_handle : '' );

if ( $row_user_id <= 0 ) {
	return;
}

$row_dismiss_ctx = (string) wp_json_encode(
	array(
		'userId'     => $row_user_id,
		'targetName' => $row_handle,
		'hidden'     => false,
		'busy'       => false,
	)
);
$row_initial     = '' !== $row_name ? \BuddyNext\Support\Text::upper( mb_substr( $row_name, 0, 1 ) ) : '?';
?>
<li
	class="bn-member-row"
	<?php if ( $row_dismiss ) : ?>
		data-wp-interactive="buddynext/follow-suggestions"
		data-wp-key="suggestion-<?php echo absint( $row_user_id ); ?>"
		data-wp-context="<?php echo esc_attr( $row_dismiss_ctx ); ?>"
		data-wp-bind--hidden="state.rowHidden"
	<?php endif; ?>
>
	<a class="bn-member-row__link" href="<?php echo esc_url( $row_url ); ?>">
		<span
			class="bn-avatar"
			data-size="sm"
			<?php echo $row_online ? 'data-presence="online"' : ''; ?>
			<?php echo '' !== $row_tone ? 'data-tone="' . esc_attr( $row_tone ) . '"' : ''; ?>
		>
			<?php if ( '' !== $row_avatar ) : ?>
				<img src="<?php echo esc_url( $row_avatar ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
			<?php else : ?>
				<?php echo esc_html( $row_initial ); ?>
			<?php endif; ?>
		</span>
		<span class="bn-member-row__text">
			<span class="bn-member-row__name"><?php echo esc_html( $row_name ); ?><?php buddynext_presence_text( $row_online ? 'online' : '' ); ?></span>
			<?php if ( '' !== $row_meta ) : ?>
				<span class="bn-member-row__meta<?php echo $row_meta_is_text ? ' bn-member-row__meta--text' : ''; ?>"<?php echo $row_meta_is_text ? ' title="' . esc_attr( $row_meta ) . '"' : ''; ?>><?php echo esc_html( $row_meta ); ?></span>
			<?php endif; ?>
		</span>
	</a>
	<?php
	if ( $row_follow ) {
		$user_id = $row_user_id;
		buddynext_get_template( 'partials/follow-button.php', array( 'user_id' => $row_user_id ) );
	}
	if ( $row_dismiss ) {
		?>
		<button
			type="button"
			class="bn-member-row__dismiss"
			data-wp-on--click="actions.dismiss"
			data-wp-bind--disabled="context.busy"
			title="<?php esc_attr_e( 'Not now', 'buddynext' ); ?>"
			aria-label="<?php echo esc_attr( sprintf( /* translators: %s: member display name */ __( 'Not now: do not suggest %s', 'buddynext' ), $row_name ) ); ?>"
		><?php buddynext_icon( 'x' ); ?></button>
		<?php
	}
	?>
</li>
<?php
unset( $row_meta, $row_meta_is_text, $row_initial, $row_dismiss_ctx );
