<?php
/**
 * The preview of an import of the redirect rules of another SEO plugin: bounded, keyset-ordered, checked with the rules of the redirect module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\RedirectConverter;
use MagneroSEO\Domain\Portability\RuleDefinition;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Preflight;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\RuleCodec;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use Throwable;

/**
 * Each rule of a source is converted (RedirectConverter), then judged by the redirect module itself, in this order, and a rule that any step refuses is NOT
 * in the plan and is counted by the word that says why:
 *
 *  1. the rule domain and the rule service (Management::parse: MatchRule, Schedule, and the rule of the product that an exact rule may not send a visitor to
 *     its own source) judge the converted rule;
 *  2. the identity of the rule (its source and match configuration, the unique key of the table) is looked up: a stored rule with the same identity and the
 *     same definition means the rule was imported already (nothing to do), a stored rule with the same identity and another definition is a duplicate that is
 *     NOT replaced; two rules of the same plan with one identity are duplicates too (the later one is left out);
 *  3. the chain a rule would start is followed, for the exact rules without a query that send to a path of this site: through the other rules of the plan
 *     and the stored rules (Repository::match, at most Preflight::MAX_HOPS hops, at most CHAIN_LOOKUPS lookups for a whole preview): a circle is a loop
 *     (Code::REDIRECT_LOOP), a chain longer than the bound is Code::REDIRECT_CHAIN, and both leave the rule out. Rules of the other match types are not
 *     followed (reported once as unchecked). When the lookups of a preview are used up, the rest is reported as unchecked, never as checked.
 *
 * A plan holds at most Capacity::REDIRECTS_PER_OPERATION rules and Capacity::item_budget() bytes; the rules of one row of the source (a row can make two
 * rules, or several for a Rank Math row with several sources) stay together, and a part that is full ends at the last row that fits (the cursor).
 * The plan is a preview only: nothing is written to the rule table until a person confirms exactly that preview, and a rollback deletes only the rules
 * this operation added, only while they are exactly as they were added.
 */
final class RedirectPlanner {

	/**
	 * The most lookups of stored rules one preview makes for chains.
	 */
	private const CHAIN_LOOKUPS = 300;

	/**
	 * The most source rows one preview reads.
	 */
	private const ROWS = 400;

	/**
	 * Creates the planner.
	 *
	 * @param Sources            $sources    The readers of the four sources.
	 * @param Repository         $repository The repository of the rules of this site (only read here).
	 * @param SchemaVersionStore $marker     The marker of the redirect schema.
	 * @param int                $blog       The ID of this site.
	 * @param string             $site       The short hash of the home address of this site.
	 * @param string             $home_host  The host of this site.
	 */
	public function __construct(
		private readonly Sources $sources,
		private readonly Repository $repository,
		private readonly SchemaVersionStore $marker,
		private readonly int $blog,
		private readonly string $site,
		private readonly string $home_host,
	) {
	}

	/**
	 * Plans one part of an import of the redirects of a source.
	 *
	 * @param string               $provider A Provider identifier.
	 * @param array<string, mixed> $params   after (the cursor).
	 */
	public function plan( string $provider, array $params ): Plan {
		$reader = $this->sources->reader( $provider );

		if ( null === $reader ) {
			return Plan::refused( Code::PROVIDER_UNKNOWN );
		}

		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return Plan::refused( Code::SCHEMA_UNAVAILABLE );
		}

		$after   = isset( $params['after'] ) && is_int( $params['after'] ) && $params['after'] > 0 ? $params['after'] : 0;
		$request = array(
			'op'    => 'redirects',
			'scope' => 'redirects',
			'after' => $after,
			'notes' => array( Code::REDIRECT_ORDER ),
		);
		$stats   = array(
			'rows'      => 0,
			'rules'     => 0,
			'planned'   => 0,
			'unchanged' => 0,
			'unchecked' => 0,
			'skipped'   => 0,
			'losses'    => array(),
		);

		$items  = array();
		$bytes  = 0;
		$plain  = array();
		$seen   = array();
		$looked = 0;
		$cursor = $after;
		$next   = null;
		$read   = 0;

