<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName, WordPress.Files.FileName.NotHyphenatedLowercase
/**
 * BuddyNext profile fields manager.
 *
 * Handles all admin_post_ actions for creating, updating, deleting, and
 * reordering profile field groups and fields, plus rendering the Profile
 * Fields tab on the Members admin page.
 *
 * @package BuddyNext\Admin\Members
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Members;

use BuddyNext\Admin\AdminPageBase;

/**
 * Profile field group and field CRUD + tab renderer.
 */
class ProfileFieldsManager {

	/**
	 * Return the full field-type matrix the admin editor offers.
	 *
	 * The single source of truth is BuddyNext\Profile\FieldType::types()
	 * (workstream F). Each entry is keyed by slug and carries:
	 *   - label                 (string) Human-readable name.
	 *   - is_choice             (bool)   Needs an options editor (select/radio/multiselect).
	 *   - is_searchable_capable (bool)   May be flagged is_searchable in the directory.
	 *   - value_kind            (string) scalar|multi|bool.
	 *
	 * Falls back to a built-in matrix that mirrors the
	 * member-fields-search-privacy.yaml contract when the engine class is not
	 * yet loaded, so the editor keeps working during parallel development.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{label:string,is_choice:bool,is_searchable_capable:bool,value_kind:string}>
	 */
	public static function field_type_matrix(): array {
		if ( class_exists( '\\BuddyNext\\Profile\\FieldType' ) ) {
			$matrix = array();
			foreach ( (array) \BuddyNext\Profile\FieldType::types() as $slug => $meta ) {
				$slug = sanitize_key( (string) $slug );
				if ( '' === $slug ) {
					continue;
				}
				$matrix[ $slug ] = array(
					'label'                 => (string) ( $meta['label'] ?? ucfirst( $slug ) ),
					'is_choice'             => ! empty( $meta['is_choice'] ),
					'is_date'               => ! empty( $meta['is_date'] ),
					'is_searchable_capable' => ! empty( $meta['is_searchable_capable'] ),
					'value_kind'            => (string) ( $meta['value_kind'] ?? 'scalar' ),
				);
			}

			if ( ! empty( $matrix ) ) {
				return $matrix;
			}
		}

		// Fallback mirrors contracts.field_types from the build spec.
		return array(
			'text'        => array(
				'label'                 => __( 'Short text', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'textarea'    => array(
				'label'                 => __( 'Long text', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'url'         => array(
				'label'                 => __( 'URL', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'email'       => array(
				'label'                 => __( 'Email', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'phone'       => array(
				'label'                 => __( 'Phone', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'number'      => array(
				'label'                 => __( 'Number', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => false,
				'value_kind'            => 'scalar',
			),
			'date'        => array(
				'label'                 => __( 'Date', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => false,
				'value_kind'            => 'scalar',
			),
			'boolean'     => array(
				'label'                 => __( 'Yes / No', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => false,
				'value_kind'            => 'bool',
			),
			'select'      => array(
				'label'                 => __( 'Dropdown', 'buddynext' ),
				'is_choice'             => true,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'radio'       => array(
				'label'                 => __( 'Radio buttons', 'buddynext' ),
				'is_choice'             => true,
				'is_searchable_capable' => true,
				'value_kind'            => 'scalar',
			),
			'multiselect' => array(
				'label'                 => __( 'Multi-select', 'buddynext' ),
				'is_choice'             => true,
				'is_searchable_capable' => true,
				'value_kind'            => 'multi',
			),
			'color'       => array(
				'label'                 => __( 'Color', 'buddynext' ),
				'is_choice'             => false,
				'is_searchable_capable' => false,
				'value_kind'            => 'scalar',
			),
		);
	}

	/**
	 * Return the filterable list of allowed profile field type slugs.
	 *
	 * Pro plugins add custom field types (e.g. 'location', 'conditional',
	 * 'number_advanced') by hooking buddynext_field_types (in FieldType) or
	 * buddynext_profile_field_types.
	 * The whitelist enforcement in handle_create_field() and handle_edit_field()
	 * calls this method so registered types are automatically accepted.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Ordered list of field type slugs.
	 */
	public static function field_types(): array {
		$types = array_keys( self::field_type_matrix() );

		/**
		 * Filter the allowed profile field type slugs.
		 *
		 * Return an array of lowercase, hyphen/underscore-safe slugs. Each
		 * type must be handled by BuddyNext\Profile\FieldType.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $types The current list of field type slugs.
		 */
		return (array) apply_filters( 'buddynext_profile_field_types', $types );
	}

	/**
	 * Slugs of every registered field type whose descriptor flag is truthy.
	 *
	 * One scan of the type matrix, parameterised by flag — the single implementation
	 * behind choice_types() / date_types() / searchable_capable_types(), which were
	 * three copies of the same loop differing only by which boolean they read.
	 *
	 * @since 1.1.0
	 *
	 * @param string $flag Descriptor key to test (e.g. 'is_choice', 'is_date').
	 * @return string[] Type slugs whose descriptor has that flag set.
	 */
	private static function types_with_flag( string $flag ): array {
		$slugs = array();
		foreach ( self::field_type_matrix() as $slug => $meta ) {
			if ( ! empty( $meta[ $flag ] ) ) {
				$slugs[] = $slug;
			}
		}
		return $slugs;
	}

	/**
	 * Fields set up in a way members cannot complete, listed at the top of the screen.
	 *
	 * A half-configured field does not fail loudly - a Dropdown with no options just
	 * renders an empty control, and a required one silently blocks every profile save.
	 * The owner is the one who can fix it, so it is surfaced here rather than to
	 * members as an error.
	 *
	 * @since 1.2.1
	 *
	 * @param array<int, array<string, mixed>> $groups Group tree from get_fields().
	 * @return void
	 */
	private function render_setup_issues( array $groups ): void {
		$issues = array();
		$types  = \BuddyNext\Profile\FieldType::types();

		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$type = (string) ( $field['type'] ?? '' );
				if ( ! empty( $types[ $type ]['is_choice'] ) && array() === \BuddyNext\Profile\FieldType::choices( $field ) ) {
					$issues[] = array(
						'field_id' => (int) $field['id'],
						'message'  => empty( $field['is_required'] )
							? __( 'has no options, so members cannot answer it.', 'buddynext' )
							: __( 'is required but has no options, so members cannot save their profile.', 'buddynext' ),
					);
				}
			}
		}

		/**
		 * Filter the list of profile fields that need the owner's attention.
		 *
		 * Add-ons append problems with their own settings on the same fields.
		 *
		 * @since 1.2.1
		 *
		 * @param array<int, array{field_id: int, message: string}> $issues Issues so far.
		 * @param array<int, array<string, mixed>>                  $groups Group tree.
		 */
		$issues = (array) apply_filters( 'buddynext_profile_field_setup_issues', $issues, $groups );
		if ( array() === $issues ) {
			return;
		}

		$labels = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$labels[ (int) $field['id'] ] = (string) $field['label'];
			}
		}
		?>
		<div class="bn-alert bn-pf-setup-issues" data-tone="warn" role="status">
			<span class="bn-alert__icon" aria-hidden="true"><?php buddynext_icon( 'alert-triangle' ); ?></span>
			<div class="bn-alert__body">
				<p class="bn-alert__title"><?php esc_html_e( 'Some profile fields need attention', 'buddynext' ); ?></p>
				<ul class="bn-pf-setup-issues__list">
					<?php foreach ( $issues as $issue ) : ?>
						<?php
						$issue_id = (int) ( $issue['field_id'] ?? 0 );
						if ( ! isset( $labels[ $issue_id ] ) ) {
							continue;
						}
						?>
						<li>
							<span><strong><?php echo esc_html( $labels[ $issue_id ] ); ?></strong> <?php echo esc_html( (string) ( $issue['message'] ?? '' ) ); ?></span>
							<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-bn-pf-toggle-edit="<?php echo esc_attr( 'bn-ef-row-' . $issue_id ); ?>"><?php esc_html_e( 'Fix', 'buddynext' ); ?></button>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * Slugs of field types that need an options editor (select/radio/multiselect).
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	private static function choice_types(): array {
		return self::types_with_flag( 'is_choice' );
	}

	/**
	 * The "Display as" choices for a date field, as value => label.
	 *
	 * There were two copies of this list — one in the add-field panel, one in the
	 * edit-field panel — and they drifted, which is the whole reason this exists
	 * as a method. The edit copy had picked up mojibake on all four options plus
	 * the options hint - the raw bytes c3 a2 where an em dash belongs, rendering
	 * as a stray capital-A-circumflex - while the add copy stayed correct. (The
	 * corrupt bytes are described rather than quoted here, so that
	 * `LC_ALL=C grep -rn $'\xc3\xa2' includes/` stays a clean check.) An owner only met
	 * the corrupted one when EDITING an existing date field, which is why it
	 * survived so long.
	 *
	 * Labels are built here rather than duplicated at each call site, so the next
	 * change lands in one place and cannot half-apply.
	 *
	 * @since 1.1.6
	 *
	 * @return array<string, string> Keyed by the values in self::DATE_DISPLAY.
	 */
	private static function date_display_choices(): array {
		return array(
			'date'       => __( 'Full date: Jan 15, 1990', 'buddynext' ),
			'month_year' => __( 'Month & Year: Jan 1990', 'buddynext' ),
			'year'       => __( 'Year only: 1990', 'buddynext' ),
			'age'        => __( 'Calculated age: 34 years old', 'buddynext' ),
		);
	}

	/**
	 * Render the date "Display as" <option> set, marking the current value.
	 *
	 * @since 1.1.6
	 *
	 * @param string $current Currently stored display mode.
	 * @return void
	 */
	private static function render_date_display_options( string $current = '' ): void {
		foreach ( self::date_display_choices() as $bn_value => $bn_label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $bn_value ),
				selected( $current, $bn_value, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute string.
				esc_html( $bn_label )
			);
		}
	}

	/**
	 * Slugs of date-family field types (they show the "Date Format" options box).
	 *
	 * Registry-driven from is_date, unioned with the legacy DATE_TYPES baseline so
	 * an add-on date type (Pro's date_extended) is recognised by the server exactly
	 * as the client JS recognises it — no hardcoded list that drifts. This is what
	 * lets a Pro date type reveal + persist its date-display setting like `date`.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	private static function date_types(): array {
		return array_values( array_unique( array_merge( self::DATE_TYPES, self::types_with_flag( 'is_date' ) ) ) );
	}

	/**
	 * Slugs of field types that may be flagged as searchable in the directory.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	private static function searchable_capable_types(): array {
		return self::types_with_flag( 'is_searchable_capable' );
	}

	/**
	 * Field types that require date display configuration.
	 *
	 * @var string[]
	 */
	private const DATE_TYPES = array( 'date', 'daterange' );

	/**
	 * Allowed date display modes.
	 *
	 * @var string[]
	 */
	private const DATE_DISPLAY = array( 'date', 'month_year', 'year', 'age' );

	/**
	 * Allowed group types.
	 *
	 * @var string[]
	 */
	private const GROUP_TYPES = array( 'flat', 'repeater' );

	/**
	 * Allowed visibility values.
	 *
	 * Matches contracts.visibility_enum in the build spec.
	 *
	 * @var string[]
	 */
	private const VISIBILITY_VALUES = array( 'public', 'members', 'followers', 'connections', 'private' );

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_bn_create_profile_group', array( $this, 'handle_create_group' ) );
		add_action( 'admin_post_bn_create_profile_field', array( $this, 'handle_create_field' ) );
		add_action( 'admin_post_bn_delete_profile_group', array( $this, 'handle_delete_group' ) );
		add_action( 'admin_post_bn_delete_profile_field', array( $this, 'handle_delete_field' ) );
		add_action( 'admin_post_bn_update_profile_group', array( $this, 'handle_update_group' ) );
		add_action( 'admin_post_bn_update_profile_field', array( $this, 'handle_update_field' ) );
		add_action( 'admin_post_bn_edit_profile_field', array( $this, 'handle_edit_field' ) );
		add_action( 'admin_post_bn_reorder_group', array( $this, 'handle_reorder_group' ) );
		add_action( 'admin_post_bn_reorder_field', array( $this, 'handle_reorder_field' ) );

		// Setup-checklist intent: mark the "Profiles" step done once the owner saves
		// ANY profile configuration — creating or editing a group/field, including the
		// seeded starter kit. Runs at priority 1 (before each handler redirects+exits)
		// on the mutating actions only. The step used to require a brand-new custom
		// group, so editing the starter kit — what the step's copy invites — never
		// completed it. See SetupChecklist::profiles_configured().
		foreach ( array( 'bn_create_profile_group', 'bn_create_profile_field', 'bn_update_profile_group', 'bn_update_profile_field', 'bn_edit_profile_field', 'bn_reorder_group', 'bn_reorder_field' ) as $bn_pf_action ) {
			add_action( "admin_post_{$bn_pf_action}", array( $this, 'mark_profiles_configured' ), 1 );
		}
	}

	/**
	 * Record that the owner has configured member profiles (drives the Setup
	 * checklist "Profiles" step). Capability-guarded; a non-privileged request can
	 * never flip it. Not autoloaded — read only on the admin landing.
	 *
	 * @return void
	 */
	public function mark_profiles_configured(): void {
		if ( current_user_can( 'manage_options' ) ) {
			update_option( 'buddynext_profiles_configured', 1, false );
		}
	}

	/**
	 * Enqueue the Profile Fields tab JS on the Members admin page.
	 *
	 * Loads only when the active tab is "profile-fields".
	 *
	 * @param string $hook_suffix Hook suffix for the current admin page.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'buddynext-members' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		if ( 'profile-fields' !== $tab ) {
			return;
		}

		wp_enqueue_script(
			'bn-profile-fields',
			BUDDYNEXT_URL . 'assets/js/admin/profile-fields.js',
			array( 'wp-i18n' ),
			BUDDYNEXT_VERSION,
			true
		);

		wp_set_script_translations( 'bn-profile-fields', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// Expose the field-type matrix to the editor JS so the options editor
		// and the is_searchable control react to the selected type. The
		// bn-admin-members handle (members.js) is registered on this page by
		// BuddyNext\Admin\Members and carries the type-driven behaviour.
		$matrix    = self::field_type_matrix();
		$js_matrix = array();
		foreach ( $matrix as $slug => $meta ) {
			$js_matrix[ $slug ] = array(
				'isChoice'            => (bool) $meta['is_choice'],
				'isDate'              => ! empty( $meta['is_date'] ),
				'isSearchableCapable' => (bool) $meta['is_searchable_capable'],
				'valueKind'           => (string) $meta['value_kind'],
			);
		}

		$handle = wp_script_is( 'bn-admin-members', 'enqueued' ) || wp_script_is( 'bn-admin-members', 'registered' )
			? 'bn-admin-members'
			: 'bn-profile-fields';

		wp_localize_script(
			$handle,
			'bnProfileFieldTypes',
			$js_matrix
		);

		// The visibility half of the is_searchable rule, from the same constant the
		// server enforces. The builder JS used to carry its own copy of this list;
		// two copies of a rule are two chances to disagree about it.
		wp_localize_script(
			$handle,
			'bnProfileFieldRules',
			array( 'searchableVisibility' => \BuddyNext\Profile\FieldType::SEARCHABLE_VISIBILITY )
		);
	}

	/**
	 * The Width choice on the add and edit field panels.
	 *
	 * Auto keeps the by-type layout (FieldType::is_full_width), so a site that
	 * never touches it renders exactly as before. GitHub #217.
	 *
	 * @param string $id      Control id.
	 * @param string $current Stored width.
	 * @return void
	 */
	private function render_width_control( string $id, string $current ): void {
		$current = \BuddyNext\Profile\FieldType::sanitize_width( $current );
		$labels  = array(
			'auto' => __( 'Auto', 'buddynext' ),
			'half' => __( 'Half row', 'buddynext' ),
			'full' => __( 'Full row', 'buddynext' ),
		);
		?>
		<div class="bn-pf-af-row">
			<div class="bn-pf-af-field bn-a-pf-col-narrow">
				<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Width', 'buddynext' ); ?></label>
				<select id="<?php echo esc_attr( $id ); ?>" name="width">
					<?php foreach ( $labels as $bn_w_value => $bn_w_label ) : ?>
						<option value="<?php echo esc_attr( $bn_w_value ); ?>" <?php selected( $current, $bn_w_value ); ?>><?php echo esc_html( $bn_w_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="bn-pf-af-hint"><?php esc_html_e( 'How much of a row the field takes on the profile edit and signup forms. Auto: paragraphs and choice lists take a full row, other fields half. Two half fields in a row sit side by side. Phones always show one field per row.', 'buddynext' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle admin_post_bn_create_profile_group form submission.
	 *
	 * @return void
	 */
	public function handle_create_group(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_create_profile_group' );

		$label      = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$type       = sanitize_key( wp_unslash( $_POST['type'] ?? 'flat' ) );
		$visibility = sanitize_key( wp_unslash( $_POST['visibility'] ?? 'public' ) );

		// Auto-generate group_key from label — no technical input required from admins.
		$group_key = sanitize_key( str_replace( '-', '_', sanitize_title( $label ) ) );

		if ( ! in_array( $type, self::GROUP_TYPES, true ) ) {
			$type = 'flat';
		}

		if ( ! in_array( $visibility, self::VISIBILITY_VALUES, true ) ) {
			$visibility = 'public';
		}

		if ( '' !== $group_key && '' !== $label ) {
			buddynext_service( 'profiles' )->create_group(
				array(
					'group_key'  => $group_key,
					'label'      => $label,
					'type'       => $type,
					'visibility' => $visibility,
					'sort_order' => 0,
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Whether a profile group is a repeater (multi-entry) group.
	 *
	 * Reads the cached group list from the profiles service — no extra query.
	 *
	 * @param int $group_id Profile group ID.
	 * @return bool True when the group exists and its type is 'repeater'.
	 */
	private function is_repeater_group( int $group_id ): bool {
		if ( $group_id <= 0 ) {
			return false;
		}

		foreach ( buddynext_service( 'profiles' )->get_groups() as $group ) {
			if ( (int) ( $group['id'] ?? 0 ) === $group_id ) {
				return 'repeater' === (string) ( $group['type'] ?? '' );
			}
		}

		return false;
	}

	/**
	 * Handle admin_post_bn_create_profile_field form submission.
	 *
	 * @return void
	 */
	public function handle_create_field(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_create_profile_field' );

		$group_id    = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );
		$label       = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$type        = sanitize_key( wp_unslash( $_POST['type'] ?? 'text' ) );
		$is_required = absint( wp_unslash( $_POST['is_required'] ?? 0 ) );

		// show_on_register is inert inside a repeater group — a signup form is
		// single-entry, so ProfileService::get_registration_fields() skips every
		// repeater group. The add panel hides the checkbox there; this is the
		// write-side guard, so the flag can never be persisted as a 1 that does
		// nothing (which is what made the toggle look broken).
		$show_on_register = ( isset( $_POST['show_on_register'] ) && ! $this->is_repeater_group( $group_id ) ) ? 1 : 0;
		// show_in_header puts the field in the profile hero's meta row. Inert in a
		// repeater group (the hero shows single values, not a variable list of
		// entries), so the same write-side guard as show_on_register keeps it from
		// persisting a 1 that renders nothing.
		$show_in_header = ( isset( $_POST['show_in_header'] ) && ! $this->is_repeater_group( $group_id ) ) ? 1 : 0;
		$visibility     = sanitize_key( wp_unslash( $_POST['visibility'] ?? 'public' ) );
		$description    = sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) );
		$placeholder    = sanitize_text_field( wp_unslash( $_POST['placeholder'] ?? '' ) );
		$width          = \BuddyNext\Profile\FieldType::sanitize_width( sanitize_key( wp_unslash( $_POST['width'] ?? 'auto' ) ) );

		if ( ! in_array( $type, self::field_types(), true ) ) {
			$type = 'text';
		}

		if ( ! in_array( $visibility, self::VISIBILITY_VALUES, true ) ) {
			$visibility = 'public';
		}

		// is_searchable only applies where it can actually do something: a type that
		// supports free-text search AND a visibility whose values reach an index.
		// sync_search_mirror() writes no mirror for followers / connections /
		// private, so storing 1 against those would record an intent the system
		// can never honour. The builder hides the control in the same cases; this
		// is the authority, because a UI gate is only a convenience.
		$is_searchable = ( isset( $_POST['is_searchable'] )
			&& \BuddyNext\Profile\FieldType::is_searchable_applicable( $type, $visibility ) ) ? 1 : 0;

		// Route options by field type.
		if ( in_array( $type, self::choice_types(), true ) ) {
			$options_raw = sanitize_textarea_field( wp_unslash( $_POST['options'] ?? '' ) );
			$parsed_opts = $this->parse_options_textarea( $options_raw );
		} elseif ( in_array( $type, self::date_types(), true ) ) {
			$date_display = sanitize_key( wp_unslash( $_POST['date_display'] ?? 'date' ) );
			$parsed_opts  = array( 'display' => in_array( $date_display, self::DATE_DISPLAY, true ) ? $date_display : 'date' );
		} else {
			$parsed_opts = null;
		}

		// Merge per-type option config (file MIME, number min/max/unit,
		// conditional trigger, advanced choices) submitted by Pro field types
		// under bn_field_options[*]. Merged — not overwritten — so a choice
		// type's core `options` list and Pro's extra keys coexist.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified via check_admin_referer() above; sanitized via sanitize_field_options().
		$pro_opts = $this->sanitize_field_options( isset( $_POST['bn_field_options'] ) ? wp_unslash( $_POST['bn_field_options'] ) : null );
		if ( null !== $pro_opts ) {
			$parsed_opts = is_array( $parsed_opts )
				? array_merge( $parsed_opts, $pro_opts )
				: $pro_opts;
		}

		// Auto-generate field_key from label — no technical input required from admins.
		$field_key = sanitize_key( str_replace( '-', '_', sanitize_title( $label ) ) );

		$created_id = 0;
		if ( $group_id > 0 && '' !== $field_key && '' !== $label ) {
			$service = buddynext_service( 'profiles' );

			// The key derives from the label and is table-wide UNIQUE, but the
			// LABEL may repeat (e.g. a "Level" field in several groups). Uniquify
			// the key instead of letting create_field()'s INSERT IGNORE silently
			// no-op while this screen still reported "saved" — the trap that
			// taught owners the create-then-rename workaround.
			$field_key = $service->unique_field_key( $field_key );

			$created_id = (int) $service->create_field(
				array(
					'group_id'         => $group_id,
					'field_key'        => $field_key,
					'label'            => $label,
					'type'             => $type,
					'options'          => $parsed_opts,
					'description'      => $description,
					'placeholder'      => $placeholder,
					'width'            => $width,
					'is_required'      => $is_required > 0 ? 1 : 0,
					'is_searchable'    => $is_searchable,
					'show_on_register' => $show_on_register,
					'show_in_header'   => $show_in_header,
					'visibility'       => $visibility,
					// Append at end of the group.
					'sort_order'       => $service->next_field_sort_order( $group_id ),
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					// Honest feedback: only report "saved" when a field row was
					// actually created; a swallowed insert surfaces as an error.
					'bn_pf_notice' => $created_id > 0 ? 'saved' : 'error',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Sanitize the per-type option matrix submitted under bn_field_options[*].
	 *
	 * Pro field types (file, number_advanced, conditional, multi_select_advanced,
	 * etc.) render their config inputs into Free's field-builder form under the
	 * shared `bn_field_options` array. Each key is sanitized to the kind the
	 * downstream renderer/validator expects:
	 *
	 *   - allowed_mime ............ comma-separated MIME list (text)
	 *   - max_size_mb ............. positive integer
	 *   - unit .................... text label
	 *   - min / max / step ........ numeric (decimals preserved; the inputs use
	 *                               step="any" and the renderer casts to float)
	 *   - trigger_field_id ........ positive integer (field row id)
	 *   - trigger_value ........... text
	 *   - choices_raw ............. one "value|label" per line → choices array
	 *
	 * Unknown keys pass through sanitize_text_field so future Pro types degrade
	 * gracefully without a Free code change. Returns null when nothing usable was
	 * submitted so callers can leave the options column untouched.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $raw Raw $_POST['bn_field_options'] value (already unslashed).
	 * @return array<string,mixed>|null Sanitized option map, or null when empty.
	 */
	private function sanitize_field_options( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$out = array();

		foreach ( $raw as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			switch ( $key ) {
				case 'max_size_mb':
				case 'trigger_field_id':
					$int = absint( $value );
					if ( $int > 0 ) {
						$out[ $key ] = $int;
					}
					break;

				case 'min':
				case 'max':
				case 'step':
					// Numeric; preserve decimals (inputs use step="any"). Blank
					// means "no constraint" so skip rather than store 0.
					$num = is_scalar( $value ) ? trim( (string) $value ) : '';
					if ( '' !== $num && is_numeric( $num ) ) {
						$out[ $key ] = ( false === strpos( $num, '.' ) )
							? (int) $num
							: (float) $num;
					}
					break;

				case 'choices_raw':
					$choices = $this->parse_choice_pairs( is_scalar( $value ) ? (string) $value : '' );
					if ( null !== $choices ) {
						$out['choices'] = $choices;
					}
					break;

				case 'allowed_mime':
				case 'unit':
				case 'trigger_value':
				default:
					$clean = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
					if ( '' !== $clean ) {
						$out[ $key ] = $clean;
					}
					break;
			}
		}

		/**
		 * Filter the sanitised per-field add-on options posted under bn_field_options[*].
		 *
		 * The loop above only understands scalar values. An add-on that posts
		 * structured configuration (e.g. a JSON-encoded rule set) sanitises and
		 * decodes its own keys here. Return null or an empty array for "nothing".
		 *
		 * @since 1.2.1
		 *
		 * @param array<string, mixed> $out Sanitised options so far.
		 * @param array<string, mixed> $raw Raw (unslashed) posted bn_field_options.
		 */
		$out = (array) apply_filters( 'buddynext_profile_field_options_sanitize', $out, $raw );

		return ! empty( $out ) ? $out : null;
	}

	/**
	 * Parse a "value|Label" textarea (one pair per line) into a choices array.
	 *
	 * The pipe separator is optional: a bare line uses its value as both the
	 * stored value and the display label. Matches the shape the multi-select
	 * renderer and the Pro options editor read back (`options['choices']`).
	 *
	 * @since 1.1.0
	 *
	 * @param string $raw Raw textarea content.
	 * @return array<int,array{value:string,label:string}>|null Choices, or null when blank.
	 */
	private function parse_choice_pairs( string $raw ): ?array {
		if ( '' === trim( $raw ) ) {
			return null;
		}

		$choices = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			if ( false !== strpos( $line, '|' ) ) {
				list( $value, $label ) = array_pad( explode( '|', $line, 2 ), 2, '' );
			} else {
				$value = $line;
				$label = $line;
			}

			$value = sanitize_text_field( $value );
			$label = sanitize_text_field( '' !== trim( (string) $label ) ? $label : $value );

			// Multi-value fields store their picks as a comma-joined string, so a
			// comma inside a choice VALUE splits into two bogus tokens and the
			// member's selection is dropped/garbled. Slugify a value that carries the
			// delimiter to a safe token (the LABEL keeps the comma for display).
			// Comma-free values are left byte-identical, so existing configs re-save
			// unchanged and no member's stored selection is orphaned.
			if ( false !== strpos( $value, ',' ) ) {
				$value = sanitize_title( $value );
			}

			if ( '' !== $value ) {
				$choices[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
		}

		return ! empty( $choices ) ? $choices : null;
	}

	/**
	 * Parse a textarea of options (one per line) into an array, or null if empty.
	 *
	 * Each non-blank line becomes one option value. Blank lines are ignored. A box
	 * holding any "value|Label" line is read as value/label pairs instead, so a
	 * choice whose label differs from its stored value keeps both.
	 *
	 * @param string $raw Sanitized textarea content.
	 * @return array<int,mixed>|null Option strings (or value/label pairs), or null when input is blank.
	 */
	private function parse_options_textarea( string $raw ): ?array {
		if ( '' === trim( $raw ) ) {
			return null;
		}

		if ( false !== strpos( $raw, '|' ) ) {
			return $this->parse_choice_pairs( $raw );
		}

		$lines = array_values(
			array_filter(
				array_map( 'sanitize_text_field', explode( "\n", $raw ) ),
				static fn( string $l ) => '' !== $l
			)
		);

		return ! empty( $lines ) ? $lines : null;
	}

	/**
	 * Render a field's stored options back into the editor textarea.
	 *
	 * The exact inverse of parse_options_textarea(): whatever this prints must
	 * parse back to the same option list, so opening a field's edit panel and
	 * pressing Save without touching anything is a no-op.
	 *
	 * It was previously `implode( "\n", (array) $field['options'] )`, which is
	 * only correct while `options` holds the flat string list that
	 * parse_options_textarea() returns. It does not, whenever a Pro advanced
	 * field is in play: handle_create/handle_update array_merge() the core list
	 * with sanitize_field_options()'s output, which is keyed by STRING
	 * (`choices`, `trigger_value`, `min`, `max`, `unit`, …) and whose `choices`
	 * entry is itself an array of value/label pairs. So the stored shape is
	 * mixed:
	 *
	 *   { 0:"Red", 1:"Green", choices:[{value,label},…], trigger_value:"yes", unit:"kg" }
	 *
	 * Imploding that raised "Array to string conversion" and printed
	 * `Red\nGreen\nArray\nyes\nkg`. Saving that back — even with no edit —
	 * turned the field's options into ["Red","Green","Array","yes","kg"]:
	 * three junk entries in the member-facing dropdown, and every Pro key
	 * destroyed. That is why this is the inverse function and not a cast.
	 *
	 * Only the integer-keyed part is the core choice list; string keys are
	 * Pro's config and belong to the Pro editor, not this textarea.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $options Stored `options` payload for the field.
	 * @return string One option per line, ready for the textarea.
	 */
	private function options_to_textarea( array $options ): string {
		$lines = array();

		// A `choices` list (the shape 1.2.4 advanced fields saved) is what
		// FieldType::choices() serves to members, so it is what the owner must see.
		if ( ! empty( $options['choices'] ) && is_array( $options['choices'] ) ) {
			$options = $options['choices'];
		}

		foreach ( $options as $key => $option ) {
			// Pro's per-type configuration is string-keyed — skip it. Printing it
			// here is what leaked "Array", the trigger value and the unit into the
			// choice list.
			if ( ! is_int( $key ) ) {
				continue;
			}

			if ( is_scalar( $option ) ) {
				$lines[] = (string) $option;
				continue;
			}

			// A value/label pair. Emit "value|Label" only when the label differs, so
			// members' stored answers (the value) and the label both survive an edit;
			// parse_options_textarea() reads that line back as the same pair.
			if ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$value   = (string) $option['value'];
				$label   = isset( $option['label'] ) && is_scalar( $option['label'] ) ? (string) $option['label'] : $value;
				$lines[] = $label === $value ? $value : $value . '|' . $label;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Handle admin_post_bn_delete_profile_group form submission.
	 *
	 * Delegates to ProfileService::delete_group() which enforces the system-group
	 * guard and cascades deletes through fields and their stored values.
	 *
	 * @return void
	 */
	public function handle_delete_group(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$group_id = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );

		check_admin_referer( 'bn_delete_profile_group_' . $group_id );

		$notice = 'deleted';
		if ( $group_id > 0 ) {
			$service = buddynext_service( 'profiles' );

			// §4.2 impact-confirm: when the group's fields hold stored values,
			// the delete must arrive with a matching type-to-confirm token (the
			// group name or DELETE). The admin UI collects it; this server check
			// is the enforcement, so a hand-crafted POST cannot skip it.
			$group       = $service->get_group( $group_id );
			$group_label = (string) ( $group['label'] ?? '' );
			$field_ids   = $service->field_ids_in_group( $group_id );

			$affected = $service->count_users_with_field_values( $field_ids );

			if ( $affected > 0 && ! $this->confirm_text_matches( $group_label ) ) {
				$notice = 'confirm';
			} else {
				$result = $service->delete_group( $group_id );
				if ( is_wp_error( $result ) ) {
					// System groups refuse deletion — surface the refusal instead
					// of a false "Deleted." success.
					$notice = 'locked';
				}
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_delete_profile_field form submission.
	 *
	 * Delegates to ProfileService::delete_field() which cascades the delete to
	 * bn_profile_values before removing the field definition row.
	 *
	 * @return void
	 */
	public function handle_delete_field(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$field_id = absint( wp_unslash( $_POST['field_id'] ?? 0 ) );

		check_admin_referer( 'bn_delete_profile_field_' . $field_id );

		$notice = 'deleted';
		if ( $field_id > 0 ) {
			$service = buddynext_service( 'profiles' );

			// §4.2 impact-confirm: a field with stored member values only deletes
			// when the request carries a matching type-to-confirm token (the
			// field name or DELETE). Server-side enforcement — the UI input alone
			// is not the gate.
			$field       = $service->get_field( $field_id );
			$field_label = (string) ( $field['label'] ?? '' );

			$affected = $service->count_users_with_field_values( array( $field_id ) );

			if ( $affected > 0 && ! $this->confirm_text_matches( $field_label ) ) {
				$notice = 'confirm';
			} else {
				$result = $service->delete_field( $field_id );
				if ( is_wp_error( $result ) ) {
					// System fields refuse deletion — surface the refusal instead
					// of a false "Deleted." success.
					$notice = 'locked';
				}
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Whether the submitted type-to-confirm token authorises a destructive
	 * delete (§4.2).
	 *
	 * Accepts the item's current name or the literal word DELETE, both
	 * case-insensitively and whitespace-trimmed. Called only after the nonce
	 * has been verified by the delete handlers.
	 *
	 * @param string $label Current field/group label the admin must retype.
	 * @return bool
	 */
	private function confirm_text_matches( string $label ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the calling delete handler.
		$input = trim( sanitize_text_field( wp_unslash( $_POST['bn_confirm_text'] ?? '' ) ) );

		if ( '' === $input ) {
			return false;
		}

		if ( 0 === strcasecmp( $input, 'DELETE' ) ) {
			return true;
		}

		return \BuddyNext\Support\Text::lower( $input ) === \BuddyNext\Support\Text::lower( trim( $label ) );
	}

	/**
	 * Handle admin_post_bn_update_profile_group — update visibility and/or the
	 * member-type restriction on a group.
	 *
	 * @return void
	 */
	public function handle_update_group(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$group_id = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );

		check_admin_referer( 'bn_update_profile_group_' . $group_id );

		// Each inline group control autosubmits its own single-attribute form,
		// so only the submitted attribute is updated — a visibility change must
		// never clobber the member-type restriction and vice versa.
		$update = array();

		// Rename (the pencil control next to the group name). The group's TYPE
		// (single vs multiple entries) is deliberately not updatable — converting
		// a repeater with stored entries would orphan entry-indexed values.
		if ( isset( $_POST['label'] ) ) {
			$new_label = sanitize_text_field( wp_unslash( $_POST['label'] ) );
			if ( '' !== $new_label ) {
				$update['label'] = $new_label;
			}
		}

		if ( isset( $_POST['visibility'] ) ) {
			$visibility = sanitize_key( wp_unslash( $_POST['visibility'] ) );
			if ( ! in_array( $visibility, self::VISIBILITY_VALUES, true ) ) {
				$visibility = 'public';
			}
			$update['visibility'] = $visibility;
		}

		// Intro (same panel as the rename). Empty clears it.
		if ( isset( $_POST['intro'] ) ) {
			$update['intro'] = sanitize_textarea_field( wp_unslash( $_POST['intro'] ) );
		}

		// G2 (per-member-type profiles): limit the group to one LIVE member
		// type. Empty = every member sees it (the default). Unknown slugs are
		// refused so a stale form cannot point the group at a deleted type.
		if ( isset( $_POST['type_restriction'] ) ) {
			$restriction = sanitize_key( wp_unslash( $_POST['type_restriction'] ) );
			if ( '' === $restriction ) {
				$update['type_restriction'] = null;
			} else {
				$live_slugs = array_map(
					static fn( $t ) => (string) ( $t['slug'] ?? '' ),
					(array) buddynext_service( 'member_types' )->get_all()
				);
				if ( in_array( $restriction, $live_slugs, true ) ) {
					$update['type_restriction'] = $restriction;
				}
			}
		}

		// Write through ProfileService so the definition caches ('all_groups' /
		// 'all_fields') are busted in the one place that owns the table.
		if ( $group_id > 0 && ! empty( $update ) ) {
			buddynext_service( 'profiles' )->update_group( $group_id, $update );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_update_profile_field — update is_required, is_active or visibility on a field.
	 *
	 * @return void
	 */
	public function handle_update_field(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$field_id = absint( wp_unslash( $_POST['field_id'] ?? 0 ) );

		check_admin_referer( 'bn_update_profile_field_' . $field_id );

		if ( $field_id <= 0 ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'buddynext-members',
						'tab'          => 'profile-fields',
						'bn_pf_notice' => 'error',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$attr    = sanitize_key( wp_unslash( $_POST['attr'] ?? '' ) );
		$service = buddynext_service( 'profiles' );

		// Route through update_field so the same protected-field rules apply and
		// the 'all_fields' cache is busted where the table is owned. Changing
		// visibility here may also clear is_searchable when the new visibility
		// can no longer back a search index — the service enforces that invariant.
		$result = true;

		if ( 'is_required' === $attr ) {
			$result = $service->update_field( $field_id, array( 'is_required' => isset( $_POST['is_required'] ) ? 1 : 0 ) );
		} elseif ( 'is_active' === $attr ) {
			// Off hides the field from members and keeps every stored value.
			$result = $service->update_field( $field_id, array( 'is_active' => isset( $_POST['is_active'] ) ? 1 : 0 ) );
		} elseif ( 'visibility' === $attr ) {
			$visibility = sanitize_key( wp_unslash( $_POST['visibility'] ?? 'public' ) );
			if ( in_array( $visibility, self::VISIBILITY_VALUES, true ) ) {
				$result = $service->update_field( $field_id, array( 'visibility' => $visibility ) );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_edit_profile_field — full field update (label, type, options, required, visibility).
	 *
	 * @return void
	 */
	public function handle_edit_field(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$field_id = absint( wp_unslash( $_POST['field_id'] ?? 0 ) );

		check_admin_referer( 'bn_edit_profile_field_' . $field_id );

		if ( $field_id <= 0 ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'buddynext-members',
						'tab'          => 'profile-fields',
						'bn_pf_notice' => 'error',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$service = buddynext_service( 'profiles' );

		// The type this field ALREADY is. Read before anything can overwrite it, because it
		// is the only place the truth is recorded — nothing else remembers a field's previous
		// type, so a bad write here is unrecoverable even after the add-on comes back.
		$stored_row = $service->get_field( $field_id );

		$stored_type     = (string) ( $stored_row['type'] ?? '' );
		$stored_group_id = (int) ( $stored_row['group_id'] ?? 0 );

		$label       = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$type        = sanitize_key( wp_unslash( $_POST['type'] ?? $stored_type ) );
		$visibility  = sanitize_key( wp_unslash( $_POST['visibility'] ?? 'public' ) );
		$description = sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) );
		$placeholder = sanitize_text_field( wp_unslash( $_POST['placeholder'] ?? '' ) );
		$width       = \BuddyNext\Profile\FieldType::sanitize_width( sanitize_key( wp_unslash( $_POST['width'] ?? 'auto' ) ) );

		// An unrecognised submitted type falls back to the type the field ALREADY HAS — never
		// to 'text'. Coercing to text turned "I do not know this type" into "so I will
		// silently replace it".
		if ( ! in_array( $type, self::field_types(), true ) ) {
			$type = ( '' !== $stored_type ) ? $stored_type : 'text';
		}

		// THE ACTUAL FIX, and it has to be this strong.
		//
		// If this install does not understand the type the field CURRENTLY IS, its owning
		// add-on is inactive — and then the type column is not ours to touch, no matter what
		// was submitted. Free cannot render that type's option inputs, cannot validate its
		// values, and cannot show the admin what they are changing away from. A write here is
		// not an edit; it is a blind overwrite of a definition nobody in this request can see.
		//
		// This is what makes the guard REAL rather than decorative. The card asks only for
		// "preserve an unknown type instead of coercing to text" — but in the reported
		// scenario the browser submits type=text, which IS a known type, so that check passes
		// and the destruction happens anyway. A fix that stops at the whitelist ships nothing.
		//
		// Cost of being this strict: an admin genuinely wanting to convert a location field
		// into a text field must reactivate the add-on first (or delete the field). That is
		// the right trade. The reverse mistake is unrecoverable — nothing anywhere records
		// what a field's type used to be.
		$stored_type_is_known = '' !== $stored_type && in_array( $stored_type, self::field_types(), true );
		$type_is_known        = in_array( $type, self::field_types(), true );

		if ( '' !== $stored_type && ! $stored_type_is_known ) {
			$type          = $stored_type;
			$type_is_known = false;
		}

		if ( ! in_array( $visibility, self::VISIBILITY_VALUES, true ) ) {
			$visibility = 'public';
		}

		// Route options by field type.
		if ( in_array( $type, self::choice_types(), true ) ) {
			$options_raw = sanitize_textarea_field( wp_unslash( $_POST['options'] ?? '' ) );
			$parsed_opts = $this->parse_options_textarea( $options_raw );
		} elseif ( in_array( $type, self::date_types(), true ) ) {
			$date_display = sanitize_key( wp_unslash( $_POST['date_display'] ?? 'date' ) );
			$parsed_opts  = array( 'display' => in_array( $date_display, self::DATE_DISPLAY, true ) ? $date_display : 'date' );
		} else {
			$parsed_opts = null;
		}

		// Merge per-type option config (file MIME, number min/max/unit,
		// conditional trigger, advanced choices) submitted by Pro field types
		// under bn_field_options[*]. Merged — not overwritten — so a choice
		// type's core `options` list and Pro's extra keys coexist.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified via check_admin_referer() above; sanitized via sanitize_field_options().
		$pro_opts = $this->sanitize_field_options( isset( $_POST['bn_field_options'] ) ? wp_unslash( $_POST['bn_field_options'] ) : null );
		if ( null !== $pro_opts ) {
			$parsed_opts = is_array( $parsed_opts )
				? array_merge( $parsed_opts, $pro_opts )
				: $pro_opts;
		}

		// An untouched Options box means "leave the choices alone". Parsing it back
		// would flatten a stored `choices` list (and replace it with null when the
		// box rendered blank), so keep the stored list and only merge the new per-type config.
		$stored_opts = json_decode( (string) ( $stored_row['options'] ?? '' ), true );
		$stored_opts = is_array( $stored_opts ) ? $stored_opts : array();
		if ( ! empty( $stored_opts ) && in_array( $type, self::choice_types(), true )
			&& $this->parse_options_textarea( sanitize_textarea_field( wp_unslash( $_POST['options'] ?? '' ) ) ) === $this->parse_options_textarea( $this->options_to_textarea( $stored_opts ) ) ) {
			$kept        = array_filter( $stored_opts, static fn( $k ) => is_int( $k ) || 'choices' === $k, ARRAY_FILTER_USE_KEY );
			$parsed_opts = array_merge( $kept, (array) $pro_opts );
		}

		$is_required = isset( $_POST['is_required'] ) ? 1 : 0;
		// Same two gates as the add path — see the note there.
		$is_searchable    = ( isset( $_POST['is_searchable'] )
			&& \BuddyNext\Profile\FieldType::is_searchable_applicable( $type, $visibility ) ) ? 1 : 0;
		$show_on_register = isset( $_POST['show_on_register'] ) ? 1 : 0;
		$show_in_header   = isset( $_POST['show_in_header'] ) ? 1 : 0;

		if ( '' === $label ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'buddynext-members',
						'tab'          => 'profile-fields',
						'bn_pf_notice' => 'error',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// Moving the field to another group. update_field() weighs whether the move
		// is safe (field_move_blocker) and writes atomically — nothing lands if the
		// move is refused — so this screen no longer runs its own pre-check.
		$submitted_group = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );
		$moving_group    = $submitted_group > 0 && $submitted_group !== $stored_group_id;

		$data = array(
			'label'            => $label,
			'description'      => $description,
			'placeholder'      => $placeholder,
			'width'            => $width,
			'is_required'      => $is_required,
			'is_searchable'    => $is_searchable,
			'show_on_register' => $show_on_register,
			'show_in_header'   => $show_in_header,
			'visibility'       => $visibility,
		);

		// Only touch `type` / `options` when this install understands the type. With
		// the owning add-on inactive, $type is round-tripped to the stored (unknown)
		// value and Free renders none of that type's option inputs — writing either
		// would blindly overwrite a definition nobody in this request can see, and
		// update_field() would reject the unknown type outright. Omitting both leaves
		// the type and its per-type config intact for when the add-on returns.
		if ( $type_is_known ) {
			$data['type']    = $type;
			$data['options'] = $parsed_opts; // array|null — update_field() encodes it.
		}

		if ( $moving_group ) {
			$data['group_id'] = $submitted_group;
		}

		// Single write through the service: it busts the 'all_fields' cache, migrates
		// stored values on a type change (convert_field_values), and fires
		// buddynext_profile_field_updated so search mirrors rebuild — all the steps
		// this handler used to hand-roll, now owned in one place.
		$result = $service->update_field( $field_id, $data );

		$notice = 'saved';
		if ( is_wp_error( $result ) ) {
			// A refused move writes nothing — surface which refusal it was; any other
			// error (should not occur: field exists, type pre-resolved to a known one)
			// falls back to the generic notice.
			switch ( $result->get_error_code() ) {
				case 'bn_field_move_would_hide_entries':
					$notice = 'move_entries';
					break;
				case 'bn_group_not_found':
					$notice = 'move_group';
					break;
				default:
					$notice = 'error';
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_reorder_group — swap a group's sort_order with the adjacent one.
	 *
	 * @return void
	 */
	public function handle_reorder_group(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$group_id  = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );
		$direction = sanitize_key( wp_unslash( $_POST['direction'] ?? '' ) );

		check_admin_referer( 'bn_reorder_group_' . $group_id );

		// The adjacent-sibling sort_order swap (with the equal-value tie-break) and
		// the cache bust both live in ProfileService::reorder_group — the one owner
		// of this table. A boundary move (first up / last down) is a no-op there.
		if ( $group_id > 0 && in_array( $direction, array( 'up', 'down' ), true ) ) {
			buddynext_service( 'profiles' )->reorder_group( $group_id, $direction );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_reorder_field — swap a field's sort_order with the adjacent one.
	 *
	 * @return void
	 */
	public function handle_reorder_field(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$field_id  = absint( wp_unslash( $_POST['field_id'] ?? 0 ) );
		$direction = sanitize_key( wp_unslash( $_POST['direction'] ?? '' ) );

		check_admin_referer( 'bn_reorder_field_' . $field_id );

		// reorder_field() reads the field's group, swaps sort_order with the
		// adjacent sibling in that group (same tie-break), and busts the cache —
		// one owner for the table. A boundary move is a no-op there.
		if ( $field_id > 0 && in_array( $direction, array( 'up', 'down' ), true ) ) {
			buddynext_service( 'profiles' )->reorder_field( $field_id, $direction );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'buddynext-members',
					'tab'          => 'profile-fields',
					'bn_pf_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the Profile Fields tab: group cards with nested field lists,
	 * inline add-group and add-field forms.
	 *
	 * @return void
	 */
	public function render_profile_fields_tab(): void {
		// CRUD result feedback. Every create/update/delete/reorder handler redirects
		// here with bn_pf_notice (the screen used to render nothing, so saves and
		// failures alike were silent).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bn_pf_notice = isset( $_GET['bn_pf_notice'] ) ? sanitize_key( wp_unslash( $_GET['bn_pf_notice'] ) ) : '';
		if ( 'saved' === $bn_pf_notice ) {
			AdminPageBase::render_notice( __( 'Profile fields saved.', 'buddynext' ), 'success' );
		} elseif ( 'deleted' === $bn_pf_notice ) {
			AdminPageBase::render_notice( __( 'Deleted.', 'buddynext' ), 'success' );
		} elseif ( 'error' === $bn_pf_notice ) {
			AdminPageBase::render_notice( __( 'Not saved: please check the field name and try again.', 'buddynext' ), 'error' );
		} elseif ( 'locked' === $bn_pf_notice ) {
			AdminPageBase::render_notice( __( 'This is a core field used by search and member cards - it cannot be deleted.', 'buddynext' ), 'error' );
		} elseif ( 'move_entries' === $bn_pf_notice ) {
			AdminPageBase::render_notice(
				__( 'Not moved - some members have more than one entry for this field, and a non-repeating group shows only the first. Move it to another repeating group, or remove the extra entries first. Nothing else on the form was saved.', 'buddynext' ),
				'error'
			);
		} elseif ( 'move_group' === $bn_pf_notice ) {
			AdminPageBase::render_notice(
				__( 'Not moved - that group no longer exists. Nothing else on the form was saved.', 'buddynext' ),
				'error'
			);
		} elseif ( 'confirm' === $bn_pf_notice ) {
			AdminPageBase::render_notice( __( 'Not deleted - the confirmation text did not match. Type the exact name (or DELETE) to remove an item that has stored member values.', 'buddynext' ), 'error' );
		}

		// Off fields stay listed here, so the owner can turn them back On.
		$groups      = buddynext_service( 'profiles' )->get_fields( true );
		$post_url    = admin_url( 'admin-post.php' );
		$base_url    = admin_url( 'admin.php?page=buddynext-members&tab=profile-fields' );
		$group_count = count( $groups );

		// §4.2 impact-confirm: per-field and per-group affected-member counts
		// (two aggregate queries total). A field/group with stored values renders
		// a type-to-confirm step on its delete control; the delete handlers
		// re-verify server-side.
		$impact_counts = buddynext_service( 'profiles' )->value_user_counts();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$show_add_group = absint( wp_unslash( $_GET['add_group'] ?? 0 ) );
		$add_group_url  = add_query_arg( 'add_group', '1', $base_url );

		// Single source of truth for type behaviour — drives the dropdown,
		// the options editor, and the searchable control.
		$type_matrix       = self::field_type_matrix();
		$field_type_labels = array();
		foreach ( $type_matrix as $slug => $meta ) {
			$field_type_labels[ $slug ] = (string) $meta['label'];
		}

		// member_type_multiselect is a SPACE setting — "which member types may
		// auto-join this space", a filter over a SET of types. A USER has exactly
		// ONE type, offered as the single-select `member_type` type instead. Keep the
		// multi-select out of the per-user field builder while leaving it a valid type
		// for space fields (CoreSpaceFields). It stays in field_types() so any legacy
		// field still validates; it is only absent from the new-field dropdown.
		unset( $field_type_labels['member_type_multiselect'] );

		/**
		 * Filter the human-readable labels for profile field types shown in
		 * the admin field builder.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, string> $field_type_labels Map of slug => label.
		 */
		$field_type_labels = (array) apply_filters( 'buddynext_profile_field_type_labels', $field_type_labels );

		// Choice + searchable-capable type slugs, for per-option data attributes.
		$choice_type_slugs     = self::choice_types();
		$searchable_type_slugs = self::searchable_capable_types();

		$vis_labels = array(
			'public'      => __( 'Public', 'buddynext' ),
			'members'     => __( 'Members only', 'buddynext' ),
			'followers'   => __( 'Followers only', 'buddynext' ),
			'connections' => __( 'Connections only', 'buddynext' ),
			'private'     => __( 'Only me', 'buddynext' ),
		);

		// G2: the "Limit to member type" control is populated from the site's
		// LIVE member types and only rendered when the owner has defined any —
		// no dead control on sites without member types.
		$member_types = array();
		if ( function_exists( 'buddynext_service' ) ) {
			$mt_service = buddynext_service( 'member_types' );
			if ( is_object( $mt_service ) && method_exists( $mt_service, 'get_all' ) ) {
				$member_types = (array) $mt_service->get_all();
			}
		}
		?>

		<div class="bn-pf-wrap">

		<?php $this->render_setup_issues( $groups ); ?>

		<?php foreach ( $groups as $gi => $group ) : ?>
			<?php
			$gid          = absint( $group['id'] );
			$is_system    = ! empty( $group['is_system'] );
			$field_count  = count( $group['fields'] );
			$is_first_grp = ( 0 === $gi );
			$is_last_grp  = ( $group_count - 1 === $gi );
			$panel_id     = 'bn-pf-panel-' . $gid;
			?>
			<div class="bn-settings-section bn-pf-card">

				<!-- Group header: LEFT = identity (title + badges), RIGHT = one compact control row. -->
				<div class="bn-ss-header bn-pf-card-head">
					<div class="bn-pf-head-id">
						<span class="bn-ss-title bn-pf-group-name"><?php echo esc_html( $group['label'] ); ?></span>

						<button type="button" class="bn-pf-icon-btn bn-pf-group-rename"
							data-bn-pf-toggle="bn-pf-rename-<?php echo absint( $gid ); ?>"
							title="<?php esc_attr_e( 'Edit group name and intro', 'buddynext' ); ?>"
							aria-label="<?php esc_attr_e( 'Edit group name and intro', 'buddynext' ); ?>"><?php buddynext_icon( 'edit' ); ?></button>

						<?php if ( $is_system ) : ?>
							<span class="bn-pf-badge bn-pf-b-system"><?php esc_html_e( 'System', 'buddynext' ); ?></span>
						<?php endif; ?>

						<span class="bn-pf-badge <?php echo 'repeater' === $group['type'] ? 'bn-pf-b-repeater' : 'bn-pf-b-flat'; ?>"
							title="<?php esc_attr_e( 'Whether a group holds one value per field or multiple entries is set when the group is created and cannot be changed afterwards.', 'buddynext' ); ?>">
							<?php echo 'repeater' === $group['type'] ? esc_html__( 'Multiple entries', 'buddynext' ) : esc_html__( 'Single entry', 'buddynext' ); ?>
						</span>

						<span class="bn-pf-badge bn-pf-b-count">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of fields */
									_n( '%d field', '%d fields', $field_count, 'buddynext' ),
									$field_count
								)
							);
							?>
						</span>
					</div><!-- .bn-pf-head-id -->

					<div class="bn-pf-head-actions">
						<!-- Inline group visibility -->
						<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
							<input type="hidden" name="action" value="bn_update_profile_group">
							<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
							<?php wp_nonce_field( 'bn_update_profile_group_' . $gid ); ?>
							<?php
							/*
							 * The hint carries the whole model, because the control cannot.
							 *
							 * This select and the per-field select two rows down offer the
							 * IDENTICAL option list and mean opposite things: the group is a
							 * CEILING (ProfileService::effective_visibility(), owner decision
							 * 2026-08-09), the field is the value. An owner sets the section to
							 * Public, sees every field row still reading "Members only", and
							 * reasonably concludes the setting is broken - then reports that
							 * the About tab is invisible to logged-out visitors, which is the
							 * ceiling working exactly as designed (Basecamp 10264258439).
							 *
							 * The model IS explained once, on the Add Field form, which is
							 * collapsed by default and so is never read by an owner managing
							 * fields that already exist. Said here, on the control itself, in
							 * the same explanatory-title form the member-type select below
							 * already uses - the header row is a toolbar with no space for a
							 * description paragraph.
							 */
							?>
							<select class="bn-pf-head-select bn-pf-vis-grp" name="visibility" data-bn-autosubmit aria-label="<?php esc_attr_e( 'Section visibility', 'buddynext' ); ?>" title="<?php esc_attr_e( 'Maximum visibility for this section - a field inside it can be more private than this, never more public. Setting a section to Public does not publish the fields inside it.', 'buddynext' ); ?>">
								<?php foreach ( $vis_labels as $vis_val => $vis_lbl ) : ?>
									<option value="<?php echo esc_attr( $vis_val ); ?>" <?php selected( $group['visibility'], $vis_val ); ?>>
										<?php echo esc_html( $vis_lbl ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</form>

						<?php if ( ! empty( $member_types ) ) : ?>
							<?php $grp_restriction = (string) ( $group['type_restriction'] ?? '' ); ?>
							<!-- Inline member-type restriction (per-member-type profiles) -->
							<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
								<input type="hidden" name="action" value="bn_update_profile_group">
								<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
								<?php wp_nonce_field( 'bn_update_profile_group_' . $gid ); ?>
								<select class="bn-pf-head-select bn-pf-type-restrict" name="type_restriction" data-bn-autosubmit aria-label="<?php esc_attr_e( 'Member type', 'buddynext' ); ?>"
									title="<?php esc_attr_e( 'Limit to member type - this section only appears on profiles of members with the selected type.', 'buddynext' ); ?>">
									<option value="" <?php selected( $grp_restriction, '' ); ?>><?php esc_html_e( 'All member types', 'buddynext' ); ?></option>
									<?php foreach ( $member_types as $mt ) : ?>
										<?php
										$mt_slug = (string) ( $mt['slug'] ?? '' );
										$mt_name = (string) ( $mt['name'] ?? $mt_slug );
										if ( '' === $mt_slug ) {
											continue;
										}
										?>
										<option value="<?php echo esc_attr( $mt_slug ); ?>" <?php selected( $grp_restriction, $mt_slug ); ?>>
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: member type name. */
													__( 'Only: %s', 'buddynext' ),
													$mt_name
												)
											);
											?>
										</option>
									<?php endforeach; ?>
								</select>
							</form>
						<?php endif; ?>

						<?php if ( ! $is_first_grp ) : ?>
							<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
								<input type="hidden" name="action" value="bn_reorder_group">
								<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
								<input type="hidden" name="direction" value="up">
								<?php wp_nonce_field( 'bn_reorder_group_' . $gid ); ?>
								<button type="submit" class="bn-pf-icon-btn" title="<?php esc_attr_e( 'Move group up', 'buddynext' ); ?>">↑</button>
							</form>
						<?php endif; ?>

						<?php if ( ! $is_last_grp ) : ?>
							<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
								<input type="hidden" name="action" value="bn_reorder_group">
								<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
								<input type="hidden" name="direction" value="down">
								<?php wp_nonce_field( 'bn_reorder_group_' . $gid ); ?>
								<button type="submit" class="bn-pf-icon-btn" title="<?php esc_attr_e( 'Move group down', 'buddynext' ); ?>">↓</button>
							</form>
						<?php endif; ?>

						<a href="#<?php echo esc_attr( $panel_id ); ?>"
							class="bn-pf-add-btn"
							data-bn-pf-toggle="<?php echo esc_attr( $panel_id ); ?>">
							+ <?php esc_html_e( 'Add field', 'buddynext' ); ?>
						</a>

						<?php if ( ! $is_system ) : ?>
							<?php
							$del_nonce    = wp_create_nonce( 'bn_delete_profile_group_' . $gid );
							$grp_affected = (int) ( $impact_counts['groups'][ $gid ] ?? 0 );
							?>
							<?php
							$grp_confirm_body = $grp_affected > 0
								? sprintf(
									/* translators: 1: number of members with stored values, 2: name of the group or field being deleted. */
									_n(
										'This permanently deletes stored values for %1$d member. Type "%2$s" or DELETE to confirm.',
										'This permanently deletes stored values for %1$d members. Type "%2$s" or DELETE to confirm.',
										$grp_affected,
										'buddynext'
									),
									$grp_affected,
									$group['label']
								)
								: sprintf(
									/* translators: %s: name of the group being deleted. */
									__( 'Delete the section "%s"? No member has stored a value in it.', 'buddynext' ),
									$group['label']
								);
							?>
							<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form bn-del-form"
								data-bn-confirm="1"
								data-bn-confirm-title="<?php esc_attr_e( 'Delete section', 'buddynext' ); ?>"
								data-bn-confirm-body="<?php echo esc_attr( $grp_confirm_body ); ?>"
								data-bn-confirm-label="<?php esc_attr_e( 'Delete section', 'buddynext' ); ?>"
								<?php if ( $grp_affected > 0 ) : ?>
									data-bn-confirm-token="<?php echo esc_attr( $group['label'] ); ?>"
									data-bn-confirm-token-label="<?php esc_attr_e( 'Type the section name or DELETE to confirm', 'buddynext' ); ?>"
								<?php endif; ?>
							>
								<input type="hidden" name="action" value="bn_delete_profile_group">
								<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
								<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $del_nonce ); ?>">
								<button type="submit" class="bn-pf-del-group-btn"><?php esc_html_e( 'Delete group', 'buddynext' ); ?></button>
							</form>
						<?php endif; ?>
					</div><!-- .bn-pf-head-actions -->
				</div><!-- .bn-ss-header / .bn-pf-card-head -->

				<!-- Inline rename panel — toggled by the pencil next to the group name.
					The service and REST always supported updating the label; this was
					the missing wp-admin control (owners could not rename a group). -->
				<div id="bn-pf-rename-<?php echo absint( $gid ); ?>" class="bn-pf-af-panel bn-pf-rename-panel">
					<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
						<input type="hidden" name="action" value="bn_update_profile_group">
						<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
						<?php wp_nonce_field( 'bn_update_profile_group_' . $gid ); ?>
						<div class="bn-pf-af-field">
							<label for="bn-pf-rename-input-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Group name', 'buddynext' ); ?></label>
							<input type="text" id="bn-pf-rename-input-<?php echo absint( $gid ); ?>"
								name="label" class="regular-text"
								value="<?php echo esc_attr( $group['label'] ); ?>" required>
						</div>
						<div class="bn-pf-af-field">
							<label for="bn-pf-intro-input-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Intro', 'buddynext' ); ?></label>
							<textarea id="bn-pf-intro-input-<?php echo absint( $gid ); ?>" name="intro" rows="3" class="large-text"
								placeholder="<?php esc_attr_e( 'For example: These details are only visible to staff and are used for club administration.', 'buddynext' ); ?>"><?php echo esc_textarea( (string) ( $group['intro'] ?? '' ) ); ?></textarea>
							<p class="bn-pf-af-hint"><?php esc_html_e( 'Shown above this group\'s fields on the profile edit and signup forms. Not shown on the profile itself. Leave blank to show nothing.', 'buddynext' ); ?></p>
						</div>
						<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
					</form>
				</div>

				<div class="bn-ss-body bn-pf-card-body">
				<!-- Fields table -->
				<?php if ( ! empty( $group['fields'] ) ) : ?>
					<?php
					/*
					 * Scroll wrapper: .bn-pf-card sets overflow:hidden, so once the
					 * table is wider than the card — around 1150px with the WP admin
					 * sidebar expanded — the Visible To column and the Edit/Delete
					 * icons are clipped off the right edge with no scrollbar, which
					 * puts them permanently out of reach. Same pattern the Members
					 * list table already uses.
					 */
					?>
					<div class="bn-table-wrap__scroll">
					<table class="bn-pf-table">
						<thead>
							<tr>
								<th class="bn-a-pf-swatch"><?php esc_html_e( 'Order', 'buddynext' ); ?></th>
								<th><?php esc_html_e( 'Field name', 'buddynext' ); ?></th>
								<th><?php esc_html_e( 'Type', 'buddynext' ); ?></th>
								<th><?php esc_html_e( 'Required', 'buddynext' ); ?></th>
								<th><?php esc_html_e( 'Visible to', 'buddynext' ); ?></th>
								<th><?php esc_html_e( 'On', 'buddynext' ); ?></th>
								<th class="bn-a-pf-swatch"></th>
							</tr>
						</thead>
						<tbody>
						<?php
						$field_list  = $group['fields'];
						$field_total = count( $field_list );
						foreach ( $field_list as $fi => $field ) :
							$fid          = absint( $field['id'] );
							$is_first_fld = ( 0 === $fi );
							$is_last_fld  = ( $field_total - 1 === $fi );
							$type_lbl     = $field_type_labels[ $field['type'] ] ?? esc_html( $field['type'] );
							$field_vis    = $field['visibility'] ?? 'public';
							$field_on     = ! empty( $field['is_active'] );
							?>
							<tr<?php echo $field_on ? '' : ' class="bn-pf-row--off"'; ?>>
								<!-- Order -->
								<td>
									<div class="bn-pf-order-cell">
										<?php if ( ! $is_first_fld ) : ?>
											<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
												<input type="hidden" name="action" value="bn_reorder_field">
												<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
												<input type="hidden" name="direction" value="up">
												<?php wp_nonce_field( 'bn_reorder_field_' . $fid ); ?>
												<button type="submit" class="bn-pf-icon-btn" title="<?php esc_attr_e( 'Move up', 'buddynext' ); ?>">↑</button>
											</form>
										<?php endif; ?>
										<?php if ( ! $is_last_fld ) : ?>
											<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
												<input type="hidden" name="action" value="bn_reorder_field">
												<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
												<input type="hidden" name="direction" value="down">
												<?php wp_nonce_field( 'bn_reorder_field_' . $fid ); ?>
												<button type="submit" class="bn-pf-icon-btn" title="<?php esc_attr_e( 'Move down', 'buddynext' ); ?>">↓</button>
											</form>
										<?php endif; ?>
									</div>
								</td>

								<!-- Field name -->
								<td>
									<span class="bn-pf-field-name"><?php echo esc_html( $field['label'] ); ?></span>
									<?php if ( ! $field_on ) : ?>
										<span class="bn-badge" data-tone="neutral" title="<?php esc_attr_e( 'Members do not see this field. Stored answers are kept.', 'buddynext' ); ?>"><?php esc_html_e( 'Off', 'buddynext' ); ?></span>
									<?php endif; ?>
									<?php
									/**
									 * Fires after a field's name in the field list - for status badges.
									 *
									 * @since 1.2.1
									 *
									 * @param array<string, mixed> $field Field row.
									 * @param array<string, mixed> $group Group row.
									 */
									do_action( 'buddynext_profile_field_row_badges', $field, $group );
									?>
								</td>

								<!-- Type -->
								<td><span class="bn-badge" data-tone="neutral"><?php echo esc_html( $type_lbl ); ?></span></td>

								<!-- Required inline toggle -->
								<td>
									<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
										<input type="hidden" name="action" value="bn_update_profile_field">
										<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
										<input type="hidden" name="attr" value="is_required">
										<?php wp_nonce_field( 'bn_update_profile_field_' . $fid ); ?>
										<label class="bn-pf-req-wrap">
											<input type="checkbox"
												class="bn-pf-req-check"
												name="is_required"
												value="1"
												<?php checked( $field['is_required'] ); ?>
												data-bn-autosubmit>
											<span class="screen-reader-text"><?php esc_html_e( 'Required', 'buddynext' ); ?></span>
										</label>
									</form>
								</td>

								<!-- Visibility per-field -->
								<td>
									<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
										<input type="hidden" name="action" value="bn_update_profile_field">
										<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
										<input type="hidden" name="attr" value="visibility">
										<?php wp_nonce_field( 'bn_update_profile_field_' . $fid ); ?>
										<?php
										// One of these renders per row, so a bare "Visibility" name would
										// announce identically on every field in the table. Naming it with
										// the field it governs is what makes the control usable when the
										// row is not visible - which is the whole point of the name.
										?>
										<select class="bn-pf-vis-field" name="visibility" data-bn-autosubmit
											aria-label="<?php echo esc_attr( sprintf( /* translators: %s: profile field label. */ __( 'Visibility for %s', 'buddynext' ), (string) $field['label'] ) ); ?>">
											<?php foreach ( $vis_labels as $vis_val => $vis_lbl ) : ?>
												<option value="<?php echo esc_attr( $vis_val ); ?>" <?php selected( $field_vis, $vis_val ); ?>>
													<?php echo esc_html( $vis_lbl ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</form>
								</td>

								<!-- On / Off: Off hides the field from members, keeps stored answers. -->
								<td>
									<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form">
										<input type="hidden" name="action" value="bn_update_profile_field">
										<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
										<input type="hidden" name="attr" value="is_active">
										<?php wp_nonce_field( 'bn_update_profile_field_' . $fid ); ?>
										<label class="bn-pf-req-wrap">
											<input type="checkbox"
												class="bn-pf-req-check"
												name="is_active"
												value="1"
												<?php checked( $field_on ); ?>
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: profile field label. */ __( 'Show %s to members', 'buddynext' ), (string) $field['label'] ) ); ?>"
												data-bn-autosubmit>
											<span><?php esc_html_e( 'On', 'buddynext' ); ?></span>
										</label>
									</form>
								</td>

								<!-- Edit / Delete -->
								<td>
									<div class="bn-pf-action-cell">
										<button type="button" class="bn-pf-edit-btn"
											data-bn-pf-toggle-edit="bn-ef-row-<?php echo absint( $fid ); ?>"
											title="<?php esc_attr_e( 'Edit field', 'buddynext' ); ?>"><?php buddynext_icon( 'edit' ); ?></button>
										<?php if ( ! empty( $field['is_system'] ) ) : ?>
											<?php // System field: no delete control (the service guard also refuses direct requests). Relabel/reorder/visibility stay editable. ?>
											<span class="bn-badge" data-tone="neutral" title="<?php esc_attr_e( 'Core field - used by search and member cards. It cannot be deleted, but it can be turned Off.', 'buddynext' ); ?>"><?php esc_html_e( 'Core', 'buddynext' ); ?></span>
										<?php else : ?>
											<?php $fld_affected = (int) ( $impact_counts['fields'][ $fid ] ?? 0 ); ?>
											<?php
											$fld_confirm_body = $fld_affected > 0
												? sprintf(
													/* translators: 1: number of members with stored values, 2: name of the group or field being deleted. */
													_n(
														'This permanently deletes stored values for %1$d member. Type "%2$s" or DELETE to confirm.',
														'This permanently deletes stored values for %1$d members. Type "%2$s" or DELETE to confirm.',
														$fld_affected,
														'buddynext'
													),
													$fld_affected,
													$field['label']
												)
												: sprintf(
													/* translators: %s: name of the field being deleted. */
													__( 'Delete the field "%s"? No member has stored a value in it.', 'buddynext' ),
													$field['label']
												);
											?>
											<form method="post" action="<?php echo esc_url( $post_url ); ?>" class="bn-pf-inline-form bn-del-form"
												data-bn-confirm="1"
												data-bn-confirm-title="<?php esc_attr_e( 'Delete field', 'buddynext' ); ?>"
												data-bn-confirm-body="<?php echo esc_attr( $fld_confirm_body ); ?>"
												data-bn-confirm-label="<?php esc_attr_e( 'Delete field', 'buddynext' ); ?>"
												<?php if ( $fld_affected > 0 ) : ?>
													data-bn-confirm-token="<?php echo esc_attr( $field['label'] ); ?>"
													data-bn-confirm-token-label="<?php esc_attr_e( 'Type the field name or DELETE to confirm', 'buddynext' ); ?>"
												<?php endif; ?>
											>
												<input type="hidden" name="action" value="bn_delete_profile_field">
												<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
												<?php wp_nonce_field( 'bn_delete_profile_field_' . $fid ); ?>
												<button type="submit" class="bn-pf-del-field" title="<?php esc_attr_e( 'Remove field', 'buddynext' ); ?>"><?php buddynext_icon( 'x' ); ?></button>
											</form>
										<?php endif; ?>
									</div>
								</td>
							</tr>
							<!-- Edit panel row -->
							<?php
							$edit_panel_id     = 'bn-ef-row-' . $fid;
							$is_choice_type    = in_array( $field['type'], $choice_type_slugs, true );
							$is_date_type      = in_array( $field['type'], self::date_types(), true );
							$is_search_capable = in_array( $field['type'], $searchable_type_slugs, true );
							$field_searchable  = ! empty( $field['is_searchable'] );
							$opts_text         = $is_choice_type && ! empty( $field['options'] ) ? $this->options_to_textarea( (array) $field['options'] ) : '';
							$date_display_val  = ( $is_date_type && is_array( $field['options'] ) ) ? ( $field['options']['display'] ?? 'date' ) : 'date';
							?>
							<tr id="<?php echo esc_attr( $edit_panel_id ); ?>" style="display:none;">
								<td colspan="7" class="bn-a-flush">
									<div class="bn-pf-ef-panel">
										<p class="bn-pf-af-title"><?php esc_html_e( 'Edit field', 'buddynext' ); ?></p>
										<form method="post" action="<?php echo esc_url( $post_url ); ?>">
											<input type="hidden" name="action" value="bn_edit_profile_field">
											<input type="hidden" name="field_id" value="<?php echo absint( $fid ); ?>">
											<?php wp_nonce_field( 'bn_edit_profile_field_' . $fid ); ?>
											<div class="bn-pf-af-row">
												<div class="bn-pf-af-field">
													<label for="bn-ef-lbl-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Field name', 'buddynext' ); ?></label>
													<input type="text"
														id="bn-ef-lbl-<?php echo absint( $fid ); ?>"
														name="label"
														value="<?php echo esc_attr( $field['label'] ); ?>"
														required>
												</div>
												<div class="bn-pf-af-field bn-a-pf-col">
													<label for="bn-ef-type-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Field type', 'buddynext' ); ?></label>
													<select id="bn-ef-type-<?php echo absint( $fid ); ?>" name="type"
														data-bn-pf-opts-wrap="bn-ef-opts-<?php echo absint( $fid ); ?>"
														data-bn-pf-date-wrap="bn-ef-date-<?php echo absint( $fid ); ?>"
														data-bn-pf-search-wrap="bn-ef-search-<?php echo absint( $fid ); ?>">
														<?php
														// ROUND-TRIP an unrecognised type.
														//
														// Pro's advanced types (location, date_extended, …) enter this list through a
														// filter. Deactivate Pro — or let a licence lapse, or switch the feature off —
														// and the list no longer contains the type this field IS. `selected()` then
														// never fires, so the browser preselects option #1, which is `text`. The form
														// POSTs type=text, which is a PERFECTLY VALID type, sails through the
														// whitelist, and the UPDATE overwrites the real type and nulls its options.
														// One label edit, and the field definition is destroyed with no way back:
														// nothing anywhere records what the type used to be.
														//
														// So the select carries the stored type as its own option and hands it back
														// untouched. Same pattern Pro already uses on the member side for a withheld
														// type: round-trip the value so saving does not clear it.
														if ( ! array_key_exists( (string) $field['type'], $field_type_labels ) ) :
															?>
															<option value="<?php echo esc_attr( (string) $field['type'] ); ?>" data-is-choice="0" data-is-searchable-capable="0" selected>
																<?php
																printf(
																	/* translators: %s: the stored field-type slug, e.g. "location". */
																	esc_html__( '%s (provided by an add-on that is not active)', 'buddynext' ),
																	esc_html( (string) $field['type'] )
																);
																?>
															</option>
														<?php endif; ?>
														<?php foreach ( $field_type_labels as $ft_val => $ft_lbl ) : ?>
														<option value="<?php echo esc_attr( $ft_val ); ?>"
															data-is-choice="<?php echo in_array( (string) $ft_val, $choice_type_slugs, true ) ? '1' : '0'; ?>"
															data-is-searchable-capable="<?php echo in_array( (string) $ft_val, $searchable_type_slugs, true ) ? '1' : '0'; ?>"
															<?php selected( $field['type'], $ft_val ); ?>>
															<?php echo esc_html( $ft_lbl ); ?>
														</option>
														<?php endforeach; ?>
													</select>
												</div>
												<div class="bn-pf-af-field bn-a-pf-col-narrow">
													<label for="bn-ef-vis-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Visible to', 'buddynext' ); ?></label>
													<select id="bn-ef-vis-<?php echo absint( $fid ); ?>" name="visibility">
														<?php foreach ( $vis_labels as $vis_val => $vis_lbl ) : ?>
														<option value="<?php echo esc_attr( $vis_val ); ?>" <?php selected( $field['visibility'], $vis_val ); ?>>
															<?php echo esc_html( $vis_lbl ); ?>
														</option>
														<?php endforeach; ?>
													</select>
												</div>
												<?php
												// Move the field to another group. Repeating groups are marked,
												// because moving OUT of one into a non-repeating group is the
												// single case the save can refuse: a non-repeating group renders
												// only the first entry, so members with several would appear to
												// lose the rest. The server re-checks - this label is guidance,
												// not the gate.
												?>
												<div class="bn-pf-af-field bn-a-pf-col-narrow">
													<label for="bn-ef-grp-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Group', 'buddynext' ); ?></label>
													<select id="bn-ef-grp-<?php echo absint( $fid ); ?>" name="group_id">
														<?php foreach ( $groups as $bn_g ) : ?>
														<option value="<?php echo absint( $bn_g['id'] ); ?>" <?php selected( absint( $group['id'] ), absint( $bn_g['id'] ) ); ?>>
															<?php
															echo esc_html(
																'repeater' === ( $bn_g['type'] ?? 'flat' )
																	? sprintf(
																		/* translators: %s: profile field group name. */
																		__( '%s (repeating)', 'buddynext' ),
																		(string) $bn_g['label']
																	)
																	: (string) $bn_g['label']
															);
															?>
														</option>
														<?php endforeach; ?>
													</select>
												</div>
											</div>
											<?php // G1: owner-authored hints. Empty = nothing renders on the member forms. ?>
											<div class="bn-pf-af-row">
												<div class="bn-pf-af-field">
													<label for="bn-ef-desc-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Help text', 'buddynext' ); ?></label>
													<input type="text"
														id="bn-ef-desc-<?php echo absint( $fid ); ?>"
														name="description"
														value="<?php echo esc_attr( (string) ( $field['description'] ?? '' ) ); ?>"
														maxlength="255">
												</div>
												<div class="bn-pf-af-field">
													<label for="bn-ef-ph-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Placeholder', 'buddynext' ); ?></label>
													<input type="text"
														id="bn-ef-ph-<?php echo absint( $fid ); ?>"
														name="placeholder"
														value="<?php echo esc_attr( (string) ( $field['placeholder'] ?? '' ) ); ?>"
														maxlength="255">
												</div>
											</div>
											<p class="bn-pf-opts-hint"><?php esc_html_e( 'Help text appears under the field name on the profile edit and signup forms. Placeholder shows inside the empty input. Leave both blank to show nothing extra.', 'buddynext' ); ?></p>
											<?php $this->render_width_control( 'bn-ef-width-' . absint( $fid ), (string) ( $field['width'] ?? 'auto' ) ); ?>
											<div id="bn-ef-opts-<?php echo absint( $fid ); ?>" class="bn-pf-opts-wrap" style="<?php echo $is_choice_type ? '' : 'display:none;'; ?>">
												<label for="bn-ef-opts-ta-<?php echo absint( $fid ); ?>">
													<?php esc_html_e( 'Options (one per line)', 'buddynext' ); ?>
												</label>
												<textarea id="bn-ef-opts-ta-<?php echo absint( $fid ); ?>"
													name="options"
													class="bn-pf-opts-textarea"
													rows="6"
													placeholder="<?php esc_attr_e( 'Option 1', 'buddynext' ); ?>"><?php echo esc_textarea( $opts_text ); ?></textarea>
												<p class="bn-pf-opts-hint"><?php esc_html_e( 'Each line becomes one selectable option. Example: United States, Canada, United Kingdom, each on its own line.', 'buddynext' ); ?></p>
											</div>
											<?php
											/**
											 * Fires inside the per-field edit panel after the
											 * core options textarea, before the date-display
											 * config. Pro plugins emit type-specific option
											 * inputs here (e.g. file MIME, number unit,
											 * conditional trigger field).
											 *
											 * Output is rendered verbatim inside the edit
											 * form — handlers must escape on output.
											 *
											 * @since 1.1.0
											 *
											 * @param string               $type  Field type slug.
											 * @param array<string, mixed> $field Existing field row.
											 */
											// Contained in a table: the buddynext_profile_field_type_options
											// contract emits <tr><td> rows (Pro's AdvancedFieldsAdmin), which
											// are invalid in this div-based panel and would foster-parent out,
											// breaking the panel. The wrapper keeps the rows valid + contained.
											?>
											<table class="bn-pf-hook-rows"><tbody>
												<?php do_action( 'buddynext_profile_field_type_options', (string) $field['type'], $field ); ?>
											</tbody></table>
											<?php
											/**
											 * Fires in a field's edit panel for EVERY field type.
											 *
											 * Unlike buddynext_profile_field_type_options (per type, table
											 * rows), this is for settings that apply to any field. Output is
											 * rendered verbatim inside the form; post values under
											 * bn_field_options[*] and sanitise them on
											 * buddynext_profile_field_options_sanitize.
											 *
											 * @since 1.2.1
											 *
											 * @param array<string, mixed> $field Field row being edited.
											 * @param array<string, mixed> $group Group the field belongs to.
											 */
											do_action( 'buddynext_profile_field_settings', $field, $group );
											?>
											<!-- Date display config (shown for date / daterange types) -->
											<div id="bn-ef-date-<?php echo absint( $fid ); ?>" class="bn-pf-opts-wrap" style="<?php echo $is_date_type ? '' : 'display:none;'; ?>">
												<label for="bn-ef-date-d-<?php echo absint( $fid ); ?>">
													<?php esc_html_e( 'Display as', 'buddynext' ); ?>
												</label>
												<select id="bn-ef-date-d-<?php echo absint( $fid ); ?>" name="date_display">
													<?php self::render_date_display_options( (string) $date_display_val ); ?>
												</select>
												<p class="bn-pf-opts-hint"><?php esc_html_e( 'How this date appears on profiles. Always stored as YYYY-MM-DD internally.', 'buddynext' ); ?></p>
											</div>
											<div class="bn-pf-af-req-row">
												<input type="checkbox" id="bn-ef-req-<?php echo absint( $fid ); ?>" name="is_required" value="1" <?php checked( $field['is_required'] ); ?>>
												<label for="bn-ef-req-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Make this field required', 'buddynext' ); ?></label>
											</div>
											<div id="bn-ef-search-<?php echo absint( $fid ); ?>" class="bn-pf-af-req-row" style="<?php echo $is_search_capable ? '' : 'display:none;'; ?>">
												<input type="checkbox" id="bn-ef-search-c-<?php echo absint( $fid ); ?>" name="is_searchable" value="1" <?php checked( $field_searchable ); ?>>
												<label for="bn-ef-search-c-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Include in search', 'buddynext' ); ?></label>
											</div>
											<p class="bn-pf-opts-hint" data-bn-search-hint style="<?php echo $is_search_capable ? '' : 'display:none;'; ?>"><?php esc_html_e( 'Members can be found by typing this field\'s value into search. It does not add a filter to the member directory.', 'buddynext' ); ?></p>
											<?php // Registration form opt-in. Single-entry groups only — a signup form cannot collect repeating entries. ?>
											<?php if ( 'repeater' !== $group['type'] ) : ?>
												<div class="bn-pf-af-req-row">
													<input type="checkbox" id="bn-ef-reg-<?php echo absint( $fid ); ?>" name="show_on_register" value="1" <?php checked( ! empty( $field['show_on_register'] ) ); ?>>
													<label for="bn-ef-reg-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Ask for this on the registration form', 'buddynext' ); ?></label>
												</div>
												<?php // Profile-header opt-in. Single-entry only — the hero shows single values, not a repeating list. ?>
												<div class="bn-pf-af-req-row">
													<input type="checkbox" id="bn-ef-hdr-<?php echo absint( $fid ); ?>" name="show_in_header" value="1" <?php checked( ! empty( $field['show_in_header'] ) ); ?>>
													<label for="bn-ef-hdr-<?php echo absint( $fid ); ?>"><?php esc_html_e( 'Show in the profile header', 'buddynext' ); ?></label>
												</div>
											<?php endif; ?>
											<div class="bn-pf-af-actions">
												<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
												<button type="button" class="bn-btn" data-variant="secondary" data-bn-pf-toggle-edit="<?php echo esc_attr( $edit_panel_id ); ?>"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
											</div>
										</form>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php else : ?>
					<div class="bn-empty">
					<p class="bn-empty__title"><?php esc_html_e( 'No fields yet', 'buddynext' ); ?></p>
					<p class="bn-empty__sub"><?php esc_html_e( 'Click "Add Field" to create the first field in this group.', 'buddynext' ); ?></p>
				</div>
				<?php endif; ?>

				<!-- Add field panel (hidden until toggled) -->
				<div id="<?php echo esc_attr( $panel_id ); ?>" class="bn-pf-af-panel">
					<p class="bn-pf-af-title"><?php esc_html_e( 'Add a new field', 'buddynext' ); ?></p>
					<form method="post" action="<?php echo esc_url( $post_url ); ?>">
						<input type="hidden" name="action" value="bn_create_profile_field">
						<input type="hidden" name="group_id" value="<?php echo absint( $gid ); ?>">
						<?php wp_nonce_field( 'bn_create_profile_field' ); ?>
						<div class="bn-pf-af-row">
							<div class="bn-pf-af-field">
								<label for="bn-af-lbl-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Field name', 'buddynext' ); ?></label>
								<input type="text"
									id="bn-af-lbl-<?php echo absint( $gid ); ?>"
									name="label"
									placeholder="<?php esc_attr_e( 'For example: Job Title', 'buddynext' ); ?>"
									required>
							</div>
							<div class="bn-pf-af-field bn-a-pf-col">
								<label for="bn-af-type-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Field type', 'buddynext' ); ?></label>
								<select id="bn-af-type-<?php echo absint( $gid ); ?>" name="type"
									data-bn-pf-opts-wrap="bn-af-opts-<?php echo absint( $gid ); ?>"
									data-bn-pf-date-wrap="bn-af-date-<?php echo absint( $gid ); ?>"
									data-bn-pf-search-wrap="bn-af-search-<?php echo absint( $gid ); ?>">
									<?php foreach ( $field_type_labels as $ft_val => $ft_lbl ) : ?>
										<option value="<?php echo esc_attr( $ft_val ); ?>"
											data-is-choice="<?php echo in_array( (string) $ft_val, $choice_type_slugs, true ) ? '1' : '0'; ?>"
											data-is-searchable-capable="<?php echo in_array( (string) $ft_val, $searchable_type_slugs, true ) ? '1' : '0'; ?>"><?php echo esc_html( $ft_lbl ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="bn-pf-af-field bn-a-pf-col-narrow">
								<label for="bn-af-vis-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Visible to', 'buddynext' ); ?></label>
								<?php
								/*
								 * Members-only preselected, matching ProfileService::create_field()'s
								 * own default so the screen and the API agree. This is the audience a
								 * value STARTS at; the member can still publish it from their own edit
								 * screen, because the group is the ceiling and the field is the default.
								 */
								?>
								<select id="bn-af-vis-<?php echo absint( $gid ); ?>" name="visibility">
									<?php foreach ( $vis_labels as $vis_val => $vis_lbl ) : ?>
										<option value="<?php echo esc_attr( $vis_val ); ?>" <?php selected( 'members', $vis_val ); ?>><?php echo esc_html( $vis_lbl ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="bn-pf-af-hint"><?php esc_html_e( 'Where this field starts for every member. They can change their own to anything this group allows.', 'buddynext' ); ?></p>
							</div>
						</div>
						<p class="bn-pf-opts-hint"><?php esc_html_e( 'Dropdown, Radio and Multi-select let members choose from options you define below. Space Categories uses your site categories as the choices; Yes / No is a single checkbox; everything else is free text.', 'buddynext' ); ?></p>
						<?php // G1: owner-authored hints. Empty = nothing renders on the member forms. ?>
						<div class="bn-pf-af-row">
							<div class="bn-pf-af-field">
								<label for="bn-af-desc-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Help text', 'buddynext' ); ?></label>
								<input type="text"
									id="bn-af-desc-<?php echo absint( $gid ); ?>"
									name="description"
									placeholder="<?php esc_attr_e( 'For example: Shown under the field name to explain what to enter', 'buddynext' ); ?>"
									maxlength="255">
							</div>
							<div class="bn-pf-af-field">
								<label for="bn-af-ph-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Placeholder', 'buddynext' ); ?></label>
								<input type="text"
									id="bn-af-ph-<?php echo absint( $gid ); ?>"
									name="placeholder"
									placeholder="<?php esc_attr_e( 'For example: Example value shown inside the empty input', 'buddynext' ); ?>"
									maxlength="255">
							</div>
						</div>
						<p class="bn-pf-opts-hint"><?php esc_html_e( 'Help text appears under the field name on the profile edit and signup forms. Placeholder shows inside the empty input. Leave both blank to show nothing extra.', 'buddynext' ); ?></p>
						<?php $this->render_width_control( 'bn-af-width-' . absint( $gid ), 'auto' ); ?>
						<div id="bn-af-opts-<?php echo absint( $gid ); ?>" class="bn-pf-opts-wrap" style="display:none;">
							<label for="bn-af-opts-ta-<?php echo absint( $gid ); ?>">
								<?php esc_html_e( 'Options (one per line)', 'buddynext' ); ?>
							</label>
							<textarea id="bn-af-opts-ta-<?php echo absint( $gid ); ?>"
								name="options"
								class="bn-pf-opts-textarea"
								rows="5"
								placeholder="<?php esc_attr_e( 'Option 1', 'buddynext' ); ?>"></textarea>
							<p class="bn-pf-opts-hint"><?php esc_html_e( 'Each line becomes one selectable option. Example: United States, Canada, United Kingdom, each on its own line.', 'buddynext' ); ?></p>
						</div>
						<?php
						/**
						 * Fires inside the add-field panel after the core options
						 * textarea, before the date-display config. Pro plugins
						 * emit type-specific option inputs here for new fields.
						 *
						 * Output is rendered verbatim — handlers must escape on output.
						 *
						 * @since 1.1.0
						 *
						 * @param string               $type  Field type slug ('' for new fields, no preselected type).
						 * @param array<string, mixed> $field Empty array for new fields.
						 */
						// Contained in a table (see the matching note in the edit panel):
						// the hook contract emits <tr><td> rows, invalid in this div panel.
						?>
						<table class="bn-pf-hook-rows"><tbody>
							<?php do_action( 'buddynext_profile_field_type_options', '', array() ); ?>
						</tbody>
						<?php
						// A new field has no type until the owner picks one, so the call
						// above (type '') could never draw a type's own settings: a Number
						// (advanced) field got its unit, minimum and maximum only after it
						// was saved once and opened again. Draw each type's rows now, hidden,
						// and let the Field type select show the one that matches
						// (profile-fields.js). Rows of the other types are disabled there, so
						// they are not posted.
						foreach ( self::field_types() as $bn_pf_type ) :
							ob_start();
							do_action( 'buddynext_profile_field_type_options', (string) $bn_pf_type, array() );
							$bn_pf_type_rows = (string) ob_get_clean();
							if ( '' === trim( $bn_pf_type_rows ) ) {
								continue;
							}
							?>
							<tbody data-bn-pf-type-options="<?php echo esc_attr( (string) $bn_pf_type ); ?>" hidden>
								<?php echo $bn_pf_type_rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hook output; handlers escape (see the hook's contract above). ?>
							</tbody>
						<?php endforeach; ?>
						</table>
						<?php
						/** This action is documented in the edit panel above. An empty $field means a new field. */
						do_action( 'buddynext_profile_field_settings', array(), $group );
						?>
						<!-- Date display config -->
						<div id="bn-af-date-<?php echo absint( $gid ); ?>" class="bn-pf-opts-wrap" style="display:none;">
							<label for="bn-af-date-d-<?php echo absint( $gid ); ?>">
								<?php esc_html_e( 'Display as', 'buddynext' ); ?>
							</label>
							<select id="bn-af-date-d-<?php echo absint( $gid ); ?>" name="date_display">
								<?php self::render_date_display_options(); ?>
							</select>
							<p class="bn-pf-opts-hint"><?php esc_html_e( 'How this date appears on profiles. Always stored as YYYY-MM-DD internally.', 'buddynext' ); ?></p>
						</div>
						<div class="bn-pf-af-req-row">
							<input type="checkbox" id="bn-af-req-<?php echo absint( $gid ); ?>" name="is_required" value="1">
							<label for="bn-af-req-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Make this field required', 'buddynext' ); ?></label>
						</div>
						<?php
						// The first option in the type dropdown is searchable-capable, so the
						// control starts visible; members.js hides it for non-capable types.
						$first_type_searchable = ! empty( $field_type_labels ) && in_array( (string) array_key_first( $field_type_labels ), $searchable_type_slugs, true );
						?>
						<div id="bn-af-search-<?php echo absint( $gid ); ?>" class="bn-pf-af-req-row" style="<?php echo $first_type_searchable ? '' : 'display:none;'; ?>">
							<input type="checkbox" id="bn-af-search-c-<?php echo absint( $gid ); ?>" name="is_searchable" value="1">
							<label for="bn-af-search-c-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Include in search', 'buddynext' ); ?></label>
						</div>
						<p class="bn-pf-opts-hint" data-bn-search-hint><?php esc_html_e( 'Members can be found by typing this field\'s value into search. It does not add a filter to the member directory.', 'buddynext' ); ?></p>
						<?php // Registration form opt-in. Single-entry groups only — a signup form cannot collect repeating entries, and ProfileService::get_registration_fields() skips repeater groups, so offering the toggle here made it settable-but-inert. Mirrors the edit panel. ?>
						<?php if ( 'repeater' !== $group['type'] ) : ?>
							<div class="bn-pf-af-req-row">
								<input type="checkbox" id="bn-af-reg-<?php echo absint( $gid ); ?>" name="show_on_register" value="1">
								<label for="bn-af-reg-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Ask for this on the registration form', 'buddynext' ); ?></label>
							</div>
							<div class="bn-pf-af-req-row">
								<input type="checkbox" id="bn-af-hdr-<?php echo absint( $gid ); ?>" name="show_in_header" value="1">
								<label for="bn-af-hdr-<?php echo absint( $gid ); ?>"><?php esc_html_e( 'Show in the profile header', 'buddynext' ); ?></label>
							</div>
						<?php endif; ?>
						<div class="bn-pf-af-actions">
							<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
							<?php // A link, like Add field: with no script it clears the #target that opened the panel. ?>
							<a href="#" class="bn-btn" data-variant="secondary" data-bn-pf-toggle="<?php echo esc_attr( $panel_id ); ?>"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></a>
						</div>
					</form>
				</div><!-- .bn-pf-af-panel -->

			</div><!-- .bn-ss-body / .bn-pf-card-body -->
			</div><!-- .bn-settings-section / .bn-pf-card -->
		<?php endforeach; ?>

		<!-- Add Group -->
		<?php
		/*
		 * A native <details> disclosure, not a link.
		 *
		 * This control sits at the very bottom of a page that runs to several
		 * thousand pixels. As an <a href="...&add_group=1"> every click was a
		 * full page load, so the browser correctly started the new document at
		 * the top and the admin had to scroll all the way back down to reach the
		 * form they had just asked for. Nothing was "scrolling to top" — a new
		 * page simply begins there (Basecamp 10180516189).
		 *
		 * <details> reveals the form exactly where the control is, with no
		 * request, no scroll loss, and native keyboard and screen-reader
		 * behaviour for free. The add_group=1 query arg still opens it, so
		 * existing links, bookmarks and the post-submit redirect keep working.
		 */
		?>
		<div>
			<details class="bn-pf-add-group"<?php echo $show_add_group ? ' open' : ''; ?>>
				<summary class="bn-pf-add-group-btn">
					+ <?php esc_html_e( 'Add group', 'buddynext' ); ?>
				</summary>
				<div class="bn-pf-ag-card">
					<h3><?php esc_html_e( 'Add a new profile group', 'buddynext' ); ?></h3>
					<form method="post" action="<?php echo esc_url( $post_url ); ?>">
						<input type="hidden" name="action" value="bn_create_profile_group">
						<?php wp_nonce_field( 'bn_create_profile_group' ); ?>
						<div class="bn-pf-ag-row">
							<div class="bn-pf-ag-field">
								<label for="bn-ag-label"><?php esc_html_e( 'Group name', 'buddynext' ); ?></label>
								<input type="text" id="bn-ag-label" name="label"
									placeholder="<?php esc_attr_e( 'For example: Work Experience', 'buddynext' ); ?>" required>
							</div>
							<div class="bn-pf-ag-field bn-a-pf-col-wide">
								<label for="bn-ag-type"><?php esc_html_e( 'Group type', 'buddynext' ); ?></label>
								<select id="bn-ag-type" name="type">
									<option value="flat"><?php esc_html_e( 'Single entry', 'buddynext' ); ?></option>
									<option value="repeater"><?php esc_html_e( 'Multiple entries (for example past jobs)', 'buddynext' ); ?></option>
								</select>
							</div>
							<div class="bn-pf-ag-field bn-a-pf-col">
								<label for="bn-ag-vis"><?php esc_html_e( 'Default visibility', 'buddynext' ); ?></label>
								<select id="bn-ag-vis" name="visibility">
									<?php foreach ( $vis_labels as $vis_val => $vis_lbl ) : ?>
										<option value="<?php echo esc_attr( $vis_val ); ?>"><?php echo esc_html( $vis_lbl ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<p class="bn-pf-ag-note">
							<?php esc_html_e( 'Single entry: one value per field (for example bio, headline). Multiple entries: members can add several items (for example multiple jobs).', 'buddynext' ); ?>
						</p>
						<div class="bn-pf-ag-actions">
							<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Create group', 'buddynext' ); ?></button>
							<a href="<?php echo esc_url( $base_url ); ?>" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></a>
						</div>
					</form>
				</div>
			</details>
		</div>

		</div><!-- .bn-pf-wrap -->
		<?php
		/*
		 * The shared destructive-confirm dialog, the same one the Members roster
		 * uses. members.js is enqueued for the whole buddynext-members page, so
		 * the wiring is already here; only the scaffold had to follow.
		 */
		\BuddyNext\Admin\Members::render_confirm_modal();
	}
}
