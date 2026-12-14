<?php
/**
 * Streams a special document and measures it with the bytes it writes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * The one write loop of the news sitemap, the video sitemap, their indexes and the podcast feed. It takes the header and the footer of the document and
 * the markup of each entry as strings made by Xml, checks every entry against the limits BEFORE it is emitted, hands the document to a callback in pieces
 * (the header with the first entry, one string for each entry, the footer) and counts the bytes of exactly those strings, so the length of a document
 * is the length of what is written and never a second estimate. A limit is both a number of entries and a number of UTF-8 bytes of the serialized
 * document, the header and the footer included.
 *
 * It sends no header, prints nothing, ends no request and never opens, writes to or closes a resource: a caller that wants a stream passes a callback
 * that writes to it and owns its closing. Bytes that were already emitted cannot be taken back, so a failure in the middle leaves a truncated document at
 * the receiver; the HTTP answer therefore writes the whole document to a spool first and sends nothing until it is complete.
 *
 * An empty document (no entry) is valid for the news sitemap (Google accepts it while there is no news) and for the video file and the feed, and is not
 * valid for a sitemap index: the caller says which with $allow_empty. Nothing is capped silently: an entry that would take the document over a limit is
 * a SpecialError, not a shorter document.
 */
final class Writer {

	/**
	 * Writes one document.
	 *
	 * @param callable(string): void $emit        Receives each piece, in order. It owns any stream it writes to.
	 * @param string                 $header      The header of the document, with its line feed.
	 * @param iterable               $pieces      The markup of each entry; a lazy generator is fine.
	 * @param string                 $footer      The footer of the document, with its line feed.
	 * @param int                    $max_entries The most entries the document may hold.
	 * @param int                    $max_bytes   The most bytes the document may hold, the header and the footer included.
	 * @param bool                   $allow_empty Whether a document without any entry is written (false: it is refused).
	 * @return array{count: int, bytes: int} The entries written and the bytes emitted.
	 * @throws SpecialError When an entry would take the document over a limit, or the document is empty and may not be.
	 *
	 * @phpstan-param iterable<string> $pieces
	 */
	public static function write( callable $emit, string $header, iterable $pieces, string $footer, int $max_entries, int $max_bytes, bool $allow_empty ): array {
		$count = 0;
		$bytes = strlen( $header ) + strlen( $footer );

		if ( $bytes > $max_bytes ) {
			throw SpecialError::bytes();
		}

		foreach ( $pieces as $piece ) {
			$size = strlen( $piece );

			if ( $count + 1 > $max_entries ) {
				throw SpecialError::entries();
			}

			if ( $bytes + $size > $max_bytes ) {
				$error = 0 === $count ? SpecialError::entry_too_large() : SpecialError::bytes();

				throw $error;
			}

			if ( 0 === $count ) {
				$emit( $header );
			}

			$emit( $piece );

			++$count;
			$bytes += $size;
		}

		if ( 0 === $count ) {
			if ( ! $allow_empty ) {
				throw SpecialError::render();
			}

			$emit( $header );
		}

		$emit( $footer );

		return array(
			'count' => $count,
			'bytes' => $bytes,
		);
	}
}
