<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Space lifecycle service.
 *
 * Manages space creation, retrieval, updates, and deletion. Spaces are
 * community containers that users can join. Each space has a unique slug,
 * a type (open / private / secret), and is owned by the creator.
 *
 * When a space is created the owner is automatically inserted into
 * bn_space_members with role='owner' and the member_count is set to 1.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\Core\CacheService;
use WP_Error;

/**
 * Handles space CRUD.
 */
class SpaceService {

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_spaces';

	/**
	 * Action Scheduler hook of the background Space-deletion chain.
	 *
	 * @since 1.3.1
	 */
	public const DELETE_HOOK = 'buddynext_space_delete_chunk';

	/**
	 * Space meta that marks a Space hidden and being deleted in the background.
	 *
	 * @since 1.3.1
	 */
	public const DELETING_META = '_bn_deleting';

	/**
	 * Posts one deletion job removes by default.
	 *
	 * @since 1.3.1
	 */
	public const DELETE_CHUNK = 100;

	/**
	 * Cache TTL in seconds (10 minutes).
	 */
	private const CACHE_TTL = 600;

	/**
	 * Slugs reserved for spaces-hub routes — a member must never create a space
	 * whose slug shadows a real route (e.g. `mine` would collide with the
	 * /spaces/mine/ "My Spaces" view). Defence-in-depth alongside rewrite-rule
	 * ordering. Addons that register their own /spaces/<word>/ routes (e.g.
	 * Learnomy's plans/buy/manage) extend the list via buddynext_reserved_space_slugs.
	 *
	 * @var string[]
	 */
	private const RESERVED_SLUGS = array( 'mine', 'managed', 'joined' );

	/**
	 * How many top contributors are computed and cached per space.
	 *
	 * One cached list per space, sliced in PHP for whatever the caller asked for. This
	 * is the cap on that list, and it matches top_contributors()'s own limit ceiling —
	 * so no caller can ask for more than we cache and silently get a truncated answer.
	 */
	private const MAX_TOP_CONTRIBUTORS = 50;

	/**
	 * Space type — listed in directory; anyone can join.
	 */
	public const TYPE_OPEN = 'open';

	/**
	 * Space type — listed but join requires approval.
	 */
	public const TYPE_PRIVATE = 'private';

	/**
	 * Space type — hidden from non-members; admin-invite only.
	 *
	 * These three constants document the canonical core slugs. Validation and
	 * semantics now live in {@see SpaceTypeRegistry}, which also lets third
	 * parties register custom types via the `buddynext_space_types` filter.
	 */
	public const TYPE_SECRET = 'secret';

	/**
	 * Candidate parents returned per page by eligible_parents().
	 *
	 * The ONE source of truth for the parent-move picker's page size. The REST
	 * controller passes it, eligible_parents() defaults to it, and it is injected
	 * into the spaces Interactivity state so the JS "keep typing to narrow" affordance
	 * (which fires when a full page comes back) stays in step with the server. A full
	 * page is the signal that more matches exist. Card 10264295263.
	 */
	public const ELIGIBLE_PARENTS_PAGE = 20;

	/**
	 * Whether a slug is reserved for a spaces-hub route and so cannot be used as a
	 * space slug (defence-in-depth alongside rewrite-rule ordering — e.g. `mine`
	 * shadows /spaces/mine/). Filterable via buddynext_reserved_space_slugs so
	 * addon routes (Learnomy plans/buy/manage, etc.) can extend the list.
	 *
	 * @param string $slug Sanitized slug.
	 * @return bool
	 */
	public static function is_reserved_slug( string $slug ): bool {
		/**
		 * Reserved space slugs.
		 *
		 * @param string[] $reserved Reserved slug list.
		 */
		$reserved = (array) apply_filters( 'buddynext_reserved_space_slugs', self::RESERVED_SLUGS );

		return in_array( $slug, array_map( 'strval', $reserved ), true );
	}

	/**
	 * Return the i18n'd human-readable label for a space type.
	 *
	 * Canonical labels: open -> "Open", private -> "Private", secret -> "Secret".
	 * Use everywhere a type is rendered to a user (directory chips, hero badge,
	 * settings forms) so the surface vocabulary never drifts from the data layer.
	 *
	 * @param string $type One of 'open' | 'private' | 'secret'. Unknown values fall back to 'Open'.
	 * @return string Translated human label.
	 */
	public static function type_label( string $type ): string {
		return SpaceTypeRegistry::instance()->label( $type );
	}

	/**
	 * The space row as an object with category name/slug resolved.
	 *
	 * The one loader for the shared parts: the bare `get()` row plus its category
	 * lookup, cast to the object shape every part reads (hero, about, members,
	 * feed, sidebar). Used by the space hub shell AND each space panel render, so
	 * the hub and a panel never resolve the row two different ways.
	 *
	 * @param int $space_id Space ID.
	 * @return object|null Null when the space does not exist.
	 */
	public function get_object( int $space_id ): ?object {
		$row = $this->get( $space_id );
		if ( null === $row ) {
			return null;
		}
		$row['category_name'] = '';
		$row['category_slug'] = '';
		if ( ! empty( $row['category_id'] ) ) {
			$category = ( new SpaceCategoryService() )->get_by_id( (int) $row['category_id'] );
			if ( is_array( $category ) ) {
				$row['category_name'] = (string) ( $category['name'] ?? '' );
				$row['category_slug'] = (string) ( $category['slug'] ?? '' );
			}
		}
		return (object) $row;
	}

	/**
	 * Presentation meta shared by the space hub header and the About panel: the
	 * privacy type's label + tone and the formatted member count. One source so a
	 * panel and the shell never format the same facts two different ways.
	 *
	 * @param object $space Space object from {@see get_object()}.
	 * @return array{privacy_label:string,privacy_tone:string,member_count_fmt:string}
	 */
	public static function display_meta( object $space ): array {
		$type = isset( $space->type ) ? (string) $space->type : '';
		return array(
			'privacy_label'    => self::type_label( $type ),
			'privacy_tone'     => SpaceTypeRegistry::instance()->tone( $type ),
			'member_count_fmt' => number_format_i18n( (int) ( $space->member_count ?? 0 ) ),
		);
	}

	/**
	 * Return a single space by URL slug.
	 *
	 * @param string $slug Sanitized space slug.
	 * @return array|null Null when not found.
	 */
	public function get_by_slug( string $slug ): ?array {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}

