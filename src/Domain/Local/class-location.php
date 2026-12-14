<?php
/**
 * One business location, validated.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Issue;

/**
 * One immutable, validated business location, created only by from_input() (a form, or a stored document in its canonical spelling).
 * Required: name (120 chars), street, locality, country (two letters, kept in capitals). Optional: type (BusinessTypes), url, phone,
 * region, postal code, latitude and longitude (together or not at all), logo_id, page_id, price range, currencies (ISO 4217 format),
 * payments, hours, and "output" (default true). Unknown keys are refused. All issues are collected before returning; any issue gives no
 * location. to_array() is the canonical spelling and reads back equal. Whether a media ID or page ID exists is for WordPress to say.
 */
final class Location {

	/**
	 * The code of a key that is not a field of a location.
	 */
	public const UNKNOWN_FIELD = 'unknown_field';

	/**
	 * Most currencies.
	 */
	public const MAX_CURRENCIES = 10;

	/**
	 * The keys of the form, in the order they are stored (without the ID, which belongs to the book of locations).
	 */
	public const INPUT_KEYS = array(
		'name',
		'type',
		'url',
		'phone',
		'street',
		'locality',
		'region',
		'postal_code',
		'country',
		'latitude',
		'longitude',
		'logo_id',
		'price_range',
		'currencies',
		'payments',
		'hours_monday',
		'hours_tuesday',
		'hours_wednesday',
		'hours_thursday',
		'hours_friday',
		'hours_saturday',
		'hours_sunday',
		'hours_exceptions',
		'page_id',
		'output',
	);

