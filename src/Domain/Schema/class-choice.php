<?php
/**
 * The per object choices of the structured data of one page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\MetaSchema;

/**
 * What the owner of one post, page or term chose for its structured data, as plain values: the kind of page it states about
 * itself (WebPage, AboutPage, ContactPage, CollectionPage or ProfilePage), the article type a standard post states (Article,
 * BlogPosting, NewsArticle, or "none" for a post that states no article) and whether the breadcrumb trail of the page is
 * written at all. Nothing that was not chosen is invented: an unset choice is null (or true for the breadcrumb switch), and
 * the builder that reads it applies the defaults of the product (a WebPage, a BlogPosting for a standard post, a trail).
 *
 * What it is: a pure, stateless reader of one clean per object document (the array MetaSchema::from_stored() or
 * MetaRepository::get() gives, only the fields that are set). It reads no setting, request, clock or global, adds no hook and
 * keeps nothing between calls. A value that is not exactly one of the listed words (another spelling or case, a number, a list,
 * an object) is read as "not chosen"; it never raises and never repairs: the stored document is validated where it is written,
 * and this class only refuses to trust what it did not check. The breadcrumb switch is off only for the boolean false; any other
 * value, a missing one included, leaves the trail on.
 *
 * What it is not: it decides nothing about visibility, ownership or whether a type fits a page. Whether an article type can be
 * used on a given page (only the first page of a public standard post can state one), and whether a trail exists, are the
 * builder's gates; a choice of an article type on a page, a term or a custom post type is simply not used there.
 */
final class Choice {

	/**
	 * Creates the choices; use none() or from_document().
	 *
	 * @param string|null $page       The chosen kind of page, one of MetaSchema::SCHEMA_PAGE_TYPES, or null when nothing was chosen.
	 * @param string|null $article    The chosen article type, one of MetaSchema::SCHEMA_ARTICLE_TYPES, or null when nothing was chosen.
	 * @param bool        $breadcrumb Whether the breadcrumb trail is written: true unless it was switched off.
	 */
	private function __construct(
		public readonly ?string $page,
		public readonly ?string $article,
		public readonly bool $breadcrumb,
	) {
	}

	/**
	 * No choice at all: every default of the product applies.
	 */
	public static function none(): self {
		return new self( null, null, true );
	}

	/**
	 * The choices of one stored per object document.
	 *
	 * @param array<array-key, mixed> $document The clean document of the object (only the fields that are set); anything else in it is ignored.
	 */
	public static function from_document( array $document ): self {
		return new self(
			self::word( $document['schema_page'] ?? null, MetaSchema::SCHEMA_PAGE_TYPES ),
			self::word( $document['schema_article'] ?? null, MetaSchema::SCHEMA_ARTICLE_TYPES ),
			false !== ( $document['schema_breadcrumb'] ?? null )
		);
	}

	/**
	 * The value when it is exactly one of the listed words, null for anything else.
	 *
	 * @param mixed    $value The stored value, any type.
	 * @param string[] $words The listed words.
	 */
	private static function word( mixed $value, array $words ): ?string {
		return is_string( $value ) && in_array( $value, $words, true ) ? $value : null;
	}
}
