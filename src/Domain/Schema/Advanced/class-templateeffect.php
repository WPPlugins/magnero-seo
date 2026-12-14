<?php
/**
 * What the template library does to a page, as far as the sitemap lastmod needs to know.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * The pure half of the propagation of a change of the schema templates to the lastmod of the pages: it says which templates really changed between two states of the library, which posts
 * the old and the new condition of those templates can reach, and what the nodes of the templates of one page are worth as a digest. It reads nothing, stores nothing and asks no clock.
 *
 * "Effective": a template changes the output of a page only when it is on, has at least one condition (a template without one applies to nothing) and has at least one entry that is on. Anything
 * else is inert: it may be edited, renamed, switched off and on, or given an entry that is off, and no page prints one node more or less, so nothing moves a date. The name of a template is never
 * part of what it does. A change is therefore a change of the view (view()): the identifier of every effective template with the hash of everything it does (its priority, its conditions or rule
 * and its entries), and only a template whose hash differs, or that appears or disappears from the view, is a changed template (changed()).
 *
 * Which posts to look at (selectors()): the posts that the OLD condition of a changed template reached and the posts that its NEW condition reaches, as the cheap selectors of Rule (this post,
 * the posts of this term, the posts of this type), because a post that was reached only before (the condition moved away from it) changed as much as one that is reached only now. At most
 * Limits::PROPAGATION_SELECTORS of them, in a fixed order; more is reported as incomplete, never cut silently.
 *
 * What a page prints from the templates is digested from the nodes alone (digest()): the nodes of the validated graph whose identifier says they came from a template, in the order the page prints
 * them. The digest of a page that no template touches is the empty text, the same state as a module that is switched off.
 */
final class TemplateEffect {

	/**
	 * The shape of the "@id" of a node that a template wrote: "...#magneroseo-adv-t<template>-<entry>" (the entries of a post have "-p-").
	 */
	private const NODE_ID = '/#magneroseo-adv-t[a-z][a-z0-9]{0,15}-[a-z][a-z0-9]{0,15}\z/';

