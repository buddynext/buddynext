<?php
/**
 * BuddyNext template part: profile people panel (followers / following / connections).
 *
 * The registry content seam for the three profile relationship tabs. One
 * parameterized panel — owner-only pending-request inbox (follow OR connection),
 * then the capped member grid, then the per-relation empty state. Rendered by
 * ProfileNav's followers/following/connections `render` callables, which
 * self-fetch the rows; this part only paints the bundle it is handed (no reveal
 * wrapper — the active panel is the only one rendered).
 *
 * @package BuddyNext
 *
 * @var string      $relation     Required. 'followers' | 'following' | 'connections'.
 * @var WP_User[]   $members      Keyset page of members for the grid.
 * @var WP_User[]   $pending      Owner-only pending requests (follow or connection).
 * @var array       $pending_notes Owner-only. requester_id => note, for connection requests.
 * @var WP_User[]   $sent         Owner-only, connections tab. Pending requests the owner sent.
 * @var array       $sent_at      Owner-only. recipient_id => UTC "Y-m-d H:i:s" the request was sent.
 * @var int         $sent_total   Owner-only. COUNT(*) of the owner's pending sent requests.
 * @var int         $viewer_id    Current viewer user ID.
 * @var bool        $is_owner     Whether the viewer owns this profile.
 * @var string      $display_name Profile display name (empty states).
 * @var string|null $next_cursor  Keyset cursor for the next page, or null on the last page.
 * @var bool        $has_prev     Whether the viewer is on a page beyond the first.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_pp_relation = isset( $relation ) ? (string) $relation : 'followers';
$bn_pp_members  = isset( $members ) && is_array( $members ) ? $members : array();
$bn_pp_pending  = isset( $pending ) && is_array( $pending ) ? $pending : array();
$bn_pp_notes    = isset( $pending_notes ) && is_array( $pending_notes ) ? $pending_notes : array();
$bn_pp_sent     = isset( $sent ) && is_array( $sent ) ? $sent : array();
$bn_pp_sent_at  = isset( $sent_at ) && is_array( $sent_at ) ? $sent_at : array();
$bn_pp_sent_n   = isset( $sent_total ) ? (int) $sent_total : 0;
$bn_pp_viewer   = isset( $viewer_id ) ? (int) $viewer_id : 0;
$bn_pp_is_owner = ! empty( $is_owner );
$bn_pp_name     = isset( $display_name ) ? (string) $display_name : '';
$bn_pp_next     = isset( $next_cursor ) && '' !== (string) $next_cursor ? (string) $next_cursor : null;
$bn_pp_has_prev = ! empty( $has_prev );

// Pending requests are connection-style only for the connections tab; followers
// use the follow-request store. Following has no inbox.
$bn_pp_is_conn = 'connections' === $bn_pp_relation;

if ( ! empty( $bn_pp_pending ) && 'following' !== $bn_pp_relation ) :
	$bn_pp_store = $bn_pp_is_conn ? 'buddynext/connection-requests' : 'buddynext/follow-requests';

	// Batch-prime mutual-connection counts + headline for the whole request list,
	// so a long pending queue (popular/private accounts) never fires a per-row
	// mutual query. Mutual counts reuse the directory's one-query self-join; the
	// headline is the batched read that honours the requester's visibility.
	$bn_pp_ids = array();
	foreach ( $bn_pp_pending as $bn_pp_u ) {
		if ( $bn_pp_u instanceof WP_User ) {
			$bn_pp_ids[] = (int) $bn_pp_u->ID;
		}
	}
	$bn_pp_ids    = array_values( array_unique( array_filter( $bn_pp_ids ) ) );
	$bn_pp_mutual = array();
	if ( $bn_pp_viewer > 0 && ! empty( $bn_pp_ids ) && function_exists( 'buddynext_service' ) ) {
		$bn_pp_mutual = buddynext_service( 'connections' )->mutual_ids_for( $bn_pp_viewer, $bn_pp_ids );
		update_meta_cache( 'user', $bn_pp_ids );
	}
	$bn_pp_identity = buddynext_service( 'profiles' )->card_identity_for( $bn_pp_viewer, $bn_pp_ids );
	?>
	<?php
	// The section is the Interactivity region and holds the pending count; each
	// row's context inherits from it, so a row's accept/decline decrements the
	// shared count and the section hides itself when the last row is handled.
	?>
	<section id="bn-requests" class="bn-follow-requests" data-wp-interactive="<?php echo esc_attr( $bn_pp_store ); ?>" data-wp-context='<?php echo esc_attr( (string) wp_json_encode( array( 'pending' => count( $bn_pp_pending ) ) ) ); ?>' data-wp-bind--hidden="state.sectionHidden" aria-label="<?php echo $bn_pp_is_conn ? esc_attr__( 'Pending connection requests', 'buddynext' ) : esc_attr__( 'Pending follow requests', 'buddynext' ); ?>">
		<header class="bn-follow-requests__head">
			<h3 class="bn-follow-requests__title">
				<?php
				// A count-neutral heading: the badge changes live as requests are
				// handled, and a pluralized label would go stale beside it.
				printf(
					'%s <span class="bn-follow-requests__count" data-wp-text="context.pending">%d</span>',
					$bn_pp_is_conn
						? esc_html__( 'Connection requests', 'buddynext' )
						: esc_html__( 'Pending requests', 'buddynext' ),
					(int) count( $bn_pp_pending )
				);
				?>
			</h3>
			<p class="bn-follow-requests__sub">
				<?php
				echo $bn_pp_is_conn
					? esc_html__( 'People who want to connect with you. Accept to connect.', 'buddynext' )
					: esc_html__( 'Your account is private. Approve who can follow you.', 'buddynext' );
				?>
			</p>
		</header>
		<ul class="bn-follow-requests__list" role="list">
			<?php
			foreach ( $bn_pp_pending as $bn_pp_req ) :
				if ( ! $bn_pp_req instanceof WP_User ) {
					continue;
				}
				$bn_pp_rid  = (int) $bn_pp_req->ID;
				$bn_pp_rurl = \BuddyNext\Core\PageRouter::profile_url( $bn_pp_rid );
				$bn_pp_ctx  = wp_json_encode(
					$bn_pp_is_conn
						? array(
							'requesterId' => $bn_pp_rid,
							'targetName'  => \BuddyNext\Core\PageRouter::member_handle( $bn_pp_rid ),
							'hidden'      => false,
							'busy'        => false,
							'restUrl'     => rest_url( 'buddynext/v1' ),
							'nonce'       => wp_create_nonce( 'wp_rest' ),
						)
						: array(
							'followerId' => $bn_pp_rid,
							'targetName' => \BuddyNext\Core\PageRouter::member_handle( $bn_pp_rid ),
							'hidden'     => false,
							'busy'       => false,
							'restUrl'    => rest_url( 'buddynext/v1' ),
							'nonce'      => wp_create_nonce( 'wp_rest' ),
						)
				);
				?>
				<li class="bn-follow-requests__row" data-wp-key="request-<?php echo absint( $bn_pp_rid ); ?>" data-wp-context='<?php echo esc_attr( (string) $bn_pp_ctx ); ?>' data-wp-bind--hidden="state.rowHidden">
					<a href="<?php echo esc_url( $bn_pp_rurl ); ?>" class="bn-follow-requests__avatar" aria-hidden="true" tabindex="-1">
						<img src="<?php echo esc_url( get_avatar_url( $bn_pp_rid, array( 'size' => 96 ) ) ); ?>" alt="" loading="lazy" />
					</a>
					<div class="bn-follow-requests__id">
						<a href="<?php echo esc_url( $bn_pp_rurl ); ?>" class="bn-follow-requests__name"><?php echo esc_html( $bn_pp_req->display_name ); ?></a>
						<span class="bn-follow-requests__handle"><bdi dir="ltr">@<?php echo esc_html( \BuddyNext\Core\PageRouter::member_handle( $bn_pp_rid ) ); ?></bdi></span>
						<?php
						$bn_pp_headline = (string) ( $bn_pp_identity[ $bn_pp_rid ]['headline'] ?? '' );
						if ( '' !== $bn_pp_headline ) :
							?>
							<span class="bn-follow-requests__headline"><?php echo esc_html( $bn_pp_headline ); ?></span>
						<?php endif; ?>
						<?php
						$bn_pp_mc = isset( $bn_pp_mutual[ $bn_pp_rid ] ) ? count( (array) $bn_pp_mutual[ $bn_pp_rid ] ) : 0;
						if ( $bn_pp_mc > 0 ) :
							?>
							<span class="bn-follow-requests__mutual">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: number of mutual connections */
										_n( '%d mutual connection', '%d mutual connections', $bn_pp_mc, 'buddynext' ),
										$bn_pp_mc
									)
								);
								?>
							</span>
						<?php endif; ?>
						<?php
						// The note the requester wrote with their request. This is the
						// surface it is meant for — the owner reads it here, next to
						// Accept/Decline, rather than having to find it somewhere else
						// (Basecamp 10244757451). Blockquote because it is someone
						// else's words, not our copy.
						$bn_pp_note = isset( $bn_pp_notes[ $bn_pp_rid ] ) ? trim( (string) $bn_pp_notes[ $bn_pp_rid ] ) : '';
						if ( '' !== $bn_pp_note ) :
							?>
							<blockquote class="bn-follow-requests__note"><?php echo esc_html( $bn_pp_note ); ?></blockquote>
						<?php endif; ?>
					</div>
					<div class="bn-follow-requests__actions">
						<?php if ( $bn_pp_is_conn ) : ?>
							<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-wp-on--click="actions.decline"><?php esc_html_e( 'Decline', 'buddynext' ); ?></button>
							<button type="button" class="bn-btn" data-variant="primary" data-size="sm" data-wp-on--click="actions.accept"><?php esc_html_e( 'Accept', 'buddynext' ); ?></button>
						<?php else : ?>
							<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-wp-on--click="actions.reject"><?php esc_html_e( 'Decline', 'buddynext' ); ?></button>
							<button type="button" class="bn-btn" data-variant="primary" data-size="sm" data-wp-on--click="actions.approve"><?php esc_html_e( 'Approve', 'buddynext' ); ?></button>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>

