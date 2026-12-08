<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Front-end applier for the Settings → Navigation overrides.
 *
 * The Navigation admin (Admin\NavManager) persists per-scope overrides
 * (hidden / label / order) into the buddynext_nav_overrides* options. That
 * admin class only runs in wp-admin, so the SAVE side has no effect on its own
 * — this class is the READ side: it hooks the front-end navigation filters and
 * applies the saved overrides so toggling a tab off in the admin actually hides
 * it, relabelling actually renames it, and reordering actually reorders it.
 *
 * Scope → option → filter:
 *   main → buddynext_nav_overrides → buddynext_rail_items (left rail)
 *
 * Profile / space / mobile scopes are wired as their renderers are connected.
 *
 * @package BuddyNext\Nav
 */

declare( strict_types=1 );

namespace BuddyNext\Nav;

/**
 * Applies Settings → Navigation overrides to the front-end nav renderers.
 */
final class NavOverrides {

	/**
	 * Scope key → option name where Admin\NavManager stores that scope's
	 * overrides. Mirrors NavManager::SCOPE_OPTION_MAP.
	 *
	 * @var array<string,string>
	 */
	private const SCOPE_OPTION = array(
		'main'    => 'buddynext_nav_overrides',
		'profile' => 'buddynext_nav_overrides_profile',
		'space'   => 'buddynext_nav_overrides_space',
		'mobile'  => 'buddynext_nav_overrides_mobile',
		'account' => 'buddynext_nav_overrides_account',
	);

	/**
	 * Hook the front-end nav filters.
	 *
	 * @return void
	 */
	public function register(): void {
		// Run late (20) so admin overrides win over bridge-injected items.
		add_filter( 'buddynext_rail_items', array( $this, 'apply_rail' ), 20, 2 );
		// Profile AND space tabs now flow through the unified Nav API; overrides
		// apply to the resolved registry items (id-keyed), per surface.
		add_filter( 'buddynext_nav_items', array( $this, 'apply_nav_items' ), 20, 2 );
		add_filter( 'buddynext_mobile_nav_items', array( $this, 'apply_mobile_items' ), 20, 2 );
		add_filter( 'buddynext_user_links', array( $this, 'apply_user_links' ), 20, 2 );
	}

