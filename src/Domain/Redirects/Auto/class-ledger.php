<?php
/**
 * The original-path ledger of one object: which redirects the plugin made for it, and what each one pointed at when it was made.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects\Auto;

use MagneroSEO\Domain\Redirects\Rule;

/**
 * What the plugin remembers about the addresses an object (a post, a page, a term) had: one entry for every address it left that got a redirect, with the
 * id of the rule it made and the address that rule pointed at. A pure value: no WordPress call. The adapter keeps it as one small canonical JSON text in
 * the meta of the object.
 *
 * The ledger is what makes the automatic redirects safe to repeat. Without it an object renamed twice would leave a chain (old to middle to new) and a
 * rename back would leave a loop. With it the plugin knows exactly which rules are its own for this object: it points every one of them at the newest
 * address (no chain), removes the one that sits at the address the object has come back to (no loop), and never touches a rule it did not make or that the
 * owner changed since (the adapter compares the rule with the entry before it acts on it).
 *
 * Entries: source (the canonical address the object left, in the form of a rule source), rule (the id of the rule made for it) and target (the address
 * that rule points at, in the form of a rule source). At most MAX_ENTRIES; the oldest entry is dropped when a new one would be the 21st, which only
 * means that the plugin stops following that old rule (it stays as it is).
 *
 * The text is strict: exactly the keys version and origins, version exactly VERSION, origins a list of at most MAX_ENTRIES entries with exactly the keys
 * source, rule and target, canonical addresses, a positive rule id, no source twice, and the text must be what encode() writes for the same document. A text
 * of a newer version is "newer" and one that is anything else is "invalid"; neither is ever repaired or overwritten (the adapter refuses to act on the
 * object), so a corrupt ledger can never make the plugin guess.
 */
final class Ledger {

	/**
	 * The format of the text.
	 */
	public const VERSION = 1;

	/**
	 * The most entries a ledger holds.
	 */
	public const MAX_ENTRIES = 20;

	public const STATE_ABSENT  = 'absent';
	public const STATE_CURRENT = 'current';
	public const STATE_NEWER   = 'newer';
	public const STATE_INVALID = 'invalid';

	/**
	 * The most bytes of a stored ledger text that is looked at (the adapter reads no more of the row either).
	 */
	public const MAX_BYTES = 8192;

	/**
	 * Creates a ledger from valid entries; use read(), with() and without().
	 *
	 * @param list<array{source: string, rule: int, target: string}> $entries The entries, oldest first.
	 */
	private function __construct( private readonly array $entries ) {
	}

	/**
	 * A ledger without entries.
	 */
	public static function none(): self {
		return new self( array() );
	}

	/**
	 * Reads a stored text.
	 *
	 * @param mixed $raw The stored meta value: an empty text or null when nothing is stored.
	 * @return array{state: string, ledger: self|null} The ledger is set for the states absent (an empty one) and current.
	 */
	public static function read( mixed $raw ): array {
		if ( null === $raw || '' === $raw || false === $raw ) {
			return array(
				'state'  => self::STATE_ABSENT,
				'ledger' => self::none(),
			);
		}

		$invalid = array(
			'state'  => self::STATE_INVALID,
			'ledger' => null,
		);

		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			return $invalid;
		}

		$document = json_decode( $raw, true, 8 );

		if ( ! is_array( $document ) || ! is_int( $document['version'] ?? null ) || $document['version'] < 1 ) {
			return $invalid;
		}

		if ( $document['version'] > self::VERSION ) {
			return array(
				'state'  => self::STATE_NEWER,
				'ledger' => null,
			);
		}

		if ( array( 'version', 'origins' ) !== array_keys( $document ) || ! is_array( $document['origins'] ) || ! array_is_list( $document['origins'] ) || count( $document['origins'] ) > self::MAX_ENTRIES ) {
			return $invalid;
		}

		$entries = array();
		$seen    = array();

		foreach ( $document['origins'] as $entry ) {
			if ( ! is_array( $entry ) || array( 'source', 'rule', 'target' ) !== array_keys( $entry ) || ! is_string( $entry['source'] ) || ! is_int( $entry['rule'] ) || $entry['rule'] < 1 || ! is_string( $entry['target'] ) ) {
				return $invalid;
			}

			if ( Rule::normalize_source( $entry['source'] ) !== $entry['source'] || Rule::normalize_source( $entry['target'] ) !== $entry['target'] || isset( $seen[ $entry['source'] ] ) ) {
				return $invalid;
			}

			$seen[ $entry['source'] ] = true;
			$entries[]                = array(
				'source' => $entry['source'],
				'rule'   => $entry['rule'],
				'target' => $entry['target'],
			);
		}

		$ledger = new self( $entries );

		// Canonical text only: what is stored must be what this class writes for the same entries.
		return $ledger->encode() === $raw ? array(
			'state'  => self::STATE_CURRENT,
			'ledger' => $ledger,
		) : $invalid;
	}

	/**
	 * The entries, oldest first.
	 *
	 * @return list<array{source: string, rule: int, target: string}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Whether the ledger has no entry.
	 */
	public function is_empty(): bool {
		return array() === $this->entries;
	}

	/**
	 * The entry of an address, or null.
	 *
	 * @param string $source The canonical address that was left.
	 * @return array{source: string, rule: int, target: string}|null
	 */
	public function find( string $source ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( $entry['source'] === $source ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * A ledger with an entry added, or replaced when the address already has one (it keeps its place). The oldest entry is dropped when there would
	 * be more than MAX_ENTRIES.
	 *
	 * @param string $source The canonical address that was left.
	 * @param int    $rule   The id of the rule made for it, from 1.
	 * @param string $target The canonical address the rule points at.
	 */
	public function with( string $source, int $rule, string $target ): self {
		$entry   = array(
			'source' => $source,
			'rule'   => $rule,
			'target' => $target,
		);
		$entries = array();
		$placed  = false;

		foreach ( $this->entries as $existing ) {
			if ( $existing['source'] === $source ) {
				$entries[] = $entry;
				$placed    = true;
				continue;
			}

			$entries[] = $existing;
		}

		if ( ! $placed ) {
			$entries[] = $entry;
		}

		return new self( array_values( array_slice( $entries, -self::MAX_ENTRIES ) ) );
	}

	/**
	 * A ledger without the entry of an address.
	 *
	 * @param string $source The canonical address.
	 */
	public function without( string $source ): self {
		return new self(
			array_values(
				array_filter(
					$this->entries,
					static fn ( array $entry ): bool => $entry['source'] !== $source
				)
			)
		);
	}

	/**
	 * The canonical text of the ledger: the document in a fixed key order, without escaped slashes or unicode.
	 */
	public function encode(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP writer of the domain (no WordPress call there); wp_json_encode() retries a failed encoding on a sanitised copy, which would store something other than what was given, while the entries here are ASCII addresses and integers that cannot fail.
		$text = json_encode(
			array(
				'version' => self::VERSION,
				'origins' => $this->entries,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		return is_string( $text ) ? $text : '';
	}
}
