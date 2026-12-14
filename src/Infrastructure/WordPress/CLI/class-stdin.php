<?php
/**
 * The one way a command takes a file in: the standard input, with a cap and one total deadline.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;

/**
 * A payload (a CSV file or a settings file) is taken from the standard input, with --input=- and nothing else: never a path of the server, never an address, never a command.
 * It is read in small pieces, and at most the cap plus one byte is read, so that a payload over the cap is found without keeping it; it is then refused as a whole, never cut.
 *
 * THE DEADLINE. The whole read has ONE deadline of TIMEOUT seconds on the monotonic clock (hrtime), made when the read starts and never moved by a piece that arrives: a writer that
 * sends a byte every second cannot keep the read alive past it. PHP's own stream timeout is NOT used and is not trusted: the stdio wrapper of PHP 8.3 (main/streams/plain_wrapper.c)
 * has no read timeout option (setting one is "not implemented") and reports timed_out as false, so a blocking read of a pipe that stays open would wait for ever. Instead:
 *
 *  - A regular file (a redirect such as "< seo.csv") never waits for a writer: it is read in pieces with the deadline checked between them, and its mode is not touched.
 *  - Anything else that can be waited on (a pipe, a character device such as /dev/null) is put in non-blocking mode (checked: if PHP cannot, the read is refused), and every piece
 *    is preceded by stream_select() with only the time left to the deadline, so there is no busy loop and no wait beyond it. A select that fails is tried again at most three times
 *    (a signal can interrupt it), then the read is refused. The original blocking mode is restored in a finally block (and a restore that fails refuses the read); the stream is
 *    never closed, it is the caller's.
 *  - End of input is told from a deadline by the end-of-file flag of the stream: only a stream that reached its end gives bytes. A read that stops for any other reason (deadline, error,
 *    unsupported stream) gives NO bytes, so a partial payload never reaches a parser or a write.
 *  - The warnings PHP raises for a failed select or read are swallowed for the length of the one call and restored in finally, so a raw warning never lands in the one-document output.
 *
 * Platform limits, stated and not worked around: on Windows PHP cannot wait on a pipe or the console (stream_select works only for sockets there), so only a regular file redirected to
 * the input is accepted and a pipe is refused with "input_unsupported_platform". A terminal is always refused (the command never waits for a person to type). The code words of a
 * refusal are fixed: no_input_stream, input_is_terminal, input_unsupported_platform (the platform cannot wait on this kind of input), input_nonblocking_failed (PHP could not put the
 * stream in non-blocking mode), input_select_failed (the wait failed after its retries), input_read_failed (a read failed), input_mode_not_restored (the original blocking mode could not
 * be put back), input_timeout, input_empty and input_too_large. What is read is only bytes: the shared validators of the product (the CSV reader, the settings file reader) parse
 * and bound them, inside the facade.
 */
final class Stdin {

	/**
	 * The most seconds a whole read of the input may take, from its start.
	 */
	public const TIMEOUT = 30;

	/**
	 * The most bytes one piece of the input is read in.
	 */
	private const CHUNK = 65536;

	/**
	 * A nanosecond count in a second, and the mask and the value of a regular file in the mode of a stat (S_IFMT and S_IFREG).
	 */
	private const NANOSECONDS = 1000000000;
	private const TYPE_MASK   = 0xF000;
	private const REGULAR     = 0x8000;

	/**
	 * How many times a select that failed is tried again.
	 */
	private const SELECT_RETRIES = 3;

	/**
	 * Creates the reader.
	 *
	 * @param Closure|null $reader  Reads at most the given number of bytes and gives the array of read() or null when there is no input stream; the standard input when null.
	 * @param mixed        $stream  The stream to read instead of the standard input (a harness hands one in); the standard input when it is not a resource.
	 * @param int          $timeout The seconds of the total deadline.
	 *
	 * @phpstan-param (Closure(int): ?array{ok: bool, bytes: string, code: string})|null $reader
	 */
	public function __construct( private readonly ?Closure $reader = null, private readonly mixed $stream = null, private readonly int $timeout = self::TIMEOUT ) {
	}

	/**
	 * Reads the payload.
	 *
	 * @param int $max The most bytes a payload may have.
	 * @return array{ok: bool, bytes: string, code: string} The bytes, or a code word (see the class comment).
	 */
	public function read( int $max ): array {
		$read = null === $this->reader ? $this->from_stream( $max + 1 ) : ( $this->reader )( $max + 1 );

		if ( null === $read ) {
			return $this->refused( 'no_input_stream' );
		}

		if ( ! $read['ok'] ) {
			return $read;
		}

		if ( '' === $read['bytes'] ) {
			return $this->refused( 'input_empty' );
		}

		if ( strlen( $read['bytes'] ) > $max ) {
			return $this->refused( 'input_too_large' );
		}

		return $read;
	}

