<?php
/**
 * The site frame and the configured identity a composed service is built under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Connections\Scope;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use Throwable;

/**
 * What a full factory (Connections, GoogleTools, AI, IndexNow, Notifications) collects before it builds any store: the site frame its owned rows belong to and the scope of the installation that
 * frame is configured with (the blog ID of the entered frame and the "home" setting, canonicalized by the same Scope::of() that KeySource::scope() uses, which this class does not call so that the
 * home is read exactly once and never cast). The two are captured together so that an owned row can never belong to another site than the one whose identity produced the vault scope.
 *
 * capture() works on a clone of the frame it is given and never changes that one. It enters the clone to prove a basis (a valid frame that is the bound one, for a pinned input), takes the blog ID
 * of that very frame (not a second, independent question to the context), reads the configured home once and only when no scope is supplied, and checks the frame again after the read. Anything that
 * cannot be proven closes the returned copy for good (OptionRowFrame::invalidate()): an initial frame that is not valid or not the pinned one, a home that is not text, a frame that moved during the home read, anything
 * that throws while the identity is collected. The result is then still an object, with the supplied scope or an empty placeholder and a frame that answers "cannot say" in every site, also after the
 * frame it knew is back; it is never a lazy frame that could bind another site later. A supplied scope skips the home read but never the frame checks, so an explicit scope (a test injection) does
 * not bypass the origin of the rows.
 *
 * Nothing else happens here: no key is derived, no owned row is read or written and nothing is sent. Each store that receives the frame keeps its own copy.
 */
final class CompositionScope {

	/**
	 * Creates the result of a capture; only capture() makes one.
	 *
	 * @param OptionRowFrame $frame The frame of the composition: pinned and valid, or closed.
	 * @param string         $scope The scope of the installation, the supplied one or empty when none could be proven.
	 */
	private function __construct(
		public readonly OptionRowFrame $frame,
		public readonly string $scope
	) {
	}

	/**
	 * Captures the frame and the scope of a composition.
	 *
	 * @param OptionRowFrame $frame The frame the composition began in (OptionRowFrame::pinned()); never changed, only cloned.
	 * @param string|null    $scope The scope of the installation when the caller already has one; derived from the home setting of the entered frame when null.
	 *
	 * @phpstan-impure
	 */
	public static function capture( OptionRowFrame $frame, ?string $scope = null ): self {
		$own = clone $frame;

		try {
			$basis = $own->enter();

			if ( null === $basis ) {
				return self::closed( $own, $scope );
			}

			$resolved = $scope;

			if ( null === $resolved ) {
				// One read of the configured home, taken as it is: a value that is not text closes the copy, nothing is cast, and KeySource is not asked a second time.
				$home = get_option( 'home', '' );

				if ( ! is_string( $home ) ) {
					return self::closed( $own, $scope );
				}

				$resolved = Scope::of( $basis['blog'], $home );
			}

			if ( ! $own->holds() ) {
				return self::closed( $own, $scope );
			}
		} catch ( Throwable ) {
			return self::closed( $own, $scope );
		}

		return new self( $own, $resolved );
	}

	/**
	 * The result of a capture that could not prove its frame: the copy is closed for good and the scope is the supplied one, else empty.
	 *
	 * @param OptionRowFrame $own   The copy of the frame.
	 * @param string|null    $scope The supplied scope, if any.
	 */
	private static function closed( OptionRowFrame $own, ?string $scope ): self {
		$own->invalidate();

		return new self( $own, $scope ?? '' );
	}
}
