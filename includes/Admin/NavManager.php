<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName
/**
 * BuddyNext Navigation Manager admin page.
 *
 * Three-panel layout matching admin-nav-manager.html:
 *   Left  — Navigation Scope sidebar (Main Nav active; others stubbed).
 *   Center — Sortable list of registered nav tabs with toggle + config trigger.
 *   Right  — Per-item config panel: label, position, page assignment,
 *             visibility, capability, login-required, guest label.
 *
 * Page assignments are stored in individual buddynext_page_* options.
 * Tab overrides (label, order, visibility, etc.) are stored in the single
 * buddynext_nav_overrides option as an associative array keyed by slug.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

/**
 * Manages the BuddyNext frontend navigation — reorder, configure, extend.
 */
class NavManager extends AdminPageBase {

	/**
	 * Filter name used to register / modify navigation tabs.
	 */
	public const FILTER_TABS = 'buddynext_nav_tabs';

	/**
	 * Map of scope slug → WP option key for persisted overrides.
	 *
	 * @var array<string, string>
	 */
	private const SCOPE_OPTION_MAP = array(
		'main'    => 'buddynext_nav_overrides',
		'profile' => 'buddynext_nav_overrides_profile',
		'space'   => 'buddynext_nav_overrides_space',
		'mobile'  => 'buddynext_nav_overrides_mobile',
		'account' => 'buddynext_nav_overrides_account',
	);

	// The page-option and slug-option maps that used to live here were parallel
	// copies of the hub registry (and drifted: PAGE_OPTIONS carried a non-hub
	// 'explore' entry, SLUG_OPTIONS omitted it). Everything now derives from
	// HubRegistry: the Pages & URLs catalogue in page_hub_catalogue(), the
	// per-hub slug flush in PageRouter, and the "managed in Pages & URLs" hint in
	// render_config_panel_for_tab() (which reads HubRegistry::has() plus the one
	// non-hub 'explore' exception).

	/**
	 * WordPress core URL slugs and feed endpoints that must not be used as hub slugs.
	 *
	 * @var array<int, string>
	 */
	private const RESERVED_SLUGS = array(
		'wp-admin',
		'wp-login',
		'wp-content',
		'wp-includes',
		'wp-json',
		'feed',
		'rss',
		'rss2',
		'atom',
		'rdf',
		'comments',
		'trackback',
		'embed',
		'wp-cron',
	);

	/**
	 * Base path to the admin SVG icon directory.
	 */
	private const SVG_DIR = __DIR__ . '/../../assets/svg/admin/';

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_save_nav', array( $this, 'handle_save_nav' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// S6: this form saves via the standard bottom .bn-save-bar (rendered at
		// the end of #bn-nav-form), not a per-tab header button.
		AdminHub::register_tab(
			'settings',
			'navigation',
			__( 'Navigation', 'buddynext' ),
			array( $this, 'render_page' ),
			array(
				'group'    => __( 'Advanced', 'buddynext' ),
				'layout'   => 'wide', // List-detail editor needs edge-to-edge room.
				'subtitle' => $this->get_subtitle(),
			)
		);

		// Pages & URLs — the single place to set every hub's URL slug (the
		// canonical route) and, optionally, back it with a WordPress page.
		add_action( 'admin_post_bn_save_hub_pages', array( $this, 'handle_save_hub_pages' ) );

