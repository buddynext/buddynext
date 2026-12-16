<?php
/**
 * Bring unedited email templates up to their current default wording.
 *
 * @package BuddyNext\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * A template's default is not stored: template() renders it from the translation
 * at send time, so it follows the site language, and bn_email_templates holds a
 * row only for a template the owner edited or switched off. Sites from before
 * 1.3.3 stored every default; refresh_unedited() deletes each row that is still
 * only a default (current or earlier, in any shipped language) and moves the
 * untouched fields of an edited row to the current wording. It never touches an
 * owner's edits.
 *
 * Every plugin that changes a default registers it on the
 * `buddynext_email_default_history` filter: the template type, its current
 * default, and each previous default. refresh_unedited() then updates a field
 * only where the stored value still equals one of those previous defaults
 * exactly. A field the owner edited matches none of them and is left alone.
 * Fields are handled one at a time, so an owner who rewrote the subject still
 * gets an improved body.
 *
 * Runs synchronously and is idempotent: the upgrade step and the Tools >
 * Repair "Restore default emails" button both call it, and a second run
 * changes nothing.
 */
final class EmailDefaults {

	/**
	 * Template columns a default can change.
	 */
	private const FIELDS = array( 'subject', 'preview_text', 'body_html' );

	/**
	 * Seeded defaults per locale, built once per request.
	 *
	 * @var array<string, array<string, array<string, string>>>
	 */
	private static array $seeds = array();

	/**
	 * Swap every unedited field of a template row for the default in the current locale.
	 *
	 * A row is seeded once, in the site language (English before 1.3.0). Call this
	 * inside switch_to_user_locale() and a member whose language differs from the
	 * site's gets the default wording in their own language. A field the owner
	 * edited matches neither seed and is returned as stored.
	 *
	 * @param string $type Template type.
	 * @param object $row  bn_email_templates row (subject, preview_text, body_html).
	 * @return object The row, with unedited fields localised.
	 */
	public static function localise( string $type, object $row ): object {
		$site_locale = (string) get_option( 'WPLANG' );
		$site_locale = '' === $site_locale ? 'en_US' : $site_locale;
		$current     = self::seed_in( determine_locale(), $type );
		if ( array() === $current ) {
			return $row;
		}
		$seeded = array( self::seed_in( 'en_US', $type ), self::seed_in( $site_locale, $type ) );

		$row = clone $row;
		foreach ( self::FIELDS as $field ) {
			$stored = self::normalise( (string) ( $row->$field ?? '' ) );
			foreach ( $seeded as $seed ) {
				if ( isset( $seed[ $field ], $current[ $field ] ) && self::normalise( $seed[ $field ] ) === $stored ) {
					$row->$field = $current[ $field ];
					break;
				}
			}
		}

		return $row;
	}

	/**
	 * The default fields of one template in a locale.
	 *
	 * @param string $locale Locale code.
	 * @param string $type   Template type.
	 * @return array<string, string>
	 */
	private static function seed_in( string $locale, string $type ): array {
		if ( ! isset( self::$seeds[ $locale ] ) ) {
			$build = array( \BuddyNext\Core\Installer::class, 'email_template_seeds' );
			if ( 'en_US' === $locale ) {
				// switch_to_locale() cannot switch to English when no English pack is installed (there never is
				// one), so it used to build these in the current language and an English row never matched.
				$rows = self::in_english( $build );
			} else {
				$switched = determine_locale() !== $locale && switch_to_locale( $locale );
				$rows     = call_user_func( $build );
				if ( $switched ) {
					restore_previous_locale();
				}
			}
			foreach ( $rows as $seed ) {
				self::$seeds[ $locale ][ (string) $seed['type'] ] = array_intersect_key( $seed, array_flip( self::FIELDS ) );
			}
		}

		return self::$seeds[ $locale ][ $type ] ?? array();
	}

