<?php
/**
 * What a converter made of the stored values of one source object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * The SEO fields, the focus values and the typed schema entries a source object converts to, each with the key and the state of the source value it
 * came from, and every loss and note of the conversion. Immutable. It holds plain data only: converting is declarative, so no callback of the source, no
 * hook, no unserialized object and no WordPress function takes part.
 */
final class Conversion {

	/**
	 * Creates the conversion; Draft::done() is the way in.
	 *
	 * @param array<string, array{value: mixed, key: string, state: string}> $fields  The SEO fields.
	 * @param array<string, array{value: mixed, key: string, state: string}> $focus   The focus values.
	 * @param list<array<string, mixed>>                                     $entries The typed schema entries (no identifiers).
	 * @param array<int, Loss>                                               $losses  The losses and notes.
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	public function __construct(
		public readonly array $fields,
		public readonly array $focus,
		public readonly array $entries,
		public readonly array $losses,
	) {
	}

	/**
	 * Whether the source object holds anything that converts to something.
	 */
	public function has_values(): bool {
		return array() !== $this->fields || array() !== $this->focus || array() !== $this->entries;
	}

	/**
	 * The keys of the source that supplied the values of a group of fields.
	 *
	 * @param array<string, array{value: mixed, key: string, state: string}> $group One of the field groups.
	 * @return list<string>
	 */
	public static function keys_of( array $group ): array {
		$keys = array();

		foreach ( $group as $entry ) {
			if ( '' !== $entry['key'] ) {
				$keys[] = $entry['key'];
			}
		}

		return array_values( array_unique( $keys ) );
	}
}
