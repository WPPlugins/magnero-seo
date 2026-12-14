<?php
/**
 * The management service of the redirect rules: list, create, change, switch and delete, one capability-checked entry point.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Redirects\Auto\Settings as AutoSettings;
use MagneroSEO\Domain\Redirects\Export\ServerRules;
use MagneroSEO\Domain\Redirects\ListQuery;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\RuleCodec;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\Localization\RedirectIssueMessages;
use Throwable;

/**
 * What an administrator (the admin screen now, REST or MCP later) may do with the redirect rules: page, search (filters, orders and a keyset cursor), summary,
 * get, create, update, set_enabled, delete, bulk, export_server_rules (Apache or nginx text to download; nothing is written to a server), the settings
 * of the automatic redirects (auto_settings, save_auto_settings) and the row services of the CSV import and export (export_rows, import_preview,
 * import_apply: the file itself, its size caps, its preview screen and its journal belong to the portability layer). Transport free: typed input, arrays out,
 * no output, no superglobal, no hook.
 *
 * - Capability: every method first asks the capability closure and answers "forbidden" without touching anything unless it said exactly true.
 * - Input: a closed set of fields (FIELDS); unknown or wrongly typed fields are refused; the rule itself is judged by MatchRule and Schedule (no
 *   second copy of the validation). Issues carry fixed messages, never the rejected value. An exact rule without a query whose target is its own
 *   source is refused.
 * - Outcomes: the repository's status words (ok, schema, invalid_input, not_found, duplicate, corrupt, database) or "forbidden"; never SQL or a
 *   database message.
 * - Bounds: a page is at most Repository::MAX_PAGE rules by keyset (no COUNT); a bulk operation takes at most BULK_MAX different ids; a server rule part
 *   reads at most ServerRules::MAX_RULES rows.
 *
 * @phpstan-type RuleView array{id: int, valid: bool, match_type: string, source: string, query: string, query_mode: string, ignore_case: bool, target: string, status: int, enabled: bool, starts_at: string|null, ends_at: string|null, hits: string, last_hit_at: string|null, created_at: string, updated_at: string, state: string}
 */
final class Management {

	public const OK            = 'ok';
	public const FORBIDDEN     = 'forbidden';
	public const INVALID_INPUT = 'invalid_input';

	/**
	 * The home address of the site could not be read, so no server rule can be written for it.
	 */
	public const NO_HOME = 'no_home';

	/**
	 * The settings of the automatic redirects are not wired to this service.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The media type of a downloaded server rule text.
	 */
	public const EXPORT_MIME = 'text/plain; charset=utf-8';

	/**
	 * The fields a rule input may have.
	 */
	public const FIELDS = array( 'source', 'target', 'status', 'match_type', 'query', 'query_mode', 'ignore_case', 'enabled', 'starts_at', 'ends_at' );

	/**
	 * The operations of bulk().
	 */
	public const BULK_DELETE  = 'delete';
	public const BULK_ENABLE  = 'enable';
	public const BULK_DISABLE = 'disable';

	/**
	 * The most rules one bulk operation takes.
	 */
	public const BULK_MAX = 100;

	/**
	 * The most rows one import call takes (the caller cuts a file into calls of this size).
	 */
	public const IMPORT_MAX = 100;

	/**
	 * The state words of a rule at a moment: switched on and in force, switched on and not yet in force, switched on and past its end, and
	 * switched off.
	 */
	public const STATE_ACTIVE    = 'active';
	public const STATE_SCHEDULED = 'scheduled';
	public const STATE_EXPIRED   = 'expired';
	public const STATE_DISABLED  = 'disabled';

	/**
	 * Creates the service.
	 *
	 * @param Repository             $repository The repository of the rules.
	 * @param Closure                $can_manage Gives true when the current user may manage the rules; anything but true is no.
	 * @param Closure|null           $clock      Gives the current UTC time as an exact "Y-m-d H:i:s" text; null for gmdate().
	 * @param Closure|null           $home_url   Gives the absolute home URL of the site (the server rules need its host and its path); null for home_url( '/' ).
	 * @param AutoSettingsStore|null $auto       The settings of the automatic redirects; null leaves them unavailable (their methods answer "unavailable").
	 */
	public function __construct( private readonly Repository $repository, private readonly Closure $can_manage, private readonly ?Closure $clock = null, private readonly ?Closure $home_url = null, private readonly ?AutoSettingsStore $auto = null ) {
	}

	/**
	 * A service over the repository of the current site, with the settings of the automatic redirects in the option of the default name.
	 *
	 * @param Closure $can_manage Gives true when the current user may manage the rules.
	 */
	public static function for_current_site( Closure $can_manage ): self {
		return new self( Repository::for_current_site(), $can_manage, null, null, new AutoSettingsStore() );
	}

