<?php
/**
 * The text of the llms.txt guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * Renders the guide from what the adapter found, as a pure function of its arguments. The format is the one the proposal at llmstxt.org describes (a Markdown text: one H1 with the name of the site, a short quoted summary,
 * then H2 sections with lists of links, each with an optional description); it is a proposal and not an internet standard, no system is promised to read it, and Google Search does not need it and does not rank by it
 * (the Google Search updates of 15 June 2026), so nothing here, and no screen, says that the guide improves visibility or that its absence costs any.
 *
 * What is written: only the sections that have at least one entry; each entry is "- [title](address)" with ": description" when there is one; an address that is written twice is written once (the first section that
 * names it wins); every text goes through Markdown::text() and every address through Markdown::url(), so nothing a page's editors typed can open or close a Markdown construct. An entry whose address Markdown::url() refuses
 * is left out, never repaired. The text ends with one line feed.
 *
 * What is refused, with a fixed word and never repaired: "invalid" (no title for the guide), "no_content" (not one entry: an empty guide is not a healthy guide), "over_budget" (more than Limits::TOTAL_ENTRIES entries or
 * more than Limits::OUTPUT_BYTES bytes: the guide is not cut and served half).
 */
final class LlmsDocument {

	/**
	 * Renders the guide.
	 *
	 * @param string $title    The title of the guide (the name of the site when none was chosen), as WordPress gives it.
	 * @param string $summary  The plain summary, empty for none.
	 * @param array  $sections The sections in order: each with the "title" of the group and its "entries" (a list of LlmsEntry).
	 * @return array{text: string, bytes: int, entries: int, sections: int}|string The guide, or the word of the refusal.
	 *
	 * @phpstan-param list<array{title: string, entries: list<LlmsEntry>}> $sections
	 */
	public static function render( string $title, string $summary, array $sections ): array|string {
		$heading = Markdown::text( $title, Limits::TITLE_CHARS );

		if ( '' === $heading ) {
			return 'invalid';
		}

		$lines   = array( '# ' . $heading, '' );
		$quote   = Markdown::text( $summary, Limits::SUMMARY_CHARS );
		$seen    = array();
		$entries = 0;
		$written = 0;

		if ( '' !== $quote ) {
			$lines[] = '> ' . $quote;
			$lines[] = '';
		}

		foreach ( $sections as $section ) {
			$items = array();

			foreach ( $section['entries'] as $entry ) {
				$address = Markdown::url( $entry->url );
				$name    = Markdown::text( $entry->title, Limits::ENTRY_TITLE );

				if ( null === $address || '' === $name || isset( $seen[ $entry->url ] ) ) {
					continue;
				}

				$seen[ $entry->url ] = true;

				$note    = Markdown::text( $entry->description, Limits::ENTRY_TEXT );
				$items[] = '- [' . $name . '](' . $address . ')' . ( '' === $note ? '' : ': ' . $note );
			}

			if ( array() === $items ) {
				continue;
			}

			$entries += count( $items );
			++$written;

			$lines[] = '## ' . Markdown::text( $section['title'], Limits::GROUP_TITLE );
			$lines[] = '';

			foreach ( $items as $item ) {
				$lines[] = $item;
			}

			$lines[] = '';
		}

		if ( 0 === $entries ) {
			return 'no_content';
		}

		$text = rtrim( implode( "\n", $lines ) ) . "\n";

		if ( $entries > Limits::TOTAL_ENTRIES || strlen( $text ) > Limits::OUTPUT_BYTES ) {
			return 'over_budget';
		}

		return array(
			'text'     => $text,
			'bytes'    => strlen( $text ),
			'entries'  => $entries,
			'sections' => $written,
		);
	}
}
