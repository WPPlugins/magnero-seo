<?php
/**
 * The one serialization of sitemap XML, and the only place that measures it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * Serializes sitemap documents and measures them with the same code, so the bytes a partition plans are the bytes a
 * writer emits. There is one escaping function, one markup function per entry kind and one header and footer per
 * document kind; the length of a document is the length of those strings, never a second estimate.
 *
 * Documents: a urlset (a child file) and a sitemapindex. Both are UTF-8, start with an XML declaration and the
 * sitemap namespace http://www.sitemaps.org/schemas/sitemap/0.9, and a urlset declares the image namespace
 * http://www.google.com/schemas/sitemap-image/1.1 only when it is written for images. Each entry is one line. Only
 * loc, lastmod and image:image/image:loc are ever written: no priority, no changefreq, no image caption, title, geo
 * location or license. A lastmod is written only from the entry's own value; nothing here reads a clock.
 *
 * Escaping: "&", "<" and ">" become "&amp;", "&lt;" and "&gt;" in one pass (strtr), so an ampersand is never escaped
 * twice and every other valid character, quotes and Unicode included, is written as it is. A byte count is the length
 * of the serialized UTF-8 string, which is not the number of characters: "ç" is 2 bytes, an emoji 4, "&" 5.
 *
 * Streaming: the write methods hand the document to a callback in pieces (the header, one string per entry, the
 * footer) and never hold the whole document. They check every entry against the limits BEFORE it is emitted, so a
 * document that is emitted is never over a limit, but bytes that were already emitted cannot be taken back: a failure
 * in the middle leaves a truncated document at the receiver. Checking a whole file before sending it, and the HTTP
 * answer to a failure, belong to the server that calls these methods; this class sends no header, prints nothing,
 * ends no request and never opens, writes to or closes a resource: a caller that wants a stream passes a callback
 * that writes to it and owns its closing. An empty document (no entries) is not valid sitemap XML and is refused
 * before anything is emitted.
 */
final class XmlWriter {

	/**
	 * Namespace of every sitemap document.
	 */
	public const NS_SITEMAP = 'http://www.sitemaps.org/schemas/sitemap/0.9';

	/**
	 * Namespace of the image extension.
	 */
	public const NS_IMAGE = 'http://www.google.com/schemas/sitemap-image/1.1';

	/**
	 * Whether the text is valid UTF-8 and made only of characters XML 1.0 allows: tab, line feed, carriage return and
	 * U+0020 to U+D7FF, U+E000 to U+FFFD and U+10000 to U+10FFFF. Nothing is repaired.
	 *
	 * @param string $value Text to check.
	 */
	public static function is_xml_text( string $value ): bool {
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return false;
		}

