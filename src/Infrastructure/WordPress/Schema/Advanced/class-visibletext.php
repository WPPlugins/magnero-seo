<?php
/**
 * The visible content of one post, as evidence for the advanced schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use HashContext;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\VisibleEvidence;
use MagneroSEO\Domain\Text;
use WP_HTML_Decoder;
use WP_HTML_Processor;
use WP_Post;

/**
 * Answers the three questions of VisibleEvidence for one post from the stored content of that post, and from nothing else, looking only at text that a
 * visitor can see in the normal flow of the page.
 *
 * The content is read with the HTML parser of WordPress (WP_HTML_Processor, the fragment parser of the body context), which applies the real HTML rules
 * for raw text elements, void elements, character references and unquoted attributes. What counts as visible text: the text nodes of the content. Not
 * counted, whatever they say: comments (which includes the delimiters of blocks and their JSON attributes), attribute values, and everything inside a
 * script, style, textarea, title, template, noscript, iframe, object, svg, math, select, video, audio or canvas element, or inside an element hidden by
 * the "hidden" or "inert" attribute, by aria-hidden="true", by an inline style that says display:none, visibility:hidden or content-visibility:hidden (a
 * style with a comment or an escape is treated as hiding, because it cannot be read with certainty) or by one of the classes that mean the same (hidden,
 * d-none, is-hidden, sr-only, screen-reader-text, visually-hidden). A disclosure widget (details) counts as visible: the visitor can open it.
 *
 * What it does not know: how a theme, a stylesheet, a script, a page builder, a reusable block, a widget or another post changes what is shown. A shortcode
 * found in a visible position is evidence that the entry is meant to be printed there, not an observation of the rendered page, and no claim is made about
 * the HTML that is finally sent. Where the parser cannot read the content with certainty (it stops with an error, it meets an unsupported construct, the
 * content ends inside a token, or the parser is not available) the answer is refusal: nothing counts as visible and verifiable() is false, so the entry
 * is not written.
 *
 *  - shortcode(): the content holds a RAW shortcode token of the plugin with that entry identifier, and that very token stands in visible text (see
 *    SHORTCODE BY ORIGIN below; an escaped [[shortcode]], a token that only the decoded text shows and a token in an attribute, a comment or a hidden node do not count).
 *  - contains(): the visible text, without its shortcodes, in lower case with single spaces, holds the text after the same treatment. This one compares what a visitor
 *    reads, so the text is the decoded one (a character reference is the character it stands for); nothing of it was changed by the correction below.
 *  - verifiable(): the content is at most Limits::VISIBLE_CONTENT_BYTES bytes and could be read with certainty, and, when it holds a raw token of the shortcode at all,
 *    the tokens could be tied to their positions with certainty (see below).
 *
 * SHORTCODE BY ORIGIN. WordPress calls the callback of a shortcode when do_shortcode() finds, in the RAW stored text, a literal "[" followed by the literal name of the
 * registered tag (the text of a character reference such as "&#91;" is never a bracket for it, and neither is text that two tags put together). The visible text of the
 * parser is DECODED text joined from text nodes, so a regular expression run on it can find a token that WordPress would never call. The two questions "is there a raw
 * token" and "is there decoded visible text that reads like one" are therefore never asked separately. The raw token is the evidence, and what the parser says decides only
 * whether the place where that token stands is visible. The way they are tied:
 *
 *  1. Raw token. The gate of do_shortcode() (a "[" and the exact name of the tag, the name ended by a character that the name can not contain) and then the very regular
 *     expression of core (get_shortcode_regex() for this one tag name) are run on the RAW content, with the byte offsets of every match. Not executed: no callback, no filter,
 *     nothing of the registry of shortcodes is changed. The attributes of a token are read by shortcode_parse_atts() from the RAW text of the token, exactly as core reads them
 *     (quotes, brackets and character references in an attribute are what core makes of them and nothing else), and a token counts only with an "id" that is a text of the shape of
 *     an entry identifier (Limits::ID_PATTERN). "[[tag ...]]" is skipped as core skips it. What is tied to a position is the OPENING tag of the match, from its "[" to the "]" that
 *     closes it; the content between a pair of opening and closing tags is not looked at (the callback of the plugin ignores it).
 *  2. Text of the page, not a tag. The raw content is split the way do_shortcodes_in_html_tags() splits it (wp_html_split()); core leaves the shortcodes of the pieces that start
 *     with "<" (tags, comments, CDATA, whatever looks like one: "a < b [tag] > c" is one) out of the plain text pass, so an opening tag that does not lie wholly inside one piece that
 *     does not start with "<" is dropped.
 *  3. Position in the parser. Each remaining token is given two private markers: the "[" that opens it and the "]" that closes its opening tag are replaced, each in a copy of
 *     the raw content, by a private-use character that belongs to that token alone (a pair of characters of the supplementary private use area, taken from a block of which the
 *     content has no character at all, so that two tokens never share a marker and a marker is never a character that the content already holds). The copy is parsed with the same
 *     rules as the original, and a token is in a visible position when, in a visible text node of the copy, its two markers are there exactly once, the first before the second,
 *     and the decoded text between them is exactly what the raw text between the brackets decodes to (the same decoding that get_modifiable_text() applies to a text node). Both
 *     markers in one text node of the parser means the whole opening tag is in that one node: a tag, a comment or another node in between (a token cut by markup) puts them in different
 *     tokens of the parser, and a token in an attribute value, a comment, a script or a hidden element puts them where no visible text is read at all. The text of a node holds a
 *     marker only where this code put one: the content has no character of the block, and a character reference that decoded to one would make the signatures of step 4 differ.
 *  4. The copy parses like the original, or nothing is claimed. The markers are one character in place of one bracket and mean nothing to the parser, but that is not taken on faith:
 *     both parses compute a signature (a hash) of everything the walk uses, token by token (the kind of token, the name of a tag, whether it closes, its depth, whether it is hidden,
 *     the decoded text of a text node with the markers turned back into their brackets). The signatures must be equal. A copy that parses differently (a "]]>" or a "<![CDATA[" that
 *     lost a bracket, a character reference that decodes to one of the markers, any other change of the structure) refuses the whole answer, and so does a content that is not valid
 *     UTF-8, has no free block of marker characters, has more than MAX_MATCHES matches or more than MAX_CANDIDATES tokens with a usable identifier: verifiable() is false.
 *
 * The markers are an addressing device, not a secret and not a security claim: what makes a marker mean "this raw token" is that the content holds no such character,
 * that each token has its own pair, and that the equality of the signatures shows that the copy differs from the original in nothing but those characters.
 *
 * Limits, stated: no source offset of the parser exists in the public interface of WordPress, so none is used (no reflection, no private field, no subclass). The visibility of a
 * text node is what the walk below says it is; the classes and styles are not the CSS of the theme. Where core renders differently from this reading (a filter that changes the
 * content before do_shortcode(), a shortcode of another plugin that changes the text around the token, the block parser, or do_shortcodes_in_html_tags() running on a content that is
 * not this one) the answer follows the stored content only. A token inside the content of an enclosing pair of tags (the plugin does not use that form) is looked at by its opening
 * tag only. Cost: one more walk of the content, only when the content holds a raw "[" and the name of the tag.
 *
 * The walk is made once, the first time it is asked for.
 */
