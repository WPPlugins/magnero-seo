<?php
/**
 * The validated list of ACF field mappings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * An immutable list of at most 32 mappings with unique aliases and keys. It is validated as a whole: one bad entry refuses the entire list.
 */
final class MappingSet {

	/**
	 * Mappings in their given order.
	 *
	 * @var list<Mapping>
	 */
	private array $mappings;

	/**
	 * Holds validated mappings.
	 *
	 * @param array<int, Mapping> $mappings Mappings.
	 *
	 * @phpstan-param list<Mapping> $mappings
	 */
	private function __construct( array $mappings ) {
		$this->mappings = $mappings;
	}

	/**
	 * The set without any mapping.
	 */
	public static function none(): self {
		return new self( array() );
	}

	/**
	 * Validates a stored or submitted list.
	 *
	 * @param mixed $raw Candidate list of mapping arrays.
	 *
	 * @throws MappingException With a fixed code when any part is not valid.
	 */
	public static function from_list( mixed $raw ): self {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			throw new MappingException( esc_html( Code::MAPPING_NOT_LIST ) );
		}

		if ( count( $raw ) > Limits::MAX_MAPPINGS ) {
			throw new MappingException( esc_html( Code::MAPPING_TOO_MANY ) );
		}

		$mappings = array();
		$aliases  = array();
		$keys     = array();

		foreach ( $raw as $item ) {
			$mapping = Mapping::from_array( $item );

			if ( isset( $aliases[ $mapping->alias() ] ) ) {
				throw new MappingException( esc_html( Code::MAPPING_ALIAS_DUPLICATE ) );
			}

			if ( isset( $keys[ $mapping->key() ] ) ) {
				throw new MappingException( esc_html( Code::MAPPING_KEY_DUPLICATE ) );
			}

			$aliases[ $mapping->alias() ] = true;
			$keys[ $mapping->key() ]      = true;
			$mappings[]                   = $mapping;
		}

		return new self( $mappings );
	}

	/**
	 * Number of mappings.
	 */
	public function count(): int {
		return count( $this->mappings );
	}

	/**
	 * Every mapping, in order.
	 *
	 * @return list<Mapping>
	 */
	public function all(): array {
		return $this->mappings;
	}

	/**
	 * The mappings whose scope holds the post type.
	 *
	 * @param string $post_type Post type of the post.
	 *
	 * @return list<Mapping>
	 */
	public function for_post_type( string $post_type ): array {
		return array_values(
			array_filter(
				$this->mappings,
				static fn ( Mapping $mapping ): bool => $mapping->applies_to( $post_type )
			)
		);
	}

	/**
	 * The storage form, which from_list() accepts again.
	 *
	 * @return list<array{alias: string, key: string, type: string, post_types: list<string>}>
	 */
	public function to_list(): array {
		return array_map(
			static fn ( Mapping $mapping ): array => $mapping->to_array(),
			$this->mappings
		);
	}
}
