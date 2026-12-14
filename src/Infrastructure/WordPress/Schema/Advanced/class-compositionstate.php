<?php
/**
 * Which contributors already printed their nodes in the graph of a page, owned by one graph of one site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use Throwable;

/**
 * The state of the composition of the page graph that one graph owns (the counterpart of the static Composition, which stays for standalone callers): after the schema head output has really printed a
 * graph that holds the nodes of a contributor (NodeContributor), it takes that contributor here, and the contributor's own script, which runs later in wp_head, then prints nothing for this page. Every
 * graph creates one instance and hands it to everything of that graph; another graph owns another instance, also on the same site, so the consumption of one can never silence the output of the other.
 *
 * The constructor stores a clone of the origin (the captured site, an AuthorityContext) and reads no environment. Every operation answers only while that complete origin holds (the same database object,
 * blog, table names and prefix, see AuthorityContext::enter()); the origin is observed again around the read of the queried object ID and before a result is published or the state is changed. A retained
 * instance answers again only when its own captured site is back. Anything that is not exactly valid, foreign, malformed, that throws or that re-enters this instance while it is observing is a neutral answer
 * (false, an empty scope): nothing is repaired, rebound or consumed. No query, option, user or capability is read here, and the object is never stored.
 *
 * scope() is the only way to get a scope: it observes the queried object ID inside the origin and issues a token for the page (the ID and the address of the page) that only this instance knows. take() and
 * taken() accept only a scope that this instance issued, whose queried object ID is still the current one and whose origin still holds, so a scope that another instance (or a forged text) made consumes and
 * reads nothing. At most eight scopes are kept (the oldest is dropped first, with what it had taken) and at most 64 contributor keys per scope, each of 1 to 64 ASCII letters, digits, underscores or hyphens.
 *
 * Known limits, stated and not hidden: the getters of the environment are code that can do anything and nothing here is atomic; a switch away and back that happens invisibly inside one call, a database
 * object that routes two sites under the same blog ID and table names, the physical database behind an unchanged object, a changed address that the caller did not ask about, and the queried object behind an
 * unchanged ID are not seen.
 */
final class CompositionState {

	/**
	 * Most scopes kept by one instance.
	 */
	private const MAX_SCOPES = 8;

	/**
	 * Most contributor keys kept in one scope.
	 */
	private const MAX_KEYS = 64;

	/**
	 * The pattern of a contributor key: 1 to 64 ASCII letters, digits, underscores and hyphens.
	 */
	private const KEY = '/\A[A-Za-z0-9_-]{1,64}\z/D';

	/**
	 * How many instances were made in this process: only the source of the number that tells the scopes of two instances apart.
	 *
	 * @var int
	 */
	private static int $made = 0;

	/**
	 * The number of this instance, part of every scope it issues.
	 *
	 * @var int
	 */
	private readonly int $serial;

	/**
	 * The captured site this state belongs to: a clone, so that nobody else holds this instance.
	 *
	 * @var AuthorityContext
	 */
	private readonly AuthorityContext $origin;

	/**
	 * Whether an operation of this instance is running: a re-entering call answers neutrally and does not touch the state.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * The scopes that were issued, in the order they were issued: the queried object ID of each and the contributor keys taken in it.
	 *
	 * @var array<string, array{object: int, keys: array<string, true>}>
	 */
	private array $scopes = array();

	/**
	 * Creates the state of one graph. Reads no environment.
	 *
	 * @param AuthorityContext $origin The site that the graph was composed for.
	 */
	public function __construct( AuthorityContext $origin ) {
		$this->origin = clone $origin;
		$this->serial = ++self::$made;
	}

	/**
	 * A copy would carry the scopes and the consumption of this instance to a second owner: it is refused.
	 */
	private function __clone() {
	}

	/**
	 * Whether the captured site is the current one, exactly (AuthorityContext::holds()). False for anything else, for anything that throws and while another operation of this instance runs.
	 *
	 * @phpstan-impure
	 */
	public function in_current_site(): bool {
		if ( $this->busy ) {
			return false;
		}

		$this->busy = true;

		try {
			return $this->holds();
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The scope of a page: a token of this instance for the queried object and the address of the page, empty when the origin does not hold, when the queried object ID is not zero or a positive integer, when
	 * anything throws and while another operation of this instance runs. Asking again for the same page gives the same scope and keeps what was taken in it.
	 *
	 * @param string|null $url The address of the page, as the shared resolution gives it.
	 *
	 * @phpstan-impure
	 */
	public function scope( ?string $url ): string {
		if ( $this->busy ) {
			return '';
		}

		$this->busy = true;

		try {
			$object = $this->queried();

			if ( null === $object ) {
				return '';
			}

			$scope = $this->serial . '|' . $object . '|' . hash( 'sha256', $url ?? '' );

			if ( ! isset( $this->scopes[ $scope ] ) ) {
				if ( count( $this->scopes ) >= self::MAX_SCOPES ) {
					array_shift( $this->scopes );
				}

				$this->scopes[ $scope ] = array(
					'object' => $object,
					'keys'   => array(),
				);
			}

			return $scope;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Marks a contributor as printed in the graph of a page. True when the contributor is taken in that scope (also when it already was); false, with nothing changed, for a key that is not well formed, a scope
	 * this instance did not issue (or has dropped), a scope whose queried object is not the current one, a scope that already holds 64 other keys, an origin that does not hold, anything that throws and a
	 * re-entering call.
	 *
	 * @param string $key   The key of the contributor.
	 * @param string $scope The scope of the page (scope()).
	 *
	 * @phpstan-impure
	 */
	public function take( string $key, string $scope ): bool {
		if ( $this->busy ) {
			return false;
		}

		$this->busy = true;

		try {
			if ( 1 !== preg_match( self::KEY, $key ) || ! isset( $this->scopes[ $scope ] ) ) {
				return false;
			}

			$entry = $this->scopes[ $scope ];

			if ( ! isset( $entry['keys'][ $key ] ) && count( $entry['keys'] ) >= self::MAX_KEYS ) {
				return false;
			}

			if ( $this->queried() !== $entry['object'] ) {
				return false;
			}

			$this->scopes[ $scope ]['keys'][ $key ] = true;

			return true;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Whether a contributor was taken in the graph of a page. False for everything that take() refuses, and for a contributor that was not taken.
	 *
	 * @param string $key   The key of the contributor.
	 * @param string $scope The scope of the page (scope()).
	 *
	 * @phpstan-impure
	 */
	public function taken( string $key, string $scope ): bool {
		if ( $this->busy ) {
			return false;
		}

		$this->busy = true;

		try {
			if ( 1 !== preg_match( self::KEY, $key ) || ! isset( $this->scopes[ $scope ] ) ) {
				return false;
			}

			$entry = $this->scopes[ $scope ];

			if ( $this->queried() !== $entry['object'] ) {
				return false;
			}

			return isset( $entry['keys'][ $key ] );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Whether the captured site is the current one: the complete origin is observed.
	 *
	 * @phpstan-impure
	 */
	private function holds(): bool {
		try {
			return null !== $this->origin->enter();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The queried object ID, read inside the origin: the origin is proven before and after the read, and the ID must be zero or a positive integer. Null for everything else and for anything that throws.
	 *
	 * @phpstan-impure
	 */
	private function queried(): ?int {
		try {
			if ( null === $this->origin->enter() ) {
				return null;
			}

			$object = get_queried_object_id();

			if ( ! is_int( $object ) || $object < 0 ) {
				return null;
			}

			return null === $this->origin->enter() ? null : $object;
		} catch ( Throwable ) {
			return null;
		}
	}
}
