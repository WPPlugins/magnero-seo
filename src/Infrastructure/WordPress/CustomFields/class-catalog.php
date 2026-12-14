<?php
/**
 * The registered ACF fields a person may map to a template variable, as plain facts for the admin screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CustomFields;

use Closure;
use MagneroSEO\Domain\CustomFields\Limits;
use MagneroSEO\Domain\CustomFields\Mapping;
use MagneroSEO\Domain\Text;
use Throwable;

/**
 * Lists the TOP LEVEL fields of the registered field groups whose type a mapping takes (text, textarea, wysiwyg, relationship): the key, a label, the type and the title of
 * the group, from the DEFINITIONS that ACF keeps (acf_get_field_groups() and acf_get_fields()). It never reads the value of a field of a post, an option or a user, never reads a post
 * at all, and gives only what the admin screen needs to offer a choice. The lists are bounded (at most Limits::MAX_GROUPS groups, Limits::MAX_FIELDS fields of a group and
 * MAX_FIELDS fields in all; more is said as "truncated", never cut silently), a group that is not active or not well formed is left out, and a field that is not a top level field of one of the
 * four types, or whose key is not a key a mapping takes, is not offered. When ACF is not there the answer says so and holds no field.
 *
 * Nothing is kept between two calls and nothing is written. The two seams are injected so that a test counts every call and no function of ACF is needed.
 */
final class Catalog {

	/**
	 * The most characters of a label or a title that is offered.
	 */
	private const LABEL_MAX = 100;

	/**
	 * The two ACF functions the catalog may call, by name.
	 *
	 * @var array<int, string>
	 */
	private const DEFINITION_FUNCTIONS = array( 'acf_get_field_groups', 'acf_get_fields' );

	/**
	 * The most fields the screen is given in all.
	 */
	public const MAX_LISTED = Limits::MAX_FIELDS;

	/**
	 * Availability seam.
	 *
	 * @var Closure
	 */
	private Closure $available;

	/**
	 * Field groups seam.
	 *
	 * @var Closure
	 */
	private Closure $groups;

	/**
	 * Fields of a group seam.
	 *
	 * @var Closure
	 */
	private Closure $fields;

	/**
	 * Holds the seams.
	 *
	 * @param Closure $available fn(): bool, whether the ACF functions of the catalog exist.
	 * @param Closure $groups    fn(): mixed, the registered field groups.
	 * @param Closure $fields    fn(string $group_key): mixed, the top level field definitions of a group.
	 */
	public function __construct( Closure $available, Closure $groups, Closure $fields ) {
		$this->available = $available;
		$this->groups    = $groups;
		$this->fields    = $fields;
	}

	/**
	 * The catalog over the installed ACF: the two documented definition functions, nothing else.
	 */
	public static function wordpress(): self {
		// The two functions are looked up at call time and called by name, like the functions of the reader's API: a missing one answers false.
		return new self(
			static fn (): bool => function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ),
			static fn (): mixed => self::acf( 'acf_get_field_groups', array() ),
			static fn ( string $group_key ): mixed => self::acf( 'acf_get_fields', array( $group_key ) )
		);
	}

	/**
	 * Calls one of the two definition functions of ACF. Any other name, or a function that does not exist, answers false.
	 *
	 * @param string            $function_name Name out of DEFINITION_FUNCTIONS.
	 * @param array<int, mixed> $arguments     Arguments of the call.
	 */
	private static function acf( string $function_name, array $arguments ): mixed {
		if ( ! in_array( $function_name, self::DEFINITION_FUNCTIONS, true ) || ! function_exists( $function_name ) ) {
			return false;
		}

		return call_user_func_array( $function_name, $arguments );
	}

	/**
	 * Whether the ACF functions of the catalog exist.
	 */
	public function available(): bool {
		return true === ( $this->available )();
	}

	/**
	 * The fields a mapping may name.
	 *
	 * @return array{available: bool, fields: list<array{key: string, label: string, type: string, group: string}>, truncated: bool}
	 */
	public function fields(): array {
		if ( ! $this->available() ) {
			return array(
				'available' => false,
				'fields'    => array(),
				'truncated' => false,
			);
		}

		try {
			return $this->listed();
		} catch ( Throwable ) {
			return array(
				'available' => true,
				'fields'    => array(),
				'truncated' => true,
			);
		}
	}

	/**
	 * Reads the definitions.
	 *
	 * @return array{available: bool, fields: list<array{key: string, label: string, type: string, group: string}>, truncated: bool}
	 */
	private function listed(): array {
		$groups = ( $this->groups )();

		if ( ! is_array( $groups ) || ! array_is_list( $groups ) ) {
			return array(
				'available' => true,
				'fields'    => array(),
				'truncated' => true,
			);
		}

		$truncated = count( $groups ) > Limits::MAX_GROUPS;
		$listed    = array();
		$seen      = array();

		foreach ( array_slice( $groups, 0, Limits::MAX_GROUPS ) as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['key'] ) || ! is_string( $group['key'] ) || '' === $group['key'] || ( array_key_exists( 'active', $group ) && true !== $group['active'] ) ) {
				continue;
			}

			$fields = ( $this->fields )( $group['key'] );

			if ( ! is_array( $fields ) || ! array_is_list( $fields ) ) {
				continue;
			}

			if ( count( $fields ) > Limits::MAX_FIELDS ) {
				$truncated = true;
			}

			$title = self::label( $group['title'] ?? '' );

			foreach ( array_slice( $fields, 0, Limits::MAX_FIELDS ) as $field ) {
				if ( ! is_array( $field ) || ! isset( $field['key'], $field['type'] ) || ! is_string( $field['key'] ) || ! is_string( $field['type'] ) ) {
					continue;
				}

				if ( ! in_array( $field['type'], Mapping::TYPES, true ) || 1 !== preg_match( '/^field_[A-Za-z0-9_]+$/D', $field['key'] ) || strlen( $field['key'] ) > Limits::MAX_KEY || isset( $seen[ $field['key'] ] ) ) {
					continue;
				}

				if ( count( $listed ) >= self::MAX_LISTED ) {
					$truncated = true;

					break 2;
				}

				$label = self::label( $field['label'] ?? '' );

				$seen[ $field['key'] ] = true;
				$listed[]              = array(
					'key'   => $field['key'],
					'label' => '' !== $label ? $label : $field['key'],
					'type'  => $field['type'],
					'group' => $title,
				);
			}
		}

		return array(
			'available' => true,
			'fields'    => $listed,
			'truncated' => $truncated,
		);
	}

	/**
	 * A label as plain, bounded text: markup removed, UTF-8 safe, never longer than LABEL_MAX characters.
	 *
	 * @param mixed $raw The label as the definition has it.
	 */
	private static function label( mixed $raw ): string {
		if ( ! is_string( $raw ) || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return '';
		}

		return Text::truncate( Text::from_html( $raw ), self::LABEL_MAX );
	}
}
