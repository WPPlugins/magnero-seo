<?php
/**
 * The tools of the site: status, settings, diagnostics and the data lifecycle.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Domain\Migration\Migrator;
use MagneroSEO\Domain\Migration\Report;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\Setup\Fingerprint;
use MagneroSEO\Infrastructure\WordPress\Localization\ModuleNames;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Error;

/**
 * Delegates to the settings repository and schema (the same ones the settings screen and the REST route use), the migration service and the module
 * registry. The two security fields of the settings are never written here (see AccessHandler).
 *
 * The settings have no stored revision, so the basis of a write is the exact row: the document the fingerprint is made of, the document the change is merged into and the bytes the conditional
 * write is based on are ONE fresh read of the row (SettingsRepository::fresh(), never the cache of the options API), so the fingerprint a read or a preview hands out is the one the write accepts and
 * a row that changed after the check is a refused write, never an overwrite. A caller that named the fingerprint it expects is never rebased onto a document it did not see (STALE); a caller that
 * named none has its change merged onto the document as it is, a bounded number of times, and the settings it does not name (the security choices above all) are kept.
 */
final class SiteHandler implements Handler {

	/**
	 * The two fields only the security tools change.
	 */
	public const SECURITY_FIELDS = array( 'delete_data_on_uninstall', 'redirects_allowed_hosts' );

	/**
	 * The most times a change that names no fingerprint is merged onto a fresh read of the settings, when the row is proven to have changed under the write.
	 */
	private const WRITE_ATTEMPTS = 3;

