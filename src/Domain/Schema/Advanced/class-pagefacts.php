<?php
/**
 * What the advanced schema knows about the page it is written for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Schema\Identity;

/**
 * The facts of one public page, as plain values the adapter filled: the post and its type, the terms it has (taxonomy and term ID, at most
 * Limits::TERMS_READ of them), its address, its plain title and excerpt, the address of its featured image, its stored publication and modification time,
 * the title of the site and the identifiers of the page node and of the owner node of the graph. Pure: it reads nothing; a fact that is unknown is empty.
 *
 * The terms are a bounded sample, not always the whole set: when the post has more than Limits::TERMS_READ terms only the first ones, by term ID, are given and
 * $terms_complete is false. A term that is in the list is really a term of the post; one that is not in it is NOT known to be absent while the list is
 * incomplete, so a condition on a term is judged only by the terms that were read and a template that cannot be judged because of that is reported
 * (Template::undecided(), the diagnostic "terms_incomplete") and never applied.
 *
 * The conditions of the templates are judged against these facts (Condition::matches()) and the placeholders of a template are filled from them
 * (Tokens). Nothing in here is ever stored: it is built for one request and thrown away, which is why the global templates can never hold the content
 * of a post by accident.
 */
final class PageFacts {

	/**
	 * Creates the facts.
	 *
	 * @param int                            $post_id      The ID of the post.
	 * @param string                         $post_type    The post type.
	 * @param list<array{0: string, 1: int}> $terms        The terms of the post: taxonomy and term ID.
	 * @param string                         $url          The address of the page (the one the graph describes).
	 * @param string                         $title        The plain title.
	 * @param string                         $excerpt      The plain excerpt, empty for none (and always empty for content that is not public).
	 * @param string                         $image        The address of the featured image, empty for none.
	 * @param string|null                    $published_at The stored UTC publication time as YYYY-MM-DDTHH:MM:SSZ, null for none.
	 * @param string|null                    $modified_at  The stored UTC modification time in the same form, null for none.
	 * @param string                         $site_title   The plain title of the site.
	 * @param string|null                    $page_id      The identifier of the page node of the graph, null when there is none.
	 * @param string|null                    $owner_id     The identifier of the owner node of the graph, null when the site has no explicit owner.
	 * @param bool                           $terms_complete Whether $terms is every term of the post (false when the post has more than Limits::TERMS_READ).
	 * @param array<int, string>             $custom_tokens  The variable names of the ACF mappings that apply to this page ("acf_" and the alias): declared by the settings while the mapping is on and the page is public, empty for none. Only a declared name is a placeholder here.
	 * @param array<string, string>          $custom_values  The plain text values the typed reader returned for the declared names; a declared name without an entry has no value on the page.
	 *
	 * @phpstan-param list<string> $custom_tokens
	 */
	public function __construct(
		public readonly int $post_id,
		public readonly string $post_type,
		public readonly array $terms,
		public readonly string $url,
		public readonly string $title,
		public readonly string $excerpt,
		public readonly string $image,
		public readonly ?string $published_at,
		public readonly ?string $modified_at,
		public readonly string $site_title,
		public readonly ?string $page_id,
		public readonly ?string $owner_id,
		public readonly bool $terms_complete = true,
		public readonly array $custom_tokens = array(),
		public readonly array $custom_values = array(),
	) {
	}

	/**
	 * Whether the post has the term.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $term_id  The term ID.
	 */
	public function has_term( string $taxonomy, int $term_id ): bool {
		foreach ( $this->terms as $term ) {
			if ( $term[0] === $taxonomy && $term[1] === $term_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The identifier of a node of this page under a key (see Identity), or null when the address cannot make one.
	 *
	 * @param string $key The stable key of the node.
	 */
	public function id( string $key ): ?string {
		return Identity::from_url( $this->url, $key );
	}
}
