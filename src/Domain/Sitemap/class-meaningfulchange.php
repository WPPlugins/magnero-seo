<?php
/**
 * What counts as a meaningful change of a post for the lastmod of its sitemap entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use MagneroSEO\Domain\MetaSchema;

/**
 * The one definition of "the page output of a post changed": a fingerprint, a SHA-256 hash, of the parts of a post that a
 * visitor or a search engine sees, so that two states of a post have the same fingerprint exactly when nothing meaningful
 * differs between them. A save that changed nothing meaningful gives the fingerprint it had before; every change below gives
 * another one.
 *
 * What is covered (and so is a meaningful change):
 *
 *  - the content, the title and the excerpt of the post (the line ends are read as one, because the same text saved by two
 *    editors is not a change);
 *  - its status, its type, and whether it is protected by a password (the password itself is never read into the hash);
 *  - what decides its address: the slug, the parent and the date of the post (the address of a post is whatever WordPress
 *    builds for it, which for the usual structures is a function of these);
 *  - its featured image, as the ID of the attachment;
 *  - its SEO document, as the normalised document (MetaSchema::from_stored(), the same one the head output uses): the SEO
 *    title and description, robots choices, the canonical address, the social fields, and the structured data choices of the
 *    page (the page type, the article type and the breadcrumb switch). Only fields that are set count, so a field that was
 *    never set and one that was cleared are the same state, and the order of the stored keys does not matter. From the recipe 3
 *    on that document includes the eight advanced robots fields of MetaSchema::ROBOTS_FIELDS (the snippet, image index,
 *    translation and archive switches, the snippet and video preview limits, the largest image preview and the moment after
 *    which a page is not shown); the recipes before it read the document through MetaSchema::from_stored_historical(), which
 *    leaves those fields out, as they did not exist when those recipes were current;
 *  - from the recipe 2 on, its advanced schema state: the digest of the typed entries of the post that its page prints
 *    (PostDocument::digest(), given by the caller as a text). It is the choice about the templates and the entries that are
 *    switched on, with their values, in their stored order: an entry that is switched off, the order of the stored keys and a
 *    document that makes the page print nothing of its own (no entry on, templates inherited) all give the empty digest, the
 *    same state as no document. The identifier of an entry and the order of the entries that are on are part of it on purpose:
 *    the identifier names the node the page prints (its "@id") and the order is the order of the nodes;
 *  - from the recipe 4 on, the nodes that the schema templates of the site make the page print: the digest of the template
 *    nodes of the page under the template library that is live (TemplateEffect::digest(), given by the caller as a text; empty
 *    for a page no template changes and for a schema module that is switched off). A template that starts or stops matching a
 *    post because of a term it gets or loses, or because the library was edited, changes that digest, and so the fingerprint,
 *    the same way a change of the post's own entries does. The nodes of the local business module and the core graph are NOT
 *    covered: they are not part of the template digest;
 *  - from the recipe 5 on, the shop facts of the page: the digest of the commerce facts that the page states (price, availability
 *    and identifiers; CommerceDigest, given by the caller as a text, empty for a page that states none and for a shop module that
 *    is switched off). A visitor and a search engine see them, so a change of them is a meaningful change of the page, the same
 *    way a change of the post's own entries is.
 *
 * What is NOT covered, on purpose: the modification time WordPress keeps (it moves for a save that changed nothing: that is
 * the very thing this class exists to look past), the author, the menu order, comment and ping settings, the terms and meta of
 * other plugins (so a page whose output is built from the content of a page builder that keeps it outside the post, or whose
 * address changes with a category, is not seen), the author's profile, comments, the site settings and the theme.
 *
 * Everything is a pure function of its arguments: no clock, no setting, no global, no query. The recipe is versioned by
 * VERSION and part of the hash, so a change of the recipe is a different fingerprint for every post (a deliberate,
 * visible change) and never a silent one.
 *
 * The five recipes, each one a fixed input policy that is spelled out in the function that names it and nowhere else:
 *
 *  - the recipe 1 (LEGACY_VERSION): the post row, the featured image and the SEO document read by from_stored_historical(), nothing
 *    of the schema digest. Computed by legacy_fingerprint() and historical_fingerprint(), kept as it was, byte for byte;
 *  - the recipe 2 (ADVANCED_VERSION): the recipe 1 plus the advanced schema digest when it is not empty. Computed by
 *    historical_fingerprint(), kept as it was, byte for byte (its SEO document is read by from_stored_historical() too, the
 *    robots fields did not exist then);
 *  - the recipe 3 (ROBOTS_VERSION): the recipe 2 with the SEO document read by from_stored(), the robots fields included. Computed
 *    by historical_fingerprint(), kept as it was, byte for byte;
 *  - the recipe 4 (TEMPLATE_VERSION): the recipe 3 plus the digest of the template nodes when it is not empty. Computed by
 *    historical_fingerprint(), kept as it was, byte for byte;
 *  - the recipe 5 (VERSION, the current one): the recipe 4 plus the digest of the shop facts when it is not empty. Computed by
 *    fingerprint(), and the only one anything new is recorded with.
 *
 * A recipe that this class does not name has no fingerprint (historical_fingerprint() answers null for it): an unknown number never
 * selects the current recipe or any other fallback, so a record of a recipe that is not known can never be compared with the wrong
 * hash. Which recipe a recorded hash was made by is known from the record (ModificationRecord), and a hash can only be compared
 * with a fingerprint of the same recipe.
 *
 * What a change of the recipe may and may not do to a date. A new recipe by itself moves no date. A record that an older recipe made
 * holds a hash of that recipe, and that is the only way to know whether the state it describes has changed since: whoever settles such
 * a record (ModificationRecord, in the one compare and swap of the row) recomputes the SAME recipe on the CURRENT state, with
 * historical_fingerprints() (the exact map of the recipes 1 to 4, computed from one snapshot of the post, the SEO document, the featured
 * image, the schema digest and the digest of the template nodes) and compares it with the recorded hash. Equal means nothing that the old recipe could see has changed,
 * so the record is upgraded to the current recipe and keeps its stamp; different means a real change that nobody announced, and the
 * record is replaced and stamped with the time it was seen. Only what the old recipe covers can be judged by it: a state that exists
 * only in a newer recipe (a schema digest for the recipe 1, a robots field for the recipes 1 and 2, the nodes of the templates for the
 * recipes 1 to 3, the shop facts for every older recipe, and so the introduction of those as such, which are empty for every existing post
 * that no template touches and that states no shop facts) is adopted at the old date by an event that does not prove a change, never given
 * a date of its own that was not seen, while an event that does prove a change (the product's own announcement of a schema write, a write
 * of the SEO document whose document before and after differ, a template library commit whose nodes for the page differ before and after,
 * a shop event whose facts for the page differ from the ones the record holds) stamps with the clock.
 */
