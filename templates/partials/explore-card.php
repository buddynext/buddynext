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
// POST CARDS (post-media / post-quote / post-forum / post-text)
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

$bn_author_id = (int) ( $bn_post['user_id'] ?? 0 );
$bn_author    = $bn_author_id > 0 ? get_userdata( $bn_author_id ) : null;
$bn_aname     = $bn_author ? (string) $bn_author->display_name : __( 'Community member', 'buddynext' );
$bn_aurl      = $bn_author_id > 0 ? PageRouter::profile_url( $bn_author_id ) : PageRouter::activity_url();
$bn_purl      = PageRouter::post_url( $bn_pid );
$bn_av        = $bn_author_id > 0 ? (string) get_avatar_url( $bn_author_id, array( 'size' => 40 ) ) : '';
$bn_atone     = bn_explore_tone( $bn_author_id, $bn_palette );

// With reactions switched off the count is not shown, as on the feed card. Zero
// here is enough: every card variant below prints it only when above zero.
$bn_reactions = buddynext_feature_enabled( 'reactions' ) ? (int) ( $bn_post['reaction_count'] ?? 0 ) : 0;
$bn_comments  = (int) ( $bn_post['comment_count'] ?? 0 );
$bn_shares    = (int) ( $bn_post['share_count'] ?? 0 );
$bn_created   = (string) ( $bn_post['created_at'] ?? '' );
$bn_plain     = trim( buddynext_member_text( 'post', (int) ( $bn_post['id'] ?? 0 ), (string) ( $bn_post['content'] ?? '' ) ) );

// Generated posts (a synced Jetonomy topic, an integration card) carry the real
// headline in link_meta['title'] while content is just the activity verb
// ("started a discussion"), so that title leads. A post a member wrote leads
// with their own words, as Facebook and LinkedIn do: a link preview they attached
// is what they are talking about, not their headline. Its title stands in only
// for a bare-URL post with no words of its own.
$bn_link_meta = $bn_post['link_meta'] ?? null;
if ( is_string( $bn_link_meta ) && '' !== $bn_link_meta ) {
	$bn_link_meta = json_decode( $bn_link_meta, true );
}
$bn_link_title = is_array( $bn_link_meta ) ? trim( (string) ( $bn_link_meta['title'] ?? '' ) ) : '';
$bn_link_desc  = is_array( $bn_link_meta ) ? trim( (string) ( $bn_link_meta['description'] ?? '' ) ) : '';
$bn_own_words  = in_array( (string) ( $bn_post['type'] ?? 'text' ), array( 'text', 'photo', 'link', 'poll', 'file', 'announcement' ), true )
	&& '' !== trim( (string) preg_replace( '#https?://\S+#i', '', $bn_plain ) );
$bn_headline   = ( $bn_own_words || '' === $bn_link_title ) ? $bn_plain : $bn_link_title;
// Body excerpt: prefer a real link/discussion excerpt, else the post content
// (but never the bare activity verb that link posts store as content).
$bn_excerpt = '' !== $bn_link_desc ? $bn_link_desc : ( '' !== $bn_link_title ? '' : $bn_plain );

// Kicker: first hashtag if present, else generic.
$bn_kicker = '';
if ( ! empty( $bn_card['hashtag'] ) ) {
	$bn_kicker = '#' . ltrim( (string) $bn_card['hashtag'], '#' );
}

// Locked for this viewer (redacted above by members_only_view, as the post card
// and the REST feed are): headline from the teaser, a members-only kicker. The
// card still links to the post, whose page carries the full join/log-in prompt.
if ( ! empty( $bn_post['is_locked'] ) ) {
	$bn_headline = '' !== $bn_plain ? $bn_plain : __( 'This post is for members.', 'buddynext' );
	$bn_excerpt  = '';
	$bn_kicker   = __( 'Members only', 'buddynext' )
		. ( ! empty( $bn_post['members_only_cta']['label'] ) ? ' · ' . (string) $bn_post['members_only_cta']['label'] : '' );
}

/**
 * Render the shared byline foot (avatar · name · stats). The name gets the row;
 * no Follow button here — discovery cards link through instead.
 *
 * @param string $av    Avatar URL.
 * @param string $tone  Tone slug.
 * @param string $name  Author display name.
 * @param string $url   Author profile URL.
 * @param int    $likes Reaction count.
 * @param int    $cmts  Comment count.
 * @return void
 */