final class VisibleText implements VisibleEvidence {

	/**
	 * The elements whose content is never visible text: code, form controls, templates, foreign content and media fallbacks.
	 */
	private const INERT = array( 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'TEMPLATE', 'NOSCRIPT', 'IFRAME', 'OBJECT', 'SVG', 'MATH', 'SELECT', 'VIDEO', 'AUDIO', 'CANVAS' );

	/**
	 * The elements that separate words: a space is put around them so that the text of two blocks never runs together.
	 */
	private const BLOCK = array( 'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'BR', 'DD', 'DETAILS', 'DIV', 'DL', 'DT', 'FIELDSET', 'FIGCAPTION', 'FIGURE', 'FOOTER', 'FORM', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER', 'HR', 'LI', 'MAIN', 'NAV', 'OL', 'P', 'PRE', 'SECTION', 'SUMMARY', 'TABLE', 'TBODY', 'TD', 'TFOOT', 'TH', 'THEAD', 'TR', 'UL' );

	/**
	 * The classes that hide an element from view.
	 */
	private const HIDING_CLASSES = array( 'hidden', 'd-none', 'is-hidden', 'sr-only', 'screen-reader-text', 'visually-hidden' );

	/**
	 * The most matches of the shortcode expression one content may have before the tokens are not read at all, and the most of them with a usable identifier that are tied to a position.
	 */
	private const MAX_MATCHES    = 256;
	private const MAX_CANDIDATES = 64;

