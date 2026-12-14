<?php
/**
 * The previews and the samples of the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

use MagneroSEO\Domain\AI\Document;
use MagneroSEO\Domain\AI\Models;
use MagneroSEO\Domain\AI\Shape;
use MagneroSEO\Domain\Portability\Canon;

/**
 * The versioned document that keeps what the brand sampling goes through, as plain data, in one row:
 *
 *  - A PREVIEW is the state before the prompt has left the site: who asked, which prompt (its number), the digest of the exact payload (both request bodies), the worst-case ceiling of the tokens and an expiry
 *    (Limits::PREVIEW_TTL). It holds no text of a prompt (the payload is made again from the settings when it is shown or run). One consent pays for ONE call: running a preview SPENDS it (compare-and-swap, with the word
 *    "running" until the call ends), whatever the call ends in, so a consent can never pay for a second call or a retry.
 *  - A SAMPLE is what one call produced: the prompt as it was sent (a copy of the text), the model, the version of the sampling prompts, the usage the answer reported, the ledger call it was paid from, the answer as plain
 *    text cut at Limits::ANSWER_CHARS (and whether it was cut), how many times each brand word occurs in it and the addresses it named (as text, unverified, never fetched). It is kept for the days of the settings and
 *    for at most Limits::SAMPLES_MAX samples; what is older, or beyond that, is dropped (the oldest first).
 *
 * The document is bounded in its count and in its bytes (Limits::SAMPLES_BYTES); when it is full the oldest spent previews, then the oldest samples, are dropped, and a preview that still waits is never dropped to make
 * room. The numbers come from one counter. What is past its time is also HIDDEN by live(), the view every read of the facade uses with the clock and the days of the settings as they are now, so that no sample past its
 * days is listed or shown just because nothing swept it yet; swept() is what removes it from the row, and it is called on purpose (by the next preview, or by the cleanup of the facade).
 *
 * Stored form, in this order: version, revision, next_id, previews, rows.
 *
 * @phpstan-type Preview array{id: int, user: int, prompt: int, digest: string, ceiling: int, at: int, ex: int, state: string, sample: int, word: string}
 * @phpstan-type Found list<array{brand: string, count: int}>
 * @phpstan-type Row array{id: int, at: int, user: int, prompt: int, text: string, model: string, version: string, usage: array{input: int, output: int, call: int}, answer: string, cut: bool, mentions: Found, urls: list<string>}
 */