	/**
	 * One page of rules, oldest first by id (keyset): the rules after the cursor, at most limit of them.
	 *
	 * @param mixed $after_id The cursor: 0 for the first page, else the id of the last rule of the page before.
	 * @param mixed $limit    How many rules at most, an int from 1 to Repository::MAX_PAGE.
	 * @return array{status: string, marker?: string, items: list<RuleView>, next_after: int|null}
	 */
	public function page( mixed $after_id = 0, mixed $limit = 20 ): array {
		if ( ! $this->allowed() ) {
			return array(
				'status'     => self::FORBIDDEN,
				'items'      => array(),
				'next_after' => null,
			);
		}

		$page = $this->repository->page( $after_id, $limit );
		$now  = $this->now();
		$out  = array();

		foreach ( $page['items'] as $item ) {
			$out[] = null === $item['stored'] ? self::corrupt_view( $item['id'] ) : self::view( $item['stored'], $now );
		}

		$answer = array(
			'status'     => $page['status'],
			'items'      => $out,
			'next_after' => $page['next_after'],
		);

		return isset( $page['marker'] ) ? array_merge( $answer, array( 'marker' => $page['marker'] ) ) : $answer;
	}

	/**
	 * One page of the rules that a search asks for, by keyset: filtered by a text (a literal piece of the source or the target), a status, a match type,
	 * a state, a usage and a window of the last hit, in one of six orders (see ListQuery). At most limit rules, and the cursor of the next page when
	 * there are more; no count, so a transport cannot ask for page 7 of a filter. An input that is not valid is refused with its issues and nothing is
	 * read. The answer echoes the query it applied (without the cursor), so that a screen can show the filters that are on.
	 *
	 * @param array<array-key, mixed> $input The fields of ListQuery::FIELDS, in the types ListQuery::parse() expects (ListQuery::coerce() makes them of what a browser sends).
	 * @param mixed                   $limit How many rules at most, an int from 1 to Repository::MAX_PAGE.
	 * @return array{status: string, marker?: string, items: list<RuleView>, next_cursor: string|null, query: array<string, mixed>|null, issues: list<Issue>}
	 */
	public function search( array $input, mixed $limit = 20 ): array {
		$answer = array(
			'status'      => self::FORBIDDEN,
			'items'       => array(),
			'next_cursor' => null,
			'query'       => null,
			'issues'      => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		$parsed = ListQuery::parse( $input );

		if ( null === $parsed['query'] ) {
			return array_replace(
				$answer,
				array(
					'status' => self::INVALID_INPUT,
					'issues' => $parsed['issues'],
				)
			);
		}

		$now  = $this->now();
		$page = $this->repository->query( $parsed['query'], $limit, $now );
		$out  = array();

		foreach ( $page['items'] as $item ) {
			$out[] = null === $item['stored'] ? self::corrupt_view( $item['id'] ) : self::view( $item['stored'], $now );
		}

		$answer = array_replace(
			$answer,
			array(
				'status'      => $page['status'],
				'items'       => $out,
				'next_cursor' => $page['next_cursor'],
				'query'       => $parsed['query']->to_array(),
			)
		);

		return isset( $page['marker'] ) ? array_merge( $answer, array( 'marker' => $page['marker'] ) ) : $answer;
	}

	/**
	 * What the rule table holds, counted: how many rules there are, how many are in force now, wait for their start, are past their end, are
	 * switched off, and were never hit. Real counts of the rows at this moment; hits are cumulative counters and nothing here is a rate.
	 *
	 * @return array{status: string, marker?: string, counts: array<string, int>|null}
	 */
	public function summary(): array {
		if ( ! $this->allowed() ) {
			return array(
				'status' => self::FORBIDDEN,
				'counts' => null,
			);
		}

		return $this->repository->summary( $this->now() );
	}

	/**
	 * One part of the redirect rules written as server configuration text (Apache or nginx), made to be downloaded and pasted by hand: nothing is
	 * written to a server file, and the text is only returned. The rules are read by id from the cursor, at most ServerRules::MAX_RULES of them, and
	 * only the rules a server can answer exactly as the plugin does are written (see ServerRules); every other one is listed with its reason, never
	 * approximated. When more rules follow, next_after is the cursor of the next part, so no rule is silently left out of a download.
	 *
	 * @param mixed $format   One of ServerRules::FORMATS (apache or nginx).
	 * @param mixed $after_id The cursor: 0 for the first part, else the next_after of the part before (written in the header of the text and the name of the file).
	 * @return array{status: string, marker?: string, format: string, filename: string, mime: string, content: string, exported: int, skipped: list<array{id: int, reason: string}>, left_out: array<string, int>, rows: int, next_after: int|null}
	 */
	public function export_server_rules( mixed $format, mixed $after_id = 0 ): array {
		$answer = array(
			'status'     => self::FORBIDDEN,
			'format'     => '',
			'filename'   => '',
			'mime'       => self::EXPORT_MIME,
			'content'    => '',
			'exported'   => 0,
			'skipped'    => array(),
			'left_out'   => array(),
			'rows'       => 0,
			'next_after' => null,
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		$start = '0' === $after_id || 0 === $after_id ? 0 : self::cursor( $after_id );

		if ( ! is_string( $format ) || ! in_array( $format, ServerRules::FORMATS, true ) || null === $start ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$home = $this->home();

		if ( null === $home ) {
			return array_replace( $answer, array( 'status' => self::NO_HOME ) );
		}

		$cursor  = $start;
		$stored  = array();
		$corrupt = array();
		$rows    = 0;
		$next    = null;

		// At most ServerRules::MAX_RULES rows, read in pages of at most Repository::MAX_PAGE: ten statements at the most.
		while ( $rows < ServerRules::MAX_RULES ) {
			$page = $this->repository->page( $cursor, min( Repository::MAX_PAGE, ServerRules::MAX_RULES - $rows ) );

			if ( Repository::OK !== $page['status'] ) {
				return array_replace( $answer, array( 'status' => $page['status'] ) ) + ( isset( $page['marker'] ) ? array( 'marker' => $page['marker'] ) : array() );
			}

			foreach ( $page['items'] as $item ) {
				++$rows;

				if ( null === $item['stored'] ) {
					$corrupt[] = $item['id'];
					continue;
				}

				$stored[] = array(
					'id'       => $item['id'],
					'rule'     => $item['stored']['rule'],
					'schedule' => $item['stored']['schedule'],
				);
			}

			$next = $page['next_after'];

			if ( null === $next ) {
				break;
			}

			$cursor = $next;
		}

		try {
			$built = ServerRules::build( $stored, $format, $home['host'], $home['path'], $start, $next ?? 0, $corrupt );
		} catch ( InvalidArgumentException ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		return array(
			'status'     => self::OK,
			'format'     => $format,
			'filename'   => 'magnero-seo-redirects-' . $format . ( $start > 0 ? '-after-' . $start : '' ) . '.txt',
			'mime'       => self::EXPORT_MIME,
			'content'    => $built['content'],
			'exported'   => count( $built['exported'] ),
			'skipped'    => $built['skipped'],
			'left_out'   => $built['left_out'],
			'rows'       => $rows,
			'next_after' => $next,
		);
	}

	/**
	 * The rows of a page of rules as CSV cells, for the portability layer that writes the file: the header, one list of cells per valid rule (RuleRows: the
	 * flags as 1 and 0, the schedule in UTC, every cell guarded against a spreadsheet reading it as a formula) and the ids of the rows that are stored in a
	 * form this version cannot read (they are not exported, and the caller says so). A page is at most Repository::MAX_PAGE rules by keyset; nothing is written.
	 *
	 * @param mixed $after_id The cursor: 0 for the first page, else the next_after of the page before.
	 * @param mixed $limit    How many rules at most, an int from 1 to Repository::MAX_PAGE.
	 * @return array{status: string, marker?: string, header: list<string>, rows: list<list<string>>, damaged: list<int>, next_after: int|null}
	 */
	public function export_rows( mixed $after_id = 0, mixed $limit = 100 ): array {
		$page   = $this->page( $after_id, $limit );
		$answer = array(
			'status'     => $page['status'],
			'header'     => RuleRows::header(),
			'rows'       => array(),
			'damaged'    => array(),
			'next_after' => $page['next_after'],
		);

		foreach ( $page['items'] as $view ) {
			if ( true === $view['valid'] ) {
				$answer['rows'][] = RuleRows::cells( $view );
				continue;
			}

			$answer['damaged'][] = $view['id'];
		}

		return isset( $page['marker'] ) ? array_merge( $answer, array( 'marker' => $page['marker'] ) ) : $answer;
	}

	/**
	 * Judges the rows of a CSV file as rules and says what an import would do with each one, without writing anything: the row is invalid (with the issues
	 * of the same parser the form uses), the same rule as an earlier row of the file, the same rule as a stored one (with its id), or fine. Duplicates are
	 * judged by the identity of a rule (the match type, the source, the query settings and the case), the one the table keeps unique.
	 *
	 * @param mixed $rows A list of at most IMPORT_MAX rows, each an array of column name (RuleRows::COLUMNS) to cell text.
	 * @return array{status: string, marker?: string, rows: list<array{row: int, verdict: string, rule_id: int|null, issues: list<Issue>}>}
	 */
	public function import_preview( mixed $rows ): array {
		$answer = array(
			'status' => self::FORBIDDEN,
			'rows'   => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || array() === $rows || count( $rows ) > self::IMPORT_MAX ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$seen = array();

		foreach ( $rows as $index => $row ) {
			$read = RuleRows::fields( is_array( $row ) ? $row : array() );

			if ( array() !== $read['issues'] ) {
				$answer['rows'][] = self::judged( $index, 'invalid', null, $read['issues'] );
				continue;
			}

			$parsed = self::parse( $read['fields'] );

			if ( null === $parsed['rule'] || null === $parsed['schedule'] ) {
				$answer['rows'][] = self::judged( $index, 'invalid', null, $parsed['issues'] );
				continue;
			}

			$key = RuleCodec::identity( $parsed['rule'] ) . '|' . $parsed['rule']->match_type;

			if ( isset( $seen[ $key ] ) ) {
				$answer['rows'][] = self::judged( $index, 'duplicate_in_file', null, array() );
				continue;
			}

			$seen[ $key ] = true;
			$found        = $this->repository->identity_id( $parsed['rule'] );

			if ( Repository::OK !== $found['status'] ) {
				return array_replace( $answer, array( 'status' => $found['status'] ) ) + ( isset( $found['marker'] ) ? array( 'marker' => $found['marker'] ) : array() );
			}

			$answer['rows'][] = self::judged( $index, null === $found['id'] ? 'ok' : 'exists', $found['id'], array() );
		}

		$answer['status'] = self::OK;

		return $answer;
	}

	/**
	 * Imports the rows of a CSV file as new rules, one by one: every row goes through the same parser and the same repository as a rule made on the screen
	 * (create()), a row that is refused or is a duplicate does not stop the others, and the answer says what happened to each row. Nothing is replaced: a
	 * row whose rule is already stored is "duplicate" and changes nothing. At most IMPORT_MAX rows a call; the caller cuts a file into calls and owns the
	 * preview, the journal and the undo. A repository that is not ready ends the call at that row ("schema").
	 *
	 * @param mixed $rows A list of at most IMPORT_MAX rows, each an array of column name (RuleRows::COLUMNS) to cell text.
	 * @return array{status: string, marker?: string, created: int, rows: list<array{row: int, status: string, id: int|null, issues: list<Issue>}>}
	 */
	public function import_apply( mixed $rows ): array {
		$answer = array(
			'status'  => self::FORBIDDEN,
			'created' => 0,
			'rows'    => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || array() === $rows || count( $rows ) > self::IMPORT_MAX ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$answer['status'] = self::OK;

		foreach ( $rows as $index => $row ) {
			$read = RuleRows::fields( is_array( $row ) ? $row : array() );

			if ( array() !== $read['issues'] ) {
				$answer['rows'][] = array(
					'row'    => $index + 1,
					'status' => self::INVALID_INPUT,
					'id'     => null,
					'issues' => $read['issues'],
				);
				continue;
			}

			$made = $this->create( $read['fields'] );

			$answer['rows'][] = array(
				'row'    => $index + 1,
				'status' => $made['status'],
				'id'     => $made['id'],
				'issues' => $made['issues'],
			);

			if ( self::OK === $made['status'] ) {
				++$answer['created'];
				continue;
			}

			if ( Repository::SCHEMA === $made['status'] ) {
				$answer['status'] = Repository::SCHEMA;

				return isset( $made['marker'] ) ? array_merge( $answer, array( 'marker' => $made['marker'] ) ) : $answer;
			}
		}

		return $answer;
	}

	/**
	 * The settings of the automatic redirects (the opt-in that is off by default) and what is stored: absent, current, or a document of a newer version
	 * or of another shape (state "newer" or "invalid", which is read as the defaults, with the switch off, and never overwritten).
	 *
	 * @return array{status: string, settings: AutoSettings, state: string}
	 */
	public function auto_settings(): array {
		if ( ! $this->allowed() ) {
			return array(
				'status'   => self::FORBIDDEN,
				'settings' => AutoSettings::default_settings(),
				'state'    => AutoSettings::STATE_ABSENT,
			);
		}

		if ( null === $this->auto ) {
			return array(
				'status'   => self::UNAVAILABLE,
				'settings' => AutoSettings::default_settings(),
				'state'    => AutoSettings::STATE_ABSENT,
			);
		}

		return array(
			'status'   => self::OK,
			'settings' => $this->auto->get(),
			'state'    => $this->auto->state(),
		);
	}

	/**
	 * Changes the settings of the automatic redirects, strictly and against the stored bytes (see AutoSettingsStore::save()): nothing is written unless the
	 * whole input is valid, a stored document that is of a newer version or unreadable is never overwritten, and a change made by somebody else in between is
	 * reported as stale instead of being lost. The permission to turn the automatic redirects on is the permission to manage the rules, asked here.
	 *
	 * @param array<array-key, mixed> $input The keys to change, in the types AutoSettings::parse() expects (AutoSettings::coerce_form() makes them of a form).
	 * @return array{status: string, settings: AutoSettings, issues: list<Issue>} The status is one of the AutoSettingsStore words, or forbidden, or unavailable.
	 */
	public function save_auto_settings( array $input ): array {
		$answer = array(
			'status'   => self::FORBIDDEN,
			'settings' => AutoSettings::default_settings(),
			'issues'   => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		if ( null === $this->auto ) {
			return array_replace( $answer, array( 'status' => self::UNAVAILABLE ) );
		}

		return $this->auto->save( $input );
	}

	/**
	 * One rule.
	 *
	 * @param mixed $id The id of the rule.
	 * @return array{status: string, marker?: string, rule: RuleView|null}
	 */
	public function get( mixed $id ): array {
		if ( ! $this->allowed() ) {
			return array(
				'status' => self::FORBIDDEN,
				'rule'   => null,
			);
		}

		$read   = $this->repository->get( $id );
		$answer = array(
			'status' => $read['status'],
			'rule'   => null === $read['stored'] ? null : self::view( $read['stored'], $this->now() ),
		);

		return isset( $read['marker'] ) ? array_merge( $answer, array( 'marker' => $read['marker'] ) ) : $answer;
	}

	/**
	 * Stores a new rule.
	 *
	 * @param array<array-key, mixed> $input The fields of the rule (see the class comment).
	 * @return array{status: string, marker?: string, id: int|null, issues: list<Issue>}
	 */
	public function create( array $input ): array {
		if ( ! $this->allowed() ) {
			return self::answer( self::FORBIDDEN, null );
		}

		$parsed = self::parse( $input );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] ) {
			return self::answer( self::INVALID_INPUT, null, $parsed['issues'] );
		}

		$made = $this->repository->create( $parsed['rule'], $parsed['schedule'], $this->now() );

		return self::answer( $made['status'], $made['id'], array(), $made['marker'] ?? null );
	}

	/**
	 * Replaces the rule and the schedule of a stored rule, keeping its counters.
	 *
	 * @param mixed                   $id    The id of the rule.
	 * @param array<array-key, mixed> $input The fields of the rule (see the class comment).
	 * @return array{status: string, marker?: string, id: int|null, issues: list<Issue>}
	 */
	public function update( mixed $id, array $input ): array {
		if ( ! $this->allowed() ) {
			return self::answer( self::FORBIDDEN, null );
		}

		$parsed = self::parse( $input );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] ) {
			return self::answer( self::INVALID_INPUT, null, $parsed['issues'] );
		}

		$changed = $this->repository->update( $id, $parsed['rule'], $parsed['schedule'], $this->now() );

		return self::answer( $changed['status'], is_int( $id ) ? $id : null, array(), $changed['marker'] ?? null );
	}

	/**
	 * Switches a stored rule on or off, changing nothing else of it.
	 *
	 * @param mixed $id      The id of the rule.
	 * @param bool  $enabled Whether the rule is to be in force.
	 * @return array{status: string, marker?: string, id: int|null, issues: list<Issue>}
	 */
	public function set_enabled( mixed $id, bool $enabled ): array {
		if ( ! $this->allowed() ) {
			return self::answer( self::FORBIDDEN, null );
		}

		$read = $this->repository->get( $id );

		if ( Repository::OK !== $read['status'] || null === $read['stored'] ) {
			return self::answer( $read['status'], null, array(), $read['marker'] ?? null );
		}

		$stored = $read['stored'];

		try {
			$rule = MatchRule::create( $stored['rule']->source_path, $stored['rule']->target, $stored['rule']->status, $stored['rule']->match_type, $stored['rule']->source_query, $stored['rule']->query_mode, $enabled, $stored['rule']->ignore_case );
		} catch ( InvalidArgumentException ) {
			return self::answer( Repository::CORRUPT, null );
		}

		$changed = $this->repository->update( $stored['id'], $rule, $stored['schedule'], $this->now() );

		return self::answer( $changed['status'], $stored['id'], array(), $changed['marker'] ?? null );
	}

	/**
	 * Deletes a rule.
	 *
	 * @param mixed $id The id of the rule.
	 * @return array{status: string, marker?: string}
	 */
	public function delete( mixed $id ): array {
		return $this->allowed() ? $this->repository->delete( $id ) : array( 'status' => self::FORBIDDEN );
	}

	/**
	 * One operation on several rules: delete, enable or disable. At most BULK_MAX different ids; the answer says how many worked and which ids
	 * did not, with the status word of the first failure. A rule that does not work does not stop the others.
	 *
	 * @param string $operation One of the BULK_ words.
	 * @param mixed  $ids       A list of rule ids.
	 * @return array{status: string, done: int, failed: list<int>}
	 */
	public function bulk( string $operation, mixed $ids ): array {
		$empty = array(
			'status' => self::INVALID_INPUT,
			'done'   => 0,
			'failed' => array(),
		);

		if ( ! $this->allowed() ) {
			return array_replace( $empty, array( 'status' => self::FORBIDDEN ) );
		}

		if ( ! in_array( $operation, array( self::BULK_DELETE, self::BULK_ENABLE, self::BULK_DISABLE ), true ) || ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids || count( $ids ) > self::BULK_MAX ) {
			return $empty;
		}

		$unique = array();

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return $empty;
			}

			$unique[ $id ] = $id;
		}

		$answer = array(
			'status' => self::OK,
			'done'   => 0,
			'failed' => array(),
		);

		foreach ( $unique as $id ) {
			$result = self::BULK_DELETE === $operation ? $this->repository->delete( $id ) : $this->set_enabled( $id, self::BULK_ENABLE === $operation );

			if ( Repository::OK === $result['status'] ) {
				++$answer['done'];
				continue;
			}

			$answer['failed'][] = $id;

			if ( self::OK === $answer['status'] ) {
				$answer['status'] = $result['status'];
			}
		}

		return $answer;
	}

	/**
	 * Turns the text a browser form posts into the types create() and update() expect: single line fields lose the spaces and tabs around
	 * them, the status is a whole number when it is plain digits, the two flags read the usual words (a missing one is false, a checkbox that
	 * is not ticked posts nothing), and a blank schedule bound is null. Anything that cannot be read exactly stays as posted, so that the domain
	 * refuses it. Only the fields of FIELDS are looked at; anything else posted with them is left in place for create() to refuse.
	 *
	 * @param array<array-key, mixed> $posted What the form posted.
	 * @return array<array-key, mixed>
	 */
	public static function coerce_form( array $posted ): array {
		foreach ( array( 'source', 'target', 'match_type', 'query', 'query_mode', 'starts_at', 'ends_at', 'status' ) as $field ) {
			if ( array_key_exists( $field, $posted ) && is_string( $posted[ $field ] ) ) {
				$posted[ $field ] = trim( $posted[ $field ], " \t" );
			}
		}

		if ( isset( $posted['status'] ) && is_string( $posted['status'] ) && 1 === preg_match( '/^[1-9][0-9]{2}$/D', $posted['status'] ) ) {
			$posted['status'] = (int) $posted['status'];
		}

		foreach ( array( 'ignore_case', 'enabled' ) as $flag ) {
			$posted[ $flag ] = self::flag( $posted[ $flag ] ?? null );
		}

		foreach ( array( 'starts_at', 'ends_at' ) as $bound ) {
			if ( array_key_exists( $bound, $posted ) && '' === $posted[ $bound ] ) {
				$posted[ $bound ] = null;
			}
		}

		return $posted;
	}

	/**
	 * Validates an input and builds the rule and its schedule, or says why not. The messages are the fixed ones of the domain.
	 *
	 * @param array<array-key, mixed> $input The fields of the rule.
	 * @return array{rule: MatchRule|null, schedule: Schedule|null, issues: list<Issue>}
	 */
	public static function parse( array $input ): array {
		$issues = array();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, self::FIELDS, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', __( 'Unknown redirect rule field.', 'magnero-seo' ) );
			}
		}

