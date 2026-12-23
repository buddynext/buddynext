<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The owner settings kept outside plain options, described for SettingsService.
 *
 * Features, roles, integrations, appearance, pages, plugin isolation, social login,
 * reactions and email templates each have their own screen and their own store. Every
 * section here saves through the function its screen saves through.
 *
 * @package BuddyNext\Admin\Settings
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Settings;

use BuddyNext\Admin\EmailEditor;
use BuddyNext\Admin\IntegrationControlsAdmin;
use BuddyNext\Admin\IsolationAdmin;
use BuddyNext\Admin\NavManager;
use BuddyNext\Admin\RolesTab;
use BuddyNext\Admin\Settings;
use BuddyNext\Auth\SocialLogin;
use BuddyNext\Contracts\ProvidesSettings;
use BuddyNext\Core\FeatureRegistry;
use BuddyNext\Core\PluginIsolation;
use BuddyNext\Messages\MessagesData;
use BuddyNext\Notifications\EmailDefaults;
use BuddyNext\Notifications\EmailSender;
use BuddyNext\Reactions\ReactionService;
use BuddyNext\Theme\Appearance;
use WP_Error;

/**
 * Settings sections with their own save.
 */
final class OwnStoreSettings implements ProvidesSettings {

	/**
	 * The admin tabs these sections belong to: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function tab_labels(): array {
		return array(
			'appearance'           => __( 'Appearance', 'buddynext' ),
			'roles'                => __( 'Roles & Capabilities', 'buddynext' ),
			'integration-controls' => __( 'Integrations', 'buddynext' ),
			'pages'                => __( 'Pages & URLs', 'buddynext' ),
			'plugin-isolation'     => __( 'Plugin isolation', 'buddynext' ),
			'templates'            => __( 'Email Templates', 'buddynext' ),
			'tools'                => __( 'Tools', 'buddynext' ),
		);
	}

	/**
	 * AdminHub section of the tabs.
	 *
	 * @return string
	 */
	public function settings_page_section(): string {
		return 'settings';
	}

	/**
	 * Every section.
	 *
	 * @return Section[]
	 */
	public function settings_fields(): array {
		return array(
			$this->features(),
			$this->appearance(),
			$this->roles(),
			$this->reactions(),
			$this->social_login(),
			$this->integrations(),
			$this->pages(),
			$this->isolation(),
			$this->email_templates(),
			$this->uninstall(),
		);
	}

	/**
	 * The feature switches.
	 *
	 * @return Section
	 */
	private function features(): Section {
		$registry = buddynext_service( 'features' );
		// Messages is WPMediaVerse's own switch.
		$media_switch = array( '\\WPMediaVerse\\Core\\Plugin', 'set_messaging_enabled' );

		$labels = array();
		$fields = array();
		foreach ( $registry->by_group() as $group ) {
			foreach ( (array) $group as $feature ) {
				$labels[ (string) $feature['slug'] ] = (string) ( $feature['label'] ?? $feature['slug'] );
				if ( FeatureRegistry::TIER_MANDATORY === $feature['tier'] ) {
					continue; // Part of the community itself; there is no switch.
				}
				$slug     = (string) $feature['slug'];
				$messages = 'messages' === $slug;
				$locked   = isset( $feature['state_from'] ) && ( ! $messages || ! is_callable( $media_switch ) );
				$fields[] = new Field(
					array(
						'key'               => 'buddynext_feature_' . $slug,
						'type'              => 'toggle',
						'label'             => $labels[ $slug ],
						'hint'              => $locked ? __( 'Another plugin owns this switch; it must be active and is changed there.', 'buddynext' ) : (string) ( $feature['description'] ?? '' ),
						'default'           => FeatureRegistry::TIER_DEFAULT_ON === $feature['tier'],
						'value_callback'    => static fn(): bool => $messages && ! $locked ? ! MessagesData::switched_off() : $registry->is_enabled( $slug ), // The saved switch: the engine itself starts and stops with the next page.
						'disabled_callback' => static fn(): bool => $locked,
					)
				);
			}
		}

		return new Section(
			'features',
			__( 'Features', 'buddynext' ),
			$fields,
			static function ( array $changes ) use ( $registry, $media_switch ): bool {
				$state = (array) get_option( 'buddynext_features', array() );
				foreach ( $changes as $key => $on ) {
					$slug = substr( $key, strlen( 'buddynext_feature_' ) );
					if ( 'messages' === $slug ) {
						if ( is_callable( $media_switch ) ) {
							call_user_func( $media_switch, (bool) $on );
						}
						continue;
					}
					$state[ $slug ] = (bool) $on;
				}
				$registry->persist( $state );
				return true;
			},
			static function ( array $changes ) use ( $registry, $labels ): ?WP_Error {
				$catalog = $registry->catalog();
				foreach ( array_filter( $changes ) as $key => $on ) {
					$slug = substr( $key, strlen( 'buddynext_feature_' ) );
					foreach ( (array) ( $catalog[ $slug ]['depends_on'] ?? array() ) as $needs ) {
						if ( ! ( $changes[ 'buddynext_feature_' . $needs ] ?? $registry->is_enabled( $needs ) ) ) {
							return new WP_Error(
								'buddynext_bad_setting',
								/* translators: 1: feature, 2: the feature it needs. */
								sprintf( __( '%1$s needs %2$s. Turn that on too.', 'buddynext' ), $labels[ $slug ] ?? $slug, $labels[ $needs ] ?? $needs )
							);
						}
					}
				}
				return null;
			}
		);
	}

