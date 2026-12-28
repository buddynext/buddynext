<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext profile field-type engine.
 *
 * The single source of truth for how every profile field type behaves across
 * all six layers: input → validate → store → display → search → privacy.
 *
 * Every consumer (ProfileService, the directory search, the edit/view
 * templates, the admin field config) delegates here so that adding a niche
 * field type is pure data (admin UI) and never code. The class is pure and
 * dependency-free: no DB access, no globals, no side effects beyond reading
 * the field definition array it is handed.
 *
 * Field definition array shape (as produced by ProfileService::get_fields):
 *
 *   [
 *     'field_key'     => 'favourite_opening',
 *     'label'         => 'Favourite Opening',
 *     'type'          => 'select',
 *     'options'       => ['Sicilian', 'Caro-Kann', ...] | null,   // JSON-decoded
 *     'is_searchable' => true|false,
 *     ...
 *   ]
 *
 * Options-bearing types (select / radio / multiselect) read their choices from
 * $field['options'] — a flat list of human-readable strings. Each option's
 * machine slug is sanitize_title() of the string; its label is the string
 * itself. multi (multiselect) values are stored as a comma-joined list of
 * option SLUGS.
 *
 * Two deliberate exceptions to the "no DB access" purity rule — the LIVE-OPTIONED
 * types. Their choices are resolved on every call rather than read from a stored
 * options snapshot, so the pick list can never drift from the owner's own data (a
 * snapshot goes stale on every rename/delete):
 *
 *   - category_multiselect     → SpaceCategoryService (see category_options()).
 *                                Values are category IDs; multi-entry storage.
 *   - member_type_multiselect  → MemberTypeService (see member_type_options()).
 *                                Values are member-type SLUGS; stored as one
 *                                comma-joined string (NOT multi-entry).
 *
 * Both service calls are object-cached, and an unavailable schema degrades to an
 * empty choice list (renderers show an empty state; sanitisation accepts nothing;
 * nothing errors). Resolving choices at USE time is also what lets a field offer
 * live choices without putting a query in the always-on registration hook.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

use WP_Error;

/**
 * Stateless field-type engine. All members are static.
 */
class FieldType {

	/**
	 * Character limits for the built-in plain-text fields. The one source for the
	 * form's maxlength and the server's refusal.
	 */
	public const TEXT_CAPS = array(
		'bio'      => 1000,
		'headline' => 160,
		'location' => 120,
		'pronouns' => 40,
	);

	/**
	 * Default limits for every other text and paragraph field (owner-made fields).
	 *
	 * A searchable text field is mirrored into usermeta and the search index, so
	 * an unlimited one let a single paste bloat both and break cards and the
	 * directory. Same source as TEXT_CAPS: the form's maxlength and the server's
	 * refusal on every write path (profile edit, REST, admin edit, sign-up).
	 */
	public const DEFAULT_TEXT_CAPS = array(
		'text'     => 255,
		'textarea' => 5000,
	);

