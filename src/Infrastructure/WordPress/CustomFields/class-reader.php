<?php
/**
 * Typed reader of mapped ACF fields.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CustomFields;

use MagneroSEO\Domain\CustomFields\Code;
use MagneroSEO\Domain\CustomFields\Limits;
use MagneroSEO\Domain\CustomFields\Mapping;
use MagneroSEO\Domain\CustomFields\MappingSet;
use MagneroSEO\Domain\CustomFields\Result;
use MagneroSEO\Domain\CustomFields\Values;
use MagneroSEO\Domain\Text;
use Throwable;

/**
 * Reads the mapped fields of one published (or publicly closed bbPress topic), public post that the community does not keep from an anonymous visitor. The order is fixed and every gate comes before any value read: the post, its scope, the
 * availability of ACF, the applicable active groups, the definition of the field and only then its raw value. A refused or absent case never reaches a
 * value. There is no fallback to general meta, to shortcodes or to field callbacks, and nothing is cached between calls.
 */
final class Reader {

	/**
	 * The narrow API.
	 *
	 * @var Api
	 */
	private Api $api;

	/**
	 * Holds the API.
	 *
	 * @param Api $api Narrow WordPress and ACF API.
	 */
	public function __construct( Api $api ) {
		$this->api = $api;
	}

	/**
	 * Reads the mapped fields of a post.
	 *
	 * @param MappingSet $mappings Validated mappings.
	 * @param int        $post_id  Post id.
	 */
	public function read( MappingSet $mappings, int $post_id ): Result {
		if ( 0 === $mappings->count() ) {
			return Result::refused( array(), Code::OK );
		}

		$all = array_map( static fn ( Mapping $mapping ): string => $mapping->alias(), $mappings->all() );

		if ( $post_id < 1 ) {
			return Result::refused( $all, Code::POST_INVALID );
		}

		try {
			$blog = $this->api->blog_id();

			if ( $blog < 1 ) {
				return Result::refused( $all, Code::API_ERROR );
			}

			$post = $this->api->post( $post_id );

			if ( null === $post ) {
				return Result::refused( $all, Code::POST_INVALID );
			}

			if ( ! $this->is_public( $post ) ) {
				return Result::refused( $all, Code::POST_NOT_PUBLIC );
			}

			$result = $this->read_scoped( $mappings, $post_id, $post['type'] );

			if ( $this->api->blog_id() !== $blog ) {
				return Result::refused( $all, Code::BLOG_MISMATCH );
			}

			return $result;
		} catch ( Throwable $failure ) {
			return Result::refused( $all, Code::API_ERROR );
		}
	}

	/**
	 * Reads the mappings in scope of the post type. The others are refused without any ACF call.
	 *
	 * @param MappingSet $mappings  Validated mappings.
	 * @param int        $post_id   Post id of a public published post.
	 * @param string     $post_type Its post type.
	 */
	private function read_scoped( MappingSet $mappings, int $post_id, string $post_type ): Result {
		$codes   = array();
		$applies = array();

		foreach ( $mappings->all() as $mapping ) {
			if ( $mapping->applies_to( $post_type ) ) {
				$applies[] = $mapping;
			} else {
				$codes[ $mapping->alias() ] = Code::OUT_OF_SCOPE;
			}
		}

		if ( array() === $applies ) {
			return Result::of( Values::none(), $codes );
		}

		if ( ! $this->api->available() ) {
			return $this->all_refused( $mappings, $codes, $applies, Code::ACF_UNAVAILABLE );
		}

		$index = $this->index( $post_id );

		if ( null === $index ) {
			return $this->all_refused( $mappings, $codes, $applies, Code::GROUPS_INVALID );
		}

		$values = array();

		foreach ( $applies as $mapping ) {
			try {
				$read = $this->read_one( $mapping, $post_id, $index );
			} catch ( Throwable $failure ) {
				$read = self::refusal( Code::API_ERROR );
			}

			$codes[ $mapping->alias() ] = $read['code'];

			if ( Code::OK === $read['code'] ) {
				$values[ $mapping->alias() ] = $read['text'];
			}
		}

		return Result::of( Values::from_map( $values ), $this->in_order( $mappings, $codes ) );
	}

