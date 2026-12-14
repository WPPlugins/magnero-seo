<?php
/**
 * The stored history of finished operations: read, and changed only by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\History;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;

/**
 * The one option that holds the history (a non-autoloaded, versioned JSON text). Recording is best effort and never fails an operation: a history of
 * a newer version or a damaged one is not read and not replaced, and a write that loses the race too often is reported as false.
 */
final class HistoryStore {

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments $options Option documents.
	 */
	public function __construct( private readonly OptionDocuments $options ) {
	}

	/**
	 * The history as stored, an empty one when nothing is stored, null when it is of a newer version or damaged.
	 */
	public function read(): ?History {
		return History::from_document( $this->options->read( Names::OPTION_HISTORY ) );
	}

	/**
	 * Records the final state of an operation.
	 *
	 * @param Operation $operation The operation.
	 * @param int       $now       Unix time.
	 * @return bool Whether the entry is stored.
	 */
	public function record( Operation $operation, int $now ): bool {
		$status = $this->options->update(
			Names::OPTION_HISTORY,
			static function ( ?string $raw ) use ( $operation, $now ): string|false {
				$history = History::from_document( $raw );

				if ( null === $history ) {
					return false;
				}

				$text = $history->with( $operation, $now )->to_document();

				return null === $text ? false : $text;
			}
		);

		return OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status;
	}
}
