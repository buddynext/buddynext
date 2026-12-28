<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- PSR-4 naming; all queries use custom bn_profile_* tables.
/**
 * Profile fields and values service.
 *
 * Manages profile group definitions (bn_profile_groups), custom field
 * definitions (bn_profile_fields), and per-user values (bn_profile_values).
 *
 * Reads are cache-backed; writes invalidate the relevant keys.
 *
 * Visibility is enforced at the group level: a group's visibility setting
 * gates access to all fields within it. Per-entry overrides are stored in
 * entry_visibility and respected inside get_profile() when present.
 *
 * Repeater groups store multiple indexed entries (entry_index > 0 allowed).
 * Flat groups always use entry_index = 0 and are also denormalised to usermeta
 * (bn_field_{key}) for fast WP_User_Query filtering in the member directory.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

/**
 * Handles profile groups, custom profile fields, and user profile reads/writes.
 */
class ProfileService {

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_profiles';

	/**
	 * Usermeta prefix for the MEMBERS-tier search mirror.
	 *
	 * Deliberately a different key from the public `bn_field_` mirror rather than a flag on the
	 * same one: the anonymous search path never reads this prefix, so a value visible only to
	 * members cannot leak into a public result by getting a boolean check wrong somewhere.
	 *
	 * @var string
	 */
	public const MEMBERS_MIRROR_PREFIX = 'bn_mfield_';

	/**
	 * The basic_info fields the profile hero renders itself.
	 *
	 * Three places need this list and each used to hardcode its own copy: the
	 * profile view (which fetches them for the hero), the About panel (which skips
	 * them so they do not render twice), and ProfileNav (which decides whether the
	 * About tab has anything left to show). Adding a sixth hero field meant editing
	 * three files, and missing one made the field either duplicate or wrongly empty
	 * the About tab.
	 *
	 * @var string[]
	 */
	/**
	 * Identity fields the hero renders in their own designed spots — the headline
	 * tagline, the bio paragraph, and pronouns inline with the @handle. These are
	 * NOT part of the data-driven meta row; they are the fixed identity block, so
	 * they stay hardcoded by key. All three are system fields (is_system=1, set in
	 * Installer::converge_profile_schema) precisely because they are referenced by
	 * name here: a template may hardcode a field key ONLY when the field is
	 * guaranteed to exist. The About panel skips these too, so they never render
	 * twice.
	 *
	 * @var string[]
	 */
	public const HERO_IDENTITY_FIELDS = array( 'headline', 'bio', 'pronouns' );

	/**
	 * Field keys the profile hero renders in its META ROW, in order.
	 *
	 * Data-driven from the `show_in_header` flag (in `sort_order`) instead of a
	 * hardcoded key list, so a site owner controls which fields the header shows
	 * and in what order — add/remove/reorder in the field admin. The installer
	 * seeds it on `location` + `website` (the row the hero always showed), so the
	 * default header is unchanged. Result is filterable for developers.
	 *
	 * @return string[] Field keys, in render order.
	 */
	public static function hero_meta_field_keys(): array {
		global $wpdb;
		// A handful of flagged fields on a small table; queried fresh rather than
		// memoised so a flag change (admin toggle) is reflected without a cache to
		// invalidate, and so tests see each state they set.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			"SELECT field_key FROM {$wpdb->prefix}bn_profile_fields WHERE show_in_header = 1 AND is_active = 1 ORDER BY sort_order ASC, id ASC"
		);
		$keys = array_values( array_map( 'strval', (array) $rows ) );