final class MeaningfulChange {

	/**
	 * The version of the current recipe that is part of every fingerprint.
	 */
	public const VERSION = 5;

	/**
	 * The version of the first recipe (post row, featured image and the SEO document without the robots fields): the one the records that were made before the advanced schema were hashed with.
	 */
	public const LEGACY_VERSION = 1;

	/**
	 * The version of the second recipe (the first one plus the advanced schema digest): the one the records that were made before the robots fields were hashed with.
	 */
	public const ADVANCED_VERSION = 2;

	/**
	 * The version of the third recipe (the second one with the SEO document read by from_stored(), the robots fields included): the one the records that were made before the nodes of the schema
	 * templates were part of the fingerprint were hashed with.
	 */
	public const ROBOTS_VERSION = 3;

	/**
	 * The version of the fourth recipe (the third one plus the digest of the nodes of the schema templates): the one the records that were made before the shop facts were part of the fingerprint were
	 * hashed with. The digest of the template nodes is read by this recipe and by every recipe after it.
	 */
	public const TEMPLATE_VERSION = 4;

	/**
	 * The version of the first recipe that reads the digest of the shop facts (the fifth). Every recipe after it reads them too.
	 */
	public const COMMERCE_VERSION = 5;

	/**
	 * The recipes that are no longer current and whose fingerprints are kept (see historical_fingerprint()): the only keys of an evidence map.
	 */
	public const HISTORICAL_VERSIONS = array( self::LEGACY_VERSION, self::ADVANCED_VERSION, self::ROBOTS_VERSION, self::TEMPLATE_VERSION );

	/**
	 * The columns of the post row that are taken as they are, by the label they get in the hash.
	 */
	private const PLAIN = array(
		'type'   => 'post_type',
		'status' => 'post_status',
		'name'   => 'post_name',
		'date'   => 'post_date',
	);

	/**
	 * The text columns of the post row, whose line ends are read as one, by the label they get in the hash.
	 */
	private const TEXT = array(
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
		'content' => 'post_content',
	);

	/**
	 * The fingerprint of the meaningful state of a post, by the current recipe (the recipe 5).
	 *
	 * @param object                  $post      The post as WordPress keeps it (a WP_Post, or any object with the columns of the post row; a column that is missing is an empty one).
	 * @param array<array-key, mixed> $document  The SEO document of the post (any stored value is read through MetaSchema::from_stored(); an empty array for none).
	 * @param int                     $thumbnail The ID of the featured image, 0 for none.
	 * @param string                  $advanced  The digest of the advanced schema document of the post (PostDocument::digest()), an empty text for none: no document, a document whose entries are all switched off, an inert one, or a schema module that is switched off.
	 * @param string                  $templates The digest of the nodes that the schema templates of the site make the page print (TemplateEffect::digest()), an empty text for none: no template applies, every template that does is inert or overridden, or the schema module is switched off.
	 * @param string                  $commerce  The digest of the shop facts the page states (CommerceDigest), an empty text for none: the page states no shop facts, or the shop module is switched off.
	 * @return string 64 lower case hex digits.
	 */
	public static function fingerprint( object $post, array $document, int $thumbnail, string $advanced = '', string $templates = '', string $commerce = '' ): string {
		return self::seal( self::VERSION, self::base( $post, $thumbnail ), MetaSchema::from_stored( $document ), $advanced, $templates, $commerce );
	}