	/**
	 * Settings > Appearance.
	 *
	 * @return Section
	 */
	private function appearance(): Section {
		return new Section(
			'appearance',
			__( 'Appearance', 'buddynext' ),
			array(
				new Field(
					array(
						'key'   => 'buddynext_logo_url',
						'type'  => 'media',
						'label' => __( 'Logo image', 'buddynext' ),
						'hint'  => __( 'Shown at the top of the navigation rail. A wide PNG/SVG around 160×40 works best. Leave empty to show the community name instead.', 'buddynext' ),
					)
				),
				new Field(
					array(
						'key'            => 'buddynext_brand_color',
						'type'           => 'color',
						'label'          => __( 'Brand color', 'buddynext' ),
						'hint'           => __( 'Your community accent: used for buttons, links, active tabs, and badges across every member-facing screen.', 'buddynext' ),
						'value_callback' => array( Appearance::class, 'display_brand' ),
					)
				),
				new Field(
					array(
						'key'     => 'buddynext_default_theme',
						'type'    => 'select',
						'label'   => __( 'Default theme', 'buddynext' ),
						'hint'    => __( 'Light or dark for visitors who have not picked a theme themselves.', 'buddynext' ),
						'default' => 'auto',
						'choices' => array(
							'auto'   => __( 'Match the theme (recommended)', 'buddynext' ),
							'system' => __( 'Follow the visitor’s device', 'buddynext' ),
							'light'  => __( 'Light', 'buddynext' ),
							'dark'   => __( 'Dark', 'buddynext' ),
						),
					)
				),
				new Field(
					array(
						'key'     => 'buddynext_container_width',
						'type'    => 'select',
						'label'   => __( 'Container width', 'buddynext' ),
						'hint'    => __( 'How wide the community pages are on desktop.', 'buddynext' ),
						'default' => 'full',
						'choices' => array(
							'full'   => __( 'Full width', 'buddynext' ),
							'theme'  => __( 'Theme default', 'buddynext' ),
							'custom' => __( 'Custom', 'buddynext' ),
						),
					)
				),
				new Field(
					array(
						'key'     => 'buddynext_container_width_custom',
						'type'    => 'number',
						'label'   => __( 'Custom width in pixels', 'buddynext' ),
						'hint'    => __( 'Used when the container width is Custom.', 'buddynext' ),
						'default' => 1280,
						'min'     => Appearance::CONTAINER_MIN,
						'max'     => Appearance::CONTAINER_MAX,
					)
				),
				new Field(
					array(
						'key'      => 'buddynext_custom_css',
						'type'     => 'textarea',
						'label'    => __( 'Custom CSS', 'buddynext' ),
						'hint'     => __( 'Injected on community pages after the theme styles.', 'buddynext' ),
						'sanitize' => 'strval', // Stored verbatim, as the screen does; neutralised on output.
					)
				),
			),
			static function ( array $changes ): bool {
				$ok = true;
				foreach ( $changes as $option => $value ) {
					if ( 'buddynext_logo_url' === $option && '' === $value ) {
						delete_option( $option );
					} elseif ( 'buddynext_custom_css' === $option ) {
						update_option( $option, $value, false ); // Read only on wp_head: not autoloaded.
					} else {
						$ok = SettingsService::write( $option, $value ) && $ok;
					}
				}
				return $ok;
			}
		);
	}

