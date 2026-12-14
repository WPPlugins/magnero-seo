<?php
/**
 * Composes the advanced schema into the graph of the page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Schema\Advanced\Composer;
use MagneroSEO\Domain\Schema\Advanced\Diagnostic;
use MagneroSEO\Domain\Schema\Advanced\PageFacts;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\Template;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Schema\GraphValidator;
use Throwable;
use WP_Post;

/**
 * The runtime of the advanced schema: the one place that turns the stored entries, the templates and the nodes of the shop and local modules into
 * the extra nodes of the one graph of a page, and that settles what happens to each of them. It is called by the schema head output only after that
 * output has built a graph that has its page (so a page that is not public, a noindex page, a password protected page, a search or a not found page,
 * and any page while the schema switch is off, never reach it), and it reads nothing at construction.
 *
 * What it reads for a page, cheapest first: the schema document of the post (one meta row, already in the meta cache the SEO document filled), then the
 * templates (one option, once per request, only when the post does not say "off"), then the facts of the page (terms through the term cache, the address
 * of the featured image) and the stored content of the post for the visible content policy. An absent document and no matching template cost nothing
 * more than the first read. A stored document that is newer than this build or damaged (BLOCKED, CORRUPT) is not used at all, and the templates are
 * not applied to that post either: nothing is guessed from data that cannot be read.
 *
 * Composition with the shop and local modules (NodeContributor): their nodes are asked for first; a manual entry of a type that a contributor writes
 * for this page (a Product on a product page, a LocalBusiness on the page of a location) is not written (Composer, "automatic_source"). Then the graph
 * is built with their nodes and the advanced nodes together. A contributor whose nodes did not all survive the shared validator is left out and the graph is
 * built again without it, so the contributor prints its own script as it always did; only a contributor whose nodes are all in the validated graph is
 * reported as included. commit() is the only thing that marks a contributor as taken, and it is called only after the script was really printed. A graph
 * that owns a CompositionState injects it, and then commit() takes in that state (guarded by its origin and an optional allow closure) and never in the static
 * Composition, which only a standalone caller without a state still uses.
 *
 * Explicit mode (the optional last argument of build()): the public projection of ONE stored object (a REST route, an MCP tool) has no page view, so the contributors are asked
 * for the page the context describes (ExplicitContributor::nodes_for()) instead of for the current page of the main query (NodeContributor::nodes()); a contributor that does not
 * implement the explicit half is not asked and writes no node there. Everything else is the same code with the same gates: the entries of the post and the templates read the
 * context, the validator judges the whole graph, and a contributor whose nodes did not all survive is left out. Explicit mode only reads: it never calls commit(), takes nobody in
 * Composition and is told nothing about what was printed.
 */
final class AdvancedGraph {

	/**
	 * Whether a guarded commit() of this graph is running: a call that re-enters it does nothing.
	 *
	 * @var bool
	 */
	private bool $committing = false;

	/**
	 * Creates the service.
	 *
	 * @param PostDocuments               $documents    The storage of the schema documents of the posts.
	 * @param TemplateStore               $templates    The storage of the template document of the site.
	 * @param PageFactsReader             $facts        The reader of the facts of a page.
	 * @param array<int, NodeContributor> $contributors The modules that write nodes of their own (the shop and the local business module), none by default.
	 * @param Closure|null                $clock        Gives the current Unix time; time() when null.
	 * @param CompositionState|null       $composition  The state of the graph that owns this service: commit() takes the contributors in it and never in the static Composition. Null keeps the static Composition (a standalone caller).
	 */
	public function __construct(
		private readonly PostDocuments $documents,
		private readonly TemplateStore $templates,
		private readonly PageFactsReader $facts,
		private readonly array $contributors = array(),
		private readonly ?Closure $clock = null,
		private readonly ?CompositionState $composition = null,
	) {
	}