	/**
	 * Reads at most a number of bytes of the standard input (or of the stream that was handed in), under the one deadline.
	 *
	 * @param int $limit The most bytes.
	 * @return array{ok: bool, bytes: string, code: string}|null Null when there is no input stream.
	 */
	private function from_stream( int $limit ): ?array {
		$stream = is_resource( $this->stream ) ? $this->stream : ( defined( 'STDIN' ) ? constant( 'STDIN' ) : null );

		if ( ! is_resource( $stream ) ) {
			return null;
		}

		if ( stream_isatty( $stream ) ) {
			return $this->refused( 'input_is_terminal' );
		}

		$regular = self::is_regular_file( $stream );

		if ( ! $regular && 'Windows' === PHP_OS_FAMILY ) {
			return $this->refused( 'input_unsupported_platform' );
		}

		$meta     = stream_get_meta_data( $stream );
		$blocking = true === $meta['blocked'];
		$changed  = false;
		$restored = true;
		$result   = $this->refused( 'input_read_failed' );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises for a select or a read that fails (a signal, a closed descriptor), for the length of one call and restored in finally: the warning would reach the output of a command that must print one document.
		set_error_handler( static fn (): bool => true );

		try {
			if ( ! $regular ) {
				if ( true !== stream_set_blocking( $stream, false ) ) {
					return $this->refused( 'input_nonblocking_failed' );
				}

				$changed = true;
			}

			$result = $this->collect( $stream, $limit, ! $regular );
		} finally {
			if ( $changed ) {
				$restored = true === stream_set_blocking( $stream, $blocking );
			}

			restore_error_handler();
		}

		return $restored ? $result : $this->refused( 'input_mode_not_restored' );
	}

	/**
	 * Reads pieces until the end of the input, the limit or the deadline, whichever comes first. Only a stream that reached its end (or the limit) gives bytes.
	 *
	 * @param mixed $stream The stream.
	 * @param int   $limit  The most bytes.
	 * @param bool  $wait   Whether to wait for the stream to be readable before every piece (a pipe or a device); a regular file never waits.
	 * @return array{ok: bool, bytes: string, code: string}
	 */
	private function collect( mixed $stream, int $limit, bool $wait ): array {
		$deadline = hrtime( true ) + $this->timeout * self::NANOSECONDS;
		$bytes    = '';
		$size     = 0;
		$failures = 0;

		while ( $size < $limit ) {
			$remaining = (int) ( $deadline - hrtime( true ) );

			if ( $remaining <= 0 ) {
				return $this->refused( 'input_timeout' );
			}

			if ( $wait ) {
				$ready = $this->ready( $stream, $remaining );

				if ( null === $ready ) {
					++$failures;

					if ( $failures > self::SELECT_RETRIES ) {
						return $this->refused( 'input_select_failed' );
					}

					continue;
				}

				if ( 0 === $ready ) {
					continue;
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The stream is the standard input of the command line process (or a stream handed in by a harness), not a file of the site: WP_Filesystem works on site files by path and cannot read a process stream. The read is bounded by the cap and by the one deadline above.
			$piece = fread( $stream, min( self::CHUNK, $limit - $size ) );

			if ( false === $piece ) {
				return $this->refused( 'input_read_failed' );
			}

			$bytes .= $piece;
			$size  += strlen( $piece );

			if ( feof( $stream ) ) {
				break;
			}

			if ( '' === $piece ) {
				usleep( 1000 );
			}
		}

		return array(
			'ok'    => true,
			'bytes' => $bytes,
			'code'  => '',
		);
	}

	/**
	 * Waits until the stream can be read or the time left is over.
	 *
	 * @param mixed $stream    The stream.
	 * @param int   $remaining The nanoseconds left to the deadline (more than 0).
	 * @return int|null How many streams are readable (0 when the time ran out), null when the select failed.
	 */
	private function ready( mixed $stream, int $remaining ): ?int {
		$read   = array( $stream );
		$write  = null;
		$except = null;
		$count  = stream_select( $read, $write, $except, intdiv( $remaining, self::NANOSECONDS ), intdiv( $remaining % self::NANOSECONDS, 1000 ) );

		return false === $count ? null : $count;
	}

	/**
	 * Whether the stream is a regular file (a redirect of a file to the input), which can be read without waiting for a writer.
	 *
	 * @param mixed $stream The stream.
	 */
	private static function is_regular_file( mixed $stream ): bool {
		$stat = fstat( $stream );

		return is_array( $stat ) && self::REGULAR === ( ( (int) ( $stat['mode'] ?? 0 ) ) & self::TYPE_MASK );
	}

	/**
	 * A refusal.
	 *
	 * @param string $code The code word.
	 * @return array{ok: bool, bytes: string, code: string}
	 */
	private function refused( string $code ): array {
		return array(
			'ok'    => false,
			'bytes' => '',
			'code'  => $code,
		);
	}
}
