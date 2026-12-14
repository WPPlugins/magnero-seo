<?php
/**
 * Suggests internal links by the words a post and other posts share.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Tokenizer;

/**
 * LNK-03: for the text of one post and a bounded list of other posts (their title, focus keyphrase and address name), ranks the
 * posts the text could link to. The score is a deterministic weighted overlap of meaningful words (Turkish and English stop words
 * are left out; the focus keyphrase counts more than a title word; a whole title or keyphrase found in the text counts extra),
 * divided by the square root of the number of words of the candidate so that a long title does not win by length.
 *
 * Words are compared in their loose ASCII form. A word of five letters or more also matches a longer word of the text that
 * starts with it and is at most six characters longer (a Turkish suffix chain, a plural). That is a heuristic: the list is a
 * starting point for an editor, never a promise that a link helps, and no link is ever added automatically.
 */
final class Suggestions {

	public const MIN_TERM = 3;

	/**
	 * Stop words, as written (Turkish and English); compared in loose form.
	 */
	private const STOP = array(
		've',
		'veya',
		'ile',
		'bir',
		'bu',
		'o',
		'için',
		'gibi',
		'kadar',
		'daha',
		'çok',
		'en',
		'de',
		'da',
		'ki',
		'mi',
		'mı',
		'mu',
		'mü',
		'ne',
		'ya',
		'ama',
		'fakat',
		'ancak',
		'çünkü',
		'hem',
		'her',
		'hiç',
		'ise',
		'olarak',
		'olan',
		'olur',
		'olmak',
		'değil',
		'var',
		'yok',
		'ben',
		'sen',
		'biz',
		'siz',
		'onlar',
		'bunu',
		'şunu',
		'bunlar',
		'göre',
		'sonra',
		'önce',
		'ayrıca',
		'üzerinde',
		'içinde',
		'arasında',
		'tarafından',
		'yani',
		'kendi',
		'bütün',
		'tüm',
		'bazı',
		'birçok',
		'nasıl',
		'neden',
		'hangi',
		'nedir',
		'ise',
		'diye',
		'the',
		'and',
		'for',
		'with',
		'that',
		'this',
		'from',
		'are',
		'was',
		'were',
		'you',
		'your',
		'have',
		'has',
		'not',
		'but',
		'can',
		'will',
		'all',
		'any',
		'how',
		'what',
		'why',
		'which',
		'when',
		'where',
		'who',
		'its',
		'their',
		'there',
		'than',
		'then',
		'into',
		'about',
		'over',
		'out',
		'one',
		'more',
		'most',
	);

	/**
	 * Ranks candidate posts for a text.
	 *
	 * @param string                                                                 $text       Plain text of the post that would hold the links.
	 * @param string                                                                 $focus      Its focus keyphrase, '' for none (its words count as words of the text).
	 * @param array<int, array{id: int, title: string, focus: string, slug: string}> $candidates Other posts: id, title, focus keyphrase ('' for none) and address name.
	 * @param array<int, int>                                                        $linked     Ids the post already links to (left out).
	 * @param int                                                                    $post_id       Id of the post itself (left out).
	 * @param int                                                                    $limit      Most suggestions.
	 * @return array<int, array{id: int, score: float, terms: array<int, string>}> Best first; ties by id.
	 */
	public static function rank( string $text, string $focus, array $candidates, array $linked, int $post_id, int $limit = 5 ): array {
		$source = self::source_index( $text . ' ' . $focus );

		if ( array() === $source['count'] ) {
			return array();
		}

		$text_loose = ' ' . implode( ' ', Tokenizer::loose( $text ) ) . ' ';
		$ranked     = array();

		foreach ( $candidates as $candidate ) {
			if ( $candidate['id'] === $post_id || in_array( $candidate['id'], $linked, true ) ) {
				continue;
			}

			$scored = self::score( $candidate, $source, $text_loose );

			if ( array() !== $scored['terms'] ) {
				$ranked[] = array(
					'id'    => $candidate['id'],
					'score' => $scored['score'],
					'terms' => $scored['terms'],
				);
			}
		}

		usort(
			$ranked,
			static function ( array $a, array $b ): int {
				$by_score = $b['score'] <=> $a['score'];

				return 0 !== $by_score ? $by_score : $a['id'] <=> $b['id'];
			}
		);

		return array_slice( $ranked, 0, max( 0, $limit ) );
	}

