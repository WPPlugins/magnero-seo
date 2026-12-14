<?php
/**
 * The addresses of the sitemap files that were really scanned, as short digests, so that "is this page in the sitemap?" can be answered without keeping the files.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Domain\Crawler\Versioned;

/**
 * One immutable, versioned document of its own (a cache of derived data, never authored, never exported), changed only by compare-and-swap on the exact stored bytes. A sitemap
 * file that was requested and parsed is reduced to the facts the live phase needs about it: its key (16 hexadecimal characters of the SHA-256 of its address), when it was read,
 * the HTTP status, how many addresses it names and the first eight hexadecimal characters of the SHA-256 of each of those addresses (Consistency::normalize()), concatenated.
 * No address and no body is kept.
 *
 * What it may claim, and what it never does:
 *
 *  - an address whose digest is in a scanned file is a MEMBER (a digest of eight characters can in principle collide; the live check says "in the sitemap", the facts behind it
 *    are the digest and the file key);
 *  - an address is ABSENT only when the scan is COMPLETE: every child file of the index was requested and answered with a parsed, complete document, no file had more
 *    addresses than Limits::MEMBERSHIP_PER_FILE (such a file is kept without digests and marked "over"), and every file that the index named is RECORDED here (covers(): the run declares the
 *    scan complete only against the manifest of the files it listed). A partial scan (a file that failed, was cut at its bound, was over its
 *    capacity, or was not reached yet, a file that is not recorded, or a document that was too large for this cache) never proves absence: the answer is UNKNOWN with the reason;
 *  - the scan belongs to one index address and one configuration epoch: a new scan starts empty (begin()), and a scan of an older epoch is not current.
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless.
 */
