<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Owner abilities: what every Wbcom product offers a site administrator under its
 * own name, so a setup tool or an assistant can run any of them the same way.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Onboarding\SetupController;

/**
 * Registers the settings and setup abilities under the product's own name.
 */
final class OwnerAbilities {

	/**
	 * Add the abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {
		$value = array( 'type' => array( 'boolean', 'integer', 'string', 'array', 'null' ) );

		$registry->add(
			'buddynext/get-settings',
			array(
				'label'         => __( 'Find settings', 'buddynext' ),
				'description'   => __( 'Lists the community settings with their id, what they do, where they live in the admin, current value, default and choices. Search in plain words, or name one section. Stored passwords and keys read as ********.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/admin/settings' ),
				'input_schema'  => Registry::input(
					array(
						'search'   => array(
							'type'        => 'string',
							'description' => __( 'Plain words, for example: who can create spaces.', 'buddynext' ),
						),
						'section'  => array(
							'type'        => 'string',
							'description' => __( 'A section id from the sections list, for example registration.', 'buddynext' ),
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
						),
					)
				),
				'output_schema' => Registry::output(
					array(
						'settings' => array(
							'type'  => 'array',
							'items' => Registry::output(
								array(
									'id'          => array( 'type' => 'string' ),
									'label'       => array( 'type' => 'string' ),
									'description' => array( 'type' => 'string' ),
									'section'     => array( 'type' => 'string' ),
									'where'       => array( 'type' => 'string' ),
									'type'        => array( 'type' => 'string' ),
									'value'       => $value,
									'default'     => $value,
									'editable'    => array( 'type' => 'boolean' ),
									'choices'     => array(
										'type'  => 'array',
										'items' => Registry::output(
											array(
												'value' => array( 'type' => 'string' ),
												'label' => array( 'type' => 'string' ),
											)
										),
									),
									'min'         => array( 'type' => 'integer' ),
									'max'         => array( 'type' => 'integer' ),
								),
								array( 'id', 'label', 'section', 'where', 'type', 'value', 'editable' )
							),
						),
						'total'    => array( 'type' => 'integer' ),
						'pages'    => array( 'type' => 'integer' ),
						'has_more' => array( 'type' => 'boolean' ),
						'sections' => array(
							'type'  => 'array',
							'items' => Registry::output(
								array(
									'id'    => array( 'type' => 'string' ),
									'label' => array( 'type' => 'string' ),
									'count' => array( 'type' => 'integer' ),
								)
							),
						),
					),
					array( 'settings', 'total', 'sections' )
				),
			)
		);

		$registry->add(
			'buddynext/update-settings',
			array(
				'label'         => __( 'Change settings', 'buddynext' ),
				'description'   => __( 'Changes one or more community settings by id (find the ids with get-settings). All or nothing: when any value is wrong, nothing is changed and the answer says why. Returns the old and new value of each. With dry_run it only checks, and marks the changes that need confirm: true.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/admin/settings' ),
				'input_schema'  => Registry::input(
					array(
						'settings' => array(
							'type'                 => 'object',
							'description'          => __( 'Setting id and its new value, for example { "buddynext_reg_mode": "invite" }. Sending ******** for a password or key keeps the stored one.', 'buddynext' ),
							'additionalProperties' => $value,
						),
						'dry_run'  => array( 'type' => 'boolean' ),
						'confirm'  => array(
							'type'        => 'boolean',
							'description' => __( 'Needed to change a password or key, or to let outside services do more. Ask the site owner first.', 'buddynext' ),
						),
					),
					array( 'settings' )
				),
				'output_schema' => Registry::output(
					array(
						'dry_run'  => array( 'type' => 'boolean' ),
						'changed'  => array( 'type' => 'integer' ),
						'settings' => array(
							'type'  => 'array',
							'items' => Registry::output(
								array(
									'id'      => array( 'type' => 'string' ),
									'label'   => array( 'type' => 'string' ),
									'old'     => $value,
									'new'     => $value,
									'changed' => array( 'type' => 'boolean' ),
									'confirm' => array( 'type' => 'boolean' ),
								),
								array( 'id', 'old', 'new', 'changed' )
							),
						),
					),
					array( 'dry_run', 'changed', 'settings' )
				),
			)
		);

		$text  = array( 'type' => 'string' );
		$flag  = array( 'type' => 'boolean' );
		$names = array(
			'type'  => 'array',
			'items' => $text,
		);
		$state = array(
			'complete' => $flag,
			'steps'    => array(
				'type'  => 'array',
				'items' => Registry::output(
					array(
						'id'       => $text,
						'label'    => $text,
						'required' => $flag,
						'done'     => $flag,
						'missing'  => $text,
						'where'    => $text,
					),
					array( 'id', 'label', 'required', 'done' )
				),
			),
		);

		$registry->add(
			'buddynext/get-setup-state',
			array(
				'label'         => __( 'Get the setup state', 'buddynext' ),
				'description'   => __( 'Whether the community is ready to use, and each setup step with what is missing and where to fix it. Steps that are not required are advice.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/admin/setup' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output( $state, array( 'complete', 'steps' ) ),
			)
		);

		$registry->add(
			'buddynext/run-setup',
			array(
				'label'         => __( 'Finish the setup', 'buddynext' ),
				'description'   => __( 'Creates the missing community pages and the Community menu, and saves the answers you send. A choice the owner already made is kept and listed in kept. With dry_run it only says what it would do.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/admin/setup' ),
				'input_schema'  => Registry::input( SetupController::run_args() ),
				'output_schema' => Registry::output(
					array(
						'dry_run'          => $flag,
						'pages'            => $names,
						'saved'            => $names,
						'kept'             => $names,
						'space_categories' => $names,
						'menu'             => $flag,
						'front_page'       => $flag,
						'permalinks'       => $flag,
					) + $state,
					array( 'dry_run', 'pages', 'saved', 'kept', 'complete', 'steps' )
				),
			)
		);
	}
}
