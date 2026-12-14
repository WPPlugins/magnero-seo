<?php
/**
 * The management service of the 404 monitor: list, delete, clear, convert to a redirect rule and settings, one capability-checked entry point.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\NotFound\LogFilter;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\NotFound\Policy;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RuleManagement;
use Throwable;

/**
 * What an administrator (the admin screen now, REST or MCP later) may do with the 404 log and its settings: page (with filters), summary, entry, delete,
 * delete_many, clear, convert, ignore, unignore, settings and save_settings. Transport free: typed input, arrays out, no output, no superglobal, no hook.
 *
 * - Capability: every method first asks the capability closure and answers "forbidden" without touching anything unless it said exactly true. A method that
 *   writes the settings (save_settings(), ignore(), unignore()) asks it again before every attempt to write, so a write that was overtaken by another request is
 *   retried only for a person who may still make it, and ignore() asks it once more before it removes the row.
 * - The settings are one document that other requests write too. ignore() and unignore() change a set inside it (an address added, an address taken off) and do not
 *   write back a list they read: SettingsStore applies the change to the document as the database holds it when the write is made (see SettingsStore::change()).
 * - convert() makes an exact, enabled rule whose source is the logged path through the rule management (same validation as any rule), refuses a
 *   target that is the logged path itself, and removes the row only after the rule exists ("removed" says whether that worked).
 * - Nothing returned carries a query, address, cookie, referrer or user agent: the log never holds them.
 *
 * @phpstan-type EntryView array{id: int, valid: bool, path: string, hits: string, first_seen_at: string, last_seen_at: string}
 */
final class Management {

	public const OK            = 'ok';
	public const FORBIDDEN     = 'forbidden';
	public const INVALID_INPUT = 'invalid_input';

	/**
	 * The most rows one delete_many() takes.
	 */
	public const BULK_MAX = 100;

	/**
	 * The fields of the input of convert() besides the id.
	 */
	public const CONVERT_FIELDS = array( 'target', 'status', 'query_mode' );

	/**
	 * Creates the service.
	 *
	 * @param Store          $store      The 404 store.
	 * @param SettingsStore  $settings   The monitor settings.
	 * @param RuleManagement $rules      The management of the redirect rules.
	 * @param Closure        $can_manage Gives true when the current user may manage the log; anything but true is no.
	 * @param Schedule|null  $schedule   The schedule of the cleanup, for the status of settings(); null when it is not asked.
	 * @param Closure|null   $clock      Gives the current UTC time as an exact "Y-m-d H:i:s" text; null for gmdate().
	 * @param Closure|null   $home_url   Gives the absolute home URL of the site (an ignored address is kept below its path); null for home_url( '/' ).
	 */
	public function __construct(
		private readonly Store $store,
		private readonly SettingsStore $settings,
		private readonly RuleManagement $rules,
		private readonly Closure $can_manage,
		private readonly ?Schedule $schedule = null,
		private readonly ?Closure $clock = null,
		private readonly ?Closure $home_url = null,
	) {
	}

	/**
	 * One page of the log, optionally filtered (a search text, a smallest cumulative counter, a window of the last time an address was seen: see LogFilter).
	 * The total and the number of pages are those of the rows the filters keep. The counter of a row is cumulative since its first time and is shown as
	 * that; the filters and the answer never turn it into a number per day.
	 *
	 * @param mixed                   $page     The page number, from 1 to Store::MAX_PAGE_NUMBER.
	 * @param mixed                   $per_page How many rows at most, from 1 to Store::MAX_PAGE.
	 * @param mixed                   $order    One of the Store::ORDER_ words.
	 * @param array<array-key, mixed> $filters  The fields of LogFilter::FIELDS, in the types LogFilter::parse() expects (LogFilter::coerce() makes them of what a browser sends).
	 * @return array{status: string, marker?: string, items: list<EntryView>, total: int, pages: int, query: array<string, mixed>|null, issues: list<Issue>}
	 */
	public function page( mixed $page = 1, mixed $per_page = 20, mixed $order = Store::ORDER_RECENT, array $filters = array() ): array {
		$empty = array(
			'status' => self::FORBIDDEN,
			'items'  => array(),
			'total'  => 0,
			'pages'  => 0,
			'query'  => null,
			'issues' => array(),
		);

		if ( ! $this->allowed() ) {
			return $empty;
		}

		$parsed = LogFilter::parse( $filters );

		if ( null === $parsed['filter'] ) {
			return array_replace(
				$empty,
				array(
					'status' => self::INVALID_INPUT,
					'issues' => $parsed['issues'],
				)
			);
		}

		$filter = $parsed['filter'];
		$now    = $this->now();
		$read   = $this->store->page( $page, $per_page, $order, $filter, $now );

		if ( Store::OK !== $read['status'] ) {
			return array_replace( $empty, array( 'status' => $read['status'] ) ) + ( isset( $read['marker'] ) ? array( 'marker' => $read['marker'] ) : array() );
		}

		$counted = $this->store->count( $filter, $now );
		$items   = array();

		foreach ( $read['items'] as $item ) {
			$items[] = null === $item['entry'] ? self::corrupt_view( $item['id'] ) : self::view( $item['entry'] );
		}

		$total = Store::OK === $counted['status'] ? $counted['count'] : 0;

		return array(
			'status' => self::OK,
			'items'  => $items,
			'total'  => $total,
			'pages'  => is_int( $per_page ) && $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
			'query'  => array_merge( $filter->to_array(), array( 'order' => is_string( $order ) ? $order : Store::ORDER_RECENT ) ),
			'issues' => array(),
		);
	}

