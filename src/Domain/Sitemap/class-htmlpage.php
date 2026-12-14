<?php
/**
 * One page of the HTML sitemap: the bounded keyset walk over the sources and the escaped markup of the result.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use Closure;
use Exception;
use InvalidArgumentException;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * Builds the visitor page of the HTML sitemap from sources that are already chosen and already filtered, and writes it as
 * markup. It is pure: no WordPress function, no global, no request, no clock, no translation; every WordPress fact (the
 * sources, the headings, the translated messages, the address of the current page, the cursors of the other maps) is an
 * argument. One object is one page: create it, hand collector() to the sources' factory, call collect() once, then html().
 *
 * How a page is read. collect() walks the sources in the given order by keyset, never by offset: from the cursor (a source
 * and the last scanned identifier in it, or the start of the first source) it asks the current source for the next batch,
 * moves on to the next source only when that source says it is exhausted (a short batch is never read as the end), and keeps
 * the accepted entries in order until the page holds the asked number of links. The bounds are fixed and are checked before
 * every call: a batch scans at most 100 rows, a page scans at most 1,000 rows and makes at most 32 source calls (so a long
 * run of rejected rows or empty sources ends the page early), at most 50 sources are walked, a page holds at most 200 links
 * (the asked number), all labels of one batch together hold at most 2 MiB and the markup at most 256 KiB. No plan, no count
 * and no pass over a whole source is made.
 *
 * Where the page ends, the next cursor is the exact place the next page continues from, so that no row is shown twice and no
 * accepted row is skipped: when the page is full, the cursor is the last scanned identifier of the batch if every accepted
 * entry of it was shown, and the identifier of the last SHOWN entry if some accepted entry of the batch did not fit (the rows
 * after it, rejected ones included, are read again); when a bound ends the page, it is the place the next call would have
 * read. A page that ends at a bound with progress offers the continuation and does not claim the map is complete; only a
 * walk that reached the end of the last source says so (no next cursor). A page whose bound was reached without any progress
 * is an error, not a loop.
 *
 * Labels. The sources tell the page the label of every entry they put into a returned batch, through collector(): a source
 * key, an identifier and an already plain public text (the post title, the term name or the public author name that the shared
 * policy computed). The page never asks a store for a label, and keeps only the labels of the batch it is reading: they are
 * released before the next call and after the page. A label that is not valid UTF-8 or is longer than 8,192 bytes is refused,
 * the others go through Text::plain(); an empty or refused label is replaced by the entry's own public address, never by
 * anything else. A source that does not call the collector simply gets addresses as labels.
 *
 * Failure. Anything a source or the collector raises (an Exception) ends the page as the fixed state UNAVAILABLE with no link
 * of the page kept; the page never keeps, prints or returns the message, the class, the trace or any input. A cursor whose
 * source is not one of the sources of the page is the fixed state INVALID, found before any source is called. A result that
 * would need more markup than the bound is UNAVAILABLE as well, with no partial list.
 *
 * The markup is plain and theme friendly: a wrapper (a nav with the list, or a div with a message) whose id is built from the
 * instance name, one section with a heading and a list of links per source that has links on this page, and a short pager.
 * Every text and every address is escaped for HTML text and for double quoted attributes; there is no style, script, event
 * attribute or inline data. Messages and headings are given by the caller (already translated); the defaults are plain English.
 */
final class HtmlPage {

	/**
	 * The page holds links, or has a continuation.
	 */
	public const STATE_OK = 'ok';

	/**
	 * The map is complete and holds no link (or the continuation has none left).
	 */
	public const STATE_EMPTY = 'empty';

	/**
	 * The cursor does not name a source of this page.
	 */
	public const STATE_INVALID = 'invalid';

	/**
	 * The page cannot be given: a failure or a bound.
	 */
	public const STATE_UNAVAILABLE = 'unavailable';

	/**
	 * The most rows one source call is asked to scan.
	 */
	public const BATCH = 100;

	/**
	 * The most rows a page scans.
	 */
	public const MAX_SCANNED = 1000;

	/**
	 * The most source calls of a page.
	 */
	public const MAX_CALLS = 32;

