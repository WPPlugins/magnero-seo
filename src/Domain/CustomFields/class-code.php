<?php
/**
 * Fixed result and error codes of the custom field mapping.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * Fixed diagnostic codes. A code never carries a field value, a title or a message of the source.
 */
final class Code {

	public const OK                   = 'ok';
	public const POST_INVALID         = 'post_invalid';
	public const POST_NOT_PUBLIC      = 'post_not_public';
	public const OUT_OF_SCOPE         = 'post_type_out_of_scope';
	public const ACF_UNAVAILABLE      = 'acf_unavailable';
	public const GROUPS_INVALID       = 'groups_invalid';
	public const GROUP_NOT_APPLICABLE = 'group_not_applicable';
	public const DEFINITION_INVALID   = 'definition_invalid';
	public const VALUE_TOO_LARGE      = 'value_too_large';
	public const VALUE_INVALID        = 'value_invalid';
	public const TEXT_TOO_LONG        = 'text_too_long';
	public const RELATIONSHIP_INVALID = 'relationship_invalid';
	public const BLOG_MISMATCH        = 'blog_mismatch';
	public const API_ERROR            = 'api_error';

	public const READ = array(
		self::OK,
		self::POST_INVALID,
		self::POST_NOT_PUBLIC,
		self::OUT_OF_SCOPE,
		self::ACF_UNAVAILABLE,
		self::GROUPS_INVALID,
		self::GROUP_NOT_APPLICABLE,
		self::DEFINITION_INVALID,
		self::VALUE_TOO_LARGE,
		self::VALUE_INVALID,
		self::TEXT_TOO_LONG,
		self::RELATIONSHIP_INVALID,
		self::BLOG_MISMATCH,
		self::API_ERROR,
	);

	public const MAPPING_NOT_LIST        = 'mapping_not_list';
	public const MAPPING_TOO_MANY        = 'mapping_too_many';
	public const MAPPING_SHAPE           = 'mapping_shape';
	public const MAPPING_ALIAS           = 'mapping_alias';
	public const MAPPING_ALIAS_RESERVED  = 'mapping_alias_reserved';
	public const MAPPING_ALIAS_DUPLICATE = 'mapping_alias_duplicate';
	public const MAPPING_KEY             = 'mapping_key';
	public const MAPPING_KEY_DUPLICATE   = 'mapping_key_duplicate';
	public const MAPPING_TYPE            = 'mapping_type';
	public const MAPPING_POST_TYPES      = 'mapping_post_types';
	public const VALUES_INVALID          = 'values_invalid';
}
