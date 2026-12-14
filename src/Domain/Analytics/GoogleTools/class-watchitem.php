<?php
/**
 * One keyword of the watchlist with the exact scope it is read under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * A watched keyword is not "a keyword" alone: it is a keyword with a scope, and two items that differ in any part of the scope are two different items (they are never merged and
 * never compared with each other). The scope is the normalized query text (lower case, white space made one space: Search Console reports queries lower case), an optional page address
 * (the exact address, judged by UrlPolicy), an optional device, an optional country (ISO 3166-1 alpha-3, upper case), the search type (web, image, video or news; Discover and Google News
 * have no query data) and the number of days of the window (7, 14, 28 or 90). The scope has a digest, so a duplicate is found by the digest and a snapshot can say which scope it
 * belongs to. What the item reads is "the average position of this query under this scope in a selected report", not a universal live rank; the property and the connection are not
 * part of the item (they are part of every snapshot: see History).
 */
final class WatchItem {

	/**
	 * The search types a watchlist reads (the ones that have query data).
	 */
	public const TYPES = array( 'web', 'image', 'video', 'news' );

	/**
	 * The devices of the filter.
	 */
	public const DEVICES = array( 'DESKTOP', 'MOBILE', 'TABLET' );

	/**
	 * The days of a window when none is chosen.
	 */
	public const DEFAULT_DAYS = 28;

	/**
	 * Creates the item; use from_input() or from_array().
	 *
	 * @param int         $id         The id of the item (grows, never reused).
	 * @param string      $query      The normalized query.
	 * @param string|null $page       The normalized page address, null for none.
	 * @param string|null $device     The device, null for all.
	 * @param string|null $country    The country (alpha-3), null for all.
	 * @param string      $type       One of TYPES.
	 * @param int         $days       One of Limits::WATCH_DAYS.
	 * @param bool        $enabled    Whether a refresh reads it.
	 * @param string      $label      A short label of the person, empty for none.
	 * @param int         $created_by The person who added it.
	 * @param int         $created_at The time it was added.
	 * @param string      $scope      The digest of the scope.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $query,
		public readonly ?string $page,
		public readonly ?string $device,
		public readonly ?string $country,
		public readonly string $type,
		public readonly int $days,
		public readonly bool $enabled,
		public readonly string $label,
		public readonly int $created_by,
		public readonly int $created_at,
		public readonly string $scope,
	) {
	}

	/**
	 * Makes an item from the fields of a form or a tool.
	 *
	 * @param array<array-key, mixed> $input The fields: query, page, device, country, search_type, days, label.
	 * @param int                     $id    The id of the new item.
	 * @param int                     $by    The person who adds it.
	 * @param int                     $now   The time.
	 * @return array{item: self|null, issues: list<string>} The item, or null with the names of the fields that were refused.
	 */
	public static function from_input( array $input, int $id, int $by, int $now ): array {
		$issues = array();
		$query  = self::query_of( $input['query'] ?? null );
		$page   = self::page_of( $input['page'] ?? null );
		$device = self::device_of( $input['device'] ?? null );
		$region = self::country_of( $input['country'] ?? null );
		$type   = $input['search_type'] ?? 'web';
		$days   = $input['days'] ?? self::DEFAULT_DAYS;
		$label  = Shape::clean( $input['label'] ?? '', Limits::LABEL_LENGTH );

		if ( is_string( $days ) && 1 === preg_match( '/^[0-9]{1,3}$/D', $days ) ) {
			$days = (int) $days;
		}

		foreach ( array(
			'query'       => null === $query,
			'page'        => false === $page,
			'device'      => false === $device,
			'country'     => false === $region,
			'search_type' => ! is_string( $type ) || ! in_array( $type, self::TYPES, true ),
			'days'        => ! is_int( $days ) || ! in_array( $days, Limits::WATCH_DAYS, true ),
		) as $field => $refused ) {
			if ( $refused ) {
				$issues[] = $field;
			}
		}

		if ( array() !== $issues || null === $query || false === $page || false === $device || false === $region || ! is_string( $type ) || ! is_int( $days ) ) {
			return array(
				'item'   => null,
				'issues' => $issues,
			);
		}

		return array(
			'item'   => new self( $id, $query, $page, $device, $region, $type, $days, true, $label, max( 0, $by ), max( 0, $now ), self::scope_of( $query, $page, $device, $region, $type, $days ) ),
			'issues' => array(),
		);
	}

