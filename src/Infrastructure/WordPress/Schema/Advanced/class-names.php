<?php
/**
 * The stored names and the public hook names of the advanced schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\OwnedData;

/**
 * Every name of the advanced schema family that leaves the code, in one place:
 *
 *  - META_KEY: the one row of post meta that holds the schema document of a post (canonical JSON, at most 64 KiB, 16 entries, never autoloaded: post meta
 *    has no autoload). The key starts with an underscore, so WordPress keeps it out of the custom fields box and out of the REST meta of the post.
 *  - OPTION_TEMPLATES: the one option that holds the template document of the site (canonical JSON, at most 256 KiB, 100 templates, never autoloaded).
 *  - SHORTCODE: the shortcode that prints a saved entry of the post it stands in.
 *  - EVENT: the action fired after the document of a post was really changed and read back, for the sitemap modification tracker.
 *
 * Both stored names are the ones of the register of owned data (OwnedData::META_SCHEMA and OwnedData::OPTION_SCHEMA_TEMPLATES), which lists them: the uninstaller
 * deletes only what the register lists, by full key, and no other file of the plugin repeats either name as a literal.
 */
final class Names {

	/**
	 * The post meta key of the schema document of a post.
	 */
	public const META_KEY = OwnedData::META_SCHEMA;

	/**
	 * The option that holds the template document of the site.
	 */
	public const OPTION_TEMPLATES = OwnedData::OPTION_SCHEMA_TEMPLATES;

	/**
	 * The shortcode of an entry.
	 */
	public const SHORTCODE = 'magneroseo_schema';

	/**
	 * The action fired after the schema document of a post was changed: the object type ("post"), the post ID, the digest before and the digest after
	 * (see PostDocument::digest()). It never fires for a write that was refused, stale, blocked or failed, and never for one that left the digest as it was.
	 */
	public const EVENT = 'magneroseo_schema_written';
}
