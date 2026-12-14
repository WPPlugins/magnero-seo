<?php
/**
 * The two switches of the MCP server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

/**
 * The saved choice of the MCP screen: "enabled" lets the tools answer at all (reads, dry runs), "writes" lets them change something. Both are off
 * until an administrator turns them on, and writes can never be on while the server is off. The document is versioned and carries a revision that
 * every change raises by one, so the screen and the store can refuse a change that was based on an older copy.
 *
 * Stored as {"version":1,"enabled":bool,"writes":bool,"revision":int,"updated_at":"Y-m-d\TH:i:s\Z","updated_by":int}. A document of another version, with
 * other keys or with a value of the wrong type is not read at all: the server stays off and the stored value is never replaced.
 */
final class Prefs {

	public const VERSION = 1;

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	private const KEYS = array( 'version', 'enabled', 'writes', 'revision', 'updated_at', 'updated_by' );

	/**
	 * Creates the preferences.
	 *
	 * @param bool   $enabled    Whether the tools answer.
	 * @param bool   $writes     Whether the tools may change something (needs $enabled).
	 * @param int    $revision   How many times the document was changed.
	 * @param string $updated_at UTC time of the last change, empty before the first one.
	 * @param int    $updated_by The user of the last change, 0 before the first one.
	 */
	public function __construct(
		public readonly bool $enabled = false,
		public readonly bool $writes = false,
		public readonly int $revision = 0,
		public readonly string $updated_at = '',
		public readonly int $updated_by = 0,
	) {
	}

	/**
	 * The defaults: everything off.
	 */
	public static function defaults(): self {
		return new self();
	}

	/**
	 * What a decoded stored value is for this build.
	 *
	 * @param array<array-key, mixed>|null $document The decoded document, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( ?array $document ): string {
		if ( null === $document ) {
			return self::ABSENT;
		}

		$version = $document['version'] ?? null;

		if ( is_int( $version ) && $version > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_document( $document ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document, null unless it is exactly a current one.
	 *
	 * @param array<array-key, mixed>|null $document The decoded document.
	 */
	public static function from_document( ?array $document ): ?self {
		if ( null === $document || array_keys( $document ) !== self::KEYS || self::VERSION !== $document['version'] ) {
			return null;
		}

		$enabled  = $document['enabled'];
		$writes   = $document['writes'];
		$revision = $document['revision'];
		$at       = $document['updated_at'];
		$by       = $document['updated_by'];

		if ( ! is_bool( $enabled ) || ! is_bool( $writes ) || ! is_int( $revision ) || $revision < 0 || ! is_string( $at ) || ! is_int( $by ) || $by < 0 ) {
			return null;
		}

		if ( '' !== $at && 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $at ) ) {
			return null;
		}

		if ( $writes && ! $enabled ) {
			return null;
		}

		return new self( $enabled, $writes, $revision, $at, $by );
	}

	/**
	 * The preferences after a change: writes are off whenever the server is off, and the revision goes up by one.
	 *
	 * @param bool   $enabled Whether the tools answer.
	 * @param bool   $writes  Whether the tools may change something.
	 * @param string $at      UTC time of the change.
	 * @param int    $by      The user of the change.
	 */
	public function with( bool $enabled, bool $writes, string $at, int $by ): self {
		return new self( $enabled, $enabled && $writes, $this->revision + 1, $at, $by );
	}

	/**
	 * The document to store.
	 *
	 * @return array{version: int, enabled: bool, writes: bool, revision: int, updated_at: string, updated_by: int}
	 */
	public function to_array(): array {
		return array(
			'version'    => self::VERSION,
			'enabled'    => $this->enabled,
			'writes'     => $this->writes,
			'revision'   => $this->revision,
			'updated_at' => $this->updated_at,
			'updated_by' => $this->updated_by,
		);
	}
}
