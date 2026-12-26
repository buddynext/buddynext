<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Reads and changes every owner setting outside the admin screens.
 *
 * The list is the one the screens are built from (ProvidesSettings), so a new
 * setting is reachable here the day it gets a row on a screen. Screens that keep
 * their own store describe it in OwnStoreSettings, and Pro adds its pages on the
 * `buddynext_settings_pages` filter.
 *
 * @package BuddyNext\Admin\Settings
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Settings;

use BuddyNext\Admin\AdminHub;
use BuddyNext\Admin\Settings;
use BuddyNext\Contracts\ProvidesSettings;
use BuddyNext\Core\PageCachePurger;
use BuddyNext\Outbound\AccessWebhookController;
use WP_Error;

/**
 * The settings door behind the REST route and the abilities.
 */
final class SettingsService {

	/**
	 * What a stored secret reads as. Sent back, it means "leave it alone".
	 */
	public const MASK = '********';

	/**
	 * Every setting that holds a value, keyed by its id (the option name, or a dotted
	 * name for a value inside a larger store).
	 *
	 * @return array<string, array{field:Field, section:Section, page:ProvidesSettings}>
	 */
	public function entries(): array {
		// The row hints, choices and sanitizers were written for wp-admin, where these exist.
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';

		/**
		 * The settings pages get-settings and update-settings cover.
		 *
		 * Admin screens register themselves only in wp-admin; this list is read everywhere.
		 *
		 * @since 1.3.5
		 *
		 * @param ProvidesSettings[] $pages Pages, in the order their settings are listed.
		 */
		$pages = (array) apply_filters( 'buddynext_settings_pages', array( new Settings(), new OwnStoreSettings() ) );
		$named = array_map( 'get_class', $pages );
		foreach ( SettingsRegistry::pages() as $page ) {
			if ( ! in_array( get_class( $page ), $named, true ) ) {
				$pages[] = $page; // An add-on's own settings.
			}
		}

		$out = array();
		foreach ( $pages as $page ) {
			if ( ! $page instanceof ProvidesSettings ) {
				continue;
			}
			foreach ( $page->settings_fields() as $section ) {
				foreach ( $section->fields as $field ) {
					if ( ! in_array( $field->type, array( 'readonly', 'custom' ), true ) ) {
						$out[ $field->key ] = array(
							'field'   => $field,
							'section' => $section,
							'page'    => $page,
						);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * The setting groups, as the admin tabs name them.
	 *
	 * @return array<int, array{id:string, label:string, count:int}>
	 */
	public function sections(): array {
		$labels = Settings::tab_labels() + OwnStoreSettings::tab_labels();
		$out    = array();
		foreach ( $this->entries() as $entry ) {
			$tab         = $entry['section']->tab;
			$out[ $tab ] = array(
				'id'    => $tab,
				'label' => $labels[ $tab ] ?? self::plain( $entry['section']->title ),
				'count' => ( $out[ $tab ]['count'] ?? 0 ) + 1,
			);
		}
		return array_values( $out );
	}

	/**
	 * Settings that match, one page at a time.
	 *
	 * @param string $search   Words that must all appear in the label, description, id, group or choices.
	 * @param string $section  Only this group.
	 * @param int    $page     Page number.
	 * @param int    $per_page Settings per page.
	 * @return array{settings:array<int, array<string,mixed>>, total:int, pages:int, has_more:bool}
	 */
	public function find( string $search = '', string $section = '', int $page = 1, int $per_page = 100 ): array {
		$words = preg_split( '/\s+/', strtolower( trim( $search ) ), -1, PREG_SPLIT_NO_EMPTY );
		$found = array();
		foreach ( $this->entries() as $id => $entry ) {
			$field = $entry['field'];
			if ( '' !== $section && $section !== $entry['section']->tab ) {
				continue;
			}
			if ( $words ) {
				$hay = strtolower( implode( ' ', array( $id, $field->label, $field->hint(), $entry['section']->tab, $entry['section']->title, implode( ' ', $field->choices() ) ) ) );
				foreach ( $words as $word ) {
					if ( ! str_contains( $hay, $word ) ) {
						continue 2;
					}
				}
			}
			$found[ $id ] = $entry;
		}

		$total = count( $found );
		$items = array();
		foreach ( array_slice( $found, ( $page - 1 ) * $per_page, $per_page, true ) as $id => $entry ) {
			$items[] = $this->describe( (string) $id, $entry );
		}
		return array(
			'settings' => $items,
			'total'    => $total,
			'pages'    => (int) ceil( $total / $per_page ),
			'has_more' => $page * $per_page < $total,
		);
	}

	/**
	 * Change settings: all of them, or none when any value is wrong.
	 *
	 * @param array<string, mixed> $values  Setting id => new value.
	 * @param bool                 $dry_run Check and report without writing.
	 * @param bool                 $confirm The owner agreed to the changes that need it.
	 * @return array{dry_run:bool, changed:int, settings:array<int, array<string,mixed>>}|WP_Error
	 */
	public function update( array $values, bool $dry_run = false, bool $confirm = false ): array|WP_Error {
		$entries = $this->entries();
		$errors  = array();
		$rows    = array();
		$groups  = array();
		$before  = array();

		if ( ! $values ) {
			return self::refuse( array( 'settings' => __( 'Name at least one setting to change.', 'buddynext' ) ) );
		}

		foreach ( $values as $id => $value ) {
			$id = (string) $id;
			if ( ! isset( $entries[ $id ] ) ) {
				/* translators: %s: setting id. */
				$errors[ $id ] = sprintf( __( 'There is no setting called %s. Use get-settings to find its id.', 'buddynext' ), $id );
				continue;
			}
			$field = $entries[ $id ]['field'];
			$old   = $field->display_value();
			$clean = self::is_secret( $field ) && self::MASK === $value ? $old : self::check( $field, $value );
			if ( is_wp_error( $clean ) ) {
				$errors[ $id ] = $clean->get_error_message();
				continue;
			}
			$changed = self::is_secret( $field ) ? (string) $clean !== (string) $old : self::present( $field, $clean ) !== self::present( $field, $old );
			if ( $changed && $field->disabled() ) {
				/* translators: %s: setting name. */
				$errors[ $id ] = trim( sprintf( __( '%s cannot be changed here.', 'buddynext' ), self::plain( $field->label ) ) . ' ' . self::plain( $field->hint() ) );
				continue;
			}
			$rows[] = array(
				'id'      => $id,
				'label'   => self::plain( $field->label ),
				'old'     => self::present( $field, $old ),
				'new'     => self::present( $field, $clean ),
				'changed' => $changed,
				'confirm' => $changed && self::needs_confirm( $field, $clean ),
			);
			if ( $changed ) {
				$section                                    = $entries[ $id ]['section'];
				$group                                      = spl_object_id( $section );
				$groups[ $group ]['section']                = $section;
				$groups[ $group ]['changes'][ $field->key ] = $clean;
				$before[ $group ][ $field->key ]            = $old;
			}
		}

		foreach ( $errors ? array() : $groups as $group ) {
			$refused = null !== $group['section']->check ? self::catch_errors( static fn() => call_user_func( $group['section']->check, $group['changes'] ) ) : null;
			if ( is_wp_error( $refused ) ) {
				$errors[ (string) array_key_first( $group['changes'] ) ] = $refused->get_error_message();
			}
		}
		if ( $errors ) {
			return self::refuse( $errors );
		}

		$changed = count( array_filter( array_column( $rows, 'changed' ) ) );
		$ask     = array_column( array_filter( $rows, static fn( array $row ): bool => $row['confirm'] ), 'label', 'id' );
		if ( $ask && ! $dry_run && ! $confirm ) {
			/* translators: %s: comma-separated setting names. */
			return self::refuse( array_map( static fn(): string => __( 'Needs confirm: true.', 'buddynext' ), $ask ), sprintf( __( 'Ask the site owner first, then send confirm: true. These change a password or key, or let outside services do more: %s.', 'buddynext' ), implode( ', ', $ask ) ) );
		}
		if ( $dry_run || ! $changed ) {
			return array(
				'dry_run'  => $dry_run,
				'changed'  => $changed,
				'settings' => $rows,
			);
		}

		$done = array();
		foreach ( $groups as $key => $group ) {
			$saved = $this->save( $group['section'], $group['changes'] );
			if ( true !== $saved ) {
				// Put back what this call already wrote: all or nothing.
				$this->save( $group['section'], $before[ $key ] );
				foreach ( $done as $undo ) {
					$this->save( $groups[ $undo ]['section'], $before[ $undo ] );
				}
				return is_wp_error( $saved ) ? $saved : new WP_Error( 'buddynext_settings_not_saved', __( 'The settings could not be saved. Nothing was changed.', 'buddynext' ), array( 'status' => 500 ) );
			}
			$done[] = $key;
		}

		// Saving this switch is the owner's answer to the review notice, as on the Webhooks screen.
		if ( isset( $values[ AccessWebhookController::OPT_ALLOW_SET_ROLE ] ) ) {
			update_option( AccessWebhookController::OPT_ROLE_REVIEWED, 1, false );
		}
		PageCachePurger::purge_all();

		return array(
			'dry_run'  => false,
			'changed'  => $changed,
			'settings' => $rows,
		);
	}

	/**
	 * Whether a change needs the owner's word: it replaces a password or key, which cannot be put
	 * back, or lets a signed request from outside do more.
	 *
	 * @param Field $field Setting.
	 * @param mixed $value New value.
	 * @return bool
	 */
	private static function needs_confirm( Field $field, $value ): bool {
		$opens = array(
			AccessWebhookController::OPT_ALLOW_SET_ROLE    => true,
			AccessWebhookController::OPT_CREATE_MEMBERS    => true,
			AccessWebhookController::OPT_STRICT_SIGNATURES => false,
		);
		return self::is_secret( $field ) || ( isset( $opens[ $field->key ] ) && (bool) $value === $opens[ $field->key ] );
	}

	/**
	 * Write one section's clean values.
	 *
	 * @param Section              $section Section the values belong to.
	 * @param array<string, mixed> $changes Field key => clean value.
	 * @return true|false|WP_Error
	 */
	private function save( Section $section, array $changes ): bool|WP_Error {
		if ( null !== $section->save ) {
			$saved = self::catch_errors( static fn() => call_user_func( $section->save, $changes ) );
			return is_wp_error( $saved ) ? $saved : (bool) $saved;
		}
		$ok = true;
		foreach ( $changes as $option => $value ) {
			$ok = self::write( (string) $option, $value ) && $ok;
		}
		return $ok;
	}

	/**
	 * Store one option.
	 *
	 * Outside wp-admin the settings are not registered, so WordPress does not know their
	 * defaults: update_option() of `false` on an option never saved is "no change" to it, and a
	 * default-on switch could not be turned off. An option that has no row yet is added instead.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Clean value.
	 * @return bool Whether the option holds the value.
	 */
	public static function write( string $option, $value ): bool {
		$stored = get_option( $option, "\0absent" );
		if ( "\0absent" === $stored ) {
			return add_option( $option, $value );
		}
		return update_option( $option, $value ) || maybe_serialize( get_option( $option ) ) === maybe_serialize( $value ) || ( is_scalar( $value ) && strval( get_option( $option ) ) === strval( $value ) );
	}

	/**
	 * Check one value against its row and clean it with the row's own sanitizer.
	 *
	 * The sanitizers were made for a form: a bad choice is quietly swapped for the stored one or
	 * the default. Nobody sees that happen here, so what they would swap is refused instead.
	 *
	 * @param Field $field Setting.
	 * @param mixed $value Value asked for.
	 * @return mixed|WP_Error Clean value.
	 */
	private static function check( Field $field, $value ) {
		$label = self::plain( $field->label );
		$bad   = static fn( string $message ): WP_Error => new WP_Error( 'buddynext_bad_setting', $message, array( 'status' => 400 ) );

		switch ( $field->type ) {
			case 'toggle':
				if ( ! rest_is_boolean( $value ) ) {
					/* translators: %s: setting name. */
					return $bad( sprintf( __( '%s is a switch: use true or false.', 'buddynext' ), $label ) );
				}
				$value = rest_sanitize_boolean( $value );
				break;

			case 'number':
			case 'optional_limit':
				$off = 'optional_limit' === $field->type && rest_is_integer( $value ) && 0 === (int) $value;
				if ( ! rest_is_integer( $value ) || (int) $value < 0 || ( ! $off && ( ( null !== $field->min && (int) $value < $field->min ) || ( null !== $field->max && (int) $value > $field->max ) ) ) ) {
					return $bad( self::number_rule( $field, $label ) );
				}
				$value = (int) $value;
				break;

			case 'list':
				$choices = array_map( 'strval', array_keys( $field->choices() ) );
				if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) !== count( array_filter( $value, 'is_scalar' ) ) ) {
					/* translators: %s: setting name. */
					return $bad( sprintf( __( '%s takes a list of values.', 'buddynext' ), $label ) );
				}
				$value = array_map( 'strval', $value );
				if ( array_diff( $value, $choices ) || count( $value ) < (int) $field->min ) {
					/* translators: 1: setting name, 2: comma-separated values. */
					return $bad( sprintf( __( '%1$s takes one or more of: %2$s.', 'buddynext' ), $label, implode( ', ', $choices ) ) );
				}
				break;

			case 'select':
				$choices = array_map( 'strval', array_keys( $field->choices() ) );
				if ( ! is_scalar( $value ) || ! in_array( (string) $value, $choices, true ) ) {
					/* translators: 1: setting name, 2: comma-separated values. */
					return $bad( sprintf( __( '%1$s must be one of: %2$s.', 'buddynext' ), $label, implode( ', ', array_map( static fn( string $c ): string => '' === $c ? '""' : $c, $choices ) ) ) );
				}
				$value = (string) $value;
				break;

			default:
				if ( ! is_scalar( $value ) || is_bool( $value ) ) {
					/* translators: %s: setting name. */
					return $bad( sprintf( __( '%s must be text.', 'buddynext' ), $label ) );
				}
				$value = (string) $value;
		}

		$sanitizer = $field->disabled() ? null : $field->sanitizer();
		$clean     = null === $sanitizer ? $value : self::catch_errors( static fn() => call_user_func( $sanitizer, $value ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		if ( is_string( $value ) && '' !== trim( $value ) && ( '' === $clean || null === $clean ) ) {
			/* translators: 1: value, 2: setting name. */
			return $bad( sprintf( __( '"%1$s" is not a valid value for %2$s.', 'buddynext' ), wp_html_excerpt( $value, 60, '…' ), $label ) );
		}
		return $clean;
	}

	/**
	 * Run a sanitizer or a section's step, turning the error it would print on the screen into a refusal.
	 *
	 * @param callable $run Step.
	 * @return mixed|WP_Error
	 */
	private static function catch_errors( callable $run ) {
		$known  = $GLOBALS['wp_settings_errors'] ?? array();
		$result = $run();
		$added  = array_slice( (array) ( $GLOBALS['wp_settings_errors'] ?? array() ), count( $known ) );

		$GLOBALS['wp_settings_errors'] = $known; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back: these messages go in the answer, not on a screen.
		foreach ( $added as $error ) {
			if ( 'error' === ( $error['type'] ?? '' ) ) {
				return new WP_Error( 'buddynext_bad_setting', self::plain( (string) $error['message'] ), array( 'status' => 400 ) );
			}
		}
		return $result;
	}

	/**
	 * What a number setting accepts, in words.
	 *
	 * @param Field  $field Setting.
	 * @param string $label Its name.
	 * @return string
	 */
	private static function number_rule( Field $field, string $label ): string {
		$min = (int) $field->min;
		if ( 'optional_limit' === $field->type ) {
			return null !== $field->max
				/* translators: 1: setting name, 2: lowest number, 3: highest number. */
				? sprintf( __( '%1$s must be 0 for no limit, or a whole number from %2$d to %3$d.', 'buddynext' ), $label, max( 1, $min ), $field->max )
				/* translators: 1: setting name, 2: lowest number. */
				: sprintf( __( '%1$s must be 0 for no limit, or a whole number of %2$d or more.', 'buddynext' ), $label, max( 1, $min ) );
		}
		return null !== $field->max
			/* translators: 1: setting name, 2: lowest number, 3: highest number. */
			? sprintf( __( '%1$s must be a whole number from %2$d to %3$d.', 'buddynext' ), $label, $min, $field->max )
			/* translators: 1: setting name, 2: lowest number. */
			: sprintf( __( '%1$s must be a whole number of %2$d or more.', 'buddynext' ), $label, $min );
	}

	/**
	 * The 400 for one or more wrong values.
	 *
	 * @param array<string, string> $errors  Setting id => what is wrong.
	 * @param string                $message One message for all of them.
	 * @return WP_Error
	 */
	private static function refuse( array $errors, string $message = '' ): WP_Error {
		return new WP_Error(
			'buddynext_bad_settings',
			( '' !== $message ? $message : implode( ' ', $errors ) ) . ' ' . __( 'Nothing was changed.', 'buddynext' ),
			array(
				'status' => 400,
				'errors' => $errors,
			)
		);
	}

	/**
	 * One setting as an answer.
	 *
	 * @param string                                                     $id    Setting id.
	 * @param array{field:Field, section:Section, page:ProvidesSettings} $entry Entry.
	 * @return array<string, mixed>
	 */
	private function describe( string $id, array $entry ): array {
		$field  = $entry['field'];
		$secret = self::is_secret( $field );
		$out    = array(
			'id'          => $id,
			'label'       => self::plain( $field->label ),
			'description' => self::plain( $field->hint() ),
			'section'     => $entry['section']->tab,
			'where'       => AdminHub::tab_url( $entry['page']->settings_page_section(), $entry['section']->tab ),
			'type'        => self::TYPES[ $field->type ] ?? $field->type,
			'value'       => self::present( $field, $field->display_value() ),
			'default'     => $secret || ! $field->has_default ? null : self::present( $field, $field->resolve_default() ),
			'editable'    => ! $field->disabled(),
		);
		foreach ( $field->choices() as $value => $label ) {
			$out['choices'][] = array(
				'value' => (string) $value,
				'label' => self::plain( (string) $label ),
			);
		}
		if ( null !== $field->min && 'list' !== $field->type ) {
			$out['min'] = $field->min;
		}
		if ( null !== $field->max ) {
			$out['max'] = $field->max;
		}
		return $out;
	}

	/**
	 * Row type => the value type an answer names.
	 */
	private const TYPES = array(
		'toggle'         => 'boolean',
		'number'         => 'integer',
		'optional_limit' => 'integer',
		'select'         => 'choice',
		'password'       => 'secret',
		'media'          => 'url',
	);

	/**
	 * A stored value in the type its setting answers with; a secret only says whether one is set.
	 *
	 * @param Field $field Setting.
	 * @param mixed $value Stored or clean value.
	 * @return bool|int|string|string[]
	 */
	private static function present( Field $field, $value ) {
		switch ( $field->type ) {
			case 'toggle':
				return is_scalar( $value ) && rest_sanitize_boolean( $value );
			case 'number':
			case 'optional_limit':
				return is_scalar( $value ) ? (int) $value : 0;
			case 'list':
				return array_values( array_map( 'strval', (array) $value ) );
			case 'password':
			case 'secret':
				return '' === (string) $value ? '' : self::MASK;
			default:
				return is_scalar( $value ) ? (string) $value : '';
		}
	}

	/**
	 * Whether a setting holds a credential.
	 *
	 * @param Field $field Setting.
	 * @return bool
	 */
	private static function is_secret( Field $field ): bool {
		return in_array( $field->type, array( 'password', 'secret' ), true );
	}

	/**
	 * A label or hint written for the screen, as plain text.
	 *
	 * @param string $html Text with optional markup.
	 * @return string
	 */
	private static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ); // decode-ok: our own screen copy as JSON text, never printed as HTML.
	}
}
