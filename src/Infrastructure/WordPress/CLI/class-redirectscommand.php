<?php
/**
 * The redirect commands: the preview of an import of rules and the export of rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Input;
use MagneroSEO\Domain\CLI\PortabilityAnswer;
use MagneroSEO\Domain\Portability\Bundle;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * The redirect rules travel through the same facade, the same journal and the same validators as every other import (there is no second path and no direct write to the
 * repository):
 *
 *  - preview-import: the redirects of a source (Yoast, Rank Math, SEOPress, AIOSEO) become a stored preview of rules, through the redirect planner of the facade, which reads the
 *    source and nothing else, converts each rule with the same Rule validator the editor uses, and reports in its field-loss report every semantic it cannot carry (a
 *    regular expression the matcher refuses, a status or a match type that has no equivalent, a rule that conflicts with another, the order of the rules). A rule is never turned
 *    into a label-only alias: what cannot be carried is a loss or a skipped rule, and the preview says so;
 *  - preview-file: the rules of a settings file that holds the redirects section and nothing else (the file "export" makes), read from the standard input only, bounded by the
 *    cap of the settings file and checked by the shared reader of the facade (a file with other sections is refused here: it belongs to "import settings-preview");
 *  - export: the redirect rules as a settings file of the redirects section alone, in parts (the cursor of the next part is in "next"), the same file the settings export makes.
 *
 * Nothing is written by a preview. The write is the confirm of the stored preview (id, digest, revision), and the life of the operation (status, resume, cancel, rollback,
 * release) is the one of the "import" commands: the rules are applied by the engine under the right of the redirects, and a rollback takes them back field by field.
 *
 *  - csv-upload, csv-status, csv-preview, csv-discard, csv-export: the CSV file of redirect RULES (not the SEO-field CSV of "import csv-*"), through the redirect_csv_* methods of the same
 *    facade for the acting user. The file is read from the standard input only (--input=-), only after the user was proved to hold the right of the redirects, at most the bytes of a CSV
 *    file and never a path or an address. An upload is private and writes no rule; csv-preview takes only the upload identifier (the server picks the first part, no offset or mode);
 *    csv-discard fails with exit code 1 unless --yes is given, before the facade is asked; csv-export is a read in parts (--after, --limit 1 to 100) and prints the file with --raw.
 *    The facade (not these commands) answers when the file service is not wired.
 *
 * What a CSV preview stores is an ordinary operation: its confirm, status, resume, cancel, rollback and release are the "import" commands, and the next part of a larger file is asked from
 * the server with "import step" (it needs the digest and the revision of the finished part and, when entries stay unresolved, --acknowledge-unresolved); no cursor comes from the command line.
 * No command here has a dry-run of its own, reads a path or an address, or writes a rule directly.
 */
final class RedirectsCommand {

	/**
	 * Creates the command.
	 *
	 * @param Runner             $runner  The runner.
	 * @param PortabilityGateway $gateway The door to the facade.
	 */
	public function __construct( private readonly Runner $runner, private readonly PortabilityGateway $gateway ) {
	}

