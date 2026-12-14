<?php
/**
 * Readability rules: sentence and paragraph length, transition words, variety.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Analysis\Policy\Language;

/**
 * ANA-03. The rules read the blocks of text that are not headings. They are classic rules of thumb for plain prose
 * (short sentences, short paragraphs, words that join ideas) with a Turkish and an English list of transition words;
 * they are not a readability formula for Turkish and make no claim about comprehension.
 *
 * Version 2: the rule set is chosen by the language of the locale of the content (Policy\Language): Turkish content is read with the Turkish
 * list only and English content with the English list only (the two lists were merged before, for any language). A locale of any other language gets NO readability
 * finding that counts: one hint, "readability_scope" with the state "unsupported_language", says why, and the score of the other checks is not touched by it. The same
 * hint says why the rules do not apply to a text that is too short to judge (under 100 words) and to a text that is mostly list items ("list_dominated") or table cells
 * ("table_dominated"), where sentence and paragraph length say nothing about the prose; and it says "applies" when they ran. Fewer than 3 or 5 sentences still leave out the
 * rules that need them. None of this is a statement about the quality of the text, and a hint has no weight.
 */
final class ReadabilityRules {

	public const MIN_WORDS          = 100;
	public const LIST_SHARE         = 60.0;
	public const TABLE_SHARE        = 60.0;
	public const LONG_SENTENCE      = 20;
	public const AVERAGE_GOOD       = 20.0;
	public const AVERAGE_WARN       = 25.0;
	public const LONG_SHARE_GOOD    = 25.0;
	public const LONG_SHARE_WARN    = 35.0;
	public const LONG_PARAGRAPH     = 150;
	public const PARAGRAPH_SHARE_OK = 25.0;
	public const TRANSITION_GOOD    = 30.0;
	public const TRANSITION_WARN    = 20.0;
	public const MIN_FOR_AVERAGE    = 3;
	public const MIN_FOR_SHARES     = 5;
	public const RUN_WARN           = 3;

	/**
	 * Turkish transition words and phrases, as written.
	 */
	private const TRANSITIONS_TR = array(
		'ancak',
		'fakat',
		'lakin',
		'ama',
		'çünkü',
		'zira',
		'ayrıca',
		'üstelik',
		'dahası',
		'ne var ki',
		'buna rağmen',
		'bununla birlikte',
		'bununla beraber',
		'bu nedenle',
		'bu yüzden',
		'bu sebeple',
		'dolayısıyla',
		'böylece',
		'nitekim',
		'örneğin',
		'mesela',
		'yani',
		'sonuç olarak',
		'sonuçta',
		'özetle',
		'kısacası',
		'öncelikle',
		'ilk olarak',
		'ikinci olarak',
		'üçüncü olarak',
		'ardından',
		'daha sonra',
		'son olarak',
		'bunun yanı sıra',
		'öte yandan',
		'diğer yandan',
		'aksine',
		'tersine',
		'oysa',
		'halbuki',
		'her ne kadar',
		'yine de',
		'gene de',
		'aynı zamanda',
		'örnek olarak',
		'başka bir deyişle',
		'özellikle',
		'madem',
		'şayet',
		'eğer',
		'hem de',
		'bunun için',
		'buna karşılık',
	);

	/**
	 * English transition words and phrases, as written.
	 */
	private const TRANSITIONS_EN = array(
		'however',
		'therefore',
		'because',
		'also',
		'moreover',
		'furthermore',
		'besides',
		'for example',
		'for instance',
		'in addition',
		'in conclusion',
		'finally',
		'first',
		'second',
		'third',
		'next',
		'then',
		'meanwhile',
		'consequently',
		'as a result',
		'thus',
		'hence',
		'but',
		'although',
		'though',
		'while',
		'whereas',
		'on the other hand',
		'in contrast',
		'similarly',
		'likewise',
		'nevertheless',
		'nonetheless',
		'otherwise',
		'instead',
		'specifically',
		'in fact',
		'indeed',
		'overall',
		'to sum up',
		'in summary',
		'since',
		'so',
	);

