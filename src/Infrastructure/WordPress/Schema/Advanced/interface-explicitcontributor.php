<?php
/**
 * A module that can write the nodes of a page that is described by an explicit context.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Resolution;

/**
 * The additive half of NodeContributor for an output that does not run on a page view of the main query: the public projection of a page (a REST route, an MCP
 * tool) describes ONE stored object and gives its context and its resolution explicitly, so nothing may be read from the main query, a conditional tag, the queried
 * object or the global post. It is a separate interface on purpose, so that every NodeContributor that exists (and every test double of one) keeps working unchanged: a
 * contributor that does not implement it is simply not asked for an explicit page, and then writes no node there.
 *
 *  - nodes_for(): the nodes the contributor would write for the page the context describes, under exactly the gates it has for a page view (its switches, the head ownership,
 *    the indexability of the resolution), with the facts of the context instead of the query. It is a read: it marks nothing, replaces nothing, takes nobody in Composition
 *    and keeps nothing between two calls; empty when it would write nothing.
 */
interface ExplicitContributor extends NodeContributor {

	/**
	 * The nodes the contributor would write for the page a context describes.
	 *
	 * @param Context    $context    The context of the page, built from the stored object and not from the main query.
	 * @param Resolution $resolution The shared resolution of that same page.
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes_for( Context $context, Resolution $resolution ): array;
}
