<?php
/**
 * Plans link changes in a post body: which addresses of links change, and which phrases become links.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\Edit;
use MagneroSEO\Domain\Analysis\LinkEditing\PhraseMatcher;
use MagneroSEO\Domain\Analysis\LinkEditing\UrlCheck;
use WP_HTML_Decoder;
use WP_HTML_Tag_Processor;

/**
 * Reads a body ONCE with the tokenizer of WordPress (TokenReader) and plans changes as byte ranges of the original text. Nothing is re-serialised, nothing is
 * decoded and encoded again except the one address or the one phrase that is part of a change, so every other byte of the post stays exactly as it is:
 * block comments and their attributes, entities, line breaks, other attributes of a link (rel, class, target, any order), shortcodes and the markup of builders.
 * No regular expression is run over the body; the only patterns used are over one comment (block delimiter), one text node (a shortcode or a template token)
 * and the decoded text of one node, each bounded by the size of that token.
 *
 * What the tokenizer is, and what it is not: it is a lexer, not a browser's tree builder. It does not repair markup. This class therefore keeps its own, deliberately
 * conservative picture of where it is, and refuses to guess where the picture could be wrong:
 *
 *  - SCRIPT, STYLE, TEXTAREA, TITLE, IFRAME, NOEMBED, NOFRAMES and XMP are ATOMIC tokens of the tokenizer: the opening tag, the content and the closing tag are one token,
 *    no closing tag follows and no text is inside. They are neither entered nor left here; they are simply never text and never a link;
 *  - the other elements whose content is never linked (a link itself, headings, code, pre, kbd, samp, var, tt, noscript, buttons and form controls, labels, embedded
 *    graphics and templates) are kept on a STACK of open elements. An end tag closes the nearest open element of its name and everything opened inside it; an end tag
 *    of an element that is not open is ignored (a stray "</var>" does not close an open "<code>"). When an end tag closes an element that is not the innermost one
 *    (misnested markup, which a browser repairs in ways this class does not reproduce), the structure is UNCERTAIN from there on and nothing after it is changed.
 *    An element that is never closed keeps the rest of the body excluded: markup that is not understood leads to fewer links, never to a link in the wrong place;
 *  - a start tag with a "/" before ">" is treated like any other start tag (HTML ignores the slash on elements that are not void).
 *
 * Two plans:
 *
 *  - replace(): the "href" attribute of every link (A tag) that the caller says is theirs is rewritten to the new address, written as a double-quoted
 *    (or the original single-quoted) value with the one encoding of attribute values, in the byte range of the old value only. A link whose old address
 *    also stands in the JSON of a block comment that is open around it (a block that keeps its address in its attributes as well as in its markup) is left
 *    alone, because changing only one of the two would make the block invalid in the editor; so is a link inside an embedded graphic or after uncertain markup;
 *  - insert(): whole-word occurrences of phrases inside the TEXT of the body become links. Text on the stack (inside a link, a heading, code, ...) is never linked; neither is
 *    text with a shortcode or a template token in it; comments (block delimiters with their JSON) and attributes are not text and are never looked at. A phrase is found only
 *    inside one text node: it never spans a tag, and an occurrence that touches the edge of a node next to an inline tag (a word that may continue across the tag) is left
 *    alone. An occurrence next to a block boundary (a paragraph, a list item, a block comment) may be linked.
 *
 * Work is bounded before it is planned, never after: a text node over NODE_BYTES is not read, phrases whose limits are used up are no longer looked for, and a body in which
 * one phrase has more than Capacity::NODE_CANDIDATES occurrences in one node, or more than Capacity::CANDIDATES occurrences in all, is refused as a whole with the code
 * match_budget (a partial list of matches would change which occurrences win). What is left alone is counted under a fixed reason; for text that is never linked
 * (a heading, a link, code, a shortcode) the count is a lower bound: the first occurrence of each phrase in each such text node.
 *
 * The decoded text is matched (entities are read once, by the decoder of WordPress); the bytes of the link text are copied from the original, so an entity
 * in the phrase stays an entity and nothing is escaped twice. The only newly encoded value is the address (UrlCheck::attribute).
 */