	/**
	 * The most sources a page walks.
	 */
	public const MAX_SOURCES = 50;

	/**
	 * The most bytes of markup of a page.
	 */
	public const MAX_OUTPUT = 262144;

	/**
	 * The most bytes of labels kept for one batch.
	 */
	public const MAX_STORAGE = 2097152;

	/**
	 * The longest label that is read, in bytes.
	 */
	public const MAX_LABEL_BYTES = 8192;

	/**
	 * Bytes counted for every label kept on top of its text.
	 */
	private const LABEL_OVERHEAD = 64;

	/**
	 * The messages of the page and the label of its navigation, in plain English; the caller passes translated ones.
	 */
	private const TEXTS = array(
		'label'       => 'Site map',
		'pager'       => 'Site map pages',
		'first'       => 'First links',
		'next'        => 'Next links',
		'more'        => 'More links are available.',
		'empty'       => 'There are no pages to list here.',
		'invalid'     => 'This part of the site map could not be found.',
		'unavailable' => 'The site map is temporarily unavailable.',
	);

	/**
	 * The state of the page.
	 *
	 * @var string
	 */
	private string $state = self::STATE_EMPTY;

	/**
	 * The links of the page by source, in order.
	 *
	 * @var array<int, array{source: string, items: array<int, array{url: string, label: string}>}>
	 */
	private array $groups = array();

	/**
	 * Where the next page continues, null when the map ends here.
	 *
	 * @var HtmlCursor|null
	 */
	private ?HtmlCursor $next = null;

	/**
	 * Whether this page is a continuation (the request carried a cursor).
	 *
	 * @var bool
	 */
	private bool $moved = false;

	/**
	 * The labels of the batch being read, by identifier.
	 *
	 * @var array<int, string>
	 */
	private array $labels = array();

	/**
	 * The bytes the labels of the batch being read are counted at.
	 *
	 * @var int
	 */
	private int $stored = 0;

	/**
	 * The key of the source being read, empty while none is.
	 *
	 * @var string
	 */
	private string $current = '';

	/**
	 * How many source calls the page made.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * How many rows the sources scanned for the page.
	 *
	 * @var int
	 */
	private int $scanned = 0;

	/**
	 * Creates the page with its bounds; the defaults are the product's.
	 *
	 * @param int $batch       The most rows one source call scans, 1 to 100.
	 * @param int $max_scanned The most rows the page scans, at least 1.
	 * @param int $max_calls   The most source calls, at least 1.
	 * @param int $max_storage The most bytes of labels of one batch, at least 1.
	 * @param int $max_output  The most bytes of markup, at least 1.
	 * @throws InvalidArgumentException When a bound is out of its range.
	 */
	public function __construct(
		private readonly int $batch = self::BATCH,
		private readonly int $max_scanned = self::MAX_SCANNED,
		private readonly int $max_calls = self::MAX_CALLS,
		private readonly int $max_storage = self::MAX_STORAGE,
		private readonly int $max_output = self::MAX_OUTPUT,
	) {
		if ( $batch < 1 || $batch > self::BATCH || min( $max_scanned, $max_calls, $max_storage, $max_output ) < 1 ) {
			$error = new InvalidArgumentException( 'The bounds of an HTML sitemap page are out of range.' );

			throw $error;
		}
	}

	/**
	 * The function the sources of this page call for every entry they return: (source key, identifier, plain public label).
	 * It only keeps the label of the batch being read, within the storage bound, and refuses a call that is not for that source.
	 *
	 * @return Closure(string, int, string): void
	 */
	public function collector(): Closure {
		return function ( string $source, int $id, string $label ): void {
			$this->keep( $source, $id, $label );
		};
	}

