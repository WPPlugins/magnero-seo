<?php
/**
 * The words, sentences and headings of a subject, computed once for all rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * What the rules read over and over, computed once per analysis: the word keys of the body text, the sentences of the
 * non-heading blocks and the headings with their keys. Immutable; built by Analyzer.
 */
final class Digest {

	/**
	 * The exact word keys of the whole visible text of the body (headings included).
	 *
	 * @var list<string>
	 */
	public readonly array $keys;

	/**
	 * The sentences of the non-heading blocks, in order.
	 *
	 * @var list<string>
	 */
	public readonly array $sentences;

	/**
	 * The word count of each non-heading block.
	 *
	 * @var list<int>
	 */
	public readonly array $block_words;

	/**
	 * Whether the Turkish rules apply to this content.
	 *
	 * @var bool
	 */
	public readonly bool $turkish;

	/**
	 * The language the readability rules are chosen by: "tr", "en" or "" (no rule set for the locale).
	 *
	 * @var string
	 */
	public readonly string $language;

	/**
	 * Computes the digest.
	 *
	 * @param Subject $subject The subject to digest.
	 */
	public function __construct( public readonly Subject $subject ) {
		$this->turkish  = $subject->is_turkish();
		$this->language = $subject->language();
		$this->keys     = Tokenizer::keys( $subject->content->text, $this->turkish );

		$sentences = array();
		$blocks    = array();

		foreach ( $subject->content->paragraphs as $paragraph ) {
			$blocks[] = Tokenizer::count( $paragraph );

			foreach ( Tokenizer::sentences( $paragraph ) as $sentence ) {
				$sentences[] = $sentence;
			}
		}

		$this->sentences   = $sentences;
		$this->block_words = $blocks;
	}

	/**
	 * How many words the body has.
	 */
	public function words(): int {
		return count( $this->keys );
	}

	/**
	 * The words that sentences and blocks add up to (the body without its headings).
	 */
	public function body_words(): int {
		return (int) array_sum( $this->block_words );
	}

	/**
	 * The share of the words of the body that sit in list items and in table cells, in percent (0.0 each when the structure was not counted or there are no words).
	 *
	 * @return array{list: float, table: float}
	 */
	public function structure_shares(): array {
		$structure = $this->subject->structure;
		$total     = max( 1, $this->words() );

		if ( null === $structure ) {
			return array(
				'list'  => 0.0,
				'table' => 0.0,
			);
		}

		return array(
			'list'  => round( min( 100.0, $structure['list_words'] / $total * 100 ), 1 ),
			'table' => round( min( 100.0, $structure['table_words'] / $total * 100 ), 1 ),
		);
	}
}
