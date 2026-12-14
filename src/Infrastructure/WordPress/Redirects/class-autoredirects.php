<?php
/**
 * The automatic redirects of a changed public address: makes, repoints and removes the rules of one post or term, safely.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Redirects\Auto\Ledger;
use MagneroSEO\Domain\Redirects\Auto\Planner;
use MagneroSEO\Domain\Redirects\Auto\Settings;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Preflight;
use MagneroSEO\Domain\Redirects\Request;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\Schedule;
use Throwable;

/**
 * Keeps the redirects of one object (a post or a term) in step with its public address, on the opt-in of the owner and nowhere else. It is given the
 * old and the new address of the object by the hooks of the content (PostChanges, TermChanges); it decides nothing about which content types or terms
 * are public and what the old address was, they do. Everything it does follows from three things: the settings (off by default), the ledger of the object
 * (the rules that were made for it and what they pointed at, Ledger) and the real rules (Repository).
 *
 * What a change does (Planner has the steps):
 *  - an address that was left gets a rule to the new address (exact path, status of the settings, the query of the request is carried on);
 *  - every rule that was made for the object earlier is pointed at the new address, so no chain grows;
 *  - a rule that was made for the address the object has come back to is removed, so no loop remains;
 *  - nothing is made where another rule already answers the address, and a rule that the owner changed or removed since it was made is left as it is and
 *    no longer followed (it is "changed" or "dropped", never overwritten);
 *  - before a rule is made or changed, the chain it would start is audited with the same audit that guards every redirect that is sent (Preflight over the
 *    real rules): a loop or a chain of more than ten answers makes the step "refused" and nothing is written for it.
 * A rule is "the plugin's own" only when it still is what was made: exact, no configured query, the mode that carries the query on, case sensitive,
 * switched on, with no schedule, at the address and with the target recorded in the ledger, with one of the four redirect statuses.
 *
 * Decision and write are one statement. The rule that was read is the rule that is released or pointed at the new address only while the database still holds exactly that definition
 * (Repository::delete_if(), Repository::update_if(): every field of the definition is in the statement): a rule the owner changed after the read is not touched and is "changed", a rule
 * that is gone is "released" when it was to go and "dropped" when it was to be pointed somewhere, and in both cases the entry is no longer followed. The ledger is written the same way,
 * on the text that was read (LedgerStore::write()): a ledger that another request wrote meanwhile stays, and the status says that this change could not keep its own.
 *
 * Bounds: a ledger holds at most Ledger::MAX_ENTRIES entries, so one change carries out at most that many steps plus one; every step is at most one read,
 * the audit (at most eleven lookups of two statements each, as in the redirect output) and one write. Nothing is looked up for a change while the switch is
 * off: the only read is the option of the settings.
 *
 * Permission: nothing here asks the current user for a capability. The owner (somebody who may manage the redirects) gave the permission by turning the
 * switch on, the change of the content was authorized by WordPress for the author of it, and the rules that follow are exactly what the redirect screen
 * would accept (MatchRule, Schedule and Repository judge them). The switch is read by AutoSettingsStore, which is changed through Management only.
 *
 * What it does not do: it follows no address it cannot know exactly (the old address of a post is only known when the structure of the permalinks is made
 * of fields of the post, see Permalinks), it redirects no child of a term or a page whose own path changed because the path of its parent changed (their
 * old addresses are not known to it), it redirects from no address with a query, from no other host and from no address that is not a path of this site,
 * and it removes no rule it did not make for the object.
 *
 * @phpstan-type Step array{step: string, source: string, rule: int|null, from: string|null, to: string|null}
 * @phpstan-type Report array{status: string, steps: list<array{step: string, source: string, outcome: string}>}
 */
final class AutoRedirects {

	/**
	 * The statuses of a report.
	 */
	public const STATUS_OFF       = 'off';
	public const STATUS_UNCHANGED = 'unchanged';
	public const STATUS_APPLIED   = 'applied';
	public const STATUS_PARTIAL   = 'partial';
	public const STATUS_URL       = 'url';
	public const STATUS_LEDGER    = 'ledger';
	public const STATUS_SCHEMA    = 'schema';

	/**
	 * The outcomes of a step.
	 */
	public const CREATED   = 'created';
	public const REPOINTED = 'repointed';
	public const RELEASED  = 'released';
	public const DROPPED   = 'dropped';
	public const CHANGED   = 'changed';
	public const TAKEN     = 'taken';
	public const REFUSED   = 'refused';
	public const FAILED    = 'failed';
	public const SCHEMA    = 'schema';