	/**
	 * The most changed fields a preview lists.
	 */
	private const MAX_CHANGES = 40;

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'status-summary' => $this->summary(),
			'settings-get' => $this->settings(),
			'settings-update' => $this->update( $args, $dry ),
			'diagnostics-get' => $this->diagnostics_get( $args ),
			'data-status' => Outcome::read( array( 'migration' => $this->services->migration->status() ) ),
			'data-migrate' => $this->migrate( $args ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The status summary: versions, module states, the switches, the newest jobs and, for an administrator, the diagnostics. Stored facts with the time of
	 * the answer; there is no score.
	 */
	private function summary(): Outcome {
		global $wp_version;

		$prefs   = $this->services->prefs;
		$version = ( new Dependency() )->status();
		$answer  = array(
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'versions'     => array(
				'plugin'      => defined( 'MAGNERO_SEO_VERSION' ) ? (string) constant( 'MAGNERO_SEO_VERSION' ) : null,
				'settings'    => Settings::VERSION,
				'wordpress'   => is_string( $wp_version ) ? $wp_version : null,
				'php'         => PHP_VERSION,
				'mcp_adapter' => '' === $version['version'] ? null : $version['version'],
			),
			'modules'      => ModuleNames::with_labels( $this->services->registry()->status() ),
			'mcp'          => Views::prefs( $prefs->current(), $prefs->state() ),
			'jobs'         => null,
		);

		$analysis = $this->services->analysis();

		if ( null !== $analysis ) {
			$answer['jobs'] = Views::queue( $analysis->queue()->status() );
		}

		if ( $this->services->gate->allows( Permission::SETTINGS ) ) {
			$answer['diagnostics'] = $this->diagnostics();
		}

		return Outcome::read( $answer );
	}

	/**
	 * The whole settings document with its fingerprint.
	 */
	private function settings(): Outcome {
		$basis    = $this->services->settings->fresh();
		$document = $basis['settings']->to_array();

		return Outcome::read(
			array(
				'settings'    => $document,
				'fingerprint' => Fingerprint::of( $document ),
				'writable'    => SettingsRepository::FRESH_BLOCKED !== $basis['state'],
			)
		);
	}

	/**
	 * Changes the settings given in "changes".
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function update( array $args, bool $dry ): Outcome {
		$changes = is_array( $args['changes'] ?? null ) ? $args['changes'] : array();

		foreach ( self::SECURITY_FIELDS as $field ) {
			if ( array_key_exists( $field, $changes ) ) {
				return Outcome::refused( Outcome::INVALID, array( new Issue( 'changes.' . $field, 'unknown_key', 'This field is not accepted here.' ) ) );
			}
		}

		// The ACF field mapping decides which stored field of the site may be read into the head of every page: changing it (the switch or the mappings) is the security permission's, which only
		// an administrator holds, and not the settings permission's that the tool asked. It is refused before anything is judged, previewed or read, a dry run included.
		if ( ( array_key_exists( 'acf_enabled', $changes ) || array_key_exists( 'acf_mappings', $changes ) ) && ! $this->services->gate->allows( Permission::SECURITY ) ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$repository = $this->services->settings;
		$expected   = array_key_exists( 'expected_fingerprint', $args ) ? (string) $args['expected_fingerprint'] : null;
		$attempts   = null === $expected ? self::WRITE_ATTEMPTS : 1;

		// Every attempt starts from a fresh read of the row: the change is judged against that document (the templates may only use the variables of the mappings the document will hold), the
		// fingerprint is compared on that read, the change is merged into that document and the write is a conditional write on its exact bytes.
		for ( $attempt = 1; $attempt <= $attempts; ++$attempt ) {
			$basis   = $repository->fresh();
			$current = $basis['settings'];
			$parsed  = SettingsSchema::parse( $changes, $this->services->support->post_types(), $this->services->support->taxonomies(), $current );

			if ( array() !== $parsed['issues'] ) {
				return Outcome::refused( Outcome::INVALID, $parsed['issues'] );
			}

			$updated = $current->with_patch( $parsed['patch'] );
			$before  = $current->to_array();
			$after   = $updated->to_array();
			$clears  = $this->clears_list( $before, $after );
			$list    = self::differences( $before, $after );
			$print   = Fingerprint::of( $before );

			if ( null !== $expected && ! hash_equals( $print, $expected ) ) {
				return Outcome::refused( Outcome::STALE );
			}

			if ( $dry ) {
				return Outcome::preview(
					array(
						'dry_run'              => true,
						'changes'              => $list,
						'needs_confirm'        => $clears,
						'fingerprint'          => $print,
						'would_be_fingerprint' => Fingerprint::of( $after ),
					)
				);
			}

			if ( $clears && true !== ( $args['confirm'] ?? false ) ) {
				return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'required', 'This change empties a list; confirm:true is required.' ) ) );
			}

			if ( array() === $list ) {
				return Outcome::read(
					array(
						'changes'     => array(),
						'fingerprint' => $print,
					)
				);
			}

			$written = SettingsRepository::FRESH_BLOCKED === $basis['state'] ? SettingsRepository::WRITE_BLOCKED : $repository->save_from( $basis, $updated );

			if ( SettingsRepository::WRITE_STALE === $written ) {
				continue;
			}

			return match ( $written ) {
				SettingsRepository::WRITE_WRITTEN => Outcome::done(
					array(
						'changes'     => $list,
						'fingerprint' => Fingerprint::of( $after ),
					),
					count( $list )
				),
				SettingsRepository::WRITE_UNCHANGED => Outcome::read(
					array(
						'changes'     => array(),
						'fingerprint' => $print,
					)
				),
				SettingsRepository::WRITE_BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
				default => Outcome::refused( Outcome::FAILED, array(), true ),
			};
		}

		// The row changed under every attempt (or under the only one, of a caller that named the fingerprint it expects): nothing of the change was written.
		return Outcome::refused( Outcome::STALE, array(), true );
	}

	/**
	 * Whether the change empties a stored sitemap exclusion list (it then needs confirm:true).
	 *
	 * @param array<string, mixed> $before The settings before.
	 * @param array<string, mixed> $after  The settings after.
	 */
	private function clears_list( array $before, array $after ): bool {
		foreach ( array_keys( Settings::SITEMAP_EXCLUDE_LIMITS ) as $field ) {
			if ( array() !== ( $before[ $field ] ?? array() ) && array() === ( $after[ $field ] ?? array() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fields that differ, at most MAX_CHANGES: the name with the value before and after. A post type or taxonomy entry is named by its slug.
	 *
	 * @param array<string, mixed> $before The settings before.
	 * @param array<string, mixed> $after  The settings after.
	 * @return list<array{name: string, from: mixed, to: mixed}>
	 */
	private static function differences( array $before, array $after ): array {
		$list = array();

		foreach ( $after as $name => $value ) {
			if ( in_array( $name, array( 'post_types', 'taxonomies' ), true ) ) {
				$slugs = array_unique( array_merge( array_keys( (array) ( $before[ $name ] ?? array() ) ), array_keys( (array) $value ) ) );

				foreach ( $slugs as $slug ) {
					$from = ( (array) ( $before[ $name ] ?? array() ) )[ $slug ] ?? null;
					$to   = ( (array) $value )[ $slug ] ?? null;

					if ( $from !== $to ) {
						$list[] = array(
							'name' => $name . '.' . $slug,
							'from' => $from,
							'to'   => $to,
						);
					}
				}

				continue;
			}

			if ( ( $before[ $name ] ?? null ) !== $value ) {
				$list[] = array(
					'name' => (string) $name,
					'from' => $before[ $name ] ?? null,
					'to'   => $value,
				);
			}
		}

		return array_slice( $list, 0, self::MAX_CHANGES );
	}

	/**
	 * The diagnostics tool: the facts of the site level and the social image report of the default image, or of the post or the term that was named. The report is made by the one service the
	 * REST route uses, asked only now that the Guard passed (it asks the settings right and then the right on the object itself, so a refused call reads no catalog and no meta). A service that
	 * is not wired makes the report of an object unavailable and the report of the default image a fixed "unavailable"; the facts of the site level stay.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function diagnostics_get( array $args ): Outcome {
		$post_id = is_int( $args['post_id'] ?? null ) ? $args['post_id'] : null;
		$term_id = is_int( $args['term_id'] ?? null ) ? $args['term_id'] : null;
		$asked   = null !== $post_id || null !== $term_id;
		$service = $this->services->social_image();

		if ( null === $service && $asked ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$social = null === $service ? array( 'status' => 'unavailable' ) : $service->report( $post_id, $term_id );

		if ( $social instanceof WP_Error ) {
			return self::refusal( $social );
		}

		$answer                 = $this->diagnostics();
		$answer['social_image'] = $social;

		return Outcome::read( $answer );
	}

	/**
	 * The refusal of a service error, by its status only: nothing of the message or of the data reaches the answer but the issues of a refused input.
	 *
	 * @param WP_Error $error The error of the service.
	 */
	private static function refusal( WP_Error $error ): Outcome {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 400 === $status ) {
			$issues = array();

			foreach ( is_array( $data ) && is_array( $data['issues'] ?? null ) ? $data['issues'] : array() as $issue ) {
				if ( is_array( $issue ) && is_string( $issue['path'] ?? null ) && is_string( $issue['code'] ?? null ) && is_string( $issue['message'] ?? null ) ) {
					$issues[] = new Issue( $issue['path'], $issue['code'], $issue['message'] );
				}
			}

			return Outcome::refused( Outcome::INVALID, $issues );
		}

		return match ( $status ) {
			401, 403 => Outcome::refused( Outcome::FORBIDDEN ),
			404 => Outcome::refused( Outcome::NOT_FOUND ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The diagnostics of the site level: the same facts as the REST route, without the social image part.
	 *
	 * @return array<string, mixed>
	 */
	private function diagnostics(): array {
		$modules   = $this->services->registry()->status();
		$module_on = in_array( true, array_column( $modules, 'active' ), true );

		return array(
			'plugin_version'          => defined( 'MAGNERO_SEO_VERSION' ) ? (string) constant( 'MAGNERO_SEO_VERSION' ) : null,
			'settings_version'        => Settings::VERSION,
			'modules'                 => ModuleNames::with_labels( $modules ),
			'frontend_output'         => $module_on && $this->services->inspector->owns_frontend(),
			'conflicts'               => $this->services->inspector->conflicts(),
			'site_indexable'          => (bool) get_option( 'blog_public' ),
			'title_tag_supported'     => current_theme_supports( 'title-tag' ),
			'document_title_rendered' => current_theme_supports( 'title-tag' ) || wp_is_block_theme(),
			'supported_post_types'    => $this->services->support->post_types(),
			'supported_taxonomies'    => $this->services->support->taxonomies(),
		);
	}

	/**
	 * Runs one explicit batch of the data migration.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function migrate( array $args ): Outcome {
		$batch  = is_int( $args['batch'] ?? null ) ? $args['batch'] : Migrator::MAX_BATCH;
		$report = $this->services->migration->run( $batch );

		if ( Report::CODE_MULTISITE === $report->code ) {
			return Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'multisite_unsupported' );
		}

		if ( Report::LOCKED === $report->status ) {
			return Outcome::refused( Outcome::BUSY, array(), true, 'locked' );
		}

		if ( in_array( $report->code, RestController::GLOBAL_STATE_CODES, true ) && in_array( $report->status, array( Report::REJECTED, Report::FAILED ), true ) ) {
			return Outcome::refused( Outcome::BLOCKED, array(), true, $report->code );
		}

		if ( in_array( $report->status, array( Report::FAILED, Report::REJECTED ), true ) ) {
			return Outcome::refused( Outcome::FAILED, array(), true, $report->code );
		}

		return Outcome::done( array( 'report' => $report->to_array() ), max( 0, $report->migrated ) );
	}
}