	/**
	 * The template an email of this type sends from: the owner's stored copy, else the default.
	 *
	 * Untouched defaults are not stored (WordPress's own way with translatable defaults): a type with no
	 * row renders its default from the translation at send time, so it follows the site language, and a
	 * row exists only once the owner edits or switches off the template. Callers that send pass the
	 * result through localise() for the recipient's language, as before.
	 *
	 * @since 1.3.3
	 *
	 * @param string $type Template type.
	 * @return object|null subject, preview_text, body_html, enabled; null for a type with no default and no row.
	 */
	public static function template( string $type ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT subject, preview_text, body_html, enabled FROM {$wpdb->prefix}bn_email_templates WHERE type = %s", $type ) );
		$default = self::default_template( $type );
		if ( ! is_object( $row ) ) {
			return null === $default ? null : (object) ( $default + array( 'enabled' => 1 ) );
		}
		// The owner's fields over the live default: a field they left alone is stored empty and renders translated.
		foreach ( null === $default ? array() : self::FIELDS as $field ) {
			if ( self::is_live( $field, $row->$field ) ) {
				$row->$field = $default[ $field ];
			}
		}
		return $row;
	}

	/**
	 * A type's default fields in the current language, or null for a type with no default.
	 *
	 * @since 1.3.3
	 *
	 * @param string $type Template type.
	 * @return array<string,string>|null subject, preview_text, body_html.
	 */
	public static function default_template( string $type ): ?array {
		foreach ( self::default_rows() as $seed ) {
			if ( $type === (string) $seed['type'] ) {
				return array_map( 'strval', array_intersect_key( $seed, array_flip( self::FIELDS ) ) );
			}
		}
		return null;
	}

	/**
	 * Every default template: BuddyNext's, plus each one an add-on registers whether or not the feature
	 * that sends it is on, so a stored copy of it is recognised as a default either way.
	 *
	 * @return array<int, array<string,string>> Rows: type, subject, preview_text, body_html.
	 */
	private static function default_rows(): array {
		$rows = \BuddyNext\Core\Installer::email_template_seeds();
		$seen = array_flip( array_column( $rows, 'type' ) );
		/**
		 * Register an add-on's default email templates for every feature state.
		 *
		 * The Email Templates catalogue lists a template only while its feature is on; this list is what
		 * a stored copy is compared with, so it must not depend on that. Built through __() so it is read
		 * in each shipped language.
		 *
		 * @since 1.3.3
		 *
		 * @param array<int, array<string,string>> $rows Rows: type, subject, preview_text, body_html.
		 */
		foreach ( (array) apply_filters( 'buddynext_email_default_templates', array() ) as $row ) {
			if ( is_array( $row ) && ! isset( $seen[ (string) ( $row['type'] ?? '' ) ] ) ) {
				$rows[]                        = $row;
				$seen[ (string) $row['type'] ] = true;
			}
		}
		return $rows;
	}


	/**
	 * Run $build untranslated, then once per language BuddyNext or BuddyNext Pro ships a catalogue for.
	 *
	 * Each language's .mo files (the plugins' own and WP_LANG_DIR/plugins) are read directly and answer
	 * both text domains through the gettext filters, so the result does not depend on the current locale
	 * or on which text domains are loaded yet (an upgrade runs before init loads them).
	 *
	 * @since 1.3.3
	 *
	 * @param callable $build Builds the strings through __().
	 * @return array<int, mixed> One result per language, English first.
	 */
	public static function every_language( callable $build ): array {
		$dirs    = array(
			'buddynext'     => array( BUDDYNEXT_DIR . 'languages', WP_LANG_DIR . '/plugins' ),
			'buddynext-pro' => array( defined( 'BUDDYNEXTPRO_PLUGIN_DIR' ) ? BUDDYNEXTPRO_PLUGIN_DIR . 'languages' : '', WP_LANG_DIR . '/plugins' ),
		);
		$locales = array();
		foreach ( $dirs as $domain => $paths ) {
			foreach ( array_filter( $paths ) as $dir ) {
				foreach ( (array) glob( $dir . '/' . $domain . '-*.mo' ) as $file ) {
					$locale = substr( basename( (string) $file, '.mo' ), strlen( $domain ) + 1 );
					// buddynext-*.mo also matches buddynext-pro-de_DE.mo; a locale is xx or xx_YY (with a variant).
					if ( preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/', $locale ) ) {
						$locales[ $locale ][ $domain ] = (string) $file;
					}
				}
			}
		}

		$results = array( self::in_english( $build ) );
		foreach ( $locales as $files ) {
			$catalogues = array();
			foreach ( $files as $domain => $file ) {
				$mo = new \MO();
				if ( $mo->import_from_file( $file ) ) {
					$catalogues[ $domain ] = $mo;
				}
			}
			$results[] = self::with_catalogues( $catalogues, $build );
		}
		return $results;
	}