	/**
	 * The lowest role each member permission needs.
	 *
	 * @return Section
	 */
	private function roles(): Section {
		// 'off' for the screen's empty value, which would read as a missing one here.
		$choices = RolesTab::role_choices();
		$choices = array_diff_key( $choices, array( '' => 1 ) ) + array( 'off' => (string) $choices[''] );
		$roles   = RolesTab::current_roles();
		$fields  = array();
		foreach ( $roles as $cap => $role ) {
			$fields[] = new Field(
				array(
					'key'            => 'permission.' . $cap,
					'type'           => 'select',
					/* translators: %s: what the permission allows, e.g. "Join spaces". */
					'label'          => sprintf( __( 'Who can: %s', 'buddynext' ), $role['label'] ),
					'choices'        => $choices,
					'default'        => '' === $role['default'] ? 'off' : $role['default'],
					'value_callback' => static fn(): string => '' === $role['now'] ? 'off' : $role['now'],
				)
			);
		}
		return new Section(
			'roles',
			__( 'Roles & Capabilities', 'buddynext' ),
			$fields,
			static function ( array $changes ) use ( $roles ): bool {
				$matrix = array_column( array_map( static fn( string $cap, array $role ): array => array( $cap, $role['now'] ), array_keys( $roles ), $roles ), 1, 0 );
				foreach ( $changes as $key => $role ) {
					$matrix[ substr( $key, strlen( 'permission.' ) ) ] = 'off' === $role ? '' : $role;
				}
				return RolesTab::store( $matrix );
			}
		);
	}

	/**
	 * The reactions members can pick.
	 *
	 * @return Section
	 */
	private function reactions(): Section {
		$all = ReactionService::available_reaction_types();
		return new Section(
			'social',
			__( 'Activity Feed', 'buddynext' ),
			array(
				new Field(
					array(
						'key'            => 'buddynext_enabled_reactions',
						'type'           => 'list',
						'label'          => __( 'Reactions members can use', 'buddynext' ),
						'choices'        => array_combine( $all, $all ),
						'default'        => $all,
						'min'            => 1,
						// A custom reaction that is gone may still be in the stored list.
						'value_callback' => static fn(): array => array_values( array_intersect( $all, (array) get_option( 'buddynext_enabled_reactions', $all ) ) ),
						'sanitize'       => array( new Settings(), 'sanitize_enabled_reactions' ),
					)
				),
			)
		);
	}

	/**
	 * Social sign-in: a switch and the credentials of each provider.
	 *
	 * @return Section
	 */
	private function social_login(): Section {
		$stored = (array) get_option( 'buddynext_social_login', array() );
		$prefix = 'buddynext_social_login.';
		$fields = array();
		foreach ( SocialLogin::get_providers() as $id => $def ) {
			$name        = (string) ( $def['label'] ?? ucfirst( (string) $id ) );
			$credentials = isset( $def['credentials'] ) && is_array( $def['credentials'] ) ? $def['credentials'] : array(
				'client_id'     => array( 'label' => __( 'Client ID', 'buddynext' ) ),
				'client_secret' => array(
					'label'  => __( 'Client secret', 'buddynext' ),
					'secret' => true,
				),
			);
			$fields[]    = new Field(
				array(
					'key'            => $prefix . $id . '.enabled',
					'type'           => 'toggle',
					/* translators: %s: provider, e.g. Google. */
					'label'          => sprintf( __( 'Sign in with %s', 'buddynext' ), $name ),
					'hint'           => __( 'Shown to visitors once its credentials are filled in.', 'buddynext' ),
					'default'        => false,
					'value_callback' => static fn(): bool => ! empty( $stored[ $id ]['enabled'] ),
				)
			);
			foreach ( $credentials as $key => $credential ) {
				$fields[] = new Field(
					array(
						'key'            => $prefix . $id . '.' . $key,
						'type'           => SocialLogin::is_secret_credential( $credential ) ? 'secret' : 'text',
						'label'          => $name . ': ' . (string) ( $credential['label'] ?? $key ),
						'sanitize'       => 'textarea' === ( $credential['type'] ?? '' ) ? 'sanitize_textarea_field' : 'sanitize_text_field',
						'value_callback' => static fn(): string => (string) ( $stored[ $id ][ $key ] ?? '' ),
					)
				);
			}
		}

		$merge = static function ( array $changes ) use ( $prefix ): array {
			$all = (array) get_option( 'buddynext_social_login', array() );
			foreach ( $changes as $path => $value ) {
				list( $id, $key )   = explode( '.', substr( $path, strlen( $prefix ) ), 2 );
				$all[ $id ][ $key ] = $value;
			}
			return $all;
		};
		return new Section(
			'registration',
			__( 'Social login', 'buddynext' ),
			$fields,
			static function ( array $changes ) use ( $merge, $prefix ): bool {
				$clean = ( new Settings() )->sanitize_social_login_option( $merge( $changes ) );
				foreach ( array_keys( $changes, '', true ) as $path ) {
					// On the form a blank key means "keep it"; here it was asked for by name, so it goes.
					list( $id, $key )     = explode( '.', substr( $path, strlen( $prefix ) ), 2 );
					$clean[ $id ][ $key ] = '';
				}
				return SettingsService::write( 'buddynext_social_login', $clean );
			},
			static function ( array $changes ) use ( $merge ): ?WP_Error {
				( new Settings() )->sanitize_social_login_option( $merge( $changes ) ); // Its settings error, if any, is the refusal.
				return null;
			}
		);
	}

