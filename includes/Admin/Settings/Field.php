<?php
/**
 * A single admin option descriptor.
 *
 * One field is declared once (its key, type, label, hint, default, and any
 * type-specific extras). Render, Settings-API registration, sanitize, and the
 * command-palette search index all derive from this descriptor — so adding a
 * field makes it saved, sanitized, rendered, and searchable by construction.
 *
 * @package BuddyNext\Admin\Settings
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Settings;

/**
 * Immutable option descriptor.
 */
final class Field {

	/**
	 * WP option name (also the input name/id basis).
	 *
	 * @var string
	 */
	public string $key;

	/**
	 * Field type (see FieldTypes): toggle|text|textarea|number|select|color|media|password|secret|email|url|readonly.
	 *
	 * @var string
	 */
	public string $type;

	/**
	 * Human label.
	 *
	 * @var string
	 */
	public string $label;

	/**
	 * Optional hint shown beneath the control.
	 *
	 * @var string
	 */
	public string $hint;

	/**
	 * Registered default / read fallback.
	 *
	 * @var mixed
	 */
	public mixed $default;

	/**
	 * Whether a `default` was explicitly declared. When false, the driver
	 * registers no Settings-API default, so read sites keep using their own
	 * inline get_option() fallback (which may be dynamic) — matching the prior
	 * bespoke behaviour exactly.
	 *
	 * @var bool
	 */
	public bool $has_default;

	/**
	 * Whether "Restore defaults" may reset this setting. Configuration is
	 * resettable; OWNER DATA is not (site name, banned words, sender identity,
	 * secrets/keys, page mappings, brand images). A non-resettable field needs no
	 * declared default — it is never reset and is left exactly as the owner set it.
	 * Default true. Declare `'resettable' => false` to protect a field.
	 *
	 * @var bool
	 */
	public bool $resettable;

	/**
	 * Value => label map for `select`.
	 *
	 * @var array<int|string, string>
	 */
	public array $choices;

	/**
	 * Checkbox label for an `optional_limit` field — the sentence that replaces
	 * the magic zero ("Limit how many spaces a member can create").
	 *
	 * @var string
	 */
	public string $toggle_label;

	/**
	 * Minimum for `number`.
	 *
	 * @var int|null
	 */
	public ?int $min;

	/**
	 * Maximum for `number`.
	 *
	 * @var int|null
	 */
	public ?int $max;

	/**
	 * Per-field sanitize override; null = the type default from FieldTypes.
	 *
	 * @var callable|string|null
	 */
	public $sanitize;

	/**
	 * Optional callback returning the `select` choices at render time (dynamic
	 * option lists — categories, roles, pages). Null = use the static $choices.
	 *
	 * @var callable|null
	 */
	public $choices_callback;

	/**
	 * Optional callback returning the value to DISPLAY in the control (for fields
	 * whose shown value is computed/resolved, e.g. an effective sender identity or
	 * a dynamic fallback). Null = show get_option( key, default ). The input still
	 * posts under $key, so saving persists whatever is shown — matching the prior
	 * bespoke behaviour.
	 *
	 * @var callable|null
	 */
	public $value_callback;

	/**
	 * Optional callback returning the DEFAULT value at registration time, for a
	 * setting whose default is genuinely dynamic (e.g. reg_mode follows
	 * users_can_register; the auth panel heading follows the community identity).
	 * It is resolved once when the driver registers the option, so get_option()
	 * still inherits one declared default. Null = use the static $default. Counts as
	 * a declared default for the resettable/gate rules.
	 *
	 * @var callable|null
	 */
	public $default_callback;

	/**
	 * Optional callback returning the hint text at render time (for hints that
	 * change with runtime state, e.g. "requires plugin X" when X is inactive).
	 * Null = use the static $hint.
	 *
	 * @var callable|null
	 */
	public $hint_callback;

	/**
	 * Optional callback returning whether the control renders read-only/disabled
	 * (e.g. a toggle whose backing plugin is inactive). Null = always enabled.
	 *
	 * @var callable|null
	 */
	public $disabled_callback;

	/**
	 * For type `custom`: a callback that echoes bespoke markup for composite
	 * controls that are not a single standard row (e.g. a reaction palette, a
	 * provider-credentials block, a data table). Not registered or sanitized by
	 * the driver (its underlying option, if any, is registered bespoke) and not
	 * search-indexed. Null for standard field types.
	 *
	 * @var callable|null
	 */
	public $render_callback;