		/**
		 * The profile-hero meta-row field keys, in render order.
		 *
		 * @since 1.1.6
		 *
		 * @param string[] $keys Field keys flagged show_in_header, in sort_order.
		 */
		return (array) apply_filters( 'buddynext_profile_hero_fields', $keys );
	}

	/**
	 * Every field key the hero renders — the identity fields plus the meta row.
	 *
	 * The About panel and ProfileNav read this to skip whatever the hero already
	 * shows, so a field never renders in both places and the About tab is hidden
	 * only when nothing is left for it.
	 *
	 * @return string[] Field keys.
	 */
	public static function hero_field_keys(): array {
		return array_values( array_unique( array_merge( self::HERO_IDENTITY_FIELDS, self::hero_meta_field_keys() ) ) );
	}


	/**
	 * Cache TTL in seconds (10 minutes).
	 */
	private const CACHE_TTL = 600;

	/**
	 * Completion score cache TTL in seconds (5 minutes).
	 */
	private const COMPLETION_CACHE_TTL = 300;

	/**
	 * Rows deleted per bn_profile_values purge batch (§4.3 batched purge).
	 *
	 * Sized so a single DELETE stays a short, index-backed (field_idx) operation
	 * that never stalls concurrent profile saves at 100k members.
	 */
	private const VALUE_PURGE_BATCH = 500;

	/**
	 * Members processed per search-mirror rebuild batch.
	 *
	 * A field's searchable/visibility flip has to touch every member who holds a
	 * value for it — usermeta mirror write + bn_search_index rebuild. At 100k
	 * members that is not a single-request job, so rebuild_field_mirror() walks
	 * the value rows in keyset batches of this size and re-enqueues itself.
	 */
	private const MIRROR_REBUILD_BATCH = 200;

	/**
	 * Option key prefix for the rebuild_field_mirror() keyset cursor.
	 *
	 * Stores the last user_id processed for a field so the next batch resumes
	 * where the previous one stopped. Deleted when the rebuild completes.
	 */
	private const MIRROR_CURSOR_OPTION = 'bn_field_mirror_cursor_';

	/**
	 * Return all profile groups with their nested field definitions.
	 *
	 * Return shape:
	 * [
	 *   [
	 *     'id'         => 1,
	 *     'group_key'  => 'basic_info',
	 *     'label'      => 'Basic Info',
	 *     'type'       => 'flat',
	 *     'visibility' => 'public',
	 *     'sort_order' => 1,
	 *     'fields'     => [ [...], ... ],
	 *   ],
	 *   ...
	 * ]
	 *
	 * Fields an owner turned Off (is_active = 0) are left out, because every
	 * member-facing caller must behave as if they do not exist. Only the screens
	 * that manage definitions pass $include_inactive, so an owner can turn a field
	 * back On.
	 *
	 * @param bool $include_inactive Include fields the owner turned Off.
	 * @return array[]
	 */
	public function get_fields( bool $include_inactive = false ): array {
		$cached = wp_cache_get( 'all_fields', self::CACHE_GROUP );

		if ( false !== $cached ) {
			// Filters layer on top of the CACHED rows too, not just freshly-read
			// ones. What is cached is the DB tree; code-registered fields are not in
			// it and never should be, because they belong to whichever plugins are
			// loaded right now.
			//
			// Returning the raw cache here dropped every code-registered field after
			// the first call in a request, which made the whole programmatic field
			// API unusable. Worse than unusable, in one case: registration resolves
			// its requirements three times per submission (missing(), validate_data(),
			// save_fields()), so a registered field RENDERED on the signup form from
			// the first call and was then validated against a field list that no
			// longer contained it - the visitor answered a question and the answer
			// was silently discarded. With a persistent object cache the field
			// vanished from the form entirely once the cache was primed, reappearing
			// for one request whenever the TTL lapsed.
			//
			// filter_fields()'s own docblock already stated this contract - "Runs on
			// every call ... so a plugin loading/unloading is reflected immediately" -
			// and only this branch disagreed with it.
			return $this->active_only( $this->filter_fields( (array) $cached ), $include_inactive );
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT
				g.id           AS group_id,
				g.group_key,
				g.label        AS group_label,
				g.type         AS group_type,
				g.visibility   AS group_visibility,
				g.is_system    AS group_is_system,
				g.sort_order   AS group_sort_order,
				g.type_restriction AS group_type_restriction,
				g.intro        AS group_intro,
				f.id           AS field_id,
				f.field_key,
				f.label        AS field_label,
				f.type         AS field_type,
				f.options,
				f.description,
				f.placeholder,
				f.width,
				f.is_required,
				f.is_searchable,
				f.show_on_register,
				f.show_in_header,
				f.is_system    AS field_is_system,
				f.is_active    AS field_is_active,
				f.visibility   AS field_visibility,
				f.sort_order   AS field_sort_order
			FROM {$wpdb->prefix}bn_profile_groups g
			LEFT JOIN {$wpdb->prefix}bn_profile_fields f ON f.group_id = g.id
			ORDER BY g.sort_order ASC, g.id ASC, f.sort_order ASC, f.id ASC",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// A failed read (a request racing a schema upgrade) is never cached: the next request reads again.
		$read_failed = null === $rows || '' !== $wpdb->last_error;
		$groups      = array();

		foreach ( (array) $rows as $row ) {
			$gid = (int) $row['group_id'];

			if ( ! isset( $groups[ $gid ] ) ) {
				$groups[ $gid ] = array(
					'id'               => $gid,
					'group_key'        => $row['group_key'],
					'label'            => $row['group_label'],
					'type'             => $row['group_type'],
					'visibility'       => $row['group_visibility'],
					'is_system'        => (bool) $row['group_is_system'],
					'sort_order'       => (int) $row['group_sort_order'],
					'type_restriction' => isset( $row['group_type_restriction'] ) ? (string) $row['group_type_restriction'] : '',
					'intro'            => (string) ( $row['group_intro'] ?? '' ),
					'fields'           => array(),
				);
			}

			if ( null !== $row['field_id'] ) {
				$groups[ $gid ]['fields'][] = array(
					'id'               => (int) $row['field_id'],
					'group_id'         => $gid,
					'field_key'        => $row['field_key'],
					'label'            => $row['field_label'],
					'type'             => $row['field_type'],
					'options'          => isset( $row['options'] ) ? json_decode( $row['options'], true ) : null,
					'description'      => (string) ( $row['description'] ?? '' ),
					'placeholder'      => (string) ( $row['placeholder'] ?? '' ),
					'width'            => FieldType::sanitize_width( $row['width'] ?? 'auto' ),
					'is_required'      => (bool) $row['is_required'],
					'is_searchable'    => (bool) $row['is_searchable'],
					'show_on_register' => (bool) ( $row['show_on_register'] ?? false ),
					'show_in_header'   => (bool) ( $row['show_in_header'] ?? false ),
					'is_system'        => (bool) ( $row['field_is_system'] ?? false ),
					'is_active'        => (bool) ( $row['field_is_active'] ?? true ),
					'visibility'       => $row['field_visibility'] ?? 'public',
					'sort_order'       => (int) $row['field_sort_order'],
				);
			}
		}

		$result = array_values( $groups );

		if ( ! $read_failed ) {
			wp_cache_set( 'all_fields', $result, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $this->active_only( $this->filter_fields( $result ), $include_inactive );
	}

	/**
	 * Drop the fields an owner turned Off from a group tree.
	 *
	 * @param array<int, array<string, mixed>> $groups           Normalized group tree.
	 * @param bool                             $include_inactive Keep Off fields.
	 * @return array<int, array<string, mixed>>
	 */
	private function active_only( array $groups, bool $include_inactive ): array {
		if ( $include_inactive ) {
			return $groups;
		}
		$hidden = array_flip( $this->hidden_field_ids() );
		foreach ( $groups as $gi => $group ) {
			$groups[ $gi ]['fields'] = array_values(
				array_filter(
					(array) ( $group['fields'] ?? array() ),
					static fn( array $f ): bool => ! empty( $f['is_active'] ) && ! isset( $hidden[ (int) ( $f['id'] ?? 0 ) ] )
				)
			);
		}
		return $groups;
	}

	/**
	 * Fields that are On but hidden from every member for a definition-level reason
	 * an add-on owns (Pro: a conditional field whose controlling field is Off).
	 * Every reader that leaves Off fields out leaves these out too; admin reads
	 * (get_fields( true )) keep them. Stored answers are never touched.
	 *
	 * @return int[] Field ids.
	 */
	public function hidden_field_ids(): array {
		/**
		 * Filters the ids of On fields hidden from every member, the same way Off fields are.
		 *
		 * @since 1.3.1
		 *
		 * @param int[]                            $ids    Field ids.
		 * @param array<int, array<string, mixed>> $groups Full field tree, Off fields included.
		 */
		return array_map( 'intval', (array) apply_filters( 'buddynext_profile_hidden_field_ids', array(), $this->get_fields( true ) ) );
	}

	/**
	 * Whether the owner turned this field Off.
	 *
	 * False for a field that does not exist, so a reader keyed on a field that was
	 * deleted keeps the behaviour it had before Off existed.
	 *
	 * @param string $field_key Field key.
	 * @return bool
	 */
	public function field_is_off( string $field_key ): bool {
		foreach ( $this->get_fields( true ) as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( (string) ( $field['field_key'] ?? '' ) === $field_key ) {
					return empty( $field['is_active'] ) || in_array( (int) ( $field['id'] ?? 0 ), $this->hidden_field_ids(), true );
				}
			}
		}
		return false;
	}

	/**
	 * Apply the runtime field-registration filter to the DB-derived group tree.
	 *
	 * Lets addons inject virtual groups/fields in code (no DB write) via
	 * `buddynext_profile_fields`. Runs on every call — the DB rows are what get
	 * cached, filters layer on top so a plugin loading/unloading is reflected
	 * immediately. Every injected field is normalized so a malformed filter
	 * cannot break the editor or the signup form.
	 *
	 * @param array<int, array<string, mixed>> $groups DB-derived group tree.
	 * @return array<int, array<string, mixed>>
	 */
	private function filter_fields( array $groups ): array {
		/**
		 * Filter the full profile group + field tree.
		 *
		 * Each group is an array with a `fields` array. Addons may add groups or
		 * push fields onto an existing group's `fields`. See
		 * normalize_field_row() for the per-field shape that is enforced.
		 *
		 * @param array<int, array<string, mixed>> $groups Group tree (each with a `fields` list).
		 */
		$groups = (array) apply_filters( 'buddynext_profile_fields', $groups );

		// Normalize every field row so downstream code (editor, signup, save) can
		// trust the shape regardless of what a third-party filter supplied.
		foreach ( $groups as $gi => $group ) {
			if ( ! is_array( $group ) ) {
				unset( $groups[ $gi ] );
				continue;
			}
			$fields = isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : array();
			$clean  = array();
			foreach ( $fields as $field ) {
				$norm = $this->normalize_field_row( is_array( $field ) ? $field : array(), (int) ( $group['id'] ?? 0 ) );
				if ( null !== $norm ) {
					$clean[] = $norm;
				}
			}
			$groups[ $gi ]['fields'] = $clean;
		}

		return array_values( $groups );
	}

	/**
	 * Coerce a field row to the canonical shape. Returns null when the row lacks
	 * the minimum identity (a field_key + label), so a broken filter entry is
	 * dropped rather than rendered.
	 *
	 * @param array<string, mixed> $field    Raw field row (DB- or filter-sourced).
	 * @param int                  $group_id Owning group id.
	 * @return array<string, mixed>|null
	 */
	private function normalize_field_row( array $field, int $group_id ): ?array {
		// Accept 'key' as an alias for 'field_key': buddynext_register_member_field()/
		// buddynext_register_profile_field() register with 'key', and without this every
		// code-registered field was silently dropped here (no field_key -> null), so it
		// never reached get_fields() and the save path could not persist it.
		$field_key = sanitize_key( (string) ( $field['field_key'] ?? $field['key'] ?? '' ) );
		$label     = sanitize_text_field( (string) ( $field['label'] ?? '' ) );
		if ( '' === $field_key || '' === $label ) {
			return null;
		}

		$visibility = (string) ( $field['visibility'] ?? 'public' );
		if ( ! in_array( $visibility, array( 'public', 'members', 'followers', 'connections', 'private' ), true ) ) {
			$visibility = 'public';
		}

		return array(
			'id'               => (int) ( $field['id'] ?? 0 ),
			'group_id'         => (int) ( $field['group_id'] ?? $group_id ),
			'field_key'        => $field_key,
			'label'            => $label,
			'type'             => sanitize_key( (string) ( $field['type'] ?? 'text' ) ),
			'options'          => $field['options'] ?? null,
			'description'      => sanitize_text_field( (string) ( $field['description'] ?? '' ) ),
			'placeholder'      => sanitize_text_field( (string) ( $field['placeholder'] ?? '' ) ),
			'width'            => FieldType::sanitize_width( $field['width'] ?? 'auto' ),
			'is_required'      => ! empty( $field['is_required'] ),
			'is_searchable'    => ! empty( $field['is_searchable'] ),
			'show_on_register' => ! empty( $field['show_on_register'] ),
			'show_in_header'   => ! empty( $field['show_in_header'] ),
			'is_system'        => ! empty( $field['is_system'] ),
			// A code-registered field carries no flag: it is On.
			'is_active'        => ! array_key_exists( 'is_active', $field ) || ! empty( $field['is_active'] ),
			'visibility'       => $visibility,
			'sort_order'       => (int) ( $field['sort_order'] ?? 0 ),
			'is_virtual'       => empty( $field['id'] ),
		);
	}

	/**
	 * Return the flat fields an owner has opted into the registration form,
	 * each decorated with its group_key, ordered by group then field sort order.
	 *
	 * Repeater-group fields are excluded — a signup form is single-entry by
	 * nature, so multi-entry groups never surface there.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_registration_fields(): array {
		$reg = array();
		foreach ( $this->get_fields() as $group ) {
			if ( 'repeater' === ( $group['type'] ?? '' ) ) {
				continue;
			}
			// G2: a member-type-restricted group never surfaces at registration —
			// a registrant has no member type yet, so its fields don't exist for
			// them (per-member-type profiles enrich AFTER the type is assigned).
			if ( '' !== (string) ( $group['type_restriction'] ?? '' ) ) {
				continue;
			}
			foreach ( $group['fields'] as $field ) {
				if ( empty( $field['show_on_register'] ) ) {
					continue;
				}
				$field['group_key'] = $group['group_key'] ?? '';
				// The group's title and intro, shown above its first field on the sign-up form.
				$field['group_label'] = (string) ( $group['label'] ?? '' );
				$field['group_intro'] = (string) ( $group['intro'] ?? '' );
				// Needed by field_applies_to_user(): a system group is never
				// lockable, so its fields must stay writable whatever a plan says.
				$field['group_is_system'] = ! empty( $group['is_system'] );
				$reg[]                    = $field;
			}
		}

		return $reg;
	}

	/**
	 * Return all profile group definitions without nested fields.
	 *
	 * Used by admin UI to list and manage groups.
	 *
	 * @return array[]
	 */
	public function get_groups(): array {
		$cached = wp_cache_get( 'all_groups', self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (array) $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT id, group_key, label, type, visibility, is_system, sort_order, type_restriction, intro
			 FROM {$wpdb->prefix}bn_profile_groups
			 ORDER BY sort_order ASC, id ASC",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$groups = array_map(
			static function ( array $row ): array {
				return array(
					'id'               => (int) $row['id'],
					'group_key'        => $row['group_key'],
					'label'            => $row['label'],
					'type'             => $row['type'],
					'visibility'       => $row['visibility'],
					'is_system'        => (bool) $row['is_system'],
					'sort_order'       => (int) $row['sort_order'],
					'type_restriction' => isset( $row['type_restriction'] ) ? (string) $row['type_restriction'] : '',
					'intro'            => (string) ( $row['intro'] ?? '' ),
				);
			},
			(array) $rows
		);

		wp_cache_set( 'all_groups', $groups, self::CACHE_GROUP, self::CACHE_TTL );

		/**
		 * Filter the profile group list (no fields). Lets addons register a
		 * virtual group in code. Runs on every call so it layers on top of the
		 * cached DB rows. The richer group+field tree is filterable via
		 * `buddynext_profile_fields` in get_fields().
		 *
		 * @param array<int, array<string, mixed>> $groups Group rows.
		 */
		return (array) apply_filters( 'buddynext_profile_groups', $groups );
	}

	/**
	 * Flush the cached profile GROUP + FIELD definitions.
	 *
	 * The `all_groups` / `all_fields` entries cache the definition rows (label,
	 * visibility, type_restriction, …). Any service that mutates those rows from
	 * outside this class — e.g. MemberTypeService rewriting
	 * bn_profile_groups.type_restriction when a member type is renamed or deleted
	 * — must call this, or the definitions stay stale until the TTL expires and
	 * the change is invisible to every read path (get_groups / get_fields /
	 * get_profile / get_registration_fields).
	 *
	 * @return void
	 */
	public static function flush_definition_cache(): void {
		wp_cache_delete( 'all_groups', self::CACHE_GROUP );
		wp_cache_delete( 'all_fields', self::CACHE_GROUP );
		// Cached profiles and completion scores were built from the old definitions;
		// their keys carry this stamp, so they are skipped from now on.
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Stamp of the last field-definition change, part of every per-member cache key
	 * built from field definitions (here and in the interest readers).
	 *
	 * @return string
	 */
	public static function definitions_stamp(): string {
		return (string) wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Resolve a field's key by its numeric id. Empty string when not found.
	 *
	 * Lets extensions (e.g. Pro advanced field types) map a field id to its key
	 * without querying bn_profile_fields directly.
	 *
	 * @param int $field_id Field id.
	 * @return string
	 */
	public function get_field_key( int $field_id ): string {
		if ( $field_id <= 0 ) {
			return '';
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT field_key FROM {$wpdb->prefix}bn_profile_fields WHERE id = %d", $field_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Fetch one profile group row straight from the table.
	 *
	 * Unfiltered DB truth (no virtual/registered-field layer): the admin field
	 * builder needs the stored row before an edit/delete, which the cached,
	 * filtered get_groups() view cannot give. Null when absent.
	 *
	 * @param int $id Profile group id.
	 * @return array<string,mixed>|null
	 */
	public function get_group( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, group_key, label, type, visibility, is_system, sort_order, type_restriction, intro FROM {$wpdb->prefix}bn_profile_groups WHERE id = %d", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch one profile field row straight from the table.
	 *
	 * Unfiltered DB truth — used where the admin needs a field's stored type,
	 * group or label before an edit/delete, which the cached/filtered get_fields()
	 * view cannot give. Null when absent.
	 *
	 * @param int $id Profile field id.
	 * @return array<string,mixed>|null
	 */
	public function get_field( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, group_id, field_key, label, type, options, description, placeholder, width, is_required, is_searchable, show_on_register, show_in_header, is_system, visibility, sort_order FROM {$wpdb->prefix}bn_profile_fields WHERE id = %d", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Ids of every field in a group.
	 *
	 * @param int $group_id Profile group id.
	 * @return int[]
	 */
	public function field_ids_in_group( int $group_id ): array {
		if ( $group_id <= 0 ) {
			return array();
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_profile_fields WHERE group_id = %d", $group_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The next free sort_order for a field appended to a group (MAX + 1, or 0 for
	 * an empty group).
	 *
	 * @param int $group_id Profile group id.
	 * @return int
	 */
	public function next_field_sort_order( int $group_id ): int {
		if ( $group_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$max = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COALESCE(MAX(sort_order), -1) FROM {$wpdb->prefix}bn_profile_fields WHERE group_id = %d", $group_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $max + 1;
	}

	/**
	 * A table-wide unique field_key derived from a base key.
	 *
	 * The field_key column is UNIQUE, but labels repeat (a "Level" field in
	 * several groups), so a colliding base gets a numeric suffix (_2, _3 …) until
	 * it is free. This hands create_field() a key its INSERT lands rather than
	 * IGNORE-ing into a silent no-op.
	 *
	 * @param string $base_key Candidate key (sanitised again here).
	 * @return string Free key (the base itself when already unique); '' for an empty base.
	 */
	public function unique_field_key( string $base_key ): string {
		$base_key = sanitize_key( $base_key );
		if ( '' === $base_key ) {
			return '';
		}

		global $wpdb;
		$key    = $base_key;
		$suffix = 2;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		while ( (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_profile_fields WHERE field_key = %s", $key )
		) > 0 ) {
			$key = $base_key . '_' . $suffix;
			++$suffix;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $key;
	}

	/**
	 * Create a new profile group.
	 *
	 * @param array $data Group data: group_key, label, type, visibility, sort_order, intro.
	 * @return int Inserted group ID.
	 */
	public function create_group( array $data ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_profile_groups',
			array(
				'group_key'  => sanitize_key( $data['group_key'] ),
				'label'      => sanitize_text_field( $data['label'] ),
				'type'       => $data['type'] ?? 'flat',
				'visibility' => $data['visibility'] ?? 'public',
				'is_system'  => 0,
				'sort_order' => (int) ( $data['sort_order'] ?? 0 ),
				'intro'      => sanitize_textarea_field( (string) ( $data['intro'] ?? '' ) ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();

		return (int) $wpdb->insert_id;
	}

	/**
	 * Create a new profile field definition.
	 *
	 * Accepts either group_id (int) or group_name (string). When group_name is
	 * provided, the group is looked up by group_key and created on-the-fly if it
	 * does not yet exist.
	 *
	 * @param array $data Field data: group_id|group_name, field_key, label, type,
	 *                    options, description, placeholder, is_required,
	 *                    is_searchable, visibility, sort_order, width (auto|half|full).
	 * @return int Inserted field ID.
	 */
	public function create_field( array $data ): int {
		global $wpdb;

		// Resolve group_id from group_name when not supplied directly.
		$group_id = (int) ( $data['group_id'] ?? 0 );
		if ( $group_id <= 0 && isset( $data['group_name'] ) ) {
			$group_key = sanitize_key( (string) $data['group_name'] );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$group_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_profile_groups WHERE group_key = %s",
					$group_key
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);
			if ( ! $group_id ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert(
					$wpdb->prefix . 'bn_profile_groups',
					array(
						'group_key'  => $group_key,
						'label'      => ucwords( str_replace( '_', ' ', $group_key ) ),
						'type'       => 'flat',
						'visibility' => 'public',
						'is_system'  => 0,
						'sort_order' => 0,
					),
					array( '%s', '%s', '%s', '%s', '%d', '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$group_id = (int) $wpdb->insert_id;

				// A group was auto-created — bust the groups cache too, otherwise
				// get_groups() serves the pre-create list until the TTL expires and
				// the new group/field appears to be missing.
				wp_cache_delete( 'all_groups', self::CACHE_GROUP );
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$field_key = sanitize_key( (string) ( $data['field_key'] ?? '' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}bn_profile_fields
					(group_id, field_key, label, type, options, description, placeholder, is_required, is_searchable, show_on_register, show_in_header, is_active, visibility, sort_order, width)
				 VALUES (%d, %s, %s, %s, %s, %s, %s, %d, %d, %d, %d, %d, %s, %d, %s)",
				$group_id,
				$field_key,
				sanitize_text_field( (string) ( $data['label'] ?? '' ) ),
				$data['type'] ?? 'text',
				wp_json_encode( $data['options'] ?? null ),
				sanitize_text_field( (string) ( $data['description'] ?? '' ) ),
				sanitize_text_field( (string) ( $data['placeholder'] ?? '' ) ),
				(int) ( $data['is_required'] ?? 0 ),
				(int) ( $data['is_searchable'] ?? 0 ),
				(int) ( $data['show_on_register'] ?? 0 ),
				(int) ( $data['show_in_header'] ?? 0 ),
				(int) ( $data['is_active'] ?? 1 ),
				// A new field is members-only unless the caller says otherwise. The
				// admin form preselects the same value, so the default is the same
				// whether a field is created through the screen, the REST route, an
				// import or WP-CLI - a default that only lives in a form is not a
				// default. Field visibility is the value's starting point, not a
				// floor, so the member can still publish it.
				$data['visibility'] ?? 'members',
				(int) ( $data['sort_order'] ?? 0 ),
				FieldType::sanitize_width( $data['width'] ?? 'auto' )
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		// If INSERT IGNORE skipped due to a duplicate key, fetch the existing ID.
		$field_id = (int) $wpdb->insert_id;
		if ( ! $field_id ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$field_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_profile_fields WHERE field_key = %s",
					$field_key
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		self::flush_definition_cache();

		return $field_id;
	}

	/**
	 * Collect every free-text value from a save_profile payload into one string for a
	 * single auto-moderation scan. Skips visibility markers and non-strings.
	 *
	 * @param array<string,mixed> $data   Submitted profile data (flat and/or repeater).
	 * @param array<string,mixed> $stored Values to leave out, keyed by their comparable text.
	 * @return string
	 */
	private static function collect_text_values( array $data, array $stored = array() ): string {
		$parts = array();
		array_walk_recursive(
			$data,
			static function ( $value, $key ) use ( &$parts, $stored ): void {
				if ( '_visibility' === $key ) {
					return;
				}
				if ( is_string( $value ) && '' !== trim( $value ) && ! isset( $stored[ self::comparable_text( $value ) ] ) ) {
					$parts[] = $value;
				}
			}
		);
		return implode( "\n", $parts );
	}

	/**
	 * One form for a submitted and a stored value: a form post sends CRLF, and sanitising stores "<" as "&lt;".
	 *
	 * @param mixed $value Submitted or stored value.
	 * @return string
	 */
	private static function comparable_text( $value ): string {
		return trim( str_replace( array( "\r\n", '&lt;' ), array( "\n", '<' ), (string) $value ) );
	}

	/**
	 * The submitted text that is not on the profile yet.
	 *
	 * The edit form sends every field on each save, so this tells new wording from
	 * wording a moderator may already have reviewed.
	 *
	 * @param array<string,mixed> $data    Submitted profile data.
	 * @param int                 $user_id Member being saved.
	 * @return string
	 */
	private static function changed_text( array $data, int $user_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = (array) $wpdb->get_col( $wpdb->prepare( "SELECT value FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d", $user_id ) );
		foreach ( (array) get_user_meta( $user_id ) as $meta_key => $values ) {
			// Fields an add-on registers in code are stored here only.
			if ( str_starts_with( (string) $meta_key, 'bn_field_' ) ) {
				$stored = array_merge( $stored, $values );
			}
		}
		$stored[] = Handle::current( $user_id );

		return self::collect_text_values( $data, array_flip( array_map( array( self::class, 'comparable_text' ), $stored ) ) );
	}

	/**
	 * Run a member's name or username through the content rules, as every other profile text is.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $user_id Member; 0 before the account exists, when nobody can be reported yet.
	 * @param string $name    New name or username.
	 * @param string $current The one they have now: keeping it is not checked again.
	 * @return true|\WP_Error The refusal to show; a flagged name is allowed and the member reported for review.
	 */
	public static function check_name( int $user_id, string $name, string $current = '' ): bool|\WP_Error {
		if ( '' === trim( $name ) || $name === $current ) {
			return true;
		}
		$verdict = buddynext_service( 'safeguard' )->check_content( $name, '', $user_id, 0, 'create', 'profile' );
		if ( ! \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $verdict ) ) {
			return is_wp_error( $verdict ) ? $verdict : true;
		}
		\BuddyNext\Moderation\ModerationService::auto_flag(
			'user',
			$user_id,
			\BuddyNext\Moderation\SafeguardService::flag_reason( $verdict ),
			0,
			\BuddyNext\Moderation\SafeguardService::report_reason( $verdict )
		);

		return true;
	}

	/**
	 * Turn a save_profile() rejection into a field => message map a form can paint
	 * as inline errors.
	 *
	 * `save_profile()` rejects a write in two shapes:
	 *
	 *   1. Per-field failures (required / sanitise / validate). The WP_Error data
	 *      already carries a `fields` map — return it untouched.
	 *   2. The moderation safeguard (banned word, blocked link, blocked hashtag).
	 *      That check runs once over the JOINED text of every submitted value, so
	 *      the WP_Error has no field attribution at all. An unattributed rejection
	 *      leaves the person with a red notice and no idea WHICH field to fix — a
	 *      different dead end. So the same safeguard is re-run per submitted value
	 *      (only on this already-failing path) to name the offending field(s).
	 *
	 * An empty map is a valid outcome (the caller still shows the WP_Error's own
	 * message alongside it); it is never a claim that the save succeeded.
	 *
	 * Lives on the service, not on a controller, because it is the counterpart to
	 * `save_profile()`'s error contract and EVERY caller of that method needs it —
	 * the REST endpoints, the admin member editor, onboarding. It was private on
	 * ProfileController, which is why the admin editor had nothing to call and
	 * reported success instead.
	 *
	 * @since 1.1.5
	 *
	 * @param \WP_Error            $error   The WP_Error returned by save_profile().
	 * @param array<string, mixed> $data    The payload that was submitted (post-sanitisation).
	 * @param int                  $user_id User whose profile was being saved.
	 * @return array<string, string> Field-keyed error messages (possibly empty).
	 */
	public function map_save_error_to_fields( \WP_Error $error, array $data, int $user_id ): array {
		$error_data = (array) $error->get_error_data();
		$fields     = ( isset( $error_data['fields'] ) && is_array( $error_data['fields'] ) )
			? array_map( 'strval', $error_data['fields'] )
			: array();

		if ( ! empty( $fields ) ) {
			return $fields;
		}

		$guard = function_exists( 'buddynext_service' ) ? buddynext_service( 'safeguard' ) : null;
		if ( ! is_object( $guard ) || ! method_exists( $guard, 'check_content' ) ) {
			return array();
		}

		$message = (string) $error->get_error_message();
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			if ( is_wp_error( $guard->check_content( $value, '', $user_id, 0, 'create', 'profile field' ) ) ) {
				$fields[ (string) $key ] = $message;
			}
		}

		return $fields;
	}

	/**
	 * Field errors for submitted values longer than their field's cap.
	 *
	 * A value already stored over the cap passes while it is unchanged: the edit
	 * form submits every field, so refusing it would stop a member with an older
	 * long bio from saving anything else on the page.
	 *
	 * @param int                  $user_id User being saved; 0 when there is no account yet.
	 * @param array<string, mixed> $data    Submitted field_key => value pairs.
	 * @return array<string, string> field_key => message.
	 */
	public function text_cap_errors( int $user_id, array $data ): array {
		global $wpdb;

		$errors = array();
		foreach ( $this->get_flat_fields() as $field ) {
			$key = (string) ( $field['field_key'] ?? '' );
			$cap = \BuddyNext\Profile\FieldType::text_cap( $field );
			if ( 0 === $cap || ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) ) {
				continue;
			}

			$value = \BuddyNext\Profile\FieldType::sanitize( $field, $data[ $key ] );
			if ( ! is_string( $value ) ) {
				continue;
			}

			// A form post sends CRLF where the textarea and its maxlength count LF.
			$value = str_replace( "\r\n", "\n", $value );
			if ( mb_strlen( str_replace( '&lt;', '<', $value ) ) <= $cap ) {
				continue;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$stored = $user_id > 0 ? (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT value FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id = %d AND entry_index = 0",
					$user_id,
					(int) $field['id']
				)
			) : '';
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$stored = \BuddyNext\Profile\FieldType::sanitize( $field, $stored );

			if ( is_string( $stored ) && str_replace( "\r\n", "\n", $stored ) === $value ) {
				continue;
			}

			$errors[ $key ] = sprintf(
				/* translators: 1: field label, 2: maximum number of characters. */
				__( '%1$s can be at most %2$s characters.', 'buddynext' ),
				(string) ( $field['label'] ?? $key ),
				number_format_i18n( $cap )
			);
		}

		return $errors;
	}

	/**
	 * Save profile field values for a user.
	 *
	 * Flat fields: keyed directly as field_key => value.
	 * Repeater fields: keyed as group_key[n][field_key] and optionally
	 *   group_key[n][_visibility] for per-entry visibility override.
	 *
	 * Only writes values for field_keys that exist in bn_profile_fields.
	 * Unknown keys are silently ignored (no mass-assignment risk).
	 * Flat + searchable fields are additionally denormalised to usermeta
	 * as bn_field_{key} for fast WP_User_Query filtering.
	 *
	 * Field values that fail sanitisation or the
	 * `buddynext_profile_field_validate` filter are skipped (valid fields still
	 * persist) and recorded; if any field was rejected the method returns a
	 * WP_Error('profile_fields_invalid') carrying a `fields` => message map so
	 * callers (e.g. the admin editor) can surface inline errors instead of
	 * silently reporting success. The user-facing PUT /me/profile endpoint
	 * validates upfront and returns a 422 before reaching this path.
	 *
	 * @param int   $user_id User whose profile to update.
	 * @param array $data    Flat and/or repeater field data.
	 * @return true|\WP_Error True when every submitted field saved; WP_Error
	 *                        (data['fields'] = field => message) when one or more
	 *                        values were rejected.
	 */
	public function save_profile( int $user_id, array $data ): bool|\WP_Error {
		global $wpdb;

		// Auto-moderation: scan every free-text value so banned words / links
		// can't be planted in a bio or custom field. Posts and comments run the same
		// safeguard; profile fields previously did not. One check over the joined text
		// keeps it to a single evaluation before any DB write.
		$bn_flag_reason = '';
		$bn_flag_is_new = true;

		if ( function_exists( 'buddynext_service' ) ) {
			$profile_text = self::collect_text_values( $data );
			if ( '' !== $profile_text ) {
				$guard = buddynext_service( 'safeguard' );
				if ( is_object( $guard ) && method_exists( $guard, 'check_content' ) ) {
					$verdict = $guard->check_content( $profile_text, '', $user_id, 0, 'create', 'profile' );

					// A flag saves the profile and reports the member for review; only
					// a hard block refuses the save. This returned the WP_Error for both
					// outcomes, so a severity=flag rule locked the member out of editing
					// their own profile with no way to see why.
					if ( \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $verdict ) ) {
						$bn_flag_reason = \BuddyNext\Moderation\SafeguardService::flag_reason( $verdict );
						$changed        = self::changed_text( $data, $user_id );
						$verdict        = '' !== $changed ? $guard->check_content( $changed, '', $user_id, 0, 'create', 'profile' ) : true;
						$bn_flag_is_new = is_wp_error( $verdict );

						// An older flagged word must not hide a block on the new text.
						if ( $bn_flag_is_new ) {
							if ( ! \BuddyNext\Moderation\SafeguardService::is_flag_verdict( $verdict ) ) {
								return $verdict;
							}
							$bn_flag_reason = \BuddyNext\Moderation\SafeguardService::flag_reason( $verdict );
						}
					} elseif ( is_wp_error( $verdict ) ) {
						return $verdict;
					}
				}
			}
		}

		$flat_fields     = $this->get_flat_fields();
		$field_by_key    = array_column( $flat_fields, null, 'field_key' );
		$all_flat_fields = null;

		// Layer in code-registered (virtual) fields. get_flat_fields() is a DB-only
		// query, so without this a buddynext_register_member_field() value can't be
		// saved — the flat loop below skips any submitted key not in $field_by_key, and
		// the virtual branch (field id 0) then writes it to bn_field_{key}.
		foreach ( $this->get_fields() as $vgroup ) {
			foreach ( (array) ( $vgroup['fields'] ?? array() ) as $vfield ) {
				$vkey = (string) ( $vfield['field_key'] ?? '' );
				if ( ! empty( $vfield['is_virtual'] ) && '' !== $vkey && ! isset( $field_by_key[ $vkey ] ) ) {
					$field_by_key[ $vkey ] = $vfield;
				}
			}
		}

		// Accumulate per-field rejection messages so the method can report an
		// honest result instead of always claiming success.
		$field_errors = $this->text_cap_errors( $user_id, $data );

		// ATOMICITY: every write below is DEFERRED into this queue and executed
		// only after the whole submission has validated. Nothing this method
		// touches reaches the database until the gate after the loop.
		//
		// It used to write field-by-field and merely accumulate $field_errors, so a
		// rejection on the fifth field left the first four persisted while the
		// caller was handed a WP_Error — which every caller renders as "save
		// failed". The member (or the admin editing them) was told nothing saved
		// while half their edit was already live, then re-edited from a state that
		// no longer matched the database. That is the one answer a save must never
		// give.
		//
		// A DB transaction was rejected as the fix: the loop also calls
		// update_user_meta() and do_action(), and a ROLLBACK cannot un-populate the
		// object cache those meta writes prime (on a site with persistent Redis the
		// wrong value would outlive the request) nor un-fire an action listeners
		// have already acted on. Deferring the writes has neither problem — on a
		// rejected save they simply never happen.
		//
		// Ordering is preserved: closures run in append order, so the sequence of
		// writes is identical to what the loop performed inline.

		// Deferred write operations, executed only after the whole payload validates.
		$pending_writes = array();

		// Repeater searchable sub-fields can't use the single-valued bn_field_{key}
		// mirror per-entry (each entry would clobber the last). Collect the public,
		// searchable values across ALL entries of a repeater sub-field here and
		// write one space-joined mirror after the loop — the same "join into one
		// mirror" contract flat multi-value fields already use, so directory LIKE
		// search can match a member by a value in any entry. Keyed by field_key;
		// presence of the key (even with an empty list) means "submitted → flush".
		$repeater_mirror = array();

		// Build a group_key => group metadata map for repeater detection.
		$group_by_key = array();
		foreach ( $this->get_fields() as $group ) {
			$group_by_key[ $group['group_key'] ] = $group;
		}

		foreach ( $data as $key => $value ) {
			// Repeater groups arrive keyed by group_key with an array of entry arrays.
			if ( isset( $group_by_key[ $key ] ) && 'repeater' === $group_by_key[ $key ]['type'] && is_array( $value ) ) {
				$group = $group_by_key[ $key ];

				foreach ( $value as $entry_index => $entry_data ) {
					if ( ! is_array( $entry_data ) ) {
						continue;
					}

					$entry_index = (int) $entry_index;

					foreach ( $entry_data as $field_key => $field_value ) {
						if ( '_visibility' === $field_key ) {
							continue;
						}

						if ( ! isset( $field_by_key[ $field_key ] ) ) {
							continue;
						}

						// Verify field belongs to this group.
						if ( (int) $field_by_key[ $field_key ]['group_id'] !== (int) $group['id'] ) {
							continue;
						}

						$field_id   = (int) $field_by_key[ $field_key ]['id'];
						$field_def  = $field_by_key[ $field_key ];
						$field_type = isset( $field_def['type'] ) ? (string) $field_def['type'] : 'text';

						// A3: route sanitisation through the field-type engine.
						$sanitized_val = \BuddyNext\Profile\FieldType::sanitize( $field_def, $field_value );

						if ( is_wp_error( $sanitized_val ) ) {
							$field_errors[ "{$key}[{$entry_index}][{$field_key}]" ] = $sanitized_val->get_error_message();
							continue;
						}

						$sanitized_val = (string) $sanitized_val;

						// G3: enforce is_required at the persistence layer. A required
						// sub-field submitted empty is rejected (the stored value is
						// never cleared) and reported in the error map — every caller
						// (REST, admin editor, onboarding) gets the same contract.
						//
						// Gated by the SAME predicate the flat branch uses: a sub-field
						// hidden by conditional logic, or in a group the member's type
						// excludes, is not theirs to fill and must not be required of them
						// (the conditional-hidden 422 + Zoho #40859 fixes, which had been
						// applied to flat fields only).
						if ( $this->required_rule_active( $field_def, $data, $user_id )
							&& ! empty( $field_def['is_required'] ) && '' === $sanitized_val ) {
							$field_errors[ "{$key}[{$entry_index}][{$field_key}]" ] = sprintf(
								/* translators: %s: field label. */
								__( '%s is required.', 'buddynext' ),
								(string) ( $field_def['label'] ?? $field_key )
							);
							continue;
						}

						/**
						 * Validate a profile-field value before persistence.
						 *
						 * Pro field types (e.g. location, file, number_advanced)
						 * hook here to enforce per-type rules — Free's default
						 * pass-through (true) allows the value through unchanged.
						 *
						 * @since 1.1.0
						 *
						 * @param true|\WP_Error       $result  True (pass) by default.
						 * @param string               $type    Field type slug.
						 * @param mixed                $value   Submitted raw value (sanitized).
						 * @param array<string, mixed> $field   Full field row from bn_profile_fields.
						 * @param int                  $user_id User being saved.
						 */
						$validation = apply_filters(
							'buddynext_profile_field_validate',
							true,
							$field_type,
							$sanitized_val,
							$field_def,
							$user_id
						);

						if ( is_wp_error( $validation ) ) {
							$field_errors[ "{$key}[{$entry_index}][{$field_key}]" ] = $validation->get_error_message();
							continue;
						}

						// A4: clamp the per-entry _visibility override to be
						// equal-or-more restrictive than the GROUP ceiling. Clamping to
						// the field would stop a member publishing a field whose default
						// is members-only, which is the whole point of the default.
						$chosen_visibility = isset( $entry_data['_visibility'] )
							? sanitize_key( (string) $entry_data['_visibility'] )
							: null;
						$entry_visibility  = $this->clamp_visibility(
							$chosen_visibility,
							(string) ( $field_def['group_visibility'] ?? 'public' )
						);

						$pending_writes[] = function () use ( $user_id, $field_id, $entry_index, $sanitized_val, $entry_visibility ): void {
							$this->upsert_value( $user_id, $field_id, $entry_index, $sanitized_val, $entry_visibility );
						};

						// Collect the value for the aggregated repeater mirror. Mark
						// the field as submitted (empty list) so a now-cleared field
						// gets its stale mirror deleted after the loop, then append
						// only public + searchable + text-type values.
						if ( ! isset( $repeater_mirror[ $field_key ] ) ) {
							$repeater_mirror[ $field_key ] = array(
								'field'  => $field_def,
								'values' => array(),
							);
						}
						$mirror_type = isset( $field_def['type'] ) ? (string) $field_def['type'] : 'text';
						if (
							! empty( $field_def['is_searchable'] )
							&& \BuddyNext\Profile\FieldType::is_text_searchable( $mirror_type )
							&& 'public' === $this->effective_visibility( $field_def, $entry_visibility )
							&& '' !== $sanitized_val
						) {
							$repeater_mirror[ $field_key ]['values'][] = $this->mirror_value( $field_def, $sanitized_val );
						}
					}
				}

				// Prune rows for entries the member removed. The client renumbers
				// surviving entries to 0..n-1 and always submits the group key when
				// its UI is on the page — an emptied group arrives as an empty
				// array — so any stored entry_index outside the submitted set
				// belongs to a deleted entry. Without this delete the removed
				// entry's rows survive the save: the entry reappears on reload,
				// and a middle delete leaves a stale duplicate at the top index.
				$submitted_indexes = array();
				foreach ( $value as $entry_index => $entry_data ) {
					if ( is_array( $entry_data ) ) {
						$submitted_indexes[] = (int) $entry_index;
					}
				}

				// Off sub-fields are pruned with their entry too: a removed entry is the
				// member's own delete, and an orphan left at that index would surface
				// on the next entry that reuses it once the field is back On.
				$all_flat_fields ??= $this->get_flat_fields( true );
				$group_field_ids   = array();
				foreach ( $all_flat_fields as $group_field_def ) {
					if ( (int) $group_field_def['group_id'] === (int) $group['id'] && ! empty( $group_field_def['id'] ) ) {
						$group_field_ids[] = (int) $group_field_def['id'];
					}
				}

				if ( ! empty( $group_field_ids ) ) {
					$id_marks = implode( ', ', array_fill( 0, count( $group_field_ids ), '%d' ) );

					// Deferred with every other write — see the $pending_writes note.
					// A prune that ran while a later field was rejected would delete
					// the member's removed entries and then report the save failed.
					if ( empty( $submitted_indexes ) ) {
						$pending_writes[] = function () use ( $wpdb, $user_id, $group_field_ids, $id_marks ): void {
							// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							$wpdb->query(
								$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
									// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
									"DELETE FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id IN ({$id_marks})",
									...array_merge( array( $user_id ), $group_field_ids )
								)
							);
							// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						};
					} else {
						$ix_marks         = implode( ', ', array_fill( 0, count( $submitted_indexes ), '%d' ) );
						$pending_writes[] = function () use ( $wpdb, $user_id, $group_field_ids, $submitted_indexes, $id_marks, $ix_marks ): void {
							// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							$wpdb->query(
								$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
									// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
									"DELETE FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id IN ({$id_marks}) AND entry_index NOT IN ({$ix_marks})",
									...array_merge( array( $user_id ), $group_field_ids, $submitted_indexes )
								)
							);
							// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						};
					}
				}

				// A group emptied of every entry never enters the sub-field loop
				// above, so its aggregated search mirrors would go stale. Seed the
				// mirror map with an empty value list for each searchable text
				// sub-field so the flush below deletes the stale bn_field_{key}.
				if ( empty( $submitted_indexes ) ) {
					foreach ( $field_by_key as $group_field_def ) {
						if ( (int) $group_field_def['group_id'] !== (int) $group['id'] ) {
							continue;
						}
						$group_field_key  = (string) $group_field_def['field_key'];
						$group_field_type = isset( $group_field_def['type'] ) ? (string) $group_field_def['type'] : 'text';
						if (
							! empty( $group_field_def['is_searchable'] )
							&& \BuddyNext\Profile\FieldType::is_text_searchable( $group_field_type )
							&& ! isset( $repeater_mirror[ $group_field_key ] )
						) {
							$repeater_mirror[ $group_field_key ] = array(
								'field'  => $group_field_def,
								'values' => array(),
							);
						}
					}
				}

				continue;
			}

			// Skip the per-field visibility companion keys — handled with their field.
			if ( is_string( $key ) && str_ends_with( $key, '__visibility' ) ) {
				continue;
			}

			// Flat field.
			if ( ! isset( $field_by_key[ $key ] ) ) {
				continue;
			}

			$field      = $field_by_key[ $key ];
			$field_id   = (int) $field['id'];
			$field_type = isset( $field['type'] ) ? (string) $field['type'] : 'text';

			// A3: route sanitisation through the field-type engine. Returns a
			// storable scalar (multi → comma-joined slugs) or a WP_Error.
			$sanitized_val = \BuddyNext\Profile\FieldType::sanitize( $field, $value );

			if ( is_wp_error( $sanitized_val ) ) {
				$field_errors[ (string) $key ] = $sanitized_val->get_error_message();
				continue;
			}

			$sanitized_val = (string) $sanitized_val;

			// A field that is not ACTIVE for this submission is invisible to whoever is
			// filling the form, so required-enforcement cannot apply to it. Pro's
			// `conditional` field type is the canonical case: its wrapper is hidden by
			// JS but its inner input still posts an empty string.
			//
			// ProfileController already asked this question — but only on the REST
			// self-edit path. The enforcement below runs at the PERSISTENCE layer, which
			// every entry point shares, so the admin member-editor (which calls
			// save_profile() directly, bypassing the controller) had no skip at all: an
			// admin editing a member who has a JS-hidden required conditional field was
			// blocked with a 422 and no way through. Asking here means all three entry
			// points — REST self-edit, admin editor, onboarding — get the same answer.
			//
			// Note this gates the required CHECK only, not the write. An inactive field's
			// value still persists exactly as it does today on the self-edit path (where
			// the controller skips validation and save_profile then writes it), so this
			// removes the spurious 422 without changing what lands in the database. The
			// repeater sub-field branch above asks the SAME predicate, so the conditional
			// + member-type skip can never hold on one branch and not the other.
			$field_active = $this->required_rule_active( $field, $data, $user_id );

			// G3: enforce is_required at the persistence layer (Bugs card
			// 10055873101). Submitting an empty value for a required field is
			// rejected — the stored value is never cleared and the caller gets a
			// per-field error. An OMITTED key is a partial update and stays legal,
			// so the registration path (which only submits its own opted-in
			// fields) is unchanged.
			if ( $field_active && ! empty( $field['is_required'] ) && '' === $sanitized_val ) {
				$field_errors[ (string) $key ] = sprintf(
					/* translators: %s: field label. */
					__( '%s is required.', 'buddynext' ),
					(string) ( $field['label'] ?? $key )
				);
				continue;
			}

			/** This filter is documented above in the repeater branch. */
			$validation = apply_filters(
				'buddynext_profile_field_validate',
				true,
				$field_type,
				$sanitized_val,
				$field,
				$user_id
			);

			if ( is_wp_error( $validation ) ) {
				$field_errors[ (string) $key ] = $validation->get_error_message();
				continue;
			}

			// A4: accept {field_key}__visibility and clamp to be equal-or-more
			// restrictive than the GROUP ceiling before storing. The field is only
			// a default, so it must not bound what the member may choose.
			$chosen_visibility = isset( $data[ $key . '__visibility' ] )
				? sanitize_key( (string) $data[ $key . '__visibility' ] )
				: null;
			$entry_visibility  = $this->clamp_visibility(
				$chosen_visibility,
				(string) ( $field['group_visibility'] ?? 'public' )
			);

			// Member type is assignment-backed, not a bn_profile_values field: the
			// submitted slug drives the member-type ASSIGNMENT (usermeta bn_member_type
			// + bn_member_type_assignments), which the directory filter and the future
			// per-type layout / conditional-field pivot read. Set-once + self_select
			// gating live in apply_member_type_selection(); writing a bn_profile_values
			// row here would only create a second value that diverges from the truth.
			if ( 'member_type' === $field_type ) {
				$pending_writes[] = function () use ( $user_id, $sanitized_val ): void {
					$this->apply_member_type_selection( $user_id, $sanitized_val );
				};
				continue;
			}

			// Code-registered (virtual) field — id 0, no bn_profile_fields row. Its
			// value lives in the bn_field_{key} usermeta that get_profile()'s virtual
			// merge (and, for searchable fields, the directory mirror) reads — the same
			// key the registration-time save path uses. upsert_value() would instead
			// orphan a bn_profile_values row on field_id 0, which nothing reads.
			if ( 0 === $field_id ) {
				$vkey             = 'bn_field_' . sanitize_key( (string) $key );
				$pending_writes[] = function () use ( $user_id, $vkey, $sanitized_val ): void {
					if ( '' !== $sanitized_val ) {
						update_user_meta( $user_id, $vkey, $sanitized_val );
					} else {
						delete_user_meta( $user_id, $vkey );
					}
				};
				continue;
			}

			// Set-valued flat field (e.g. category_multiselect): stored as ONE
			// bn_profile_values row per pick (entry_index 0..n) so the picks stay
			// individually matchable via the (field_id, value) index — a joined
			// CSV value could never back a "members with pick X" lookup. The
			// sanitised CSV is only the in-memory transport; the search mirror
			// still gets one human-readable value like every other flat field.
			if ( \BuddyNext\Profile\FieldType::is_multi_entry( $field_type ) ) {
				$pending_writes[] = function () use ( $user_id, $field_id, $field, $sanitized_val, $entry_visibility ): void {
					$this->save_multi_entry_value( $user_id, $field_id, $sanitized_val, $entry_visibility );
					$this->sync_search_mirror( $user_id, $field, $sanitized_val, $entry_visibility );
				};

				// Every interests write funnels through this branch (onboarding
				// step 2 / POST /me/interests alias / profile edit), so this is
				// the single choke point for the suggestion engines' signal.
				if ( 'interests' === (string) $key ) {
					/**
					 * Fires when a member's interest picks are saved.
					 *
					 * InterestListener busts the per-viewer follow- and
					 * space-suggestion caches here so suggestions shift on
					 * the next fetch after an interest edit.
					 *
					 * @since 1.0.4
					 *
					 * @param int $user_id The member whose interests changed.
					 */
					$pending_writes[] = function () use ( $user_id ): void {
						do_action( 'buddynext_member_interests_updated', $user_id );
					};
				}
				continue;
			}

			$pending_writes[] = function () use ( $user_id, $field_id, $field, $sanitized_val, $entry_visibility ): void {
				$this->upsert_value( $user_id, $field_id, 0, $sanitized_val, $entry_visibility );

				// A2: write/delete the privacy-safe search mirror.
				$this->sync_search_mirror( $user_id, $field, $sanitized_val, $entry_visibility );
			};

			// Denormalise the headline into a dedicated bn_headline usermeta key.
			// Member-list surfaces (onboarding suggestions) LEFT JOIN this key to
			// avoid resolving bn_profile_values per row. Previously only
			// DemoDataService wrote it, so real users showed no headline there;
			// keep it in lockstep with the canonical bn_profile_values row.
			if ( 'headline' === $key ) {
				$pending_writes[] = function () use ( $user_id, $sanitized_val ): void {
					if ( '' !== $sanitized_val ) {
						update_user_meta( $user_id, 'bn_headline', $sanitized_val );
					} else {
						delete_user_meta( $user_id, 'bn_headline' );
					}
				};
			}
		}

		// ── The atomicity gate ───────────────────────────────────────────────────
		// Nothing above has touched the database: every write is sitting in
		// $pending_writes. If ANY field was rejected the whole save is refused here,
		// so a caller that is told the save failed can trust that nothing changed.
		//
		// This returns BEFORE the repeater-mirror flush, the profile-slug write, the
		// cache busts and the auto-moderation flag below — all of which are writes or
		// side effects of a save that did not happen.
		if ( ! empty( $field_errors ) ) {
			return new \WP_Error(
				'profile_fields_invalid',
				__( 'Some fields could not be saved.', 'buddynext' ),
				array(
					'fields' => $field_errors,
					'status' => 422,
				)
			);
		}

		// Validated. Commit, in the order the loop produced.
		foreach ( $pending_writes as $bn_pending_write ) {
			$bn_pending_write();
		}

		// Flush the aggregated repeater search mirrors. A submitted repeater
		// sub-field with one or more public searchable values writes a single
		// space-joined bn_field_{key} mirror; a submitted-but-now-empty one
		// deletes any stale mirror so search results don't lag the data.
		foreach ( $repeater_mirror as $field_key => $mirror ) {
			$meta_key = 'bn_field_' . $field_key;
			$values   = array_values( array_unique( array_filter( $mirror['values'], 'strlen' ) ) );
			if ( empty( $values ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				delete_user_meta( $user_id, $meta_key );
				continue;
			}
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			update_user_meta( $user_id, $meta_key, implode( ' ', $values ) );
		}

		// Handle profile URL slug separately — stored in usermeta, not bn_profile_values.
		if ( array_key_exists( 'profile_slug', $data ) ) {
			$requested_slug = sanitize_title( (string) $data['profile_slug'] );
			if ( '' !== $requested_slug && \BuddyNext\Core\PageRouter::is_slug_available( $requested_slug, $user_id ) ) {
				\BuddyNext\Profile\Handle::set( $user_id, $requested_slug );
			}
		}

		$this->bust_profile_cache( $user_id );
		wp_cache_delete( "completion_{$user_id}_" . self::definitions_stamp(), self::CACHE_GROUP );

		// Auto-moderation flag: the profile saved, and the member surfaces in the
		// moderation queue so a human reviews the flagged field afterwards.
		if ( '' !== $bn_flag_reason ) {
			\BuddyNext\Moderation\ModerationService::auto_flag( 'user', $user_id, $bn_flag_reason, 0, 'inappropriate', $bn_flag_is_new );
		}

		/**
		 * Fires after a profile save has committed.
		 *
		 * Every entry point (member REST save, admin member editor, onboarding,
		 * registration, importers) funnels through save_profile(), so this is the one
		 * place an add-on can react to "this member's profile values changed" - e.g.
		 * to clear answers to questions that no longer apply to them.
		 *
		 * @since 1.2.1
		 *
		 * @param int                  $user_id Member whose profile was saved.
		 * @param array<string, mixed> $data    The submitted payload, keyed by field_key.
		 */
		do_action( 'buddynext_profile_saved', $user_id, $data );

		/**
		 * Refresh the member's search index entry.
		 *
		 * Fired HERE, in the service that performs the write, rather than only in
		 * the REST controller. Both directory search and Explore resolve members
		 * through bn_search_index, and index_user() copies the bn_field_{key}
		 * mirrors into it — so a caller that saved a profile any other way left
		 * the member's new field values permanently unfindable. The mirror was
		 * correct and the search still missed, which is exactly the "profile
		 * fields cannot be found" report (support #40911): every path that is not
		 * the member's own REST save — admin edits, bulk tools, and above all the
		 * BuddyPress/BuddyBoss importer, which writes profiles wholesale — landed
		 * members in the directory that no search could reach.
		 *
		 * The listener decides sync vs Action Scheduler, so this stays cheap on a
		 * large import.
		 *
		 * @param int $user_id User whose search index entry should be refreshed.
		 */
		do_action( 'buddynext_index_user', $user_id );

		return true;
	}

	/**
	 * Field display order: the owner's sort_order, then creation order (id).
	 *
	 * The same order the Profile Fields screen lists them in. Sorting on sort_order
	 * alone left ties in query order, and the query returns a field with no stored
	 * value (NULL entry_index) before one with a value - so an unanswered field
	 * jumped above answered ones, and a follow-up question could render above the
	 * question it depends on.
	 *
	 * @param array<string, mixed> $a Field.
	 * @param array<string, mixed> $b Field.
	 * @return int
	 */
	private static function compare_field_order( array $a, array $b ): int {
		return array( (int) ( $a['sort_order'] ?? 0 ), (int) ( $a['field_id'] ?? 0 ) )
			<=> array( (int) ( $b['sort_order'] ?? 0 ), (int) ( $b['field_id'] ?? 0 ) );
	}

	/**
	 * Public cache invalidation for events that change what a profile renders
	 * without going through save_profile() — e.g. a member-type assignment or
	 * removal flips which type-restricted groups exist on the profile (G2), and a
	 * membership plan change flips which groups are locked (G3). Both are the same
	 * shape: the profile did not change, but what it renders did.
	 *
	 * @param int $user_id Profile owner whose cached views to invalidate.
	 * @return void
	 */
	public function invalidate_profile_cache( int $user_id ): void {
		$this->bust_profile_cache( $user_id );
	}

	/**
	 * Bust every viewer-relationship cache bucket for a user's profile.
	 *
	 * Clears the owner bucket plus all follower/connection combinations keyed by
	 * get_profile(). Centralised so the key shape lives in one place.
	 *
	 * @param int $user_id Profile owner whose cached views to invalidate.
	 * @return void
	 */
	private function bust_profile_cache( int $user_id ): void {
		$stamp = self::definitions_stamp();
		wp_cache_delete( "profile_{$user_id}_viewer_owner_{$stamp}", self::CACHE_GROUP );

		// A member's INTERESTS are profile field values, cached by OnboardingService and
		// used to shape their for-you feed, Explore and suggestions. Onboarding is not
		// their only writer — this service writes the same rows whenever a member edits
		// their profile — so the bust belongs at this choke point too. Busting only in the
		// onboarding save would leave a member who changed their interests on the profile
		// screen with the OLD ones still choosing what they get shown.
		\BuddyNext\Onboarding\OnboardingService::flush_interests( $user_id );

		// Must match every dimension of the read cache key (member + follower +
		// connection) — the read gate keys on _m%d_f%d_c%d, so an update has to bust
		// all member×follower×connection buckets or a members-tier field goes stale.
		foreach ( array( 0, 1 ) as $member ) {
			foreach ( array( 0, 1 ) as $follower ) {
				foreach ( array( 0, 1 ) as $connection ) {
					wp_cache_delete(
						sprintf( 'profile_%d_viewer_m%d_f%d_c%d_%s', $user_id, $member, $follower, $connection, $stamp ),
						self::CACHE_GROUP
					);
				}
			}
		}
	}

	/**
	 * Whether a field's is_required rule should be enforced against THIS user and
	 * submission.
	 *
	 * A field hidden by conditional logic (the buddynext_profile_field_is_active seam
	 * Pro hooks), or belonging to a group the member's type/plan excludes, is not
	 * theirs to fill and must not be required of them. Both save branches — flat
	 * fields and repeater sub-fields — ask this ONE predicate, so the
	 * conditional-hidden 422 fix and Zoho #40859 cannot hold on one branch while the
	 * other still ships the bug.
	 *
	 * It is also not enforced when someone else edits the member's account
	 * (card 10393795456): the rule binds the member, not their administrator.
	 *
	 * @param array<string, mixed> $field_def Field (or repeater sub-field) definition.
	 * @param array<string, mixed> $data      The full submission (a rule's trigger may live in it).
	 * @param int                  $user_id   Member whose profile is being saved.
	 * @return bool Whether the required rule applies to this user + submission.
	 */
	private function required_rule_active( array $field_def, array $data, int $user_id ): bool {
		// "Required" is asked of the member filling in their own profile. Someone
		// editing another member's account (an administrator fixing a name or an
		// email) is not the one who owes the answer, and must not have to invent
		// the member's gender to save. WordPress's own Edit User screen and
		// BuddyPress's admin editor work the same way. Type and allowed-value
		// checks still run on whatever the editor does enter.
		$actor = get_current_user_id();
		if ( $actor > 0 && $actor !== $user_id && current_user_can( 'edit_user', $user_id ) ) {
			return false;
		}

		$active = (bool) apply_filters( 'buddynext_profile_field_is_active', true, $field_def, $data, $user_id );

		if ( ! $this->field_applies_to_user( $field_def, $user_id ) ) {
			$active = false;
		}

		return $active;
	}

	/**
	 * A profile group can be restricted to a single member type. A member who does not hold that
	 * type never sees the group, so none of its fields exist for them — and a field that does not
	 * exist for you cannot be REQUIRED of you.
	 *
	 * @param array<string, mixed> $field_def Flat field definition (must carry group_type_restriction).
	 * @param int                  $user_id   Member whose profile is being saved.
	 * @return bool False when the field belongs to a member type this member does not hold.
	 */
	public function field_applies_to_user( array $field_def, int $user_id ): bool {
		/*
		 * A group the member's PLAN does not include is not theirs to fill either.
		 *
		 * Same reasoning as the member-type restriction below, and deliberately in
		 * the same helper: the field is never rendered as an input for them, so it
		 * cannot be required OF them, and a crafted request must not write into it.
		 * Putting it here means the REST controller, the admin member editor and
		 * onboarding all inherit it -- the three entry points that had to be fixed
		 * separately last time this logic lived in one of them.
		 */
		$group_key = (string) ( $field_def['group_key'] ?? '' );
		if ( '' !== $group_key && empty( $field_def['group_is_system'] ) ) {
			/** This filter is documented in ProfileService::get_profile(). */
			if ( (bool) apply_filters( 'buddynext_profile_group_locked', false, $group_key, $user_id ) ) {
				return false;
			}
		}

		$restriction = (string) ( $field_def['group_type_restriction'] ?? '' );

		if ( '' === $restriction ) {
			return true;
		}

		return $restriction === $this->member_type_slug( $user_id );
	}

	/**
	 * A member's member-type slug, or '' when they hold none.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public function member_type_slug( int $user_id ): string {
		if ( $user_id <= 0 || ! function_exists( 'buddynext_service' ) ) {
			return '';
		}

		$member_types = buddynext_service( 'member_types' );
		if ( ! is_object( $member_types ) || ! method_exists( $member_types, 'get_user_type' ) ) {
			return '';
		}

		$type = $member_types->get_user_type( $user_id );

		return is_array( $type ) ? (string) ( $type['slug'] ?? '' ) : '';
	}

	/**
	 * The value a VIEWER may see, honouring a date field's "Display as" setting.
	 *
	 * THE BROWSER CAUGHT THIS, AND THE UNIT TESTS DID NOT.
	 *
	 * FieldType::display_text() and ::rest_value() were taught to reduce a date — "36 years
	 * old" instead of 1990-03-14 — and both were tested directly, and both passed. But
	 * get_profile() emits `value` STRAIGHT FROM THE ROW, and templates/profile/view.php:128
	 * prints exactly that. So the profile page and every REST consumer went on serving the raw
	 * date of birth, while the tests that were supposed to prove otherwise were green.
	 *
	 * A formatter nothing calls is not a fix. The reduction has to happen where the value
	 * ENTERS the payload, which is here.
	 *
	 * The owner still gets the real date, via `value_raw` — the edit form has to prefill its
	 * date input with something, and it is their own birthday. Nobody else receives it in any
	 * form.
	 *
	 * @param array<string,mixed> $field Minimal field shape (type + options).
	 * @param mixed               $value Stored value.
	 * @return mixed
	 */
	private static function view_value( array $field, $value ) {

		$type = (string) ( $field['type'] ?? '' );

		// A location stores a {address, lat, lng} JSON blob. Like a reduced date, the
		// exact point must not leave the server in `value`: a member who shares a
		// location expects others to see their area (the address they chose), not
		// their cm-precision coordinates. The owner still edits the exact point via
		// value_raw; everyone else — the About panel, REST, the app — gets the
		// readable address, and the About panel's map link then points at that area
		// rather than the pin. Pro's buddynext_field_rest_value shaper is the single
		// decoder for this (location_display_text); with Pro inactive there is no
		// location type, so the filter returns null and the value passes through.
		if ( 'location' === $type ) {
			$reduced = apply_filters( 'buddynext_field_rest_value', null, $field, $value );
			if ( null !== $reduced ) {
				return $reduced;
			}
		}

		if ( ! in_array( $type, array( 'date', 'date_extended' ), true ) ) {
			return $value;
		}

		if ( 'date' === FieldType::date_display_mode( $field ) ) {
			return $value;
		}

		// Reduced mode: the raw date must not leave the server, not even to the owner's own
		// view payload — they get it back through value_raw for editing.
		return FieldType::format_date( $field, (string) $value );
	}

	/**
	 * Return the full profile for a user as seen by the given viewer.
	 *
	 * Includes WordPress core fields (display_name, avatar_url) plus all
	 * custom field values organised by group. Visibility is enforced at the
	 * group level: groups whose visibility the viewer does not meet are omitted
	 * entirely. Per-entry entry_visibility overrides the group visibility when
	 * present.
	 *
	 * Return shape for groups key:
	 * - flat group:     { ..., 'fields': [ { field_key, value, ... } ] }
	 * - repeater group: { ..., 'entries': [ [ { field_key, value, ... } ] ] }
	 *
	 * @param int $profile_user_id User whose profile to return.
	 * @param int $viewer_id       Viewing user ID (0 = anonymous).
	 * @return array|null Null if the WP user does not exist.
	 */
	public function get_profile( int $profile_user_id, int $viewer_id ): ?array {
		$wp_user = get_userdata( $profile_user_id );

		if ( ! $wp_user ) {
			return null;
		}

		$is_owner = ( $viewer_id === $profile_user_id );

		// Resolve follower AND connection status before the cache lookup so the
		// cache key fully captures the viewer's relationship to the owner. Without
		// the connection state in the key, a connection's privileged result could
		// leak to a stranger sharing the same "follower"/"public" cache bucket.
		$viewer_is_follower = $viewer_id && ! $is_owner
			? buddynext_service( 'follows' )->is_following( $viewer_id, $profile_user_id )
			: false;

		$viewer_is_connection = $viewer_id && ! $is_owner
			? buddynext_service( 'connections' )->are_connected( $viewer_id, $profile_user_id )
			: false;

		// A logged-in (non-owner) viewer is a "member" and may see `members`-tier
		// fields; an anonymous viewer (viewer_id 0) may not.
		$viewer_is_member = $viewer_id > 0 && ! $is_owner;

		// How far up the visibility hierarchy this viewer can read, on the same scale
		// visibility_rank() uses for fields. Resolved once here rather than per row.
		$viewer_rank = self::viewer_visibility_rank( $viewer_is_member, $viewer_is_follower, $viewer_is_connection );

		// Key on owner + member + follower + connection state so each distinct
		// viewer relationship gets its own cache bucket (no cross-relationship
		// leak). The member flag is REQUIRED: without it a logged-in stranger and
		// an anonymous visitor both hash to f0_c0 and a `members`-tier field cached
		// for one would leak to the other.
		if ( $is_owner ) {
			$cache_key = "profile_{$profile_user_id}_viewer_owner";
		} else {
			$cache_key = sprintf(
				'profile_%d_viewer_m%d_f%d_c%d',
				$profile_user_id,
				$viewer_is_member ? 1 : 0,
				$viewer_is_follower ? 1 : 0,
				$viewer_is_connection ? 1 : 0
			);
		}
		$cache_key .= '_' . self::definitions_stamp();

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			$cached = (array) $cached;
			// member_type is assignment-backed and must always reflect the LIVE
			// classification — it is never stored in this per-viewer cache blob, it is
			// re-applied on every return (cheap: get_user_type() reads usermeta cache).
			// So a member self-selecting their type, or an admin re-assigning it, shows
			// immediately without busting the whole profile cache.
			if ( isset( $cached['groups'] ) && is_array( $cached['groups'] ) ) {
				$this->apply_member_type_field_value( $cached['groups'], $profile_user_id, $viewer_id );
			}
			$this->apply_cover( $cached, $profile_user_id );
			return $cached;
		}

		global $wpdb;

		// Load field values joined with field and group definitions.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					g.id           AS group_id,
					g.group_key,
					g.label        AS group_label,
					g.type         AS group_type,
					g.visibility   AS group_visibility,
					g.sort_order   AS group_sort_order,
					g.is_system    AS group_is_system,
					g.type_restriction AS group_type_restriction,
					g.intro        AS group_intro,
					f.id           AS field_id,
					f.field_key,
					f.label        AS field_label,
					f.type         AS field_type,
					f.options,
					f.description,
					f.placeholder,
					f.width,
					f.is_required  AS field_is_required,
					f.visibility   AS field_visibility,
					f.sort_order   AS field_sort_order,
					v.entry_index,
					v.value,
					v.entry_visibility
				FROM {$wpdb->prefix}bn_profile_groups g
				INNER JOIN {$wpdb->prefix}bn_profile_fields f ON f.group_id = g.id AND f.is_active = 1
				LEFT JOIN {$wpdb->prefix}bn_profile_values v
				       ON v.field_id = f.id AND v.user_id = %d
				ORDER BY g.sort_order ASC, g.id ASC, v.entry_index ASC, f.sort_order ASC, f.id ASC",
				$profile_user_id
			),
			ARRAY_A
		);
		// Captured now: later queries reset last_error. A failed read is served but never cached.
		$read_failed = '' !== $wpdb->last_error;

		// G2 (per-member-type profiles): a group restricted to a member type
		// exists only on profiles of members who HOLD that type — resolved once
		// per profile, from the profile owner (not the viewer). NULL/empty
		// restriction = visible to all (the default; existing sites unchanged).
		// Values of non-matching members are retained in bn_profile_values,
		// just never rendered.
		$owner_type_slug = '';
		if ( function_exists( 'buddynext_service' ) ) {
			$member_types = buddynext_service( 'member_types' );
			if ( is_object( $member_types ) && method_exists( $member_types, 'get_user_type' ) ) {
				$owner_type      = $member_types->get_user_type( $profile_user_id );
				$owner_type_slug = is_array( $owner_type ) ? (string) ( $owner_type['slug'] ?? '' ) : '';
			}
		}

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Organise rows into groups → entries → fields.
		$raw_groups = array();
		$hidden     = array_flip( $this->hidden_field_ids() );
		$hero_keys  = self::hero_meta_field_keys();

		foreach ( (array) $rows as $row ) {
			$gid   = (int) $row['group_id'];
			$fid   = (int) $row['field_id'];
			$eidx  = (int) ( $row['entry_index'] ?? 0 );
			$gtype = $row['group_type'];
			$gvis  = $row['group_visibility'];

			if ( isset( $hidden[ $fid ] ) ) {
				continue; // Hidden like an Off field (hidden_field_ids()); the value stays stored.
			}

			// G2: skip groups restricted to a member type the profile owner does
			// not hold — applies to every viewer, including the owner (the group
			// does not exist for them until the type is assigned).
			$g_restriction = (string) ( $row['group_type_restriction'] ?? '' );
			if ( '' !== $g_restriction && $g_restriction !== $owner_type_slug ) {
				continue;
			}

			/*
			 * G3: groups the profile owner's MEMBERSHIP PLAN does not include.
			 *
			 * Sits here, beside the member-type restriction and the visibility
			 * ladder, because this is the one place every display surface reads
			 * through -- the public profile, the REST payload, the directory, the
			 * admin member editor and any future block all call get_profile().
			 * The alternative (asking per template, which is how the existing
			 * `buddynext_profile_field_is_active` predicate works) was audited and
			 * rejected: five surfaces do not ask it today, so a locked group would
			 * simply render on all of them.
			 *
			 * Free never locks anything. It asks, and defaults to NOT locked, so a
			 * standalone Free site and a Pro site with no plan configured behave
			 * identically. Pro answers from the member's tier.
			 *
			 * The owner keeps the group, flagged. A member has to be able to see
			 * that a section exists before upgrading is a thing they could choose
			 * to do; hiding it from its own owner sells nothing. Everyone else
			 * loses it entirely -- which plan somebody is on is not public
			 * information.
			 */
			$g_locked = false;

			/*
			 * A SYSTEM group is never lockable, and Free decides that -- not the
			 * plan, and not whatever plugin is answering the filter.
			 *
			 * These are the groups the product itself reads: Basic Info carries
			 * bio, display name and location, which the directory card, search
			 * index and member header all consume. Hiding one does not degrade a
			 * profile, it guts it, and it would do so for every member on that
			 * plan at once. No monetization case is worth a blank directory.
			 *
			 * Enforced HERE rather than by disabling a checkbox, because a tier row
			 * can also be written by an import, a migration, or any plugin on this
			 * filter. A rule that only exists in an admin screen is not a rule.
			 */
			$g_is_system = (bool) ( $row['group_is_system'] ?? false );

			if ( ! $g_is_system && '' !== (string) ( $row['group_key'] ?? '' ) ) {
				/**
				 * Filter whether a profile GROUP is locked for this profile owner.
				 *
				 * Locked means "not included in their plan". Default false, so
				 * nothing is ever hidden unless something deliberately says so.
				 *
				 * @since 1.1.3
				 *
				 * @param bool   $locked    Whether the group is locked. Default false.
				 * @param string $group_key The group's key.
				 * @param int    $user_id   Profile owner being rendered.
				 */
				$g_locked = (bool) apply_filters(
					'buddynext_profile_group_locked',
					false,
					(string) $row['group_key'],
					$profile_user_id
				);
			}

			if ( $g_locked && ! $is_owner ) {
				continue;
			}

			// Enforce group/field/entry visibility for non-owners (most restrictive
			// wins). Rank-driven so the ladder lives in one place (visibility_rank).
			if ( ! $is_owner ) {
				// Resolved by the SAME method the search mirror uses. This was an
				// inline copy of the ladder, and the copies disagreed on a NULL
				// entry visibility - here it was read as `public`, there it was
				// skipped. Identical results while the seed shipped everything
				// public, and divergent the moment a members-only default existed:
				// values would have been hidden from search but still rendered.
				$effective_vis = $this->effective_visibility(
					array(
						'group_visibility' => (string) $gvis,
						'visibility'       => (string) ( $row['field_visibility'] ?? 'public' ),
						'field_key'        => (string) ( $row['field_key'] ?? '' ),
					),
					isset( $row['entry_visibility'] ) ? (string) $row['entry_visibility'] : null
				);
				// ONE comparison against the viewer's rank, not one test per tier.
				//
				// This used to ask three independent questions - is it `connections` and
				// are they a connection, is it `followers` and are they a follower, is it
				// `members` and are they a member. Each tier only ever consulted its own
				// flag, so standing HIGHER in the hierarchy did not grant what sits below
				// it: a confirmed connection who had not also pressed Follow was refused
				// followers-level fields. The closest relationship on the platform saw
				// less than a looser one.
				//
				// visibility_rank() already encoded the intended order (private >
				// connections > followers > members > public) and was already used to work
				// out how restrictive the FIELD is; it simply was never used to work out
				// what the VIEWER is entitled to. Ranking both sides makes the hierarchy
				// cumulative by construction, and there is no longer a tier that can be
				// added to the enum and silently miss a gate.
				//
				// `private` needs no separate check: it ranks 4 and a viewer can reach at
				// most 3, so it always fails this comparison. The owner never gets here.
				if ( self::visibility_rank( $effective_vis ) > $viewer_rank ) {
					continue;
				}
			}

			if ( ! isset( $raw_groups[ $gid ] ) ) {
				$raw_groups[ $gid ] = array(
					'id'         => $gid,
					'group_key'  => $row['group_key'],
					'label'      => $row['group_label'],
					'type'       => $gtype,
					'visibility' => $gvis,
					'is_system'  => (bool) ( $row['group_is_system'] ?? false ),
					'sort_order' => (int) $row['group_sort_order'],
					'intro'      => (string) ( $row['group_intro'] ?? '' ),
					// Only ever true on the OWNER's own read — a non-owner never
					// gets this far for a locked group (see G3 above).
					'locked'     => $g_locked,
					'_entries'   => array(),
				);
			}

			if ( ! isset( $raw_groups[ $gid ]['_entries'][ $eidx ] ) ) {
				$raw_groups[ $gid ]['_entries'][ $eidx ] = array();
			}

			$raw_groups[ $gid ]['_entries'][ $eidx ][ $fid ] = array(
				'field_id'             => $fid,
				'field_key'            => $row['field_key'],
				'label'                => $row['field_label'],
				'type'                 => $row['field_type'],
				'options'              => isset( $row['options'] ) ? json_decode( $row['options'], true ) : null,
				'description'          => (string) ( $row['description'] ?? '' ),
				'placeholder'          => (string) ( $row['placeholder'] ?? '' ),
				'width'                => FieldType::sanitize_width( $row['width'] ?? 'auto' ),
				'is_required'          => (bool) ( $row['field_is_required'] ?? false ),
				// Characters a text or paragraph field takes; 0 = no limit.
				'max_length'           => FieldType::text_cap(
					array(
						'type'      => $row['field_type'],
						'field_key' => $row['field_key'],
					)
				),
				'sort_order'           => (int) $row['field_sort_order'],
				// In the header's meta row, by the same rule as the profile page (social links have their own row there).
				'show_in_header'       => in_array( $row['field_key'], $hero_keys, true ) && 0 !== strpos( (string) $row['field_key'], 'social_' ),
				'value'                => self::view_value(
					array(
						'type'    => $row['field_type'],
						'options' => isset( $row['options'] ) ? json_decode( $row['options'], true ) : null,
					),
					$row['value']
				),
				// The RAW stored value, and ONLY for the owner. The edit form needs the real
				// date to prefill its input; nobody else has any business receiving it.
				'value_raw'            => ( $viewer_id === $profile_user_id ) ? $row['value'] : null,
				// What this field READS as, for any client that renders text rather than
				// HTML — native apps, notifications, exports.
				//
				// `value` cannot serve that purpose: the About panel feeds it straight
				// into FieldType::render_display(), which needs the underlying value to
				// build its rich output (the multi-line address and map link for a
				// location, the chips for a multiselect). Display-rendering `value` in
				// place would hand the renderer its own output and flatten all of that.
				// So this is additive — the structural key stays, and every consumer that
				// just wants a readable string now has one instead of parsing storage.
				'value_display'        => FieldType::display_text(
					array(
						'type'    => $row['field_type'],
						'options' => isset( $row['options'] ) ? json_decode( $row['options'], true ) : null,
					),
					$row['value']
				),
				// Visibility surfaced so the edit-form privacy selector can show
				// the admin default (field_visibility, falling back to the group)
				// and the member's saved choice (entry_visibility). See workstream D.
				'field_visibility'     => $row['field_visibility'] ?? 'public',
				'group_visibility'     => $gvis,
				'entry_visibility'     => $row['entry_visibility'] ?? null,
				// What this value ACTUALLY resolves to, including the site default
				// when the member has chosen nothing. templates/profile/edit.php has
				// always read this key to pre-select the privacy control; nothing ever
				// set it, so the control silently fell back to the field default. That
				// was harmless while the two always matched and becomes a lie the
				// moment they do not - the member would be told "Public" while their
				// value was members-only.
				'effective_visibility' => $this->effective_visibility(
					array(
						'group_visibility' => $gvis,
						'visibility'       => (string) ( $row['field_visibility'] ?? 'public' ),
						'field_key'        => (string) ( $row['field_key'] ?? '' ),
					),
					isset( $row['entry_visibility'] ) ? (string) $row['entry_visibility'] : null
				),
			);
		}

		// Build the final groups array, shaping flat vs repeater output.
		$output_groups = array();

		foreach ( $raw_groups as $group ) {
			$entries = $group['_entries'];
			ksort( $entries );

			$out = array(
				'id'         => $group['id'],
				'group_key'  => $group['group_key'],
				'label'      => $group['label'],
				'type'       => $group['type'],
				'visibility' => $group['visibility'],
				'is_system'  => ! empty( $group['is_system'] ),
				'sort_order' => $group['sort_order'],
				// Help text for the edit and sign-up forms (owner-authored). Not
				// profile data: the About tab and exports do not render it.
				'intro'      => $group['intro'],
				// Owner-only: their plan does not include this group. The edit
				// screen renders it as a locked section rather than an input, and
				// nothing else in the product should treat it as writable.
				'locked'     => ! empty( $group['locked'] ),
			);

			if ( 'repeater' === $group['type'] ) {
				// Merge the group's FULL field schema into every entry. Entries are
				// built purely from value rows, and a field only has rows at the
				// indexes where it was saved — so a newly added field (whose single
				// LEFT-JOIN NULL row lands at index 0) rendered its input only in
				// the first entry, and any sub-field left empty in an entry lost
				// its input there on the edit form. Every entry gets a blank
				// definition for each group field it has no value row for.
				$schema = array();
				foreach ( $entries as $entry_fields ) {
					foreach ( $entry_fields as $schema_fid => $schema_field ) {
						if ( isset( $schema[ $schema_fid ] ) ) {
							continue;
						}
						$schema_field['value']            = self::view_value(
							array(
								'type'    => $schema_field['type'],
								'options' => $schema_field['options'],
							),
							null
						);
						$schema_field['value_raw']        = ( $viewer_id === $profile_user_id ) ? '' : null;
						$schema_field['entry_visibility'] = null;
						$schema[ $schema_fid ]            = $schema_field;
					}
				}

				// Entries MUST stay packed lists: a string key mixed into the list
				// makes wp_json_encode emit a JSON object instead of an array, which
				// breaks every typed consumer of the REST payload (the mobile app
				// iterates entries[i] with for…of). The entry's saved privacy is
				// therefore surfaced in a PARALLEL entry_visibility array, index-
				// aligned with entries, never inside the entry itself.
				$out['entries']          = array();
				$out['entry_visibility'] = array();
				foreach ( $entries as $entry_fields ) {
					$entry_fields += $schema;
					$sorted        = array_values( $entry_fields );
					usort( $sorted, array( self::class, 'compare_field_order' ) );

					$entry_vis = null;
					foreach ( $sorted as $sorted_field ) {
						if ( isset( $sorted_field['entry_visibility'] ) && '' !== $sorted_field['entry_visibility'] ) {
							$entry_vis = (string) $sorted_field['entry_visibility'];
							break;
						}
					}
					$out['entries'][]          = $sorted;
					$out['entry_visibility'][] = $entry_vis;
				}
			} else {
				// Flat group — scalar fields live at entry_index 0; set-valued
				// fields (one row per pick, e.g. category_multiselect) span
				// entry_index 0..n, so their picks are aggregated across every
				// entry into an ordered array value. Missing field or zero picks
				// both yield an empty array — callers never see an error.
				$flat_fields = isset( $entries[0] ) ? $entries[0] : array();

				foreach ( $flat_fields as $flat_fid => $flat_field ) {
					if ( ! \BuddyNext\Profile\FieldType::is_multi_entry( (string) ( $flat_field['type'] ?? '' ) ) ) {
						continue;
					}

					$picks = array();
					foreach ( $entries as $entry_fields ) {
						$pick = $entry_fields[ $flat_fid ]['value'] ?? null;
						if ( null !== $pick && '' !== (string) $pick ) {
							$picks[] = (string) $pick;
						}
					}
					$flat_fields[ $flat_fid ]['value'] = $picks;

					// value_display was also built per row, so it named the first pick only.
					$flat_fields[ $flat_fid ]['value_display'] = FieldType::display_text(
						array(
							'type'    => (string) ( $flat_field['type'] ?? '' ),
							'options' => $flat_field['options'] ?? null,
						),
						$picks
					);

					// value_raw has to move with it. It was assigned per ROW
					// further up, so on a set-valued field it held the FIRST
					// pick and nothing else - and the edit form prefills from
					// `value_raw ?? value`. A member who chose three interests
					// came back to one ticked box, and the next save wrote that
					// single pick over the other two. The save path was always
					// correct; this was the whole of the bug.
					//
					// Owner-only, exactly as the per-row assignment is: the raw
					// value exists for the edit form, and nobody else has any
					// business receiving it.
					if ( null !== ( $flat_fields[ $flat_fid ]['value_raw'] ?? null ) ) {
						$flat_fields[ $flat_fid ]['value_raw'] = $picks;
					}
				}

				$flat_fields = array_values( $flat_fields );
				usort( $flat_fields, array( self::class, 'compare_field_order' ) );
				$out['fields'] = $flat_fields;
			}

			$output_groups[] = $out;
		}

		// Merge code-registered (virtual) fields so a developer's
		// buddynext_register_member_field() / buddynext_register_profile_field() fields
		// actually appear on the member's profile + edit UI. get_profile() is the path
		// the edit template and the member REST read, and it builds from the DB — so
		// without this the filter-registered fields only ever showed in get_fields().
		$output_groups = $this->merge_virtual_fields(
			$output_groups,
			$profile_user_id,
			$is_owner,
			$viewer_is_member,
			$viewer_is_follower,
			$viewer_is_connection
		);

		// Collect a flat list of all fields from non-repeater groups for quick access.
		$flat_fields = array();
		foreach ( $output_groups as $group ) {
			if ( isset( $group['fields'] ) ) {
				foreach ( $group['fields'] as $field ) {
					$flat_fields[] = $field;
				}
			}
		}

		$profile = array(
			'user_id'       => $profile_user_id,
			'display_name'  => $wp_user->display_name,
			'avatar_url'    => get_avatar_url( $profile_user_id, array( 'size' => 96 ) ),
			'registered_at' => $wp_user->user_registered,
			'groups'        => $output_groups,
			'fields'        => $flat_fields,
			/**
			 * Editorial member labels (Verified / Expert / Staff) for this user.
			 *
			 * Free ships no label store, so the default is an empty array and the
			 * key is always present for app/REST clients. Pro answers this filter
			 * (ProfileLabelInjector) with an ordered list of label objects keyed
			 * slug/name/color/icon. Absent Pro, the payload degrades to `[]` — no
			 * fatal, no missing key.
			 *
			 * @since 1.1.0
			 *
			 * @param array<int, array<string, mixed>> $labels          Label objects (default empty).
			 * @param int                              $profile_user_id User whose labels to return.
			 */
			'labels'        => (array) apply_filters( 'buddynext_profile_labels', array(), $profile_user_id ),
		);

		if ( ! $read_failed ) {
			wp_cache_set( $cache_key, $profile, self::CACHE_GROUP, self::CACHE_TTL );
		}

		// Apply AFTER the cache set so the stored blob never carries a member type —
		// it is injected fresh on every return (see the cached-path note above), so an
		// assign/reassign is reflected without invalidating the profile cache.
		$this->apply_member_type_field_value( $profile['groups'], $profile_user_id, $viewer_id );
		$this->apply_cover( $profile, $profile_user_id );

		return $profile;
	}

	/**
	 * Inject the member's cover image into a profile payload.
	 *
	 * Injected fresh on every return (never stored in the per-viewer cache blob)
	 * because the cover upload/delete endpoints do not bust the profile cache —
	 * same lifecycle pattern as member_type above. Both reads hit the usermeta
	 * cache, so this costs no extra queries. `cover_url` is '' when unset;
	 * `cover_focal` is null or {focal_x, focal_y, focal_zoom} as stored by the
	 * cover crop endpoint.
	 *
	 * @param array<string,mixed> $profile         Profile payload to mutate.
	 * @param int                 $profile_user_id Profile owner.
	 * @return void
	 */
	private function apply_cover( array &$profile, int $profile_user_id ): void {
		$profile['cover_url'] = ( new AvatarService() )->get_cover_url( $profile_user_id );

		$focal                  = get_user_meta( $profile_user_id, 'buddynext_cover_focal', true );
		$profile['cover_focal'] = ( is_array( $focal ) && array() !== $focal ) ? $focal : null;
	}

	/**
	 * Merge code-registered (virtual) fields into a profile's group list.
	 *
	 * The `buddynext_profile_fields` filter (populated by
	 * buddynext_register_member_field()/buddynext_register_profile_field()) is applied
	 * to an EMPTY group set to harvest just the virtual fields, each shaped like a DB
	 * field with its value read from the `bn_field_{key}` usermeta the save path
	 * writes. Visibility is gated for non-owners exactly like DB fields, and a virtual
	 * field whose key a DB field already owns is skipped (the DB field wins).
	 *
	 * @param array<int,array<string,mixed>> $output_groups        DB-built groups.
	 * @param int                            $profile_user_id      Profile owner.
	 * @param bool                           $is_owner             Viewer is the owner.
	 * @param bool                           $viewer_is_member     Viewer is a logged-in member (non-owner).
	 * @param bool                           $viewer_is_follower   Viewer follows the owner.
	 * @param bool                           $viewer_is_connection Viewer is connected to the owner.
	 * @return array<int,array<string,mixed>> Groups with virtual fields merged in.
	 */
	private function merge_virtual_fields( array $output_groups, int $profile_user_id, bool $is_owner, bool $viewer_is_member, bool $viewer_is_follower, bool $viewer_is_connection ): array {
		$virtual = (array) apply_filters( 'buddynext_profile_fields', array() );
		if ( empty( $virtual ) ) {
			return $output_groups;
		}

		// Index flat groups by key + collect every field key already present so a DB
		// field is never duplicated by a same-key virtual registration.
		$flat_group_index = array();
		$seen_keys        = array();
		foreach ( $output_groups as $gi => $g ) {
			if ( isset( $g['fields'] ) && is_array( $g['fields'] ) ) {
				$flat_group_index[ (string) ( $g['group_key'] ?? '' ) ] = $gi;
				foreach ( $g['fields'] as $f ) {
					$seen_keys[ (string) ( $f['field_key'] ?? '' ) ] = true;
				}
			}
		}

		foreach ( $virtual as $vg ) {
			$gkey = sanitize_key( (string) ( $vg['group_key'] ?? 'details' ) );
			foreach ( (array) ( $vg['fields'] ?? array() ) as $vf ) {
				$fkey = sanitize_key( (string) ( $vf['key'] ?? $vf['field_key'] ?? '' ) );
				if ( '' === $fkey || isset( $seen_keys[ $fkey ] ) ) {
					continue;
				}

				/*
				 * The site-wide members-only default deliberately does NOT apply here.
				 * That default answers "the member expressed no preference", and a
				 * virtual field has no member-chosen entry visibility to be absent —
				 * whoever registered it stated a visibility, and overriding an explicit
				 * third-party declaration with our default would be a different rule
				 * wearing the same name. A registrant who wants the default can read
				 * ProfileService::default_entry_visibility() themselves.
				 */
				$fvis = (string) ( $vf['visibility'] ?? 'public' );
				if ( ! $is_owner ) {
					// Same rank comparison the stored-field path uses. This carried its
					// own copy of the per-tier checks, which meant a filter-registered
					// virtual field had the identical hierarchy bug - a connection could
					// not read a followers-tier virtual field either. Two copies of a
					// gate is two places for it to be wrong; both now go through
					// visibility_rank(), and `private` fails it automatically at rank 4.
					if ( self::visibility_rank( $fvis ) > self::viewer_visibility_rank( $viewer_is_member, $viewer_is_follower, $viewer_is_connection ) ) {
						continue;
					}
				}

				$field = array(
					'field_id'         => 0,
					'field_key'        => $fkey,
					'label'            => (string) ( $vf['label'] ?? $fkey ),
					'type'             => (string) ( $vf['type'] ?? 'text' ),
					'options'          => $vf['options'] ?? null,
					'is_required'      => (bool) ( $vf['is_required'] ?? false ),
					'sort_order'       => (int) ( $vf['sort_order'] ?? 99 ),
					'width'            => FieldType::sanitize_width( $vf['width'] ?? 'auto' ),
					'value'            => self::view_value(
						array(
							'type'    => (string) ( $vf['type'] ?? 'text' ),
							'options' => $vf['options'] ?? null,
						),
						get_user_meta( $profile_user_id, 'bn_field_' . $fkey, true )
					),
					'value_raw'        => $is_owner
						? get_user_meta( $profile_user_id, 'bn_field_' . $fkey, true )
						: null,
					// Readable text for clients that render text, not HTML. Additive for
					// the same reason as the stored-field branch above.
					'value_display'    => FieldType::display_text(
						array(
							'type'    => (string) ( $vf['type'] ?? 'text' ),
							'options' => $vf['options'] ?? null,
						),
						get_user_meta( $profile_user_id, 'bn_field_' . $fkey, true )
					),
					'field_visibility' => $fvis,
					'group_visibility' => 'public',
					'entry_visibility' => null,
					'is_virtual'       => true,
				);

				if ( isset( $flat_group_index[ $gkey ] ) ) {
					$output_groups[ $flat_group_index[ $gkey ] ]['fields'][] = $field;
				} else {
					$output_groups[]           = array(
						'id'         => 0,
						'group_key'  => $gkey,
						'label'      => (string) ( $vg['label'] ?? ucwords( str_replace( array( '_', '-' ), ' ', $gkey ) ) ),
						'type'       => 'flat',
						'visibility' => 'public',
						'sort_order' => (int) ( $vg['sort_order'] ?? 99 ),
						'intro'      => (string) ( $vg['intro'] ?? '' ),
						'fields'     => array( $field ),
					);
					$flat_group_index[ $gkey ] = count( $output_groups ) - 1;
				}
				$seen_keys[ $fkey ] = true;
			}
		}

		return $output_groups;
	}

	/**
	 * Back every `member_type` field with the LIVE assignment, not bn_profile_values.
	 *
	 * The member_type value is assignment-backed (usermeta bn_member_type + the
	 * assignment table). Its bn_profile_values row is always empty, so the value merge
	 * would render it as unclassified for everyone. This post-pass sets, per
	 * member_type field: `value` = the type's display NAME (what the profile view
	 * shows), and `value_raw` = the type SLUG for the OWNER only (what the edit form
	 * feeds render_input, so a classified member sees the locked badge and an
	 * unclassified one sees the self-select control). A non-owner never gets the raw
	 * slug, exactly like every other field.
	 *
	 * @param array<int,array<string,mixed>> $groups          Assembled groups (by ref).
	 * @param int                            $profile_user_id Whose profile.
	 * @param int                            $viewer_id       Who is viewing.
	 * @return void
	 */
	private function apply_member_type_field_value( array &$groups, int $profile_user_id, int $viewer_id ): void {
		$service = function_exists( 'buddynext_service' ) ? buddynext_service( 'member_types' ) : null;
		if ( ! is_object( $service ) || ! method_exists( $service, 'get_user_type' ) ) {
			return;
		}
		$has_member_type = false;
		foreach ( $groups as $g ) {
			foreach ( (array) ( $g['fields'] ?? array() ) as $f ) {
				if ( is_array( $f ) && 'member_type' === (string) ( $f['type'] ?? '' ) ) {
					$has_member_type = true;
					break 2;
				}
			}
		}
		if ( ! $has_member_type ) {
			return;
		}

		$type     = $service->get_user_type( $profile_user_id );
		$slug     = is_array( $type ) ? (string) ( $type['slug'] ?? '' ) : '';
		$name     = is_array( $type ) ? (string) ( $type['name'] ?? $slug ) : '';
		$is_owner = ( $viewer_id === $profile_user_id );

		foreach ( $groups as $gi => $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $fi => $field ) {
				if ( ! is_array( $field ) || 'member_type' !== (string) ( $field['type'] ?? '' ) ) {
					continue;
				}
				$groups[ $gi ]['fields'][ $fi ]['value']         = $name;
				$groups[ $gi ]['fields'][ $fi ]['value_display'] = $name;
				$groups[ $gi ]['fields'][ $fi ]['value_raw']     = $is_owner ? $slug : null;
			}
		}
	}

	/**
	 * Return the profile completion score for a user.
	 *
	 * Only flat fields are counted (required + recommended). Repeater fields
	 * are excluded from the score because their count is unbounded and not
	 * meaningful as a completion signal.
	 *
	 * Fires 'buddynext_profile_completion_changed' only when the percentage
	 * actually differs from the last persisted value (bn_profile_completion_pct
	 * user meta) — never on a mere recalculation. Consumers treat the hook as a
	 * member action (wb-gamification awards points on it), so firing it per
	 * cache miss meant every profile pageview on a non-persistent-object-cache
	 * site re-attempted an award: a cooldown toast on every page and a
	 * refresh-to-farm-points exploit.
	 *
	 * @param int $user_id User to score.
	 * @return array {
	 *     @type int $percent            Overall completion percentage (0–100).
	 *     @type int $required_filled    Number of required fields filled.
	 *     @type int $required_total     Total required fields.
	 *     @type int $recommended_filled Number of non-required fields filled.
	 *     @type int $recommended_total  Total non-required fields.
	 * }
	 */
	public function get_completion_score( int $user_id ): array {
		$cache_key = "completion_{$user_id}_" . self::definitions_stamp();
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (array) $cached;
		}

		global $wpdb;

		// Fetch only flat-group fields for completion scoring.
		// No user input in this query — safe static interpolation.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fields = $wpdb->get_results(
			"SELECT f.id, f.is_required
			 FROM {$wpdb->prefix}bn_profile_fields f
			 INNER JOIN {$wpdb->prefix}bn_profile_groups g ON g.id = f.group_id
			 WHERE g.type = 'flat' AND f.is_active = 1
			 ORDER BY f.sort_order ASC, f.id ASC",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// A failed read is not a score: nothing cached, no completion-changed event.
		if ( null === $fields || '' !== $wpdb->last_error ) {
			return array(
				'percent'            => 0,
				'required_filled'    => 0,
				'required_total'     => 0,
				'recommended_filled' => 0,
				'recommended_total'  => 0,
			);
		}
		$hidden = array_flip( $this->hidden_field_ids() );
		$fields = array_values( array_filter( (array) $fields, static fn( array $f ): bool => ! isset( $hidden[ (int) ( $f['id'] ?? 0 ) ] ) ) );

		if ( empty( $fields ) ) {
			$score = array(
				'percent'            => 0,
				'required_filled'    => 0,
				'required_total'     => 0,
				'recommended_filled' => 0,
				'recommended_total'  => 0,
			);

			wp_cache_set( $cache_key, $score, self::CACHE_GROUP, self::COMPLETION_CACHE_TTL );
			$this->maybe_fire_completion_changed( $user_id, 0 );

			return $score;
		}

		$field_ids    = array_column( $fields, 'id' );
		$placeholders = implode( ', ', array_fill( 0, count( $field_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// `value <> ''` alone cannot answer "did the member fill this in?" — the
		// boolean sanitiser stores '0' for an unticked box, so a SQL-only test
		// counted every untouched checkbox as filled. The rows are re-judged in PHP
		// through FieldType::is_filled(), the same predicate get_strength() and
		// render_display() use, so all three agree. The `value <> ''` stays as a
		// cheap pre-filter — it discards the overwhelming majority of empty rows
		// before they cross the wire.
		$filled_rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT field_id, value FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND entry_index = 0 AND field_id IN ({$placeholders}) AND value IS NOT NULL AND value <> ''",
				...array_merge( array( $user_id ), $field_ids )
			),
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fields_by_id = array();
		foreach ( $fields as $bn_field ) {
			$fields_by_id[ (int) $bn_field['id'] ] = $bn_field;
		}

		$filled_set = array();
		foreach ( (array) $filled_rows as $bn_row ) {
			$bn_field_id = (int) $bn_row['field_id'];
			$bn_def      = $fields_by_id[ $bn_field_id ] ?? array();

			if ( \BuddyNext\Profile\FieldType::is_filled( $bn_def, $bn_row['value'] ) ) {
				$filled_set[ $bn_field_id ] = true;
			}
		}

		$required_total     = 0;
		$required_filled    = 0;
		$recommended_total  = 0;
		$recommended_filled = 0;

		foreach ( $fields as $field ) {
			$is_required = (bool) $field['is_required'];
			$is_filled   = isset( $filled_set[ $field['id'] ] );

			if ( $is_required ) {
				++$required_total;
				if ( $is_filled ) {
					++$required_filled;
				}
			} else {
				++$recommended_total;
				if ( $is_filled ) {
					++$recommended_filled;
				}
			}
		}

		$total_fields = $required_total + $recommended_total;
		$total_filled = $required_filled + $recommended_filled;
		$percent      = $total_fields > 0 ? (int) round( ( $total_filled / $total_fields ) * 100 ) : 0;

		$score = array(
			'percent'            => $percent,
			'required_filled'    => $required_filled,
			'required_total'     => $required_total,
			'recommended_filled' => $recommended_filled,
			'recommended_total'  => $recommended_total,
		);

		wp_cache_set( $cache_key, $score, self::CACHE_GROUP, self::COMPLETION_CACHE_TTL );
		$this->maybe_fire_completion_changed( $user_id, $percent );

		return $score;
	}

	/**
	 * Fire 'buddynext_profile_completion_changed' only on a real change.
	 *
	 * Compares against the last persisted percentage in user meta so the hook
	 * keeps its contract (a change happened) on sites without a persistent
	 * object cache, where get_completion_score() recalculates on every request.
	 * The first-ever calculation records the baseline silently — viewing a
	 * profile is not a completion change.
	 *
	 * @param int $user_id User whose completion was calculated.
	 * @param int $percent Freshly calculated completion percentage.
	 */
	private function maybe_fire_completion_changed( int $user_id, int $percent ): void {
		$stored = get_user_meta( $user_id, 'bn_profile_completion_pct', true );

		if ( '' !== $stored && (int) $stored === $percent ) {
			return;
		}

		update_user_meta( $user_id, 'bn_profile_completion_pct', $percent );

		if ( '' === $stored ) {
			return;
		}

		/**
		 * Fires when a user's profile completion percentage changes.
		 *
		 * Guaranteed to fire only on an actual value change (never on a mere
		 * recalculation), so consumers may treat it as a member action.
		 *
		 * @param int $user_id User whose completion changed.
		 * @param int $percent New completion percentage (0-100).
		 */
		do_action( 'buddynext_profile_completion_changed', $user_id, $percent );
	}

	/**
	 * Return the member-facing profile-strength checklist and percentage.
	 *
	 * This is the metric behind the Profile Strength ring, the mobile hero
	 * chip, and member-facing rewards: every task is VISIBLE and actionable,
	 * so finishing the checklist always lands on 100%. It is intentionally
	 * different from get_completion_score(), whose all-fields percentage feeds
	 * REST/analytics but gave members no task list — driving member-visible
	 * surfaces off it left the ring stuck below 100% with no way to see what
	 * was missing, and let reward systems promise a "profile completed" award
	 * the member could never trigger.
	 *
	 * The task list is derived from the LIVE schema (see the granularity rules
	 * at the derivation below) — never from seeded field/group keys or
	 * hardcoded names, because site owners rename labels, delete the preset
	 * sections, and build custom schemas. Renames and custom fields flow
	 * through automatically; the buddynext_profile_strength_tasks filter
	 * remains the per-site override.
	 *
	 * @param int        $user_id Profile owner.
	 * @param array|null $profile Optional preloaded get_profile( $user_id, $user_id )
	 *                            output — callers that already hold it (the profile
	 *                            template) pass it to avoid a second load.
	 * @return array{tasks: array<int, array{label: string, done: bool}>, done: int, total: int, percent: int}
	 */
	public function get_strength( int $user_id, ?array $profile = null ): array {
		if ( null === $profile ) {
			$profile = $this->get_profile( $user_id, $user_id );
		}

		$groups = array();
		if ( is_array( $profile ) ) {
			foreach ( (array) ( $profile['groups'] ?? array() ) as $group ) {
				if ( isset( $group['group_key'] ) ) {
					$groups[ (string) $group['group_key'] ] = $group;
				}
			}
		}

		// SCHEMA-DRIVEN, never keyed on seeded field/group keys or English names:
		// site owners rename labels, delete the preset groups, and build custom
		// schemas, so tasks derive from what the schema actually contains.
		// GROUP-BASED granularity — one task per GROUP, so the checklist stays
		// scannable regardless of how many fields a group holds:
		// - Flat groups (basics, skills, interests, social links, any custom
		// cluster) -> one rollup task per group, done when any field is filled.
		// - Repeater groups (work experience, education, customs) -> one task
		// per group, done when it has at least one non-empty entry.
		// "Filled" is a per-type question — see FieldType::is_filled(). This used to
		// be a bare non-empty-string test, which counted an unticked checkbox
		// (stored as '0' by the boolean sanitiser) as filled and ticked Work
		// Experience and Education for members who had entered nothing.
		$filled = static fn( array $field, $value ): bool => \BuddyNext\Profile\FieldType::is_filled( $field, $value );

		$tasks = array();

		foreach ( $groups as $group ) {
			$group_label = (string) ( $group['label'] ?? '' );

			if ( 'repeater' === ( $group['type'] ?? 'flat' ) ) {
				$has_entry = false;
				foreach ( (array) ( $group['entries'] ?? array() ) as $entry ) {
					foreach ( (array) $entry as $f ) {
						if ( is_array( $f ) && isset( $f['field_key'] ) && $filled( $f, $f['value'] ?? '' ) ) {
							$has_entry = true;
							break 2;
						}
					}
				}
				$tasks[] = array(
					'label' => sprintf(
						/* translators: %s: profile section name (owner-defined, e.g. "Work Experience"). */
						__( 'Add %s', 'buddynext' ),
						$group_label
					),
					'done'  => $has_entry,
				);
				continue;
			}

			$fields = array_filter( (array) ( $group['fields'] ?? array() ), 'is_array' );
			if ( array() === $fields ) {
				continue;
			}

			// GROUP-BASED: one rollup task per flat group (system or not), done when
			// any field in the group is filled. System flat groups previously emitted
			// one task PER FIELD, which flooded the checklist with per-field noise
			// ("Add Bio", "Add Headline", a duplicated "Add Genres", "Add Seed
			// Public/Members/…" — screenshot 2026-07-19). One task per GROUP keeps the
			// checklist scannable and still surfaces which SECTIONS are unfilled, which
			// is what a member acts on. Repeater groups already roll up per group above.
			$any_filled = false;
			$req_empty  = false;
			foreach ( $fields as $f ) {
				if ( $filled( $f, $f['value'] ?? '' ) ) {
					$any_filled = true;
				} elseif ( ! empty( $f['is_required'] ) ) {
					$req_empty = true;
				}
			}
			// An empty REQUIRED field keeps the section open, so the ring never reads 100%
			// while something the site insists on is still blank.
			$any_filled = $any_filled && ! $req_empty;
			$tasks[]    = array(
				'label' => sprintf(
					/* translators: %s: profile section name (owner-defined, e.g. "Work Experience"). */
					__( 'Add %s', 'buddynext' ),
					$group_label
				),
				'done'  => $any_filled,
			);
		}

		/*
		 * The photos. Neither was in the model at all, so the meter could point a
		 * member at text fields while never mentioning the one thing that would
		 * actually finish their profile — a member who tapped "Skip for now" on
		 * the onboarding photo step was told their profile was incomplete and
		 * never told why.
		 *
		 * This is a missing INPUT, not a wrong one: get_strength() is deliberately
		 * schema-driven over field groups and stays that way. Avatar and cover are
		 * not profile fields and never will be, so they are added here as two
		 * ordinary tasks, before the filter, which means a site can still remove
		 * or reword them exactly like any other.
		 *
		 * has_custom_avatar() rather than "is there an avatar_url": there is
		 * ALWAYS an avatar_url, because AvatarService falls back to generated
		 * initials. Counting that as done would make this task unaskable.
		 */
		$bn_avatars = buddynext_service( 'avatars' );

		if ( is_object( $bn_avatars ) && method_exists( $bn_avatars, 'has_custom_avatar' ) ) {
			$tasks[] = array(
				'label' => __( 'Add a profile photo', 'buddynext' ),
				'done'  => $bn_avatars->has_custom_avatar( $user_id ),
			);
			$tasks[] = array(
				'label' => __( 'Add a cover image', 'buddynext' ),
				'done'  => '' !== $bn_avatars->get_cover_url( $user_id ),
			);
		}

				/**
		 * Filter the profile-strength checklist for a member.
		 *
		 * The defaults above cover BuddyNext's installer-created system schema
		 * (bio / headline / location are the deletion-protected core fields) and
		 * are existence-filtered, but a site running a custom profile schema can
		 * replace or extend the checklist here — each task is
		 * array{label: string, done: bool}. The percentage, the Profile Strength
		 * ring, and the buddynext_profile_strength_changed hook all follow
		 * whatever this filter returns.
		 *
		 * @param array      $tasks   Task list: array{label: string, done: bool}[].
		 * @param int        $user_id Profile owner.
		 * @param array|null $profile get_profile() output the tasks were derived from.
		 */
		$tasks = (array) apply_filters( 'buddynext_profile_strength_tasks', $tasks, $user_id, $profile );

		$total   = count( $tasks );
		$done    = count( array_filter( array_column( $tasks, 'done' ) ) );
		$percent = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;

		$this->maybe_fire_strength_changed( $user_id, $percent );

		return array(
			'tasks'   => $tasks,
			'done'    => $done,
			'total'   => $total,
			'percent' => $percent,
		);
	}

	/**
	 * Fire 'buddynext_profile_strength_changed' only on a real change.
	 *
	 * Same change-gate pattern as maybe_fire_completion_changed(): compared
	 * against the last persisted percentage in user meta, first calculation
	 * records the baseline silently.
	 *
	 * @param int $user_id Profile owner.
	 * @param int $percent Freshly calculated strength percentage.
	 */
	private function maybe_fire_strength_changed( int $user_id, int $percent ): void {
		$stored = get_user_meta( $user_id, 'bn_profile_strength_pct', true );

		if ( '' !== $stored && (int) $stored === $percent ) {
			return;
		}

		update_user_meta( $user_id, 'bn_profile_strength_pct', $percent );

		if ( '' === $stored ) {
			return;
		}

		/**
		 * Fires when a member's profile-strength percentage changes.
		 *
		 * Strength is the curated member-facing checklist (the Profile Strength
		 * ring) — the metric the member actually sees. Reward systems keying a
		 * "profile completed" promise should listen HERE (percent === 100), not
		 * to buddynext_profile_completion_changed, whose all-fields score can
		 * stay below 100 forever while the member's widget says "All set".
		 * Guaranteed to fire only on an actual value change.
		 *
		 * @param int $user_id Member whose profile strength changed.
		 * @param int $percent New strength percentage (0-100).
		 */
		do_action( 'buddynext_profile_strength_changed', $user_id, $percent );
	}

	/**
	 * Write or refresh this user's entry in bn_search_index.
	 *
	 * Called after profile saves so the search index stays current. The `content`
	 * column carries the member's headline, bio, and every PUBLIC searchable
	 * profile-field value (the bn_field_{key} mirror is written public-only, so
	 * private values are never indexed), making a member findable by their profile
	 * attributes — not just their display name — in BOTH the unified search and the
	 * directory search (which both read this one index). Title stays the display name.
	 *
	 * @param int $user_id User to index.
	 */
	public function index_user( int $user_id ): void {
		$wp_user = get_userdata( $user_id );

		if ( ! $wp_user ) {
			return;
		}

		$parts        = array();
		$member_parts = array();
		$identity     = $this->identity_rows( array( $user_id ) )[ $user_id ] ?? array();

		// Same tiers as the mirrors below: a value hidden from strangers must not make
		// its owner findable by searching for it.
		foreach ( $identity as $field ) {
			if ( '' === $field['value'] ) {
				continue;
			}
			if ( 'public' === $field['visibility'] ) {
				$parts[] = $field['value'];
			} elseif ( 'members' === $field['visibility'] ) {
				$member_parts[] = $field['value'];
			}
		}
		// PUBLIC searchable field values → content (matched for everyone, including strangers).
		// MEMBERS-tier values            → content_members (matched only for a logged-in viewer).
		//
		// Two columns, not one column plus a filter, because the anonymous query then never even
		// NAMES content_members — the privacy boundary is structural instead of conditional, and
		// there is no flag left to get wrong.
		// A group the member's plan locks is hidden from every other viewer (get_profile()), so its
		// values must not make them findable either. Same filter, same owner; a plan change re-runs
		// this method (Pro fires buddynext_index_user), so nothing waits for a full reindex.
		$locked_keys = array();
		foreach ( $this->get_fields() as $group ) {
			$group_key = (string) ( $group['group_key'] ?? '' );
			/** This filter is documented in ProfileService::get_profile(). */
			if ( '' === $group_key || ! empty( $group['is_system'] ) || ! (bool) apply_filters( 'buddynext_profile_group_locked', false, $group_key, $user_id ) ) {
				continue;
			}
			foreach ( (array) ( $group['fields'] ?? array() ) as $locked_field ) {
				$locked_keys[ 'bn_field_' . sanitize_key( (string) ( $locked_field['field_key'] ?? '' ) ) ] = true;
			}
		}

		$directory = buddynext_service( 'member_directory' );
		if ( is_object( $directory ) && method_exists( $directory, 'searchable_mirror_keys' ) ) {
			foreach ( $directory->searchable_mirror_keys() as $mirror_key ) {
				if ( isset( $locked_keys[ (string) $mirror_key ] ) ) {
					continue;
				}
				$mirror_val = (string) get_user_meta( $user_id, (string) $mirror_key, true );
				if ( '' !== $mirror_val ) {
					$parts[] = $mirror_val;
				}

				// Same field, members-tier mirror.
				$members_key = self::MEMBERS_MIRROR_PREFIX . substr( (string) $mirror_key, strlen( 'bn_field_' ) );
				$members_val = (string) get_user_meta( $user_id, $members_key, true );
				if ( '' !== $members_val ) {
					$member_parts[] = $members_val;
				}
			}
		}
		// A profile closed to strangers keeps only its name in the index, whatever its fields say.
		if ( 'public' !== buddynext_service( 'privacy' )->get_preference( $user_id, 'profile_visibility' ) ) {
			$parts        = array();
			$member_parts = array();
		}
		$content         = trim( implode( ' ', array_values( array_unique( $parts ) ) ) );
		$content_members = trim( implode( ' ', array_values( array_unique( $member_parts ) ) ) );

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}bn_search_index
				    (object_type, object_id, title, content, content_members, author_id, visibility, created_at, updated_at)
				 VALUES ('user', %d, %s, %s, %s, %d, 'public', UTC_TIMESTAMP(), UTC_TIMESTAMP())
				 ON DUPLICATE KEY UPDATE title = VALUES(title), content = VALUES(content), content_members = VALUES(content_members), updated_at = UTC_TIMESTAMP()",
				$user_id,
				$wp_user->display_name,
				$content,
				$content_members,
				$user_id
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
	}

	/**
	 * Update a profile group's metadata.
	 *
	 * Allowed $data keys: label, visibility, sort_order, intro, type_restriction.
	 * Unknown keys are ignored. Busts 'all_groups' and 'all_fields' cache keys.
	 *
	 * @param int   $id   Profile group ID.
	 * @param array $data Associative array of fields to update.
	 * @return void
	 */
	public function update_group( int $id, array $data ): void {
		global $wpdb;

		$update = array();
		$format = array();

		if ( isset( $data['label'] ) ) {
			$update['label'] = sanitize_text_field( (string) $data['label'] );
			$format[]        = '%s';
		}

		if ( isset( $data['visibility'] ) ) {
			$update['visibility'] = sanitize_key( (string) $data['visibility'] );
			$format[]             = '%s';
		}

		if ( isset( $data['sort_order'] ) ) {
			$update['sort_order'] = (int) $data['sort_order'];
			$format[]             = '%d';
		}

		// Help text shown above the group's fields on the edit and sign-up forms.
		// An empty string clears it.
		if ( isset( $data['intro'] ) ) {
			$update['intro'] = sanitize_textarea_field( (string) $data['intro'] );
			$format[]        = '%s';
		}

		// Which member type (if any) the group is limited to. array_key_exists, not
		// isset: null is the meaningful "clear the restriction" value. The caller
		// validates the slug is live; this only sanitises and writes it.
		if ( array_key_exists( 'type_restriction', $data ) ) {
			$restriction                = $data['type_restriction'];
			$update['type_restriction'] = ( null === $restriction || '' === $restriction ) ? null : sanitize_key( (string) $restriction );
			$format[]                   = '%s';
		}

		if ( empty( $update ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_groups',
			$update,
			array( 'id' => $id ),
			$format,
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();
	}

	/**
	 * Re-point every group restricted to one member-type slug at another slug, or
	 * clear it with null. One statement — used when a member type is renamed
	 * (slug -> new slug) or deleted (slug -> null), so MemberTypeService writes the
	 * type_restriction column through the service that owns it rather than raw.
	 * Flushes the definition cache that column lives in.
	 *
	 * @param string|null $from_slug Slug the groups are currently restricted to.
	 * @param string|null $to_slug   New slug, or null to clear the restriction.
	 * @return void
	 */
	public function reassign_type_restriction( ?string $from_slug, ?string $to_slug ): void {
		$from_slug = null === $from_slug ? '' : sanitize_key( $from_slug );
		if ( '' === $from_slug ) {
			return;
		}
		$to_value = ( null === $to_slug || '' === $to_slug ) ? null : sanitize_key( $to_slug );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_groups',
			array( 'type_restriction' => $to_value ),
			array( 'type_restriction' => $from_slug ),
			array( '%s' ),
			array( '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		self::flush_definition_cache();
	}

	/**
	 * Delete a profile group.
	 *
	 * All fields belonging to the group are deleted first via delete_field(),
	 * which cascades to bn_profile_values. The group row is removed last.
	 * Busts 'all_groups' and 'all_fields' cache keys. System groups cannot be
	 * deleted (returns WP_Error).
	 *
	 * @param int $id Profile group ID.
	 * @return true|\WP_Error True on success; WP_Error('system_group') for a built-in group.
	 */
	public function delete_group( int $id ) {
		global $wpdb;

		// Guard: system groups (Basic Info, etc.) must never be destroyed — deleting
		// one cascades away its fields and every member's stored values. The admin UI
		// only hides the button, so without this guard a direct DELETE request wipes a
		// core group and all its data.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$is_system = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT is_system FROM {$wpdb->prefix}bn_profile_groups WHERE id = %d", $id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 === $is_system ) {
			return new \WP_Error(
				'system_group',
				__( 'This is a built-in profile group and cannot be deleted.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Cascade: delete each field (and its stored values) first.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$field_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_profile_fields WHERE group_id = %d",
				$id
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		foreach ( (array) $field_ids as $field_id ) {
			// Force: the group itself passed the system-group guard above, so its
			// fields go with it even if one carries a (misplaced) system flag.
			$this->delete_field( (int) $field_id, true );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_profile_groups',
			array( 'id' => $id ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();

		return true;
	}

	/**
	 * Migrate a field's stored values when its TYPE changes, so existing values
	 * survive the change instead of becoming unreadable in the new type's format.
	 *
	 * The conversion this exists for: a system field like `location` is text-only
	 * and cannot be deleted, so the way to make it a map is to CHANGE ITS TYPE,
	 * not create a duplicate map field. A location (map) field stores
	 * {address,lat,lng} JSON; a plain-text location ("Lucknow, ...") is wrapped as
	 * that address with no coordinates, so the hero and About keep showing it
	 * immediately and the pin fills in when the member next edits and the geocoder
	 * resolves the address (no synchronous geocoding of every value at change time,
	 * which would hammer the geocoder).
	 *
	 * Other conversions leave values untouched — FieldType::display_text() degrades
	 * a mismatched value gracefully rather than this guessing a lossy transform.
	 *
	 * One bulk UPDATE, so a field with 100k values migrates without a per-row loop.
	 * Idempotent: a value already in JSON-object form (starts with '{') is skipped.
	 *
	 * @param int    $field_id  Field whose type changed.
	 * @param string $from_type Previous type.
	 * @param string $to_type   New type.
	 * @return void
	 */
	public function convert_field_values( int $field_id, string $from_type, string $to_type ): void {
		if ( $field_id <= 0 || $from_type === $to_type ) {
			return;
		}

		global $wpdb;

		// text-like -> location: wrap the address string as the map field's JSON.
		if ( 'location' === $to_type && in_array( $from_type, array( 'text', 'textarea', 'url' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_profile_values
						SET value = JSON_OBJECT('address', value, 'lat', NULL, 'lng', NULL)
					  WHERE field_id = %d
						AND value <> ''
						AND LEFT(value, 1) <> '{'",
					$field_id
				)
			);
		}

		// location -> text-like: unwrap the {address,lat,lng} JSON back to the plain
		// address string. Without this the downgraded field renders raw JSON on the
		// hero and About tab (a text field has no reader for the map shape). Only
		// JSON-object rows are touched; a value already plain text is left as is.
		if ( 'location' === $from_type && in_array( $to_type, array( 'text', 'textarea', 'url' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_profile_values
						SET value = COALESCE( JSON_UNQUOTE( JSON_EXTRACT( value, '$.address' ) ), '' )
					  WHERE field_id = %d
						AND value <> ''
						AND LEFT(value, 1) = '{'
						AND JSON_VALID( value )",
					$field_id
				)
			);
		}
	}

	/**
	 * Why this field may not move to $to_group — or null when the move is safe.
	 *
	 * A field's values key on (user_id, field_id, entry_index), never on the
	 * group, so relocating a field is normally pure metadata and every stored
	 * value survives untouched. The exception is the pair of groups disagreeing
	 * about what `entry_index` MEANS:
	 *
	 *   flat -> repeater   safe. Every existing value sits at entry_index 0 and
	 *                      simply becomes the first entry. Nothing is hidden.
	 *   repeater -> flat   lossy IF anyone has entries past the first. A flat
	 *                      group renders entry 0 only, so entries 1..n would stop
	 *                      appearing while still sitting in the table - the member
	 *                      sees data vanish and the owner sees no error.
	 *
	 * Note the second case is refused only when the data actually exists. A
	 * repeater nobody has filled past one entry moves to flat with nothing at
	 * stake, and blocking it on the group's type alone would refuse a safe move
	 * for a hypothetical.
	 *
	 * Public because there are TWO doors to this table: this service (REST) and
	 * the admin screen's own $wpdb->update(). The admin path asks this rather
	 * than re-deriving the rule, so the two cannot drift into disagreeing about
	 * which moves are safe - the same reasoning as FieldType::is_searchable_applicable().
	 *
	 * @param int $id         Field being moved.
	 * @param int $from_group Group it is in now.
	 * @param int $to_group   Group it would move to.
	 * @return \WP_Error|null Error to return to the caller, or null if the move is fine.
	 */
	public function field_move_blocker( int $id, int $from_group, int $to_group ): ?\WP_Error {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$types = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type FROM {$wpdb->prefix}bn_profile_groups WHERE id IN ( %d, %d )",
				$from_group,
				$to_group
			),
			OBJECT_K
		);

		if ( ! isset( $types[ $to_group ] ) ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new \WP_Error(
				'bn_group_not_found',
				__( 'That profile field group does not exist.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$from_type = isset( $types[ $from_group ] ) ? (string) $types[ $from_group ]->type : 'flat';
		$to_type   = (string) $types[ $to_group ]->type;

		if ( 'repeater' !== $from_type || 'flat' !== $to_type ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return null;
		}

		$affected = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}bn_profile_values
				  WHERE field_id = %d AND entry_index > 0",
				$id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 0 === $affected ) {
			return null;
		}

		return new \WP_Error(
			'bn_field_move_would_hide_entries',
			sprintf(
				/* translators: %d: number of members who have more than one entry for this field. */
				_n(
					'This field cannot move to a non-repeating group: %d member has more than one entry, and only the first would still be shown. Move it to another repeating group, or remove the extra entries first.',
					'This field cannot move to a non-repeating group: %d members have more than one entry, and only the first would still be shown. Move it to another repeating group, or remove the extra entries first.',
					$affected,
					'buddynext'
				),
				$affected
			),
			array(
				'status'           => 409,
				'affected_members' => $affected,
			)
		);
	}

	/**
	 * Update a profile field definition.
	 *
	 * Allowed $data keys: label, type, options (null, array, or JSON string),
	 * description, placeholder, is_required, is_searchable, show_on_register,
	 * show_in_header, visibility, sort_order.
	 * Unknown keys are ignored.
	 * When 'options' is an array it is json_encoded before saving.
	 * Busts 'all_fields' cache key.
	 *
	 * A type that is not in the registry is REFUSED: create_field()'s route has
	 * always rejected one, but this path would write it straight into the column,
	 * leaving a field with no render or save pipeline that nothing could display
	 * and no one could repair from the UI.
	 *
	 * @param int   $id   Profile field ID.
	 * @param array $data Associative array of fields to update.
	 * @return true|\WP_Error True on success (including a no-op), error on a refused type.
	 */
	public function update_field( int $id, array $data ): bool|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT f.type, f.visibility, f.is_searchable, f.is_active, f.group_id, g.type AS group_type
				 FROM {$wpdb->prefix}bn_profile_fields f
				 LEFT JOIN {$wpdb->prefix}bn_profile_groups g ON g.id = f.group_id
				 WHERE f.id = %d",
				$id
			),
			ARRAY_A
		);

		if ( ! $current ) {
			return new \WP_Error(
				'bn_field_not_found',
				__( 'Profile field not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$stored_type = (string) $current['type'];
		$stored_vis  = (string) $current['visibility'];

		if ( isset( $data['type'] ) ) {
			$requested_type = sanitize_key( (string) $data['type'] );
			if ( ! array_key_exists( $requested_type, FieldType::types() ) ) {
				return new \WP_Error(
					'bn_invalid_field_type',
					sprintf(
						/* translators: %s: the rejected field type slug. */
						__( 'Unknown field type: %s.', 'buddynext' ),
						$requested_type
					),
					array( 'status' => 400 )
				);
			}
		}

		// The type / visibility this field will HAVE once this update lands. Both
		// gates below reason about the outcome, not the submitted fragment.
		$next_type = isset( $data['type'] ) ? sanitize_key( (string) $data['type'] ) : $stored_type;
		$next_vis  = isset( $data['visibility'] ) ? sanitize_key( (string) $data['visibility'] ) : $stored_vis;

		$update = array();
		$format = array();

		/*
		 * is_searchable only means something for a type that backs a free-text
		 * mirror AND a visibility whose values reach an index — the identical rule
		 * the admin builder enforces, now read from one place so the two doors to
		 * this table cannot drift.
		 *
		 * The flag is also RE-EVALUATED when type or visibility changes, even if
		 * the caller did not mention is_searchable: flipping a searchable text
		 * field to Private otherwise left is_searchable=1 stored against a
		 * combination that can never be honoured.
		 */
		$searchable_applicable = FieldType::is_searchable_applicable( $next_type, $next_vis );

		if ( isset( $data['is_searchable'] ) ) {
			$data['is_searchable'] = ( $data['is_searchable'] && $searchable_applicable ) ? 1 : 0;
		} elseif ( ! $searchable_applicable && 1 === (int) $current['is_searchable'] ) {
			$data['is_searchable'] = 0;
		}

		if ( isset( $data['label'] ) ) {
			$update['label'] = sanitize_text_field( (string) $data['label'] );
			$format[]        = '%s';
		}

		if ( isset( $data['type'] ) ) {
			$update['type'] = sanitize_key( (string) $data['type'] );
			$format[]       = '%s';
		}

		if ( array_key_exists( 'options', $data ) ) {
			if ( null === $data['options'] ) {
				$update['options'] = null;
				$format[]          = '%s';
			} elseif ( is_array( $data['options'] ) ) {
				$update['options'] = wp_json_encode( $data['options'] );
				$format[]          = '%s';
			} else {
				$update['options'] = (string) $data['options'];
				$format[]          = '%s';
			}
		}

		if ( isset( $data['description'] ) ) {
			$update['description'] = sanitize_text_field( (string) $data['description'] );
			$format[]              = '%s';
		}

		if ( isset( $data['placeholder'] ) ) {
			$update['placeholder'] = sanitize_text_field( (string) $data['placeholder'] );
			$format[]              = '%s';
		}

		if ( isset( $data['width'] ) ) {
			$update['width'] = FieldType::sanitize_width( $data['width'] );
			$format[]        = '%s';
		}

		if ( isset( $data['is_required'] ) ) {
			$update['is_required'] = (int) $data['is_required'];
			$format[]              = '%d';
		}

		if ( isset( $data['is_searchable'] ) ) {
			$update['is_searchable'] = (int) $data['is_searchable'];
			$format[]                = '%d';
		}

		if ( isset( $data['show_on_register'] ) ) {
			$update['show_on_register'] = (int) $data['show_on_register'];
			$format[]                   = '%d';
		}

		if ( isset( $data['show_in_header'] ) ) {
			$update['show_in_header'] = (int) $data['show_in_header'];
			$format[]                 = '%d';
		}

		// Off hides the field from members; nothing stored is touched.
		if ( isset( $data['is_active'] ) ) {
			$update['is_active'] = $data['is_active'] ? 1 : 0;
			$format[]            = '%d';
		}

		if ( isset( $data['visibility'] ) ) {
			$update['visibility'] = sanitize_key( (string) $data['visibility'] );
			$format[]             = '%s';
		}

		if ( isset( $data['sort_order'] ) ) {
			$update['sort_order'] = (int) $data['sort_order'];
			$format[]             = '%d';
		}

		// Moving the field to another group. Values key on field_id, never on the
		// group, so the move itself is metadata and every stored value survives -
		// EXCEPT where the two groups disagree about what entry_index means, which
		// is what field_move_blocker() weighs.
		if ( isset( $data['group_id'] ) ) {
			$bn_next_group = (int) $data['group_id'];

			if ( $bn_next_group !== (int) $current['group_id'] ) {
				$bn_blocked = $this->field_move_blocker( $id, (int) $current['group_id'], $bn_next_group );
				if ( null !== $bn_blocked ) {
					return $bn_blocked;
				}

				$update['group_id'] = $bn_next_group;
				$format[]           = '%d';
			}
		}

		if ( empty( $update ) ) {
			return true;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_fields',
			$update,
			array( 'id' => $id ),
			$format,
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();

		// The type changed — migrate existing values into the new type's storage
		// format so they survive it. The admin editor has always done this; the
		// REST path did not, so a type change over REST rewrote the definition and
		// left every stored value encoded for the OLD type, unreadable by the new
		// one. Same call, same guard, same order as the admin path.
		if ( $next_type !== $stored_type ) {
			$this->convert_field_values( $id, $stored_type, $next_type );
		}

		// Mirror the admin editor: announce the definition change so existing
		// members' search mirrors are backfilled when is_searchable/visibility
		// flips (rebuild_field_mirror is wired to this in Plugin.php). Without
		// this the REST path would persist the toggle but leave stale mirrors.
		do_action( 'buddynext_profile_field_updated', $id );

		// A searchable repeater sub-field has no per-field mirror rebuild (above covers flat
		// fields only), so turning it Off or On would leave the search index stale until each
		// member saved again. Queue the existing paged full reindex instead.
		if ( isset( $update['is_active'] ) && (int) $current['is_active'] !== $update['is_active']
			&& ! empty( $current['is_searchable'] ) && 'flat' !== (string) $current['group_type'] ) {
			\BuddyNext\Search\SearchService::schedule_reindex_all();
		}

		return true;
	}

	/**
	 * Delete a profile field and all its stored values.
	 *
	 * Removes all rows from bn_profile_values where field_id = $id first,
	 * then removes the field definition row from bn_profile_fields.
	 * Busts 'all_fields' cache key.
	 *
	 * System fields (is_system = 1: bio, headline, location) cannot be deleted —
	 * search indexing, directory cards/filters, and the profile hero read them
	 * by key, so removing one silently breaks those surfaces. The admin UI hides
	 * the delete control, but this guard is the enforcement: a direct REST or
	 * admin-post request is refused. Owners can still relabel, reorder, or
	 * change visibility on a system field.
	 *
	 * @param int  $id    Profile field ID.
	 * @param bool $force Internal: bypass the system-field guard. Only
	 *                    delete_group() passes true, so a (non-system) group
	 *                    delete can cascade through its fields.
	 * @return true|\WP_Error True on success; WP_Error('system_field') for a protected field.
	 */
	public function delete_field( int $id, bool $force = false ): bool|\WP_Error {
		global $wpdb;

		// Capture the field key before removing the definition so its search-
		// mirror usermeta (bn_field_{key}, written by sync_search_mirror) can be
		// purged across every user — otherwise stale mirrors linger and can leak
		// into search results. is_system rides the same lookup for the guard.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$def = $wpdb->get_row(
			$wpdb->prepare( "SELECT field_key, is_system FROM {$wpdb->prefix}bn_profile_fields WHERE id = %d", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$field_key = is_array( $def ) ? (string) ( $def['field_key'] ?? '' ) : '';

		if ( ! $force && is_array( $def ) && ! empty( $def['is_system'] ) ) {
			return new \WP_Error(
				'system_field',
				__( 'This is a core field used by search and member cards - it cannot be deleted.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Delete the field definition FIRST so the field disappears from every
		// surface (admin row, edit form, profile view — all join on the
		// definition) immediately; the orphaned bn_profile_values rows are then
		// purged in the background (§4.3), never as one unbounded DELETE that
		// could hold a lock storm at 100k members.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_profile_fields',
			array( 'id' => $id ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Purge the search-mirror usermeta for this field across all users.
		if ( '' !== $field_key ) {
			delete_metadata( 'user', 0, 'bn_field_' . $field_key, '', true );
		}

		self::flush_definition_cache();

		// Batched value purge (§4.3, BACKGROUND-JOBS.md pattern 2: reactive
		// single-shot). With Action Scheduler present the worker chunks through
		// bn_profile_values and re-enqueues itself while full batches remain;
		// absent AS the same worker drains inline, still bounded per query.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( 'buddynext_purge_field_values', array( $id ), 'buddynext' );
		} else {
			while ( self::VALUE_PURGE_BATCH === $this->purge_field_values( $id ) ) {
				continue;
			}
		}

		return true;
	}

	/**
	 * Delete one bounded batch of orphaned values for a removed field.
	 *
	 * Runs as the buddynext_purge_field_values Action Scheduler worker (group
	 * 'buddynext'); a full batch re-enqueues itself for the next chunk. The
	 * field definition is already gone when this runs, so every reader
	 * (INNER JOIN on bn_profile_fields) ignores the rows in the interim.
	 *
	 * @param int $field_id Deleted field whose stored values to purge.
	 * @return int Rows deleted this batch.
	 */
	public function purge_field_values( int $field_id ): int {
		if ( $field_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}bn_profile_values WHERE field_id = %d LIMIT %d",
				$field_id,
				self::VALUE_PURGE_BATCH
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( self::VALUE_PURGE_BATCH === $deleted && function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( 'buddynext_purge_field_values', array( $field_id ), 'buddynext' );
		}

		return $deleted;
	}

	/**
	 * Count DISTINCT members holding a stored value for any of the given fields.
	 *
	 * One indexed COUNT (field_idx on bn_profile_values) — powers the
	 * impact-confirm on destructive deletes (§4.2: "permanently deletes values
	 * for N members") for both single fields and whole groups.
	 *
	 * @param int[] $field_ids Field definition ids.
	 * @return int
	 */
	public function count_users_with_field_values( array $field_ids ): int {
		$field_ids = array_values( array_filter( array_map( 'intval', $field_ids ) ) );
		if ( empty( $field_ids ) ) {
			return 0;
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $field_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}bn_profile_values WHERE field_id IN ({$placeholders})",
				...$field_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Members holding a stored value in any of the given fields, one page at a time.
	 *
	 * Keyset-paginated on user_id so a background job can walk every member with an
	 * answer at any site size without deep OFFSET scans.
	 *
	 * @since 1.2.1
	 *
	 * @param int[] $field_ids     Field ids.
	 * @param int   $after_user_id Return only user ids greater than this (0 = from the start).
	 * @param int   $limit         Page size (1-500).
	 * @return int[] Ascending user ids.
	 */
	public function user_ids_with_field_values( array $field_ids, int $after_user_id, int $limit ): array {
		$field_ids = array_values( array_filter( array_map( 'intval', $field_ids ) ) );
		if ( empty( $field_ids ) ) {
			return array();
		}

		global $wpdb;

		$limit        = max( 1, min( 500, $limit ) );
		$placeholders = implode( ', ', array_fill( 0, count( $field_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM {$wpdb->prefix}bn_profile_values WHERE field_id IN ({$placeholders}) AND user_id > %d ORDER BY user_id ASC LIMIT %d",
				...array_merge( $field_ids, array( $after_user_id, $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Per-field and per-group affected-member counts for the field manager.
	 *
	 * Two aggregate queries total (never one COUNT per row) so the admin screen
	 * renders the §4.2 impact numbers at any schema size. Keys are definition
	 * ids; a field/group with no stored values is simply absent from its map.
	 *
	 * @return array{fields: array<int, int>, groups: array<int, int>}
	 */
	public function value_user_counts(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$field_rows = $wpdb->get_results(
			"SELECT field_id, COUNT(DISTINCT user_id) AS users
			   FROM {$wpdb->prefix}bn_profile_values
			  GROUP BY field_id",
			ARRAY_A
		);

		$group_rows = $wpdb->get_results(
			"SELECT f.group_id, COUNT(DISTINCT v.user_id) AS users
			   FROM {$wpdb->prefix}bn_profile_values v
			  INNER JOIN {$wpdb->prefix}bn_profile_fields f ON f.id = v.field_id
			  GROUP BY f.group_id",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$fields = array();
		foreach ( (array) $field_rows as $row ) {
			$fields[ (int) $row['field_id'] ] = (int) $row['users'];
		}

		$groups = array();
		foreach ( (array) $group_rows as $row ) {
			$groups[ (int) $row['group_id'] ] = (int) $row['users'];
		}

		return array(
			'fields' => $fields,
			'groups' => $groups,
		);
	}

	/**
	 * Move a profile group one position up or down.
	 *
	 * Swaps sort_order with the adjacent group in the ordered list.
	 * Does nothing if the group is already at the boundary.
	 * Busts 'all_groups' and 'all_fields' cache keys.
	 *
	 * @param int    $id        Profile group ID.
	 * @param string $direction 'up' or 'down'.
	 * @return void
	 */
	public function reorder_group( int $id, string $direction ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all = $wpdb->get_results(
			"SELECT id, sort_order FROM {$wpdb->prefix}bn_profile_groups ORDER BY sort_order ASC, id ASC",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = array_column( $all, 'id' );
		$pos = array_search( (string) $id, $ids, true );

		if ( false === $pos ) {
			return;
		}

		$swap_pos = 'up' === $direction ? $pos - 1 : $pos + 1;

		if ( ! isset( $ids[ $swap_pos ] ) ) {
			return;
		}

		$a_id    = (int) $ids[ $pos ];
		$b_id    = (int) $ids[ $swap_pos ];
		$a_order = (int) $all[ $pos ]['sort_order'];
		$b_order = (int) $all[ $swap_pos ]['sort_order'];

		// Ensure distinct values so the swap is meaningful.
		if ( $a_order === $b_order ) {
			$a_order = (int) $pos;
			$b_order = (int) $swap_pos;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_groups',
			array( 'sort_order' => $b_order ),
			array( 'id' => $a_id ),
			array( '%d' ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_groups',
			array( 'sort_order' => $a_order ),
			array( 'id' => $b_id ),
			array( '%d' ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();
	}

	/**
	 * Move a profile field one position up or down within its group.
	 *
	 * Swaps sort_order with the adjacent field that shares the same group_id.
	 * Does nothing if the field is already at the boundary.
	 * Busts 'all_fields' cache key.
	 *
	 * @param int    $id        Profile field ID.
	 * @param string $direction 'up' or 'down'.
	 * @return void
	 */
	public function reorder_field( int $id, string $direction ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$group_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT group_id FROM {$wpdb->prefix}bn_profile_fields WHERE id = %d",
				$id
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		if ( $group_id <= 0 ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, sort_order FROM {$wpdb->prefix}bn_profile_fields WHERE group_id = %d ORDER BY sort_order ASC, id ASC",
				$group_id
			),
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = array_column( $all, 'id' );
		$pos = array_search( (string) $id, $ids, true );

		if ( false === $pos ) {
			return;
		}

		$swap_pos = 'up' === $direction ? $pos - 1 : $pos + 1;

		if ( ! isset( $ids[ $swap_pos ] ) ) {
			return;
		}

		$a_id    = (int) $ids[ $pos ];
		$b_id    = (int) $ids[ $swap_pos ];
		$a_order = (int) $all[ $pos ]['sort_order'];
		$b_order = (int) $all[ $swap_pos ]['sort_order'];

		// Ensure distinct values so the swap is meaningful.
		if ( $a_order === $b_order ) {
			$a_order = (int) $pos;
			$b_order = (int) $swap_pos;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_fields',
			array( 'sort_order' => $b_order ),
			array( 'id' => $a_id ),
			array( '%d' ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_profile_fields',
			array( 'sort_order' => $a_order ),
			array( 'id' => $b_id ),
			array( '%d' ),
			array( '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_definition_cache();
	}

	/**
	 * Return a flat array of all field definitions (with group_id and group type).
	 *
	 * Used internally by save_profile() and get_completion_score() to build
	 * field lookup maps without the group nesting.
	 *
	 * Fields the owner turned Off are left out unless $include_inactive is set.
	 *
	 * @param bool $include_inactive Include fields the owner turned Off.
	 * @return array[] Each element: id, group_id, group_type, field_key, type,
	 *                 options, is_required, is_searchable, visibility, group_visibility.
	 */
	public function get_flat_fields( bool $include_inactive = false ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				f.id,
				f.group_id,
				g.group_key  AS group_key,
				g.type       AS group_type,
				g.visibility AS group_visibility,
				g.type_restriction AS group_type_restriction,
				f.field_key,
				f.label,
				f.type,
				f.options,
				f.description,
				f.placeholder,
				f.is_required,
				f.is_searchable,
				f.is_system,
				f.is_active,
				f.visibility,
				f.sort_order
			 FROM {$wpdb->prefix}bn_profile_fields f
			 INNER JOIN {$wpdb->prefix}bn_profile_groups g ON g.id = f.group_id
			 WHERE f.is_active = 1 OR %d = 1
			 ORDER BY f.sort_order ASC, f.id ASC",
				$include_inactive ? 1 : 0
			),
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			static function ( array $row ): array {
				return array(
					'id'                     => (int) $row['id'],
					'group_id'               => (int) $row['group_id'],
					'group_key'              => (string) ( $row['group_key'] ?? '' ),
					'group_type'             => $row['group_type'],
					'group_visibility'       => $row['group_visibility'] ?? 'public',
					'group_type_restriction' => (string) ( $row['group_type_restriction'] ?? '' ),
					'field_key'              => $row['field_key'],
					'label'                  => $row['label'] ?? $row['field_key'],
					'type'                   => $row['type'],
					'options'                => isset( $row['options'] ) ? json_decode( (string) $row['options'], true ) : null,
					'description'            => (string) ( $row['description'] ?? '' ),
					'placeholder'            => (string) ( $row['placeholder'] ?? '' ),
					'is_required'            => (bool) $row['is_required'],
					'is_searchable'          => (bool) $row['is_searchable'],
					'is_system'              => (bool) ( $row['is_system'] ?? false ),
					'is_active'              => (bool) ( $row['is_active'] ?? true ),
					'visibility'             => $row['visibility'] ?? 'public',
					'sort_order'             => (int) $row['sort_order'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * How far up the visibility hierarchy a viewer can read.
	 *
	 * The counterpart to {@see self::visibility_rank()}: that one ranks how
	 * restrictive a FIELD is, this one ranks what the VIEWER is entitled to, on the
	 * same scale. A field is readable when its rank is not greater than the viewer's.
	 *
	 * Having only the first half is what caused the bug this replaced. The read path
	 * asked one question per tier - "is it `followers` and are they a follower" -
	 * which made each tier an independent gate instead of a level in a hierarchy, so
	 * a confirmed connection was refused followers-tier fields. Ranking both sides
	 * makes the hierarchy cumulative by construction: a new tier added to the enum
	 * gets ordered once, here and in visibility_rank(), instead of needing a fresh
	 * condition at every call site.
	 *
	 * Deliberately max() rather than an if/elseif ladder. Today a follower or a
	 * connection is necessarily also logged in, so the flags nest - but nothing in
	 * this class enforces that, and a ladder would silently return the wrong rank
	 * the day they stop nesting.
	 *
	 * The owner is not represented here; callers short-circuit on ownership before
	 * consulting a rank, because an owner reads their own `private` fields and
	 * `private` is deliberately above every viewer rank.
	 *
	 * @param bool $viewer_is_member     Viewer is a logged-in non-owner.
	 * @param bool $viewer_is_follower   Viewer follows the owner.
	 * @param bool $viewer_is_connection Viewer is a confirmed connection of the owner.
	 * @return int Highest visibility rank this viewer may read (0 = public only).
	 */
	private static function viewer_visibility_rank( bool $viewer_is_member, bool $viewer_is_follower, bool $viewer_is_connection ): int {
		$rank = self::visibility_rank( 'public' );

		if ( $viewer_is_member ) {
			$rank = max( $rank, self::visibility_rank( 'members' ) );
		}
		if ( $viewer_is_follower ) {
			$rank = max( $rank, self::visibility_rank( 'followers' ) );
		}
		if ( $viewer_is_connection ) {
			$rank = max( $rank, self::visibility_rank( 'connections' ) );
		}

		return $rank;
	}

	/**
	 * Visibility restrictiveness rank (higher = more restrictive).
	 *
	 * Order per spec: private > connections > followers > members > public.
	 * `members` = any logged-in member (broader than followers/connections, but
	 * narrower than the public web).
	 *
	 * @param string $visibility One of the visibility_enum values.
	 * @return int Rank; unknown values fall back to the most restrictive (private).
	 */
	private static function visibility_rank( string $visibility ): int {
		$ranks = array(
			'public'      => 0,
			'members'     => 1,
			'followers'   => 2,
			'connections' => 3,
			'private'     => 4,
		);

		// An unknown value silently ranking as public would leak a field that was
		// meant to be restricted. Surface it (the safe rank stays the MOST
		// restrictive, not public) so a bad ENUM is caught instead of hidden.
		if ( ! isset( $ranks[ $visibility ] ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( sprintf( 'Unknown profile-field visibility "%s"; treating as private.', $visibility ) ),
				'1.0.0'
			);
			return 4;
		}

		return $ranks[ $visibility ];
	}

	/**
	 * Clamp a member-chosen visibility to the owner's ceiling.
	 *
	 * The ceiling is the GROUP's visibility, not the field's. The field is only a
	 * default now (see effective_visibility), so clamping to it would mean a
	 * members-only field default could never be published by the member it
	 * belongs to - the exact one-way ratchet that made "members-only by default,
	 * public if you ask" impossible to express.
	 *
	 * An owner who needs a hard floor sets it on the GROUP, where it binds every
	 * field inside and cannot be loosened by anyone.
	 *
	 * @param string|null $chosen  Member-submitted visibility, or null (no choice).
	 * @param string      $ceiling Group visibility - the loosest the member may go.
	 * @return string|null Clamped visibility, or null when no member choice was made.
	 */
	private function clamp_visibility( ?string $chosen, string $ceiling ): ?string {
		if ( null === $chosen || '' === $chosen ) {
			return null;
		}

		$allowed = array( 'public', 'members', 'followers', 'connections', 'private' );
		if ( ! in_array( $chosen, $allowed, true ) ) {
			return null;
		}

		// A looser-than-the-ceiling choice is clamped up to the ceiling.
		if ( self::visibility_rank( $chosen ) < self::visibility_rank( $ceiling ) ) {
			return $ceiling;
		}

		return $chosen;
	}

	/**
	 * Compute the effective visibility of a stored value.
	 *
	 * Two layers, and which is which matters:
	 *
	 *   GROUP visibility is the owner's CEILING. Nothing inside the group is ever
	 *   looser than it, whoever asks.
	 *   FIELD visibility is the DEFAULT a value takes when the member has not
	 *   chosen. The member's own choice REPLACES it rather than being max()'d
	 *   against it, which is what makes the choice real.
	 *
	 * The field used to be a floor as well, folded into the same most-restrictive
	 * pass as the group. That made the member's control a one-way ratchet - they
	 * could only ever tighten - so a members-only field default would have removed
	 * "public" from the picker entirely and the member could never opt back in.
	 * Owner decision 2026-08-09: new fields default to members-only, and a member
	 * must still be able to publish one. Both are only possible if the field is a
	 * default and the group is the ceiling.
	 *
	 * This is the single predicate for BOTH display and search indexing.
	 * get_profile() used to re-implement the ladder inline, and the two copies
	 * disagreed on a NULL entry visibility: the display copy read it as `public`,
	 * this one skipped it. They matched only while everything was seeded public.
	 *
	 * @param array       $field            Field definition (group_visibility + visibility).
	 * @param string|null $entry_visibility The member's stored choice, or null when they made none.
	 * @return string Effective visibility (visibility_enum value).
	 */
	private function effective_visibility( array $field, ?string $entry_visibility ): string {
		$chosen = ( null !== $entry_visibility && '' !== $entry_visibility )
			? $entry_visibility
			: (string) ( $field['visibility'] ?? 'public' );

		$ceiling = (string) ( $field['group_visibility'] ?? 'public' );

		return self::visibility_rank( $ceiling ) > self::visibility_rank( $chosen ) ? $ceiling : $chosen;
	}

	/**
	 * Write or delete the bn_field_{key} usermeta search mirror per the
	 * searchable_mirror contract.
	 *
	 * The mirror exists ONLY when the field is searchable, its type is free-text
	 * searchable, AND the value's effective visibility resolves to `public` — so
	 * directory search is inherently privacy-safe without per-row checks. Multi
	 * types mirror the comma-joined option LABELS for human-readable matching.
	 * Any other case deletes the mirror.
	 *
	 * @param int         $user_id          User the value belongs to.
	 * @param array       $field            Flat field definition.
	 * @param string      $stored_value     Sanitised value as stored (multi → comma-joined slugs).
	 * @param string|null $entry_visibility Clamped per-entry override, or null.
	 * @return void
	 */
	private function sync_search_mirror( int $user_id, array $field, string $stored_value, ?string $entry_visibility ): void {
		$public_key  = 'bn_field_' . $field['field_key'];
		$members_key = self::MEMBERS_MIRROR_PREFIX . $field['field_key'];
		$type        = isset( $field['type'] ) ? (string) $field['type'] : 'text';

		// Nothing loaded can read this payload — Pro deactivated while its field
		// types are still configured. LEAVE the existing mirror exactly as it is.
		//
		// Writing here is wrong in both directions: the raw JSON poisons the index
		// (members became findable by searching "lat"), and clearing it silently
		// destroys the good address Pro wrote while it was active, which no owner
		// would connect to a deactivation weeks earlier. Leaving it means search
		// keeps working on the last known-good text and starts working correctly
		// again the moment Pro returns — with no member re-saving anything.
		if ( \BuddyNext\Profile\FieldType::is_unreadable_payload( $field, $stored_value ) ) {
			return;
		}

		$indexable = ! empty( $field['is_searchable'] )
			&& \BuddyNext\Profile\FieldType::is_text_searchable( $type )
			&& '' !== $stored_value;

		$visibility = $this->effective_visibility( $field, $entry_visibility );

		// The mirror a value lands in is decided by WHO MAY SEE IT, and nothing else.
		//
		// `public`  → bn_field_{key}   → indexed into search_index.content         → anyone.
		// `members` → bn_mfield_{key}  → indexed into search_index.content_members → logged in.
		// anything else (followers / connections / private) → NO mirror at all.
		//
		// Before this, only `public` was ever mirrored, so a field marked searchable but visible
		// to members was silently un-searchable: the owner ticked the box, saved, and nothing told
		// them it could not work (Zoho #40859). Ticking "searchable" on a members-visible field now
		// means what an owner would assume it means — a logged-in member can find it, a stranger
		// cannot.
		//
		// followers / connections stay unindexed on purpose: answering them means resolving the
		// searcher's relationship to every candidate at query time, which is a different (and much
		// heavier) feature.
		//
		// The field editor no longer OFFERS "searchable" for those visibilities — the control is
		// hidden and cleared, and ProfileFieldsManager refuses the combination on save
		// (SEARCHABLE_VISIBILITY) — so this branch is now unreachable from the admin rather than a
		// silent no-op behind a ticked box. It stays as the enforcement of last resort for values
		// arriving from anywhere else.
		//
		// This comment previously claimed the admin already said so. It did not: there was no such
		// string anywhere in the admin or its JS, and a reader would have concluded the case was
		// handled when the box quietly did nothing.
		$public_value  = ( $indexable && 'public' === $visibility ) ? $this->mirror_value( $field, $stored_value ) : '';
		$members_value = ( $indexable && 'members' === $visibility ) ? $this->mirror_value( $field, $stored_value ) : '';

		$this->write_mirror( $user_id, $public_key, $public_value );
		$this->write_mirror( $user_id, $members_key, $members_value );
	}

	/**
	 * Write or delete one search-mirror usermeta row.
	 *
	 * @param int    $user_id  Member.
	 * @param string $meta_key Mirror key.
	 * @param string $value    Value; '' deletes the mirror.
	 * @return void
	 */
	private function write_mirror( int $user_id, string $meta_key, string $value ): void {
		if ( '' === $value ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			delete_user_meta( $user_id, $meta_key );

			return;
		}

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		update_user_meta( $user_id, $meta_key, $value );
	}

	/**
	 * Recompute the search mirror AND the FULLTEXT search index for every member
	 * who has a value for a field after its definition changes (is_searchable
	 * toggled, default visibility changed). Hooked to
	 * buddynext_profile_field_updated so an admin edit backfills existing members
	 * instead of waiting for each of them to re-save their profile.
	 *
	 * Two stores must move together:
	 *   1. the bn_field_{key} usermeta mirror (sync_search_mirror), and
	 *   2. the bn_search_index.content FULLTEXT column (index_user), which is what
	 *      BOTH the members directory and unified search actually read.
	 * Backfilling only (1) — the previous behaviour — left existing members
	 * unfindable by the newly-searchable field until each re-saved their profile.
	 *
	 * Big-site shape: the value rows are walked in keyset batches of
	 * MIRROR_REBUILD_BATCH (cursor persisted per field) and each batch re-enqueues
	 * itself on its own hook via Action Scheduler, so a 100k-member field flip
	 * never runs inline in the admin request. The per-user reindex is likewise
	 * queued (buddynext_async_index_user), which also dodges the per-request
	 * static memo in MemberDirectoryService::searchable_mirror_keys() — each queued
	 * run resolves a fresh key list.
	 *
	 * Flat fields only — the bn_field_{key} mirror is single-valued per user.
	 *
	 * @param int $field_id Edited field ID.
	 * @return void
	 */
	public function rebuild_field_mirror( int $field_id ): void {
		if ( $field_id <= 0 ) {
			return;
		}

		// Bust the definition caches BEFORE any indexing runs. ProfileFieldsManager
		// fires buddynext_profile_field_updated *before* it clears 'all_fields', and
		// searchable_mirror_keys() derives its key list from get_fields() — so
		// without this the reindex would read the pre-edit field definitions and
		// rebuild the index with the OLD searchable key list.
		self::flush_definition_cache();
		// The wp_cache key was being cleared while a per-request memo of the SAME list was not, so
		// anything that had already asked in this request kept indexing with the pre-edit key list.
		MemberDirectoryService::flush_mirror_keys_memo();

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$def = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT f.field_key, f.type, f.is_searchable, f.options,
				        f.visibility AS visibility, g.visibility AS group_visibility, g.type AS group_type
				 FROM {$wpdb->prefix}bn_profile_fields f
				 INNER JOIN {$wpdb->prefix}bn_profile_groups g ON g.id = f.group_id
				 WHERE f.id = %d",
				$field_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $def || 'flat' !== $def['group_type'] ) {
			// Repeater fields have no single-valued mirror; nothing to backfill.
			delete_option( self::MIRROR_CURSOR_OPTION . $field_id );
			return;
		}

		$field = array(
			'field_key'        => (string) $def['field_key'],
			'type'             => (string) $def['type'],
			'is_searchable'    => (int) $def['is_searchable'],
			'options'          => isset( $def['options'] ) ? json_decode( (string) $def['options'], true ) : null,
			'visibility'       => (string) $def['visibility'],
			'group_visibility' => (string) $def['group_visibility'],
		);

		$is_multi   = \BuddyNext\Profile\FieldType::is_multi_entry( (string) $def['type'] );
		$queued     = function_exists( 'as_enqueue_async_action' );
		$cursor     = (int) get_option( self::MIRROR_CURSOR_OPTION . $field_id, 0 );
		$batch_size = self::MIRROR_REBUILD_BATCH;

		do {
			$rows   = $this->field_value_batch( $field_id, $is_multi, $cursor, $batch_size );
			$found  = count( $rows );
			$cursor = $this->rebuild_mirror_batch( $rows, $field, $queued, $field_id );

			if ( $found < $batch_size ) {
				// Last batch — the rebuild is complete.
				delete_option( self::MIRROR_CURSOR_OPTION . $field_id );
				return;
			}

			if ( $queued ) {
				// Park the cursor and hand the next batch to Action Scheduler. The
				// only listener on this hook is rebuild_field_mirror() itself
				// (Plugin.php), so re-firing it resumes exactly here. Queued once: a
				// field saved twice resumes from the same parked cursor.
				update_option( self::MIRROR_CURSOR_OPTION . $field_id, $cursor, false );
				\BuddyNext\Core\CronScheduler::enqueue_once( 'buddynext_profile_field_updated', array( $field_id ) );
				return;
			}

			// No Action Scheduler on this host: finish inline, batch by batch, so a
			// searchable flip is never silently left half-applied.
		} while ( true );
	}

	/**
	 * Fetch one keyset batch of a field's stored values, ordered by user_id.
	 *
	 * Keyset (user_id > cursor) rather than OFFSET so the walk stays index-backed
	 * and cannot skip or repeat rows when members save concurrently.
	 *
	 * @param int  $field_id Field whose values to read.
	 * @param bool $is_multi Whether the field is multi-entry (one row per pick).
	 * @param int  $cursor   Last user_id processed (0 = start).
	 * @param int  $limit    Maximum rows to return.
	 * @return array<int, array<string, mixed>> Rows of user_id, value, entry_visibility.
	 */
	private function field_value_batch( int $field_id, bool $is_multi, int $cursor, int $limit ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $is_multi ) {
			// Set-valued field: one row per pick — rejoin every user's picks so the
			// rebuilt mirror covers the full selection, not just entry 0.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id,
					        GROUP_CONCAT(value ORDER BY entry_index SEPARATOR ',') AS value,
					        MIN(entry_visibility) AS entry_visibility
					 FROM {$wpdb->prefix}bn_profile_values
					 WHERE field_id = %d AND user_id > %d
					 GROUP BY user_id
					 ORDER BY user_id ASC
					 LIMIT %d",
					$field_id,
					$cursor,
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, value, entry_visibility
					 FROM {$wpdb->prefix}bn_profile_values
					 WHERE field_id = %d AND entry_index = 0 AND user_id > %d
					 ORDER BY user_id ASC
					 LIMIT %d",
					$field_id,
					$cursor,
					$limit
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (array) $rows;
	}

	/**
	 * Rewrite the usermeta mirror + reindex each member in one rebuild batch.
	 *
	 * @param array<int, array<string, mixed>> $rows   Value rows (user_id ASC).
	 * @param array<string, mixed>             $field  Flat field definition.
	 * @param bool                             $queued Whether Action Scheduler is available.
	 * @param int                              $field_id The field being rebuilt.
	 * @return int The highest user_id processed (the next keyset cursor).
	 */
	private function rebuild_mirror_batch( array $rows, array $field, bool $queued, int $field_id ): int {
		$cursor   = 0;
		$first    = 0;
		$to_index = false;

		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];

			$this->sync_search_mirror(
				$user_id,
				$field,
				(string) $row['value'],
				$row['entry_visibility'] ?? null
			);

			// Rebuild bn_search_index.content for this member. Queued when possible:
			// buddynext_index_user runs index_user() INLINE by design
			// (SearchIndexListener), which would mean one FULLTEXT upsert per member
			// inside the admin request.
			if ( $queued ) {
				$to_index = true;
				$first    = $first > 0 ? $first : $user_id;
			} else {
				do_action( 'buddynext_index_user', $user_id );
			}

			$cursor = max( $cursor, $user_id );
		}

		// One action for the whole batch, not one per member: a field flip on a
		// 100k-member site queued 100k actions and about 300k log rows. Rows come
		// in user_id order, so the batch is the range first..cursor of this field.
		if ( $to_index ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( 'buddynext_async_index_users', array( $field_id, $first, $cursor ), 'buddynext' );
		}

		return $cursor;
	}

	/**
	 * Map a stored value to its human-readable mirror representation.
	 *
	 * Choice types (select, radio, and the multiselect family) store option
	 * SLUGS; the mirror must record the option LABELS, because the mirror is what
	 * directory search matches against and members search for what they can see.
	 *
	 * A slug is not a quiet variation on its label — sanitize_title() runs
	 * remove_accents(), which is locale-dependent and lossy in both directions:
	 *
	 *   - German (de_DE): 'Flügelhorn' slugs to 'fluegelhorn' (ü -> ue), while the
	 *     search term 'Flügelhorn' collates to 'flugelhorn' under utf8mb4_*_ci
	 *     (ü -> u). Mirroring the slug made the member PERMANENTLY unfindable.
	 *     On an English site the same code is harmless (ü -> u on both sides),
	 *     which is exactly why this was reported as "cannot reproduce".
	 *   - Any locale: 'French Horn' slugs to 'french-horn', so every multi-word
	 *     label was unfindable on every site.
	 *
	 * FieldType::searchable_text() already resolves every type to its label text,
	 * so this delegates rather than keeping a second, subtly-wrong copy of that
	 * mapping. The caller has already established is_text_searchable() (see the
	 * $indexable gate in write_search_mirrors()), so the type gate inside
	 * searchable_text() is a no-op here.
	 *
	 * @param array  $field        Flat field definition (with decoded options).
	 * @param string $stored_value Stored value (option slug for choice types).
	 * @return string Mirror text — option LABELS for choice types, value otherwise.
	 */
	private function mirror_value( array $field, string $stored_value ): string {
		return \BuddyNext\Profile\FieldType::searchable_text( $field, $stored_value );
	}

	/**
	 * Store a custom avatar URL for the given user and bust all related caches.
	 *
	 * Routes all avatar writes through the service layer so that the profile
	 * cache (which embeds the avatar URL) is always invalidated after a change.
	 *
	 * @param int    $user_id Target user ID.
	 * @param string $url     Absolute URL of the uploaded avatar image.
	 * @return void
	 */
	public function update_avatar( int $user_id, string $url ): void {
		update_user_meta( $user_id, 'bn_avatar', $url );
		// Bust profile cache — avatar URL is embedded in cached profile payload.
		$this->bust_profile_cache( $user_id );
	}

	/**
	 * Delete every stored profile-field value for a user (the canonical
	 * bn_profile_values rows). Used when removing an account — e.g. the demo
	 * seeder's cleanup — so values do not orphan after the user is gone. The
	 * searchable usermeta mirror is removed by wp_delete_user with the rest of
	 * the user's meta; shared field DEFINITIONS are never touched.
	 *
	 * @param int $user_id User whose stored values to clear.
	 * @return void
	 */
	public function delete_user_values( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'bn_profile_values', array( 'user_id' => $user_id ), array( '%d' ) );
		$this->bust_profile_cache( $user_id );
	}

	/**
	 * Whether the current request is a person opening a page.
	 *
	 * A profile view is recorded when the profile page is served, and "who viewed
	 * your profile" shows the viewer to the owner. Without this check the page
	 * could be requested on a member's behalf without a visit: an image, frame or
	 * script whose address is someone's profile, or a browser prefetching a link.
	 * The browser says what a request is for (Sec-Fetch-Dest, Sec-Purpose), so
	 * anything that is not a page load or an in-page navigation is not counted.
	 * Without those headers (an old browser, or a site on plain HTTP) the Accept
	 * header rules out image, media and stylesheet requests; the rest is counted.
	 *
	 * @return bool
	 */
	public static function request_is_a_page_visit(): bool {
		$purpose = isset( $_SERVER['HTTP_SEC_PURPOSE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ) ) : '';
		if ( '' === $purpose && isset( $_SERVER['HTTP_PURPOSE'] ) ) {
			$purpose = sanitize_text_field( wp_unslash( $_SERVER['HTTP_PURPOSE'] ) );
		}
		if ( '' === $purpose && isset( $_SERVER['HTTP_X_MOZ'] ) ) {
			$purpose = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MOZ'] ) ); // Older Firefox prefetch.
		}
		if ( false !== stripos( $purpose, 'prefetch' ) || false !== stripos( $purpose, 'prerender' ) ) {
			return false;
		}

		$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : '';

		// A browser sends Sec-Fetch-* only to a secure origin, so a site on plain
		// HTTP gets none. There the Accept header still tells an image, stylesheet
		// or media request from a page load.
		if ( '' === $dest ) {
			$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) ) : '';

			return ! preg_match( '#^(image|video|audio)/|^text/css#', $accept );
		}

		// 'document' is a page load; 'empty' is fetch(), which the in-page router
		// uses to navigate. Everything else is a sub-resource of some other page.
		return in_array( $dest, array( 'document', 'empty' ), true );
	}

	/**
	 * Remove the custom avatar for the given user and bust all related caches.
	 *
	 * @param int $user_id Target user ID.
	 * @return void
	 */
	public function delete_avatar( int $user_id ): void {
		delete_user_meta( $user_id, 'bn_avatar' );
		// Remove the stored image variations from disk — usermeta alone would
		// leave the uploads/bn-avatars/{user_id}/ files orphaned forever.
		( new \BuddyNext\Media\ImageStorageService() )->delete( 'avatar', 'user', $user_id );
		$this->bust_profile_cache( $user_id );
	}

	/**
	 * Apply a member's self-service member-type pick to the ASSIGNMENT system.
	 *
	 * The single write path for the `member_type` USER field — profile edit AND
	 * registration both funnel here through save_profile(). Deliberately strict,
	 * because member type is a public classification and the pivot a member must not
	 * be able to flip:
	 *   - Empty pick → no-op (never clears an existing classification).
	 *   - Member holds an admin-assigned type (self_select = 0) → no-op: only an admin
	 *     re-assigns it (Members → Member Types, or the REST assign route). A member
	 *     whose type is self-selectable may switch to another one, the same rule the
	 *     REST route applies (MemberTypeService::may_change_own_type()).
	 *   - The picked type must exist AND be self_select = 1. sanitize() already
	 *     dropped anything else to '', but re-checking here means even a direct
	 *     save_profile() caller cannot smuggle an admin-only type past the gate.
	 * On a valid first pick, assign_type() write-throughs usermeta bn_member_type +
	 * the assignment table (assigned_by = the member themselves).
	 *
	 * @param int    $user_id Member making the pick.
	 * @param string $slug    Sanitised, self_select-validated member-type slug, or ''.
	 * @return void
	 */
	private function apply_member_type_selection( int $user_id, string $slug ): void {
		if ( '' === $slug ) {
			return;
		}
		$service = function_exists( 'buddynext_service' ) ? buddynext_service( 'member_types' ) : null;
		if ( ! is_object( $service ) || ! method_exists( $service, 'assign_type' ) ) {
			return;
		}
		// A member's own edit never overrides a type the community assigned.
		if ( method_exists( $service, 'may_change_own_type' ) && ! $service->may_change_own_type( $user_id ) ) {
			return;
		}
		$type = method_exists( $service, 'get_by_slug' ) ? $service->get_by_slug( $slug ) : null;
		if ( ! is_array( $type ) || empty( $type['self_select'] ) || empty( $type['id'] ) ) {
			return;
		}
		// Re-submitting the type they already hold is not a change.
		$current = method_exists( $service, 'get_user_type' ) ? $service->get_user_type( $user_id ) : null;
		if ( is_array( $current ) && ( $current['slug'] ?? '' ) === $slug ) {
			return;
		}
		$service->assign_type( $user_id, (int) $type['id'], $user_id );
	}

	/**
	 * Persist a set-valued flat field as one bn_profile_values row per pick.
	 *
	 * The sanitised transport value is a comma-joined list (e.g. category IDs);
	 * each element is written at its ordinal entry_index, and surplus rows from
	 * a previous, larger selection are deleted. Bounded by the pick count —
	 * never a table scan. An empty value clears every row (the field reads as
	 * "no picks").
	 *
	 * @param int         $user_id          User ID.
	 * @param int         $field_id         Field ID.
	 * @param string      $joined           Sanitised comma-joined picks ('' clears all).
	 * @param string|null $entry_visibility Clamped per-entry visibility, or null.
	 * @return void
	 */
	private function save_multi_entry_value( int $user_id, int $field_id, string $joined, ?string $entry_visibility ): void {
		global $wpdb;

		$picks = '' === $joined ? array() : explode( ',', $joined );

		foreach ( $picks as $index => $pick ) {
			$this->upsert_value( $user_id, $field_id, (int) $index, (string) $pick, $entry_visibility );
		}

		// Drop rows beyond the new selection (a previous save had more picks).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}bn_profile_values
				  WHERE user_id = %d AND field_id = %d AND entry_index >= %d",
				$user_id,
				$field_id,
				count( $picks )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Insert or update a single profile value row.
	 *
	 * @param int         $user_id          User ID.
	 * @param int         $field_id         Field ID.
	 * @param int         $entry_index      Entry index (0 for flat fields).
	 * @param string      $value            Sanitised field value.
	 * @param string|null $entry_visibility Per-entry visibility override, or null to inherit group default.
	 */
	private function upsert_value( int $user_id, int $field_id, int $entry_index, string $value, ?string $entry_visibility ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_profile_values WHERE user_id = %d AND field_id = %d AND entry_index = %d",
				$user_id,
				$field_id,
				$entry_index
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		if ( null !== $existing ) {
			$update_data   = array( 'value' => $value );
			$update_format = array( '%s' );

			if ( null !== $entry_visibility ) {
				$update_data['entry_visibility'] = $entry_visibility;
				$update_format[]                 = '%s';
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_profile_values',
				$update_data,
				array(
					'user_id'     => $user_id,
					'field_id'    => $field_id,
					'entry_index' => $entry_index,
				),
				$update_format,
				array( '%d', '%d', '%d' )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$insert_data   = array(
				'user_id'     => $user_id,
				'field_id'    => $field_id,
				'entry_index' => $entry_index,
				'value'       => $value,
			);
			$insert_format = array( '%d', '%d', '%d', '%s' );

			if ( null !== $entry_visibility ) {
				$insert_data['entry_visibility'] = $entry_visibility;
				$insert_format[]                 = '%s';
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$wpdb->prefix . 'bn_profile_values',
				$insert_data,
				$insert_format
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Count posts a user has published in the trailing 7 days — the "+N this
	 * week" growth chip beside the profile post-count stat tile.
	 *
	 * @param int $user_id Profile user ID.
	 * @return int
	 */
	public function post_delta_7d( int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
				 WHERE user_id = %d AND status = 'published'
				   AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )",
				$user_id
			)
		);
	}

	/**
	 * Count followers gained in the trailing 7 days.
	 *
	 * Filters status = 'approved' so pending follow-requests (the private-account
	 * gate) don't inflate the delta, keeping it consistent with
	 * FollowService::follower_count().
	 *
	 * @param int $user_id Profile user ID.
	 * @return int
	 */
	public function follower_delta_7d( int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows
				 WHERE following_id = %d AND status = 'approved'
				   AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )",
				$user_id
			)
		);
	}

	/**
	 * Count accounts the user started following in the trailing 7 days.
	 *
	 * @param int $user_id Profile user ID.
	 * @return int
	 */
	public function following_delta_7d( int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND status = 'approved'
				   AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )",
				$user_id
			)
		);
	}

	/**
	 * Count connections accepted in the trailing 7 days (either direction).
	 *
	 * @param int $user_id Profile user ID.
	 * @return int
	 */
	public function connection_delta_7d( int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_connections
				 WHERE ( requester_id = %d OR recipient_id = %d ) AND status = 'accepted'
				   AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )",
				$user_id,
				$user_id
			)
		);
	}

	/**
	 * Headline and bio of each member, as far as this viewer may read them.
	 *
	 * The one reader for member lists: directory cards (SSR and REST), search rows,
	 * blocks, sidebars. It applies the same two gates as the profile page, so a card
	 * can never show what clicking through to the profile would hide: the owner's
	 * profile_visibility (PrivacyService)
	 * and each field's effective visibility against the viewer's rank (get_profile()).
	 *
	 * Batched: one values query plus one each for follows, connections and blocks,
	 * however many members are on the page.
	 *
	 * @param int             $viewer_id Viewer (0 = logged out).
	 * @param array<int, int> $user_ids  Members to resolve.
	 * @return array<int, array{headline: string, bio: string}> Hidden values are ''.
	 */
	public function card_identity_for( int $viewer_id, array $user_ids ): array {
		$rows = $this->identity_rows( $user_ids );

		if ( array() === $rows ) {
			return array();
		}

		$ids         = array_keys( $rows );
		$following   = array();
		$connections = array();

		if ( $viewer_id > 0 ) {
			$following   = buddynext_service( 'follows' )->following_map( $viewer_id, $ids );
			$connections = buddynext_service( 'connections' )->statuses_for( $viewer_id, $ids );
		}
		// The read rule, batched: the same answer can_view_profile() gives per member.
		$hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, $ids ) );

		$privacy = buddynext_service( 'privacy' );
		// Who may edit any profile opens a closed one, as the profile page lets a site admin.
		$viewer_edits_any = $viewer_id > 0 && buddynext_can( $viewer_id, 'buddynext-profile/edit-any' );
		$out              = array();

		foreach ( $rows as $uid => $fields ) {
			$is_owner     = $uid === $viewer_id;
			$is_follower  = ! empty( $following[ $uid ] );
			$is_connected = 'accepted' === ( $connections[ $uid ] ?? '' );

			$profile_open = $is_owner || $viewer_edits_any || (
				! isset( $hidden[ $uid ] )
				&& $privacy->profile_audience_allows( $uid, static fn(): bool => $is_follower, static fn(): bool => $is_connected )
			);

			$viewer_rank = self::viewer_visibility_rank( $viewer_id > 0, $is_follower, $is_connected );

			foreach ( $fields as $key => $field ) {
				$readable = $is_owner || ( $profile_open && self::visibility_rank( $field['visibility'] ) <= $viewer_rank );

				$out[ $uid ][ $key ] = $readable ? $field['value'] : '';
			}
		}

		return $out;
	}

	/**
	 * Stored headline and bio of each member, with the visibility each one resolves to.
	 *
	 * Values come from bn_profile_values, where they actually live: the usermeta keys
	 * are only a fallback, for a code-registered bio or a member whose only copy is
	 * the older bn_headline / description key. A fallback value takes the same
	 * visibility as the field, so hiding the field hides every copy.
	 *
	 * @param array<int, int> $user_ids Members to resolve.
	 * @return array<int, array{headline: array{value: string, visibility: string}, bio: array{value: string, visibility: string}}>
	 */
	private function identity_rows( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );

		if ( empty( $user_ids ) ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.field_key, f.visibility, f.is_active, g.visibility AS group_visibility, g.type_restriction,
				        v.user_id, v.value, v.entry_visibility
				   FROM {$wpdb->prefix}bn_profile_fields f
				   JOIN {$wpdb->prefix}bn_profile_groups g ON g.id = f.group_id
				   LEFT JOIN {$wpdb->prefix}bn_profile_values v
				          ON v.field_id = f.id AND v.entry_index = 0 AND v.user_id IN ({$placeholders})
				  WHERE f.field_key IN ('headline', 'bio')",
				...$user_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$defs   = array();
		$stored = array();

		foreach ( (array) $rows as $row ) {
			$defs[ $row['field_key'] ] = $row;

			if ( null !== $row['user_id'] ) {
				$stored[ (int) $row['user_id'] ][ $row['field_key'] ] = $row;
			}
		}

		// One query primes every member's meta; without it the loop below is an N+1.
		\BuddyNext\Profile\AvatarService::prime( $user_ids );

		$fallback_keys = array(
			'headline' => array( 'bn_headline' ),
			'bio'      => array( 'bn_field_bio', 'description' ),
		);
		$out           = array();

		foreach ( $user_ids as $uid ) {
			foreach ( $fallback_keys as $key => $meta_keys ) {
				$row   = $stored[ $uid ][ $key ] ?? null;
				$value = (string) ( $row['value'] ?? '' );

				foreach ( $meta_keys as $meta_key ) {
					if ( '' === $value ) {
						$value = (string) get_user_meta( $uid, $meta_key, true );
					}
				}

				$def = $defs[ $key ] ?? array();

				// Off wins over the stored value and every usermeta fallback.
				if ( isset( $def['is_active'] ) && 0 === (int) $def['is_active'] ) {
					$value = '';
				}

				$visibility = $this->effective_visibility(
					array(
						'visibility'       => (string) ( $def['visibility'] ?? 'public' ),
						'group_visibility' => (string) ( $def['group_visibility'] ?? 'public' ),
					),
					isset( $row['entry_visibility'] ) ? (string) $row['entry_visibility'] : null
				);

				// A group limited to a member type does not exist on other members' profiles.
				$restriction = (string) ( $def['type_restriction'] ?? '' );
				if ( '' !== $restriction && '' !== $value ) {
					$type = buddynext_service( 'member_types' )->get_user_type( $uid );
					if ( ! is_array( $type ) || (string) ( $type['slug'] ?? '' ) !== $restriction ) {
						$value = '';
					}
				}

				$out[ $uid ][ $key ] = array(
					'value'      => $value,
					'visibility' => $visibility,
				);
			}
		}

		return $out;
	}
}