	/**
	 * The markers: pairs of characters of the supplementary private use area (U+F0000 on), taken from the first of MARKER_BLOCKS blocks of MARKER_BLOCK characters of which the content
	 * holds none. Their UTF-8 form always starts with the byte MARKER_LEAD, which is how a text that cannot hold one is passed by without a search.
	 */
	private const MARKER_BASE   = 0xF0000;
	private const MARKER_BLOCK  = 256;
	private const MARKER_BLOCKS = 8;
	private const MARKER_LEAD   = "\xF3";

	/**
	 * The visible text of the content, false when the content could not be read with certainty, null until it is asked for.
	 *
	 * @var string|false|null
	 */
	private string|false|null $visible = null;

	/**
	 * The signature of the walk of the content as it is (see the class comment), null until it is made or when the content could not be read.
	 *
	 * @var string|null
	 */
	private ?string $signature = null;

	/**
	 * The folded plain text for contains(), null until it is asked for.
	 *
	 * @var string|null
	 */
	private ?string $plain = null;

	/**
	 * The entry identifiers that a raw token of the shortcode in a visible position names, false when the tokens could not be tied to their positions with certainty, null until it is asked for.
	 *
	 * @var array<string, true>|false|null
	 */
	private array|false|null $origins = null;

	/**
	 * Creates the evidence.
	 *
	 * @param string $content The stored content of the post.
	 */
	private function __construct( private readonly string $content ) {
	}

	/**
	 * The evidence of a post.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function for_post( WP_Post $post ): self {
		return new self( (string) $post->post_content );
	}

	/**
	 * The evidence of a text (for a caller that already has the content).
	 *
	 * @param string $content The content.
	 */
	public static function of( string $content ): self {
		return new self( $content );
	}

	/**
	 * Whether the comparison can be made: the content is not too large and could be read with certainty, and its raw tokens of the shortcode (when it has any) could be tied to their positions.
	 */
	public function verifiable(): bool {
		return null !== $this->text() && false !== $this->origins();
	}

	/**
	 * Whether the content holds a raw token of the shortcode of an entry in a visible position (see the class comment).
	 *
	 * @param string $entry_id The identifier of the entry.
	 */
	public function shortcode( string $entry_id ): bool {
		$origins = $this->origins();

		return is_array( $origins ) && isset( $origins[ $entry_id ] );
	}

	/**
	 * Whether the visible text holds a text.
	 *
	 * @param string $text The text.
	 */
	public function contains( string $text ): bool {
		$visible = $this->text();

		if ( null === $visible ) {
			return false;
		}

		$needle = self::fold( $text );

		if ( '' === $needle ) {
			return false;
		}

		if ( null === $this->plain ) {
			$this->plain = self::fold( strip_shortcodes( $visible ) );
		}

		return str_contains( $this->plain, $needle );
	}