	/**
	 * Where each connected product shows.
	 *
	 * @return Section
	 */
	private function integrations(): Section {
		$fields = array();
		$saves  = array();
		foreach ( buddynext_integrations() as $key => $entry ) {
			$name     = (string) ( $entry['label'] ?? $key );
			$surfaces = array(
				/* translators: %s: product, e.g. Jetonomy. */
				'nav'    => array( __( '%s: navigation', 'buddynext' ), __( 'Its links and profile or Space tabs.', 'buddynext' ) ),
				/* translators: %s: product, e.g. Jetonomy. */
				'feed'   => array( __( '%s: activity feed', 'buddynext' ), __( 'New items post to the activity feed.', 'buddynext' ) ),
				/* translators: %s: product, e.g. Jetonomy. */
				'search' => array( __( '%s: search', 'buddynext' ), __( 'Its content appears in community search.', 'buddynext' ) ),
			);
			foreach ( $surfaces as $surface => $copy ) {
				if ( empty( $entry[ 'has_' . $surface ] ) ) {
					continue;
				}
				$id           = "buddynext_integration_{$key}_{$surface}";
				$saves[ $id ] = 'search' === $surface
					? static fn( bool $on ): bool => IntegrationControlsAdmin::set_search( $key, $on )
					: static fn( bool $on ): bool => IntegrationControlsAdmin::write_flag( $id, $on );
				$fields[]     = self::integration_field( $id, sprintf( $copy[0], $name ), $copy[1] );
			}
			foreach ( (array) ( $entry['subtabs'] ?? array() ) as $sub => $label ) {
				$id           = "buddynext_integration_{$key}_subtab_{$sub}";
				$saves[ $id ] = static fn( bool $on ): bool => IntegrationControlsAdmin::set_subtab( $key, (string) $sub, $on );
				$why          = (string) ( $entry['subtabs_unavailable'][ $sub ]['note'] ?? '' );
				$fields[]     = self::integration_field( $id, $name . ': ' . $label, '' !== $why ? $why : __( 'Shows while the product’s navigation is on.', 'buddynext' ), isset( $entry['subtabs_unavailable'][ $sub ] ) );
			}
		}
		return new Section(
			'integration-controls',
			__( 'Integrations', 'buddynext' ),
			$fields,
			static function ( array $changes ) use ( $saves ): bool {
				$ok = true;
				foreach ( $changes as $id => $on ) {
					$ok = $saves[ $id ]( (bool) $on ) && $ok;
				}
				return $ok;
			}
		);
	}

	/**
	 * One integration switch (on until the owner turns it off).
	 *
	 * @param string $id     Option name.
	 * @param string $label  Label.
	 * @param string $hint   What it does, or why it is locked.
	 * @param bool   $locked Whether the product cannot serve it now.
	 * @return Field
	 */
	private static function integration_field( string $id, string $label, string $hint, bool $locked = false ): Field {
		return new Field(
			array(
				'key'               => $id,
				'type'              => 'toggle',
				'label'             => $label,
				'hint'              => $hint,
				'default'           => true,
				'value_callback'    => static fn(): bool => '0' !== (string) get_option( $id, '1' ),
				'disabled_callback' => static fn(): bool => $locked,
			)
		);
	}