		foreach ( array( 'source', 'status' ) as $required ) {
			if ( ! array_key_exists( $required, $input ) ) {
				$issues[] = new Issue( $required, 'required', RedirectIssueMessages::required_field( $required ) );
			}
		}

		$status = $input['status'] ?? null;

		if ( array_key_exists( 'status', $input ) && ( ! is_int( $status ) || ! in_array( $status, Rule::STATUSES, true ) ) ) {
			$issues[] = new Issue( 'status', 'invalid_status', __( 'The status is 301, 302, 307, 308 or 410.', 'magnero-seo' ) );
		}

		if ( array() !== $issues ) {
			return self::refused( $issues );
		}

		$type = $input['match_type'] ?? MatchRule::EXACT;
		$mode = $input['query_mode'] ?? MatchRule::QUERY_EXACT;

		if ( ! is_string( $type ) || ! in_array( $type, MatchRule::MATCH_TYPES, true ) ) {
			$issues[] = new Issue( 'match_type', 'invalid_match_type', __( 'The match type is exact, contains, starts_with, ends_with or regex.', 'magnero-seo' ) );
		}

		if ( ! is_string( $mode ) || ! in_array( $mode, MatchRule::QUERY_MODES, true ) ) {
			$issues[] = new Issue( 'query_mode', 'invalid_query_mode', __( 'The query mode is exact, ignore, ignore_and_pass or ignore_except_utm.', 'magnero-seo' ) );
		}

