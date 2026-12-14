<?php
/**
 * Turns a stream of image candidates into the image URLs a sitemap entry may list, through the media library port.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Sitemap;

use ArrayIterator;
use InvalidArgumentException;
use Iterator;
use IteratorIterator;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\ImageFacts;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Limits;
use MagneroSEO\Domain\Sitemap\SourceError;

/**
 * Reads the image candidates of one page (its featured image first, then the images of its content) lazily, asks the
 * media library port (ImageCatalog) about them in batches of at most 20, and returns the distinct URLs of the registered
 * images it answered with, in the order they were first accepted, until the caller's target is reached.
 *
 * Candidates: an array with a string url and a whole number id of at least 0, in the order the caller wants them listed.
 * There is no post, no HTML and no WordPress here: the caller (the adapter that read the page) builds the candidates. A
 * candidate that is not that shape is the caller's mistake and raises an InvalidArgumentException with a fixed text; it is
 * checked when it is read, and nothing is cast or repaired. A candidate with a URL is asked about only when the URL is
 * exactly what the sitemap protocol takes as a location (Entry::accept(): absolute http(s), no credentials, valid UTF-8,
 * XML characters only, shorter than 2,048 characters); one that is not is skipped, never trimmed or corrected. A candidate
 * with an empty URL is the featured image: it is asked about when its id is positive and skipped when it is 0.
 *
 * Answers: the catalog is given the candidates as a list (keys 0 to n-1) and must answer with exactly the same keys, each
 * an ImageFacts. Anything else (a missing key, an extra key, a value of another type) is a SourceError with the reason
 * query_failed, before any answer of that batch is used: a catalog that answers badly is never half believed and no image
 * is dropped quietly. What the catalog throws reaches the caller as it was thrown and is not retried. An answer with a
 * reason is a rejection and is skipped. An answer without one is facts, and its URL becomes accepted only when it passes
 * Entry::accept() as well. Whether that image is registered media, public, on a host of the site or an approved CDN is for
 * the catalog; this class is no proof that an image may be shown to the public. It applies no rule of the social image
 * policy: no minimum size, no list of types, no limit of the content and no size of a body belong here, and a small image
 * the catalog reports as a registered one is accepted.
 *
 * Target: $max is how many distinct URLs the caller wants at most, from 0 to Limits::MAX_IMAGES (1,000). It is a choice of
 * the caller (the sitemap lists no more images for one page than that), not a capacity of the adapter, and the result is
 * cut at it without a word: that is the documented preference, not a silent loss of what the catalog could give. It is not
 * a limit on the candidates that are looked at either: rejected, private or invalid candidates before it do not use it up,
 * and the walk goes on until the target is filled or the candidates end. The same URL from the featured image and from
 * the content (or from two batches) is one URL and takes one place.
 *
 * Laziness and memory: the candidates are read one at a time, and only as far as the next batch needs; the item after the
 * one that completes a batch is not started, and when the target is full nothing more is read and the catalog is not asked
 * again. The most that is read ahead is the batch that is being filled (up to 20 candidates); a target of 0 reads nothing.
 * What is kept: at most 20 candidates, their answers, and the accepted URLs with the set of those already seen (at most
 * 1,000). No list of the candidates, of the rejected URLs or of the answers and no cache is kept, and every call of
 * resolve() starts from nothing. It reads no global, no setting and no clock, and sends nothing.
 */
final class ImageResolver {

	/**
	 * The fixed text of the refusal of a target outside 0 to 1,000.
	 */
	private const INVALID_TARGET = 'The image target must be a whole number from 0 to 1000.';

	/**
	 * The fixed text of the refusal of a candidate of the wrong shape; it holds nothing of the candidate.
	 */
	private const INVALID_CANDIDATE = 'An image candidate must be an array with a string url and a whole number id of at least 0.';

	/**
	 * Creates the resolver.
	 *
	 * @param ImageCatalog $catalog The media library port; it owns every lookup and every decision about the media.
	 */
	public function __construct( private readonly ImageCatalog $catalog ) {
	}

	/**
	 * The distinct image URLs of the candidates, at most $max of them, in the order they were first accepted.
	 *
	 * @param array<int, mixed>|\Traversable<int, mixed> $candidates Image candidates in listing order: arrays with a string "url" (empty for a featured image) and a whole number "id" of at least 0; a lazy generator is fine.
	 * @param int                                        $max        The most URLs wanted, 0 to Limits::MAX_IMAGES; with 0 nothing is read and nothing is asked.
	 * @return string[] The accepted URLs as a list, empty when there are none.
	 * @throws InvalidArgumentException When $max is outside 0 to 1000 (before anything is read), or a candidate that is read is not an array with a string url and a whole number id of at least 0.
	 * @throws SourceError              With the reason query_failed when an answer of the catalog is not exactly one ImageFacts for each candidate that was asked about. Whatever the catalog throws reaches the caller as it was thrown.
	 */
	public function resolve( iterable $candidates, int $max ): array {
		if ( $max < 0 || $max > Limits::MAX_IMAGES ) {
			$error = new InvalidArgumentException( self::INVALID_TARGET );

			throw $error;
		}

		$accepted = array();

		if ( 0 === $max ) {
			return $accepted;
		}

		$cursor    = self::cursor( $candidates );
		$started   = false;
		$exhausted = false;
		$seen      = array();

		while ( ! $exhausted ) {
			$batch = self::collect( $cursor, $started, $exhausted );

			if ( array() === $batch ) {
				break;
			}

			foreach ( $this->facts( $batch ) as $facts ) {
				$url = self::usable( $facts );

				if ( null === $url || isset( $seen[ $url ] ) ) {
					continue;
				}

				$seen[ $url ] = true;
				$accepted[]   = $url;

				if ( count( $accepted ) >= $max ) {
					return $accepted;
				}
			}
		}

		return $accepted;
	}

