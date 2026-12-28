<?php
/**
 * BuddyNext explore discovery card.
 *
 * Renders ONE compact, click-through card for the Explore "what's new" grid.
 * Unlike partials/post-card.php (the heavy interactive feed card with a
 * reaction bar, comment box and options menu), this is a lightweight discovery
 * teaser sized for a narrow masonry column: the whole card links through to its
 * destination and the byline gets room to breathe — no Follow button jammed
 * beside the name.
 *
 * The grid mixes entity types, so this partial switches on $card['kind']:
 *   - post-poll  : a poll post                    → poll card (Vote CTA)
 *   - post-media : a post carrying an attachment  → image card
 *   - post-quote : short, high-engagement text    → pull-quote card (span-2)
 *   - post-forum : a Jetonomy forum/discussion    → tinted thread card (span-tall)
 *   - post-text  : a plain text/link post         → text card
 *   - member     : a (new) community member        → avatar + Follow/Message footer
 *   - space      : a (new/popular) space           → cover + Join footer
 *
 * Kinds are assigned by buddynext_explore_card_kind() so the SSR template and
 * the REST pagination endpoint classify identically.
 *
 * Overridable: copy to {theme}/buddynext/partials/explore-card.php
 *
 * Expected variables (set by the caller):
 *   array $card            The normalized card payload (see ExploreService).
 *   int   $current_user_id Viewing user ID (0 for guests).
 *
 * @package BuddyNext
 * @since   1.6.0
 *
 * @var array $card
 * @var int   $current_user_id
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Core\PageRouter;
use BuddyNext\Media\MediaUrlResolver;

$bn_card   = isset( $card ) && is_array( $card ) ? $card : array();
$bn_kind   = (string) ( $bn_card['kind'] ?? '' );
$bn_viewer = isset( $current_user_id ) ? (int) $current_user_id : get_current_user_id();
// The ONE identity palette, shared with member and space covers. This was its
// own five-tone list including `violet` and `rose` - the purple/pink family the
// design tokens exclude by name - so Explore spoke a different colour language
// from the rest of the product and broke the rule while doing it.
$bn_palette = \BuddyNext\Profile\AvatarService::IDENTITY_TONES;

if ( '' === $bn_kind ) {
	return;
}

/**
 * Resolve a deterministic decorative tone for a card by numeric seed.
 *
 * @param int   $seed    Stable identifier (post / space / user ID).
 * @param array $palette Tone slugs.
 * @return string One palette slug.
 */
if ( ! function_exists( 'bn_explore_tone' ) ) {
	/**
	 * Resolve a deterministic decorative tone for a card by numeric seed.
	 *
	 * @param int      $seed    Stable identifier (post / space / user ID).
	 * @param string[] $palette Tone slugs.
	 * @return string One palette slug.
	 */
	function bn_explore_tone( int $seed, array $palette ): string {
		if ( empty( $palette ) ) {
			return 'sky';
		}
		return $palette[ abs( $seed ) % count( $palette ) ];
	}
}

// ─────────────────────────────────────────────────────────────────────────────
// MEMBER CARD — user info gets the whole top; Follow + Message in their own row.
// ─────────────────────────────────────────────────────────────────────────────
if ( 'member' === $bn_kind ) {
	$bn_user_id = (int) ( $bn_card['user_id'] ?? 0 );
	$bn_user    = $bn_user_id > 0 ? get_userdata( $bn_user_id ) : null;
	if ( ! $bn_user ) {
		return;
	}

	$bn_name   = (string) $bn_user->display_name;
	$bn_login  = PageRouter::member_handle( $bn_user_id );
	$bn_url    = PageRouter::profile_url( $bn_user_id );
	$bn_av     = (string) get_avatar_url( $bn_user_id, array( 'size' => 96 ) );
	$bn_tone   = bn_explore_tone( $bn_user_id, $bn_palette );
	$bn_joined = (string) ( $bn_card['registered'] ?? $bn_user->user_registered );
	$bn_tag    = (string) ( $bn_card['tagline'] ?? '' );
	?>
	<article class="ec-card ec-card--member" data-kind="member">
		<a class="ec-member-link" href="<?php echo esc_url( $bn_url ); ?>">
			<span class="bn-avatar" data-size="xl" data-tone="<?php echo esc_attr( $bn_tone ); ?>">
				<?php if ( '' !== $bn_av ) : ?>
					<img src="<?php echo esc_url( $bn_av ); ?>" alt="" width="64" height="64" loading="lazy" decoding="async">
				<?php else : ?>
					<?php echo esc_html( \BuddyNext\Support\Text::upper( mb_substr( $bn_name, 0, 1 ) ) ); ?>
				<?php endif; ?>
			</span>
			<span class="ec-member-name"><?php echo esc_html( $bn_name ); ?></span>
			<span class="ec-member-handle"><bdi dir="ltr">@<?php echo esc_html( $bn_login ); ?></bdi></span>
			<span class="ec-member-meta">
				<?php
				if ( '' !== $bn_tag ) {
					echo esc_html( $bn_tag );
				} elseif ( '' !== $bn_joined ) {
					/* translators: %s: formatted join date. */
					echo esc_html( sprintf( __( 'Joined %s', 'buddynext' ), buddynext_time_ago( $bn_joined ) ) );
				} else {
					esc_html_e( 'New member', 'buddynext' );
				}
				?>
			</span>
		</a>
		<?php if ( $bn_viewer > 0 && $bn_viewer !== $bn_user_id ) : ?>
			<div class="ec-foot ec-foot--actions">
				<?php
				$user_id = $bn_user_id;
				buddynext_get_template( 'partials/follow-button.php', array( 'user_id' => $bn_user_id ) );
				?>
				<a class="bn-btn" data-variant="ghost" data-size="sm" href="<?php echo esc_url( $bn_url ); ?>">
					<?php esc_html_e( 'View', 'buddynext' ); ?>
				</a>
			</div>
		<?php endif; ?>
	</article>
	<?php
	return;
}