		while ( $read < self::ROWS ) {
			$page = $reader->redirects( $cursor, Capacity::READ_PAGE, $this->home_host );

			if ( 'ok' !== $page['status'] ) {
				if ( 'absent' === $page['status'] && 0 === $read && 0 === $after ) {
					return Plan::refused( Code::PROVIDER_ABSENT, $request );
				}

				if ( 'absent' !== $page['status'] ) {
					return Plan::refused( 'large' === $page['status'] ? Code::SOURCE_TOO_LARGE : ( 'schema' === $page['status'] ? Code::SCHEMA_UNAVAILABLE : Code::SOURCE_UNREADABLE ), $request );
				}

				break;
			}

			$stats['skipped'] += $page['skipped'];

			if ( $page['large'] > 0 ) {
				$stats['losses'][ Code::SOURCE_TOO_LARGE ] = ( $stats['losses'][ Code::SOURCE_TOO_LARGE ] ?? 0 ) + $page['large'];
			}

			$groups = array();

			foreach ( $page['records'] as $record ) {
				$groups[ (int) ( $record['row'] ?? 0 ) ][] = $record;
			}

			$stop = false;

			foreach ( $groups as $row => $records ) {
				$made = $this->row( $provider, $records, $plain, $seen, $looked, $stats, count( $items ) + 1 );

				$size = 0;

				foreach ( $made as $item ) {
					$size += $item->size();
				}

				if ( count( $items ) + count( $made ) > Capacity::REDIRECTS_PER_OPERATION || $bytes + $size > Capacity::item_budget() - 6144 ) {
					$stop = true;

					break;
				}

				$bytes += $size;
				$items  = array_merge( $items, $made );
				$cursor = $row;

				++$stats['rows'];
			}

			if ( $stop ) {
				$next = array( 'after' => $cursor );

				break;
			}

			$read  += Capacity::READ_PAGE;
			$cursor = null === $page['next'] ? $cursor : $page['next'];

			if ( null === $page['next'] ) {
				break;
			}

			if ( count( $items ) >= Capacity::REDIRECTS_PER_OPERATION ) {
				$next = array( 'after' => $cursor );

				break;
			}
		}

		if ( null === $next && $read >= self::ROWS ) {
			$next = array( 'after' => $cursor );
		}

		if ( ! empty( $stats['read_failed'] ) ) {
			return Plan::refused( Code::READ_FAILED, $request );
		}

		$stats['planned'] = count( $items );
		$request['stats'] = $stats;