	/**
	 * Each community page's address and the WordPress page behind it.
	 *
	 * @return Section
	 */
	private function pages(): Section {
		$nav    = new NavManager();
		$hubs   = $nav->page_hub_catalogue();
		$fields = array();
		foreach ( $hubs as $hub ) {
			if ( '' !== $hub['slug_opt'] ) {
				$fields[] = new Field(
					array(
						'key'      => $hub['slug_opt'],
						'type'     => 'text',
						/* translators: %s: community page, e.g. Spaces. */
						'label'    => sprintf( __( '%s: URL slug', 'buddynext' ), $hub['label'] ),
						'hint'     => (string) $hub['desc'],
						'default'  => (string) $hub['default'],
						'sanitize' => static fn( $value ): string => sanitize_title( (string) $value ),
					)
				);
			}
			$fields[] = new Field(
				array(
					'key'     => $hub['page_opt'],
					'type'    => 'number',
					/* translators: %s: community page, e.g. Spaces. */
					'label'   => sprintf( __( '%s: WordPress page', 'buddynext' ), $hub['label'] ),
					'hint'    => __( 'The ID of the page behind this address; 0 for none.', 'buddynext' ),
					'default' => 0,
				)
			);
		}

		// The screen saves every row together: the stored rows, with the asked changes over them.
		$rows = static function ( array $changes ) use ( $hubs ): array {
			$raw = array();
			foreach ( $hubs as $key => $hub ) {
				$raw[ $key ] = array(
					'slug'    => '' !== $hub['slug_opt'] ? ( $changes[ $hub['slug_opt'] ] ?? get_option( $hub['slug_opt'], $hub['default'] ) ) : '',
					'page_id' => $changes[ $hub['page_opt'] ] ?? get_option( $hub['page_opt'], 0 ),
				);
			}
			return $raw;
		};
		return new Section(
			'pages',
			__( 'Pages & URLs', 'buddynext' ),
			$fields,
			static fn( array $changes ): bool => $nav->store_hub_pages( $rows( $changes ) ),
			static function ( array $changes ) use ( $nav, $hubs, $rows ): ?WP_Error {
				foreach ( $hubs as $hub ) {
					$page_id = (int) ( $changes[ $hub['page_opt'] ] ?? 0 );
					if ( $page_id > 0 && 'page' !== get_post_type( $page_id ) ) {
						/* translators: 1: community page, e.g. Spaces, 2: number. */
						return new WP_Error( 'buddynext_bad_setting', sprintf( __( '%1$s: there is no page with ID %2$d.', 'buddynext' ), $hub['label'], $page_id ) );
					}
				}
				$conflict = $nav->hub_pages_conflict( $rows( $changes ) );
				return null === $conflict ? null : new WP_Error( 'buddynext_bad_setting', $nav->conflict_text( $conflict['on'], $conflict['slug'], $conflict['kind'], $conflict['hub'] ?? '', $conflict['post_id'] ?? 0 ) );
			}
		);
	}

	/**
	 * Keeping other plugins off community pages.
	 *
	 * @return Section
	 */
	private function isolation(): Section {
		return new Section(
			'plugin-isolation',
			__( 'Plugin isolation', 'buddynext' ),
			array(
				new Field(
					array(
						'key'            => PluginIsolation::OPTION_ENABLED,
						'type'           => 'toggle',
						'label'          => __( 'Plugin isolation', 'buddynext' ),
						'hint'           => __( 'Community pages load without the plugins listed in the skip list, which keeps large sites fast.', 'buddynext' ),
						'default'        => false,
						'value_callback' => array( PluginIsolation::class, 'is_enabled' ),
					)
				),
				new Field(
					array(
						'key'            => PluginIsolation::OPTION_STRIP,
						'type'           => 'list',
						'label'          => __( 'Plugins to skip on community pages', 'buddynext' ),
						'hint'           => __( 'Not loaded on community pages while plugin isolation is on.', 'buddynext' ),
						'choices'        => IsolationAdmin::strippable(),
						'default'        => array(),
						'sanitize'       => static fn( $value ): array => (array) $value,
						'value_callback' => array( PluginIsolation::class, 'owner_strip_list' ),
					)
				),
			),
			static fn( array $changes ): bool => IsolationAdmin::store(
				(bool) ( $changes[ PluginIsolation::OPTION_ENABLED ] ?? PluginIsolation::is_enabled() ),
				(array) ( $changes[ PluginIsolation::OPTION_STRIP ] ?? PluginIsolation::owner_strip_list() )
			)
		);
	}