final class HtmlEditor {

	/**
	 * Largest single text node that is read for an insertion, in bytes.
	 */
	private const NODE_BYTES = 65536;

	/**
	 * Most open watched elements; a deeper nesting makes the structure uncertain.
	 */
	private const STACK = 256;

	/**
	 * The group of each element whose content must not be linked (or, for the anchor itself, is a link already) and that has a closing tag of its own.
	 */
	private const WATCHED = array(
		'A'         => 'a',
		'H1'        => 'h',
		'H2'        => 'h',
		'H3'        => 'h',
		'H4'        => 'h',
		'H5'        => 'h',
		'H6'        => 'h',
		'CODE'      => 'code',
		'PRE'       => 'code',
		'KBD'       => 'code',
		'SAMP'      => 'code',
		'VAR'       => 'code',
		'TT'        => 'code',
		'NOSCRIPT'  => 'raw',
		'PLAINTEXT' => 'raw',
		'BUTTON'    => 'form',
		'SELECT'    => 'form',
		'OPTION'    => 'form',
		'OPTGROUP'  => 'form',
		'DATALIST'  => 'form',
		'LABEL'     => 'form',
		'OUTPUT'    => 'form',
		'SVG'       => 'embed',
		'MATH'      => 'embed',
		'TEMPLATE'  => 'embed',
		'OBJECT'    => 'embed',
		'VIDEO'     => 'embed',
		'AUDIO'     => 'embed',
		'CANVAS'    => 'embed',
	);

	/**
	 * The watched elements whose end tag may be left out in HTML: an end tag of an outer element then closes them without the markup being misnested.
	 */
	private const OPTIONAL_END = array(
		'OPTION'   => true,
		'OPTGROUP' => true,
	);

	/**
	 * The reason that is counted for text inside each group, and for text after markup that is not understood.
	 */
	private const REASONS = array(
		'a'         => 'in_anchor',
		'h'         => 'in_heading',
		'code'      => 'in_code',
		'raw'       => 'in_script',
		'form'      => 'in_form',
		'embed'     => 'in_embedded',
		'uncertain' => 'uncertain_markup',
	);

	/**
	 * The elements whose edge is a place where a word cannot continue.
	 */
	private const BLOCKS = array(
		'P'          => true,
		'DIV'        => true,
		'LI'         => true,
		'UL'         => true,
		'OL'         => true,
		'DL'         => true,
		'DT'         => true,
		'DD'         => true,
		'TABLE'      => true,
		'THEAD'      => true,
		'TBODY'      => true,
		'TFOOT'      => true,
		'TR'         => true,
		'TD'         => true,
		'TH'         => true,
		'CAPTION'    => true,
		'BLOCKQUOTE' => true,
		'FIGURE'     => true,
		'FIGCAPTION' => true,
		'SECTION'    => true,
		'ARTICLE'    => true,
		'ASIDE'      => true,
		'HEADER'     => true,
		'FOOTER'     => true,
		'NAV'        => true,
		'MAIN'       => true,
		'ADDRESS'    => true,
		'DETAILS'    => true,
		'SUMMARY'    => true,
		'BR'         => true,
		'HR'         => true,
		'PRE'        => true,
		'H1'         => true,
		'H2'         => true,
		'H3'         => true,
		'H4'         => true,
		'H5'         => true,
		'H6'         => true,
		'FORM'       => true,
		'FIELDSET'   => true,
		'LEGEND'     => true,
	);

	/**
	 * A block delimiter: "wp:name {json}", "/wp:name" or "wp:name {json} /".
	 */
	private const BLOCK_COMMENT = '/^\s*(\/?)wp:([a-z][a-z0-9_\-]*(?:\/[a-z][a-z0-9_\-]*)?)(?:\s+(\{.*\}))?\s*(\/?)$/s';

