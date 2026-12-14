<?php
/**
 * The tools of the Google connections and the search and analytics reports.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome as ReportOutcome;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerStore;
use MagneroSEO\Infrastructure\WordPress\Connections\ConnectionManagement;
use MagneroSEO\Infrastructure\WordPress\Connections\Services as ConnectionServices;

/**
 * Delegates to the connections facade, which Services builds lazily the first time a call that passed the Guard needs it (never at boot, never for a
 * refused caller). The management carries its own administrator authorization, the real revision of the configuration (compare-and-swap, STALE
 * otherwise), the module switch and the mutation lock; the report service decides who may read a report. Nothing here returns or logs a token, the client
 * secret or the key of the encrypted store (even the key's fingerprint is left out of the status); the one secret that goes through is the client
 * secret of connections-save-client, written to the encrypted store and not kept anywhere else. No tool takes an address.
 *
 * The two report tools that can reach Google are writes, and what they answer follows what the report service says it did: a call that never got to the token or fetch step (a refusal, a
 * fresh stored copy) is not an attempt and is not audited; a call that did is an attempt in whatever it ends with, a failure included, so it is audited and never hidden as a read. The twin
 * of each (the same name with the stored ending) is a read that only looks at the stored copy of exactly the same query: it has no way to ask Google, refresh a token or write the
 * cache, and a copy that is missing, old or of another connection is never replaced by another one. What a report answer says about its own course (fetch_attempted, cache_write,
 * age_seconds) is what the service knows and nothing more: no count of requests and no refresh flag.
 *
 * The five connections-source-* tools (status, select, sync, repair, reset: the central source of the reports and tools) are served by BrokerConnectionHandler over the broker parts of the same facade. The four DIRECT
 * changes (the client, the consent, the properties) refuse a central or unreadable source before the management is asked and compare the source generation after (direct_source()); a facade without broker parts is unchanged.
 * The failure contract of fetched_report() is deliberately unchanged: an attempted fetch that ends with an error is a failed call even when an older table exists (it is read with the stored tool); a provider answer
 * marked stale with no error is a separate, valid result.
 *
 * The tools of URL Inspection, the keyword watchlist and PageSpeed are served by GoogleToolsHandler over the optional facade of the connections services (the same services as the screen and the schedule).
 */
