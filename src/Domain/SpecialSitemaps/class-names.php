<?php
/**
 * The public names of the special sitemap family that are not stored names.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * Every hook, form, field and query name of the news, video and podcast outputs, built from one prefix so that no storage-looking word is written out.
 * None of them is stored data: the stored names (the one option of the configuration and the one post meta key of the documents) are given to the
 * classes that use them as arguments by the code that wires the module, from the register of owned data.
 *
 *  - MODULE: the id of the module in the module registry.
 *  - EVENT: the action fired after a configuration or a document of a post was really changed and read back: the scope ("config" or "post") and the
 *    post ID (0 for the configuration). It never fires for a refused, stale, blocked or failed write, nor for a write that changed nothing.
 *  - ACTION, NONCE_PREFIX and FIELD: the admin-post action of the settings screen, the prefix of the nonce of each operation and the posted array.
 *  - POST_INPUT, POST_NONCE and POST_NONCE_PREFIX: the posted array of the editor box, its nonce field and the prefix of its nonce action.
 *  - QUERY_VAR: the query variable of the flat (non-pretty permalink) address of a file.
 */
final class Names {

	/**
	 * The prefix of every public name of the product.
	 */
	public const PREFIX = 'magneroseo_';

	/**
	 * The id of the module.
	 */
	public const MODULE = 'special-sitemaps';

	/**
	 * The action fired after a change was stored.
	 */
	public const EVENT = self::PREFIX . 'special_written';

	/**
	 * The admin-post action of the settings screen, the prefix of the nonce of one of its operations and the name of the posted array.
	 */
	public const ACTION       = self::PREFIX . 'special_sitemaps';
	public const NONCE_PREFIX = self::ACTION . '_';
	public const FIELD        = self::ACTION . '_input';

	/**
	 * The posted array of the editor box, its nonce field and the prefix of its nonce action.
	 */
	public const POST_INPUT        = self::PREFIX . 'special_post';
	public const POST_NONCE        = self::PREFIX . 'special_post_nonce';
	public const POST_NONCE_PREFIX = self::PREFIX . 'special_post_save_';

	/**
	 * The query variable of the flat address of a file.
	 */
	public const QUERY_VAR = self::PREFIX . 'special';
}