		foreach ( array( 'ignore_case', 'enabled' ) as $flag ) {
			if ( isset( $input[ $flag ] ) && ! is_bool( $input[ $flag ] ) ) {
				$issues[] = new Issue( $flag, 'invalid_type', RedirectIssueMessages::boolean_field( $flag ) );
			}
		}

		foreach ( array( 'source', 'target', 'query' ) as $text ) {
			if ( isset( $input[ $text ] ) && ! is_string( $input[ $text ] ) ) {
				$issues[] = new Issue( $text, 'invalid_type', RedirectIssueMessages::text_field( $text ) );
			}
		}

		if ( array() !== $issues ) {
			return self::refused( $issues );
		}

		try {
			$rule = MatchRule::create( $input['source'], $input['target'] ?? '', $status, $type, $input['query'] ?? '', $mode, $input['enabled'] ?? true, $input['ignore_case'] ?? false );
		} catch ( InvalidArgumentException $error ) {
			return self::refused( array( new Issue( 'rule', 'invalid_rule', RedirectIssueMessages::match_rule( $error->getMessage() ) ) ) );
		}

		try {
			$schedule = Schedule::create( $input['starts_at'] ?? null, $input['ends_at'] ?? null );
		} catch ( InvalidArgumentException $error ) {
			return self::refused( array( new Issue( 'schedule', 'invalid_schedule', RedirectIssueMessages::schedule( $error->getMessage() ) ) ) );
		}

