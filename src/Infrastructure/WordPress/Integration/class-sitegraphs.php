<?php
/**
 * The unregistered Bootstrap graph of the site that WordPress is on, one per observed site frame.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use InvalidArgumentException;
use LogicException;
use MagneroSEO\Bootstrap;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use Throwable;

/**
 * Selects and keeps the graph (Bootstrap::compose()) of the site that is current NOW, for the whole observed frame and not for a blog ID: the database object itself, the blog, the names of the options, users
 * and user meta tables and the prefix, as the existing AuthorityContext observes them. A site with the same blog ID but another database object or other table names is another frame and never reuses a graph. The
 * provider registers nothing, hooks nothing, switches no site, resets no cache, writes no row, boots no module and resolves no facade; it neither reads nor replaces the booted instance of Bootstrap. It is a
 * construction and selection component, not the finished routing of a network: no callback is rerouted by it.
 *
 * The constructor stores the factory and the limit only and reads no environment. get() takes a fresh AuthorityContext::pinned() at every call (no actor and no context is kept between calls except inside a cached
 * entry), enters it and refuses a context that is closed or unknown. A cached entry owns the context it captured, the immutable snapshot of it and its graph, so the database object of a frame is retained and its
 * identity cannot be recycled by another object. A cache hit needs the fresh snapshot to be strictly equal to the stored one (same objects, same strings), and the stored context, the origin of the graph itself and the
 * fresh context are all asked again before the graph is handed out. A context that does not match never evicts or overwrites a cached graph of another frame.
 *
 * A miss refuses when the provider is full BEFORE the factory is called (there is no eviction: the limit counts the distinct frames this provider has kept), makes the graph through the stored factory only and keeps it
 * only when it is a Bootstrap, its own origin is the current site and the captured context still holds, checked again immediately before it is kept and returned. A failed factory, a graph of the wrong type, a context
 * that drifted and a graph of a foreign origin keep nothing, so the original frame may try again; nothing is rolled back, because whatever a custom factory did before it failed cannot be undone here. The factory
 * (Bootstrap::compose by default) reads stored preferences and module switches: building is not read-free. One latch covers the ENTIRE get(), the fresh capture, the getters of the environment and the checks of a
 * hit included: it is set before any environment call and cleared in finally, and a call that comes from inside get() is refused instead of starting a second observation or build.
 *
 * Every refusal and every failure of get() is the one LogicException below; no message, previous exception or snapshot data of the environment or of the factory is exposed. Known limits, stated and not hidden: those
 * of AuthorityContext (the physical database behind an object, a routing that two sites share under the same names, an away-and-back switch nobody can see and the absence of proof for a whole network), and the
 * atomicity of any callback.
 */
final class SiteGraphs {

	/**
	 * The number of distinct site frames a provider keeps when no limit is given.
	 */
	public const DEFAULT_LIMIT = 128;

	/**
	 * The largest limit a provider accepts.
	 */
	public const MAX_LIMIT = 1024;

	/**
	 * The factory of a graph.
	 *
	 * @var Closure
	 *
	 * @phpstan-var Closure(): mixed
	 */
	private readonly Closure $compose;

	/**
	 * The number of frames this provider may keep.
	 *
	 * @var int
	 */
	private readonly int $limit;

	/**
	 * The kept graphs, one per observed frame: the context that captured it, the snapshot of that context and the graph. No entry is ever removed or replaced.
	 *
	 * @var list<array{context: AuthorityContext, snapshot: array{db: \wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}, graph: Bootstrap}>
	 */
	private array $entries = array();

	/**
	 * Whether get() is running right now (a call from inside it is refused).
	 *
	 * @var bool
	 */
	private bool $resolving = false;

	/**
	 * Stores the factory and the limit; nothing of the environment is read or built here.
	 *
	 * @param Closure|null $compose The factory of a graph; null is Bootstrap::compose().
	 * @param int          $limit   The number of distinct site frames kept, 1 to MAX_LIMIT.
	 *
	 * @phpstan-param (Closure(): mixed)|null $compose
	 *
	 * @throws InvalidArgumentException When the limit is outside 1 to MAX_LIMIT.
	 */
	public function __construct( ?Closure $compose = null, int $limit = self::DEFAULT_LIMIT ) {
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			throw new InvalidArgumentException( 'The site graph limit is invalid.' );
		}

		$this->compose = $compose ?? Bootstrap::compose( ... );
		$this->limit   = $limit;
	}

	/**
	 * The graph of the site that is current now: the kept one for the same observed frame, otherwise a new one made by the factory and kept. Nothing is registered by it.
	 *
	 * @throws LogicException When the site cannot be observed, the call comes from inside get(), the provider is full, the factory fails or returns anything but a Bootstrap, or the site or the origin of the graph is not
	 *                        the observed one; always the same fixed message.
	 */
	public function get(): Bootstrap {
		if ( $this->resolving ) {
			throw self::unavailable();
		}

		$this->resolving = true;

		try {
			return $this->resolve();
		} catch ( Throwable ) {
			// No message and no previous exception: they may carry a value of the environment or of a custom factory.
			throw self::unavailable();
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * The body of get(), under its latch: observe, look for the frame, otherwise build it.
	 *
	 * @throws LogicException When anything is refused (normalised by get()).
	 */
	private function resolve(): Bootstrap {
		$context  = AuthorityContext::pinned();
		$snapshot = $context->enter();

		if ( null === $snapshot ) {
			throw self::unavailable();
		}

		foreach ( $this->entries as $entry ) {
			if ( $entry['snapshot'] !== $snapshot ) {
				continue;
			}

			// The same frame: the context that captured it, the graph's own origin and the fresh context must all still be the site. A mismatch refuses; the entry is neither dropped nor replaced.
			if ( $entry['context']->enter() !== $entry['snapshot'] || ! $entry['graph']->in_current_site() || $context->enter() !== $snapshot ) {
				throw self::unavailable();
			}

			return $entry['graph'];
		}

		// A new frame: a full provider refuses before the factory is called and keeps what it has.
		if ( count( $this->entries ) >= $this->limit ) {
			throw self::unavailable();
		}

		$graph = ( $this->compose )();

		// Immediately before the graph is kept and returned: the right type, an origin that is the current site and a captured context that still holds (asked last, after the getters of the origin).
		if ( ! $graph instanceof Bootstrap || ! $graph->in_current_site() || $context->enter() !== $snapshot ) {
			throw self::unavailable();
		}

		$this->entries[] = array(
			'context'  => $context,
			'snapshot' => $snapshot,
			'graph'    => $graph,
		);

		return $graph;
	}

	/**
	 * The one refusal of get().
	 */
	private static function unavailable(): LogicException {
		return new LogicException( 'The site graph is unavailable.' );
	}
}