// ─────────────────────────────────────────────────────────────────────────────
// SPACE CARD — cover tone + name + blurb; Join in its own footer row.
// ─────────────────────────────────────────────────────────────────────────────
if ( 'space' === $bn_kind ) {
	$bn_space = isset( $bn_card['space'] ) && is_array( $bn_card['space'] ) ? $bn_card['space'] : array();
	$bn_sid   = (int) ( $bn_space['id'] ?? 0 );
	if ( $bn_sid <= 0 ) {
		return;
	}

	$bn_sname  = (string) ( $bn_space['name'] ?? __( 'Space', 'buddynext' ) );
	$bn_sdesc  = trim( wp_strip_all_tags( (string) ( $bn_space['description'] ?? '' ) ) );
	$bn_scount = (int) ( $bn_space['member_count'] ?? 0 );
	$bn_stype  = (string) ( $bn_space['type'] ?? 'open' );
	$bn_scover = (string) ( $bn_space['cover_image_url'] ?? '' ); // The band is the space's cover, as in the Spaces directory; no cover keeps the icon tile.
	$bn_surl   = PageRouter::space_url( $bn_sid );
	$bn_stone  = bn_explore_tone( $bn_sid, $bn_palette );
	// Route non-public types through the registry's translated label map so the
	// badge never renders a raw, untranslated slug ("private"/"secret").
	$bn_slabel = 'open' === $bn_stype
		? __( 'Public', 'buddynext' )
		: \BuddyNext\Spaces\SpaceTypeRegistry::instance()->label( $bn_stype );
	?>
	<article class="ec-card ec-card--space" data-kind="space">
		<a class="ec-img" href="<?php echo esc_url( $bn_surl ); ?>" data-tone="<?php echo esc_attr( $bn_stone ); ?>" aria-hidden="true" tabindex="-1">
			<?php if ( '' !== $bn_scover ) : ?>
				<img src="<?php echo esc_url( $bn_scover ); ?>" alt="" loading="lazy" decoding="async" style="<?php echo esc_attr( \BuddyNext\Spaces\SpaceService::cover_frame_style( $bn_sid, false ) ); ?>">
			<?php else : ?>
				<span class="ec-img-glyph" aria-hidden="true"><?php buddynext_icon( 'users' ); ?></span>
			<?php endif; ?>
		</a>
		<div class="ec-body">
			<div class="ec-kicker"><?php echo esc_html( sprintf( /* translators: %s: space privacy label. */ __( 'Space · %s', 'buddynext' ), $bn_slabel ) ); ?></div>
			<a class="ec-title" href="<?php echo esc_url( $bn_surl ); ?>"><?php echo esc_html( $bn_sname ); ?></a>
			<?php if ( '' !== $bn_sdesc ) : ?>
				<div class="ec-text"><?php echo esc_html( wp_trim_words( $bn_sdesc, 18, '…' ) ); ?></div>
			<?php endif; ?>
			<div class="ec-foot ec-foot--actions">
				<span class="ec-foot-meta">
					<?php
					/* translators: %s: formatted member count. */
					echo esc_html( sprintf( _n( '%s member', '%s members', $bn_scount, 'buddynext' ), number_format_i18n( $bn_scount ) ) );
					?>
				</span>
				<a class="bn-btn" data-variant="primary" data-size="sm" href="<?php echo esc_url( $bn_surl ); ?>">
					<?php esc_html_e( 'View space', 'buddynext' ); ?>
				</a>
			</div>
		</div>
	</article>
	<?php
	return;
}

// ─────────────────────────────────────────────────────────────────────────────
// POST CARDS: ONE frame for every public activity type.
//
// [picture] / type label / content / facts left + ONE action right / author footer
//
// Each kind below only decides WHAT goes into the frame; $bn_frame draws it. Everyday
// updates have no title: the member's own words ARE the card (the feed's formatter, line
// breaks and tappable tags, about six lines then Read more). Only things with a real name
// (article, event, listing, job, course, discussion, album, badge) get a heading, shown in
// full to four lines. Labels and icons come from IntegrationActivity::type_label_icon().
// A post under a content warning keeps its words and picture OUT of the page (Show anyway
// opens the post); a members-only post stays a locked teaser.
// ─────────────────────────────────────────────────────────────────────────────
$bn_post = isset( $bn_card['post'] ) && is_array( $bn_card['post'] ) ? $bn_card['post'] : array();
// Members-only paywall, applied before anything reads the post: a viewer without
// access gets PostService::members_only_view() (teaser, no media, no link URL or
// preview), so no later branch can show what sits behind the wall.
if ( ! empty( $bn_post['members_only'] ) ) {
	$bn_post = buddynext_service( 'post_service' )->members_only_view( $bn_post, $bn_viewer );
}
$bn_pid = (int) ( $bn_post['id'] ?? 0 );
if ( $bn_pid <= 0 ) {
	return;
}

