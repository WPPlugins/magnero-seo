<?php
/**
 * The strict reader of the save request of the block editor sidebar.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Editor;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Schema\Advanced\Limits as SchemaLimits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;

/**
 * Reads the one body a save carries, and nothing else: an object with some of the three parts "meta", "schema" and "focus". It judges only the SHAPE and the closed bounds (see Limits); the
 * meaning of the values is judged afterwards by the rules that own them (MetaSchema, the schema entries, the focus keyphrases), so there is one judge of each value and this class never
 * repairs, converts or cuts anything. A key that is not listed is refused, at every level, by its path; a value of the wrong type is refused; a request with no part is refused. The first
 * problem of a part does not hide the problems of the others: every issue is returned together, so that the sidebar can show each one at its field.
 *
 *  - meta: {"token": the token of the SEO document the edits are based on, "fields": {"title": "...", "noindex": true, "robots_max_snippet": null ...}}. Only the fields the person changed
 *    are sent; null (or an empty text) unsets one. The robots fields travel in the same object as the others, because they are written in the same one compare-and-swap.
 *  - schema: {"revision": the 20 digits of the schema document the edits are based on, "changes": {"remove": ["e1"], "upsert": [{entry}...], "templates": "inherit"|"off"}}. An entry without
 *    an "id" is a new one. The entries are read strictly by the schema service; here only their size and depth are bounded.
 *  - focus: {"token": the token of the focus document the edits are based on, "base": {primary, extra, cornerstone} as the sidebar read them, "primary": text|null, "extra": [texts], "cornerstone": bool}.
 *    The token and the base are the two proofs of what the edits were based on (Limits::FOCUS_PROOFS): at least one is required (the token is the exact one, the base is kept for the sidebars
 *    that only know the keyphrases they read), and when both are sent both must hold. The other three are what is asked to be stored. Which proof is true is judged by the service against the
 *    stored row, at the write, not here.
 *
 * Pure: no WordPress call.
 */
final class SaveRequest {

	/**
	 * Holds the accepted parts; use read().
	 *
	 * @param array<string, mixed>|null $meta   The SEO fields part, null when not requested.
	 * @param array<string, mixed>|null $schema The schema part, null when not requested.
	 * @param array<string, mixed>|null $focus  The focus part, null when not requested.
	 *
	 * @phpstan-param array{token: string, fields: array<string, string|bool|int|null>}|null $meta
	 * @phpstan-param array{revision: string, changes: array<string, mixed>}|null $schema
	 * @phpstan-param array{token: string|null, base: array{primary: string|null, extra: list<string>, cornerstone: bool}|null, primary: string|null, extra: list<string>, cornerstone: bool}|null $focus
	 */
	private function __construct(
		public readonly ?array $meta,
		public readonly ?array $schema,
		public readonly ?array $focus,
	) {
	}

	/**
	 * Reads the decoded JSON body.
	 *
	 * @param mixed $body The decoded body (objects as arrays).
	 * @return array{request: self|null, issues: list<Issue>} The request (null when anything was refused) and every issue found.
	 */
	public static function read( mixed $body ): array {
		$issues = array();

		if ( ! self::is_object( $body ) ) {
			return array(
				'request' => null,
				'issues'  => array( self::issue( '', 'invalid_type', 'The request body must be a JSON object.' ) ),
			);
		}

		self::unknown_keys( $body, Limits::PARTS, '', $issues );

		$meta   = array_key_exists( Limits::PART_META, $body ) ? self::meta( $body[ Limits::PART_META ], $issues ) : null;
		$schema = array_key_exists( Limits::PART_SCHEMA, $body ) ? self::schema( $body[ Limits::PART_SCHEMA ], $issues ) : null;
		$focus  = array_key_exists( Limits::PART_FOCUS, $body ) ? self::focus( $body[ Limits::PART_FOCUS ], $issues ) : null;

		if ( array() === $issues && null === $meta && null === $schema && null === $focus ) {
			$issues[] = self::issue( '', 'empty_request', 'Name at least one part to save: meta, schema or focus.' );
		}

		return array(
			'request' => array() === $issues ? new self( $meta, $schema, $focus ) : null,
			'issues'  => $issues,
		);
	}

	/**
	 * Whether a part was asked for.
	 *
	 * @param string $part One of Limits::PARTS.
	 */
	public function has( string $part ): bool {
		return match ( $part ) {
			Limits::PART_META => null !== $this->meta,
			Limits::PART_SCHEMA => null !== $this->schema,
			Limits::PART_FOCUS => null !== $this->focus,
			default => false,
		};
	}

