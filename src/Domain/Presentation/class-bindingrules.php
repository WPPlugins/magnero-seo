<?php
/**
 * Which block attribute may show which field, and nothing else.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * The closed matrix of the block bindings source: for each block that the product supports, the attributes that may be bound and the kind of value each one takes. A text field
 * may only be bound to a text attribute (the content of a paragraph, a heading or a list item, the text of a button, the alt text, the title or the caption of an image) and an
 * address field only to an address attribute (the url of an image, a button or a navigation link). Anything else is not compatible: an unknown block, an attribute that is not
 * listed, a text field on an address attribute and an address field on a text attribute all fail closed, which means the source gives no value for them (the block keeps its own
 * content) and never a value of the wrong kind. The matrix is the intersection of what the product wants to offer and what core lets a source bind (core lists its own supported
 * attributes and calls a source only for those), so listing more here never widens what core does; it is written out here and not read from core, so that what a field can be bound to
 * does not change with another plugin's filter.
 *
 * The arguments of a binding are one closed object: {"field": "<name>"} and nothing else. Any other key, a field that is not in Fields and a value that is not a text are refused, so
 * there is no arbitrary field key and no object argument that could disagree with the block's own context. Pure.
 */
final class BindingRules {

	/**
	 * The name of the source, as it is registered and as a block names it in its bindings.
	 */
	public const SOURCE = 'magnero-seo/seo';

	/**
	 * The blocks, their attributes that may be bound and the kind of value each takes.
	 */
	public const BLOCKS = array(
		'core/paragraph'          => array( 'content' => Fields::TEXT ),
		'core/heading'            => array( 'content' => Fields::TEXT ),
		'core/list-item'          => array( 'content' => Fields::TEXT ),
		'core/image'              => array(
			'url'     => Fields::URL,
			'alt'     => Fields::TEXT,
			'title'   => Fields::TEXT,
			'caption' => Fields::TEXT,
		),
		'core/button'             => array(
			'url'  => Fields::URL,
			'text' => Fields::TEXT,
		),
		'core/navigation-link'    => array( 'url' => Fields::URL ),
		'core/navigation-submenu' => array( 'url' => Fields::URL ),
	);

	/**
	 * The kind of value that an attribute of a block takes, null when the block or the attribute is not one of the matrix.
	 *
	 * @param string $block     The block name.
	 * @param string $attribute The attribute name.
	 */
	public static function attribute_kind( string $block, string $attribute ): ?string {
		return self::BLOCKS[ $block ][ $attribute ] ?? null;
	}

	/**
	 * Whether a field may be bound to an attribute of a block: both are listed and the kind of value of the field is the kind the attribute takes.
	 *
	 * @param string $field     The name of the field.
	 * @param string $block     The block name.
	 * @param string $attribute The attribute name.
	 */
	public static function compatible( string $field, string $block, string $attribute ): bool {
		$kind = self::attribute_kind( $block, $attribute );

		return null !== $kind && Fields::kind( $field ) === $kind;
	}

	/**
	 * The fields that may be bound to an attribute of a block, in the order of Fields; empty for a block or an attribute that is not in the matrix.
	 *
	 * @param string $block     The block name.
	 * @param string $attribute The attribute name.
	 * @return list<string>
	 */
	public static function fields_for( string $block, string $attribute ): array {
		$fields = array();

		foreach ( Fields::names() as $field ) {
			if ( self::compatible( $field, $block, $attribute ) ) {
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * The field a binding names, or null when its arguments are not exactly {"field": "<name of a field>"}.
	 *
	 * @param mixed $args The arguments of the binding as the block holds them.
	 */
	public static function field_of( mixed $args ): ?string {
		if ( ! is_array( $args ) || array( 'field' ) !== array_keys( $args ) || ! is_string( $args['field'] ) ) {
			return null;
		}

		return null === Fields::kind( $args['field'] ) ? null : $args['field'];
	}
}