	/**
	 * Read a scope's stored overrides (slug => {hidden,label,order,…}).
	 *
	 * @param string $scope One of: main, profile, space, mobile, account.
	 * @return array<string,array<string,mixed>>
	 */
	private function overrides( string $scope ): array {
		$option = self::SCOPE_OPTION[ $scope ] ?? '';
		if ( '' === $option ) {
			return array();
		}
		$stored = get_option( $option, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether an item is hidden from this viewer, by the hide switch or the access
	 * gate: a main-scope item that has no rail row of its own (the My-spaces
	 * switcher), or a profile tab a menu link points at.
	 *
	 * @param string $slug  Item slug.
	 * @param string $scope Override scope (main or profile).
	 * @return bool
	 */
	public function is_hidden( string $slug, string $scope = 'main' ): bool {
		$ov = (array) ( $this->overrides( $scope )[ sanitize_key( $slug ) ] ?? array() );
		return ! empty( $ov['hidden'] ) || $this->tab_denied( $ov );
	}

	/**
	 * The owner's label for a main-scope item that has no rail row of its own.
	 *
	 * @param string $slug     Main-scope item slug.
	 * @param string $fallback Default label.
	 * @return string
	 */
	public function label( string $slug, string $fallback ): string {
		$label = (string) ( $this->overrides( 'main' )[ sanitize_key( $slug ) ]['label'] ?? '' );
		return '' !== $label ? sanitize_text_field( $label ) : $fallback;
	}

	/**
	 * Whether an override denies the current viewer access to a tab, per its
	 * visibility / required-capability / login-required settings. Shared by the
	 * rail + mobile appliers so the gate behaves identically everywhere.
	 *
	 * @param array<string,mixed> $ov Override row.
	 * @return bool
	 */
	private function tab_denied( array $ov ): bool {
		$logged_in = is_user_logged_in();

		$vis = (string) ( $ov['visibility'] ?? 'all' );
		if ( 'logged_in' === $vis && ! $logged_in ) {
			return true;
		}
		if ( 'admins' === $vis && ! current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( 'cap' === $vis ) {
			$cap = sanitize_key( (string) ( $ov['capability'] ?? 'read' ) );
			if ( '' !== $cap && ! current_user_can( $cap ) ) {
				return true;
			}
		}
		if ( ! empty( $ov['login_required'] ) && ! $logged_in ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a hidden profile tab is this member's own request list with requests
	 * waiting: Connections with a received connection request, Followers with a
	 * pending follow request. Other viewers and guests never get it back.
	 *
	 * @param string                    $id  Nav item id.
	 * @param \BuddyNext\Nav\NavContext $ctx Resolution context.
	 * @return bool
	 */
	private function owner_has_requests( string $id, \BuddyNext\Nav\NavContext $ctx ): bool {
		if ( 'profile' !== $ctx->surface || ! $ctx->is_self() ) {
			return false;
		}
		if ( 'connections' === $id ) {
			return array() !== buddynext_service( 'connections' )->pending_received( $ctx->subject_id, 1 );
		}
		if ( 'followers' === $id ) {
			return buddynext_service( 'follows' )->pending_followers_count( $ctx->subject_id ) > 0;
		}
		return false;
	}

	/**
	 * Whether the viewer may not open a main-nav section, per its Settings →
	 * Navigation visibility. The route calls this so "Admins only" keeps the page
	 * closed, not just its link. Same check the rail uses, so the two agree.
	 *
	 * @param string $hub Hub slug (the main-scope override key).
	 * @return bool
	 */
	public function denies_hub( string $hub ): bool {
		$overrides = $this->overrides( 'main' );
		return isset( $overrides[ $hub ] ) && is_array( $overrides[ $hub ] ) && $this->tab_denied( $overrides[ $hub ] );
	}

	/**
	 * Apply main-scope overrides to the left-rail item list.
	 *
	 * Each rail item carries a `key` that matches a NavManager main-scope slug
	 * (feed/explore/people/spaces/notifications/messages). For any item with a
	 * saved override: hide it (`show` => false), relabel it, and reorder it.
	 *
	 * @param array<int,array<string,mixed>> $items Rail item definitions.
	 * @param string                         $hub   Current hub slug (unused).
	 * @return array<int,array<string,mixed>>
	 */
	public function apply_rail( $items, $hub = '' ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $hub is part of the buddynext_rail_items filter signature (accepted_args=2).
		$items     = (array) $items;
		$overrides = $this->overrides( 'main' );

		// NOTE: do not early-return when there are no overrides. The
		// buddynext_nav_tabs bridge below must still run on a default site so a
		// programmatically registered main-nav tab reaches the rail even when the
		// admin has saved no nav overrides. The override loops below are no-ops
		// against an empty override set.

		$index = 0;
		foreach ( $items as &$item ) {
			// Preserve current visual order for items with no saved order.
			if ( isset( $item['order'] ) ) {
				$item['order'] = (int) $item['order'];
			} else {
				++$index;
				$item['order'] = $index * 10;
			}

			$key = sanitize_key( (string) ( $item['key'] ?? '' ) );
			if ( '' === $key || ! isset( $overrides[ $key ] ) ) {
				continue;
			}
			$ov = (array) $overrides[ $key ];

			if ( ! empty( $ov['hidden'] ) ) {
				$item['show'] = false;
			}
			if ( isset( $ov['label'] ) && '' !== (string) $ov['label'] ) {
				$item['label'] = sanitize_text_field( (string) $ov['label'] );
			}
			if ( isset( $ov['order'] ) ) {
				$item['order'] = max( 1, (int) $ov['order'] );
			}

			// Access gate — visibility / capability / login-required. A denied tab
			// is hidden, unless a guest label is set for logged-out visitors, in
			// which case it becomes a sign-in call-to-action.
			if ( $this->tab_denied( $ov ) ) {
				$guest_label = sanitize_text_field( (string) ( $ov['guest_label'] ?? '' ) );
				if ( '' !== $guest_label && ! is_user_logged_in() ) {
					$item['label'] = $guest_label;
					$item['url']   = \BuddyNext\Core\PageRouter::login_url();
				} else {
					$item['show'] = false;
				}
			}
		}
		unset( $item );

		// Append admin-created custom tabs. NavManager stores these in the same
		// overrides option flagged custom => true (label + url + capability), and
		// the admin list already surfaces them via get_tabs_for_scope(). The rail
		// previously only mutated existing items, so a custom tab never reached the
		// front end — add each as a new rail link here.
		$existing_keys = array();
		foreach ( $items as $existing ) {
			$existing_keys[ sanitize_key( (string) ( $existing['key'] ?? '' ) ) ] = true;
		}
		$fallback_order = ( count( $items ) + 1 ) * 10;
		foreach ( $overrides as $slug => $ov ) {
			$ov   = (array) $ov;
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || empty( $ov['custom'] ) || ! empty( $ov['hidden'] ) || isset( $existing_keys[ $slug ] ) ) {
				continue;
			}
			$url = esc_url_raw( (string) ( $ov['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			// Honour the configured capability (default 'read' = any logged-in user).
			$cap = sanitize_key( (string) ( $ov['capability'] ?? 'read' ) );
			if ( '' !== $cap && ! current_user_can( $cap ) ) {
				continue;
			}
			$items[]         = array(
				'key'   => $slug,
				'label' => sanitize_text_field( (string) ( $ov['label'] ?? $slug ) ),
				'url'   => $url,
				'icon'  => sanitize_key( (string) ( $ov['icon'] ?? 'link' ) ),
				'show'  => true,
				'order' => isset( $ov['order'] ) ? max( 1, (int) $ov['order'] ) : $fallback_order,
			);
			$fallback_order += 10;
		}

		// Bridge the documented main-nav filter to the front end. NavManager's
		// editor builds its catalogue from buddynext_nav_tabs, but that filter is
		// otherwise admin-only — a tab a plugin registers there never reached the
		// rail. Applying it here with an empty seed yields only the tabs
		// third-party code added (core defaults are seeded inside NavManager, not
		// via add_filter), so each programmatic main-nav tab carrying a URL is
		// surfaced as a rail link, deduped against existing keys + capability-gated.
		$registered = (array) apply_filters( 'buddynext_nav_tabs', array() );
		$rail_keys  = array();
		foreach ( $items as $existing_item ) {
			$rail_keys[ sanitize_key( (string) ( $existing_item['key'] ?? '' ) ) ] = true;
		}
		foreach ( $registered as $reg ) {
			if ( ! is_array( $reg ) ) {
				continue;
			}
			$slug = sanitize_key( (string) ( $reg['slug'] ?? '' ) );
			$url  = esc_url_raw( (string) ( $reg['url'] ?? '' ) );
			if ( '' === $slug || '' === $url || isset( $rail_keys[ $slug ] ) ) {
				continue;
			}
			$cap = sanitize_key( (string) ( $reg['capability'] ?? 'read' ) );
			if ( '' !== $cap && ! current_user_can( $cap ) ) {
				continue;
			}
			$rail_keys[ $slug ] = true;
			$items[]            = array(
				'key'   => $slug,
				'label' => sanitize_text_field( (string) ( $reg['label'] ?? $slug ) ),
				'url'   => $url,
				'icon'  => sanitize_key( (string) ( $reg['icon'] ?? 'link' ) ),
				'show'  => true,
				'order' => isset( $reg['order'] ) ? max( 1, (int) $reg['order'] ) : $fallback_order,
			);
			$fallback_order    += 10;
		}

		usort(
			$items,
			static fn( array $a, array $b ): int => ( (int) ( $a['order'] ?? 10 ) ) <=> ( (int) ( $b['order'] ?? 10 ) )
		);

		return $items;
	}

	/**
	 * Keep a parent tab that owns no panel pointing at a child that still shows.
	 *
	 * A parent such as Network only forwards to its first child. When an owner
	 * hides that child, the parent's built-in link would land on a route with no
	 * panel, so it follows the first remaining child (lowest priority) instead,
	 * and a parent whose children are all hidden is dropped.
	 *
	 * @param array<int,array<string,mixed>> $items  Items after overrides.
	 * @param array<int,array<string,mixed>> $before Items before overrides.
	 * @return array<int,array<string,mixed>>
	 */
	private function repoint_parents( array $items, array $before ): array {
		$had_children = array();
		foreach ( $before as $item ) {
			if ( is_array( $item ) && ! empty( $item['parent'] ) ) {
				$had_children[ sanitize_key( (string) $item['parent'] ) ] = true;
			}
		}

		$first = array();
		foreach ( $items as $item ) {
			$parent = sanitize_key( (string) ( $item['parent'] ?? '' ) );
			if ( '' === $parent || ! isset( $item['url'] ) ) {
				continue;
			}
			$priority = (int) ( $item['priority'] ?? 10 );
			if ( ! isset( $first[ $parent ] ) || $priority < $first[ $parent ]['priority'] ) {
				$first[ $parent ] = array(
					'priority' => $priority,
					'url'      => $item['url'],
				);
			}
		}

		$out = array();
		foreach ( $items as $item ) {
			$id = sanitize_key( (string) ( $item['id'] ?? '' ) );
			// Only a parent that owns no panel of its own forwards to a child.
			if ( '' !== $id && empty( $item['parent'] ) && empty( $item['render'] ) && isset( $had_children[ $id ] ) ) {
				if ( ! isset( $first[ $id ] ) ) {
					continue;
				}
				$item['url'] = $first[ $id ]['url'];
			}
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Apply per-surface overrides to the unified Nav registry items.
	 *
	 * Hooked on `buddynext_nav_items` (which passes the raw registration arrays +
	 * the NavContext). Acts on the `profile` and `space` surfaces: hidden items are
	 * dropped, labels renamed, order applied (mapped to `priority` so the
	 * registry's own sort honours it), and admin-created custom tabs appended as
	 * registration arrays. Overrides are keyed by item id (== the legacy slug),
	 * read from the matching scope option (profile / space).
	 *
	 * @param mixed                     $items Raw registration arrays for the surface.
	 * @param \BuddyNext\Nav\NavContext $ctx   Resolution context.
	 * @return array<int,array<string,mixed>>
	 */
	public function apply_nav_items( $items, $ctx = null ): array {
		$items = is_array( $items ) ? $items : array();
		if ( ! ( $ctx instanceof \BuddyNext\Nav\NavContext )
			|| ! in_array( $ctx->surface, array( 'profile', 'space' ), true )
		) {
			return $items;
		}
		$scope     = $ctx->surface;
		$overrides = $this->overrides( $scope );
		if ( empty( $overrides ) ) {
			return $items;
		}

		$kept = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id = sanitize_key( (string) ( $item['id'] ?? '' ) );
			if ( '' !== $id && isset( $overrides[ $id ] ) ) {
				$ov = (array) $overrides[ $id ];

				if ( $this->tab_denied( $ov ) ) {
					continue; // Drop gated items.
				}
				if ( ! empty( $ov['hidden'] ) ) {
					if ( ! $this->owner_has_requests( $id, $ctx ) ) {
						continue; // Drop hidden items.
					}
					// The owner hid the tab, but its request list is where this member
					// accepts pending requests (the bell links there): answer the route,
					// draw no tab.
					$item['route_only'] = true;
				}
				if ( isset( $ov['label'] ) && '' !== (string) $ov['label'] ) {
					$item['label'] = sanitize_text_field( (string) $ov['label'] );
				}
				// Map admin order onto the registry's priority (lower = earlier),
				// and clear before/after so the explicit order wins cleanly.
				if ( isset( $ov['order'] ) ) {
					$item['priority'] = max( 1, (int) $ov['order'] );
					$item['before']   = null;
					$item['after']    = null;
				}
			}
			$kept[] = $item;
		}

		$kept = $this->repoint_parents( $kept, $items );

		// Append admin-created custom tabs (mirrors apply_rail). NavManager stores
		// these flagged custom => true; rendered as a real link tab (url only).
		$existing = array();
		foreach ( $kept as $existing_item ) {
			$existing[ sanitize_key( (string) ( $existing_item['id'] ?? '' ) ) ] = true;
		}
		foreach ( $overrides as $slug => $ov ) {
			$ov   = (array) $ov;
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || empty( $ov['custom'] ) || ! empty( $ov['hidden'] ) || isset( $existing[ $slug ] ) ) {
				continue;
			}
			$url = $this->resolve_tokens( (string) ( $ov['url'] ?? '' ), $ctx );
			if ( '' === $url ) {
				continue;
			}
			$cap = sanitize_key( (string) ( $ov['capability'] ?? 'read' ) );
			if ( '' !== $cap && ! current_user_can( $cap ) ) {
				continue;
			}
			$kept[] = array(
				'id'       => $slug,
				'surface'  => $scope,
				'layer'    => 'primary',
				'label'    => sanitize_text_field( (string) ( $ov['label'] ?? $slug ) ),
				'url'      => $url,
				'icon'     => sanitize_key( (string) ( $ov['icon'] ?? 'link' ) ),
				'priority' => isset( $ov['order'] ) ? max( 1, (int) $ov['order'] ) : 900,
			);
		}

		return $kept;
	}

	/**
	 * Resolve subject tokens in an admin-authored custom tab URL.
	 *
	 * A custom tab is defined ONCE, site-wide, and appears on EVERY space (or every
	 * profile) — that uniformity is deliberate: a member who joins five spaces must
	 * not meet five different navigations, and the native app has to be able to
	 * render the tab bar. But the stored URL was a single literal href, so a tab
	 * meant for "this space" pointed at the SAME space from every space on the site.
	 *
	 * Tokens make one definition resolve into the subject actually being viewed:
	 *
	 *   Space surface   — {space_id}, {slug}, {space_url}
	 *   Profile surface — {user_id}, {slug} (user_nicename), {profile_url}
	 *
	 * e.g. `{space_url}resources/` or `https://example.com/handbook/?space={slug}`.
	 * A URL with no tokens keeps working exactly as before.
	 *
	 * @param string                         $url Raw URL as stored by NavManager.
	 * @param \BuddyNext\Nav\NavContext|null $ctx Resolution context.
	 * @return string Escaped URL with tokens resolved, or '' when unusable.
	 */
	private function resolve_tokens( string $url, $ctx = null ): string {
		$url = trim( $url );

		if ( '' === $url || ! ( $ctx instanceof \BuddyNext\Nav\NavContext ) || $ctx->subject_id <= 0 ) {
			return esc_url_raw( $url );
		}

		if ( 'space' === $ctx->surface ) {
			$space = ( new \BuddyNext\Spaces\SpaceService() )->get( $ctx->subject_id );

			if ( null === $space ) {
				return esc_url_raw( $url );
			}

			$replacements = array(
				'{space_id}'  => (string) $ctx->subject_id,
				'{slug}'      => (string) ( $space['slug'] ?? '' ),
				'{space_url}' => trailingslashit( \BuddyNext\Core\PageRouter::space_url( $ctx->subject_id ) ),
			);
		} else {
			$user = get_userdata( $ctx->subject_id );

			if ( ! $user ) {
				return esc_url_raw( $url );
			}

			$replacements = array(
				'{user_id}'     => (string) $ctx->subject_id,
				'{slug}'        => (string) $user->user_nicename,
				'{profile_url}' => trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $ctx->subject_id ) ),
			);
		}

		return esc_url_raw( strtr( $url, $replacements ) );
	}

	// (Removed) apply_space_tabs — the space tab bar now flows through the unified
	// Nav registry, so space-scope overrides are applied by apply_nav_items()
	// above (the same id-keyed path as profile), not the legacy buddynext_space_tabs.

	/**
	 * Apply mobile-scope overrides to the curated bottom-bar items.
	 *
	 * Deliberately honours only hidden + label (not order): the bottom bar is a
	 * fixed 5-slot strip whose centre Create button must stay centred, so
	 * reordering is intentionally not applied. Only slots whose slug the mobile
	 * admin scope controls (feed/spaces/notifications) are affected; the Create
	 * and Profile shortcuts have no override and always render.
	 *
	 * @param mixed  $items  Bar item definitions.
	 * @param string $active Active section key (unused).
	 * @return array<int,array<string,mixed>>
	 */
	public function apply_mobile_items( $items, $active = '' ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $active is part of the buddynext_mobile_nav_items filter signature (accepted_args=2).
		$items = (array) $items;

		// The bar follows the Visibility the owner set for the section on the main
		// Navigation tab, so "Admins only" is set once and the rail, the bar and the
		// page agree. The mobile scope still owns hidden, label and order.
		$main = $this->overrides( 'main' );
		foreach ( $items as &$entry ) {
			$main_key = is_array( $entry ) ? sanitize_key( (string) ( $entry['key'] ?? '' ) ) : '';
			if ( '' !== $main_key && isset( $main[ $main_key ] ) && is_array( $main[ $main_key ] ) && $this->tab_denied( $main[ $main_key ] ) ) {
				$entry['show'] = false;
			}
		}
		unset( $entry );

		$overrides = $this->overrides( 'mobile' );
		if ( empty( $overrides ) ) {
			return $items;
		}

		foreach ( $items as &$item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$key = sanitize_key( (string) ( $item['key'] ?? '' ) );
			if ( '' === $key || ! isset( $overrides[ $key ] ) ) {
				continue;
			}
			$ov = (array) $overrides[ $key ];

			if ( ! empty( $ov['hidden'] ) || $this->tab_denied( $ov ) ) {
				$item['show'] = false;
			}
			if ( isset( $ov['label'] ) && '' !== (string) $ov['label'] ) {
				$item['label'] = sanitize_text_field( (string) $ov['label'] );
			}
		}
		unset( $item );

		// ORDER. The admin can drag the mobile tabs, so the bar has to honour it — a drag
		// handle whose result is discarded is worse than no handle at all.
		//
		// The one thing that cannot move is Create. It is centred by ARITHMETIC, not by a CSS
		// offset: it is `flex: 0 0 44px` between two `flex: 1` groups, so it lands on the
		// viewport centre only while it has the same number of slots on each side. Let it be
		// dragged and the bar goes visibly lopsided (Messages once did this as a 6th slot and
		// pushed Create 35px off-centre at 390px).
		//
		// So: sort every OTHER slot by the saved order, then put Create back in the middle. Two
		// each side, still centred, and the four tabs around it are the admin's to arrange.
		// Two slots are not nav tabs and are never overridable (nav.php says so, and neither has
		// a config panel in the Navigation screen, so neither can carry a saved order):
		// - create  : centred by arithmetic. Must keep equal slots either side.
		// - profile : the fixed last slot, and the anchor the "More" sheet folds into.
		// They are lifted out, the real tabs are sorted, and then they go back where they belong.
		$create  = null;
		$profile = null;
		$rest    = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$item_key = sanitize_key( (string) ( $item['key'] ?? '' ) );
			if ( 'create' === $item_key ) {
				$create = $item;
				continue;
			}
			if ( 'profile' === $item_key ) {
				$profile = $item;
				continue;
			}
			$rest[] = $item;
		}

		$position = 0;
		foreach ( $rest as $index => $item ) {
			$key   = sanitize_key( (string) ( $item['key'] ?? '' ) );
			$ov    = isset( $overrides[ $key ] ) ? (array) $overrides[ $key ] : array();
			$order = isset( $ov['order'] ) ? max( 1, (int) $ov['order'] ) : ( ( $index + 1 ) * 10 );

			// A stable tiebreak, so two slots sharing an order keep their declared sequence
			// instead of flipping between page loads.
			$rest[ $index ]['order'] = $order;
			$rest[ $index ]['_seq']  = $position++;
		}

		usort(
			$rest,
			static function ( array $a, array $b ): int {
				$cmp = ( (int) ( $a['order'] ?? 0 ) ) <=> ( (int) ( $b['order'] ?? 0 ) );

				return 0 !== $cmp ? $cmp : ( ( (int) ( $a['_seq'] ?? 0 ) ) <=> ( (int) ( $b['_seq'] ?? 0 ) ) );
			}
		);

		foreach ( $rest as $index => $item ) {
			unset( $rest[ $index ]['_seq'] );
		}

		if ( null !== $profile ) {
			$rest[] = $profile;
		}

		if ( null !== $create ) {
			/*
			 * Back to the middle — of the slots that will actually RENDER.
			 *
			 * intdiv( count( $rest ), 2 ) counted ghosts. Hiding a slot here only sets
			 * show=false; nav.php drops it later (`empty( $bn_m_item['show'] )`), so at
			 * this point $rest still holds the guest-only tabs a logged-in member will
			 * never see. For a logged-in viewer that is
			 * [feed, spaces, notifications, members(hidden), login(hidden), profile] —
			 * six, middle three, and Create lands FOURTH, after Alerts, with a 3/1 split.
			 * Measured at 390px: centre x = 268 against a viewport centre of 195.
			 *
			 * It only bit sites with saved mobile-nav overrides, because this whole
			 * method returns early without them — which is why the default install
			 * looks correct and an owner who touches the Navigation screen breaks the
			 * bar without touching Create at all.
			 *
			 * So: find the middle among the VISIBLE slots, then translate that back to
			 * an index in $rest. Create is centred by arithmetic (flex:0 0 auto between
			 * two flex:1 groups), so equal visible counts either side is the whole
			 * requirement.
			 */
			$visible = array();
			foreach ( $rest as $index => $item ) {
				if ( ! empty( $item['show'] ) ) {
					$visible[] = $index;
				}
			}

			$middle = intdiv( count( $visible ), 2 );
			$at     = $visible[ $middle ] ?? count( $rest );

			array_splice( $rest, $at, 0, array( $create ) );
		}

		$items = $rest;

		// Append admin-created custom tabs as overflow entries. The bottom bar is
		// a fixed 5-slot strip (centre Create must stay centred), so custom tabs do
		// not get their own slot — nav.php surfaces them, with Profile, in a "More"
		// sheet opened from the 5th slot. Each carries overflow => true.
		// No is_array() guard needed: the ordering pass above rebuilds $items from entries it
		// already filtered, so every element here is an array.
		$existing_keys = array();
		foreach ( $items as $existing_item ) {
			$existing_keys[ sanitize_key( (string) ( $existing_item['key'] ?? '' ) ) ] = true;
		}
		foreach ( $overrides as $slug => $ov ) {
			$ov   = (array) $ov;
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || empty( $ov['custom'] ) || ! empty( $ov['hidden'] ) || isset( $existing_keys[ $slug ] ) || $this->tab_denied( $ov ) ) {
				continue;
			}
			$url = esc_url_raw( (string) ( $ov['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$items[] = array(
				'key'      => $slug,
				'url'      => $url,
				'icon'     => sanitize_key( (string) ( $ov['icon'] ?? 'link' ) ),
				'label'    => sanitize_text_field( (string) ( $ov['label'] ?? $slug ) ),
				'show'     => true,
				'overflow' => true,
			);
		}

		return $items;
	}

	/**
	 * Apply the admin's Account Dropdown overrides to the header avatar menu.
	 *
	 * The dropdown was the one navigation surface with no admin control at all: its catalogue
	 * was hardcoded and the only lever was this very filter, so an owner who wanted to hide
	 * Bookmarks or add a Help link had to write PHP. It is now the `account` scope in
	 * Settings -> Navigation, sharing the toggles, drag-reorder, relabelling and custom links
	 * the other four scopes already use — rather than growing a second navigation manager
	 * beside the one we have.
	 *
	 * Keyed on the catalogue token minus its `#bn-` prefix, which is the slug NavManager stores.
	 *
	 * Runs at priority 20 so a site's own `buddynext_user_links` callback at the default 10 is
	 * still the developer-level override, and still wins on anything it sets.
	 *
	 * @param array<int,array<string,mixed>> $items     Catalogue rows.
	 * @param bool                           $for_admin True when building the list for
	 *                                                  the admin nav editor, which keeps
	 *                                                  hidden items so they stay
	 *                                                  toggleable (card 10286076480).
	 * @return array<int,array<string,mixed>>
	 */
	public function apply_user_links( $items, $for_admin = false ): array {
		$items     = (array) $items;
		$overrides = $this->overrides( 'account' );

		if ( empty( $overrides ) ) {
			return $items;
		}

		// The admin nav editor needs EVERY built-in item present even when hidden, so
		// the owner can toggle it back on — get_tabs_for_scope() marks it hidden for
		// the editor's toggle state. Dropping hidden items here (correct for the
		// frontend header) made the item vanish from the editor with no way to un-hide
		// it (card 10286076480). So for the editor, skip only the hidden-DROP; still
		// apply label/order overrides and still append the owner's custom links below.
		$bn_drop_hidden = ! $for_admin;

		$slug_of = static function ( array $item ): string {
			return sanitize_key( ltrim( str_replace( '#bn-', '', (string) ( $item['token'] ?? '' ) ), '-' ) );
		};

		$kept  = array();
		$index = 0;

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			++$index;
			$slug = $slug_of( $item );
			$ov   = isset( $overrides[ $slug ] ) ? (array) $overrides[ $slug ] : array();

			// Hidden, or denied by the item's capability/login gate. Log out is locked in the
			// admin (no hide toggle), so a member can always sign out. The editor keeps
			// hidden items (see $bn_drop_hidden) but a capability/login denial still drops
			// them — those are not owner-toggleable.
			if ( 'logout' !== $slug && ( ( $bn_drop_hidden && ! empty( $ov['hidden'] ) ) || $this->tab_denied( $ov ) ) ) {
				continue;
			}

			if ( isset( $ov['label'] ) && '' !== (string) $ov['label'] ) {
				$item['label'] = sanitize_text_field( (string) $ov['label'] );
			}

			$item['order'] = isset( $ov['order'] ) ? max( 1, (int) $ov['order'] ) : ( $index * 10 );

			$kept[] = $item;
		}

		// Custom links the owner added (label + URL + icon), stored in the same option with
		// custom => true, exactly as the other scopes store theirs.
		$existing = array();
		foreach ( $kept as $item ) {
			$existing[ $slug_of( $item ) ] = true;
		}

		$fallback = ( count( $kept ) + 1 ) * 10;

		foreach ( $overrides as $slug => $ov ) {
			$ov   = (array) $ov;
			$slug = sanitize_key( (string) $slug );
			$url  = isset( $ov['url'] ) ? esc_url_raw( (string) $ov['url'] ) : '';

			if ( '' === $slug || empty( $ov['custom'] ) || ! empty( $ov['hidden'] ) || isset( $existing[ $slug ] ) || '' === $url || $this->tab_denied( $ov ) ) {
				continue;
			}

			$fallback += 10;

			$kept[] = array(
				'token'      => '#bn-' . $slug,
				'label'      => sanitize_text_field( (string) ( $ov['label'] ?? $slug ) ),
				'icon'       => sanitize_key( (string) ( $ov['icon'] ?? 'link' ) ),
				'visibility' => UserLinks::LOGGEDIN,
				'url'        => $url,
				'order'      => isset( $ov['order'] ) ? max( 1, (int) $ov['order'] ) : $fallback,
				// Flag owner-added links so the admin (default_account_tabs) does not
				// mistake them for built-in defaults and mark them "Core - cannot be
				// removed". They are re-surfaced as deletable custom tabs there.
				'custom'     => true,
			);
		}

		usort(
			$kept,
			static function ( array $a, array $b ): int {
				return ( (int) ( $a['order'] ?? 0 ) ) <=> ( (int) ( $b['order'] ?? 0 ) );
			}
		);

		return $kept;
	}
}
