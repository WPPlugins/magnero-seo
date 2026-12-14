<?php
/**
 * The stored ledger of operations: read, and changed only by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\Ledger;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;

/**
 * The one option that holds the ledger (a non-autoloaded, versioned JSON text). Every change is a compare-and-swap on the exact stored text (OptionDocuments):
 * the callback sees the fresh ledger and answers the new one, nothing (no change) or a refusal word, and runs again on the fresh text when another writer got
 * in between. A ledger of a newer version or a damaged one is never read and never replaced.
 */
final class LedgerStore {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REFUSED   = 'refused';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments $options Option documents.
	 * @param string          $option  Option name (from LinkEditNames).
	 */
	public function __construct( private readonly OptionDocuments $options, private readonly string $option ) {
	}

	/**
	 * The name of the option that holds the ledger (the fence of a write names it).
	 */
	public function option(): string {
		return $this->option;
	}

	/**
	 * The ledger as stored (fresh from the database), null when it is of a newer version or damaged.
	 */
	public function read(): ?Ledger {
		return Ledger::from_document( $this->options->read( $this->option ) );
	}

	/**
	 * What the stored ledger is (a Document constant).
	 */
	public function state(): string {
		return Document::decode( $this->options->read( $this->option ), Ledger::VERSION )['state'];
	}

	/**
	 * Changes the ledger.
	 *
	 * @param Closure $change Receives the fresh Ledger and returns the new Ledger, null for no change, or a Code word to refuse; it may run more than once, so it must have no effect of its own.
	 * @return array{status: string, ledger: Ledger|null, code: string} APPLIED (the new ledger), UNCHANGED (the current one), REFUSED (the word), CONFLICT (another writer kept winning) or BLOCKED (the stored ledger is not this build's to change).
	 *
	 * @phpstan-param Closure(Ledger): (Ledger|string|null) $change
	 */
	public function update( Closure $change ): array {
		$result  = null;
		$code    = '';
		$current = null;

		$status = $this->options->update(
			$this->option,
			static function ( ?string $raw ) use ( $change, &$result, &$code, &$current ): string|false|null {
				$ledger  = Ledger::from_document( $raw );
				$result  = null;
				$current = $ledger;

				if ( null === $ledger ) {
					$code = Code::LEDGER_BLOCKED;

					return false;
				}

				$next = $change( $ledger );

				if ( is_string( $next ) ) {
					$code = $next;

					return false;
				}

				if ( null === $next ) {
					return null;
				}

				$text = $next->to_document();

				if ( null === $text ) {
					$code = Code::LEDGER_FULL;

					return false;
				}

				$result = $next;

				return $text;
			}
		);

		if ( OptionDocuments::APPLIED === $status ) {
			return $this->answer( self::APPLIED, $result, '' );
		}

		if ( OptionDocuments::UNCHANGED === $status ) {
			return $this->answer( self::UNCHANGED, $current, '' );
		}

		if ( OptionDocuments::REFUSED === $status ) {
			return $this->answer( null === $current ? self::BLOCKED : self::REFUSED, $current, '' === $code ? Code::STORE_FAILED : $code );
		}

		return $this->answer( self::CONFLICT, null, Code::BUSY );
	}

	/**
	 * The answer of an update.
	 *
	 * @param string      $status One of the status constants.
	 * @param Ledger|null $ledger The ledger the answer is about.
	 * @param string      $code   A Code word, empty for none.
	 * @return array{status: string, ledger: Ledger|null, code: string}
	 */
	private function answer( string $status, ?Ledger $ledger, string $code ): array {
		return array(
			'status' => $status,
			'ledger' => $ledger,
			'code'   => $code,
		);
	}
}