	/**
	 * Built-in type registry.
	 *
	 * Keyed by type slug; each entry is:
	 *   'label'                 => string  Human label for the admin type picker.
	 *   'value_kind'            => string  scalar | multi | bool.
	 *   'is_choice'             => bool    Reads choices from $field['options'].
	 *   'is_searchable_capable' => bool    May expose a free-text search mirror.
	 *
	 * @var array<string,array{label:string,value_kind:string,is_choice:bool,is_searchable_capable:bool}>
	 */
	private static function builtin_types(): array {
		return array(
			'text'                    => array(
				'label'                 => __( 'Text', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => true,
			),
			'textarea'                => array(
				'label'                 => __( 'Paragraph', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => true,
			),
			'url'                     => array(
				'label'                 => __( 'URL', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => true,
			),
			'email'                   => array(
				'label'                 => __( 'Email', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => true,
			),
			'phone'                   => array(
				'label'                 => __( 'Phone', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => true,
			),
			'number'                  => array(
				'label'                 => __( 'Number', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => false,
			),
			'date'                    => array(
				'label'                 => __( 'Date', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_date'               => true,
				'is_searchable_capable' => false,
			),
			// A plain calendar YEAR (e.g. an education start/end year), stored as the
			// year string — not a full date. Renders as a bounded number spinner via
			// the type's own default_field config (html_input + min/max/step), so it
			// needs no core render case and no render filter: any registered type may
			// declare default_field to ship sane input defaults. Bounds are computed
			// per request so "max" tracks the current year.
			'year'                    => array(
				'label'                 => __( 'Year', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => false,
				'default_field'         => array(
					'html_input' => 'number',
					'min'        => 1900,
					'max'        => (int) gmdate( 'Y' ) + 10,
					'step'       => 1,
				),
				'sample_value'          => '2016',
			),
			'boolean'                 => array(
				'label'                 => __( 'Yes / No', 'buddynext' ),
				'value_kind'            => 'bool',
				'is_choice'             => false,
				'is_searchable_capable' => false,
			),
			'select'                  => array(
				'label'                 => __( 'Dropdown', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => true,
				'is_searchable_capable' => true,
			),
			'radio'                   => array(
				'label'                 => __( 'Radio', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => true,
				'is_searchable_capable' => true,
			),
			'multiselect'             => array(
				'label'                 => __( 'Multi-select', 'buddynext' ),
				'value_kind'            => 'multi',
				'is_choice'             => true,
				'is_searchable_capable' => true,
			),
			// Choices come LIVE from the owner's space categories, never from an
			// admin-authored options list — hence is_choice = false (no options
			// editor). Values are category IDs, stored one bn_profile_values row
			// per pick (see ProfileService::save_multi_entry_value()).
			'category_multiselect'    => array(
				'label'                 => __( 'Space Categories', 'buddynext' ),
				'value_kind'            => 'multi',
				'is_choice'             => false,
				'is_searchable_capable' => true,
				// Stored one bn_profile_values row per pick, so it opts into the
				// multi-entry storage path via this flag (not a hardcoded slug check).
				'multi_entry'           => true,
			),
			// Choices come LIVE from the owner's member types. Same live-options
			// contract as category_multiselect, but the values are member-type SLUGS
			// (not IDs) and they are stored as one comma-joined space-meta string, so
			// this is NOT multi-entry. Exists so a space field can offer member types
			// without baking a per-request query into the always-on registration hook.
			'member_type_multiselect' => array(
				'label'                 => __( 'Member Types', 'buddynext' ),
				'value_kind'            => 'multi',
				'is_choice'             => false,
				'is_searchable_capable' => false,
			),
			// A single member type per user — the public classification a community
			// segments members by (Student / Instructor, Buyer / Seller, …) and the
			// pivot a future engine uses for per-type profile layouts + conditional
			// fields. Unlike member_type_multiselect (a SPACE setting picking which
			// types may auto-join), this is the USER's own one type. It is NOT a
			// bn_profile_values field: it is a thin UI over the member-type ASSIGNMENT
			// (MemberTypeService — usermeta bn_member_type + bn_member_type_assignments),
			// which is the one source of truth the directory filter and the pivot read.
			// See render_member_type_input() (set-once, self_select-gated) and
			// ProfileService::apply_member_type_selection() (assign on save).
			'member_type'             => array(
				'label'                 => __( 'Member Type', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => false,
			),
			'color'                   => array(
				'label'                 => __( 'Color', 'buddynext' ),
				'value_kind'            => 'scalar',
				'is_choice'             => false,
				'is_searchable_capable' => false,
			),
		);
	}

	/**
	 * Return the full type registry, filterable by add-ons.
	 *
	 * Add-ons register new types by hooking `buddynext_field_types` and adding
	 * a slug => descriptor entry. Each descriptor MUST provide the four keys
	 * (label, value_kind, is_choice, is_searchable_capable); malformed entries
	 * are normalised so consumers can rely on the shape.
	 *
	 * @return array<string,array{label:string,value_kind:string,is_choice:bool,is_searchable_capable:bool}>
	 */
	public static function types(): array {
		/**
		 * Filter the registered profile field types.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,array> $types slug => descriptor map.
		 */
		$types = (array) apply_filters( 'buddynext_field_types', self::builtin_types() );

		$normalised = array();
		foreach ( $types as $slug => $descriptor ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug ) {
				continue;
			}
			$descriptor          = is_array( $descriptor ) ? $descriptor : array();
			$normalised[ $slug ] = array(
				'label'                 => isset( $descriptor['label'] ) ? (string) $descriptor['label'] : ucfirst( $slug ),
				'value_kind'            => in_array( $descriptor['value_kind'] ?? '', array( 'scalar', 'multi', 'bool' ), true ) ? (string) $descriptor['value_kind'] : 'scalar',
				'is_choice'             => ! empty( $descriptor['is_choice'] ),
				// A date-family type shows the "Date Format / Display As" options box.
				// Registry-driven (like is_choice) so an add-on date type — e.g. Pro's
				// date_extended — is recognised by the admin editor without editing a
				// hardcoded list in two places (PHP + JS) that drift apart.
				'is_date'               => ! empty( $descriptor['is_date'] ),
				'is_searchable_capable' => ! empty( $descriptor['is_searchable_capable'] ),
				// One bn_profile_values row per value (vs a single joined string). A
				// registry flag so a new per-row type opts in without editing a
				// hardcoded slug check in is_multi_entry().
				'multi_entry'           => ! empty( $descriptor['multi_entry'] ),
			);

			// Default input config a simple type ships so it renders without a
			// render filter: html_input plus any attributes (min/max/step/…). Merged
			// into the field at render time, with owner/field-set values winning.
			if ( isset( $descriptor['default_field'] ) && is_array( $descriptor['default_field'] ) ) {
				$normalised[ $slug ]['default_field'] = $descriptor['default_field'];
			}

			// A representative stored value, declared by the type itself.
			//
			// Part of the type contract, not test furniture: it is what lets the
			// conformance suite prove that a type renders its own storage on every
			// engine output. Only a type knows what its storage looks like, so only a
			// type can supply it — and a type that supplies none cannot be verified,
			// which is precisely how five types shipped handing back raw payloads.
			// Carried through the normaliser because this map is the only thing
			// consumers see; without it the declaration is silently dropped.
			if ( isset( $descriptor['sample_value'] ) ) {
				$normalised[ $slug ]['sample_value'] = $descriptor['sample_value'];
			}
			if ( isset( $descriptor['sample_options'] ) && is_array( $descriptor['sample_options'] ) ) {
				$normalised[ $slug ]['sample_options'] = $descriptor['sample_options'];
			}
		}

		return $normalised;
	}

	/**
	 * Resolve a raw type slug to a known type, degrading to `text`.
	 *
	 * @param string $type Requested type slug.
	 * @return string A slug guaranteed to exist in self::types().
	 */
	private static function resolve_type( string $type ): string {
		$types = self::types();
		if ( isset( $types[ $type ] ) ) {
			return $type;
		}

		return isset( $types['text'] ) ? 'text' : (string) array_key_first( $types );
	}

	/**
	 * Whether a type slug is actually registered with the engine.
	 *
	 * Distinct from resolve_type(), which silently answers 'text' for anything it
	 * does not know. That fallback is right for rendering a control and wrong for
	 * deciding whether we UNDERSTAND a stored value.
	 *
	 * @since 1.1.5
	 *
	 * @param string $type Field type slug.
	 * @return bool
	 */
	public static function is_registered_type( string $type ): bool {
		$types = self::types();
		return '' !== $type && isset( $types[ $type ] );
	}

	/**
	 * Whether a value is a structured payload we have no registered type to read.
	 *
	 * Deactivating Pro (a lapsed licence, a plan downgrade) leaves fields whose DB
	 * type is still `location` while nothing can decode them any more. resolve_type()
	 * degrades those to `text`, so free would render and INDEX the raw JSON — a
	 * member became findable by searching "lat" or "components", and re-activating
	 * Pro did not heal the mirror because it is only rewritten on the next save.
	 *
	 * Fail closed instead: show and index nothing rather than storage internals. The
	 * data is untouched, so re-activating Pro restores the real value immediately.
	 *
	 * @since 1.1.5
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Stored value.
	 * @return bool
	 */
	public static function is_unreadable_payload( array $field, $value ): bool {
		$declared = isset( $field['type'] ) ? (string) $field['type'] : '';
		if ( '' === $declared || self::is_registered_type( $declared ) ) {
			return false;
		}

		// An unregistered type holding plain text is still perfectly readable — a
		// legacy value, or a field re-typed back to text. Only structured storage
		// is unreadable without the type that wrote it.
		return is_string( $value ) && is_array( json_decode( $value, true ) );
	}

	/**
	 * Whether a type exposes a free-text search mirror.
	 *
	 * Text / textarea / url / email / phone / select / radio / multiselect are
	 * searchable; number / date / boolean / color / file are not free-text.
	 *
	 * @param string $type Field type slug.
	 * @return bool True when the type may back a searchable mirror.
	 */
	public static function is_text_searchable( string $type ): bool {
		$types = self::types();
		$type  = self::resolve_type( $type );

		return ! empty( $types[ $type ]['is_searchable_capable'] );
	}

	/**
	 * Visibility levels whose values ever reach a search mirror.
	 *
	 * ProfileService::sync_search_mirror() routes by visibility and writes NO
	 * mirror for followers / connections / private, so a field restricted to one
	 * of those can never be found by search no matter what its type supports.
	 *
	 * @since 1.1.6
	 *
	 * @var string[]
	 */
	public const SEARCHABLE_VISIBILITY = array( 'public', 'members' );

	/**
	 * Whether flagging a field searchable can actually do anything.
	 *
	 * Two gates, one rule: the TYPE must back a free-text mirror, and the
	 * VISIBILITY must be one whose values reach an index. Storing is_searchable=1
	 * outside that combination records an intent the system can never honour —
	 * the owner ticks a box, saves, and search still never finds the field.
	 *
	 * This is the single authority for that rule. The admin field builder hides
	 * the control here, the admin save normalises here, and the REST writes
	 * normalise here, so the three cannot drift apart. Previously the admin
	 * enforced it and REST did not: POST /profile-fields stored 1 against a date
	 * field, and PUT dropped the attribute entirely.
	 *
	 * @since 1.1.6
	 *
	 * @param string $type       Field type slug.
	 * @param string $visibility Field visibility slug.
	 * @return bool True when is_searchable may be stored as 1.
	 */
	public static function is_searchable_applicable( string $type, string $visibility ): bool {
		return self::is_text_searchable( $type )
			&& in_array( $visibility, self::SEARCHABLE_VISIBILITY, true );
	}

	/**
	 * The display PRESENTATION mode for a field type — how its label + value are
	 * laid out on the profile About tab. This is the whole "we can't predict the
	 * groups or fields, so render by TYPE" contract: the About renderer never
	 * knows a field's identity, only its type, and this maps every type (built-in
	 * or add-on) to one of four layouts. The VALUE itself is still produced by
	 * render_display(); this only picks the wrapper.
	 *
	 *  - `block`  full-width block (a paragraph) — textarea / long prose.
	 *  - `chips`  a row of chips — any multi-value type (multiselect, category /
	 *             member-type multiselect, and future `value_kind === 'multi'`).
	 *  - `link`   a standalone external link affordance — url.
	 *  - `inline` label + value on one line (the default) — every scalar/bool
	 *             type: text, number, date, email, phone, select, radio, boolean,
	 *             color, and any unknown type (degrades safely).
	 *
	 * Add-ons override a type's mode via the `buddynext_field_presentation` filter.
	 *
	 * @param string $type Field type slug.
	 * @return string One of: block | chips | link | inline.
	 */
	public static function presentation_for( string $type ): string {
		$type = self::resolve_type( $type );

		if ( 'textarea' === $type ) {
			$mode = 'block';
		} elseif ( 'url' === $type ) {
			$mode = 'link';
		} elseif ( 'multi' === ( self::types()[ $type ]['value_kind'] ?? 'scalar' ) ) {
			$mode = 'chips';
		} else {
			$mode = 'inline';
		}

		/**
		 * Filter the About-tab presentation mode for a field type.
		 *
		 * @param string $mode One of block|chips|link|inline.
		 * @param string $type Resolved field type slug.
		 */
		$mode = (string) apply_filters( 'buddynext_field_presentation', $mode, $type );

		return in_array( $mode, array( 'block', 'chips', 'link', 'inline' ), true ) ? $mode : 'inline';
	}

	/**
	 * Whether a placeholder can actually render inside this type's control.
	 *
	 * A placeholder is an attribute of a free-text input. The browser IGNORES it on
	 * `<input type="date">`, on `<input type="checkbox">`, on `<input type="color">`
	 * and on every `<select>` — HTML has no placeholder attribute for a select at all.
	 *
	 * This exists so the owner is never offered a setting that cannot work. The admin
	 * used to collect and store a placeholder for EVERY field type while several
	 * renderers never emitted one, which is the "an option that lies" defect: the
	 * owner configures it, believes it, and is wrong.
	 *
	 * A type may declare `supports_placeholder` in its type meta to override the
	 * default (Pro's advanced types do this for their free-text controls). The
	 * default below covers the built-in types without repeating the flag 14 times.
	 *
	 * @param string $type Field type slug.
	 * @return bool True when a placeholder attribute would actually be honoured.
	 */
	public static function supports_placeholder( string $type ): bool {
		$types = self::types();
		$type  = self::resolve_type( $type );

		if ( isset( $types[ $type ]['supports_placeholder'] ) ) {
			return (bool) $types[ $type ]['supports_placeholder'];
		}

		return in_array( $type, array( 'text', 'textarea', 'url', 'email', 'phone', 'number' ), true );
	}

	/**
	 * Normalise a field definition's options into slug => label pairs.
	 *
	 * Options are stored as a flat list of human-readable strings. Each option's
	 * machine slug is sanitize_title() of the string; the label is the string.
	 * Already-associative (slug => label) arrays are respected as-is.
	 *
	 * @param array $field Field definition.
	 * @return array<string,string> slug => label.
	 */
	private static function options( array $field ): array {
		// Live-optioned types: the choice list is the owner's own taxonomy, resolved
		// fresh on every call — never the stored options JSON. This is what lets a
		// field offer live choices without a query in the registration hook.
		$field_type = (string) ( $field['type'] ?? '' );

		if ( 'category_multiselect' === $field_type ) {
			return self::category_options();
		}

		if ( 'member_type_multiselect' === $field_type ) {
			return self::member_type_options();
		}

		$raw = $field['options'] ?? null;

		// The owner's choice list may be stored under a `choices` key. That is the
		// shape ProfileFieldsManager persists for the advanced types, so a field
		// created through the Profile Fields screen lands here rather than at the
		// top level.
		if ( is_array( $raw ) && isset( $raw['choices'] ) && is_array( $raw['choices'] ) ) {
			$raw = $raw['choices'];
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $raw as $key => $value ) {
			// A {value,label} pair — the canonical shape parse_choice_pairs() writes.
			//
			// This branch was missing, and the result was not a near miss: the whole
			// list collapsed to a single entry reading `{"array":"Array"}`, because
			// each item is an ARRAY being cast to string. Any field whose options
			// came from the Profile Fields screen therefore had no resolvable
			// choices at all on this side — display_text() could not turn a stored
			// slug back into its label, and sanitize() accepted nothing.
			if ( is_array( $value ) ) {
				$slug  = sanitize_title( (string) ( $value['value'] ?? '' ) );
				$label = (string) ( $value['label'] ?? $value['value'] ?? '' );
			} elseif ( is_int( $key ) ) {
				$label = (string) $value;
				$slug  = sanitize_title( $label );
			} else {
				$slug  = sanitize_title( (string) $key );
				$label = (string) $value;
			}

			if ( '' === $slug ) {
				continue;
			}

			$pairs[ $slug ] = '' !== $label ? $label : $slug;
		}

		return $pairs;
	}

	/**
	 * The owner's choice list for a field, as slug => label.
	 *
	 * The public face of {@see self::options()}. Add-ons that render or validate a
	 * choice-typed field MUST resolve their options through this rather than
	 * reading `$field['options']` themselves.
	 *
	 * That is not a style preference. Pro re-implemented this resolution in two
	 * places, and the two implementations disagreed with this one about which
	 * shapes exist: Pro's understood `{value,label}` lists and silently read the
	 * LABEL as the value for a flat `slug => label` map, while this one understood
	 * flat maps and collapsed a `{value,label}` list to `{"array":"Array"}`. Each
	 * was correct for the shape it was written against and wrong for the other, so
	 * whether a field worked depended on which screen had created it.
	 *
	 * @since 1.1.6
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @return array<string, string> slug => label.
	 */
	public static function option_pairs( array $field ): array {
		return self::options( $field );
	}

	/**
	 * Resolve a stored value to its canonical option slug.
	 *
	 * Stored values are slugs. Some are not, through no fault of the member: a
	 * field defined as a flat `slug => label` map was saved through Pro's own
	 * resolver, which read the label as the value, so those rows hold `Alpha`
	 * where they should hold `alpha`.
	 *
	 * Correcting the resolver alone would strand that data — the control would
	 * render with nothing selected and the next save would drop it, which is the
	 * member losing a choice they made because of a bug they never saw. So reads
	 * accept either form and normalise it, and the value corrects itself on the
	 * next save with no migration to run and nothing for an owner to do.
	 *
	 * Matching is tried in order of confidence: exact slug, slugified value, then
	 * a case-insensitive label match. An unrecognised value is slugified and
	 * returned unchanged, which is what callers did before this existed.
	 *
	 * @since 1.1.6
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param string               $value Stored or submitted value.
	 * @return string The canonical slug.
	 */
	public static function canonical_option_value( array $field, string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		$pairs = self::option_pairs( $field );

		if ( isset( $pairs[ $value ] ) ) {
			return $value;
		}

		$slug = sanitize_title( $value );
		if ( isset( $pairs[ $slug ] ) ) {
			return $slug;
		}

		foreach ( $pairs as $option_slug => $label ) {
			if ( 0 === strcasecmp( (string) $label, $value ) ) {
				return (string) $option_slug;
			}
		}

		return $slug;
	}

	/**
	 * The owner's LABELS for a stored choice value, or null if it is not one.
	 *
	 * A choice field stores slugs and shows labels. The built-in choice types each
	 * do that in their own branch, keyed on the TYPE - which works until the type
	 * is no longer registered. Deactivate Pro and a `multi_select_advanced` is
	 * resolved as plain text, so the profile prints `alpha, beta` where it used to
	 * print `Alpha, Beta`: the member's answer, in the site's internal spelling.
	 *
	 * This keys on the FIELD instead. An owner who defined a choice list meant the
	 * labels to be what people read, and that intent does not lapse with a licence.
	 *
	 * Deliberately conservative - null unless the field HAS an option list and
	 * EVERY part of the value resolves to one of its slugs. A free-text value that
	 * happens to match one option must not be quietly relabelled, and a value
	 * holding an option that has since been deleted is left alone rather than
	 * half-translated.
	 *
	 * @since 1.1.6
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param string               $value Stored value (a slug, or comma-joined slugs).
	 * @return string|null Comma-joined labels, or null when this is not a resolvable choice value.
	 */
	public static function option_labels_for( array $field, string $value ): ?string {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		$pairs = self::option_pairs( $field );
		if ( array() === $pairs ) {
			return null;
		}

		$labels = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $value ) ) ) as $part ) {
			$slug = self::canonical_option_value( $field, $part );
			if ( ! isset( $pairs[ $slug ] ) ) {
				return null;
			}
			$labels[] = (string) $pairs[ $slug ];
		}

		return array() === $labels ? null : implode( ', ', $labels );
	}

	/**
	 * Live space-category choices for category_multiselect fields.
	 *
	 * Keyed by the category ID (as a string), value = category name. Resolved
	 * from SpaceCategoryService on every call — the service response is
	 * object-cached, so this stays cheap on hot paths. Returns an empty list
	 * when the Spaces layer is unavailable or the owner has no categories:
	 * renderers then show nothing and sanitisation accepts nothing — never an
	 * error. (This is the engine's one deliberate data dependency; see the
	 * file header.)
	 *
	 * @param bool $for_members Only the categories a member may pick as an
	 *                          interest (SpaceCategoryService::get_for_members()).
	 *                          Default false: every category, for labels and
	 *                          for accepting values already saved.
	 * @return array<int|string,string> Category ID => name (PHP coerces the
	 *                                  numeric-string keys to int).
	 */
	public static function category_options( bool $for_members = false ): array {
		if ( ! class_exists( '\BuddyNext\Spaces\SpaceCategoryService' ) ) {
			return array();
		}

		$service    = new \BuddyNext\Spaces\SpaceCategoryService();
		$categories = $for_members ? $service->get_for_members() : $service->get_all();

		$pairs = array();
		foreach ( $categories as $category ) {
			$id = isset( $category['id'] ) ? (int) $category['id'] : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$pairs[ (string) $id ] = (string) ( $category['name'] ?? $id );
		}

		return $pairs;
	}

	/**
	 * The choice list a client should render for this field.
	 *
	 * Public accessor for options(). Payload builders MUST come through here rather
	 * than reading $field['options'] directly: a live-optioned type stores no options
	 * at registration (that is the whole point — no query in the registration hook),
	 * so the raw definition advertises an EMPTY pick list. Reading it directly hands
	 * the app a picker with nothing in it.
	 *
	 * @param array $field Field definition.
	 * @return array<string,string> slug => label.
	 */
	public static function choices( array $field ): array {
		return self::options( $field );
	}

	/**
	 * Live member-type choices for member_type_multiselect fields.
	 *
	 * Keyed by member-type SLUG (that is what the value stores, and what
	 * AutoJoinService matches on), value = the type's display name. Resolved from
	 * MemberTypeService on every call — get_all() is object-cached, so this stays
	 * cheap. Returns an empty list when the member-types layer is unavailable or the
	 * owner has defined no types: renderers then show an empty state and
	 * sanitisation accepts nothing — never an error.
	 *
	 * @return array<string,string> Member-type slug => name.
	 */
	public static function member_type_options(): array {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return array();
		}

		$service = buddynext_service( 'member_types' );
		if ( ! is_object( $service ) || ! method_exists( $service, 'get_all' ) ) {
			return array();
		}

		$pairs = array();
		foreach ( (array) $service->get_all() as $type ) {
			$slug = isset( $type['slug'] ) ? (string) $type['slug'] : '';
			if ( '' === $slug ) {
				continue;
			}
			$pairs[ $slug ] = (string) ( $type['name'] ?? $slug );
		}

		return $pairs;
	}

	/**
	 * Member-type choices a member may pick for THEMSELVES (self_select = 1 only).
	 *
	 * Drives the single-select `member_type` USER field. Admin-only types
	 * (self_select = 0) are pure classifications and never appear as a self-service
	 * choice — the same gate MemberTypeController enforces on the REST assign route.
	 * Keyed by slug => display name, resolved live from MemberTypeService.
	 *
	 * @return array<string,string> Self-selectable member-type slug => name.
	 */
	public static function member_type_self_select_options(): array {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return array();
		}

		$service = buddynext_service( 'member_types' );
		if ( ! is_object( $service ) || ! method_exists( $service, 'get_all' ) ) {
			return array();
		}

		$pairs = array();
		foreach ( (array) $service->get_all() as $type ) {
			if ( empty( $type['self_select'] ) ) {
				continue;
			}
			$slug = isset( $type['slug'] ) ? (string) $type['slug'] : '';
			if ( '' === $slug ) {
				continue;
			}
			$pairs[ $slug ] = (string) ( $type['name'] ?? $slug );
		}

		return $pairs;
	}

	/**
	 * Whether a type stores ONE bn_profile_values row per selected value
	 * (entry_index 0..n) instead of a single scalar row.
	 *
	 * Set-valued types keep each pick individually matchable through the
	 * (field_id, value) index — suggestion engines rely on that shape. The
	 * sanitised comma-joined value is only the in-memory transport;
	 * ProfileService splits it into rows on save and re-aggregates on read.
	 *
	 * @param string $type Field type slug.
	 * @return bool
	 */
	public static function is_multi_entry( string $type ): bool {
		// Registry-driven: a type opts into one-row-per-value storage with the
		// `multi_entry` descriptor flag, so a new per-row type works without editing
		// this literal; category_multiselect ships the flag.
		return ! empty( self::types()[ $type ]['multi_entry'] );
	}

	/**
	 * Whether a stored value represents something the member actually entered.
	 *
	 * "Is this filled in?" is a PER-TYPE question, and it was being answered by
	 * two hand-rolled predicates that both got it wrong for one type:
	 * ProfileService::get_strength()'s closure and get_completion_score()'s SQL
	 * both treated any non-empty string as filled. `boolean` is the only type in
	 * the engine whose sanitiser turns EMPTY input into a non-empty stored value
	 * — sanitize() returns '0' for an unticked box — so an untouched checkbox
	 * read as "filled" everywhere completeness was measured.
	 *
	 * That is the whole of the "Profile Strength ticks sections I never filled"
	 * report: the seeded schema's only booleans are work_current and edu_current,
	 * which is exactly why Work Experience and Education ticked while Social
	 * Links, Skills and Interests did not.
	 *
	 * render_display() already took this view — it renders '' for a falsy boolean
	 * — so the profile VIEW showed the section empty while the strength widget
	 * called it complete. This method is the single answer all three now share.
	 *
	 * Note `'0'` is filled for every other type: it is a real entry for a number
	 * field, and only `boolean` manufactures it from nothing.
	 *
	 * @since 1.1.1
	 *
	 * @param array<string, mixed> $field Field row (needs `type`).
	 * @param mixed                $value Stored or submitted value.
	 * @return bool True when the member put something there.
	 */
	public static function is_filled( array $field, $value ): bool {
		$type = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::is_filled( $field, $item ) ) {
					return true;
				}
			}

			return false;
		}

		if ( 'boolean' === $type ) {
			return self::truthy( $value );
		}

		return '' !== trim( (string) $value );
	}

	/**
	 * Whether a type holds a SET of values (chips, comma-joined transport).
	 *
	 * The three multiselect types differ in where their choices come from and in
	 * how they are stored, but every "render as chips / label as a list / expose as
	 * an array" decision is the same for all of them. One predicate so a new
	 * set-valued type cannot be added to some of those branches and forgotten in
	 * the others.
	 *
	 * @param string $type Field type slug.
	 * @return bool
	 */
	public static function is_multiselect_family( string $type ): bool {
		// Registry-driven: any type whose descriptor declares value_kind 'multi' is a
		// multi-value family, so display chips / searchable-text / rest_value treat a
		// new multi type the same way presentation_for() already does — no hardcoded
		// slug list to drift. The three built-ins all declare value_kind 'multi'.
		return 'multi' === ( self::types()[ $type ]['value_kind'] ?? '' );
	}

	/**
	 * The DOM id render_input() gives the control for a submitted field name.
	 *
	 * The id was being derived in two files that cannot see each other:
	 * render_input() built `bn-field-` + sanitize_html_class( $name ), while
	 * templates/profile/edit.php built `bn-ep-` + the key with underscores turned
	 * into dashes. The two differ twice over — prefix AND underscore handling —
	 * so every `<label for>` on the profile editor pointed at an element that does
	 * not exist. Clicking a field's label focused nothing, and a screen reader
	 * could not compute the control's accessible name (WCAG 2.1 SC 1.3.1 / 4.1.2).
	 *
	 * One function, called by both sides, so they cannot drift again.
	 *
	 * @since 1.1.1
	 *
	 * @param string $name Submitted field name, e.g. `bio` or
	 *                     `work_experience[0][work_company]`.
	 * @return string DOM id.
	 */
	public static function input_id( string $name ): string {
		return 'bn-field-' . sanitize_html_class( $name );
	}

	/**
	 * Widths an owner can give a field on the edit and sign-up forms.
	 *
	 * 'auto' keeps the by-type layout below, so a site that never sets a width
	 * renders exactly as before. GitHub #217.
	 */
	public const WIDTHS = array( 'auto', 'half', 'full' );

	/**
	 * A stored width, or 'auto' for anything unknown.
	 *
	 * @param mixed $width Raw value from a form, REST or the table.
	 * @return string One of self::WIDTHS.
	 */
	public static function sanitize_width( $width ): string {
		$width = sanitize_key( (string) $width );
		return in_array( $width, self::WIDTHS, true ) ? $width : 'auto';
	}

	/**
	 * Whether a field takes a full row of the two-column form grid.
	 *
	 * The owner's width wins; 'auto' falls back to the control's natural size
	 * (a paragraph or a group of choices needs the whole row). One rule for the
	 * Edit Profile form and the sign-up form, so a width means the same on both.
	 *
	 * @param array<string,mixed> $field Field definition (type, width).
	 * @return bool
	 */
	public static function is_full_width( array $field ): bool {
		$width = self::sanitize_width( $field['width'] ?? 'auto' );
		if ( 'auto' !== $width ) {
			return 'full' === $width;
		}
		return in_array( (string) ( $field['type'] ?? 'text' ), array( 'textarea', 'multiselect', 'radio' ), true );
	}

	/**
	 * Whether a type renders ONE labelable control that a `<label for>` may target.
	 *
	 * False for the group types: radio, member_type and the multiselect family
	 * render a `<fieldset>` of individually-labelled options, so there is no
	 * element carrying the field-level id at all. Pointing an outer `<label for>`
	 * at a fieldset is invalid HTML and does not give the group an accessible
	 * name — such a label must omit `for` (the option labels inside are already
	 * correct). `boolean` is also false: render_input() wraps its checkbox in its
	 * own `<label>`, which is a valid implicit association the editor must not
	 * duplicate.
	 *
	 * @since 1.1.1
	 *
	 * @param string $type Field type slug.
	 * @return bool
	 */
	public static function has_labelable_control( string $type ): bool {
		if ( 'boolean' === $type || 'radio' === $type || 'member_type' === $type ) {
			return false;
		}

		return ! self::is_multiselect_family( $type );
	}

	/**
	 * Split a stored multi value (comma-joined slugs) into a slug list.
	 *
	 * @param mixed $value Stored value (string of comma-joined slugs, or array).
	 * @return string[] Option slugs.
	 */
	private static function multi_values( $value ): array {
		if ( is_array( $value ) ) {
			$parts = $value;
		} else {
			$parts = explode( ',', (string) $value );
		}

		$slugs = array();
		foreach ( $parts as $part ) {
			$slug = sanitize_title( (string) $part );
			if ( '' !== $slug ) {
				$slugs[] = $slug;
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Leave a profile field alone while nothing registers its type (Pro off).
	 *
	 * Hooked on `buddynext_profile_field_is_active`, so the edit form, sign-up and
	 * every required check agree. The saved value is kept and still shown when it
	 * is readable; the field returns with the plugin that provides its type.
	 *
	 * @since 1.3.6
	 *
	 * @param mixed                $active Whether the field is active so far.
	 * @param array<string, mixed> $field  Field definition.
	 * @return bool
	 */
	public static function only_registered_types( $active, array $field ): bool {
		$type = (string) ( $field['type'] ?? '' );
		return (bool) $active && ( '' === $type || self::is_registered_type( $type ) );
	}

	/**
	 * Is this PROFILE field active (editable) for the given member?
	 *
	 * The single render-side gate every profile surface must consult before
	 * emitting an editable control (card 10134744714). It answers the same
	 * `buddynext_profile_field_is_active` predicate the save path's REQUIRED
	 * check uses, so render and save cannot disagree: a field the API would
	 * refuse (e.g. a plan-gated advanced type) never gets an input.
	 *
	 * Rendering an editable control for a field the API will refuse is a trap:
	 * the member fills it in, saves, and is told the field is not in their
	 * plan. When the field is also marked required, the member can neither
	 * satisfy it nor omit it and the whole form dead-ends.
	 *
	 * Profile surfaces only — space-settings fields render through
	 * render_input() directly and must NOT be gated by a profile entitlement.
	 *
	 * @param array $field   Field definition.
	 * @param int   $user_id Member the form is for. 0 = anonymous (signup).
	 * @return bool
	 */
	public static function is_profile_field_active( array $field, int $user_id ): bool {
		/** This filter is documented in includes/Profile/ProfileService.php. An EMPTY $data means "render check", not a submission. */
		return (bool) apply_filters( 'buddynext_profile_field_is_active', true, $field, array(), $user_id );
	}

	/**
	 * Attributes for the element that wraps ONE profile field on a member form.
	 *
	 * Every form that renders profile fields (profile edit, signup, complete-profile,
	 * the admin member editor) builds its own wrapper markup, so there was no single
	 * place an add-on could mark a field up — e.g. to hide it until another field
	 * holds a value. This is that place. Free contributes the field key, which lets
	 * client code find a field's controls regardless of how each form names its
	 * inputs (`key`, `bn_field_key`, `key[]`).
	 *
	 * @since 1.2.1
	 *
	 * @param array $field   Field definition (needs `field_key`).
	 * @param int   $user_id Member the form is for. 0 = anonymous (signup).
	 * @return string Attribute string with a leading space, already escaped.
	 */
	public static function field_wrapper_attributes( array $field, int $user_id ): string {
		$attrs = ' data-bn-field-key="' . esc_attr( (string) ( $field['field_key'] ?? '' ) ) . '"';

		/**
		 * Filter extra attributes for a profile field's form wrapper.
		 *
		 * Return an escaped attribute string with a leading space (e.g.
		 * ` data-foo="bar" hidden`). Appended after Free's own attributes.
		 *
		 * @since 1.2.1
		 *
		 * @param string $extra   Extra attributes. Default ''.
		 * @param array  $field   Field definition.
		 * @param int    $user_id Member the form is for. 0 = anonymous (signup).
		 */
		return $attrs . (string) apply_filters( 'buddynext_profile_field_wrapper_attributes', '', $field, $user_id );
	}

	/**
	 * Attributes for the element that wraps a profile field GROUP (section) on a
	 * member form that renders sections (profile edit, admin member editor).
	 *
	 * @since 1.2.1
	 *
	 * @param array $group   Group definition (needs `id`, `group_key`).
	 * @param int   $user_id Member the form is for.
	 * @return string Attribute string with a leading space, already escaped.
	 */
	public static function group_wrapper_attributes( array $group, int $user_id ): string {
		$attrs = ' data-bn-group-key="' . esc_attr( (string) ( $group['group_key'] ?? '' ) ) . '"';

		/**
		 * Filter extra attributes for a profile group's form wrapper.
		 *
		 * @since 1.2.1
		 *
		 * @param string $extra   Extra attributes. Default ''.
		 * @param array  $group   Group definition.
		 * @param int    $user_id Member the form is for.
		 */
		return $attrs . (string) apply_filters( 'buddynext_profile_group_wrapper_attributes', '', $group, $user_id );
	}

	/**
	 * Render a PROFILE field's control, the way to unlock it, or nothing.
	 *
	 * An inactive field never gets an input, so nothing is posted for it and an
	 * omitted key stays a legal partial update. When a plan on sale includes it
	 * the member gets the link to that plan; otherwise '' and the caller leaves
	 * the whole field out, because there is nothing the member could do about it.
	 *
	 * @param array  $field   Field definition.
	 * @param mixed  $value   Current stored value.
	 * @param string $name    Form field `name` attribute.
	 * @param int    $user_id Member the form is for.
	 * @return string Escaped HTML control, upgrade link, or '' to leave the field out.
	 */
	public static function render_profile_input( array $field, $value, string $name, int $user_id ): string {
		if ( ! self::is_profile_field_active( $field, $user_id ) ) {
			/**
			 * Filter where a member goes to unlock a profile field their plan withholds.
			 *
			 * Return a URL only when a plan the member can get includes the field. An empty
			 * answer leaves the field out of the form.
			 *
			 * @since 1.3.6
			 *
			 * @param string $url     Upgrade URL. Default ''.
			 * @param array  $field   Field definition.
			 * @param int    $user_id Member the form is for.
			 */
			$upgrade_url = (string) apply_filters( 'buddynext_profile_field_upgrade_url', '', $field, $user_id );

			return '' === $upgrade_url ? '' : '<p class="bn-ep-field-locked">' . sprintf(
				/* translators: 1: opening link tag to the membership plans. 2: closing link tag. */
				esc_html__( 'Not included in your plan. %1$sUpgrade%2$s', 'buddynext' ),
				'<a href="' . esc_url( $upgrade_url ) . '">',
				'</a>'
			) . '</p>';
		}

		return self::render_input( $field, $value, $name );
	}

	/**
	 * Render the edit-form input control for a field. Always escaped.
	 *
	 * @param array  $field Field definition.
	 * @param mixed  $value Current stored value.
	 * @param string $name  Form field `name` attribute.
	 * @return string Escaped HTML control.
	 */
	public static function render_input( array $field, $value, string $name ): string {
		// Add-on hook: lets Pro / extensions render their own field types (e.g.
		// location, conditional) registered via buddynext_field_types. Return an
		// escaped HTML string to take over; null falls through to the core types
		// (and unknown-without-handler degrades to a text input below).
		$custom = apply_filters( 'buddynext_field_render_input', null, $field, $value, $name );
		if ( is_string( $custom ) ) {
			return $custom;
		}

		// The control that wrote this value is gone (Pro deactivated with its field
		// types still configured), so there is nothing here that can edit it safely.
		// Degrading to a text input prefilled with the raw payload — which is what
		// the unknown-type fallback below does — invites the member to hand-edit
		// JSON and destroy their own coordinates with one keystroke. Show a
		// read-only placeholder and preserve the value on save instead.
		if ( self::is_unreadable_payload( $field, $value ) ) {
			return sprintf(
				'<div class="bn-field bn-field--unavailable">
					<input type="hidden" name="%1$s" value="%2$s" />
					<p class="bn-field-unavailable-note">%3$s</p>
				</div>',
				esc_attr( $name ),
				esc_attr( (string) $value ),
				esc_html__( 'This field cannot be edited here. Your saved value is kept.', 'buddynext' )
			);
		}

		$type     = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );
		$id       = self::input_id( $name );
		$required = ! empty( $field['is_required'] ) ? ' required' : '';

		// A type may ship default input config (an html_input plus attributes like
		// min/max/step) via its registry descriptor's `default_field`, so a simple
		// new type renders with sane defaults and needs no render filter. Merged into
		// the field here; owner/field-set values always win (they are left untouched).
		$type_meta = self::types()[ $type ] ?? array();
		if ( isset( $type_meta['default_field'] ) && is_array( $type_meta['default_field'] ) ) {
			foreach ( $type_meta['default_field'] as $bn_dkey => $bn_dval ) {
				if ( 'html_input' === $bn_dkey ) {
					continue;
				}
				if ( ! isset( $field[ $bn_dkey ] ) || '' === (string) $field[ $bn_dkey ] ) {
					$field[ $bn_dkey ] = $bn_dval;
				}
			}
		}

		// G1: owner-authored placeholder (bn_profile_fields.placeholder). The
		// simple <input> types read it inside render_simple_input(); textarea
		// needs it here. Empty = no attribute at all.
		$placeholder_attr = '';
		if ( isset( $field['placeholder'] ) && '' !== (string) $field['placeholder'] ) {
			$placeholder_attr = ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"';
		}

		switch ( $type ) {
			case 'textarea':
				// .bn-textarea, not .bn-input: the design system pins .bn-input to a
				// fixed 36px height (which beats the rows attribute), while
				// .bn-textarea is the multi-line control (auto height, min 80px,
				// vertical resize). With .bn-input the field rendered one line tall.
				return sprintf(
					'<textarea class="bn-textarea bn-field-textarea" id="%1$s" name="%2$s" rows="4"%4$s%5$s%6$s>%3$s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_textarea( self::plain_text( (string) $value ) ),
					$required,
					$placeholder_attr,
					self::maxlength_attr( $field )
				);

			case 'select':
				return self::render_select_input( $field, $value, $name, $id, $required );

			case 'radio':
				return self::render_radio_input( $field, $value, $name, $id, $required );

			case 'multiselect':
				return self::render_multiselect_input( $field, $value, $name, $id, $required );

			case 'category_multiselect':
				// Same checkbox-grid control with live category choices. An owner
				// with zero categories gets an intentional empty state instead of
				// a bare fieldset with an orphaned label. Counts what the control
				// offers: member-facing categories plus the member's own picks.
				if ( array() === self::category_options( true ) && array() === self::multi_values( $value ) ) {
					return '<span class="bn-field-value">' . esc_html__( 'No categories are available yet.', 'buddynext' ) . '</span>';
				}
				return self::render_multiselect_input( $field, $value, $name, $id, $required );

			case 'member_type_multiselect':
				// Same checkbox grid, live member-type choices. An owner who has
				// defined no member types gets an empty state, not an orphaned label.
				if ( array() === self::options( $field ) ) {
					return '<span class="bn-field-value">' . esc_html__( 'No member types have been created yet.', 'buddynext' ) . '</span>';
				}
				return self::render_multiselect_input( $field, $value, $name, $id, $required );

			case 'member_type':
				return self::render_member_type_input( $field, $value, $name, $id, $required );

			case 'boolean':
				// A single checkbox is the one grouped control where native
				// `required` says exactly the right thing: this box must be
				// ticked. Groups below cannot use it -- see render_group_required().
				return sprintf(
					'<label class="bn-field-checkbox"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s%5$s /> <span>%4$s</span></label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( self::truthy( $value ), true, false ),
					esc_html( isset( $field['label'] ) ? (string) $field['label'] : '' ),
					$required
				);

			case 'date':
				return self::render_simple_input( 'date', $field, (string) $value, $name, $id, $required );

			case 'number':
				return self::render_simple_input( 'number', $field, (string) $value, $name, $id, $required );

			case 'url':
				return self::render_simple_input( 'url', $field, (string) $value, $name, $id, $required );

			case 'email':
				return self::render_simple_input( 'email', $field, (string) $value, $name, $id, $required );

			case 'phone':
				return self::render_simple_input( 'tel', $field, (string) $value, $name, $id, $required );

			case 'color':
				$color = '' !== (string) $value ? (string) $value : '#000000';
				return sprintf(
					'<input type="color" class="bn-input bn-field-color" id="%1$s" name="%2$s" value="%3$s"%4$s />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $color ),
					$required
				);

			case 'text':
				return self::render_simple_input( 'text', $field, (string) $value, $name, $id, $required );

			default:
				// A registered type that declares default_field.html_input renders as
				// that simple input (e.g. 'year' → number, with its min/max/step already
				// merged above); anything else degrades safely to a text input.
				$bn_html_input = isset( $type_meta['default_field']['html_input'] )
					? (string) $type_meta['default_field']['html_input']
					: 'text';
				return self::render_simple_input( $bn_html_input, $field, (string) $value, $name, $id, $required );
		}
	}

	/**
	 * Render a plain <input> of the given HTML type.
	 *
	 * @param string $html_type HTML input type attribute.
	 * @param array  $field     Field definition.
	 * @param string $value     Current value.
	 * @param string $name      Form name.
	 * @param string $id        Element id.
	 * @param string $required  Pre-built ` required` attribute or ''.
	 * @return string Escaped HTML.
	 */
	private static function render_simple_input( string $html_type, array $field, string $value, string $name, string $id, string $required ): string {
		$placeholder = isset( $field['placeholder'] ) ? (string) $field['placeholder'] : '';

		// Optional numeric bounds — emitted only when the field declares min/max/step,
		// so a plain text/number field is unchanged. A year field carries these so it
		// renders as a BOUNDED spinner instead of an unbounded one (card 10285715373).
		$bounds = '';
		foreach ( array( 'min', 'max', 'step' ) as $bn_bound ) {
			if ( isset( $field[ $bn_bound ] ) && '' !== (string) $field[ $bn_bound ] ) {
				$bounds .= sprintf( ' %s="%s"', $bn_bound, esc_attr( (string) $field[ $bn_bound ] ) );
			}
		}

		return sprintf(
			'<input type="%1$s" class="bn-input bn-field-%1$s" id="%2$s" name="%3$s" value="%4$s"%5$s%6$s%7$s%8$s />',
			esc_attr( $html_type ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
			$bounds,
			$required,
			self::maxlength_attr( $field )
		);
	}

	/**
	 * The most characters a plain-text field holds; 0 when it has no cap.
	 *
	 * The built-in fields keep their own limits (TEXT_CAPS); every other text or
	 * paragraph field gets DEFAULT_TEXT_CAPS. A built-in key re-typed to a
	 * structured type (Location -> Map) stores a payload this limit does not
	 * describe, so the cap only applies to text and textarea.
	 *
	 * @param array $field Field definition.
	 * @return int
	 */
	public static function text_cap( array $field ): int {
		$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
		if ( ! isset( self::DEFAULT_TEXT_CAPS[ $type ] ) ) {
			return 0;
		}
		$cap = self::TEXT_CAPS[ (string) ( $field['field_key'] ?? '' ) ] ?? self::DEFAULT_TEXT_CAPS[ $type ];

		/**
		 * Filter the character limit of a text or paragraph profile field.
		 *
		 * The same number sets the form's maxlength and the server's refusal.
		 * Return 0 for no limit.
		 *
		 * @since 1.3.0
		 *
		 * @param int                  $cap   Limit in characters.
		 * @param array<string, mixed> $field Field definition.
		 */
		return max( 0, (int) apply_filters( 'buddynext_profile_text_cap', $cap, $field ) );
	}

	/**
	 * The ` maxlength` attribute for a field, or '' when it has no cap.
	 *
	 * @param array $field Field definition.
	 * @return string
	 */
	private static function maxlength_attr( array $field ): string {
		$cap = self::text_cap( $field );
		return $cap > 0 ? sprintf( ' maxlength="%d"', $cap ) : '';
	}

	/**
	 * Render a <select> control for select-type fields.
	 *
	 * @param array  $field    Field definition.
	 * @param mixed  $value    Current value (slug).
	 * @param string $name     Form name.
	 * @param string $id       Element id.
	 * @param string $required Pre-built ` required` attribute or ''.
	 * @return string Escaped HTML.
	 */
	private static function render_select_input( array $field, $value, string $name, string $id, string $required ): string {
		$options  = self::options( $field );
		$selected = sanitize_title( (string) $value );

		$html  = sprintf(
			'<select class="bn-input bn-field-select" id="%1$s" name="%2$s"%3$s>',
			esc_attr( $id ),
			esc_attr( $name ),
			$required
		);
		$html .= '<option value="">' . esc_html__( 'Select…', 'buddynext' ) . '</option>';

		foreach ( $options as $slug => $label ) {
			$html .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $slug ),
				selected( $slug, $selected, false ),
				esc_html( $label )
			);
		}

		$html .= '</select>';

		return $html;
	}

	/**
	 * Render a radio-button group.
	 *
	 * @param array  $field    Field definition.
	 * @param mixed  $value    Current value (slug).
	 * @param string $name     Form name.
	 * @param string $id       Element id base.
	 * @param string $required Pre-built ` required` attribute, or '' when optional.
	 * @return string Escaped HTML.
	 */
	private static function render_radio_input( array $field, $value, string $name, string $id, string $required = '' ): string {
		$options  = self::options( $field );
		$selected = sanitize_title( (string) $value );

		$html = '<fieldset class="bn-field-radio-group"' . self::group_required_attrs( $required ) . '>';
		$i    = 0;
		foreach ( $options as $slug => $label ) {
			$opt_id = $id . '-' . (string) $i;
			$html  .= sprintf(
				'<label class="bn-field-radio" for="%1$s"><input type="radio" id="%1$s" name="%2$s" value="%3$s"%4$s /> <span>%5$s</span></label>',
				esc_attr( $opt_id ),
				esc_attr( $name ),
				esc_attr( $slug ),
				checked( $slug, $selected, false ),
				esc_html( $label )
			);
			++$i;
		}
		$html .= '</fieldset>';

		return $html;
	}

	/**
	 * Render the single-select member-type USER control.
	 *
	 * Member type is a public classification and the pivot a future engine uses for
	 * per-type profile layouts + conditional fields, so a member must not change it
	 * once set:
	 *   - Already classified ($value non-empty) → a read-only badge, no control. The
	 *     value is not re-submitted, so a save never disturbs an existing assignment;
	 *     only an admin changes it (Members → Member Types).
	 *   - Not yet classified → a single-select radio of ONLY self-selectable types
	 *     (self_select = 1); the pick is assigned on save via assign_type().
	 *   - No self-selectable types → an empty state (nothing a member could pick).
	 *
	 * $value is the member's current type SLUG, injected by ProfileService from the
	 * live assignment (never a bn_profile_values row — see the type's registry note).
	 *
	 * @param array  $field    Field definition (unused; kept for signature parity).
	 * @param mixed  $value    Current member-type slug, or '' when unclassified.
	 * @param string $name     Form field name attribute.
	 * @param string $id       Base id for the control.
	 * @param string $required Pre-built ` required` attribute, or '' when optional.
	 * @return string Escaped HTML.
	 */
	private static function render_member_type_input( array $field, $value, string $name, string $id, string $required = '' ): string {
		unset( $field );
		$current = sanitize_key( (string) $value );

		// A type the community assigned (not self-selectable) is a read-only badge with
		// nothing resubmitted. Same rule as MemberTypeService::may_change_own_type(): a
		// member whose type is self-selectable gets the choices below, current one ticked.
		$bn_mt_svc  = function_exists( 'buddynext_service' ) ? buddynext_service( 'member_types' ) : null;
		$bn_mt_type = ( '' !== $current && is_object( $bn_mt_svc ) && method_exists( $bn_mt_svc, 'get_by_slug' ) ) ? $bn_mt_svc->get_by_slug( $current ) : null;
		$bn_mt_mode = is_array( $bn_mt_type ) ? (int) ( $bn_mt_type['self_select'] ?? 0 ) : 0;
		if ( '' !== $current && 1 !== $bn_mt_mode ) {
			$all   = self::member_type_options();
			$label = $all[ $current ] ?? $current;
			return sprintf(
				'<div class="bn-field-membertype is-set"><span class="bn-membertype-badge">%1$s</span> <span class="bn-field-hint">%2$s</span></div>',
				esc_html( $label ),
				2 === $bn_mt_mode
					? esc_html__( 'Chosen once: contact an admin to change it.', 'buddynext' )
					: esc_html__( 'Set by the community: contact an admin to change it.', 'buddynext' )
			);
		}

		// Offer only the types a member may self-assign, the current one ticked.
		$options = self::member_type_self_select_options();
		if ( array() === $options ) {
			return '<span class="bn-field-value">' . esc_html__( 'No member types are available to choose.', 'buddynext' ) . '</span>';
		}

		$html = '<fieldset class="bn-field-radio-group bn-field-membertype-choices"' . self::group_required_attrs( $required ) . '>';
		$i    = 0;
		foreach ( $options as $slug => $label ) {
			$opt_id = $id . '-' . (string) $i;
			$html  .= sprintf(
				'<label class="bn-field-radio" for="%1$s"><input type="radio" id="%1$s" name="%2$s" value="%3$s"%5$s /> <span>%4$s</span></label>',
				esc_attr( $opt_id ),
				esc_attr( $name ),
				esc_attr( $slug ),
				esc_html( $label ),
				checked( $slug, $current, false )
			);
			++$i;
		}
		$html .= '</fieldset>';

		return $html . self::member_type_once_hint();
	}

	/**
	 * The warning that some self-selectable types cannot be changed once picked.
	 *
	 * @return string Escaped HTML, empty when no type is pick-once.
	 */
	public static function member_type_once_hint(): string {
		$service = function_exists( 'buddynext_service' ) ? buddynext_service( 'member_types' ) : null;
		if ( ! is_object( $service ) || ! method_exists( $service, 'get_all' ) ) {
			return '';
		}

		$names = array();
		foreach ( (array) $service->get_all() as $type ) {
			if ( 2 === (int) ( $type['self_select'] ?? 0 ) ) {
				$names[] = (string) ( $type['name'] ?? $type['slug'] ?? '' );
			}
		}
		if ( array() === $names ) {
			return '';
		}

		return '<p class="bn-field-hint">' . esc_html(
			sprintf(
				/* translators: %s: comma-separated member type names */
				__( 'Choose carefully: %s can only be picked once. After that, only an admin can change it.', 'buddynext' ),
				implode( ', ', $names )
			)
		) . '</p>';
	}

	/**
	 * Render a checkbox group for multiselect fields.
	 *
	 * Submits as `name[]` so the consumer receives an array; sanitize() joins
	 * the chosen option slugs with commas for storage.
	 *
	 * @param array  $field Field definition.
	 * @param mixed  $value Current value (comma-joined slugs or array).
	 * @param string $name  Form name (the `[]` suffix is appended).
	 * @param string $id    Element id base.
	 * @return string Escaped HTML.
	 */
	/**
	 * The attributes that mark a radio / checkbox GROUP as required.
	 *
	 * Native `required` cannot express "at least one of these". On a checkbox it
	 * demands that particular box, so putting it on each member of a group would
	 * require ALL of them -- the opposite of the intent. Radios could carry it,
	 * but marking the group keeps one rule for both and keeps the decision where
	 * the validator can read it.
	 *
	 * This existed as a silent gap rather than a decision: `$required` was
	 * computed once in render_input() and then simply not passed to the radio,
	 * multiselect, category / member-type multiselect or member-type renderers.
	 * Six field types rendered with no requiredness in the markup at all, so the
	 * client pass -- which looks for [required] -- could not see them, the form
	 * submitted, and the SERVER refused it. The member paid a round trip to be
	 * told about a rule the form never showed them (Basecamp 10184320781).
	 *
	 * aria-required carries the same fact to assistive tech, which the missing
	 * attribute also denied.
	 *
	 * PUBLIC because Pro renders its own multi-value types through the
	 * `buddynext_field_render_input` seam and needs the SAME attributes: the
	 * client-side pass keys off `[data-bn-required]` by exact name, so a second
	 * hand-written copy in Pro would silently stop matching the day this pair
	 * changes. Sharing the helper makes the attribute names one contract instead
	 * of a string duplicated across the free/pro boundary. Pro had exactly this
	 * bug for its four advanced types (Basecamp 10184320781, QA reject 1.1.3).
	 *
	 * @since 1.1.3 Exposed for Pro's AdvancedFieldRenderer.
	 *
	 * @param string $required Pre-built ` required` attribute, or '' when optional.
	 * @return string Attributes for the group's fieldset.
	 */
	public static function group_required_attrs( string $required ): string {
		return '' === $required ? '' : ' data-bn-required="1" aria-required="true"';
	}

	/**
	 * Render a profile field for a registration form, tagged for the sign-up store.
	 *
	 * The one renderer behind BOTH registration forms: the sign-up form
	 * (auth/signup.php) and the social "finish sign-up" form (auth/complete.php).
	 * They used to carry two copies of this tagging; the finish-sign-up copy
	 * tagged only the FIRST control of a group, so picking any radio or
	 * member-type option but the first (or more than one checkbox) sent an empty
	 * value and a required field returned 422 forever.
	 *
	 * - Every input / select / textarea gets `data-bn-reg-field`, the attribute
	 *   signup-store.js collects on.
	 * - A group (radio, member_type, the multiselect family) gets
	 *   `aria-labelledby` pointing at the visible label, since it has no single
	 *   control a `<label for>` could target.
	 * - Only radio groups get `required` on their inputs (native "pick one"); on
	 *   a checkbox group it would mean "tick them all", so those are checked by
	 *   the server instead.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string,mixed> $field    Field row (field_key, type, options...).
	 * @param string              $name     Submitted name, e.g. `bn_field_role`.
	 * @param bool                $required Whether the form requires this field.
	 * @return array{html:string,is_group:bool,control_id:string,label_id:string}
	 *         Escaped markup; whether it is a group; the id a `<label for>` uses
	 *         (single controls); the id the visible label must carry (groups).
	 */
	public static function render_registration_input( array $field, string $name, bool $required ): array {
		$field['is_required'] = $required ? 1 : 0;

		$control_id = self::input_id( $name );
		$label_id   = $control_id . '-label';
		$html       = self::render_input( $field, '', $name );
		$is_group   = false !== strpos( $html, '<fieldset' );

		$html = str_replace(
			array( '<input ', '<select ', '<textarea ' ),
			array( '<input data-bn-reg-field ', '<select data-bn-reg-field ', '<textarea data-bn-reg-field ' ),
			$html
		);

		if ( $is_group ) {
			$html = str_replace( '<fieldset ', '<fieldset aria-labelledby="' . esc_attr( $label_id ) . '" ', $html );
			if ( $required && false !== strpos( $html, 'bn-field-radio-group' ) ) {
				$html = str_replace( '<input data-bn-reg-field type="radio"', '<input data-bn-reg-field required type="radio"', $html );
			}
		}

		return array(
			'html'       => $html,
			'is_group'   => $is_group,
			'control_id' => $control_id,
			'label_id'   => $label_id,
		);
	}

	/**
	 * Render a multi-select field as a checkbox group.
	 *
	 * @param array  $field    Field definition (its options source).
	 * @param mixed  $value    Current value (array, or a delimited string of slugs).
	 * @param string $name     Form field name attribute (submitted as name[]).
	 * @param string $id       Base id for the checkbox controls.
	 * @param string $required Pre-built ` required` attribute, or '' when optional.
	 * @return string Escaped HTML.
	 */
	private static function render_multiselect_input( array $field, $value, string $name, string $id, string $required = '' ): string {
		$options  = self::options( $field );
		$selected = self::multi_values( $value );

		// Interests offer only the categories a member may pick, plus any the member
		// already holds, so an earlier pick of a now-hidden category stays checked
		// and is not dropped when the form is saved.
		if ( 'category_multiselect' === (string) ( $field['type'] ?? '' ) ) {
			$offer   = self::category_options( true );
			$options = array_filter(
				$options,
				static fn( $key ): bool => isset( $offer[ (string) $key ] ) || in_array( (string) $key, $selected, true ),
				ARRAY_FILTER_USE_KEY
			);
		}

		$html = '<fieldset class="bn-field-checkbox-group"' . self::group_required_attrs( $required ) . '>';
		$i    = 0;
		foreach ( $options as $slug => $label ) {
			// PHP coerces numeric-string array keys (category IDs) to int, so the
			// key must be re-cast before the strict membership check — otherwise
			// saved picks never render as checked.
			$slug   = (string) $slug;
			$opt_id = $id . '-' . (string) $i;
			$html  .= sprintf(
				'<label class="bn-field-checkbox" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s[]" value="%3$s"%4$s /> <span>%5$s</span></label>',
				esc_attr( $opt_id ),
				esc_attr( $name ),
				esc_attr( $slug ),
				checked( in_array( $slug, $selected, true ), true, false ),
				esc_html( $label )
			);
			++$i;
		}
		$html .= '</fieldset>';

		return $html;
	}

	/**
	 * Compose the display date range for a Work Experience / Education entry.
	 *
	 * The predefined repeater groups store real sub-field keys
	 * (work_start_date/work_end_date, edu_start_year/edu_end_year) — no
	 * "daterange" field exists. Both profile display surfaces (the About
	 * timeline cards and the right sidebar) compose the range through this
	 * single helper so the format cannot drift between them.
	 *
	 * @param array  $entry_fields Template-shaped entry field list (each item an
	 *                             array carrying field_key + value; the string
	 *                             `_visibility` companion is skipped).
	 * @param string $prefix       'work' or 'edu'.
	 * @return string "start – end", "start – Present", a single side, "Current"
	 *                (ongoing with no dates), or '' when nothing is set.
	 */
	public static function entry_daterange( array $entry_fields, string $prefix ): string {
		$value_of = static function ( string $key ) use ( $entry_fields ): string {
			foreach ( $entry_fields as $entry_field ) {
				if ( is_array( $entry_field ) && ( $entry_field['field_key'] ?? '' ) === $key ) {
					$entry_value = $entry_field['value'] ?? '';
					return is_scalar( $entry_value ) ? (string) $entry_value : '';
				}
			}
			return '';
		};

		$start   = 'edu' === $prefix ? $value_of( 'edu_start_year' ) : $value_of( $prefix . '_start_date' );
		$end     = 'edu' === $prefix ? $value_of( 'edu_end_year' ) : $value_of( $prefix . '_end_date' );
		$current = $value_of( $prefix . '_current' );

		if ( '' === $start && '' === $end ) {
			return '1' === $current ? __( 'Current', 'buddynext' ) : '';
		}
		if ( '1' === $current ) {
			$end = __( 'Present', 'buddynext' );
		}
		if ( '' !== $start && '' !== $end ) {
			return sprintf(
				/* translators: 1: start date/year, 2: end date/year or "Present". */
				_x( '%1$s – %2$s', 'profile entry date range', 'buddynext' ),
				$start,
				$end
			);
		}
		return '' !== $start ? $start : $end;
	}

	/**
	 * Render the profile-view display for a field. Always escaped.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Stored value.
	 * @return string Escaped HTML (empty string when there is nothing to show).
	 */
	public static function render_display( array $field, $value ): string {
		// Add-on hook: extensions render their own types' display output. Return
		// an escaped string to take over; null falls through to core types.
		$custom = apply_filters( 'buddynext_field_render_display', null, $field, $value );
		if ( is_string( $custom ) ) {
			return $custom;
		}

		// Nothing registered can read this payload (Pro deactivated with its field
		// types still configured, a lapsed licence, a plan downgrade). Show nothing
		// rather than storage internals.
		//
		// This is the PUBLIC profile renderer, and it was the one call site of the
		// four that never got this guard - render_input(), display_text() and
		// searchable_text() all have it. Measured on a Pro-deactivated site, the
		// About tab printed the stored payload verbatim to any visitor -
		// `{"address":"Pune, Maharashtra, India","lat":18.5204,"lng":73.8567}`.
		// Worse than ugly: a member who chose to share a city name had their exact
		// coordinates published, and `visibility: public` means logged out too.
		// resolve_type() degrades the type to `text` and the text branch below
		// then prints the value as-is.
		if ( self::is_unreadable_payload( $field, $value ) ) {
			return '';
		}

		$type = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );

		// Boolean is special: false/empty hides the row entirely.
		if ( 'boolean' === $type ) {
			if ( ! self::truthy( $value ) ) {
				return '';
			}
			return '<span class="bn-field-value bn-field-bool">' . esc_html__( 'Yes', 'buddynext' ) . '</span>';
		}

		if ( self::is_multiselect_family( $type ) ) {
			return self::render_chips( $field, $value );
		}

		// Everything else: nothing to show for an empty value.
		if ( '' === trim( (string) $value ) ) {
			return '';
		}

		// As in display_text(): show the owner's labels for a choice value whose
		// type is no longer registered, rather than the slugs underneath it.
		$choice_labels = self::option_labels_for( $field, (string) $value );
		if ( null !== $choice_labels ) {
			return '<span class="bn-field-value">' . esc_html( $choice_labels ) . '</span>';
		}

		switch ( $type ) {
			case 'textarea':
				return '<div class="bn-field-value bn-field-paragraphs">' . wp_kses_post( wpautop( esc_html( (string) $value ) ) ) . '</div>';

			case 'url':
				$url = esc_url( (string) $value );
				if ( '' === $url ) {
					return '';
				}
				return sprintf(
					'<a class="bn-field-value bn-field-link" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
					$url,
					esc_html( self::display_host( (string) $value ) )
				);

			case 'email':
				$email = sanitize_email( (string) $value );
				if ( '' === $email || ! is_email( $email ) ) {
					return '';
				}
				return sprintf(
					'<a class="bn-field-value bn-field-mailto" href="%1$s">%2$s</a>',
					esc_url( 'mailto:' . $email ),
					esc_html( $email )
				);

			case 'phone':
				$tel = preg_replace( '/[^0-9+]/', '', (string) $value );
				if ( null === $tel || '' === $tel ) {
					return esc_html( (string) $value );
				}
				return sprintf(
					'<a class="bn-field-value bn-field-tel" href="%1$s">%2$s</a>',
					esc_url( 'tel:' . $tel ),
					esc_html( (string) $value )
				);

			case 'date':
				// The value arrives already in its "Display as" form (ProfileService::view_value
				// formats every date mode through format_date). Re-parsing it here re-ran
				// strtotime on strings like "1996" or "April 1996" and printed a wrong full date
				// — the "Display as" setting looked ignored (card 10123106438). Present it as-is;
				// pass a raw value through format_date so a direct caller still gets a real date.
				$date = self::looks_like_raw_date( (string) $value )
					? self::format_date( $field, (string) $value )
					: (string) $value;
				return '<span class="bn-field-value bn-field-date">' . esc_html( $date ) . '</span>';

			case 'number':
				return '<span class="bn-field-value bn-field-number">' . esc_html( (string) $value ) . '</span>';

			case 'color':
				$color = self::valid_color( (string) $value );
				if ( '' === $color ) {
					return '';
				}
				return sprintf(
					'<span class="bn-field-value bn-field-color"><span class="bn-color-swatch" style="background-color:%1$s"></span> <code>%2$s</code></span>',
					esc_attr( $color ),
					esc_html( $color )
				);

			case 'select':
			case 'radio':
				$options = self::options( $field );
				$slug    = sanitize_title( (string) $value );
				$label   = $options[ $slug ] ?? (string) $value;
				return '<span class="bn-field-value bn-field-option">' . esc_html( $label ) . '</span>';

			case 'text':
			default:
				return '<span class="bn-field-value bn-field-text">' . esc_html( (string) $value ) . '</span>';
		}
	}

	/**
	 * Render multiselect values as chips.
	 *
	 * Category-backed chips (category_multiselect) are links into the spaces
	 * directory filtered to that category — a discovery surface, not
	 * decoration. Admin-authored option chips stay plain spans.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Stored value (comma-joined slugs or array).
	 * @return string Escaped HTML chip list (empty string when no values).
	 */
	private static function render_chips( array $field, $value ): string {
		$options  = self::options( $field );
		$selected = self::multi_values( $value );
		if ( empty( $selected ) ) {
			return '';
		}

		// Live-optioned types: a value that no longer resolves (its category was
		// deleted) is dropped — a raw ID chip would be meaningless. Admin-authored
		// option types keep the slug fallback (the option list may be edited back).
		$drop_unresolved = self::is_multi_entry( (string) ( $field['type'] ?? '' ) );

		// Category chips deep-link to /spaces/?bn_cat={slug} — the directory's
		// existing category filter (templates/spaces/directory.php reads bn_cat
		// and lights the matching chip). Keyed by category ID.
		$links = $drop_unresolved ? self::category_directory_links() : array();

		$chips = '';
		foreach ( $selected as $slug ) {
			if ( $drop_unresolved && ! isset( $options[ $slug ] ) ) {
				continue;
			}
			$label = $options[ $slug ] ?? $slug;
			if ( isset( $links[ $slug ] ) ) {
				$chips .= '<a class="bn-chip bn-field-chip" href="' . esc_url( $links[ $slug ] ) . '">' . esc_html( $label ) . '</a>';
			} else {
				$chips .= '<span class="bn-chip bn-field-chip">' . esc_html( $label ) . '</span>';
			}
		}

		if ( '' === $chips ) {
			return '';
		}

		return '<span class="bn-field-value bn-field-chips">' . $chips . '</span>';
	}

	/**
	 * Spaces-directory deep links for every live category, keyed by category ID.
	 *
	 * PHP coerces the numeric-string keys to integers, so consumers should
	 * look up with (int) casts or rely on loose array access.
	 *
	 * @return array<int,string> Category ID => directory URL filtered to it.
	 */
	public static function category_directory_links(): array {
		if ( ! class_exists( '\BuddyNext\Spaces\SpaceCategoryService' )
			|| ! class_exists( '\BuddyNext\Core\PageRouter' ) ) {
			return array();
		}

		$base  = \BuddyNext\Core\PageRouter::spaces_url();
		$links = array();
		foreach ( ( new \BuddyNext\Spaces\SpaceCategoryService() )->get_all() as $category ) {
			$id       = isset( $category['id'] ) ? (int) $category['id'] : 0;
			$cat_slug = (string) ( $category['slug'] ?? '' );
			if ( $id <= 0 || '' === $cat_slug ) {
				continue;
			}
			// The stored slug is already URL-safe; encoding it again turns %ed into %25ed.
			$links[ (string) $id ] = add_query_arg( 'bn_cat', $cat_slug, $base );
		}

		return $links;
	}

	/**
	 * Whether a value is a web address a member may put on their profile.
	 *
	 * Checks the FORM only (http/https and a dotted host), not whether this server
	 * may fetch it - that is wp_http_validate_url()'s job, and it would wrongly
	 * refuse private hosts and unusual TLDs. One rule for every entry point: the
	 * profile REST route and FieldType::sanitize() both ask here.
	 *
	 * @param string $url Candidate URL, scheme included.
	 * @return bool
	 */
	public static function is_web_url( string $url ): bool {
		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';

		return false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& in_array( $scheme, array( 'http', 'https' ), true )
			&& str_contains( $host, '.' );
	}

	/**
	 * Validate + sanitize a raw submitted value into a storable scalar.
	 *
	 * Returns a storable scalar string (multi → comma-joined option slugs) or a
	 * WP_Error when validation fails.
	 *
	 * @param array $field Field definition.
	 * @param mixed $raw   Raw submitted value.
	 * @return string|WP_Error Storable scalar, or WP_Error on validation failure.
	 */
	public static function sanitize( array $field, $raw ) {
		// Add-on hook: extensions validate/sanitize their own types. Return a
		// scalar string (or WP_Error) to take over; null falls through to core.
		$custom = apply_filters( 'buddynext_field_sanitize', null, $field, $raw );
		if ( null !== $custom ) {
			return $custom;
		}

		$type  = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );
		$label = isset( $field['label'] ) ? (string) $field['label'] : ( isset( $field['field_key'] ) ? (string) $field['field_key'] : '' );

		switch ( $type ) {
			case 'textarea':
				return self::sanitize_typed( $raw, true );

			case 'url':
				// esc_url_raw() turns any bare word into http://word, so the result is
				// also held to the same form rule the profile REST route uses.
				$url = esc_url_raw( trim( (string) $raw ) );
				if ( '' !== trim( (string) $raw ) && ( '' === $url || ! self::is_web_url( $url ) ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_url', sprintf( __( '%s must be a valid URL.', 'buddynext' ), $label ) );
				}
				return $url;

			case 'email':
				$value = trim( (string) $raw );
				if ( '' === $value ) {
					return '';
				}
				$email = sanitize_email( $value );
				if ( '' === $email || ! is_email( $email ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_email', sprintf( __( '%s must be a valid email address.', 'buddynext' ), $label ) );
				}
				return $email;

			case 'phone':
				$value = trim( (string) $raw );
				if ( '' === $value ) {
					return '';
				}
				if ( ! preg_match( '/^[0-9+()\-.\s]{3,32}$/', $value ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_phone', sprintf( __( '%s must be a valid phone number.', 'buddynext' ), $label ) );
				}
				return sanitize_text_field( $value );

			case 'number':
				$value = trim( (string) $raw );
				if ( '' === $value ) {
					return '';
				}
				if ( ! is_numeric( $value ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_number', sprintf( __( '%s must be a number.', 'buddynext' ), $label ) );
				}
				// Preserve integers as-is, normalise floats.
				return (string) ( $value + 0 );

			case 'date':
				$value = trim( (string) $raw );
				if ( '' === $value ) {
					return '';
				}
				$ts = strtotime( $value );
				if ( false === $ts ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_date', sprintf( __( '%s must be a valid date.', 'buddynext' ), $label ) );
				}
				return gmdate( 'Y-m-d', $ts );

			case 'boolean':
				return self::truthy( $raw ) ? '1' : '0';

			case 'color':
				$value = trim( (string) $raw );
				if ( '' === $value ) {
					return '';
				}
				$color = self::valid_color( $value );
				if ( '' === $color ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_color', sprintf( __( '%s must be a valid color.', 'buddynext' ), $label ) );
				}
				return $color;

			case 'select':
			case 'radio':
				$value = trim( (string) ( is_array( $raw ) ? '' : $raw ) );
				if ( '' === $value ) {
					return '';
				}
				$options = self::options( $field );
				$slug    = sanitize_title( $value );
				if ( ! isset( $options[ $slug ] ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'bn_invalid_option', sprintf( __( 'Please choose a valid option for %s.', 'buddynext' ), $label ) );
				}
				return $slug;

			case 'multiselect':
				$options  = self::options( $field );
				$incoming = self::multi_values( $raw );
				$valid    = array();
				foreach ( $incoming as $slug ) {
					if ( isset( $options[ $slug ] ) ) {
						$valid[] = $slug;
					}
				}
				return implode( ',', $valid );

			case 'category_multiselect':
				// Values are category IDs: keep only positive integers that exist in
				// the live taxonomy (deleted/unknown categories are silently dropped —
				// the signal degrades, nothing errors). Cast with (int), NOT absint():
				// absint(-3) is 3, which would smuggle a negative input in as the real
				// category 3 whenever category 3 exists. A non-numeric value casts to 0
				// and is dropped by the > 0 guard.
				$live     = self::options( $field );
				$incoming = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
				$valid    = array();
				foreach ( $incoming as $one ) {
					$id = is_numeric( $one ) ? (int) $one : 0;
					if ( $id > 0 && isset( $live[ (string) $id ] ) && ! in_array( (string) $id, $valid, true ) ) {
						$valid[] = (string) $id;
					}
				}
				return implode( ',', $valid );

			case 'member_type_multiselect':
				// Values are member-type SLUGS, kept only when the type still exists.
				// Unlike the plain multiselect branch this validates against the LIVE
				// list rather than a stored options JSON — which is exactly why the
				// field could not simply be registered as a multiselect: with no baked
				// options, that sanitizer drops every submitted slug and saves ''.
				$live     = self::options( $field );
				$incoming = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
				$valid    = array();
				foreach ( $incoming as $one ) {
					$slug = is_scalar( $one ) ? sanitize_key( (string) $one ) : '';
					if ( '' !== $slug && isset( $live[ $slug ] ) && ! in_array( $slug, $valid, true ) ) {
						$valid[] = $slug;
					}
				}
				return implode( ',', $valid );

			case 'member_type':
				// One self-selectable slug, validated against the LIVE self_select list.
				// Anything else (empty, unknown, or an admin-only type a member should
				// never see) sanitises to '' — apply_member_type_selection() then makes
				// it a no-op, so a tampered value cannot self-assign a restricted type.
				$slug = sanitize_key( (string) ( is_array( $raw ) ? '' : $raw ) );
				if ( '' === $slug ) {
					return '';
				}
				$options = self::member_type_self_select_options();
				return isset( $options[ $slug ] ) ? $slug : '';

			case 'text':
			default:
				return self::sanitize_typed( $raw );
		}
	}

	/**
	 * Clean text someone typed, keeping "a<b and c>d": "<" is stored as "&lt;" instead of read as a tag.
	 *
	 * Safe to run on text that is already stored. For plain-text inputs only, not for HTML from an import.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $raw       Submitted value.
	 * @param bool  $multiline Keep line breaks.
	 * @return string
	 */
	public static function sanitize_typed( $raw, bool $multiline = false ): string {
		$text = str_replace( '<', '&lt;', (string) ( is_array( $raw ) ? '' : $raw ) );
		return $multiline ? sanitize_textarea_field( $text ) : sanitize_text_field( $text );
	}

	/**
	 * Stored text of a text or paragraph field as the member typed it: "&lt;3" is "<3".
	 *
	 * For edit fields and API answers. The result is plain text, not safe as HTML:
	 * a page prints the stored form with esc_html().
	 *
	 * @since 1.3.5
	 *
	 * @param string $stored Text as stored.
	 * @return string
	 */
	public static function plain_text( string $stored ): string {
		return html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: returned as text for an edit field or an API answer; never printed as HTML.
	}

	/**
	 * A field's value as typed; only text and paragraph fields are changed.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param mixed                $value Stored value.
	 * @return mixed
	 */
	public static function as_typed( array $field, $value ) {
		return is_string( $value ) && in_array( (string) ( $field['type'] ?? 'text' ), array( 'text', 'textarea' ), true )
			? self::plain_text( $value )
			: $value;
	}

	/**
	 * Produce the human-readable, searchable mirror text for a value.
	 *
	 * Scalar types mirror the sanitized value; choice types mirror option
	 * LABELS (not slugs) so directory search matches what humans typed; multi
	 * mirrors the comma-joined labels. Non-searchable types return ''.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Stored value.
	 * @return string Mirror text (empty when the type is not searchable).
	 */
	public static function searchable_text( array $field, $value ): string {
		// An unreadable payload must never reach the index. Without this a
		// Pro-deactivated site wrote raw JSON into the mirror on the next profile
		// save, and members became findable by searching "lat" or "components".
		if ( self::is_unreadable_payload( $field, $value ) ) {
			return '';
		}

		$type = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );
		if ( ! self::is_text_searchable( $type ) ) {
			return '';
		}

		if ( self::is_multiselect_family( $type ) ) {
			$options = self::options( $field );
			$drop    = self::is_multi_entry( $type );
			$labels  = array();
			foreach ( self::multi_values( $value ) as $slug ) {
				if ( $drop && ! isset( $options[ $slug ] ) ) {
					continue; // Deleted category: a raw ID is not searchable text.
				}
				$labels[] = $options[ $slug ] ?? $slug;
			}
			return implode( ', ', $labels );
		}

		if ( 'select' === $type || 'radio' === $type ) {
			$options = self::options( $field );
			$slug    = sanitize_title( (string) $value );
			return $options[ $slug ] ?? (string) $value;
		}

		// The mirror indexes what a PERSON would type, which is the label. A choice
		// field whose type is no longer registered would otherwise index its slugs,
		// so a member who picked "Alpha" became findable only by searching "alpha".
		// See option_labels_for().
		$choice_labels = self::option_labels_for( $field, (string) $value );
		if ( null !== $choice_labels ) {
			return $choice_labels;
		}

		// The SEARCH MIRROR must not hold the raw date either. If the owner reduced a birthday
		// to age-only, indexing the exact Y-m-d would let anyone find a member by searching
		// their date of birth — the profile hides it and the search box gives it back.
		if ( self::is_date_type( $type ) ) {
			return self::format_date( $field, (string) $value );
		}

		/**
		 * Filter the text a field contributes to the search mirror.
		 *
		 * A type whose STORED form is not human text needs to say what it is
		 * searchable AS. Pro's `location` stores JSON, and without this the whole
		 * blob — braces, "lat", coordinates — went into the index, so searching
		 * "address" matched every member who had one.
		 *
		 * The dates above are the same idea handled inline: never index the raw
		 * stored form when it is not what a member would search for.
		 *
		 * @since 1.1.2
		 *
		 * @param string              $text  Default searchable text.
		 * @param array<string,mixed> $field Field definition.
		 * @param mixed               $value Stored value.
		 */
		return (string) apply_filters( 'buddynext_field_searchable_text', (string) $value, $field, $value );
	}

	/**
	 * Whether a field type stores a date.
	 *
	 * @param string $type Resolved field type.
	 * @return bool
	 */
	private static function is_date_type( string $type ): bool {
		// Registry-driven: a type declaring the `is_date` descriptor flag gets the
		// date formatting AND privacy masking here, so a registered date-family type
		// (e.g. Pro's date_extended) is never left unmasked because a literal list
		// forgot it. Built-in 'date' and Pro 'date_extended' both declare is_date.
		return ! empty( self::types()[ $type ]['is_date'] );
	}

	/**
	 * The owner's chosen display mode for a date field.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return string One of: date | month_year | year | age.
	 */
	public static function date_display_mode( array $field ): string {
		$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
		$mode    = (string) ( $options['display'] ?? 'date' );

		return in_array( $mode, array( 'date', 'month_year', 'year', 'age' ), true ) ? $mode : 'date';
	}

	/**
	 * The label beside a field's value on a profile. "Birth Date: 40 years old" reads wrong, so the
	 * built-in birth date shown as an age says Age. A label the owner wrote stays, and so does the
	 * edit form's, where the member types the date.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return string
	 */
	public static function view_label( array $field ): string {
		$label = (string) ( $field['label'] ?? '' );

		return 'birth_date' === ( $field['field_key'] ?? '' ) && 'Birth Date' === $label && 'age' === self::date_display_mode( $field )
			? __( 'Age', 'buddynext' )
			: $label;
	}

	/**
	 * Whether a value is still a raw stored date (the date input's Y-m-d), as
	 * opposed to an already-formatted "Display as" string ("1996", "April 1996",
	 * "30 years old", "April 21, 1996").
	 *
	 * The render_display() method normally receives values that view_value() has
	 * already formatted, so it must NOT re-parse them. This guard lets a direct
	 * caller that still holds a raw date get it formatted, without re-mangling the
	 * formatted values the profile actually passes.
	 *
	 * @param string $value Value under test.
	 * @return bool
	 */
	private static function looks_like_raw_date( string $value ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2})?$/', trim( $value ) );
	}

	/**
	 * Render a stored date according to the owner's "Display as" choice.
	 *
	 * THIS SETTING DID NOTHING. The admin offered date | month_year | year | age, validated
	 * it, and saved it into options['display'] — and not one line of code ever read it back.
	 * Every date rendered as the raw stored Y-m-d.
	 *
	 * That is not a cosmetic gap. The obvious use of this control is a BIRTHDAY field, and an
	 * owner who picks "Age only" (or "Year only") is deliberately choosing NOT to expose a
	 * member's full date of birth. The product accepted that choice, told them it was saved,
	 * and published the full DOB anyway — with no way for them to notice, because the admin
	 * screen shows exactly what they picked.
	 *
	 * A date of birth is among the most sensitive things a community holds. This was an option
	 * that lied, in the one place where lying about it actually harms someone.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param string              $value Stored date (Y-m-d).
	 * @return string
	 */
	public static function format_date( array $field, string $value ): string {
		$value = trim( $value );

		if ( '' === $value ) {
			return '';
		}

		$ts = strtotime( $value );

		if ( false === $ts ) {
			return $value;
		}

		switch ( self::date_display_mode( $field ) ) {
			case 'age':
				// Both sides are calendar dates: the birth date is timezone-free and today
				// is the site's today, so the birthday itself counts on the right day.
				$birth = new \DateTimeImmutable( gmdate( 'Y-m-d', $ts ) );
				$now   = new \DateTimeImmutable( buddynext_date_local( time(), 'Y-m-d' ) );

				// A future date has no age. Show nothing rather than a negative number.
				if ( $birth > $now ) {
					return '';
				}

				$years = (int) $birth->diff( $now )->y;

				/* translators: %d: the member's age in years. */
				return sprintf( _n( '%d year old', '%d years old', $years, 'buddynext' ), $years );

			case 'year':
				return gmdate( 'Y', $ts );

			case 'month_year':
				// A date-only value has no timezone: format it in UTC or west-of-UTC sites show the day before.
				return buddynext_date_local( $ts, 'F Y', new \DateTimeZone( 'UTC' ) );

			case 'date':
			default:
				return buddynext_date_local( $ts, (string) get_option( 'date_format', 'F j, Y' ), new \DateTimeZone( 'UTC' ) );
		}
	}

	/**
	 * Plain-text representation of a value (no HTML) for app-native rendering,
	 * notifications, and exports.
	 *
	 * Unlike searchable_text() this covers every type (including boolean / number /
	 * date / color), and unlike render_display() it returns no markup.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Stored value.
	 * @return string
	 */
	public static function display_text( array $field, $value ): string {
		/**
		 * Add-on hook: extensions render their own types' plain-text output. Return
		 * a string to take over; null falls through to core types.
		 *
		 * Mirrors `buddynext_field_render_display`. Without this seam a type could
		 * be fully wired for the About panel and still hand back raw storage to the
		 * profile hero, notifications and exports — which is exactly how the Pro
		 * Location map type printed a JSON blob under a member's name.
		 *
		 * @since 1.1.5
		 *
		 * @param string|null         $custom Plain-text rendering, or null to fall through.
		 * @param array<string,mixed> $field  Field definition.
		 * @param mixed               $value  Stored value.
		 */
		$custom = apply_filters( 'buddynext_field_display_text', null, $field, $value );
		if ( is_string( $custom ) ) {
			return $custom;
		}

		// Nothing registered can read this payload (Pro deactivated with its field
		// types still configured). Show nothing rather than storage internals.
		if ( self::is_unreadable_payload( $field, $value ) ) {
			return '';
		}

		$type = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );

		if ( 'boolean' === $type ) {
			return self::truthy( $value ) ? __( 'Yes', 'buddynext' ) : __( 'No', 'buddynext' );
		}

		if ( self::is_multiselect_family( $type ) ) {
			$options = self::options( $field );
			$drop    = self::is_multi_entry( $type );
			$labels  = array();
			foreach ( self::multi_values( $value ) as $slug ) {
				if ( $drop && ! isset( $options[ $slug ] ) ) {
					continue; // Deleted category: no human-readable label to show.
				}
				$labels[] = $options[ $slug ] ?? $slug;
			}
			return implode( ', ', $labels );
		}

		if ( 'select' === $type || 'radio' === $type ) {
			$options = self::options( $field );
			$slug    = sanitize_title( (string) $value );
			return $options[ $slug ] ?? (string) $value;
		}

		// A choice value whose TYPE is no longer registered - see option_labels_for().
		$choice_labels = self::option_labels_for( $field, (string) $value );
		if ( null !== $choice_labels ) {
			return $choice_labels;
		}

		// A member type stores its SLUG. ProfileService rewrites `value` to the
		// display name for the profile payload, which made this look correct there
		// and leak the slug everywhere else — notifications, exports, and any client
		// not reading that one payload. Resolve it here so every caller agrees.
		if ( 'member_type' === $type ) {
			$options = self::member_type_options();
			$slug    = (string) $value;
			return $options[ $slug ] ?? $slug;
		}

		if ( self::is_date_type( $type ) ) {
			return self::format_date( $field, (string) $value );
		}
		return (string) $value;
	}

