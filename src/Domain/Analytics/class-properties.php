<?php
/**
 * The properties an authorized Google account lists.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

/**
 * Reads the property listings of the two services: the Search Console sites the person may read (an unverified site is left out) and the Analytics
 * 4 properties of the account summaries. Only the id and a display label are taken, and only from the fixed fields of the answer; the ids are
 * judged again by the connection (Config::candidates()) before they are kept, so nothing the other server writes beyond those two fields is stored.
 */
final class Properties {

	/**
	 * The Search Console permission levels that may read a report.
	 */
	private const SEARCH_LEVELS = array( 'siteOwner', 'siteFullUser', 'siteRestrictedUser' );

	/**
	 * Most entries read from one answer.
	 */
	private const MAX_ENTRIES = 500;

	/**
	 * The sites of a Search Console "sites.list" answer; null when the answer is not one.
	 *
	 * @param array<array-key, mixed> $body The decoded body.
	 * @return list<array{id: string, label: string}>|null
	 */
	public static function from_search_console( array $body ): ?array {
		$entries = $body['siteEntry'] ?? array();

		if ( ! is_array( $entries ) || count( $entries ) > self::MAX_ENTRIES ) {
			return null;
		}

		$list = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['siteUrl'] ?? null ) || ! is_string( $entry['permissionLevel'] ?? null ) ) {
				return null;
			}

			if ( in_array( $entry['permissionLevel'], self::SEARCH_LEVELS, true ) ) {
				$list[] = array(
					'id'    => $entry['siteUrl'],
					'label' => $entry['siteUrl'],
				);
			}
		}

		return $list;
	}

	/**
	 * The properties of one page of an Analytics Admin "accountSummaries.list" answer and the token of the next page; null when the answer is not one.
	 *
	 * @param array<array-key, mixed> $body The decoded body.
	 * @return array{properties: list<array{id: string, label: string}>, next: string|null}|null
	 */
	public static function from_ga4( array $body ): ?array {
		$accounts = $body['accountSummaries'] ?? array();
		$next     = $body['nextPageToken'] ?? null;

		if ( ! is_array( $accounts ) || count( $accounts ) > self::MAX_ENTRIES || ( null !== $next && ( ! is_string( $next ) || ( '' !== $next && 1 !== preg_match( '/^[A-Za-z0-9._~=+\/-]{1,1000}$/D', $next ) ) ) ) ) {
			return null;
		}

		$list = array();

		foreach ( $accounts as $account ) {
			if ( ! is_array( $account ) ) {
				return null;
			}

			$summaries = $account['propertySummaries'] ?? array();

			if ( ! is_array( $summaries ) || count( $summaries ) > self::MAX_ENTRIES ) {
				return null;
			}

			foreach ( $summaries as $summary ) {
				if ( ! is_array( $summary ) || ! is_string( $summary['property'] ?? null ) ) {
					return null;
				}

				$name   = is_string( $summary['displayName'] ?? null ) ? $summary['displayName'] : '';
				$parent = is_string( $account['displayName'] ?? null ) ? $account['displayName'] : '';
				$list[] = array(
					'id'    => $summary['property'],
					'label' => '' === $parent ? $name : $name . ' (' . $parent . ')',
				);
			}
		}

		return array(
			'properties' => $list,
			'next'       => '' === $next ? null : $next,
		);
	}
}