	/**
	 * The graph of the request with the advanced nodes, or null when there is nothing to add.
	 *
	 * @param Context     $context    The context of the request.
	 * @param Resolution  $resolution The shared resolution of the same request.
	 * @param string|null $owner_id  The identifier of the owner node of the graph, null when there is none.
	 * @param Closure     $build      Receives the list of extra nodes and gives back the validated graph: array{nodes, diagnostics} (GraphBuilder::build() with everything the caller chose).
	 * @param bool        $explicit   Whether the page is described by the context alone (the contributors are asked for it through ExplicitContributor::nodes_for()), false for the current page of the main query.
	 * @return array{graph: array{nodes: array<int, array<string, mixed>>, diagnostics: string[]}, included: array<string, array<int, array<string, mixed>>>}|null
	 *
	 * @phpstan-param Closure(array<int, array<string, mixed>>): array{nodes: array<int, array<string, mixed>>, diagnostics: string[]} $build
	 */
	public function build( Context $context, Resolution $resolution, ?string $owner_id, Closure $build, bool $explicit = false ): ?array {
		$active = $explicit ? $this->contributed( $context, $resolution ) : $this->contributed();
		$types  = array();

		foreach ( $active as $item ) {
			foreach ( $item['contributor']->types() as $type ) {
				$types[ $type ] = true;
			}
		}

		$own = $this->own( $context, $resolution, $owner_id, $types );

		if ( array() === $own && array() === $active ) {
			return null;
		}

		$keys = array_keys( $active );

		do {
			$extra = array();

			foreach ( $keys as $key ) {
				foreach ( $active[ $key ]['nodes'] as $node ) {
					$extra[] = $node;
				}
			}

			foreach ( $own as $node ) {
				$extra[] = $node;
			}

			$graph  = $build( $extra );
			$ids    = array_column( $graph['nodes'], '@id' );
			$failed = array();

			foreach ( $keys as $key ) {
				$wanted = array_column( $active[ $key ]['nodes'], '@id' );

				if ( count( $wanted ) !== count( $active[ $key ]['nodes'] ) || array() !== array_diff( $wanted, $ids ) ) {
					$failed[] = $key;
				}
			}

			$keys = array_values( array_diff( $keys, $failed ) );
		} while ( array() !== $failed );

		$included = array();

		foreach ( $keys as $key ) {
			$wanted = array_column( $active[ $key ]['nodes'], '@id' );

			foreach ( $graph['nodes'] as $node ) {
				if ( in_array( $node['@id'], $wanted, true ) ) {
					$included[ $key ][] = $node;
				}
			}
		}

		return array(
			'graph'    => $graph,
			'included' => $included,
		);
	}

	/**
	 * Tells the contributors whose nodes are in the printed graph that they are: marks each as taken for this page (so that its own script prints nothing)
	 * and lets it do what depends on being written. Called once, only after the script was really printed; never for a preview, a failed write or a graph
	 * that was not printed.
	 *
	 * Without an injected state and without an allow closure this is the legacy loop, unchanged (the static Composition). With an injected state the contributor is taken in that state, never in the static
	 * Composition, and only when the state accepts the take (the scope was issued by it and its origin holds); a contributor that is not taken is never told that it was emitted. With an allow closure only a
	 * literal true lets the commit go on. The state's origin and the allow closure are asked before the key of each contributor, again right after the key was read (that is also the proof before the take) and
	 * once more before emitted(), and right after emitted() (also for the last contributor and also when it threw); a key is read once. A false answer, a throw or a site that moved stops this commit at once:
	 * nobody after it is asked, taken or told. A guarded commit sets an instance latch before it asks anything, so an allow closure or a contributor that calls commit() of this graph again, with any arguments (also
	 * the two-argument form), gets nothing done by that inner call; the latch is released when the commit ends, whatever way. A plain call while no guarded commit runs is the legacy loop. A contributor whose key() or emitted() throws stays private to it, and the commit goes on with the next one while the origin and
	 * the allow closure still hold. What an emitted() did before it threw or before the site moved is not undone.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $included The nodes of the contributors that are in the printed graph, by key.
	 * @param string                                          $scope    The scope of the page (CompositionState::scope(), or Composition::scope() without an injected state).
	 * @param Closure|null                                    $allow    Gives true while this commit may go on; only a literal true counts. Null asks for nothing.
	 *
	 * @phpstan-param (Closure(): mixed)|null $allow
	 */
	public function commit( array $included, string $scope, ?Closure $allow = null ): void {
		// A guarded commit of this graph is running: a call that re-enters from its allow closure or a contributor gets nothing done, whatever its own arguments are (it cannot fall back to the legacy loop).
		if ( $this->committing ) {
			return;
		}

		if ( null === $this->composition && null === $allow ) {
			$this->commit_legacy( $included, $scope );

			return;
		}

		// The latch is set before anything outside is asked.
		$this->committing = true;

		try {
			$this->commit_guarded( $included, $scope, $allow );
		} finally {
			$this->committing = false;
		}
	}

