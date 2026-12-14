<?php
/**
 * The fixed bounds of the advanced schema documents.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * Every bound of the advanced schema feature family in one place, as constants. Nothing in the family cuts a value to fit: a value that is
 * over a bound is refused with a fixed code, so the numbers below are the whole capacity contract.
 *
 *  - A post keeps at most ENTRIES_PER_POST typed entries in one document of at most POST_DOCUMENT_BYTES bytes of canonical JSON (one row of
 *    post meta, never autoloaded).
 *  - The site keeps at most TEMPLATES templates in one document of at most TEMPLATE_DOCUMENT_BYTES bytes (one option, never autoloaded). A
 *    template holds at most ENTRIES_PER_TEMPLATE entries and CONDITIONS conditions (TERM_CONDITIONS of them on terms).
 *  - One page prints at most NODES_PER_PAGE advanced nodes, and a request reads at most TERMS_READ terms of the page for the conditions.
 *  - Lists inside an entry have their own caps, written in the field table of Types (for example 50 questions, 100 ingredients, 20 keywords).
 *  - The visible text of a post is only compared with an entry when the content is at most VISIBLE_CONTENT_BYTES bytes.
 */
final class Limits {

	/**
	 * The version of both documents.
	 */
	public const DOCUMENT_VERSION = 1;

	/**
	 * Most entries in the document of one post.
	 */
	public const ENTRIES_PER_POST = 16;

	/**
	 * Most bytes of the canonical JSON of the document of one post.
	 */
	public const POST_DOCUMENT_BYTES = 65536;

	/**
	 * Most templates in the template document.
	 */
	public const TEMPLATES = 100;

	/**
	 * Most bytes of the canonical JSON of the template document.
	 */
	public const TEMPLATE_DOCUMENT_BYTES = 262144;

	/**
	 * Most entries in one template.
	 */
	public const ENTRIES_PER_TEMPLATE = 8;

	/**
	 * Most conditions in one template.
	 */
	public const CONDITIONS = 8;

	/**
	 * Most term conditions among them.
	 */
	public const TERM_CONDITIONS = 4;

	/**
	 * The version of a template document that holds at least one condition group (a "rule": all of, or any of, with groups inside groups). A document without a group is still written as
	 * DOCUMENT_VERSION, byte for byte as every earlier build wrote it, so a build that knows no groups reads it and can take the product back; a document with a group is version 2, which such a
	 * build reads as newer and never replaces. The version is a result of the content, never a choice: a version 1 document that holds a group and a version 2 document that holds none are not documents.
	 */
	public const TEMPLATE_GROUP_VERSION = 2;

	/**
	 * Deepest nesting of the groups of a rule: the root group is level 1.
	 */
	public const GROUP_DEPTH = 3;

	/**
	 * Most items (conditions and groups) in one group.
	 */
	public const GROUP_ITEMS = 8;

	/**
	 * Most conditions in all the groups of one rule together.
	 */
	public const RULE_LEAVES = 16;

	/**
	 * Most term conditions among them.
	 */
	public const RULE_TERM_LEAVES = 8;

	/**
	 * Most tasks of the propagation of a change of the template library, a switch of the schema module or a deleted term to the sitemap lastmod that wait at once (PropagationState). A change
	 * that would be a seventh is refused with a fixed code, never dropped silently.
	 */
	public const PROPAGATION_TASKS = 6;

	/**
	 * Most selectors (a post, the posts of a term, the posts of a type) one task of that propagation walks, the old and the new condition of every template that changed together.
	 */
	public const PROPAGATION_SELECTORS = 64;

	/**
	 * Most post IDs the snapshot of a deleted term holds (the posts that had the term, read before it was deleted); a term with more posts is walked up to this number and said to be partial.
	 */
	public const PROPAGATION_IDS = 500;

	/**
	 * Most bytes of the canonical JSON of the working document of that propagation.
	 */
	public const PROPAGATION_BYTES = 65536;

	/**
	 * Most advanced nodes one page prints.
	 */
	public const NODES_PER_PAGE = 24;

	/**
	 * Most terms of a page read to judge the conditions of the templates: one bounded query, the lowest term IDs first. A post with more terms is read as
	 * incomplete (PageFacts::$terms_complete), and a template that depends on a term and cannot be judged because of that is reported, never silently skipped.
	 */
	public const TERMS_READ = 50;

	/**
	 * Most bytes of the content of a post that are compared with an entry.
	 */
	public const VISIBLE_CONTENT_BYTES = 524288;

	/**
	 * Most characters of the name of a template.
	 */
	public const NAME_CHARS = 120;

	/**
	 * Largest priority of a template; the lowest is zero.
	 */
	public const PRIORITY_MAX = 1000;

	/**
	 * The priority of a template that names none.
	 */
	public const PRIORITY_DEFAULT = 100;

	/**
	 * Most bytes of one string of a node that reaches the graph validator.
	 */
	public const NODE_TEXT_BYTES = 16384;

	/**
	 * The shape of the identifier of an entry or a template: a lower case letter, then up to fifteen lower case letters or digits.
	 */
	public const ID_PATTERN = '/\A[a-z][a-z0-9]{0,15}\z/';
}