final class Samples implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The states of a preview.
	 */
	public const OPEN     = 'open';
	public const SPENT    = 'spent';
	public const PREVIEWS = array( self::OPEN, self::SPENT );

	/**
	 * The keys of a preview and of a sample, in the order they are stored.
	 */
	private const PREVIEW_KEYS = array( 'id', 'user', 'prompt', 'digest', 'ceiling', 'at', 'ex', 'state', 'sample', 'word' );
	private const ROW_KEYS     = array( 'id', 'at', 'user', 'prompt', 'text', 'model', 'version', 'usage', 'answer', 'cut', 'mentions', 'urls' );

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int   $revision The revision.
	 * @param int   $next_id  The number the next row gets.
	 * @param array $previews The previews, oldest first.
	 * @param array $rows     The samples, oldest first.
	 *
	 * @phpstan-param list<Preview> $previews
	 * @phpstan-param list<Row> $rows
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next_id,
		private readonly array $previews,
		private readonly array $rows,
	) {
	}

	/**
	 * The document of a site that has no row yet.
	 */
	public static function defaults(): self {
		return new self( 0, 1, array(), array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next_id', 'previews', 'rows' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_id'], 1, 2147483647 ) || ! Shape::list_of( $document['previews'], Limits::PREVIEWS_MAX ) || ! Shape::list_of( $document['rows'], Limits::SAMPLES_MAX ) ) {
			return null;
		}

		$previews = array();
		$rows     = array();
		$ids      = array();

		foreach ( $document['previews'] as $row ) {
			$read = self::read_preview( $row, $document['next_id'] );

			if ( null === $read || isset( $ids[ $read['id'] ] ) ) {
				return null;
			}

			$ids[ $read['id'] ] = true;
			$previews[]         = $read;
		}

		foreach ( $document['rows'] as $row ) {
			$read = self::read_row( $row, $document['next_id'] );

			if ( null === $read || isset( $ids[ $read['id'] ] ) ) {
				return null;
			}

			$ids[ $read['id'] ] = true;
			$rows[]             = $read;
		}

		return new self( $document['revision'], $document['next_id'], $previews, $rows );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next_id'  => $this->next_id,
			'previews' => $this->previews,
			'rows'     => $this->rows,
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The previews, oldest first.
	 *
	 * @return list<Preview>
	 */
	public function previews(): array {
		return $this->previews;
	}

	/**
	 * The samples, oldest first.
	 *
	 * @return list<Row>
	 */
	public function rows(): array {
		return $this->rows;
	}

	/**
	 * One preview, null when there is none with the number.
	 *
	 * @param int $id The number.
	 * @return Preview|null
	 */
	public function preview( int $id ): ?array {
		foreach ( $this->previews as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * One sample, null when there is none with the number.
	 *
	 * @param int $id The number.
	 * @return Row|null
	 */
	public function sample( int $id ): ?array {
		foreach ( $this->rows as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The document without what is past its time: the previews that expired and the samples older than the days of the settings. The same document when there is nothing to drop; otherwise the next revision, to be written.
	 *
	 * @param int $now  The Unix time.
	 * @param int $days The days a sample is kept.
	 */
	public function swept( int $now, int $days ): self {
		$kept = $this->kept( $now, $days );

		if ( count( $kept['previews'] ) === count( $this->previews ) && count( $kept['rows'] ) === count( $this->rows ) ) {
			return $this;
		}

		return new self( $this->revision + 1, $this->next_id, $kept['previews'], $kept['rows'] );
	}

	/**
	 * The document as every READ sees it: without what is past its time at this moment, by the same rule as swept() (same boundary, same exemption of a running preview), but with the revision of what is stored, because it
	 * is a view and is never written. The same document when nothing is past its time.
	 *
	 * @param int $now  The Unix time (the clock of the caller).
	 * @param int $days The days a sample is kept (the settings as they are now).
	 */
	public function live( int $now, int $days ): self {
		$kept = $this->kept( $now, $days );

		if ( count( $kept['previews'] ) === count( $this->previews ) && count( $kept['rows'] ) === count( $this->rows ) ) {
			return $this;
		}

		return new self( $this->revision, $this->next_id, $kept['previews'], $kept['rows'] );
	}

	/**
	 * What is not past its time: the one rule of swept() and of live(). A sample is kept while it was taken later than "days" days ago; a preview while it has not expired, and a preview whose call is running outlives its expiry
	 * by a grace of a few minutes (the call ends by writing its outcome on it).
	 *
	 * @param int $now  The Unix time.
	 * @param int $days The days a sample is kept.
	 * @return array{previews: list<Preview>, rows: list<Row>}
	 */
	private function kept( int $now, int $days ): array {
		$limit = $now - $days * 86400;

		return array(
			'previews' => array_values( array_filter( $this->previews, static fn ( array $row ): bool => $row['ex'] > $now || ( self::SPENT === $row['state'] && 'running' === $row['word'] && $row['ex'] + Limits::RUN_GRACE > $now ) ) ),
			'rows'     => array_values( array_filter( $this->rows, static fn ( array $row ): bool => $row['at'] > $limit ) ),
		);
	}

	/**
	 * The document without one sample. Null when there is none with the number.
	 *
	 * @param int $id The number.
	 */
	public function without_sample( int $id ): ?self {
		if ( null === $this->sample( $id ) ) {
			return null;
		}

		return new self( $this->revision + 1, $this->next_id, $this->previews, array_values( array_filter( $this->rows, static fn ( array $row ): bool => $row['id'] !== $id ) ) );
	}

	/**
	 * The document without any sample and without any preview that is not running. The same document when there is nothing to drop.
	 */
	public function cleared(): self {
		$previews = array_values( array_filter( $this->previews, static fn ( array $row ): bool => self::SPENT === $row['state'] && 'running' === $row['word'] ) );

		if ( array() === $this->rows && count( $previews ) === count( $this->previews ) ) {
			return $this;
		}

		return new self( $this->revision + 1, $this->next_id, $previews, array() );
	}

	/**
	 * The document with a new preview, which gets the next number. "invalid" when it is not a preview, "full" when the document cannot take it.
	 *
	 * @param int    $user    The person who asked.
	 * @param int    $prompt  The number of the prompt.
	 * @param string $digest  The digest of the payload.
	 * @param int    $ceiling The worst-case tokens of the call.
	 * @param int    $now     The Unix time.
	 * @return array{doc: self, id: int}|string
	 */
	public function with_preview( int $user, int $prompt, string $digest, int $ceiling, int $now ): array|string {
		$row = array(
			'id'      => $this->next_id,
			'user'    => $user,
			'prompt'  => $prompt,
			'digest'  => $digest,
			'ceiling' => $ceiling,
			'at'      => $now,
			'ex'      => $now + Limits::PREVIEW_TTL,
			'state'   => self::OPEN,
			'sample'  => 0,
			'word'    => '',
		);

		if ( null === self::read_preview( $row, $this->next_id + 1 ) ) {
			return 'invalid';
		}

		$base = new self( $this->revision + 1, $this->next_id + 1, array_merge( $this->previews, array( $row ) ), $this->rows );
		$fit  = $base->fitted( $row['id'] );

		return null === $fit ? 'full' : array(
			'doc' => $fit,
			'id'  => $row['id'],
		);
	}

	/**
	 * The document with an open preview that has not expired, and that was made by this person, spent (the word "running" until the call ends). Null when there is no such preview.
	 *
	 * @param int $id   The preview.
	 * @param int $user The person who consents (the one who asked).
	 * @param int $now  The Unix time.
	 */
	public function with_claim( int $id, int $user, int $now ): ?self {
		$row = $this->preview( $id );

		if ( null === $row || self::OPEN !== $row['state'] || $row['user'] !== $user || $row['ex'] <= $now ) {
			return null;
		}

		$row['state'] = self::SPENT;
		$row['word']  = 'running';

		return $this->with_preview_row( $row );
	}

	/**
	 * The document with the end of a call written on a running preview: the sample it made (null for none) and the fixed word of what happened (empty when a sample was made). Null when the preview is not running.
	 *
	 * @param int        $id     The preview.
	 * @param array|null $sample The sample as made by sample_row(), null for none.
	 * @param string     $word   A fixed word, empty when a sample was made.
	 *
	 * @phpstan-param Row|null $sample
	 */
	public function with_result( int $id, ?array $sample, string $word ): ?self {
		$row = $this->preview( $id );

		if ( null === $row || self::SPENT !== $row['state'] || 'running' !== $row['word'] || ( null === $sample ) === ( '' === $word ) || ( '' !== $word && ! Shape::token( $word, 40 ) ) ) {
			return null;
		}

		$rows    = $this->rows;
		$next_id = $this->next_id;

		if ( null !== $sample ) {
			$sample['id']  = $this->next_id;
			$row['sample'] = $this->next_id;
			$rows[]        = $sample;
			$next_id       = $this->next_id + 1;

			if ( null === self::read_row( $sample, $next_id ) ) {
				return null;
			}
		}

		$row['word'] = $word;

		$previews = $this->previews;

		foreach ( $previews as $at => $found ) {
			if ( $found['id'] === $id ) {
				$previews[ $at ] = $row;
			}
		}

		$base = new self( $this->revision + 1, $next_id, $previews, $rows );

		return $base->fitted( 0 );
	}

	/**
	 * A sample row from what a call produced; the number is given when the row is added.
	 *
	 * @param int    $user   The person who consented.
	 * @param int    $prompt The number of the prompt.
	 * @param string $text   The prompt as it was sent.
	 * @param string $model  The model.
	 * @param int    $input  The input tokens the answer reported.
	 * @param int    $output The output tokens the answer reported.
	 * @param int    $call   The call of the ledger it was paid from.
	 * @param string $answer The answer as plain text, already cut.
	 * @param bool   $cut    Whether the answer was cut.
	 * @param array  $found  The brand occurrences.
	 * @param array  $urls   The addresses the answer named.
	 * @param int    $now    The Unix time.
	 * @return Row
	 *
	 * @phpstan-param Found $found
	 * @phpstan-param list<string> $urls
	 */
	public static function sample_row( int $user, int $prompt, string $text, string $model, int $input, int $output, int $call, string $answer, bool $cut, array $found, array $urls, int $now ): array {
		return array(
			'id'       => 0,
			'at'       => $now,
			'user'     => $user,
			'prompt'   => $prompt,
			'text'     => $text,
			'model'    => $model,
			'version'  => SampleLabel::VERSION,
			'usage'    => array(
				'input'  => $input,
				'output' => $output,
				'call'   => $call,
			),
			'answer'   => $answer,
			'cut'      => $cut,
			'mentions' => $found,
			'urls'     => $urls,
		);
	}

	/**
	 * The document with one preview replaced (the revision grows by one).
	 *
	 * @param array $row The new row.
	 *
	 * @phpstan-param Preview $row
	 */
	private function with_preview_row( array $row ): self {
		$previews = $this->previews;

		foreach ( $previews as $at => $found ) {
			if ( $found['id'] === $row['id'] ) {
				$previews[ $at ] = $row;
			}
		}

		return new self( $this->revision + 1, $this->next_id, $previews, $this->rows );
	}

	/**
	 * The document made to fit its bounds by dropping what nothing waits for, keeping the preview that was just added (0 for none); null when it cannot be made to fit.
	 *
	 * @param int $keep The number of the preview that has to stay.
	 */
	private function fitted( int $keep ): ?self {
		$doc = $this;

		for ( $guard = 0; $guard < 200; ++$guard ) {
			$text = Canon::encode( $doc->to_array() );

			if ( count( $doc->previews ) <= Limits::PREVIEWS_MAX && count( $doc->rows ) <= Limits::SAMPLES_MAX && null !== $text && strlen( $text ) <= Limits::SAMPLES_BYTES ) {
				return $doc;
			}

			$next = $doc->dropped( $keep );

			if ( null === $next ) {
				return null;
			}

			$doc = $next;
		}

		return null;
	}

	/**
	 * The document without its first droppable row, null when there is none: a spent preview first, then the oldest sample.
	 *
	 * @param int $keep The number of the preview that has to stay.
	 */
	private function dropped( int $keep ): ?self {
		foreach ( $this->previews as $at => $row ) {
			if ( self::SPENT === $row['state'] && 'running' !== $row['word'] && $row['id'] !== $keep ) {
				$previews = $this->previews;

				unset( $previews[ $at ] );

				return new self( $this->revision, $this->next_id, array_values( $previews ), $this->rows );
			}
		}

		if ( array() !== $this->rows ) {
			return new self( $this->revision, $this->next_id, $this->previews, array_slice( $this->rows, 1 ) );
		}

		return null;
	}

	/**
	 * Reads a preview strictly.
	 *
	 * @param mixed $row     The stored row.
	 * @param int   $next_id The number the next row gets: every row is older.
	 * @return Preview|null
	 */
	private static function read_preview( mixed $row, int $next_id ): ?array {
		if ( ! Shape::exact( $row, self::PREVIEW_KEYS ) || ! Shape::whole( $row['id'], 1, $next_id - 1 ) || ! Shape::whole( $row['user'], 1, 2147483647 ) || ! Shape::whole( $row['prompt'], 1, 2147483647 ) || ! Shape::hex( $row['digest'], 64 ) || ! Shape::whole( $row['ceiling'], 1, PHP_INT_MAX ) ) {
			return null;
		}

		if ( ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::whole( $row['ex'], 0, 4102444800 ) || ! Shape::word( $row['state'], self::PREVIEWS ) || ! Shape::whole( $row['sample'], 0, 2147483647 ) || ! is_string( $row['word'] ) || ( '' !== $row['word'] && ! Shape::token( $row['word'], 40 ) ) ) {
			return null;
		}

		return array(
			'id'      => $row['id'],
			'user'    => $row['user'],
			'prompt'  => $row['prompt'],
			'digest'  => $row['digest'],
			'ceiling' => $row['ceiling'],
			'at'      => $row['at'],
			'ex'      => $row['ex'],
			'state'   => $row['state'],
			'sample'  => $row['sample'],
			'word'    => $row['word'],
		);
	}

	/**
	 * Reads a sample strictly.
	 *
	 * @param mixed $row     The stored row.
	 * @param int   $next_id The number the next row gets: every row is older.
	 * @return Row|null
	 */
	private static function read_row( mixed $row, int $next_id ): ?array {
		if ( ! Shape::exact( $row, self::ROW_KEYS ) || ! Shape::whole( $row['id'], 1, $next_id - 1 ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::whole( $row['user'], 1, 2147483647 ) || ! Shape::whole( $row['prompt'], 1, 2147483647 ) ) {
			return null;
		}

		$usage = $row['usage'];

		if ( ! is_string( $row['text'] ) || '' === $row['text'] || mb_strlen( $row['text'], 'UTF-8' ) > Limits::PROMPT_CHARS || ! Models::has( $row['model'] ) || SampleLabel::VERSION !== $row['version'] || ! is_string( $row['answer'] ) || mb_strlen( $row['answer'], 'UTF-8' ) > Limits::ANSWER_CHARS || ! is_bool( $row['cut'] ) ) {
			return null;
		}

		if ( ! Shape::exact( $usage, array( 'input', 'output', 'call' ) ) || ! Shape::whole( $usage['input'], 0, PHP_INT_MAX ) || ! Shape::whole( $usage['output'], 0, PHP_INT_MAX ) || ! Shape::whole( $usage['call'], 0, 2147483647 ) ) {
			return null;
		}

		if ( ! Shape::list_of( $row['mentions'], Limits::BRANDS_MAX ) || ! Shape::list_of( $row['urls'], Limits::URLS_MAX ) ) {
			return null;
		}

		$found = array();

		foreach ( $row['mentions'] as $mention ) {
			if ( ! Shape::exact( $mention, array( 'brand', 'count' ) ) || ! is_string( $mention['brand'] ) || '' === $mention['brand'] || mb_strlen( $mention['brand'], 'UTF-8' ) > Limits::BRAND_CHARS || ! Shape::whole( $mention['count'], 0, 1000000 ) ) {
				return null;
			}

			$found[] = array(
				'brand' => $mention['brand'],
				'count' => $mention['count'],
			);
		}

		foreach ( $row['urls'] as $url ) {
			if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 200 ) {
				return null;
			}
		}

		return array(
			'id'       => $row['id'],
			'at'       => $row['at'],
			'user'     => $row['user'],
			'prompt'   => $row['prompt'],
			'text'     => $row['text'],
			'model'    => $row['model'],
			'version'  => $row['version'],
			'usage'    => array(
				'input'  => $usage['input'],
				'output' => $usage['output'],
				'call'   => $usage['call'],
			),
			'answer'   => $row['answer'],
			'cut'      => $row['cut'],
			'mentions' => $found,
			'urls'     => $row['urls'],
		);
	}
}
