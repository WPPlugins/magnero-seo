<?php
/**
 * The body of one report request to the central Google broker, and the canonical query the broker must echo for it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * A typed, validated selection with the broker's own limits (apps/api GoogleReportQuery at 885505e): dates inside 92 days, at most three dimensions of the provider's allowlist, for Analytics 1 to 4
 * metrics of its allowlist (for Search Console none: the four metrics are fixed and sending any is refused), at most ONE filter typed for the provider, 1 to 250 rows and a page from 1 to 10 (the offset is
 * (page - 1) * rows). Nothing is defaulted: every part is explicit, so the body that is sent says exactly what was asked, and expected() is exactly what the broker has to echo as "query". Search Console is
 * always web search with finalized data on the broker's side; other search types, URL Inspection and the watched keyword are other requests.
 *
 * What is NOT checked here, because only the broker's clock decides it: that the end day is not after today (UTC) and that the start is at most 480 days back. The broker answers 422 invalid_date_range for them.
 * The product's own screens may allow less than the broker (two dimensions, 100 rows): that is the caller's rule, and a request here is never widened or narrowed to fit it.
 */
final class BrokerReportRequest {

	/**
	 * Most days a report may cover.
	 */
	public const MAX_SPAN = 92;

	/**
	 * Most dimensions.
	 */
	public const MAX_DIMENSIONS = 3;

	/**
	 * Most metrics (Analytics).
	 */
	public const MAX_METRICS = 4;

	/**
	 * Most rows of a page.
	 */
	public const MAX_ROWS = 250;

	/**
	 * Most pages.
	 */
	public const MAX_PAGE = 10;

	private const GSC_DIMENSIONS        = array( 'query', 'page', 'country', 'device', 'date' );
	private const GSC_FILTER_DIMENSIONS = array( 'query', 'page', 'country', 'device' );
	private const GSC_OPERATORS         = array( 'equals', 'notEquals', 'contains', 'notContains' );
	private const GSC_DEVICES           = array( 'DESKTOP', 'MOBILE', 'TABLET' );
	private const GA4_DIMENSIONS        = array( 'date', 'pagePath', 'pageTitle', 'landingPage', 'country', 'deviceCategory', 'sessionDefaultChannelGroup' );
	private const GA4_METRICS           = array( 'sessions', 'activeUsers', 'screenPageViews', 'engagedSessions', 'newUsers', 'totalUsers', 'eventCount', 'keyEvents' );
	private const GA4_FILTER_DIMENSIONS = array( 'pagePath', 'landingPage', 'country', 'deviceCategory' );
	private const GA4_MATCHES           = array( 'EXACT', 'CONTAINS', 'BEGINS_WITH' );

	/**
	 * Creates the request; use of().
	 *
	 * @param string                     $provider   "gsc" or "ga4".
	 * @param string                     $start      The first day.
	 * @param string                     $end        The last day.
	 * @param array<int, string>         $dimensions What to group by.
	 * @param array<int, string>         $metrics    The metrics (empty for Search Console).
	 * @param array<string, string>|null $filter     The one filter, canonical.
	 * @param int                        $row_limit  Rows of a page.
	 * @param int                        $page       The page, from 1.
	 *
	 * @phpstan-param list<string> $dimensions
	 * @phpstan-param list<string> $metrics
	 */
	private function __construct(
		public readonly string $provider,
		public readonly string $start,
		public readonly string $end,
		public readonly array $dimensions,
		public readonly array $metrics,
		public readonly ?array $filter,
		public readonly int $row_limit,
		public readonly int $page,
	) {
	}

	/**
	 * Makes a request; null for anything the broker would refuse for its shape (an unknown provider, a day that is not a date, a range over 92 days or backwards, a dimension, a metric, a filter, a row limit
	 * or a page outside the allowlists and bounds). Nothing is repaired: the country and device of a Search Console filter are written in capitals by the caller, or by the caller's own rule, and are refused otherwise.
	 *
	 * @param string                     $provider   "gsc" or "ga4".
	 * @param string                     $start      The first day, "YYYY-MM-DD".
	 * @param string                     $end        The last day, "YYYY-MM-DD".
	 * @param array<int, string>         $dimensions What to group by (an empty list is a total).
	 * @param array<int, string>         $metrics    The metrics: 1 to 4 for Analytics, an empty list for Search Console.
	 * @param array<string, string>|null $filter     The one filter, with every member explicit: {dimension, operator, value} for Search Console, {dimension, match, value} for Analytics; null for none.
	 * @param int                        $row_limit  Rows of a page, 1 to 250.
	 * @param int                        $page       The page, 1 to 10.
	 *
	 * @phpstan-param list<string> $dimensions
	 * @phpstan-param list<string> $metrics
	 */
	public static function of( string $provider, string $start, string $end, array $dimensions, array $metrics, ?array $filter, int $row_limit, int $page ): ?self {
		$span = BrokerShape::span( $start, $end );

		if ( ! BrokerProvider::is_known( $provider ) || null === $span || $span > self::MAX_SPAN || $row_limit < 1 || $row_limit > self::MAX_ROWS || $page < 1 || $page > self::MAX_PAGE ) {
			return null;
		}

		$gsc = BrokerProvider::GSC === $provider;

		if ( ! self::choice( $dimensions, $gsc ? self::GSC_DIMENSIONS : self::GA4_DIMENSIONS, 0, self::MAX_DIMENSIONS ) || ! self::choice( $metrics, self::GA4_METRICS, $gsc ? 0 : 1, $gsc ? 0 : self::MAX_METRICS ) ) {
			return null;
		}

		$canonical = null === $filter ? null : ( $gsc ? self::gsc_filter( $filter ) : self::ga4_filter( $filter ) );

		if ( null !== $filter && null === $canonical ) {
			return null;
		}

		return new self( $provider, $start, $end, $dimensions, $metrics, $canonical, $row_limit, $page );
	}