$bn_type      = (string) ( $bn_post['type'] ?? 'text' );
$bn_author_id = (int) ( $bn_post['user_id'] ?? 0 );
$bn_author    = $bn_author_id > 0 ? get_userdata( $bn_author_id ) : null;
$bn_aname     = $bn_author ? (string) $bn_author->display_name : __( 'Community member', 'buddynext' );
$bn_aurl      = $bn_author_id > 0 ? PageRouter::profile_url( $bn_author_id ) : PageRouter::activity_url();
$bn_purl      = PageRouter::post_url( $bn_pid );
$bn_av        = $bn_author_id > 0 ? (string) get_avatar_url( $bn_author_id, array( 'size' => 64 ) ) : '';
$bn_atone     = bn_explore_tone( $bn_author_id, $bn_palette );

// With reactions switched off the count is not shown, as on the feed card.
$bn_reactions = buddynext_feature_enabled( 'reactions' ) ? (int) ( $bn_post['reaction_count'] ?? 0 ) : 0;
$bn_comments  = (int) ( $bn_post['comment_count'] ?? 0 );
$bn_created   = (string) ( $bn_post['created_at'] ?? '' );
$bn_plain     = trim( buddynext_member_text( 'post', $bn_pid, (string) ( $bn_post['content'] ?? '' ) ) );
$bn_cw        = buddynext_content_warning_label( $bn_post );
$bn_locked    = ! empty( $bn_post['is_locked'] );

$bn_link_meta = $bn_post['link_meta'] ?? null;
if ( is_string( $bn_link_meta ) && '' !== $bn_link_meta ) {
	$bn_link_meta = json_decode( $bn_link_meta, true );
}
$bn_link_meta  = is_array( $bn_link_meta ) ? $bn_link_meta : array();
$bn_link_title = trim( (string) ( $bn_link_meta['title'] ?? '' ) );
$bn_link_desc  = trim( (string) ( $bn_link_meta['description'] ?? '' ) );

/**
 * The member's words as body text: the feed's own formatter on the feed's own text, so line breaks
 * stay and #tags and @mentions are links. Long text is cut at the feed's preview limits.
 *
 * @param string $text Member text (buddynext_member_text()).
 * @return array{0:string,1:bool} Escaped HTML, and whether a Read more link is due.
 */
$bn_words = static function ( string $text ): array {
	$limit = (int) apply_filters( 'buddynext_post_preview_char_limit', 300, 'explore' );
	$lines = (int) apply_filters( 'buddynext_post_preview_line_limit', 6, 'explore' );
	$long  = ( $limit > 0 && mb_strlen( $text ) > $limit ) || ( $lines > 0 && substr_count( $text, "\n" ) > $lines );
	// shortcut: a fixed 600-character cap keeps the page small; the CSS clamps to six lines either way.
	if ( mb_strlen( $text ) > 600 ) {
		$text = rtrim( mb_substr( $text, 0, 600 ) ) . '…';
	}
	$html = wp_kses(
		nl2br( buddynext_format_content( $text ) ),
		array(
			'br'     => array(),
			'a'      => array(
				'href'  => array(),
				'class' => array(),
			),
			'strong' => array(),
			'em'     => array(),
		)
	);
	return array( $html, $long );
};

/**
 * Draw the one card frame.
 *
 * @param array<string,mixed> $f Frame content: kind, type, label, icon, cover (src, alt, tone, glyph,
 *                               play, held, href, type), title, title_href, date (m, d), words (html, long),
 *                               pre, facts (html), excerpt, action (label, url), href (primary link), class.
 * @return void
 */