	/**
	 * How the JSON of a block comment writes the characters it escapes, undone so an address can be looked for in it.
	 */
	private const JSON_ESCAPES = array(
		'\\/'     => '/',
		'\\u0026' => '&',
		'\\u003c' => '<',
		'\\u003e' => '>',
		'\\u0022' => '"',
	);

	/**
	 * Whether the tokenizer and the decoder of WordPress are there (they are in every supported version; this is the answer a caller asks before relying on them).
	 */
	public static function available(): bool {
		return class_exists( 'WP_HTML_Tag_Processor' ) && class_exists( 'WP_HTML_Decoder' ) && function_exists( 'mb_check_encoding' );
	}

	/**
	 * Plans the rewriting of the addresses of links.
	 *
	 * @param string  $html   The body.
	 * @param Closure $decide Receives the decoded href of a link and returns the decoded new href, or null when the link is not one to change.
	 * @param int     $limit  Largest body that is read, in bytes.
	 *
	 * @phpstan-param Closure(string): (string|null) $decide
	 */
	public function replace( string $html, Closure $decide, int $limit = Capacity::CONTENT_BYTES ): EditResult {
		$refused = self::gate( $html, $limit );

		if ( '' !== $refused ) {
			return EditResult::refused( $refused );
		}

		$scan = self::scan( $html );

		if ( null === $scan ) {
			return EditResult::refused( Code::UNREADABLE );
		}

		$edits   = array();
		$skips   = array();
		$matched = 0;
		$over    = false;

		foreach ( $scan['anchors'] as $anchor ) {
			$new = $decide( $anchor['href'] );

			if ( null === $new ) {
				continue;
			}

			++$matched;

			$edit = self::href_edit( $html, $anchor, $new );

			if ( is_string( $edit ) ) {
				$skips[ $edit ] = ( $skips[ $edit ] ?? 0 ) + 1;

				continue;
			}

			if ( count( $edits ) >= Capacity::EDITS ) {
				$over = true;

				break;
			}

			$edits[] = $edit;
		}

		return EditResult::read( $edits, $skips, array(), $over, $matched );
	}

	/**
	 * Plans the links that phrases become.
	 *
	 * @param string                $html       The body.
	 * @param array<int, InsertJob> $jobs       The phrases, in the order they are tried.
	 * @param bool                  $turkish    Whether the Turkish rule for the letter I applies to case-insensitive matching.
	 * @param Closure               $existing   Receives the decoded href of a link of the body and returns the post it points to, or null when it points to none of the targets.
	 * @param int                   $per_target Most links to one target the body may have, the existing ones included.
	 * @param int                   $total_max  Most links this call may add.
	 * @param int                   $limit      Largest body that is read, in bytes.
	 *
	 * @phpstan-param Closure(string): (int|null) $existing
	 */
	public function insert( string $html, array $jobs, bool $turkish, Closure $existing, int $per_target, int $total_max, int $limit = Capacity::CONTENT_BYTES ): EditResult {
		$refused = self::gate( $html, $limit );

		if ( '' !== $refused ) {
			return EditResult::refused( $refused );
		}

		$scan = self::scan( $html );

		if ( null === $scan ) {
			return EditResult::refused( Code::UNREADABLE );
		}

		$have = array();

		foreach ( $scan['anchors'] as $anchor ) {
			$target = $existing( $anchor['href'] );

			if ( null !== $target ) {
				$have[ $target ] = ( $have[ $target ] ?? 0 ) + 1;
			}
		}

		$state = array(
			'edits'      => array(),
			'skips'      => array(),
			'targets'    => array(),
			'matched'    => 0,
			'over'       => false,
			'budget'     => false,
			'candidates' => 0,
			'per_job'    => array(),
			'added'      => 0,
			'have'       => $have,
		);

		foreach ( $scan['texts'] as $node ) {
			if ( $node['length'] < Capacity::PHRASE_MIN ) {
				continue;
			}

			if ( ! $this->read_node( $html, $node, $jobs, $turkish, $per_target, $total_max, $state ) ) {
				break;
			}
		}

		if ( $state['budget'] ) {
			return EditResult::refused( Code::MATCH_BUDGET );
		}

		return EditResult::read( $state['edits'], $state['skips'], $state['targets'], $state['over'], $state['matched'] );
	}