$bn_render_foot = static function ( string $av, string $tone, string $name, string $url, int $likes, int $cmts ): void {
	?>
	<div class="ec-foot">
		<a class="ec-foot-author" href="<?php echo esc_url( $url ); ?>">
			<span class="bn-avatar" data-size="xs" data-tone="<?php echo esc_attr( $tone ); ?>">
				<?php if ( '' !== $av ) : ?>
					<img src="<?php echo esc_url( $av ); ?>" alt="" width="22" height="22" loading="lazy" decoding="async">
				<?php else : ?>
					<?php echo esc_html( \BuddyNext\Support\Text::upper( mb_substr( $name, 0, 1 ) ) ); ?>
				<?php endif; ?>
			</span>
			<span class="name"><?php echo esc_html( $name ); ?></span>
		</a>
		<span class="stats">
			<?php if ( $likes > 0 ) : ?>
				<span title="<?php esc_attr_e( 'Reactions', 'buddynext' ); ?>"><?php buddynext_icon( 'heart' ); ?><?php echo esc_html( number_format_i18n( $likes ) ); ?></span>
			<?php endif; ?>
			<?php if ( $cmts > 0 ) : ?>
				<span title="<?php esc_attr_e( 'Comments', 'buddynext' ); ?>"><?php buddynext_icon( 'message-circle' ); ?><?php echo esc_html( number_format_i18n( $cmts ) ); ?></span>
			<?php endif; ?>
		</span>
	</div>
	<?php
};

// ── post-poll: recognizable poll card (question + Vote call-to-action) ───────
// Polls previously fell through to the plain post-text card, so a member could
// not tell a poll from any other text post on Explore. The poll kicker + glyph
// make it identifiable; the whole card and the footer CTA click through to the
// post where the member can vote.
if ( 'post-poll' === $bn_kind ) :
	$bn_poll_options = $bn_post['poll_options'] ?? array();
	$bn_poll_count   = is_array( $bn_poll_options ) ? count( $bn_poll_options ) : 0;
	$bn_poll_q       = '' !== $bn_headline ? $bn_headline : __( 'Community poll', 'buddynext' );
	?>
	<article class="ec-card is-poll" data-kind="post-poll">
		<a class="ec-body" href="<?php echo esc_url( $bn_purl ); ?>">
			<div class="ec-kicker ec-kicker--poll">
				<span class="ec-poll-glyph" aria-hidden="true"><?php buddynext_icon( 'bar-chart-2' ); ?></span>
				<?php
				echo '' !== $bn_kicker
					/* translators: %s: poll category/context label */
					? esc_html( sprintf( __( 'Poll · %s', 'buddynext' ), $bn_kicker ) )
					: esc_html__( 'Poll', 'buddynext' );
				?>
			</div>
			<div class="ec-title"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_poll_q, 18, '…' ) ); ?></div>
			<?php if ( $bn_poll_count > 0 ) : ?>
				<div class="ec-poll-meta">
					<?php
					/* translators: %s: formatted number of poll options. */
					echo esc_html( sprintf( _n( '%s option', '%s options', $bn_poll_count, 'buddynext' ), number_format_i18n( $bn_poll_count ) ) );
					?>
				</div>
			<?php endif; ?>
		</a>
		<div class="ec-foot ec-foot--poll">
			<a class="ec-poll-vote" href="<?php echo esc_url( $bn_purl ); ?>">
				<?php buddynext_icon( 'bar-chart-2' ); ?>
				<?php esc_html_e( 'Vote', 'buddynext' ); ?>
			</a>
			<span class="stats">
				<?php if ( $bn_reactions > 0 ) : ?>
					<span title="<?php esc_attr_e( 'Reactions', 'buddynext' ); ?>"><?php buddynext_icon( 'heart' ); ?><?php echo esc_html( number_format_i18n( $bn_reactions ) ); ?></span>
				<?php endif; ?>
				<?php if ( $bn_comments > 0 ) : ?>
					<span title="<?php esc_attr_e( 'Comments', 'buddynext' ); ?>"><?php buddynext_icon( 'message-circle' ); ?><?php echo esc_html( number_format_i18n( $bn_comments ) ); ?></span>
				<?php endif; ?>
			</span>
		</div>
	</article>
	<?php
	return;