	/**
	 * Reads a stored item; null when it is not exactly what to_array() writes (the digest has to be the digest of the stored scope).
	 *
	 * @param array<array-key, mixed> $stored The decoded item.
	 */
	public static function from_array( array $stored ): ?self {
		$keys = array( 'id', 'query', 'page', 'device', 'country', 'type', 'days', 'enabled', 'label', 'scope', 'by', 'at' );

		if ( ! Shape::exact( $stored, $keys ) ) {
			return null;
		}

		$query   = self::query_of( $stored['query'] );
		$page    = null === $stored['page'] ? null : self::page_of( $stored['page'] );
		$device  = null === $stored['device'] ? null : self::device_of( $stored['device'] );
		$country = null === $stored['country'] ? null : self::country_of( $stored['country'] );

		$valid = Shape::whole( $stored['id'], 1, 2147483647 ) && null !== $query && $query === $stored['query']
			&& false !== $page && $page === $stored['page'] && false !== $device && $device === $stored['device'] && false !== $country && $country === $stored['country']
			&& Shape::word( $stored['type'], self::TYPES )
			&& is_int( $stored['days'] ) && in_array( $stored['days'], Limits::WATCH_DAYS, true )
			&& is_bool( $stored['enabled'] ) && Shape::text( $stored['label'], Limits::LABEL_LENGTH )
			&& Shape::hex( $stored['scope'], 16 ) && Shape::whole( $stored['by'], 0, 2147483647 ) && Shape::whole( $stored['at'], 0, 4102444800 );

		if ( ! $valid || null === $query || false === $page || false === $device || false === $country ) {
			return null;
		}

		$scope = self::scope_of( $query, $page, $device, $country, (string) $stored['type'], (int) $stored['days'] );

		if ( $scope !== $stored['scope'] ) {
			return null;
		}

		return new self( (int) $stored['id'], $query, $page, $device, $country, (string) $stored['type'], (int) $stored['days'], (bool) $stored['enabled'], (string) $stored['label'], (int) $stored['by'], (int) $stored['at'], $scope );
	}

	/**
	 * The digest of a scope: the same scope always gives the same digest, and any difference in any part gives another.
	 *
	 * @param string      $query   The normalized query.
	 * @param string|null $page    The normalized page address.
	 * @param string|null $device  The device.
	 * @param string|null $country The country.
	 * @param string      $type    The search type.
	 * @param int         $days    The days of the window.
	 * @return string Sixteen hexadecimal characters.
	 */
	public static function scope_of( string $query, ?string $page, ?string $device, ?string $country, string $type, int $days ): string {
		return substr( hash( 'sha256', "magneroseo-gtools-scope\n" . implode( "\n", array( $query, $page ?? '', $device ?? '', $country ?? '', $type, (string) $days ) ) ), 0, 16 );
	}

	/**
	 * The item as it is stored.
	 *
	 * @return array{id: int, query: string, page: string|null, device: string|null, country: string|null, type: string, days: int, enabled: bool, label: string, scope: string, by: int, at: int}
	 */
	public function to_array(): array {
		return array(
			'id'      => $this->id,
			'query'   => $this->query,
			'page'    => $this->page,
			'device'  => $this->device,
			'country' => $this->country,
			'type'    => $this->type,
			'days'    => $this->days,
			'enabled' => $this->enabled,
			'label'   => $this->label,
			'scope'   => $this->scope,
			'by'      => $this->created_by,
			'at'      => $this->created_at,
		);
	}

	/**
	 * A copy with another switch and label.
	 *
	 * @param bool|null   $enabled The switch, null keeps it.
	 * @param string|null $label   The label (cleaned here), null keeps it.
	 */
	public function with( ?bool $enabled, ?string $label ): self {
		return new self(
			$this->id,
			$this->query,
			$this->page,
			$this->device,
			$this->country,
			$this->type,
			$this->days,
			$enabled ?? $this->enabled,
			null === $label ? $this->label : Shape::clean( $label, Limits::LABEL_LENGTH ),
			$this->created_by,
			$this->created_at,
			$this->scope
		);
	}

	/**
	 * The normalized query; null when it is not a valid one.
	 *
	 * @param mixed $value The query as written.
	 */
	private static function query_of( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );

		if ( '' === $text || 1 === preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>]/u', $text ) ) {
			return null;
		}

		$text   = mb_strtolower( $text, 'UTF-8' );
		$length = mb_strlen( $text, 'UTF-8' );

		return $length <= Limits::WATCH_QUERY_LENGTH ? $text : null;
	}

	/**
	 * The normalized page address: null for none, false when it is not an address this family accepts.
	 *
	 * @param mixed $value The address as written.
	 */
	private static function page_of( mixed $value ): string|null|false {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) || strlen( $value ) > Limits::WATCH_PAGE_LENGTH ) {
			return false;
		}

		$judged = UrlPolicy::inspect( $value );

		return $judged['ok'] && strlen( $judged['url'] ) <= Limits::WATCH_PAGE_LENGTH ? $judged['url'] : false;
	}

	/**
	 * The device: null for none, false when it is not one of the fixed words.
	 *
	 * @param mixed $value The device as written.
	 */
	private static function device_of( mixed $value ): string|null|false {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return is_string( $value ) && in_array( strtoupper( $value ), self::DEVICES, true ) ? strtoupper( $value ) : false;
	}

	/**
	 * The country: null for none, false when it is not three letters.
	 *
	 * @param mixed $value The country as written.
	 */
	private static function country_of( mixed $value ): string|null|false {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z]{3}$/D', $value ) ? strtoupper( $value ) : false;
	}
}