	/**
	 * The visible text of the content, or null when the content is too large or could not be read with certainty.
	 */
	private function text(): ?string {
		if ( null === $this->visible ) {
			$this->read();
		}

		return false === $this->visible ? null : $this->visible;
	}

	/**
	 * Makes the walk of the content as it is, and keeps its visible text and its signature.
	 */
	private function read(): void {
		$scan = strlen( $this->content ) > Limits::VISIBLE_CONTENT_BYTES ? false : self::scan( $this->content, true, array(), array() );

		$this->visible   = false === $scan ? false : $scan['visible'];
		$this->signature = false === $scan ? null : $scan['signature'];
	}

	/**
	 * The entry identifiers of the raw tokens that stand in visible text, or false when that could not be established with certainty. Asked once.
	 *
	 * @return array<string, true>|false
	 */
	private function origins(): array|false {
		if ( null === $this->origins ) {
			$this->origins = null === $this->text() ? false : $this->correlate();
		}

		return $this->origins;
	}

	/**
	 * Ties the raw tokens of the shortcode to the visible text of the parser (see the class comment).
	 *
	 * @return array<string, true>|false The identifiers named by a token in a visible position; false when the tokens could not be tied to their positions with certainty.
	 */
	private function correlate(): array|false {
		$content   = $this->content;
		$signature = $this->signature;

		// Nothing to tie without the text of an opening bracket and the name of the tag in the raw content (a quick look before the expression of the gate).
		if ( ! str_contains( $content, '[' . Names::SHORTCODE ) ) {
			return array();
		}

		// The gate of do_shortcode(): without "[" and the exact name of the tag (a name ends where a character that it can not contain starts) core does not even look for the tag.
		$gate = preg_match( '@\[' . preg_quote( Names::SHORTCODE, '@' ) . '(?![^<>&/\[\]\x00-\x20=])@', $content );

		if ( false === $gate ) {
			return false;
		}

		if ( 0 === $gate ) {
			return array();
		}

		$candidates = self::in_text( $content, self::tokens( $content ) );

		if ( false === $candidates ) {
			return false;
		}

		if ( array() === $candidates ) {
			return array();
		}

		$base = self::marker_base( $content );

		if ( null === $signature || null === $base || ! class_exists( WP_HTML_Decoder::class ) ) {
			return false;
		}

		$marked = '';
		$cursor = 0;
		$unmark = array();
		$pairs  = array();
		$ids    = array();

		foreach ( $candidates as $index => $candidate ) {
			$first = mb_chr( $base + 2 * $index, 'UTF-8' );
			$last  = mb_chr( $base + 2 * $index + 1, 'UTF-8' );

			if ( false === $first || false === $last ) {
				return false;
			}

			// What stands between the opening bracket and the closing bracket of the opening tag, as it is written in the raw content.
			$middle = substr( $content, $candidate['start'] + 1, $candidate['end'] - $candidate['start'] - 2 );

			$marked .= substr( $content, $cursor, $candidate['start'] - $cursor ) . $first . $middle . $last;

			$cursor = $candidate['end'];

			$unmark[ $first ] = '[';
			$unmark[ $last ]  = ']';
			$pairs[ $first ]  = array( $last, self::as_text( $middle ) );
			$ids[ $first ]    = $candidate['id'];
		}

		$marked .= substr( $content, $cursor );

		$scan = self::scan( $marked, false, $unmark, $pairs );

		// The copy has to parse exactly like the original, the markers aside, or nothing is claimed.
		if ( false === $scan || ! hash_equals( $signature, $scan['signature'] ) ) {
			return false;
		}

		$origins = array();

		foreach ( $scan['proven'] as $first ) {
			$origins[ $ids[ $first ] ] = true;
		}

		return $origins;
	}