	/**
	 * Reads the SEO fields part.
	 *
	 * @param mixed             $raw    The part as sent.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return array{token: string, fields: array<string, string|bool|int|null>}|null
	 */
	private static function meta( mixed $raw, array &$issues ): ?array {
		$before = count( $issues );

		if ( ! self::is_object( $raw ) ) {
			$issues[] = self::issue( 'meta', 'invalid_type', 'This part must be an object.' );

			return null;
		}

		self::unknown_keys( $raw, array( 'token', 'fields' ), 'meta', $issues );

		$token = $raw['token'] ?? null;

		if ( ! Token::well_formed( $token ) ) {
			$issues[] = self::issue( 'meta.token', 'invalid_token', 'The token of the SEO document is missing or malformed.' );
		}

		$fields = $raw['fields'] ?? null;
		$clean  = array();

		if ( ! self::is_object( $fields ) ) {
			$issues[] = self::issue( 'meta.fields', 'invalid_type', 'The fields must be an object.' );
		} elseif ( array() === $fields ) {
			$issues[] = self::issue( 'meta.fields', 'no_changes', 'No field to change was sent.' );
		} else {
			foreach ( $fields as $name => $value ) {
				$path = 'meta.fields.' . self::safe( $name );

				if ( ! is_string( $name ) || ! in_array( $name, MetaSchema::FIELDS, true ) ) {
					$issues[] = self::issue( $path, 'unknown_key', 'This field is not an SEO field.' );
				} elseif ( ! ( null === $value || is_bool( $value ) || is_int( $value ) || is_string( $value ) ) ) {
					$issues[] = self::issue( $path, 'invalid_type', 'A field takes a text, true, false, a whole number or null.' );
				} elseif ( is_string( $value ) && strlen( $value ) > Limits::META_VALUE_BYTES ) {
					$issues[] = self::issue( $path, 'too_long', 'The value is longer than any field takes.' );
				} else {
					$clean[ $name ] = $value;
				}
			}
		}

		return count( $issues ) === $before && is_string( $token ) ? array(
			'token'  => $token,
			'fields' => $clean,
		) : null;
	}

	/**
	 * Reads the schema part.
	 *
	 * @param mixed             $raw    The part as sent.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return array{revision: string, changes: array<string, mixed>}|null
	 */
	private static function schema( mixed $raw, array &$issues ): ?array {
		$before = count( $issues );

		if ( ! self::is_object( $raw ) ) {
			$issues[] = self::issue( 'schema', 'invalid_type', 'This part must be an object.' );

			return null;
		}

		self::unknown_keys( $raw, array( 'revision', 'changes' ), 'schema', $issues );

		$revision = $raw['revision'] ?? null;

		if ( ! is_string( $revision ) || 1 !== preg_match( Limits::REVISION_PATTERN, $revision ) ) {
			$issues[] = self::issue( 'schema.revision', 'invalid_revision', 'The revision of the schema document is missing or malformed.' );
		}

		$changes = $raw['changes'] ?? null;
		$clean   = array();

		if ( ! self::is_object( $changes ) ) {
			$issues[] = self::issue( 'schema.changes', 'invalid_type', 'The changes must be an object.' );
		} else {
			self::unknown_keys( $changes, array( 'remove', 'upsert', 'templates' ), 'schema.changes', $issues );

			$clean = self::schema_changes( $changes, $issues );

			if ( array() === $clean && count( $issues ) === $before ) {
				$issues[] = self::issue( 'schema.changes', 'no_changes', 'No change was sent.' );
			}
		}

		return count( $issues ) === $before && is_string( $revision ) ? array(
			'revision' => $revision,
			'changes'  => $clean,
		) : null;
	}