	/**
	 * Run $build with BuddyNext's strings untranslated.
	 *
	 * @since 1.3.3
	 *
	 * @param callable $build Builds the strings through __().
	 * @return mixed
	 */
	public static function in_english( callable $build ) {
		return self::with_catalogues(
			array(
				'buddynext'     => null,
				'buddynext-pro' => null,
			),
			$build
		);
	}

	/**
	 * Run $build with each of these text domains answered by its catalogue (null = untranslated).
	 *
	 * @param array<string, \MO|null> $catalogues Text domain => catalogue.
	 * @param callable                $build      Builds the strings.
	 * @return mixed
	 */
	private static function with_catalogues( array $catalogues, callable $build ) {
		$plain   = static fn( $translation, $text, $domain ) => array_key_exists( (string) $domain, $catalogues )
			? ( null === $catalogues[ $domain ] ? (string) $text : (string) $catalogues[ $domain ]->translate( (string) $text ) )
			: $translation;
		$context = static fn( $translation, $text, $ctx, $domain ) => array_key_exists( (string) $domain, $catalogues )
			? ( null === $catalogues[ $domain ] ? (string) $text : (string) $catalogues[ $domain ]->translate( (string) $text, (string) $ctx ) )
			: $translation;
		add_filter( 'gettext', $plain, PHP_INT_MAX, 3 );
		add_filter( 'gettext_with_context', $context, PHP_INT_MAX, 4 );
		try {
			return call_user_func( $build );
		} finally {
			remove_filter( 'gettext', $plain, PHP_INT_MAX );
			remove_filter( 'gettext_with_context', $context, PHP_INT_MAX );
		}
	}

	/**
	 * Every default each template has had, by type and field, normalised: the current one in English and
	 * every shipped language, and every earlier one registered on the history.
	 *
	 * @param array<string, array<string, mixed>>|null $history Defaults to history().
	 * @return array<string, array<string, array<int, string>>>
	 */
	private static function known_defaults( ?array $history ): array {
		$known = array();
		foreach ( self::every_language( array( self::class, 'default_rows' ) ) as $seeds ) {
			foreach ( (array) $seeds as $seed ) {
				foreach ( self::FIELDS as $field ) {
					$known[ (string) $seed['type'] ][ $field ][] = self::normalise( (string) ( $seed[ $field ] ?? '' ) );
				}
			}
		}
		foreach ( ( null === $history ? self::history() : $history ) as $type => $entry ) {
			foreach ( array_merge( array( (array) ( $entry['current'] ?? array() ) ), (array) ( $entry['previous'] ?? array() ) ) as $version ) {
				foreach ( array_intersect_key( (array) $version, array_flip( self::FIELDS ) ) as $field => $value ) {
					$known[ (string) $type ][ $field ][] = self::normalise( (string) $value );
				}
			}
		}
		// Types nothing sends any more: their seeded wordings, so an untouched copy is recognised.
		foreach ( \BuddyNext\Core\Installer::retired_email_defaults() as $type => $versions ) {
			foreach ( $versions as $version ) {
				foreach ( array_intersect_key( $version, array_flip( self::FIELDS ) ) as $field => $value ) {
					$known[ $type ][ $field ][] = self::normalise( (string) $value );
				}
			}
		}
		// A row left under a renamed type is judged by its current type's defaults.
		foreach ( \BuddyNext\Core\Installer::EMAIL_TYPE_RENAMES as $old => $new ) {
			if ( isset( $known[ $new ] ) ) {
				$known[ $old ] = $known[ $new ];
			}
		}
		return $known;
	}



	/**
	 * Every registered default change.
	 *
	 * @return array<string, array{current: array<string,string>, previous: array<int, array<string,string>>}>
	 *         Keyed by template type. `current` and each `previous` entry hold any of
	 *         subject / preview_text / body_html.
	 */
	public static function history(): array {
		/**
		 * Register email templates whose default wording changed.
		 *
		 * @since 1.2.4
		 *
		 * @param array $history Template type => array{ current: array, previous: array[] }.
		 *                       Starts with BuddyNext's own (Installer::email_default_history()).
		 */
		return (array) apply_filters( 'buddynext_email_default_history', \BuddyNext\Core\Installer::email_default_history() );
	}