	/**
	 * The opening tags of the raw tokens of the shortcode, as the regular expression of core finds them in the raw content: the offset of the "[" that opens the tag, the offset after the "]"
	 * that closes it and the identifier. Escaped tokens, tokens without an identifier of the shape of an entry's and tokens that do not close their opening tag are left out.
	 *
	 * @param string $content The raw content.
	 * @return list<array{start: int, end: int, id: string}>|false The tokens in the order of the content; false when the expression fails (a limit of the regular expression engine) or there are more matches or tokens than MAX_MATCHES and MAX_CANDIDATES.
	 */
	private static function tokens( string $content ): array|false {
		$found = preg_match_all( '/' . get_shortcode_regex( array( Names::SHORTCODE ) ) . '/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		if ( false === $found || $found > self::MAX_MATCHES ) {
			return false;
		}

		$tokens = array();

		foreach ( $matches as $match ) {
			// "[[tag]]" is the way to write the tag itself, not to use it.
			if ( '[' === $match[1][0] && ']' === ( $match[6][0] ?? '' ) ) {
				continue;
			}

			$attributes = shortcode_parse_atts( $match[3][0] );
			$id         = is_array( $attributes ) ? ( $attributes['id'] ?? null ) : null;

			if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
				continue;
			}

			$start = $match[0][1];
			$end   = $match[3][1] + strlen( $match[3][0] ) + ( '/' === ( $match[4][0] ?? '' ) ? 2 : 1 );

			if ( '[' !== ( $content[ $start ] ?? '' ) || ']' !== ( $content[ $end - 1 ] ?? '' ) || $end - $start < 3 ) {
				return false;
			}

			$tokens[] = array(
				'start' => $start,
				'end'   => $end,
				'id'    => $id,
			);

			if ( count( $tokens ) > self::MAX_CANDIDATES ) {
				return false;
			}
		}