	/**
	 * The guarded commit (an injected state, an allow closure or both): see commit().
	 *
	 * @param array<string, array<int, array<string, mixed>>> $included The nodes of the contributors that are in the printed graph, by key.
	 * @param string                                          $scope    The scope of the page.
	 * @param Closure|null                                    $allow    The allow closure of the commit.
	 *
	 * @phpstan-param (Closure(): mixed)|null $allow
	 */
	private function commit_guarded( array $included, string $scope, ?Closure $allow ): void {
		$proven = false;

		foreach ( $this->contributors as $contributor ) {
			// Right after an emitted() the guard was already asked, so it is not asked a second time before the next key.
			if ( ! $proven && ! $this->may( $allow ) ) {
				return;
			}

			$proven = false;

			try {
				$key = $contributor->key();
			} catch ( Throwable ) {
				$key = null;
			}

			if ( ! $this->may( $allow ) ) {
				return;
			}

			if ( ! is_string( $key ) || ! isset( $included[ $key ] ) || ! is_array( $included[ $key ] ) ) {
				continue;
			}

			if ( null === $this->composition ) {
				Composition::take( $key, $scope );
			} elseif ( ! $this->composition->take( $key, $scope ) ) {
				continue;
			}

			if ( ! $this->may( $allow ) ) {
				return;
			}

			try {
				$contributor->emitted( $included[ $key ] );
			} catch ( Throwable ) {
				// What the contributor throws stays private to it; the guard is asked at once, as after a call that returned.
				if ( ! $this->may( $allow ) ) {
					return;
				}

				$proven = true;

				continue;
			}

			// The guard is asked at once after the call, also for the last contributor.
			if ( ! $this->may( $allow ) ) {
				return;
			}

			$proven = true;
		}
	}

