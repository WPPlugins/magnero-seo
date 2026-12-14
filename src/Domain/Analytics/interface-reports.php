<?php
/**
 * The reports of Search Console and Analytics 4, as a screen, a tool or the setup steps ask for them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

/**
 * The narrow door of the report consumers (the Analytics screen, the connections services, the setup step and the MCP tools): who may read reports, what may be said about each service,
 * the two reports that can reach Google and their stored-only twins. It names no token, client, cache or configuration: an implementation owns those. The direct implementation is
 * ReportService, which is also what the composition builds by default; nothing here says that another one exists.
 *
 * The rules every implementation keeps, because the consumers depend on them:
 *
 * - search() and ga4() are the only calls that may start a fetch. They answer a table (DATA or EMPTY), a failure without a table (ERROR), or PENDING: the request was accepted but there is no table yet
 *   (Outcome::pending()). A pending answer has no table, no fetched time and no stored key, wrote nothing to the stored reports, and carries the query that was asked and whether the logical operation was
 *   handed to its service (attempted). It never says that a report was measured or completed, and the consumer never turns it into an empty or a failed report.
 * - search_stored(), ga4_stored() and stored() are local reads: no token, no request, no queue, no write and no repair of a stored report, whatever the implementation behind them is. They never answer PENDING.
 * - The state words are the ones of the constants below; an implementation answers no other word.
 */
interface Reports {

	/**
	 * The module is off.
	 */
	public const OFF = 'off';

	/**
	 * The service is not connected.
	 */
	public const NOT_CONNECTED = 'not_connected';

	/**
	 * The authorization has to be given again.
	 */
	public const REAUTHORIZE = 'reauthorize';

	/**
	 * Connected, but no property is chosen.
	 */
	public const NO_PROPERTY = 'no_property';

	/**
	 * Connected with a property: a report can be run.
	 */
	public const READY = 'ready';

	/**
	 * Whether the caller may read reports.
	 */
	public function allowed(): bool;

	/**
	 * What may be said about each service, without any secret; null when the caller may not read reports.
	 *
	 * @return array<string, array{state: string, property: string, connected_at: int}>|null
	 */
	public function status(): ?array;

	/**
	 * Runs a Search Console query.
	 *
	 * @param SearchQuery $query   The query.
	 * @param bool        $refresh Whether to ask the API even when the stored table is fresh.
	 */
	public function search( SearchQuery $query, bool $refresh = false ): Outcome;

	/**
	 * Runs an Analytics 4 report.
	 *
	 * @param Ga4Query $query   The query.
	 * @param bool     $refresh Whether to ask the API even when the stored table is fresh.
	 */
	public function ga4( Ga4Query $query, bool $refresh = false ): Outcome;

	/**
	 * The stored copy of a Search Console query, and nothing else: no token, no request, no queue, no write.
	 *
	 * @param SearchQuery $query The query.
	 */
	public function search_stored( SearchQuery $query ): Outcome;

	/**
	 * The stored copy of an Analytics 4 query, and nothing else: no token, no request, no queue, no write.
	 *
	 * @param Ga4Query $query The query.
	 */
	public function ga4_stored( Ga4Query $query ): Outcome;

	/**
	 * The stored report of a service for the connected authorization and property: the one with this key, or the newest. Nothing is fetched, queued or written.
	 *
	 * @param string      $service The service id.
	 * @param string|null $key     The key of an entry, null for the newest.
	 * @return array{key: string, outcome: Outcome}|null Null for every reason that no stored report may be shown.
	 */
	public function stored( string $service, ?string $key = null ): ?array;
}