		$cache_key = "space_slug_{$slug}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_spaces WHERE slug = %s LIMIT 1",
				$slug
			),
			ARRAY_A
		);

		if ( null === $row ) {
			wp_cache_set( $cache_key, 0, self::CACHE_GROUP, self::CACHE_TTL );
			return null;
		}

		$space = $this->hydrate( $row );
		wp_cache_set( $cache_key, $space, self::CACHE_GROUP, self::CACHE_TTL );
		return $space;
	}

	/**
	 * Space categories as an id => name map, ordered for admin pickers.
	 *
	 * @return array<int, string>
	 */
	public function get_categories(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}bn_space_categories ORDER BY sort_order ASC, name ASC" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->id ] = (string) $row->name;
		}
		return $out;
	}

	/**
	 * Space categories as full hydrated rows, ordered for admin/directory use.
	 *
	 * Unlike get_categories() (id => name map), this returns the complete row
	 * for each category — including colour, text colour, icon and directory
	 * visibility — so the unified taxonomy editor and the front-end directory
	 * can paint category colour.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_categories_full(): array {
		return ( new SpaceCategoryService() )->get_all();
	}

	/**
	 * Categories a space can be filed under, for every create/edit picker.
	 *
	 * One list for the directory create form, the create-sub-space form and space
	 * settings, so they cannot drift apart. Categories hidden from the directory
	 * are included: hidden only keeps them out of the directory filter chips.
	 *
	 * Each choice carries its `level` so a form whose parent can change filters in
	 * the browser; pass $is_sub when the form's level is fixed.
	 *
	 * A plugin can reserve categories through `buddynext_space_category_choices`; a
	 * reserved category the space already has ($keep_id) stays offered so saving
	 * settings keeps it.
	 *
	 * @param bool|null $is_sub  True: subspace choices only; false: main space; null: all.
	 * @param int       $user_id Member the list is for; 0 means the current user.
	 * @param int       $keep_id The space's current category, offered even when reserved.
	 * @return array<int, object{id:int, name:string, slug:string, level:string}>
	 */
	public function category_choices( ?bool $is_sub = null, int $user_id = 0, int $keep_id = 0 ): array {
		$all  = ( new SpaceCategoryService() )->get_all();
		$rows = $all;
		if ( null !== $is_sub ) {
			$rows = array_filter( $rows, static fn( array $c ): bool => SpaceCategoryService::allows( $c, $is_sub ) );
		}
		$rows = $this->allowed_categories( array_values( $rows ), $is_sub, $user_id ?: get_current_user_id(), 'picker' );
		if ( $keep_id > 0 && ! in_array( $keep_id, array_map( 'intval', array_column( $rows, 'id' ) ), true ) ) {
			$rows = array_merge( $rows, array_values( array_filter( $all, static fn( array $c ): bool => (int) $c['id'] === $keep_id ) ) );
		}
		return array_values(
			array_map(
				static fn( array $c ): object => (object) array(
					'id'    => (int) $c['id'],
					'name'  => (string) $c['name'],
					'slug'  => (string) $c['slug'],
					'level' => (string) $c['level'],
				),
				$rows
			)
		);
	}

	/**
	 * The category id to store for a space: null for none, or an existing category.
	 *
	 * The one check every create and update path (front-end forms, REST, app)
	 * goes through. A category hidden from the directory is still a valid pick.
	 *
	 * @param int  $category_id Requested category id; 0 or less means none.
	 * @param bool $is_sub      True when the space is (or is becoming) a subspace.
	 * @param bool $check_level False when nothing about the pairing changes (same
	 *                          category, same level): a space keeps a category the
	 *                          owner later limited to the other level, or a plugin
	 *                          later reserved.
	 * @param int  $user_id     Member creating or saving the space.
	 * @return int|null|WP_Error The id, null for none, or 400 for a missing category,
	 *                           one limited to the other level, or one reserved.
	 */
	private function resolve_category( int $category_id, bool $is_sub, bool $check_level = true, int $user_id = 0 ): int|null|WP_Error {
		if ( $category_id <= 0 ) {
			return null;
		}
		$category = ( new SpaceCategoryService() )->get_by_id( $category_id );
		if ( null === $category ) {
			return new WP_Error(
				'buddynext_invalid_category',
				__( 'That category does not exist. Pick another one.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}
		if ( $check_level && ! SpaceCategoryService::allows( $category, $is_sub ) ) {
			return new WP_Error(
				'buddynext_category_level',
				$is_sub
					? __( 'That category is for main spaces only. Pick another one for this subspace.', 'buddynext' )
					: __( 'That category is for subspaces only. Pick another one for this space.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}
		if ( $check_level && array() === $this->allowed_categories( array( $category ), $is_sub, $user_id, 'save' ) ) {
			return new WP_Error(
				'buddynext_category_reserved',
				__( 'That category is not available for your spaces. Pick another one.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}
		return $category_id;
	}

	/**
	 * The category rows a member may file a space under: what a plugin's filter leaves.
	 *
	 * Community admins are not filtered. Directory filter chips are not affected: a reserved
	 * category's spaces stay browsable.
	 *
	 * @param array<int, array<string, mixed>> $rows    Category rows.
	 * @param bool|null                        $is_sub  Level the space has; null when the form can change it.
	 * @param int                              $user_id Member picking or saving.
	 * @param string                           $context 'picker' or 'save'.
	 * @return array<int, array<string, mixed>>
	 */
	private function allowed_categories( array $rows, ?bool $is_sub, int $user_id, string $context ): array {
		if ( $user_id > 0 && buddynext_can( $user_id, 'buddynext-spaces/use-any-category' ) ) {
			return $rows;
		}
		/**
		 * Filters the space categories a member may pick or save, so a plugin can reserve
		 * a category for spaces it creates itself. Remove a row to reserve it. With no
		 * callback every category stays pickable. Site admins are not filtered; a space
		 * that already has a reserved category keeps it.
		 *
		 * A plugin creating spaces in its reserved category through SpaceService::create()
		 * can let its own call through on 'save' (for example with a flag it sets around
		 * the call).
		 *
		 * @since 1.3.4
		 *
		 * @param array<int, array<string, mixed>> $rows    Category rows (id, name, slug, level, ...).
		 * @param bool|null                        $is_sub  True subspace, false main space, null either.
		 * @param int                              $user_id Member picking or saving.
		 * @param string                           $context 'picker' (a create/edit form or the REST
		 *                                                  picker list) or 'save' (a create or update).
		 */
		return array_values( (array) apply_filters( 'buddynext_space_category_choices', $rows, $is_sub, $user_id, $context ) );
	}

	/**
	 * The default category a new space gets for this member: the owner's setting,
	 * or 0 when it is missing, limited to the other level, or reserved for them.
	 *
	 * @param int  $user_id Member creating the space.
	 * @param bool $is_sub  True for a subspace.
	 * @return int
	 */
	public function default_category_for( int $user_id, bool $is_sub = false ): int {
		$id = $this->resolve_category( (int) get_option( 'buddynext_space_default_category', 0 ), $is_sub, true, $user_id );
		return is_int( $id ) ? $id : 0;
	}

	/**
	 * A space name cut to the column's 100 characters, never through the middle of a "&lt;".
	 *
	 * @param string $name Submitted name.
	 * @return string
	 */
	private static function fit_name( string $name ): string {
		$name = sanitize_text_field( $name );
		return mb_strlen( $name ) > 100 ? (string) preg_replace( '/&(l|lt)?$/', '', mb_substr( $name, 0, 100 ) ) : $name;
	}

	/**
	 * Run the banned-words / blocklist scan over a space's name and description.
	 *
	 * Name and description are scanned as separate calls so the rejection copy
	 * names the field the offending word is actually in - a word typed into the
	 * description is reported as "space description", not "space name" (card
	 * 10264294340). A hard block is returned first; otherwise the flag verdict, if any, for the
	 * caller to report once the space is saved. Empty and unchanged fields are skipped.
	 *
	 * @param array  $data     Space data carrying optional 'name' and 'description'.
	 * @param int    $user_id  Author whose content is being scanned.
	 * @param int    $space_id Space id for the per-space banned list (0 on create).
	 * @param string $context  Scan context, 'create' or 'edit'.
	 * @param array  $before   The stored space on an edit.
	 * @return null|WP_Error A block or a flag verdict (see SafeguardService::is_flag_verdict()), null when clean.
	 */
	private function scan_space_text( array $data, int $user_id, int $space_id, string $context, array $before = array() ): ?WP_Error {
		$safeguard = buddynext_service( 'safeguard' );
		$flag      = null;
		$fields    = array(
			'space name'        => trim( (string) ( $data['name'] ?? '' ) ),
			'space description' => trim( (string) ( $data['description'] ?? '' ) ),
		);
		$stored    = array(
			'space name'        => trim( (string) ( $before['name'] ?? '' ) ),
			'space description' => trim( (string) ( $before['description'] ?? '' ) ),
		);

		foreach ( $fields as $label => $text ) {
			if ( '' === $text || $text === $stored[ $label ] ) {
				continue;
			}
			$scan = $safeguard->check_content( $text, '', $user_id, $space_id, $context, $label );
			if ( \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $scan ) ) {
				$flag = $scan;
			} elseif ( is_wp_error( $scan ) ) {
				return $scan;
			}
		}

		return $flag;
	}

	/**
	 * Create a new space.
	 *
	 * @param int   $owner_id Creator/owner user ID.
	 * @param array $data     Space data: name (required), slug (required), type, description, category_id, parent_id.
	 * @return int|WP_Error Inserted space ID or WP_Error on validation failure.
	 */
	public function create( int $owner_id, array $data ): int|WP_Error {
		global $wpdb;

		$slug = sanitize_title( $data['slug'] ?? '' );

		if ( '' === $slug ) {
			return new WP_Error( 'missing_slug', __( 'A web address is required.', 'buddynext' ) );
		}

		if ( self::is_reserved_slug( $slug ) ) {
			return new WP_Error( 'slug_reserved', __( 'That web address is reserved. Please choose another.', 'buddynext' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_spaces WHERE slug = %s",
				$slug
			)
		);

		if ( null !== $existing ) {
			return new WP_Error( 'slug_taken', __( 'This web address is already in use.', 'buddynext' ) );
		}

		// Per-member cap (Settings → Spaces → "Max spaces per member"): counts the spaces a member
		// starts. A sub-space is a room inside a space they already run; "Maximum sub-spaces per
		// parent" governs those, so the cap is not asked for one.
		if ( empty( $data['parent_id'] ) || (int) $data['parent_id'] <= 0 ) {
			$cap_error = $this->member_cap_error( $owner_id, $owner_id );
			if ( null !== $cap_error ) {
				return $cap_error;
			}
		}
		// Default visibility for new spaces (Settings → Spaces → New-space defaults).
		$req_type = (string) ( $data['type'] ?? SpaceTypeRegistry::instance()->default_type() );
		$type     = SpaceTypeRegistry::instance()->is_valid( $req_type ) ? $req_type : 'open';

		// Enforce two-level sub-space depth limit.
		$parent_id = isset( $data['parent_id'] ) ? (int) $data['parent_id'] : null;
		if ( null !== $parent_id && $parent_id > 0 ) {
			// Sub-spaces can be switched off entirely (Settings → Spaces). Stored
			// as the string flag '1'/'0' so the off-state persists reliably.
			if ( ! self::sub_spaces_enabled() ) {
				return new WP_Error(
					'sub_spaces_disabled',
					__( 'Sub-spaces are disabled on this community.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}

			// The parent must EXIST before we reason about its depth.
			//
			// This used to go straight to the grandparent lookup below, and read a
			// missing parent as a passing depth check: get_var() returns NULL for a
			// row that does not exist, which is indistinguishable from a real parent
			// whose own parent_id is NULL — and `null !== $grandparent` treats both as
			// "no grandparent, therefore fine". So a create() with a nonexistent
			// parent_id produced an ORPHAN sub-space: a row pointing at nothing,
			// invisible under any parent, unreachable in the tree.
			//
			// validate_parent_move() has always guarded this correctly (it returns
			// parent_not_found). Same rule, two code paths, one of them wrong.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$parent_row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, parent_id, is_archived, type FROM {$wpdb->prefix}bn_spaces WHERE id = %d",
					$parent_id
				),
				ARRAY_A
			);
			if ( ! $parent_row ) {
				return new WP_Error(
					'parent_not_found',
					__( 'The selected parent space does not exist.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}
			// An archived space is read-only: it takes no new sub-spaces either.
			if ( ! empty( $parent_row['is_archived'] ) ) {
				return new WP_Error(
					'parent_archived',
					__( 'This space is archived. Restore it before adding a sub-space.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}

			// Never more open than its parent. Narrowed, not refused, so an import keeps the space;
			// the REST route refuses a member's own choice before it gets here.
			$type = SpaceTypeRegistry::instance()->type_within( $type, (string) $parent_row['type'] );

			$grandparent = $parent_row['parent_id'];
			if ( null !== $grandparent && (int) $grandparent > 0 ) {
				return new WP_Error(
					'max_depth_exceeded',
					__( 'Spaces may only be nested two levels deep.', 'buddynext' )
				);
			}

			// Enforce the configured per-parent sub-space cap (Settings → Spaces →
			// "Max Sub-Spaces"). 0 = unlimited. Counts through count_subspaces() so all
			// three cap sites agree: this create() gate, validate_parent_move()'s
			// enforcement, and the eligible-parents picker all exclude ARCHIVED
			// children. The inline count here omitted is_archived = 0, so a root at cap
			// whose children were all archived was offered by the picker and accepted a
			// move but refused a create — three surfaces, two answers (card 10264295263).
			$max_sub = (int) get_option( 'buddynext_space_max_sub_spaces', 0 );
			if ( $max_sub > 0 ) {
				$existing_sub = $this->count_subspaces( $parent_id );
				if ( $existing_sub >= $max_sub ) {
					return new WP_Error(
						'max_sub_spaces_exceeded',
						sprintf(
							/* translators: %d: maximum number of sub-spaces allowed per parent. */
							_n( 'This space already has the maximum of %d sub-space.', 'This space already has the maximum of %d sub-spaces.', $max_sub, 'buddynext' ),
							$max_sub
						),
						array( 'status' => 422 )
					);
				}
			}
		}

		// A chosen category must exist; with none chosen, the configured default
		// applies when it still exists (a deleted default just means no category).
		if ( isset( $data['category_id'] ) && (int) $data['category_id'] > 0 ) {
			$category_id = $this->resolve_category( (int) $data['category_id'], null !== $parent_id && $parent_id > 0, true, $owner_id );
			if ( is_wp_error( $category_id ) ) {
				return $category_id;
			}
		} else {
			$category_id = $this->default_category_for( $owner_id, null !== $parent_id && $parent_id > 0 ) ?: null;
		}

		// Banned-words / blocklist scan on the space's public text, so a rule
		// enforced on posts and comments cannot be evaded by putting the text in a
		// space name or description. Name and description are scanned separately so
		// the rejection copy names the field the word was actually in ("space
		// description", not "space name") - card 10264294340. Hard block rejects;
		// a flag verdict is allowed through (reactive moderation).
		$bn_space_scan = $this->scan_space_text( $data, $owner_id, 0, 'create' );
		if ( is_wp_error( $bn_space_scan ) && ! \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $bn_space_scan ) ) {
			return $bn_space_scan;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_spaces',
			array(
				// The column holds 100 characters (the form's own cap); cut here so a
				// longer name from an importer or a bridge is stored, not refused.
				'name'         => self::fit_name( (string) ( $data['name'] ?? '' ) ),
				'slug'         => $slug,
				'description'  => isset( $data['description'] ) ? sanitize_textarea_field( $data['description'] ) : null,
				'category_id'  => $category_id,
				'parent_id'    => $parent_id,
				'type'         => $type,
				'owner_id'     => $owner_id,
				'member_count' => 1,
				// UTC write so the "Created" date localizes correctly via
				// buddynext_date_local() under any site timezone. Backdate::resolve()
				// returns now unless $data['created_at'] carries a valid past
				// timestamp (importer seam — migrated groups keep their history).
				'created_at'   => \BuddyNext\Core\Backdate::resolve( isset( $data['created_at'] ) ? (string) $data['created_at'] : null ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s' )
		);

		$space_id = (int) $wpdb->insert_id;

		// Auto-add owner as member. The owner's join backdates with the space —
		// a migrated group's creator did not join it at migration time.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $space_id,
				'user_id'   => $owner_id,
				'role'      => 'owner',
				'joined_at' => \BuddyNext\Core\Backdate::resolve( isset( $data['created_at'] ) ? (string) $data['created_at'] : null ),
			),
			array( '%d', '%d', '%s', '%s' )
		);

		/**
		 * Fires after a new space is created.
		 *
		 * @param int $space_id  Newly created space ID.
		 * @param int $owner_id  ID of the space owner.
		 */
		// A brand-new space has no space_{id} key to delete — nothing to invalidate, and
		// therefore nothing that would have told the directory it exists. Every other
		// write busts the listings as a side effect of busting its own row; create is the
		// one that has to say so explicitly, and it is also the one an owner is most
		// likely to notice: they make a space and it is not in the directory.
		self::flush_space_lists();

		\BuddyNext\Core\PageRouter::forget_space_url( $space_id );
		do_action( 'buddynext_space_created', $space_id, $owner_id );
		\BuddyNext\Moderation\ModerationService::report_if_flagged( $bn_space_scan, 'space', $space_id );

		return $space_id;
	}

	/**
	 * Return a single space by ID.
	 *
	 * @param int $space_id Space ID.
	 * @return array|null Null if not found.
	 */
	public function get( int $space_id ): ?array {
		$cache_key = "space_{$space_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (array) $cached;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_spaces WHERE id = %d",
				$space_id
			),
			ARRAY_A
		);

		if ( null === $row ) {
			return null;
		}

		$space = $this->hydrate( $row );

		wp_cache_set( $cache_key, $space, self::CACHE_GROUP, self::CACHE_TTL );

		return $space;
	}

	/**
	 * Load many spaces into get()'s cache in one query.
	 *
	 * A page of feed posts hydrates each post's space through get(), one query per
	 * space on a cold cache. Callers that are about to do that hand the ids here.
	 *
	 * @since 1.3.0
	 *
	 * @param int[] $space_ids Space IDs.
	 * @return void
	 */
	public function prime( array $space_ids ): void {
		$missing = array();
		foreach ( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) as $space_id ) {
			if ( false === wp_cache_get( "space_{$space_id}", self::CACHE_GROUP ) ) {
				$missing[] = $space_id;
			}
		}
		if ( ! $missing ) {
			return;
		}

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders from array_fill( %d ), every id bound; cached below.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_spaces WHERE id IN ( {$placeholders} )", ...$missing ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$spaces = $this->hydrate_all( $rows );
		foreach ( $spaces as $space ) {
			wp_cache_set( 'space_' . (int) $space['id'], $space, self::CACHE_GROUP, self::CACHE_TTL );
		}
		// is_archived() reads the parent too.
		$this->prime( array_column( $spaces, 'parent_id' ) );
	}

	/**
	 * The plan a set of Spaces is gated on, read in one query.
	 *
	 * A caller sorting many Spaces into gated and not gated (an event list's Space filter) must not load every
	 * row through get() just to read one column. A Space that no longer exists is left out of the answer.
	 *
	 * @since 1.3.1
	 *
	 * @param int[] $space_ids Space IDs.
	 * @return array<int, string> Existing Space id => required_ability ('' when not gated).
	 */
	public function required_abilities( array $space_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders from array_fill( %d ), every id bound; primary key lookup.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, required_ability FROM {$wpdb->prefix}bn_spaces WHERE id IN ( {$placeholders} )", ...$ids ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) ( $row['required_ability'] ?? '' );
		}
		return $out;
	}

	/**
	 * Write a Space's required_ability as the system, not as a user.
	 *
	 * For Pro's plan rows, which are the source of truth for the gate: update() capability-checks its actor, so a
	 * deleted or banned owner, cron or CLI would be refused and the column left empty, which reads as an open
	 * Space. Caches bust and buddynext_space_updated fires (actor 0) exactly as update() does.
	 *
	 * @since 1.3.1
	 *
	 * @param int    $space_id Space ID.
	 * @param string $ability  Ability slug, or '' to clear the gate.
	 * @return bool Whether the Space exists and the column now holds the value.
	 */
	public function set_required_ability( int $space_id, string $ability ): bool {
		$space = $this->get( $space_id );
		if ( null === $space ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'required_ability' => $ability ), array( 'id' => $space_id ), array( '%s' ), array( '%d' ) ) ) {
			return false;
		}

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		if ( '' !== (string) ( $space['slug'] ?? '' ) ) {
			wp_cache_delete( "space_slug_{$space['slug']}", self::CACHE_GROUP );
		}
		self::flush_space_lists();
		\BuddyNext\Core\PageRouter::forget_space_url( $space_id );
		do_action( 'buddynext_space_updated', $space_id, 0, array( 'required_ability' => $ability ), (string) ( $space['type'] ?? '' ) );

		return true;
	}

	/**
	 * Update a space.
	 *
	 * Only the owner (or a user with manage_options) may update a space.
	 *
	 * @param int   $space_id  Space to update.
	 * @param int   $user_id   User requesting the update.
	 * @param array $data      Fields to update: name, description, type, category_id.
	 * @return true|WP_Error
	 */
	public function update( int $space_id, int $user_id, array $data ): bool|WP_Error {
		$space = $this->get( $space_id );

		if ( null === $space ) {
			return new WP_Error( 'not_found', __( 'Space not found.', 'buddynext' ) );
		}

		// Space configuration (name, type/secret, category, rules) is owner-only —
		// a moderator moderates content, they do not rename the space or change its
		// privacy. Was buddynext-manage-space, which includes moderators.
		if ( ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to update this space.', 'buddynext' ) );
		}

		// Re-scan the space's public text on edit, so a banned word cannot be
		// introduced by renaming the space or rewriting its description after
		// creation. Name and description are scanned separately so the rejection
		// copy names the correct field (card 10264294340). Hard block rejects; a
		// flag verdict is allowed through.
		$bn_space_scan = $this->scan_space_text( $data, $user_id, $space_id, 'edit', (array) $space );
		if ( is_wp_error( $bn_space_scan ) && ! \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $bn_space_scan ) ) {
			return $bn_space_scan;
		}

		global $wpdb;

		$fields = array();
		$format = array();

		if ( isset( $data['name'] ) ) {
			$fields['name'] = self::fit_name( (string) $data['name'] );
			$format[]       = '%s';
		}
		if ( isset( $data['description'] ) ) {
			$fields['description'] = sanitize_textarea_field( $data['description'] );
			$format[]              = '%s';
		}
		if ( isset( $data['type'] ) && SpaceTypeRegistry::instance()->is_valid( (string) $data['type'] ) ) {
			$fields['type'] = $data['type'];
			$format[]       = '%s';
		}
		if ( isset( $data['category_id'] ) ) {
			// The level the space will have after this save: a parent sent with it
			// wins, otherwise its current parent.
			$is_sub      = (int) ( $space['parent_id'] ?? 0 ) > 0;
			$will_be_sub = array_key_exists( 'parent_id', $data ) ? (int) $data['parent_id'] > 0 : $is_sub;
			$unchanged   = (int) ( $space['category_id'] ?? 0 ) === (int) $data['category_id'] && $is_sub === $will_be_sub;
			$category_id = $this->resolve_category( (int) $data['category_id'], $will_be_sub, ! $unchanged, $user_id );
			if ( is_wp_error( $category_id ) ) {
				return $category_id;
			}
			$fields['category_id'] = $category_id;
			$format[]              = '%d';
		}
		if ( isset( $data['slug'] ) ) {
			$new_slug = sanitize_title( $data['slug'] );
			if ( '' !== $new_slug && $new_slug !== $space['slug'] ) {
				if ( self::is_reserved_slug( $new_slug ) ) {
					return new WP_Error( 'slug_reserved', __( 'That web address is reserved. Please choose another.', 'buddynext' ) );
				}
				// Ensure new slug is unique.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$conflict = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM {$wpdb->prefix}bn_spaces WHERE slug = %s AND id != %d LIMIT 1",
						$new_slug,
						$space_id
					)
				);
				if ( null === $conflict ) {
					$fields['slug'] = $new_slug;
					$format[]       = '%s';
				}
			}
		}
		if ( isset( $data['avatar_url'] ) ) {
			$fields['avatar_url'] = esc_url_raw( $data['avatar_url'] );
			$format[]             = '%s';
		}
		if ( isset( $data['cover_image_url'] ) ) {
			$fields['cover_image_url'] = esc_url_raw( $data['cover_image_url'] );
			$format[]                  = '%s';
		}
		if ( isset( $data['rules'] ) ) {
			$fields['rules'] = sanitize_textarea_field( (string) $data['rules'] );
			$format[]        = '%s';
		}

		// required_ability gates the space behind a plan/ability. Free ships no
		// ability system, so this is a seam: the filter returns null (field ignored)
		// unless Pro's GatedSpacesIntegration validates the submitted slug and
		// returns it (or '' to clear the gate).
		if ( array_key_exists( 'required_ability', $data ) ) {
			/**
			 * Validate a space's required_ability before it is persisted.
			 *
			 * @param string|null $ability  Validated ability slug, '' to clear, or null to ignore (default).
			 * @param mixed       $raw      Submitted value.
			 * @param int         $space_id Space being updated.
			 * @param int         $user_id  Actor.
			 */
			$ability = apply_filters( 'buddynext_sanitize_space_required_ability', null, $data['required_ability'], $space_id, $user_id );
			if ( null !== $ability ) {
				$fields['required_ability'] = (string) $ability;
				$format[]                   = '%s';
			}
		}

		// Move under a new parent, or detach to the top level. Validated for depth,
		// cycles, the per-parent cap, and manage permission on the new parent.
		if ( array_key_exists( 'parent_id', $data ) ) {
			$new_parent     = (int) $data['parent_id'];
			$current_parent = (int) ( $space['parent_id'] ?? 0 );
			if ( $new_parent !== $current_parent ) {
				$resolved = $this->validate_parent_move( $space_id, $space, $user_id, $new_parent );
				if ( is_wp_error( $resolved ) ) {
					return $resolved;
				}
				$fields['parent_id'] = $resolved; // int (move) or null (detach).
				$format[]            = '%d';
			}
		}

		// Checked when the type or the parent changes, so other fields still save.
		if ( isset( $fields['type'] ) || isset( $fields['parent_id'] ) ) {
			$type_error = $this->subspace_type_error(
				(string) ( $fields['type'] ?? $space['type'] ?? '' ),
				(int) ( array_key_exists( 'parent_id', $fields ) ? $fields['parent_id'] : ( $space['parent_id'] ?? 0 ) )
			);
			if ( null !== $type_error ) {
				return $type_error;
			}
		}

		if ( ! empty( $fields ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_spaces',
				$fields,
				array( 'id' => $space_id ),
				$format,
				array( '%d' )
			);
		}

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		self::flush_space_lists();
		if ( isset( $space['slug'] ) && '' !== $space['slug'] ) {
			wp_cache_delete( "space_slug_{$space['slug']}", self::CACHE_GROUP );
		}

		/**
		 * Fires after a space is updated.
		 *
		 * @param int   $space_id Space ID.
		 * @param int   $user_id  User who updated the space.
		 * @param array $data     Fields that were updated.
		 * @param string $previous_type The space's type before this save ('' if unknown), so a listener can tell a real type change from a save that repeats the same type.
		 */
		\BuddyNext\Core\PageRouter::forget_space_url( $space_id );
		do_action( 'buddynext_space_updated', $space_id, $user_id, $fields, (string) ( $space['type'] ?? '' ) );
		\BuddyNext\Moderation\ModerationService::report_if_flagged( $bn_space_scan, 'space', $space_id );

		// A space that became more closed takes its sub-spaces with it.
		if ( isset( $fields['type'] ) && ( $space['type'] ?? '' ) !== $fields['type'] ) {
			$after = 0;
			do {
				$after = $this->narrow_subspaces( $after, $space_id, $user_id );
			} while ( $after > 0 );
		}

		return true;
	}

	/**
	 * Why a space cannot have this type under this parent, or null when it can.
	 *
	 * @since 1.3.6
	 *
	 * @param string $type      Type slug the space would have.
	 * @param int    $parent_id Its parent space, 0 for a top-level space.
	 * @return WP_Error|null
	 */
	public function subspace_type_error( string $type, int $parent_id ): ?WP_Error {
		$parent = $parent_id > 0 ? $this->get( $parent_id ) : null;
		$types  = SpaceTypeRegistry::instance();
		if ( null === $parent || $types->type_within( $type, (string) $parent['type'] ) === $type ) {
			return null;
		}

		return new WP_Error(
			'subspace_too_open',
			// No parent name or type: the sub-space's owner may not be allowed to see the parent.
			__( 'A sub-space cannot be more open than its parent space.', 'buddynext' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * Bring sub-spaces that are more open than their parent down to the parent's level.
	 *
	 * Runs for one parent when it becomes more closed, and once over all of them on the upgrade to
	 * 1.3.6. Each change is written to the moderation log and fires buddynext_space_updated, so
	 * search, media, discussions and page caches follow. A parent whose type is not registered
	 * (its add-on is off) is left alone.
	 *
	 * @since 1.3.6
	 *
	 * @param int $after_id  Keyset cursor: only sub-spaces with a higher id.
	 * @param int $parent_id Only this parent's sub-spaces, 0 for every parent.
	 * @param int $actor_id  Who caused it, 0 for the system.
	 * @return int Cursor for the next batch, 0 when there is none.
	 */
	public function narrow_subspaces( int $after_id = 0, int $parent_id = 0, int $actor_id = 0 ): int {
		global $wpdb;

		$scope = $parent_id > 0 ? 'c.parent_id = ' . absint( $parent_id ) : 'c.parent_id > 0';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $scope is a fixed clause with an absint() id.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.slug, c.type, p.type AS parent_type
				 FROM {$wpdb->prefix}bn_spaces c
				 INNER JOIN {$wpdb->prefix}bn_spaces p ON p.id = c.parent_id
				 WHERE c.id > %d AND {$scope}
				 ORDER BY c.id ASC LIMIT 200",
				$after_id
			)
		);

		$types = SpaceTypeRegistry::instance();
		foreach ( $rows as $row ) {
			$type = $types->type_within( (string) $row->type, (string) $row->parent_type );
			if ( $type === $row->type || ! $types->is_valid( (string) $row->parent_type ) ) {
				continue;
			}
			$id = (int) $row->id;
			if ( ! $wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'type' => $type ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ) ) {
				continue;
			}
			wp_cache_delete( "space_{$id}", self::CACHE_GROUP );
			wp_cache_delete( "space_slug_{$row->slug}", self::CACHE_GROUP );
			self::flush_space_lists();

			( new \BuddyNext\Moderation\ModerationLogService() )->log(
				$actor_id,
				'narrow_subspace',
				array(
					'object_type' => 'space',
					'object_id'   => $id,
					'space_id'    => $id,
					'note'        => sprintf(
						/* translators: 1: old space type, 2: new space type. */
						__( 'Changed from %1$s to %2$s to match its parent space.', 'buddynext' ),
						$types->label( (string) $row->type ),
						$types->label( $type )
					),
				)
			);

			/** This action is documented in includes/Spaces/SpaceService.php */
			do_action( 'buddynext_space_updated', $id, $actor_id, array( 'type' => $type ), (string) $row->type );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return 200 === count( $rows ) ? (int) end( $rows )->id : 0;
	}

	/**
	 * Archive a space. An archived space stays viewable to its members but
	 * accepts no new activity — posts, comments and joins are refused at their
	 * write entry points, which read is_archived() below. Owner or site admin
	 * only.
	 *
	 * @param int $space_id Space to archive.
	 * @param int $actor_id Acting user (owner or admin).
	 * @return true|WP_Error
	 */
	public function archive( int $space_id, int $actor_id ): bool|WP_Error {
		return $this->set_archived( $space_id, $actor_id, true );
	}

	/**
	 * Restore an archived space to active. Owner or site admin only.
	 *
	 * @param int $space_id Space to restore.
	 * @param int $actor_id Acting user (owner or admin).
	 * @return true|WP_Error
	 */
	public function unarchive( int $space_id, int $actor_id ): bool|WP_Error {
		return $this->set_archived( $space_id, $actor_id, false );
	}

	/**
	 * Toggle the archived flag with a permission check, cache bust and hook.
	 *
	 * @param int  $space_id Space ID.
	 * @param int  $actor_id Acting user.
	 * @param bool $archived Target state.
	 * @return true|WP_Error
	 */
	private function set_archived( int $space_id, int $actor_id, bool $archived ): bool|WP_Error {
		$space = $this->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		// own-space (owner only), like delete() and rename: archiving drops the space
		// from every listing — the "make it disappear" outcome this card is about — so
		// it is an owner decision, not a moderation one (card 10264293210).
		if ( ! buddynext_service( 'permissions' )->can( $actor_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to archive this space.', 'buddynext' ), array( 'status' => 403 ) );
		}
		// A space being deleted in the background is archived by that process; it must
		// not be brought back half emptied. Deleting it again finishes the job.
		if ( ! $archived && self::is_deleting( $space_id ) ) {
			return new WP_Error( 'space_deleting', __( 'This space is being deleted. Delete it again to finish.', 'buddynext' ), array( 'status' => 409 ) );
		}

		if ( ! $archived && $this->is_archived( (int) ( $space['parent_id'] ?? 0 ) ) ) {
			return new WP_Error( 'parent_archived', __( 'Its parent space is archived and has to be restored first.', 'buddynext' ), array( 'status' => 409 ) );
		}

		if ( ! empty( $space['is_archived'] ) === $archived ) {
			return true; // Already in the requested state.
		}

		// Depth guard on the un-archive path. count_subspaces() and validate_parent_move()'s
		// has_children check both count ARCHIVED-OUT, so a root whose children are all
		// archived reads as childless and can be moved under another root — leaving its
		// archived children two levels down. set_archived() then only flipped a flag, so
		// un-archiving such a child resurrected the exact three-level tree the depth cap
		// exists to prevent. Refuse it: if this space sits under a parent that is itself
		// a sub-space, restoring it would make a three-level active chain (card 10264295263).
		if ( ! $archived ) {
			$parent_id = (int) ( $space['parent_id'] ?? 0 );
			// Restoring a top-level space brings it back into the per-member cap.
			if ( $parent_id <= 0 ) {
				$cap_error = $this->member_cap_error( (int) ( $space['owner_id'] ?? 0 ), $actor_id );
				if ( null !== $cap_error ) {
					return $cap_error;
				}
			}
			if ( $parent_id > 0 && $this->parent_id_of( $parent_id ) > 0 ) {
				return new WP_Error(
					'max_depth_exceeded',
					__( 'Restoring this sub-space would nest spaces three levels deep. Move its parent to the top level first.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_spaces',
			array(
				'is_archived' => $archived ? 1 : 0,
				'archived_at' => $archived ? current_time( 'mysql', true ) : null,
			),
			array( 'id' => $space_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		self::flush_space_lists();
		if ( isset( $space['slug'] ) && '' !== $space['slug'] ) {
			wp_cache_delete( "space_slug_{$space['slug']}", self::CACHE_GROUP );
		}

		/**
		 * Fires after a space is archived or unarchived.
		 *
		 * @param int $space_id Space ID.
		 * @param int $actor_id User who changed the state.
		 */
		do_action( $archived ? 'buddynext_space_archived' : 'buddynext_space_unarchived', $space_id, $actor_id );

		return true;
	}

	/**
	 * Whether a space is archived, itself or through its parent: archiving a
	 * space makes its sub-spaces read-only too. Reads the wp_cache-backed space
	 * rows, so the read-only guards on the post/comment/join paths add no extra
	 * query when they are already loaded. `is_archived` on the row is the space's
	 * own switch, which only the Archive/Restore control reads.
	 *
	 * @param int $space_id Space ID (0 = not in a space → never archived).
	 * @return bool
	 */
	public function is_archived( int $space_id ): bool {
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return false;
		}
		$space = $this->get( $space_id );
		if ( null === $space || ! empty( $space['is_archived'] ) ) {
			return null !== $space;
		}
		$parent = (int) ( $space['parent_id'] ?? 0 ) > 0 ? $this->get( (int) $space['parent_id'] ) : null;
		return null !== $parent && ! empty( $parent['is_archived'] );
	}

	/**
	 * The same rule as is_archived(), for a query over bn_spaces: neither the space nor its parent is archived.
	 *
	 * @since 1.3.6
	 *
	 * @param string $alias Table alias in the query (code, never user input).
	 * @return string SQL predicate without values to bind.
	 */
	public static function not_archived_sql( string $alias = '' ): string {
		global $wpdb;
		$col = '' === $alias ? '' : $alias . '.';
		return "( {$col}is_archived = 0 AND ( {$col}parent_id IS NULL OR {$col}parent_id NOT IN ( SELECT id FROM {$wpdb->prefix}bn_spaces WHERE is_archived = 1 ) ) )";
	}

	/**
	 * What deleting a space does to the things around it, for every delete confirmation:
	 * which sub-spaces become top-level spaces, then what happens to its Discussions.
	 *
	 * @since 1.3.6
	 *
	 * @param int $space_id  Space about to be deleted.
	 * @param int $viewer_id Who is asked; a sub-space they cannot see is counted, not named.
	 * @return string Plain text, '' when there is nothing to say.
	 */
	public function delete_note( int $space_id, int $viewer_id ): string {
		$notes = array();
		$ids   = $this->subspace_ids( $space_id ); // Archived ones move up too.
		if ( $ids ) {
			$names = array();
			$look  = array_slice( $ids, 0, 50 );
			$this->prime( $look );
			foreach ( $look as $id ) {
				$sub = $this->get( $id );
				if ( count( $names ) < 5 && SpaceVisibility::can_view_space( $sub, $viewer_id ) ) {
					/* translators: %s: space name. */
					$names[] = empty( $sub['is_archived'] ) ? (string) $sub['name'] : sprintf( __( '%s (archived)', 'buddynext' ), $sub['name'] );
				}
			}
			$rest = count( $ids ) - count( $names );
			if ( $rest > 0 ) {
				/* translators: %s: number of sub-spaces. */
				$names[] = sprintf( _n( '%s sub-space', '%s sub-spaces', $rest, 'buddynext' ), number_format_i18n( $rest ) );
			}
			/* translators: %s: list of sub-space names. */
			$notes[] = sprintf( __( 'Its sub-spaces are kept and become top-level spaces: %s.', 'buddynext' ), wp_sprintf( '%l', $names ) );
		}
		$notes[] = \BuddyNext\Bridges\JetonomyBridge::space_delete_note( $space_id );

		/**
		 * Filters what the delete dialog says about a Space, one sentence each, so an add-on can name what it deletes too.
		 *
		 * @since 1.3.6
		 *
		 * @param string[] $notes    Sentences.
		 * @param int      $space_id Space being deleted.
		 */
		$notes = (array) apply_filters( 'buddynext_space_delete_notes', $notes, $space_id );

		return implode( ' ', array_filter( $notes ) );
	}

	/**
	 * IDs of a space's direct sub-spaces.
	 *
	 * @since 1.3.6
	 *
	 * @param int $space_id Parent space ID.
	 * @return int[]
	 */
	public function subspace_ids( int $space_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_spaces WHERE parent_id = %d", $space_id ) ) );
	}

	/**
	 * Move a space's ownership.
	 *
	 * @deprecated 1.0.8 Use assign_owner(), which is atomic and enforces its own
	 *             authorization. This wrapper had no capability check (so a
	 *             moderator on the moderator-gated settings screen could seize the
	 *             space), demoted the actor instead of the owner, and wrote
	 *             owner_id even when the role changes failed.
	 *
	 * @param int $space_id     Space id.
	 * @param int $new_owner_id Member who becomes the owner.
	 * @param int $actor_id     User performing the transfer.
	 * @return bool|WP_Error True on success, WP_Error otherwise.
	 */
	public function transfer_ownership( int $space_id, int $new_owner_id, int $actor_id ): bool|WP_Error {
		_deprecated_function( __METHOD__, '1.0.8', 'SpaceService::assign_owner()' );

		return $this->assign_owner( $space_id, $new_owner_id, $actor_id );
	}

	/**
	 * Move a space's ownership across BOTH tables, or change nothing.
	 *
	 * The single primitive for every ownership change: the settings-screen
	 * transfer, automatic succession when an owner is deleted, and the CLI
	 * repair sweep. Ownership is denormalised across two places that must agree —
	 * `bn_spaces.owner_id` and the `role = 'owner'` row in `bn_space_members` —
	 * and this method exists to make divergence between them impossible.
	 *
	 * Three writes, in a fixed order: (W1) the heir is upserted to an active
	 * owner, (W2) EVERY owner row that is not the heir's is demoted, (W3) the
	 * denormalised pointer moves last. WHAT IS ACTUALLY GUARANTEED, and how:
	 *
	 * 1. CONVERGENCE, NOT A MATCHING POINTER. The method returns success without
	 *    writing only when the space is already converged on the heir: the
	 *    pointer names them, they hold an ACTIVE OWNER row, and it is the ONLY
	 *    owner row. A matching `owner_id` on its own is never enough — it is
	 *    exactly what a space wrecked by the old transfer_ownership() looks
	 *    like, and the CLI repair sweep TRUSTS this return value. Divergence
	 *    falls through to the writes, which are idempotent (W1 upserts, W2 has
	 *    nothing to demote on a clean space, W3 rewrites the same pointer), so
	 *    the primitive repairs a broken space instead of certifying it.
	 * 2. SHORT-CIRCUIT (always). Each write's return value is checked before the
	 *    next one is issued. A failing W1 means W2 and W3 never run, so the
	 *    method can never demote the incumbent and move the pointer to a user it
	 *    failed to promote — the ownerless-space outcome.
	 * 3. ONE OWNER ROW, ALWAYS. W2 demotes every owner row other than the heir's,
	 *    not just the user the pointer named. That self-heals a space that
	 *    already carried a stray owner row, and it closes the concurrent-transfer
	 *    race in which A->B and A->C both read "previous owner = A", one of them
	 *    demotes A, the other matches nothing, and B and C both keep role='owner'.
	 * 4. TRANSACTION (production). The three writes run inside a single
	 *    `START TRANSACTION` / `COMMIT`, rolled back on any failure, so no
	 *    concurrent reader observes a half-applied transfer. Skipped when the
	 *    WordPress test suite is running (`WP_TESTS_DOMAIN`), because
	 *    WP_UnitTestCase already wraps every test in its own transaction and
	 *    MySQL implicitly COMMITs it on a nested `START TRANSACTION` — which
	 *    would leak committed rows into the test database. Overridable via the
	 *    `buddynext_space_use_db_transaction` filter. If `START TRANSACTION`
	 *    itself fails, the method degrades to (5) rather than trusting a
	 *    transaction that never opened — believing in it would disarm BOTH nets.
	 * 5. COMPENSATION (whenever the transaction is skipped or failed to open).
	 *    Because no transaction means no rollback, a failing W2 explicitly undoes
	 *    W1, and a failing W3 undoes W2 and W1 — restoring the heir's exact prior
	 *    row (or deleting it, if they had none) and re-promoting the incumbent.
	 *    A stray owner row W2 swept up is NOT restored; see abort_owner_transfer().
	 *
	 * NOT guaranteed: on the non-transactional path the compensating undo is
	 * itself a DB write, so a database that has stopped accepting writes
	 * entirely can still leave a partially applied transfer. Nor can a
	 * transaction that MySQL only PRETENDS to run be detected here: on a
	 * non-transactional storage engine (our tables carry no explicit ENGINE
	 * clause) `START TRANSACTION` succeeds and `COMMIT` / `ROLLBACK` are silent
	 * no-ops, so the rollback net is inert while the compensation net is off.
	 * `wp buddynext spaces repair-owners` remains the backstop for both — and
	 * repair works precisely because (1) makes this method fix a divergent space
	 * rather than declare it healthy. Every failure path, compensated or not,
	 * busts the same caches the success path does, so a stale role cache never
	 * outlives the rows it described.
	 *
	 * Authorization lives HERE, not in the caller — the older
	 * transfer_ownership() delegated it to callers and a moderator-gated
	 * template was able to rewrite owner_id. A banned user is rejected outright:
	 * only `status = 'active'` members are ever eligible for anything.
	 *
	 * The native return type stays `bool|WP_Error` rather than `true|WP_Error`
	 * because the standalone `true` type is PHP 8.2+ and this plugin supports
	 * 8.1 (see "Requires PHP" and the CI matrix). Callers should treat the
	 * success value as `true` — the @return annotation below is what static
	 * analysis reads.
	 *
	 * @param int      $space_id     Space whose ownership moves.
	 * @param int      $new_owner_id User who becomes the owner. Joined as an
	 *                               active member (with role promoted to
	 *                               'owner') if not one already. Must not be
	 *                               banned from the space.
	 * @param int|null $actor_id     User performing the change; requires
	 *                               `buddynext-manage-space` on this space.
	 *                               Pass null for SYSTEM context (succession /
	 *                               CLI), which performs no capability check.
	 * @return true|WP_Error True on success — the space is converged on the new
	 *                       owner in BOTH tables, whether that took writes or the
	 *                       space was already converged. WP_Error on a
	 *                       missing space (`space_not_found`), unknown user
	 *                       (`invalid_owner`), unauthorised actor (`forbidden`),
	 *                       banned heir (`heir_banned`), suspended heir
	 *                       (`heir_suspended`), or a failed write
	 *                       (`assign_owner_failed`).
	 */
	public function assign_owner( int $space_id, int $new_owner_id, ?int $actor_id = null ): bool|WP_Error {
		global $wpdb;

		$space = $this->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		if ( $new_owner_id <= 0 || ! get_userdata( $new_owner_id ) ) {
			return new WP_Error( 'invalid_owner', __( 'That member does not exist.', 'buddynext' ), array( 'status' => 422 ) );
		}

		// User context: owner-only (or manage_options, via PermissionService's
		// admin bypass). System context (actor null) intentionally skips this —
		// used by succession and the CLI repair sweep.
		// buddynext-own-space, not manage-space: the message below always said "only
		// the space owner", and manage-space now includes moderators.
		if ( null !== $actor_id && ! buddynext_service( 'permissions' )->can( $actor_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'Only the space owner can transfer ownership.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// A person handing over a live top-level space: it counts toward the receiver's Max spaces
		// per member. Succession and the repair sweep (actor null) are exempt, so an orphaned space
		// always finds an heir.
		if ( null !== $actor_id && (int) ( $space['parent_id'] ?? 0 ) <= 0 && empty( $space['is_archived'] )
			&& (int) ( $space['owner_id'] ?? 0 ) !== $new_owner_id ) {
			$cap_error = $this->member_cap_error( $new_owner_id, $actor_id );
			if ( null !== $cap_error ) {
				return new WP_Error(
					'max_spaces_per_member',
					__( 'This member already runs as many spaces as they may. They need to archive or hand over one first.', 'buddynext' ),
					$cap_error->get_error_data()
				);
			}
		}

		// A banned user is never eligible. Without this the W1 upsert's
		// `status = 'active'` clause would silently resurrect a soft-banned
		// member as the owner; and a hard ban (a bn_space_bans row) would make
		// PermissionService::is_space_banned() hard-deny every space capability
		// to the person who now nominally owns the space — a fresh divergence.
		// is_space_banned() covers BOTH surfaces (bn_space_bans + the
		// status = 'banned' membership row), so it is the single check here.
		if ( buddynext_service( 'permissions' )->is_space_banned( $new_owner_id, $space_id ) ) {
			return new WP_Error( 'heir_banned', __( 'A banned member cannot be made the owner of this space.', 'buddynext' ), array( 'status' => 409 ) );
		}

		// A suspended owner is refused every space control, and the old owner has already lost theirs.
		if ( buddynext_service( 'moderation' )->is_suspended( $new_owner_id ) ) {
			return new WP_Error( 'heir_suspended', __( 'A suspended member cannot be made the owner of this space.', 'buddynext' ), array( 'status' => 409 ) );
		}

		$previous_owner_id = (int) ( $space['owner_id'] ?? 0 );
		$spaces_table      = $wpdb->prefix . 'bn_spaces';

		// The heir's row BEFORE W1: it decides the no-op test below, the
		// member_count delta, and it is the undo state if a later write fails on
		// the non-transactional path.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$heir_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT role, status FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d AND user_id = %d",
				$space_id,
				$new_owner_id
			),
			ARRAY_A
		);

		$heir_was_active = is_array( $heir_row ) && 'active' === $heir_row['status'];

		// Every user holding an owner row BEFORE the writes. Its size decides the
		// no-op test below; the users in it other than the heir are the ones W2
		// demotes, so their role caches must be flushed too.
		$owner_row_user_ids = $this->owner_row_user_ids( $space_id );
		$owner_row_count    = count( $owner_row_user_ids );

		// NO-OP — but only for a space that is genuinely CONVERGED on the heir.
		// A matching owner_id alone proves nothing: the pointer can name a user
		// who holds no owner row (the divergence the old transfer_ownership()
		// produced), or a stray second owner row can survive alongside theirs.
		// Certifying either of those as healthy would make the CLI repair sweep
		// a no-op against exactly the spaces it exists to fix. So the fast path
		// demands all three: the pointer names the heir, the heir holds an
		// active owner row, and it is the ONLY owner row. Anything else falls
		// through to the write path, which is idempotent (W1 upserts, W2 is a
		// no-op when there is nothing to demote, W3 rewrites the same pointer).
		if ( $previous_owner_id === $new_owner_id
			&& is_array( $heir_row )
			&& 'owner' === $heir_row['role']
			&& 'active' === $heir_row['status']
			&& 1 === $owner_row_count ) {
			return true;
		}

		/**
		 * Filters whether an ownership write runs inside an explicit SQL transaction.
		 *
		 * Defaults to true everywhere EXCEPT the WordPress test suite, which
		 * already wraps each test in its own transaction that a nested
		 * `START TRANSACTION` would implicitly COMMIT — leaking the test's rows
		 * into the database. When this returns false the method falls back to
		 * short-circuiting plus compensating undo (see the method docblock).
		 *
		 * @param bool   $use_transaction Whether to open a transaction.
		 * @param string $operation       The ownership operation being performed.
		 */
		$use_txn = (bool) apply_filters( 'buddynext_space_use_db_transaction', ! defined( 'WP_TESTS_DOMAIN' ), 'assign_owner' );

		// If the transaction cannot be opened, DO NOT keep believing in it: a
		// $use_txn of true also disables the compensating-undo path, so trusting
		// a transaction that never started would leave the writes with neither
		// safety net. MySQL also accepts START TRANSACTION / COMMIT / ROLLBACK
		// as silent no-ops on a non-transactional storage engine, which our
		// tables can land on — Installer::schema() specifies no ENGINE clause —
		// but that failure is invisible here; the explicit false below is the
		// case we CAN see, and degrading on it costs nothing.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $use_txn && false === $wpdb->query( 'START TRANSACTION' ) ) {
			$use_txn = false;
		}

		// W1. The heir becomes an active owner (UPSERT — covers member, moderator, or non-member).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$promoted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}bn_space_members ( space_id, user_id, role, status, joined_at )
				 VALUES ( %d, %d, 'owner', 'active', %s )
				 ON DUPLICATE KEY UPDATE role = 'owner', status = 'active'",
				$space_id,
				$new_owner_id,
				current_time( 'mysql', true )
			)
		);

		// Nothing else has been written yet, so there is nothing to undo — but
		// bail NOW, before W2 demotes the incumbent and W3 points the space at a
		// user who was never promoted.
		if ( false === $promoted ) {
			return $this->abort_owner_transfer( $space, $new_owner_id, $previous_owner_id, $use_txn, false, $heir_row, false, $owner_row_user_ids );
		}

		// W2. EVERY other owner row is demoted — not just the one the pointer
		// named. Demoting only the believed incumbent leaves two owners whenever
		// the space was already divergent (a stray owner row), and loses a race:
		// two concurrent transfers A->B and A->C both read prev = A, T1 demotes
		// A, T2 matches zero rows, and B and C both end up holding role='owner'.
		// A `user_id <> heir` sweep is self-healing in both cases. Zero rows
		// affected is not a failure — a solo owner's row may already be gone
		// (deleted user), and the sweep is a no-op on an already-clean space.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$demoted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_space_members SET role = 'member' WHERE space_id = %d AND role = 'owner' AND user_id <> %d",
				$space_id,
				$new_owner_id
			)
		);

		if ( false === $demoted ) {
			return $this->abort_owner_transfer( $space, $new_owner_id, $previous_owner_id, $use_txn, true, $heir_row, false, $owner_row_user_ids );
		}

		// $demoted IS the affected-row count wpdb::query() returned; reading
		// $wpdb->rows_affected instead would break the moment another query slips
		// in between.
		$demoted_rows = (int) $demoted;

		// W3. The denormalised pointer moves LAST.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pointer = $wpdb->update(
			$spaces_table,
			array( 'owner_id' => $new_owner_id ),
			array( 'id' => $space_id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( false === $pointer ) {
			return $this->abort_owner_transfer( $space, $new_owner_id, $previous_owner_id, $use_txn, true, $heir_row, $demoted_rows > 0, $owner_row_user_ids );
		}

		if ( $use_txn ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'COMMIT' );
		}

		if ( ! $heir_was_active ) {
			( new SpaceMemberService() )->adjust_member_count( $space_id, 1 );
		}

		// W2 may have demoted owner rows beyond the incumbent, so every user who
		// held one is flushed, not just the two the pointer knows about.
		$this->flush_ownership_caches( $space, array_merge( array( $new_owner_id, $previous_owner_id ), $owner_row_user_ids ) );

		/**
		 * Fires after a space's ownership moves, however it moved.
		 *
		 * @param int      $space_id          Space whose ownership moved.
		 * @param int      $new_owner_id      The new owner.
		 * @param int|null $actor_id          Actor, or null for a system reassignment.
		 * @param int      $previous_owner_id The outgoing owner (0 if none).
		 */
		do_action( 'buddynext_space_ownership_transferred', $space_id, $new_owner_id, $actor_id, $previous_owner_id );

		return true;
	}

	/**
	 * Unwind a failed ownership transfer and report it.
	 *
	 * On the transactional path a single ROLLBACK discards whatever W1..W3
	 * managed to write. When the transaction was skipped (the test suite, or a
	 * site that filtered it off) there is nothing to roll back, so each write
	 * that DID land is undone by hand, in reverse order: the incumbent is
	 * re-promoted, then the heir's row is restored to exactly what it was — or
	 * deleted outright, if they had no row before W1 inserted one.
	 *
	 * The hand-undo restores the INCUMBENT only. W2 sweeps away every owner row
	 * that is not the heir's, so it can also have demoted a stray owner row —
	 * one the space should never have had. Those are not resurrected: putting
	 * known divergence back is not an undo worth having, and the caller sees a
	 * WP_Error either way.
	 *
	 * Either way the caches are busted before returning, so a partial write can
	 * never outlive itself in a stale role cache.
	 *
	 * @param array      $space              The space row as read before the writes.
	 * @param int        $new_owner_id       The heir W1 tried to promote.
	 * @param int        $previous_owner_id  The incumbent W2 tried to demote (0 if none).
	 * @param bool       $used_transaction   Whether the writes ran inside a transaction.
	 * @param bool       $undo_promotion     Whether W1 actually landed. False when W1 is
	 *                                       itself the write that failed — nothing was
	 *                                       written, so the heir's row must be left alone.
	 * @param array|null $heir_row           The heir's `role`/`status` as read BEFORE W1,
	 *                                       or null when they had no membership row at all
	 *                                       (so undoing W1 means deleting the row it
	 *                                       inserted). Only consulted when $undo_promotion.
	 * @param bool       $undo_demotion      Whether W2 actually demoted a row.
	 * @param array      $owner_row_user_ids Users who held an owner row BEFORE the writes;
	 *                                       flushed alongside the heir and the incumbent so
	 *                                       a swept-away stray leaves no stale role cache.
	 * @return WP_Error Always — this is the failure path.
	 */
	private function abort_owner_transfer( array $space, int $new_owner_id, int $previous_owner_id, bool $used_transaction, bool $undo_promotion, ?array $heir_row, bool $undo_demotion, array $owner_row_user_ids = array() ): WP_Error {
		global $wpdb;

		$space_id      = (int) $space['id'];
		$members_table = $wpdb->prefix . 'bn_space_members';

		if ( $used_transaction ) {
			// One ROLLBACK discards whatever W1..W3 managed to write.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'ROLLBACK' );
		} else {
			// No transaction to roll back: undo by hand, in reverse write order.
			if ( $undo_demotion && $previous_owner_id > 0 && $previous_owner_id !== $new_owner_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->prefix}bn_space_members SET role = 'owner' WHERE space_id = %d AND user_id = %d",
						$space_id,
						$previous_owner_id
					)
				);
			}

			if ( $undo_promotion ) {
				if ( is_array( $heir_row ) ) {
					// The heir already had a row: put its role and status back exactly.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$members_table,
						array(
							'role'   => (string) $heir_row['role'],
							'status' => (string) $heir_row['status'],
						),
						array(
							'space_id' => $space_id,
							'user_id'  => $new_owner_id,
						),
						array( '%s', '%s' ),
						array( '%d', '%d' )
					);
				} else {
					// The heir had no row at all — W1's INSERT is undone by deleting it.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->delete(
						$members_table,
						array(
							'space_id' => $space_id,
							'user_id'  => $new_owner_id,
						),
						array( '%d', '%d' )
					);
				}
			}
		}

		$this->flush_ownership_caches( $space, array_merge( array( $new_owner_id, $previous_owner_id ), $owner_row_user_ids ) );

		return new WP_Error( 'assign_owner_failed', __( 'Could not transfer ownership.', 'buddynext' ), array( 'status' => 500 ) );
	}

	/**
	 * Bust every cache an ownership write invalidates.
	 *
	 * Ownership writes hit bn_space_members directly rather than going through
	 * SpaceMemberService's mutators, so that service's per-user role/status
	 * caches must be flushed by hand — otherwise a later get_role() for either
	 * user returns a stale value. Called on the success path AND on every
	 * failure path, since a failed-and-compensated write still touched rows.
	 *
	 * @param array $space    The space row (needs `id`, and `slug` if cached).
	 * @param array $user_ids Users whose membership caches to flush; zeroes are ignored.
	 * @return void
	 */
	private function flush_ownership_caches( array $space, array $user_ids ): void {
		$space_id = (int) $space['id'];

		( new SpaceMemberService() )->flush_user_caches( $space_id, array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) ) );

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		self::flush_space_lists();
		if ( ! empty( $space['slug'] ) ) {
			wp_cache_delete( 'space_slug_' . $space['slug'], self::CACHE_GROUP );
		}
	}

	/**
	 * List every user currently holding a `role = 'owner'` row in a space.
	 *
	 * The assign_owner() path reads this BEFORE it writes, for two reasons: a healthy
	 * space has exactly one such row (so anything else means the space is
	 * divergent and the no-op fast path must not be taken), and every user in
	 * the list other than the heir is one W2 demotes — so their role caches have
	 * to be flushed. Deliberately unfiltered by status: a `banned` owner row is
	 * divergence too, and it must be counted and swept like any other.
	 *
	 * Read uncached, straight from the table: it is the divergence check itself,
	 * and a cached answer is exactly the thing it cannot trust.
	 *
	 * @param int $space_id Space to inspect.
	 * @return int[] User ids holding an owner row, ascending. Empty when the
	 *               space has no owner row at all.
	 */
	private function owner_row_user_ids( int $space_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d AND role = 'owner' ORDER BY user_id ASC",
				$space_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Delete a space.
	 *
	 * Only the owner (or manage_options) may delete. Also removes all
	 * member rows for this space.
	 *
	 * @param int $space_id Space to delete.
	 * @param int $user_id  User requesting the deletion.
	 * @return true|WP_Error
	 */
	public function delete( int $space_id, int $user_id ): bool|WP_Error {
		$space = $this->get( $space_id );

		if ( null === $space ) {
			return new WP_Error( 'not_found', __( 'Space not found.', 'buddynext' ) );
		}

		// OWNER-only, not manage-level. Moderators hold manage-space (owner decision
		// 2026-07-30) but must never delete the space - a deleted space is gone, and a
		// moderator cannot undo it. This checked buddynext-manage-space, so widening
		// that capability to moderators would have granted deletion by side effect.
		if ( ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to delete this space.', 'buddynext' ) );
		}

		global $wpdb;

		// Deleting a parent makes its sub-spaces top-level spaces. Refuse when the deleter's own
		// sub-spaces would put them past Max spaces per member, so they move or delete those first.
		// Sub-spaces other members own are left out: one member's limit never blocks another's delete.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$own_rehomed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE parent_id = %d AND is_archived = 0 AND owner_id = %d", $space_id, $user_id ) );
		if ( $own_rehomed > 0 ) {
			$leaving = ( (int) ( $space['owner_id'] ?? 0 ) === $user_id && empty( $space['is_archived'] ) ) ? 1 : 0;
			if ( null !== $this->member_cap_error( $user_id, $user_id, $own_rehomed, $leaving ) ) {
				return new WP_Error(
					'max_spaces_per_member',
					__( 'Deleting this space would turn your sub-spaces into top-level spaces, more than you may run. Move or delete them first.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}
		}

		// Re-home any direct sub-spaces to the top level before this space is torn
		// down. Spaces are shared community data (their own members, posts and
		// sub-tree) that must survive a parent's deletion — leaving them pointing
		// at a now-deleted parent_id would orphan them out of the directory and
		// every get_subspaces() query. Detaching to root (parent_id = NULL) keeps
		// each child and its own sub-tree intact as an independent top-level space,
		// mirroring how update() detaches a space.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$child_spaces = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, slug, owner_id, is_archived FROM {$wpdb->prefix}bn_spaces WHERE parent_id = %d ORDER BY id", $space_id ) );
		if ( $child_spaces ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_spaces',
				array( 'parent_id' => null ),
				array( 'parent_id' => $space_id ),
				array( '%d' ),
				array( '%d' )
			);
			$rehomed = array();
			foreach ( $child_spaces as $child ) {
				$child_id = (int) $child->id;
				$changes  = array( 'parent_id' => null );
				// Another member's sub-space that now puts them past Max spaces per member arrives
				// archived: kept whole, not counted, and restorable once they are under the limit
				// (restoring checks it). The deleter's own were refused above.
				if ( empty( $child->is_archived ) && (int) $child->owner_id !== $user_id
					&& null !== $this->member_cap_error( (int) $child->owner_id, $user_id, 1, 1 ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$wpdb->prefix . 'bn_spaces',
						array(
							'is_archived' => 1,
							'archived_at' => current_time( 'mysql', true ),
						),
						array( 'id' => $child_id ),
						array( '%d', '%s' ),
						array( '%d' )
					);
					$changes['is_archived'] = 1;
					/** This action is documented in includes/Spaces/SpaceService.php */
					do_action( 'buddynext_space_archived', $child_id, $user_id );
				}
				wp_cache_delete( "space_{$child_id}", self::CACHE_GROUP );
				if ( ! empty( $child->slug ) ) {
					wp_cache_delete( 'space_slug_' . $child->slug, self::CACHE_GROUP );
				}

				/** This action is documented in includes/Spaces/SpaceService.php */
				do_action( 'buddynext_space_updated', $child_id, $user_id, $changes );

				$rehomed[] = array(
					'id'       => $child_id,
					'owner_id' => (int) $child->owner_id,
					'archived' => isset( $changes['is_archived'] ),
				);
			}

			/**
			 * Fires once when a deleted space's sub-spaces have become top-level spaces.
			 *
			 * @since 1.3.3
			 *
			 * @param int                                               $space_id The space being deleted.
			 * @param int                                               $user_id  Member deleting it.
			 * @param array<int,array{id:int,owner_id:int,archived:bool}> $rehomed  Each sub-space, its owner, and
			 *                                                                     whether it arrived archived because
			 *                                                                     its owner is at Max spaces per member.
			 */
			do_action( 'buddynext_space_subspaces_rehomed', $space_id, $user_id, $rehomed );
		}

		// A big Space cannot be torn down in one request: its posts alone would loop
		// past a host's time limit and leave it half deleted. Past one chunk of posts
		// the Space is hidden at once and a chain of Action Scheduler jobs removes the
		// rest, a chunk at a time. A Space that fits in one chunk is deleted right here
		// exactly as before, so a small community never waits on a queue.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE space_id = %d", $space_id ) );
		if ( $post_total > self::delete_chunk() && function_exists( 'as_enqueue_async_action' ) ) {
			$this->hide_for_deletion( $space_id, $space, $user_id );
			$this->queue_delete_chunk( $space_id, $user_id );

			return true;
		}

		return $this->purge_space( $space_id, $user_id, $space );
	}

	/**
	 * How many posts a Space holds, for the delete confirmation. One indexed COUNT.
	 *
	 * @since 1.3.1
	 *
	 * @param int $space_id Space ID.
	 * @return int
	 */
	public function post_count( int $space_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE space_id = %d", $space_id ) );
	}

	/**
	 * Posts removed per Action Scheduler job when a big Space is deleted.
	 *
	 * @since 1.3.1
	 *
	 * @return int At least 1.
	 */
	public static function delete_chunk(): int {
		/**
		 * Filters how many posts one Space-deletion job removes.
		 *
		 * @since 1.3.1
		 *
		 * @param int $size Posts per job. Default 100.
		 */
		return max( 1, (int) apply_filters( 'buddynext_space_delete_chunk_size', self::DELETE_CHUNK ) );
	}

	/**
	 * Whether a Space is on its way out: hidden at once, removed in the background.
	 *
	 * @since 1.3.1
	 *
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public static function is_deleting( int $space_id ): bool {
		return $space_id > 0 && '' !== (string) get_metadata( 'bn_space', $space_id, self::DELETING_META, true );
	}

	/**
	 * Take a Space out of every listing and page the moment its deletion is accepted.
	 *
	 * Archived stops new writes and drops it from the directory, search and
	 * suggestions; the deleting marker makes SpaceVisibility refuse every view.
	 *
	 * @param int                  $space_id Space ID.
	 * @param array<string, mixed> $space    Hydrated space.
	 * @param int                  $user_id  Member who asked for the deletion.
	 * @return void
	 */
	private function hide_for_deletion( int $space_id, array $space, int $user_id ): void {
		global $wpdb;

		update_metadata( 'bn_space', $space_id, self::DELETING_META, $user_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_spaces',
			array(
				'is_archived' => 1,
				'archived_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $space_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		self::flush_space_lists();
		if ( ! empty( $space['slug'] ) ) {
			wp_cache_delete( "space_slug_{$space['slug']}", self::CACHE_GROUP );
		}
		\BuddyNext\Core\PageRouter::forget_space_url( $space_id );

		/**
		 * Fires when a big Space is hidden and queued for background deletion.
		 *
		 * The deleted action still fires, once, when the last job finishes.
		 *
		 * @since 1.3.1
		 *
		 * @param int $space_id Space ID.
		 * @param int $user_id  Member who asked for the deletion.
		 */
		do_action( 'buddynext_space_delete_queued', $space_id, $user_id );
	}

	/**
	 * Queue the next deletion job for a Space, once.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  Member who asked for the deletion.
	 * @return void
	 */
	private function queue_delete_chunk( int $space_id, int $user_id ): void {
		// Pending only: the running job queuing its successor does not count.
		\BuddyNext\Core\CronScheduler::enqueue_once( self::DELETE_HOOK, array( $space_id, $user_id ) );
	}

	/**
	 * Action Scheduler entry point: remove one chunk of a hidden Space, then finish it.
	 *
	 * The next job is queued BEFORE this chunk's work, so a job that dies halfway
	 * (a killed PHP process, a lock timeout) never ends the chain: the next one
	 * picks up whatever posts are left. Every chunk reads what is still there, so
	 * a repeat or an overlap removes nothing twice. A Space that is gone, or was
	 * never marked for deletion, is left alone.
	 *
	 * @since 1.3.1
	 *
	 * @param mixed $space_id Space ID.
	 * @param mixed $user_id  Member who asked for the deletion.
	 * @return void
	 */
	public function run_delete_chunk( $space_id = 0, $user_id = 0 ): void {
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;
		$space    = $space_id > 0 ? $this->get( $space_id ) : null;
		if ( null === $space || ! self::is_deleting( $space_id ) ) {
			return;
		}

		$this->queue_delete_chunk( $space_id, $user_id );

		global $wpdb;
		$count  = fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE space_id = %d", $space_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$before = $count();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, type, link_url, link_meta FROM {$wpdb->prefix}bn_posts WHERE space_id = %d ORDER BY id ASC LIMIT %d", $space_id, self::delete_chunk() ), ARRAY_A );
		$cards = array_map(
			static function ( array $row ): array {
				$meta = json_decode( (string) ( $row['link_meta'] ?? '' ), true );
				return array(
					'id'        => (int) $row['id'],
					'type'      => (string) $row['type'],
					'link_url'  => (string) ( $row['link_url'] ?? '' ),
					'link_meta' => is_array( $meta ) ? $meta : array(),
				);
			},
			$rows
		);

		/**
		 * Fires before one background chunk of a deleted Space's posts is removed.
		 *
		 * A card whose item outlives the Space (a listing, an event) is moved out here,
		 * in the same background-sized piece that would delete it, so a Space of any
		 * size keeps every such card. Posts still in the Space afterwards are deleted.
		 * A chunk that dies halfway runs again and finds only what is left.
		 *
		 * @since 1.3.1
		 *
		 * @param int                                                                    $space_id Space being deleted.
		 * @param array<int,array{id:int,type:string,link_url:string,link_meta:array}> $cards    This chunk's posts.
		 * @param int                                                                    $user_id  Member who asked for the deletion.
		 */
		do_action( 'buddynext_space_delete_chunk_cards', $space_id, $cards, $user_id );

		$post_ids = array_column( $cards, 'id' );
		if ( array() !== $post_ids && has_action( 'buddynext_space_delete_chunk_cards' ) ) {
			// Only what a listener left in the Space. The chunk is the Space's lowest ids, so the range is exact.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$post_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE space_id = %d AND id BETWEEN %d AND %d", $space_id, $post_ids[0], end( $post_ids ) ) ) );
		}

		$post_service = buddynext_service( 'post_service' );
		foreach ( $post_ids as $post_id ) {
			$post_service->delete( $post_id, $user_id );
		}

		// Finish when no post is left, or when this chunk removed none (a post that
		// refuses deletion): finish the Space anyway rather than queue for ever.
		$left = $count();
		if ( 0 === $left || $left >= $before ) {
			$this->purge_space( $space_id, $user_id, $space );
		}
	}

	/**
	 * Remove a Space's posts, members, bans, reports, notifications, meta and images,
	 * then the Space itself, and fire the deletion hooks.
	 *
	 * The teardown delete() always did, kept in one place so the one-request path and
	 * the last background job run the same code.
	 *
	 * @param int                  $space_id Space ID.
	 * @param int                  $user_id  Member who asked for the deletion.
	 * @param array<string, mixed> $space    Hydrated space.
	 * @return true
	 */
	private function purge_space( int $space_id, int $user_id, array $space ): bool {
		global $wpdb;

		/**
		 * Fires just before a space is torn down, while its links and settings still exist.
		 *
		 * The deleted and purge actions fire after the space's meta is gone, so an
		 * integration that needs what the space was linked to (the Jetonomy forum, a
		 * course) reads it here. A big space also fires this, and again at the end of
		 * its background deletion, so a listener must be safe to run twice.
		 *
		 * @since 1.3.1
		 *
		 * @param int $space_id Space about to be removed.
		 * @param int $user_id  Member who asked for the deletion.
		 */
		do_action( 'buddynext_space_deleting', $space_id, $user_id );

		// Capture every user whose membership / ban cache must be flushed once the
		// space and its rows are gone — the bulk deletes below fire no per-user
		// hooks, so cached role / status / ban entries would otherwise survive the
		// space (the BUG-1 invalidation gap on bn_space_bans + bn_space_members).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$affected_user_ids = array_values(
			array_unique(
				array_map(
					'intval',
					array_merge(
						(array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d", $space_id ) ),
						(array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d", $space_id ) )
					)
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Delete the space's posts first — while membership still exists, so the
		// deleter's space-moderation authority resolves in PostService::delete().
		// Routing each post through PostService::delete() cascades its child rows
		// (reactions, comments, bookmarks, shares, hashtags, poll data, feed
		// items, reports) instead of orphaning them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$post_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE space_id = %d", $space_id ) );

		if ( $post_ids ) {
			$post_service = buddynext_service( 'post_service' );
			foreach ( $post_ids as $post_id ) {
				$post_service->delete( (int) $post_id, $user_id );
			}
		}

		// Remove the moderation rows that reference this space directly so they
		// are not left pointing at a space that no longer exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'bn_space_bans', array( 'space_id' => $space_id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'bn_reports', array( 'space_id' => $space_id ), array( '%d' ) );
		// Space-scoped notifications (join/join-request/ownership rows keyed
		// object_type='space', object_id=space_id in NotificationListener) must go
		// with the space, or members keep bell entries that open a 404. Route through
		// the canonical NotificationService::delete_for_object(), which gathers the
		// recipients FROM THE NOTIFICATION TABLE and busts their count caches. The
		// old inline raw delete busted only $affected_user_ids (current members +
		// bans), so a member who had LEFT the space still held a space notification,
		// got the row deleted, but no cache bust — a stale badge for the 30s TTL
		// (card 10264293036). A leaver is a recipient in the table but not in
		// $affected_user_ids, so only delete_for_object() covers them.
		$bn_notifications = function_exists( 'buddynext_service' ) ? buddynext_service( 'notifications' ) : null;
		if ( $bn_notifications instanceof \BuddyNext\Notifications\NotificationService ) {
			$bn_notifications->delete_for_object( 'space', $space_id );
		} else {
			// Service unavailable (e.g. a minimal bootstrap): still remove the rows so
			// they cannot open a 404, even without the cache bust.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete(
				$wpdb->prefix . 'bn_notifications',
				array(
					'object_type' => 'space',
					'object_id'   => $space_id,
				),
				array( '%s', '%d' )
			);
		}
		// bn_mod_log is append-only (ModerationLogService) - the permanent audit
		// trail must outlive the space it references, so its rows are NOT deleted
		// here. The log reader never joins to the space row.

		// Remove all members.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array( 'space_id' => $space_id ),
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_spaces',
			array( 'id' => $space_id ),
			array( '%d' )
		);

		// Remove this space's metadata. The built-in settings and any
		// developer-registered space fields all live in bn_space_meta now, so a
		// single delete clears them — no orphaned rows after the space is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->bn_spacemeta, array( 'bn_space_id' => $space_id ), array( '%d' ) );
		wp_cache_delete( $space_id, 'bn_space_meta' );

		// Back-compat: an integration that still keeps its own per-space option can
		// register its suffix here so a deleted space leaves nothing behind. Core
		// no longer stores any option this way (default is empty).
		$bn_space_option_suffixes = (array) apply_filters( 'buddynext_space_option_suffixes', array() );
		foreach ( $bn_space_option_suffixes as $bn_suffix ) {
			delete_option( 'bn_space_' . $space_id . '_' . sanitize_key( (string) $bn_suffix ) );
		}

		wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
		self::flush_space_lists();
		if ( isset( $space['slug'] ) && '' !== $space['slug'] ) {
			wp_cache_delete( "space_slug_{$space['slug']}", self::CACHE_GROUP );
		}

		// Flush the membership / ban cache for everyone who was in (or banned from)
		// the now-deleted space, so no stale role / status / ban entry survives it.
		if ( $affected_user_ids ) {
			( new SpaceMemberService() )->flush_user_caches( $space_id, $affected_user_ids );
		}

		/**
		 * Fires after a space is deleted.
		 *
		 * @param int $space_id Deleted space ID.
		 * @param int $user_id  User who deleted it.
		 */
		\BuddyNext\Core\PageRouter::forget_space_url( $space_id );
		do_action( 'buddynext_space_deleted', $space_id, $user_id );

		/**
		 * Fires so add-ons can purge their own per-space data on deletion — the
		 * space-side parity of buddynext_purge_user_data (the member-purge cleanup
		 * hook). Kept separate from buddynext_space_deleted so cleanup listeners
		 * have a dedicated, clearly-named hook.
		 *
		 * @param int $space_id Deleted space ID.
		 * @param int $user_id  User who deleted it.
		 */
		do_action( 'buddynext_purge_space_data', $space_id, $user_id );

		// The space's avatar and cover are files, not rows.
		$images = new \BuddyNext\Media\ImageStorageService();
		$images->delete( 'avatar', 'space', $space_id );
		$images->delete( 'cover', 'space', $space_id );

		return true;
	}

	/**
	 * The canonical directory sort map: alias => [ column, direction ].
	 *
	 * ONE source of truth for the sort aliases, read by both the SSR directory
	 * grid (templates/spaces/directory.php) and the REST list filter
	 * (SpaceController::list_spaces), so the two can never disagree on what a sort
	 * means again. 'active' resolves to last_active_at; build_list_scope() gives it
	 * the NULLs-last, created_at-tie-broken ORDER BY that the dir_active index
	 * serves. Popular is the default.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function sort_map(): array {
		return array(
			'popular'      => array( 'member_count', 'DESC' ),
			'active'       => array( 'last_active_at', 'DESC' ),
			'newest'       => array( 'created_at', 'DESC' ),
			'alphabetical' => array( 'name', 'ASC' ),
		);
	}

	/**
	 * The spaces directory request: the query args (?bn_search, ?bn_cat, ?bn_type,
	 * ?bn_sort, ?bn_subspaces) plus the scope and membership the /spaces/mine/ rewrites set
	 * as query vars, with a query var winning over the same key in the query string.
	 *
	 * @return array<string, mixed>
	 */
	public static function directory_request_input(): array {
		$input = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only directory filters.
		foreach ( array( 'bn_scope', 'bn_membership' ) as $var ) {
			$value = (string) get_query_var( $var, '' );
			if ( '' !== $value ) {
				$input[ $var ] = $value;
			}
		}
		return is_array( $input ) ? $input : array();
	}

	/**
	 * Turn a spaces directory request into what the server-rendered page lists.
	 *
	 * Shared by the directory template and PageRouter, which must decide BEFORE any
	 * output whether /spaces/page/N/ is past the end (a real 404). One parser, so the
	 * router can never 404 a page the template would render, or the reverse.
	 *
	 * Modes: 'sections' (My spaces split into Managed and Joined, capped, one page
	 * only), 'search' (a term is set), 'list' (the paginated grid).
	 *
	 * @param int                  $viewer_id Viewing user (0 = logged out).
	 * @param bool                 $is_admin  Whether the viewer is a site admin.
	 * @param array<string, mixed> $input     directory_request_input().
	 * @param int                  $page      1-based page number.
	 * @return array{page:int, per_page:int, search:string, cat_slug:string, visibility:string, orderby:string, include_subspaces:bool, scope:string, membership:string, is_mine:bool, mode:string, query_args:array<string,mixed>}
	 */
	public function directory_request( int $viewer_id, bool $is_admin, array $input, int $page ): array {
		// bn_cat is stored by sanitize_title() (a Korean category is %ed%95...), so it
		// is read the same way. sanitize_key() deleted every non-Latin letter and the %.
		$page       = max( 1, $page );
		$per_page   = 18;
		$search     = sanitize_text_field( (string) ( $input['bn_search'] ?? '' ) );
		$cat_slug   = sanitize_title( (string) ( $input['bn_cat'] ?? '' ) );
		$visibility = sanitize_key( (string) ( $input['bn_type'] ?? '' ) );
		$orderby    = sanitize_key( (string) ( $input['bn_sort'] ?? 'popular' ) );
		$scope      = sanitize_key( (string) ( $input['bn_scope'] ?? '' ) );
		$membership = sanitize_key( (string) ( $input['bn_membership'] ?? '' ) );
		$subspaces  = '1' === (string) ( $input['bn_subspaces'] ?? '' );

		$sort_map                  = self::sort_map();
		list( $order_col, $order ) = $sort_map[ $orderby ] ?? $sort_map['popular'];

		$args = array(
			'per_page' => $per_page,
			'page'     => $page,
			'orderby'  => $order_col,
			'order'    => $order,
			'viewer'   => $viewer_id,
			'is_admin' => $is_admin,
		);

		// Space type is a registry key; an unknown one is ignored, not an empty list.
		if ( '' !== $visibility && SpaceTypeRegistry::instance()->is_valid( $visibility ) ) {
			$args['type'] = $visibility;
		}

		if ( '' !== $cat_slug ) {
			foreach ( $this->categories_with_counts( 0, true ) as $category ) {
				if ( (string) $category['slug'] === $cat_slug ) {
					$args['category_id'] = (int) $category['id'];
					break;
				}
			}
		}

		// My spaces: everything the viewer belongs to, optionally narrowed to the
		// ones they manage or the ones they only joined. A guest's is an empty set
		// (member 0, see list_query_scope()), listed as a plain empty grid.
		$is_mine = 'mine' === $scope && $viewer_id > 0;
		if ( 'mine' === $scope ) {
			$args['member'] = $viewer_id;
			if ( in_array( $membership, array( 'managed', 'joined' ), true ) ) {
				$args['member_role'] = 'managed' === $membership ? 'manage' : 'joined';
			}
		}

		// The public grid lists top-level spaces unless sub-spaces were asked for;
		// My spaces lists every membership, sub-spaces included.
		// With sub-spaces off there is no parent page to reach a child from, so the list is flat.
		if ( ! isset( $args['member'] ) && ! $subspaces && self::sub_spaces_enabled() ) {
			$args['roots_only']        = true;
			$args['search_roots_only'] = true;
		}

		if ( $is_mine && '' === $membership && '' === $search ) {
			$mode = 'sections';
		} elseif ( '' !== $search ) {
			$mode = 'search';
		} else {
			$mode = 'list';
		}

		return array(
			'page'              => $page,
			'per_page'          => $per_page,
			'search'            => $search,
			'cat_slug'          => $cat_slug,
			'visibility'        => $visibility,
			'orderby'           => $orderby,
			'include_subspaces' => $subspaces,
			'scope'             => $scope,
			'membership'        => $membership,
			'is_mine'           => $is_mine,
			'mode'              => $mode,
			'query_args'        => $args,
		);
	}

	/**
	 * Write-throttle window (seconds) for the comment-driven activity stamp.
	 *
	 * @var int
	 */
	private const ACTIVITY_THROTTLE_SECONDS = 300;

	/**
	 * Object-cache group for the per-space activity write throttle.
	 *
	 * @var string
	 */
	private const ACTIVITY_THROTTLE_GROUP = 'buddynext_space_activity';

	/**
	 * Move a space's last_active_at forward to a time. Never backwards, so an older
	 * backdated record leaves newer activity alone.
	 *
	 * @param int         $space_id Space id.
	 * @param string|null $at       UTC time of the activity. Null means now.
	 * @return void
	 */
	public function touch_activity( int $space_id, ?string $at = null ): void {
		global $wpdb;

		$stamp = \BuddyNext\Core\Backdate::resolve( $at );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_spaces SET last_active_at = %s WHERE id = %d AND ( last_active_at IS NULL OR last_active_at < %s )",
				$stamp,
				$space_id,
				$stamp
			)
		);

		// A live touch leaves these to their TTL, as it always has. A backdated one
		// is an import, where the page read straight after must show the source time.
		if ( null !== $at && $wpdb->rows_affected > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$slug = (string) $wpdb->get_var( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}bn_spaces WHERE id = %d", $space_id ) );
			wp_cache_delete( "space_{$space_id}", self::CACHE_GROUP );
			wp_cache_delete( 'space_slug_' . $slug, self::CACHE_GROUP );
			self::flush_space_lists();
		}
	}

	/**
	 * Bump a space's last_active_at when a comment lands on one of its posts.
	 *
	 * A new post already stamps last_active_at (run_post_published_effects); this
	 * extends the "Active" directory sort to count comments too. A busy thread must
	 * not write on every reply, so it reuses presence's write-throttle shape -
	 * object cache first, transient fallback, TTL = the window - to at most one
	 * write per ACTIVITY_THROTTLE_SECONDS per space. Only comments on a POST count;
	 * a comment on anything else is ignored. Hooked on buddynext_comment_created.
	 *
	 * A backdated comment skips the throttle: an import writes years of comments in
	 * seconds, and touch_activity() only writes one that is newer than the stored time.
	 *
	 * @param int    $comment_id  New comment id.
	 * @param string $object_type What the comment is attached to.
	 * @param int    $object_id   The commented object's id (a post id when relevant).
	 * @param int    $user_id     Commenter id (unused; fixed by the hook signature).
	 * @return void
	 */
	public function touch_activity_from_comment( int $comment_id, string $object_type, int $object_id, int $user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $comment_id/$user_id are fixed by the buddynext_comment_created signature.
		if ( 'post' !== $object_type || $object_id <= 0 ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row      = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT p.space_id, c.created_at FROM {$wpdb->prefix}bn_posts p LEFT JOIN {$wpdb->prefix}bn_comments c ON c.id = %d WHERE p.id = %d",
				$comment_id,
				$object_id
			),
			ARRAY_A
		);
		$space_id = (int) ( $row['space_id'] ?? 0 );
		if ( $space_id <= 0 ) {
			return;
		}

		$written = (string) ( $row['created_at'] ?? '' );
		if ( '' !== $written && strtotime( $written . ' UTC' ) < time() - self::ACTIVITY_THROTTLE_SECONDS ) {
			$this->touch_activity( $space_id, $written );
			return;
		}

		if ( $this->activity_throttled( $space_id ) ) {
			return;
		}

		$this->touch_activity( $space_id );
		$this->mark_activity_throttled( $space_id );
	}

	/**
	 * Whether this space's activity stamp was written within the throttle window.
	 *
	 * @param int $space_id Space id.
	 * @return bool
	 */
	private function activity_throttled( int $space_id ): bool {
		if ( wp_using_ext_object_cache() ) {
			return false !== wp_cache_get( 'space_' . $space_id, self::ACTIVITY_THROTTLE_GROUP );
		}
		return false !== get_transient( 'bn_space_activity_' . $space_id );
	}

	/**
	 * Start the throttle window for a space's activity stamp.
	 *
	 * @param int $space_id Space id.
	 * @return void
	 */
	private function mark_activity_throttled( int $space_id ): void {
		if ( wp_using_ext_object_cache() ) {
			// The TTL IS the throttle - a write cache with nothing to invalidate.
			wp_cache_set( 'space_' . $space_id, 1, self::ACTIVITY_THROTTLE_GROUP, self::ACTIVITY_THROTTLE_SECONDS );
			return;
		}
		set_transient( 'bn_space_activity_' . $space_id, 1, self::ACTIVITY_THROTTLE_SECONDS );
	}

	/**
	 * A space cover's focal point as the owner set it, clamped: x/y in percent
	 * (default centre), zoom 1-3 (default 1). The one read the space hero and
	 * GET /spaces/{id} share.
	 *
	 * @param int $space_id Space.
	 * @return array{x:float,y:float,zoom:float}
	 */
	public static function cover_focal( int $space_id ): array {
		$focal = (array) get_space_meta( $space_id, \BuddyNext\Profile\CoverFocal::META_KEY, true );
		return array(
			'x'    => isset( $focal['x'] ) ? max( 0.0, min( 100.0, (float) $focal['x'] ) ) : 50.0,
			'y'    => isset( $focal['y'] ) ? max( 0.0, min( 100.0, (float) $focal['y'] ) ) : 50.0,
			'zoom' => isset( $focal['zoom'] ) ? max( 1.0, min( 3.0, (float) $focal['zoom'] ) ) : 1.0,
		);
	}

	/**
	 * Inline style that frames a space cover <img> the way the owner positioned it.
	 * Every surface that draws the cover (space hero, directory card, Explore card)
	 * uses it, so a cover the owner moved keeps the same subject in view everywhere,
	 * not only on the space page.
	 *
	 * The pan (object-position) applies everywhere. The zoom (transform:scale) is
	 * chosen in the hero's frame, so cards leave it off: scaled up in a small band
	 * it crops to an unreadable patch and spills past a band that cannot clip it
	 * (the directory card's emblem overhangs its cover).
	 *
	 * @param int  $space_id Space.
	 * @param bool $zoom     True for the hero, false for cards.
	 * @return string CSS declarations, ready for esc_attr().
	 */
	public static function cover_frame_style( int $space_id, bool $zoom = true ): string {
		$focal = self::cover_focal( $space_id );
		$style = sprintf( 'object-position:%s%% %s%%;', $focal['x'], $focal['y'] );
		return $zoom ? $style . sprintf( 'transform:scale(%s);', $focal['zoom'] ) : $style;
	}

	/**
	 * Load the focal-point meta of every space in a list that has a cover, in one
	 * query, so the cards that frame those covers do not read it one row at a time.
	 * Spaces without a cover never read it, so a site with no covers pays nothing.
	 *
	 * @param array<int, array<string,mixed>|object> $rows bn_spaces rows.
	 * @return void
	 */
	public static function prime_cover_focal( array $rows ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( ! empty( $row['cover_image_url'] ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		if ( $ids ) {
			update_meta_cache( 'bn_space', $ids );
		}
	}

	/**
	 * Hydrate a list of rows, loading every row's space meta first in one query.
	 *
	 * Every row, not only those with a cover: hydrate() runs the
	 * buddynext_prepare_space filter, and add-ons answer it from space meta (Pro's
	 * plan gate reads it per space). Priming only the covered rows left one meta
	 * query per uncovered space on every directory page, warm cache or not.
	 *
	 * @param array<int, array<string,mixed>|object> $rows bn_spaces rows.
	 * @return array<int, array<string,mixed>>
	 */
	private function hydrate_all( array $rows ): array {
		$ids = array_values( array_filter( array_map( static fn( $row ): int => (int) ( ( (array) $row )['id'] ?? 0 ), $rows ) ) );
		if ( $ids ) {
			update_meta_cache( 'bn_space', $ids );
		}
		return array_map( array( $this, 'hydrate' ), $rows );
	}

	/**
	 * Resolve the featured spaces for a viewer — the single source of truth for
	 * every surface (directory sidebar, mobile strip, onboarding, suggestions).
	 *
	 * Order of resolution:
	 *   1. The owner's curated list (`buddynext_featured_spaces`), in the owner's order.
	 *   2. If the owner curated nothing, the auto-join-on-signup spaces (no
	 *      member-type filter), ordered by member_count DESC — still the owner's
	 *      "everyone belongs here" choice.
	 *   3. If both are empty, an empty array (surfaces hide their Featured block).
	 *
	 * Always visibility- and archive-scoped to the viewer (hydration goes through
	 * list_spaces with `viewer`, which drops archived/secret spaces they cannot
	 * see), then re-checked after the surface filter so a filter can never expose
	 * a hidden space. Rows come back in the resolved order (list_spaces IN() does
	 * not preserve order, so owner rows are reordered here).
	 *
	 * @param int    $viewer_id Viewer user ID (0 = logged out).
	 * @param int    $limit     Max spaces. 0 = the configured limit.
	 * @param string $surface   Surface tag for the filter ('sidebar'|'directory_mobile'|'onboarding'|'suggestions'|'app').
	 * @return array[] Hydrated space rows in resolved order.
	 */
	public function featured_spaces( int $viewer_id, int $limit = 0, string $surface = 'sidebar' ): array {
		$limit = $limit > 0 ? $limit : FeaturedSpaces::limit();

		$curated = true;
		$ids     = FeaturedSpaces::get_ids();
		if ( empty( $ids ) ) {
			$curated = false;
			$ids     = ( new AutoJoinService() )->spaces_for_signup();
		}
		$ids = array_slice( array_values( $ids ), 0, $limit );

		if ( empty( $ids ) ) {
			return array();
		}

		$is_admin = self::sees_every_space( $viewer_id );
		$rows     = $this->list_spaces(
			array(
				'include_space_ids' => $ids,
				'viewer'            => $viewer_id,
				'is_admin'          => $is_admin,
				'roots_only'        => true,
				'per_page'          => count( $ids ),
			)
		);

		// Featured never shows an archived space, even to the owner or an admin
		// (list_spaces shows THEM their own archived spaces elsewhere by design).
		$rows = array_values( array_filter( $rows, static fn( $r ) => empty( $r['is_archived'] ) ) );

		if ( $curated ) {
			// Owner order — list_spaces IN() does not preserve it.
			$by_id = array();
			foreach ( $rows as $row ) {
				$by_id[ (int) $row['id'] ] = $row;
			}
			$ordered = array();
			foreach ( $ids as $id ) {
				if ( isset( $by_id[ $id ] ) ) {
					$ordered[] = $by_id[ $id ];
				}
			}
			$rows = $ordered;
		}
		// Fallback path keeps list_spaces' member_count DESC order.

		/**
		 * Filter the final featured-space list for a surface.
		 *
		 * Runs after visibility filtering; the result is visibility-filtered again
		 * below, so a listener can reorder/trim/add but can never expose a space
		 * the viewer must not see.
		 *
		 * @since 1.2.1
		 *
		 * @param array[] $rows      Hydrated space rows.
		 * @param int     $viewer_id Viewer user ID.
		 * @param string  $surface   Surface tag.
		 */
		$rows = (array) apply_filters( 'buddynext_featured_spaces', $rows, $viewer_id, $surface );

		// Re-assert visibility on whatever the filter returned.
		$rows = array_values(
			array_filter(
				$rows,
				static fn( $row ) => is_array( $row ) && SpaceVisibility::can_view_space( $row, $viewer_id )
			)
		);

		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Return a paginated list of spaces.
	 *
	 * Supported args:
	 *   per_page    int     Spaces per page. Default 12. Max 100.
	 *   page        int     1-based page number. Default 1.
	 *   offset      int     Rows to skip, in place of page.
	 *   type        string  Filter by type ('open', 'private', 'secret'). Default: exclude secret.
	 *   category_id int     Filter by category. Default: no filter.
	 *   member      int     Filter to spaces the given user_id is an active member of. When set,
	 *                       the secret-type exclusion is lifted so the user can see their own
	 *                       secret spaces.
	 *   orderby     string  'member_count' | 'name' | 'created_at'. Default 'member_count'.
	 *   order       string  'ASC' | 'DESC'. Default 'DESC'.
	 *   viewer      int     Viewer user ID (0 = logged out). Drives secret + archived scope.
	 *   is_admin    bool    Site admin — sees secret and archived spaces.
	 *
	 * Archived spaces are excluded for everyone except the space's owner and site
	 * admins (see archive_scope()).
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array[]
	 */
	public function list_spaces( array $args = array() ): array {
		global $wpdb;

		$scope           = $this->list_query_scope( $args );
		$member_id       = $scope['member_id'];
		$member_role_sql = $scope['member_role_sql'];
		$where_sql       = $scope['where_sql'];
		$orderby         = $scope['orderby'];
		$order           = $scope['order'];
		$order_sql       = $scope['order_sql'];
		$per_page        = $scope['per_page'];
		$offset          = $scope['offset'];

		$cache_key = self::list_cache_key( 'rows', $scope );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $this->hydrate_all( $cached );
		}

		$params   = $scope['params'];
		$params[] = $per_page;
		$params[] = $offset;

		// $where_sql contains only hardcoded strings or validated enum values.
		// $orderby is validated against an allowlist; $order is either 'ASC' or 'DESC'.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( $member_id > 0 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.*, sm.role AS viewer_role FROM {$wpdb->prefix}bn_spaces s INNER JOIN {$wpdb->prefix}bn_space_members sm ON sm.space_id = s.id AND sm.user_id = %d AND sm.status = 'active'{$member_role_sql} {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
					$member_id,
					...$params
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}bn_spaces {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
					...$params
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows = (array) $rows;

		// The RAW rows are cached, never the hydrated ones. hydrate() can fold in
		// per-request and per-viewer presentation, so caching its output under a key that
		// is shared between viewers is how a cache starts telling one member about
		// another's spaces.
		wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, self::CACHE_TTL );

		return $this->hydrate_all( $rows );
	}

	/**
	 * Cache key for a spaces-directory listing.
	 *
	 * The key is derived from the RESOLVED SCOPE, not from the caller's $args. That is
	 * deliberate and it is the whole safety argument for caching this query.
	 *
	 * The directory is visibility-scoped: which secret spaces a viewer may see depends on
	 * the viewer id and whether they are an admin, and that logic ends up inside
	 * $scope['where_sql'] and $scope['params']. A key hand-built from a list of args is a
	 * key someone eventually forgets to extend when a new filter is added — and the
	 * failure mode is not a stale count, it is one member being served another member's
	 * secret spaces. Hashing the resolved scope means the key IS the query: two calls
	 * share a cache entry only when they would run character-for-character the same SQL
	 * with the same bound values.
	 *
	 * @param string               $kind  'rows' or 'total' — the two things cached per scope.
	 * @param array<string, mixed> $scope Resolved query scope from list_query_scope().
	 * @return string
	 */
	private static function list_cache_key( string $kind, array $scope ): string {
		return 'spaces_' . $kind . '_v' . CacheService::last_changed( self::CACHE_GROUP, 'space_lists' ) . '_' . md5( (string) wp_json_encode( $scope ) );
	}

	/**
	 * Invalidate EVERY cached spaces listing, for every viewer and every filter, in O(1).
	 *
	 * Any write that can change which spaces appear, in what order, or how many there are
	 * — create, update, archive, delete, an ownership change, or a member joining or
	 * leaving (the default sort is by member_count, so a join reorders the directory) —
	 * bumps this.
	 *
	 * A version bump rather than keyed deletes because the listings are keyed by a hash of
	 * the query scope: a writer cannot know which of the thousands of viewer/filter/page
	 * combinations its change affected, and any attempt to work it out would be wrong.
	 *
	 * @return void
	 */
	public static function flush_space_lists(): void {
		CacheService::set_last_changed( self::CACHE_GROUP, 'space_lists' );
	}

	/**
	 * The current salt of every cached spaces listing.
	 *
	 * Lets a cache that is derived from the spaces table (the category counts in
	 * SpaceCategoryService) retire with the listings, on the same writes, without
	 * knowing this service's cache group.
	 *
	 * @since 1.3.0
	 *
	 * @return string
	 */
	public static function lists_salt(): string {
		return CacheService::last_changed( self::CACHE_GROUP, 'space_lists' );
	}

	/**
	 * Names and links for the parents of sub-spaces, for "in {parent}" labels.
	 *
	 * One query for every parent on a list, so a rail, a profile or a page of
	 * cards never asks per row. A parent the viewer may not know exists (a hidden
	 * space they are not in) is left out, under the same rule as the space page
	 * itself (SpaceVisibility::can_view_space()).
	 *
	 * @since 1.2.4
	 *
	 * @param array<int, int|string|null> $parent_ids Parent ids; empty and 0 are skipped.
	 * @param int                         $viewer_id  Viewer (0 = logged out).
	 * @return array<int, array{id: int, name: string, url: string}> Keyed by parent id.
	 */
	public function parent_labels( array $parent_ids, int $viewer_id ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $parent_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, name, slug, type FROM {$wpdb->prefix}bn_spaces WHERE id IN ({$placeholders})", ...$ids ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$labels = array();
		foreach ( $rows as $row ) {
			if ( SpaceVisibility::can_view_space( $row, $viewer_id ) ) {
				$labels[ (int) $row['id'] ] = array(
					'id'   => (int) $row['id'],
					'name' => (string) $row['name'],
					'url'  => \BuddyNext\Core\PageRouter::space_url( (int) $row['id'] ),
				);
			}
		}
		return $labels;
	}

	/**
	 * Whether the directory lists every Space for this viewer, secret ones included.
	 *
	 * @param int $viewer_id Viewer user ID (0 = logged out).
	 * @return bool
	 */
	private static function sees_every_space( int $viewer_id ): bool {
		return $viewer_id > 0 && user_can( $viewer_id, 'manage_options' );
	}

	/**
	 * How many Spaces this viewer's directory lists: the one number member pages show. Sub-spaces sit inside their parent.
	 *
	 * @since 1.3.5
	 *
	 * @param int                 $viewer_id Viewer, 0 for a guest.
	 * @param array<string,mixed> $args      Extra list filters, such as type.
	 * @return int
	 */
	public function directory_total( int $viewer_id, array $args = array() ): int {
		$list = $this->list_spaces_with_total(
			array(
				'viewer'     => $viewer_id,
				'is_admin'   => self::sees_every_space( $viewer_id ),
				'roots_only' => self::sub_spaces_enabled(),
				'per_page'   => 1,
			) + $args
		);
		return (int) $list['total'];
	}

	/**
	 * Return a paginated list of spaces together with the total row count.
	 *
	 * Same args and visibility/WHERE semantics as {@see list_spaces()} (it reuses
	 * the identical scope builder), but also runs a matching COUNT(*) so callers
	 * can paginate. This lets the spaces directory drop its inline grid + count
	 * queries and read items + total from the service the REST controller uses.
	 *
	 * @param array<string, mixed> $args Query arguments (see list_spaces()).
	 * @return array{items: array[], total: int}
	 */
	public function list_spaces_with_total( array $args = array() ): array {
		global $wpdb;

		$scope           = $this->list_query_scope( $args );
		$member_id       = $scope['member_id'];
		$member_role_sql = $scope['member_role_sql'];
		$where_sql       = $scope['where_sql'];

		// The COUNT is keyed on the same resolved scope as the rows, minus the paging —
		// the total is the same for every page of one filter, so caching it per page would
		// re-run the COUNT on page 2 for no reason.
		$count_scope = $scope;
		unset( $count_scope['offset'], $count_scope['per_page'] );

		$total_key    = self::list_cache_key( 'total', $count_scope );
		$cached_total = wp_cache_get( $total_key, self::CACHE_GROUP );

		if ( false !== $cached_total ) {
			return array(
				'items' => $this->list_spaces( $args ),
				'total' => (int) $cached_total,
			);
		}

		// $where_sql contains only hardcoded strings or validated enum values; the
		// embedded placeholders are bound through prepare() with $scope['params'].
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( $member_id > 0 ) {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces s INNER JOIN {$wpdb->prefix}bn_space_members sm ON sm.space_id = s.id AND sm.user_id = %d AND sm.status = 'active'{$member_role_sql} {$where_sql}",
					$member_id,
					...$scope['params']
				)
			);
		} elseif ( $scope['params'] ) {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces {$where_sql}",
					...$scope['params']
				)
			);
		} else {
			// No bound params, but $where_sql may still carry a param-less predicate
			// (e.g. roots_only's `parent_id IS NULL`). It MUST be included here or the
			// count ignores the filter and returns every row — inflating the directory
			// total by sub-spaces/unlisted rows the grid never shows. The earlier
			// version omitted $where_sql on this branch, which was the bug. No prepare()
			// since there are no placeholders to bind.
			// gate-ok: no params on this branch; $where_sql holds only fixed, param-less predicates (e.g. parent_id IS NULL), nothing to bind.
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces {$where_sql}" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		wp_cache_set( $total_key, $total, self::CACHE_GROUP, self::CACHE_TTL );

		return array(
			'items' => $this->list_spaces( $args ),
			'total' => $total,
		);
	}

	/**
	 * One page of the Spaces directory: featured spaces first, then every other space once.
	 *
	 * Featured spaces lead only the plain list (no category, type or member filter). They are left out of the
	 * rest on every page, and the rest starts that many rows earlier, so no space is skipped or shown twice.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string, mixed> $args Query arguments (see list_spaces()).
	 * @return array{items: array[], total: int}
	 */
	public function directory_page( array $args ): array {
		$pinned = isset( $args['category_id'] ) || isset( $args['type'] ) || isset( $args['member'] )
			? array()
			: $this->featured_spaces( absint( $args['viewer'] ?? 0 ), 6, 'directory_grid' );
		if ( ! $pinned ) {
			return $this->list_spaces_with_total( $args );
		}

		$per_page = max( 1, min( 100, absint( $args['per_page'] ?? 12 ) ) );
		$start    = ( max( 1, absint( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		$on_page  = array_slice( $pinned, $start, $per_page );
		$room     = $per_page - count( $on_page );

		$args['exclude_space_ids'] = array_map( static fn( $s ) => (int) $s['id'], $pinned );
		$args['offset']            = max( 0, $start - count( $pinned ) );
		$args['per_page']          = max( 1, $room );

		$rest = $this->list_spaces_with_total( $args );
		return array(
			'items' => array_merge( $on_page, array_slice( $rest['items'], 0, $room ) ),
			'total' => $rest['total'] + count( $pinned ),
		);
	}

	/**
	 * Build the shared WHERE / visibility scope for list_spaces() and
	 * list_spaces_with_total() so the directory and its count never drift.
	 *
	 * Returns the prepared WHERE fragment (placeholders only — never user input),
	 * its bound params, the validated orderby/order, and the resolved pagination.
	 *
	 * @param array<string, mixed> $args Query arguments (see list_spaces()).
	 * @return array{where_sql: string, params: array<int, mixed>, orderby: string, order: string, order_sql: string, per_page: int, offset: int, member_id: int, member_role_sql: string}
	 */
	private function list_query_scope( array $args ): array {
		global $wpdb;

		$per_page    = max( 1, min( 100, absint( $args['per_page'] ?? 12 ) ) );
		$page        = max( 1, absint( $args['page'] ?? 1 ) );
		$offset      = isset( $args['offset'] ) ? absint( $args['offset'] ) : ( $page - 1 ) * $per_page;
		$type        = isset( $args['type'] ) ? sanitize_key( (string) $args['type'] ) : '';
		$category_id = isset( $args['category_id'] ) ? absint( $args['category_id'] ) : 0;
		$member_id   = isset( $args['member'] ) ? absint( $args['member'] ) : 0;
		$viewer_id   = isset( $args['viewer'] ) ? absint( $args['viewer'] ) : 0;
		$is_admin    = ! empty( $args['is_admin'] );
		// Optional name search, honoured alongside category_id/type/orderby and in
		// the COUNT (rows + total share this scope). Accepts 'search' or 'name'.
		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' === $search && isset( $args['name'] ) ) {
			$search = trim( (string) $args['name'] );
		}

		// Member-scoped lists ("my spaces") can be narrowed to the viewer's
		// relationship: 'manage' = spaces they own or moderate, 'joined' = plain
		// membership. The fragment extends the membership JOIN in list_spaces*().
		// Role values are hardcoded enums, so they are safe to interpolate.
		$member_role     = $member_id > 0 && isset( $args['member_role'] ) ? (string) $args['member_role'] : '';
		$member_role_sql = '';
		if ( 'manage' === $member_role ) {
			$member_role_sql = " AND sm.role IN ( 'owner', 'moderator' )";
		} elseif ( 'joined' === $member_role ) {
			$member_role_sql = " AND sm.role = 'member'";
		}

		$allowed_orderby = array( 'member_count', 'name', 'created_at', 'last_active_at' );
		$raw_orderby     = isset( $args['orderby'] ) ? (string) $args['orderby'] : 'member_count';
		$orderby         = in_array( $raw_orderby, $allowed_orderby, true ) ? $raw_orderby : 'member_count';
		$order           = isset( $args['order'] ) && 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';

		// The full, whitelisted ORDER BY expression. Every column here lives only on
		// bn_spaces (bn_space_members has none of them, not even id), so the
		// expression is unambiguous unqualified in both the member-join and the plain
		// query. "Active" sort: most-recently-active first; spaces with no activity
		// yet (last_active_at IS NULL) sort LAST under DESC, tie-broken by created_at,
		// then by id so pagination is STABLE even when two spaces share a timestamp
		// (bulk-created spaces share created_at to the second, and the whole no-activity
		// tail shares NULL). id is the InnoDB PK, appended to dir_active's leaf, so the
		// full order is still a backward index scan - filesort-free at 30k spaces.
		//
		// Popular (member_count), Newest (created_at) and A-Z (name) get the SAME
		// id tie-break: without it MySQL orders equal-value rows non-deterministically,
		// so across paginated requests a space can shift pages and be shown twice or
		// skipped (Popular is the worst - hundreds of spaces can share a member_count).
		// id matches the primary sort's direction and is the trailing column of the
		// dir_popular / dir_recent / dir_name indexes, so the scan stays filesort-free.
		$order_sql = 'last_active_at' === $orderby
			? 'last_active_at DESC, created_at DESC, id DESC'
			: $orderby . ' ' . $order . ', id ' . $order;

		$params = array();
		$where  = array();

		// A member scope ("my Spaces", managed, joined) asked for a guest (member 0)
		// is an empty set, never the unscoped directory.
		if ( array_key_exists( 'member', $args ) && 0 === $member_id ) {
			$where[] = '1=0';
		}

		// Visibility scope for unlisted (secret-equivalent) spaces. Site admins
		// see all; other viewers see only secret spaces they own or actively
		// belong to. Owner/membership rows live in bn_space_members; ownership is
		// also denormalised onto bn_spaces.owner_id. Mirrors directory.php.
		// The unprefixed branch below selects from bn_spaces with no alias, so
		// the subquery references bare column names.
		$members_table = $wpdb->prefix . 'bn_space_members';

		if ( '' !== $type ) {
			$where[]  = 'type = %s';
			$params[] = $type;

			// Secret-type chip: when not a site admin, restrict to the viewer's
			// own spaces so others' secret spaces stay hidden.
			if ( ! $is_admin && ! SpaceTypeRegistry::instance()->is_listed( $type ) && $member_id <= 0 ) {
				if ( $viewer_id > 0 ) {
					$where[]  = '( ' . $this->owned_or_member_subquery( $members_table ) . ' )';
					$params[] = $viewer_id;
					$params[] = $viewer_id;
				} else {
					// No viewer context: no secret spaces are visible.
					$where[] = '1=0';
				}
			}
		} elseif ( 0 === $member_id ) {
			// Exclude unlisted (secret-equivalent) types from the public
			// directory, EXCEPT the viewer's own (owned or active membership).
			// Site admins skip the exclusion entirely.
			if ( ! $is_admin ) {
				$listed = SpaceTypeRegistry::instance()->listed_sql();
				if ( $viewer_id > 0 ) {
					$where[]  = "( {$listed} OR " . $this->owned_or_member_subquery( $members_table ) . ' )';
					$params[] = $viewer_id;
					$params[] = $viewer_id;
				} else {
					$where[] = $listed;
				}
			}
		}

		// Archived spaces leave every listing. Archive is the ONLY non-destructive
		// way to retire a space; while archived rows kept showing in the directory,
		// owners concluded archive was broken and reached for Delete — a hard
		// cascade that destroys every post in the space. The predicate lives IN THE
		// QUERY (never a post-fetch PHP filter) and mirrors subspace_visibility_filter(),
		// which already excluded archived children.
		list( $archive_where, $archive_params ) = $this->archive_scope( $viewer_id, $is_admin );
		foreach ( $archive_where as $archive_clause ) {
			$where[] = $archive_clause;
		}
		foreach ( $archive_params as $archive_param ) {
			$params[] = $archive_param;
		}

		if ( $category_id > 0 ) {
			$where[]  = 'category_id = %d';
			$params[] = $category_id;
		}

		// Category-level curation: a category flagged show_in_dir = 0 is a reserved
		// hub (e.g. Wellbee Circles) whose spaces are fenced out of the native Spaces
		// UI and reached only through the hub's own page. It applies to site admins
		// too - curation, not per-space privacy. Scope: every general listing,
		// INCLUDING the member-scoped "my spaces" list and its count, so the rail
		// flyout (SpaceMemberService::membership_rows() drops the same spaces), the
		// "See all" page it links to, and the badge all agree (card 10276700689).
		// The ONLY override is an explicit category chip - the hub's own page passes
		// its category_id and still shows its spaces. Ids are integer-cast, safe.
		if ( $category_id <= 0 ) {
			$hidden_clause = $this->hidden_category_directory_clause();
			if ( '1=1' !== $hidden_clause ) {
				$where[] = $hidden_clause;
			}
		}

		// Name search — a plain LIKE, scoped by whatever category/type filters are
		// already in $where. esc_like() so a literal % or _ in the term matches
		// itself; the %s placeholder is filled from $params.
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			if ( empty( $args['search_description'] ) ) {
				$where[]  = 'name LIKE %s';
				$params[] = $like;
			} else {
				// Searchable public fields too (Location: "Bollington" finds the Spaces there), the same
				// fields site search indexes. One correlated lookup on the bn_space_id index per space
				// the name scan already visits; no second query path.
				$field_keys = SpaceFieldRegistry::instance()->searchable_public_keys();
				$field_sql  = '';
				if ( $field_keys ) {
					$field_sql = " OR EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_space_meta bn_sfm WHERE bn_sfm.bn_space_id = id AND bn_sfm.meta_key IN ("
						. implode( ',', array_fill( 0, count( $field_keys ), '%s' ) )
						. ') AND bn_sfm.meta_value LIKE %s )';
				}
				$where[]  = "( name LIKE %s OR description LIKE %s{$field_sql} )";
				$params[] = $like;
				$params[] = $like;
				if ( $field_keys ) {
					array_push( $params, ...$field_keys );
					$params[] = $like;
				}
			}
		}

		// Top-level directory browse shows root spaces only — sub-spaces are
		// discovered from their parent, so 50k spaces never flatten into one grid.
		// Member-scoped lists ("my spaces") and search are unaffected.
		if ( ! empty( $args['roots_only'] ) ) {
			$where[] = 'parent_id IS NULL';
		}

		// Bound the result to / exclude an explicit id set — used by the suggestion
		// engine (hydrate ranked candidates, visibility-safe) and "spaces I'm not in"
		// views. Ids are integer-cast, so the inlined IN lists are injection-safe.
		if ( ! empty( $args['include_space_ids'] ) ) {
			$bn_inc = implode( ',', array_map( 'absint', (array) $args['include_space_ids'] ) );
			if ( '' !== $bn_inc ) {
				$where[] = "id IN ({$bn_inc})";
			}
		}
		if ( ! empty( $args['exclude_space_ids'] ) ) {
			$bn_exc = implode( ',', array_map( 'absint', (array) $args['exclude_space_ids'] ) );
			if ( '' !== $bn_exc ) {
				$where[] = "id NOT IN ({$bn_exc})";
			}
		}

		return array(
			'where_sql'       => $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '',
			'params'          => $params,
			'orderby'         => $orderby,
			'order'           => $order,
			'order_sql'       => $order_sql,
			'per_page'        => $per_page,
			'offset'          => $offset,
			'member_id'       => $member_id,
			'member_role_sql' => $member_role_sql,
		);
	}

	/**
	 * SQL predicate that drops spaces in a show_in_dir = 0 category from a public
	 * directory-style listing.
	 *
	 * Category-level directory curation: a category flagged show_in_dir = 0 is
	 * hidden from every public discovery surface — the grid, "Popular this week",
	 * "Suggested for you", name search, and the sub-space rails — and its spaces go
	 * with it. Reserved hubs (e.g. Wellbee Circles) depend on this, so it applies to
	 * site admins too: it is category curation, not per-space privacy. The one seam
	 * that decides WHICH categories are hidden; each caller decides WHEN to apply it
	 * (an explicit category chip or a member-scoped "my spaces" list opts out).
	 *
	 * Ids are integer-cast, so the interpolated IN list is injection-safe. Returns
	 * the literal '1=1' when nothing is hidden, so it is always safe to AND.
	 *
	 * @since 1.2.0
	 *
	 * @return string A WHERE-clause fragment, or '1=1' when no category is hidden.
	 */
	private function hidden_category_directory_clause(): string {
		$hidden = ( new SpaceCategoryService() )->get_hidden_ids();
		if ( ! $hidden ) {
			return '1=1';
		}
		$hidden_in = implode( ',', array_map( 'absint', $hidden ) );
		return "( category_id IS NULL OR category_id NOT IN ({$hidden_in}) )";
	}

	/**
	 * Search spaces by name or description.
	 *
	 * Secret spaces are excluded from search results, EXCEPT the viewer's own
	 * (owned or active membership). Site admins (is_admin arg) see all matches.
	 * Archived spaces are excluded for everyone except their owner and site admins,
	 * so a retired space cannot be found here after it left the directory.
	 *
	 * @param string               $term Search term.
	 * @param array<string, mixed> $args Optional per_page / page / viewer / is_admin, plus every list_spaces() filter.
	 * @return array[]
	 */
	public function search( string $term, array $args = array() ): array {
		return $this->list_spaces( self::search_args( $term, $args ) );
	}

	/**
	 * Same search, with the total matching rows for a pager.
	 *
	 * @param string               $term Search term.
	 * @param array<string, mixed> $args Same as search(), plus every list_spaces() filter.
	 * @return array{items: array[], total: int}
	 */
	public function search_with_total( string $term, array $args = array() ): array {
		return $this->list_spaces_with_total( self::search_args( $term, $args ) );
	}

	/**
	 * Turn search arguments into a list_spaces() scope, so search takes the same
	 * category, type, sort, visibility and paging as the directory it sits in.
	 *
	 * Root-only is an explicit opt-in (search_roots_only), never the ambient
	 * roots_only of a browse: a caller with no sub-space control of its own still
	 * finds a sub-space by typing its name. The directory and the admin
	 * featured-spaces picker opt in.
	 *
	 * @param string               $term Search term.
	 * @param array<string, mixed> $args Search arguments.
	 * @return array<string, mixed>
	 */
	private static function search_args( string $term, array $args ): array {
		$args['roots_only'] = ! empty( $args['search_roots_only'] );
		unset( $args['search_roots_only'], $args['name'] );
		$args['search']             = $term;
		$args['search_description'] = true;
		return $args;
	}

	/**
	 * Return the top post contributors in a space.
	 *
	 * Counts published posts per author in the space (scheduled posts whose time
	 * has not arrived are excluded), highest first. Joined to wp_users so callers
	 * render a name without a second lookup. Mirrors the inline query the space
	 * home sidebar used.
	 *
	 * @param int $space_id Space ID.
	 * @param int $limit    Max contributors to return. Default 3. Capped at 50.
	 * @return array[] Each item: user_id, display_name, post_count.
	 */
	public function top_contributors( int $space_id, int $limit = 3 ): array {
		$space_id = absint( $space_id );
		$limit    = max( 1, min( 50, $limit ) );

		if ( $space_id <= 0 ) {
			return array();
		}

		// This is a GROUP BY over EVERY published post in the space, and it ran on every
		// single render of the space home sidebar — uncached, to show three names. At
		// 100k it is a table scan per page view.
		//
		// remember_persistent(), not remember(): the target deployment has no persistent
		// object cache, so a plain wp_cache would be discarded at the end of the request
		// and the scan would still run every time. See CacheService::remember_persistent.
		//
		// ONE key per space, holding the top MAX_TOP_CONTRIBUTORS, sliced in PHP for the
		// caller's limit. Keying by limit as well would mean invalidation had to delete
		// every limit that might exist — 50 transient DELETEs on every post created in
		// the space, which trades a read problem for a write problem.
		$all = (array) buddynext_service( 'cache' )->remember_persistent(
			self::top_contributors_key( $space_id ),
			15 * MINUTE_IN_SECONDS,
			static function () use ( $space_id ) {
				global $wpdb;

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT p.user_id, u.display_name, COUNT(*) AS post_count
						 FROM {$wpdb->prefix}bn_posts p
						 INNER JOIN {$wpdb->users} u ON u.ID = p.user_id
						 WHERE p.space_id = %d AND p.status = 'published'
						   AND ( p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP() )
						 GROUP BY p.user_id, u.display_name
						 ORDER BY post_count DESC
						 LIMIT %d",
						$space_id,
						self::MAX_TOP_CONTRIBUTORS
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				return array_map(
					static fn( $r ) => array(
						'user_id'      => (int) $r['user_id'],
						'display_name' => (string) $r['display_name'],
						'post_count'   => (int) $r['post_count'],
					),
					(array) $rows
				);
			}
		);

		// The cache is shared by every viewer; members hidden from this one leave after it.
		$hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( get_current_user_id(), array_column( $all, 'user_id' ), $space_id ) );
		$all    = array_filter( $all, static fn( array $row ): bool => ! isset( $hidden[ (int) $row['user_id'] ] ) );

		return array_slice( array_values( $all ), 0, $limit );
	}

	/**
	 * Cache key for a space's top-contributor list. One key per space — see the note in
	 * top_contributors() on why it is NOT keyed by limit.
	 *
	 * @param int $space_id Space ID.
	 * @return string
	 */
	private static function top_contributors_key( int $space_id ): string {
		return "space_topcontrib_{$space_id}";
	}

	/**
	 * Drop a space's cached top-contributor list.
	 *
	 * Called when a post is created or removed in the space — the only two events that
	 * can change who is on the list, or in what order.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public static function bust_top_contributors( int $space_id ): void {
		$space_id = absint( $space_id );
		if ( $space_id > 0 ) {
			buddynext_service( 'cache' )->forget_persistent( self::top_contributors_key( $space_id ) );
		}
	}

	/**
	 * Return the root (non-sub) spaces a user owns, hydrated.
	 *
	 * Root spaces are those with no parent_id, so a settings screen can offer
	 * them as parents for a new sub-space without nesting beyond two levels.
	 * Ordered by name for a stable picker.
	 *
	 * @param int $user_id Owner user ID.
	 * @return array[] Hydrated space rows.
	 */
	public function owned_root_spaces( int $user_id ): array {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_spaces
				 WHERE owner_id = %d AND parent_id IS NULL
				 ORDER BY name ASC",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $this->hydrate_all( (array) $rows );
	}

	/**
	 * Return a parent space's sub-spaces, most-active first.
	 *
	 * Index-backed by KEY parent (parent_id). Bounded by $limit (1-50). A secret
	 * child is hidden from a viewer who is neither a site admin nor an active
	 * member/owner of that child — mirrors the directory's secret-scope so a
	 * sub-space is exactly as discoverable as a top-level space of the same type.
	 *
	 * @param int  $parent_id Parent space ID.
	 * @param int  $limit     Max rows (clamped 1-50).
	 * @param int  $offset    Row offset.
	 * @param int  $viewer_id Viewer ID for visibility scoping (0 = logged out).
	 * @param bool $is_admin  Site admin sees every child.
	 * @return array[] Hydrated sub-space rows.
	 */
	public function get_subspaces( int $parent_id, int $limit = 24, int $offset = 0, int $viewer_id = 0, bool $is_admin = false ): array {
		global $wpdb;

		$parent_id = absint( $parent_id );
		if ( $parent_id <= 0 ) {
			return array();
		}

		$limit  = max( 1, min( 50, $limit ) );
		$offset = max( 0, $offset );

		// The hidden-category exclusion (a reserved hub such as a Wellbee Circle must
		// not surface on its visible parent's rail) is applied inside
		// subspace_visibility_filter() so this LIST and count_visible_subspaces()/
		// count_visible_subspaces_for() share ONE definition and cannot diverge.
		list( $where, $params ) = $this->subspace_visibility_where( $parent_id, $viewer_id, $is_admin );

		$where_sql = 'WHERE ' . implode( ' AND ', $where );
		$params[]  = $limit;
		$params[]  = $offset;

		// Runs on every space page (the sub-spaces rail and the tab panel). Like the
		// directory, it is VISIBILITY-SCOPED — a secret child is dropped unless the viewer
		// owns it, belongs to it, or is an admin — so the key is built from the resolved
		// WHERE and its bound params, not from the arguments. Same reasoning as
		// list_cache_key(): the key IS the query, so it cannot be shared between two
		// viewers who would not see the same children.
		//
		// It reuses the spaces LIST version, so every write that already invalidates the
		// directory (create, update, archive, delete, ownership, member count) invalidates
		// the sub-space rails too — which is correct, because a sub-space IS a space.
		$cache_key = 'subspaces_v' . CacheService::last_changed( self::CACHE_GROUP, 'space_lists' ) . '_' . md5( (string) wp_json_encode( array( $where_sql, $params ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $this->hydrate_all( $cached );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// id DESC is the final unique tie-break so this paginated rail is STABLE
				// when two sub-spaces share both member_count and name (same class as the
				// directory sorts, card 10317488684).
				"SELECT * FROM {$wpdb->prefix}bn_spaces {$where_sql} ORDER BY member_count DESC, name ASC, id DESC LIMIT %d OFFSET %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows = (array) $rows;

		wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, self::CACHE_TTL );

		return $this->hydrate_all( $rows );
	}

	/**
	 * The "viewer owns it, or is an active member of it" visibility sub-predicate.
	 *
	 * This `owner_id = %d OR id IN ( active-membership )` fragment is the heart of
	 * every secret/unlisted-space visibility check — it was copied verbatim across
	 * the directory list, search, and sub-space queries. Centralised here so the
	 * security predicate has a single definition and can never drift between the
	 * surfaces that must agree. Returns SQL carrying two %d placeholders (both
	 * bound to the viewer ID, in order); callers wrap it and push the two params.
	 *
	 * @param string $members_table Fully-qualified bn_space_members table name.
	 * @return string
	 */
	private function owned_or_member_subquery( string $members_table ): string {
		return "owner_id = %d OR id IN ( SELECT space_id FROM {$members_table} WHERE user_id = %d AND status = 'active' )";
	}

	/**
	 * Build the shared "archived spaces are retired" predicate for the listings.
	 *
	 * An archived space drops out of the directory, the search results, and the
	 * suggestion engine — that is what archiving MEANS. The two people who must
	 * still find it are the ones who can bring it back: its owner (who archived
	 * it) and a site admin. Everyone else, including its members, sees a retired
	 * space only by URL.
	 *
	 * One definition, used by list_query_scope() (directory list + total) and
	 * search(), so the grid, its count, and search can never drift apart. A
	 * sub-space of an archived space is archived with it, as in is_archived(). Returns
	 * SQL fragments carrying %d placeholders; callers append the params in order.
	 *
	 * @param int  $viewer_id Viewer ID (0 = logged out).
	 * @param bool $is_admin  Site admin sees archived spaces everywhere.
	 * @return array{0: string[], 1: array<int, mixed>} [ where-clauses, prepared params ].
	 */
	private function archive_scope( int $viewer_id, bool $is_admin ): array {
		if ( $is_admin ) {
			return array( array(), array() );
		}

		if ( $viewer_id > 0 ) {
			return array( array( '( ' . self::not_archived_sql() . ' OR owner_id = %d )' ), array( $viewer_id ) );
		}

		return array( array( self::not_archived_sql() ), array() );
	}

	/**
	 * Build the shared visibility-scoped WHERE for a parent's sub-spaces.
	 *
	 * One source of truth so get_subspaces() (the visible LIST) and
	 * count_visible_subspaces() (the displayed COUNT) can never diverge — a member must
	 * never see a sub-space total that includes secret/unlisted children they can't open.
	 * Non-admins see a child only when its type is listed, OR they own it, OR they are an
	 * active member of it.
	 *
	 * @param int  $parent_id Parent space ID (already absint-ed by the caller).
	 * @param int  $viewer_id Viewer ID (0 = logged out).
	 * @param bool $is_admin  Site admin sees every child.
	 * @return array{0: string[], 1: array<int, mixed>} [ where-clauses, prepared params ].
	 */
	private function subspace_visibility_where( int $parent_id, int $viewer_id, bool $is_admin ): array {
		list( $where, $params ) = $this->subspace_visibility_filter( $viewer_id, $is_admin );
		array_unshift( $where, 'parent_id = %d' );
		array_unshift( $params, $parent_id );

		return array( $where, $params );
	}

	/**
	 * The viewer-scoped, parent-independent visibility filter for sub-spaces.
	 *
	 * Just the "this child is visible to the viewer" half of subspace_visibility_where()
	 * — is_archived plus the secret/unlisted scope (listed types, or the viewer owns/
	 * actively belongs to the child). Lifted out so the single-parent WHERE and the
	 * batched count_visible_subspaces_for() share ONE definition of the visibility
	 * boundary; a parent clause is prepended by each caller.
	 *
	 * @param int  $viewer_id Viewer ID (0 = logged out).
	 * @param bool $is_admin  Site admin sees every child.
	 * @return array{0: string[], 1: array<int, mixed>} [ where-clauses, prepared params ].
	 */
	private function subspace_visibility_filter( int $viewer_id, bool $is_admin ): array {
		global $wpdb;

		$where  = array( 'is_archived = 0' );
		$params = array();

		if ( ! $is_admin ) {
			$listed = SpaceTypeRegistry::instance()->listed_sql();
			if ( $viewer_id > 0 ) {
				$members_table = $wpdb->prefix . 'bn_space_members';
				$where[]       = "( {$listed} OR " . $this->owned_or_member_subquery( $members_table ) . ' )';
				$params[]      = $viewer_id;
				$params[]      = $viewer_id;
			} else {
				$where[] = $listed;
			}
		}

		// Category curation, applied to the LIST and the COUNT from this one place so
		// they can never diverge (the promise the class docblock above makes): a child
		// in a show_in_dir = 0 category (a reserved hub such as a Wellbee Circle) is
		// excluded from a sub-space rail AND from its "N sub-spaces" count. Unlike the
		// secret-type scope above this is NOT an admin bypass — it is curation, not
		// per-space privacy — so it sits outside the ! $is_admin guard. The clause is a
		// self-contained integer-cast IN() list (no bound params), and is '1=1' when
		// nothing is hidden. Card 10280255044.
		$hidden_clause = $this->hidden_category_directory_clause();
		if ( '1=1' !== $hidden_clause ) {
			$where[] = $hidden_clause;
		}

		return array( $where, $params );
	}

	/**
	 * Count a parent's sub-spaces VISIBLE to a viewer (non-archived).
	 *
	 * The display-safe sibling of count_subspaces(): it applies the SAME visibility
	 * scope as get_subspaces(), so the "N sub-spaces" a member sees matches the list they
	 * can actually open — no secret-child leak in the count. count_subspaces() stays the
	 * unscoped structural count, correct for move/cap validation.
	 *
	 * @param int  $parent_id Parent space ID.
	 * @param int  $viewer_id Viewer ID (0 = logged out).
	 * @param bool $is_admin  Site admin counts every child.
	 * @return int
	 */
	public function count_visible_subspaces( int $parent_id, int $viewer_id = 0, bool $is_admin = false ): int {
		global $wpdb;

		$parent_id = absint( $parent_id );
		if ( $parent_id <= 0 ) {
			return 0;
		}

		list( $where, $params ) = $this->subspace_visibility_where( $parent_id, $viewer_id, $is_admin );
		$where_sql              = 'WHERE ' . implode( ' AND ', $where );

		// The %d placeholders live inside the interpolated $where_sql (parent + viewer),
		// so the query IS prepared — phpcs just can't see them in the literal string.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces {$where_sql}",
				$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Visible sub-space counts for many parents in one query.
	 *
	 * The batched sibling of count_visible_subspaces(), for a directory page that
	 * shows a "N sub-spaces" chip per card: counting per card would be an N+1. Applies
	 * the SAME visibility scope (so secret children never inflate a count the viewer
	 * can't open) across all parents, grouped by parent_id.
	 *
	 * @param int[] $parent_ids Parent space IDs on the page.
	 * @param int   $viewer_id  Viewer ID (0 = logged out).
	 * @param bool  $is_admin   Site admin counts every child.
	 * @return array<int, int> Parent-ID keyed count map; every requested parent is present (0 if none).
	 */
	public function count_visible_subspaces_for( array $parent_ids, int $viewer_id = 0, bool $is_admin = false ): array {
		global $wpdb;

		$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', $parent_ids ) ) ) );
		if ( empty( $parent_ids ) ) {
			return array();
		}

		// Seed every requested parent to 0 so parents with no visible children are
		// still present in the map (a missing key would read as "unknown", not zero).
		$counts = array_fill_keys( $parent_ids, 0 );

		list( $where, $params ) = $this->subspace_visibility_filter( $viewer_id, $is_admin );
		$placeholders           = implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) );
		array_unshift( $where, "parent_id IN ( {$placeholders} )" );
		$params    = array_merge( $parent_ids, $params );
		$where_sql = 'WHERE ' . implode( ' AND ', $where );

		// The %d placeholders live inside the interpolated $where_sql (parent IN list
		// + viewer), so the query IS prepared — phpcs just can't see them in the literal.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT parent_id, COUNT(*) AS n FROM {$wpdb->prefix}bn_spaces {$where_sql} GROUP BY parent_id",
				$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( (array) $rows as $r ) {
			$counts[ (int) $r->parent_id ] = (int) $r->n;
		}

		return $counts;
	}

	/**
	 * Whether sub-spaces are on (Settings > Spaces). The one reader of the switch.
	 *
	 * @since 1.3.4
	 *
	 * @return bool
	 */
	public static function sub_spaces_enabled(): bool {
		/**
		 * Filters whether sub-spaces are on.
		 *
		 * @since 1.3.4
		 *
		 * @param bool $enabled The owner's Allow sub-spaces setting.
		 */
		return (bool) apply_filters( 'buddynext_sub_spaces_enabled', '0' !== (string) get_option( 'buddynext_space_allow_sub', '1' ) );
	}

	/**
	 * Whether a row of the space Integrations settings is live: its partner plugin
	 * is there, the site admin has it on, and (Articles) the space can have it.
	 *
	 * The panel renders a row only when it is live and the save writes a row only
	 * when it is live, so a row that is off never shows and never zeroes the
	 * space's stored choice.
	 *
	 * @since 1.3.4
	 *
	 * @param string $row      discussion, media, documents, leaderboard, articles, events, listora or meetings.
	 * @param int    $space_id Space ID.
	 * @return bool
	 */
	public static function integration_row_live( string $row, int $space_id ): bool {
		$fields = SpaceFieldRegistry::instance();
		switch ( $row ) {
			case 'discussion':
				return \BuddyNext\Bridges\JetonomyBridge::usable() && buddynext_integration_enabled( 'jetonomy', 'nav' );
			case 'media':
				return \BuddyNext\Media\MediaClient::available() && buddynext_integration_enabled( 'media', 'nav' );
			case 'documents':
				return \BuddyNext\Bridges\WPMediaVerseBridge::documents_available() && buddynext_integration_enabled( 'media', 'nav' );
			case 'leaderboard':
				return \BuddyNext\Bridges\GamificationBridge::space_leaderboards_available();
			case 'articles':
				return null !== $fields->get_field( \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD )
					&& buddynext_integration_enabled( \BuddyNext\Bridges\MemberBlogBridge::INTEGRATION, 'nav', 'spaces' )
					&& \BuddyNext\Bridges\MemberBlogBridge::space_is_open( $space_id );
			case 'events':
				return null !== $fields->get_field( 'events_tab' ) && buddynext_integration_enabled( 'eventonomy', 'nav' );
			case 'listora':
				return null !== $fields->get_field( 'listora_listings_tab' ) && buddynext_integration_enabled( 'listora', 'nav' );
			case 'meetings':
				return null !== $fields->get_field( 'meetings_tab' ) && buddynext_integration_enabled( 'wpconnectpress', 'nav' );
		}
		return false;
	}

	/**
	 * Whether any active space has a parent. One indexed lookup (KEY parent).
	 *
	 * @since 1.3.4
	 *
	 * @return bool
	 */
	public function has_subspaces(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}bn_spaces WHERE parent_id > 0 AND is_archived = 0 LIMIT 1" );
	}

	/**
	 * Count a parent's active (non-archived) sub-spaces. Index-backed by parent.
	 *
	 * @param int $parent_id Parent space ID.
	 * @return int
	 */
	public function count_subspaces( int $parent_id ): int {
		global $wpdb;

		$parent_id = absint( $parent_id );
		if ( $parent_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE parent_id = %d AND is_archived = 0",
				$parent_id
			)
		);
	}

	/**
	 * The parent id of a space, or 0 when it is a root (or does not exist).
	 *
	 * The shared depth primitive the cap sites all reason about: "how deep is this
	 * space in the tree?". Archive state is irrelevant to depth — a space's position
	 * is fixed by parent_id whether or not it is archived — so, unlike
	 * count_subspaces(), this reads the raw column. Used by set_archived() to refuse
	 * an un-archive that would resurrect a three-level tree. create() and
	 * validate_parent_move() keep their own row fetch because they also need to
	 * distinguish a missing parent from a root (parent_not_found).
	 *
	 * @param int $space_id Space whose parent to read.
	 * @return int Parent space id, or 0 for a root / unknown space.
	 */
	public function parent_id_of( int $space_id ): int {
		global $wpdb;

		$space_id = absint( $space_id );
		if ( $space_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT parent_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d",
				$space_id
			)
		);
	}

	/**
	 * A compact summary of a space's parent, for breadcrumb navigation.
	 *
	 * Reads the cached parent row (no extra join on list rows), returning just the
	 * fields a breadcrumb needs. Viewer-scoped: a secret/unlisted parent the viewer
	 * cannot see resolves to null so a child never leaks the parent's name + link.
	 *
	 * @param int $parent_id Parent space ID.
	 * @param int $viewer_id Viewer user ID (0 = anonymous) for the visibility scope.
	 * @return array{id:int,name:string,slug:string}|null Null when no/unseeable parent.
	 */
	public function parent_summary( int $parent_id, int $viewer_id = 0 ): ?array {
		$parent_id = absint( $parent_id );
		if ( $parent_id <= 0 ) {
			return null;
		}

		$parent = $this->get( $parent_id );
		if ( null === $parent ) {
			return null;
		}

		// A secret parent's name never leaks through its open child.
		if ( ! SpaceVisibility::can_view_space( $parent, $viewer_id ) ) {
			return null;
		}

		return array(
			'id'   => (int) $parent['id'],
			'name' => (string) $parent['name'],
			'slug' => (string) $parent['slug'],
		);
	}

	/**
	 * The spaces a given space may be moved UNDER, for the actor.
	 *
	 * The move itself has been fully implemented and validated over REST for a while
	 * (depth, cycles, per-parent cap, manage permission) — there was simply no UI, so
	 * an owner could not promote a sub-space to the top level or re-parent it without
	 * making an API call. This is the list that control needs.
	 *
	 * Mirrors validate_parent_move() exactly, and deliberately so: the picker must not
	 * be able to offer a move the service would then reject. A candidate must be
	 *   - a ROOT space (nesting under a sub-space would be three levels deep),
	 *   - not the space itself,
	 *   - not archived,
	 *   - manageable by the actor (owner-only; a site admin manages everything),
	 *   - and below the per-parent cap, when one is set.
	 *
	 * Returns an empty list when sub-spaces are switched off for the community, or
	 * when the space has children of its own (it cannot be nested at all then — its
	 * children would end up three deep). Callers should read that empty list as
	 * "no move is possible", and say why.
	 *
	 * @param int    $space_id The space being moved.
	 * @param int    $user_id  Acting user.
	 * @param string $search   Optional name filter for the search-as-you-type picker.
	 * @param int    $limit    Max candidates to return (bounded 1-50; default ELIGIBLE_PARENTS_PAGE).
	 * @return array<int,array{id:int,name:string}> Candidate parents, by name.
	 */
	public function eligible_parents( int $space_id, int $user_id, string $search = '', int $limit = self::ELIGIBLE_PARENTS_PAGE ): array {
		$space_id = absint( $space_id );
		$user_id  = absint( $user_id );

		if ( $space_id <= 0 || $user_id <= 0 ) {
			return array();
		}

		if ( ! self::sub_spaces_enabled() ) {
			return array();
		}

		// A space that already has sub-spaces can only ever be a root.
		if ( $this->count_subspaces( $space_id ) > 0 ) {
			return array();
		}

		global $wpdb;

		$limit    = max( 1, min( 50, $limit ) );
		$is_admin = user_can( $user_id, 'manage_options' );
		$max_sub  = (int) get_option( 'buddynext_space_max_sub_spaces', 0 );

		// Permission filtered IN SQL, not per row. This used to load EVERY root
		// space and call permissions->can() on each — hundreds to tens of
		// thousands of queries on a large community, so the settings page would
		// not open at scale. A site admin manages every space; anyone else needs an
		// active owner/moderator membership on the candidate root, which is exactly
		// what buddynext-manage-space resolves to (PermissionService::can_manage_space).
		// Bounded by LIMIT and searchable, so the picker is a typeahead, not a dump.
		$args = array();
		$join = '';
		if ( ! $is_admin ) {
			$join   = "INNER JOIN {$wpdb->prefix}bn_space_members m
				ON m.space_id = s.id AND m.user_id = %d
				AND m.status = 'active' AND m.role IN ( 'owner', 'moderator' )";
			$args[] = $user_id;
		}

		// When a per-parent sub-space cap is set, filter it IN SQL rather than per
		// row after the fact. The old per-row count_subspaces() had two faults the
		// RFT verdict caught: it was an N+1 (up to LIMIT extra queries), and it ran
		// AFTER the LIMIT — so a capped-out root still consumed one of the 20 slots
		// and the picker could return fewer than LIMIT candidates with no way to
		// page to the ones it dropped, leaving a valid parent unreachable. A grouped
		// child-count derived table (one indexed scan on parent_id, not one query
		// per candidate) lets the cap live in WHERE, so LIMIT now applies to the
		// already-eligible set and always yields up to LIMIT real candidates. Only
		// added when a cap is actually set, so the uncapped path keeps the plain
		// dir_name-index plan with no join.
		$cap_join  = '';
		$cap_where = '';
		if ( $max_sub > 0 ) {
			// is_archived = 0 so this count matches count_subspaces() (:2300), which
			// the enforcement path validate_parent_move() -> count_subspaces() uses.
			// Without it the picker counted archived children the service ignores, so
			// a root at its cap whose children are all archived was withheld from the
			// picker while PATCH /spaces/{id} to it still succeeded — the mirror-exactly
			// promise in this method's docblock, inverted (card 10264295263 round-3).
			$cap_join  = "LEFT JOIN (
				SELECT parent_id, COUNT(*) AS sub_count
				FROM {$wpdb->prefix}bn_spaces
				WHERE parent_id IS NOT NULL AND is_archived = 0
				GROUP BY parent_id
			) sc ON sc.parent_id = s.id";
			$cap_where = ' AND COALESCE( sc.sub_count, 0 ) < %d';
		}

		// Roots are canonically parent_id IS NULL (create() and detach both write
		// NULL; nothing writes 0). Using IS NULL — not "IS NULL OR = 0" — lets the
		// dir_name (parent_id, name) index serve the ORDER BY name LIMIT directly,
		// so there is no filesort over every root space at scale.
		$where  = 's.parent_id IS NULL AND s.id <> %d AND s.is_archived = 0';
		$args[] = $space_id;

		$search = trim( $search );
		if ( '' !== $search ) {
			$where .= ' AND s.name LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		// Cap placeholder binds after the WHERE values, before LIMIT — matching the
		// order the clauses appear in the final SQL.
		if ( $max_sub > 0 ) {
			$args[] = $max_sub;
		}

		$args[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded (LIMIT), permission-scoped read for one settings screen; $join/$where are literal clauses, values bound via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.name FROM {$wpdb->prefix}bn_spaces s {$join} {$cap_join}
				 WHERE {$where}{$cap_where}
				 ORDER BY s.name ASC
				 LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			);
		}

		return $out;
	}

	/**
	 * The refusal when a member already has as many top-level spaces as they may run, or null.
	 *
	 * One check for every way a member comes to run a top-level space: create(), moving a
	 * sub-space to the top level, restoring an archived one, receiving one by transfer, and
	 * a deleted parent's sub-spaces becoming top-level. Archived spaces and
	 * sub-spaces do not count. Admins are exempt, as owner or as the one acting.
	 *
	 * @param int $owner_id Who owns (or will own) the top-level spaces.
	 * @param int $actor_id Who is doing it.
	 * @param int $adding   Top-level spaces this action gives the owner.
	 * @param int $leaving  Top-level spaces of theirs this action removes.
	 * @return WP_Error|null
	 */
	private function member_cap_error( int $owner_id, int $actor_id, int $adding = 1, int $leaving = 0 ): ?WP_Error {
		global $wpdb;

		// Per-member space cap (Settings → Spaces → "Max spaces per member").
		// 0 = unlimited. Admins are exempt so site operators are never blocked.
		/**
		 * Filter the maximum number of spaces a single member may own.
		 *
		 * Default is the site-wide "Max spaces per member" setting; 0 = unlimited.
		 * Pro hooks this to return the member's `limits.spaces_created` plan
		 * entitlement, so the cap becomes per-plan rather than per-site. The count
		 * below is a COUNT(*) over the indexed `owner_id` column, so a returned cap
		 * is always enforced server-side before any INSERT.
		 *
		 * @since 1.0.8
		 *
		 * @param int $max_per_member Maximum owned, non-archived spaces. 0 = unlimited.
		 * @param int $owner_id       The user attempting to create a space.
		 */
		$max_per_member = (int) apply_filters(
			'buddynext_space_max_per_member',
			(int) get_option( 'buddynext_space_max_per_member', 0 ),
			$owner_id
		);
		if ( $max_per_member > 0 && ! user_can( $owner_id, 'manage_options' ) && ! user_can( $actor_id, 'manage_options' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$owned = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE owner_id = %d AND is_archived = 0 AND ( parent_id IS NULL OR parent_id = 0 )",
					$owner_id
				)
			);
			if ( $adding > 0 && $owned - $leaving + $adding > $max_per_member ) {
				$error = new WP_Error(
					'max_spaces_per_member',
					sprintf(
						/* translators: %d: maximum number of spaces a member can create. */
						_n( 'You can create %d space, and you have reached that limit.', 'You can create %d spaces, and you have reached that limit.', $max_per_member, 'buddynext' ),
						$max_per_member
					),
					array( 'status' => 422 )
				);

				/** This filter is documented in includes/Feed/PostService.php. */
				$filtered = apply_filters( 'buddynext_plan_limit_error', $error, 'spaces_created', $max_per_member, $owner_id );
				return $filtered instanceof WP_Error ? $filtered : $error;
			}
		}

		return null;
	}

	/**
	 * Validate a parent change for {@see update()} — move under a new parent, or
	 * detach to the top level.
	 *
	 * Returns the resolved parent id (int) to move, null to detach, or a WP_Error
	 * when the move would break the two-level depth rule, form a cycle, exceed the
	 * per-parent cap, or the actor cannot manage the target parent.
	 *
	 * @param int                 $space_id   The space being moved.
	 * @param array<string,mixed> $space      Hydrated row of the space being moved.
	 * @param int                 $user_id    Acting user.
	 * @param int                 $new_parent Requested parent id (0 = detach).
	 * @return int|null|WP_Error
	 */
	private function validate_parent_move( int $space_id, array $space, int $user_id, int $new_parent ): int|null|WP_Error {
		// Archiving a space is its owner's decision and covers its sub-spaces, so moving one out must not undo it.
		$old_parent = (int) ( $space['parent_id'] ?? 0 );
		if ( $old_parent > 0 && $this->is_archived( $old_parent )
			&& ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-own-space', array( 'space_id' => $old_parent ) ) ) {
			return new WP_Error( 'parent_archived', __( 'Its parent space is archived and has to be restored first.', 'buddynext' ), array( 'status' => 409 ) );
		}

		// Detach to the top level. The depth is always safe, but a sub-space becoming a root is a
		// new top-level space for its owner, so the per-member cap applies as it does on create().
		if ( $new_parent <= 0 ) {
			if ( $old_parent > 0 ) {
				$cap_error = $this->member_cap_error( (int) ( $space['owner_id'] ?? 0 ), $user_id );
				if ( null !== $cap_error ) {
					return $cap_error;
				}
			}
			return null;
		}
		unset( $space );

		if ( ! self::sub_spaces_enabled() ) {
			return new WP_Error( 'sub_spaces_disabled', __( 'Sub-spaces are disabled on this community.', 'buddynext' ), array( 'status' => 403 ) );
		}

		if ( $new_parent === $space_id ) {
			return new WP_Error( 'invalid_parent', __( 'A space cannot be its own parent.', 'buddynext' ), array( 'status' => 422 ) );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$parent_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, parent_id, is_archived FROM {$wpdb->prefix}bn_spaces WHERE id = %d", $new_parent ),
			ARRAY_A
		);
		if ( null === $parent_row ) {
			return new WP_Error( 'parent_not_found', __( 'The selected parent space does not exist.', 'buddynext' ), array( 'status' => 422 ) );
		}

		// An archived space takes no new sub-spaces, as in create().
		if ( ! empty( $parent_row['is_archived'] ) ) {
			return new WP_Error( 'parent_archived', __( 'This space is archived. Restore it before adding a sub-space.', 'buddynext' ), array( 'status' => 422 ) );
		}

		// The target must be a root: nesting under a sub-space would be three deep.
		if ( null !== $parent_row['parent_id'] && (int) $parent_row['parent_id'] > 0 ) {
			return new WP_Error( 'max_depth_exceeded', __( 'Spaces may only be nested two levels deep.', 'buddynext' ), array( 'status' => 422 ) );
		}

		// A space that itself has sub-spaces cannot be nested — its children would
		// become three levels deep.
		if ( $this->count_subspaces( $space_id ) > 0 ) {
			return new WP_Error( 'has_children', __( 'Move or remove this space\'s sub-spaces before nesting it under another space.', 'buddynext' ), array( 'status' => 422 ) );
		}

		if ( ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-manage-space', array( 'space_id' => $new_parent ) ) ) {
			return new WP_Error( 'forbidden', __( 'You can only move a space under one you manage.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$max_sub = (int) get_option( 'buddynext_space_max_sub_spaces', 0 );
		if ( $max_sub > 0 && $this->count_subspaces( $new_parent ) >= $max_sub ) {
			return new WP_Error(
				'max_sub_spaces_exceeded',
				sprintf(
					/* translators: %d: maximum number of sub-spaces allowed per parent. */
					__( 'This space already has the maximum of %d sub-spaces.', 'buddynext' ),
					$max_sub
				),
				array( 'status' => 422 )
			);
		}

		return $new_parent;
	}

	/**
	 * Return space categories, each carrying a live space count.
	 *
	 * Delegates to the category service (single owner of bn_space_categories),
	 * which joins a per-row COUNT of spaces in each category. Pass $limit > 0 to
	 * cap the directory chip row.
	 *
	 * @param int  $limit        Max categories to return; 0 = no limit.
	 * @param bool $visible_only Only categories flagged show_in_dir (member-facing callers).
	 * @return array<int, array<string, mixed>> Hydrated category rows + space_count.
	 */
	public function categories_with_counts( int $limit = 0, bool $visible_only = false ): array {
		$rows = ( new SpaceCategoryService() )->get_all_with_counts( $visible_only );

		if ( $limit > 0 && count( $rows ) > $limit ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return $rows;
	}

	/**
	 * Categories offered as filters on the spaces directory and the Explore browse card.
	 *
	 * The member-facing category set (SpaceCategoryService::get_for_members(), the
	 * one the onboarding interests use): visible categories only, none the owner
	 * limited to subspaces (the directory lists main spaces), and none whose
	 * spaces are all hidden. A secret-only category used to sit in the chip row
	 * for guests and members alike, led to "No spaces match", and told everyone
	 * those secret spaces exist. An empty category stays: the owner just made it.
	 * Label lookups keep using categories_with_counts(), which returns them all.
	 *
	 * @param int $limit Max categories; 0 = no limit.
	 * @return array<int, array<string, mixed>> Hydrated category rows + space_count.
	 */
	public function directory_categories( int $limit = 0 ): array {
		$rows = ( new SpaceCategoryService() )->get_for_members();
		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	/**
	 * Count pending join requests for a space, without loading the rows.
	 *
	 * Matches get_pending_join_requests_all()'s filter so the count and the page
	 * never disagree.
	 *
	 * @param int $space_id Space ID.
	 * @return int
	 */
	public function count_pending_joins( int $space_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d AND status = 'pending'",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Count pending join requests across every space (site-wide).
	 *
	 * The cross-space counterpart to {@see count_pending_joins()}, for the
	 * community-admin overview where a single manager triages requests from all
	 * spaces in one stream.
	 *
	 * @return int
	 */
	public function count_pending_joins_all(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE status = 'pending'"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Return pending join requests across every space (site-wide), enriched with
	 * member and space identity in one query so the cross-space admin queue
	 * renders without a per-row lookup.
	 *
	 * The cross-space counterpart to {@see get_pending_join_requests_all()}; ordered
	 * oldest-first so the longest-waiting request surfaces at the top.
	 *
	 * @param int $limit Max rows to return. Capped at 100.
	 * @return array<int, array{user_id:int, space_id:int, requested_at:string, member_name:string, space_name:string, space_slug:string}>
	 */
	public function get_pending_join_requests_all( int $limit = 10 ): array {
		global $wpdb;

		$limit = max( 1, min( 100, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sm.user_id, sm.space_id, sm.joined_at,
				        u.display_name AS member_name,
				        s.name AS space_name, s.slug AS space_slug
				 FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = sm.space_id
				 WHERE sm.status = 'pending'
				 ORDER BY sm.joined_at ASC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			static fn( $r ) => array(
				'user_id'      => (int) $r['user_id'],
				'space_id'     => (int) $r['space_id'],
				'requested_at' => (string) $r['joined_at'],
				'member_name'  => (string) $r['member_name'],
				'space_name'   => (string) $r['space_name'],
				'space_slug'   => (string) $r['space_slug'],
			),
			(array) $rows
		);
	}

	/**
	 * Hydrate a raw DB row into a typed space array.
	 *
	 * @param array $row Raw ARRAY_A row from bn_spaces.
	 * @return array
	 */
	private function hydrate( array $row ): array {
		$space = array(
			'id'               => (int) ( $row['id'] ?? 0 ),
			'name'             => $row['name'] ?? '',
			'slug'             => $row['slug'] ?? '',
			'description'      => $row['description'] ?? '',
			'category_id'      => isset( $row['category_id'] ) ? (int) $row['category_id'] : null,
			'parent_id'        => isset( $row['parent_id'] ) ? (int) $row['parent_id'] : null,
			'type'             => $row['type'] ?? 'open',
			'owner_id'         => (int) ( $row['owner_id'] ?? 0 ),
			'member_count'     => (int) ( $row['member_count'] ?? 0 ),
			'avatar_url'       => $row['avatar_url'] ?? null,
			'cover_image_url'  => $row['cover_image_url'] ?? null,
			'rules'            => $row['rules'] ?? null,
			// The Pro entitlement gate on the space (`tier:<slug>`), or null when the
			// space is ungated. DEPRECATED in favour of `gate_plans`: a space can now
			// be opened by several plans, and this carries only the first for one
			// release of app back-compat. Prefer `gate_plans` + `is_gated`.
			'required_ability' => isset( $row['required_ability'] ) && '' !== (string) $row['required_ability']
				? (string) $row['required_ability']
				: null,
			// The plans that open this space, as slugs (many-to-many). Free derives a
			// single-plan baseline from required_ability; Pro's `buddynext_prepare_space`
			// listener replaces it with the full list from SpacePlanAccess. Empty = not
			// plan-gated. `is_gated` is the cheap "is there any paywall?" flag a client
			// checks before caring which plans.
			'gate_plans'       => ( isset( $row['required_ability'] ) && 0 === strpos( (string) $row['required_ability'], 'tier:' ) )
				? array( sanitize_key( substr( (string) $row['required_ability'], 5 ) ) )
				: array(),
			'is_gated'         => isset( $row['required_ability'] ) && '' !== (string) $row['required_ability'],
			'is_archived'      => ! empty( $row['is_archived'] ),
			'archived_at'      => $row['archived_at'] ?? null,
			'created_at'       => $row['created_at'] ?? '',
			// When the space was last active - a new post, or a throttled comment on
			// one. Powers the directory "Active" sort and its per-card "Active N ago"
			// label, and lets the app order/label the same way. Null until first
			// activity ("No activity yet").
			'last_active_at'   => $row['last_active_at'] ?? null,
			// Present only on member-scoped lists (the viewer's role in the space:
			// owner | moderator | member). Null elsewhere. Lets clients group
			// "spaces you manage" vs "spaces you've joined" without a second query.
			'viewer_role'      => $row['viewer_role'] ?? null,
		);

		/**
		 * Filter a hydrated space array. Every space payload — single-space REST
		 * responses, list/directory rows — passes through here, so add-ons (native
		 * app, bridges) can attach computed fields to a space on every surface.
		 *
		 * @param array<string,mixed> $space The hydrated space.
		 * @param array<string,mixed> $row   The raw bn_spaces row.
		 */
		return (array) apply_filters( 'buddynext_prepare_space', $space, $row );
	}

	/**
	 * Which tab a space opens on for this viewer.
	 *
	 * One resolver for the template and REST so the two never disagree. Order:
	 *   1. An explicit tab in the URL (/spaces/{slug}/{tab}/) wins as-is - the
	 *      caller still runs it through its renderable fallback, exactly as before.
	 *   2. A viewer who cannot read a private space's content lands on About
	 *      (public identity: description, rules, Join), never a locked Feed.
	 *   3. The space's own default_tab setting, when it is still a visible tab.
	 *   4. Otherwise the first tab in the resolved nav order (the site owner's
	 *      Settings > Navigation order).
	 * Steps 2-4 are then passed through the buddynext_space_default_tab filter; an
	 * explicit URL tab is not.
	 *
	 * @param array<string,mixed>               $space     Hydrated/raw space row (needs id).
	 * @param int                               $viewer_id Current viewer user id.
	 * @param array<int,\BuddyNext\Nav\NavItem> $nav_items The resolved primary nav items for this viewer.
	 * @param string                            $url_tab   The tab named in the URL, or '' when none.
	 * @return string The tab id to open on.
	 */
	public function landing_tab( array $space, int $viewer_id, array $nav_items, string $url_tab = '' ): string {
		// 1. An explicit URL tab wins outright and is not filtered.
		if ( '' !== $url_tab ) {
			return $url_tab;
		}

		$tab = $this->resolve_default_landing_tab( $space, $viewer_id, $nav_items );

		/**
		 * Filter the tab a space opens on when the URL names none.
		 *
		 * Runs for the default (steps 2-4), never for an explicit URL tab. Return
		 * a tab id; a value the viewer cannot see is caught by the renderable
		 * fallback, so a bad filter can never blank the space.
		 *
		 * @param string              $tab       The resolved default tab id.
		 * @param array<string,mixed> $space     The space row.
		 * @param int                 $viewer_id The viewer.
		 */
		return (string) apply_filters( 'buddynext_space_default_tab', $tab, $space, $viewer_id );
	}

	/**
	 * The tabs a space can open on: the inline tabs of its own navigation.
	 *
	 * Built from the same unified nav the space home uses (core tabs, bridges and
	 * add-on tabs, ordered and hidden by Settings > Navigation), for the owner. It is
	 * the one list behind the "Space opens on" select, its save check and landing_tab().
	 *
	 * @param int $space_id Space id.
	 * @return array<string,string> Tab id => label, in nav order.
	 */
	public function landing_tab_choices( int $space_id ): array {
		$space = $this->get( $space_id );
		if ( null === $space ) {
			return array();
		}

		$nav     = buddynext_nav( new \BuddyNext\Nav\NavContext( 'space', $space_id, (int) $space['owner_id'], 'owner' ) );
		$choices = array();
		foreach ( $nav->layer( 'primary' ) as $item ) {
			if ( $item->has_render() ) {
				$choices[ (string) $item->id ] = (string) $item->label;
			}
		}
		return $choices;
	}

	/**
	 * The default landing tab (steps 2-4 of landing_tab()).
	 *
	 * @param array<string,mixed>               $space     Space row (needs id).
	 * @param int                               $viewer_id Viewer id.
	 * @param array<int,\BuddyNext\Nav\NavItem> $nav_items Resolved primary nav items.
	 * @return string
	 */
	private function resolve_default_landing_tab( array $space, int $viewer_id, array $nav_items ): string {
		// 2. A non-member of a private space lands on the public About tab.
		if ( ! SpaceVisibility::can_view_content( $space, $viewer_id ) ) {
			return 'about';
		}

		// The tabs the space home renders INLINE for this viewer, in nav order. A
		// landing tab has to be one the home template can paint itself; the
		// dedicated-page tabs (Members, Moderation) have their own URLs and are not
		// landing targets here (opening a space on those is a separate follow-up).
		$first      = '';
		$renderable = array();
		foreach ( $nav_items as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'has_render' ) || ! $item->has_render() ) {
				continue;
			}
			$id                = (string) $item->id;
			$renderable[ $id ] = true;
			if ( '' === $first ) {
				$first = $id;
			}
		}

		// 3. The space's own choice, when it is still a visible, inline tab (a
		// choice later hidden or removed falls through to the site default below).
		$space_id = (int) ( $space['id'] ?? 0 );
		$raw      = $space_id > 0 ? get_space_meta( $space_id, 'default_tab', true ) : '';
		// A stored value that no longer maps to a valid option reads back as a
		// WP_Error (or non-string); treat that, like a hidden tab, as "unset" and
		// fall through to the site default.
		$default = is_string( $raw ) ? sanitize_key( $raw ) : '';
		if ( '' !== $default && isset( $renderable[ $default ] ) ) {
			return $default;
		}

		// 4. The first inline tab in the resolved nav order (the site owner's order).
		return '' !== $first ? $first : 'feed';
	}
}
