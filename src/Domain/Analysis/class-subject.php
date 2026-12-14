<?php
/**
 * Everything the rules know about one object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Analysis\Policy\Language;
use MagneroSEO\Domain\Analysis\Policy\RenderProvenance;

/**
 * The facts of one post the analysis runs on. It is built by the WordPress side (stored title, the title and description
 * the head prints, the body read by HtmlExtractor, the focus keyphrases) and carries no behaviour; the rules only
 * read it. Nothing here is a raw HTML string.
 *
 * The body is the text the content source chose (rendered blocks and shortcodes, a builder's output, or the saved text when the policy asks for it); `render` says which
 * and how completely (ANA-02, ADM-10), and it is part of the fingerprint, so the same words reached by a partial fallback are never taken for a complete render.
 * `structure` says how much of the body is in lists and in tables, so that a text made of them is not judged by the rules of running prose (ANA-03).
 */
final class Subject {

	/**
	 * Creates the subject.
	 *
	 * @param int                   $id             Post id.
	 * @param string                $post_type      Post type slug.
	 * @param string                $locale         WordPress locale of the content, for example tr_TR.
	 * @param string                $title          The title of the post, plain text.
	 * @param string                $seo_title      The document title the head prints (the template already applied), plain text.
	 * @param string                $description    The meta description the head prints, empty when there is none.
	 * @param string                $slug           The post name (the last part of its address).
	 * @param string                $url            The absolute address of the post, empty when unknown.
	 * @param string                $home_url       The absolute address of the site.
	 * @param bool                  $noindex        Whether the head asks search engines not to index the post.
	 * @param ContentFacts          $content        The facts of the body.
	 * @param Focus|null            $focus          The focus keyphrases, null when none were saved.
	 * @param string|null           $featured_alt   The alt text of the featured image, '' when it has none, null when there is no featured image.
	 * @param array<int, int>|null  $reuse          Ids of the other PUBLIC posts with the same focus keyphrase, null when this was not looked up. Only their number is ever stored.
	 * @param RenderProvenance|null $render         Where the body came from and how completely, null when it is not known (an analysis made before this was recorded).
	 * @param array|null            $structure      The words of the body inside list items and inside table cells, null when they were not counted.
	 * @param bool|null             $reuse_complete Whether the look-up of $reuse reached the end of the candidates, null when it was not looked up.
	 *
	 * @phpstan-param array{list_words: int, table_words: int}|null $structure
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $post_type,
		public readonly string $locale,
		public readonly string $title,
		public readonly string $seo_title,
		public readonly string $description,
		public readonly string $slug,
		public readonly string $url,
		public readonly string $home_url,
		public readonly bool $noindex,
		public readonly ContentFacts $content,
		public readonly ?Focus $focus = null,
		public readonly ?string $featured_alt = null,
		public readonly ?array $reuse = null,
		public readonly ?RenderProvenance $render = null,
		public readonly ?array $structure = null,
		public readonly ?bool $reuse_complete = null,
	) {
	}

	/**
	 * Whether the content is Turkish.
	 */
	public function is_turkish(): bool {
		return Fold::is_turkish( $this->locale );
	}

	/**
	 * The language the readability rules are chosen by (see Language): "tr", "en", or "" when no rule set exists for the locale.
	 */
	public function language(): string {
		return Language::of( $this->locale );
	}

	/**
	 * Whether the object is marked as a cornerstone.
	 */
	public function is_cornerstone(): bool {
		return null !== $this->focus && $this->focus->cornerstone;
	}

	/**
	 * The same subject with the other public posts that share its focus keyphrase.
	 *
	 * @param array<int, int> $reuse    Ids of the other posts.
	 * @param bool|null       $complete Whether the look-up reached the end of the candidates.
	 */
	public function with_reuse( array $reuse, ?bool $complete = null ): self {
		return new self(
			$this->id,
			$this->post_type,
			$this->locale,
			$this->title,
			$this->seo_title,
			$this->description,
			$this->slug,
			$this->url,
			$this->home_url,
			$this->noindex,
			$this->content,
			$this->focus,
			$this->featured_alt,
			$reuse,
			$this->render,
			$this->structure,
			$complete
		);
	}

	/**
	 * A short fingerprint of everything the result depends on, so that an unchanged object is not written again. It covers
	 * the texts, the structure the rules read, the analysis version, the provenance of the body (who made it and how completely) and, when given, what else the result
	 * depends on (the digest of the policy); it is not a security hash.
	 *
	 * @param string $extra What else the result depends on, for example the digest of the effective policy; empty for nothing.
	 */
	public function fingerprint( string $extra = '' ): string {
		$parts = array(
			Analyzer::VERSION,
			Fold::VERSION,
			Fold::normalises() ? 'n' : '-',
			$this->locale,
			$this->title,
			$this->seo_title,
			$this->description,
			$this->slug,
			$this->url,
			$this->noindex ? '1' : '0',
			$this->content->text,
			implode( "\n", $this->content->paragraphs ),
			implode( '|', array_map( static fn ( array $heading ): string => $heading['level'] . ':' . $heading['text'], $this->content->headings ) ),
			implode( '|', array_map( static fn ( LinkFact $link ): string => $link->href . ' ' . $link->text . ' ' . implode( ',', $link->rel ), $this->content->links ) ),
			implode( '|', array_map( static fn ( ContentImage $image ): string => $image->src . ' ' . ( $image->alt ?? "\x00" ) . ' ' . ( $image->title ?? "\x00" ), $this->content->images ) ),
			$this->content->truncated ? 't' : '-',
			null === $this->focus ? '' : (string) $this->focus->to_document( $this->is_turkish() ),
			null === $this->featured_alt ? '-' : $this->featured_alt,
			null === $this->reuse ? '-' : implode( ',', $this->reuse ) . ( true === $this->reuse_complete ? '+' : '~' ),
			null === $this->render ? '-' : $this->render->fingerprint(),
			null === $this->structure ? '-' : $this->structure['list_words'] . '/' . $this->structure['table_words'],
			$extra,
		);

		return substr( sha1( implode( "\x1F", $parts ) ), 0, 16 );
	}
}