		return $tokens;
	}

	/**
	 * The tokens whose whole opening tag lies in one piece of the raw content that is plain text for do_shortcodes_in_html_tags(): a piece of wp_html_split() that does not start with "<".
	 *
	 * @param string                  $content The raw content.
	 * @param array<int, mixed>|false $tokens  The tokens, in the order of the content, or false when they could not be read.
	 * @return array<int, mixed>|false False when the tokens could not be read or the pieces do not add up to the content.
	 *
	 * @phpstan-param list<array{start: int, end: int, id: string}>|false $tokens
	 * @phpstan-return list<array{start: int, end: int, id: string}>|false
	 */
	private static function in_text( string $content, array|false $tokens ): array|false {
		if ( false === $tokens ) {
			return false;
		}

		if ( array() === $tokens ) {
			return array();
		}

		$pieces = wp_html_split( $content );

		if ( ! is_array( $pieces ) ) {
			return false;
		}

		$kept   = array();
		$offset = 0;
		$next   = 0;

		foreach ( $pieces as $piece ) {
			$limit = $offset + strlen( $piece );

			while ( isset( $tokens[ $next ] ) && $tokens[ $next ]['start'] < $limit ) {
				$token = $tokens[ $next ];

				if ( '' !== $piece && '<' !== $piece[0] && $token['start'] >= $offset && $token['end'] <= $limit ) {
					$kept[] = $token;
				}

				++$next;
			}

			$offset = $limit;
		}

		return strlen( $content ) === $offset && ! isset( $tokens[ $next ] ) ? $kept : false;
	}

	/**
	 * The first character of the first block of private-use characters of which the content holds none (so that no character of a marker can be one that the content already has),
	 * as a code point; null when every block is used, or the content is not valid UTF-8 and so can not be searched by character.
	 *
	 * @param string $content The raw content.
	 */
	private static function marker_base( string $content ): ?int {
		for ( $block = 0; $block < self::MARKER_BLOCKS; ++$block ) {
			$base  = self::MARKER_BASE + $block * self::MARKER_BLOCK;
			$found = preg_match( sprintf( '/[\x{%X}-\x{%X}]/u', $base, $base + self::MARKER_BLOCK - 1 ), $content );

			if ( false === $found ) {
				return null;
			}

			if ( 0 === $found ) {
				return $base;
			}
		}

		return null;
	}

	/**
	 * A raw text as the parser reads it as a text node of the HTML namespace: the line ends as one, the character references decoded, the NUL bytes gone (the steps of
	 * get_modifiable_text() for such a node, with the decoder of core).
	 *
	 * @param string $raw The raw text.
	 */
	private static function as_text( string $raw ): string {
		return str_replace( "\x00", '', WP_HTML_Decoder::decode_text_node( str_replace( array( "\r\n", "\r" ), "\n", $raw ) ) );
	}

	/**
	 * Walks a content token by token with the HTML parser of WordPress and gathers the text that is in a visible position, and a signature of what was seen.
	 *
	 * @param string                            $html    The content, or its copy with the markers.
	 * @param bool                              $collect Whether the visible text is wanted.
	 * @param array<string, string>             $unmark  The marker characters of the copy, each with the bracket it stands for (none for the content as it is).
	 * @param array<string, array<int, string>> $pairs   The first marker of each token with its second marker and the decoded text between them (none for the content as it is).
	 * @return array<string, mixed>|false The visible text with its shortcodes (an empty text when it is not wanted), the signature, and the first markers of the tokens that stand in a visible text node with their
	 *                                    second marker and their decoded text; false when the content could not be read with certainty.
	 *
	 * @phpstan-param array<string, array{0: string, 1: string}> $pairs
	 * @phpstan-return array{visible: string, signature: string, proven: list<string>}|false
	 */
	private static function scan( string $html, bool $collect, array $unmark, array $pairs ): array|false {
		if ( ! class_exists( WP_HTML_Processor::class ) ) {
			return false;
		}

		$processor = WP_HTML_Processor::create_fragment( $html );

		if ( null === $processor ) {
			return false;
		}

		$context = hash_init( 'sha256' );
		$out     = '';
		$hidden  = null;
		$proven  = array();

		while ( $processor->next_token() ) {
			$type  = (string) $processor->get_token_type();
			$depth = $processor->get_current_depth();

			if ( '#text' === $type ) {
				$text = $processor->get_modifiable_text();

				self::sign( $context, $type, '', false, $depth, null !== $hidden, $unmark, $text );

				if ( null === $hidden ) {
					$out .= $collect ? $text : '';

					if ( array() !== $pairs && str_contains( $text, self::MARKER_LEAD ) ) {
						self::pair( $text, $pairs, $proven );
					}
				}

				continue;
			}

			// Comments, doctypes, CDATA sections and every other kind of token are never text.
			if ( '#tag' !== $type ) {
				self::sign( $context, $type, '', false, $depth, null !== $hidden, $unmark, '' );

				continue;
			}

			$tag    = (string) $processor->get_tag();
			$closer = $processor->is_tag_closer();

			if ( $closer ) {
				if ( null !== $hidden && $depth < $hidden ) {
					$hidden = null;
				}

				$out .= null === $hidden && in_array( $tag, self::BLOCK, true ) ? ' ' : '';
			} elseif ( null === $hidden ) {
				// An element without a closing tag (void) cannot hold anything, so it cannot hide anything.
				if ( ( in_array( $tag, self::INERT, true ) || self::hides( $processor ) ) && false !== $processor->expects_closer() ) {
					$hidden = $depth;
				} else {
					$out .= in_array( $tag, self::BLOCK, true ) ? ' ' : '';
				}
			}

			self::sign( $context, $type, $tag, $closer, $depth, null !== $hidden, $unmark, '' );
		}

		if ( null !== $processor->get_last_error() || $processor->paused_at_incomplete_token() ) {
			return false;
		}

		return array(
			'visible'   => $out,
			'signature' => hash_final( $context ),
			'proven'    => array_keys( $proven ),
		);
	}

	/**
	 * Adds one token to the signature: its kind, its name, whether it closes, its depth, whether it is hidden and its text, with the markers turned back into the brackets they replaced
	 * (so that the copy and the original give the same signature exactly when they differ in nothing else).
	 *
	 * @param HashContext           $context The signature in the making.
	 * @param string                $kind    The kind of the token.
	 * @param string                $name    The name of a tag, an empty text for any other token.
	 * @param bool                  $closer  Whether the token closes a tag.
	 * @param int                   $depth   The depth of the token.
	 * @param bool                  $hidden  Whether the token is in a hidden element or opens one.
	 * @param array<string, string> $unmark  The markers and the brackets they replaced.
	 * @param string                $text    The decoded text of a text node, an empty text for any other token.
	 */
	private static function sign( HashContext $context, string $kind, string $name, bool $closer, int $depth, bool $hidden, array $unmark, string $text ): void {
		if ( array() !== $unmark ) {
			$name = str_contains( $name, self::MARKER_LEAD ) ? strtr( $name, $unmark ) : $name;
			$text = str_contains( $text, self::MARKER_LEAD ) ? strtr( $text, $unmark ) : $text;
		}

		hash_update( $context, $kind . "\x1f" . $name . "\x1f" . ( $closer ? '1' : '0' ) . "\x1f" . $depth . "\x1f" . ( $hidden ? '1' : '0' ) . "\x1f" . strlen( $text ) . ':' . $text . "\x1e" );
	}

	/**
	 * Notes the tokens whose two markers stand in one visible text node as they were written: each once, the first before the second, with exactly the decoded raw text between them.
	 *
	 * @param string                            $text   The decoded text of a visible text node.
	 * @param array<string, array<int, string>> $pairs  The first marker of each token with its second marker and the decoded text between them.
	 * @param array<string, true>               $proven The first markers that were noted: this call adds to it.
	 *
	 * @phpstan-param array<string, array{0: string, 1: string}> $pairs
	 */
	private static function pair( string $text, array $pairs, array &$proven ): void {
		foreach ( $pairs as $first => $pair ) {
			$first = (string) $first;
			$at    = strpos( $text, $first );

			if ( false === $at || 1 !== substr_count( $text, $first ) ) {
				continue;
			}

			$from = $at + strlen( $first );
			$to   = strpos( $text, $pair[0], $from );

			if ( false === $to || 1 !== substr_count( $text, $pair[0] ) ) {
				continue;
			}

			if ( substr( $text, $from, $to - $from ) === $pair[1] ) {
				$proven[ $first ] = true;
			}
		}
	}

	/**
	 * Whether the element the parser is at hides itself and its content from view.
	 *
	 * @param WP_HTML_Processor $processor The parser, at an opening tag.
	 */
	private static function hides( WP_HTML_Processor $processor ): bool {
		if ( null !== $processor->get_attribute( 'hidden' ) || null !== $processor->get_attribute( 'inert' ) ) {
			return true;
		}

		$aria = $processor->get_attribute( 'aria-hidden' );

		if ( is_string( $aria ) && 'true' === strtolower( trim( $aria ) ) ) {
			return true;
		}

		$style = $processor->get_attribute( 'style' );

		if ( is_string( $style ) ) {
			// A style with a comment or an escape cannot be read with certainty, so it counts as hiding.
			if ( str_contains( $style, '/*' ) || str_contains( $style, '\\' ) ) {
				return true;
			}

			if ( 1 === preg_match( '/(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse)|content-visibility\s*:\s*hidden)/i', $style ) ) {
				return true;
			}
		}

		$class = $processor->get_attribute( 'class' );

		if ( is_string( $class ) ) {
			$names = preg_split( '/\s+/', strtolower( trim( $class ) ) );

			foreach ( false === $names ? array() : $names as $name ) {
				if ( in_array( $name, self::HIDING_CLASSES, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * A text made comparable: tags and entities resolved, white space single, lower case.
	 *
	 * @param string $text The text.
	 */
	private static function fold( string $text ): string {
		return mb_strtolower( Text::from_html( $text ), 'UTF-8' );
	}
}
