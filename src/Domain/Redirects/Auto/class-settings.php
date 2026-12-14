<?php
/**
 * The opt-in document of the automatic redirects: a switch that is off, what it covers and the status it answers with.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects\Auto;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Redirects\Rule;

/**
 * The settings of the automatic redirects (a small versioned document in an option of their own, apart from the site settings and the 404 monitor).
 * A pure value: no WordPress call. The document is canonical JSON written by compare-and-swap (the adapter), so what is read here is already decoded.
 *
 * - Off by default: nothing is made, changed or removed by the plugin on its own unless the owner turned the switch on. A missing document is the
 *   defaults; a document of a newer version, or one that is not exactly what this version writes, is read as the defaults too (so the feature stays off)
 *   and a writer refuses to overwrite it (state()).
 * - Reader: strict. The document is current only when its version is exactly VERSION, it has exactly the keys of KEYS and every value is valid. A value
 *   that is not valid makes the whole document invalid, never a default of that value only: a switch that cannot be read exactly is off.
 * - Writer: parse() is strict. Unknown keys, wrong types and values that do not exist are issues, and with any issue the base is returned unchanged.
 * - Values: enabled (false), posts (true: public posts, pages and other public content types whose address changes), terms (true: public terms
 *   whose address changes, when both the old and the new address are known exactly) and status (301, 302, 307 or 308; 301 by default). The two coverage
 *   flags only matter while the switch is on.
 */
final class Settings {

	/**
	 * The format of the document.
	 */
	public const VERSION = 1;

	public const STATE_ABSENT  = 'absent';
	public const STATE_CURRENT = 'current';
	public const STATE_NEWER   = 'newer';
	public const STATE_INVALID = 'invalid';

	/**
	 * The keys of the document apart from the version, in the order they are written.
	 */
	public const KEYS = array( 'enabled', 'posts', 'terms', 'status' );

	/**
	 * The statuses an automatic redirect answers with: the redirects of Rule, not the 410.
	 */
	public const STATUSES = array( Rule::MOVED_PERMANENTLY, Rule::FOUND, Rule::TEMPORARY_REDIRECT, Rule::PERMANENT_REDIRECT );

	private const BOOL_KEYS = array( 'enabled', 'posts', 'terms' );

	/**
	 * Creates the settings from a complete document.
	 *
	 * @param array<string, mixed> $data A complete, valid document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The default document: everything the plugin could do on its own is off.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'version' => self::VERSION,
			'enabled' => false,
			'posts'   => true,
			'terms'   => true,
			'status'  => Rule::MOVED_PERMANENTLY,
		);
	}

	/**
	 * The settings every reader gets when nothing usable is stored.
	 */
	public static function default_settings(): self {
		return new self( self::defaults() );
	}

	/**
	 * What a decoded stored document is: nothing, a document this version reads exactly, one of a newer version or something that is not that.
	 *
	 * @param mixed $document The decoded document, null when nothing is stored.
	 */
	public static function state( mixed $document ): string {
		if ( null === $document ) {
			return self::STATE_ABSENT;
		}

		if ( ! is_array( $document ) || ! is_int( $document['version'] ?? null ) || $document['version'] < 1 ) {
			return self::STATE_INVALID;
		}

		if ( $document['version'] > self::VERSION ) {
			return self::STATE_NEWER;
		}

		$expected = array_merge( array( 'version' ), self::KEYS );

		if ( array_keys( $document ) !== $expected ) {
			return self::STATE_INVALID;
		}

		foreach ( self::KEYS as $key ) {
			$issues = array();
			$read   = self::value( $key, $document[ $key ], $issues );

			if ( array() !== $issues || ! $read[0] ) {
				return self::STATE_INVALID;
			}
		}

		return self::STATE_CURRENT;
	}

	/**
	 * Reads whatever is stored, never throwing: only a document that is current is read; anything else (absent, newer, invalid) gives the defaults,
	 * with the switch off.
	 *
	 * @param mixed $document The decoded document, null when nothing is stored.
	 */
	public static function from_stored( mixed $document ): self {
		if ( self::STATE_CURRENT !== self::state( $document ) || ! is_array( $document ) ) {
			return self::default_settings();
		}

		$data = self::defaults();

		foreach ( self::KEYS as $key ) {
			$data[ $key ] = $document[ $key ];
		}

		return new self( $data );
	}