endif;

// ── post-forum: tinted, taller discussion/thread card ───────────────────────
if ( 'post-forum' === $bn_kind ) :
	// A discussion opens the forum's topic page, as the feed card does: the stored link, confirmed by the bridge that
	// owns it (buddynext_discussion_card_url, documented in parts/post-body.php). '' means the topic is gone.
	$bn_fc_url  = trim( (string) ( $bn_post['link_url'] ?? ( is_array( $bn_link_meta ) ? ( $bn_link_meta['url'] ?? '' ) : '' ) ) );
	$bn_fc_href = '' !== $bn_fc_url ? (string) apply_filters( 'buddynext_discussion_card_url', $bn_fc_url, is_array( $bn_link_meta ) ? $bn_link_meta : array() ) : $bn_purl;
	if ( '' === $bn_fc_href ) :
		?>
	<article class="ec-card is-forum span-tall is-unavailable" data-kind="post-forum">
		<div class="ec-body">
			<div class="ec-kicker ec-kicker--block">
				<?php buddynext_icon( 'message-circle' ); ?>
				<span><?php esc_html_e( 'Discussion', 'buddynext' ); ?></span>
			</div>
			<div class="ec-title"><?php esc_html_e( 'This discussion is no longer available.', 'buddynext' ); ?></div>
		</div>
	</article>
		<?php
		return;
	endif;
	?>
	<article class="ec-card is-forum span-tall" data-kind="post-forum">
		<a class="ec-body" href="<?php echo esc_url( $bn_fc_href ); ?>">
			<div class="ec-kicker ec-kicker--block">
				<?php buddynext_icon( 'message-circle' ); ?>
				<span><?php esc_html_e( 'Discussion', 'buddynext' ); ?></span>
			</div>
			<div class="ec-title"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_headline, 16, '…' ) ); ?></div>
			<?php if ( '' !== $bn_excerpt ) : ?>
				<div class="ec-text"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_excerpt, 28, '…' ) ); ?></div>
			<?php endif; ?>
			<div class="ec-thread-meta">
				<span><?php buddynext_icon( 'user' ); ?><?php echo esc_html( $bn_aname ); ?></span>
				<?php if ( $bn_comments > 0 ) : ?>
					<span>
						<?php buddynext_icon( 'message-circle' ); ?>
						<?php
						/* translators: %s: formatted reply count. */
						echo esc_html( sprintf( _n( '%s reply', '%s replies', $bn_comments, 'buddynext' ), number_format_i18n( $bn_comments ) ) );
						?>
					</span>
				<?php endif; ?>
				<?php if ( '' !== $bn_created ) : ?>
					<span><?php buddynext_icon( 'clock' ); ?><?php echo esc_html( buddynext_time_ago( $bn_created ) ); ?></span>
				<?php endif; ?>
			</div>
		</a>
		<div class="ec-foot ec-foot--forum">
			<a class="ec-open-thread" href="<?php echo esc_url( $bn_fc_href ); ?>">
				<?php esc_html_e( 'Open topic', 'buddynext' ); ?>
				<span aria-hidden="true">&rarr;</span>
			</a>
		</div>
	</article>
	<?php
	return;
endif;

