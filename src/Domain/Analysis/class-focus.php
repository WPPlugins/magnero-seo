<?php
/**
 * The focus keyphrases and the cornerstone mark of one object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * What an editor tells the analysis about an object: a focus keyphrase, up to four additional ones, and a cornerstone mark.
 * Stored as {"v":1,"p":"Isparta Gülü","x":["gül yağı"],"c":true,"k":"tr:ısparta gülü"}. "k" is the exact key of the focus
 * keyphrase, prefixed with the rule that made it (tr: or std:); it only serves to find objects that share a keyphrase and
 * is never trusted when reading. Input is validated strictly; every refusal has a code.
 */
final class Focus {

	public const VERSION = 1;

	/**
	 * Most additional keyphrases.
	 */
	public const MAX_EXTRA = 4;

	public const ERROR_EXTRA_COUNT = 'too_many_phrases';
	public const ERROR_DUPLICATE   = 'duplicate_phrase';
	public const ERROR_FLAG        = 'invalid_flag';

	/**
	 * Creates the value; from_input() and from_document() are the way in.
	 *
	 * @param Keyphrase|null        $primary     The focus keyphrase, null when there is none.
	 * @param array<int, Keyphrase> $extra       The additional keyphrases.
	 * @param bool                  $cornerstone Whether the object is marked as a cornerstone.
	 */
	private function __construct(
		public readonly ?Keyphrase $primary,
		public readonly array $extra,
		public readonly bool $cornerstone,
	) {
	}

	/**
	 * Validates what an editor sent.
	 *
	 * @param mixed $primary     The focus keyphrase: a text, or null/'' for none.
	 * @param mixed $extra       Additional keyphrases: a list of texts, or one text with phrases separated by line breaks, commas or semicolons; null/'' for none.
	 * @param mixed $cornerstone The cornerstone mark: a boolean.
	 * @param bool  $turkish     Whether the Turkish rule for I applies (decides which phrases are duplicates).
	 * @return array{focus: self|null, errors: array<string, string>} The value (null when anything was refused) and the refusals keyed by field.
	 */
	public static function from_input( mixed $primary, mixed $extra, mixed $cornerstone, bool $turkish = false ): array {
		$errors = array();

		$first = null;

		if ( null !== $primary && '' !== $primary ) {
			$first = Keyphrase::parse( $primary );

			if ( null === $first ) {
				$errors['primary'] = (string) Keyphrase::error( $primary );
			}
		}

		$others = array();
		$texts  = self::split( $extra );

		if ( null === $texts ) {
			$errors['extra'] = Keyphrase::ERROR_TYPE;
		} elseif ( count( $texts ) > self::MAX_EXTRA ) {
			$errors['extra'] = self::ERROR_EXTRA_COUNT;
		} else {
			foreach ( $texts as $text ) {
				$phrase = Keyphrase::parse( $text );

				if ( null === $phrase ) {
					$errors['extra'] = (string) Keyphrase::error( $text );

					break;
				}

				$others[] = $phrase;
			}
		}

		if ( ! is_bool( $cornerstone ) ) {
			$errors['cornerstone'] = self::ERROR_FLAG;
		}

		if ( ! isset( $errors['extra'] ) && self::has_duplicate( $first, $others, $turkish ) ) {
			$errors['extra'] = self::ERROR_DUPLICATE;
		}

		if ( array() !== $errors ) {
			return array(
				'focus'  => null,
				'errors' => $errors,
			);
		}

		return array(
			'focus'  => new self( $first, $others, true === $cornerstone ),
			'errors' => array(),
		);
	}

	/**
	 * The value of a stored document: one of the documents this class wrote, or null for anything else.
	 *
	 * @param mixed $raw     Stored value, null when absent.
	 * @param bool  $turkish Whether the Turkish rule for I applies.
	 */
	public static function from_document( mixed $raw, bool $turkish = false ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$data = $document['data'];

		$primary = $data['p'] ?? null;
		$extra   = $data['x'] ?? array();
		$flag    = $data['c'] ?? false;

		if ( ! is_array( $extra ) || ! array_is_list( $extra ) || ! is_bool( $flag ) ) {
			return null;
		}

		$result = self::from_input( $primary, $extra, $flag, $turkish );

		return $result['focus'];
	}

