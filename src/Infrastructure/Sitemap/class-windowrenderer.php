<?php
/**
 * Renders the whole XML of one sitemap window into a bounded memory spool, before anything is sent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Sitemap;

use Generator;
use InvalidArgumentException;
use LogicException;
use MagneroSEO\Domain\Sitemap\CapacityError;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Limits;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\Sitemap\SourceWalk;
use MagneroSEO\Domain\Sitemap\Window;
use MagneroSEO\Domain\Sitemap\XmlWriter;
use RuntimeException;
use SplTempFileObject;

/**
 * Builds the child file of one window completely, checks it against the window, and only then gives it back, so that a
 * file that does not match the plan, or that cannot be built, never reaches a visitor, not even in part.
 *
 * What it does: it walks the accepted entries of the source in (window.after_id, window.last_id] with SourceWalk (a lazy
 * generator, one batch of the source in memory at a time), writes them with XmlWriter::write_urlset() (one piece per
 * entry), and appends every piece to a PHP temporary stream, a SplTempFileObject that keeps up to 2 MiB in memory and
 * moves to a temporary file beyond that. It never holds the entries, the document or the pieces of an earlier entry: the
 * memory it needs is the batch of the source, the markup of one entry and the 2 MiB of the spool.
 *
 * What it checks, on that same single pass: the number of accepted entries, the last accepted id and the latest lastmod
 * (compared as the partition compares it) are counted while the entries pass, and the bytes are counted while the pieces
 * are written. A finished file is returned only when the writer's own count and bytes, and those counts of this class, all
 * equal what the window says: count, bytes, last_id and lastmod. Anything else is a SourceError with the reason
 * window_mismatch: an entry that is gone or new, or a change that shows in one of those four numbers (an address or an
 * image list of another length, another number of images, another lastmod). A window without any accepted entry left is
 * the same mismatch; it is found before the spool is made, from the first entry, so that the writer's refusal of an empty
 * document is never mistaken for it. No other InvalidArgumentException is caught or renamed.
 *
 * What this check cannot see: a change that leaves all four numbers as they were, for example an address replaced by
 * another of the same length in bytes, or one entry replaced by another that has the same id, length and lastmod. The
 * window is metadata, not a fingerprint of the content, so this is a coarse check and no proof that the file is the one
 * that was planned. Knowing that the plan still describes the store (a generation of the data, the invalidation of the
 * plan when something changes, a stronger fingerprint of the entries) is the job of the layer that plans and serves; this
 * class does not claim it and does not stand in for it.
 *
 * What it does not do: it sends no header, prints nothing, ends nothing, reads no global, no setting and no cache, makes
 * no query and no request of its own, hooks nothing and keeps nothing between calls: no static, no cache, no file of its
 * own. The temporary stream is a local value, and when a call fails it is never returned or sent: its content is emptied
 * as well as can be done, and the stream is released with the call (whether PHP frees it at once is not promised: an
 * exception trace may still hold on to arguments). A failure of the stream itself has a fixed text and a fixed class, with
 * no system message and no previous exception. It does not retry, skip, shorten or cap anything: a CapacityError of the
 * writer and a SourceError of the source reach the caller exactly as they were raised, and a source is asked once for each
 * batch.
 *
 * What the result is: a spool positioned at its start (rewind() was done), holding exactly window.bytes bytes. The caller
 * reads it (fread in chunks, fgets) and does not change it; whoever changes the stream afterwards is outside what this
 * class can promise. Finishing the render is not a claim that the store held still: a change after the walk is only
 * seen by the next one. The transfer, the headers and the HTTP answer to a failure belong to the layer that calls this.
 */
final class WindowRenderer {

	/**
	 * Bytes the spool keeps in memory (2 MiB); a longer file continues in a temporary file of PHP.
	 */
	public const SPOOL_MEMORY_BYTES = 2097152;

	/**
	 * The fixed text of the failure to get a temporary stream; it carries no path and no system message.
	 */
	private const SPOOL_FAILED = 'A sitemap window could not get a temporary stream.';

	/**
	 * The fixed text of the failure to write to or to rewind the temporary stream; it carries no path and no system message.
	 */
	private const WRITE_FAILED = 'A sitemap window could not be written to its temporary stream.';