// ── post-article: a published article (cover + headline + excerpt) ──────────
if ( 'post-article' === $bn_kind ) :
	$bn_art_cover = is_array( $bn_link_meta )
		? trim( (string) ( $bn_link_meta['thumbnail'] ?? $bn_link_meta['image'] ?? '' ) )
		: '';
	$bn_art_url   = is_array( $bn_link_meta ) ? trim( (string) ( $bn_link_meta['url'] ?? '' ) ) : '';
	// The article itself is the destination; the card is only how it is
	// announced, so every link here goes to the piece rather than the activity.
	$bn_art_href  = '' !== $bn_art_url ? $bn_art_url : $bn_purl;
	$bn_art_title = '' !== $bn_link_title ? $bn_link_title : $bn_headline;
	$bn_art_tone  = bn_explore_tone( $bn_pid, $bn_palette );
	?>
	<article class="ec-card is-article" data-kind="post-article">
		<a class="ec-img" href="<?php echo esc_url( $bn_art_href ); ?>" data-tone="<?php echo esc_attr( $bn_art_tone ); ?>">
			<?php if ( '' !== $bn_art_cover ) : ?>
				<img src="<?php echo esc_url( $bn_art_cover ); ?>" alt="<?php echo esc_attr( $bn_art_title ); ?>" loading="lazy" decoding="async">
			<?php else : ?>
				<span class="ec-img-glyph" aria-hidden="true"><?php buddynext_icon( 'file-text' ); ?></span>
			<?php endif; ?>
		</a>
		<div class="ec-body">
			<div class="ec-kicker ec-kicker--block">
				<?php buddynext_icon( 'file-text' ); ?>
				<span><?php esc_html_e( 'Article', 'buddynext' ); ?></span>
			</div>
			<?php if ( '' !== $bn_art_title ) : ?>
				<a class="ec-title" href="<?php echo esc_url( $bn_art_href ); ?>"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_art_title, 14, '…' ) ); ?></a>
			<?php endif; ?>
			<?php if ( '' !== $bn_link_desc ) : ?>
				<p class="ec-excerpt"><?php echo esc_html( wp_trim_words( $bn_link_desc, 20, '…' ) ); ?></p>
			<?php endif; ?>
			<?php $bn_render_foot( $bn_av, $bn_atone, $bn_aname, $bn_aurl, $bn_reactions, $bn_comments ); ?>
		</div>
	</article>
	<?php
	return;
endif;

