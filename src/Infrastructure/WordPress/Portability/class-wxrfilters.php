<?php
/**
 * What the core WordPress export (WXR) leaves out of the SEO data of posts and terms: the derived states and the private journals, and nothing else.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Names;

/**
 * MIG08. The core export (wp-admin/includes/export.php) already writes every post meta row and every term meta row of an object, protected keys (the ones that
 * start with an underscore) included, and skips only "_edit_lock" by default. So the SEO data a person wrote travels with the content with NO code of this
 * module: the SEO document ("_magneroseo_meta", posts and terms), the focus document ("_magneroseo_focus") and the advanced schema document
 * ("_magneroseo_schema") are core meta rows and are exported as core exports them. This class adds no second writer, no XML, no copy and no import hook; it
 * does not touch what the core importer does with those rows.
 *
 * What it does add is one narrow skip, because seven rows are not "what a person wrote" and must not masquerade as it on the site that imports the file:
 *
 *  - "_magneroseo_modified": the derived record of the last meaningful change (a hash and the time it was seen); a new site works out its own;
 *  - "_magneroseo_analysis", "_magneroseo_links" and "_magneroseo_audit": derived results of the content analysis, the link scan and the site audit of THIS
 *    site (they hold the facts of its own scan, and the importing site recomputes them);
 *  - "_magneroseo_link_edit": the private journal of link editing (the exact fragments of an operation, kept so that it can be taken back on the site where it
 *    ran);
 *  - "_magneroseo_revisions": the private history of the changed SEO fields of the object (the values of earlier edits, kept for a restore on this site);
 *  - "_magneroseo_typed_revisions": the private history of the changed focus keyphrases and schema entries of the post (the typed values of earlier edits, kept for a
 *    restore on this site: an entry of it names an entry of the post by its identifier, which means nothing on another site).
 *
 * The skip is by EXACT key (never by prefix: a key of another plugin that looks similar is not touched), a decision somebody else already made is kept (a filter
 * that said "skip" before this one is never turned back into "export"), and it applies to posts (wxr_export_skip_postmeta) and terms
 * (wxr_export_skip_termmeta) alike. Whether the importer maps the IDs that a file refers to (an attachment ID in a social image, a term or a post in a schema
 * entry) onto the new IDs is NOT known from reading the source and is not claimed: it is open until a real export and import is allowed to run.
 */
final class WxrFilters {

	/**
	 * The exact keys the core export leaves out.
	 */
	public const SKIPPED = array(
		OwnedData::META_MODIFIED,
		OwnedData::META_ANALYSIS,
		OwnedData::META_LINKS,
		OwnedData::META_AUDIT,
		OwnedData::META_LINK_EDIT,
		Names::META_REVISIONS,
		Names::META_TYPED_REVISIONS,
	);

	/**
	 * Hooks the two filters of the core export.
	 */
	public function register(): void {
		add_filter( 'wxr_export_skip_postmeta', array( $this, 'skip' ), 10, 2 );
		add_filter( 'wxr_export_skip_termmeta', array( $this, 'skip' ), 10, 2 );
	}

	/**
	 * Whether a meta row is left out of the export: it was already (the decision is kept), or its key is one of the seven.
	 *
	 * @param mixed $skip     What the core and the filters before this one decided (true leaves the row out).
	 * @param mixed $meta_key The key of the row.
	 * @return mixed The decision: the earlier one when it was a skip, true for one of the seven keys, the earlier one otherwise.
	 */
	public function skip( mixed $skip, mixed $meta_key ): mixed {
		if ( $skip ) {
			return $skip;
		}

		return is_string( $meta_key ) && in_array( $meta_key, self::SKIPPED, true ) ? true : $skip;
	}
}