		return array() === $items && null === $next ? Plan::refused( Code::NOTHING_TO_DO, $request ) : Plan::ok( $items, $request, $next );
	}

	/**
	 * Plans the rules of a list of definitions (the redirect section of a settings file) with the same judgement as an import from a source: the rule
	 * domain, the identity lookup, the duplicates inside the list, and the chain check. A definition that any step refuses is not in the plan and is counted
	 * by the word that says why. At most Capacity::REDIRECTS_PER_OPERATION definitions are taken and the plan never goes past the journal budget: a list that
	 * is longer is refused as a whole (Code::CAPACITY), never cut, because a file is one operation.
	 *
	 * @param list<array<string, mixed>> $definitions The rule definitions (RuleDefinition form), at most the capacity of one operation.
	 * @param int                        $first_index The index the first item gets.
	 * @param string                     $label       A plain word for the source keys ("bundle").
	 */
	public function plan_definitions( array $definitions, int $first_index, string $label ): Plan {
		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return Plan::refused( Code::SCHEMA_UNAVAILABLE );
		}

		if ( count( $definitions ) > Capacity::REDIRECTS_PER_OPERATION ) {
			return Plan::refused( Code::CAPACITY );
		}

		$stats = array(
			'rules'     => 0,
			'planned'   => 0,
			'unchanged' => 0,
			'unchecked' => 0,
			'skipped'   => 0,
			'losses'    => array(),
		);

		$items  = array();
		$bytes  = 0;
		$plain  = array();
		$seen   = array();
		$looked = 0;

		foreach ( array_values( $definitions ) as $position => $definition ) {
			++$stats['rules'];

			$item = $this->rule_item( '', $definition, array(), $label . ':' . ( $position + 1 ), $plain, $seen, $looked, $stats, $first_index + count( $items ) );

			if ( null === $item ) {
				continue;
			}

			$bytes += $item->size();

			if ( $bytes > Capacity::item_budget() - 6144 ) {
				return Plan::refused( Code::CAPACITY );
			}

			$items[] = $item;
		}

		if ( ! empty( $stats['read_failed'] ) ) {
			return Plan::refused( Code::READ_FAILED );
		}

		$stats['planned'] = count( $items );

		return Plan::ok( $items, array( 'redirects' => $stats ), null );
	}

	/**
	 * The items of the records of one row of the source.
	 *
	 * @param string                              $provider A Provider identifier.
	 * @param list<array<string, mixed>>          $records  The normalised records of the row.
	 * @param array<string, array<string, mixed>> $plain    Exact rules of the plan by source path, for the chain check (updated).
	 * @param array<string, bool>                 $seen     The identities of the plan so far (updated).
	 * @param int                                 $looked   The lookups of stored rules so far (updated).
	 * @param array<string, mixed>                $stats    The counters (updated).
	 * @param int                                 $index    The index the first item gets.
	 * @return list<Item>
	 */
	private function row( string $provider, array $records, array &$plain, array &$seen, int &$looked, array &$stats, int $index ): array {
		$items = array();

		foreach ( $records as $record ) {
			++$stats['rules'];

			$converted = RedirectConverter::convert( $record );

			$this->count( $stats, $converted['losses'] );

			if ( array() === $converted['rules'] ) {
				++$stats['skipped'];

				continue;
			}

			foreach ( $converted['rules'] as $rule ) {
				$item = $this->rule_item( $provider, $rule['definition'], $rule['losses'], 'redirect:' . (string) $record['id'], $plain, $seen, $looked, $stats, $index + count( $items ) );

				if ( null !== $item ) {
					$items[] = $item;
				}
			}
		}

		return $items;
	}

	/**
	 * The item of one rule definition, null when any step refuses it (the counters say why).
	 *
	 * @param string                              $provider   A Provider identifier, empty for none.
	 * @param array<string, mixed>                $definition The rule in the words of the rule service.
	 * @param array<int, Loss>                    $losses     The losses of its conversion.
	 * @param string                              $key        The key of the source the rule came from.
	 * @param array<string, array<string, mixed>> $plain      Exact rules of the plan by source path, for the chain check (updated).
	 * @param array<string, bool>                 $seen       The identities of the plan so far (updated).
	 * @param int                                 $looked     The lookups of stored rules so far (updated).
	 * @param array<string, mixed>                $stats      The counters (updated; "read_failed" is set when the database could not be asked).
	 * @param int                                 $index      The index the item gets.
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	private function rule_item( string $provider, array $definition, array $losses, string $key, array &$plain, array &$seen, int &$looked, array &$stats, int $index ): ?Item {
		$parsed = Management::parse( $definition );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] || array() !== $parsed['issues'] ) {
			$issue = $parsed['issues'][0] ?? null;
			$code  = null !== $issue && 'self_redirect' === $issue->code ? Code::REDIRECT_LOOP : Code::REDIRECT_SOURCE;
			$this->count( $stats, array( new Loss( $code ) ) );
			++$stats['skipped'];

			return null;
		}

		$identity = RuleCodec::identity( $parsed['rule'] ) . '|' . $parsed['rule']->match_type;
		$existing = $this->find( $parsed['rule'] );

		// A database that could not be asked is not "no such rule": the plan is refused as a whole (see plan()), never made on a guess.
		if ( 'error' === $existing['status'] ) {
			$stats['read_failed'] = true;
			++$stats['skipped'];

			return null;
		}

		if ( 'found' === $existing['status'] && null !== $existing['stored'] ) {
			if ( Canon::same( RuleDefinition::of( $existing['stored']['rule'], $existing['stored']['schedule'] ), RuleDefinition::of( $parsed['rule'], $parsed['schedule'] ) ) ) {
				++$stats['unchanged'];
			} else {
				$this->count( $stats, array( new Loss( Code::REDIRECT_DUPLICATE ) ) );
				++$stats['skipped'];
			}

			return null;
		}

		if ( isset( $seen[ $identity ] ) ) {
			$this->count( $stats, array( new Loss( Code::REDIRECT_DUPLICATE ) ) );
			++$stats['skipped'];

			return null;
		}

		$verdict = $this->chain( $parsed['rule'], $plain, $looked );

		if ( 'unchecked' === $verdict ) {
			++$stats['unchecked'];
			$losses[] = new Loss( Code::REDIRECT_UNCHECKED );
		} elseif ( '' !== $verdict ) {
			$this->count( $stats, array( new Loss( $verdict ) ) );
			++$stats['skipped'];

			return null;
		}

		$canonical = RuleDefinition::of( $parsed['rule'], $parsed['schedule'] );
		$text      = RuleDefinition::to_text( $canonical );

		if ( null === $text ) {
			++$stats['skipped'];

			return null;
		}

		$seen[ $identity ] = true;

		if ( MatchRule::EXACT === $parsed['rule']->match_type && '' === $parsed['rule']->source_query && MatchRule::QUERY_EXACT === $parsed['rule']->query_mode ) {
			$plain[ $parsed['rule']->source_path ] = $canonical;
		}

		$this->count( $stats, $losses );

		return Item::make( $index, Item::TARGET_RULE, Item::OBJECT_RULE, 0, '', array( new FieldChange( 'rule', null, $text, $key, 's' ) ), $provider, $this->blog, 0, array( $key ), $this->site, $losses );
	}

	/**
	 * Follows the chain a rule starts: '' when it ends (or cannot be followed), "unchecked" when the lookups are used up, a Code word for a loop or a chain
	 * that is too long.
	 *
	 * @param MatchRule                           $rule   The rule.
	 * @param array<string, array<string, mixed>> $plain  The exact rules of the plan by source path.
	 * @param int                                 $looked The lookups of stored rules so far (updated).
	 */
	private function chain( MatchRule $rule, array $plain, int &$looked ): string {
		if ( Rule::GONE === $rule->status || MatchRule::EXACT !== $rule->match_type || '' !== $rule->source_query || MatchRule::QUERY_EXACT !== $rule->query_mode ) {
			return '';
		}

		$visited = array( $rule->source_path => true );
		$current = self::path_of( $rule->target );
		$hops    = 1;

		while ( null !== $current ) {
			if ( isset( $visited[ $current ] ) ) {
				return Code::REDIRECT_LOOP;
			}

			$visited[ $current ] = true;

			if ( isset( $plain[ $current ] ) ) {
				$step = $plain[ $current ];

				if ( Rule::GONE === $step['status'] ) {
					return '';
				}

				$current = self::path_of( (string) $step['target'] );
			} else {
				if ( $looked >= self::CHAIN_LOOKUPS ) {
					return 'unchecked';
				}

				++$looked;

				$answer = $this->lookup( $current );

				if ( null === $answer ) {
					return '';
				}

				if ( $answer['gone'] ) {
					return '';
				}

				$current = self::path_of( $answer['location'] );
			}

			++$hops;

			if ( $hops > Preflight::MAX_HOPS ) {
				return Code::REDIRECT_CHAIN;
			}
		}

		return '';
	}

	/**
	 * The stored rule that answers a path, if one does: its location, or that it is gone.
	 *
	 * @param string $path The path.
	 * @return array{location: string, gone: bool}|null
	 */
	private function lookup( string $path ): ?array {
		try {
			$answer = $this->repository->match( $path, '', gmdate( 'Y-m-d H:i:s' ) );
		} catch ( Throwable ) {
			return null;
		}

		$result = $answer['result'] ?? null;

		if ( Repository::OK !== ( $answer['status'] ?? '' ) || ! $result instanceof MatchResult || ! $result->is_match() ) {
			return null;
		}

		return array(
			'location' => $result->location,
			'gone'     => $result->is_gone(),
		);
	}

	/**
	 * The path of a root-relative target without a query or a fragment (the only target the chain follows), null for anything else.
	 *
	 * @param string $target The target.
	 */
	private static function path_of( string $target ): ?string {
		if ( '' === $target || '/' !== $target[0] || strlen( $target ) > strcspn( $target, '?#' ) ) {
			return null;
		}

		return Rule::normalize_source( $target );
	}

	/**
	 * The stored rule with the identity of a rule (see RuleIdentity: "none" is a proven answer, never a failed read).
	 *
	 * @param MatchRule $rule The rule.
	 * @return array{status: string, stored: array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string}|null}
	 */
	private function find( MatchRule $rule ): array {
		return RuleIdentity::find( $this->repository, $rule );
	}

	/**
	 * Adds the losses to the counters by word.
	 *
	 * @param array<string, mixed> $stats  The counters.
	 * @param array<int, Loss>     $losses The losses.
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	private function count( array &$stats, array $losses ): void {
		foreach ( $losses as $loss ) {
			$stats['losses'][ $loss->code ] = ( $stats['losses'][ $loss->code ] ?? 0 ) + 1;
		}
	}
}