	/**
	 * Reads the page. Call it once, with the sources already chosen and filtered, in the order the map lists them.
	 *
	 * @param Source[]        $sources  The sources to walk, at most 50, each with its own key.
	 * @param int             $per_page The number of links the page holds, 1 to 200.
	 * @param HtmlCursor|null $cursor   Where to continue from, null for the start of the first source.
	 */
	public function collect( array $sources, int $per_page, ?HtmlCursor $cursor ): void {
		$this->state   = self::STATE_EMPTY;
		$this->groups  = array();
		$this->next    = null;
		$this->moved   = null !== $cursor;
		$this->calls   = 0;
		$this->scanned = 0;

		try {
			$this->walk( array_values( $sources ), $per_page, $cursor );
		} catch ( Exception ) {
			$this->state  = self::STATE_UNAVAILABLE;
			$this->groups = array();
			$this->next   = null;
		} finally {
			$this->labels  = array();
			$this->stored  = 0;
			$this->current = '';
		}
	}

	/**
	 * Gives a state without reading anything: UNAVAILABLE for attributes that are not valid, INVALID for a cursor that is not.
	 *
	 * @param string $state The state: STATE_UNAVAILABLE or STATE_INVALID, anything else is taken as UNAVAILABLE.
	 * @param bool   $moved Whether the request carried a cursor of this map.
	 */
	public function reject( string $state, bool $moved = false ): void {
		$this->state  = self::STATE_INVALID === $state ? self::STATE_INVALID : self::STATE_UNAVAILABLE;
		$this->groups = array();
		$this->next   = null;
		$this->moved  = $moved;
	}

	/**
	 * The state of the page.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The links of the page by source, in order; none for a source without a link on this page.
	 *
	 * @return array<int, array{source: string, items: array<int, array{url: string, label: string}>}>
	 */
	public function groups(): array {
		return $this->groups;
	}

	/**
	 * Where the next page continues, null when the walk reached the end of the last source (or the page is not readable).
	 */
	public function next(): ?HtmlCursor {
		return $this->next;
	}

	/**
	 * How many source calls the page made.
	 */
	public function calls(): int {
		return $this->calls;
	}

	/**
	 * How many rows the sources scanned for the page.
	 */
	public function scanned(): int {
		return $this->scanned;
	}

	/**
	 * The markup of the page, or of the fixed message of its state. Every text and address is escaped; markup that would pass
	 * the bound is replaced by the unavailable message, never cut.
	 *
	 * @param string                  $instance The instance name; a name that is not valid gives a page without an id.
	 * @param string                  $base     The absolute address of the page that hosts the map (no fragment); the links of the pager are built on it.
	 * @param array<string, string>   $others   The cursors of the other maps of the page that the pager keeps (HtmlCursor::others()).
	 * @param array<string, string>   $headings The heading of each source key.
	 * @param array<array-key, mixed> $texts    The messages (see TEXTS); a missing or non text one is the English default.
	 */
	public function html( string $instance, string $base, array $others, array $headings = array(), array $texts = array() ): string {
		$words = self::words( $texts );
		$id    = HtmlCursor::is_instance( $instance ) ? 'magneroseo-sitemap-' . $instance : '';
		$html  = $this->document( $instance, $id, $base, $others, $headings, $words );

		return strlen( $html ) > $this->max_output ? self::message( $id, 'unavailable', $words['unavailable'], '' ) : $html;
	}

	/**
	 * Keeps the label of an entry of the batch being read.
	 *
	 * @param string $source The key of the source that calls.
	 * @param int    $id     The identifier of the entry.
	 * @param string $label  The plain public label.
	 * @throws SourceError ORDER_BROKEN for a call that is not for the source being read; MEMORY_BUDGET when the labels of the batch pass the bound.
	 */
	private function keep( string $source, int $id, string $label ): void {
		if ( '' === $this->current || $source !== $this->current || $id < 1 ) {
			throw SourceError::order_broken();
		}

		if ( strlen( $label ) > self::MAX_LABEL_BYTES || ! mb_check_encoding( $label, 'UTF-8' ) ) {
			$label = '';
		}

		if ( isset( $this->labels[ $id ] ) ) {
			$this->stored -= strlen( $this->labels[ $id ] ) + self::LABEL_OVERHEAD;
		}

		$cost = strlen( $label ) + self::LABEL_OVERHEAD;

		if ( $this->stored + $cost > $this->max_storage ) {
			throw SourceError::memory_budget();
		}

		$this->labels[ $id ] = $label;
		$this->stored       += $cost;
	}