		if ( self::targets_its_own_source( $rule ) ) {
			return self::refused( array( new Issue( 'target', 'self_redirect', __( 'The target is the source itself: the rule would send a visitor back to the page they asked for.', 'magnero-seo' ) ) ) );
		}

		return array(
			'rule'     => $rule,
			'schedule' => $schedule,
			'issues'   => array(),
		);
	}

	/**
	 * Whether an exact rule without a configured query sends a visitor to the very path it matched: a root-relative target whose path is the
	 * source (compared in the canonical form of a rule) and that carries no query. A rule that strips or forwards a query keeps its meaning and
	 * is not judged, and neither is any other match type or an absolute target (the redirect output refuses a location that is the request
	 * itself at run time as well).
	 *
	 * @param MatchRule $rule The rule.
	 */
	private static function targets_its_own_source( MatchRule $rule ): bool {
		if ( MatchRule::EXACT !== $rule->match_type || Rule::GONE === $rule->status || '' !== $rule->source_query || MatchRule::QUERY_EXACT !== $rule->query_mode || '' === $rule->target || '/' !== $rule->target[0] ) {
			return false;
		}

		$hash   = strpos( $rule->target, '#' );
		$target = false === $hash ? $rule->target : substr( $rule->target, 0, $hash );
		$mark   = strpos( $target, '?' );
		$query  = false === $mark ? '' : substr( $target, $mark + 1 );

		if ( '' !== $query ) {
			return false;
		}

		$path = Rule::normalize_source( false === $mark ? $target : substr( $target, 0, $mark ) );

		if ( null === $path ) {
			return false;
		}

		return $rule->ignore_case ? 0 === strcasecmp( $path, $rule->source_path ) : $path === $rule->source_path;
	}

	/**
	 * The one view of a stored rule that every transport gets.
	 *
	 * @param array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string} $stored The stored rule.
	 * @param string                                                                                                                              $now    The current UTC time.
	 * @return RuleView
	 */
	public static function view( array $stored, string $now ): array {
		$rule     = $stored['rule'];
		$schedule = $stored['schedule'];

		if ( ! $rule->enabled ) {
			$state = self::STATE_DISABLED;
		} elseif ( null !== $schedule->starts_at && strcmp( $schedule->starts_at, $now ) > 0 ) {
			$state = self::STATE_SCHEDULED;
		} elseif ( null !== $schedule->ends_at && strcmp( $schedule->ends_at, $now ) <= 0 ) {
			$state = self::STATE_EXPIRED;
		} else {
			$state = self::STATE_ACTIVE;
		}

		return array(
			'id'          => $stored['id'],
			'valid'       => true,
			'match_type'  => $rule->match_type,
			'source'      => $rule->source_path,
			'query'       => $rule->source_query,
			'query_mode'  => $rule->query_mode,
			'ignore_case' => $rule->ignore_case,
			'target'      => $rule->target,
			'status'      => $rule->status,
			'enabled'     => $rule->enabled,
			'starts_at'   => $schedule->starts_at,
			'ends_at'     => $schedule->ends_at,
			'hits'        => $stored['hits'],
			'last_hit_at' => $stored['last_hit_at'],
			'created_at'  => $stored['created_at'],
			'updated_at'  => $stored['updated_at'],
			'state'       => $state,
		);
	}

	/**
	 * The view of a row that does not decode: its id only, so that it can still be found and deleted, and nothing of its content.
	 *
	 * @param int $id The id of the row.
	 * @return RuleView
	 */
	private static function corrupt_view( int $id ): array {
		return array(
			'id'          => $id,
			'valid'       => false,
			'match_type'  => '',
			'source'      => '',
			'query'       => '',
			'query_mode'  => '',
			'ignore_case' => false,
			'target'      => '',
			'status'      => 0,
			'enabled'     => false,
			'starts_at'   => null,
			'ends_at'     => null,
			'hits'        => '0',
			'last_hit_at' => null,
			'created_at'  => '',
			'updated_at'  => '',
			'state'       => self::STATE_DISABLED,
		);
	}

	/**
	 * What an import would do with one row of a file.
	 *
	 * @param int      $index   The position of the row in the list given, from 0 (the row number is that plus one).
	 * @param string   $verdict ok, exists, duplicate_in_file or invalid.
	 * @param int|null $rule_id The id of the stored rule that holds the same identity, for exists.
	 * @param Issue[]  $issues  The issues of a row that is not valid.
	 * @return array{row: int, verdict: string, rule_id: int|null, issues: list<Issue>}
	 */
	private static function judged( int $index, string $verdict, ?int $rule_id, array $issues ): array {
		return array(
			'row'     => $index + 1,
			'verdict' => $verdict,
			'rule_id' => $rule_id,
			'issues'  => array_values( $issues ),
		);
	}

	/**
	 * The answer of a write.
	 *
	 * @param string      $status The status word.
	 * @param int|null    $id     The id of the rule, when there is one.
	 * @param Issue[]     $issues The issues of an input that was refused.
	 * @param string|null $marker The marker state word of a "schema" status.
	 * @return array{status: string, marker?: string, id: int|null, issues: list<Issue>}
	 */
	private static function answer( string $status, ?int $id, array $issues = array(), ?string $marker = null ): array {
		$answer = array(
			'status' => $status,
			'id'     => $id,
			'issues' => $issues,
		);

		return null === $marker ? $answer : array_merge( $answer, array( 'marker' => $marker ) );
	}

	/**
	 * A refused input.
	 *
	 * @param Issue[] $issues The issues.
	 * @return array{rule: null, schedule: null, issues: list<Issue>}
	 */
	private static function refused( array $issues ): array {
		return array(
			'rule'     => null,
			'schedule' => null,
			'issues'   => $issues,
		);
	}

	/**
	 * A posted flag: true for the usual "yes" words, false for everything else (a missing field, "0", an empty text). A value that is
	 * already a boolean is kept.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function flag( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		return is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * Whether the current user may manage the rules: the capability closure answered exactly true. A closure that throws is a no.
	 */
	private function allowed(): bool {
		try {
			return true === ( $this->can_manage )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * A cursor of the rule list: a positive whole number within PHP_INT_MAX as an int or as canonical decimal text (digits only, no sign, no leading
	 * zero), as an int; null for anything else. The repository judges it again, this is only to name it in a file.
	 *
	 * @param mixed $value Anything.
	 */
	private static function cursor( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}

		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 19 || strspn( $value, '0123456789' ) !== strlen( $value ) || '0' === $value[0] ) {
			return null;
		}

		return 19 === strlen( $value ) && strcmp( $value, (string) PHP_INT_MAX ) > 0 ? null : (int) $value;
	}

	/**
	 * The current UTC time as the repository wants it.
	 */
	private function now(): string {
		return null === $this->clock ? gmdate( 'Y-m-d H:i:s' ) : (string) ( $this->clock )();
	}

	/**
	 * The host and the canonical path of the home URL of the site, as the server rules need them: the host in lower case without a port, and a path
	 * with a leading and a trailing slash ("/" or "/blog/"). Null when the address cannot be read; nothing is guessed.
	 *
	 * @return array{host: string, path: string}|null
	 */
	private function home(): ?array {
		try {
			$url = null === $this->home_url ? home_url( '/' ) : ( $this->home_url )();
		} catch ( Throwable ) {
			return null;
		}

		$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;
		$path = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : null;

		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}

		$path = is_string( $path ) && '' !== $path ? $path : '/';
		$path = '/' === substr( $path, -1 ) ? $path : $path . '/';
		$home = Rule::normalize_source( $path );

		return null === $home ? null : array(
			'host' => strtolower( $host ),
			'path' => $home,
		);
	}
}
