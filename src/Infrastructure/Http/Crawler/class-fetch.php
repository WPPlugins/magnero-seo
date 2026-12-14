<?php
/**
 * One request of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\Target;

/**
 * An outgoing request as plain data: HEAD or GET of one strictly parsed address (Target), with a cap on the body that is read and a wait that is cut to
 * what is left of the run. There is no body to send, no header of the caller (the transport sends the fixed ones: the product's user agent and an Accept),
 * no credential, no cookie and no Referer. Nothing here sends anything or judges the address: the fetcher does.
 *
 * The three first named constructors are the only requests the checker makes: the status check (HEAD, no body at all), its GET fallback for a server that does
 * not support HEAD (the body is read only up to a small cap and never kept) and the robots file (GET, up to the parser's capacity). The diagnostics of the site (a served
 * page and a sitemap file of the same site) add the last two, page() and document(), which only they use.
 */
final class Fetch {

	public const HEAD = 'HEAD';
	public const GET  = 'GET';

	/**
	 * Largest body of the two document requests of the diagnostics (a sitemap file): 4 MiB, decompressed. Every other request keeps its own cap.
	 */
	public const DOCUMENT_BYTES = 4194304;

	/**
	 * Seconds to wait, from 1 to Limits::REQUEST_TIMEOUT.
	 *
	 * @var int
	 */
	public readonly int $timeout;

	/**
	 * Largest body that is read, in bytes: 0 for HEAD, at most Limits::ROBOTS_BYTES (at most DOCUMENT_BYTES for a request made with document()).
	 *
	 * @var int
	 */
	public readonly int $max_bytes;

	/**
	 * Creates the request.
	 *
	 * @param string $method    HEAD or GET.
	 * @param Target $target    The address.
	 * @param int    $max_bytes Largest body to read.
	 * @param int    $timeout   Seconds to wait.
	 * @param string $accept    The Accept header.
	 * @param bool   $robots    Whether this is the request for a robots file.
	 * @param bool   $document  Whether the body may be as large as DOCUMENT_BYTES instead of Limits::ROBOTS_BYTES (only the document() request sets it; it is closed: nothing else widens the cap).
	 */
	public function __construct(
		public readonly string $method,
		public readonly Target $target,
		int $max_bytes,
		int $timeout,
		public readonly string $accept = '*/*',
		public readonly bool $robots = false,
		bool $document = false,
	) {
		$this->timeout   = max( 1, min( Limits::REQUEST_TIMEOUT, $timeout ) );
		$this->max_bytes = self::HEAD === $method ? 0 : max( 0, min( $document ? self::DOCUMENT_BYTES : Limits::ROBOTS_BYTES, $max_bytes ) );
	}

	/**
	 * The status check: HEAD, no body.
	 *
	 * @param Target $target  The address.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function head( Target $target, int $timeout ): self {
		return new self( self::HEAD, $target, 0, $timeout, 'text/html,application/xhtml+xml,*/*;q=0.8' );
	}

	/**
	 * The GET fallback of the status check: the body is read up to Limits::STATUS_BODY_BYTES and thrown away.
	 *
	 * @param Target $target  The address.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function status_get( Target $target, int $timeout ): self {
		return new self( self::GET, $target, Limits::STATUS_BODY_BYTES, $timeout, 'text/html,application/xhtml+xml,*/*;q=0.8' );
	}

	/**
	 * The request for a robots file: GET, up to the capacity of the parser plus one byte (so a file that is too large is noticed).
	 *
	 * @param Target $target  The address of the file.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function robots( Target $target, int $timeout ): self {
		return new self( self::GET, $target, Limits::ROBOTS_BYTES, $timeout, 'text/plain,*/*;q=0.1', true );
	}

	/**
	 * The request for one HTML page of the site (the diagnostics): GET, up to the bound of the page reader (Limits::ROBOTS_BYTES, 512 KiB, decompressed), so that a page that is
	 * too large is noticed (the body is cut and marked). The two allowlisted response headers (X-Robots-Tag and Link) come back with the answer.
	 *
	 * @param Target $target  The address of the page.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function page( Target $target, int $timeout ): self {
		return new self( self::GET, $target, Limits::ROBOTS_BYTES, $timeout, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1' );
	}

	/**
	 * The request for one XML document of the site (a sitemap file, for the diagnostics): GET, up to DOCUMENT_BYTES (4 MiB, decompressed); a larger file is cut and marked.
	 *
	 * @param Target $target  The address of the file.
	 * @param int    $timeout Seconds to wait.
	 */
	public static function document( Target $target, int $timeout ): self {
		return new self( self::GET, $target, self::DOCUMENT_BYTES, $timeout, 'application/xml,text/xml;q=0.9,*/*;q=0.1', false, true );
	}
}
