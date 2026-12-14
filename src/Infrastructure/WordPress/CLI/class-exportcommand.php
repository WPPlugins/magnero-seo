<?php
/**
 * The export commands: the settings file and the CSV file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Input;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * Both files are made by the facade (Portability\Services::export_bundle() and csv_export()), the files the Data screen and the MCP tools give, with their own rights (the
 * security right for the settings file, the editing right for the CSV file), their own bounds and their own list of what was skipped. Nothing on the site is changed and no
 * journal is made: an export is a read.
 *
 * The file is the payload of the answer. By default it is in the JSON document (data.content, the exact bytes); with --raw only the bytes of the file are printed on the
 * output stream, so that a redirect to a file is the file itself, and the status, the cursor and the warnings go to the error stream. A file that is made in parts (the
 * settings file continues with the redirect rules, the CSV file with the next objects) gives the cursor of the next one in "next" and the flag that takes it is in the help.
 * The CSV cells are escaped by the shared codec of the product (Csv::escape inside the facade), so the file imports back exactly.
 */
final class ExportCommand {

	/**
	 * Creates the command.
	 *
	 * @param Runner             $runner  The runner.
	 * @param PortabilityGateway $gateway The door to the facade.
	 */
	public function __construct( private readonly Runner $runner, private readonly PortabilityGateway $gateway ) {
	}

	/**
	 * Makes the settings file (the first file has the documents and the first redirect rules; --continue-after gives the next file of redirect rules).
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function settings( array $args, array $assoc ): void {
		$this->runner->run(
			'export settings',
			$args,
			$assoc,
			array( 'continue-after' ),
			0,
			function ( Input $in, int $user ): Closure {
				$continuing = $in->has( 'continue-after' );
				$after      = $in->int( 'continue-after', 1, 2147483647, 0 );

				return fn (): Answer => $this->gateway->export(
					'export settings',
					'json',
					'continue_after',
					fn ( Services $services ): array => $services->export_bundle( $user, ! $continuing, $after )
				);
			},
			true,
			true
		);
	}

	/**
	 * Makes a CSV file of the SEO fields of a part of the site.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv( array $args, array $assoc ): void {
		$this->runner->run(
			'export csv',
			$args,
			$assoc,
			array( 'type', 'taxonomy', 'after', 'limit' ),
			0,
			function ( Input $in, int $user ): Closure {
				$type     = $in->word( 'type', array( Item::OBJECT_POST, Item::OBJECT_TERM ), null, true );
				$taxonomy = $in->slug( 'taxonomy' );
				$after    = $in->int( 'after', 0, 2147483647, 0 );
				$limit    = $in->int( 'limit', 1, Capacity::CSV_ROWS, 100 );

				if ( Item::OBJECT_TERM === $type && ! $in->has( 'taxonomy' ) ) {
					$in->issue( 'taxonomy', 'missing' );
				}

				if ( Item::OBJECT_POST === $type && $in->has( 'taxonomy' ) ) {
					$in->issue( 'taxonomy', 'not_for_type' );
				}

				return fn (): Answer => $this->gateway->export(
					'export csv',
					'csv',
					'after',
					fn ( Services $services ): array => $services->csv_export( $user, (string) $type, $taxonomy ?? '', $after, $limit )
				);
			},
			true,
			true
		);
	}
}