	/**
	 * Let every stored default go live again: delete each switched-on row that holds only defaults, and
	 * clear each field of the other rows that still holds a default (current or earlier, in any shipped
	 * language), so that field renders from the translation. The owner's own words are kept.
	 *
	 * @param array<string, array<string, mixed>>|null $history Defaults to history().
	 * @return int Rows deleted plus fields cleared.
	 */
	public static function refresh_unedited( ?array $history = null ): int {
		global $wpdb;

		// Renamed types first, so a copy is judged under its current type.
		\BuddyNext\Core\Installer::migrate_email_template_types();

		$changed = 0;
		foreach ( self::stored_defaults( $history ) as $id => $fields ) {
			if ( null === $fields ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$changed += (int) $wpdb->delete( $wpdb->prefix . 'bn_email_templates', array( 'id' => $id ), array( '%d' ) );
				continue;
			}
			// updated_at is kept as it was: this is a wording refresh, not an owner edit.
			$clear = array();
			foreach ( $fields as $field ) {
				$clear[ $field ] = self::live_value( $field );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->prefix . 'bn_email_templates', $clear, array( 'id' => $id ), null, array( '%d' ) );
			$changed += count( $fields );
		}

		return $changed;
	}

	/**
	 * How many stored templates still hold a default somewhere (for Tools > Repair).
	 *
	 * @param array<string, array<string, mixed>>|null $history Defaults to history().
	 * @return int Number of templates refresh_unedited() would change.
	 */
	public static function outdated_count( ?array $history = null ): int {
		return count( self::stored_defaults( $history ) );
	}

	/**
	 * Stored rows that hold a default: id => null when the whole row is only defaults and switched on
	 * (delete it), else the fields that hold one (clear them).
	 *
	 * @param array<string, array<string, mixed>>|null $history Defaults to history().
	 * @return array<int, array<int, string>|null>
	 */
	private static function stored_defaults( ?array $history ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows  = (array) $wpdb->get_results( "SELECT id, type, subject, preview_text, body_html, enabled FROM {$wpdb->prefix}bn_email_templates", ARRAY_A );
		$known = array() === $rows ? array() : self::known_defaults( $history );
		$sent  = array_flip( array_column( self::default_rows(), 'type' ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$type        = (string) $row['type'];
			$defaults    = array();
			$live_fields = 0;
			foreach ( self::FIELDS as $field ) {
				if ( self::is_live( $field, $row[ $field ] ) ) {
					++$live_fields;
				} elseif ( isset( $known[ $type ][ $field ] ) && in_array( self::normalise( (string) $row[ $field ] ), $known[ $type ][ $field ], true ) ) {
					$defaults[] = $field;
				}
			}
			if ( count( self::FIELDS ) === $live_fields + count( $defaults ) && 1 === (int) $row['enabled'] && isset( $known[ $type ] ) ) {
				$out[ (int) $row['id'] ] = null;
			} elseif ( array() !== $defaults && isset( $sent[ $type ] ) ) {
				// A field goes live only where a live default exists; an edited copy of a retired or
				// renamed type is kept as it is (it is never sent).
				$out[ (int) $row['id'] ] = $defaults;
			}
		}
		return $out;
	}

	/**
	 * The stored value that means "this field is the default": an empty subject or body (neither can be
	 * sent empty), a NULL preheader (an empty one is the owner's choice).
	 *
	 * @param string $field Column.
	 * @return string|null
	 */
	private static function live_value( string $field ): ?string {
		return 'preview_text' === $field ? null : '';
	}

	/**
	 * Whether a stored field value means "use the default".
	 *
	 * @param string $field Column.
	 * @param mixed  $value Stored value.
	 * @return bool
	 */
	private static function is_live( string $field, $value ): bool {
		return 'preview_text' === $field ? null === $value : '' === (string) $value;
	}

	/**
	 * A template value with formatting-only whitespace removed.
	 *
	 * @param string $value Stored or default value.
	 * @return string
	 */
	private static function normalise( string $value ): string {
		return trim( (string) preg_replace( '/>\s+</', '><', str_replace( "\r\n", "\n", $value ) ) );
	}
}
