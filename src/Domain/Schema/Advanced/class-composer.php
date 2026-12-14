<?php
/**
 * Composes the advanced nodes of one page from the entries of the post and of the templates.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use Closure;

/**
 * The deterministic rules that turn the document of a post and the templates that apply to it into the list of candidate nodes of one page, with a fixed
 * diagnostic for everything that was left out. A pure function of its arguments: no setting, request, clock, global or callback of anyone else; the
 * only closure it calls is the one the adapter hands in to say that an automatic source already writes a kind of entity.
 *
 * Order and rules:
 *  1. The enabled entries of the post, in the order of the document.
 *  2. Then, unless the post says "off" for the templates, the entries of the templates that apply, template by template in the order of
 *     TemplateDocument::matching() (specificity, then priority, then identifier), entry by entry in the order of the template.
 *  3. Per type: an enabled entry of the post replaces every template entry of the same type ("overridden_by_post"), and of two templates that both
 *     have an entry of a type only the first template in the order is used ("template_conflict"). A template that wins a type keeps it even when its
 *     entry is later excluded, so a weaker template can never fill in silently; the diagnostics say what happened.
 *  4. An entry of a type that a shop or local module already writes itself for this page (Types::automatic(), asked through $claimed) is not written
 *     ("automatic_source"): the module's data is authoritative and no second, contradictory entity is made.
 *  5. The placeholders of a template entry are filled from the public facts of the page, the visible content policy is applied (Visibility), and the
 *     node is built (NodeBuilder). At most Limits::NODES_PER_PAGE nodes are kept ("over_capacity" for the rest).
 *
 * An entry that is not complete is simply not written; it never changes another entry.
 */
final class Composer {

	/**
	 * Composes the nodes of a page.
	 *
	 * @param PostDocument         $document  The document of the post.
	 * @param array<int, Template> $templates The templates that apply to the page, in the order they are used.
	 * @param PageFacts            $facts     The facts of the page.
	 * @param VisibleEvidence|null $evidence  The evidence of the content of the post, null when there is none to give.
	 * @param Closure|null         $claimed   Receives a type ("Product" or "LocalBusiness") and says whether an automatic source writes it for this page.
	 * @param int                  $now       The current Unix time.
	 * @return array{nodes: list<array<string, mixed>>, diagnostics: list<Diagnostic>}
	 *
	 * @phpstan-param list<Template>             $templates
	 * @phpstan-param Closure(string): bool|null $claimed
	 */
	public static function compose( PostDocument $document, array $templates, PageFacts $facts, ?VisibleEvidence $evidence, ?Closure $claimed, int $now ): array {
		$nodes       = array();
		$diagnostics = array();
		$own         = array();

		foreach ( $document->entries() as $entry ) {
			if ( $entry->enabled ) {
				$own[ $entry->type ] = true;
			}
		}

		foreach ( $document->entries() as $entry ) {
			self::one( $entry, Diagnostic::ORIGIN_POST, $facts, $evidence, $claimed, $now, $nodes, $diagnostics );
		}

		if ( PostDocument::TEMPLATES_OFF === $document->templates() ) {
			if ( array() !== $templates ) {
				$diagnostics[] = new Diagnostic( Diagnostic::ORIGIN_POST, '', '', Diagnostic::TEMPLATES_OFF, '', Diagnostic::NOTE );
			}

			return array(
				'nodes'       => $nodes,
				'diagnostics' => $diagnostics,
			);
		}

		$winners = array();

		foreach ( $templates as $template ) {
			$origin = Diagnostic::ORIGIN_TEMPLATE . $template->id;

			foreach ( $template->entries as $entry ) {
				if ( ! $entry->enabled ) {
					$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::DISABLED );

					continue;
				}

				if ( isset( $own[ $entry->type ] ) ) {
					$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::OVERRIDDEN_BY_POST );

					continue;
				}

				if ( isset( $winners[ $entry->type ] ) && $winners[ $entry->type ] !== $template->id ) {
					$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::TEMPLATE_CONFLICT );

					continue;
				}

				$winners[ $entry->type ] = $template->id;

				self::one( self::filled( $entry, $facts, $origin, $diagnostics ), $origin, $facts, $evidence, $claimed, $now, $nodes, $diagnostics );
			}
		}

		return array(
			'nodes'       => $nodes,
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * Judges one entry and adds its node when it has one.
	 *
	 * @param Entry                            $entry       The entry.
	 * @param string                           $origin      "post", or "template:" and the identifier of the template.
	 * @param PageFacts                        $facts       The facts of the page.
	 * @param VisibleEvidence|null             $evidence    The evidence of the content of the post.
	 * @param Closure|null                     $claimed     Says whether an automatic source writes a type for this page.
	 * @param int                              $now         The current Unix time.
	 * @param array<int, array<string, mixed>> $nodes       The nodes so far; this call appends to it.
	 * @param array<int, Diagnostic>           $diagnostics The diagnostics so far; this call appends to it.
	 */
	private static function one( Entry $entry, string $origin, PageFacts $facts, ?VisibleEvidence $evidence, ?Closure $claimed, int $now, array &$nodes, array &$diagnostics ): void {
		if ( ! $entry->enabled ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::DISABLED );

			return;
		}

		if ( '' !== Types::automatic( $entry->type ) && null !== $claimed && true === $claimed( $entry->type ) ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::AUTOMATIC_SOURCE );

			return;
		}

		// An entry that misses a field of its top level is reported for that, not for the evidence of its content.
		$gaps = array_filter( $entry->missing(), static fn ( string $path ): bool => ! str_contains( $path, '.' ) );

		if ( array() === $gaps ) {
			$checked = Visibility::apply( $entry, $origin, $evidence );

			foreach ( $checked['diagnostics'] as $diagnostic ) {
				$diagnostics[] = $diagnostic;
			}

			if ( null === $checked['entry'] ) {
				return;
			}

			$entry = $checked['entry'];
		}

		$built = NodeBuilder::build( $entry, $facts, $origin, $now );

		foreach ( $built['diagnostics'] as $diagnostic ) {
			$diagnostics[] = $diagnostic;
		}

		if ( null === $built['node'] ) {
			return;
		}

		if ( count( $nodes ) >= Limits::NODES_PER_PAGE ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::OVER_CAPACITY );

			return;
		}

		$nodes[] = $built['node'];
	}

	/**
	 * The entry of a template with the placeholders filled from the facts of the page; a placeholder without a value leaves its field out with a note.
	 *
	 * @param Entry                  $entry       The entry of the template.
	 * @param PageFacts              $facts       The facts of the page.
	 * @param string                 $origin      The origin of the diagnostics.
	 * @param array<int, Diagnostic> $diagnostics The diagnostics so far; this call appends to it.
	 */
	private static function filled( Entry $entry, PageFacts $facts, string $origin, array &$diagnostics ): Entry {
		$unresolved = array();
		$values     = FieldSet::fill( Types::fields( $entry->type ), $entry->values, $facts, '', $unresolved );

		foreach ( $unresolved as $path ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::TOKEN_UNRESOLVED, $path, Diagnostic::DROPPED );
		}

		return $entry->with_values( $values );
	}
}