	/**
	 * The words of every email, and whether it is sent.
	 *
	 * @return Section
	 */
	private function email_templates(): Section {
		$editor  = new EmailEditor();
		$fields  = array();
		$current = array();
		$stored  = $editor->all_saved();
		foreach ( $editor->get_catalogue() as $templates ) {
			foreach ( $templates as $type => $template ) {
				$default          = (array) EmailDefaults::default_template( (string) $type ) + array(
					'subject'      => '',
					'preview_text' => '',
					'body_html'    => '',
				);
				$row              = $stored[ $type ] ?? null;
				$current[ $type ] = array(
					'enabled'      => null === $row || ! empty( $row->enabled ),
					'subject'      => null !== $row && '' !== (string) $row->subject ? (string) $row->subject : $default['subject'],
					'preview_text' => null !== $row && null !== $row->preview_text ? (string) $row->preview_text : $default['preview_text'],
					'body_html'    => null !== $row && '' !== (string) $row->body_html ? (string) $row->body_html : $default['body_html'],
				);
				/* translators: %s: comma-separated placeholders. */
				$tokens = empty( $template['tokens'] ) ? '' : sprintf( __( 'Placeholders: %s', 'buddynext' ), implode( ' ', (array) $template['tokens'] ) );
				$parts  = array(
					'enabled'      => array( 'toggle', __( 'send it', 'buddynext' ), (string) ( $template['trigger'] ?? '' ), null ),
					'subject'      => array( 'text', __( 'subject', 'buddynext' ), $tokens, array( EmailSender::class, 'clean_subject' ) ),
					'preview_text' => array( 'text', __( 'inbox preview', 'buddynext' ), $tokens, null ),
					'body_html'    => array( 'textarea', __( 'body', 'buddynext' ), $tokens, 'wp_kses_post' ),
				);
				foreach ( $parts as $part => $copy ) {
					$value    = $current[ $type ][ $part ];
					$fields[] = new Field(
						array(
							'key'            => "email.{$type}.{$part}",
							'type'           => $copy[0],
							/* translators: 1: email, e.g. New follower, 2: part, e.g. subject. */
							'label'          => sprintf( __( 'Email "%1$s": %2$s', 'buddynext' ), (string) $template['name'], $copy[1] ),
							'hint'           => $copy[2],
							'default'        => 'enabled' === $part ? true : $default[ $part ],
							'sanitize'       => $copy[3],
							'value_callback' => static fn() => $value,
						)
					);
				}
			}
		}
		return new Section(
			'templates',
			__( 'Email templates', 'buddynext' ),
			$fields,
			static function ( array $changes ) use ( $editor, $current ): bool {
				$touched = array();
				foreach ( $changes as $key => $value ) {
					// email.{type}.{part}: the type has dots of its own (bn.new_follower).
					$path = explode( '.', $key );
					$part = (string) array_pop( $path );
					$type = implode( '.', array_slice( $path, 1 ) );

					$touched[ $type ]        ??= $current[ $type ];
					$touched[ $type ][ $part ] = $value;
				}
				$ok = true;
				foreach ( $touched as $type => $email ) {
					$ok = $editor->save( (string) $type, (string) $email['subject'], (string) $email['preview_text'], (string) $email['body_html'], (bool) $email['enabled'] ) && $ok;
				}
				return $ok;
			}
		);
	}

	/**
	 * Data removal on uninstall: shown, but switched on only with the typed word on the Tools screen.
	 *
	 * @return Section
	 */
	private function uninstall(): Section {
		return new Section(
			'tools',
			__( 'Tools', 'buddynext' ),
			array(
				new Field(
					array(
						'key'               => 'buddynext_delete_data_on_uninstall',
						'type'              => 'toggle',
						'label'             => __( 'Delete all community data when BuddyNext is uninstalled', 'buddynext' ),
						'hint'              => __( 'Only the Tools screen can change this: it asks the owner to type a word first.', 'buddynext' ),
						'default'           => false,
						'disabled_callback' => '__return_true',
					)
				),
			)
		);
	}
}