// ── post-integration: a typed bridge card (event, job, listing, course, badge, ─
// media, document, open to work). Same data and label as its feed card, read
// from IntegrationActivity::card_types(). Links out to the partner page, like the
// feed card. A locked post falls through to the members-only text teaser.
if ( 'post-integration' === $bn_kind && empty( $bn_post['is_locked'] ) ) :
	$bn_ic_type = (string) ( $bn_post['type'] ?? '' );
	$bn_ic_def  = \BuddyNext\Feed\IntegrationActivity::card_types()[ $bn_ic_type ] ?? array(
		'label' => '',
		'icon'  => 'link',
	);
	/**
	 * Filter the stored card details an integration card shows on Explore, per
	 * viewer. A bridge that resolves details at render time (WPMediaVerse resolves
	 * the media's title and cover, gated by the viewer's access) answers here.
	 *
	 * @since 1.2.6
	 *
	 * @param array<string,mixed> $meta Stored link_meta (url, title, description, image, ...).
	 * @param string              $type Post type, e.g. 'event'.
	 */
	$bn_ic_meta  = (array) apply_filters( 'buddynext_integration_card_preview', is_array( $bn_link_meta ) ? $bn_link_meta : array(), $bn_ic_type );
	$bn_ic_cover = '';
	foreach ( array( 'thumb', 'thumbnail', 'image' ) as $bn_ic_key ) {
		$bn_ic_cover = trim( (string) ( $bn_ic_meta[ $bn_ic_key ] ?? '' ) );
		if ( '' !== $bn_ic_cover ) {
			break;
		}
	}
	// A text-only type (a job) never shows a picture, even from a card stored with one.
	if ( \BuddyNext\Feed\IntegrationActivity::is_text_only( $bn_ic_type ) ) {
		$bn_ic_cover = '';
	}
	$bn_ic_href  = trim( (string) ( $bn_ic_meta['url'] ?? '' ) );
	$bn_ic_href  = '' !== $bn_ic_href ? $bn_ic_href : $bn_purl;
	$bn_ic_title = trim( (string) ( $bn_ic_meta['title'] ?? '' ) );
	$bn_ic_title = '' !== $bn_ic_title ? $bn_ic_title : $bn_plain;
	// The member's own words ("scheduled an event", "is open to work"), unless they
	// are already the title.
	$bn_ic_lead  = ( '' !== $bn_plain && $bn_plain !== $bn_ic_title ) ? $bn_plain : '';
	$bn_ic_desc  = trim( (string) ( $bn_ic_meta['description'] ?? '' ) );
	$bn_ic_month = trim( (string) ( $bn_ic_meta['month'] ?? '' ) );
	$bn_ic_day   = trim( (string) ( $bn_ic_meta['day'] ?? '' ) );
	// The calendar tile already says the date; the line under the title then
	// only adds the place.
	$bn_ic_facts = array_filter(
		array(
			( '' === $bn_ic_month || '' === $bn_ic_day ) ? trim( (string) ( $bn_ic_meta['date_label'] ?? '' ) ) : '',
			trim( (string) ( $bn_ic_meta['city'] ?? '' ) ),
		)
	);
	// A teaser (a Space members event this viewer may not open): date, the Space and one join action, nothing else.
	$bn_ic_teaser = ! empty( $bn_ic_meta['teaser'] ) && 'event' === $bn_ic_type;
	if ( $bn_ic_teaser ) {
		$bn_ic_cover = '';
		$bn_ic_desc  = '';
		$bn_ic_lead  = '';
		$bn_ic_facts = array_filter(
			array(
				trim( implode( ' · ', array_filter( array( trim( (string) ( $bn_ic_meta['date_label'] ?? '' ) ), trim( (string) ( $bn_ic_meta['time_label'] ?? '' ) ) ) ) ) ),
			)
		);
	}
	?>
	<article class="ec-card is-integration<?php echo '' !== $bn_ic_cover ? ' has-cover' : ''; ?>" data-kind="post-integration" data-type="<?php echo esc_attr( $bn_ic_type ); ?>">
		<?php if ( '' !== $bn_ic_cover ) : ?>
			<a class="ec-img" href="<?php echo esc_url( $bn_ic_href ); ?>" tabindex="-1" aria-hidden="true">
				<img src="<?php echo esc_url( $bn_ic_cover ); ?>" alt="" loading="lazy" decoding="async">
			</a>
		<?php endif; ?>
		<div class="ec-body">
			<div class="ec-kicker ec-kicker--block">
				<?php buddynext_icon( $bn_ic_def['icon'] ); ?>
				<span><?php echo esc_html( '' !== $bn_ic_def['label'] ? $bn_ic_def['label'] : __( 'Post', 'buddynext' ) ); ?></span>
			</div>
			<?php if ( '' !== $bn_ic_lead ) : ?>
				<p class="ec-lead"><?php echo buddynext_text_to_html( $bn_ic_lead ); ?></p>
			<?php endif; ?>
			<div class="ec-integration-head">
				<?php if ( '' !== $bn_ic_month && '' !== $bn_ic_day ) : ?>
					<span class="ec-date" aria-hidden="true">
						<span class="ec-date__m"><?php echo esc_html( $bn_ic_month ); ?></span>
						<span class="ec-date__d"><?php echo esc_html( $bn_ic_day ); ?></span>
					</span>
				<?php endif; ?>
				<?php if ( '' !== $bn_ic_title ) : ?>
					<a class="ec-title" href="<?php echo esc_url( $bn_ic_href ); ?>"><?php echo esc_html( buddynext_trim_words( $bn_ic_title, 14, '…' ) ); ?></a>
				<?php endif; ?>
			</div>
			<?php if ( $bn_ic_facts ) : ?>
				<p class="ec-facts"><?php echo esc_html( implode( ' · ', $bn_ic_facts ) ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $bn_ic_desc ) : ?>
				<p class="ec-excerpt"><?php echo esc_html( wp_trim_words( $bn_ic_desc, 20, '…' ) ); ?></p>
			<?php endif; ?>
			<?php if ( $bn_ic_teaser ) : ?>
				<?php if ( '' !== trim( (string) ( $bn_ic_meta['space']['name'] ?? '' ) ) ) : ?>
					<p class="ec-facts"><?php echo esc_html( trim( (string) $bn_ic_meta['space']['name'] ) ); ?></p>
				<?php endif; ?>
				<p class="ec-facts"><span class="ec-chip"><?php esc_html_e( 'Space members', 'buddynext' ); ?></span></p>
				<div class="ec-teaser-action">
					<?php buddynext_get_template( 'parts/event-teaser-action.php', array( 'teaser' => $bn_ic_meta ) ); ?>
				</div>
			<?php endif; ?>
			<?php $bn_render_foot( $bn_av, $bn_atone, $bn_aname, $bn_aurl, $bn_reactions, $bn_comments ); ?>
		</div>
	</article>
	<?php
	return;
