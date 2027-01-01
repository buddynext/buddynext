<?php
/**
 * BuddyNext — Integration registry.
 *
 * The single, OPEN list of integrations a site owner can control. Every
 * integration — our in-house bridges AND any third-party plugin — registers an
 * entry on the public `buddynext_integrations` filter (only when its plugin is
 * active). The Integrations admin page and the `buddynext_integration_enabled()`
 * gate are both derived from this registry, so adding the Nth integration needs
 * ZERO core edits — the same dogfood seam the Nav API uses.
 *
 * An integration declares: a short stable key, a label, whether it contributes
 * nav and/or activity, its installed version, and (for aggregating surfaces like
 * the Pro Portfolio) its sub-tabs. The owner's per-integration / per-sub-tab
 * toggles are read through the helper, never the raw option, so keys never drift.
 *
 * `version` is declared BY the integration, not looked up by core. Each partner
 * names its version constant differently — MVS_VERSION, WB_GAM_VERSION,
 * WB_LISTORA_VERSION — and a central lookup table of those names would rot the
 * moment one of them is renamed, silently reporting "not installed" for a plugin
 * that is running. The entry is registered by the code that already knows the
 * constant, so the knowledge lives with its owner.
 *
 * @package BuddyNext\Integrations
 */

declare( strict_types=1 );

namespace BuddyNext\Integrations;

/**
 * Process-wide registry of owner-controllable integrations.
 *
 * @api
 * @since 1.2.7
 */
final class IntegrationRegistry {

	/**
	 * Shared singleton.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Resolved entries, keyed by integration key. Null until first build.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private ?array $resolved = null;

	/**
	 * Shared instance.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * The registered integrations, keyed + normalized. Built once per request: the
	 * public filter fires lazily so a bridge can register against the live request.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		if ( null !== $this->resolved ) {
			return $this->resolved;
		}

		/**
		 * Register owner-controllable integrations.
		 *
		 * Each integration (in-house or third-party) adds ONE entry keyed by a short
		 * stable slug. Register only when the integration's plugin is active.
		 *
		 * Entry keys: `label`, `version` (the partner plugin's own version constant,
		 * or omit when unknown), `min_version` (floor for the bridge's wired seams),
		 * `tested_version` (the partner release the bridge was last verified against),
		 * `has_nav`, `nav_hint` (help under the Navigation switch when the default does
		 * not fit), `has_profile_panel` (omit when the Navigation switch is the profile
		 * tab), `has_feed`, `live` (false while the partner is not open to members yet;
		 * omit when it has no launch step), `has_search`, `rest_namespace`, `subtabs`, `icon` (an
		 * http(s) URL or a plugins-folder-relative path to a square image, shown beside
		 * the name on Integration Settings; omit it for the letter tile).
		 *
		 * @param array<string,array<string,mixed>> $items Entries keyed by integration key.
		 */
		$raw = (array) apply_filters( 'buddynext_integrations', array() );

