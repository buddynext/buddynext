<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext admin spaces panel.
 *
 * Provides a submenu page under the BuddyNext top-level menu for
 * listing, searching, and deleting community spaces.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Theme\Appearance;

/**
 * Admin panel for managing BuddyNext community spaces.
 */
class Spaces extends AdminPageBase {

	/**
	 * Default items per page for the spaces listing.
	 */
	private const DEFAULT_PER_PAGE = 20;

	/**
	 * Object-cache group for the by-type counts.
	 *
	 * Deliberately the SAME group SpaceService already uses for space data, rather
	 * than a new admin-only group: one cache group for spaces, not two. Nothing is
	 * double-cached — SpaceService caches individual space OBJECTS (`space_{id}`)
	 * and never a count, so this key is the only copy of the counts.
	 */
	private const CACHE_GROUP = 'buddynext_spaces';

	/**
	 * Cache key for the by-type space counts (stat tiles + filter segments).
	 */
	private const COUNTS_CACHE_KEY = 'space_type_counts';

	/**
	 * TTL for the cached counts. A backstop only — the counts are busted on every
	 * space create/update/delete, so this just bounds staleness if a write path is
	 * ever added that forgets to fire the canonical hooks.
	 */
	private const COUNTS_CACHE_TTL = 300;

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_delete_space', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_bn_archive_space', array( $this, 'handle_archive' ) );
		add_action( 'admin_post_bn_feature_space', array( $this, 'handle_feature' ) );
		add_action( 'admin_post_bn_transfer_space', array( $this, 'handle_transfer' ) );
		add_action( 'admin_post_bn_bulk_spaces', array( $this, 'handle_bulk' ) );
		add_action( 'admin_post_bn_save_space_category', array( $this, 'handle_save_category' ) );
		add_action( 'admin_post_bn_delete_space_category', array( $this, 'handle_delete_category' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Bust the cached type counts whenever the space set changes. Registered on
		// the canonical domain events (not just the admin handlers) so a space
		// created from the front end, over REST or by an integration invalidates the
		// tiles too — a cache that only some write paths bust is worse than none.
		foreach ( array( 'buddynext_space_created', 'buddynext_space_updated', 'buddynext_space_deleted' ) as $bn_count_event ) {
			add_action( $bn_count_event, array( self::class, 'flush_counts_cache' ) );
		}

		AdminHub::register_tab(
			'spaces',
			'directory',
			__( 'Spaces directory', 'buddynext' ),
			array( $this, 'render_page' ),
			array(
				'subtitle' => __( 'Manage all spaces and categories.', 'buddynext' ),
			)
		);
	}

	/**
	 * Enqueue the Spaces admin script on this page only.
	 *
	 * The matching CSS lives in assets/css/bn-admin.css and is enqueued
	 * globally for all BuddyNext admin pages by AssetService.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		// Gate on the hub tab, not on a hook suffix.
		//
		// The suffix this compared against - 'buddynext_page_buddynext-spaces' -
		// assumes the screen is registered under a linked parent menu. AdminHub
		// registers hub screens with a NULL parent when they are not menu-linked,
		// which is the idiom that keeps them reachable without adding a menu row,
		// and WordPress then produces 'admin_page_buddynext-spaces' instead. The
		// string never matched, so bn-admin-bulk-select.js never loaded and every
		// row's "..." menu did nothing - 48 dead buttons on the dev site's
		// directory, with no console error, because the handler was never bound
		// rather than throwing.
		//
		// NavManager hit exactly this and solved it the same way; its comment
		// records the same "never matches now" discovery. AdminHub::is_active()
		// reads ?page and ?tab, which do not change with menu linkage.
		unset( $hook_suffix );

		if ( ! AdminHub::is_active( 'spaces', 'directory' ) ) {
			return;
		}

		$plugin_url = defined( 'BUDDYNEXT_FILE' )
			? plugin_dir_url( (string) constant( 'BUDDYNEXT_FILE' ) )
			: plugins_url( '/', __DIR__ . '/../../buddynext.php' );

		$version = defined( 'BUDDYNEXT_VERSION' ) ? (string) constant( 'BUDDYNEXT_VERSION' ) : '1.0.0';

		wp_enqueue_script(
			'bn-admin-bulk-select',
			$plugin_url . 'assets/js/admin/bulk-select.js',
			array( 'wp-i18n' ),
			$version,
			true
		);
		wp_set_script_translations( 'bn-admin-bulk-select', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// Shared row "more" (kebab) dropdown wiring for the directory table's
		// overflow cluster (same component the Members list uses).
		wp_enqueue_script(
			'bn-admin-more-menu',
			$plugin_url . 'assets/js/admin/more-menu.js',
			array(),
			$version,
			true
		);

		wp_enqueue_script(
			'bn-admin-spaces',
			$plugin_url . 'assets/js/admin/spaces.js',
			array( 'wp-i18n', 'bn-admin-more-menu', 'bn-admin-dialogs' ),
			$version,
			true
		);
		wp_set_script_translations( 'bn-admin-spaces', 'buddynext', BUDDYNEXT_DIR . 'languages' );
	}

	// ── AdminPageBase interface ────────────────────────────────────────────────

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_title(): string {
		return __( 'Community Spaces', 'buddynext' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_subtitle(): string {
		return __( 'Manage all spaces and categories.', 'buddynext' );
	}

	/**
	 * Suppress the in-body subtitle paragraph.
	 *
	 * AdminHub renders this screen's subtitle in the standardized sub-header
	 * bar via the `subtitle` arg passed to register_tab(), so the base class's
	 * in-body subtitle paragraph must not duplicate it.
	 *
	 * @return void
	 */
	protected function render_page_header(): void {
		// Subtitle is emitted by AdminHub's sub-header bar; nothing to render here.
	}

	/**
	 * Render the spaces admin page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) );
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$type   = sanitize_key( wp_unslash( $_GET['type'] ?? '' ) );
		$subtab = sanitize_key( wp_unslash( $_GET['subtab'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Subtab nav — Spaces list (default) | Categories management.
		$base_url = admin_url( 'admin.php?page=buddynext-spaces' );
		$cats_url = add_query_arg( 'subtab', 'categories', $base_url );
		$is_cats  = ( 'categories' === $subtab );
		?>
		<nav class="bn-tabs bn-a-block-gap" role="tablist" aria-label="<?php esc_attr_e( 'Spaces admin sections', 'buddynext' ); ?>">
			<a href="<?php echo esc_url( $base_url ); ?>" class="bn-tab" role="tab" <?php echo $is_cats ? '' : 'aria-current="true"'; ?>>
				<?php esc_html_e( 'Spaces', 'buddynext' ); ?>
			</a>
			<a href="<?php echo esc_url( $cats_url ); ?>" class="bn-tab" role="tab" <?php echo $is_cats ? 'aria-current="true"' : ''; ?>>
				<?php esc_html_e( 'Categories', 'buddynext' ); ?>
			</a>
		</nav>
		<?php

		if ( $is_cats ) {
			$this->render_categories_subtab();
			return;
		}

		// Sort: default newest-created; ?orderby=last_active_at surfaces the
		// alive-vs-dead signal (whitelisted in the query builder).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$bn_orderby = sanitize_key( wp_unslash( $_GET['orderby'] ?? 'created_at' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Every link and form on the list carries a non-default sort, so paging,
		// searching or switching type never drops the owner back to "Newest".
		$bn_sort_keep = 'created_at' !== $bn_orderby ? $bn_orderby : '';

		$data   = $this->list_spaces(
			array(
				'page'    => $page,
				'search'  => $search,
				'type'    => $type,
				'orderby' => $bn_orderby,
			)
		);
		$spaces = $data['spaces'];
		$total  = $data['total'];
		$pages  = $data['pages'];
		$counts = $this->get_type_counts();

		// Featured is owner data (a live option), not a type column — its count
		// changes on feature/unfeature, not on space CRUD, so it is read here
		// rather than cached in get_type_counts().
		$bn_featured_ids   = array_map( 'intval', \BuddyNext\Spaces\FeaturedSpaces::get_ids() );
		$bn_featured_count = count( $bn_featured_ids );

		$base_url = admin_url( 'admin.php?page=buddynext-spaces' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['deleted'] ) ) {
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			?>
			<?php AdminPageBase::render_notice( __( 'Space deleted successfully.', 'buddynext' ), 'success' ); ?>
			<?php
		}

		// Archive/unarchive confirmation (handle_archive redirects with ?archived=1|0).
		// isset (not !empty) because the unarchive value '0' is falsy.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['archived'] ) ) {
			$bn_archived = '1' === sanitize_text_field( wp_unslash( $_GET['archived'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			?>
			<div class="bn-notice bn-notice-success">
				<p>
				<?php
				if ( $bn_archived ) {
					esc_html_e( 'Space archived.', 'buddynext' );
				} else {
					esc_html_e( 'Space unarchived.', 'buddynext' );
				}
				?>
				</p>
			</div>
			<?php
		}
		?>

		<?php
		// Change-owner result (handle_transfer redirects with ?owner=changed or ?owner_error=code).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flag from a redirect.
		$bn_owner_error = sanitize_key( wp_unslash( $_GET['owner_error'] ?? '' ) );
		if ( 'changed' === sanitize_key( wp_unslash( $_GET['owner'] ?? '' ) ) ) {
			AdminPageBase::render_notice( __( 'Owner changed.', 'buddynext' ), 'success' );
		} elseif ( '' !== $bn_owner_error ) {
			$bn_owner_errors = array(
				'not_found'      => __( 'No user has that username or email.', 'buddynext' ),
				'heir_banned'    => __( 'A banned member cannot be made the owner of this space.', 'buddynext' ),
				'heir_suspended' => __( 'A suspended member cannot be made the owner of this space.', 'buddynext' ),
			);
			AdminPageBase::render_notice( $bn_owner_errors[ $bn_owner_error ] ?? __( 'The owner could not be changed.', 'buddynext' ), 'error' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice from a post/redirect.
		if ( 'limit' === sanitize_key( wp_unslash( $_GET['feature_error'] ?? '' ) ) ) {
			printf(
				'<div class="bn-notice bn-notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: maximum number of featured spaces. */
						__( 'You can feature up to %d spaces. Unfeature one first.', 'buddynext' ),
						\BuddyNext\Spaces\FeaturedSpaces::limit()
					)
				)
			);
		} elseif ( 'subspace' === sanitize_key( wp_unslash( $_GET['feature_error'] ?? '' ) ) ) {
			printf(
				'<div class="bn-notice bn-notice-warning"><p>%s</p></div>',
				esc_html__( 'Sub-spaces cannot be featured, because featured spaces show top-level spaces only. Feature its parent space instead.', 'buddynext' )
			);
		} elseif ( isset( $_GET['featured'] ) ) {
			$bn_did_feature = '1' === sanitize_text_field( wp_unslash( $_GET['featured'] ) );
			printf(
				'<div class="bn-notice bn-notice-success"><p>%s</p></div>',
				esc_html( $bn_did_feature ? __( 'Space featured.', 'buddynext' ) : __( 'Space unfeatured.', 'buddynext' ) )
			);
		} elseif ( 'not_deleted' === sanitize_key( wp_unslash( $_GET['delete_error'] ?? '' ) ) ) {
			AdminPageBase::render_notice( __( 'The space could not be deleted. It may already be gone.', 'buddynext' ), 'error', false, array( 'data-bn-clear-param' => 'delete_error space_id' ) );
		} elseif ( isset( $_GET['bulk_done'] ) ) {
			$bn_bulk_notice = self::bulk_notice(
				sanitize_key( wp_unslash( $_GET['bulk_action'] ?? '' ) ),
				array(
					'done'     => absint( wp_unslash( $_GET['bulk_done'] ) ),
					'skipped'  => absint( wp_unslash( $_GET['bulk_skipped'] ?? 0 ) ),
					'over_cap' => absint( wp_unslash( $_GET['bulk_over_cap'] ?? 0 ) ),
					'already'  => absint( wp_unslash( $_GET['bulk_already'] ?? 0 ) ),
					'failed'   => absint( wp_unslash( $_GET['bulk_failed'] ?? 0 ) ),
				)
			);
			if ( null !== $bn_bulk_notice ) {
				AdminPageBase::render_notice( $bn_bulk_notice['text'], $bn_bulk_notice['tone'], false, array( 'data-bn-clear-param' => 'bulk_action bulk_done bulk_skipped bulk_over_cap bulk_already bulk_failed' ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>

		<div class="bn-stat-grid">
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Total spaces', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $counts['total'] ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Open', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $counts['open'] ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Private', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $counts['private'] ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Secret', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $counts['secret'] ); ?></div>
			</div>
		</div>

		<?php
		// ── Featured spaces picker ──────────────────────────────────────────
		// Owner-curated, ordered. Add/remove is also possible from the list below
		// (row "…" menu); this section owns REORDER + a search-to-add, saved via
		// POST /settings/featured-spaces. Hydrate the current featured ids in order
		// (admin sees all types for management).
		$bn_featured_limit = \BuddyNext\Spaces\FeaturedSpaces::limit();
		$bn_featured_rows  = array();
		if ( ! empty( $bn_featured_ids ) ) {
			$bn_fs_list = ( new \BuddyNext\Spaces\SpaceService() )->list_spaces(
				array(
					'include_space_ids' => $bn_featured_ids,
					'is_admin'          => true,
					'viewer'            => get_current_user_id(),
					'per_page'          => count( $bn_featured_ids ),
				)
			);
			$bn_fs_by   = array();
			foreach ( $bn_fs_list as $bn_fs_r ) {
				$bn_fs_by[ (int) $bn_fs_r['id'] ] = $bn_fs_r;
			}
			foreach ( $bn_featured_ids as $bn_fs_id ) {
				if ( isset( $bn_fs_by[ $bn_fs_id ] ) ) {
					$bn_featured_rows[] = $bn_fs_by[ $bn_fs_id ];
				}
			}
		}
		?>
		<div class="bn-settings-section bn-featured-picker"
			data-bn-featured-picker
			data-limit="<?php echo esc_attr( (string) $bn_featured_limit ); ?>"
			data-rest="<?php echo esc_url( rest_url( 'buddynext/v1' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Featured spaces', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-field-hint">
					<?php
					printf(
						/* translators: %d: maximum number of featured spaces. */
						esc_html__( 'Shown first in the Spaces directory sidebar and in new-member onboarding. Private and secret spaces are only shown to people who can see them. Up to %d spaces.', 'buddynext' ),
						(int) $bn_featured_limit
					);
					?>
				</p>
				<ol class="bn-featured-picker__list" data-bn-featured-list>
					<?php foreach ( $bn_featured_rows as $bn_fs_row ) : ?>
						<li class="bn-featured-picker__item" data-space-id="<?php echo esc_attr( (string) $bn_fs_row['id'] ); ?>" draggable="true">
							<span class="bn-featured-picker__grip" aria-hidden="true"><?php echo \BuddyNext\Core\IconService::render( 'grip-vertical' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses-safe SVG. ?></span>
							<span class="bn-featured-picker__name"><?php echo esc_html( (string) ( $bn_fs_row['name'] ?? '' ) ); ?></span>
							<span class="bn-featured-picker__actions">
								<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-bn-featured-up aria-label="<?php esc_attr_e( 'Move up', 'buddynext' ); ?>">&#8593;</button>
								<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-bn-featured-down aria-label="<?php esc_attr_e( 'Move down', 'buddynext' ); ?>">&#8595;</button>
								<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-bn-featured-remove aria-label="<?php esc_attr_e( 'Remove from featured', 'buddynext' ); ?>">&times;</button>
							</span>
						</li>
					<?php endforeach; ?>
				</ol>
				<p class="bn-featured-picker__empty" data-bn-featured-empty <?php echo empty( $bn_featured_rows ) ? '' : 'hidden'; ?>>
					<?php esc_html_e( 'Nothing is featured yet. Search below, or use the “…” menu on any space in the list.', 'buddynext' ); ?>
				</p>
				<div class="bn-featured-picker__add">
					<label class="screen-reader-text" for="bn-featured-search"><?php esc_html_e( 'Add a space by name', 'buddynext' ); ?></label>
					<input type="search" id="bn-featured-search" class="bn-input" data-bn-featured-search autocomplete="off" placeholder="<?php esc_attr_e( 'Add a space by name…', 'buddynext' ); ?>">
					<div class="bn-featured-picker__results" data-bn-featured-results hidden role="listbox"></div>
				</div>
				<p class="bn-featured-picker__status" data-bn-featured-status role="status" aria-live="polite"></p>
			</div>
		</div>

		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Spaces', 'buddynext' ); ?></span>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" role="search" class="bn-admin-hub__form-bare">
					<input type="hidden" name="page" value="buddynext-spaces">
					<?php if ( '' !== $type ) : ?>
						<input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
					<?php endif; ?>
					<?php if ( '' !== $bn_sort_keep ) : ?>
						<input type="hidden" name="orderby" value="<?php echo esc_attr( $bn_sort_keep ); ?>">
					<?php endif; ?>
					<label class="screen-reader-text" for="bn-spaces-search">
						<?php esc_html_e( 'Search spaces', 'buddynext' ); ?>
					</label>
					<input type="search"
							id="bn-spaces-search"
							class="bn-input"
							name="s"
							value="<?php echo esc_attr( $search ); ?>"
							placeholder="<?php esc_attr_e( 'Search spaces…', 'buddynext' ); ?>">
				</form>
			</div>
			<div class="bn-ss-body">
				<div class="bn-segment" role="group" aria-label="<?php esc_attr_e( 'Filter spaces by visibility', 'buddynext' ); ?>">
					<?php
					$bn_all_url = add_query_arg(
						array_filter(
							array(
								's'       => $search,
								'orderby' => $bn_sort_keep,
							)
						),
						$base_url
					);
					?>
					<a href="<?php echo esc_url( $bn_all_url ); ?>"
						class="bn-segment__item<?php echo '' === $type ? ' is-active' : ''; ?>"
						<?php echo '' === $type ? 'aria-current="true"' : ''; ?>>
						<?php esc_html_e( 'All', 'buddynext' ); ?>
						<span class="bn-segment__count">(<?php echo esc_html( (string) $counts['total'] ); ?>)</span>
					</a>
					<?php
					$type_labels = array_map( static fn( array $t ): string => $t['label'], \BuddyNext\Spaces\SpaceTypeRegistry::instance()->all() );
					foreach ( $type_labels as $t_slug => $t_label ) :
						$tab_url = add_query_arg(
							array(
								'type'    => $t_slug,
								's'       => $search,
								'orderby' => '' !== $bn_sort_keep ? $bn_sort_keep : false,
							),
							$base_url
						);
						?>
						<a href="<?php echo esc_url( $tab_url ); ?>"
							class="bn-segment__item<?php echo $type === $t_slug ? ' is-active' : ''; ?>"
							<?php echo $type === $t_slug ? 'aria-current="true"' : ''; ?>>
							<?php echo esc_html( $t_label ); ?>
							<span class="bn-segment__count">(<?php echo esc_html( (string) ( $counts[ $t_slug ] ?? 0 ) ); ?>)</span>
						</a>
					<?php endforeach; ?>
						<?php
						$bn_featured_url = add_query_arg(
							array(
								'type'    => 'featured',
								's'       => $search,
								'orderby' => '' !== $bn_sort_keep ? $bn_sort_keep : false,
							),
							$base_url
						);
						?>
						<a href="<?php echo esc_url( $bn_featured_url ); ?>"
							class="bn-segment__item<?php echo 'featured' === $type ? ' is-active' : ''; ?>"
							<?php echo 'featured' === $type ? 'aria-current="true"' : ''; ?>>
							<?php esc_html_e( 'Featured', 'buddynext' ); ?>
							<span class="bn-segment__count">(<?php echo esc_html( (string) $bn_featured_count ); ?>)</span>
						</a>
				</div>
				<?php
				// Sort sits beside the type filter so it still works where the Last activity and
				// Created column headings are hidden to fit the card (see .bn-col-secondary).
				$bn_sort_args = array_filter(
					array(
						's'    => $search,
						'type' => $type,
					)
				);
				?>
				<div class="bn-segment bn-spaces-sort" role="group" aria-label="<?php esc_attr_e( 'Sort spaces', 'buddynext' ); ?>">
					<a href="<?php echo esc_url( add_query_arg( array_merge( $bn_sort_args, array( 'orderby' => 'created_at' ) ), $base_url ) ); ?>"
						class="bn-segment__item<?php echo 'last_active_at' === $bn_orderby ? '' : ' is-active'; ?>"
						<?php echo 'last_active_at' === $bn_orderby ? '' : 'aria-current="true"'; ?>>
						<?php esc_html_e( 'Newest', 'buddynext' ); ?>
					</a>
					<a href="<?php echo esc_url( add_query_arg( array_merge( $bn_sort_args, array( 'orderby' => 'last_active_at' ) ), $base_url ) ); ?>"
						class="bn-segment__item<?php echo 'last_active_at' === $bn_orderby ? ' is-active' : ''; ?>"
						<?php echo 'last_active_at' === $bn_orderby ? 'aria-current="true"' : ''; ?>>
						<?php esc_html_e( 'Recently active', 'buddynext' ); ?>
					</a>
				</div>

			<?php
			// Bulk-action form. Row checkboxes associate via form="bn-spaces-bulk"
			// so they are not nested inside the per-row Delete forms.
			//
			// Deliberately OUTSIDE .bn-table-wrap__scroll. It used to sit inside,
			// which made a toolbar part of the table's horizontal scroll region:
			// it inherited the scroller's box, so it sat flush against the section
			// border above and the first row below with no separation at all, and
			// on a narrow screen it would have scrolled sideways out of view along
			// with the table it controls.
			?>
			<form id="bn-spaces-bulk" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-bulk-bar">
				<input type="hidden" name="action" value="bn_bulk_spaces">
				<?php wp_nonce_field( 'bn_bulk_spaces' ); ?>
				<label for="bn-spaces-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk action', 'buddynext' ); ?></label>
				<select id="bn-spaces-bulk-action" name="bulk_action" class="bn-select" data-size="sm">
					<option value=""><?php esc_html_e( 'Bulk actions', 'buddynext' ); ?></option>
					<option value="feature"><?php esc_html_e( 'Feature', 'buddynext' ); ?></option>
					<option value="unfeature"><?php esc_html_e( 'Unfeature', 'buddynext' ); ?></option>
					<option value="delete"><?php esc_html_e( 'Delete', 'buddynext' ); ?></option>
				</select>
				<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Apply', 'buddynext' ); ?></button>
			</form>
			<div class="bn-table-wrap__scroll">
				<table class="bn-table" data-bn-bulk="bn-spaces-bulk">
					<thead>
						<tr>
							<th scope="col" class="bn-table__cb" data-align="center">
								<input type="checkbox" id="bn-spaces-cb-all" aria-label="<?php esc_attr_e( 'Select all spaces', 'buddynext' ); ?>">
							</th>
							<th scope="col" class="column-primary"><?php esc_html_e( 'Space', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Members', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Join requests', 'buddynext' ); ?></th>
							<th scope="col" class="bn-col-secondary"><a href="<?php echo esc_url( add_query_arg( array_merge( $bn_sort_args, array( 'orderby' => 'last_active_at' ) ), $base_url ) ); ?>" class="bn-th-sort<?php echo 'last_active_at' === $bn_orderby ? ' is-active' : ''; ?>"><?php esc_html_e( 'Last activity', 'buddynext' ); ?></a></th>
							<th scope="col" class="bn-col-secondary"><a href="<?php echo esc_url( add_query_arg( array_merge( $bn_sort_args, array( 'orderby' => 'created_at' ) ), $base_url ) ); ?>" class="bn-th-sort<?php echo 'created_at' === $bn_orderby ? ' is-active' : ''; ?>"><?php esc_html_e( 'Created', 'buddynext' ); ?></a></th>
							<th scope="col"><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $spaces ) ) : ?>
							<tr>
								<td colspan="8">
									<div class="bn-empty">
										<p class="bn-empty__title"><?php esc_html_e( 'No spaces found', 'buddynext' ); ?></p>
										<p class="bn-empty__sub"><?php esc_html_e( 'Try a different search or type filter.', 'buddynext' ); ?></p>
									</div>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $spaces as $space ) : ?>
								<?php
								// created_at is stored in UTC; convert to the site timezone
								// for display (mysql2date would print the raw UTC value).
								$owner   = get_userdata( $space['owner_id'] );
								$created = buddynext_date_local( (string) $space['created_at'] );
								// Unknown/empty type values get the registry's rules for a
								// secret space, so tone AND label stay consistent -
								// never a coloured pill with no text (B4).
								$type_key      = sanitize_key( (string) $space['type'] );
								$bn_type_reg   = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
								$tone          = $bn_type_reg->tone( $type_key );
								$bn_type_label = $bn_type_reg->label( $type_key );
								?>
								<tr>
									<td class="bn-table__cb" data-align="center">
										<input type="checkbox" name="ids[]" form="bn-spaces-bulk" value="<?php echo absint( $space['id'] ); ?>" class="bn-bulk-cb" aria-label="
										<?php
											/* translators: %s: name of the item being selected. */
											echo esc_attr( sprintf( __( 'Select %s', 'buddynext' ), (string) $space['name'] ) );
										?>
										">
									</td>
									<td class="column-primary" data-colname="<?php esc_attr_e( 'Space', 'buddynext' ); ?>">
										<div class="bn-space-row-info">
											<strong><?php echo esc_html( (string) $space['name'] ); ?></strong>
											<?php if ( in_array( (int) $space['id'], $bn_featured_ids, true ) ) : ?>
												<span class="bn-badge" data-tone="accent"><?php esc_html_e( 'Featured', 'buddynext' ); ?></span>
											<?php endif; ?>
											<?php if ( ! empty( $space['is_deleting'] ) ) : ?>
												<span class="bn-badge" data-tone="danger"><?php esc_html_e( 'Deleting', 'buddynext' ); ?></span>
											<?php elseif ( ! empty( $space['is_archived'] ) ) : ?>
												<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Archived', 'buddynext' ); ?></span>
											<?php endif; ?>
											<?php if ( '' !== (string) $space['parent_name'] ) : ?>
												<span class="bn-row-meta">
													<?php
													printf(
														/* translators: %s: parent space name */
														esc_html__( 'Sub-space of %s', 'buddynext' ),
														esc_html( (string) $space['parent_name'] )
													);
													?>
												</span>
											<?php endif; ?>
											<?php if ( $owner ) : ?>
												<span class="bn-row-meta">
													<?php
													$bn_owner_label = '' !== (string) $owner->display_name ? $owner->display_name : $owner->user_login;
													$bn_owner_link  = '<a href="' . esc_url( \BuddyNext\Core\PageRouter::profile_url( (int) $space['owner_id'] ) ) . '">' . esc_html( $bn_owner_label ) . '</a>';
													printf(
														/* translators: %s: owner profile link */
														esc_html__( 'Owner: %s', 'buddynext' ),
														$bn_owner_link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- href is esc_url'd and the label is esc_html'd above.
													);
													?>
												</span>
											<?php endif; ?>
											<?php // Shown only where the Last activity and Created columns are hidden to fit the card. ?>
											<span class="bn-member-sub">
												<?php $bn_sub_active = (string) ( $space['last_active_at'] ?? '' ); ?>
												<?php if ( '' !== $bn_sub_active ) : ?>
													<span>
														<?php
														/* translators: %s: how long ago the space last had activity, for example "3h ago". */
														echo esc_html( sprintf( __( 'Active %s', 'buddynext' ), \BuddyNext\Core\Dates::relative( $bn_sub_active ) ) );
														?>
													</span>
												<?php endif; ?>
												<span>
													<?php
													/* translators: %s: date the space was created. */
													echo esc_html( sprintf( __( 'Created %s', 'buddynext' ), (string) $created ) );
													?>
												</span>
											</span>
										</div>
										<button type="button" class="toggle-row">
											<?php buddynext_icon( 'chevron-down', 'bn-toggle-row__icon' ); ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'buddynext' ); ?></span>
										</button>
									</td>
									<td data-colname="<?php esc_attr_e( 'Type', 'buddynext' ); ?>">
										<span class="bn-badge" data-tone="<?php echo esc_attr( $tone ); ?>">
											<?php echo esc_html( $bn_type_label ); ?>
										</span>
									</td>
									<td data-colname="<?php esc_attr_e( 'Members', 'buddynext' ); ?>"><?php echo esc_html( (string) $space['member_count'] ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Join requests', 'buddynext' ); ?>">
										<?php if ( $space['pending_count'] > 0 ) : ?>
											<span class="bn-badge" data-tone="info"><?php echo esc_html( (string) $space['pending_count'] ); ?></span>
										<?php else : ?>
											<span class="bn-row-meta" aria-hidden="true">-</span>
										<?php endif; ?>
									</td>
									<td class="bn-col-secondary" data-colname="<?php esc_attr_e( 'Last activity', 'buddynext' ); ?>">
										<?php
										$bn_last_active = (string) ( $space['last_active_at'] ?? '' );
										if ( '' !== $bn_last_active ) {
											echo esc_html( \BuddyNext\Core\Dates::relative( $bn_last_active ) );
										} else {
											echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No activity yet', 'buddynext' ) . '</span>';
										}
										?>
									</td>
									<td class="bn-col-secondary" data-colname="<?php esc_attr_e( 'Created', 'buddynext' ); ?>"><?php echo esc_html( (string) $created ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Actions', 'buddynext' ); ?>">
										<div class="bn-row-actions">
											<?php if ( empty( $space['is_deleting'] ) ) : // A space on its way out has no page to view or manage. ?>
											<a href="<?php echo esc_url( buddynext_space_url( (string) ( $space['slug'] ?? '' ) ) ); ?>"
													class="bn-btn" data-variant="secondary" data-size="sm" target="_blank" rel="noopener">
												<?php esc_html_e( 'View', 'buddynext' ); ?>
											</a>
												<?php // Manage links to the space's own settings screen — site admins pass its manage-settings capability, so this is the admin edit surface (rename, type, category, cover, who-can-post, transfer ownership). ?>
											<a href="<?php echo esc_url( trailingslashit( buddynext_space_url( (string) ( $space['slug'] ?? '' ) ) ) . 'settings/' ); ?>"
													class="bn-btn" data-variant="secondary" data-size="sm">
												<?php esc_html_e( 'Manage', 'buddynext' ); ?>
											</a>
											<?php endif; ?>
											<?php
											// Archive/Unarchive + Delete live in the shared kebab overflow
											// (same .bn-more-menu component as the Members list) so the row
											// keeps two inline buttons and never stacks - and only ONE
											// destructive control (Delete) wears the danger style.
											$bn_space_archived = ! empty( $space['is_archived'] );
											$bn_is_featured    = in_array( (int) $space['id'], $bn_featured_ids, true );
											?>
											<div class="bn-more-menu" data-space-id="<?php echo absint( $space['id'] ); ?>">
												<button type="button" class="bn-more-btn" aria-label="
												<?php
													/* translators: %s: name of the item the actions apply to. */
													echo esc_attr( sprintf( __( 'More actions for %s', 'buddynext' ), (string) $space['name'] ) );
												?>
												">
													<?php echo \BuddyNext\Core\IconService::render( 'more-horizontal' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns kses-safe SVG. ?>
												</button>
												<div class="bn-more-dropdown">
													<?php $bn_is_deleting = ! empty( $space['is_deleting'] ); ?>
													<?php if ( ! $bn_is_deleting ) : // A half-deleted space can only be finished, never brought back. ?>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
														<?php wp_nonce_field( 'bn_archive_space' ); ?>
														<input type="hidden" name="action" value="bn_archive_space">
														<input type="hidden" name="space_id" value="<?php echo esc_attr( (string) $space['id'] ); ?>">
														<input type="hidden" name="archive" value="<?php echo $bn_space_archived ? '0' : '1'; ?>">
														<button type="submit" class="bn-dropdown-item">
															<?php echo $bn_space_archived ? esc_html__( 'Unarchive', 'buddynext' ) : esc_html__( 'Archive', 'buddynext' ); ?>
														</button>
													</form>
													<?php endif; ?>
													<?php // Featured lists show top-level spaces only; a sub-space offers Unfeature only if it was featured before 1.2.8. ?>
													<?php if ( ! $bn_is_deleting && ( $bn_is_featured || empty( $space['parent_id'] ) ) ) : ?>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
														<?php wp_nonce_field( 'bn_feature_space' ); ?>
														<input type="hidden" name="action" value="bn_feature_space">
														<input type="hidden" name="space_id" value="<?php echo esc_attr( (string) $space['id'] ); ?>">
														<input type="hidden" name="feature" value="<?php echo $bn_is_featured ? '0' : '1'; ?>">
														<button type="submit" class="bn-dropdown-item">
															<?php echo $bn_is_featured ? esc_html__( 'Unfeature', 'buddynext' ) : esc_html__( 'Feature', 'buddynext' ); ?>
														</button>
													</form>
													<?php endif; ?>
													<?php // Change owner opens a small dialog that asks who; the dialog's own form posts bn_transfer_space. ?>
													<?php if ( ! $bn_is_deleting ) : ?>
													<button type="button" class="bn-dropdown-item"
															data-bn-owner-trigger
															data-space-id="<?php echo esc_attr( (string) $space['id'] ); ?>"
															data-space-name="<?php echo esc_attr( (string) $space['name'] ); ?>">
														<?php esc_html_e( 'Change owner', 'buddynext' ); ?>
													</button>
													<?php endif; ?>
													<form method="post"
															action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
															class="bn-delete-space-form">
														<?php wp_nonce_field( 'bn_delete_space' ); ?>
														<input type="hidden" name="action" value="bn_delete_space">
														<input type="hidden" name="space_id" value="<?php echo esc_attr( (string) $space['id'] ); ?>">
														<button type="submit"
																class="bn-dropdown-item bn-dropdown-danger"
																data-bn-delete-space-trigger
																data-space-name="<?php echo esc_attr( (string) $space['name'] ); ?>"
																data-forum-note="<?php echo esc_attr( buddynext_service( 'spaces' )->delete_note( (int) $space['id'], get_current_user_id() ) ); ?>">
															<?php $bn_is_deleting ? esc_html_e( 'Finish deleting', 'buddynext' ) : esc_html_e( 'Delete', 'buddynext' ); ?>
														</button>
													</form>
												</div>
											</div>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php
			$this->render_pagination(
				$page,
				(int) $pages,
				(int) $total,
				self::DEFAULT_PER_PAGE,
				static function ( int $p ) use ( $search, $type, $bn_sort_keep, $base_url ): string {
					return add_query_arg(
						array_filter(
							array(
								'paged'   => $p > 1 ? $p : false,
								's'       => '' !== $search ? $search : false,
								'type'    => '' !== $type ? $type : false,
								'orderby' => '' !== $bn_sort_keep ? $bn_sort_keep : false,
							)
						),
						$base_url
					);
				},
				__( 'Spaces pagination', 'buddynext' )
			);
			?>
			</div><!-- .bn-ss-body -->
		</div><!-- .bn-settings-section -->

		<?php $this->render_delete_modal(); ?>
		<?php $this->render_owner_modal(); ?>
		<?php
	}

	/**
	 * Render the v2 delete-space confirm modal.
	 *
	 * Hidden by default; opened by JS (assets/js/admin/spaces.js) when a
	 * row's Delete button is clicked. Confirm posts the underlying form.
	 *
	 * @return void
	 */
	/**
	 * Render the Categories management subtab.
	 *
	 * Lists existing space categories with name + slug + space-count + delete
	 * affordance, and ships a create-category form below. Without this surface
	 * the SpaceCategoryController REST endpoints are unreachable for non-CLI
	 * site admins, which means Create-Space + Settings → General both ship a
	 * permanently empty category select.
	 *
	 * @return void
	 */
	private function render_categories_subtab(): void {
		$service = new \BuddyNext\Spaces\SpaceCategoryService();

		// Flash message after a save/delete (handlers redirect back here).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only GET display flag; no state change.
		$cat_msg = sanitize_key( wp_unslash( $_GET['cat_msg'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'saved' === $cat_msg ) {
			echo '<div class="bn-notice bn-notice-success">' . esc_html__( 'Category saved.', 'buddynext' ) . '</div>';
		} elseif ( 'deleted' === $cat_msg ) {
			echo '<div class="bn-notice bn-notice-success">' . esc_html__( 'Category deleted.', 'buddynext' ) . '</div>';
		} elseif ( 'error' === $cat_msg ) {
			echo '<div class="bn-notice bn-notice-error">' . esc_html__( 'Could not save category. Check that the name is set and the slug is unique.', 'buddynext' ) . '</div>';
		}

		// Edit mode: when ?edit_cat=ID is present, pre-fill the editor for that row.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only GET pre-fill selector; no state change.
		$bn_edit_id = isset( $_GET['edit_cat'] ) ? absint( wp_unslash( $_GET['edit_cat'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$bn_edit_cat = $bn_edit_id > 0 ? $service->get_by_id( $bn_edit_id ) : null;

		$cats = $service->get_all_with_counts();
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Categories', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
			<div class="bn-table-wrap__scroll">
				<table class="bn-table">
					<thead>
						<tr>
							<th scope="col" class="column-primary"><?php esc_html_e( 'Category', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Slug', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Spaces', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Directory', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Sort', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $cats ) ) : ?>
							<tr>
							<td colspan="6">
								<div class="bn-empty">
									<p class="bn-empty__title"><?php esc_html_e( 'No categories yet', 'buddynext' ); ?></p>
									<p class="bn-empty__sub"><?php esc_html_e( 'Create one below.', 'buddynext' ); ?></p>
								</div>
							</td>
						</tr>
						<?php else : ?>
							<?php foreach ( $cats as $cat ) : ?>
								<tr>
									<td class="column-primary" data-colname="<?php esc_attr_e( 'Category', 'buddynext' ); ?>">
										<span class="bn-tax-badge-preview"
											style="background:<?php echo esc_attr( (string) $cat['color'] ); ?>;color:<?php echo esc_attr( (string) $cat['text_color'] ); ?>">
											<?php if ( '' !== (string) $cat['icon_svg'] ) : ?>
												<?php echo $cat['icon_svg']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized via wp_kses on save. ?>
											<?php endif; ?>
											<span class="bn-tax-badge-label"><?php echo esc_html( (string) $cat['name'] ); ?></span>
										</span>
										<button type="button" class="toggle-row">
											<?php buddynext_icon( 'chevron-down', 'bn-toggle-row__icon' ); ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'buddynext' ); ?></span>
										</button>
									</td>
									<td data-colname="<?php esc_attr_e( 'Slug', 'buddynext' ); ?>"><code><?php echo esc_html( (string) $cat['slug'] ); ?></code></td>
									<td data-colname="<?php esc_attr_e( 'Spaces', 'buddynext' ); ?>"><?php echo esc_html( (string) $cat['space_count'] ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Directory', 'buddynext' ); ?>">
										<?php if ( ! empty( $cat['show_in_dir'] ) ) : ?>
											<span class="bn-badge" data-tone="success"><?php esc_html_e( 'Yes', 'buddynext' ); ?></span>
										<?php else : ?>
											<span class="bn-badge" data-tone="neutral"><?php esc_html_e( 'No', 'buddynext' ); ?></span>
										<?php endif; ?>
									</td>
									<td data-colname="<?php esc_attr_e( 'Sort', 'buddynext' ); ?>"><?php echo esc_html( (string) $cat['sort_order'] ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Actions', 'buddynext' ); ?>">
										<div class="bn-row-actions">
										<a class="bn-btn" data-variant="secondary" data-size="sm"
											href="<?php echo esc_url( add_query_arg( 'edit_cat', (int) $cat['id'] ) . '#bn-cat-form' ); ?>"
										><?php esc_html_e( 'Edit', 'buddynext' ); ?></a>
										<form method="post" class="bn-row-actions__form bn-cat-delete-form" data-bn-cat-delete-form
											action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<?php wp_nonce_field( 'bn_delete_space_category' ); ?>
											<input type="hidden" name="action" value="bn_delete_space_category">
											<input type="hidden" name="cat_id" value="<?php echo esc_attr( (string) $cat['id'] ); ?>">
											<button type="submit"
												class="bn-btn"
												data-variant="danger"
												data-size="sm"
												data-bn-confirm="<?php esc_attr_e( 'Delete this category? Spaces using it will be uncategorised.', 'buddynext' ); ?>"
												data-bn-confirm-title="<?php esc_attr_e( 'Delete category?', 'buddynext' ); ?>"
												data-bn-confirm-ok="<?php esc_attr_e( 'Delete category', 'buddynext' ); ?>"
												data-bn-confirm-cancel="<?php esc_attr_e( 'Cancel', 'buddynext' ); ?>"
											><?php esc_html_e( 'Delete', 'buddynext' ); ?></button>
										</form>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div><!-- .bn-table-wrap__scroll -->
			</div><!-- .bn-ss-body -->
		</div><!-- .bn-settings-section -->

		<?php
		// Shared taxonomy editor — creates a new category, or edits the selected
		// one when an Edit link set ?edit_cat.
		?>
		<div id="bn-cat-form">
			<?php
			buddynext_get_template(
				'parts/taxonomy-editor.php',
				array(
					'entity'   => 'space-category',
					'title'    => $bn_edit_cat ? __( 'Edit category', 'buddynext' ) : __( 'Add a category', 'buddynext' ),
					'action'   => 'bn_save_space_category',
					'nonce'    => 'bn_save_space_category',
					'edit'     => $bn_edit_cat,
					'hidden'   => array( 'cat_id' => $bn_edit_cat ? (string) $bn_edit_cat['id'] : '0' ),
					'selects'  => array(
						array(
							'name'    => 'level',
							'label'   => __( 'Use for', 'buddynext' ),
							'choices' => array(
								'both' => __( 'Main spaces and subspaces', 'buddynext' ),
								'main' => __( 'Main spaces only', 'buddynext' ),
								'sub'  => __( 'Subspaces only', 'buddynext' ),
							),
							'default' => 'both',
							'hint'    => __( 'Where members can pick this category when they create or edit a space.', 'buddynext' ),
						),
					),
					'toggles'  => array(
						array(
							'name'    => 'show_in_dir',
							'label'   => __( 'Show in the spaces directory', 'buddynext' ),
							'hint'    => __( 'On: a directory filter, and an interest members can pick unless it is for subspaces only. Off: the category and every space in it leave the spaces directory and every spaces list (My spaces included), for everyone; its spaces still open from a direct link.', 'buddynext' ),
							'default' => true,
						),
					),
					'supports' => array( 'has_icon' => true ),
					'cancel'   => remove_query_arg( 'edit_cat' ),
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * Handle the create / update space-category form submission.
	 *
	 * Routes through SpaceCategoryService (single owner of the category table)
	 * so the admin screen holds no inline $wpdb logic.
	 *
	 * @return void
	 */
	public function handle_save_category(): void {
		check_admin_referer( 'bn_save_space_category' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage categories.', 'buddynext' ), 403 );
		}

		$service = new \BuddyNext\Spaces\SpaceCategoryService();

		// Shared editor field names; SpaceCategoryService::validate() sanitises.
		$data = array(
			'name'        => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'slug'        => sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) ),
			'description' => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
			'color'       => sanitize_text_field( wp_unslash( $_POST['color'] ?? Appearance::DEFAULT_BRAND ) ),
			'text_color'  => sanitize_text_field( wp_unslash( $_POST['text_color'] ?? '' ) ),
			'icon_svg'    => (string) wp_unslash( $_POST['icon_svg'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- SVG is sanitised via wp_kses inside SpaceCategoryService::validate().
			'sort_order'  => absint( wp_unslash( $_POST['sort_order'] ?? 0 ) ),
			'show_in_dir' => ! empty( $_POST['show_in_dir'] ),
			'level'       => sanitize_key( wp_unslash( $_POST['level'] ?? 'both' ) ),
		);

		$cat_id = absint( wp_unslash( $_POST['cat_id'] ?? 0 ) );
		$result = $cat_id > 0 ? $service->update( $cat_id, $data ) : $service->create( $data );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'buddynext-spaces',
					'subtab'  => 'categories',
					'cat_msg' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle the delete space-category form submission.
	 *
	 * @return void
	 */
	public function handle_delete_category(): void {
		check_admin_referer( 'bn_delete_space_category' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage categories.', 'buddynext' ), 403 );
		}

		$cat_id = absint( wp_unslash( $_POST['cat_id'] ?? 0 ) );
		if ( $cat_id > 0 ) {
			( new \BuddyNext\Spaces\SpaceCategoryService() )->delete( $cat_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'buddynext-spaces',
					'subtab'  => 'categories',
					'cat_msg' => 'deleted',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the v2 delete-space confirm modal.
	 *
	 * Hidden by default; opened by JS (assets/js/admin/spaces.js) when a
	 * row's Delete button is clicked. Confirm posts the underlying form.
	 *
	 * @return void
	 */
	private function render_delete_modal(): void {
		?>
		<div
			class="bn-modal-backdrop"
			role="dialog"
			aria-modal="true"
			aria-labelledby="bn-delete-space-title"
			hidden
			data-bn-modal="delete-space"
		>
			<div class="bn-modal__panel" data-tone="danger" data-size="sm">
				<header class="bn-modal__head">
					<h2 class="bn-modal__title" id="bn-delete-space-title">
						<?php esc_html_e( 'Delete this space?', 'buddynext' ); ?>
					</h2>
					<button
						type="button"
						class="bn-modal__close"
						aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>"
						data-bn-modal-close
					>
						<?php // Not a raw &times; glyph: the icon set is the single source for iconography, and the Members confirm modal already renders this exact button through it. Two close buttons on the same component should not look different. ?>
						<?php echo \BuddyNext\Core\IconService::render( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses()-sanitized SVG. ?>
					</button>
				</header>
				<div class="bn-modal__body">
					<p><?php esc_html_e( 'This permanently deletes the space, all of its posts, and all member relationships. This cannot be undone.', 'buddynext' ); ?></p>
					<p data-bn-delete-forum-note hidden></p>
					<p><?php esc_html_e( 'A big space disappears at once and is cleared away in the background, which can take a few minutes. Not sure? Close this and use Archive instead: it keeps everything and makes the space read-only.', 'buddynext' ); ?></p>
				</div>
				<div class="bn-modal__foot">
					<button
						type="button"
						class="bn-btn"
						data-variant="ghost"
						data-size="md"
						data-bn-modal-close
					><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
					<button
						type="button"
						class="bn-btn"
						data-variant="danger"
						data-size="md"
						data-bn-confirm-delete
					><?php esc_html_e( 'Delete permanently', 'buddynext' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the change-owner dialog (opened from a row's kebab by assets/js/admin/spaces.js).
	 *
	 * @return void
	 */
	private function render_owner_modal(): void {
		?>
		<div class="bn-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="bn-owner-space-title" hidden data-bn-modal="change-owner"
				data-rest="<?php echo esc_url( rest_url( 'buddynext/v1' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
			<form class="bn-modal__panel" data-size="sm" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'bn_transfer_space' ); ?>
				<input type="hidden" name="action" value="bn_transfer_space">
				<input type="hidden" name="space_id" value="" data-bn-owner-space-id>
				<header class="bn-modal__head">
					<h2 class="bn-modal__title" id="bn-owner-space-title"><?php esc_html_e( 'Change owner', 'buddynext' ); ?></h2>
					<button type="button" class="bn-modal__close" aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>" data-bn-modal-close>
						<?php echo \BuddyNext\Core\IconService::render( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses()-sanitized SVG. ?>
					</button>
				</header>
				<div class="bn-modal__body">
					<p data-bn-owner-space-name></p>
					<label for="bn-owner-new"><?php esc_html_e( 'New owner', 'buddynext' ); ?></label>
					<div class="bn-featured-picker__add">
						<input type="hidden" name="new_owner_id" value="" data-bn-owner-id>
						<input type="search" id="bn-owner-new" name="new_owner" class="bn-input" autocomplete="off" required placeholder="<?php esc_attr_e( 'Type 3 letters of a name', 'buddynext' ); ?>">
						<div class="bn-featured-picker__results" data-bn-owner-results hidden role="listbox"></div>
					</div>
					<p class="description"><?php esc_html_e( 'Pick from the list. A full username or email also works. Any user who is not banned from this space can be the owner; the current owner becomes a member.', 'buddynext' ); ?></p>
				</div>
				<div class="bn-modal__foot">
					<button type="button" class="bn-btn" data-variant="ghost" data-size="md" data-bn-modal-close><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
					<button type="submit" class="bn-btn" data-variant="primary" data-size="md"><?php esc_html_e( 'Change owner', 'buddynext' ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}

	// ── Query ──────────────────────────────────────────────────────────────────

	/**
	 * Return a paginated list of spaces.
	 *
	 * Accepted args:
	 *   'page'     int    Current page (1-based). Default 1.
	 *   'per_page' int    Items per page. Default 20.
	 *   'search'   string Optional name search string.
	 *   'type'     string Optional type filter: 'open' | 'private' | 'secret'.
	 *   'orderby'  string Column to order by. Default 'created_at'.
	 *   'order'    string 'ASC' | 'DESC'. Default 'DESC'.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{ spaces: array<int, array<string, mixed>>, total: int, pages: int }
	 */
	public function list_spaces( array $args = array() ): array {
		global $wpdb;

		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, (int) ( $args['per_page'] ?? self::DEFAULT_PER_PAGE ) );
		$search   = sanitize_text_field( (string) ( $args['search'] ?? '' ) );
		$type     = sanitize_key( (string) ( $args['type'] ?? '' ) );
		$orderby  = sanitize_key( (string) ( $args['orderby'] ?? 'created_at' ) );
		$order    = strtoupper( sanitize_text_field( (string) ( $args['order'] ?? 'DESC' ) ) );
		$order    = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC';

		$offset = ( $page - 1 ) * $per_page;
		$table  = $wpdb->prefix . 'bn_spaces';

		$allowed_columns = array( 'id', 'name', 'member_count', 'created_at', 'last_active_at', 'type' );
		if ( ! in_array( $orderby, $allowed_columns, true ) ) {
			$orderby = 'created_at';
		}
		// Tied sort values (same activity time, never active, same second) page by
		// id in the same direction, so a row is never repeated or skipped across
		// pages. InnoDB secondary keys end in the primary key, so admin_recent,
		// admin_active and (type-filtered Newest) admin_type still serve the full ORDER BY.
		$order_sql = 'id' === $orderby ? "id {$order}" : "{$orderby} {$order}, id {$order}";

		$allowed_types = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->keys();

		// Build WHERE conditions.
		$conditions = array();
		$params     = array();

		if ( '' !== $search ) {
			$conditions[] = 'name LIKE %s';
			$params[]     = '%' . $wpdb->esc_like( $search ) . '%';
		}

		if ( 'featured' === $type ) {
			$featured_ids = \BuddyNext\Spaces\FeaturedSpaces::get_ids();
			if ( empty( $featured_ids ) ) {
				return array(
					'spaces' => array(),
					'total'  => 0,
					'pages'  => 0,
				);
			}
			$placeholders = implode( ',', array_fill( 0, count( $featured_ids ), '%d' ) );
			$conditions[] = "id IN ({$placeholders})";
			$params       = array_merge( $params, array_map( 'intval', $featured_ids ) );
		} elseif ( '' !== $type && in_array( $type, $allowed_types, true ) ) {
			$conditions[] = 'type = %s';
			$params[]     = $type;
		}

		if ( ! empty( $conditions ) ) {
			$where = 'WHERE ' . implode( ' AND ', $conditions );
			// Placeholders live in $where (dynamic) — static analysis cannot count them, false positives below.
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$params
				)
			);
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					"SELECT * FROM {$table} {$where} ORDER BY {$order_sql} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $params, array( $per_page, $offset ) )
				)
			);
		} else {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				"SELECT COUNT(*) FROM {$table}" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY {$order_sql} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$per_page,
					$offset
				)
			);
		}

		$spaces = array();
		foreach ( (array) $rows as $row ) {
			$spaces[] = array(
				'id'             => (int) $row->id,
				'name'           => $row->name,
				'slug'           => (string) $row->slug,
				'owner_id'       => (int) $row->owner_id,
				'member_count'   => (int) $row->member_count,
				'type'           => $row->type,
				'parent_id'      => isset( $row->parent_id ) ? (int) $row->parent_id : 0,
				'is_archived'    => ! empty( $row->is_archived ),
				'created_at'     => $row->created_at,
				'last_active_at' => isset( $row->last_active_at ) ? (string) $row->last_active_at : '',
				'pending_count'  => 0,
				'parent_name'    => '',
			);
		}

		// Batch the per-row pending-join counts and parent names for THIS page in
		// one query each — no per-row N+1 on the admin list.
		$page_ids = array_map( static fn( array $s ): int => $s['id'], $spaces );
		if ( $page_ids ) {
			// One query for the whole page, so the per-row "being deleted" check reads cache.
			update_meta_cache( 'bn_space', $page_ids );
			foreach ( $spaces as $bn_idx => $bn_row ) {
				$spaces[ $bn_idx ]['is_deleting'] = \BuddyNext\Spaces\SpaceService::is_deleting( (int) $bn_row['id'] );
			}
			$page_ids = array_map( 'absint', $page_ids );
			$ids_in   = implode( ',', array_fill( 0, count( $page_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- counted %d list, every id bound.
			$pending_rows = $wpdb->get_results( $wpdb->prepare( "SELECT space_id, COUNT(*) AS cnt FROM {$wpdb->prefix}bn_space_members WHERE status = 'pending' AND space_id IN ({$ids_in}) GROUP BY space_id", $page_ids ) );
			$pending_map  = array();
			foreach ( (array) $pending_rows as $pr ) {
				$pending_map[ (int) $pr->space_id ] = (int) $pr->cnt;
			}

			$parent_ids   = array_values( array_unique( array_filter( array_map( static fn( array $s ): int => $s['parent_id'], $spaces ) ) ) );
			$parent_names = array();
			if ( $parent_ids ) {
				$parent_ids = array_map( 'absint', $parent_ids );
				$pids_in    = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- counted %d list, every id bound.
				$prows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}bn_spaces WHERE id IN ({$pids_in})", $parent_ids ) );
				foreach ( (array) $prows as $p ) {
					$parent_names[ (int) $p->id ] = (string) $p->name;
				}
			}

			foreach ( $spaces as &$s ) {
				$s['pending_count'] = $pending_map[ $s['id'] ] ?? 0;
				$s['parent_name']   = $s['parent_id'] > 0 ? ( $parent_names[ $s['parent_id'] ] ?? '' ) : '';
			}
			unset( $s );

			// Prime every owner in ONE query. The render loop calls get_userdata()
			// per row for the Owner column; uncached that is a query per row (20 per
			// page), which was the last N+1 left on this screen. \BuddyNext\Profile\AvatarService::prime() fetches
			// them all at once and warms the same cache get_userdata() reads, so the
			// loop below stays unchanged and simply stops hitting the database.
			$owner_ids = array_values(
				array_unique(
					array_filter(
						array_map( static fn( array $s ): int => $s['owner_id'], $spaces )
					)
				)
			);
			if ( $owner_ids ) {
				\BuddyNext\Profile\AvatarService::prime( $owner_ids );
			}
		}

		$pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;

		return compact( 'spaces', 'total', 'pages' );
	}

	/**
	 * Return the total number of spaces in bn_spaces.
	 *
	 * @return int
	 */
	public function get_space_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	// ── Write ──────────────────────────────────────────────────────────────────

	/**
	 * Permanently delete a space and all its associated data.
	 *
	 * Delegates to SpaceService::delete() — the single cleanup routine — so the
	 * admin path cascades the space's posts (and their reactions/comments/
	 * bookmarks/shares/hashtags/poll/feed rows) and clears bn_space_bans /
	 * bn_reports / bn_mod_log / bn_space_members, instead of deleting only the
	 * space + member rows and orphaning everything else. The admin_post handler
	 * has already gated on manage_options, which the service's permission check
	 * also honours. SpaceService::delete() fires buddynext_space_deleted itself.
	 *
	 * @param int $space_id bn_spaces.id.
	 * @return bool|\WP_Error True when the space was deleted, or why it was not.
	 */
	public function delete_space( int $space_id ): bool|\WP_Error {
		return buddynext_service( 'spaces' )->delete( $space_id, get_current_user_id() );
	}

	/**
	 * The result notice for a bulk action, from the counts handle_bulk() measured.
	 *
	 * Warning tone whenever something ticked did not get the action, so "0 spaces
	 * featured." can never read as a success.
	 *
	 * @param string            $action delete|feature|unfeature.
	 * @param array<string,int> $counts done, skipped (not eligible), over_cap, already, failed.
	 * @return array{tone:string,text:string}|null Null for an action with no result to report.
	 */
	public static function bulk_notice( string $action, array $counts ): ?array {
		$done     = (int) ( $counts['done'] ?? 0 );
		$skipped  = (int) ( $counts['skipped'] ?? 0 );
		$over_cap = (int) ( $counts['over_cap'] ?? 0 );
		$already  = (int) ( $counts['already'] ?? 0 );
		$failed   = (int) ( $counts['failed'] ?? 0 );
		$parts    = array();

		switch ( $action ) {
			case 'delete':
				/* translators: %d: number of spaces deleted. */
				$parts[] = sprintf( _n( '%d space deleted.', '%d spaces deleted.', $done, 'buddynext' ), $done );
				if ( $failed > 0 ) {
					/* translators: %d: number of spaces that could not be deleted. */
					$parts[] = sprintf( _n( '%d could not be deleted. It may already be gone.', '%d could not be deleted. They may already be gone.', $failed, 'buddynext' ), $failed );
				}
				break;

			case 'unfeature':
				/* translators: %d: number of spaces unfeatured. */
				$parts[] = sprintf( _n( '%d space unfeatured.', '%d spaces unfeatured.', $done, 'buddynext' ), $done );
				if ( $already > 0 ) {
					/* translators: %d: number of selected spaces that were not featured. */
					$parts[] = sprintf( _n( '%d was not featured.', '%d were not featured.', $already, 'buddynext' ), $already );
				}
				break;

			case 'feature':
				/* translators: %d: number of spaces featured. */
				$parts[] = sprintf( _n( '%d space featured.', '%d spaces featured.', $done, 'buddynext' ), $done );
				if ( $over_cap > 0 ) {
					$parts[] = sprintf(
						/* translators: 1: maximum number of featured spaces, 2: number of spaces skipped. */
						_n( 'You can feature up to %1$d spaces, so %2$d was skipped. Unfeature one first.', 'You can feature up to %1$d spaces, so %2$d were skipped. Unfeature one first.', $over_cap, 'buddynext' ),
						\BuddyNext\Spaces\FeaturedSpaces::limit(),
						$over_cap
					);
				}
				if ( $already > 0 ) {
					/* translators: %d: number of selected spaces already featured. */
					$parts[] = sprintf( _n( '%d was already featured.', '%d were already featured.', $already, 'buddynext' ), $already );
				}
				if ( $skipped > 0 ) {
					/* translators: %d: number of sub-spaces skipped. */
					$parts[] = sprintf( _n( '%d sub-space was skipped, because featured spaces show top-level spaces only.', '%d sub-spaces were skipped, because featured spaces show top-level spaces only.', $skipped, 'buddynext' ), $skipped );
				}
				break;

			default:
				return null;
		}

		return array(
			'tone' => $done < 1 || $skipped + $over_cap + $failed > 0 ? 'warning' : 'success',
			'text' => implode( ' ', $parts ),
		);
	}

	// ── Admin-post handlers ────────────────────────────────────────────────────

	/**
	 * Handle admin_post_bn_bulk_spaces — apply a bulk action to the selected
	 * space IDs (checkbox column). Reuses the same delete_space() service call
	 * the single-row Delete uses.
	 *
	 * @return void
	 */
	public function handle_bulk(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_bulk_spaces' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each element is cast via array_map( 'absint' ) on the next line.
		$raw_ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );

		$counts = array( 'done' => 0 );
		if ( 'delete' === $bulk_action && ! empty( $ids ) ) {
			$counts['failed'] = 0;
			foreach ( $ids as $sid ) {
				// Only a space that is really gone counts as deleted.
				if ( true === $this->delete_space( $sid ) ) {
					++$counts['done'];
				} else {
					++$counts['failed'];
				}
			}
		} elseif ( 'feature' === $bulk_action && ! empty( $ids ) ) {
			$counts = \BuddyNext\Spaces\FeaturedSpaces::add_many( $ids );
		} elseif ( 'unfeature' === $bulk_action && ! empty( $ids ) ) {
			$current = \BuddyNext\Spaces\FeaturedSpaces::get_ids();
			\BuddyNext\Spaces\FeaturedSpaces::set_ids( array_values( array_diff( $current, $ids ) ) );
			$counts['done']    = count( array_intersect( $current, $ids ) );
			$counts['already'] = count( $ids ) - $counts['done'];
		}

		$args = array(
			'page'        => 'buddynext-spaces',
			'bulk_action' => $bulk_action,
		);
		foreach ( $counts as $key => $count ) {
			$args[ 'bulk_' . $key ] = $count;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Feature or unfeature a space from the Directory list.
	 *
	 * Featuring past the cap is refused with a message (the owner unfeatures one
	 * first), matching the Settings picker's cap.
	 *
	 * @return void
	 */
	public function handle_feature(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_feature_space' );

		$space_id = absint( wp_unslash( $_POST['space_id'] ?? 0 ) );
		$feature  = '1' === sanitize_text_field( wp_unslash( $_POST['feature'] ?? '1' ) );
		$current  = \BuddyNext\Spaces\FeaturedSpaces::get_ids();
		$args     = array( 'page' => 'buddynext-spaces' );

		if ( $space_id > 0 ) {
			if ( $feature ) {
				if ( ! in_array( $space_id, $current, true ) ) {
					if ( array() === \BuddyNext\Spaces\FeaturedSpaces::featurable( array( $space_id ) ) ) {
						$args['feature_error'] = 'subspace';
					} elseif ( count( $current ) >= \BuddyNext\Spaces\FeaturedSpaces::limit() ) {
						$args['feature_error'] = 'limit';
					} else {
						$current[] = $space_id;
						\BuddyNext\Spaces\FeaturedSpaces::set_ids( $current );
						$args['featured'] = '1';
					}
				}
			} else {
				\BuddyNext\Spaces\FeaturedSpaces::set_ids( array_values( array_diff( $current, array( $space_id ) ) ) );
				$args['featured'] = '0';
			}
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Make another user the owner of a space (admin_post_bn_transfer_space).
	 *
	 * The new owner is picked from a name search (or typed as a username or email) and may be any user who is not banned
	 * from the space; SpaceService::assign_owner() adds them as a member if they are not
	 * one and demotes the previous owner.
	 *
	 * @return void
	 */
	public function handle_transfer(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_transfer_space' );

		$space_id = absint( wp_unslash( $_POST['space_id'] ?? 0 ) );
		$who      = sanitize_text_field( wp_unslash( $_POST['new_owner'] ?? '' ) );
		// The picked suggestion sends an id; a typed username or email is the fallback.
		$picked = absint( wp_unslash( $_POST['new_owner_id'] ?? 0 ) );
		$user   = $picked > 0 ? get_userdata( $picked ) : ( get_user_by( 'login', $who ) ?: get_user_by( 'email', $who ) );
		$args   = array( 'page' => 'buddynext-spaces' );

		if ( ! $user ) {
			$args['owner_error'] = 'not_found';
		} else {
			$result = ( new \BuddyNext\Spaces\SpaceService() )->assign_owner( $space_id, (int) $user->ID, get_current_user_id() );
			if ( is_wp_error( $result ) ) {
				$args['owner_error'] = $result->get_error_code();
			} else {
				$args['owner'] = 'changed';
			}
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Archive or unarchive a space - a non-destructive retire that keeps content.
	 *
	 * @return void
	 */
	public function handle_archive(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_archive_space' );

		$space_id = absint( wp_unslash( $_POST['space_id'] ?? 0 ) );
		$archive  = '1' === sanitize_text_field( wp_unslash( $_POST['archive'] ?? '1' ) );

		if ( $space_id > 0 ) {
			$service = new \BuddyNext\Spaces\SpaceService();
			if ( $archive ) {
				$service->archive( $space_id, get_current_user_id() );
			} else {
				$service->unarchive( $space_id, get_current_user_id() );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'buddynext-spaces',
					'archived' => $archive ? '1' : '0',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_delete_space form submission.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_delete_space' );

		$space_id = absint( wp_unslash( $_POST['space_id'] ?? 0 ) );
		$deleted  = $space_id > 0 && true === $this->delete_space( $space_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                                => 'buddynext-spaces',
					$deleted ? 'deleted' : 'delete_error' => $deleted ? '1' : 'not_deleted',
					'space_id'                            => $space_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	// ── Private helpers ────────────────────────────────────────────────────────

	/**
	 * Return space counts grouped by type.
	 *
	 * Feeds the stat tiles and the type-filter segment counts, so it runs on EVERY
	 * render of this screen — and a `GROUP BY type` over bn_spaces is a full-table
	 * scan (there is no index on `type`). Uncached, that was a second full scan per
	 * page load on top of the list's own COUNT(*).
	 *
	 * Cached in the object cache and busted whenever a space is created, updated or
	 * deleted (see flush_counts_cache()), so a site with 100k spaces pays for the
	 * scan once rather than on every admin page view.
	 *
	 * @return array<string,int> `total` and one count per registered type.
	 */
	private function get_type_counts(): array {
		global $wpdb;

		$cached = wp_cache_get( self::COUNTS_CACHE_KEY, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$table = $wpdb->prefix . 'bn_spaces';
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT type, COUNT(*) AS cnt FROM {$table} GROUP BY type", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$counts = array( 'total' => 0 ) + array_fill_keys( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->keys(), 0 );

		foreach ( (array) $rows as $row ) {
			$t   = sanitize_key( (string) ( $row['type'] ?? '' ) );
			$cnt = (int) ( $row['cnt'] ?? 0 );
			if ( array_key_exists( $t, $counts ) ) {
				$counts[ $t ] = $cnt;
			}
			$counts['total'] += $cnt;
		}

		wp_cache_set( self::COUNTS_CACHE_KEY, $counts, self::CACHE_GROUP, self::COUNTS_CACHE_TTL );

		return $counts;
	}

	/**
	 * Drop the cached type counts.
	 *
	 * Hooked to every event that changes the number or type of spaces, so the stat
	 * tiles can never go stale. Cheap: one cache delete.
	 *
	 * @return void
	 */
	public static function flush_counts_cache(): void {
		wp_cache_delete( self::COUNTS_CACHE_KEY, self::CACHE_GROUP );
	}
}
