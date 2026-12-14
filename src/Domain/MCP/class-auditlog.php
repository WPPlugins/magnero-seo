<?php
/**
 * The short log of the changes the MCP tools made.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

/**
 * A bounded list (the newest 50) of what was done: the tool, the user, the site, the UTC time, a status word and a count. It never holds a payload,
 * a value, an address, a name or anything a person typed, so it cannot leak a secret or personal data. Only a write that was really handed to a
 * service is recorded; a read, a dry run and a refusal before the service are not.
 *
 * Stored as {"version":1,"entries":[{"t","op","u","b","s","n"}...]} oldest first. The append is made from a fresh read and written by compare-and-swap, so
 * it is not part of the operation it describes: an operation can succeed and its entry can fail to be written (the answer then says so).
 */
final class AuditLog {

	public const VERSION     = 1;
	public const MAX_ENTRIES = 50;

	public const OK     = 'ok';
	public const FAILED = 'failed';

	private const KEYS = array( 't', 'op', 'u', 'b', 's', 'n' );

	/**
	 * Creates the log.
	 *
	 * @param list<array{t: string, op: string, u: int, b: int, s: string, n: int}> $entries The entries, oldest first.
	 */
	public function __construct( public readonly array $entries = array() ) {
	}

	/**
	 * What a decoded stored value is for this build.
	 *
	 * @param array<array-key, mixed>|null $document The decoded document, null when nothing is stored.
	 * @return string One of Prefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( ?array $document ): string {
		if ( null === $document ) {
			return Prefs::ABSENT;
		}

		$version = $document['version'] ?? null;

		if ( is_int( $version ) && $version > self::VERSION ) {
			return Prefs::NEWER;
		}

		return null === self::from_document( $document ) ? Prefs::INVALID : Prefs::CURRENT;
	}

	/**
	 * Reads a stored document, null unless it is exactly a current one.
	 *
	 * @param array<array-key, mixed>|null $document The decoded document.
	 */
	public static function from_document( ?array $document ): ?self {
		if ( null === $document || array_keys( $document ) !== array( 'version', 'entries' ) || self::VERSION !== $document['version'] || ! is_array( $document['entries'] ) || ! array_is_list( $document['entries'] ) || count( $document['entries'] ) > self::MAX_ENTRIES ) {
			return null;
		}

		$entries = array();

		foreach ( $document['entries'] as $entry ) {
			if ( ! is_array( $entry ) || array_keys( $entry ) !== self::KEYS ) {
				return null;
			}

			if ( ! is_string( $entry['t'] ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $entry['t'] ) || ! is_string( $entry['op'] ) || 1 !== preg_match( '/\A[a-z0-9-]{1,64}\z/D', $entry['op'] ) ) {
				return null;
			}

			if ( ! is_int( $entry['u'] ) || $entry['u'] < 0 || ! is_int( $entry['b'] ) || $entry['b'] < 0 || ! in_array( $entry['s'], array( self::OK, self::FAILED ), true ) || ! is_int( $entry['n'] ) || $entry['n'] < 0 ) {
				return null;
			}

			$entries[] = array(
				't'  => $entry['t'],
				'op' => $entry['op'],
				'u'  => $entry['u'],
				'b'  => $entry['b'],
				's'  => $entry['s'],
				'n'  => $entry['n'],
			);
		}

		return new self( $entries );
	}

	/**
	 * The log with one more entry; only the newest MAX_ENTRIES are kept.
	 *
	 * @param string $at     UTC time, "Y-m-d\TH:i:s\Z".
	 * @param string $tool   The tool name.
	 * @param int    $user   The user ID.
	 * @param int    $blog   The site (blog) ID.
	 * @param string $status OK or FAILED.
	 * @param int    $count  Records touched.
	 */
	public function with_entry( string $at, string $tool, int $user, int $blog, string $status, int $count ): self {
		$entries   = $this->entries;
		$entries[] = array(
			't'  => $at,
			'op' => $tool,
			'u'  => max( 0, $user ),
			'b'  => max( 0, $blog ),
			's'  => self::OK === $status ? self::OK : self::FAILED,
			'n'  => max( 0, $count ),
		);

		return new self( array_slice( $entries, -self::MAX_ENTRIES ) );
	}

	/**
	 * The document to store.
	 *
	 * @return array{version: int, entries: list<array{t: string, op: string, u: int, b: int, s: string, n: int}>}
	 */
	public function to_array(): array {
		return array(
			'version' => self::VERSION,
			'entries' => $this->entries,
		);
	}
}
