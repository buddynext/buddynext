<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Owner abilities: what every Wbcom product offers a site administrator under its
 * own name, so a setup tool or an assistant can run any of them the same way.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Demo\DemoController;
use BuddyNext\Onboarding\SetupController;

/**
 * Registers the settings, setup, describe and demo abilities under the product's own name.
 */
final class OwnerAbilities {

	/**
	 * Add the abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {
		// Core casts to the first type that fits, and 0 and 1 fit boolean: numbers go before it.
		$value = array( 'type' => array( 'string', 'integer', 'boolean', 'array', 'null' ) );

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

		$named  = array(
			'id'    => $text,
			'label' => $text,
		);
		$counts = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'integer' ),
		);
		$next   = array( 'type' => array( 'string', 'null' ) );

		$registry->add(
			'buddynext/describe',
			array(
				'label'         => __( 'Describe BuddyNext', 'buddynext' ),
				'description'   => __( 'What BuddyNext is and does on this site: version, Pro and its license, the kinds of demo content and the settings groups.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/admin/describe' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output(
					array(
						'name'              => $text,
						'summary'           => $text,
						'version'           => $text,
						'pro_active'        => $flag,
						'pro_version'       => $text,
						'license'           => array(
							'type' => 'string',
							'enum' => array( 'not_needed', 'valid', 'missing' ),
						),
						'does'              => $names,
						'demo_kinds'        => array(
							'type'  => 'array',
							'items' => Registry::output(
								$named + array(
									'default' => array( 'type' => 'integer' ),
									'max'     => array( 'type' => 'integer' ),
								),
								array( 'id', 'label', 'default' )
							),
						),
						'settings_sections' => array(
							'type'  => 'array',
							'items' => Registry::output( $named, array( 'id', 'label' ) ),
						),
						'needs'             => $names,
					),
					array( 'name', 'summary', 'version', 'pro_active', 'license', 'does', 'demo_kinds', 'settings_sections', 'needs' )
				),
			)
		);

		$registry->add(
			'buddynext/get-demo-state',
			array(
				'label'         => __( 'Get the demo state', 'buddynext' ),
				'description'   => __( 'Whether demo content is on the site, how much of each kind, and the next step when it is not finished.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/admin/demo' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output(
					array(
						'present'   => $flag,
						'complete'  => $flag,
						'next_step' => $next,
						'counts'    => $counts,
						'build'     => $text,
					),
					array( 'present', 'complete', 'next_step', 'counts' )
				),
			)
		);

		$registry->add(
			'buddynext/seed-demo',
			array(
				'label'         => __( 'Load the demo community', 'buddynext' ),
				'description'   => __( 'Adds a ready-made community: members, spaces, posts, photos, albums and messages. Visitors see it at once. It works in steps: send next_step back as step until it is null. No email is sent and no real member is notified. Loading twice adds nothing.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/admin/demo' ),
				'input_schema'  => Registry::input( DemoController::seed_args() ),
				'output_schema' => Registry::output(
					array(
						'dry_run'   => $flag,
						'created'   => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'integer' ),
							),
						),
						'counts'    => $counts,
						'next_step' => $next,
						'notes'     => $names,
					),
					array( 'dry_run', 'created', 'counts', 'next_step', 'notes' )
				),
			)
		);

		$registry->add(
			'buddynext/remove-demo',
			array(
				'label'         => __( 'Remove the demo community', 'buddynext' ),
				'description'   => __( 'Deletes every member, space, post, photo and message the demo made, with what others wrote on them. The owner\'s own content and settings stay.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/admin/demo' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output(
					array(
						'removed' => $counts,
						'counts'  => $counts,
						'present' => $flag,
					),
					array( 'removed', 'counts', 'present' )
				),
			)
		);
	}
}