	/**
	 * Stores a preview of the redirect rules of a source.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function preview_import( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects preview-import',
			$args,
			$assoc,
			array( 'provider', 'after' ),
			0,
			function ( Input $in, int $user ): Closure {
				$provider = $in->word( 'provider', Provider::ALL, null, true );
				$after    = $in->int( 'after', 0, 2147483647, 0 );

				return fn (): Answer => $this->gateway->call(
					'redirects preview-import',
					PortabilityAnswer::PREVIEW,
					fn ( Services $services ): array => $services->preview_import( $user, (string) $provider, Provider::SCOPE_REDIRECTS, array( 'after' => $after ) )
				);
			}
		);
	}

	/**
	 * Stores a preview of the redirect rules of a settings file.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function preview_file( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects preview-file',
			$args,
			$assoc,
			array( 'input', 'mode' ),
			0,
			function ( Input $in, int $user ): Closure {
				$in->word( 'input', array( '-' ), null, true );

				$mode = (string) $in->word( 'mode', Provider::MODES, Provider::KEEP );

				return fn (): Answer => $this->gateway->with_payload(
					'redirects preview-file',
					PortabilityAnswer::PREVIEW,
					Operation::KIND_SETTINGS,
					$user,
					Capacity::BUNDLE_BYTES,
					fn ( Services $services, string $bytes ): array => false === self::has_other_sections( $bytes ) ? $services->preview_bundle( $user, $bytes, $mode ) : self::refused_sections()
				);
			}
		);
	}

	/**
	 * Makes the settings file of the redirect rules alone.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function export( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects export',
			$args,
			$assoc,
			array( 'after' ),
			0,
			function ( Input $in, int $user ): Closure {
				$after = $in->int( 'after', 0, 2147483647, 0 );

				return fn (): Answer => $this->gateway->export(
					'redirects export',
					'json',
					'after',
					fn ( Services $services ): array => $services->export_bundle( $user, false, $after )
				);
			},
			true,
			true
		);
	}

	/**
	 * Keeps the rules of a CSV file, read from the standard input, as a private upload for a preview.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_upload( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects csv-upload',
			$args,
			$assoc,
			array( 'input', 'name' ),
			0,
			function ( Input $in, int $user ): Closure {
				$in->word( 'input', array( '-' ), null, true );

				$name = (string) $in->text( 'name', '/^[A-Za-z0-9._\- ]{1,80}$/D', 'stdin.csv' );

				return fn (): Answer => $this->gateway->with_payload(
					'redirects csv-upload',
					PortabilityAnswer::STORE,
					Operation::KIND_REDIRECTS,
					$user,
					Capacity::CSV_BYTES,
					fn ( Services $services, string $bytes ): array => $services->redirect_csv_upload( $user, $bytes, $name )
				);
			}
		);
	}

	/**
	 * Shows the waiting rule file upload (a read).
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_status( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects csv-status',
			$args,
			$assoc,
			array(),
			0,
			fn ( Input $in, int $user ): Closure => fn (): Answer => $this->gateway->call( 'redirects csv-status', PortabilityAnswer::READ, fn ( Services $services ): array => $services->redirect_csv_status( $user ) )
		);
	}

	/**
	 * Stores the preview of the first part of a stored rule file (the server owns every later part).
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_preview( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects csv-preview',
			$args,
			$assoc,
			array( 'upload' ),
			0,
			function ( Input $in, int $user ): Closure {
				$upload = $in->hex( 'upload', 32, true );

				return fn (): Answer => $this->gateway->call(
					'redirects csv-preview',
					PortabilityAnswer::PREVIEW,
					fn ( Services $services ): array => $services->redirect_csv_preview( $user, (string) $upload )
				);
			}
		);
	}

	/**
	 * Drops one stored rule file upload; it fails without --yes before the facade is asked.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_discard( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects csv-discard',
			$args,
			$assoc,
			array( 'upload', 'yes' ),
			0,
			function ( Input $in, int $user ): Closure {
				$upload = $in->hex( 'upload', 32, true );

				if ( ! $in->flag( 'yes' ) ) {
					$in->issue( 'yes', 'confirmation_required' );
				}

				return fn (): Answer => $this->gateway->call( 'redirects csv-discard', PortabilityAnswer::READ, fn ( Services $services ): array => $services->redirect_csv_discard( $user, (string) $upload ) );
			}
		);
	}

	/**
	 * Makes a CSV file of one page of the redirect rules (a read), in parts: "next" (after) is the cursor of the next file.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_export( array $args, array $assoc ): void {
		$this->runner->run(
			'redirects csv-export',
			$args,
			$assoc,
			array( 'after', 'limit' ),
			0,
			function ( Input $in, int $user ): Closure {
				$after = $in->int( 'after', 0, 2147483647, 0 );
				$limit = $in->int( 'limit', 1, 100, 100 );

				return fn (): Answer => $this->gateway->export(
					'redirects csv-export',
					'csv',
					'after',
					fn ( Services $services ): array => $services->redirect_csv_export( $user, $after, $limit )
				);
			},
			true,
			true
		);
	}

	/**
	 * Whether a settings file that can be read as JSON holds a section other than the redirects. A file that cannot be read gives false: the facade's own reader refuses it with
	 * its own word, which is the more exact one.
	 *
	 * @param string $bytes The bytes of the file.
	 */
	private static function has_other_sections( string $bytes ): bool {
		$text = str_starts_with( $bytes, "\xEF\xBB\xBF" ) ? substr( $bytes, 3 ) : $bytes;
		$data = json_decode( $text, true, 16 );

		if ( ! is_array( $data ) || ! is_array( $data['sections'] ?? null ) ) {
			return false;
		}

		return array( Bundle::SECTION_REDIRECTS ) !== array_keys( $data['sections'] );
	}

	/**
	 * The refusal of a file that has more than the redirects. It is an answer in the shape of the facade's, so that it is translated like one.
	 *
	 * @return array<string, mixed>
	 */
	private static function refused_sections(): array {
		return array(
			'status'  => 'refused',
			'code'    => Code::INVALID_REQUEST,
			'message' => 'This file holds sections other than the redirects. Use "import settings-preview" for a whole settings file.',
			'issues'  => array(
				array(
					'field' => 'input',
					'code'  => 'not_redirects_only',
				),
			),
		);
	}
}
