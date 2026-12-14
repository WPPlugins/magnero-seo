<?php
/**
 * Puts the xml-stylesheet instruction into a finished sitemap spool.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use LogicException;
use MagneroSEO\Domain\Sitemap\Limits;
use MagneroSEO\Domain\Sitemap\Stylesheet;
use MagneroSEO\Infrastructure\Sitemap\WindowRenderer;
use RuntimeException;
use SplTempFileObject;

/**
 * Copies a finished sitemap document into a new spool with the stylesheet instruction right after its XML declaration, in
 * bounded chunks, without holding the document. The writer, the plans and their measured bytes are not touched: the
 * document was built and checked against its plan before this class sees it, and the instruction is only added to what
 * is sent.
 *
 * The document stays what it was whenever the instruction cannot be added safely: a document that does not start with the exact XML declaration of
 * the writer, a read or a write of a spool that fails, or a result that would be longer than the protocol maximum (Limits::MAX_BYTES, the very
 * bound of the stream) is answered by the original spool, rewound, exactly as it was. Nothing is capped, repaired or emitted partly.
 */
final class StylesheetSpool {

	/**
	 * Bytes read and written at a time.
	 */
	private const CHUNK_BYTES = 8192;

	/**
	 * The document with the instruction after its declaration, rewound, or the original spool, rewound, when the instruction cannot be added.
	 *
	 * @param SplTempFileObject $spool       The finished document.
	 * @param string            $instruction The instruction, its line feed included (Stylesheet::instruction()).
	 * @throws RuntimeException When the original spool cannot be rewound.
	 */
	public static function apply( SplTempFileObject $spool, string $instruction ): SplTempFileObject {
		try {
			$styled = self::copy( $spool, $instruction );
		} catch ( RuntimeException | LogicException ) {
			// The spool is any SplTempFileObject, a subclass included: a read or write of one that fails with a logic exception is the same "cannot add it safely" as a runtime one (nothing else is caught).
			$styled = null;
		}

		if ( null !== $styled ) {
			return $styled;
		}

		$spool->rewind();

		return $spool;
	}

	/**
	 * The copy, or null when the document is not one that takes the instruction.
	 *
	 * @param SplTempFileObject $spool       The finished document.
	 * @param string            $instruction The instruction.
	 * @throws RuntimeException When a spool cannot be read or written.
	 *
	 * @phpstan-throws RuntimeException|LogicException The native methods raise a runtime exception, but the spool is any SplTempFileObject, a subclass included, and its read or write may raise a logic exception; apply() treats both as "cannot add it".
	 */
	private static function copy( SplTempFileObject $spool, string $instruction ): ?SplTempFileObject {
		$spool->rewind();

		if ( Stylesheet::DECLARATION !== $spool->fread( strlen( Stylesheet::DECLARATION ) ) ) {
			return null;
		}

		$styled = new SplTempFileObject( WindowRenderer::SPOOL_MEMORY_BYTES );
		$total  = self::write_all( $styled, Stylesheet::DECLARATION . $instruction );
		$rounds = intdiv( Limits::MAX_BYTES, self::CHUNK_BYTES ) + 2;

		for ( $round = 0; $round < $rounds; ++$round ) {
			$chunk = $spool->fread( self::CHUNK_BYTES );

			if ( false === $chunk || ( '' === $chunk && ! $spool->eof() ) ) {
				return null;
			}

			if ( '' === $chunk ) {
				$styled->rewind();

				return $styled;
			}

			$total += self::write_all( $styled, $chunk );

			if ( $total > Limits::MAX_BYTES ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * Writes one piece to a spool completely.
	 *
	 * @param SplTempFileObject $spool The spool.
	 * @param string            $piece What to write.
	 * @return int The bytes of the piece, all of them written.
	 * @throws RuntimeException When a write fails or writes nothing.
	 */
	private static function write_all( SplTempFileObject $spool, string $piece ): int {
		$remaining = $piece;

		while ( '' !== $remaining ) {
			$written = $spool->fwrite( $remaining );

			if ( false === $written || $written < 1 ) {
				$error = new RuntimeException( 'The sitemap could not be written to its temporary stream.' );

				throw $error;
			}

			$remaining = substr( $remaining, $written );
		}

		return strlen( $piece );
	}
}