	/**
	 * Renders one window completely and returns it as a rewound spool.
	 *
	 * @param Source $source The source of the window; asked for one batch at a time, never twice for the same batch.
	 * @param Window $window The planned window: the id before it, the last id in it, its count, its bytes and its latest lastmod.
	 * @param bool   $images Whether the file is written for images (it declares the image namespace); an entry with images needs it.
	 * @param Limits $limits The limits of one file, as the writer applies them to every entry before it is written.
	 * @param int    $batch  The most rows the source is asked to scan in one call, at least 1.
	 * @return SplTempFileObject The complete file, rewound, exactly window.bytes bytes long.
	 * @throws SourceError With the reason window_mismatch when the accepted entries are not the planned ones. Other failures reach the caller as they were raised and are not hidden by this method: the source's own SourceError (its own reason, unchanged), the writer's CapacityError (an entry or the file does not fit the limits), an InvalidArgumentException (a batch below 1, which is the rule of SourceWalk, or an entry the writer refuses, for example one with images in a file that does not declare them) and a RuntimeException with a fixed text (the temporary stream cannot be made, written or rewound).
	 */
	public static function render( Source $source, Window $window, bool $images, Limits $limits, int $batch = 500 ): SplTempFileObject {
		$count   = 0;
		$last_id = 0;
		$lastmod = null;
		$entries = self::observed( SourceWalk::entries( $source, $window->after_id, $window->last_id, $batch ), $window, $count, $last_id, $lastmod );

		// The first entry decides whether anything of the window is left at all. The walk starts here, so a wrong batch
		// is refused before a stream is made; and an empty window is a mismatch of its own, not the writer's refusal of
		// an empty document.
		if ( ! $entries->valid() ) {
			throw SourceError::window_mismatch();
		}

		$spool   = self::open_spool();
		$written = 0;
		$done    = false;

		try {
			$emit = static function ( string $piece ) use ( $spool, &$written ): void {
				$written += self::write_all( $spool, $piece );
			};

			$total = XmlWriter::write_urlset( $emit, $entries, $images, $limits );

			if ( $window->count !== $total['count'] || $window->count !== $count || $window->bytes !== $total['bytes'] || $window->bytes !== $written || $window->last_id !== $last_id || $window->lastmod !== $lastmod ) {
				throw SourceError::window_mismatch();
			}

			self::rewind( $spool );

			$done = true;

			return $spool;
		} finally {
			if ( ! $done ) {
				// Best effort and never in the way of the failure that is on its way: a half file is not handed on.
				self::discard( $spool );
			}
		}
	}

	/**
	 * Passes the entries of the walk on, one at a time, and counts them: how many were accepted, the id of the last one and
	 * the latest lastmod, as the partition compares lastmods. More entries than the window plans stop the walk at once.
	 *
	 * @param Entry[]|\Traversable<int, Entry> $entries  The accepted entries of the window, in id order.
	 * @param Window                           $window   The planned window.
	 * @param int                              &$count   Set to the number of entries that passed.
	 * @param int                              &$last_id Set to the id of the last entry that passed.
	 * @param string|null                      &$lastmod Set to the latest lastmod of the entries that passed, null while none has one.
	 * @return Generator<int, Entry>
	 * @throws SourceError With the reason window_mismatch when more entries pass than the window plans.
	 */
	private static function observed( iterable $entries, Window $window, int &$count, int &$last_id, ?string &$lastmod ): Generator {
		foreach ( $entries as $entry ) {
			++$count;

			if ( $count > $window->count ) {
				throw SourceError::window_mismatch();
			}

			if ( null !== $entry->id ) {
				$last_id = $entry->id;
			}

			if ( null !== $entry->lastmod && ( null === $lastmod || strcmp( $entry->lastmod, $lastmod ) > 0 ) ) {
				$lastmod = $entry->lastmod;
			}

			yield $entry;
		}
	}

	/**
	 * Makes the temporary stream: 2 MiB in memory, a temporary file beyond that.
	 *
	 * @throws RuntimeException With a fixed text when PHP cannot make the stream.
	 */
	private static function open_spool(): SplTempFileObject {
		try {
			return new SplTempFileObject( self::SPOOL_MEMORY_BYTES );
		} catch ( RuntimeException ) {
			$error = new RuntimeException( self::SPOOL_FAILED );

			throw $error;
		}
	}

	/**
	 * Writes one piece to the spool completely: a write of fewer bytes than the piece goes on with the rest, and a write
	 * of nothing, or a failed one, is a failure with a fixed text, whether PHP reports it as a result or as an exception;
	 * the message of the exception is not kept and no previous exception is attached.
	 *
	 * @param SplTempFileObject $spool The spool.
	 * @param string            $piece What the writer emitted.
	 * @return int The bytes of the piece, all of them written.
	 * @throws RuntimeException With a fixed text when a write fails or writes nothing.
	 */
	private static function write_all( SplTempFileObject $spool, string $piece ): int {
		$remaining = $piece;

		while ( '' !== $remaining ) {
			try {
				$written = $spool->fwrite( $remaining );
			} catch ( RuntimeException | LogicException ) {
				$error = new RuntimeException( self::WRITE_FAILED );

				throw $error;
			}

			if ( false === $written || $written < 1 ) {
				$error = new RuntimeException( self::WRITE_FAILED );

				throw $error;
			}

			$remaining = substr( $remaining, $written );
		}

		return strlen( $piece );
	}

	/**
	 * Empties a spool that is not going to be handed on. Best effort: a stream that cannot be emptied is left as it is and
	 * nothing is thrown, so that the failure that made the spool useless is the one the caller sees.
	 *
	 * @param SplTempFileObject $spool The spool of a failed render.
	 */
	private static function discard( SplTempFileObject $spool ): void {
		try {
			$spool->ftruncate( 0 );
		} catch ( RuntimeException | LogicException ) {
			return;
		}
	}

	/**
	 * Puts the spool back at its start.
	 *
	 * @param SplTempFileObject $spool The finished spool.
	 * @throws RuntimeException With a fixed text when PHP cannot rewind it.
	 */
	private static function rewind( SplTempFileObject $spool ): void {
		try {
			$spool->rewind();
		} catch ( RuntimeException ) {
			$error = new RuntimeException( self::WRITE_FAILED );

			throw $error;
		}
	}
}