	/**
	 * Parent controls this row depends on: control name => true (any truthy value) or a
	 * list of accepted values. While a parent fails, the row is hidden with its inputs
	 * disabled, and saving keeps the stored value (WooCommerce's `show_if_checked`).
	 * The admin script re-evaluates it live (`data-bn-show-if`).
	 *
	 * @var array<string, true|array<int, string>>
	 */
	public array $show_if;

	/**
	 * Optional callable returning the text input's placeholder, resolved at render time.
	 *
	 * @var callable|null
	 */
	public $placeholder_callback;

	/**
	 * Feature slug the row belongs to: not drawn while buddynext_feature_enabled()
	 * says the feature is off, and its stored value is kept on save.
	 *
	 * @var string
	 */
	public string $feature;

	/**
	 * Build a field from an associative descriptor.
	 *
	 * @param array{key:string,type:string,label?:string,hint?:string,default?:mixed,resettable?:bool,choices?:array<int|string,string>,min?:int,max?:int,sanitize?:callable|string} $args Descriptor.
	 */
	public function __construct( array $args ) {
		$this->key                  = (string) $args['key'];
		$this->type                 = (string) $args['type'];
		$this->label                = (string) ( $args['label'] ?? '' );
		$this->hint                 = (string) ( $args['hint'] ?? '' );
		$this->default              = $args['default'] ?? '';
		$this->default_callback     = $args['default_callback'] ?? null;
		$this->has_default          = array_key_exists( 'default', $args ) || null !== $this->default_callback;
		$this->resettable           = (bool) ( $args['resettable'] ?? true );
		$this->choices              = (array) ( $args['choices'] ?? array() );
		$this->toggle_label         = (string) ( $args['toggle_label'] ?? '' );
		$this->min                  = isset( $args['min'] ) ? (int) $args['min'] : null;
		$this->max                  = isset( $args['max'] ) ? (int) $args['max'] : null;
		$this->sanitize             = $args['sanitize'] ?? null;
		$this->choices_callback     = $args['choices_callback'] ?? null;
		$this->value_callback       = $args['value_callback'] ?? null;
		$this->hint_callback        = $args['hint_callback'] ?? null;
		$this->disabled_callback    = $args['disabled_callback'] ?? null;
		$this->render_callback      = $args['render_callback'] ?? null;
		$this->placeholder_callback = $args['placeholder_callback'] ?? null;
		$this->show_if              = (array) ( $args['show_if'] ?? array() );
		$this->feature              = (string) ( $args['feature'] ?? '' );

		// A row that needs another plugin: disabled, with one standard hint naming it.
		if ( isset( $args['requires_plugin'] ) && null === $this->disabled_callback ) {
			$plugin                  = (array) $args['requires_plugin'];
			$active                  = $plugin['active'];
			$label                   = (string) $plugin['label'];
			$this->disabled_callback = static fn(): bool => ! call_user_func( $active );
			$static_hint             = $this->hint;
			$this->hint_callback     = static fn(): string => call_user_func( $active ) ? $static_hint : sprintf(
				/* translators: %s: plugin name, e.g. WPMediaVerse. */
				__( 'Needs %s. Install or activate it to use this.', 'buddynext' ),
				$label
			);
		}
	}

	/**
	 * The text input's placeholder, '' when none.
	 *
	 * @return string
	 */
	public function placeholder(): string {
		return null === $this->placeholder_callback ? '' : (string) call_user_func( $this->placeholder_callback );
	}

	/**
	 * Whether the row is drawn at all: its feature is on, then the
	 * `buddynext_admin_field_visible` filter for integrators.
	 *
	 * @return bool
	 */
	public function visible(): bool {
		$visible = '' === $this->feature || buddynext_feature_enabled( $this->feature );
		/**
		 * Filters whether a settings row is drawn.
		 *
		 * @since 1.3.4
		 *
		 * @param bool  $visible Whether the row shows.
		 * @param Field $field   The field.
		 */
		return (bool) apply_filters( 'buddynext_admin_field_visible', $visible, $this );
	}