	/**
	 * What the log holds and how fresh it is, as real counts: the rows, how many addresses were last seen within one, seven and thirty days, how many are
	 * past the retention (the rows the next cleanup removes), the first and the last time anything was seen, and the retention itself. An address is
	 * counted when it was seen in the window, never per request: a row keeps one cumulative counter since its first time, and no number per day is derived
	 * from it. The retention is by the last time an address was seen, then, while the log is full, the oldest rows go first.
	 *
	 * @return array{status: string, marker?: string, counts: array<string, int|string|null>|null, retention: array{enabled: bool, ttl_days: int, max_rows: int, basis: string, cutoff: string}}
	 */
	public function summary(): array {
		$now = $this->now();

		if ( ! $this->allowed() ) {
			return array(
				'status'    => self::FORBIDDEN,
				'counts'    => null,
				'retention' => self::retention( MonitorSettings::default_settings(), $now ),
			);
		}

		$settings = $this->settings->get();
		$read     = $this->store->summary( $now, $settings->ttl_days() );

		return array_merge(
			array(
				'status'    => $read['status'],
				'counts'    => $read['counts'],
				'retention' => self::retention( $settings, $now ),
			),
			isset( $read['marker'] ) ? array( 'marker' => $read['marker'] ) : array()
		);
	}

