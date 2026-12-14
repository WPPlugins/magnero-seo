<?php
/**
 * One validated ACF field mapping.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

use MagneroSEO\Domain\Schema\Advanced\Tokens;
use MagneroSEO\Domain\TemplateEngine;

/**
 * An immutable mapping of one registered ACF field of a post to a fixed alias. Pure: it never calls WordPress.
 */
final class Mapping {

	public const TYPES = array( 'text', 'textarea', 'wysiwyg', 'relationship' );

	private const ALIAS_PATTERN     = '/^[a-z][a-z0-9_]*$/D';
	private const KEY_PATTERN       = '/^field_[A-Za-z0-9_]+$/D';
	private const POST_TYPE_PATTERN = '/^[a-z0-9_-]{1,20}$/D';
	private const SHAPE             = array( 'alias', 'key', 'post_types', 'type' );

	/**
	 * Alias used as the variable name.
	 *
	 * @var string
	 */
	private string $alias;

	/**
	 * ACF field key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Allowed field type.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * Post types the mapping applies to.
	 *
	 * @var list<string>
	 */
	private array $post_types;

	/**
	 * Holds already validated parts.
	 *
	 * @param string             $alias      Alias.
	 * @param string             $key        Field key.
	 * @param string             $type       Field type.
	 * @param array<int, string> $post_types Post types.
	 *
	 * @phpstan-param list<string> $post_types
	 */
	private function __construct( string $alias, string $key, string $type, array $post_types ) {
		$this->alias      = $alias;
		$this->key        = $key;
		$this->type       = $type;
		$this->post_types = $post_types;
	}

	/**
	 * Validates a stored or submitted mapping. The shape is exact: four keys, nothing more.
	 *
	 * @param mixed $raw Candidate mapping.
	 *
	 * @throws MappingException With a fixed code when the candidate is not valid.
	 */
	public static function from_array( mixed $raw ): self {
		if ( ! is_array( $raw ) ) {
			throw new MappingException( esc_html( Code::MAPPING_SHAPE ) );
		}

		$names = array_keys( $raw );
		sort( $names );

		if ( self::SHAPE !== $names ) {
			throw new MappingException( esc_html( Code::MAPPING_SHAPE ) );
		}

		$alias = $raw['alias'];
		$key   = $raw['key'];
		$type  = $raw['type'];

		if ( ! is_string( $alias ) || strlen( $alias ) > Limits::MAX_ALIAS || 1 !== preg_match( self::ALIAS_PATTERN, $alias ) ) {
			throw new MappingException( esc_html( Code::MAPPING_ALIAS ) );
		}

		if ( in_array( $alias, TemplateEngine::TOKENS, true ) || in_array( $alias, Tokens::NAMES, true ) ) {
			throw new MappingException( esc_html( Code::MAPPING_ALIAS_RESERVED ) );
		}

		if ( ! is_string( $key ) || strlen( $key ) > Limits::MAX_KEY || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new MappingException( esc_html( Code::MAPPING_KEY ) );
		}

		if ( ! is_string( $type ) || ! in_array( $type, self::TYPES, true ) ) {
			throw new MappingException( esc_html( Code::MAPPING_TYPE ) );
		}

		return new self( $alias, $key, $type, self::validate_post_types( $raw['post_types'] ) );
	}

	/**
	 * Alias used as the variable name.
	 */
	public function alias(): string {
		return $this->alias;
	}

	/**
	 * ACF field key.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * Allowed field type.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Post types the mapping applies to.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		return $this->post_types;
	}

	/**
	 * Whether the mapping applies to the post type.
	 *
	 * @param string $post_type Post type of the post.
	 */
	public function applies_to( string $post_type ): bool {
		return in_array( $post_type, $this->post_types, true );
	}

	/**
	 * The storage form, which from_array() accepts again.
	 *
	 * @return array{alias: string, key: string, type: string, post_types: list<string>}
	 */
	public function to_array(): array {
		return array(
			'alias'      => $this->alias,
			'key'        => $this->key,
			'type'       => $this->type,
			'post_types' => $this->post_types,
		);
	}

	/**
	 * Validates the explicit post type scope: a non empty list of distinct post type names.
	 *
	 * @param mixed $raw Candidate list.
	 *
	 * @return list<string>
	 *
	 * @throws MappingException When the list is not valid.
	 */
	private static function validate_post_types( mixed $raw ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw || count( $raw ) > Limits::MAX_POST_TYPES ) {
			throw new MappingException( esc_html( Code::MAPPING_POST_TYPES ) );
		}

		$types = array();

		foreach ( $raw as $post_type ) {
			if ( ! is_string( $post_type ) || 1 !== preg_match( self::POST_TYPE_PATTERN, $post_type ) || in_array( $post_type, $types, true ) ) {
				throw new MappingException( esc_html( Code::MAPPING_POST_TYPES ) );
			}

			$types[] = $post_type;
		}

		return $types;
	}
}