	/**
	 * The meaningful words of a text: how often each occurs, and the words by their first five letters.
	 *
	 * @param string $text Plain text.
	 * @return array{count: array<string, int>, prefix: array<string, array<int, string>>}
	 */
	private static function source_index( string $text ): array {
		$count  = array();
		$prefix = array();

		foreach ( self::terms( $text ) as $word ) {
			$count[ $word ] = ( $count[ $word ] ?? 0 ) + 1;
		}

		foreach ( array_keys( $count ) as $word ) {
			$prefix[ mb_substr( $word, 0, 5, 'UTF-8' ) ][] = $word;
		}

		return array(
			'count'  => $count,
			'prefix' => $prefix,
		);
	}

	/**
	 * The meaningful words of a text in loose form: at least MIN_TERM characters, no stop word, no number.
	 *
	 * @param string $text Plain text.
	 * @return array<int, string>
	 */
	private static function terms( string $text ): array {
		$stop  = self::stop_set();
		$terms = array();

		foreach ( Tokenizer::loose( $text ) as $word ) {
			$word = (string) preg_replace( '/^[\'’\-]+|[\'’\-]+$/u', '', $word );

			if ( mb_strlen( $word, 'UTF-8' ) >= self::MIN_TERM && ! isset( $stop[ $word ] ) && 1 !== preg_match( '/^[0-9]+$/', $word ) ) {
				$terms[] = $word;
			}
		}

		return $terms;
	}

	/**
	 * The stop words in loose form, as a set.
	 *
	 * @return array<string, true>
	 */
	private static function stop_set(): array {
		static $set = null;

		if ( null === $set ) {
			$set = array();

			foreach ( self::STOP as $word ) {
				$set[ Fold::ascii( $word ) ] = true;
			}
		}

		return $set;
	}

	/**
	 * The score of one candidate, and the words that made it.
	 *
	 * @param array{id: int, title: string, focus: string, slug: string}                  $candidate  The candidate.
	 * @param array{count: array<string, int>, prefix: array<string, array<int, string>>} $source      The index of the source text.
	 * @param string                                                                      $text_loose The loose words of the source text, space separated and padded.
	 * @return array{score: float, terms: array<int, string>}
	 */
	private static function score( array $candidate, array $source, string $text_loose ): array {
		$weights = array();

		foreach ( self::terms( $candidate['title'] . ' ' . str_replace( '-', ' ', $candidate['slug'] ) ) as $word ) {
			$weights[ $word ] = max( $weights[ $word ] ?? 0.0, 1.0 );
		}

		foreach ( self::terms( $candidate['focus'] ) as $word ) {
			$weights[ $word ] = 1.5;
		}

		if ( array() === $weights ) {
			return array(
				'score' => 0.0,
				'terms' => array(),
			);
		}

		$total   = 0.0;
		$matched = array();

		foreach ( $weights as $word => $weight ) {
			$frequency = self::frequency( $word, $source );

			if ( $frequency > 0 ) {
				$total    += $weight * ( 1 + min( 3, $frequency - 1 ) * 0.25 );
				$matched[] = $word;
			}
		}

		if ( array() === $matched ) {
			return array(
				'score' => 0.0,
				'terms' => array(),
			);
		}

		foreach ( array( $candidate['focus'], $candidate['title'] ) as $phrase ) {
			$loose = implode( ' ', Tokenizer::loose( $phrase ) );

			if ( str_contains( $loose, ' ' ) && str_contains( $text_loose, ' ' . $loose . ' ' ) ) {
				$total += 3.0;
			}
		}

		return array(
			'score' => round( $total / sqrt( count( $weights ) ), 3 ),
			'terms' => array_slice( $matched, 0, 5 ),
		);
	}

	/**
	 * How often a word occurs in the source text: exactly, or as the start of a longer word when it has five letters or more.
	 *
	 * @param string                                                                      $word   The word, loose form.
	 * @param array{count: array<string, int>, prefix: array<string, array<int, string>>} $source The index of the source text.
	 */
	private static function frequency( string $word, array $source ): int {
		$found = $source['count'][ $word ] ?? 0;

		if ( mb_strlen( $word, 'UTF-8' ) < 5 ) {
			return $found;
		}

		foreach ( $source['prefix'][ mb_substr( $word, 0, 5, 'UTF-8' ) ] ?? array() as $longer ) {
			if ( $longer !== $word && str_starts_with( $longer, $word ) && mb_strlen( $longer, 'UTF-8' ) - mb_strlen( $word, 'UTF-8' ) <= 6 ) {
				$found += $source['count'][ $longer ];
			}
		}

		return $found;
	}
}