	/**
	 * The candidates as an iterator that is advanced by hand, so that reading can stop between two candidates.
	 *
	 * @param array<int, mixed>|\Traversable<int, mixed> $candidates The candidates as the caller gave them.
	 * @return Iterator<int, mixed>
	 */
	private static function cursor( iterable $candidates ): Iterator {
		if ( $candidates instanceof Iterator ) {
			return $candidates;
		}

		return new IteratorIterator( is_array( $candidates ) ? new ArrayIterator( $candidates ) : $candidates );
	}

	/**
	 * Reads candidates until the batch has 20 that are worth asking about or the candidates end. The iterator is only
	 * advanced when another candidate is wanted, so the item after the last one that was needed is never started.
	 *
	 * @param Iterator $cursor     The candidates.
	 * @param bool     &$started   Whether the iterator was started (rewound) by an earlier batch of this call.
	 * @param bool     &$exhausted Set to true when the candidates have ended.
	 * @phpstan-param Iterator<int, mixed> $cursor
	 * @return array<int, array{url: string, id: int}> The candidates to ask about, as a list with the keys 0 to n-1; empty when there are none.
	 * @throws InvalidArgumentException When a candidate that is read is not an array with a string url and a whole number id of at least 0.
	 */
	private static function collect( Iterator $cursor, bool &$started, bool &$exhausted ): array {
		$batch = array();
		$size  = 0;

		while ( $size < ImageCatalog::MAX_CANDIDATES ) {
			if ( $started ) {
				$cursor->next();
			} else {
				$cursor->rewind();

				$started = true;
			}

			if ( ! $cursor->valid() ) {
				$exhausted = true;

				break;
			}

			$candidate = self::checked( $cursor->current() );

			if ( self::skippable( $candidate ) ) {
				continue;
			}

			$batch[] = $candidate;

			++$size;
		}

		return $batch;
	}

	/**
	 * Checks the shape of one candidate and returns it with the two keys the catalog is given, nothing else.
	 *
	 * @param mixed $candidate What the caller yielded.
	 * @return array{url: string, id: int}
	 * @throws InvalidArgumentException When it is not an array with a string url and a whole number id of at least 0.
	 */
	private static function checked( mixed $candidate ): array {
		if ( ! is_array( $candidate ) || ! is_string( $candidate['url'] ?? null ) || ! is_int( $candidate['id'] ?? null ) || $candidate['id'] < 0 ) {
			$error = new InvalidArgumentException( self::INVALID_CANDIDATE );

			throw $error;
		}

		return array(
			'url' => $candidate['url'],
			'id'  => $candidate['id'],
		);
	}

	/**
	 * Whether a candidate is passed over without a question to the catalog: a featured image without an id, and a URL
	 * that is not a location the sitemap protocol takes exactly as it is written.
	 *
	 * @param array{url: string, id: int} $candidate A checked candidate.
	 */
	private static function skippable( array $candidate ): bool {
		if ( '' === $candidate['url'] ) {
			return 0 === $candidate['id'];
		}

		return is_string( Entry::accept( null, $candidate['url'] ) );
	}

	/**
	 * Asks the catalog about a batch and returns its answers in the order of the batch, after checking that the answer has
	 * exactly the keys that were asked and an ImageFacts for each, so that nothing is used of a batch that was answered badly.
	 *
	 * @param array<int, array{url: string, id: int}> $batch The candidates, a list with the keys 0 to n-1, at most 20.
	 * @return ImageFacts[] One answer per candidate, in the order of the batch.
	 * @throws SourceError With the reason query_failed when the answer is not exactly one ImageFacts for each key asked.
	 */
	private function facts( array $batch ): array {
		$answers = $this->catalog->inspect( $batch );
		$valid   = count( $answers ) === count( $batch );
		$facts   = array();

		foreach ( array_keys( $batch ) as $key ) {
			$answer = $answers[ $key ] ?? null;

			if ( ! $answer instanceof ImageFacts ) {
				$valid = false;

				break;
			}

			$facts[] = $answer;
		}

		if ( ! $valid ) {
			$error = SourceError::query_failed();

			throw $error;
		}

		return $facts;
	}

	/**
	 * The URL of an answer when it is facts whose URL the sitemap protocol takes, null for a rejection and for a URL that
	 * it does not take. Nothing else about the image is judged here.
	 *
	 * @param ImageFacts $facts One answer of the catalog.
	 */
	private static function usable( ImageFacts $facts ): ?string {
		if ( $facts->is_rejected() ) {
			return null;
		}

		return is_string( Entry::accept( null, $facts->url ) ) ? null : $facts->url;
	}
}
