<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext Recent Activity sidebar widget.
 *
 * @package BuddyNext\Widgets
 */

declare( strict_types=1 );

namespace BuddyNext\Widgets;

/**
 * Widget: Recent community activity feed.
 */
class RecentActivityWidget extends \WP_Widget {

	/**
	 * Constructor — register the widget with WordPress.
	 */
	public function __construct() {
		parent::__construct(
			'buddynext_recent_activity',
			__( 'BuddyNext: Recent Activity', 'buddynext' ),
			array(
				'description' => __( 'Displays recent site-wide community activity.', 'buddynext' ),
				'classname'   => 'buddynext-widget buddynext-recent-activity',
			)
		);
	}

	/**
	 * Render the widget front-end.
	 *
	 * @param array<string, mixed> $args     Display arguments.
	 * @param array<string, mixed> $instance Saved widget settings.
	 * @return void
	 */
	public function widget( $args, $instance ): void {
		$title = apply_filters( 'widget_title', $instance['title'] ?? __( 'Recent Activity', 'buddynext' ) );
		$limit = absint( $instance['limit'] ?? 5 );

		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $title ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		// The public feed, the same source as the Community activity block: it
		// applies post audience, Space privacy, status and hidden authors for this
		// viewer. A raw bn_posts read here listed only-me, followers-only and
		// secret-Space posts to signed-out visitors. A sidebar list is not a view,
		// so no impressions are recorded.
		$rows = buddynext_service( 'feed' )->explore_feed( null, max( 1, $limit ), 'all', false )['items'] ?? array();

		// Prime the author cache in one query so the loop's get_userdata() below
		// is not an N+1.
		$author_ids = array_map( static fn( array $r ): int => (int) $r['user_id'], (array) $rows );
		if ( ! empty( $author_ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( array_values( array_unique( $author_ids ) ) );
		}

		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No recent activity yet.', 'buddynext' ) . '</p>';
		} else {
			echo '<ul class="buddynext-activity-list">';
			foreach ( (array) $rows as $row ) {
				$author = get_userdata( (int) $row['user_id'] );
				$name   = $author ? $author->display_name : __( 'Unknown', 'buddynext' );

				// The Community activity block's rule: an integration or article card
				// stores a verb (or nothing) as content, so it reads "<name> published
				// an article: <title>" instead of a blank "<name>:". A card with no
				// words at all falls back to its title, then to "posted".
				$meta  = is_string( $row['link_meta'] ?? null ) ? json_decode( (string) $row['link_meta'], true ) : ( $row['link_meta'] ?? null );
				$title = is_array( $meta ) ? trim( (string) ( $meta['title'] ?? '' ) ) : '';
				$verb  = '' !== $title ? \BuddyNext\Feed\IntegrationActivity::action_line( (string) ( $row['type'] ?? '' ), (string) $row['content'], $title ) : '';
				$body  = buddynext_content_warning_label( (array) $row ) ?: trim( buddynext_member_text( 'post', (int) $row['id'], (string) $row['content'] ) );
				$text  = buddynext_trim_words( ( '' !== $verb || '' === $body ) ? $title : $body, 10 );
				if ( '' === $verb && '' === $text ) {
					$verb = __( 'posted', 'buddynext' );
				}

				printf(
					'<li><strong>%s</strong>%s%s</li>',
					esc_html( $name ),
					'' !== $verb ? ' ' . esc_html( $verb ) : '',
					'' !== $text ? ': ' . esc_html( $text ) : ''
				);
			}
			echo '</ul>';
		}

		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Sanitise and save widget settings.
	 *
	 * @param array<string, mixed> $new_instance New settings.
	 * @param array<string, mixed> $old_instance Old settings.
	 * @return array<string, mixed>
	 */
	public function update( $new_instance, $old_instance ): array { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return array(
			'title' => sanitize_text_field( $new_instance['title'] ?? '' ),
			'limit' => absint( $new_instance['limit'] ?? 5 ),
		);
	}

	/**
	 * Render the widget settings form.
	 *
	 * @param array<string, mixed> $instance Current settings.
	 * @return string Return value ignored by WP_Widget.
	 */
	public function form( $instance ): string {
		$title = esc_attr( $instance['title'] ?? __( 'Recent Activity', 'buddynext' ) );
		$limit = absint( $instance['limit'] ?? 5 );
		printf(
			'<p><label for="%1$s">%2$s</label>
			<input class="widefat" id="%1$s" name="%3$s" type="text" value="%4$s"></p>
			<p><label for="%5$s">%6$s</label>
			<input class="tiny-text" id="%5$s" name="%7$s" type="number" min="1" max="20" value="%8$d"></p>',
			esc_attr( $this->get_field_id( 'title' ) ),
			esc_html__( 'Title:', 'buddynext' ),
			esc_attr( $this->get_field_name( 'title' ) ),
			esc_attr( $title ),
			esc_attr( $this->get_field_id( 'limit' ) ),
			esc_html__( 'Number of items to show:', 'buddynext' ),
			esc_attr( $this->get_field_name( 'limit' ) ),
			absint( $limit )
		);
		return '';
	}
}