		return 1 === preg_match( '/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*+\z/u', $value );
	}

	/**
	 * Escapes text for an XML element: "&", "<" and ">", once.
	 *
	 * @param string $value Valid XML text.
	 */
	public static function escape( string $value ): string {
		return strtr(
			$value,
			array(
				'&' => '&amp;',
				'<' => '&lt;',
				'>' => '&gt;',
			)
		);
	}

	/**
	 * The XML declaration and the opening tag of a urlset, the line feed after each included.
	 *
	 * @param bool $images Whether the document declares the image namespace.
	 */
	public static function urlset_header( bool $images ): string {
		$image_namespace = $images ? ' xmlns:image="' . self::NS_IMAGE . '"' : '';

		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="' . self::NS_SITEMAP . '"' . $image_namespace . '>' . "\n";
	}

	/**
	 * The closing tag of a urlset and its line feed.
	 */
	public static function urlset_footer(): string {
		return '</urlset>' . "\n";
	}

	/**
	 * Bytes of a urlset without any entry: the header and the footer.
	 *
	 * @param bool $images Whether the document declares the image namespace.
	 */
	public static function urlset_overhead( bool $images ): int {
		return strlen( self::urlset_header( $images ) ) + strlen( self::urlset_footer() );
	}

	/**
	 * The XML declaration and the opening tag of a sitemap index, the line feed after each included.
	 */
	public static function index_header(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="' . self::NS_SITEMAP . '">' . "\n";
	}

	/**
	 * The closing tag of a sitemap index and its line feed.
	 */
	public static function index_footer(): string {
		return '</sitemapindex>' . "\n";
	}

	/**
	 * Bytes of a sitemap index without any entry: the header and the footer.
	 */
	public static function index_overhead(): int {
		return strlen( self::index_header() ) + strlen( self::index_footer() );
	}

	/**
	 * One url element of a urlset, with its image elements, and its line feed.
	 *
	 * @param Entry $entry The accepted entry.
	 */
	public static function url_markup( Entry $entry ): string {
		$xml = '<url><loc>' . self::escape( $entry->loc ) . '</loc>';

		if ( null !== $entry->lastmod ) {
			$xml .= '<lastmod>' . $entry->lastmod . '</lastmod>';
		}

		foreach ( $entry->images as $image ) {
			$xml .= '<image:image><image:loc>' . self::escape( $image ) . '</image:loc></image:image>';
		}

		return $xml . '</url>' . "\n";
	}

	/**
	 * Bytes of url_markup(): the serialized UTF-8 length, escapes included.
	 *
	 * @param Entry $entry The accepted entry.
	 */
	public static function url_bytes( Entry $entry ): int {
		return strlen( self::url_markup( $entry ) );
	}

	/**
	 * One sitemap element of a sitemap index and its line feed. Only loc and, when the entry has one, lastmod; images
	 * are not part of an index entry.
	 *
	 * @param Entry $entry The accepted entry.
	 */
	public static function index_markup( Entry $entry ): string {
		$xml = '<sitemap><loc>' . self::escape( $entry->loc ) . '</loc>';

		if ( null !== $entry->lastmod ) {
			$xml .= '<lastmod>' . $entry->lastmod . '</lastmod>';
		}

		return $xml . '</sitemap>' . "\n";
	}

	/**
	 * Bytes of index_markup(): the serialized UTF-8 length, escapes included.
	 *
	 * @param Entry $entry The accepted entry.
	 */
	public static function index_bytes( Entry $entry ): int {
		return strlen( self::index_markup( $entry ) );
	}

	/**
	 * Writes one urlset: the header with the first entry, then each entry, then the footer, through the callback.
	 *
	 * The entries must be Entry values in strictly ascending id order (an entry without an id is not compared); a
	 * source that yields anything else is refused with an InvalidArgumentException. An entry that would take the file
	 * over the limits stops the write with a CapacityError, before that entry is emitted. Nothing is capped silently.
	 *
	 * @param callable(string): void           $emit    Receives each piece, in order. It owns any stream it writes to.
	 * @param Entry[]|\Traversable<int, Entry> $entries The entries, in id order; a lazy generator is fine.
	 * @param bool                             $images  Whether the document declares the image namespace; entries with images need it.
	 * @param Limits                           $limits  The limits of one file.
	 * @return array{count: int, bytes: int} The entries written and the bytes emitted, the footer included.
	 * @throws CapacityError            When an entry would take the file over the entry or the byte limit.
	 * @throws InvalidArgumentException When the source is empty, yields something that is not an Entry, is out of order, or an entry needs images the document does not declare.
	 */
	public static function write_urlset( callable $emit, iterable $entries, bool $images, Limits $limits ): array {
		return self::write_document( $emit, $entries, false, $images, $limits->max_entries, $limits->max_bytes );
	}

	/**
	 * Writes one sitemap index: the header with the first entry, then each entry, then the footer, through the callback.
	 *
	 * The entries are index entries (a loc, an optional lastmod, no images); at most Limits::$max_windows of them and
	 * Limits::$max_index_bytes bytes. A lastmod is written only when the entry has one.
	 *
	 * @param callable(string): void           $emit    Receives each piece, in order. It owns any stream it writes to.
	 * @param Entry[]|\Traversable<int, Entry> $entries The index entries.
	 * @param Limits                           $limits  The limits of the index.
	 * @return array{count: int, bytes: int} The entries written and the bytes emitted, the footer included.
	 * @throws CapacityError            When an entry would take the index over the entry or the byte limit.
	 * @throws InvalidArgumentException When the source is empty, yields something that is not an Entry, or an entry carries images.
	 */
	public static function write_index( callable $emit, iterable $entries, Limits $limits ): array {
		return self::write_document( $emit, $entries, true, false, $limits->max_windows, $limits->max_index_bytes );
	}

	/**
	 * The one write loop of both document kinds.
	 *
	 * @param callable(string): void           $emit        Receives each piece, in order.
	 * @param Entry[]|\Traversable<int, Entry> $entries     The entries.
	 * @param bool                             $index       True for a sitemap index, false for a urlset.
	 * @param bool                             $images      Whether a urlset declares the image namespace.
	 * @param int                              $max_entries Entries the document may hold.
	 * @param int                              $max_bytes   Bytes the document may hold.
	 * @return array{count: int, bytes: int}
	 * @throws CapacityError            When an entry would take the document over a limit.
	 * @throws InvalidArgumentException When the source is empty or an entry is not acceptable.
	 */
	private static function write_document( callable $emit, iterable $entries, bool $index, bool $images, int $max_entries, int $max_bytes ): array {
		$header   = $index ? self::index_header() : self::urlset_header( $images );
		$footer   = $index ? self::index_footer() : self::urlset_footer();
		$count    = 0;
		$bytes    = strlen( $header ) + strlen( $footer );
		$previous = 0;

		foreach ( $entries as $candidate ) {
			$entry  = self::checked_entry( $candidate, $index, $images, $previous );
			$markup = $index ? self::index_markup( $entry ) : self::url_markup( $entry );
			$size   = strlen( $markup );

			if ( $count + 1 > $max_entries ) {
				$error = $index ? CapacityError::index_entries( $count + 1, $max_entries ) : CapacityError::file_entries( $count + 1, $max_entries );

				throw $error;
			}

			if ( $bytes + $size > $max_bytes ) {
				$error = self::byte_error( $index, 0 === $count, $bytes + $size, $max_bytes );

				throw $error;
			}

			if ( 0 === $count ) {
				$emit( $header );
			}

			$emit( $markup );

			++$count;
			$bytes += $size;

			if ( null !== $entry->id ) {
				$previous = $entry->id;
			}
		}

		if ( 0 === $count ) {
			$error = new InvalidArgumentException( 'A sitemap document needs at least one entry.' );

			throw $error;
		}

		$emit( $footer );

		return array(
			'count' => $count,
			'bytes' => $bytes,
		);
	}

	/**
	 * The error for an entry that takes a document over the byte limit.
	 *
	 * @param bool $index  Whether the document is a sitemap index.
	 * @param bool $first  Whether the entry would be the first of the document.
	 * @param int  $needed Bytes the document would have.
	 * @param int  $limit  Bytes the document may have.
	 */
	private static function byte_error( bool $index, bool $first, int $needed, int $limit ): CapacityError {
		if ( $index ) {
			return CapacityError::index_bytes( $needed, $limit );
		}

		return $first ? CapacityError::entry_too_large( $needed, $limit ) : CapacityError::file_bytes( $needed, $limit );
	}

	/**
	 * Checks what a source yielded before it is measured or emitted.
	 *
	 * @param mixed $candidate What the source yielded.
	 * @param bool  $index     Whether the document is a sitemap index.
	 * @param bool  $images    Whether a urlset declares the image namespace.
	 * @param int   $previous  The id of the last entry with an id, 0 before the first.
	 * @throws InvalidArgumentException When the value is not an Entry, an index entry has images, an entry has images the document does not declare, or the ids are not strictly ascending.
	 */
	private static function checked_entry( mixed $candidate, bool $index, bool $images, int $previous ): Entry {
		if ( ! $candidate instanceof Entry ) {
			throw new InvalidArgumentException( 'A sitemap source must yield Entry values only.' );
		}

		if ( array() !== $candidate->images && ( $index || ! $images ) ) {
			throw new InvalidArgumentException( 'An entry with images needs a urlset that declares the image namespace.' );
		}

		if ( ! $index && null !== $candidate->id && $candidate->id <= $previous ) {
			throw new InvalidArgumentException( 'The entries of a urlset must come in strictly ascending id order.' );
		}

		return $candidate;
	}
}
