<?php
/**
 * The bounded list of the locations of a business, with their IDs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Issue;

/**
 * An immutable list of at most 50 locations with IDs the list gives (from 1, never reused: next_id is remembered) and one primary
 * choice. Add, replace, remove and set-primary return a new list or the refusing issues. The same place (name and address) cannot be
 * listed twice. Stored as {"version", "next_id", "primary_id", "locations"}; inspect() tells absent, current, newer or invalid, and
 * from_stored() accepts only a current document that reads back exactly. Pure and stateless.
 *
 * Versions. The document is written as VERSION (1) as long as no location holds an interval that closes after midnight, so a list that has none stays readable
 * by every build that came before overnight hours; a list that holds one is written as OVERNIGHT_VERSION (2), which such a build reports as NEWER and leaves
 * exactly as it is (never replaced, never read as damaged), the rollback that keeps the data. The version is a consequence of the content, never a choice:
 * from_stored() reads a document of either version only when writing it back gives the same document, so a version 1 document that holds an overnight
 * interval, or a version 2 document that holds none, is not read (INVALID). Reading never rewrites; a list is rewritten only by a change that somebody makes,
 * and a change that removes the last overnight interval writes version 1 again.
 */
final class LocationBook {

	/**
	 * The version of the stored document that holds no interval that closes after midnight: the first version, which every build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The version of the stored document that holds at least one interval that closes after midnight.
	 */
	public const OVERNIGHT_VERSION = 2;

	/**
	 * The newest version this build reads.
	 */
	public const MAX_VERSION = 2;

	/**
	 * Most locations in one list.
	 */
	public const MAX_LOCATIONS = 50;

	/**
	 * The stored value is absent.
	 */
	public const ABSENT = 'absent';

	/**
	 * The stored value is a document of this version that reads back exactly.
	 */
	public const CURRENT = 'current';

	/**
	 * The stored value carries a version newer than this build knows.
	 */
	public const NEWER = 'newer';

	/**
	 * The stored value is not a document this build can read.
	 */
	public const INVALID = 'invalid';

	/**
	 * The code of a place that is already in the list.
	 */
	public const DUPLICATE = 'duplicate';

	/**
	 * The code of an ID that names no location.
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * Creates the list from parts that were already checked.
	 *
	 * @param array<int, Location> $locations  The locations by ID, in ID order.
	 * @param int                  $next_id    The ID the next location gets, above every ID given so far.
	 * @param int                  $primary_id The ID of the primary location, 0 for none chosen (the first one then counts).
	 */
	private function __construct( private readonly array $locations, private readonly int $next_id, private readonly int $primary_id ) {
	}

	/**
	 * A list without locations.
	 */
	public static function empty(): self {
		return new self( array(), 1, 0 );
	}

	/**
	 * What a stored value is for this version of the product.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > self::MAX_VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version, or nothing when it is not exactly the canonical document of a valid list.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'next_id', 'primary_id', 'locations' ) !== array_keys( $stored ) ) {
			return null;
		}

		if ( ! in_array( $stored['version'], array( self::VERSION, self::OVERNIGHT_VERSION ), true ) || ! is_int( $stored['next_id'] ) || $stored['next_id'] < 1 || ! is_int( $stored['primary_id'] ) || $stored['primary_id'] < 0 ) {
			return null;
		}

		if ( ! is_array( $stored['locations'] ) || ! array_is_list( $stored['locations'] ) || count( $stored['locations'] ) > self::MAX_LOCATIONS ) {
			return null;
		}

		$locations  = array();
		$signatures = array();
		$last       = 0;

		foreach ( $stored['locations'] as $document ) {
			$location = Location::from_stored( $document );

			if ( null === $location || $location->id <= $last || $location->id >= $stored['next_id'] || isset( $signatures[ $location->signature() ] ) ) {
				return null;
			}

			$last                                 = $location->id;
			$locations[ $location->id ]           = $location;
			$signatures[ $location->signature() ] = true;
		}

		if ( 0 !== $stored['primary_id'] && ! isset( $locations[ $stored['primary_id'] ] ) ) {
			return null;
		}

		$book = new self( $locations, $stored['next_id'], $stored['primary_id'] );

		// The version is a consequence of the content: a document that does not read back exactly (a version that does not fit what the locations hold) is not read.
		return $book->to_array() === $stored ? $book : null;
	}

	/**
	 * The version this list is written as: OVERNIGHT_VERSION while any location holds an interval that closes after midnight, VERSION otherwise.
	 */
	public function version(): int {
		foreach ( $this->locations as $location ) {
			if ( $location->hours->has_overnight() ) {
				return self::OVERNIGHT_VERSION;
			}
		}

		return self::VERSION;
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, next_id: int, primary_id: int, locations: array<int, array<string, mixed>>}
	 */
	public function to_array(): array {
		return array(
			'version'    => $this->version(),
			'next_id'    => $this->next_id,
			'primary_id' => $this->primary_id,
			'locations'  => array_values( array_map( static fn ( Location $location ): array => $location->to_array(), $this->locations ) ),
		);
	}

	/**
	 * A short fingerprint of everything the list holds. A form carries the one it was made from, and a request that carries an
	 * older one is refused, so two people editing at the same time cannot silently overwrite each other.
	 */
	public function revision(): string {
		return substr( hash( 'sha256', self::flatten( $this->to_array() ) ), 0, 20 );
	}