	/**
	 * Makes an address of the log one that the monitor no longer records: the address of a row is added, exactly, to the ignored addresses of the settings
	 * (below the home path, like every list of the monitor; it is never a prefix, so "/old" does not ignore "/older" or "/old/"), and then the row is
	 * removed. "Add this address" is a change of a set inside the settings document, not a write of a whole list: it is applied (SettingsStore::change()) to the
	 * list as the database holds it when the write is made, and again, a bounded number of times, when another request was quicker, so the addresses another
	 * request added or removed in between are kept or stay gone. The row is removed only after the address is durably in a document this build may write: stored
	 * by this call, or found in the document that was read for it from the database (never in the options cache, which can be behind); an address that is
	 * already there just loses its row. The row is deleted by ONE statement that is conditioned on that settings row, by its number and its exact bytes
	 * (Store::delete_while_setting()), because a check followed by a plain delete leaves a moment in which another request can unignore the address or store a
	 * document of a newer version: such a document keeps the row, the address is proven again (SettingsStore::ATTEMPTS times at most) and, when it cannot be, the
	 * row stays and the answer says why. The list is bounded (MonitorSettings::IGNORE_MAX); a full list, a settings document that is of a newer version or
	 * unreadable, a change that was overtaken at every attempt (stale) and a failed write leave the row where it is and say why. The capability is asked before
	 * every attempt to write or to conclude, a retry included, and again right before the row is deleted: when it is refused after the address was stored, the
	 * address stays ignored, the row stays in the log and "removed" says so. This is the same settings document and the same write as the settings screen, so
	 * nothing here is a second source of truth. With $dry_run nothing is written or removed: the document is read from the database, the address that would be
	 * ignored is judged by the same settings parser and shown, and a document that a real call would not write answers "blocked" as the real call does.
	 *
	 * @param mixed $id      The id of the row.
	 * @param bool  $dry_run Whether to only judge and show the address.
	 * @return array{status: string, marker?: string, path: string|null, already: bool, removed: bool, issues: list<Issue>} The address as it is ignored, and whether it was ignored in the document the answer rests on (before this call wrote anything).
	 */
	public function ignore( mixed $id, bool $dry_run = false ): array {
		$answer = array(
			'status'  => self::FORBIDDEN,
			'path'    => null,
			'already' => false,
			'removed' => false,
			'issues'  => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		$read = $this->store->get( $id );

		if ( Store::OK !== $read['status'] || null === $read['entry'] ) {
			return array_replace( $answer, array( 'status' => $read['status'] ) ) + ( isset( $read['marker'] ) ? array( 'marker' => $read['marker'] ) : array() );
		}

		$path = Policy::site_path( $read['entry']['uri'], $this->home() );

		if ( $dry_run ) {
			return $this->judge_ignore( $answer, $path );
		}

		$wrote = false;

		for ( $attempt = 1; $attempt <= SettingsStore::ATTEMPTS; ++$attempt ) {
			$saved = $this->settings->change(
				static function ( MonitorSettings $base ) use ( $path ): ?array {
					$list = $base->ignore_paths();

					return in_array( $path, $list, true ) ? null : array( 'ignore_paths' => array_merge( $list, array( $path ) ) );
				},
				fn (): bool => $this->allowed()
			);

			if ( SettingsStore::DENIED === $saved['status'] ) {
				return $answer;
			}

			if ( SettingsStore::SAVED !== $saved['status'] || null === $saved['row'] ) {
				return array_replace(
					$answer,
					array(
						'status' => SettingsStore::INVALID === $saved['status'] ? self::INVALID_INPUT : ( SettingsStore::SAVED === $saved['status'] ? SettingsStore::FAILED : $saved['status'] ),
						'path'   => $path,
						'issues' => $saved['issues'],
					)
				);
			}

			$wrote = $wrote || $saved['written'];

			// The address is in a document of this build, stored by this call or found there by the read that was made for it, and $saved['row'] is that row with its exact bytes. The row of the log
			// goes only for a person who may still change the log (asked again right here), and only while the settings still are that row: one statement deletes it conditioned on them, so an
			// unignore, a document of a newer version or a row that was replaced in between keeps the row of the log (a "guard") and the address is proven again, a bounded number of times.
			if ( ! $this->allowed() ) {
				$removed = false;
			} else {
				$deleted = $this->store->delete_while_setting( $read['entry']['id'], $saved['row']['id'], $saved['row']['raw'] );

				if ( Store::GUARD === $deleted['status'] ) {
					continue;
				}

				$removed = Store::OK === $deleted['status'];
			}

			return array(
				'status'  => self::OK,
				'path'    => $path,
				'already' => ! $wrote,
				'removed' => $removed,
				'issues'  => array(),
			);
		}

		return array_replace(
			$answer,
			array(
				'status' => SettingsStore::STALE,
				'path'   => $path,
			)
		);
	}

	/**
	 * Takes an address off the ignored addresses, so that the monitor records it again (a 404 that happens after this is logged as any other). It is a change of a set
	 * inside the settings document: the address is taken off the list as the database holds it when the write is made (see ignore()), so the other ignored addresses
	 * are kept, however they changed in between, and an address that another request already took off is "not found". The capability is asked before every attempt to write.
	 *
	 * @param mixed $path The address exactly as it is in the ignored list (see settings()).
	 * @return array{status: string, issues: list<Issue>} The status is ok, not_found when the address is not ignored, or a word of the settings store.
	 */
	public function unignore( mixed $path ): array {
		$answer = array(
			'status' => self::FORBIDDEN,
			'issues' => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		if ( ! is_string( $path ) ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$saved = $this->settings->change(
			static function ( MonitorSettings $base ) use ( $path ): ?array {
				$list = $base->ignore_paths();

				return in_array( $path, $list, true ) ? array( 'ignore_paths' => array_values( array_diff( $list, array( $path ) ) ) ) : null;
			},
			fn (): bool => $this->allowed()
		);

		if ( SettingsStore::DENIED === $saved['status'] ) {
			return $answer;
		}

		if ( SettingsStore::SAVED === $saved['status'] ) {
			return array_replace( $answer, array( 'status' => $saved['written'] ? self::OK : Store::NOT_FOUND ) );
		}

		return array(
			'status' => SettingsStore::INVALID === $saved['status'] ? self::INVALID_INPUT : $saved['status'],
			'issues' => $saved['issues'],
		);
	}

	/**
	 * One row of the log.
	 *
	 * @param mixed $id The id of the row.
	 * @return array{status: string, marker?: string, entry: EntryView|null}
	 */
	public function entry( mixed $id ): array {
		if ( ! $this->allowed() ) {
			return array(
				'status' => self::FORBIDDEN,
				'entry'  => null,
			);
		}

		$read   = $this->store->get( $id );
		$answer = array(
			'status' => $read['status'],
			'entry'  => null === $read['entry'] ? null : self::view( $read['entry'] ),
		);

		return isset( $read['marker'] ) ? array_merge( $answer, array( 'marker' => $read['marker'] ) ) : $answer;
	}

	/**
	 * Deletes one row.
	 *
	 * @param mixed $id The id of the row.
	 * @return array{status: string, marker?: string}
	 */
	public function delete( mixed $id ): array {
		return $this->allowed() ? $this->store->delete( $id ) : array( 'status' => self::FORBIDDEN );
	}

	/**
	 * Deletes several rows (at most BULK_MAX different ids). A row that cannot be deleted does not stop the others.
	 *
	 * @param mixed $ids A list of row ids.
	 * @return array{status: string, done: int, failed: list<int>}
	 */
	public function delete_many( mixed $ids ): array {
		$answer = array(
			'status' => self::INVALID_INPUT,
			'done'   => 0,
			'failed' => array(),
		);

		if ( ! $this->allowed() ) {
			return array_replace( $answer, array( 'status' => self::FORBIDDEN ) );
		}

		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids || count( $ids ) > self::BULK_MAX ) {
			return $answer;
		}

		$unique = array();

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return $answer;
			}

			$unique[ $id ] = $id;
		}

		$answer['status'] = self::OK;

		foreach ( $unique as $id ) {
			$result = $this->store->delete( $id );

			if ( Store::OK === $result['status'] ) {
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
	 * Removes every row of the log.
	 *
	 * @return array{status: string, marker?: string, deleted: int}
	 */
	public function clear(): array {
		return $this->allowed() ? $this->store->clear() : array(
			'status'  => self::FORBIDDEN,
			'deleted' => 0,
		);
	}

	/**
	 * Makes a redirect rule from a logged path and removes the row. The rule is an exact, enabled, case sensitive rule whose source is the
	 * path of the row; the target, the status and the query mode are the input, and the rule is judged exactly like any rule.
	 *
	 * @param mixed                   $id    The id of the row.
	 * @param array<array-key, mixed> $input The fields of CONVERT_FIELDS: target (text), status (301, 302, 307, 308 or 410) and optionally query_mode.
	 * @return array{status: string, marker?: string, rule_id: int|null, removed: bool, issues: list<Issue>}
	 */
	public function convert( mixed $id, array $input ): array {
		$answer = array(
			'status'  => self::FORBIDDEN,
			'rule_id' => null,
			'removed' => false,
			'issues'  => array(),
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, self::CONVERT_FIELDS, true ) ) {
				$answer['issues'][] = new Issue( (string) $key, 'unknown_key', __( 'Unknown conversion field.', 'magnero-seo' ) );
			}
		}

		if ( array() !== $answer['issues'] ) {
			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$read = $this->store->get( $id );

		if ( Store::OK !== $read['status'] || null === $read['entry'] ) {
			return array_replace( $answer, array( 'status' => $read['status'] ) ) + ( isset( $read['marker'] ) ? array( 'marker' => $read['marker'] ) : array() );
		}

		// The logged address does not exist: a rule that sends the visitor to the very same path (with or without a query) leads nowhere.
		$target = $input['target'] ?? '';

		if ( is_string( $target ) && '' !== $target && '/' === $target[0] && Rule::normalize_source( substr( $target, 0, strcspn( $target, '?#' ) ) ) === $read['entry']['uri'] ) {
			$answer['issues'][] = new Issue( 'target', 'self_redirect', __( 'The target is the logged address itself: the visitor would be sent back to the page that does not exist.', 'magnero-seo' ) );

			return array_replace( $answer, array( 'status' => self::INVALID_INPUT ) );
		}

		$made = $this->rules->create(
			array(
				'source'      => $read['entry']['uri'],
				'target'      => $input['target'] ?? '',
				'status'      => $input['status'] ?? null,
				'match_type'  => MatchRule::EXACT,
				'query'       => '',
				'query_mode'  => $input['query_mode'] ?? MatchRule::QUERY_IGNORE,
				'ignore_case' => false,
				'enabled'     => true,
			)
		);

		if ( RuleManagement::OK !== $made['status'] ) {
			$answer['issues'] = $made['issues'];

			return array_replace( $answer, array( 'status' => $made['status'] ) ) + ( isset( $made['marker'] ) ? array( 'marker' => $made['marker'] ) : array() );
		}

		$removed = $this->store->delete( $read['entry']['id'] );

		return array(
			'status'  => self::OK,
			'rule_id' => $made['id'],
			'removed' => Store::OK === $removed['status'],
			'issues'  => array(),
		);
	}

	/**
	 * The settings of the monitor and what the schedule is doing.
	 *
	 * @return array{status: string, settings: MonitorSettings, blocked: string|null, scheduled: bool}
	 */
	public function settings(): array {
		if ( ! $this->allowed() ) {
			return array(
				'status'    => self::FORBIDDEN,
				'settings'  => MonitorSettings::default_settings(),
				'blocked'   => null,
				'scheduled' => false,
			);
		}

		return array(
			'status'    => self::OK,
			'settings'  => $this->settings->get(),
			'blocked'   => $this->settings->blocker(),
			'scheduled' => null !== $this->schedule && $this->schedule->is_scheduled(),
		);
	}

	/**
	 * Applies a change to the settings, strictly (see SettingsStore::save()): the keys of the input are applied to the document as the database holds it when the write is
	 * made, and a write that another request overtook is made again from the new document, a bounded number of times, so the fields the input does not name are never
	 * written back from an older read. The capability is asked before every attempt to write, a retry included. The statuses are those of the settings store: saved, invalid,
	 * blocked (the stored document is of a newer version or is no document), failed, stale (overtaken at every attempt, nothing written), or forbidden.
	 *
	 * @param array<array-key, mixed> $input The keys to change, in the types MonitorSettings::parse() expects.
	 * @return array{status: string, settings: MonitorSettings, issues: list<Issue>}
	 */
	public function save_settings( array $input ): array {
		$forbidden = array(
			'status'   => self::FORBIDDEN,
			'settings' => MonitorSettings::default_settings(),
			'issues'   => array(),
		);

		if ( ! $this->allowed() ) {
			return $forbidden;
		}

		$saved = $this->settings->save( $input, fn (): bool => $this->allowed() );

		return SettingsStore::DENIED === $saved['status'] ? $forbidden : $saved;
	}

	/**
	 * The saved switch of the monitor as ONE fresh read of the row (never the options cache) and the revision of that very read, for a caller that may manage the monitor, else null. Nothing is
	 * written and nothing is scheduled. "state" is "absent" (no row: the monitor is off), "row" (a document this build may write), "blocked" (a newer or unreadable document: "blocker" names it, the revision
	 * is empty and nothing can be saved over it) or "failed" (the database did not answer: nothing is known, the revision is empty). The revision is the text SettingsStore::revision_of() makes from the row.
	 *
	 * @return array{state: string, enabled: bool, revision: string, blocker: string|null}|null
	 */
	public function switch_view(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$basis    = $this->settings->fresh();
		$writable = SettingsStore::FRESH_ABSENT === $basis['state'] || SettingsStore::FRESH_ROW === $basis['state'];

		return array(
			'state'    => $basis['state'],
			'enabled'  => $writable && $basis['settings']->enabled(),
			'revision' => $writable ? SettingsStore::revision_of( $basis ) : '',
			'blocker'  => $basis['blocker'],
		);
	}

	/**
	 * Switches the monitor on or off, bound to the revision that switch_view() gave: the stored row must still be exactly that row, or nothing is written and the answer is "stale" (the change is never
	 * rebased on a newer document and never tried again; see SettingsStore::change()). Only the one flag is patched, so every other setting stays as stored. A revision that is not one this build makes is
	 * "invalid" (nothing is read). The permission is asked before anything is read and again right before the write. The statuses are those of save_settings(); "written" says whether this call changed the row
	 * (false with "saved" means the row already held the choice).
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the row the change is based on.
	 * @return array{status: string, settings: MonitorSettings, issues: list<Issue>, written: bool}
	 */
	public function set_enabled( bool $enabled, string $revision ): array {
		$answer = array(
			'status'   => self::FORBIDDEN,
			'settings' => MonitorSettings::default_settings(),
			'issues'   => array(),
			'written'  => false,
		);

		if ( ! $this->allowed() ) {
			return $answer;
		}

		if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $revision ) ) {
			return array_replace( $answer, array( 'status' => SettingsStore::INVALID ) );
		}

		$changed = $this->settings->change(
			static fn ( MonitorSettings $current ): ?array => $current->enabled() === $enabled ? null : array( 'enabled' => $enabled ),
			fn (): bool => $this->allowed(),
			$revision
		);

		return array(
			'status'   => $changed['status'],
			'settings' => $changed['settings'],
			'issues'   => $changed['issues'],
			'written'  => $changed['written'],
		);
	}