	/**
	 * Runs the rules.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	public static function evaluate( Digest $digest ): array {
		if ( ! Language::has_rules( $digest->language ) ) {
			return array( self::scope( 'unsupported_language', array( 'locale' => mb_substr( $digest->subject->locale, 0, 20, 'UTF-8' ) ) ) );
		}

		$body = $digest->body_words();

		if ( $body < self::MIN_WORDS ) {
			return array(
				self::scope(
					'too_short',
					array(
						'language' => $digest->language,
						'words'    => $body,
						'min'      => self::MIN_WORDS,
					)
				),
			);
		}

		$shares = $digest->structure_shares();

		if ( $shares['table'] >= self::TABLE_SHARE ) {
			return array(
				self::scope(
					'table_dominated',
					array(
						'language' => $digest->language,
						'share'    => $shares['table'],
					)
				),
			);
		}

		if ( $shares['list'] >= self::LIST_SHARE ) {
			return array(
				self::scope(
					'list_dominated',
					array(
						'language' => $digest->language,
						'share'    => $shares['list'],
					)
				),
			);
		}

		$findings = array(
			self::scope(
				'applies',
				array(
					'language' => $digest->language,
					'words'    => $body,
				)
			),
		);
		$lengths  = array_map( array( Tokenizer::class, 'count' ), $digest->sentences );
		$total    = count( $lengths );

		if ( $total >= self::MIN_FOR_AVERAGE ) {
			$average = round( array_sum( $lengths ) / $total, 1 );
			$long    = count( array_filter( $lengths, static fn ( int $words ): bool => $words > self::LONG_SENTENCE ) );
			$share   = round( $long / $total * 100, 1 );

			$findings[] = RuleCatalog::finding(
				'sentence_length',
				$average <= self::AVERAGE_GOOD ? Finding::GOOD : ( $average <= self::AVERAGE_WARN ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'average'   => $average,
					'sentences' => $total,
				)
			);

			$findings[] = RuleCatalog::finding(
				'long_sentences',
				$share <= self::LONG_SHARE_GOOD ? Finding::GOOD : ( $share <= self::LONG_SHARE_WARN ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'long'      => $long,
					'sentences' => $total,
					'share'     => $share,
					'limit'     => self::LONG_SENTENCE,
				)
			);
		}

		$findings[] = self::paragraphs( $digest );

		if ( $total >= self::MIN_FOR_SHARES ) {
			$findings[] = self::transitions( $digest->sentences, $digest->language );
			$findings[] = self::variety( $digest->sentences );
		}

		return $findings;
	}

	/**
	 * The hint that says whether the readability rules apply to this text and why not when they do not. It has no weight.
	 *
	 * @param string                               $state    "applies", "unsupported_language", "too_short", "list_dominated" or "table_dominated".
	 * @param array<string, int|float|string|bool> $evidence The numbers and words behind the state.
	 */
	private static function scope( string $state, array $evidence ): Finding {
		return RuleCatalog::finding( 'readability_scope', Finding::INFO, array_merge( array( 'state' => $state ), $evidence ) );
	}

	/**
	 * The paragraph length finding.
	 *
	 * @param Digest $digest The digest of the subject.
	 */
	private static function paragraphs( Digest $digest ): Finding {
		$blocks = count( $digest->block_words );
		$long   = count( array_filter( $digest->block_words, static fn ( int $words ): bool => $words > self::LONG_PARAGRAPH ) );
		$share  = 0 === $blocks ? 0.0 : round( $long / $blocks * 100, 1 );

		if ( 0 === $long ) {
			$status = Finding::GOOD;
		} else {
			$status = $share <= self::PARAGRAPH_SHARE_OK ? Finding::WARNING : Finding::PROBLEM;
		}

		return RuleCatalog::finding(
			'paragraph_length',
			$status,
			array(
				'long'       => $long,
				'paragraphs' => $blocks,
				'limit'      => self::LONG_PARAGRAPH,
			)
		);
	}

	/**
	 * The transition words finding: the share of sentences that hold a transition word or phrase of the list of the language.
	 *
	 * @param array<int, string> $sentences The sentences.
	 * @param string             $language  "tr" or "en".
	 */
	private static function transitions( array $sentences, string $language ): Finding {
		$index = self::transition_keys( $language );
		$with  = 0;

		foreach ( $sentences as $sentence ) {
			if ( self::has_transition( Tokenizer::loose( $sentence ), $index ) ) {
				++$with;
			}
		}

		$share = round( $with / count( $sentences ) * 100, 1 );

		return RuleCatalog::finding(
			'transition_words',
			$share >= self::TRANSITION_GOOD ? Finding::GOOD : ( $share >= self::TRANSITION_WARN ? Finding::WARNING : Finding::PROBLEM ),
			array(
				'with'      => $with,
				'sentences' => count( $sentences ),
				'share'     => $share,
				'language'  => $language,
			)
		);
	}

	/**
	 * The variety finding: the longest run of sentences that start with the same word.
	 *
	 * @param array<int, string> $sentences The sentences.
	 */
	private static function variety( array $sentences ): Finding {
		$run     = 0;
		$longest = 0;
		$last    = '';

		foreach ( $sentences as $sentence ) {
			$first = Tokenizer::loose( $sentence )[0] ?? '';
			$run   = '' !== $first && $first === $last ? $run + 1 : 1;
			$last  = $first;

			$longest = max( $longest, $run );
		}

		return RuleCatalog::finding( 'sentence_variety', $longest >= self::RUN_WARN ? Finding::WARNING : Finding::GOOD, array( 'longest_run' => $longest ) );
	}

	/**
	 * Whether the word keys of a sentence contain one of the transition phrases.
	 *
	 * @param array<int, string>                            $keys  Word keys of the sentence.
	 * @param array<string, array<int, array<int, string>>> $index Transition phrases as lists of word keys, by their first word key.
	 */
	private static function has_transition( array $keys, array $index ): bool {
		foreach ( $keys as $at => $key ) {
			foreach ( $index[ $key ] ?? array() as $phrase ) {
				if ( array_slice( $keys, $at, count( $phrase ) ) === $phrase ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The transition phrases of one language as lists of word keys, by their first word key.
	 *
	 * @param string $language "tr" or "en".
	 * @return array<string, list<list<string>>>
	 */
	private static function transition_keys( string $language ): array {
		static $indexes = array();

		if ( ! isset( $indexes[ $language ] ) ) {
			$index = array();

			foreach ( Language::TURKISH === $language ? self::TRANSITIONS_TR : self::TRANSITIONS_EN as $phrase ) {
				$keys = Tokenizer::loose( $phrase );

				if ( array() !== $keys ) {
					$index[ $keys[0] ][] = $keys;
				}
			}

			$indexes[ $language ] = $index;
		}

		return $indexes[ $language ];
	}
}
