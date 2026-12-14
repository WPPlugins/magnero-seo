<?php
/**
 * A module that writes nodes of its own into the page graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

/**
 * What the shop and local modules offer so that their nodes can live in the one graph of the page instead of in a script of their own. The graph is
 * the only thing that decides: a contributor is asked for its nodes, the shared validator judges them with everything else, and only when the whole
 * composed graph was valid, encoded and really printed does the contributor learn that its nodes are in the page.
 *
 *  - key(): a short stable name ("product", "local"); the key of the contributor in Composition.
 *  - types(): the types of the advanced schema whose manual entries the contributor makes redundant while it writes nodes for the page ("Product", or
 *    "LocalBusiness"). A manual entry of such a type is not written when the contributor has nodes for the page, so the same entity is never written
 *    twice with two sets of facts.
 *  - nodes(): the nodes the contributor would write for the current page right now, under exactly the gates it has always had (its switches, the head
 *    ownership, the page view, indexability); empty when it would write nothing. It is a read: it marks nothing, replaces nothing and keeps nothing
 *    that a caller who only previews (the admin, a tool) could trip over.
 *  - emitted(): called once, after the composed script that holds some of its nodes was printed, with the nodes that are in the printed graph. Only now
 *    may the contributor do what depends on its nodes being on the page (the shop plugin's own markup is replaced only for a product that is written).
 *
 * If the graph that holds a contributor's nodes cannot be printed for any reason, the contributor prints its own script exactly as before (see
 * Composition): nothing is lost, and nothing is printed twice.
 */
interface NodeContributor {

	/**
	 * The stable name of the contributor.
	 */
	public function key(): string;

	/**
	 * The types of the advanced schema that this contributor writes by itself.
	 *
	 * @return list<string>
	 */
	public function types(): array;

	/**
	 * The nodes the contributor would write for the current page.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes(): array;

	/**
	 * Tells the contributor that its nodes were printed in the graph of the page.
	 *
	 * @param array<int, array<string, mixed>> $nodes The nodes of this contributor that are in the printed graph.
	 */
	public function emitted( array $nodes ): void;
}