		AdminHub::register_tab(
			'settings',
			'pages',
			__( 'Pages & URLs', 'buddynext' ),
			array( $this, 'render_pages_tab' ),
			array(
				'position' => 35,
				'subtitle' => __( 'Set the URL for each community hub. Hubs are virtual routes by default; optionally back one with a WordPress page.', 'buddynext' ),
			)
		);
	}

	/**
	 * The full hub catalogue for the Pages & URLs tab.
	 *
	 * Each hub has a URL slug option (the canonical route) and a page option
	 * (an optional WordPress page that backs it). Explore is a special case: it
	 * renders as a view under the Activity feed and has no slug of its own, so
	 * it exposes only the optional backing-page override.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function page_hub_catalogue(): array {
		// Derived from the hub registry — the single source of truth — so a core
		// hub and an add-on hub reach this screen the same way. A hub opts in with
		// admin_managed (false for internal/non-page hubs like onboarding and
		// community_admin); label/desc/default come off the descriptor.
		$catalogue = array();
		foreach ( \BuddyNext\Core\HubRegistry::instance()->all() as $bn_hub ) {
			if ( ! $bn_hub->admin_managed ) {
				continue;
			}
			$catalogue[ $bn_hub->key ] = array(
				'label'    => $bn_hub->admin_label(),
				'desc'     => $bn_hub->admin_desc,
				'slug_opt' => $bn_hub->slug_option,
				'page_opt' => $bn_hub->page_option,
				'default'  => $bn_hub->default_slug,
			);
		}

		/**
		 * Filter the community-hub catalogue shown on the Pages & URLs tab so
		 * addons can register their own routable hub (slug + optional backing page).
		 *
		 * @param array<string, array<string, string>> $catalogue Hub key => { label, desc, slug_opt, page_opt, default }.
		 */
		return (array) apply_filters( 'bn_admin_hub_pages', $catalogue );
	}

	/**
	 * Render the Pages & URLs tab: every hub's slug (canonical route) plus an
	 * optional backing WordPress page. The single place to manage hub URLs.
	 *
	 * @return void
	 */
	public function render_pages_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice routing.
		$notice = isset( $_GET['bn_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['bn_notice'] ) ) : '';
		if ( 'pages_saved' === $notice ) {
			AdminPageBase::render_notice( __( 'Pages & URLs saved.', 'buddynext' ), 'success' );
		} elseif ( 'pages_conflict' === $notice ) {
			AdminPageBase::render_notice( $this->conflict_message(), 'error' );
		} elseif ( 'pages_error' === $notice ) {
			// handle_save_hub_pages() saves the URL slugs first, then attempts any
			// requested page creation; a failed create is skipped (the hub keeps its
			// existing assignment) and the save redirects here. Say exactly that, so
			// the owner does not read the blank screen as a clean success.
			AdminPageBase::render_notice( __( 'Your URL slugs were saved, but a new backing page could not be created. Try again, or choose an existing page for that hub instead.', 'buddynext' ), 'error' );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-settings-form">
			<input type="hidden" name="action" value="bn_save_hub_pages">
			<?php wp_nonce_field( 'bn_save_hub_pages' ); ?>
			<div class="bn-settings-section">
				<div class="bn-ss-header"><span class="bn-ss-title"><?php esc_html_e( 'Community hubs', 'buddynext' ); ?></span></div>
				<div class="bn-ss-body">
					<p class="bn-field-hint">
						<?php esc_html_e( 'Each hub is reachable at your site URL plus its slug. Changing a slug changes the address, and links to the old address redirect to the new one while the hub has a WordPress page. Hubs are virtual routes: assign a WordPress page if you want a real menu entry, page-level SEO, or old links kept after a rename. The hub always shows in place of that page\'s own content.', 'buddynext' ); ?>
					</p>
					<!--
					Scroll host on the WRAPPER, never the table (admin table contract, rule 3):
					a table that scrolls itself pins sticky cells to a box that never moves and
					clips its own rounded corners. Without this the three columns overflowed
					unreachably at tablet width (596px table in a 595px row, no scroll host).
					-->
					<div class="bn-table-wrap__scroll">
						<table class="bn-table bn-pages-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Hub', 'buddynext' ); ?></th>
								<th scope="col"><?php esc_html_e( 'URL slug', 'buddynext' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Backing page (optional)', 'buddynext' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php
						foreach ( $this->page_hub_catalogue() as $hub => $cfg ) :
							$has_slug  = '' !== $cfg['slug_opt'];
							$slug_val  = $has_slug ? (string) get_option( $cfg['slug_opt'], $cfg['default'] ) : '';
							$page_val  = (int) get_option( $cfg['page_opt'], 0 );
							$field_id  = 'bn-hub-' . sanitize_key( $hub );
							$page_live = ( $page_val > 0 && 'publish' === get_post_status( $page_val ) );
							// The hub whose page is the site's front page answers at the site
							// root; its slug address redirects there. Show the real address.
							$is_front = $page_live && 'page' === (string) get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $page_val;
							?>
							<tr>
								<td class="bn-pages-cell--hub">
									<strong><?php echo esc_html( $cfg['label'] ); ?></strong>
									<span class="bn-field-hint"><?php echo esc_html( $cfg['desc'] ); ?></span>
								</td>
								<td class="bn-pages-cell--slug" data-colname="<?php esc_attr_e( 'URL slug', 'buddynext' ); ?>">
									<?php if ( $has_slug ) : ?>
										<?php
										// Named per hub. One of these renders per row, and the hub name
										// lives in the first cell, so without this every slug field on
										// the screen announced identically as an unnamed text box - a
										// screen-reader user could not tell which URL they were editing.
										?>
										<input type="text"
											id="<?php echo esc_attr( $field_id . '-slug' ); ?>"
											name="bn_hub[<?php echo esc_attr( $hub ); ?>][slug]"
											value="<?php echo esc_attr( $slug_val ); ?>"
											aria-label="<?php echo esc_attr( sprintf( /* translators: %s: hub name, e.g. "Activity feed". */ __( '%s URL slug', 'buddynext' ), (string) $cfg['label'] ) ); ?>"
											class="bn-text-input bn-pages-slug-input"
											pattern="[a-z0-9\-]+"
											spellcheck="false"
											placeholder="<?php echo esc_attr( $cfg['default'] ); ?>">
										<?php if ( $is_front ) : ?>
											<span class="bn-field-hint"><?php echo esc_html( trailingslashit( home_url( '/' ) ) ); // bn-route-ok: admin preview, the hub is the front page. ?></span>
											<span class="bn-field-hint"><?php esc_html_e( 'This hub is your site\'s front page, so it opens at the site address. Its slug address redirects there.', 'buddynext' ); ?></span>
										<?php else : ?>
											<?php // nav-manager.js rewrites this as the owner types (data-bn-slug-preview). ?>
											<span class="bn-field-hint" data-bn-slug-preview data-base="<?php echo esc_attr( trailingslashit( home_url( '/' ) ) ); ?>" data-default="<?php echo esc_attr( $cfg['default'] ); ?>"><?php echo esc_html( trailingslashit( home_url( '/' . ( '' !== $slug_val ? $slug_val : $cfg['default'] ) ) ) ); // bn-route-ok: admin preview of the slug being edited. ?></span>
										<?php endif; ?>
										<span class="bn-field-hint"><?php esc_html_e( 'Leave empty to use the default. Old addresses redirect to the new one when the hub has a page.', 'buddynext' ); ?></span>
										<?php // Live availability feedback target. nav-manager.js fills this from admin/slug-check as the owner types; without the element the whole check bails out. ?>
										<span class="bn-cf-hint" aria-live="polite"></span>
									<?php else : ?>
										<span class="bn-field-hint"><?php esc_html_e( 'Renders under Activity feed', 'buddynext' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="bn-pages-cell--page" data-colname="<?php esc_attr_e( 'Backing page (optional)', 'buddynext' ); ?>">
									<?php
									// A real <label for>, not an aria arg: wp_dropdown_pages() builds its
									// <select> by hand and accepts no aria attribute, so one passed in
									// $args is silently dropped. Without it every page dropdown on this
									// screen announces as "— None —" with nothing to say which hub it
									// maps - one renders per row.
									?>
									<label for="<?php echo esc_attr( $field_id . '-page' ); ?>" class="screen-reader-text">
										<?php
										printf(
											/* translators: %s: hub name, e.g. "Activity feed". */
											esc_html__( 'WordPress page for %s', 'buddynext' ),
											esc_html( (string) $cfg['label'] )
										);
										?>
									</label>
									<?php
									// wp_dropdown_pages() echoes its markup; arg strings escaped here for WPCS.
									wp_dropdown_pages(
										array(
											'name'     => esc_attr( 'bn_hub[' . $hub . '][page_id]' ),
											'id'       => esc_attr( $field_id . '-page' ),
											'selected' => absint( $page_val ),
											'show_option_none' => esc_html__( 'None', 'buddynext' ),
											'option_none_value' => '0',
										)
									);
									?>
									<?php if ( $page_live ) : ?>
										<span class="bn-field-hint">
											<a href="<?php echo esc_url( (string) get_permalink( $page_val ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'buddynext' ); ?></a>
											&nbsp;·&nbsp;
											<a href="<?php echo esc_url( (string) get_edit_post_link( $page_val ) ); ?>"><?php esc_html_e( 'Edit', 'buddynext' ); ?></a>
										</span>
									<?php else : ?>
										<label class="bn-check-row bn-pages-create">
											<input type="checkbox" name="bn_hub[<?php echo esc_attr( $hub ); ?>][create]" value="1">
											<?php esc_html_e( 'Create page', 'buddynext' ); ?>
										</label>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					</div><!-- .bn-table-wrap__scroll -->
				</div>
			</div>
			<?php $this->render_save_bar(); ?>
		</form>
		<?php
	}

	/**
	 * The first hub in a submitted set whose slug is taken, or null when all are free.
	 *
	 * @param array<string, mixed> $raw Hub key => { slug, page_id, create }, unslashed.
	 * @return array{on:string, slug:string, kind:string, hub?:string, post_id?:int}|null
	 */
	public function hub_pages_conflict( array $raw ): ?array {
		$seen = array();
		foreach ( $this->page_hub_catalogue() as $hub => $cfg ) {
			if ( '' === $cfg['slug_opt'] ) {
				continue;
			}
			$slug = sanitize_title( (string) ( ( (array) ( $raw[ $hub ] ?? array() ) )['slug'] ?? '' ) );
			if ( '' === $slug ) {
				$slug = $cfg['default'];
			}
			$selected_page_id = absint( ( (array) ( $raw[ $hub ] ?? array() ) )['page_id'] ?? 0 );
			$conflict         = $this->slug_conflict( $slug, (string) $hub, absint( get_option( $cfg['page_opt'], 0 ) ), $selected_page_id, array_flip( $seen ) );
			if ( null !== $conflict ) {
				return $conflict + array(
					'on'   => (string) $hub,
					'slug' => (string) $slug,
				);
			}
			$seen[ $slug ] = $hub;
		}
		return null;
	}

	/**
	 * Write every hub's slug and backing page. The caller has run hub_pages_conflict().
	 *
	 * @param array<string, mixed> $raw Hub key => { slug, page_id, create }, unslashed.
	 * @return bool False when a page the owner asked for could not be created.
	 */
	public function store_hub_pages( array $raw ): bool {
		$create_failed = false;
		$assigned      = array();
		foreach ( $this->page_hub_catalogue() as $hub => $cfg ) {
			$hub_data       = (array) ( $raw[ $hub ] ?? array() );
			$effective_slug = '';
			if ( '' !== $cfg['slug_opt'] ) {
				$slug           = sanitize_title( (string) ( $hub_data['slug'] ?? '' ) );
				$effective_slug = '' !== $slug ? $slug : (string) $cfg['default'];
				update_option( $cfg['slug_opt'], $effective_slug );
			}

			$previous_page_id = absint( get_option( $cfg['page_opt'], 0 ) );
			$page_id          = absint( $hub_data['page_id'] ?? 0 );
			// "Create a page now" — only when none is selected, so a chosen page
			// is never silently replaced by a new blank one.
			if ( 0 === $page_id && ! empty( $hub_data['create'] ) ) {
				$page_id = $this->create_hub_backing_page( (string) $cfg['label'], $effective_slug );
				if ( 0 === $page_id ) {
					// Creation failed — do NOT store 0 (that orphans the hub's
					// existing assignment) and do NOT report success.
					$create_failed = true;
					continue;
				}
			}
			update_option( $cfg['page_opt'], $page_id );

			$this->reconcile_backing_page( $page_id, $previous_page_id, $effective_slug );
			$assigned[ $page_id ] = $effective_slug;
		}

		// Two hubs trading slugs in one save: the first page reconciled could not take
		// a slug the second hub's page still held, so WordPress suffixed it. The second
		// page has moved by now; give the first its slug.
		foreach ( $assigned as $page_id => $slug ) {
			if ( $page_id > 0 && '' !== $slug && get_post_field( 'post_name', $page_id ) !== $slug ) {
				$this->reconcile_backing_page( $page_id, $page_id, $slug );
			}
		}

		return ! $create_failed;
	}

	/**
	 * Persist the Pages & URLs tab — validates slugs against reserved words,
	 * each other, and existing non-hub content (aborting the whole save on any
	 * conflict so the admin never gets a half-applied set), then writes each
	 * hub's slug + optional page option.
	 *
	 * @return void
	 */
	public function handle_save_hub_pages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_save_hub_pages' );

		$pages_url = AdminHub::tab_url( 'settings', 'pages' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field sanitized in hub_pages_conflict() and store_hub_pages().
		$raw      = (array) wp_unslash( $_POST['bn_hub'] ?? array() );
		$conflict = $this->hub_pages_conflict( $raw );
		if ( null !== $conflict ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'bn_notice'         => 'pages_conflict',
						'bn_conflict_hub'   => $conflict['on'],
						'bn_conflict_kind'  => $conflict['kind'],
						'bn_conflict_other' => $conflict['hub'] ?? '',
						'bn_conflict_page'  => $conflict['post_id'] ?? 0,
						'bn_conflict_slug'  => $conflict['slug'],
					),
					$pages_url
				)
			);
			exit;
		}

		wp_safe_redirect(
			add_query_arg( 'bn_notice', $this->store_hub_pages( $raw ) ? 'pages_saved' : 'pages_error', $pages_url )
		);
		exit;
	}

	/**
	 * Keep a hub's backing page consistent with the hub after a save.
	 *
	 * A hub's backing page has an identity — its slug and its published state —
	 * that the hub never maintained, so three symptoms shared one cause:
	 *
	 *   1. Renaming a hub left the old URL live. The option moved; the page kept
	 *      its post_name, and WordPress went on resolving the old path to it.
	 *   2. Reassigning a hub to a different page orphaned the old one, still
	 *      published at its own URL.
	 *   3. A backing page in the trash still counted, because hub_page_id() gates
	 *      on get_post_type() === 'page', which is true for a trashed page.
	 *
	 * Symptoms 1 and 2 are worse than a stale URL. The installer seeds these pages
	 * with the hub's SHORTCODE in their content, so the abandoned path still renders
	 * the hub — through the shortcode, not dispatch_hub_template(), which means it
	 * bypasses every guard that lives in that method: the private-community
	 * lockdown, the per-feature toggles, the DM gate. A site that turns Spaces off,
	 * or closes the community to members only, still had a reachable copy at any
	 * slug it had ever used.
	 *
	 * Owner decision (2026-08-29): the old URL 404s. Not a 301 — a redirect keeps
	 * the abandoned page published and therefore keeps the shortcode reachable to
	 * anything that finds it another way, which is the exposure rather than the
	 * broken link. So the page is unpublished, and WordPress stops resolving it.
	 *
	 * @param int    $page_id          The page the hub now points at (0 = none).
	 * @param int    $previous_page_id The page it pointed at before this save.
	 * @param string $slug             The hub's effective slug after this save.
	 * @return void
	 */
	private function reconcile_backing_page( int $page_id, int $previous_page_id, string $slug ): void {
		// The hub stopped pointing at a page: retire the old one so it cannot go on
		// serving hub content at its own URL.
		if ( $previous_page_id > 0 && $previous_page_id !== $page_id && 'page' === get_post_type( $previous_page_id ) ) {
			wp_update_post(
				array(
					'ID'          => $previous_page_id,
					'post_status' => 'draft',
				)
			);
		}

		if ( $page_id <= 0 ) {
			return;
		}

		$page = get_post( $page_id );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return;
		}

		$update = array( 'ID' => $page_id );

		// A trashed page still answers get_post_type() === 'page', so the hub kept
		// pointing at it for queried_object_id and SEO while it was in the bin.
		if ( 'publish' !== $page->post_status ) {
			$update['post_status'] = 'publish';
		}

		if ( '' !== $slug && $slug !== $page->post_name ) {
			// A draft still holding the slug (the page retired above, or one 1.3.1 left
			// behind) would make WordPress suffix this page "-2" (card 10580057308).
			$this->release_slug( $slug, $page_id );
			$update['post_name'] = $slug;
		}

		if ( count( $update ) > 1 ) {
			wp_update_post( $update );
		}
	}

	/**
	 * The one slug rule for Pages & URLs, shared by the save and the live probe.
	 *
	 * A slug is taken by a reserved word, by another hub, or by a page or post that
	 * can serve the address: published, private, scheduled or pending. Those belong
	 * to the owner, so they are named and never renamed. A draft cannot serve an
	 * address (WordPress treats a draft slug as provisional), so it is not a
	 * conflict; release_slug() moves it off when the hub's page takes the slug.
	 *
	 * @param string               $slug         Sanitized slug.
	 * @param string               $hub          Hub being saved.
	 * @param int                  $assigned_id  Page the hub points at now.
	 * @param int                  $selected_id  Page chosen for the hub in this save.
	 * @param array<string,string> $other_hubs Hub key => slug for the other hubs.
	 * @return array{kind:string, hub?:string, post_id?:int}|null Null when the slug is free.
	 */
	private function slug_conflict( string $slug, string $hub, int $assigned_id, int $selected_id, array $other_hubs ): ?array {
		if ( in_array( $slug, self::RESERVED_SLUGS, true ) ) {
			return array( 'kind' => 'reserved' );
		}
		foreach ( $other_hubs as $other => $other_slug ) {
			if ( (string) $other !== $hub && $other_slug === $slug ) {
				return array(
					'kind' => 'hub',
					'hub'  => (string) $other,
				);
			}
		}
		$holders = get_posts(
			array(
				'name'             => $slug,
				'post_type'        => array( 'page', 'post' ),
				'post_status'      => array( 'publish', 'private', 'future', 'pending' ),
				'post_parent'      => 0,
				'posts_per_page'   => 3,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		foreach ( $holders as $holder ) {
			if ( (int) $holder !== $assigned_id && (int) $holder !== $selected_id ) {
				return array(
					'kind'    => 'page',
					'post_id' => (int) $holder,
				);
			}
		}
		return null;
	}

	/**
	 * The Pages & URLs conflict notice: which hub, which slug, and what holds it.
	 *
	 * Reads the redirect's query args; hub keys are checked against the catalogue
	 * and the page id is resolved here, so nothing from the URL is printed raw.
	 *
	 * @return string Plain text; AdminPageBase::render_notice() escapes it.
	 */
	private function conflict_message(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice routing.
		$hub     = sanitize_key( wp_unslash( (string) ( $_GET['bn_conflict_hub'] ?? '' ) ) );
		$other   = sanitize_key( wp_unslash( (string) ( $_GET['bn_conflict_other'] ?? '' ) ) );
		$kind    = sanitize_key( wp_unslash( (string) ( $_GET['bn_conflict_kind'] ?? '' ) ) );
		$slug    = sanitize_title( wp_unslash( (string) ( $_GET['bn_conflict_slug'] ?? '' ) ) );
		$page_id = absint( $_GET['bn_conflict_page'] ?? 0 );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $this->conflict_text( $hub, $slug, $kind, $other, $page_id );
	}

	/**
	 * What to tell the owner about a hub_pages_conflict() result.
	 *
	 * @param string $hub     Hub that could not be saved.
	 * @param string $slug    The slug asked for.
	 * @param string $kind    reserved, hub or page.
	 * @param string $other   The hub that holds the slug, when kind is hub.
	 * @param int    $page_id The page or post that holds it, when kind is page.
	 * @return string Plain text.
	 */
	public function conflict_text( string $hub, string $slug, string $kind, string $other = '', int $page_id = 0 ): string {
		$catalogue = $this->page_hub_catalogue();
		$generic   = __( 'That URL slug is already used by another hub or an existing page. Nothing was saved: change the slug and try again.', 'buddynext' );
		if ( ! isset( $catalogue[ $hub ] ) || '' === $slug ) {
			return $generic;
		}
		$hub_label = (string) $catalogue[ $hub ]['label'];

		if ( 'reserved' === $kind ) {
			/* translators: 1: URL slug, 2: hub name. */
			return sprintf( __( '"%1$s" is a WordPress address and cannot be the %2$s URL. Nothing was saved: choose another slug.', 'buddynext' ), $slug, $hub_label );
		}
		if ( 'hub' === $kind && isset( $catalogue[ $other ] ) ) {
			/* translators: 1: URL slug, 2: hub name, 3: the other hub's name. */
			return sprintf( __( '"%1$s" cannot be the %2$s URL because %3$s already uses it. Nothing was saved: give each hub its own slug.', 'buddynext' ), $slug, $hub_label, (string) $catalogue[ $other ]['label'] );
		}
		// The id arrives in the URL: name only a page or post this admin may read.
		$holder = $page_id > 0 ? get_post( $page_id ) : null;
		if ( 'page' === $kind && $holder instanceof \WP_Post
			&& in_array( $holder->post_type, array( 'page', 'post' ), true )
			&& current_user_can( 'read_post', $holder->ID )
		) {
			return sprintf(
				/* translators: 1: URL slug, 2: hub name, 3: page or post title, 4: its status (Published, Private, Scheduled, Pending). */
				__( '"%1$s" cannot be the %2$s URL because the page "%3$s" (%4$s) already uses it. Nothing was saved: choose that page as the %2$s page, change its slug, or choose another slug.', 'buddynext' ),
				$slug,
				$hub_label,
				'' !== $holder->post_title ? $holder->post_title : __( '(no title)', 'buddynext' ),
				(string) ( get_post_status_object( $holder->post_status )->label ?? $holder->post_status )
			);
		}
		return $generic;
	}

	/**
	 * Move draft pages off a slug the hub's page is about to take.
	 *
	 * Only drafts: a private, scheduled or pending page is the owner's and stops the
	 * save in slug_conflict() instead.
	 *
	 * @param string $slug    Slug to free.
	 * @param int    $keep_id The hub's page, left alone.
	 * @return void
	 */
	private function release_slug( string $slug, int $keep_id ): void {
		$drafts = get_posts(
			array(
				'name'             => $slug,
				'post_type'        => 'page',
				'post_status'      => 'draft',
				'post_parent'      => 0,
				'post__not_in'     => array( $keep_id ),
				'posts_per_page'   => 10,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		foreach ( $drafts as $draft_id ) {
			wp_update_post(
				array(
					'ID'        => (int) $draft_id,
					'post_name' => self::retired_name( $slug ),
				)
			);
		}
	}

	/**
	 * The address a retired hub page moves to: its old slug with a "-retired" suffix.
	 *
	 * @param string $name Current post_name.
	 * @return string
	 */
	private static function retired_name( string $name ): string {
		return ( '' === $name || str_ends_with( $name, '-retired' ) ) ? $name : $name . '-retired';
	}

	/**
	 * Create a published WordPress page to back a hub and return its ID.
	 *
	 * The hub renders through PageRouter regardless of page content, so the page
	 * is created empty — it exists only to give the hub a real WP page (menus,
	 * SEO, page-builder). Returns 0 on failure.
	 *
	 * @param string $label Hub label, used as the page title.
	 * @param string $slug  Hub URL slug, used as post_name so the page permalink
	 *                      matches the hub route. Empty falls back to WordPress's
	 *                      title-derived slug.
	 * @return int New page ID, or 0 on failure.
	 */
	private function create_hub_backing_page( string $label, string $slug = '' ): int {
		$args = array(
			'post_title'   => $label,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_content' => '',
		);
		// Match the created page's slug to the hub's configured URL slug. Without it
		// WordPress derives post_name from the title ("Activity feed" -> activity-feed)
		// and the page permalink no longer matches the hub route — the divergence
		// Installer::create_hub_pages() avoids by setting post_name the same way.
		if ( '' !== $slug ) {
			$args['post_name'] = $slug;
		}
		$page_id = wp_insert_post( $args, true );
		return ( $page_id && ! is_wp_error( $page_id ) ) ? (int) $page_id : 0;
	}

	/**
	 * Enqueue the Nav Manager admin script on this page only.
	 *
	 * The matching CSS lives in assets/css/bn-admin.css and is enqueued
	 * globally for all BuddyNext admin pages by AssetService.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		// Navigation is a tab inside the Settings hub (page=buddynext,
		// tab=navigation), not a standalone page — gate on that, not the old
		// `buddynext_page_buddynext-nav` hook suffix (which never matches now, so
		// the reorder/slug JS silently failed to load).
		// Also on Pages & URLs: that tab renders the per-hub slug inputs, and the
		// live availability check in this script is the only consumer of the
		// admin/slug-check endpoint. Gating on 'navigation' alone meant the script
		// never loaded on the one screen the check exists for — the third and
		// outermost reason the feature was dead code (the other two: the selector
		// looked for a field name this admin never renders, and the markup had no
		// .bn-cf-hint element to write into).
		if ( ! AdminHub::is_active( 'settings', 'navigation' ) && ! AdminHub::is_active( 'settings', 'pages' ) ) {
			return;
		}

		$plugin_url = defined( 'BUDDYNEXT_FILE' )
			? plugin_dir_url( (string) constant( 'BUDDYNEXT_FILE' ) )
			: plugins_url( '/', __DIR__ . '/../../buddynext.php' );

		$version = defined( 'BUDDYNEXT_VERSION' ) ? (string) constant( 'BUDDYNEXT_VERSION' ) : '1.0.0';

		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_enqueue_script(
			'bn-nav-manager',
			$plugin_url . 'assets/js/admin/nav-manager.js',
			array( 'jquery', 'jquery-ui-sortable', 'wp-i18n' ),
			$version,
			true
		);

		wp_set_script_translations( 'bn-nav-manager', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		$first_slug = '';
		$main_tabs  = $this->get_tabs_for_scope( 'main' );
		if ( ! empty( $main_tabs ) ) {
			$first_slug = sanitize_key( (string) ( $main_tabs[0]['slug'] ?? '' ) );
		}

		wp_localize_script(
			'bn-nav-manager',
			'bnNavManager',
			array(
				'firstSlug' => $first_slug,
				'restUrl'   => esc_url_raw( rest_url( 'buddynext/v1/' ) ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'      => array(
					'slugHint'  => __( 'URL path for this hub, for example "members" → /members/. Saving flushes rewrite rules automatically.', 'buddynext' ),
					'slugFree'  => __( 'Slug is available', 'buddynext' ),
					'slugWarn'  => __( 'A page already uses this slug. Saving will be refused unless you choose that page as this hub\'s page.', 'buddynext' ),
					'slugBlock' => __( 'This slug is reserved or used by another hub', 'buddynext' ),
				),
			)
		);
	}

	// ── Tab registry ──────────────────────────────────────────────────────────

	/**
	 * Return the sorted, override-applied list of registered navigation tabs.
	 *
	 * This builds the catalogue the admin nav editor renders. The
	 * `buddynext_nav_tabs` filter lets third-party code inject, remove, or
	 * reorder tabs in that editor; admin overrides stored via this page are
	 * applied last and take precedence over filter output.
	 *
	 * Front-end rendering is separate: the rail + mobile bar each apply their own
	 * per-surface filter (`buddynext_rail_items`, `buddynext_mobile_nav_items`),
	 * while the profile AND space tab bars flow through the unified Nav registry
	 * (`buddynext_nav_items`, per surface). The admin overrides saved here are
	 * mirrored onto them by Nav\NavOverrides. A
	 * main-nav tab registered programmatically through `buddynext_nav_tabs`
	 * (with a `url`) is additionally surfaced on the left rail by
	 * Nav\NavOverrides::apply_rail so the documented filter reaches the front
	 * end too.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_tabs(): array {
		$defaults = $this->default_tabs();

		/**
		 * Filter the BuddyNext navigation tabs.
		 *
		 * Each tab is an array with keys: slug, label, order, icon,
		 * description, capability.  Add 'custom' => true for non-core tabs.
		 *
		 * @param array<int, array<string, mixed>> $tabs Registered tab entries.
		 */
		$tabs = (array) apply_filters( self::FILTER_TABS, $defaults );

		foreach ( $tabs as &$tab ) {
			if ( ! isset( $tab['order'] ) ) {
				$tab['order'] = 10;
			}
		}
		unset( $tab );

		$overrides = $this->get_overrides();

		foreach ( $tabs as &$tab ) {
			$slug = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
			if ( ! isset( $overrides[ $slug ] ) ) {
				continue;
			}
			$ov = $overrides[ $slug ];

			foreach ( array( 'label', 'icon', 'visibility', 'capability', 'guest_label' ) as $field ) {
				if ( isset( $ov[ $field ] ) && '' !== $ov[ $field ] ) {
					$tab[ $field ] = sanitize_text_field( (string) $ov[ $field ] );
				}
			}
			if ( isset( $ov['order'] ) ) {
				$tab['order'] = (int) $ov['order'];
			}
			if ( isset( $ov['hidden'] ) ) {
				$tab['hidden'] = (bool) $ov['hidden'];
			}
			if ( isset( $ov['login_required'] ) ) {
				$tab['login_required'] = (bool) $ov['login_required'];
			}
		}
		unset( $tab );

		usort(
			$tabs,
			fn( array $a, array $b ) => ( $a['order'] ?? 10 ) <=> ( $b['order'] ?? 10 )
		);

		return $tabs;
	}

	/**
	 * Return the slug of the currently active main-nav tab.
	 *
	 * Reads the `bn_nav_scope` request parameter (set by JS when the admin
	 * clicks a scope in the sidebar). Falls back to the first tab slug.
	 *
	 * @return string Active tab slug.
	 */
	public function get_active_tab(): string {
		$tabs = $this->get_tabs();
		if ( empty( $tabs ) ) {
			return '';
		}
		$requested = sanitize_key( (string) ( $_GET['bn_nav_scope'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( $tabs as $tab ) {
			if ( sanitize_key( (string) ( $tab['slug'] ?? '' ) ) === $requested ) {
				return $requested;
			}
		}
		return sanitize_key( (string) ( $tabs[0]['slug'] ?? '' ) );
	}

	/**
	 * Map of slug => default (translatable) label for a scope's core tabs.
	 *
	 * Built from the same default_* source the editor renders from, so the
	 * save handler can tell a genuine rename from a default-matching submit
	 * within one request/locale (a reliable comparison — both sides are the
	 * current locale). Used by the save handler to decide whether to persist a
	 * label override, and by the one-time default-label cleanup migration.
	 *
	 * @param string $scope One of: main, profile, space, mobile.
	 * @return array<string,string> Slug => default label.
	 */
	public function default_label_map( string $scope ): array {
		$defaults = $this->catalogue( $scope );

		$map = array();
		foreach ( $defaults as $tab ) {
			$slug = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
			if ( '' !== $slug ) {
				$map[ $slug ] = sanitize_text_field( (string) ( $tab['label'] ?? '' ) );
			}
		}
		return $map;
	}

	/**
	 * The menus this screen edits.
	 *
	 * @since 1.3.5
	 *
	 * @return string[]
	 */
	public static function scopes(): array {
		return array_keys( self::SCOPE_OPTION_MAP );
	}

	/**
	 * Change some tabs of one menu; every other tab stays as the screen shows it.
	 *
	 * @since 1.3.5
	 *
	 * @param string                           $scope   One of scopes().
	 * @param array<int, array<string, mixed>> $changes Each with the slug, and label, order, hidden, visibility, login_required, guest_label, url or remove.
	 * @param array<string, string>            $add     label and url of a link to add.
	 * @return true|\WP_Error
	 */
	public function change_tabs( string $scope, array $changes, array $add = array() ): bool|\WP_Error {
		$rows = array();
		foreach ( $this->get_tabs_for_scope( $scope ) as $tab ) {
			$rows[ sanitize_key( (string) $tab['slug'] ) ] = $tab;
		}
		foreach ( $changes as $change ) {
			$slug = (string) $change['slug'];
			if ( ! isset( $rows[ $slug ] ) ) {
				/* translators: 1: tab name sent, 2: names of the tabs there are. */
				return new \WP_Error( 'buddynext_no_tab', sprintf( __( 'No such tab: %1$s. Use one of: %2$s', 'buddynext' ), $slug, implode( ', ', array_keys( $rows ) ) ), array( 'status' => 400 ) );
			}
			if ( ! empty( $change['remove'] ) && empty( $rows[ $slug ]['custom'] ) ) {
				return new \WP_Error( 'buddynext_tab_built_in', __( 'Only a link you added can be removed. Hide this tab instead.', 'buddynext' ), array( 'status' => 400 ) );
			}
			if ( isset( $change['url'] ) && ( empty( $rows[ $slug ]['custom'] ) || '' === self::sanitize_tab_url( (string) $change['url'] ) ) ) {
				return new \WP_Error( 'buddynext_bad_tab_url', __( 'Only a link you added has an address, and it must be a full address or start with / or #.', 'buddynext' ), array( 'status' => 400 ) );
			}
			$rows[ $slug ]           = $change + $rows[ $slug ];
			$rows[ $slug ]['delete'] = ! empty( $change['remove'] );
		}
		if ( $add && ( '' === trim( (string) $add['label'] ) || '' === self::sanitize_tab_url( (string) $add['url'] ) ) ) {
			return new \WP_Error( 'buddynext_bad_tab_url', __( 'A new link needs a name and an address: a full address, or one that starts with / or #.', 'buddynext' ), array( 'status' => 400 ) );
		}
		$this->store_tabs(
			array( $scope => array_filter( $rows, static fn( array $row ): bool => empty( $row['hidden'] ) ) ),
			array( $scope => $rows ),
			$add ? array( $scope => $add ) : array()
		);
		return true;
	}

	/**
	 * Return the sorted, override-applied tab list for any scope.
	 *
	 * Applies the relevant filter and merges admin overrides.
	 *
	 * @param string                                   $scope     One of: main, profile, space, mobile.
	 * @param array<string, array<string, mixed>>|null $overrides Overrides to apply; null reads the stored ones, array() gives the defaults.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_tabs_for_scope( string $scope, ?array $overrides = null ): array {
		$defaults = $this->catalogue( $scope );

		$overrides = $overrides ?? $this->get_overrides_for_scope( $scope );

		foreach ( $defaults as &$tab ) {
			if ( ! isset( $tab['order'] ) ) {
				$tab['order'] = 10;
			}
			$slug = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
			if ( ! isset( $overrides[ $slug ] ) ) {
				continue;
			}
			$ov = $overrides[ $slug ];
			foreach ( array( 'label', 'icon', 'visibility', 'capability', 'guest_label' ) as $field ) {
				if ( isset( $ov[ $field ] ) && '' !== $ov[ $field ] ) {
					$tab[ $field ] = sanitize_text_field( (string) $ov[ $field ] );
				}
			}
			if ( isset( $ov['order'] ) ) {
				$tab['order'] = (int) $ov['order'];
			}
			if ( isset( $ov['hidden'] ) ) {
				$tab['hidden'] = (bool) $ov['hidden'];
			}
			if ( isset( $ov['login_required'] ) ) {
				$tab['login_required'] = (bool) $ov['login_required'];
			}
		}
		unset( $tab );

		// Append custom tabs stored in overrides.
		foreach ( $overrides as $slug => $ov ) {
			if ( empty( $ov['custom'] ) ) {
				continue;
			}
			// Skip if already in defaults.
			$already = false;
			foreach ( $defaults as $t ) {
				if ( sanitize_key( (string) ( $t['slug'] ?? '' ) ) === $slug ) {
					$already = true;
					break;
				}
			}
			if ( $already ) {
				continue;
			}
			$defaults[] = array(
				'slug'        => $slug,
				'label'       => sanitize_text_field( (string) ( $ov['label'] ?? $slug ) ),
				'order'       => (int) ( $ov['order'] ?? 99 ),
				// Honour the icon chosen in the picker (persisted by handle_save_nav);
				// fall back to the generic glyph only when none was saved. Previously
				// hardcoded to 'tab-custom', so the picker was a no-op for custom tabs.
				'icon'        => '' !== (string) ( $ov['icon'] ?? '' ) ? sanitize_key( (string) $ov['icon'] ) : 'tab-custom',
				'description' => sanitize_text_field( (string) ( $ov['description'] ?? '' ) ),
				'capability'  => sanitize_text_field( (string) ( $ov['capability'] ?? 'read' ) ),
				'url'         => self::sanitize_tab_url( (string) ( $ov['url'] ?? '' ) ),
				'hidden'      => (bool) ( $ov['hidden'] ?? false ),
				'custom'      => true,
			);
		}

		if ( in_array( $scope, array( 'profile', 'space' ), true ) ) {
			$defaults = $this->number_in_site_order( $scope, $defaults, $overrides );
		}

		// Sub-tabs list right under their parent, in their own order.
		$top = array();
		foreach ( $defaults as $t ) {
			if ( empty( $t['parent'] ) ) {
				$top[ (string) $t['slug'] ] = (int) ( $t['order'] ?? 10 );
			}
		}
		$sort_key = static fn( array $t ): array => empty( $t['parent'] )
			? array( (int) ( $t['order'] ?? 10 ), 0, 0 )
			: array( $top[ $t['parent'] ] ?? 999, 1, (int) ( $t['order'] ?? 10 ) );
		usort( $defaults, static fn( array $a, array $b ): int => $sort_key( $a ) <=> $sort_key( $b ) );

		return $defaults;
	}

	/**
	 * Every tab the editor lists for a scope.
	 *
	 * Profile and space tabs come from the Nav registry, the same source the
	 * front end renders, so a tab registered later (Portfolio, About, Network,
	 * an integration's tab) is always manageable here. The static lists below
	 * only add descriptions and icons, and keep a row for a core tab whose
	 * feature is switched off. Order is the registered priority, the value the
	 * front end sorts by. Sub-tabs carry their parent so they list under it.
	 *
	 * @param string $scope One of: main, profile, space, mobile, account.
	 * @return array<int, array<string, mixed>>
	 */
	private function catalogue( string $scope ): array {
		switch ( $scope ) {
			case 'profile':
				$static = $this->default_profile_tabs();
				break;
			case 'space':
				$static = $this->default_space_tabs();
				break;
			case 'mobile':
				return $this->default_mobile_tabs();
			case 'account':
				return $this->default_account_tabs();
			default:
				return $this->default_tabs();
		}

		// Core tabs registered in code with no row in the static list:
		// slug => array( description, icon ).
		$core = array(
			'profile' => array(
				'about'       => array( __( 'Profile fields and bio', 'buddynext' ), 'tab-about' ),
				'scheduled'   => array( __( 'The member\'s scheduled posts (shown to them only)', 'buddynext' ), 'clock' ),
				'pending'     => array( __( 'The member\'s posts awaiting review (shown to them only)', 'buddynext' ), 'inbox' ),
				'files'       => array( __( 'The member\'s own documents (shown to them only)', 'buddynext' ), 'file-text' ),
				'network'     => array( __( 'Connections, followers and following', 'buddynext' ), 'tab-connections' ),
				'discussions' => array( __( 'Discussions the member has published (Jetonomy)', 'buddynext' ), 'message-square' ),
				'articles'    => array( __( 'Articles the member has written (Member Blog)', 'buddynext' ), 'file-text' ),
				'portfolio'   => array( __( 'Panels that integrations add for the member, such as listings or courses', 'buddynext' ), 'briefcase' ),
			),
			'space'   => array(
				'files'       => array( __( 'Documents shared inside this space', 'buddynext' ), 'file-text' ),
				'leaderboard' => array( __( 'Members of this space ranked by points', 'buddynext' ), 'award' ),
				'moderation'  => array( __( 'Review queue for space moderators', 'buddynext' ), 'shield' ),
				'discussions' => array( __( 'Link to this space\'s forum (Jetonomy)', 'buddynext' ), 'message-square' ),
			),
		);

		$tabs = array();
		foreach ( $static as $tab ) {
			$tabs[ sanitize_key( (string) $tab['slug'] ) ] = $tab + array( 'core' => true );
		}

		$labels = array();
		$items  = array();
		foreach ( \BuddyNext\Nav\NavRegistry::instance()->registered( $scope ) as $item ) {
			$id = sanitize_key( (string) ( $item['id'] ?? '' ) );
			if ( '' === $id || 'primary' !== ( $item['layer'] ?? '' ) || isset( $items[ $id ] ) ) {
				continue;
			}
			$items[ $id ]  = $item;
			$labels[ $id ] = sanitize_text_field( (string) ( $item['label'] ?? $id ) );
		}

		foreach ( $items as $id => $item ) {
			$parent = sanitize_key( (string) ( $item['parent'] ?? '' ) );
			$known  = $tabs[ $id ] ?? array();
			if ( '' !== $parent && isset( $labels[ $parent ] ) ) {
				/* translators: %1$s: label of the parent tab, e.g. "Network". */
				$description = sprintf( __( 'Sub-tab inside %1$s. Hidden whenever %1$s is hidden.', 'buddynext' ), $labels[ $parent ] );
			} else {
				$description = $known['description']
					?? $core[ $scope ][ $id ][0]
					?? ( '' !== (string) ( $item['description'] ?? '' ) ? sanitize_text_field( (string) $item['description'] ) : __( 'Added by another plugin', 'buddynext' ) );
			}
			$tabs[ $id ] = array(
				'slug'            => $id,
				'label'           => $labels[ $id ],
				'order'           => (int) ( $item['priority'] ?? 50 ),
				'icon'            => $known['icon'] ?? $core[ $scope ][ $id ][1] ?? ( '' !== (string) ( $item['icon'] ?? '' ) ? sanitize_key( (string) $item['icon'] ) : 'tab-custom' ),
				'description'     => $description,
				'capability'      => 'read',
				'parent'          => isset( $labels[ $parent ] ) ? $parent : '',
				'parent_label'    => $labels[ $parent ] ?? '',
				'core'            => isset( $known['slug'] ) || isset( $core[ $scope ][ $id ] ),
				'integration'     => sanitize_key( (string) ( $item['integration'] ?? '' ) ),
				// A sub-switch of that integration that also gates this tab (e.g. blog > spaces).
				'integration_sub' => sanitize_key( (string) ( $item['integration_sub'] ?? '' ) ),
			);
		}

		return array_values( $tabs );
	}

	/**
	 * Number profile/space rows 10, 20, 30 in the order members see them.
	 *
	 * The order comes from the Nav registry (priority, before/after anchors and
	 * saved positions, as Nav\NavOverrides applies them), with the owner's own
	 * custom tabs placed by their saved position. Sub-tabs are numbered within
	 * their parent. So the editor shows the site's real order, and a plain save
	 * stores that same order. Rows the site does not show (a core tab whose
	 * feature is off) go last.
	 *
	 * @param string                                   $scope     profile | space.
	 * @param array<int, array<string, mixed>>         $tabs      Rows with overrides applied.
	 * @param array<string, array<string, mixed>>|null $overrides The overrides the rows carry; null reads the stored ones.
	 * @return array<int, array<string, mixed>>
	 */
	private function number_in_site_order( string $scope, array $tabs, ?array $overrides = null ): array {
		$positions = array();
		$custom    = array();
		foreach ( $overrides ?? $this->get_overrides_for_scope( $scope ) as $slug => $ov ) {
			$slug = sanitize_key( (string) $slug );
			if ( isset( $ov['order'] ) ) {
				$positions[ $slug ] = (int) $ov['order'];
			}
			if ( ! empty( $ov['custom'] ) ) {
				$custom[] = array(
					'id'       => $slug,
					'surface'  => $scope,
					'layer'    => 'primary',
					'label'    => $slug,
					'url'      => '#', // Placement only; never rendered.
					'priority' => (int) ( $ov['order'] ?? 900 ),
				);
			}
		}

		$number = array();
		$step   = array();
		foreach ( \BuddyNext\Nav\NavRegistry::instance()->ordered_primary( $scope, $positions, $custom ) as $id => $parent ) {
			$step[ $parent ] = ( $step[ $parent ] ?? 0 ) + 10;
			$number[ $id ]   = $step[ $parent ];
		}

		// An unshown row goes last from its built-in order, never its saved one: the
		// saved one is this placeholder, so adding 900 to it grew on every save.
		$base = array_column( $this->catalogue( $scope ), 'order', 'slug' );
		foreach ( $tabs as &$tab ) {
			$slug         = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
			$tab['order'] = $number[ $slug ] ?? 900 + min( 99, (int) ( $base[ $slug ] ?? 0 ) );
		}
		unset( $tab );
		return $tabs;
	}

	/**
	 * Built-in profile page tabs.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function default_profile_tabs(): array {
		// Slugs MUST match the nav item ids the profile surface registers
		// (ProfileNav + bridges), so the front-end applier
		// (Nav\NavOverrides::apply_nav_items) can map saved overrides onto real
		// items. catalogue() adds every other registered tab; these rows only
		// supply descriptions and icons.
		return array(
			array(
				'slug'        => 'posts',
				'label'       => __( 'Posts', 'buddynext' ),
				'order'       => 10,
				'icon'        => 'tab-feed',
				'description' => __( 'Member\'s public posts', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'replies',
				'label'       => __( 'Replies', 'buddynext' ),
				'order'       => 20,
				'icon'        => 'tab-feed',
				'description' => __( 'Comments and replies the member has posted', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'media',
				'label'       => __( 'Media', 'buddynext' ),
				'order'       => 30,
				'icon'        => 'tab-media',
				'description' => __( 'Photos and videos shared by this member', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'likes',
				'label'       => __( 'Likes', 'buddynext' ),
				'order'       => 40,
				'icon'        => 'tab-feed',
				'description' => __( 'Posts the member has liked', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'followers',
				'label'       => __( 'Followers', 'buddynext' ),
				'order'       => 50,
				'icon'        => 'tab-connections',
				'description' => __( 'Members following this member', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'following',
				'label'       => __( 'Following', 'buddynext' ),
				'order'       => 60,
				'icon'        => 'tab-connections',
				'description' => __( 'Members this member follows', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'connections',
				'label'       => __( 'Connections', 'buddynext' ),
				'order'       => 70,
				'icon'        => 'tab-connections',
				'description' => __( 'Mutual connections', 'buddynext' ),
				'capability'  => 'read',
			),
		);
	}

	/**
	 * Built-in space detail page tabs.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function default_space_tabs(): array {
		return array(
			array(
				'slug'        => 'feed',
				'label'       => __( 'Feed', 'buddynext' ),
				'order'       => 10,
				'icon'        => 'tab-feed',
				'description' => __( 'Posts and activity inside this space', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'members',
				'label'       => __( 'Members', 'buddynext' ),
				'order'       => 20,
				'icon'        => 'tab-connections',
				'description' => __( 'Members of this space', 'buddynext' ),
				'capability'  => 'read',
			),
			// Sub-spaces was registered in the nav registry (Nav\Providers\SpaceNav)
			// but never listed here, so it rendered on the front end while being
			// invisible to Settings → Navigation: the owner could not hide it,
			// rename it or reorder it. A tab you ship but cannot manage is the same
			// defect class as a setting that does nothing.
			array(
				'slug'        => 'subspaces',
				'label'       => __( 'Sub-spaces', 'buddynext' ),
				'order'       => 25,
				'icon'        => 'tab-spaces',
				'description' => __( 'Spaces nested inside this space', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'media',
				'label'       => __( 'Media', 'buddynext' ),
				'order'       => 30,
				'icon'        => 'tab-media',
				'description' => __( 'Media shared inside this space', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'about',
				'label'       => __( 'About', 'buddynext' ),
				'order'       => 40,
				'icon'        => 'tab-about',
				'description' => __( 'Space description and details', 'buddynext' ),
				'capability'  => 'read',
			),
			// Moderation is deliberately NOT listed. It is a capability-gated STAFF
			// surface (moderator+), not an owner-facing content tab — exposing it here
			// would let an owner hide the queue out from under their own moderators.
			// SpaceNav also registers dynamic `field-*` tabs from the space field
			// registry; those are owned by the field that creates them, not by this
			// static list.
		);
	}

	/**
	 * Built-in mobile bottom navigation items.
	 *
	 * These MUST mirror the real 5-slot bottom bar rendered by
	 * templates/partials/nav.php: feed, spaces, create, notifications, profile.
	 * Only feed / spaces / notifications are overridable (hide / relabel /
	 * visibility) through Nav\NavOverrides::apply_mobile_items(); the centre
	 * Create button and the Profile shortcut are fixed slots (Create must stay
	 * centred), so they are flagged `locked` — shown for context but not
	 * configurable. Order is intentionally fixed on mobile, so the config panel
	 * hides the Position field for this scope.
	 *
	 * Slugs are shared with the main nav so page assignments are inherited.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	/**
	 * Rows for the header account dropdown (the avatar menu).
	 *
	 * Derived from UserLinks::catalogue() rather than restated here, so a link a bridge adds
	 * (Learnomy's Courses, for example) shows up in the manager on its own — a second hardcoded
	 * copy would silently drift the moment anything was added on either side.
	 *
	 * The slug is the catalogue token minus its `#bn-` prefix (`#bn-edit-profile` ->
	 * `edit-profile`), which is what Nav\NavOverrides::apply_user_links() keys the saved
	 * overrides on.
	 *
	 * Log out is `locked`: an owner who hides it strands every member on the site with no way
	 * to sign out. Relabel it, reorder it, but it does not get a hide toggle.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function default_account_tabs(): array {
		$rows  = array();
		$order = 0;

		// for_admin: the editor must see every built-in account item even when the
		// owner has hidden it, so it stays toggleable — the frontend header still gets
		// the hidden-dropped list from catalogue() with no argument (card 10286076480).
		foreach ( \BuddyNext\Nav\UserLinks::catalogue( true ) as $item ) {
			$token = (string) ( $item['token'] ?? '' );
			$slug  = sanitize_key( ltrim( str_replace( '#bn-', '', $token ), '-' ) );

			// The logged-out items (Log in / Register) are not part of the account dropdown —
			// they are the signed-out header, and an owner hiding them locks people out.
			if ( '' === $slug
				|| \BuddyNext\Nav\UserLinks::LOGGEDIN !== ( $item['visibility'] ?? '' ) ) {
				continue;
			}

			$order += 10;

			$rows[] = array(
				'slug'        => $slug,
				'label'       => (string) ( $item['label'] ?? $slug ),
				'order'       => $order,
				'icon'        => 'tab-feed',
				'description' => __( 'Header account dropdown link', 'buddynext' ),
				'capability'  => 'read',
				'locked'      => ( 'logout' === $slug ),
			);
		}

		return $rows;
	}

	/**
	 * Rows for the mobile bottom bar.
	 *
	 * Slugs MUST match the keys nav.php gives the bar's five slots, so the front-end applier
	 * (Nav\NavOverrides::apply_mobile_items) can map saved overrides onto real items.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function default_mobile_tabs(): array {
		return array(
			array(
				'slug'        => 'feed',
				'label'       => __( 'Activity', 'buddynext' ),
				'order'       => 10,
				'icon'        => 'tab-feed',
				'description' => __( 'Home feed (inherits main nav page)', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'spaces',
				'label'       => __( 'Spaces', 'buddynext' ),
				'order'       => 20,
				'icon'        => 'tab-spaces',
				'description' => __( 'Browse spaces', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'create',
				'label'       => __( 'Create', 'buddynext' ),
				'order'       => 30,
				'icon'        => 'tab-feed',
				'description' => __( 'Centre compose button: fixed slot, always shown.', 'buddynext' ),
				'capability'  => 'read',
				'locked'      => true,
			),
			array(
				'slug'        => 'notifications',
				'label'       => __( 'Notifications', 'buddynext' ),
				'order'       => 40,
				'icon'        => 'tab-notifications',
				'description' => __( 'Notification badge', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'profile',
				'label'       => __( 'Profile', 'buddynext' ),
				'order'       => 50,
				'icon'        => 'tab-people',
				'description' => __( 'Profile shortcut: fixed slot, always shown.', 'buddynext' ),
				'capability'  => 'read',
				'locked'      => true,
			),
		);
	}

	// ── AdminPageBase interface ────────────────────────────────────────────────

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_title(): string {
		return __( 'Navigation Manager', 'buddynext' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_subtitle(): string {
		return __( 'Configure page assignments, reorder tabs, and control visibility for each navigation hub.', 'buddynext' );
	}

	/**
	 * Suppress the base subtitle paragraph.
	 *
	 * The subtitle and primary action are rendered by AdminHub's standardized
	 * sub-header bar (declared via register_tab()'s `subtitle`/`action` args),
	 * so this screen must not also emit `.bn-admin-hub__subtitle` from the base
	 * — that would duplicate the subtitle.
	 *
	 * @return void
	 */
	protected function render_page_header(): void {
		// Intentionally empty — header subtitle + action live in the AdminHub sub-header.
	}

	/**
	 * Render the three-panel navigation manager page.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$main_tabs    = $this->get_tabs_for_scope( 'main' );
		$profile_tabs = $this->get_tabs_for_scope( 'profile' );
		$space_tabs   = $this->get_tabs_for_scope( 'space' );
		$mobile_tabs  = $this->get_tabs_for_scope( 'mobile' );
		$account_tabs = $this->get_tabs_for_scope( 'account' );
		$first_slug   = ! empty( $main_tabs ) ? sanitize_key( (string) ( $main_tabs[0]['slug'] ?? '' ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = sanitize_key( (string) wp_unslash( $_GET['bn_notice'] ?? '' ) );

		if ( 'saved' === $notice ) {
			?>
			<?php AdminPageBase::render_notice( __( 'Navigation settings saved.', 'buddynext' ), 'success' ); ?>
			<?php
		}
		?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="bn-nav-form" class="bn-admin-hub__form-bare">
			<?php wp_nonce_field( 'bn_save_nav' ); ?>
			<input type="hidden" name="action" value="bn_save_nav">

			<div class="bn-three-panel">

				<?php $this->render_scope_sidebar(); ?>

				<div class="bn-nav-main-panel">

					<!-- Main Navigation scope panel -->
					<div class="bn-scope-panel" data-scope-panel="main">
						<?php $this->render_nav_section( 'main', $main_tabs, __( 'Main Navigation', 'buddynext' ), __( '- Community Nav Bar', 'buddynext' ) ); ?>
					</div>

					<!-- Profile Tabs scope panel -->
					<div class="bn-scope-panel" data-scope-panel="profile" hidden>
						<?php $this->render_nav_section( 'profile', $profile_tabs, __( 'Profile Tabs', 'buddynext' ), __( '- Member profile pages', 'buddynext' ) ); ?>
					</div>

					<!-- Space Tabs scope panel -->
					<div class="bn-scope-panel" data-scope-panel="space" hidden>
						<?php $this->render_nav_section( 'space', $space_tabs, __( 'Space Tabs', 'buddynext' ), __( '- Space detail pages', 'buddynext' ) ); ?>
						<p class="description">
							<?php esc_html_e( 'Spaces open on the first tab in this list. A space owner can choose a different starting tab in their space settings.', 'buddynext' ); ?>
						</p>
					</div>

					<!-- Mobile Bottom Nav scope panel -->
					<div class="bn-scope-panel" data-scope-panel="mobile" hidden>
						<?php $this->render_nav_section( 'mobile', $mobile_tabs, __( 'Mobile Bottom Nav', 'buddynext' ), __( '- Bottom navigation bar', 'buddynext' ) ); ?>
						<?php $this->render_mobile_note(); ?>
					</div>

					<!-- Account Dropdown scope panel (the header avatar menu) -->
					<div class="bn-scope-panel" data-scope-panel="account" hidden>
						<?php $this->render_nav_section( 'account', $account_tabs, __( 'Account Dropdown', 'buddynext' ), __( '- The header avatar menu', 'buddynext' ) ); ?>
					</div>

				</div><!-- /.bn-nav-main-panel -->

				<div class="bn-nav-config-panel">
					<div data-config-scope="main">
						<?php $this->render_all_config_panels( 'main', $main_tabs, $first_slug ); ?>
					</div>
					<div data-config-scope="profile" hidden>
						<?php
						$prof_first = ! empty( $profile_tabs ) ? sanitize_key( (string) ( $profile_tabs[0]['slug'] ?? '' ) ) : '';
						$this->render_all_config_panels( 'profile', $profile_tabs, $prof_first );
						?>
					</div>
					<div data-config-scope="space" hidden>
						<?php
						$space_first = ! empty( $space_tabs ) ? sanitize_key( (string) ( $space_tabs[0]['slug'] ?? '' ) ) : '';
						$this->render_all_config_panels( 'space', $space_tabs, $space_first );
						?>
					</div>
					<div data-config-scope="mobile" hidden>
						<?php
						$mob_first = ! empty( $mobile_tabs ) ? sanitize_key( (string) ( $mobile_tabs[0]['slug'] ?? '' ) ) : '';
						$this->render_all_config_panels( 'mobile', $mobile_tabs, $mob_first );
						?>
					</div>
					<div data-config-scope="account" hidden>
						<?php
						// The config panels are what actually POST bn_nav_config[<scope>][<slug>],
						// and the save handler builds its override rows from exactly that. A scope
						// with rows but no config panels renders a list you can toggle and drag,
						// saves nothing, and reports success.
						$acct_first = ! empty( $account_tabs ) ? sanitize_key( (string) ( $account_tabs[0]['slug'] ?? '' ) ) : '';
						$this->render_all_config_panels( 'account', $account_tabs, $acct_first );
						?>
					</div>
				</div>

			</div><!-- /.bn-three-panel -->

			<?php $this->render_save_bar(); ?>

		</form>
		<?php
	}

	// ── Render: scope sidebar ─────────────────────────────────────────────────

	/**
	 * Render the left-hand Navigation Scope selector sidebar.
	 *
	 * @return void
	 */
	private function render_scope_sidebar(): void {
		?>
		<div class="bn-nav-scope-sidebar">
			<div class="bn-scope-header"><?php esc_html_e( 'Navigation scope', 'buddynext' ); ?></div>
			<div class="bn-scope-item bn-scope-active" data-scope="main" role="button" tabindex="0">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
				echo $this->svg( 'scope-main' );
				?>
				<?php esc_html_e( 'Main Navigation', 'buddynext' ); ?>
			</div>
			<div class="bn-scope-item" data-scope="profile" role="button" tabindex="0">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
				echo $this->svg( 'scope-profile' );
				?>
				<?php esc_html_e( 'Profile Tabs', 'buddynext' ); ?>
			</div>
			<div class="bn-scope-item" data-scope="space" role="button" tabindex="0">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
				echo $this->svg( 'scope-space' );
				?>
				<?php esc_html_e( 'Space Tabs', 'buddynext' ); ?>
			</div>
			<div class="bn-scope-item" data-scope="mobile" role="button" tabindex="0">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
				echo $this->svg( 'scope-mobile' );
				?>
				<?php esc_html_e( 'Mobile Bottom Nav', 'buddynext' ); ?>
			</div>
			<div class="bn-scope-item" data-scope="account" role="button" tabindex="0">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
				echo $this->svg( 'scope-profile' );
				?>
				<?php esc_html_e( 'Account Dropdown', 'buddynext' ); ?>
			</div>
			<div class="bn-scope-tip">
				<p class="bn-scope-tip__intro"><?php esc_html_e( 'Compatible plugins can add their own links to these menus automatically.', 'buddynext' ); ?></p>
				<?php // Hook names are developer jargon — keep them collapsed so owners see one plain line. ?>
				<details class="bn-scope-tip__dev">
					<summary><?php esc_html_e( 'For developers', 'buddynext' ); ?></summary>
					<p>
						<?php
						echo wp_kses(
							__( 'Any plugin can inject links into any scope: <code>buddynext_register_nav()</code> / <code>buddynext_nav_items</code> (profile + space tabs and metrics), <code>buddynext_rail_items</code> (left rail), <code>buddynext_context_nav</code> (sub-nav).', 'buddynext' ),
							array( 'code' => array() )
						);
						?>
					</p>
				</details>
			</div>
		</div>
		<?php
	}

	// ── Render: main nav section ──────────────────────────────────────────────

	/**
	 * Render a nav section card with the sortable tab list for a scope.
	 *
	 * @param string                           $scope Scope slug (main|profile|space|mobile).
	 * @param array<int, array<string, mixed>> $tabs  Ordered tab list.
	 * @param string                           $title Section heading.
	 * @param string                           $sub   Subtitle shown next to the heading.
	 * @return void
	 */
	private function render_nav_section( string $scope, array $tabs, string $title, string $sub ): void {
		$count   = count( $tabs );
		$list_id = "bn-nav-sortable-{$scope}";
		?>
		<div class="bn-nav-section">
			<div class="bn-nav-section-header">
				<div class="bn-nav-section-title">
					<?php echo esc_html( $title ); ?>
					<span class="bn-nav-section-sub"><?php echo esc_html( $sub ); ?></span>
				</div>
				<div class="bn-nav-section-badge">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of items. */
							_n( '%d item', '%d items', $count, 'buddynext' ),
							$count
						)
					);
					?>
				</div>
			</div>

			<ul class="bn-nav-list" id="<?php echo esc_attr( $list_id ); ?>">
				<?php foreach ( $tabs as $tab ) : ?>
					<?php $this->render_nav_row( $scope, $tab ); ?>
				<?php endforeach; ?>
			</ul>

			<?php
			/*
			 * "Add Custom Tab" is offered for the MAIN rail only.
			 *
			 * On the rail, a custom tab IS just a link — that is the whole shape of a
			 * rail item, so the control delivers exactly what it appears to.
			 *
			 * On the SPACE and PROFILE surfaces it was a half-feature pretending to be
			 * a real one: it could store a label + URL and nothing else, so it could
			 * never render content. A site owner reasonably read "Add Custom Tab" as
			 * "add a tab to my spaces" and got a bare link — which is what prompted the
			 * customer request for "custom tabs with rich content per space".
			 *
			 * Those surfaces have a far more capable seam already, and it belongs to
			 * developers: `buddynext_register_nav` / NavRegistry::register() takes a
			 * `render` callable (real panel content), plus `condition`, `count`,
			 * `parent`, before/after anchors and a capability gate. A code snippet does
			 * everything this control could not, so offering the weaker control here
			 * only misleads.
			 *
			 * Existing custom tabs already stored on a live site keep rendering —
			 * NavOverrides still applies them (and now resolves their {space_url} /
			 * {slug} tokens) — so removing the button breaks nothing on upgrade.
			 */
			if ( in_array( $scope, array( 'main', 'account' ), true ) ) :
				?>
				<div class="bn-nav-add-row">
					<button type="button" class="bn-add-tab-btn"
						data-scope="<?php echo esc_attr( $scope ); ?>"
						data-action="bn-open-add-tab"
						aria-label="<?php echo esc_attr( 'account' === $scope ? __( 'Add a custom link to the account dropdown', 'buddynext' ) : __( 'Add a custom link to the main navigation', 'buddynext' ) ); ?>">
						<span aria-hidden="true">+</span>
						<?php esc_html_e( 'Add custom link', 'buddynext' ); ?>
					</button>
				</div>

				<?php
				$this->render_add_tab_form( $scope );
			else :
				?>
				<p class="description bn-nav-add-row bn-nav-add-row--note">
					<?php
					printf(
						/* translators: %s: the buddynext_register_nav hook name, in code formatting. */
						esc_html__( 'Tabs on this surface are added in code, with %s: which can render real content, show a count badge and gate itself by capability. See the developer guide.', 'buddynext' ),
						'<code>buddynext_register_nav</code>'
					);
					?>
				</p>
				<?php
			endif;
			?>
		</div>
		<?php
	}

	/**
	 * Render a single nav item row inside the sortable list.
	 *
	 * @param string               $scope Scope slug.
	 * @param array<string, mixed> $tab   Resolved tab entry.
	 * @return void
	 */
	private function render_nav_row( string $scope, array $tab ): void {
		$slug    = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
		$label   = (string) ( $tab['label'] ?? '' );
		$icon    = (string) ( $tab['icon'] ?? '' );
		$hidden  = ! empty( $tab['hidden'] );
		$is_core = empty( $tab['custom'] );
		$locked  = ! empty( $tab['locked'] );
		$row_id  = 'bn-row-' . $scope . '-' . $slug;

		// A tab that depends on another plugin (e.g. Messages → WPMediaVerse) is
		// rendered disabled with an explanatory note when that plugin is not
		// active — the option is unavailable, so the owner cannot configure it.
		$requires    = (string) ( $tab['requires_plugin'] ?? '' );
		$dep_missing = '' !== $requires && ! \BuddyNext\Messages\MessagesData::available();

		// Registry tabs: where the tab comes from, and whether Integration
		// Settings has it switched off. That switch hides the tab on the site
		// whatever this row says, so the row says so too.
		$integration = (string) ( $tab['integration'] ?? '' );
		$all_integ   = '' !== $integration ? buddynext_integrations() : array();
		$integ_label = (string) ( $all_integ[ $integration ]['label'] ?? '' );
		$integ_sub   = (string) ( $tab['integration_sub'] ?? '' );
		$integ_off   = '' !== $integ_label && ! buddynext_integration_enabled( $integration, 'nav', $integ_sub );
		$is_child    = '' !== (string) ( $tab['parent'] ?? '' );
		$from_other  = $is_core && isset( $tab['core'] ) && ! $tab['core'];
		?>
		<li class="bn-drag-row<?php echo ( 'mobile' === $scope && in_array( $slug, array( 'create', 'profile' ), true ) ) ? ' bn-drag-row--pinned' : ''; ?><?php echo $is_child ? ' bn-drag-row--child' : ''; ?>"
			data-slug="<?php echo esc_attr( $slug ); ?>"
			data-scope="<?php echo esc_attr( $scope ); ?>"
			id="<?php echo esc_attr( $row_id ); ?>"
			<?php echo $hidden ? 'data-row-hidden' : ''; ?>
			<?php echo $locked ? ' data-row-locked' : ''; ?>
			<?php echo $dep_missing ? ' data-row-dependency' : ''; ?>
			<?php echo $integ_off ? ' data-row-off' : ''; ?>>

			<?php
			/*
			 * Two mobile slots genuinely cannot move. Create is
			 * centred by arithmetic (`flex: 0 0 44px` between two `flex: 1` groups), so it only
			 * lands on the viewport centre while it has the same number of slots either side;
			 * drag it and the bar goes visibly lopsided. Profile is the fixed last slot and the
			 * anchor the "More" sheet folds into. nav.php states both: they are not nav tabs and
			 * are never overridable — which is also why neither has a config panel, and so
			 * neither can carry a saved order. A handle on them would write nowhere.
			 *
			 * The real tabs (feed / spaces / notifications) ARE draggable now, and the front end
			 * honours the order (NavOverrides::apply_mobile_items). Previously the whole mobile
			 * scope had its handles suppressed, which left an admin looking at a reorderable-
			 * looking list — in a screen whose other three scopes all reorder — with no way to
			 * tell why this one did not, and no explanation on the page.
			 *
			 * A LOCKED row likewise gets no config panel (render_all_config_panels() skips it), which means
			 * it has no `input[type=number]` — and that input is exactly where the drag JS writes
			 * the new position. So a handle on a locked row is a control that moves the row on
			 * screen and saves nothing. Log Out is locked, and it shipped with a live handle.
			 *
			 * Pin every locked row, not just the two mobile slots I special-cased. Same defect the
			 * mobile scope was fixed for one commit earlier; I reintroduced it the next commit by
			 * naming the slots instead of naming the CONDITION.
			 */
			$bn_pinned = $locked || ( 'mobile' === $scope && in_array( $slug, array( 'create', 'profile' ), true ) );
			?>
			<?php if ( $bn_pinned ) : ?>
			<span class="bn-drag-row__handle bn-drag-row__handle--pinned"
					aria-hidden="true"
					title="<?php esc_attr_e( 'Always centred', 'buddynext' ); ?>">
				<span></span>
			</span>
			<?php else : ?>
			<button type="button"
					class="bn-drag-row__handle"
					aria-label="<?php esc_attr_e( 'Drag to reorder', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Drag to reorder', 'buddynext' ); ?>">
				<span></span>
			</button>
			<?php endif; ?>

			<div class="bn-nav-row-icon" aria-hidden="true">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService::render() returns kses-sanitised SVG.
				echo \BuddyNext\Core\IconService::render( $icon );
				?>
			</div>

			<div class="bn-drag-row__body">
				<div class="bn-nav-row-name">
					<?php echo esc_html( $label ); ?>
					<?php if ( $locked ) : ?>
						<span class="bn-badge" data-tone="info"><?php esc_html_e( 'Fixed', 'buddynext' ); ?></span>
					<?php elseif ( '' !== $integ_label ) : ?>
						<span class="bn-badge" data-tone="accent"><?php echo esc_html( $integ_label ); ?></span>
					<?php elseif ( $from_other ) : ?>
						<span class="bn-badge" data-tone="accent"><?php esc_html_e( 'Add-on', 'buddynext' ); ?></span>
					<?php elseif ( $is_core ) : ?>
						<span class="bn-badge" data-tone="info"><?php esc_html_e( 'Core', 'buddynext' ); ?></span>
					<?php else : ?>
						<span class="bn-badge" data-tone="accent"><?php esc_html_e( 'Custom', 'buddynext' ); ?></span>
					<?php endif; ?>
					<?php if ( $integ_off ) : ?>
						<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Off in Integration Settings', 'buddynext' ); ?></span>
					<?php endif; ?>
					<?php if ( $dep_missing ) : ?>
						<span class="bn-badge" data-tone="warn">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: required plugin name */
									__( 'Requires %s', 'buddynext' ),
									$requires
								)
							);
							?>
						</span>
					<?php endif; ?>
				</div>
				<div class="bn-nav-row-desc">
					<?php
					if ( $dep_missing ) {
						echo esc_html(
							sprintf(
								/* translators: %s: required plugin name */
								__( 'Unavailable: install and activate the %s plugin to enable messaging.', 'buddynext' ),
								$requires
							)
						);
					} elseif ( $integ_off && '' !== $integ_sub && buddynext_integration_enabled( $integration, 'nav' ) ) {
						printf(
							/* translators: 1: integration name, 2: link to Integration Settings. */
							esc_html__( 'Not shown on the site: the sub-tab switch for %1$s is off in %2$s.', 'buddynext' ),
							esc_html( $integ_label ),
							'<a href="' . esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'integration-controls' ) ) . '">' . esc_html__( 'Integration Settings', 'buddynext' ) . '</a>'
						);
					} elseif ( $integ_off ) {
						printf(
							/* translators: 1: integration name, 2: link to Integration Settings. */
							esc_html__( 'Not shown on the site: "Show in navigation" is off for %1$s in %2$s.', 'buddynext' ),
							esc_html( $integ_label ),
							'<a href="' . esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'integration-controls' ) ) . '">' . esc_html__( 'Integration Settings', 'buddynext' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- href is esc_url'd and the link text is esc_html'd.
						);
					} else {
						echo esc_html( (string) ( $tab['description'] ?? '' ) );
					}
					?>
				</div>
			</div>

			<div class="bn-drag-row__actions">
				<?php if ( ! $locked ) : ?>
				<button type="button"
						class="bn-config-btn"
						data-scope="<?php echo esc_attr( $scope ); ?>"
						data-slug="<?php echo esc_attr( $slug ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: tab label */ __( 'Configure %s', 'buddynext' ), $label ) ); ?>">
					<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG read from plugin file.
					echo $this->svg( 'icon-config' );
					?>
				</button>
				<?php endif; ?>
				<?php if ( $locked ) : ?>
					<?php
					// Fixed slot: show a static, non-interactive indicator rather than
						// a disabled toggle — a greyed-but-on switch reads as actionable
						// and invites a click that does nothing.
					?>
					<span class="bn-nav-row-fixed" title="<?php esc_attr_e( 'This slot is fixed and cannot be hidden or moved.', 'buddynext' ); ?>">
						<?php esc_html_e( 'Always shown', 'buddynext' ); ?>
					</span>
				<?php else : ?>
					<?php
					$toggle_title = $dep_missing
						? sprintf(
							/* translators: %s: required plugin name */
							__( 'Requires the %s plugin', 'buddynext' ),
							$requires
						)
						: __( 'Show this tab on the site', 'buddynext' );
					?>
					<label class="bn-toggle-wrap"
							title="<?php echo esc_attr( $toggle_title ); ?>">
						<input type="checkbox"
								class="bn-toggle-input screen-reader-text"
								role="switch"
								name="bn_nav_visible[<?php echo esc_attr( $scope ); ?>][<?php echo esc_attr( $slug ); ?>]"
								value="1"
								<?php checked( ! $hidden && ! $dep_missing ); ?>
								<?php disabled( $dep_missing ); ?>>
						<span class="bn-toggle"
								role="switch"
								aria-checked="<?php echo ( $hidden || $dep_missing ) ? 'false' : 'true'; ?>"
								aria-hidden="true"></span>
						<?php // One fixed name: the checked state says on or off, and it stays true after a toggle. ?>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: tab label */
							echo esc_html( sprintf( __( 'Show %s tab', 'buddynext' ), $label ) );
							?>
						</span>
					</label>
				<?php endif; ?>
			</div>
		</li>
		<?php
	}


	// ── Render: config panels ─────────────────────────────────────────────────

	/**
	 * Render all per-tab config panels for a scope, hiding all but the active one.
	 *
	 * Each panel is pre-rendered and shown/hidden via JS when the user clicks
	 * the config button on the corresponding nav row.
	 *
	 * @param string                           $scope      Scope slug.
	 * @param array<int, array<string, mixed>> $tabs       Ordered tab list.
	 * @param string                           $first_slug Slug of the initially visible panel.
	 * @return void
	 */
	private function render_all_config_panels( string $scope, array $tabs, string $first_slug ): void {
		foreach ( $tabs as $tab ) {
			// Locked slots (mobile Create / Profile) are fixed and not
			// configurable, so they render no config card.
			if ( ! empty( $tab['locked'] ) ) {
				continue;
			}
			$slug      = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
			$panel_id  = 'bn-config-' . $scope . '-' . $slug;
			$is_active = ( $slug === $first_slug );
			?>
			<div class="bn-config-card"
				id="<?php echo esc_attr( $panel_id ); ?>"
				data-scope="<?php echo esc_attr( $scope ); ?>"
				<?php echo $is_active ? '' : 'hidden'; ?>>
				<?php $this->render_config_panel_for_tab( $scope, $tab ); ?>
			</div>
			<?php
		}
	}

	/**
	 * Render the config panel body for a single tab.
	 *
	 * For main-scope core tabs that have a PAGE_OPTIONS mapping, a wp_dropdown_pages()
	 * selector is shown so the admin can assign (or reassign) the WordPress
	 * page that serves this hub.
	 *
	 * @param string               $scope Scope slug.
	 * @param array<string, mixed> $tab   Resolved tab entry.
	 * @return void
	 */
	private function render_config_panel_for_tab( string $scope, array $tab ): void {
		$slug        = sanitize_key( (string) ( $tab['slug'] ?? '' ) );
		$label       = (string) ( $tab['label'] ?? '' );
		$icon        = (string) ( $tab['icon'] ?? '' );
		$order       = (int) ( $tab['order'] ?? 10 );
		$visibility  = (string) ( $tab['visibility'] ?? 'all' );
		$capability  = (string) ( $tab['capability'] ?? 'read' );
		$login_req   = ! empty( $tab['login_required'] );
		$guest_label = (string) ( $tab['guest_label'] ?? '' );
		$is_core     = empty( $tab['custom'] );
		// URL slug + backing page are owned by the Pages & URLs tab now, so the
		// config panel no longer renders them — it covers display only (label,
		// order, visibility, capability, login, guest label).
		$has_routing = ( 'main' === $scope ) && ( \BuddyNext\Core\HubRegistry::instance()->has( $slug ) || 'explore' === $slug );

		// Helper: generate scope-namespaced input name for this tab's config.
		$n = static function ( string $field ) use ( $scope, $slug ): string {
			return 'bn_nav_config[' . $scope . '][' . $slug . '][' . $field . ']';
		};
		?>
		<div class="bn-config-header">
			<div class="bn-config-breadcrumb"><?php echo esc_html( ucwords( str_replace( '-', ' ', $scope ) ) ); ?> &rsaquo;</div>
			<div class="bn-config-title">
			<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService::render() returns kses-sanitised SVG.
			echo \BuddyNext\Core\IconService::render( $icon );
			?>
			<?php echo esc_html( $label ); ?>
		</div>
		</div>

		<div class="bn-config-body">

			<div class="bn-cf">
				<label for="bn-cfg-label-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
					<?php esc_html_e( 'Label', 'buddynext' ); ?>
				</label>
				<input type="text"
						id="bn-cfg-label-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
						name="<?php echo esc_attr( $n( 'label' ) ); ?>"
						value="<?php echo esc_attr( $label ); ?>"
						maxlength="50">
			</div>

			<?php
			// Icon picker, custom tabs only. The member-facing renderers (rail,
			// mobile bar, profile and space tabs) draw a core item's own icon and
			// read an 'icon' override only for custom tabs, so offering it on a
			// core row was a control that saved and changed nothing.
			if ( ! $is_core ) :
				$bn_icon_choices = $this->available_tab_icons();
				if ( '' !== $icon && ! in_array( $icon, $bn_icon_choices, true ) ) {
					array_unshift( $bn_icon_choices, $icon );
				}
				?>
			<div class="bn-cf">
				<label for="bn-cfg-icon-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
					<?php esc_html_e( 'Icon', 'buddynext' ); ?>
				</label>
				<select id="bn-cfg-icon-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
						name="<?php echo esc_attr( $n( 'icon' ) ); ?>">
					<?php foreach ( $bn_icon_choices as $bn_icon_slug ) : ?>
						<option value="<?php echo esc_attr( $bn_icon_slug ); ?>" <?php selected( $icon, $bn_icon_slug ); ?>>
							<?php echo esc_html( ucwords( str_replace( array( 'tab-', '-', '_' ), array( '', ' ', ' ' ), $bn_icon_slug ) ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php endif; ?>

			<?php
			/*
			 * Position. The mobile scope gets a real field now that the bar honours the order —
			 * it used to be a hidden input, and the drag JS writes into `input[type="number"]`,
			 * so a mobile drag had nowhere to land even once the renderer could have used it.
			 *
			 * The exception is the mobile Create slot: it is centred by arithmetic and always
			 * re-centred on render, so a Position box for it would be a number the product
			 * ignores. It keeps a hidden input to preserve the posted value shape.
			 */
			// A locked tab never reaches this method at all — render_all_config_panels() skips it —
			// so the only fixed positions left to guard are the mobile pins.
			// No min/max on Position: every scope shares one form, so an out-of-range value in
			// a hidden panel blocked Save with no visible error. handle_save_nav() clamps 1-999.
			$bn_position_fixed = ( 'mobile' === $scope && in_array( $slug, array( 'create', 'profile' ), true ) );
			?>
			<?php if ( ! $bn_position_fixed ) : ?>
			<div class="bn-cf">
				<label for="bn-cfg-order-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
					<?php esc_html_e( 'Position', 'buddynext' ); ?>
				</label>
				<input type="number"
						id="bn-cfg-order-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
						name="<?php echo esc_attr( $n( 'order' ) ); ?>"
						value="<?php echo esc_attr( (string) $order ); ?>"
						class="bn-cf-position-input">
				<?php if ( 'mobile' === $scope ) : ?>
				<span class="bn-cf-hint">
					<?php esc_html_e( 'The Create button always sits in the centre of the bar; the other slots arrange around it.', 'buddynext' ); ?>
				</span>
				<?php endif; ?>
			</div>
			<?php else : ?>
			<input type="hidden"
					name="<?php echo esc_attr( $n( 'order' ) ); ?>"
					value="<?php echo esc_attr( (string) $order ); ?>">
			<?php endif; ?>

			<?php if ( $has_routing ) : ?>
			<div class="bn-cf">
				<span class="bn-cf-hint">
					<?php
					printf(
						/* translators: %s: link to the Pages & URLs tab. */
						wp_kses_post( __( 'This hub\'s URL slug and backing WordPress page are managed in the %s tab.', 'buddynext' ) ),
						'<a href="' . esc_url( AdminHub::tab_url( 'settings', 'pages' ) ) . '">' . esc_html__( 'Pages &amp; URLs', 'buddynext' ) . '</a>'
					);
					?>
				</span>
			</div>
			<?php endif; ?>

			<div class="bn-cf">
				<label for="bn-cfg-vis-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
					<?php esc_html_e( 'Visibility', 'buddynext' ); ?>
				</label>
				<select id="bn-cfg-vis-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
						name="<?php echo esc_attr( $n( 'visibility' ) ); ?>">
					<option value="all" <?php selected( $visibility, 'all' ); ?>>
						<?php esc_html_e( 'All members', 'buddynext' ); ?>
					</option>
					<option value="logged_in" <?php selected( $visibility, 'logged_in' ); ?>>
						<?php esc_html_e( 'Logged-in only', 'buddynext' ); ?>
					</option>
					<option value="admins" <?php selected( $visibility, 'admins' ); ?>>
						<?php esc_html_e( 'Admins only', 'buddynext' ); ?>
					</option>
					<option value="cap" <?php selected( $visibility, 'cap' ); ?>>
						<?php esc_html_e( 'Custom capability', 'buddynext' ); ?>
					</option>
				</select>
				<span class="bn-cf-hint">
					<?php
					echo $has_routing
						? esc_html__( 'Who can see this item. Anyone it is hidden from also cannot open its page and sees a "not available" notice instead.', 'buddynext' )
						: esc_html__( 'Who can see this item. It is hidden from everyone else.', 'buddynext' );
					?>
				</span>
			</div>

			<?php // Free-text capability is a developer-grade control — kept behind an Advanced disclosure; opens automatically when Visibility is already "Custom capability". ?>
			<details class="bn-cf-advanced" <?php echo 'cap' === $visibility ? 'open' : ''; ?>>
				<summary><?php esc_html_e( 'Advanced', 'buddynext' ); ?></summary>
				<div class="bn-cf">
					<label for="bn-cfg-cap-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
						<?php esc_html_e( 'Required capability', 'buddynext' ); ?>
					</label>
					<input type="text"
							id="bn-cfg-cap-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
							name="<?php echo esc_attr( $n( 'capability' ) ); ?>"
							value="<?php echo esc_attr( $capability ); ?>"
							maxlength="80">
					<span class="bn-cf-hint">
						<?php esc_html_e( 'A WordPress capability, for example read or edit_posts. Used when Visibility is set to "Custom capability": members whose role lacks it will not see this item. Leave as read to allow everyone.', 'buddynext' ); ?>
					</span>
				</div>
			</details>

			<div class="bn-config-divider"></div>

			<div class="bn-cf">
				<div class="bn-config-toggle-row">
					<div>
						<div class="bn-config-toggle-label" id="bn-cfg-loginreq-label-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
							<?php esc_html_e( 'Login required', 'buddynext' ); ?>
						</div>
						<div class="bn-config-toggle-sub" id="bn-cfg-loginreq-desc-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
							<?php esc_html_e( 'Redirect guests to login page', 'buddynext' ); ?>
						</div>
					</div>
					<?php
					// The visible label and its hint were plain divs, so a screen reader
					// reached this toggle as an unnamed checkbox - audible as "checkbox,
					// not checked" with nothing to say what it governs. Pointing at the
					// text already on screen names it without adding a second copy for
					// sighted users to read, and the ids carry $slug because this block
					// renders once per hub.
					?>
					<input type="checkbox"
							class="bn-cfg-toggle-chk"
							name="<?php echo esc_attr( $n( 'login_required' ) ); ?>"
							value="1"
							aria-labelledby="bn-cfg-loginreq-label-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
							aria-describedby="bn-cfg-loginreq-desc-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
							<?php checked( $login_req ); ?>>
				</div>
			</div>

			<div class="bn-cf">
				<label for="bn-cfg-guest-<?php echo esc_attr( $scope . '-' . $slug ); ?>">
					<?php esc_html_e( 'Guest label', 'buddynext' ); ?>
				</label>
				<input type="text"
						id="bn-cfg-guest-<?php echo esc_attr( $scope . '-' . $slug ); ?>"
						name="<?php echo esc_attr( $n( 'guest_label' ) ); ?>"
						value="<?php echo esc_attr( $guest_label ); ?>"
						placeholder="<?php esc_attr_e( 'Shown to guests instead', 'buddynext' ); ?>"
						maxlength="50">
				<span class="bn-cf-hint">
					<?php esc_html_e( 'Shown in the menu to visitors who are not logged in.', 'buddynext' ); ?>
				</span>
			</div>

			<?php if ( $is_core && isset( $tab['core'] ) && ! $tab['core'] ) : ?>
			<div class="bn-config-divider"></div>
			<div class="bn-cf">
				<div class="bn-config-note">
					<strong><?php esc_html_e( 'Added by another plugin', 'buddynext' ); ?></strong>
					<?php esc_html_e( '- Hide it here, or remove it in the plugin that adds it.', 'buddynext' ); ?>
				</div>
			</div>
			<?php elseif ( $is_core ) : ?>
			<div class="bn-config-divider"></div>
			<div class="bn-cf">
				<div class="bn-config-note">
					<strong><?php esc_html_e( 'Core tab', 'buddynext' ); ?></strong>
					<?php esc_html_e( '- Cannot be removed, only hidden.', 'buddynext' ); ?>
				</div>
			</div>
			<?php else : ?>
			<div class="bn-config-divider"></div>
			<div class="bn-cf">
				<label class="bn-check-row bn-tab-delete">
					<input type="checkbox" name="<?php echo esc_attr( $n( 'delete' ) ); ?>" value="1">
					<?php esc_html_e( 'Delete this custom tab', 'buddynext' ); ?>
				</label>
				<span class="bn-cf-hint">
					<?php esc_html_e( 'Removes the tab on Save. Custom tabs (unlike core tabs) can be deleted.', 'buddynext' ); ?>
				</span>
			</div>
			<?php endif; ?>

		</div><!-- /.bn-config-body -->
		<?php
	}

	// ── Render: mobile note + add-tab form ──────────────────────────────────

	/**
	 * Render the mobile bottom nav note (max 5 visible items).
	 *
	 * @return void
	 */
	private function render_mobile_note(): void {
		?>
		<div class="bn-nav-section">
			<div class="bn-nav-section-header">
				<div class="bn-nav-section-title"><?php esc_html_e( 'Mobile nav note', 'buddynext' ); ?></div>
			</div>
			<p class="bn-mobile-note">
				<?php esc_html_e( 'Only the top 5 visible items are displayed in the mobile bottom bar. Drag to reorder; toggle to include or exclude.', 'buddynext' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Sanitize a custom nav tab URL without destroying its subject tokens.
	 *
	 * A custom tab is defined once, site-wide, and rendered on EVERY space (or
	 * profile), so its URL carries a placeholder — `{space_url}handbook/` — that is
	 * resolved per subject at render time by NavOverrides::resolve_tokens().
	 *
	 * esc_url_raw() cannot be used on a value in that state: braces are not legal
	 * URL characters, so it silently mangles `{space_url}handbook/` into
	 * `http://space_urlhandbook/` and the tab is dead on arrival. Token-bearing
	 * values are therefore kept as text here (minus any dangerous scheme) and
	 * escaped with esc_url_raw() once resolved. A plain URL with no tokens is
	 * escaped exactly as before.
	 *
	 * @param string $url Raw URL submitted by the site owner.
	 * @return string Stored URL, or empty string when unusable.
	 */
	private static function sanitize_tab_url( string $url ): string {
		$url = trim( wp_strip_all_tags( $url ) );

		if ( '' === $url ) {
			return '';
		}

		if ( preg_match( '/\{(space_url|space_id|profile_url|user_id|slug)\}/', $url ) ) {
			// Never let a token-bearing value smuggle an executable scheme through.
			if ( preg_match( '#^\s*(javascript|data|vbscript):#i', $url ) ) {
				return '';
			}

			return sanitize_text_field( $url );
		}

		// A schemeless value with no leading slash / # and no dot is a bare word
		// (e.g. "test"). esc_url_raw() would silently rewrite it to a broken
		// external link (http://test), so reject it here instead — the owner
		// never ships a dead nav link, and the form states the accepted formats.
		// Accepted: absolute URLs (https://…, mailto:, tel:), site paths (/page),
		// anchors (#id), or a dotted host meant as external (example.com/x).
		$has_scheme = (bool) preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url );
		$is_path    = ( '/' === $url[0] || '#' === $url[0] );
		$has_dot    = ( false !== strpos( $url, '.' ) );
		if ( ! $has_scheme && ! $is_path && ! $has_dot ) {
			return '';
		}

		return esc_url_raw( $url );
	}

	/**
	 * Render the hidden inline "Add Custom Tab" form for a scope.
	 *
	 * Shown/hidden by JS; submitted with the main form so PHP reads
	 * bn_new_tab[scope] and merges into overrides on save.
	 *
	 * @param string $scope Scope slug.
	 * @return void
	 */
	private function render_add_tab_form( string $scope ): void {
		$form_id = 'bn-add-tab-form-' . sanitize_key( $scope );
		?>
		<div id="<?php echo esc_attr( $form_id ); ?>" class="bn-add-tab-inline" hidden>
			<div class="bn-add-tab-inline-inner">
				<div class="bn-cf">
					<label for="bn-new-tab-label-<?php echo esc_attr( $scope ); ?>">
						<?php esc_html_e( 'Tab label', 'buddynext' ); ?>
					</label>
					<input type="text"
						id="bn-new-tab-label-<?php echo esc_attr( $scope ); ?>"
						name="bn_new_tab[<?php echo esc_attr( $scope ); ?>][label]"
						placeholder="<?php esc_attr_e( 'For example: Resources', 'buddynext' ); ?>"
						maxlength="50">
				</div>
				<div class="bn-cf">
					<label for="bn-new-tab-url-<?php echo esc_attr( $scope ); ?>">
						<?php esc_html_e( 'URL', 'buddynext' ); ?>
					</label>
					<?php
					// Deliberately type="text", not type="url": a tokenised value such as
					// {space_url}handbook/ is not a valid URL, so the browser's native url
					// validation would reject it and the tokens below would be unusable.
					?>
					<input type="text"
						id="bn-new-tab-url-<?php echo esc_attr( $scope ); ?>"
						name="bn_new_tab[<?php echo esc_attr( $scope ); ?>][url]"
						placeholder="<?php echo 'space' === $scope ? esc_attr__( '{space_url}handbook/', 'buddynext' ) : esc_attr__( 'https://example.com', 'buddynext' ); ?>">
					<p class="description">
						<?php
						if ( 'space' === $scope ) {
							esc_html_e( 'This tab is added to EVERY space, so the link must point at whichever space the member is viewing. Use a placeholder and it is filled in per space:', 'buddynext' );
							?>
							<br>
							<code>{space_url}</code>: <?php esc_html_e( 'that space\'s address, for example /spaces/design-critique/', 'buddynext' ); ?><br>
							<code>{slug}</code>: <?php esc_html_e( 'that space\'s slug, for example design-critique', 'buddynext' ); ?><br>
							<code>{space_id}</code>: <?php esc_html_e( 'that space\'s numeric ID', 'buddynext' ); ?>
							<?php
						} elseif ( 'profile' === $scope ) {
							esc_html_e( 'This tab is added to EVERY profile, so the link points at whichever member is being viewed. Use a placeholder and it is filled in per member:', 'buddynext' );
							?>
							<br>
							<code>{profile_url}</code>: <?php esc_html_e( 'that member\'s profile address', 'buddynext' ); ?><br>
							<code>{slug}</code>: <?php esc_html_e( 'that member\'s username', 'buddynext' ); ?><br>
							<code>{user_id}</code>: <?php esc_html_e( 'that member\'s numeric ID', 'buddynext' ); ?>
							<?php
						} else {
							// Account dropdown / main nav: one link that goes to the same
							// place for everyone. No per-member placeholders here — leaving
							// them out is what keeps this simple and predictable.
							esc_html_e( 'Enter a full web address (https://example.com) or a path on this site (/support). This link goes to the same place for everyone.', 'buddynext' );
						}
						?>
					</p>
				</div>
				<div class="bn-add-tab-inline-actions">
					<button type="submit" class="bn-btn" data-variant="primary" data-size="sm">
						<?php esc_html_e( 'Add tab', 'buddynext' ); ?>
					</button>
					<button type="button" class="bn-btn bn-cancel-add-tab" data-variant="secondary" data-size="sm"
						data-scope="<?php echo esc_attr( $scope ); ?>">
						<?php esc_html_e( 'Cancel', 'buddynext' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	// ── Admin-post handler ─────────────────────────────────────────────────────

	/**
	 * Handle admin_post_bn_save_nav form submission.
	 *
	 * Validates that no two hubs share the same WordPress page (conflict
	 * check), persists page assignments to individual buddynext_page_* options,
	 * and saves all tab overrides to buddynext_nav_overrides.
	 *
	 * @return void
	 */
	public function handle_save_nav(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_save_nav' );

		// ── 1. Raw POST data ──────────────────────────────────────────────
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_visible    = (array) wp_unslash( $_POST['bn_nav_visible'] ?? array() );
		$raw_config_all = (array) wp_unslash( $_POST['bn_nav_config'] ?? array() );
		$raw_new_tabs   = (array) wp_unslash( $_POST['bn_new_tab'] ?? array() );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$this->store_tabs( $raw_visible, $raw_config_all, $raw_new_tabs );

		wp_safe_redirect(
			AdminHub::tab_url( 'settings', 'navigation', array( 'bn_notice' => 'saved' ) )
		);
		exit;
	}

	/**
	 * Save the tabs of every scope that was sent, as the Navigation screen posts them.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string, array<string, mixed>> $raw_visible    Scope => shown tab slugs as keys.
	 * @param array<string, array<string, mixed>> $raw_config_all Scope => slug => row. A tab left out of a scope that was sent loses its changes.
	 * @param array<string, array<string, mixed>> $raw_new_tabs   Scope => the label and url of a link to add.
	 * @return void
	 */
	public function store_tabs( array $raw_visible, array $raw_config_all, array $raw_new_tabs = array() ): void {
		// Persist overrides for each scope. URL slug + backing page are no
		// longer handled here — they live in the Pages & URLs tab
		// (handle_save_hub_pages), so nav-save only touches display overrides.
		foreach ( self::SCOPE_OPTION_MAP as $scope => $option_key ) {
			// A scope the form did not send (another screen, a partial post) is left as stored.
			if ( ! isset( $raw_config_all[ $scope ] ) && ! isset( $raw_visible[ $scope ] ) ) {
				continue;
			}
			$scope_config  = (array) ( $raw_config_all[ $scope ] ?? array() );
			$scope_visible = (array) ( $raw_visible[ $scope ] ?? array() );
			$visible_slugs = array_map( 'sanitize_key', array_keys( $scope_visible ) );

			// Default (translatable) label per slug for this scope. A core tab whose
			// submitted label still equals its default is NOT a rename — persisting it
			// would bake the admin-locale string into the option and defeat front-end
			// translation of that tab (the front end resolves the default via __()).
			// See NavOverrides: an empty stored label falls through to the __() default.
			$default_labels = $this->default_label_map( $scope );

			// Previously-stored overrides. A custom tab submitted as an existing
			// config row carries no 'custom'/'url' field, so carry both forward
			// from here — otherwise the rebuilt override loses its custom marker
			// and get_tabs_for_scope() drops the tab on the next render.
			$existing = (array) get_option( $option_key, array() );

			$overrides = array();

			// Whether the messaging engine (WPMediaVerse) is active. When it is
			// not, the Messages row renders disabled and its visibility toggle is
			// not posted — so deriving hidden from the absent toggle would wrongly
			// persist hidden=true and keep Messages hidden even after the plugin
			// is reactivated. Carry the prior override forward untouched instead.
			$messaging_available = \BuddyNext\Messages\MessagesData::available();

			// Each tab as it stands with no override: a row the option does not hold yet and
			// that equals it is not stored, so an untouched save adds nothing. A row the owner
			// already saved is always kept as posted: the front end lays out the rail and header
			// from its own defaults, so dropping a stored row could move that tab.
			$untouched = array();
			foreach ( $this->get_tabs_for_scope( $scope, array() ) as $tab ) {
				$untouched[ sanitize_key( (string) ( $tab['slug'] ?? '' ) ) ] = $tab;
			}
			// Profile and space positions are ranks across the whole list, so one row's
			// position depends on the others: rows are dropped there only while the whole
			// order is the default one, otherwise each keeps its position.
			$order_is_default = true;
			foreach ( $scope_config as $cfg_slug => $cfg_row ) {
				$cfg_slug = sanitize_key( (string) $cfg_slug );
				if ( isset( $untouched[ $cfg_slug ] ) && absint( ( (array) $cfg_row )['order'] ?? 10 ) !== (int) ( $untouched[ $cfg_slug ]['order'] ?? 10 ) ) {
					$order_is_default = false;
					break;
				}
			}
			$ranked = in_array( $scope, array( 'profile', 'space' ), true );

			foreach ( $scope_config as $slug => $cfg ) {
				$slug = sanitize_key( (string) $slug );
				if ( '' === $slug ) {
					continue;
				}

				if ( 'messages' === $slug && ! $messaging_available ) {
					if ( isset( $existing[ $slug ] ) ) {
						$overrides[ $slug ] = (array) $existing[ $slug ];
					}
					continue;
				}

				$cfg = (array) $cfg;

				// A custom tab flagged for deletion is dropped by simply not
				// re-adding it to the rebuilt overrides (the option is replaced
				// wholesale on save). Core tabs can't be deleted — only hidden — so
				// the delete flag is honoured only for custom tabs.
				if ( ! empty( $cfg['delete'] ) && ! empty( $existing[ $slug ]['custom'] ) ) {
					continue;
				}

				$submitted_label = sanitize_text_field( (string) ( $cfg['label'] ?? '' ) );
				// Only a genuine rename (differs from the current default) is stored for
				// a core tab; a default-matching label is cleared so the front end keeps
				// its translatable __() label. Custom tabs (no __() default) always keep
				// their label — they are re-merged with custom => true below.
				$is_custom_tab = ! empty( $existing[ $slug ]['custom'] );
				$default_label = (string) ( $default_labels[ $slug ] ?? '' );
				if ( ! $is_custom_tab && '' !== $default_label && $submitted_label === $default_label ) {
					$submitted_label = '';
				}

				$overrides[ $slug ] = array(
					'label'          => $submitted_label,
					'icon'           => sanitize_key( (string) ( $cfg['icon'] ?? '' ) ),
					'order'          => min( 999, max( 1, absint( $cfg['order'] ?? 10 ) ) ),
					'hidden'         => ! in_array( $slug, $visible_slugs, true ),
					'visibility'     => sanitize_key( (string) ( $cfg['visibility'] ?? 'all' ) ),
					'capability'     => sanitize_text_field( (string) ( $cfg['capability'] ?? 'read' ) ),
					'login_required' => ! empty( $cfg['login_required'] ),
					'guest_label'    => sanitize_text_field( (string) ( $cfg['guest_label'] ?? '' ) ),
				);

				// Preserve the custom-tab identity (and its destination URL) that
				// the config row does not resubmit, so re-saving keeps the tab.
				if ( ! empty( $existing[ $slug ]['custom'] ) ) {
					$overrides[ $slug ]['custom'] = true;
					$overrides[ $slug ]['url']    = self::sanitize_tab_url( (string) ( $cfg['url'] ?? $existing[ $slug ]['url'] ?? '' ) );
				} elseif ( ! isset( $existing[ $slug ] ) && isset( $untouched[ $slug ] ) && ( ! $ranked || $order_is_default ) && self::row_is_default( $overrides[ $slug ], $untouched[ $slug ] ) ) {
					unset( $overrides[ $slug ] );
				}
			}

			// Merge in any new custom tab submitted for this scope.
			$new_tab   = (array) ( $raw_new_tabs[ $scope ] ?? array() );
			$new_label = sanitize_text_field( (string) ( $new_tab['label'] ?? '' ) );
			$new_url   = self::sanitize_tab_url( (string) ( $new_tab['url'] ?? '' ) );

			// Require a usable URL: sanitize_tab_url() returns '' for a bare word
			// like "test" (which would otherwise mint a broken http://test link), so
			// a custom link with no valid destination is not created at all rather
			// than saved as a dead tab. The form validates client-side too.
			if ( '' !== $new_label && '' !== $new_url ) {
				$new_slug = sanitize_key( $new_label );
				// Ensure uniqueness.
				$base    = $new_slug;
				$counter = 1;
				while ( isset( $overrides[ $new_slug ] ) ) {
					$new_slug = $base . '-' . $counter;
					++$counter;
				}
				$overrides[ $new_slug ] = array(
					'label'          => $new_label,
					'order'          => 99,
					'icon'           => 'tab-custom',
					'hidden'         => false,
					'visibility'     => 'all',
					'capability'     => 'read',
					'login_required' => false,
					'guest_label'    => '',
					'url'            => $new_url,
					'custom'         => true,
				);
			}

			// A ranked list in a custom order stores every position, so rewriting it would pin
			// tabs first seen since (an add-on's tab) at today's rank. When the owner changed
			// nothing in this scope, keep its stored rows as they are.
			if ( $ranked && ! $order_is_default && '' === $new_label && self::rows_as_shown( $overrides, $this->get_tabs_for_scope( $scope ), $existing ) ) {
				continue;
			}

			update_option( $option_key, $overrides );
		}
	}
	// ── Slug conflict detection ───────────────────────────────────────────────

	/**
	 * Check whether a proposed hub URL slug is available.
	 *
	 * Returns:
	 *   'free'  — slug is unclaimed, safe to use
	 *   'warn'  — a published, private, scheduled or pending page or post holds
	 *             the slug; the save refuses it unless that page is chosen as
	 *             this hub's page (a draft holder is not a conflict)
	 *   'block' — slug is a reserved WP keyword or claimed by another BN hub
	 *
	 * @param string $slug         Proposed slug (sanitized internally).
	 * @param string $current_hub  Hub slug making the request (excluded from
	 *                             conflict check against other hubs).
	 * @return string 'free' | 'warn' | 'block'
	 */
	public function check_slug_status( string $slug, string $current_hub ): string {
		$slug = sanitize_title( $slug );

		if ( '' === $slug ) {
			return 'block';
		}

		// The same rule the save applies (slug_conflict()), read against the slugs
		// the hubs hold now: a reserved word or another hub blocks; a page that can
		// serve the address warns, because it can still be chosen as this hub's page.
		$other_hubs = array();
		$assigned   = 0;
		foreach ( $this->page_hub_catalogue() as $hub => $cfg ) {
			if ( '' !== $cfg['slug_opt'] ) {
				$other_hubs[ (string) $hub ] = (string) get_option( $cfg['slug_opt'], '' );
			}
			if ( (string) $hub === $current_hub ) {
				$assigned = absint( get_option( $cfg['page_opt'], 0 ) );
			}
		}

		$conflict = $this->slug_conflict( $slug, $current_hub, $assigned, 0, $other_hubs );
		if ( null === $conflict ) {
			return 'free';
		}

		return 'page' === $conflict['kind'] ? 'warn' : 'block';
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Icon slugs offered by the nav-item picker.
	 *
	 * A curated allowlist drawn from the ONE icon library in assets/icons/, rather
	 * than a glob of assets/svg/admin/tab-*.svg. That glob was the reason the same
	 * artwork existed twice: widening the picker meant copying Lucide glyphs into a
	 * second folder as `tab-*` duplicates, which then had to be kept in step by hand.
	 *
	 * Curated and not the whole library, deliberately. There are 118 icons; a
	 * 118-option dropdown is a worse control than a short list of the ones that
	 * actually read as navigation. Sites that want something else have the filter.
	 *
	 * Stored values are untouched by this. A site that saved `tab-star` keeps it —
	 * the picker prepends any stored value it does not offer (see the render), and
	 * IconService aliases `tab-star` to the library's `star`.
	 *
	 * @return array<int, string>
	 */
	private function available_tab_icons(): array {
		$icons = array(
			// Places and destinations.
			'home',
			'globe',
			'grid',
			'layers',
			'map-pin',
			'building',
			'store',
			'door-open',
			// People.
			'user',
			'users',
			'user-plus',
			'user-check',
			// Content.
			'list',
			'layout',
			'file-text',
			'book-open',
			'image',
			'camera',
			'play',
			'music',
			'folder',
			// Conversation.
			'message-circle',
			'message-square',
			'messages-square',
			'mail',
			'inbox',
			'megaphone',
			// Signals.
			'bell',
			'heart',
			'star',
			'bookmark',
			'flag',
			'thumbs-up',
			'sparkles',
			'zap',
			// Utility.
			'search',
			'settings',
			'shield',
			'lock',
			'calendar',
			'clock',
			'bar-chart',
			'trending-up',
			'award',
			'crown',
			'briefcase',
			'graduation-cap',
			'gamepad',
			'hash',
			'link',
			'target',
			'rocket',
		);

		/**
		 * Filter the icon slugs offered by the nav-item picker.
		 *
		 * Any slug in assets/icons/ works, whether or not it is listed here; this
		 * only decides what the dropdown offers.
		 *
		 * @since 1.1.5
		 *
		 * @param array<int, string> $icons Curated icon slugs.
		 */
		$icons = (array) apply_filters( 'buddynext_nav_icon_choices', $icons );

		$icons = array_values( array_unique( array_filter( array_map( 'strval', $icons ) ) ) );
		sort( $icons );

		return $icons;
	}

	/**
	 * Return the inline SVG markup for a named admin icon.
	 *
	 * Reads from assets/svg/admin/{name}.svg. Returns an empty string if the
	 * file does not exist so missing icons fail silently.
	 *
	 * @param string $name Filename without extension, e.g. 'scope-main'.
	 * @return string Safe SVG markup (already sanitised at authoring time).
	 */
	private function svg( string $name ): string {
		$path = self::SVG_DIR . sanitize_file_name( $name ) . '.svg';
		if ( ! file_exists( $path ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return (string) file_get_contents( $path );
	}

	/**
	 * Whether every submitted row is the tab exactly as the editor showed it: same
	 * position, label, icon, visibility and access settings.
	 *
	 * @param array<string, array<string, mixed>> $rows   Rows the save built, keyed by slug.
	 * @param array<int, array<string, mixed>>    $shown  Tabs as the editor rendered them.
	 * @param array<string, array<string, mixed>> $stored The scope's stored overrides (renames live there).
	 * @return bool
	 */
	private static function rows_as_shown( array $rows, array $shown, array $stored ): bool {
		$shown = array_column( $shown, null, 'slug' );
		foreach ( $rows as $slug => $row ) {
			$tab = $shown[ $slug ] ?? null;
			if ( null === $tab || ! empty( $row['custom'] ) ) {
				return false;
			}
			$as_shown = array(
				'label'          => (string) ( $stored[ $slug ]['label'] ?? '' ),
				'icon'           => '' === (string) $row['icon'] ? '' : (string) ( $tab['icon'] ?? '' ),
				'order'          => (int) ( $tab['order'] ?? 10 ),
				'hidden'         => (bool) ( $tab['hidden'] ?? false ),
				'visibility'     => (string) ( $tab['visibility'] ?? 'all' ),
				'capability'     => (string) ( $tab['capability'] ?? 'read' ),
				'login_required' => (bool) ( $tab['login_required'] ?? false ),
				'guest_label'    => (string) ( $tab['guest_label'] ?? '' ),
			);
			if ( array_intersect_key( $row, $as_shown ) !== $as_shown ) {
				return false;
			}
		}
		return array() !== $rows;
	}

	/**
	 * Whether a submitted row changes nothing about the tab.
	 *
	 * @param array<string, mixed> $row  The row as the save built it.
	 * @param array<string, mixed> $base The tab with no override applied.
	 * @return bool
	 */
	private static function row_is_default( array $row, array $base ): bool {
		return '' === (string) $row['label']
			&& in_array( (string) $row['icon'], array( '', (string) ( $base['icon'] ?? '' ) ), true )
			&& (int) ( $base['order'] ?? 10 ) === (int) $row['order']
			&& (bool) ( $base['hidden'] ?? false ) === (bool) $row['hidden']
			&& (string) ( $base['visibility'] ?? 'all' ) === (string) $row['visibility']
			&& (string) ( $base['capability'] ?? 'read' ) === (string) $row['capability']
			&& (bool) ( $base['login_required'] ?? false ) === (bool) $row['login_required']
			&& (string) ( $base['guest_label'] ?? '' ) === (string) $row['guest_label'];
	}

	/**
	 * Return persisted overrides for a given scope, keyed by tab slug.
	 *
	 * @param string $scope One of: main, profile, space, mobile.
	 * @return array<string, array<string, mixed>>
	 */
	private function get_overrides_for_scope( string $scope ): array {
		$option = self::SCOPE_OPTION_MAP[ $scope ] ?? self::SCOPE_OPTION_MAP['main'];
		return (array) get_option( $option, array() );
	}

	/**
	 * Return persisted overrides for the main scope (backward-compat helper).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_overrides(): array {
		return $this->get_overrides_for_scope( 'main' );
	}

	/**
	 * Return the built-in BuddyNext main navigation tabs.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function default_tabs(): array {
		$tabs  = array_merge( $this->core_main_tabs(), $this->partner_main_tabs() );
		$known = array_flip( array_column( $tabs, 'slug' ) );
		foreach ( $this->registered_rail_items() as $item ) {
			$key = sanitize_key( (string) ( $item['key'] ?? '' ) );
			if ( '' === $key || isset( $known[ $key ] ) ) {
				continue;
			}
			$known[ $key ] = true;
			$tabs[]        = array(
				'slug'        => $key,
				'label'       => sanitize_text_field( (string) ( $item['label'] ?? $key ) ),
				'order'       => (int) ( $item['order'] ?? 0 ) > 0 ? (int) $item['order'] : 300,
				'icon'        => '' !== (string) ( $item['icon'] ?? '' ) ? sanitize_key( (string) $item['icon'] ) : 'tab-custom',
				'description' => __( 'Added by another plugin', 'buddynext' ),
				'capability'  => 'read',
				'core'        => false,
			);
		}
		return $tabs;
	}

	/**
	 * Rail items other plugins add on `buddynext_rail_items`, as they stand
	 * before the owner's overrides (priority 20) rename or hide them, so the
	 * editor lists every item the rail can show under its own default label.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function registered_rail_items(): array {
		$shell = buddynext_service( 'shell_nav' );
		if ( ! is_object( $shell ) ) {
			return array();
		}
		$captured = array();
		$capture  = static function ( $items ) use ( &$captured ) {
			$captured = (array) $items;
			return $items;
		};
		add_filter( 'buddynext_rail_items', $capture, 19 );
		apply_filters( 'buddynext_rail_items', $shell->base_items( get_current_user_id() ), '' );
		remove_filter( 'buddynext_rail_items', $capture, 19 );
		return $captured;
	}

	/**
	 * Rail rows that exist only while a partner plugin is registered on the
	 * integration registry (Media, Discussions, Leaderboard, Events). They are
	 * injected into the rail by the partner bridges; listing them here lets the
	 * owner hide, relabel and reorder them like any other item. Rows carry
	 * `integration` so the editor shows when Integration Settings has them off.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function partner_main_tabs(): array {
		$rows = array(
			'media'          => array( __( 'Media', 'buddynext' ), 'image', 205, __( 'The member\'s own media library.', 'buddynext' ) ),
			'discussions'    => array( __( 'Discussions', 'buddynext' ), 'messages-square', 60, __( 'The community forum home.', 'buddynext' ) ),
			'my-discussions' => array( __( 'My discussions', 'buddynext' ), 'list', 206, __( 'Discussions the member has started.', 'buddynext' ) ),
			'events'         => array( __( 'Events', 'buddynext' ), 'calendar', 207, __( 'Events the member is hosting or attending.', 'buddynext' ) ),
			'leaderboard'    => array( __( 'Leaderboard', 'buddynext' ), 'award', 95, __( 'Community points leaderboard.', 'buddynext' ) ),
		);
		// Rail key => integration registry key.
		$integration = array(
			'media'          => 'media',
			'discussions'    => 'jetonomy',
			'my-discussions' => 'jetonomy',
			'events'         => 'eventonomy',
			'leaderboard'    => 'gamification',
		);
		$registered  = buddynext_integrations();
		$tabs        = array();
		foreach ( $rows as $slug => $row ) {
			if ( ! isset( $registered[ $integration[ $slug ] ] ) ) {
				continue;
			}
			$tabs[] = array(
				'slug'        => $slug,
				'label'       => $row[0],
				'order'       => $row[2],
				'icon'        => $row[1],
				'description' => $row[3],
				'capability'  => 'read',
				'integration' => $integration[ $slug ],
			);
		}
		return $tabs;
	}

	/**
	 * Built-in main-scope rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function core_main_tabs(): array {
		return array(
			array(
				'slug'        => 'feed',
				'label'       => __( 'Activity', 'buddynext' ),
				'order'       => 10,
				'icon'        => 'tab-feed',
				'description' => __( 'Main community feed', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'explore',
				'label'       => __( 'Explore', 'buddynext' ),
				'order'       => 20,
				'icon'        => 'tab-globe',
				'description' => __( 'Discover posts from across the community', 'buddynext' ),
				'capability'  => 'read',
				// Visible by default: the left rail already shows Explore as a core
				// nav item (hardcoded prior to this row's existence), so it must
				// default to on the same way 'people' below does - otherwise saving
				// the nav form for the first time would hide Explore from the rail.
				'hidden'      => false,
			),
			array(
				'slug'        => 'spaces',
				'label'       => __( 'Spaces', 'buddynext' ),
				'order'       => 30,
				'icon'        => 'tab-spaces',
				'description' => __( 'Browse and manage spaces', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'           => 'my-spaces',
				'label'          => __( 'My spaces', 'buddynext' ),
				'order'          => 31,
				'icon'           => 'tab-spaces',
				'description'    => __( 'Expandable list of the member\'s own spaces. It always sits under Spaces, so its position here does not move it. Hide it to keep the rail short.', 'buddynext' ),
				'capability'     => 'read',
				'hidden'         => false,
				'login_required' => true,
			),
			array(
				'slug'            => 'messages',
				'label'           => __( 'Messages', 'buddynext' ),
				'order'           => 40,
				'icon'            => 'tab-messages',
				'description'     => __( 'Direct messages', 'buddynext' ),
				'capability'      => 'read',
				'requires_plugin' => 'WPMediaVerse',
			),
			array(
				'slug'        => 'notifications',
				'label'       => __( 'Notifications', 'buddynext' ),
				'order'       => 50,
				'icon'        => 'tab-notifications',
				'description' => __( 'Activity notifications', 'buddynext' ),
				'capability'  => 'read',
			),
			array(
				'slug'        => 'people',
				'label'       => __( 'Members', 'buddynext' ),
				'order'       => 60,
				'icon'        => 'tab-people',
				'description' => __( 'Page that renders the member directory and individual profile URLs.', 'buddynext' ),
				'capability'  => 'read',
				// Visible by default: the left rail shows Members as a core nav
				// item, so it must default to on (otherwise saving the nav form
				// would hide Members from the rail). Owners can still toggle it.
				'hidden'      => false,
			),
			array(
				'slug'        => 'auth',
				'label'       => __( 'Login / Register', 'buddynext' ),
				'order'       => 70,
				'icon'        => 'tab-auth',
				'description' => __( 'Page that renders the login, registration, and password reset forms.', 'buddynext' ),
				'capability'  => 'read',
				'hidden'      => true,
			),
			// Personal "You" group shown at the foot of the left rail. These are
			// nav-only items (no backing page) rendered by templates/shell/rail.php
			// under the "You" heading and flowed through buddynext_rail_items, so
			// hide / relabel / reorder / cap-gate apply here the same as the
			// community tabs above. login_required because they target the current
			// member.
			array(
				'slug'           => 'profile',
				'label'          => __( 'Profile', 'buddynext' ),
				'order'          => 200,
				'icon'           => 'tab-profile',
				'description'    => __( 'The current member\'s own profile.', 'buddynext' ),
				'capability'     => 'read',
				'login_required' => true,
			),
			array(
				'slug'           => 'edit-profile',
				'label'          => __( 'Edit profile', 'buddynext' ),
				'order'          => 210,
				'icon'           => 'tab-edit',
				'description'    => __( 'Edit the current member\'s own profile.', 'buddynext' ),
				'capability'     => 'read',
				'login_required' => true,
			),
			array(
				'slug'           => 'bookmarks',
				'label'          => __( 'Saved', 'buddynext' ),
				'order'          => 220,
				'icon'           => 'tab-bookmark',
				'description'    => __( 'Posts the current member has saved.', 'buddynext' ),
				'capability'     => 'read',
				'login_required' => true,
			),
			array(
				'slug'           => 'settings',
				'label'          => __( 'Settings', 'buddynext' ),
				'order'          => 230,
				'icon'           => 'tab-settings',
				'description'    => __( 'The current member\'s account and notification settings.', 'buddynext' ),
				'capability'     => 'read',
				'login_required' => true,
			),
		);
	}
}
