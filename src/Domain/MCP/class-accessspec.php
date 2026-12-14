<?php
/**
 * The tools of the site security choices, the role policy and the setup guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Access\Policy;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Setup\Steps;

/**
 * Definitions only (see Tool). Every tool here is for an administrator: the two security choices of the settings (what is deleted when the
 * plugin is uninstalled, which sites a redirect may reach), the policy that says which roles may use which part of the plugin, and the setup guide. They
 * run through the same services as their screens (the settings schema, the role Administration, the setup Guide), so nothing is judged twice and no
 * option is ever named or written directly.
 */
final class AccessSpec {

	/**
	 * The tools of the security choices, the role policy and the setup guide.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		return array_merge( self::security(), self::roles(), self::setup() );
	}

	/**
	 * The two security fields of the settings.
	 *
	 * @return list<Tool>
	 */
	private static function security(): array {
		return array(
			new Tool(
				'security-get',
				Tool::FAMILY_ACCESS,
				Tool::MODE_READ,
				'Read the security choices',
				'Reads the two security choices of the settings, whether the data is deleted when the plugin is uninstalled and the hosts a redirect may send visitors to, with their fingerprint. Administrators only.',
				Schema::object(),
				Permission::SECURITY
			),
			new Tool(
				'security-update',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Change the security choices',
				'Changes delete_data_on_uninstall and/or redirects_allowed_hosts (the complete list of host names, it replaces the stored list) and nothing else of the settings. Judged by the same settings schema as the settings screen. With dry_run it only validates and previews. A real change needs confirm:true; the fingerprint check detects a change before the write, it is not an atomic lock.',
				Schema::object(
					array(
						'delete_data_on_uninstall' => Schema::flag( 'True deletes all plugin data when the plugin is uninstalled.' ),
						'redirects_allowed_hosts'  => Schema::array_of( Schema::text( Settings::REDIRECT_HOST_MAX_BYTES, 'A host name such as www.example.org, without a scheme or a path.', 1 ), Settings::REDIRECT_HOSTS_MAX, 'The complete list of other hosts a redirect may reach; an empty list allows none.', 0, true ),
						'dry_run'                  => Schema::dry_run(),
						'expected_fingerprint'     => Schema::fingerprint(),
						'confirm'                  => Schema::flag( 'Must be true for a real change.' ),
					)
				),
				Permission::SECURITY,
				null,
				null,
				true
			),
		);
	}

	/**
	 * The role policy.
	 *
	 * @return list<Tool>
	 */
	private static function roles(): array {
		return array(
			new Tool(
				'roles-get',
				Tool::FAMILY_ACCESS,
				Tool::MODE_READ,
				'Read the role policy',
				'Reads which roles hold which delegable permissions, the roles of the site with the WordPress rights each permission needs, and the revision every change must carry. Administrators only.',
				Schema::object(),
				Permission::POLICY
			),
			new Tool(
				'roles-save',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Change the role policy',
				'Sets the permissions of the roles named in "shown" (a shown role with nothing listed loses its grants) and leaves every other role as it is. A permission is only given to a role that has the WordPress right it needs, and never to administrators. Needs the revision of roles-get and confirm:true; there is no dry run, read roles-get first.',
				Schema::object(
					array(
						'grants'            => Schema::keyed( Schema::array_of( Schema::choice( Permission::delegable() ), 8, 'The permissions of one role.', 0, true ), 'Role slug to its permissions.' ),
						'shown'             => Schema::array_of( array_merge( Schema::text( 64, 'A role slug.', 1 ), array( 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$' ) ), 64, 'The roles this change speaks for.', 1, true ),
						'expected_revision' => Schema::counter( 'The revision roles-get returned.' ),
						'confirm'           => Schema::confirm( 'Confirms that the permissions of the shown roles are replaced.' ),
					),
					array( 'grants', 'shown', 'expected_revision', 'confirm' )
				),
				Permission::POLICY,
				null,
				null,
				false,
				false
			),
		);
	}

	/**
	 * The setup guide.
	 *
	 * @return list<Tool>
	 */
	private static function setup(): array {
		$step     = array( 'step' => Schema::choice( Steps::data_steps(), 'The step of the guide.' ) );
		$revision = array( 'expected_revision' => Schema::counter( 'The revision setup-get returned.' ) );
		$fields   = array();

		foreach ( Steps::all_fields() as $field ) {
			$fields[ $field ] = Schema::text( Settings::SCHEMA_SITE_NAME_MAX_BYTES, 'The answer as text, the way the setup form takes it (a switch is "1" or "0"; empty puts the default back).' );
		}

		return array(
			new Tool(
				'setup-get',
				Tool::FAMILY_ACCESS,
				Tool::MODE_READ,
				'Read the setup guide',
				'Reads the progress of the setup guide (each step: pending, saved, skipped or applied), the stored settings, the review of what applying would change, the revision and the fingerprint the review belongs to. Administrators only.',
				Schema::object(),
				Permission::SETTINGS
			),
			new Tool(
				'setup-save-step',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Answer a setup step',
				'Records the answers of one step in the draft of the guide. It writes no setting: the answers wait until setup-apply. Validated by the settings schema; any refused answer keeps nothing.',
				Schema::object(
					$step + $revision + array( 'fields' => Schema::object( $fields, array(), 'The answers of the step, by setting name.' ) ),
					array( 'step', 'fields', 'expected_revision' )
				),
				Permission::SETTINGS
			),
			new Tool(
				'setup-skip-step',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Skip a setup step',
				'Records that a step was passed over and drops its answers from the draft. A skipped step is never applied.',
				Schema::object( $step + $revision, array( 'step', 'expected_revision' ) ),
				Permission::SETTINGS
			),
			new Tool(
				'setup-apply',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Apply the reviewed setup',
				'Writes the answered settings that differ from the stored ones as one batch and finishes the guide. Every step must be answered or skipped. Needs the revision and the fingerprint of setup-get and confirm:true. The settings have no revision of their own: the fingerprint check narrows the window to one request, it is not an atomic lock.',
				Schema::object(
					$revision + array(
						'expected_fingerprint' => array(
							'type'        => 'string',
							'pattern'     => '^[0-9a-f]{32}$',
							'description' => 'The fingerprint setup-get returned for the settings the review compared with.',
						),
						'confirm'              => Schema::confirm( 'Confirms that the reviewed answers are written to the settings.' ),
					),
					array( 'expected_revision', 'expected_fingerprint', 'confirm' )
				),
				Permission::SETTINGS,
				null,
				null,
				false,
				false
			),
			new Tool(
				'setup-restart',
				Tool::FAMILY_ACCESS,
				Tool::MODE_WRITE,
				'Restart the setup guide',
				'Forgets the progress and the draft of the guide so it can be done again. The settings and all SEO data stay as they are. Needs confirm:true.',
				Schema::object(
					$revision + array( 'confirm' => Schema::confirm( 'Confirms that the progress of the guide is forgotten.' ) ),
					array( 'expected_revision', 'confirm' )
				),
				Permission::SETTINGS,
				null,
				null,
				true
			),
		);
	}
}