	/**
	 * The commit of a standalone caller: no injected state and no allow closure. Exactly what commit() always did, with the static Composition.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $included The nodes of the contributors that are in the printed graph, by key.
	 * @param string                                          $scope    The scope of the page (Composition::scope()).
	 */
	private function commit_legacy( array $included, string $scope ): void {
		foreach ( $this->contributors as $contributor ) {
			if ( ! isset( $included[ $contributor->key() ] ) ) {
				continue;
			}

			Composition::take( $contributor->key(), $scope );

			try {
				$contributor->emitted( $included[ $contributor->key() ] );
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	/**
	 * Whether a commit may go on: the origin of the injected state holds (when there is one), the allow closure gives a literal true (when there is one) and the origin holds again after it, because the closure
	 * is code outside of this class. Anything that throws is "no".
	 *
	 * @param Closure|null $allow The allow closure of the commit.
	 *
	 * @phpstan-param (Closure(): mixed)|null $allow
	 * @phpstan-impure
	 */
	private function may( ?Closure $allow ): bool {
		try {
			if ( null !== $this->composition && ! $this->composition->in_current_site() ) {
				return false;
			}

			if ( null === $allow ) {
				return true;
			}

			return true === $allow() && ( null === $this->composition || $this->composition->in_current_site() );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * What the entries of a post and the templates would write for it, as the shared validator judges it: the nodes that would print and the fixed
	 * diagnostics of everything that was left out. Read-only: it writes nothing, marks nothing and never reaches the contributors, so a preview can
	 * be asked for any post by whoever may edit it.
	 *
	 * The graph around the entries is a stand-in: the page node and the owner node the entries point at, and nothing of the core graph. The shop and
	 * local modules are not asked: whether they write the same entity for the page is only known when the page is rendered, and the result says so.
	 *
	 * @param int                   $post_id  The post ID.
	 * @param PostDocument|null     $document A document to preview instead of the stored one, null for the stored one.
	 * @param TemplateDocument|null $library A template document to preview instead of the stored one, null for the stored one.
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: list<Diagnostic>, public: bool, notes: list<string>, state: string, templates: list<string>}|null Null when the post does not exist or has no address; "templates" holds the identifiers of the templates that apply to the post, in the order they are used.
	 */
	public function preview( int $post_id, ?PostDocument $document = null, ?TemplateDocument $library = null ): ?array {
		$read = $this->facts->for_post( $post_id );
		$post = get_post( $post_id );

		if ( null === $read || ! $post instanceof WP_Post ) {
			return null;
		}

		$stored = $this->documents->cached( $post_id );
		$state  = $stored['state'];
		$doc    = $document ?? $stored['document'];
		$facts  = $read['facts'];

		if ( null === $document && ( PostDocument::BLOCKED === $state || PostDocument::CORRUPT === $state ) ) {
			return array(
				'nodes'       => array(),
				'diagnostics' => array(),
				'public'      => $read['public'],
				'notes'       => array( 'The stored schema document of this post is of a newer version or damaged and is not used.' ),
				'state'       => $state,
				'templates'   => array(),
			);
		}

		$templates = PostDocument::TEMPLATES_OFF === $doc->templates() ? null : ( $library ?? $this->templates->cached()['document'] );
		$matched   = null === $templates ? array() : $templates->matching( $facts );
		$composed  = Composer::compose( $doc, $matched, $facts, VisibleText::for_post( $post ), null, $this->now() );
		$candidate = $composed['nodes'];
		$stand_in  = array();

		if ( null !== $facts->page_id ) {
			$stand_in[] = array(
				'@id'   => $facts->page_id,
				'@type' => 'WebPage',
				'name'  => '' === $facts->title ? $facts->url : $facts->title,
				'url'   => $facts->url,
			);
		}

		if ( null !== $read['owner'] ) {
			$stand_in[] = $read['owner'];
		}

		$offset      = count( $stand_in );
		$validated   = GraphValidator::validate( array_merge( $stand_in, $candidate ) );
		$diagnostics = $composed['diagnostics'];
		$notes       = array( 'A Product or LocalBusiness entry is left out on the page when the shop or local module writes the same entity; the preview cannot see that.' );

		// Only the first terms of a post that has too many were read: a template that depends on a term and cannot be judged is named, never silently skipped.
		foreach ( null === $templates ? array() : $templates->undecided( $facts ) as $template ) {
			$diagnostics[] = new Diagnostic( Diagnostic::ORIGIN_TEMPLATE . $template->id, '', '', Diagnostic::TERMS_INCOMPLETE );
		}

		if ( ! $facts->terms_complete ) {
			$notes[] = 'The post has more terms than are read (the most is 50, lowest IDs first), so conditions on terms are judged by those only.';
		}

		foreach ( $validated['diagnostics'] as $note ) {
			if ( $note['node'] < $offset ) {
				continue;
			}

			$diagnostics[] = self::from_validator( $candidate[ $note['node'] - $offset ]['@id'] ?? '', $note['code'], $note['field'] );
		}

		$nodes = array();

		foreach ( $validated['nodes'] as $node ) {
			if ( isset( $node['@id'] ) && str_contains( (string) $node['@id'], '#magneroseo-adv-' ) ) {
				$nodes[] = $node;
			}
		}

		return array(
			'nodes'       => $nodes,
			'diagnostics' => $diagnostics,
			'public'      => $read['public'],
			'notes'       => $notes,
			'state'       => $state,
			'templates'   => array_map( static fn ( Template $template ): string => $template->id, $matched ),
		);
	}

	/**
	 * The nodes of the contributors that have any for this page, by key. For the current page of the main query (no argument) every contributor is asked through nodes(); for a
	 * page that a context describes (both arguments) only a contributor with the explicit half is asked, through nodes_for(), and any other writes no node there.
	 *
	 * @param Context|null    $context    The context of an explicit page, null for the current page of the main query.
	 * @param Resolution|null $resolution The shared resolution of that explicit page, null for the current page.
	 * @return array<string, array{contributor: NodeContributor, nodes: array<int, array<string, mixed>>}>
	 */
	private function contributed( ?Context $context = null, ?Resolution $resolution = null ): array {
		$active = array();

		foreach ( $this->contributors as $contributor ) {
			try {
				if ( null === $context || null === $resolution ) {
					$given = $contributor->nodes();
				} elseif ( $contributor instanceof ExplicitContributor ) {
					$given = $contributor->nodes_for( $context, $resolution );
				} else {
					// A contributor without the explicit half cannot describe a page that is given as a context: it writes no node there.
					continue;
				}

				$nodes = array_values( array_filter( $given, 'is_array' ) );
				$key   = array() !== $nodes ? $contributor->key() : '';
			} catch ( Throwable ) {
				$nodes = array();
				$key   = '';
			}

			if ( array() !== $nodes && '' !== $key ) {
				$active[ $key ] = array(
					'contributor' => $contributor,
					'nodes'       => $nodes,
				);
			}
		}

		return $active;
	}

	/**
	 * The advanced nodes of the page of the request: its entries and its templates, composed. Empty for a page without any.
	 *
	 * @param Context             $context    The context of the request.
	 * @param Resolution          $resolution The shared resolution.
	 * @param string|null         $owner_id   The identifier of the owner node.
	 * @param array<string, true> $claimed    The types a contributor writes for this page.
	 * @return array<int, array<string, mixed>>
	 */
	private function own( Context $context, Resolution $resolution, ?string $owner_id, array $claimed ): array {
		if ( Context::SINGULAR !== $context->type || $context->object_id < 1 || 1 !== $context->page ) {
			return array();
		}

		$stored = $this->documents->cached( $context->object_id );

		if ( PostDocument::BLOCKED === $stored['state'] || PostDocument::CORRUPT === $stored['state'] ) {
			return array();
		}

		$document = $stored['document'];
		$library  = PostDocument::TEMPLATES_OFF === $document->templates() ? null : $this->templates->cached()['document'];

		if ( $document->is_empty() && ( null === $library || 0 === $library->count() ) ) {
			return array();
		}

		$facts = $this->facts->for_context( $context, $resolution, $owner_id );
		$post  = get_post( $context->object_id );

		if ( null === $facts || ! $post instanceof WP_Post ) {
			return array();
		}

		$matched = null === $library ? array() : $library->matching( $facts );

		if ( array() === $document->entries() && array() === $matched ) {
			return array();
		}

		$composed = Composer::compose( $document, $matched, $facts, VisibleText::for_post( $post ), static fn ( string $type ): bool => isset( $claimed[ $type ] ), $this->now() );

		return $composed['nodes'];
	}

	/**
	 * The diagnostic of a note of the shared validator about one advanced node: the entry is found by the shape of its identifier.
	 *
	 * @param string $id    The "@id" of the node.
	 * @param string $code  The fixed code of the validator.
	 * @param string $field The finite name of the field.
	 */
	private static function from_validator( string $id, string $code, string $field ): Diagnostic {
		$origin = Diagnostic::ORIGIN_POST;
		$entry  = '';

		if ( 1 === preg_match( '/#magneroseo-adv-(p|t([a-z][a-z0-9]{0,15}))-([a-z][a-z0-9]{0,15})\z/', $id, $found ) ) {
			$origin = 'p' === $found[1] ? Diagnostic::ORIGIN_POST : Diagnostic::ORIGIN_TEMPLATE . $found[2];
			$entry  = $found[3];
		}

		$known = array(
			Diagnostic::MISSING_REQUIRED,
			Diagnostic::INVALID_OPTIONAL,
			Diagnostic::DUPLICATE_ID,
			Diagnostic::UNRESOLVED_REFERENCE,
			Diagnostic::UNSUPPORTED_PROPERTY,
			Diagnostic::UNSUPPORTED_TYPE,
			Diagnostic::INVALID_ID,
			Diagnostic::NODE_INVALID,
		);

		return new Diagnostic(
			$origin,
			$entry,
			'',
			in_array( $code, $known, true ) ? $code : Diagnostic::NODE_INVALID,
			$field,
			Diagnostic::INVALID_OPTIONAL === $code || Diagnostic::UNSUPPORTED_PROPERTY === $code || Diagnostic::UNRESOLVED_REFERENCE === $code ? Diagnostic::DROPPED : Diagnostic::EXCLUDED
		);
	}

	/**
	 * The current Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