<?php
// Requests the owner sent that are still waiting, each with Cancel (DELETE
// /users/{id}/connect behind a confirm). Same row grammar as the inbox above;
// a cancelled row hides and the section goes once the last one is cancelled.
if ( ! empty( $bn_pp_sent ) && $bn_pp_is_conn ) :
	\BuddyNext\Profile\AvatarService::prime( wp_list_pluck( $bn_pp_sent, 'ID' ) );
	// The badge counts every pending request (COUNT(*)), not just the rows shown.
	$bn_pp_sent_n = max( $bn_pp_sent_n, count( $bn_pp_sent ) );
	?>
	<section id="bn-sent-requests" class="bn-follow-requests bn-follow-requests--sent" data-wp-interactive="buddynext/connection-requests" data-wp-context='<?php echo esc_attr( (string) wp_json_encode( array( 'pending' => $bn_pp_sent_n ) ) ); ?>' data-wp-bind--hidden="state.sectionHidden" aria-label="<?php esc_attr_e( 'Connection requests you sent', 'buddynext' ); ?>">
		<header class="bn-follow-requests__head">
			<h3 class="bn-follow-requests__title">
				<?php
				printf(
					'%s <span class="bn-follow-requests__count" data-wp-text="context.pending">%d</span>',
					esc_html__( 'Sent requests', 'buddynext' ),
					(int) $bn_pp_sent_n
				);
				?>
			</h3>
			<p class="bn-follow-requests__sub"><?php esc_html_e( 'Waiting for them to accept. You can cancel a request at any time.', 'buddynext' ); ?></p>
		</header>
		<ul class="bn-follow-requests__list" role="list">
			<?php
			foreach ( $bn_pp_sent as $bn_pp_to ) :
				if ( ! $bn_pp_to instanceof WP_User ) {
					continue;
				}
				$bn_pp_tid     = (int) $bn_pp_to->ID;
				$bn_pp_turl    = \BuddyNext\Core\PageRouter::profile_url( $bn_pp_tid );
				$bn_pp_thandle = \BuddyNext\Core\PageRouter::member_handle( $bn_pp_tid );
				$bn_pp_when    = \BuddyNext\Core\Dates::relative( (string) ( $bn_pp_sent_at[ $bn_pp_tid ] ?? '' ) );
				?>
				<li class="bn-follow-requests__row" data-wp-key="sent-<?php echo absint( $bn_pp_tid ); ?>" data-wp-context='
				<?php
				echo esc_attr(
					(string) wp_json_encode(
						array(
							'recipientId' => $bn_pp_tid,
							'targetName'  => $bn_pp_thandle,
							'hidden'      => false,
							'busy'        => false,
						)
					)
				);
				?>
																		' data-wp-bind--hidden="state.rowHidden">
					<a href="<?php echo esc_url( $bn_pp_turl ); ?>" class="bn-follow-requests__avatar" aria-hidden="true" tabindex="-1">
						<img src="<?php echo esc_url( get_avatar_url( $bn_pp_tid, array( 'size' => 96 ) ) ); ?>" alt="" loading="lazy" />
					</a>
					<div class="bn-follow-requests__id">
						<a href="<?php echo esc_url( $bn_pp_turl ); ?>" class="bn-follow-requests__name"><?php echo esc_html( $bn_pp_to->display_name ); ?></a>
						<span class="bn-follow-requests__handle"><bdi dir="ltr">@<?php echo esc_html( $bn_pp_thandle ); ?></bdi></span>
						<?php if ( '' !== $bn_pp_when ) : ?>
							<span class="bn-follow-requests__mutual">
								<?php
								/* translators: %s: how long ago the request was sent, e.g. "2 days ago". */
								echo esc_html( sprintf( __( 'Sent %s', 'buddynext' ), $bn_pp_when ) );
								?>
							</span>
						<?php endif; ?>
					</div>
					<div class="bn-follow-requests__actions">
						<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-wp-on--click="actions.cancel" data-wp-bind--disabled="context.busy" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: member display name. */ __( 'Cancel your request to %s', 'buddynext' ), $bn_pp_to->display_name ) ); ?>"><?php esc_html_e( 'Cancel request', 'buddynext' ); ?></button>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>