	/**
	 * Applies an input to a base, strictly. With any issue the returned settings are the base, unchanged. A null value resets that key to its default.
	 * The version may only be given as the current one.
	 *
	 * @param array<array-key, mixed> $input The keys to change.
	 * @param self|null               $base  The settings the input is applied to; the defaults when null.
	 * @return array{settings: self, issues: list<Issue>}
	 */
	public static function parse( array $input, ?self $base = null ): array {
		$base   = $base ?? self::default_settings();
		$data   = $base->data;
		$issues = array();

		foreach ( $input as $key => $value ) {
			if ( 'version' === $key ) {
				if ( self::VERSION !== $value ) {
					$issues[] = new Issue( 'version', 'readonly', '"version" is read-only.' );
				}

				continue;
			}

			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', 'Unknown automatic redirect setting.' );
				continue;
			}

			if ( null === $value ) {
				$data[ $key ] = self::defaults()[ $key ];
				continue;
			}

			$read = self::value( $key, $value, $issues );

			if ( $read[0] ) {
				$data[ $key ] = $read[1];
			}
		}

		return array(
			'settings' => array() === $issues ? new self( $data ) : $base,
			'issues'   => $issues,
		);
	}

	/**
	 * Turns what a browser form posts into what parse() expects: a flag is true for "1", "true", "on" and "yes" and false for "0", "false", "off" and "no"
	 * (blank is null, the default), the status is a whole number when it is plain digits (blank is null). A checkbox that is not ticked posts nothing, so
	 * a flag that is missing from the form is false: pass only the keys the form has. Whatever cannot be read exactly is handed back as it was posted,
	 * so that parse() refuses it.
	 *
	 * @param array<array-key, mixed> $input What the form posted.
	 * @return array<array-key, mixed>
	 */
	public static function coerce_form( array $input ): array {
		foreach ( self::BOOL_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) && is_string( $input[ $key ] ) ) {
				$lower = strtolower( trim( $input[ $key ], " \t" ) );

				if ( '' === $lower ) {
					$input[ $key ] = null;
				} elseif ( in_array( $lower, array( '1', 'true', 'on', 'yes' ), true ) ) {
					$input[ $key ] = true;
				} elseif ( in_array( $lower, array( '0', 'false', 'off', 'no' ), true ) ) {
					$input[ $key ] = false;
				}
			}
		}

		if ( array_key_exists( 'status', $input ) && is_string( $input['status'] ) ) {
			$text = trim( $input['status'], " \t" );

			if ( '' === $text ) {
				$input['status'] = null;
			} elseif ( 3 === strlen( $text ) && 3 === strspn( $text, '0123456789' ) ) {
				$input['status'] = (int) $text;
			}
		}

		return $input;
	}

	/**
	 * The complete document, in the order it is written.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Whether the automatic redirects are switched on. Off unless the stored value is exactly true.
	 */
	public function enabled(): bool {
		return true === $this->data['enabled'];
	}

	/**
	 * Whether the address changes of posts, pages and other public content types are followed (while the switch is on).
	 */
	public function posts(): bool {
		return true === $this->data['posts'];
	}

	/**
	 * Whether the address changes of public terms are followed (while the switch is on).
	 */
	public function terms(): bool {
		return true === $this->data['terms'];
	}

	/**
	 * The status an automatic redirect answers with.
	 */
	public function status(): int {
		return (int) $this->data['status'];
	}

	/**
	 * Reads one value of a known key.
	 *
	 * @param string  $key     Key of the value.
	 * @param mixed   $value   The value as given.
	 * @param Issue[] &$issues Issues of the whole input.
	 * @return array{0: bool, 1: mixed} Whether the value is usable and the value.
	 */
	private static function value( string $key, mixed $value, array &$issues ): array {
		if ( 'status' === $key ) {
			if ( ! is_int( $value ) || ! in_array( $value, self::STATUSES, true ) ) {
				$issues[] = new Issue( 'status', 'invalid_status', 'The status is 301, 302, 307 or 308.' );

				return array( false, null );
			}

			return array( true, $value );
		}

		if ( ! is_bool( $value ) ) {
			$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be true or false.', $key ) );

			return array( false, null );
		}

		return array( true, $value );
	}
}