	/**
	 * Whether the template can change a page: it is on, it has a condition (or a rule) and an entry that is on.
	 *
	 * @param Template $template The template.
	 */
	public static function effective( Template $template ): bool {
		if ( ! $template->enabled || array() === $template->selectors() ) {
			return false;
		}

		foreach ( $template->entries as $entry ) {
			if ( $entry->enabled ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the effective templates of a library do, by identifier: the hash of everything a template does (its name is not part of it).
	 *
	 * @param TemplateDocument|null $library The library, null for none.
	 * @return array<string, string>
	 */
	public static function view( ?TemplateDocument $library ): array {
		$view = array();

		foreach ( null === $library ? array() : $library->all() as $template ) {
			if ( ! self::effective( $template ) ) {
				continue;
			}

			$plain = $template->to_array();

			unset( $plain['name'] );

			$view[ $template->id ] = Canonical::hash( $plain );
		}

		return $view;
	}

	/**
	 * The identifiers of the templates whose effect differs between two states of the library (one that appears, one that disappears and one that does something else), in byte order.
	 *
	 * @param TemplateDocument|null $before The library before, null for none.
	 * @param TemplateDocument|null $after  The library after, null for none.
	 * @return list<string>
	 */
	public static function changed( ?TemplateDocument $before, ?TemplateDocument $after ): array {
		$old = self::view( $before );
		$new = self::view( $after );
		$ids = array();

		foreach ( array_merge( array_keys( $old ), array_keys( $new ) ) as $id ) {
			if ( ( $old[ $id ] ?? null ) !== ( $new[ $id ] ?? null ) ) {
				$ids[ $id ] = $id;
			}
		}

		ksort( $ids, SORT_STRING );

		return array_values( $ids );
	}

	/**
	 * The selectors of the posts that the changed templates can reach, by their old and by their new condition.
	 *
	 * @param TemplateDocument|null $before The library before, null for none.
	 * @param TemplateDocument|null $after  The library after, null for none.
	 * @return array{selectors: list<array{kind: string, subject: string, id: int}>, complete: bool}
	 */
	public static function selectors( ?TemplateDocument $before, ?TemplateDocument $after ): array {
		$found = array();

		foreach ( self::changed( $before, $after ) as $id ) {
			foreach ( array( $before, $after ) as $library ) {
				$template = null === $library ? null : $library->get( $id );

				if ( null !== $template && self::effective( $template ) ) {
					$found = array_merge( $found, $template->selectors() );
				}
			}
		}

		return self::bounded( $found );
	}

	/**
	 * The selectors of the posts that any effective template of a library can reach (what a switch of the whole schema module can change).
	 *
	 * @param TemplateDocument|null $library The library, null for none.
	 * @return array{selectors: list<array{kind: string, subject: string, id: int}>, complete: bool}
	 */
	public static function everything( ?TemplateDocument $library ): array {
		$found = array();

		foreach ( null === $library ? array() : $library->all() as $template ) {
			if ( self::effective( $template ) ) {
				$found = array_merge( $found, $template->selectors() );
			}
		}

		return self::bounded( $found );
	}

	/**
	 * The nodes that templates wrote, out of the nodes of a validated graph: the order is kept.
	 *
	 * @param array<array-key, mixed> $nodes The nodes.
	 * @return list<array<array-key, mixed>>
	 */
	public static function template_nodes( array $nodes ): array {
		$out = array();

		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && is_string( $node['@id'] ?? null ) && 1 === preg_match( self::NODE_ID, $node['@id'] ) ) {
				$out[] = $node;
			}
		}

		return $out;
	}

	/**
	 * The digest of what the templates make a page print: the empty text when no node came from a template, else the SHA-256 of the nodes in the order they are printed.
	 *
	 * @param array<array-key, mixed> $nodes The nodes of the validated graph of the page (any of them; only those of templates count).
	 */
	public static function digest( array $nodes ): string {
		$own = self::template_nodes( $nodes );

		return array() === $own ? '' : Canonical::hash( $own );
	}

	/**
	 * Whether any effective template has a condition on a term of the taxonomy, anywhere in it (a rule included): the pages whose terms of that taxonomy change are then pages whose templates may
	 * change.
	 *
	 * @param TemplateDocument|null $library  The library, null for none.
	 * @param string                $taxonomy The taxonomy slug.
	 */
	public static function watches( ?TemplateDocument $library, string $taxonomy ): bool {
		return self::reaches( $library, $taxonomy, 0 );
	}

	/**
	 * Whether any effective template has a condition on this very term, anywhere in it: deleting the term changes the pages that had it.
	 *
	 * @param TemplateDocument|null $library  The library, null for none.
	 * @param string                $taxonomy The taxonomy slug.
	 * @param int                   $term_id  The term ID.
	 */
	public static function references( ?TemplateDocument $library, string $taxonomy, int $term_id ): bool {
		return $term_id > 0 && self::reaches( $library, $taxonomy, $term_id );
	}

	/**
	 * Whether an effective template has a term condition on a taxonomy, on one term of it or (with a zero ID) on any.
	 *
	 * @param TemplateDocument|null $library  The library, null for none.
	 * @param string                $taxonomy The taxonomy slug.
	 * @param int                   $term_id  The term ID, 0 for any term of the taxonomy.
	 */
	private static function reaches( ?TemplateDocument $library, string $taxonomy, int $term_id ): bool {
		foreach ( null === $library ? array() : $library->all() as $template ) {
			if ( ! self::effective( $template ) ) {
				continue;
			}

			foreach ( null === $template->rule ? $template->conditions : $template->rule->leaves() as $condition ) {
				if ( Condition::TERM === $condition->kind && $taxonomy === $condition->subject && ( 0 === $term_id || $term_id === $condition->id ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The selectors without repeats, in the fixed order of Rule::unique(), at most Limits::PROPAGATION_SELECTORS of them.
	 *
	 * @param list<array{kind: string, subject: string, id: int}> $found The selectors found.
	 * @return array{selectors: list<array{kind: string, subject: string, id: int}>, complete: bool}
	 */
	private static function bounded( array $found ): array {
		$unique = Rule::unique( $found );

		return array(
			'selectors' => array_slice( $unique, 0, Limits::PROPAGATION_SELECTORS ),
			'complete'  => count( $unique ) <= Limits::PROPAGATION_SELECTORS,
		);
	}
}