endif;

// ── post-media: image / video / audio card (typed cover + caption) ──────────
if ( 'post-media' === $bn_kind ) :
	$bn_cover = '';
	$bn_alt   = '';
	$bn_mtype = 'image';
	$bn_mheld = false;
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
			// A poster/thumbnail is the only valid <img> src. For an image the file
			// URL is itself an image, so it is a fine fallback; for video/audio the
			// file URL is NOT an image — putting it in <img> is the broken-tile bug,
			// so those fall through to the typed glyph unless a real thumb exists.
			if ( '' !== (string) $bn_desc['thumb'] ) {
				$bn_cover = (string) $bn_desc['thumb'];
			} elseif ( 'image' === $bn_mtype ) {
				$bn_cover = (string) $bn_desc['url'];
			}
		}
	}
	$bn_mtone = bn_explore_tone( $bn_pid, $bn_palette );
	// Typed kicker label + fallback glyph so an audio/video post never reads "Photo"
	// or paints a broken image.
	if ( 'audio' === $bn_mtype ) {
		$bn_mlabel = __( 'Audio', 'buddynext' );
		$bn_mglyph = 'music';
	} elseif ( 'video' === $bn_mtype ) {
		$bn_mlabel = __( 'Video', 'buddynext' );
		$bn_mglyph = 'play';
	} else {
		$bn_mlabel = __( 'Photo', 'buddynext' );
		$bn_mglyph = 'image';
	}
	$bn_mkicker = '' !== $bn_kicker ? $bn_mlabel . ' · ' . $bn_kicker : $bn_mlabel;
	?>
	<article class="ec-card is-media" data-kind="post-media" data-media-type="<?php echo esc_attr( $bn_mtype ); ?>">
		<a class="ec-img" href="<?php echo esc_url( $bn_purl ); ?>" data-tone="<?php echo esc_attr( $bn_mtone ); ?>">
			<?php if ( '' !== $bn_cover ) : ?>
				<img src="<?php echo esc_url( $bn_cover ); ?>" alt="<?php echo esc_attr( $bn_alt ); ?>" loading="lazy" decoding="async">
				<?php if ( 'video' === $bn_mtype ) : ?>
					<span class="ec-img-play" aria-hidden="true"><?php buddynext_icon( 'play' ); ?></span>
				<?php endif; ?>
				<?php echo $bn_mheld ? \BuddyNext\Media\MediaRenderer::held_label( true ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- held_label() escapes its text and returns kses-sanitized SVG. ?>
			<?php else : ?>
				<span class="ec-img-glyph" aria-hidden="true"><?php buddynext_icon( $bn_mglyph ); ?></span>
			<?php endif; ?>
		</a>
		<div class="ec-body">
			<div class="ec-kicker"><?php echo esc_html( $bn_mkicker ); ?></div>
			<?php if ( '' !== $bn_headline ) : ?>
				<a class="ec-title" href="<?php echo esc_url( $bn_purl ); ?>"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_headline, 16, '…' ) ); ?></a>
			<?php endif; ?>
			<?php $bn_render_foot( $bn_av, $bn_atone, $bn_aname, $bn_aurl, $bn_reactions, $bn_comments ); ?>
		</div>
	</article>
	<?php
	return;
endif;

// ── post-text: plain text/link card (default) ───────────────────────────────
?>
<article class="ec-card is-text" data-kind="post-text">
	<a class="ec-body" href="<?php echo esc_url( $bn_purl ); ?>">
		<div class="ec-kicker">
			<?php
			echo '' !== $bn_kicker
				/* translators: %s: hashtag. */
				? esc_html( sprintf( __( 'Post · %s', 'buddynext' ), $bn_kicker ) )
				: esc_html__( 'Post', 'buddynext' );
			?>
		</div>
		<div class="ec-title"><?php echo buddynext_text_to_html( buddynext_trim_words( $bn_headline, 24, '…' ) ); ?></div>
	</a>
	<?php $bn_render_foot( $bn_av, $bn_atone, $bn_aname, $bn_aurl, $bn_reactions, $bn_comments ); ?>
</article>
<?php
// End of explore-card.