$bn_frame = static function ( array $f ) use ( $bn_av, $bn_atone, $bn_aname, $bn_aurl, $bn_created, $bn_reactions, $bn_comments, $bn_purl ): void {
	$f      += array(
		'kind'       => 'post-text',
		'type'       => '',
		'label'      => __( 'Post', 'buddynext' ),
		'icon'       => 'file-text',
		'cover'      => null,
		'title'      => '',
		'title_href' => '',
		'date'       => null,
		'words'      => null,
		'pre'        => '',
		'facts'      => '',
		'excerpt'    => '',
		'action'     => null,
		'href'       => $bn_purl,
		'class'      => '',
	);
	$cover   = is_array( $f['cover'] ) ? $f['cover'] : null;
	$action  = is_array( $f['action'] ) ? $f['action'] : null;
	$primary = '' !== $f['title'] || null !== $action || ( is_array( $f['words'] ) && ! empty( $f['words'][1] ) );
	?>
	<article class="ec-card ec-card--post<?php echo '' !== $f['class'] ? ' ' . esc_attr( $f['class'] ) : ''; ?>" data-kind="<?php echo esc_attr( $f['kind'] ); ?>" data-type="<?php echo esc_attr( $f['type'] ); ?>">
		<?php if ( $cover ) : ?>
			<a class="ec-img" href="<?php echo esc_url( (string) ( $cover['href'] ?? $f['href'] ) ); ?>" tabindex="-1" aria-hidden="true" data-tone="<?php echo esc_attr( (string) ( $cover['tone'] ?? 'sky' ) ); ?>">
				<?php if ( '' !== (string) ( $cover['src'] ?? '' ) ) : ?>
					<img src="<?php echo esc_url( (string) $cover['src'] ); ?>" alt="<?php echo esc_attr( (string) ( $cover['alt'] ?? '' ) ); ?>" loading="lazy" decoding="async">
					<?php if ( ! empty( $cover['play'] ) ) : ?>
						<span class="ec-img-play" aria-hidden="true"><?php buddynext_icon( 'play' ); ?></span>
					<?php endif; ?>
					<?php echo ! empty( $cover['held'] ) ? \BuddyNext\Media\MediaRenderer::held_label( true ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- held_label() escapes its text and returns kses-sanitized SVG. ?>
				<?php else : ?>
					<span class="ec-img-glyph" aria-hidden="true"><?php buddynext_icon( (string) ( $cover['glyph'] ?? 'image' ) ); ?></span>
				<?php endif; ?>
			</a>
		<?php endif; ?>
		<div class="ec-body">
			<div class="ec-kicker ec-kicker--block">
				<?php buddynext_icon( (string) $f['icon'] ); ?>
				<span><?php echo esc_html( (string) $f['label'] ); ?></span>
			</div>
			<?php if ( is_array( $f['date'] ) || '' !== $f['title'] ) : ?>
				<div class="ec-integration-head">
					<?php if ( is_array( $f['date'] ) ) : ?>
						<span class="ec-date" aria-hidden="true">
							<span class="ec-date__m"><?php echo esc_html( (string) $f['date']['m'] ); ?></span>
							<span class="ec-date__d"><?php echo esc_html( (string) $f['date']['d'] ); ?></span>
						</span>
					<?php endif; ?>
					<?php if ( '' !== $f['title'] ) : ?>
						<h2 class="ec-title">
							<?php if ( '' !== (string) $f['href'] ) : ?>
								<a href="<?php echo esc_url( '' !== $f['title_href'] ? (string) $f['title_href'] : (string) $f['href'] ); ?>"><?php echo esc_html( (string) $f['title'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( (string) $f['title'] ); // A card with nowhere to go: plain text. ?>
							<?php endif; ?>
						</h2>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( is_array( $f['words'] ) && '' !== $f['words'][0] ) : ?>
				<p class="ec-text"><?php echo $f['words'][0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped and kses-filtered by $bn_words. ?></p>
				<?php if ( ! empty( $f['words'][1] ) ) : ?>
					<a class="ec-more" href="<?php echo esc_url( $bn_purl ); ?>"><?php esc_html_e( 'Read more', 'buddynext' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
			<?php echo $f['pre']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts below. ?>
			<?php if ( '' !== $f['excerpt'] ) : ?>
				<p class="ec-excerpt"><?php echo esc_html( (string) $f['excerpt'] ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $f['facts'] || $action ) : ?>
				<div class="ec-row">
					<?php echo $f['facts']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IntegrationActivity::render_facts() or escaped text. ?>
					<?php if ( $action ) : ?>
						<a class="ec-action" href="<?php echo esc_url( (string) $action['url'] ); ?>"><?php echo esc_html( (string) $action['label'] ); ?></a>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<div class="ec-foot">
			<a class="ec-foot-author" href="<?php echo esc_url( $bn_aurl ); ?>">
				<span class="bn-avatar" data-size="sm" data-tone="<?php echo esc_attr( $bn_atone ); ?>">
					<?php if ( '' !== $bn_av ) : ?>
						<img src="<?php echo esc_url( $bn_av ); ?>" alt="" width="32" height="32" loading="lazy" decoding="async">
					<?php else : ?>
						<?php echo esc_html( \BuddyNext\Support\Text::upper( mb_substr( $bn_aname, 0, 1 ) ) ); ?>
					<?php endif; ?>
				</span>
				<span class="ec-foot-who">
					<span class="name"><?php echo esc_html( $bn_aname ); ?></span>
					<?php if ( '' !== $bn_created ) : ?>
						<span class="ec-foot-time"><?php echo buddynext_time_ago( $bn_created ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buddynext_time_ago() returns esc_html()'d output. ?></span>
					<?php endif; ?>
				</span>
			</a>
			<span class="stats">
				<?php if ( $bn_reactions > 0 ) : ?>
					<span title="<?php esc_attr_e( 'Reactions', 'buddynext' ); ?>"><?php buddynext_icon( 'heart' ); ?><?php echo esc_html( number_format_i18n( $bn_reactions ) ); ?></span>
				<?php endif; ?>
				<?php if ( $bn_comments > 0 && buddynext_feature_enabled( 'comments' ) ) : ?>
					<span title="<?php esc_attr_e( 'Comments', 'buddynext' ); ?>"><?php buddynext_icon( 'message-circle' ); ?><?php echo esc_html( number_format_i18n( $bn_comments ) ); ?></span>
				<?php endif; ?>
			</span>
		</div>
		<?php // The whole card opens the post. A card with its own visible link keeps this out of the tab order. ?>
		<?php if ( '' !== (string) $f['href'] ) : ?>
			<a class="ec-open" href="<?php echo esc_url( (string) $f['href'] ); ?>"<?php echo $primary ? ' tabindex="-1" aria-hidden="true"' : ' aria-label="' . esc_attr( sprintf( /* translators: %s: author name. */ __( 'Open post by %s', 'buddynext' ), $bn_aname ) ) . '"'; ?>></a>
		<?php endif; ?>
	</article>
	<?php
};

$bn_def   = \BuddyNext\Feed\IntegrationActivity::type_label_icon( $bn_type );
$bn_label = $bn_def['label'];
$bn_icon  = $bn_def['icon'];

// ── Sensitive: label only, no words, no picture, no title. Show anyway opens the post. ──
if ( $bn_cw ) {
	ob_start();
	?>
	<div class="ec-covered">
		<p class="ec-covered__title"><?php echo esc_html( $bn_cw ); ?></p>
		<p class="ec-covered__note"><?php esc_html_e( 'The text and any picture stay hidden until you open the post.', 'buddynext' ); ?></p>
		<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( $bn_purl ); ?>"><?php esc_html_e( 'Show anyway', 'buddynext' ); ?></a>
	</div>
	<?php
	$bn_frame(
		array(
			'kind'  => 'post-covered',
			'type'  => $bn_type,
			'label' => $bn_label,
			'icon'  => $bn_icon,
			'class' => 'is-covered',
			'pre'   => (string) ob_get_clean(),
		)
	);
	return;
}

// ── Members only: the teaser words, a lock line and the join action; nothing behind the wall. ──
if ( $bn_locked ) {
	$bn_cta = is_array( $bn_post['members_only_cta'] ?? null ) ? $bn_post['members_only_cta'] : array();
	$bn_frame(
		array(
			'kind'   => 'post-locked',
			'type'   => $bn_type,
			'label'  => $bn_label,
			'icon'   => $bn_icon,
			'class'  => 'is-locked',
			'words'  => array( ...$bn_words( '' !== $bn_plain ? $bn_plain : __( 'This post is for members.', 'buddynext' ) ) ),
			'pre'    => '<p class="ec-lock">' . buddynext_get_icon( 'lock' ) . '<span>' . esc_html__( 'Members only', 'buddynext' ) . '</span></p>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buddynext_get_icon() returns kses-sanitized SVG.
			'action' => array(
				'label' => '' !== trim( (string) ( $bn_cta['label'] ?? '' ) ) ? (string) $bn_cta['label'] : __( 'Open post', 'buddynext' ),
				'url'   => '' !== trim( (string) ( $bn_cta['url'] ?? '' ) ) ? (string) $bn_cta['url'] : $bn_purl,
			),
		)
	);
	return;
}

// ── post-poll: the question as body text, up to three options, votes, Vote. ──
if ( 'post-poll' === $bn_kind ) {
	$bn_opts  = is_array( $bn_post['poll_options'] ?? null ) ? array_values( $bn_post['poll_options'] ) : array();
	$bn_votes = 0;
	foreach ( $bn_opts as $bn_o ) {
		$bn_votes += (int) ( $bn_o['vote_count'] ?? 0 );
	}
	$bn_list = '';
	foreach ( array_slice( $bn_opts, 0, 3 ) as $bn_o ) {
		$bn_list .= '<li>' . esc_html( (string) ( $bn_o['option_text'] ?? '' ) ) . '</li>';
	}
	$bn_more  = max( 0, count( $bn_opts ) - 3 );
	$bn_meta  = sprintf( /* translators: %s: formatted number of votes. */ _n( '%s vote', '%s votes', $bn_votes, 'buddynext' ), number_format_i18n( $bn_votes ) );
	$bn_meta .= $bn_more > 0 ? ' · ' . sprintf( /* translators: %s: formatted number of further options. */ _n( '%s more option', '%s more options', $bn_more, 'buddynext' ), number_format_i18n( $bn_more ) ) : '';
	$bn_frame(
		array(
			'kind'   => $bn_kind,
			'type'   => $bn_type,
			'label'  => $bn_label,
			'icon'   => $bn_icon,
			'words'  => array( ...$bn_words( '' !== $bn_plain ? $bn_plain : __( 'Community poll', 'buddynext' ) ) ),
			'pre'    => '' !== $bn_list ? '<ul class="ec-poll-options">' . $bn_list . '</ul>' : '',
			'facts'  => '<span class="ec-facts">' . esc_html( $bn_meta ) . '</span>',
			'action' => array(
				'label' => __( 'Vote', 'buddynext' ),
				'url'   => $bn_purl,
			),
		)
	);
	return;
}

// ── post-forum: a discussion: title, excerpt, replies left, Open discussion right. ──
if ( 'post-forum' === $bn_kind ) {
	// A discussion opens the forum's topic page, as the feed card does: the stored link, confirmed by the bridge that
	// owns it (buddynext_discussion_card_url, documented in parts/post-body.php). '' means the topic is gone.
	$bn_fc_url  = trim( (string) ( $bn_post['link_url'] ?? ( $bn_link_meta['url'] ?? '' ) ) );
	$bn_fc_href = '' !== $bn_fc_url ? (string) apply_filters( 'buddynext_discussion_card_url', $bn_fc_url, $bn_link_meta ) : $bn_purl;
	if ( '' === $bn_fc_href ) {
		$bn_frame(
			array(
				'kind'  => $bn_kind,
				'type'  => $bn_type,
				'label' => $bn_label,
				'icon'  => $bn_icon,
				'class' => 'is-unavailable',
				'title' => __( 'This discussion is no longer available.', 'buddynext' ),
				'href'  => '',
			)
		);
		return;
	}
	// Generated posts carry the topic title in link_meta and only the activity verb as content.
	$bn_fc_title = '' !== $bn_link_title ? $bn_link_title : $bn_plain;
	$bn_frame(
		array(
			'kind'    => $bn_kind,
			'type'    => $bn_type,
			'label'   => $bn_label,
			'icon'    => $bn_icon,
			'title'   => $bn_fc_title,
			'href'    => $bn_fc_href,
			'excerpt' => $bn_link_desc,
			'facts'   => $bn_comments > 0 ? '<span class="ec-facts">' . esc_html( sprintf( /* translators: %s: formatted reply count. */ _n( '%s reply', '%s replies', $bn_comments, 'buddynext' ), number_format_i18n( $bn_comments ) ) ) . '</span>' : '',
			'action'  => array(
				'label' => __( 'Open discussion', 'buddynext' ),
				'url'   => $bn_fc_href,
			),
		)
	);
	return;
}

// ── post-article: cover only when there is one (no empty gradient), title, excerpt, Read article. ──
if ( 'post-article' === $bn_kind ) {
	$bn_art_cover = trim( (string) ( $bn_link_meta['thumbnail'] ?? $bn_link_meta['image'] ?? '' ) );
	$bn_art_url   = trim( (string) ( $bn_link_meta['url'] ?? '' ) );
	// The article itself is the destination; the card is only how it is announced.
	$bn_art_href  = '' !== $bn_art_url ? $bn_art_url : $bn_purl;
	$bn_art_title = '' !== $bn_link_title ? $bn_link_title : $bn_plain;
	$bn_frame(
		array(
			'kind'    => $bn_kind,
			'type'    => $bn_type,
			'label'   => $bn_label,
			'icon'    => $bn_icon,
			'cover'   => '' !== $bn_art_cover ? array(
				'src'  => $bn_art_cover,
				'alt'  => $bn_art_title,
				'href' => $bn_art_href,
			) : null,
			'title'   => $bn_art_title,
			'href'    => $bn_art_href,
			'excerpt' => $bn_link_desc,
			'action'  => array(
				'label' => __( 'Read article', 'buddynext' ),
				'url'   => $bn_art_href,
			),
		)
	);
	return;
}

// The compact play row a posterless video or audio card shows: play icon, what it is, its length, and a link to the post when given one.
$bn_playrow = static function ( string $type, string $length = '', string $href = '' ): string {
	$label = 'audio' === $type ? __( 'Play audio', 'buddynext' ) : __( 'Play video', 'buddynext' );
	$icon  = buddynext_get_icon( 'audio' === $type ? 'music' : 'play' );
	$btn   = '' !== $href
		? '<a class="ec-playrow__btn" href="' . esc_url( $href ) . '" aria-label="' . esc_attr( $label ) . '">' . $icon . '</a>'
		: '<span class="ec-playrow__btn" aria-hidden="true">' . $icon . '</span>';
	return '<p class="ec-playrow">' . $btn . '<span>' . esc_html( $label ) . '</span>'
		. ( '' !== $length ? '<span class="ec-playrow__time">' . esc_html( $length ) . '</span>' : '' ) . '</p>';
};

// ── post-integration: a typed bridge card (event, job, listing, course, badge, album, media, ...). ──
// Same data as its feed card: the stored link_meta, the viewer's live answers and IntegrationActivity::resolve().
if ( 'post-integration' === $bn_kind ) {
	$bn_ic_def = \BuddyNext\Feed\IntegrationActivity::card_types()[ $bn_type ] ?? array(
		'label' => '',
		'icon'  => 'link',
	);
	/**
	 * Filter the stored card details an integration card shows on Explore, per
	 * viewer. A bridge that resolves details at render time (WPMediaVerse resolves
	 * the media's title and cover, gated by the viewer's access) answers here, and may
	 * also return `label` and `icon` to name the item more exactly ("Video", not "Media").
	 *
	 * @since 1.2.6
	 *
	 * @param array<string,mixed> $meta Stored link_meta (url, title, description, image, ...).
	 * @param string              $type Post type, e.g. 'event'.
	 */
	$bn_ic_meta = (array) apply_filters( 'buddynext_integration_card_preview', $bn_link_meta, $bn_type );
	$bn_ic_res  = \BuddyNext\Feed\IntegrationActivity::resolve( $bn_type, $bn_ic_meta, $bn_link_meta, $bn_pid );

	$bn_ic_cover = '';
	foreach ( array( 'thumb', 'thumbnail', 'image' ) as $bn_ic_key ) {
		$bn_ic_cover = trim( (string) ( $bn_ic_meta[ $bn_ic_key ] ?? '' ) );
		if ( '' !== $bn_ic_cover ) {
			break;
		}
	}
	if ( '' !== $bn_ic_res['image'] ) {
		$bn_ic_cover = $bn_ic_res['image'];
	}
	// A text-only type (a job) never shows a picture, even from a card stored with one.
	if ( \BuddyNext\Feed\IntegrationActivity::is_text_only( $bn_type ) ) {
		$bn_ic_cover = '';
	}
	$bn_ic_href = trim( (string) ( '' !== $bn_ic_res['url'] ? $bn_ic_res['url'] : ( $bn_ic_meta['url'] ?? '' ) ) );
	$bn_ic_href = '' !== $bn_ic_href ? $bn_ic_href : $bn_purl;
	$bn_ic_name = trim( (string) ( '' !== $bn_ic_res['title'] ? $bn_ic_res['title'] : ( $bn_ic_meta['title'] ?? '' ) ) );
	$bn_ic_name = '' !== $bn_ic_name ? $bn_ic_name : $bn_plain;
	$bn_ic_desc = trim( (string) ( '' !== $bn_ic_res['text'] ? $bn_ic_res['text'] : ( $bn_ic_meta['description'] ?? '' ) ) );
	if ( 0 === strcasecmp( $bn_ic_desc, $bn_ic_name ) ) {
		$bn_ic_desc = '';
	}
	$bn_ic_month = trim( (string) ( $bn_ic_meta['month'] ?? '' ) );
	$bn_ic_day   = trim( (string) ( $bn_ic_meta['day'] ?? '' ) );
	// The calendar tile already says the date; the line then adds the time and the place.
	$bn_ic_when  = array_filter(
		array(
			( '' === $bn_ic_month || '' === $bn_ic_day ) ? trim( (string) ( $bn_ic_meta['date_label'] ?? '' ) ) : '',
			trim( (string) ( $bn_ic_meta['time_label'] ?? '' ) ),
			trim( (string) ( $bn_ic_meta['city'] ?? '' ) ),
		)
	);
	$bn_ic_facts = ( $bn_ic_when ? '<p class="ec-facts">' . esc_html( implode( ' · ', $bn_ic_when ) ) . '</p>' : '' )
		. \BuddyNext\Feed\IntegrationActivity::render_facts( $bn_ic_res['facts'], 'badge' === $bn_type );

	// An album with nothing in it (no cover, no count from MediaVerse for this viewer) says nothing; leave it out.
	if ( 'album' === $bn_type && '' === $bn_ic_cover && ! $bn_ic_res['facts'] ) {
		return;
	}

	// A teaser (a Space members event this viewer may not open): date, the Space and one join action, nothing else.
	$bn_ic_teaser = ! empty( $bn_ic_meta['teaser'] ) && 'event' === $bn_type;
	$bn_ic_pre    = '';
	if ( $bn_ic_teaser ) {
		$bn_ic_cover = '';
		$bn_ic_desc  = '';
		$bn_ic_facts = '';
		$bn_ic_when  = array_filter(
			array(
				trim( implode( ' · ', array_filter( array( trim( (string) ( $bn_ic_meta['date_label'] ?? '' ) ), trim( (string) ( $bn_ic_meta['time_label'] ?? '' ) ) ) ) ) ),
				trim( (string) ( $bn_ic_meta['space']['name'] ?? '' ) ),
			)
		);
		$bn_ic_pre   = ( $bn_ic_when ? '<p class="ec-facts">' . esc_html( implode( ' · ', $bn_ic_when ) ) . '</p>' : '' )
			. '<p class="ec-facts"><span class="ec-chip">' . esc_html__( 'Space members', 'buddynext' ) . '</span></p>';
		ob_start();
		echo '<div class="ec-teaser-action">';
		buddynext_get_template( 'parts/event-teaser-action.php', array( 'teaser' => $bn_ic_meta ) );
		echo '</div>';
		$bn_ic_pre .= (string) ob_get_clean();
	}

	// A video or audio card with no cover keeps the feed's compact play row (length from the saved fact) instead of an empty slot.
	$bn_ic_clip = 'media' === $bn_type && '' === $bn_ic_cover && ! $bn_ic_teaser ? array(
		'play'  => 'video',
		'music' => 'audio',
	)[ trim( (string) ( $bn_ic_meta['icon'] ?? '' ) ) ] ?? '' : '';
	if ( '' !== $bn_ic_clip ) {
		$bn_ic_len = '';
		foreach ( $bn_ic_res['facts'] as $bn_ic_fact ) {
			if ( 'clock' === ( $bn_ic_fact['icon'] ?? '' ) ) {
				$bn_ic_len = (string) $bn_ic_fact['text'];
				break;
			}
		}
		$bn_ic_pre   = $bn_playrow( $bn_ic_clip, $bn_ic_len, $bn_ic_href );
		$bn_ic_facts = '';
	}

	$bn_ic_actions = array(
		'event'   => __( 'View event', 'buddynext' ),
		'job'     => __( 'View job', 'buddynext' ),
		'listing' => __( 'View listing', 'buddynext' ),
		'course'  => __( 'View course', 'buddynext' ),
		'resume'  => __( 'View resume', 'buddynext' ),
		'album'   => __( 'View album', 'buddynext' ),
		'badge'   => __( 'View badge', 'buddynext' ),
	);
	$bn_ic_action  = $bn_ic_res['actions'][0] ?? array(
		'label' => $bn_ic_actions[ $bn_type ] ?? __( 'View', 'buddynext' ),
		'url'   => $bn_ic_href,
	);
	// A badge with no art keeps a round medal in the picture slot; an album or anything else with no picture has no picture box at all.
	$bn_ic_box = '' !== $bn_ic_cover ? array(
		'src'  => $bn_ic_cover,
		'tone' => bn_explore_tone( $bn_pid, $bn_palette ),
		'href' => $bn_ic_href,
	) : ( 'badge' === $bn_type ? array(
		'glyph' => 'award',
		'tone'  => bn_explore_tone( $bn_pid, $bn_palette ),
		'href'  => $bn_ic_href,
	) : null );
	$bn_frame(
		array(
			'kind'    => $bn_kind,
			'type'    => $bn_type,
			'label'   => '' !== trim( (string) ( $bn_ic_meta['label'] ?? '' ) ) ? (string) $bn_ic_meta['label'] : ( '' !== $bn_ic_def['label'] ? $bn_ic_def['label'] : $bn_label ),
			'icon'    => '' !== trim( (string) ( $bn_ic_meta['icon'] ?? '' ) ) ? (string) $bn_ic_meta['icon'] : $bn_ic_def['icon'],
			'cover'   => $bn_ic_box,
			'title'   => $bn_ic_name,
			'href'    => $bn_ic_href,
			'date'    => '' !== $bn_ic_month && '' !== $bn_ic_day ? array(
				'm' => $bn_ic_month,
				'd' => $bn_ic_day,
			) : null,
			'pre'     => $bn_ic_pre,
			'facts'   => $bn_ic_facts,
			'excerpt' => $bn_ic_desc,
			'action'  => $bn_ic_teaser ? null : $bn_ic_action,
		)
	);
	return;
}

// ── post-media: a photo, video or audio post: the media, its type label, the member's words if any. ──
if ( 'post-media' === $bn_kind ) {
	$bn_cover = '';
	$bn_alt   = '';
	$bn_mtype = 'image';
	$bn_mheld = false;
	$bn_desc  = null;
	$bn_mids  = $bn_post['media_ids'] ?? array();
	if ( is_string( $bn_mids ) ) {
		$bn_mids = json_decode( $bn_mids, true );
	}
	if ( is_array( $bn_mids ) && ! empty( $bn_mids ) && class_exists( MediaUrlResolver::class ) ) {
		$bn_desc = MediaUrlResolver::descriptor( (int) $bn_mids[0] );
		if ( $bn_desc ) {
			$bn_mtype = (string) ( $bn_desc['type'] ?? 'image' );
			$bn_mheld = ! empty( $bn_desc['held'] );
			$bn_alt   = (string) ( '' !== (string) ( $bn_desc['alt'] ?? '' ) ? $bn_desc['alt'] : $bn_desc['title'] );
			// A poster/thumbnail is the only valid <img> src. For an image the file URL is itself an image;
			// for video/audio it is NOT, so those fall through to the play row unless a real thumb exists.
			if ( '' !== (string) $bn_desc['thumb'] ) {
				$bn_cover = (string) $bn_desc['thumb'];
			} elseif ( 'image' === $bn_mtype ) {
				$bn_cover = (string) $bn_desc['url'];
			}
		}
	}
	// Media ids that resolve to nothing (provider inactive, files gone): say so, never an empty card.
	$bn_munavailable = is_array( $bn_mids ) && ! empty( $bn_mids ) && ! $bn_desc;
	// A picture this viewer may not see leaves only the words: then it reads as a post, not a "Photo" with none.
	$bn_mdef = \BuddyNext\Feed\IntegrationActivity::type_label_icon( '' === $bn_cover && 'image' === $bn_mtype && ! $bn_munavailable ? 'text' : $bn_mtype );
	$bn_frame(
		array(
			'kind'  => $bn_kind,
			'type'  => $bn_type,
			'label' => $bn_mdef['label'],
			'icon'  => $bn_mdef['icon'],
			'cover' => '' !== $bn_cover ? array(
				'src'  => $bn_cover,
				'alt'  => $bn_alt,
				'tone' => bn_explore_tone( $bn_pid, $bn_palette ),
				'play' => 'video' === $bn_mtype,
				'held' => $bn_mheld,
			) : null,
			'words' => '' !== $bn_plain ? array( ...$bn_words( $bn_plain ) ) : null,
			// No poster: a play row that links to the post, never a plain-text card or an empty box.
			'pre'   => $bn_munavailable
				? \BuddyNext\Media\MediaRenderer::unavailable( $bn_mids )
				: ( '' === $bn_cover && in_array( $bn_mtype, array( 'video', 'audio' ), true )
					? $bn_playrow( $bn_mtype ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside the helper; the icon is kses-sanitized SVG.
					: '' ),
		)
	);
	return;
}

// ── post-text: a plain update, announcement or link: the words, then the link preview if any. ──
$bn_link_url = trim( (string) ( $bn_post['link_url'] ?? ( $bn_link_meta['url'] ?? '' ) ) );
$bn_pre      = '';
$bn_words_in = $bn_plain;
if ( 'link' === $bn_type && '' !== $bn_link_url ) {
	// A bare URL as the words is what the preview below already shows.
	$bn_words_in = '' === trim( (string) preg_replace( '#https?://\S+#i', '', $bn_plain ) ) ? '' : $bn_plain;
	$bn_host     = (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( $bn_link_url, PHP_URL_HOST ) );
	// The shared picture rule (feed link card too): a recorded small or portrait picture is left out.
	$bn_pic_state = buddynext_link_picture_state( $bn_link_meta );
	$bn_pic       = trim( (string) ( $bn_link_meta['thumbnail'] ?? $bn_link_meta['image'] ?? '' ) );
	$bn_pre       = '<a class="ec-link" href="' . esc_url( $bn_link_url ) . '" target="_blank" rel="noopener noreferrer">'
		. ( ( 'show' === $bn_pic_state || 'unmeasured' === $bn_pic_state ) ? '<span class="ec-link__pic"><img src="' . esc_url( $bn_pic ) . '" alt="" loading="lazy" decoding="async"' . ( 'unmeasured' === $bn_pic_state ? ' data-bn-pic' : '' ) . '></span>' : '' )
		. ( '' !== $bn_link_title ? '<span class="ec-link__title">' . esc_html( $bn_link_title ) . '</span>' : '' )
		. ( '' !== $bn_host ? '<span class="ec-link__domain">' . esc_html( $bn_host ) . '</span>' : '' )
		. '</a>';
}
// A photo or video post whose files were removed has only its words left, so it is labelled a post.
$bn_def = \BuddyNext\Feed\IntegrationActivity::type_label_icon( in_array( $bn_type, array( 'photo', 'image', 'video', 'audio' ), true ) ? 'text' : $bn_type );
$bn_frame(
	array(
		'kind'  => 'post-text',
		'type'  => $bn_type,
		'label' => $bn_def['label'],
		'icon'  => $bn_def['icon'],
		'words' => '' !== $bn_words_in ? array( ...$bn_words( $bn_words_in ) ) : null,
		'pre'   => $bn_pre,
	)
);
// End of explore-card.