final class ConnectionHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$connections = $this->services->connections();

		if ( null === $connections ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		return match ( $tool ) {
			'analytics-status' => $this->report_status( $connections->reports ),
			'analytics-search' => $this->search( $connections->reports, $args, true ),
			'analytics-search-stored' => $this->search( $connections->reports, $args, false ),
			'analytics-ga4' => $this->ga4( $connections->reports, $args, true ),
			'analytics-ga4-stored' => $this->ga4( $connections->reports, $args, false ),
			'google-tools-status', 'google-tools-configure', 'google-tools-url-add', 'google-tools-url-remove', 'pagespeed-key-save', 'pagespeed-key-remove', 'inspection-stored', 'inspection-list', 'inspection-export', 'inspection-run', 'inspection-enqueue', 'watchlist-list', 'watchlist-history', 'watchlist-export', 'watchlist-add', 'watchlist-update', 'watchlist-remove', 'watchlist-refresh', 'pagespeed-stored', 'pagespeed-list', 'pagespeed-run', 'google-tools-jobs', 'google-tools-process', 'google-tools-cancel', 'google-tools-clear' => $this->google_tools( $connections, $tool, $args, $dry ),
			'connections-source-status', 'connections-source-select', 'connections-source-sync', 'connections-source-repair', 'connections-source-reset' => ( new BrokerConnectionHandler( $connections ) )->call( $tool, $args, $dry ),
			default => $this->manage( $connections, $tool, $args ),
		};
	}

	/**
	 * Runs one of the DIRECT Search Console and Analytics connection changes (the client, the consent, the properties) only while the stored source is the direct one: a central or an unreadable source refuses it BEFORE the
	 * management is asked (no direct token, consent or property list is used under another source), and the generation of the source (backend, epoch, revision) is compared again AFTER: a source that moved meanwhile gives
	 * no success (and no consent address), answered as stale and audited when the change was handed over. A facade without broker parts is exactly the direct one, as before. The module switch, the disconnect, the discard
	 * and the cleanup are not guarded here: they keep their own explicit meaning, and none of them revokes anything of the central service.
	 *
	 * @param ConnectionServices $connections The connections facade.
	 * @param callable           $run         Makes the change and answers its outcome.
	 *
	 * @phpstan-param callable(): Outcome $run
	 */
	private function direct_source( ConnectionServices $connections, callable $run ): Outcome {
		$broker = $connections->broker;

		if ( null === $broker ) {
			return $run();
		}

		// The current person is captured BEFORE the source is read (the read runs callbacks): the same positive person with the live management right is required after it, before the direct callback, and again after
		// it; a change is never answered as a success (and no consent address is returned). A refusal before the callback is not an attempt.
		$user   = get_current_user_id();
		$before = $broker->store->state( true );

		if ( BrokerStore::DEFAULT !== $before['status'] && BrokerStore::PRESENT !== $before['status'] ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'backend_unavailable' );
		}

		if ( BrokerStore::CENTRAL === $before['backend'] ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'backend_central' );
		}

		// The choice of verification codes is not the direct source either: the direct connection is changed only while the direct source is the one saved.
		if ( BrokerStore::DIRECT !== $before['backend'] ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'backend_unavailable' );
		}

		if ( $user < 1 || get_current_user_id() !== $user || ! $broker->management->allowed() ) {
			return Outcome::refused( Outcome::STALE, array(), false, 'context_changed' );
		}

		$outcome = $run();
		$after   = $broker->store->state( true );
		$moved   = $after['status'] !== $before['status'] || $after['backend'] !== $before['backend'] || $after['epoch'] !== $before['epoch'] || $after['revision'] !== $before['revision'];

		if ( ( $moved || get_current_user_id() !== $user || ! $broker->management->allowed() ) && ( $outcome->is_ok() || $outcome->attempted ) ) {
			return Outcome::refused( Outcome::STALE, array(), true, $moved ? 'backend_changed' : 'context_changed' );
		}

		return $outcome;
	}

	/**
	 * The tools of URL Inspection, the keyword watchlist and PageSpeed: handed to their own handler over the optional facade of the connections services. A site whose composition did not give the facade has no
	 * such tools to serve: the call is unavailable, and never answered by another account, another service or another facade.
	 *
	 * @param ConnectionServices   $connections The connections facade.
	 * @param string               $tool        The tool name.
	 * @param array<string, mixed> $args        The validated input.
	 * @param bool                 $dry         Whether the call is a dry run.
	 */
	private function google_tools( ConnectionServices $connections, string $tool, array $args, bool $dry ): Outcome {
		$tools = $connections->google_tools;

		return null === $tools ? Outcome::refused( Outcome::UNAVAILABLE ) : ( new GoogleToolsHandler( $tools ) )->call( $tool, $args, $dry );
	}

	/**
	 * The tools of the connections.
	 *
	 * @param ConnectionServices   $connections The connections facade.
	 * @param string               $tool        The tool name.
	 * @param array<string, mixed> $args        The validated input.
	 */
	private function manage( ConnectionServices $connections, string $tool, array $args ): Outcome {
		$management = $connections->management;
		$revision   = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$service    = isset( $args['service'] ) ? (string) $args['service'] : '';

		return match ( $tool ) {
			'connections-status' => $this->status( $management ),
			'connections-set-enabled' => self::result( $management->set_enabled( (bool) $args['enabled'] ) ),
			'connections-save-client' => $this->direct_source( $connections, fn (): Outcome => self::result( $management->save_credentials( (string) $args['client_id'], (string) $args['client_secret'], $revision ) ) ),
			'connections-connect-start' => $this->direct_source( $connections, fn (): Outcome => $this->connect( $management, $service, $revision ) ),
			'connections-refresh-properties' => $this->direct_source( $connections, fn (): Outcome => self::result( $management->refresh_properties( $service, $revision ) ) ),
			'connections-select-property' => $this->direct_source( $connections, fn (): Outcome => self::result( $management->select_property( $service, (string) $args['property'], $revision ) ) ),
			'connections-disconnect' => self::disconnected( $management->disconnect( $service, $revision ) ),
			'connections-discard-vault' => self::disconnected( $management->discard_vault( $revision, true ) ),
			'connections-cleanup-retry' => self::retried( $management->retry_cleanup( $revision, true ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the connections, without any secret and without the fingerprint of the key.
	 *
	 * @param ConnectionManagement $management The management.
	 */
	private function status( ConnectionManagement $management ): Outcome {
		$snapshot = $management->snapshot();

		if ( null === $snapshot ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		unset( $snapshot['vault']['key_id'] );

		return Outcome::read( array( 'connections' => $snapshot ) );
	}

	/**
	 * Starts the consent of a service and returns the address of the consent screen for the person to open.
	 *
	 * @param ConnectionManagement $management The management.
	 * @param string               $service    The service.
	 * @param int                  $revision   The revision the caller read.
	 */
	private function connect( ConnectionManagement $management, string $service, int $revision ): Outcome {
		$started = $management->begin_authorization( $service, $revision );

		if ( ! $started['result']->ok() || null === $started['url'] ) {
			return self::result( $started['result'] );
		}

		return Outcome::done(
			array(
				'authorization_url' => $started['url'],
				'revision'          => $started['result']->revision,
				'expires_in'        => 600,
				'next'              => 'Open the address in a browser while signed in to this site as the same user. The connection is completed by that browser callback only.',
			)
		);
	}

	/**
	 * The state of the reports.
	 *
	 * @param Reports $reports The report service.
	 */
	private function report_status( Reports $reports ): Outcome {
		$status = $reports->status();

		return null === $status ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'reports' => $status ) );
	}

	/**
	 * One page of a Search Console report: the tool that can reach Google ($fetch) or its twin that answers the stored copy of exactly the same query and nothing else. Both build the query
	 * with the one parser (SearchQuery::from_input) and ask the one service; the twin has no refresh field (the schema is closed) and is never given one here.
	 *
	 * @param Reports              $reports The report service.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $fetch   True for the tool that can ask Google, false for the stored copy.
	 */
	private function search( Reports $reports, array $args, bool $fetch ): Outcome {
		$built = SearchQuery::from_input( $args, Bounds::today( time() ) );

		if ( null === $built['query'] ) {
			return self::query_issues( $built['issues'] );
		}

		if ( ! $fetch ) {
			return self::stored_report( $reports->search_stored( $built['query'] ), $built['query']->to_array() );
		}

		$refresh = true === ( $args['refresh'] ?? false );

		return self::fetched_report( $reports->search( $built['query'], $refresh ) );
	}

	/**
	 * One page of a Google Analytics 4 report: the tool that can reach Google ($fetch) or its twin that answers the stored copy of exactly the same query and nothing else.
	 *
	 * @param Reports              $reports The report service.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $fetch   True for the tool that can ask Google, false for the stored copy.
	 */
	private function ga4( Reports $reports, array $args, bool $fetch ): Outcome {
		$built = Ga4Query::from_input( $args, Bounds::today( time() ) );

		if ( null === $built['query'] ) {
			return self::query_issues( $built['issues'] );
		}

		if ( ! $fetch ) {
			return self::stored_report( $reports->ga4_stored( $built['query'] ), $built['query']->to_array() );
		}

		$refresh = true === ( $args['refresh'] ?? false );

		return self::fetched_report( $reports->ga4( $built['query'], $refresh ) );
	}

	/**
	 * The refusal of a report query: the names of the refused parts.
	 *
	 * @param string[] $fields The refused parts.
	 */
	private static function query_issues( array $fields ): Outcome {
		return Outcome::refused( Outcome::INVALID, array_map( static fn ( string $field ): Issue => new Issue( $field, 'invalid', 'This part of the query is outside the accepted bounds.' ), $fields ) );
	}

	/**
	 * The outcome of the report tool that can reach Google, as the audit must see it. The Runner audits what is attempted, so this is where that is decided, from what the service says it
	 * did (ReportOutcome::$attempted: the token or the fetch step was handed to its service; the logical operation, not the proof of a request):
	 *
	 *  - pending (checked first, because it has no table and would otherwise read as a failure): the request was accepted and there is no table yet. The inner state is "pending" with no table, no
	 *    fetched time and no cache write, and it never says that a report was completed or measured. Attempted: the operation was handed to a service, so the outer answer is the existing
	 *    successful-operation envelope with count 0, and its audit meaning is ACCEPTANCE of an asynchronous operation, not completion and not a stored result (no new global status is used). Not
	 *    attempted: a read with the same inner state, and nothing is claimed as started or changed. Only the tool that can reach Google can get here; the stored twin never answers pending;
	 *  - not attempted: a refusal before that step, or the fresh stored copy, answered with no request. Neither is an attempted write, and neither is logged;
	 *  - attempted and a table of the API: a write that was done, with one entry stored (count 1) or none (count 0, the table is answered and cache_write says not_stored);
	 *  - attempted and anything else (the token service refused, the refresh or the request failed, the connection changed meanwhile, or the older copy came back with the reason that it
	 *    was not refreshed): a failure that was attempted, so it is audited as failed and no table is answered, not even the older one (that is what the stored tool is for). Nothing here
	 *    repeats it.
	 *
	 * @param ReportOutcome $report What the report service answered.
	 */
	private static function fetched_report( ReportOutcome $report ): Outcome {
		if ( ReportOutcome::PENDING === $report->state() ) {
			$view         = self::view( $report );
			$view['next'] = 'The request was accepted and the report is not ready: no table was fetched or stored, and nothing here says it was completed. Ask again later with the same query to look for the answer.';

			return $report->attempted ? Outcome::done( $view, 0 ) : Outcome::read( $view );
		}

		if ( ! $report->attempted ) {
			return null === $report->table ? self::refused_report( $report->error ) : Outcome::read( self::view( $report ) );
		}

		if ( null === $report->table || '' !== $report->error ) {
			return self::attempted_failure( $report->error );
		}

		return Outcome::done( self::view( $report ), ReportOutcome::CACHE_STORED === $report->cache_write ? 1 : 0 );
	}

	/**
	 * The outcome of the stored twin: the copy with its age, or the plain fact that no copy of exactly this query is stored, or the reason the target has none. It is a read that never
	 * attempts anything.
	 *
	 * @param ReportOutcome        $report What the report service answered.
	 * @param array<string, mixed> $query  The selection that was asked (the to_array() of the query).
	 */
	private static function stored_report( ReportOutcome $report, array $query ): Outcome {
		if ( null !== $report->table ) {
			return Outcome::read( self::view( $report ) );
		}

		if ( Result::NOT_FOUND !== $report->error ) {
			return self::refused_report( $report->error );
		}

		return Outcome::read(
			array(
				'state'           => 'not_stored',
				'cached'          => false,
				'stale'           => false,
				'fetched_at'      => null,
				'age_seconds'     => null,
				'error'           => null,
				'query'           => $query,
				'table'           => null,
				'fetch_attempted' => false,
				'cache_write'     => ReportOutcome::CACHE_NONE,
				'next'            => 'No copy of exactly this query is stored for the connected authorization and property, and nothing was requested from Google. The report tool without the stored ending asks Google and needs the write switch.',
			)
		);
	}

	/**
	 * What the answer of a report says: the table with its age, where it came from and what the call did. Nothing is invented. fetch_attempted is the logical operation handed to the token
	 * and fetch steps and is no proof that a request reached Google; cache_write is stored, not_stored (the table is valid and answered but the report cache did not take it) or none.
	 *
	 * @param ReportOutcome $report What the report service answered.
	 * @return array<string, mixed>
	 */
	private static function view( ReportOutcome $report ): array {
		return array(
			'state'           => $report->state(),
			'cached'          => $report->cached,
			'stale'           => $report->stale,
			'fetched_at'      => Views::time( $report->fetched_at ),
			'age_seconds'     => $report->cached && $report->observed_at > 0 ? max( 0, $report->observed_at - $report->fetched_at ) : null,
			'error'           => '' === $report->error ? null : $report->error,
			'query'           => $report->query,
			'table'           => null === $report->table ? null : $report->table->to_array(),
			'fetch_attempted' => $report->attempted,
			'cache_write'     => $report->cache_write,
		);
	}

	/**
	 * The refusal of a report call that stopped before the token or the fetch step: not attempted, a fixed word and nothing of Google.
	 *
	 * @param string $code The failure code of the service.
	 */
	private static function refused_report( string $code ): Outcome {
		return Result::FORBIDDEN === $code ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::refused( Outcome::UNAVAILABLE, array(), false, $code );
	}

	/**
	 * The failure of a report call that was handed to the token or the fetch step: attempted, so the audit records it as failed. A fixed word of the service is the reason, never a message of
	 * Google.
	 *
	 * @param string $code The failure code of the service.
	 */
	private static function attempted_failure( string $code ): Outcome {
		return match ( $code ) {
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN, array(), true ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true, 'target_changed' ),
			Result::BLOCKED, Result::LOCKED, Result::INSECURE => Outcome::refused( Outcome::BLOCKED, array(), true, $code ),
			Result::BUSY => Outcome::refused( Outcome::BUSY, array(), true ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $code ),
		};
	}

	/**
	 * The outcome of a disconnect or a discard. The authorization change is complete whenever the answer is OK (it is "done" and audited as done, even when a later part of the cleanup was not
	 * finished), and the data says the rest in fixed words: the detail word of the token ("revoked", "revoke_failed", "local_only", "locked", "vault_left"), each part of the cleanup that was made ("token",
	 * "cache", for Search Console "queue", "history" and "results", and "journal", the record that lets the cleanup be repeated) with its word (Result::CLEANUP_WORDS), "complete", which is true only when every
	 * part that came from the connection is "ok" (a part that cannot be made on the site is "missing", never left out, and older data without a provenance is "unattributed": neither is complete), and
	 * "retry_available", which is true when the identity is recorded and a part is left that a repeat can still improve (connections-cleanup-retry). A caller that reads only "ok" is therefore told, in the
	 * same answer, what is not proven to be gone; nothing is claimed about a part that did not finish. A discard that removed the unreadable secret store but could not write the configuration is a FAILED
	 * attempt with the reason "vault_removed" (the store is gone, the configuration still lists the old connections, nothing was rolled back or cleaned). Every other answer is the one of result(). No token,
	 * secret, address or message of Google is ever in it.
	 *
	 * @param Result $result What the management answered.
	 */
	private static function disconnected( Result $result ): Outcome {
		if ( 'vault_removed' === $result->detail && Result::OK !== $result->code ) {
			return Outcome::refused( Outcome::FAILED, array(), true, 'vault_removed' );
		}

		if ( Result::OK !== $result->code ) {
			return self::result( $result );
		}

		return Outcome::done(
			array(
				'revision'        => $result->revision,
				'detail'          => in_array( $result->detail, array( 'revoked', 'revoke_failed', 'local_only', 'locked', 'vault_left' ), true ) ? $result->detail : '',
				'cleanup'         => self::cleanup_view( $result ),
				'complete'        => $result->cleanup_complete(),
				'retry_available' => $result->retry_possible(),
			)
		);
	}

	/**
	 * The outcome of the repeat of an unfinished cleanup. Its data is the one of disconnected() without a token detail: "detail" is "none" when nothing was owed and "retried" otherwise, "cleanup" the first
	 * word that was not "ok" of each part over every entry that was repeated (and "journal"), "complete" and "retry_available" as for a disconnect. A record that is newer, damaged or unreadable (BLOCKED) or
	 * that the site does not keep (UNAVAILABLE) is refused with the reason "journal", before anything was cleaned. Every other answer is the one of result().
	 *
	 * @param Result $result What the management answered.
	 */
	private static function retried( Result $result ): Outcome {
		if ( 'journal' === $result->detail && Result::OK !== $result->code ) {
			return Result::BLOCKED === $result->code ? Outcome::refused( Outcome::BLOCKED, array(), false, 'journal' ) : Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'journal' );
		}

		if ( Result::OK !== $result->code ) {
			return self::result( $result );
		}

		return Outcome::done(
			array(
				'revision'        => $result->revision,
				'detail'          => 'none' === $result->detail ? 'none' : 'retried',
				'cleanup'         => self::cleanup_view( $result ),
				'complete'        => $result->cleanup_complete(),
				'retry_available' => $result->retry_possible(),
			),
			'none' === $result->detail ? 0 : 1
		);
	}

	/**
	 * The parts of a cleanup as the closed lists say them: only a part of Result::CLEANUP_PARTS, in their order, with a word of Result::CLEANUP_WORDS (anything else is "failed").
	 *
	 * @param Result $result What the management answered.
	 * @return array<string, string>
	 */
	private static function cleanup_view( Result $result ): array {
		$parts = array();

		foreach ( Result::CLEANUP_PARTS as $part ) {
			if ( isset( $result->cleanup[ $part ] ) ) {
				$parts[ $part ] = in_array( $result->cleanup[ $part ], Result::CLEANUP_WORDS, true ) ? $result->cleanup[ $part ] : 'failed';
			}
		}

		return $parts;
	}

	/**
	 * The outcome of a write of the connections: a fixed word, never a token, a secret or a message of Google.
	 *
	 * @param Result $result What the management answered.
	 */
	private static function result( Result $result ): Outcome {
		return match ( $result->code ) {
			Result::OK => Outcome::done( array( 'revision' => $result->revision ) ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => Outcome::refused( Outcome::INVALID, '' === $result->detail ? array() : array( new Issue( $result->detail, 'invalid', 'This field was refused.' ) ) ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Result::BLOCKED, Result::LOCKED, Result::INSECURE => Outcome::refused( Outcome::BLOCKED, array(), true, $result->code ),
			Result::BUSY => Outcome::refused( Outcome::BUSY, array(), true ),
			Result::DISABLED, Result::NOT_CONFIGURED, Result::NOT_CONNECTED => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $result->code ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $result->code ),
		};
	}
}
