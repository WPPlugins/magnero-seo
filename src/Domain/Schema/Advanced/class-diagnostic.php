<?php
/**
 * One fixed diagnostic of the advanced schema graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * What happened to one entry (or to one field or item of it) on its way into the graph, as plain data: where it came from (the post or a template),
 * which entry, its type, a fixed code, the finite name of the field and the effect. It holds nothing of the content: never a text, an address, an
 * identifier of the graph or a value that was refused, so it can be shown to an editor, kept in a log or returned by a tool without leaking anything.
 *
 * Effects: EXCLUDED (the whole node is not written), DROPPED (a field or an item is left out, the node stays) and NOTE (information only; the node is
 * written as it is).
 */
final class Diagnostic {

	public const EXCLUDED = 'excluded';
	public const DROPPED  = 'dropped';
	public const NOTE     = 'note';

	public const MISSING_REQUIRED        = 'missing_required';
	public const INVALID_OPTIONAL        = 'invalid_optional';
	public const UNKNOWN_FIELD           = 'unknown_field';
	public const UNKNOWN_TYPE            = 'unknown_type';
	public const DISABLED                = 'disabled';
	public const NOT_VISIBLE             = 'not_visible';
	public const ITEM_NOT_VISIBLE        = 'item_not_visible';
	public const VISIBILITY_UNVERIFIABLE = 'visibility_unverifiable';
	public const VISIBILITY_UNCHECKED    = 'visibility_unchecked';
	public const AUTOMATIC_SOURCE        = 'automatic_source';
	public const OVERRIDDEN_BY_POST      = 'overridden_by_post';
	public const TEMPLATE_CONFLICT       = 'template_conflict';
	public const TEMPLATES_OFF           = 'templates_off';
	public const EXPIRED                 = 'expired';
	public const OVER_CAPACITY           = 'over_capacity';
	public const TOKEN_UNRESOLVED        = 'token_unresolved';
	public const DUPLICATE_ID            = 'duplicate_id';
	public const UNRESOLVED_REFERENCE    = 'unresolved_reference';
	public const UNSUPPORTED_PROPERTY    = 'unsupported_property';
	public const UNSUPPORTED_TYPE        = 'unsupported_type';
	public const INVALID_ID              = 'invalid_id';
	public const NODE_INVALID            = 'node_invalid';
	public const TERMS_INCOMPLETE        = 'terms_incomplete';

	/**
	 * The origin of the entries of the document of the post.
	 */
	public const ORIGIN_POST = 'post';

	/**
	 * The prefix of the origin of the entries of a template: the prefix and the identifier of the template.
	 */
	public const ORIGIN_TEMPLATE = 'template:';

	/**
	 * Creates a diagnostic.
	 *
	 * @param string $origin "post", or "template:" and the identifier of a template.
	 * @param string $entry  The identifier of the entry, an empty string for none.
	 * @param string $type   The type of the entry, an empty string for none.
	 * @param string $code   One of the codes above.
	 * @param string $field  The finite name of the field, an empty string for none.
	 * @param string $effect EXCLUDED, DROPPED or NOTE.
	 */
	public function __construct(
		public readonly string $origin,
		public readonly string $entry,
		public readonly string $type,
		public readonly string $code,
		public readonly string $field = '',
		public readonly string $effect = self::EXCLUDED,
	) {
	}

	/**
	 * The fixed sentence of the code.
	 */
	public function message(): string {
		return match ( $this->code ) {
			self::MISSING_REQUIRED => 'A required field is missing or not valid, so this entry is not written.',
			self::INVALID_OPTIONAL => 'An optional field is not valid and was left out; the entry is written without it.',
			self::UNKNOWN_FIELD => 'The stored entry has a field this version does not know; it was ignored.',
			self::UNKNOWN_TYPE => 'The type of this entry is not one of the supported types.',
			self::DISABLED => 'The entry is switched off.',
			self::NOT_VISIBLE => 'The content of this entry was not found on the page, so it is not written.',
			self::ITEM_NOT_VISIBLE => 'An item of this entry was not found on the page and was left out.',
			self::VISIBILITY_UNVERIFIABLE => 'The page content could not be compared with this entry (it is too large or cannot be read), so it is not written.',
			self::VISIBILITY_UNCHECKED => 'This entry is written without checking that its content is visible on the page.',
			self::AUTOMATIC_SOURCE => 'The shop or local business module already writes this kind of data for this page, so the manual entry is not written.',
			self::OVERRIDDEN_BY_POST => 'The post has its own entry of this type, so the template entry is not used.',
			self::TEMPLATE_CONFLICT => 'A template that ranks higher already supplies an entry of this type, so this one is not used.',
			self::TEMPLATES_OFF => 'This post is set to ignore the templates.',
			self::EXPIRED => 'The entry has expired and is not written.',
			self::OVER_CAPACITY => 'The page already prints the most advanced entries; this one is not written.',
			self::TOKEN_UNRESOLVED => 'A placeholder of the template has no value on this page, so the field was left out.',
			self::DUPLICATE_ID => 'Another node of the page has the same identifier, so this entry is not written.',
			self::UNRESOLVED_REFERENCE => 'A reference of this entry points at a node that is not in the page, so it was left out or the entry is not written.',
			self::UNSUPPORTED_PROPERTY => 'The node had a property its type does not allow; it was left out.',
			self::UNSUPPORTED_TYPE => 'The type of the node is not allowed in the page graph.',
			self::INVALID_ID => 'The node has no valid identifier.',
			self::NODE_INVALID => 'The node is not in the accepted shape.',
			self::TERMS_INCOMPLETE => 'The post has more terms than are read (the most is 50), so this template, which depends on a term of the post, cannot be judged and is not applied.',
			default => Values::message( $this->code ),
		};
	}

	/**
	 * The diagnostic as plain data.
	 *
	 * @return array{origin: string, entry: string, type: string, code: string, field: string, effect: string, message: string}
	 */
	public function to_array(): array {
		return array(
			'origin'  => $this->origin,
			'entry'   => $this->entry,
			'type'    => $this->type,
			'code'    => $this->code,
			'field'   => $this->field,
			'effect'  => $this->effect,
			'message' => $this->message(),
		);
	}
}