	/**
	 * A piece of a body for a person to read in a fragment: the bytes between two offsets, cut on character boundaries.
	 *
	 * @param string $html   The body.
	 * @param int    $offset First byte.
	 * @param int    $length Number of bytes.
	 */
	public static function slice( string $html, int $offset, int $length ): string {
		return (string) mb_strcut( $html, max( 0, $offset ), max( 0, $length ), 'UTF-8' );
	}

	/**
	 * Why a body is not read, or an empty word when it is.
	 *
	 * @param string $html  The body.
	 * @param int    $limit Largest body that is read, in bytes.
	 */
	private static function gate( string $html, int $limit ): string {
		if ( ! self::available() ) {
			return Code::NO_ENGINE;
		}

		if ( strlen( $html ) > $limit ) {
			return Code::TOO_LARGE;
		}

		return mb_check_encoding( $html, 'UTF-8' ) ? '' : Code::INVALID_UTF8;
	}

	/**
	 * Reads the body once: every link with an address, and every text node with what surrounds it.
	 *
	 * @param string $html The body.
	 * @return array{anchors: array<int, array{start: int, length: int, href: string, json: string, risk: bool, context: string}>, texts: array<int, array{start: int, length: int, prev: string, next: string, skip: string}>}|null Null when the body could not be read to its end.
	 */
	private static function scan( string $html ): ?array {
		$reader    = new TokenReader( $html );
		$anchors   = array();
		$texts     = array();
		$stack     = array();
		$counts    = array(
			'a'     => 0,
			'h'     => 0,
			'code'  => 0,
			'raw'   => 0,
			'form'  => 0,
			'embed' => 0,
		);
		$uncertain = false;
		$blocks    = array();
		$blob      = '';
		$overflow  = false;
		$previous  = 'edge';
		$last      = null;
		$count     = 0;

		while ( $reader->next_token() ) {
			++$count;

			if ( $count > Capacity::TOKENS ) {
				return null;
			}

			$type  = $reader->get_token_type();
			$class = 'inline';

			if ( '#text' === $type ) {
				$span = $reader->current_span();

				if ( null === $span ) {
					return null;
				}

				$texts[]  = array(
					'start'  => $span[0],
					'length' => $span[1],
					'prev'   => $previous,
					'next'   => 'edge',
					'skip'   => self::context_reason( $counts, $uncertain ),
				);
				$last     = count( $texts ) - 1;
				$previous = 'text';

				continue;
			}

			if ( '#tag' === $type ) {
				$name   = (string) $reader->get_tag();
				$closer = $reader->is_tag_closer();

				if ( isset( self::WATCHED[ $name ] ) ) {
					if ( ! $closer ) {
						if ( count( $stack ) >= self::STACK ) {
							$uncertain = true;
						} else {
							$stack[] = $name;
							++$counts[ self::WATCHED[ $name ] ];
						}
					} else {
						$at = self::last_index( $stack, $name );

						if ( null !== $at ) {
							foreach ( array_splice( $stack, $at ) as $position => $popped ) {
								--$counts[ self::WATCHED[ $popped ] ];

								// An end tag that closes an element that is not the innermost one is misnested markup: a browser repairs it in ways this class does not
								// reproduce. The elements whose end tag HTML lets an author leave out (option, optgroup) are the one exception.
								if ( $position > 0 && ! isset( self::OPTIONAL_END[ $popped ] ) ) {
									$uncertain = true;
								}
							}
						}
					}
				}

				if ( 'A' === $name && ! $closer ) {
					$href = $reader->get_attribute( 'href' );
					$span = $reader->current_span();

					if ( is_string( $href ) && null !== $span ) {
						$anchors[] = array(
							'start'   => $span[0],
							'length'  => $span[1],
							'href'    => $href,
							'json'    => $blob,
							'risk'    => $overflow,
							'context' => self::anchor_context( $counts, $uncertain ),
						);
					}
				}

				$class = isset( self::BLOCKS[ $name ] ) ? 'block' : 'inline';
			} elseif ( '#comment' === $type && WP_HTML_Tag_Processor::COMMENT_AS_HTML_COMMENT === $reader->get_comment_type() ) {
				$inner = $reader->get_modifiable_text();

				if ( strlen( $inner ) <= 65536 && 1 === preg_match( self::BLOCK_COMMENT, $inner, $found ) ) {
					$class = 'block';

					if ( '/' === $found[1] ) {
						array_pop( $blocks );
					} elseif ( '/' !== $found[4] ) {
						if ( count( $blocks ) >= Capacity::BLOCK_DEPTH ) {
							$overflow = true;
						} else {
							$blocks[] = strtr( $found[3], self::JSON_ESCAPES );
						}
					}

					$blob = implode( "\n", $blocks );
				}
			}

			if ( null !== $last && 'text' === $previous ) {
				$texts[ $last ]['next'] = $class;
			}

			$previous = $class;
		}

		if ( $reader->paused_at_incomplete_token() ) {
			return null;
		}

		return array(
			'anchors' => $anchors,
			'texts'   => $texts,
		);
	}

