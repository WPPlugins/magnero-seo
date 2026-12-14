<?php
/**
 * The values a conversion wants to write and the losses it found, collected while a converter works.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\MetaSchema;

/**
 * A small collector the converters fill: wanted SEO fields, wanted focus values, wanted schema entries and the losses and notes. A field that already
 * has a blocking loss is never accepted afterwards (and a value that is accepted is removed again when a blocking loss for its field is added), so a
 * blocked field cannot end up in the plan whatever order the converter works in. The converter hands the result out as a Conversion.
 */
final class Draft {

	/**
	 * The SEO fields wanted: field => value, source key and source state.
	 *
	 * @var array<string, array{value: mixed, key: string, state: string}>
	 */
	private array $fields = array();

	/**
	 * The focus values wanted (primary, extra, cornerstone).
	 *
	 * @var array<string, array{value: mixed, key: string, state: string}>
	 */
	private array $focus = array();

	/**
	 * The schema entries wanted, each a plain entry array without an identifier (the planner gives one).
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $entries = array();

	/**
	 * The losses and notes, in the order they were found.
	 *
	 * @var list<Loss>
	 */
	private array $losses = array();

	/**
	 * Adds a loss or a note. A blocking loss for a field takes the wanted value of that field out again.
	 *
	 * @param string $code   A Code word of a loss.
	 * @param string $field  The field or key it is about, empty for the whole object.
	 * @param string $detail A short detail of plain characters.
	 */
	public function loss( string $code, string $field = '', string $detail = '' ): void {
		$loss           = new Loss( $code, substr( $field, 0, Loss::FIELD_MAX ), Loss::safe( $detail ) );
		$this->losses[] = $loss;

		if ( $loss->is_blocking() && '' !== $field ) {
			unset( $this->fields[ $field ], $this->focus[ $field ] );
		}
	}

	/**
	 * Whether a blocking loss was found for a field, or for the whole object.
	 *
	 * @param string $field The field, empty for the whole object.
	 */
	public function is_blocked( string $field = '' ): bool {
		foreach ( $this->losses as $loss ) {
			if ( $loss->is_blocking() && ( $loss->field === $field || '' === $loss->field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Wants a value for an SEO field. Refused (false) for a name that is not a field of the document or for a field that is blocked.
	 *
	 * @param string $field The field of the SEO document.
	 * @param mixed  $value The value to write (a text or a flag); null is not a value.
	 * @param string $key   The key of the source the value came from.
	 * @param string $state The source state letter.
	 */
	public function field( string $field, mixed $value, string $key, string $state ): bool {
		if ( null === $value || ! in_array( $field, MetaSchema::FIELDS, true ) || $this->is_blocked( $field ) ) {
			return false;
		}

		$this->fields[ $field ] = array(
			'value' => $value,
			'key'   => $key,
			'state' => $state,
		);

		return true;
	}

	/**
	 * Wants a value for a focus field ("primary", "extra", "cornerstone").
	 *
	 * @param string $field The focus field.
	 * @param mixed  $value The value.
	 * @param string $key   The key of the source the value came from.
	 * @param string $state The source state letter.
	 */
	public function focus( string $field, mixed $value, string $key, string $state ): bool {
		if ( ! in_array( $field, array( 'primary', 'extra', 'cornerstone' ), true ) || $this->is_blocked( $field ) ) {
			return false;
		}

		$this->focus[ $field ] = array(
			'value' => $value,
			'key'   => $key,
			'state' => $state,
		);

		return true;
	}

	/**
	 * Wants a typed schema entry.
	 *
	 * @param array<string, mixed> $entry The entry as a plain array (type, enabled, visibility, fields), no identifier.
	 */
	public function entry( array $entry ): void {
		$this->entries[] = $entry;
	}

	/**
	 * The result.
	 */
	public function done(): Conversion {
		return new Conversion( $this->fields, $this->focus, $this->entries, $this->losses );
	}
}