<?php
// The owner's list is a router region: accepting or approving a request re-renders
// it from the server (follow-store.js refreshPeopleList), so the new person shows
// with live Follow / Connect buttons instead of a stale empty state. A tab the
// owner hid opens only while requests wait (NavOverrides), so after the last
// answer the same address is a 404: data-bn-route-only skips that refresh.
if ( $bn_pp_is_owner ) :
	$bn_pp_route_only = ( new \BuddyNext\Nav\NavOverrides() )->is_hidden( $bn_pp_relation, 'profile' );
	?>
	<div data-wp-interactive="buddynext/connection-requests" data-wp-router-region="buddynext/profile-people"<?php echo $bn_pp_route_only ? ' data-bn-route-only' : ''; ?>>
<?php endif; ?>
<?php if ( ! empty( $bn_pp_members ) ) : ?>
	<?php
	buddynext_get_template(
		'parts/member-grid.php',
		array(
			'members'   => $bn_pp_members,
			'viewer_id' => $bn_pp_viewer,
		)
	);
	?>
<?php else : ?>
	<div class="bn-empty-state">
		<div class="bn-empty-icon" aria-hidden="true">
			<?php buddynext_icon( 'following' === $bn_pp_relation ? 'user-plus' : 'users' ); ?>
		</div>
		<div class="bn-empty-title">
			<?php
			if ( 'followers' === $bn_pp_relation ) {
				echo esc_html(
					$bn_pp_is_owner
						? __( 'No followers yet', 'buddynext' )
						: sprintf( /* translators: %s: member display name. */ __( '%s has no followers yet.', 'buddynext' ), $bn_pp_name )
				);
			} elseif ( 'following' === $bn_pp_relation ) {
				echo esc_html(
					$bn_pp_is_owner
						? __( 'You are not following anyone yet', 'buddynext' )
						: sprintf( /* translators: %s: member display name. */ __( '%s is not following anyone yet.', 'buddynext' ), $bn_pp_name )
				);
			} else {
				echo esc_html(
					$bn_pp_is_owner
						? __( 'No connections yet', 'buddynext' )
						: sprintf( /* translators: %s: member display name. */ __( '%s has no connections yet.', 'buddynext' ), $bn_pp_name )
				);
			}
			?>
		</div>
	</div>