	/**
	 * Creates the service.
	 *
	 * @param Repository        $repository  The repository of the rules.
	 * @param AutoSettingsStore $settings    The settings of the automatic redirects.
	 * @param LedgerStore       $ledgers     The ledgers of the objects.
	 * @param Closure           $home_url    Gives the absolute home URL of the site.
	 * @param Closure           $rest_prefix Gives the REST prefix of the site ("wp-json").
	 * @param Closure|null      $clock       Gives the current UTC time as an exact "Y-m-d H:i:s" text; null for gmdate().
	 */
	public function __construct(
		private readonly Repository $repository,
		private readonly AutoSettingsStore $settings,
		private readonly LedgerStore $ledgers,
		private readonly Closure $home_url,
		private readonly Closure $rest_prefix,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * A service over the repository of the current site.
	 *
	 * @param AutoSettingsStore|null $settings The settings; the store with the default option name when null.
	 * @param LedgerStore|null       $ledgers  The ledgers; the store with the default meta key when null.
	 */
	public static function for_current_site( ?AutoSettingsStore $settings = null, ?LedgerStore $ledgers = null ): self {
		return new self(
			Repository::for_current_site(),
			$settings ?? new AutoSettingsStore(),
			$ledgers ?? new LedgerStore(),
			static fn (): string => home_url( '/' ),
			static fn (): string => rest_get_url_prefix(),
		);
	}

	/**
	 * Whether the automatic redirects follow the changes of a kind of object: the switch is on and the kind is covered. The only thing it reads is the
	 * option of the settings.
	 *
	 * @param string $kind LedgerStore::KIND_POST or LedgerStore::KIND_TERM.
	 */
	public function follows( string $kind ): bool {
		return self::covers( $this->settings->get(), $kind );
	}

	/**
	 * Brings the redirects of an object up to date with the change of its public address.
	 *
	 * @param string      $kind    LedgerStore::KIND_POST or LedgerStore::KIND_TERM.
	 * @param int         $id      The id of the post or the term.
	 * @param string|null $old_url The public address the object had, null when it had none or it is not known exactly.
	 * @param string      $new_url The public address the object has now.
	 * @return Report
	 */
	public function handle( string $kind, int $id, ?string $old_url, string $new_url ): array {
		$settings = $this->settings->get();

		if ( ! self::covers( $settings, $kind ) ) {
			return self::report( self::STATUS_OFF );
		}

		$host = $this->home_host();
		$new  = null === $host ? null : self::path_of( $new_url, $host );

		if ( null === $host || null === $new ) {
			return self::report( self::STATUS_URL );
		}

		$old  = null === $old_url ? null : self::path_of( $old_url, $host );
		$read = $this->ledgers->read( $kind, $id );

		// A ledger that cannot be read is never repaired and never guessed: the plugin does nothing for this object.
		if ( null === $read['ledger'] ) {
			return self::report( self::STATUS_LEDGER );
		}

		$steps = Planner::plan( $old, $new, $read['ledger'] );

		if ( array() === $steps ) {
			return self::report( self::STATUS_UNCHANGED );
		}

		$now    = $this->now();
		$ledger = $read['ledger'];
		$done   = array();
		$status = self::STATUS_APPLIED;

		foreach ( $steps as $step ) {
			$result = match ( $step['step'] ) {
				Planner::RELEASE => $this->release( $step ),
				Planner::REPOINT => $this->repoint( $step, $now ),
				default => $this->create( $step, $settings->status(), $now ),
			};

			$done[] = array(
				'step'    => $step['step'],
				'source'  => $step['source'],
				'outcome' => $result['outcome'],
			);

			if ( self::SCHEMA === $result['outcome'] ) {
				$status = self::STATUS_SCHEMA;
				break;
			}

			$ledger = self::tracked( $ledger, $step, $result );

			if ( ! in_array( $result['outcome'], array( self::CREATED, self::REPOINTED, self::RELEASED, self::DROPPED ), true ) ) {
				$status = self::STATUS_PARTIAL;
			}
		}

		// Only what really happened is remembered, on the text that was read: a ledger that another request changed meanwhile is not replaced by this one, and one that cannot be written leaves
		// rules the plugin no longer follows, and says so.
		if ( $ledger->encode() !== $read['ledger']->encode() && ! $this->ledgers->write( $kind, $id, $ledger, $read['raw'] ) ) {
			$status = self::STATUS_LEDGER;
		}

		return array(
			'status' => $status,
			'steps'  => $done,
		);
	}

	/**
	 * Removes the rules that were made for an object that is gone, and its ledger. A rule that the owner changed is left as it is.
	 *
	 * @param string $kind LedgerStore::KIND_POST or LedgerStore::KIND_TERM.
	 * @param int    $id   The id of the post or the term.
	 * @return Report
	 */
	public function forget( string $kind, int $id ): array {
		$read = $this->ledgers->read( $kind, $id );

		if ( null === $read['ledger'] ) {
			return self::report( self::STATUS_LEDGER );
		}

		if ( $read['ledger']->is_empty() ) {
			return self::report( self::STATUS_UNCHANGED );
		}

		$done   = array();
		$status = self::STATUS_APPLIED;

		foreach ( $read['ledger']->entries() as $entry ) {
			$step   = array(
				'step'   => Planner::RELEASE,
				'source' => $entry['source'],
				'rule'   => $entry['rule'],
				'from'   => $entry['target'],
				'to'     => null,
			);
			$result = $this->release( $step );

			$done[] = array(
				'step'    => Planner::RELEASE,
				'source'  => $entry['source'],
				'outcome' => $result['outcome'],
			);

			if ( self::SCHEMA === $result['outcome'] ) {
				return array(
					'status' => self::STATUS_SCHEMA,
					'steps'  => $done,
				);
			}

			if ( self::FAILED === $result['outcome'] ) {
				$status = self::STATUS_PARTIAL;
			}
		}

		// The ledger goes only while it is the one that was read: entries another request wrote meanwhile are not deleted with it.
		if ( ! $this->ledgers->write( $kind, $id, Ledger::none(), $read['raw'] ) ) {
			$status = self::STATUS_LEDGER;
		}

		return array(
			'status' => $status,
			'steps'  => $done,
		);
	}

	/**
	 * Removes the rule of an entry that the object has come back to, when it is still what the plugin made.
	 *
	 * @param array $step The step.
	 * @return array{outcome: string, rule: int|null}
	 *
	 * @phpstan-param Step $step
	 */
	private function release( array $step ): array {
		$stored = $this->owned( $step );

		if ( null === $stored['stored'] ) {
			return self::result( $stored['outcome'] );
		}

		// The delete names the definition that was just read: a rule the owner changed after that read is not deleted, whatever it points at now.
		$deleted = $this->repository->delete_if( (int) $step['rule'], $stored['stored']['rule'], $stored['stored']['schedule'] );

		if ( Repository::SCHEMA === $deleted['status'] ) {
			return self::result( self::SCHEMA );
		}

		// A rule that is gone is released (nothing is left to send visitors away); one that holds another definition now is the owner's decision and stays, and is no longer followed.
		return self::result(
			match ( $deleted['status'] ) {
				Repository::OK, Repository::NOT_FOUND => self::RELEASED,
				Repository::CONFLICT => self::CHANGED,
				default => self::FAILED,
			}
		);
	}

	/**
	 * Points the rule of an entry at the new address, when it is still what the plugin made and the chain it starts is allowed.
	 *
	 * @param array  $step The step.
	 * @param string $now  The current UTC time.
	 * @return array{outcome: string, rule: int|null}
	 *
	 * @phpstan-param Step $step
	 */
	private function repoint( array $step, string $now ): array {
		$stored = $this->owned( $step );

		if ( null === $stored['stored'] || null === $step['to'] || null === $step['rule'] ) {
			return self::result( $stored['outcome'] );
		}

		try {
			$rule = MatchRule::create( $step['source'], $step['to'], $stored['stored']['rule']->status, MatchRule::EXACT, '', MatchRule::QUERY_IGNORE_AND_PASS, true, false );
		} catch ( InvalidArgumentException ) {
			return self::result( self::REFUSED );
		}

		if ( ! $this->allowed( $step['source'], $step['to'], $rule->status, $now ) ) {
			return self::result( self::REFUSED );
		}

		// The update names the definition that was just read: a rule the owner changed (or removed) after that read is left exactly as it is.
		$changed = $this->repository->update_if( $step['rule'], $stored['stored']['rule'], $stored['stored']['schedule'], $rule, Schedule::unbounded(), $now );

		if ( Repository::SCHEMA === $changed['status'] ) {
			return self::result( self::SCHEMA );
		}

		return match ( $changed['status'] ) {
			Repository::OK => self::result( self::REPOINTED, $step['rule'] ),
			Repository::NOT_FOUND => self::result( self::DROPPED ),
			Repository::CONFLICT => self::result( self::CHANGED ),
			default => self::result( self::FAILED, $step['rule'] ),
		};
	}

	/**
	 * Makes the rule of an address that was left, when no rule answers that address yet and the chain it starts is allowed.
	 *
	 * @param array  $step   The step.
	 * @param int    $status The status of the rule.
	 * @param string $now    The current UTC time.
	 * @return array{outcome: string, rule: int|null}
	 *
	 * @phpstan-param Step $step
	 */
	private function create( array $step, int $status, string $now ): array {
		if ( null === $step['to'] ) {
			return self::result( self::FAILED );
		}

		try {
			$rule = MatchRule::create( $step['source'], $step['to'], $status, MatchRule::EXACT, '', MatchRule::QUERY_IGNORE_AND_PASS, true, false );
		} catch ( InvalidArgumentException ) {
			return self::result( self::REFUSED );
		}

		// Whatever rule already answers the address (the owner's own rule, a pattern, an earlier rule of another object) is left alone and not duplicated.
		$answer = $this->repository->match( $step['source'], '', $now );

		if ( Repository::SCHEMA === $answer['status'] ) {
			return self::result( self::SCHEMA );
		}

		if ( Repository::OK !== $answer['status'] || null === $answer['result'] || ! in_array( $answer['result']->kind, array( MatchResult::NO_MATCH, MatchResult::MATCHED ), true ) ) {
			return self::result( self::FAILED );
		}

		if ( MatchResult::MATCHED === $answer['result']->kind ) {
			return self::result( self::TAKEN );
		}

		if ( ! $this->allowed( $step['source'], $step['to'], $status, $now ) ) {
			return self::result( self::REFUSED );
		}

		$made = $this->repository->create( $rule, Schedule::unbounded(), $now );

		if ( Repository::SCHEMA === $made['status'] ) {
			return self::result( self::SCHEMA );
		}

		if ( Repository::DUPLICATE === $made['status'] ) {
			return self::result( self::TAKEN );
		}

		return self::result( Repository::OK === $made['status'] && null !== $made['id'] ? self::CREATED : self::FAILED, $made['id'] );
	}

	/**
	 * Reads the rule of an entry and says whether it is still what the plugin made (see the class comment): the stored rule when it is, else the
	 * outcome that says why not (the rule is gone, the owner changed it, or it could not be read).
	 *
	 * @param array $step The step of an entry.
	 * @return array{stored: array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string}|null, outcome: string}
	 *
	 * @phpstan-param Step $step
	 */
	private function owned( array $step ): array {
		$none = array(
			'stored'  => null,
			'outcome' => self::FAILED,
		);

		if ( null === $step['rule'] || null === $step['from'] ) {
			return $none;
		}

		$got = $this->repository->get( $step['rule'] );

		if ( Repository::SCHEMA === $got['status'] ) {
			return array_replace( $none, array( 'outcome' => self::SCHEMA ) );
		}

		if ( Repository::NOT_FOUND === $got['status'] ) {
			return array_replace( $none, array( 'outcome' => self::DROPPED ) );
		}

		if ( Repository::OK !== $got['status'] || null === $got['stored'] ) {
			return $none;
		}

		$rule = $got['stored']['rule'];

		if ( MatchRule::EXACT !== $rule->match_type || $rule->source_path !== $step['source'] || $rule->target !== $step['from'] || '' !== $rule->source_query || MatchRule::QUERY_IGNORE_AND_PASS !== $rule->query_mode || $rule->ignore_case || ! $rule->enabled || null !== $got['stored']['schedule']->starts_at || null !== $got['stored']['schedule']->ends_at || ! in_array( $rule->status, Settings::STATUSES, true ) ) {
			return array_replace( $none, array( 'outcome' => self::CHANGED ) );
		}

		return array(
			'stored'  => $got['stored'],
			'outcome' => '',
		);
	}

	/**
	 * Whether the chain that a rule from the source to the target would start is allowed: the audit of the redirect output (Preflight) over the real rules,
	 * with the answer of the new rule given as the first answer (it is not stored yet). A request that the redirect output never reads (an endpoint of
	 * WordPress, a path outside the home path) is not allowed.
	 *
	 * @param string $source The address the rule answers.
	 * @param string $target The address it points at.
	 * @param int    $status The status of the rule.
	 * @param string $now    The current UTC time.
	 */
	private function allowed( string $source, string $target, int $status, string $now ): bool {
		try {
			$request = Request::parse( 'GET', $source, ( $this->home_url )(), ( $this->rest_prefix )() );
			$first   = MatchResult::matched( $status, $target, array(), MatchRule::QUERY_IGNORE_AND_PASS );
		} catch ( Throwable ) {
			return false;
		}

		if ( null === $request ) {
			return false;
		}

		$verdict = Preflight::check(
			$request,
			$first,
			1,
			$now,
			fn ( mixed $path, mixed $query, mixed $at ): array => $this->repository->match( $path, $query, $at )
		);

		return true === $verdict['allowed'];
	}

	/**
	 * The ledger after a step: what really happened is remembered, the rest is left as it was.
	 *
	 * @param Ledger $ledger The ledger so far.
	 * @param array  $step   The step.
	 * @param array  $result What the step did.
	 *
	 * @phpstan-param Step $step
	 * @phpstan-param array{outcome: string, rule: int|null} $result
	 */
	private static function tracked( Ledger $ledger, array $step, array $result ): Ledger {
		if ( self::CREATED === $result['outcome'] && null !== $result['rule'] && null !== $step['to'] ) {
			return $ledger->with( $step['source'], $result['rule'], $step['to'] );
		}

		if ( self::REPOINTED === $result['outcome'] && null !== $step['rule'] && null !== $step['to'] ) {
			return $ledger->with( $step['source'], $step['rule'], $step['to'] );
		}

		// The rule is gone, or it is the owner's now: it is no longer followed.
		if ( in_array( $result['outcome'], array( self::RELEASED, self::DROPPED, self::CHANGED ), true ) ) {
			return $ledger->without( $step['source'] );
		}

		return $ledger;
	}

	/**
	 * The result of a step.
	 *
	 * @param string   $outcome One of the outcomes.
	 * @param int|null $rule    The id of the rule the step made or changed.
	 * @return array{outcome: string, rule: int|null}
	 */
	private static function result( string $outcome, ?int $rule = null ): array {
		return array(
			'outcome' => $outcome,
			'rule'    => $rule,
		);
	}

	/**
	 * A report without steps.
	 *
	 * @param string $status One of the statuses.
	 * @return Report
	 */
	private static function report( string $status ): array {
		return array(
			'status' => $status,
			'steps'  => array(),
		);
	}

	/**
	 * Whether the settings follow a kind of object: the switch is on and the kind is covered.
	 *
	 * @param Settings $settings The settings.
	 * @param string   $kind     LedgerStore::KIND_POST or LedgerStore::KIND_TERM.
	 */
	private static function covers( Settings $settings, string $kind ): bool {
		return $settings->enabled() && ( LedgerStore::KIND_TERM === $kind ? $settings->terms() : $settings->posts() );
	}

	/**
	 * The path of an address as a rule source: the canonical path of an address of this host without a query, a fragment or credentials; null
	 * for every other address (another host, a query as the plain permalinks have, a path a rule cannot hold).
	 *
	 * @param string $url  The address.
	 * @param string $host The host of the site, in lower case.
	 */
	private static function path_of( string $url, string $host ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$where = strtolower( is_string( $parts['host'] ?? null ) ? $parts['host'] : '' );

		if ( '' !== $where && $where !== $host ) {
			return null;
		}

		return Rule::normalize_source( is_string( $parts['path'] ?? null ) && '' !== $parts['path'] ? $parts['path'] : '/' );
	}

	/**
	 * The host of the home URL of the site in lower case, null when it cannot be read.
	 */
	private function home_host(): ?string {
		try {
			$url = ( $this->home_url )();
		} catch ( Throwable ) {
			return null;
		}

		$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;

		return is_string( $host ) && '' !== $host ? strtolower( $host ) : null;
	}

	/**
	 * The current UTC time as the repository wants it.
	 */
	private function now(): string {
		return null === $this->clock ? gmdate( 'Y-m-d H:i:s' ) : (string) ( $this->clock )();
	}
}