	/**
	 * Every location, by ID, in ID order.
	 *
	 * @return array<int, Location>
	 */
	public function all(): array {
		return $this->locations;
	}

	/**
	 * How many locations there are.
	 */
	public function count(): int {
		return count( $this->locations );
	}

	/**
	 * One location.
	 *
	 * @param int $id The ID.
	 */
	public function get( int $id ): ?Location {
		return $this->locations[ $id ] ?? null;
	}

	/**
	 * The ID of the primary location: the chosen one, or else the first one, or 0 when there is none.
	 */
	public function primary_id(): int {
		if ( isset( $this->locations[ $this->primary_id ] ) ) {
			return $this->primary_id;
		}

		$first = array_key_first( $this->locations );

		return null === $first ? 0 : $first;
	}

	/**
	 * The primary location, or null when there is none.
	 */
	public function primary(): ?Location {
		return $this->get( $this->primary_id() );
	}

	/**
	 * The locations that name a page as theirs.
	 *
	 * @param int $page_id The page ID, at least 1.
	 * @return array<int, Location>
	 */
	public function for_page( int $page_id ): array {
		if ( $page_id < 1 ) {
			return array();
		}

		return array_filter( $this->locations, static fn ( Location $location ): bool => $location->page_id === $page_id );
	}

	/**
	 * Adds a location and gives it the next ID.
	 *
	 * @param Location $location The location; its own ID is ignored.
	 * @return array{book: LocationBook|null, id: int, issues: Issue[]} The new list and the ID, or no list and the issue.
	 */
	public function add( Location $location ): array {
		if ( count( $this->locations ) >= self::MAX_LOCATIONS ) {
			return self::refused( Fields::issue( '', Fields::TOO_MANY ) );
		}

		if ( $this->is_listed( $location, 0 ) ) {
			return self::refused( Fields::issue( 'name', self::DUPLICATE ) );
		}

		$id        = $this->next_id;
		$locations = $this->locations;

		$locations[ $id ] = $location->with_id( $id );

		return array(
			'book'   => new self( $locations, $id + 1, $this->primary_id ),
			'id'     => $id,
			'issues' => array(),
		);
	}

	/**
	 * Replaces the fields of a location and keeps its ID.
	 *
	 * @param int      $id       The ID of the location to change.
	 * @param Location $location The new fields; its own ID is ignored.
	 * @return array{book: LocationBook|null, id: int, issues: Issue[]} The new list and the ID, or no list and the issue.
	 */
	public function replace( int $id, Location $location ): array {
		if ( ! isset( $this->locations[ $id ] ) ) {
			return self::refused( Fields::issue( '', self::NOT_FOUND ) );
		}

		if ( $this->is_listed( $location, $id ) ) {
			return self::refused( Fields::issue( 'name', self::DUPLICATE ) );
		}

		$locations        = $this->locations;
		$locations[ $id ] = $location->with_id( $id );

		return array(
			'book'   => new self( $locations, $this->next_id, $this->primary_id ),
			'id'     => $id,
			'issues' => array(),
		);
	}

	/**
	 * Removes a location. A removed primary location leaves no choice, so the first one counts again.
	 *
	 * @param int $id The ID.
	 * @return LocationBook|null The new list, or null when no location has the ID.
	 */
	public function remove( int $id ): ?self {
		if ( ! isset( $this->locations[ $id ] ) ) {
			return null;
		}

		$locations = $this->locations;

		unset( $locations[ $id ] );

		return new self( $locations, $this->next_id, $this->primary_id === $id ? 0 : $this->primary_id );
	}

	/**
	 * Chooses the primary location.
	 *
	 * @param int $id The ID.
	 * @return LocationBook|null The new list, or null when no location has the ID.
	 */
	public function with_primary( int $id ): ?self {
		return isset( $this->locations[ $id ] ) ? new self( $this->locations, $this->next_id, $id ) : null;
	}

	/**
	 * Whether the same place is listed under another ID.
	 *
	 * @param Location $location The candidate.
	 * @param int      $except   An ID to leave out, 0 for none.
	 */
	private function is_listed( Location $location, int $except ): bool {
		foreach ( $this->locations as $id => $listed ) {
			if ( $id !== $except && $listed->signature() === $location->signature() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The result of a change that was refused.
	 *
	 * @param Issue $issue The reason.
	 * @return array{book: null, id: int, issues: Issue[]}
	 */
	private static function refused( Issue $issue ): array {
		return array(
			'book'   => null,
			'id'     => 0,
			'issues' => array( $issue ),
		);
	}

	/**
	 * A plain text that holds every key and value of a document, for the fingerprint.
	 *
	 * @param array<array-key, mixed> $value A document or a part of one.
	 */
	private static function flatten( array $value ): string {
		$text = '';

		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$text .= $key . '=[' . self::flatten( $item ) . '];';
			} elseif ( is_bool( $item ) ) {
				$text .= $key . '=' . ( $item ? 'true' : 'false' ) . ';';
			} elseif ( is_int( $item ) ) {
				$text .= $key . '=i' . $item . ';';
			} else {
				// A length first, so that no text can imitate the separators around it.
				$text .= $key . '=s' . strlen( (string) $item ) . ':' . ( is_string( $item ) ? $item : '' ) . ';';
			}
		}

		return $text;
	}
}