<?php endif; ?>
<?php if ( $bn_pp_is_owner ) : ?>
	</div>
<?php endif; ?>

<?php
// Keyset prev/next, reusing the space-members roster model: every page is a real
// URL (?bn_after=), so a member with any number of followers is reachable through
// the pager, not just the first page. "Next" carries the opaque cursor of the last
// row on this page. "Previous" is the browser's own history (each page is a real
// URL) via the shared space-members store's goBack, with a first-page href
// fallback; it is offered only past the first page. Full-page navigation, not DOM
// append, because the member-grid cards hydrate Interactivity islands (Follow /
// Connect / kebab) that an injected fetch would leave inert.
if ( $bn_pp_has_prev || null !== $bn_pp_next ) :
	$bn_pp_base = remove_query_arg( 'bn_after' );
	?>
	<nav
		class="bn-pagination"
		data-wp-interactive="buddynext/space-members"
		data-wp-context="{}"
		aria-label="<?php echo esc_attr( sprintf( /* translators: %s: relation name (followers / following / connections). */ __( '%s pages', 'buddynext' ), $bn_pp_relation ) ); ?>"
	>
		<?php if ( $bn_pp_has_prev ) : ?>
			<a
				href="<?php echo esc_url( $bn_pp_base ); ?>"
				class="bn-page-btn"
				data-wp-on--click="actions.goBack"
			><?php buddynext_icon( 'chevron-left' ); ?> <?php esc_html_e( 'Previous', 'buddynext' ); ?></a>
		<?php endif; ?>

		<?php if ( null !== $bn_pp_next ) : ?>
			<a
				href="<?php echo esc_url( add_query_arg( 'bn_after', $bn_pp_next, $bn_pp_base ) ); ?>"
				class="bn-page-btn"
			><?php esc_html_e( 'Next', 'buddynext' ); ?> <?php buddynext_icon( 'chevron-right' ); ?></a>
		<?php endif; ?>
	</nav>
<?php endif; ?>