	/**
	 * What a real ignore() would say about an address, without writing anything: the document is read from the database (a refused one is "blocked", a read the database did not
	 * answer is "failed"), the address is looked for in it, and a list that has no room for it is judged by the settings parser like any other input.
	 *
	 * @param array{status: string, path: string|null, already: bool, removed: bool, issues: list<Issue>} $answer The answer of a refused call, the base of the answer.
	 * @param string                                                                                      $path   The address as it is ignored.
	 * @return array{status: string, path: string|null, already: bool, removed: bool, issues: list<Issue>}
	 */
	private function judge_ignore( array $answer, string $path ): array {
		$basis = $this->settings->fresh();

		if ( SettingsStore::FRESH_BLOCKED === $basis['state'] || SettingsStore::FRESH_FAILED === $basis['state'] ) {
			return array_replace(
				$answer,
				array(
					'status' => SettingsStore::FRESH_BLOCKED === $basis['state'] ? SettingsStore::BLOCKED : SettingsStore::FAILED,
					'path'   => $path,
				)
			);
		}

		$list    = $basis['settings']->ignore_paths();
		$already = in_array( $path, $list, true );
		$issues  = $already ? array() : MonitorSettings::parse( array( 'ignore_paths' => array_merge( $list, array( $path ) ) ), $basis['settings'] )['issues'];

		return array_replace(
			$answer,
			array(
				'status'  => array() === $issues ? self::OK : self::INVALID_INPUT,
				'path'    => $path,
				'already' => $already,
				'issues'  => $issues,
			)
		);
	}