	/**
	 * The operation (route) of the request.
	 */
	public function operation(): string {
		return (string) BrokerRoute::for_report( $this->provider );
	}

	/**
	 * The offset of the first row of the page.
	 */
	public function offset(): int {
		return ( $this->page - 1 ) * $this->row_limit;
	}

	/**
	 * The exact body bytes: a JSON object with start_date, end_date, dimensions, metrics (Analytics only), filter (only when there is one), row_limit and page. Null when it cannot be encoded.
	 */
	public function body(): ?string {
		$body = array(
			'start_date' => $this->start,
			'end_date'   => $this->end,
			'dimensions' => $this->dimensions,
		);

		if ( BrokerProvider::GA4 === $this->provider ) {
			$body['metrics'] = $this->metrics;
		}

		if ( null !== $this->filter ) {
			$body['filter'] = $this->filter;
		}

		$body['row_limit'] = $this->row_limit;
		$body['page']      = $this->page;

		$text = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The canonical query the broker stores and must echo as "query" of its answer: provider, start_date, end_date, dimensions, metrics (an empty list for Search Console), filter (null for none), row_limit and
	 * page. An answer whose query is anything else is not the answer to this request.
	 *
	 * @return array{provider: string, start_date: string, end_date: string, dimensions: list<string>, metrics: list<string>, filter: array<string, string>|null, row_limit: int, page: int}
	 */
	public function expected(): array {
		return array(
			'provider'   => $this->provider,
			'start_date' => $this->start,
			'end_date'   => $this->end,
			'dimensions' => $this->dimensions,
			'metrics'    => $this->metrics,
			'filter'     => $this->filter,
			'row_limit'  => $this->row_limit,
			'page'       => $this->page,
		);
	}

	/**
	 * Whether a value is a list of distinct texts, all of the allowlist, within the bounds of its length.
	 *
	 * @param mixed              $values  The value.
	 * @param array<int, string> $allowed The allowlist.
	 * @param int                $least   The fewest entries.
	 * @param int                $most    The most entries.
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private static function choice( mixed $values, array $allowed, int $least, int $most ): bool {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || count( $values ) < $least || count( $values ) > $most ) {
			return false;
		}

		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
				return false;
			}
		}

		return count( $values ) === count( array_unique( $values ) );
	}

	/**
	 * A Search Console filter in its canonical form; null when it is not one the broker accepts.
	 *
	 * @param array<array-key, mixed> $filter The filter.
	 * @return array{dimension: string, operator: string, value: string}|null
	 */
	private static function gsc_filter( array $filter ): ?array {
		if ( ! BrokerShape::has_exactly( $filter, array( 'dimension', 'operator', 'value' ) ) ) {
			return null;
		}

		$dimension = $filter['dimension'];
		$operator  = $filter['operator'];
		$value     = BrokerShape::filter_value( $filter['value'] );

		if ( ! is_string( $dimension ) || ! in_array( $dimension, self::GSC_FILTER_DIMENSIONS, true ) || ! is_string( $operator ) || ! in_array( $operator, self::GSC_OPERATORS, true ) || null === $value ) {
			return null;
		}

		$fixed = in_array( $dimension, array( 'country', 'device' ), true );

		if ( ( $fixed && ! in_array( $operator, array( 'equals', 'notEquals' ), true ) )
			|| ( 'country' === $dimension && 1 !== preg_match( '/^[A-Z]{3}$/D', $value ) )
			|| ( 'device' === $dimension && ! in_array( $value, self::GSC_DEVICES, true ) ) ) {
			return null;
		}

		return array(
			'dimension' => $dimension,
			'operator'  => $operator,
			'value'     => $value,
		);
	}

	/**
	 * An Analytics filter in its canonical form; null when it is not one the broker accepts.
	 *
	 * @param array<array-key, mixed> $filter The filter.
	 * @return array{dimension: string, match: string, value: string}|null
	 */
	private static function ga4_filter( array $filter ): ?array {
		if ( ! BrokerShape::has_exactly( $filter, array( 'dimension', 'match', 'value' ) ) ) {
			return null;
		}

		$dimension = $filter['dimension'];
		$match     = $filter['match'];
		$value     = BrokerShape::filter_value( $filter['value'] );

		if ( ! is_string( $dimension ) || ! in_array( $dimension, self::GA4_FILTER_DIMENSIONS, true ) || ! is_string( $match ) || ! in_array( $match, self::GA4_MATCHES, true ) || null === $value ) {
			return null;
		}

		return array(
			'dimension' => $dimension,
			'match'     => $match,
			'value'     => $value,
		);
	}
}
