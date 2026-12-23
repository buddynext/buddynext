<?php
/**
 * BuddyNext template part: search-result-section-media.
 *
 * Renders the Media result section on the search results page: section
 * header (title, "shown / total" count, optional "See all" link) followed by
 * a list of `.bn-search-row--media` cards. Each card carries the picture (an
 * icon when there is none), the title, the description and the member.
 *
 * The composer supplies the highlight helper via `highlight_fn`; the part
 * falls back to escaped plain text when it is not callable.
 *
 * Used by: templates/search/results.php.
 *
 * @package BuddyNext
 *
 * @var array    $media        Optional. Media rows (each exposes `object_id`, `title`, `content`, `author_id`, `url` and `picture`, see MediaUrlResolver::with_pictures()). Default [].
 * @var int      $viewer_id    Optional. Currently-viewing user ID. Default 0.
 * @var string   $query        Optional. Current search query. Default ''.
 * @var string   $active_type  Optional. Active type tab — drives "See all" visibility. Default 'all'.
 * @var int      $total_count  Optional. Total media matches. Default 0.
 * @var callable $highlight_fn Optional. fn( string $text, string $query ): string returning safe HTML. Default null.
 * @var array    $classes      Optional. Extra CSS classes appended to `.bn-search-section`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_search_result_section_media_before', $args )
 *   - do_action( 'buddynext_part_search_result_section_media_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_search_result_section_media_args',    array $args )
 *   - apply_filters( 'buddynext_part_search_result_section_media_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'media'        => isset( $media ) ? (array) $media : array(),
	'viewer_id'    => isset( $viewer_id ) ? (int) $viewer_id : 0,
	'query'        => isset( $query ) ? (string) $query : '',
	'active_type'  => isset( $active_type ) ? (string) $active_type : 'all',
	'total_count'  => isset( $total_count ) ? (int) $total_count : 0,
	'highlight_fn' => isset( $highlight_fn ) && is_callable( $highlight_fn ) ? $highlight_fn : null,
	'classes'      => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_search_result_section_media_args', $args );

if ( empty( $args['media'] ) ) {
	return;
}

$bn_classes = array_merge( array( 'bn-search-section' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_search_result_section_media_classes', $bn_classes, $args );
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

$bn_media        = (array) $args['media'];
$bn_query        = (string) $args['query'];
$bn_active_type  = (string) $args['active_type'];
$bn_total        = (int) $args['total_count'];
$bn_highlight_fn = $args['highlight_fn'];

do_action( 'buddynext_part_search_result_section_media_before', $args );
?>
<section class="<?php echo esc_attr( $bn_class ); ?>" aria-labelledby="bn-search-section-media">
	<header class="bn-search-section__header">
		<h2 id="bn-search-section-media" class="bn-search-section__title">
			<?php esc_html_e( 'Media', 'buddynext' ); ?>
		</h2>
		<span class="bn-search-section__count">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %1$d shown, %2$d total. */
					__( '%1$d of %2$d', 'buddynext' ),
					count( $bn_media ),
					$bn_total
				)
			);
			?>
		</span>
		<?php if ( 'all' === $bn_active_type && $bn_total > 0 ) : ?>
			<a class="bn-search-section__seeall"
				href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'q'    => $bn_query,
							'type' => 'media',
						)
					)
				);
				?>
						">
				<?php esc_html_e( 'See all', 'buddynext' ); ?>
				<span aria-hidden="true"><?php buddynext_icon( 'arrow-right' ); ?></span>
			</a>
		<?php endif; ?>
	</header>
	<div class="bn-search-results__list">
		<?php foreach ( $bn_media as $media_row ) : ?>
			<?php
			$media_user  = get_userdata( (int) $media_row->author_id );
			$media_name  = $media_user ? $media_user->display_name : __( 'Unknown', 'buddynext' );
			$media_url   = '' !== (string) ( $media_row->url ?? '' ) ? (string) $media_row->url : \BuddyNext\Core\PageRouter::post_url( (int) $media_row->object_id );
			$media_kind  = (string) ( $media_row->picture['kind'] ?? '' );
			$media_src   = (string) ( $media_row->picture['src'] ?? '' );
			$media_title = trim( (string) ( $media_row->title ?? '' ) );
			$media_text  = trim( \BuddyNext\Profile\FieldType::plain_text( (string) $media_row->content ) ); // Plain, as the title is; escaped below.
			// The indexed text of a library item starts with its title, which has its own line here.
			if ( '' !== $media_title && str_starts_with( $media_text, $media_title ) ) {
				$media_text = trim( substr( $media_text, strlen( $media_title ) ) );
			}
			// A post has no title: its own words are the link.
			if ( '' === $media_title ) {
				$media_title = $media_text;
				$media_text  = '';
			}
			$media_mark = static fn( string $text ): string => null !== $bn_highlight_fn
				? (string) call_user_func( $bn_highlight_fn, $text, $bn_query )
				: esc_html( $text );
			$media_icon = array(
				'video' => 'play',
				'audio' => 'music',
			)[ $media_kind ] ?? 'image';
			?>
			<article class="bn-card bn-search-row bn-search-row--media" data-interactive>
				<span class="bn-search-row__pic" aria-hidden="true">
					<?php if ( '' !== $media_src ) : ?>
						<img src="<?php echo esc_url( $media_src ); ?>" alt="" loading="lazy" decoding="async">
					<?php endif; ?>
					<?php if ( '' === $media_src || 'video' === $media_kind ) : ?>
						<span class="bn-search-row__pic-icon"><?php buddynext_icon( $media_icon ); ?></span>
					<?php endif; ?>
				</span>
				<span class="bn-search-row__info">
					<a class="bn-search-row__title bn-search-row__open" href="<?php echo esc_url( $media_url ); ?>">
						<span><?php echo $media_mark( $media_title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- highlight_fn returns safe HTML. ?></span>
					</a>
					<?php if ( '' !== $media_text ) : ?>
						<span class="bn-search-row__meta"><?php echo $media_mark( $media_text ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- highlight_fn returns safe HTML. ?></span>
					<?php endif; ?>
					<span class="bn-search-row__author"><?php echo esc_html( $media_name ); ?></span>
				</span>
			</article>
		<?php endforeach; ?>
	</div>
</section>
<?php
do_action( 'buddynext_part_search_result_section_media_after', $args );