	/**
	 * The position of the innermost open element of a name in the stack, null when none is open.
	 *
	 * @param array<int, string> $stack The open watched elements, outermost first.
	 * @param string             $name  The tag name.
	 */
	private static function last_index( array $stack, string $name ): ?int {
		for ( $index = count( $stack ) - 1; $index >= 0; --$index ) {
			if ( $stack[ $index ] === $name ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * The reason that text is not linked in the current place, empty when it may be.
	 *
	 * @param array<string, int> $counts    How many elements of each group are open.
	 * @param bool               $uncertain Whether the structure is no longer understood.
	 */
	private static function context_reason( array $counts, bool $uncertain ): string {
		if ( $uncertain ) {
			return self::REASONS['uncertain'];
		}

		foreach ( array( 'raw', 'a', 'h', 'code', 'form', 'embed' ) as $group ) {
			if ( $counts[ $group ] > 0 ) {
				return self::REASONS[ $group ];
			}
		}

		return '';
	}

	/**
	 * The reason that a link is not rewritten because of where it stands, empty when it may be.
	 *
	 * @param array<string, int> $counts    How many elements of each group are open.
	 * @param bool               $uncertain Whether the structure is no longer understood.
	 */
	private static function anchor_context( array $counts, bool $uncertain ): string {
		if ( $uncertain ) {
			return self::REASONS['uncertain'];
		}

		if ( $counts['raw'] > 0 ) {
			return self::REASONS['raw'];
		}

		return $counts['embed'] > 0 ? self::REASONS['embed'] : '';
	}

	/**
	 * The change of one link's address: the bytes of the old attribute value become the bytes of the new one. A string is the reason there is none.
	 *
	 * @param string $html    The body.
	 * @param array  $anchor  The link.
	 * @param string $address The decoded new address.
	 *
	 * @phpstan-param array{start: int, length: int, href: string, json: string, risk: bool, context: string} $anchor
	 */
	private static function href_edit( string $html, array $anchor, string $address ): Edit|string {
		if ( '' !== $anchor['context'] ) {
			return $anchor['context'];
		}

		// The old address in the JSON of a block that is open around the link: changing only the markup would make the block invalid in the editor.
		if ( $anchor['risk'] || ( '' !== $anchor['json'] && '' !== $anchor['href'] && str_contains( $anchor['json'], $anchor['href'] ) ) ) {
			return 'block_attribute';
		}

		$tag   = substr( $html, $anchor['start'], $anchor['length'] );
		$where = self::href_value( $tag );

		if ( null === $where ) {
			return 'href_unreadable';
		}

		$raw   = substr( $tag, $where[0], $where[1] );
		$inner = '' === $where[2] ? $raw : substr( $raw, 1, -1 );

		// The reader of WordPress and this reading of the tag must agree about the address, byte for byte once decoded; if they do not, nothing is changed.
		if ( WP_HTML_Decoder::decode_attribute( $inner ) !== $anchor['href'] ) {
			return 'href_unreadable';
		}

		$quote = "'" === $where[2] ? "'" : '"';
		$after = $quote . UrlCheck::attribute( $address ) . $quote;

		return $after === $raw ? 'unchanged' : new Edit( $anchor['start'] + $where[0], $raw, $after );
	}

	/**
	 * Where the value of the first "href" attribute of a start tag is: the offset in the tag, the length (quotes included) and the quote ("", "'" or none).
	 * The tag has already been found by the tokenizer; this follows its attribute rules (names end at white space, "/", ">" or "="; values are quoted or
	 * end at white space or ">"; the first of equal names wins) over that one tag only.
	 *
	 * @param string $tag The start tag, "<a ...>".
	 * @return array{0: int, 1: int, 2: string}|null Null when the tag has no href with a value.
	 */
	private static function href_value( string $tag ): ?array {
		$length = strlen( $tag );
		$at     = 1 + (int) strcspn( $tag, " \t\n\f\r/>", 1 );

		while ( $at < $length ) {
			$at += (int) strspn( $tag, " \t\n\f\r/", $at );

			if ( $at >= $length || '>' === $tag[ $at ] ) {
				return null;
			}

			$start = $at;
			$at   += 1 + (int) strcspn( $tag, " \t\n\f\r/>=", $at + 1 );
			$name  = strtolower( substr( $tag, $start, $at - $start ) );
			$at   += (int) strspn( $tag, " \t\n\f\r", $at );

			if ( $at >= $length || '=' !== $tag[ $at ] ) {
				if ( 'href' === $name ) {
					return null;
				}

				continue;
			}

			++$at;
			$at += (int) strspn( $tag, " \t\n\f\r", $at );

			if ( $at >= $length ) {
				return null;
			}

			$quote = $tag[ $at ];

			if ( '"' === $quote || "'" === $quote ) {
				$end = strpos( $tag, $quote, $at + 1 );

				if ( false === $end ) {
					return null;
				}

				$found = array( $at, $end - $at + 1, $quote );
				$at    = $end + 1;
			} else {
				$begin = $at;
				$at   += (int) strcspn( $tag, " \t\n\f\r>", $at );
				$found = array( $begin, $at - $begin, '' );
			}

			if ( 'href' === $name ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Finds and plans the phrases inside one text node.
	 *
	 * @param string                                                                   $html       The body.
	 * @param array{start: int, length: int, prev: string, next: string, skip: string} $node       The text node.
	 * @param array<int, InsertJob>                                                    $jobs       The phrases.
	 * @param bool                                                                     $turkish    Whether the Turkish rule for the letter I applies.
	 * @param int                                                                      $per_target Most links to one target.
	 * @param int                                                                      $total_max  Most links added.
	 * @param array<string, mixed>                                                     $state      The plan so far, extended in place.
	 * @return bool False when the plan must stop (more changes than one post may have, or the match budget was used up).
	 */
	private function read_node( string $html, array $node, array $jobs, bool $turkish, int $per_target, int $total_max, array &$state ): bool {
		// Atomic elements (scripts, styles, text areas ...) never reach here: they are not text. A script-like context is not read at all.
		if ( self::REASONS['raw'] === $node['skip'] || self::REASONS['embed'] === $node['skip'] ) {
			return true;
		}

		if ( $node['length'] > self::NODE_BYTES ) {
			$state['skips']['text_too_long'] = ( $state['skips']['text_too_long'] ?? 0 ) + 1;

			return true;
		}

		// Phrases whose limits are used up are not looked for any more: nothing they could find can be linked.
		$active = array();

		foreach ( $jobs as $index => $job ) {
			if ( ( $state['per_job'][ $index ] ?? 0 ) < $job->limit && ( $state['have'][ $job->target ] ?? 0 ) < $per_target && $state['added'] < $total_max ) {
				$active[ $index ] = $job;
			}
		}

		if ( array() === $active ) {
			return true;
		}

		$raw  = substr( $html, $node['start'], $node['length'] );
		$risk = self::node_risk( $raw );
		$skip = '' !== $node['skip'] ? $node['skip'] : $risk;

		// Text that is never linked (a heading, a link, code, a shortcode ...): only counted, and only the first occurrence of each phrase in the node.
		if ( '' !== $skip ) {
			$text = WP_HTML_Decoder::decode_text_node( $raw );

			foreach ( $active as $job ) {
				if ( array() !== PhraseMatcher::find( $text, $job->phrase, $job->sensitive, $turkish, 1 ) ) {
					$state['skips'][ $skip ] = ( $state['skips'][ $skip ] ?? 0 ) + 1;
				}
			}

			return true;
		}

		$map   = self::characters( $raw );
		$text  = implode( '', $map['chars'] );
		$found = array();
		$ready = array();

		foreach ( $active as $index => $job ) {
			$key           = $job->sensitive ? 1 : 0;
			$ready[ $key ] = $ready[ $key ] ?? PhraseMatcher::prepare( $text, $job->sensitive, $turkish );
			$hits          = PhraseMatcher::find( $text, $job->phrase, $job->sensitive, $turkish, Capacity::NODE_CANDIDATES + 1, $ready[ $key ] );

			$state['candidates'] += count( $hits );

			if ( count( $hits ) > Capacity::NODE_CANDIDATES || $state['candidates'] > Capacity::CANDIDATES ) {
				$state['budget'] = true;

				return false;
			}

			foreach ( $hits as $hit ) {
				$found[] = array(
					'job'    => $index,
					'start'  => $hit['start'],
					'length' => $hit['length'],
					'left'   => $hit['left_edge'],
					'right'  => $hit['right_edge'],
				);
			}
		}

		if ( array() === $found ) {
			return true;
		}

		usort(
			$found,
			static fn ( array $a, array $b ): int => array( $a['start'], -$a['length'], $a['job'] ) <=> array( $b['start'], -$b['length'], $b['job'] )
		);

		$last_end = -1;

		foreach ( $found as $hit ) {
			++$state['matched'];

			$job    = $jobs[ $hit['job'] ];
			$reason = self::hit_reason( $node, $hit, $map );

			if ( '' === $reason && $hit['start'] < $last_end ) {
				$reason = 'overlap';
			}

			if ( '' === $reason ) {
				if ( ( $state['per_job'][ $hit['job'] ] ?? 0 ) >= $job->limit ) {
					$reason = 'rule_limit';
				} elseif ( ( $state['have'][ $job->target ] ?? 0 ) >= $per_target ) {
					$reason = 'target_limit';
				} elseif ( $state['added'] >= $total_max ) {
					$reason = 'page_limit';
				}
			}

			if ( '' !== $reason ) {
				$state['skips'][ $reason ] = ( $state['skips'][ $reason ] ?? 0 ) + 1;

				continue;
			}

			if ( count( $state['edits'] ) >= Capacity::EDITS ) {
				$state['over'] = true;

				return false;
			}

			$from   = $map['starts'][ $hit['start'] ];
			$to     = $map['ends'][ $hit['start'] + $hit['length'] - 1 ];
			$phrase = substr( $raw, $from, $to - $from );

			$state['edits'][]                = new Edit( $node['start'] + $from, $phrase, '<a href="' . UrlCheck::attribute( $job->url ) . '">' . $phrase . '</a>' );
			$state['targets'][]              = $job->target;
			$state['per_job'][ $hit['job'] ] = ( $state['per_job'][ $hit['job'] ] ?? 0 ) + 1;
			$state['have'][ $job->target ]   = ( $state['have'][ $job->target ] ?? 0 ) + 1;
			++$state['added'];

			$last_end = $hit['start'] + $hit['length'];
		}

		return true;
	}

	/**
	 * Why an occurrence is not linked, an empty word when it may be.
	 *
	 * @param array{start: int, length: int, prev: string, next: string, skip: string}         $node The text node.
	 * @param array{job: int, start: int, length: int, left: bool, right: bool}                $hit  The occurrence.
	 * @param array{chars: array<int, string>, starts: array<int, int>, ends: array<int, int>} $map  The characters of the node and where each one is in its bytes.
	 */
	private static function hit_reason( array $node, array $hit, array $map ): string {
		$open = array( 'block', 'edge' );

		if ( ( $hit['left'] && ! in_array( $node['prev'], $open, true ) ) || ( $hit['right'] && ! in_array( $node['next'], $open, true ) ) ) {
			return 'inline_boundary';
		}

		$first = $hit['start'];
		$last  = $hit['start'] + $hit['length'] - 1;

		// A reference that stands for more than one character (or for one that is partly inside the phrase) cannot be cut in the middle.
		if ( ( $first > 0 && $map['starts'][ $first ] === $map['starts'][ $first - 1 ] ) || ( $last + 1 < count( $map['chars'] ) && $map['starts'][ $last ] === $map['starts'][ $last + 1 ] ) ) {
			return 'entity_boundary';
		}

		return '';
	}

	/**
	 * Whether a text node holds a shortcode or a template token, which makes its text something other than plain text.
	 *
	 * @param string $raw The raw bytes of the node.
	 */
	private static function node_risk( string $raw ): string {
		if ( false !== strpos( $raw, '[' ) && 1 === preg_match( '/\[\/?[A-Za-z_][A-Za-z0-9_\-]*[\s\]\/]/', $raw ) ) {
			return 'shortcode';
		}

		return 1 === preg_match( '/\{\{|\}\}|\[\[|\]\]|%%|\$\{|\{%|%\}|#\{|<\?|\?>/', $raw ) ? 'dynamic_tokens' : '';
	}

	/**
	 * The characters of a text node as the decoder of WordPress reads them, each with the byte range it came from. A reference that stands for several characters gives
	 * each of them the range of the whole reference.
	 *
	 * @param string $raw The raw bytes of the node (valid UTF-8).
	 * @return array{chars: array<int, string>, starts: array<int, int>, ends: array<int, int>}
	 */
	private static function characters( string $raw ): array {
		$chars  = array();
		$starts = array();
		$ends   = array();
		$at     = 0;
		$length = strlen( $raw );

		while ( $at < $length ) {
			if ( '&' === $raw[ $at ] ) {
				$size    = 0;
				$decoded = WP_HTML_Decoder::read_character_reference( 'data', $raw, $at, $size );

				if ( is_string( $decoded ) && $size > 0 ) {
					foreach ( mb_str_split( $decoded, 1, 'UTF-8' ) as $char ) {
						$chars[]  = $char;
						$starts[] = $at;
						$ends[]   = $at + $size;
					}

					$at += $size;

					continue;
				}
			}

			$lead     = ord( $raw[ $at ] );
			$size     = $lead < 0xC0 ? 1 : ( $lead < 0xE0 ? 2 : ( $lead < 0xF0 ? 3 : 4 ) );
			$chars[]  = substr( $raw, $at, $size );
			$starts[] = $at;
			$ends[]   = $at + $size;
			$at      += $size;
		}

		return array(
			'chars'  => $chars,
			'starts' => $starts,
			'ends'   => $ends,
		);
	}
}