	/**
	 * Creates the value from parts the reader already accepted.
	 *
	 * @param int      $id          The ID the book gave it, 0 while it has none.
	 * @param string   $name        The name.
	 * @param string   $type        A type of BusinessTypes.
	 * @param string   $url         The address of the business, or an empty string.
	 * @param string   $phone       The telephone number, or an empty string.
	 * @param string   $street      The street address.
	 * @param string   $locality    The city or town.
	 * @param string   $region      The region, or an empty string.
	 * @param string   $postal_code The postal code, or an empty string.
	 * @param string   $country     The two capital letters of the country.
	 * @param string   $latitude    The latitude, or an empty string.
	 * @param string   $longitude   The longitude, or an empty string.
	 * @param int      $logo_id     The attachment ID of the logo, 0 for none.
	 * @param string   $price_range The price range text, or an empty string.
	 * @param string[] $currencies  The currency codes.
	 * @param string[] $payments    The payment method ids, in the order of Payments::ids().
	 * @param Hours    $hours       The opening hours.
	 * @param int      $page_id     The ID of the page of this location, 0 for none.
	 * @param bool     $output      Whether the location is written as structured data.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $type,
		public readonly string $url,
		public readonly string $phone,
		public readonly string $street,
		public readonly string $locality,
		public readonly string $region,
		public readonly string $postal_code,
		public readonly string $country,
		public readonly string $latitude,
		public readonly string $longitude,
		public readonly int $logo_id,
		public readonly string $price_range,
		public readonly array $currencies,
		public readonly array $payments,
		public readonly Hours $hours,
		public readonly int $page_id,
		public readonly bool $output,
	) {
	}

	/**
	 * Reads a form (or a stored document without its ID) into a location.
	 *
	 * @param array<array-key, mixed> $input The fields by key; see the class comment.
	 * @param int                     $id    The ID to give, 0 for none yet.
	 * @return array{location: Location|null, issues: Issue[]} The location and no issues, or no location and every issue found.
	 */
	public static function from_input( array $input, int $id = 0 ): array {
		$issues = array();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::INPUT_KEYS, true ) ) {
				$issues[] = Fields::issue( is_string( $key ) ? $key : '', self::UNKNOWN_FIELD );
			}
		}

		$name      = Fields::text( $input['name'] ?? null, 'name', 120, true, $issues );
		$type      = Fields::choice( $input['type'] ?? null, 'type', BusinessTypes::all(), BusinessTypes::DEFAULT, $issues );
		$url       = Fields::url( $input['url'] ?? null, 'url', $issues );
		$phone     = Phone::read( $input['phone'] ?? null, 'phone', $issues );
		$street    = Fields::text( $input['street'] ?? null, 'street', 200, true, $issues );
		$locality  = Fields::text( $input['locality'] ?? null, 'locality', 100, true, $issues );
		$region    = Fields::text( $input['region'] ?? null, 'region', 100, false, $issues );
		$postal    = self::postal_code( $input['postal_code'] ?? null, $issues );
		$country   = self::country( $input['country'] ?? null, $issues );
		$latitude  = Fields::coordinate( $input['latitude'] ?? null, 'latitude', 90, $issues );
		$longitude = Fields::coordinate( $input['longitude'] ?? null, 'longitude', 180, $issues );

		if ( ( '' === $latitude ) !== ( '' === $longitude ) && ! self::has_issue( $issues, array( 'latitude', 'longitude' ) ) ) {
			$issues[] = Fields::issue( '' === $latitude ? 'latitude' : 'longitude', Fields::INCOMPLETE );
		}

		$logo_id     = Fields::id( $input['logo_id'] ?? null, 'logo_id', $issues );
		$price_range = Fields::text( $input['price_range'] ?? null, 'price_range', 40, false, $issues );
		$currencies  = self::currencies( $input['currencies'] ?? null, $issues );
		$payments    = self::payments( $input['payments'] ?? null, $issues );
		$week        = array();

		foreach ( Hours::DAYS as $day ) {
			$week[ $day ] = $input[ 'hours_' . $day ] ?? null;
		}

		$hours   = Hours::from_texts( $week, $input['hours_exceptions'] ?? null, $issues );
		$page_id = Fields::id( $input['page_id'] ?? null, 'page_id', $issues );
		$output  = Fields::flag( $input['output'] ?? null, 'output', true, $issues );

		if ( array() !== $issues ) {
			return array(
				'location' => null,
				'issues'   => $issues,
			);
		}

		return array(
			'location' => new self( $id, $name, $type, $url, $phone, $street, $locality, $region, $postal, $country, $latitude, $longitude, $logo_id, $price_range, $currencies, $payments, $hours, $page_id, $output ),
			'issues'   => array(),
		);
	}

	/**
	 * Reads a stored document of one location, which must be exactly the canonical spelling of a valid location: its ID (a
	 * positive integer) and every field of INPUT_KEYS, in the canonical form to_array() writes. Anything else (a missing or
	 * extra key, a spelling that is not canonical, a value that would not be accepted today) is not a location of this version.
	 *
	 * @param mixed $stored The stored document, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || ! isset( $stored['id'] ) || ! is_int( $stored['id'] ) || $stored['id'] < 1 ) {
			return null;
		}

		$input = $stored;

		unset( $input['id'] );

		$read = self::from_input( $input, $stored['id'] );

		if ( null === $read['location'] || $read['location']->to_array() !== $stored ) {
			return null;
		}

		return $read['location'];
	}

	/**
	 * The same location with another ID.
	 *
	 * @param int $id The ID, at least 1.
	 */
	public function with_id( int $id ): self {
		return new self( $id, $this->name, $this->type, $this->url, $this->phone, $this->street, $this->locality, $this->region, $this->postal_code, $this->country, $this->latitude, $this->longitude, $this->logo_id, $this->price_range, $this->currencies, $this->payments, $this->hours, $this->page_id, $this->output );
	}

	/**
	 * The canonical spelling: the ID and every field, with the same keys and in the same order every time.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$document = array(
			'id'          => $this->id,
			'name'        => $this->name,
			'type'        => $this->type,
			'url'         => $this->url,
			'phone'       => $this->phone,
			'street'      => $this->street,
			'locality'    => $this->locality,
			'region'      => $this->region,
			'postal_code' => $this->postal_code,
			'country'     => $this->country,
			'latitude'    => $this->latitude,
			'longitude'   => $this->longitude,
			'logo_id'     => $this->logo_id,
			'price_range' => $this->price_range,
			'currencies'  => $this->currencies,
			'payments'    => $this->payments,
		);

		foreach ( Hours::DAYS as $day ) {
			$document[ 'hours_' . $day ] = $this->hours->week_text( $day );
		}

		$document['hours_exceptions'] = $this->hours->exceptions_text();
		$document['page_id']          = $this->page_id;
		$document['output']           = $this->output;

		return $document;
	}

	/**
	 * What makes two locations the same place: the lower-cased name and address, so that the same place is not stored twice.
	 */
	public function signature(): string {
		return mb_strtolower( implode( '|', array( $this->name, $this->street, $this->locality, $this->postal_code, $this->country ) ), 'UTF-8' );
	}

	/**
	 * The lines of the postal address as people write them: the street, the postal code with the locality, the region and the
	 * country code, without the empty ones.
	 *
	 * @return string[]
	 */
	public function address_lines(): array {
		$lines = array(
			$this->street,
			trim( $this->postal_code . ' ' . $this->locality ),
			$this->region,
			$this->country,
		);

		return array_values( array_filter( $lines, static fn ( string $line ): bool => '' !== $line ) );
	}

	/**
	 * Whether the location has coordinates.
	 */
	public function has_geo(): bool {
		return '' !== $this->latitude && '' !== $this->longitude;
	}

	/**
	 * The postal code: letters, digits, spaces and hyphens, at most 20 characters, empty for none.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	private static function postal_code( mixed $value, array &$issues ): string {
		$text = Fields::text( $value, 'postal_code', 20, false, $issues );

		if ( '' !== $text && preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 \-]*\z/', $text ) !== 1 ) {
			$issues[] = Fields::issue( 'postal_code', Fields::INVALID );

			return '';
		}

		return $text;
	}

	/**
	 * The country: two ASCII letters, kept in capitals.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	private static function country( mixed $value, array &$issues ): string {
		if ( null === $value || '' === $value ) {
			$issues[] = Fields::issue( 'country', Fields::REQUIRED );

			return '';
		}

		if ( ! is_string( $value ) || preg_match( '/\A[A-Za-z]{2}\z/', $value ) !== 1 ) {
			$issues[] = Fields::issue( 'country', Fields::INVALID );

			return '';
		}

		return strtoupper( $value );
	}

	/**
	 * The currencies: a list, or a text split at spaces, commas and semicolons, of three-letter codes, without repeats.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 * @return string[]
	 */
	private static function currencies( mixed $value, array &$issues ): array {
		if ( null === $value || '' === $value ) {
			return array();
		}

		if ( is_string( $value ) ) {
			if ( strlen( $value ) > 200 ) {
				$issues[] = Fields::issue( 'currencies', Fields::TOO_LONG );

				return array();
			}

			$value = preg_split( '/[\s,;]+/', trim( $value ), -1, PREG_SPLIT_NO_EMPTY );
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$issues[] = Fields::issue( 'currencies', Fields::INVALID );

			return array();
		}

		$codes = array();

		foreach ( $value as $code ) {
			if ( ! is_string( $code ) || preg_match( '/\A[A-Za-z]{3}\z/', $code ) !== 1 ) {
				$issues[] = Fields::issue( 'currencies', Fields::INVALID );

				return array();
			}

			$codes[ strtoupper( $code ) ] = true;
		}

		if ( count( $codes ) > self::MAX_CURRENCIES ) {
			$issues[] = Fields::issue( 'currencies', Fields::TOO_MANY );

			return array();
		}

		return array_map( 'strval', array_keys( $codes ) );
	}

	/**
	 * The payment methods: a list of ids, without repeats, in the order Payments offers them.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 * @return string[]
	 */
	private static function payments( mixed $value, array &$issues ): array {
		if ( null === $value || '' === $value || array() === $value ) {
			return array();
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$issues[] = Fields::issue( 'payments', Fields::INVALID );

			return array();
		}

		foreach ( $value as $id ) {
			if ( ! Payments::is_valid( $id ) ) {
				$issues[] = Fields::issue( 'payments', Fields::UNKNOWN_CHOICE );

				return array();
			}
		}

		return array_values( array_intersect( Payments::ids(), $value ) );
	}

	/**
	 * Whether any issue so far is for one of the paths.
	 *
	 * @param Issue[]  $issues The issues so far.
	 * @param string[] $paths  The paths.
	 */
	private static function has_issue( array $issues, array $paths ): bool {
		foreach ( $issues as $issue ) {
			if ( in_array( $issue->path, $paths, true ) ) {
				return true;
			}
		}

		return false;
	}
}
