<?php
/**
 * Space-type registry for BuddyNext.
 *
 * The single source of truth for what a space type *means*. Each type declares
 * a visibility level, a join method, and UI label/tone; every behavioural rule
 * (listed in the directory? hidden from non-members? content member-gated?) is
 * DERIVED from the visibility level, so a custom type works end-to-end without
 * touching the services and templates that consult it.
 *
 * Built like a tool, not a SaaS: register a custom type via the
 * `buddynext_space_types` filter (same shape as the defaults). The three core
 * types — open / private / secret — are always guaranteed to exist; a filter
 * may tweak them but cannot remove them.
 *
 *   open    → public  visibility, direct  join — listed, content visible to all.
 *   private → private visibility, request join — listed, content gated.
 *   secret  → secret  visibility, invite  join — unlisted, whole space hidden.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves space-type semantics and UI presentation.
 */
class SpaceTypeRegistry {

	private const VISIBILITIES = array( 'public', 'private', 'secret' );
	private const JOINS        = array( 'direct', 'request', 'invite' );

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Resolved, normalised type map (memoised per request).
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private ?array $types = null;

	/**
	 * Shared instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Built-in type definitions.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function defaults(): array {
		return array(
			'open'    => array(
				'label'      => __( 'Open', 'buddynext' ),
				'tone'       => 'success',
				'visibility' => 'public',
				'join'       => 'direct',
			),
			'private' => array(
				'label'      => __( 'Private', 'buddynext' ),
				'tone'       => 'warn',
				'visibility' => 'private',
				'join'       => 'request',
			),
			'secret'  => array(
				'label'      => __( 'Secret', 'buddynext' ),
				'tone'       => 'danger',
				'visibility' => 'secret',
				'join'       => 'invite',
			),
		);
	}

	/**
	 * The type slug that carries a given visibility, or '' when none does.
	 *
	 * `visibility` is a first-class property of a type, not a synonym for it:
	 * the `open` type has visibility `public`. An integrator who sends
	 * "visibility: private" is naming a real concept in this registry, so the
	 * REST layer resolves it here rather than assuming the two strings match —
	 * assuming that would silently turn `visibility: public` into an invalid type
	 * and fall back to the site default.
	 *
	 * Derived from the registered types, so a site that registers a custom type
	 * gets its visibility resolved too, and this cannot drift from defaults().
	 *
	 * @since 1.1.6
	 *
	 * @param string $visibility One of the values returned by visibility().
	 * @return string Type slug, or '' when no registered type has that visibility.
	 */
	public function type_for_visibility( string $visibility ): string {
		$visibility = sanitize_key( $visibility );
		foreach ( $this->all() as $slug => $config ) {
			if ( sanitize_key( (string) ( $config['visibility'] ?? '' ) ) === $visibility ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * All registered types, keyed by slug.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function all(): array {
		if ( null !== $this->types ) {
			return $this->types;
		}

		/**
		 * Filter the registered space types.
		 *
		 * Each entry is keyed by a slug and provides: label (string), tone (a UI
		 * badge tone slug), visibility ('public'|'private'|'secret'), and join
		 * ('direct'|'request'|'invite'). Without them, or with another value, a type is private, on request. The behavioural rules are derived from
		 * `visibility`. The built-in open/private/secret types cannot be removed.
		 *
		 * @param array<string, array<string, string>> $types Default type map.
		 */
		$raw = (array) apply_filters( 'buddynext_space_types', $this->defaults() );

		$out = array();
		foreach ( $raw as $key => $cfg ) {
			$key = sanitize_key( (string) $key );
			// 50 is the length of bn_spaces.type; a longer slug would be cut and match no type.
			if ( '' === $key || strlen( $key ) > 50 || ! is_array( $cfg ) ) {
				continue;
			}

			// Left out or misspelled: private, on request. A type that does not say it is open is not opened.
			$visibility = in_array( $cfg['visibility'] ?? '', self::VISIBILITIES, true ) ? $cfg['visibility'] : 'private';
			$join       = in_array( $cfg['join'] ?? '', self::JOINS, true ) ? $cfg['join'] : 'request';

			$out[ $key ] = array(
				'label'      => (string) ( $cfg['label'] ?? ucfirst( $key ) ),
				'tone'       => (string) ( $cfg['tone'] ?? 'info' ),
				'visibility' => $visibility,
				'join'       => $join,
			);
		}

		// Guarantee the three core types always exist (a filter may tweak but not drop them).
		$this->types = $out + $this->defaults();

		return $this->types;
	}

	/**
	 * Resolve one type's config. An unknown slug (its add-on is switched off, or an older
	 * version could not store it) gets the rules of a secret space: never open to everyone.
	 *
	 * @param string $type Type slug.
	 * @return array<string, string>
	 */
	public function get( string $type ): array {
		return $this->all()[ $type ] ?? $this->defaults()['secret'];
	}

	/**
	 * All registered type slugs.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		return array_keys( $this->all() );
	}

	/**
	 * The type a new space gets when the creator names none: the owner's default
	 * (Spaces > Settings), or 'open' when that value is not a registered type.
	 *
	 * The one reader of buddynext_space_default_type. The option can outlive the
	 * type it names (an add-on registered it, the owner chose it, the add-on was
	 * switched off). Four places read it on their own: the service fell back to
	 * open, the REST route refused the create, and the app was handed the dead
	 * slug.
	 *
	 * @since 1.2.4
	 *
	 * @return string A registered type slug.
	 */
	public function default_type(): string {
		$stored = sanitize_key( (string) get_option( 'buddynext_space_default_type', 'open' ) );

		return $this->is_valid( $stored ) ? $stored : 'open';
	}

	/**
	 * Whether a slug is a registered type.
	 *
	 * @param string $type Type slug.
	 * @return bool
	 */
	public function is_valid( string $type ): bool {
		return isset( $this->all()[ $type ] );
	}

	/**
	 * Human label for a type.
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	public function label( string $type ): string {
		return $this->get( $type )['label'];
	}

	/**
	 * UI badge tone for a type.
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	public function tone( string $type ): string {
		return $this->get( $type )['tone'];
	}

	/**
	 * Visibility level for a type ('public'|'private'|'secret').
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	public function visibility( string $type ): string {
		return $this->get( $type )['visibility'];
	}

	/**
	 * How closed a type is: 0 public, 1 private, 2 secret.
	 *
	 * @since 1.3.6
	 *
	 * @param string $type Type slug.
	 * @return int
	 */
	public function privacy_rank( string $type ): int {
		return (int) array_search( $this->visibility( $type ), self::VISIBILITIES, true );
	}

	/**
	 * The type a sub-space may have under its parent: the one asked for, or the core type
	 * matching the parent's visibility when that one is more open than the parent.
	 *
	 * @since 1.3.6
	 *
	 * @param string $type        Type slug asked for.
	 * @param string $parent_type The parent space's type slug.
	 * @return string Type slug. Equal to $type when it is allowed.
	 */
	public function type_within( string $type, string $parent_type ): string {
		return $this->privacy_rank( $type ) >= $this->privacy_rank( $parent_type )
			? $type
			: $this->type_for_visibility( $this->visibility( $parent_type ) );
	}

	/**
	 * Join method for a type ('direct'|'request'|'invite').
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	public function join_method( string $type ): string {
		return $this->get( $type )['join'];
	}

	/**
	 * Whether the type appears in public directory + search listings.
	 *
	 * @param string $type Type slug.
	 * @return bool
	 */
	public function is_listed( string $type ): bool {
		return 'secret' !== $this->visibility( $type );
	}

	/**
	 * Whether the whole space is hidden from non-members (404, no member list).
	 *
	 * @param string $type Type slug.
	 * @return bool
	 */
	public function is_hidden_from_non_members( string $type ): bool {
		return 'secret' === $this->visibility( $type );
	}

	/**
	 * Whether the space's content (feed/posts) is gated to members only.
	 *
	 * @param string $type Type slug.
	 * @return bool
	 */
	public function content_requires_membership( string $type ): bool {
		return 'public' !== $this->visibility( $type );
	}

	/**
	 * SQL condition for the spaces that may appear in public listings. It names the listed
	 * types, so a space whose type is not registered stays out.
	 *
	 * @since 1.3.5
	 *
	 * @param string $column Column holding the type, with its table alias when there is one.
	 * @return string Safe to interpolate: slugs are sanitize_key()'d in all().
	 */
	public function listed_sql( string $column = 'type' ): string {
		return self::types_sql( $column, array_filter( $this->keys(), fn( $k ) => $this->is_listed( $k ) ) );
	}

	/**
	 * SQL condition for the spaces whose content anyone may read: content_requires_membership() for a query.
	 *
	 * @since 1.3.6
	 *
	 * @param string $column Column holding the type, with its table alias when there is one.
	 * @return string Safe to interpolate, as in listed_sql().
	 */
	public function public_sql( string $column = 'type' ): string {
		return self::types_sql( $column, array_filter( $this->keys(), fn( $k ) => ! $this->content_requires_membership( $k ) ) );
	}

	/**
	 * "This column holds one of these types", or a condition nothing meets when there are none.
	 *
	 * @param string   $column Column.
	 * @param string[] $types  Type slugs from keys().
	 * @return string
	 */
	private static function types_sql( string $column, array $types ): string {
		return $types ? $column . " IN ( '" . implode( "', '", $types ) . "' )" : '1 = 0';
	}
}
