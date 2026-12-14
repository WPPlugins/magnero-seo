<?php
/**
 * The tools of the security choices, the role policy and the setup guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\Setup\Fingerprint;
use MagneroSEO\Infrastructure\WordPress\Access\Administration;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Setup\Guide;

/**
 * Delegates to the settings schema (the two security fields), the role Administration and the setup Guide: the same services as the screens, which ask
 * their own capability again and answer in fixed words. Nothing here names an option. The two security fields have a fingerprint of their own (of
 * those two values only), so an unrelated change of another setting does not make a security change stale. The write is the one of every settings writer: the fingerprint, the document the
 * change is merged into and the bytes the conditional write is based on are ONE fresh read of the row (SettingsRepository::fresh()), and a row that changed after it is a refused write, never
 * an overwrite; the write that was refused is read again and tried again (a bounded number of times) with the fingerprint checked again on the new read, so a change of any other setting
 * is kept and a change of the two security values is STALE.
 */
final class AccessHandler implements Handler {

	/**
	 * The most times a security change is applied to a fresh read of the settings, when the row is proven to have changed under the write.
	 */
	private const WRITE_ATTEMPTS = 3;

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
			'security-get' => $this->security_get(),
			'security-update' => $this->security_update( $args, $dry ),
			'roles-get' => $this->roles_get(),
			'roles-save' => $this->roles_save( $args ),
			'setup-get' => $this->setup_get(),
			'setup-save-step' => $this->setup_answer( $this->services->setup()->save_step( (string) $args['step'], (array) $args['fields'], (int) $args['expected_revision'] ) ),
			'setup-skip-step' => $this->setup_answer( $this->services->setup()->skip_step( (string) $args['step'], (int) $args['expected_revision'] ) ),
			'setup-apply' => $this->setup_answer( $this->services->setup()->apply( (int) $args['expected_revision'], (string) $args['expected_fingerprint'] ) ),
			'setup-restart' => $this->setup_answer( $this->services->setup()->restart( (int) $args['expected_revision'] ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The two security fields of the stored settings.
	 *
	 * @param array<string, mixed> $document A settings document.
	 * @return array<string, mixed>
	 */
	private static function subset( array $document ): array {
		return array_intersect_key( $document, array_flip( SiteHandler::SECURITY_FIELDS ) );
	}

	/**
	 * Reads the two security fields with their fingerprint.
	 */
	private function security_get(): Outcome {
		$basis  = $this->services->settings->fresh();
		$subset = self::subset( $basis['settings']->to_array() );

		return Outcome::read(
			array(
				'security'    => $subset,
				'fingerprint' => Fingerprint::of( $subset ),
				'writable'    => SettingsRepository::FRESH_BLOCKED !== $basis['state'],
			)
		);
	}

	/**
	 * Changes the two security fields.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function security_update( array $args, bool $dry ): Outcome {
		$input = self::subset( $args );

		if ( array() === $input ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'input', 'required', 'Give delete_data_on_uninstall, redirects_allowed_hosts or both.' ) ) );
		}

		$parsed = SettingsSchema::parse( $input, null, null );

		if ( array() !== $parsed['issues'] ) {
			return Outcome::refused( Outcome::INVALID, $parsed['issues'] );
		}

		$repository = $this->services->settings;
		$expected   = array_key_exists( 'expected_fingerprint', $args ) ? (string) $args['expected_fingerprint'] : null;

		// Every attempt starts from a fresh read of the row. The fingerprint is the one of the two security values of that read; the write is a conditional write on the exact bytes of the WHOLE row. A
		// write that is refused because the row changed is read again and tried again (at most WRITE_ATTEMPTS times), and the fingerprint is checked again on the new read: a change of any other setting
		// does not make a security change stale and is kept, a change of the two security values does and nothing is written.
		for ( $attempt = 1; $attempt <= self::WRITE_ATTEMPTS; ++$attempt ) {
			$basis   = $repository->fresh();
			$current = $basis['settings'];
			$before  = self::subset( $current->to_array() );
			$updated = $current->with_patch( $parsed['patch'] );
			$after   = self::subset( $updated->to_array() );
			$print   = Fingerprint::of( $before );

			if ( null !== $expected && ! hash_equals( $print, $expected ) ) {
				return Outcome::refused( Outcome::STALE );
			}

			$changes = array();

			foreach ( $after as $name => $value ) {
				if ( $before[ $name ] !== $value ) {
					$changes[] = array(
						'name' => $name,
						'from' => $before[ $name ],
						'to'   => $value,
					);
				}
			}

			if ( $dry ) {
				return Outcome::preview(
					array(
						'dry_run'              => true,
						'changes'              => $changes,
						'fingerprint'          => $print,
						'would_be_fingerprint' => Fingerprint::of( $after ),
					)
				);
			}

			if ( array() === $changes ) {
				return Outcome::read(
					array(
						'changes'     => array(),
						'fingerprint' => $print,
					)
				);
			}

			if ( true !== ( $args['confirm'] ?? false ) ) {
				return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'required', 'A change of the security choices needs confirm:true.' ) ) );
			}

			$written = SettingsRepository::FRESH_BLOCKED === $basis['state'] ? SettingsRepository::WRITE_BLOCKED : $repository->save_from( $basis, $updated );

			if ( SettingsRepository::WRITE_STALE === $written ) {
				continue;
			}

			return match ( $written ) {
				SettingsRepository::WRITE_WRITTEN => Outcome::done(
					array(
						'changes'     => $changes,
						'fingerprint' => Fingerprint::of( $after ),
					),
					count( $changes )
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

		// The row changed under every attempt: nothing of the change was written.
		return Outcome::refused( Outcome::STALE, array(), true );
	}

	/**
	 * Reads the role policy.
	 */
	private function roles_get(): Outcome {
		$snapshot = $this->services->roles()->snapshot();

		if ( Administration::OK !== $snapshot['status'] ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		return Outcome::read( array( 'policy' => $snapshot ) );
	}

	/**
	 * Saves the permissions of the shown roles.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function roles_save( array $args ): Outcome {
		$saved = $this->services->roles()->save( (array) $args['grants'], array_map( 'strval', (array) $args['shown'] ), (int) $args['expected_revision'], time(), get_current_user_id() );

		return match ( $saved['status'] ) {
			Administration::OK => Outcome::done(
				array(
					'changed'  => $saved['changed'],
					'revision' => $saved['revision'],
				),
				$saved['changed'] ? 1 : 0
			),
			Administration::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Administration::INVALID => Outcome::refused( Outcome::INVALID, $saved['issues'] ),
			Administration::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Administration::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * Reads the setup guide: progress, review and the fingerprint the review is bound to.
	 */
	private function setup_get(): Outcome {
		$snapshot = $this->services->setup()->snapshot();

		if ( Guide::OK !== $snapshot['status'] ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$progress = $snapshot['progress'];

		return Outcome::read(
			array(
				'state'            => $snapshot['state'],
				'blocked'          => $snapshot['blocked'],
				'revision'         => $snapshot['revision'],
				'progress'         => is_object( $progress ) && method_exists( $progress, 'to_array' ) ? $progress->to_array() : array(),
				'settings_blocked' => $snapshot['settings_blocked'],
				'fingerprint'      => $snapshot['fingerprint'],
				'changes'          => $snapshot['changes'],
			)
		);
	}

	/**
	 * The outcome of an answer of the setup guide.
	 *
	 * @param array<string, mixed> $answer What the guide answered (status, issues, revision, fields, pending).
	 */
	private function setup_answer( array $answer ): Outcome {
		$issues = is_array( $answer['issues'] ?? null ) ? array_values( array_filter( $answer['issues'], static fn ( mixed $issue ): bool => $issue instanceof Issue ) ) : array();

		return match ( $answer['status'] ) {
			Guide::OK => Outcome::done(
				array(
					'revision' => $answer['revision'],
					'fields'   => $answer['fields'] ?? array(),
					'pending'  => $answer['pending'] ?? array(),
				),
				max( 1, count( (array) ( $answer['fields'] ?? array() ) ) )
			),
			Guide::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Guide::INVALID => Outcome::refused( Outcome::INVALID, $issues ),
			Guide::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Guide::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			Guide::FINISHED => Outcome::refused( Outcome::BLOCKED, array(), false, 'finished' ),
			Guide::INCOMPLETE => Outcome::refused( Outcome::INVALID, array( new Issue( 'steps', 'incomplete', 'Every step must be answered or skipped first: ' . implode( ', ', array_map( 'strval', (array) ( $answer['pending'] ?? array() ) ) ) . '.' ) ), false, 'incomplete' ),
			Guide::SETTINGS_CHANGED => Outcome::refused( Outcome::STALE, array(), false, 'settings_changed' ),
			Guide::SETTINGS_BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), false, 'settings_blocked' ),
			Guide::UNRECORDED => Outcome::refused( Outcome::FAILED, array(), true, 'unrecorded' ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}
}