	/**
	 * Reads the operations of a schema change.
	 *
	 * @param array<array-key, mixed> $changes The changes as sent.
	 * @param array<int, Issue>       $issues  The issues so far; this call appends to it.
	 * @return array<string, mixed> The accepted operations.
	 */
	private static function schema_changes( array $changes, array &$issues ): array {
		$clean = array();

		if ( array_key_exists( 'remove', $changes ) ) {
			$remove = $changes['remove'];

			if ( ! is_array( $remove ) || ( array() !== $remove && ! array_is_list( $remove ) ) || count( $remove ) > Limits::MAX_OPERATIONS ) {
				$issues[] = self::issue( 'schema.changes.remove', 'invalid_type', 'This must be a list of at most ' . Limits::MAX_OPERATIONS . ' entry identifiers.' );
			} else {
				foreach ( $remove as $index => $id ) {
					if ( ! is_string( $id ) || 1 !== preg_match( SchemaLimits::ID_PATTERN, $id ) ) {
						$issues[] = self::issue( 'schema.changes.remove.' . (int) $index, 'invalid_value', 'This is not the identifier of an entry.' );
					}
				}

				if ( array() !== $remove ) {
					$clean['remove'] = $remove;
				}
			}
		}

		if ( array_key_exists( 'upsert', $changes ) ) {
			$upsert = $changes['upsert'];

			if ( ! is_array( $upsert ) || ( array() !== $upsert && ! array_is_list( $upsert ) ) || count( $upsert ) > Limits::MAX_OPERATIONS ) {
				$issues[] = self::issue( 'schema.changes.upsert', 'invalid_type', 'This must be a list of at most ' . Limits::MAX_OPERATIONS . ' entries.' );
			} else {
				$nodes = 0;

				foreach ( $upsert as $index => $entry ) {
					$path = 'schema.changes.upsert.' . (int) $index;

					if ( ! self::is_object( $entry ) ) {
						$issues[] = self::issue( $path, 'invalid_type', 'An entry must be an object.' );
					} else {
						// The form reader of the schema family keeps only these keys, so a key that is not listed is refused here instead of being dropped without a word.
						self::unknown_keys( $entry, array( 'id', 'type', 'enabled', 'visibility', 'fields' ), $path, $issues );

						if ( ! self::bounded( $entry, 0, $nodes, $path, $issues ) ) {
							break;
						}
					}
				}

				if ( array() !== $upsert ) {
					$clean['upsert'] = $upsert;
				}
			}
		}

		if ( array_key_exists( 'templates', $changes ) ) {
			$templates = $changes['templates'];

			if ( ! is_string( $templates ) || ! in_array( $templates, array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true ) ) {
				$issues[] = self::issue( 'schema.changes.templates', 'invalid_choice', 'This must be "inherit" or "off".' );
			} else {
				$clean['templates'] = $templates;
			}
		}

		return $clean;
	}

	/**
	 * Reads the focus part.
	 *
	 * @param mixed             $raw    The part as sent.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return array{token: string|null, base: array{primary: string|null, extra: list<string>, cornerstone: bool}|null, primary: string|null, extra: list<string>, cornerstone: bool}|null
	 */
	private static function focus( mixed $raw, array &$issues ): ?array {
		$before = count( $issues );

		if ( ! self::is_object( $raw ) ) {
			$issues[] = self::issue( 'focus', 'invalid_type', 'This part must be an object.' );

			return null;
		}

		self::unknown_keys( $raw, FieldGroups::focus_keys(), 'focus', $issues );

		// The proofs of the basis: a key that is there is read strictly (an explicit null is refused), and at least one of the two must be there.
		$token = null;
		$base  = null;

		if ( array_key_exists( 'token', $raw ) ) {
			if ( Token::well_formed( $raw['token'] ) && is_string( $raw['token'] ) ) {
				$token = $raw['token'];
			} else {
				$issues[] = self::issue( 'focus.token', 'invalid_token', 'The token of the keyphrases is malformed.' );
			}
		}

		if ( array_key_exists( 'base', $raw ) ) {
			$base = self::focus_values( $raw['base'], 'focus.base', $issues );
		}

		if ( ! array_key_exists( 'token', $raw ) && ! array_key_exists( 'base', $raw ) ) {
			$issues[] = self::issue( 'focus.token', 'missing_basis', 'The token of the keyphrases the edits are based on is required.' );
		}

		$want = self::focus_values( $raw, 'focus', $issues );

		return count( $issues ) === $before && null !== $want ? array(
			'token'       => $token,
			'base'        => $base,
			'primary'     => $want['primary'],
			'extra'       => $want['extra'],
			'cornerstone' => $want['cornerstone'],
		) : null;
	}