	/**
	 * The position of every source by key, refusing a key that is not a source key or is there twice (a cursor could not name it).
	 *
	 * @param Source[] $sources The sources, a list.
	 * @return array<string, int>
	 * @throws SourceError ORDER_BROKEN.
	 */
	private static function positions( array $sources ): array {
		$positions = array();

		foreach ( $sources as $position => $source ) {
			$key = $source->key();

			if ( ! HtmlCursor::is_source( $key ) || isset( $positions[ $key ] ) ) {
				throw SourceError::order_broken();
			}

			$positions[ $key ] = $position;
		}

		return $positions;
	}

	/**
	 * Refuses a page size or a number of sources that is out of range, with a fixed text.
	 *
	 * @throws InvalidArgumentException Always.
	 */
	private static function refuse(): never {
		$error = new InvalidArgumentException( 'The page size or the number of sources of an HTML sitemap page is out of range.' );

		throw $error;
	}

	/**
	 * Refuses a batch that is not the one that was asked for.
	 *
	 * @param SourceBatch $batch The batch.
	 * @param int         $after The cursor that was asked.
	 * @param int         $limit The limit that was asked.
	 * @throws SourceError ORDER_BROKEN.
	 */
	private static function checked( SourceBatch $batch, int $after, int $limit ): void {
		if ( $batch->after_id !== $after || count( $batch->scanned_ids ) > $limit ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * The walk itself.
	 *
	 * @param Source[]        $sources  The sources, a list.
	 * @param int             $per_page The number of links.
	 * @param HtmlCursor|null $cursor   The start.
	 * @throws SourceError When a source breaks its contract or a bound of the labels is passed (what a source raises itself, and the refusal of a page size or a number of sources that is out of range, reach the caller as they are).
	 */
	private function walk( array $sources, int $per_page, ?HtmlCursor $cursor ): void {
		$count = count( $sources );

		if ( $per_page < 1 || $per_page > HtmlCursor::MAX_PER_PAGE || $count > self::MAX_SOURCES ) {
			self::refuse();
		}

		$positions = self::positions( $sources );
		$at        = 0;
		$after     = 0;

		if ( null !== $cursor ) {
			if ( ! isset( $positions[ $cursor->source ] ) ) {
				$this->state = self::STATE_INVALID;

				return;
			}

			$at    = $positions[ $cursor->source ];
			$after = $cursor->after;
		}

		if ( 0 === $count ) {
			return;
		}

		$start_source = $sources[ $at ]->key();
		$start_after  = $after;
		$accepted     = 0;
		$next         = null;

		while ( $at < $count ) {
			$key = $sources[ $at ]->key();

			if ( $this->calls >= $this->max_calls || $this->scanned >= $this->max_scanned ) {
				$next = HtmlCursor::at( $key, $after );

				break;
			}

			$limit         = min( $this->batch, $this->max_scanned - $this->scanned );
			$this->labels  = array();
			$this->stored  = 0;
			$this->current = $key;

			++$this->calls;

			$batch = $sources[ $at ]->next( $after, $limit );

			self::checked( $batch, $after, $limit );

			$this->scanned += count( $batch->scanned_ids );
			$room           = $per_page - $accepted;
			$shown          = $batch->entries;
			$cut            = count( $shown ) > $room;

			if ( $cut ) {
				$shown = array_slice( $shown, 0, $room );
			}

			foreach ( $shown as $entry ) {
				$this->add( $key, $entry );
			}

			$accepted += count( $shown );

			if ( $cut ) {
				// An accepted entry of this batch was not shown: the next page starts after the last one that was, so that it is the first it reads.
				$next = HtmlCursor::at( $key, (int) $shown[ count( $shown ) - 1 ]->id );

				break;
			}

			if ( $batch->exhausted ) {
				++$at;

				$after = 0;
			} else {
				$after = $batch->scanned_to;
			}

			unset( $batch, $shown );

			if ( $accepted >= $per_page ) {
				$next = $at < $count ? HtmlCursor::at( $sources[ $at ]->key(), $after ) : null;

				break;
			}
		}

		if ( null !== $next && $next->source === $start_source && $next->after === $start_after ) {
			throw SourceError::order_broken();
		}

		$this->next  = $next;
		$this->state = array() === $this->groups && null === $next ? self::STATE_EMPTY : self::STATE_OK;
	}

	/**
	 * Adds the link of an accepted entry to the group of its source.
	 *
	 * @param string $source The key of the source.
	 * @param Entry  $entry  The accepted entry.
	 */
	private function add( string $source, Entry $entry ): void {
		$raw   = $this->labels[ (int) $entry->id ] ?? '';
		$label = '' === $raw ? '' : Text::plain( $raw );
		$item  = array(
			'url'   => $entry->loc,
			'label' => '' === $label ? $entry->loc : $label,
		);
		$last  = array_key_last( $this->groups );

		if ( null !== $last && $this->groups[ $last ]['source'] === $source ) {
			$this->groups[ $last ]['items'][] = $item;

			return;
		}

		$this->groups[] = array(
			'source' => $source,
			'items'  => array( $item ),
		);
	}

	/**
	 * The messages and labels with the English defaults for every one the caller did not give as text.
	 *
	 * @param array<array-key, mixed> $given What the caller gave.
	 * @return array<string, string>
	 */
	private static function words( array $given ): array {
		$words = self::TEXTS;

		foreach ( $words as $name => $default ) {
			$value = $given[ $name ] ?? null;

			if ( is_string( $value ) && '' !== $value && mb_check_encoding( $value, 'UTF-8' ) ) {
				$words[ $name ] = $value;
			}
		}

		return $words;
	}

	/**
	 * The text of a value for HTML text and for double quoted attributes.
	 *
	 * @param string $value Any text; invalid UTF-8 is replaced, not passed on.
	 */
	private static function esc( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The attribute of an id, empty for no id.
	 *
	 * @param string $id The id.
	 */
	private static function id_attribute( string $id ): string {
		return '' === $id ? '' : ' id="' . self::esc( $id ) . '"';
	}

	/**
	 * A wrapper that holds one message and optionally a pager line.
	 *
	 * @param string $id      The id of the wrapper, empty for none.
	 * @param string $state   The state name, for the class.
	 * @param string $message The message.
	 * @param string $pager   The markup of the pager line, empty for none.
	 */
	private static function message( string $id, string $state, string $message, string $pager ): string {
		return '<div class="magneroseo-sitemap magneroseo-sitemap--' . self::esc( $state ) . '"' . self::id_attribute( $id ) . '><p>' . self::esc( $message ) . '</p>' . $pager . '</div>';
	}

	/**
	 * The address of a page of the map: the host page, the cursors of the other maps and optionally this map's own, and the
	 * fragment of the wrapper. Null when the host address is not an absolute http(s) address (no link is made without one).
	 *
	 * @param string                $base     The host address.
	 * @param array<string, string> $others   The cursors of the other maps.
	 * @param string                $instance The instance name.
	 * @param string                $id       The wrapper id, empty for none.
	 * @param HtmlCursor|null       $cursor   The own cursor, null for the first page of the map.
	 */
	private static function address( string $base, array $others, string $instance, string $id, ?HtmlCursor $cursor ): ?string {
		if ( Url::sanitize( $base ) !== $base || str_contains( $base, '#' ) ) {
			return null;
		}

		$params = $others;

		if ( null !== $cursor ) {
			$params[ HtmlCursor::query_key( $instance ) ] = $cursor->token();
		}

		ksort( $params, SORT_STRING );

		$query = '';

		foreach ( $params as $name => $value ) {
			$query .= ( '' === $query ? '' : '&' ) . rawurlencode( (string) $name ) . '=' . rawurlencode( $value );
		}

		$url = '' === $query ? $base : $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . $query;

		return '' === $id ? $url : $url . '#' . $id;
	}

	/**
	 * The pager line: the way back to the first page when this page is a continuation, and the way on when there is one.
	 *
	 * @param string                $instance The instance name.
	 * @param string                $id       The wrapper id.
	 * @param string                $base     The host address.
	 * @param array<string, string> $others   The cursors of the other maps.
	 * @param array<string, string> $words    The messages.
	 * @param bool                  $forward  Whether the way on is offered.
	 * @param bool                  $back     Whether the way to the first page is offered.
	 */
	private function pager( string $instance, string $id, string $base, array $others, array $words, bool $forward, bool $back ): string {
		$links = array();
		$first = $back ? self::address( $base, $others, $instance, $id, null ) : null;
		$more  = $forward && $this->next instanceof HtmlCursor ? self::address( $base, $others, $instance, $id, $this->next ) : null;

		if ( null !== $first ) {
			$links[] = '<a class="magneroseo-sitemap__first" href="' . self::esc( $first ) . '">' . self::esc( $words['first'] ) . '</a>';
		}

		if ( null !== $more ) {
			$links[] = '<a class="magneroseo-sitemap__next" href="' . self::esc( $more ) . '">' . self::esc( $words['next'] ) . '</a>';
		}

		return array() === $links ? '' : '<p class="magneroseo-sitemap__pager">' . implode( ' ', $links ) . '</p>';
	}

	/**
	 * The markup of the state, before the size bound.
	 *
	 * @param string                $instance  The instance name.
	 * @param string                $id        The wrapper id.
	 * @param string                $base      The host address.
	 * @param array<string, string> $others    The cursors of the other maps.
	 * @param array<string, string> $headings  The heading of each source key.
	 * @param array<string, string> $words     The messages.
	 */
	private function document( string $instance, string $id, string $base, array $others, array $headings, array $words ): string {
		if ( self::STATE_UNAVAILABLE === $this->state ) {
			return self::message( $id, 'unavailable', $words['unavailable'], '' );
		}

		if ( self::STATE_INVALID === $this->state ) {
			return self::message( $id, 'invalid', $words['invalid'], $this->pager( $instance, $id, $base, $others, $words, false, true ) );
		}

		if ( self::STATE_EMPTY === $this->state ) {
			return self::message( $id, 'empty', $words['empty'], $this->pager( $instance, $id, $base, $others, $words, false, $this->moved ) );
		}

		$pager = $this->pager( $instance, $id, $base, $others, $words, true, $this->moved );

		if ( null !== $this->next && null === self::address( $base, $others, $instance, $id, $this->next ) ) {
			// A continuation exists but cannot be linked (no usable host address): no page that claims to be complete.
			return self::message( $id, 'unavailable', $words['unavailable'], '' );
		}

		if ( array() === $this->groups ) {
			return self::message( $id, 'more', $words['more'], $pager );
		}

		$sections = '';

		foreach ( $this->groups as $group ) {
			$name    = self::heading( $headings[ $group['source'] ] ?? '', $group['source'] );
			$section = '' === $id ? '' : $id . '-' . str_replace( ':', '-', $group['source'] );
			$heading = '' === $section ? '' : $section . '-heading';
			$items   = '';

			foreach ( $group['items'] as $item ) {
				$items .= '<li><a href="' . self::esc( $item['url'] ) . '">' . self::esc( $item['label'] ) . '</a></li>';
			}

			$sections .= '<section class="magneroseo-sitemap__section"' . self::id_attribute( $section ) . ( '' === $heading ? '' : ' aria-labelledby="' . self::esc( $heading ) . '"' ) . '><h2 class="magneroseo-sitemap__heading"' . self::id_attribute( $heading ) . '>' . self::esc( $name ) . '</h2><ul>' . $items . '</ul></section>';
		}

		return '<nav class="magneroseo-sitemap"' . self::id_attribute( $id ) . ' aria-label="' . self::esc( $words['label'] ) . '">' . $sections . $pager . '</nav>';
	}

	/**
	 * The heading text of a source: the given text as plain text, the key itself when there is none.
	 *
	 * @param string $given The heading the caller gave.
	 * @param string $key   The source key.
	 */
	private static function heading( string $given, string $key ): string {
		$text = Text::plain( $given );

		return '' === $text ? $key : $text;
	}
}