	/**
	 * The fingerprint of the same state by the FIRST recipe, which knows nothing of the advanced schema and nothing of the robots fields: exactly what a record made by the recipe 1
	 * holds. It is the recipe 1 of historical_fingerprint(), with the signature it always had. It exists for one purpose, to tell whether a state that such a record describes has changed
	 * since (see the class comment); nothing new is ever recorded with it.
	 *
	 * @param object                  $post      The post as WordPress keeps it.
	 * @param array<array-key, mixed> $document  The SEO document of the post.
	 * @param int                     $thumbnail The ID of the featured image, 0 for none.
	 * @return string 64 lower case hex digits.
	 */
	public static function legacy_fingerprint( object $post, array $document, int $thumbnail ): string {
		return self::seal( self::LEGACY_VERSION, self::base( $post, $thumbnail ), MetaSchema::from_stored_historical( $document ), '' );
	}

	/**
	 * The fingerprint of a state by ONE of the recipes that are no longer current, exactly as that recipe made it: the recipe 1 (legacy_fingerprint()), the recipe 2 (the recipe 1 plus the
	 * advanced schema digest), the recipe 3 (the recipe 2 with the robots fields) or the recipe 4 (the recipe 3 plus the digest of the template nodes). Any other number, the current recipe
	 * included, has no fingerprint here: null, never a fallback to another recipe (the current one is fingerprint()).
	 *
	 * @param int                     $recipe    The recipe: LEGACY_VERSION, ADVANCED_VERSION, ROBOTS_VERSION or TEMPLATE_VERSION.
	 * @param object                  $post      The post as WordPress keeps it.
	 * @param array<array-key, mixed> $document  The SEO document of the post.
	 * @param int                     $thumbnail The ID of the featured image, 0 for none.
	 * @param string                  $advanced  The digest of the advanced schema document of the post, an empty text for none (the recipe 1 does not read it).
	 * @param string                  $templates The digest of the nodes that the schema templates of the site make the page print, an empty text for none (the recipes before the recipe 4 do not read it).
	 * @return string|null 64 lower case hex digits; null for a recipe that is not one of the four.
	 */
	public static function historical_fingerprint( int $recipe, object $post, array $document, int $thumbnail, string $advanced = '', string $templates = '' ): ?string {
		return match ( $recipe ) {
			self::LEGACY_VERSION => self::legacy_fingerprint( $post, $document, $thumbnail ),
			self::ADVANCED_VERSION => self::seal( self::ADVANCED_VERSION, self::base( $post, $thumbnail ), MetaSchema::from_stored_historical( $document ), $advanced ),
			self::ROBOTS_VERSION => self::seal( self::ROBOTS_VERSION, self::base( $post, $thumbnail ), MetaSchema::from_stored( $document ), $advanced ),
			self::TEMPLATE_VERSION => self::seal( self::TEMPLATE_VERSION, self::base( $post, $thumbnail ), MetaSchema::from_stored( $document ), $advanced, $templates ),
			default => null,
		};
	}

	/**
	 * The fingerprints of one state by ALL the recipes that are no longer current, as the exact map of the evidence a record of any of them can be judged by: the keys are LEGACY_VERSION,
	 * ADVANCED_VERSION, ROBOTS_VERSION and TEMPLATE_VERSION (1 to 4) and nothing else, each value the fingerprint of the recipe of its key (see historical_fingerprint()). All come from the
	 * same arguments, so they describe the one snapshot of the post, the SEO document, the featured image, the schema digest and the digest of the template nodes.
	 *
	 * @param object                  $post      The post as WordPress keeps it.
	 * @param array<array-key, mixed> $document  The SEO document of the post.
	 * @param int                     $thumbnail The ID of the featured image, 0 for none.
	 * @param string                  $advanced  The digest of the advanced schema document of the post, an empty text for none.
	 * @param string                  $templates The digest of the nodes that the schema templates of the site make the page print, an empty text for none (the recipes 1 to 3 do not read it).
	 * @return array<int, string> The fingerprint of the recipes 1 to 4, each 64 lower case hex digits.
	 */
	public static function historical_fingerprints( object $post, array $document, int $thumbnail, string $advanced = '', string $templates = '' ): array {
		$base = self::base( $post, $thumbnail );
		$meta = MetaSchema::from_stored_historical( $document );
		$full = MetaSchema::from_stored( $document );

		return array(
			self::LEGACY_VERSION   => self::seal( self::LEGACY_VERSION, $base, $meta, '' ),
			self::ADVANCED_VERSION => self::seal( self::ADVANCED_VERSION, $base, $meta, $advanced ),
			self::ROBOTS_VERSION   => self::seal( self::ROBOTS_VERSION, $base, $full, $advanced ),
			self::TEMPLATE_VERSION => self::seal( self::TEMPLATE_VERSION, $base, $full, $advanced, $templates ),
		);
	}