	/**
	 * The stored document, or null when there is nothing to store (no phrase, no cornerstone mark) or it cannot be encoded.
	 *
	 * @param bool $turkish Whether the Turkish rule for I made the key.
	 */
	public function to_document( bool $turkish = false ): ?string {
		if ( $this->is_empty() ) {
			return null;
		}

		$data = array( 'v' => self::VERSION );

		if ( null !== $this->primary ) {
			$data['p'] = $this->primary->text;
		}

		if ( array() !== $this->extra ) {
			$data['x'] = array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $this->extra );
		}

		if ( $this->cornerstone ) {
			$data['c'] = true;
		}

		if ( null !== $this->primary ) {
			$data['k'] = self::key_of( $this->primary, $turkish );
		}

		return Document::encode( $data );
	}

	/**
	 * Whether there is nothing to store: no focus keyphrase, no additional one and no cornerstone mark.
	 */
	public function is_empty(): bool {
		return null === $this->primary && array() === $this->extra && ! $this->cornerstone;
	}

	/**
	 * The three fields as plain values: the focus keyphrase (null for none), the additional keyphrases and the cornerstone mark.
	 *
	 * @return array{primary: string|null, extra: list<string>, cornerstone: bool}
	 */
	public function to_values(): array {
		return array(
			'primary'     => null === $this->primary ? null : $this->primary->text,
			'extra'       => array_values( array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $this->extra ) ),
			'cornerstone' => $this->cornerstone,
		);
	}

	/**
	 * The values of the empty focus (what an object without a stored document holds).
	 *
	 * @return array{primary: string|null, extra: list<string>, cornerstone: bool}
	 */
	public static function none(): array {
		return array(
			'primary'     => null,
			'extra'       => array(),
			'cornerstone' => false,
		);
	}

	/**
	 * The stored key of a phrase: the rule prefix and the exact key.
	 *
	 * @param Keyphrase $phrase  The phrase.
	 * @param bool      $turkish Whether the Turkish rule for I applies.
	 */
	public static function key_of( Keyphrase $phrase, bool $turkish ): string {
		return ( $turkish ? 'tr:' : 'std:' ) . $phrase->key( $turkish );
	}

	/**
	 * The LIKE fragment that finds stored documents with this focus keyphrase under the same rule, null when there is none.
	 * The key holds only letters, digits, apostrophes, hyphens and spaces, so it needs no JSON escaping.
	 *
	 * @param bool $turkish Whether the Turkish rule for I applies.
	 */
	public function search_fragment( bool $turkish = false ): ?string {
		return null === $this->primary ? null : '"k":"' . self::key_of( $this->primary, $turkish ) . '"';
	}

	/**
	 * Splits the additional keyphrases of an input into texts; null when the input is not a text, a list or empty.
	 *
	 * @param mixed $extra A list of texts, a text, or null.
	 * @return list<string>|null
	 */
	private static function split( mixed $extra ): ?array {
		if ( null === $extra || '' === $extra ) {
			return array();
		}

		if ( is_string( $extra ) ) {
			$extra = preg_split( '/[\r\n,;]+/', $extra, -1, PREG_SPLIT_NO_EMPTY );
			$extra = false === $extra ? array() : $extra;
		}

		if ( ! is_array( $extra ) || ! array_is_list( $extra ) ) {
			return null;
		}

		$texts = array();

		foreach ( $extra as $text ) {
			if ( ! is_string( $text ) ) {
				return null;
			}

			// An empty entry (a blank line) is nothing, not a refusal.
			if ( '' !== trim( $text ) ) {
				$texts[] = $text;
			}
		}

		return $texts;
	}

	/**
	 * Whether two of the phrases share a key.
	 *
	 * @param Keyphrase|null        $primary The focus keyphrase.
	 * @param array<int, Keyphrase> $extra   The additional keyphrases.
	 * @param bool                  $turkish Whether the Turkish rule for I applies.
	 */
	private static function has_duplicate( ?Keyphrase $primary, array $extra, bool $turkish ): bool {
		$keys = null === $primary ? array() : array( $primary->key( $turkish ) );

		foreach ( $extra as $phrase ) {
			$keys[] = $phrase->key( $turkish );
		}

		return count( $keys ) !== count( array_unique( $keys ) );
	}
}