		$out = array();
		foreach ( $raw as $key => $entry ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $entry ) || isset( $out[ $key ] ) ) {
				continue;
			}
			$subtabs = array();
			foreach ( (array) ( $entry['subtabs'] ?? array() ) as $sub_key => $sub_label ) {
				$sub_key = sanitize_key( (string) $sub_key );
				if ( '' !== $sub_key ) {
					$subtabs[ $sub_key ] = (string) $sub_label;
				}
			}
			// Installed version of the partner plugin, as declared by the entry.
			// Null when the integration did not declare one — an honest "unknown",
			// never a guess. Clients must treat null as "cannot version-gate".
			// Sub-tabs shown as an option card with their own hint instead of a pill:
			// sub key => hint, only for declared sub-tabs.
			$subtab_options = array();
			foreach ( (array) ( $entry['subtab_options'] ?? array() ) as $sub_key => $hint ) {
				$sub_key = sanitize_key( (string) $sub_key );
				if ( isset( $subtabs[ $sub_key ] ) && '' !== trim( (string) $hint ) ) {
					$subtab_options[ $sub_key ] = (string) $hint;
				}
			}
			$version = isset( $entry['version'] ) ? trim( (string) $entry['version'] ) : '';

			// Staleness metadata, both null-safe like `version`:
			// - `min_version`: the floor below which the bridge's wired seams
			// silently no-op. Each bridge declares its own floor here instead
			// of a central map in the admin screen.
			// - `tested_version`: the partner release this bridge was last built
			// and verified against. When the installed `version` exceeds it,
			// the partner has shipped past what the bridge was written for, so
			// the bridge may not use the partner's newest capabilities — a
			// staleness signal, not a fault. Null = "not tracked".
			$min_version    = isset( $entry['min_version'] ) ? trim( (string) $entry['min_version'] ) : '';
			$tested_version = isset( $entry['tested_version'] ) ? trim( (string) $entry['tested_version'] ) : '';

			$out[ $key ] = array(
				'key'                 => $key,
				'label'               => isset( $entry['label'] ) && '' !== (string) $entry['label'] ? (string) $entry['label'] : ucfirst( $key ),
				'version'             => '' !== $version ? sanitize_text_field( $version ) : null,
				'min_version'         => '' !== $min_version ? sanitize_text_field( $min_version ) : null,
				'tested_version'      => '' !== $tested_version ? sanitize_text_field( $tested_version ) : null,
				// True when below `min_version` the whole bridge is off (not just one feature); the owner is told so.
				'floor_disables'      => ! empty( $entry['floor_disables'] ),
				// Features that need a newer partner than the floor: label => version.
				// Below one, only that feature is absent (it detects the partner API it
				// needs); the bridge stays on and the owner is told which to update for.
				'feature_versions'    => self::feature_versions( $entry['feature_versions'] ?? array() ),
				'has_nav'             => ! empty( $entry['has_nav'] ),
				// What the tab is called on screen ("Discussions", not "Jetonomy"), for
				// the Show in navigation help. Empty when an integration adds several.
				'nav_label'           => isset( $entry['nav_label'] ) ? (string) $entry['nav_label'] : '',
				// Optional help under the Navigation switch, when "Adds its tab to member
				// menus" does not describe what the switch does. Empty = the default text.
				'nav_hint'            => isset( $entry['nav_hint'] ) ? (string) $entry['nav_hint'] : '',
				// Whether the integration adds a member profile panel. Null when not
				// declared: readers then fall back to has_nav.
				'has_profile_panel'   => isset( $entry['has_profile_panel'] ) ? (bool) $entry['has_profile_panel'] : null,
				'has_feed'            => ! empty( $entry['has_feed'] ),
				// Whether the partner is open to members right now. A partner with a launch
				// step (Gamification before the owner launches it) declares false until then;
				// one that does not declare it has no such step and is live.
				'live'                => ! array_key_exists( 'live', $entry ) || (bool) $entry['live'],
				// Whether this integration writes into the search index. Only integrations
				// that declare it get the "Include in search" switch — otherwise the owner
				// is offered a control that governs nothing.
				'has_search'          => ! empty( $entry['has_search'] ),
				// The partner's OWN REST namespace, when it has one. BuddyNext
				// never proxies partner data — the bridge contract is "reference,
				// not embed" — so a client that wants a partner's own endpoints
				// has to be told where they live. Without this the app config said
				// gamification was enabled and gave no way to find the leaderboard
				// the engine already serves (Basecamp 10184060096).
				//
				// Declared by the integration, never inferred: a guessed namespace
				// that 404s is worse than an honest null, which a client reads as
				// "this integration exposes nothing of its own".
				'rest_namespace'      => isset( $entry['rest_namespace'] ) && '' !== (string) $entry['rest_namespace']
					? sanitize_text_field( (string) $entry['rest_namespace'] )
					: null,
				'subtabs'             => $subtabs,
				'subtab_options'      => $subtab_options,
				// Raw declaration; ProductIcon validates it at render (http(s) or plugin path only).
				'icon'                => isset( $entry['icon'] ) ? trim( (string) $entry['icon'] ) : '',
				// Sub-tabs the partner cannot serve right now (a module of its own is
				// off): sub key => {note, action_label, action_url}. The admin row shows
				// them disabled with the reason and one action, and saving keeps the
				// owner's stored choice for when the partner can serve them again.
				'subtabs_unavailable' => self::subtabs_unavailable( $entry['subtabs_unavailable'] ?? array(), $subtabs ),
			);
		}

		$this->resolved = $out;
		return $out;
	}

	/**
	 * Load every integration's on/off switches in one query.
	 *
	 * The switches (buddynext_integration_{key}_{nav|feed|main_feed|search} and the sub-tab
	 * ones) exist only once an owner turns one off, so on most sites each read was
	 * its own query on every page that draws the navigation. Priming also
	 * remembers the missing ones for the rest of the request.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function prime_switches(): void {
		$names = array();
		foreach ( $this->all() as $key => $entry ) {
			foreach ( array( 'nav', 'feed', 'main_feed', 'search' ) as $aspect ) {
				$names[] = "buddynext_integration_{$key}_{$aspect}";
			}
			foreach ( array_keys( (array) $entry['subtabs'] ) as $sub ) {
				$names[] = "buddynext_integration_{$key}_subtab_{$sub}";
			}
		}
		// The feed also asks for partners that are not active.
		foreach ( \BuddyNext\Feed\PostService::PARTNER_CARD_TYPES as $key ) {
			$names[] = "buddynext_integration_{$key}_main_feed";
		}
		wp_prime_option_caches( array_unique( $names ) );
	}

	/**
	 * Normalise the unavailable sub-tabs an entry declares, keeping only known sub-tabs.
	 *
	 * @param mixed                $raw     Declared map.
	 * @param array<string,string> $subtabs The entry's sub-tabs.
	 * @return array<string,array{note:string,action_label:string,action_url:string}>
	 */
	private static function subtabs_unavailable( $raw, array $subtabs ): array {
		$out = array();
		foreach ( (array) $raw as $sub => $why ) {
			$sub = sanitize_key( (string) $sub );
			if ( ! isset( $subtabs[ $sub ] ) || ! is_array( $why ) ) {
				continue;
			}
			$out[ $sub ] = array(
				'note'         => (string) ( $why['note'] ?? '' ),
				'action_label' => (string) ( $why['action_label'] ?? '' ),
				'action_url'   => (string) ( $why['action_url'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * A single integration entry, or null when not registered.
	 *
	 * @param string $key Integration key.
	 * @return array<string,mixed>|null
	 */
	public function get( string $key ): ?array {
		$all = $this->all();
		return $all[ sanitize_key( $key ) ] ?? null;
	}

	/**
	 * Reset the memoized list. Test-only convenience.
	 */
	public function reset(): void {
		$this->resolved = null;
	}

	/**
	 * Clean a bridge's feature => partner version map.
	 *
	 * @param mixed $raw Declared map.
	 * @return array<string,string>
	 */
	private static function feature_versions( $raw ): array {
		$out = array();
		foreach ( (array) $raw as $label => $version ) {
			$label   = sanitize_text_field( (string) $label );
			$version = sanitize_text_field( trim( (string) $version ) );
			if ( '' !== $label && '' !== $version ) {
				$out[ $label ] = $version;
			}
		}
		return $out;
	}

	/**
	 * The features of an entry that the installed partner is too old for.
	 *
	 * @param array<string,mixed> $entry Normalised registry entry.
	 * @return array<string,string> Feature label => version it needs.
	 */
	public static function features_needing_update( array $entry ): array {
		$installed = (string) ( $entry['version'] ?? '' );
		if ( '' === $installed ) {
			return array();
		}
		return array_filter(
			(array) ( $entry['feature_versions'] ?? array() ),
			static fn( $needs ) => version_compare( $installed, (string) $needs, '<' )
		);
	}

	/**
	 * Whether the installed partner is a newer minor or major release than
	 * the one its bridge was verified against: the owner-facing "Built for"
	 * notice. A patch release changes nothing a bridge uses, so it stays quiet;
	 * `wp buddynext bridge-status --strict` keeps the exact comparison.
	 *
	 * @param string $installed Installed partner version.
	 * @param string $tested    Version the bridge was verified against.
	 * @return bool
	 */
	public static function partner_ahead( string $installed, string $tested ): bool {
		if ( '' === $installed || '' === $tested ) {
			return false;
		}
		$minor = static function ( string $version ): string {
			$parts = array_map( 'intval', explode( '.', $version ) );
			return ( $parts[0] ?? 0 ) . '.' . ( $parts[1] ?? 0 );
		};
		return version_compare( $minor( $installed ), $minor( $tested ), '>' );
	}
}