	/**
	 * Whether every parent in show_if passes.
	 *
	 * @param array<string,mixed>|null $source Submitted values (the save), or null to read stored options.
	 * @return bool
	 */
	public function parents_on( ?array $source = null ): bool {
		foreach ( $this->show_if as $parent => $accepted ) {
			$value = null !== $source && array_key_exists( $parent, $source ) ? $source[ $parent ] : get_option( $parent );
			$value = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;
			$ok    = true === $accepted ? ! in_array( $value, array( '', '0' ), true ) : in_array( $value, array_map( 'strval', (array) $accepted ), true );
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The `data-bn-show-if` attribute value for the admin script, or '' without parents.
	 *
	 * @return string JSON, unescaped.
	 */
	public function show_if_json(): string {
		return array() === $this->show_if ? '' : (string) wp_json_encode( self::show_if_rules( $this->show_if ) );
	}

	/**
	 * Normalise show_if into the script's rule list.
	 *
	 * @param array<string, true|array<int, string>> $show_if Parent name => true or accepted values.
	 * @return array<int, array{key:string,in:array<int,string>|null}>
	 */
	public static function show_if_rules( array $show_if ): array {
		$rules = array();
		foreach ( $show_if as $parent => $accepted ) {
			$rules[] = array(
				'key' => (string) $parent,
				'in'  => true === $accepted ? null : array_values( array_map( 'strval', (array) $accepted ) ),
			);
		}
		return $rules;
	}

	/**
	 * Resolve the hint — the dynamic callback if set, else the static hint.
	 *
	 * @return string
	 */
	public function hint(): string {
		if ( null !== $this->hint_callback ) {
			return (string) call_user_func( $this->hint_callback );
		}
		return $this->hint;
	}

	/**
	 * Whether the control renders read-only/disabled.
	 *
	 * @return bool
	 */
	public function disabled(): bool {
		if ( null !== $this->disabled_callback ) {
			return (bool) call_user_func( $this->disabled_callback );
		}
		return false;
	}

	/**
	 * Resolve the select choices — the dynamic callback if set, else the static list.
	 *
	 * @return array<int|string, string>
	 */
	public function choices(): array {
		if ( null !== $this->choices_callback ) {
			return (array) call_user_func( $this->choices_callback );
		}
		return $this->choices;
	}

	/**
	 * Resolve the declared default — the dynamic callback if set, else the static
	 * default. This is the ONE default the driver registers and the "Restore
	 * defaults" handler resets to.
	 *
	 * @return mixed
	 */
	public function resolve_default() {
		if ( null !== $this->default_callback ) {
			return call_user_func( $this->default_callback );
		}
		return $this->default;
	}

	/**
	 * Resolve the value to display in the control.
	 *
	 * @return mixed
	 */
	public function display_value() {
		if ( null !== $this->value_callback ) {
			return call_user_func( $this->value_callback );
		}
		return get_option( $this->key, $this->resolve_default() );
	}

	/**
	 * Stable DOM anchor for deep-linking from the command palette.
	 *
	 * @return string
	 */
	public function anchor(): string {
		return 'bn-opt-' . sanitize_key( $this->key );
	}

	/**
	 * AdminPageBase render helper for this field's type.
	 *
	 * @return string
	 */
	public function render_helper(): string {
		return FieldTypes::render_helper( $this->type );
	}

	/**
	 * Resolved sanitize callback: the per-field override, else the type default.
	 *
	 * A field that declares min and/or max CLAMPS to those bounds on save rather
	 * than using the bare type default. min/max were previously enforced only as
	 * HTML attributes, so a hand-crafted POST (or a settings-import/migration tool)
	 * persisted out-of-range values that the consumer then acted on.
	 *
	 * - number: clamp the integer directly (card 10285238883).
	 * - optional_limit: keep the type's own _limited handling (0 = limit off, which
	 *   must NOT be clamped up to min), then clamp the active value. The bare
	 *   sanitizer honoured neither bound, so e.g. data_retention_days (max 3650)
	 *   persisted 999999 (card 10287133334). One place, both branches.
	 *
	 * @return callable|string
	 */
	public function sanitizer() {
		// A row hidden by its feature or a parent that is off is not submitted (WordPress
		// saves it as null): keep the stored value so turning the parent back on restores it.
		if ( '' !== $this->feature || array() !== $this->show_if ) {
			$field = $this;
			$inner = $this->disabled_callback ? $this->disabled_sanitizer() : $this->type_sanitizer();
			return static function ( $value ) use ( $field, $inner ) {
				// Only a settings-form save (options.php) submits a hidden row as null; a
				// programmatic update_option() (wizard, recommended defaults) is written as asked.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the nonce; this only reads which parents were submitted.
				$posted = isset( $_POST['option_page'] ) ? wp_unslash( $_POST ) : null;
				$hidden = is_array( $posted ) && ( ( '' !== $field->feature && ! buddynext_feature_enabled( $field->feature ) ) || ! $field->parents_on( $posted ) );
				return $hidden ? get_option( $field->key, $field->resolve_default() ) : call_user_func( $inner, $value );
			};
		}
		if ( null !== $this->disabled_callback ) {
			return $this->disabled_sanitizer();
		}

		return $this->type_sanitizer();
	}

	/**
	 * The disabled rule around the type sanitizer.
	 *
	 * @return callable
	 */
	private function disabled_sanitizer(): callable {
		// A disabled control is not submitted, so its missing value is not the
		// owner's answer: keep what is stored. Without this a select gated on a
		// missing plugin reported "That choice is not available" on every save.
		$field = $this;
		$inner = $this->type_sanitizer();
		return static function ( $value ) use ( $field, $inner ) {
			return $field->disabled() ? get_option( $field->key, $field->resolve_default() ) : call_user_func( $inner, $value );
		};
	}

	/**
	 * The sanitizer for the field's type and bounds, before the disabled rule.
	 *
	 * @return callable|string
	 */
	private function type_sanitizer() {
		// An email that is not an email is refused with a message and the stored value kept, never emptied under a
		// green "Settings saved.".
		if ( 'email' === $this->type || 'sanitize_email' === $this->sanitize ) {
			$field = $this;
			return static function ( $value ) use ( $field ) {
				return $field->sanitize_email_value( $value );
			};
		}

		if ( null !== $this->sanitize ) {
			return $this->sanitize;
		}

		$min        = $this->min;
		$max        = $this->max;
		$has_bounds = ( null !== $min || null !== $max );

		if ( 'number' === $this->type && $has_bounds ) {
			return static function ( $value ) use ( $min, $max ): int {
				return self::clamp_to_bounds( (int) $value, $min, $max );
			};
		}

		if ( 'optional_limit' === $this->type && $has_bounds ) {
			return static function ( $value ) use ( $min, $max ): int {
				$n = FieldTypes::sanitize_optional_limit( $value );
				return 0 === $n ? 0 : self::clamp_to_bounds( $n, $min, $max );
			};
		}

		if ( 'select' === $this->type ) {
			$field = $this;
			return static function ( $value ) use ( $field ) {
				return $field->sanitize_select( $value );
			};
		}

		return FieldTypes::sanitizer( $this->type );
	}

	/**
	 * Store a select value only when it is one of the field's choices.
	 *
	 * Anything else keeps the value already saved (or the default when none is), so a
	 * tampered or stale POST cannot silently change a setting such as registration mode.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_select( $value ): string {
		$value   = sanitize_key( (string) $value );
		$allowed = array_map( 'strval', array_keys( $this->choices() ) );
		// No declared choices (a list built at render time that came back empty): nothing to check against.
		if ( array() === $allowed || in_array( $value, $allowed, true ) ) {
			return $value;
		}

		$codes = wp_list_pluck( get_settings_errors( $this->key ), 'code' );
		if ( ! in_array( 'invalid_choice', $codes, true ) ) {
			add_settings_error( $this->key, 'invalid_choice', __( 'That choice is not available, so the setting was not changed.', 'buddynext' ) );
		}

		$saved = (string) get_option( $this->key, (string) $this->resolve_default() );
		return in_array( $saved, $allowed, true ) ? $saved : (string) $this->resolve_default();
	}

	/**
	 * Sanitize an email setting: empty stays empty (the field's own "use the default" answer), a valid address is
	 * kept, anything else is refused with a notice and the stored value is kept.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_email_value( $value ): string {
		$typed = trim( (string) $value );
		$email = sanitize_email( $typed );
		if ( '' === $typed || is_email( $email ) ) {
			return $email;
		}

		$codes = wp_list_pluck( get_settings_errors( $this->key ), 'code' );
		if ( ! in_array( 'invalid_email', $codes, true ) ) {
			/* translators: %s: the text that was typed. */
			add_settings_error( $this->key, 'invalid_email', sprintf( __( '"%s" is not a valid email address, so the setting was not changed.', 'buddynext' ), $typed ) );
		}

		// Keep the saved value, as the notice says. An empty one stays empty: every reader of these
		// settings treats empty as "use the WordPress admin email", so nothing needs writing here.
		return (string) get_option( $this->key, (string) $this->resolve_default() );
	}

	/**
	 * Clamp an integer into declared [min, max] bounds (either bound may be null).
	 *
	 * @param int      $n   Value to clamp.
	 * @param int|null $min Lower bound, or null for none.
	 * @param int|null $max Upper bound, or null for none.
	 * @return int
	 */
	private static function clamp_to_bounds( int $n, ?int $min, ?int $max ): int {
		if ( null !== $min ) {
			$n = max( $min, $n );
		}
		if ( null !== $max ) {
			$n = min( $max, $n );
		}
		return $n;
	}
}
