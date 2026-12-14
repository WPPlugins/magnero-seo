<?php
/**
 * What one operation knows about the language of the object it describes and of the request it serves, read once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

use InvalidArgumentException;

/**
 * An immutable snapshot of one operation (one head resolution, one projection): the identity that settles the language of the OBJECT, the identity of the REQUEST when there is one, and from them
 * the locale of the content, the text that tells languages apart in a cache key and whether the result may be kept. Everything is derived from these values and nothing is asked again: asking for
 * the part, the locale or the cacheability any number of times calls no provider, and what a later operation reads never changes an earlier snapshot. A new operation makes a new snapshot.
 *
 * The object side is one of: an identity a provider gave (resolved, neutral or unresolved), the marker "none" (there is no object, or no language is asked for it) or the marker "restricted" (the
 * object did not pass the gates of visibility, so the provider was not asked and the request was not asked either). An inactive identity (no provider was asked at all) is not a state of a snapshot:
 * an operation in which the layer is not active has no snapshot (null), and this class refuses to make one from it.
 *
 *  - locale(): only the authoritative locale of a RESOLVED object identity; a neutral or unresolved answer, a marker and every request identity leave the site locale (the language of a request never
 *    stands for the language of the content, and a slug is never a locale);
 *  - part(): "o=" + the object token or marker + ";r=" + the request token or "none". The same locale under two slugs, an object identity in the place of a request identity, and the markers all
 *    give different texts; cacheable is false as soon as either identity is unresolved;
 *  - unlocalized(): no object language and no request: it asks, grants and changes nothing.
 *
 * Pure: it calls nothing and holds no permission.
 */
final class Snapshot {

	public const NOTE_NONE       = 'none';
	public const NOTE_RESTRICTED = 'restricted';

	/**
	 * Holds the checked parts.
	 *
	 * @param Identity|null $subject The identity that settles the language of the object, null when there is none to ask.
	 * @param string        $note    NOTE_NONE or NOTE_RESTRICTED when there is no object identity, empty otherwise.
	 * @param Identity|null $request The identity of the request, null when there is none.
	 */
	private function __construct( private readonly ?Identity $subject, private readonly string $note, private readonly ?Identity $request ) {
	}

	/**
	 * An object whose language a provider was asked for, with the request when it was asked too.
	 *
	 * @param Identity      $answer  What the provider answered for the object.
	 * @param Identity|null $request What the provider answered for the request, null when it was not asked.
	 *
	 * @throws InvalidArgumentException When an identity is the inactive one.
	 */
	public static function of_object( Identity $answer, ?Identity $request = null ): self {
		self::checked( $answer );

		if ( null !== $request ) {
			self::checked( $request );
		}

		return new self( $answer, '', $request );
	}

	/**
	 * No object (an archive, a home page) or no language asked for the object, with the request when it was asked.
	 *
	 * @param Identity|null $request What the provider answered for the request, null when it was not asked.
	 *
	 * @throws InvalidArgumentException When the identity is the inactive one.
	 */
	public static function none( ?Identity $request = null ): self {
		if ( null !== $request ) {
			self::checked( $request );
		}

		return new self( null, self::NOTE_NONE, $request );
	}

	/**
	 * An object that did not pass the gates of visibility: nothing was asked, not for the object and not for the request.
	 */
	public static function restricted(): self {
		return new self( null, self::NOTE_RESTRICTED, null );
	}

	/**
	 * No language at all: the site locale, no provider, nothing granted.
	 */
	public static function unlocalized(): self {
		return new self( null, self::NOTE_NONE, null );
	}

	/**
	 * The identity of the object, null when there is none.
	 */
	public function object_identity(): ?Identity {
		return $this->subject;
	}

	/**
	 * The identity of the request, null when it was not asked.
	 */
	public function request_identity(): ?Identity {
		return $this->request;
	}

	/**
	 * Whether the object was held back by the gates of visibility.
	 */
	public function is_restricted(): bool {
		return self::NOTE_RESTRICTED === $this->note;
	}

	/**
	 * The locale of the content: the authoritative locale a provider named for the object, else the given site locale.
	 *
	 * @param string $site_locale The locale of the site.
	 */
	public function locale( string $site_locale ): string {
		return null === $this->subject ? $site_locale : $this->subject->locale_or( $site_locale );
	}

	/**
	 * Whether a result made under this snapshot may be kept: false as soon as an identity is unresolved.
	 */
	public function cacheable(): bool {
		return ( null === $this->subject || $this->subject->cacheable() ) && ( null === $this->request || $this->request->cacheable() );
	}

	/**
	 * The part of a cache key and the flag, both from the values held here.
	 */
	public function part(): CachePart {
		return new CachePart(
			'o=' . ( null === $this->subject ? $this->note : $this->subject->token() ) . ';r=' . ( null === $this->request ? 'none' : $this->request->token() ),
			$this->cacheable()
		);
	}

	/**
	 * Refuses the inactive identity.
	 *
	 * @param Identity $identity The identity.
	 *
	 * @throws InvalidArgumentException When it is the inactive one.
	 */
	private static function checked( Identity $identity ): void {
		if ( Identity::INACTIVE === $identity->kind ) {
			throw new InvalidArgumentException( 'An inactive identity is not part of a snapshot: an operation without a provider has none.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message of a programming error, never printed as markup.
		}
	}
}