	/**
	 * Reads the three values of a focus (the keyphrase, the additional keyphrases and the cornerstone mark).
	 *
	 * @param mixed             $raw    The object that holds them.
	 * @param string            $path   The path of the object, for the issues.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return array{primary: string|null, extra: list<string>, cornerstone: bool}|null
	 */
	private static function focus_values( mixed $raw, string $path, array &$issues ): ?array {
		$before = count( $issues );

		if ( ! self::is_object( $raw ) ) {
			$issues[] = self::issue( $path, 'invalid_type', 'This must be an object.' );

			return null;
		}

		if ( 'focus.base' === $path ) {
			self::unknown_keys( $raw, FieldGroups::focus(), $path, $issues );
		}

		$primary = null;

		if ( ! array_key_exists( 'primary', $raw ) ) {
			$issues[] = self::issue( $path . '.primary', 'missing', 'The focus keyphrase (or null) is required.' );
		} elseif ( null !== $raw['primary'] && ! is_string( $raw['primary'] ) ) {
			$issues[] = self::issue( $path . '.primary', 'invalid_type', 'The focus keyphrase must be a text or null.' );
		} elseif ( is_string( $raw['primary'] ) && strlen( $raw['primary'] ) > Limits::KEYPHRASE_BYTES ) {
			$issues[] = self::issue( $path . '.primary', 'too_long', 'The value is longer than any keyphrase.' );
		} else {
			$primary = $raw['primary'];
		}

		$extra = array();
		$list  = $raw['extra'] ?? null;

		if ( ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Limits::KEYPHRASES_SENT ) {
			$issues[] = self::issue( $path . '.extra', 'invalid_type', 'The additional keyphrases must be a list of texts.' );
		} else {
			foreach ( $list as $index => $text ) {
				if ( ! is_string( $text ) || strlen( $text ) > Limits::KEYPHRASE_BYTES ) {
					$issues[] = self::issue( $path . '.extra.' . (int) $index, 'invalid_type', 'A keyphrase must be a text.' );
				} else {
					$extra[] = $text;
				}
			}
		}

		$cornerstone = $raw['cornerstone'] ?? null;

		if ( ! is_bool( $cornerstone ) ) {
			$issues[] = self::issue( $path . '.cornerstone', 'invalid_type', 'The cornerstone mark must be true or false.' );
		}

		return count( $issues ) === $before && is_bool( $cornerstone ) ? array(
			'primary'     => $primary,
			'extra'       => $extra,
			'cornerstone' => $cornerstone,
		) : null;
	}

	/**
	 * Whether the data of an entry stays within the closed bounds: only arrays, texts, numbers, flags and null, nested no deeper than Limits::SCHEMA_DEPTH, with at most Limits::SCHEMA_NODES values
	 * in the whole request. An issue is added for the first value that breaks a bound.
	 *
	 * @param mixed             $value  The value.
	 * @param int               $depth  The depth of the value.
	 * @param int               $nodes  The values counted so far; this call adds to it.
	 * @param string            $path   The path of the entry, for the issue.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 */
	private static function bounded( mixed $value, int $depth, int &$nodes, string $path, array &$issues ): bool {
		++$nodes;

		if ( $nodes > Limits::SCHEMA_NODES ) {
			$issues[] = self::issue( $path, 'too_large', 'The entries are larger than a request takes.' );

			return false;
		}

		if ( is_array( $value ) ) {
			if ( $depth >= Limits::SCHEMA_DEPTH ) {
				$issues[] = self::issue( $path, 'too_deep', 'The entry is nested deeper than any type needs.' );

				return false;
			}

			foreach ( $value as $item ) {
				if ( ! self::bounded( $item, $depth + 1, $nodes, $path, $issues ) ) {
					return false;
				}
			}

			return true;
		}

		if ( is_string( $value ) ) {
			if ( strlen( $value ) > Limits::SCHEMA_TEXT_BYTES ) {
				$issues[] = self::issue( $path, 'too_long', 'A text of the entry is longer than any field takes.' );

				return false;
			}

			return true;
		}

		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return true;
		}

		$issues[] = self::issue( $path, 'invalid_type', 'The entry holds a value that is not data.' );

		return false;
	}

	/**
	 * Adds an issue for every key that is not one of the allowed ones.
	 *
	 * @param array<array-key, mixed> $node    The object.
	 * @param array<int, string>      $allowed The keys it may have.
	 * @param string                  $path    The path of the object, empty at the top.
	 * @param array<int, Issue>       $issues  The issues so far; this call appends to it.
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private static function unknown_keys( array $node, array $allowed, string $path, array &$issues ): void {
		foreach ( array_keys( $node ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				$issues[] = self::issue( '' === $path ? self::safe( $key ) : $path . '.' . self::safe( $key ), 'unknown_key', 'This key is not accepted here.' );
			}
		}
	}

	/**
	 * Whether a decoded value is a JSON object (an array with names, or the empty one).
	 *
	 * @param mixed $value The value.
	 */
	private static function is_object( mixed $value ): bool {
		return is_array( $value ) && ( array() === $value || ! array_is_list( $value ) );
	}

	/**
	 * A key as a safe piece of a path: letters, digits, underscore, hyphen and dot, at most 40 characters; anything else is a question mark.
	 *
	 * @param mixed $key The key.
	 */
	private static function safe( mixed $key ): string {
		$text = is_int( $key ) ? (string) $key : ( is_string( $key ) ? $key : '?' );

		return 1 === preg_match( '/\A[A-Za-z0-9_.-]{1,40}\z/D', $text ) ? $text : '?';
	}

	/**
	 * Makes an issue.
	 *
	 * @param string $path    The path of the offending value.
	 * @param string $code    The fixed code.
	 * @param string $message The fixed sentence.
	 */
	private static function issue( string $path, string $code, string $message ): Issue {
		return new Issue( $path, $code, $message );
	}
}