	/**
	 * The view of a stored row that every transport gets.
	 *
	 * @param array{id: int, uri_hash: string, uri: string, hits: string, first_seen_at: string, last_seen_at: string} $entry The row.
	 * @return EntryView
	 */
	private static function view( array $entry ): array {
		return array(
			'id'            => $entry['id'],
			'valid'         => true,
			'path'          => $entry['uri'],
			'hits'          => $entry['hits'],
			'first_seen_at' => $entry['first_seen_at'],
			'last_seen_at'  => $entry['last_seen_at'],
		);
	}

	/**
	 * The view of a row that does not decode: its id only, so that it can still be found and deleted.
	 *
	 * @param int $id The id of the row.
	 * @return EntryView
	 */
	private static function corrupt_view( int $id ): array {
		return array(
			'id'            => $id,
			'valid'         => false,
			'path'          => '',
			'hits'          => '0',
			'first_seen_at' => '',
			'last_seen_at'  => '',
		);
	}

	/**
	 * The retention of the monitor as plain values: whether it records, how long a row is kept after it was last seen, the capacity, and the moment before
	 * which a row counts as expired now.
	 *
	 * @param MonitorSettings $settings The settings.
	 * @param string          $now      The current UTC time.
	 * @return array{enabled: bool, ttl_days: int, max_rows: int, basis: string, cutoff: string}
	 */
	private static function retention( MonitorSettings $settings, string $now ): array {
		return array(
			'enabled'  => $settings->enabled(),
			'ttl_days' => $settings->ttl_days(),
			'max_rows' => $settings->max_rows(),
			'basis'    => 'last_seen',
			'cutoff'   => gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - $settings->ttl_days() * 86400 ),
		);
	}

	/**
	 * The current UTC time as the store wants it.
	 */
	private function now(): string {
		return null === $this->clock ? gmdate( 'Y-m-d H:i:s' ) : (string) ( $this->clock )();
	}

	/**
	 * The absolute home URL of the site, empty when it cannot be read (an address is then kept as it is logged, with its home path).
	 */
	private function home(): string {
		try {
			$url = null === $this->home_url ? home_url( '/' ) : ( $this->home_url )();
		} catch ( Throwable ) {
			return '';
		}

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Whether the current user may manage the log: the capability closure answered exactly true. A closure that throws is a no. Every call asks the closure again and the
	 * answer of one call says nothing about the next (the right can be taken away between an attempt to write and its retry, or before the row of the log is removed).
	 *
	 * @phpstan-impure
	 */
	private function allowed(): bool {
		try {
			return true === ( $this->can_manage )();
		} catch ( Throwable ) {
			return false;
		}
	}
}
