<?php
/**
 * Where the text of an analysis came from, and how completely.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Policy;

/**
 * ANA-02 and ADM-10. The provenance of the text an analysis ran on, stored with the result and part of its fingerprint, so that the same visible words reached by a
 * partial fallback never stand in for a complete render:
 *
 *  - adapter: who made the text: "standard" (blocks and shortcodes of WordPress rendered), "elementor", "divi", or "stored" (the saved text with its shortcodes removed,
 *    nothing rendered, because the policy asked for it);
 *  - version: the version of that adapter's code (not of the plugin it renders);
 *  - provider: the version text of the builder that was asked ("" when none), so that an upgrade of the builder makes the result old;
 *  - coverage: "full" (the text was rendered and nothing is known to be missing), "partial" (it was rendered or read, but something is known to be missing: the builder
 *    could not render, a shortcode stayed unresolved, the text was cut for size ...; the reason says what) or "stored" (nothing was rendered: the policy chose it);
 *  - reason: the code of what made it partial, empty otherwise;
 *  - scope: "visitor" (rendered with no user signed in, as a visitor would see it) or "none" (nothing was rendered);
 *  - stamp: a short digest of the facts the rendering depended on that could be known without scanning the site (the WordPress version, the theme, the active plugins).
 *
 * It holds codes and short words only, never text of the content, and the stored form is strict: anything else is read as "no provenance".
 */
final class RenderProvenance {

	public const COVERAGE_FULL    = 'full';
	public const COVERAGE_PARTIAL = 'partial';
	public const COVERAGE_STORED  = 'stored';

	public const SCOPE_VISITOR = 'visitor';
	public const SCOPE_NONE    = 'none';

	public const ADAPTER_STORED = 'stored';

	/**
	 * Creates the value; make() and from_array() are the way in.
	 *
	 * @param string $adapter  Adapter id.
	 * @param int    $version  Version of the adapter.
	 * @param string $provider Version text of the builder, empty for none.
	 * @param string $coverage One of the COVERAGE constants.
	 * @param string $reason   Code of what is missing, empty for none.
	 * @param string $scope    One of the SCOPE constants.
	 * @param string $stamp    Short digest of the known dependencies, empty for none.
	 */
	private function __construct(
		public readonly string $adapter,
		public readonly int $version,
		public readonly string $provider,
		public readonly string $coverage,
		public readonly string $reason,
		public readonly string $scope,
		public readonly string $stamp,
	) {
	}

	/**
	 * Makes a provenance; a value that is not allowed is replaced by a safe one (a coverage that is not a coverage is "partial", a reason that is not a code is "invalid_provenance").
	 *
	 * @param string $adapter  Adapter id.
	 * @param int    $version  Version of the adapter.
	 * @param string $provider Version text of the builder.
	 * @param string $coverage One of the COVERAGE constants.
	 * @param string $reason   Code of what is missing.
	 * @param string $scope    One of the SCOPE constants.
	 * @param string $stamp    Short digest of the known dependencies.
	 */
	public static function make( string $adapter, int $version, string $provider, string $coverage, string $reason, string $scope, string $stamp ): self {
		$adapter  = 1 === preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $adapter ) ? $adapter : 'unknown';
		$version  = max( 1, min( 1000, $version ) );
		$provider = 1 === preg_match( '/^[A-Za-z0-9._\-]{0,20}$/D', $provider ) ? $provider : '';
		$stamp    = 1 === preg_match( '/^[0-9a-f]{0,16}$/D', $stamp ) ? $stamp : '';
		$scope    = in_array( $scope, array( self::SCOPE_VISITOR, self::SCOPE_NONE ), true ) ? $scope : self::SCOPE_NONE;

		if ( ! in_array( $coverage, array( self::COVERAGE_FULL, self::COVERAGE_PARTIAL, self::COVERAGE_STORED ), true ) ) {
			$coverage = self::COVERAGE_PARTIAL;
			$reason   = 'invalid_provenance';
		}

		if ( 1 !== preg_match( '/^[a-z0-9_]{0,40}$/D', $reason ) ) {
			$reason = 'invalid_provenance';
		}

		// A complete text has nothing missing, and a text that has something missing is not complete.
		if ( self::COVERAGE_FULL === $coverage && '' !== $reason ) {
			$coverage = self::COVERAGE_PARTIAL;
		}

		if ( self::COVERAGE_PARTIAL === $coverage && '' === $reason ) {
			$reason = 'incomplete';
		}

		return new self( $adapter, $version, $provider, $coverage, $reason, $scope, $stamp );
	}

	/**
	 * The provenance of a text that was not rendered because the policy asked for the saved text.
	 *
	 * @param int    $version Version of the stored reader (the code of the content source).
	 * @param string $stamp   Short digest of the known dependencies.
	 */
	public static function stored( int $version, string $stamp = '' ): self {
		return self::make( self::ADAPTER_STORED, $version, '', self::COVERAGE_STORED, '', self::SCOPE_NONE, $stamp );
	}

	/**
	 * Whether the text was rendered and nothing is known to be missing.
	 */
	public function is_full(): bool {
		return self::COVERAGE_FULL === $this->coverage;
	}

	/**
	 * Whether the text is the saved text (nothing was rendered because the policy asked for it).
	 */
	public function is_stored(): bool {
		return self::COVERAGE_STORED === $this->coverage;
	}

	/**
	 * The part of the fingerprint of an analysis that comes from here: everything that makes two texts with the same words different results.
	 */
	public function fingerprint(): string {
		return implode( ':', array( $this->adapter, $this->version, $this->provider, $this->coverage, $this->reason, $this->scope, $this->stamp ) );
	}

	/**
	 * The stored form: {"a": adapter, "v": version, "p": provider, "c": coverage, "r": reason, "s": scope, "d": stamp}.
	 *
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		return array(
			'a' => $this->adapter,
			'v' => $this->version,
			'p' => $this->provider,
			'c' => $this->coverage,
			'r' => $this->reason,
			's' => $this->scope,
			'd' => $this->stamp,
		);
	}

	/**
	 * A provenance read back from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			return null;
		}

		$known = array( 'a', 'v', 'p', 'c', 'r', 's', 'd' );

		if ( array() !== array_diff( array_keys( $raw ), $known ) ) {
			return null;
		}

		$adapter  = $raw['a'] ?? null;
		$version  = $raw['v'] ?? null;
		$provider = $raw['p'] ?? '';
		$coverage = $raw['c'] ?? null;
		$reason   = $raw['r'] ?? '';
		$scope    = $raw['s'] ?? null;
		$stamp    = $raw['d'] ?? '';

		if ( ! is_string( $adapter ) || ! is_int( $version ) || ! is_string( $provider ) || ! is_string( $coverage ) || ! is_string( $reason ) || ! is_string( $scope ) || ! is_string( $stamp ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $adapter ) || $version < 1 || $version > 1000 || 1 !== preg_match( '/^[A-Za-z0-9._\-]{0,20}$/D', $provider ) ) {
			return null;
		}

		if ( ! in_array( $coverage, array( self::COVERAGE_FULL, self::COVERAGE_PARTIAL, self::COVERAGE_STORED ), true ) || ! in_array( $scope, array( self::SCOPE_VISITOR, self::SCOPE_NONE ), true ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[a-z0-9_]{0,40}$/D', $reason ) || 1 !== preg_match( '/^[0-9a-f]{0,16}$/D', $stamp ) ) {
			return null;
		}

		return new self( $adapter, $version, $provider, $coverage, $reason, $scope, $stamp );
	}
}