	/**
	 * Every mapping refused: those in scope with the code, the others as already decided.
	 *
	 * @param MappingSet            $mappings Validated mappings.
	 * @param array<string, string> $codes    Codes decided so far.
	 * @param array<int, Mapping>   $applies  Mappings in scope.
	 * @param string                $code     Refusal code of the mappings in scope.
	 *
	 * @phpstan-param list<Mapping> $applies
	 */
	private function all_refused( MappingSet $mappings, array $codes, array $applies, string $code ): Result {
		foreach ( $applies as $mapping ) {
			$codes[ $mapping->alias() ] = $code;
		}

		return Result::of( Values::none(), $this->in_order( $mappings, $codes ) );
	}

	/**
	 * The codes in the order of the mappings.
	 *
	 * @param MappingSet            $mappings Validated mappings.
	 * @param array<string, string> $codes    Codes by alias.
	 *
	 * @return array<string, string>
	 */
	private function in_order( MappingSet $mappings, array $codes ): array {
		$ordered = array();

		foreach ( $mappings->all() as $mapping ) {
			$ordered[ $mapping->alias() ] = $codes[ $mapping->alias() ];
		}

		return $ordered;
	}

	/**
	 * Builds the index of the top level fields of the applicable, active groups: key to the group key and type. Any malformed group, field or a key that
	 * two groups declare differently refuses the whole index. Definitions only: no value is read here.
	 *
	 * @param int $post_id Post id.
	 *
	 * @return array<string, array{group: string, id: int, type: string}>|null
	 */
	private function index( int $post_id ): ?array {
		$groups = $this->api->groups( $post_id );

		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || count( $groups ) > Limits::MAX_GROUPS ) {
			return null;
		}