final class Membership implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The states of a scan: none yet, in progress, finished with every file, finished with a gap, or the index itself could not be used.
	 */
	public const NONE     = 'none';
	public const SCANNING = 'scanning';
	public const COMPLETE = 'complete';
	public const PARTIAL  = 'partial';
	public const FAILED   = 'failed';

	/**
	 * The states in a fixed list.
	 */
	public const STATES = array( self::NONE, self::SCANNING, self::COMPLETE, self::PARTIAL, self::FAILED );

	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the document from checked values.
	 *
	 * @param int                              $revision The revision.
	 * @param string                           $state    One of STATES.
	 * @param int                              $epoch    The configuration epoch the scan ran under.
	 * @param int                              $at       Unix time the scan started, 0 for never.
	 * @param string                           $index    The key of the address of the index that was scanned, empty for none.
	 * @param array<int, array<string, mixed>> $files    The files: k (key), a (when), s (status), n (addresses), o (over capacity), h (digests).
	 */
	private function __construct(
		public readonly int $revision,
		public readonly string $state,
		public readonly int $epoch,
		public readonly int $at,
		public readonly string $index,
		public readonly array $files,
	) {
	}

	/**
	 * Nothing scanned.
	 */
	public static function defaults(): self {
		return new self( 0, self::NONE, 0, 0, '', array() );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'state', 'epoch', 'at', 'index', 'files' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! self::whole( $stored['revision'] ) || ! is_string( $stored['state'] ) || ! in_array( $stored['state'], self::STATES, true ) || ! self::whole( $stored['epoch'] ) || ! self::whole( $stored['at'] ) ) {
			return null;
		}

		if ( ! is_string( $stored['index'] ) || ( '' !== $stored['index'] && 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $stored['index'] ) ) || ! is_array( $stored['files'] ) || ! array_is_list( $stored['files'] ) || count( $stored['files'] ) > Limits::SITEMAP_CHILDREN ) {
			return null;
		}

		foreach ( $stored['files'] as $file ) {
			if ( ! self::file_ok( $file ) ) {
				return null;
			}
		}

		return new self( $stored['revision'], $stored['state'], $stored['epoch'], $stored['at'], $stored['index'], $stored['files'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, state: string, epoch: int, at: int, index: string, files: array<int, array<string, mixed>>}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'state'    => $this->state,
			'epoch'    => $this->epoch,
			'at'       => $this->at,
			'index'    => $this->index,
			'files'    => $this->files,
		);
	}

	/**
	 * The key of an address: 16 hexadecimal characters of its SHA-256 (the address as Consistency::normalize() writes it).
	 *
	 * @param string $url An absolute address.
	 */
	public static function key_of( string $url ): string {
		return substr( hash( 'sha256', Consistency::normalize( $url ) ), 0, 16 );
	}

	/**
	 * The digest of an address as it is kept in a file entry: 8 hexadecimal characters.
	 *
	 * @param string $url An absolute address.
	 */
	public static function digest_of( string $url ): string {
		return substr( hash( 'sha256', Consistency::normalize( $url ) ), 0, 8 );
	}

	/**
	 * With a new scan started: nothing is kept of an earlier one.
	 *
	 * @param string $index The key of the address of the index (key_of()).
	 * @param int    $epoch The configuration epoch.
	 * @param int    $now   Unix time.
	 */
	public function begin( string $index, int $epoch, int $now ): self {
		return $this->changed( self::SCANNING, $epoch, $now, $index, array() );
	}

	/**
	 * With the state of the scan changed (SCANNING, COMPLETE, PARTIAL or FAILED); the files stay.
	 *
	 * @param string $state The new state.
	 */
	public function with_state( string $state ): self {
		return in_array( $state, self::STATES, true ) && $state !== $this->state ? $this->changed( $state, $this->epoch, $this->at, $this->index, $this->files ) : $this;
	}

	/**
	 * With one scanned file recorded (its entry replaces the entry of the same key). A file whose digests do not fit in the document is kept as "over capacity" without them, and
	 * the scan can then never be complete.
	 *
	 * @param string $key      The key of the address of the file (key_of()).
	 * @param int    $at       Unix time.
	 * @param int    $status   The HTTP status.
	 * @param int    $count    The addresses the file names.
	 * @param bool   $over     Whether the file named more addresses than are kept, or was cut at its bound.
	 * @param string $digests  The 8-character digests, concatenated; empty for an over-capacity file.
	 */
	public function with_file( string $key, int $at, int $status, int $count, bool $over, string $digests ): self {
		$files = array();

		foreach ( $this->files as $file ) {
			if ( $file['k'] !== $key ) {
				$files[] = $file;
			}
		}

		if ( count( $files ) >= Limits::SITEMAP_CHILDREN ) {
			return $this;
		}

		$too_big = self::bytes( $files ) + strlen( $digests ) + 160 > Limits::MEMBERSHIP_DOC;
		$files[] = array(
			'k' => $key,
			'a' => max( 0, $at ),
			's' => max( 0, $status ),
			'n' => max( 0, $count ),
			'o' => $over || $too_big,
			'h' => $over || $too_big ? '' : $digests,
		);

		return $this->changed( $this->state, $this->epoch, $this->at, $this->index, $files );
	}

	/**
	 * Whether a file of a key was scanned already.
	 *
	 * @param string $key The key.
	 */
	public function has_file( string $key ): bool {
		foreach ( $this->files as $file ) {
			if ( $file['k'] === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every file of a manifest is recorded: the files the index of the scan listed, as keys (key_of()). The scan is complete only when this holds for the manifest the run kept of the index, never
	 * only because the files that were recorded were all good: a file that was never recorded (its tick was lost, it did not fit in the document, another writer started the scan again) is a gap, and a gap
	 * can never be a proof of absence.
	 *
	 * @param array $keys The keys of the files the index named.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public function covers( array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! $this->has_file( $key ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the digest of an address is in a scanned file.
	 *
	 * @param string $digest The 8 hexadecimal characters (digest_of()).
	 */
	public function contains( string $digest ): bool {
		foreach ( $this->files as $file ) {
			$haystack = (string) $file['h'];
			$length   = strlen( $haystack );
			$offset   = 0;

			// Every digest starts at a multiple of eight: a match across two digests is not a match.
			while ( $offset < $length ) {
				$found = strpos( $haystack, $digest, $offset );

				if ( false === $found ) {
					break;
				}

				if ( 0 === $found % 8 ) {
					return true;
				}

				$offset = $found + 1;
			}
		}

		return false;
	}

	/**
	 * Whether the scan can prove that an address is absent: it finished, every file was parsed and none was over its capacity or cut.
	 */
	public function is_exhaustive(): bool {
		if ( self::COMPLETE !== $this->state ) {
			return false;
		}

		foreach ( $this->files as $file ) {
			if ( $file['o'] || 200 !== $file['s'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What is known about an address: MEMBER, ABSENT (only from an exhaustive scan) or UNKNOWN with the fixed word of why.
	 *
	 * @param string $url An absolute address.
	 * @return array{state: string, reason: string}
	 */
	public function member( string $url ): array {
		if ( $this->contains( self::digest_of( $url ) ) ) {
			return array(
				'state'  => Consistency::MEMBER,
				'reason' => '',
			);
		}

		if ( $this->is_exhaustive() ) {
			return array(
				'state'  => Consistency::ABSENT,
				'reason' => '',
			);
		}

		return array(
			'state'  => Consistency::UNKNOWN,
			'reason' => match ( $this->state ) {
				self::NONE => 'sitemap_not_scanned',
				self::FAILED => 'sitemap_failed',
				default => 'sitemap_partial',
			},
		);
	}

	/**
	 * A copy with the parts replaced and the revision raised.
	 *
	 * @param string                           $state The state.
	 * @param int                              $epoch The epoch.
	 * @param int                              $at    The start of the scan.
	 * @param string                           $index The key of the index.
	 * @param array<int, array<string, mixed>> $files The files.
	 */
	private function changed( string $state, int $epoch, int $at, string $index, array $files ): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $state, $epoch, $at, $index, $files );
	}

	/**
	 * The bytes the digests of the files take.
	 *
	 * @param array<int, array<string, mixed>> $files The files.
	 */
	private static function bytes( array $files ): int {
		$bytes = 0;

		foreach ( $files as $file ) {
			$bytes += strlen( (string) $file['h'] ) + 160;
		}

		return $bytes;
	}

	/**
	 * Whether a value is one file entry.
	 *
	 * @param mixed $file The value.
	 */
	private static function file_ok( mixed $file ): bool {
		if ( ! is_array( $file ) || array( 'k', 'a', 's', 'n', 'o', 'h' ) !== array_keys( $file ) || ! is_string( $file['k'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $file['k'] ) ) {
			return false;
		}

		if ( ! self::whole( $file['a'] ) || ! self::whole( $file['s'] ) || ! self::whole( $file['n'] ) || ! is_bool( $file['o'] ) || ! is_string( $file['h'] ) ) {
			return false;
		}

		return strlen( $file['h'] ) <= 8 * Limits::MEMBERSHIP_PER_FILE && 1 === preg_match( '/\A(?:[0-9a-f]{8})*\z/D', $file['h'] );
	}

	/**
	 * Whether a value is a whole number from 0 to the largest count.
	 *
	 * @param mixed $value The value.
	 */
	private static function whole( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT;
	}
}