	/**
	 * The parts of the hash that no recipe differs in: the post row and the featured image, in the order every recipe has them.
	 *
	 * @param object $post      The post as WordPress keeps it.
	 * @param int    $thumbnail The ID of the featured image, 0 for none.
	 * @return list<string> The parts, labelled and length prefixed.
	 */
	private static function base( object $post, int $thumbnail ): array {
		$columns = get_object_vars( $post );
		$parts   = array();

		foreach ( self::PLAIN as $label => $column ) {
			$parts[] = self::part( $label, self::column( $columns, $column ) );
		}

		$parts[] = self::part( 'parent', (string) max( 0, (int) self::column( $columns, 'post_parent' ) ) );

		foreach ( self::TEXT as $label => $column ) {
			$parts[] = self::part( $label, str_replace( array( "\r\n", "\r" ), "\n", self::column( $columns, $column ) ) );
		}

		$parts[] = self::part( 'locked', '' === self::column( $columns, 'post_password' ) ? '0' : '1' );
		$parts[] = self::part( 'image', (string) max( 0, $thumbnail ) );

		return $parts;
	}

	/**
	 * The hash of one recipe, from the parts the caller chose for it: the recipe label first, the shared parts, the SEO document as the caller read it, the advanced schema digest
	 * from the recipe 2 on, the digest of the template nodes from the recipe 4 on and the digest of the shop facts from the recipe 5 on, each only when it is not empty. The caller (and
	 * nobody else) decides how the SEO document is read, so which reading belongs to which recipe is written once, in the public function of that recipe. A part is read from the recipe
	 * that introduced it on (its own constant), never from the current one, so a later current recipe cannot change what an older recipe hashes.
	 *
	 * @param int                        $recipe    The recipe: LEGACY_VERSION, ADVANCED_VERSION, ROBOTS_VERSION, TEMPLATE_VERSION or VERSION.
	 * @param array<int, string>         $base      The shared parts (base()).
	 * @param array<string, string|bool> $meta      The SEO document as the recipe reads it.
	 * @param string                     $advanced  The digest of the advanced schema document, an empty text for none.
	 * @param string                     $templates The digest of the nodes of the schema templates, an empty text for none (the recipes before the recipe 4 do not read it).
	 * @param string                     $commerce  The digest of the shop facts of the page, an empty text for none (the recipes before the recipe 5 do not read it).
	 *
	 * @phpstan-param list<string> $base
	 */
	private static function seal( int $recipe, array $base, array $meta, string $advanced, string $templates = '', string $commerce = '' ): string {
		$parts = array_merge( array( 'recipe:' . $recipe ), $base );

		foreach ( $meta as $field => $value ) {
			$parts[] = is_bool( $value ) ? self::part( 'meta.' . $field . '.flag', $value ? '1' : '0' ) : self::part( 'meta.' . $field, $value );
		}

		if ( $recipe >= self::ADVANCED_VERSION && '' !== $advanced ) {
			$parts[] = self::part( 'schema', $advanced );
		}

		if ( $recipe >= self::TEMPLATE_VERSION && '' !== $templates ) {
			$parts[] = self::part( 'templates', $templates );
		}

		if ( $recipe >= self::COMMERCE_VERSION && '' !== $commerce ) {
			$parts[] = self::part( 'commerce', $commerce );
		}

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	/**
	 * One labelled, length-prefixed value, so that no two different lists of values can give the same text.
	 *
	 * @param string $label The label.
	 * @param string $value The value.
	 */
	private static function part( string $label, string $value ): string {
		return $label . ':' . strlen( $value ) . ':' . $value;
	}

	/**
	 * One column of the post row as text: a text or a whole number as it is, anything else (a missing column, an array, an
	 * object, a null) as an empty text.
	 *
	 * @param array<string, mixed> $columns The columns of the post, by name.
	 * @param string               $name    The column.
	 */
	private static function column( array $columns, string $name ): string {
		$value = $columns[ $name ] ?? '';

		if ( is_string( $value ) ) {
			return $value;
		}

		return is_int( $value ) ? (string) $value : '';
	}
}