		$index = array();

		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['key'], $group['active'] ) || ! is_string( $group['key'] ) || '' === $group['key'] || ! is_bool( $group['active'] ) ) {
				return null;
			}

			if ( ! $group['active'] ) {
				continue;
			}

			// A persisted group carries its post ID next to its key; a local one has none. A present ID must be a plain integer.
			if ( array_key_exists( 'ID', $group ) && ( ! is_int( $group['ID'] ) || $group['ID'] < 0 ) ) {
				return null;
			}

			$group_id = (int) ( $group['ID'] ?? 0 );

			$fields = $this->api->group_fields( $group['key'] );

			if ( ! is_array( $fields ) || ! array_is_list( $fields ) || count( $fields ) > Limits::MAX_FIELDS ) {
				return null;
			}

			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) || ! isset( $field['key'], $field['type'] ) || ! is_string( $field['key'] ) || ! is_string( $field['type'] ) ) {
					return null;
				}

				$entry = array(
					'group' => $group['key'],
					'id'    => $group_id,
					'type'  => $field['type'],
				);

				if ( isset( $index[ $field['key'] ] ) && $index[ $field['key'] ] !== $entry ) {
					return null;
				}

				$index[ $field['key'] ] = $entry;
			}
		}

		return $index;
	}

	/**
	 * Reads one mapping: its plain text value, or the fixed refusal code. The value is read only after the field is in an applicable group and the
	 * definition matches the mapped key and type and names that group as its parent.
	 *
	 * @param Mapping                                                    $mapping Mapping in scope.
	 * @param int                                                        $post_id Post id.
	 * @param array<string, array{group: string, id: int, type: string}> $index   Applicable top level fields.
	 *
	 * @return array{code: string, text: string}
	 */
	private function read_one( Mapping $mapping, int $post_id, array $index ): array {
		$entry = $index[ $mapping->key() ] ?? null;

		if ( null === $entry ) {
			return self::refusal( Code::GROUP_NOT_APPLICABLE );
		}

		$definition = $this->api->definition( $mapping->key(), $post_id );

		if ( ! is_array( $definition ) || ( $definition['key'] ?? null ) !== $mapping->key() || ( $definition['type'] ?? null ) !== $mapping->type()
			|| ! self::parent_matches( $definition['parent'] ?? null, $entry['group'], $entry['id'] ) || $entry['type'] !== $mapping->type()
		) {
			return self::refusal( Code::DEFINITION_INVALID );
		}

		$raw = $this->api->raw_value( $mapping->key(), $post_id );

		if ( 'relationship' === $mapping->type() ) {
			return $this->relationship( $raw );
		}

		return $this->text( $raw );
	}

	/**
	 * Whether the parent of a field definition is exactly the applicable group: its key (a local group) or its positive post ID (a persisted group), as an
	 * integer or as the canonical decimal string. Any other number, or a group without an ID, does not match.
	 *
	 * @param mixed  $declared The parent of the definition.
	 * @param string $group    Key of the applicable group the field was listed under.
	 * @param int    $group_id Post ID of that group, 0 when it has none.
	 */
	private static function parent_matches( mixed $declared, string $group, int $group_id ): bool {
		if ( $declared === $group ) {
			return true;
		}

		return $group_id > 0 && ( $declared === $group_id || $declared === (string) $group_id );
	}

	/**
	 * Plain text of a raw text, textarea or WYSIWYG value, or the refusal code.
	 *
	 * @param mixed $raw Raw value.
	 *
	 * @return array{code: string, text: string}
	 */
	private function text( mixed $raw ): array {
		if ( null === $raw ) {
			return self::accepted( '' );
		}

		if ( ! is_string( $raw ) ) {
			return self::refusal( Code::VALUE_INVALID );
		}

		if ( strlen( $raw ) > Limits::MAX_RAW_BYTES ) {
			return self::refusal( Code::VALUE_TOO_LARGE );
		}

		return $this->bounded( Text::from_html( $raw ) );
	}

	/**
	 * Public titles of a raw relationship value: a list of at most 32 distinct positive ids. A missing, hidden, private, password protected or community
	 * restricted (a private or hidden forum or group) post is left out. Only the title is read: no content, meta or relationship of the related post.
	 *
	 * @param mixed $raw Raw value.
	 *
	 * @return array{code: string, text: string}
	 */
	private function relationship( mixed $raw ): array {
		if ( null === $raw ) {
			return self::accepted( '' );
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > Limits::MAX_RELATION ) {
			return self::refusal( Code::RELATIONSHIP_INVALID );
		}

		$ids = array();

		foreach ( $raw as $item ) {
			$id = self::post_id( $item );

			if ( $id < 1 || in_array( $id, $ids, true ) ) {
				return self::refusal( Code::RELATIONSHIP_INVALID );
			}

			$ids[] = $id;
		}

		$titles = array();

		foreach ( $ids as $id ) {
			$title = $this->public_title( $id );

			if ( '' !== $title ) {
				$titles[] = $title;
			}
		}

		return $this->bounded( implode( ', ', $titles ) );
	}

	/**
	 * A raw relationship id: a positive integer, or the canonical decimal string ACF stores, which must survive a round trip through the platform integer.
	 * Anything else (signs, leading zeros, floats, exponents, whitespace, overflow, bool, arrays) is 0.
	 *
	 * @param mixed $item Raw id.
	 */
	private static function post_id( mixed $item ): int {
		if ( is_int( $item ) ) {
			return max( $item, 0 );
		}

		if ( is_string( $item ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $item ) && (string) (int) $item === $item ) {
			return (int) $item;
		}

		return 0;
	}

	/**
	 * Whether the post is published (or a status confirmed as a public publication, such as the closed topic of bbPress), password free, not kept from an
	 * anonymous visitor by its community and of a post type that is public and viewable on the front end. The cheap facts come first.
	 *
	 * @param array{type: string, status: string, password: bool, community_restricted: bool, publication: bool} $post Post facts.
	 */
	private function is_public( array $post ): bool {
		return ( 'publish' === $post['status'] || $post['publication'] ) && ! $post['password'] && ! $post['community_restricted']
			&& $this->api->type_public( $post['type'] ) && $this->api->type_viewable( $post['type'] );
	}

	/**
	 * The plain title of a related post, empty unless the post is public by the same facts as the post that is read (see is_public()). The API checks
	 * again on the post it reads the title from.
	 *
	 * @param int $id Related post id.
	 */
	private function public_title( int $id ): string {
		$post = $this->api->post( $id );

		if ( null === $post || ! $this->is_public( $post ) ) {
			return '';
		}

		return Text::from_html( $this->api->title( $id ) );
	}

	/**
	 * The text itself, or the refusal code when it is over the limit. Nothing is cut.
	 *
	 * @param string $text Plain text.
	 *
	 * @return array{code: string, text: string}
	 */
	private function bounded( string $text ): array {
		return Text::length( $text ) > Limits::MAX_CHARS ? self::refusal( Code::TEXT_TOO_LONG ) : self::accepted( $text );
	}

	/**
	 * A refused read: a fixed code and no text.
	 *
	 * @param string $code Refusal code.
	 *
	 * @return array{code: string, text: string}
	 */
	private static function refusal( string $code ): array {
		return array(
			'code' => $code,
			'text' => '',
		);
	}

	/**
	 * An accepted read.
	 *
	 * @param string $text Plain text.
	 *
	 * @return array{code: string, text: string}
	 */
	private static function accepted( string $text ): array {
		return array(
			'code' => Code::OK,
			'text' => $text,
		);
	}
}