	/**
	 * Type-shaped value for REST / app payloads: a boolean as bool, a number as
	 * int|float, a multiselect as an array of slugs, everything else as a string.
	 *
	 * Keeps the app client from re-parsing stringified meta values.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Stored value.
	 * @return bool|int|float|string|array<int,int|string>
	 */
	public static function rest_value( array $field, $value ): bool|int|float|string|array {
		/**
		 * Add-on hook: extensions type-shape their own values for REST / app payloads.
		 * Return a scalar or array to take over; null falls through to core types.
		 *
		 * `value` is the DISPLAY channel — the raw structure belongs in the
		 * owner-only `value_raw`. A type that stores JSON must render here, or every
		 * API and native-app consumer receives the blob.
		 *
		 * @since 1.1.5
		 *
		 * @param bool|int|float|string|array|null $custom Type-shaped value, or null to fall through.
		 * @param array<string,mixed>              $field  Field definition.
		 * @param mixed                            $value  Stored value.
		 */
		$custom = apply_filters( 'buddynext_field_rest_value', null, $field, $value );
		if ( null !== $custom && ( is_scalar( $custom ) || is_array( $custom ) ) ) {
			return $custom;
		}

		$type = self::resolve_type( isset( $field['type'] ) ? (string) $field['type'] : 'text' );

		if ( 'boolean' === $type ) {
			return self::truthy( $value );
		}

		// A date in a REDUCED display mode must not leave the server as a raw date.
		//
		// This is the half that would have made the fix worthless. Formatting the profile while
		// the REST payload still carried the exact Y-m-d means the app renders "34 years old"
		// and the API hands out the date of birth to anyone who reads the response. The leak
		// survives the fix, in the surface the owner is least likely to look at.
		//
		// 'date' mode is unchanged: the owner asked for the full date, so the client gets it
		// and can format it however it likes.
		if ( self::is_date_type( $type ) && 'date' !== self::date_display_mode( $field ) ) {
			return self::format_date( $field, (string) $value );
		}

		if ( 'number' === $type ) {
			$string = (string) $value;
			if ( '' === $string ) {
				return '';
			}
			$number = (float) $string;
			// Return a whole number as int, a fractional number as float.
			return ( is_finite( $number ) && floor( $number ) === $number ) ? (int) $number : $number;
		}

		// Slug-valued sets: hand the client an array of slugs, never a comma string
		// it would have to re-parse. member_type_multiselect belongs here (its values
		// are slugs), not with category_multiselect (whose values are ints).
		if ( 'multiselect' === $type || 'member_type_multiselect' === $type ) {
			return self::multi_values( $value );
		}

		if ( 'category_multiselect' === $type ) {
			// A set of category IDs — typed as ints so app clients can join
			// against the categories payload without re-parsing strings.
			return array_values(
				array_filter(
					array_map( 'absint', self::multi_values( $value ) )
				)
			);
		}

		return self::as_typed( $field, (string) $value );
	}

	/**
	 * Loosely coerce a value to bool for checkbox / boolean handling.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}
		$value = strtolower( trim( (string) $value ) );

		return in_array( $value, array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Validate a colour string (#rgb or #rrggbb), returning a normalised value.
	 *
	 * @param string $value Raw colour.
	 * @return string Normalised lowercase hex colour, or '' when invalid.
	 */
	private static function valid_color( string $value ): string {
		$value = trim( $value );
		if ( preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value ) ) {
			return strtolower( $value );
		}

		return '';
	}

	/**
	 * Shorten a URL for link text: host and path, without the scheme, "www."
	 * or a trailing slash, so two members' profile links never read the same
	 * ("twitter.com/alex", not "twitter.com"). Falls back to the URL.
	 *
	 * @param string $url Full URL.
	 * @return string Host and path, or the original URL.
	 */
	private static function display_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return $url;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return rtrim( preg_replace( '/^www\./i', '', $host ) . $path, '/' );
	}
}
