<?php
/**
 * The edit of the head of a Web Story document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use JsonException;
use MagneroSEO\Domain\Presentation\RobotsTag;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Schema\Identity;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use RuntimeException;
use Throwable;

/**
 * Applies a snapshot to the head of the DOM of a story: the title, the description, the canonical link and the robots tag (metadata module), the Open Graph and Twitter tags (social module) and the
 * structured data (schema module). It is the one editor that both sanitizers (the Web Stories plugin's own and the one of the official AMP plugin) call, so the two paths cannot differ.
 *
 * What it touches and what it never touches:
 *
 *  - only children of the head, and only the tags a module owns while that module is on. A module that is off leaves its tags exactly as the document has them. The body is never read or written, apart from
 *    three attributes of the amp-story element (publisher, publisher-logo-src, poster-portrait-src), which are READ, once, to give the schema a publisher, a logo and a poster when the document has no vendor
 *    script (a story saved before the markers existed, whose vendor head writer did not run). Nothing is serialized, parsed again or moved: the vendor's optimizer, styles, scripts and the story itself stay as the
 *    vendor left them;
 *  - the title, the description and the canonical link are written in place, as ONE tag each (a second one is removed, the position of the first is kept); a canonical link is written only for a public story the
 *    shared decision does not say noindex for, so a noindex story keeps the vendor's own link (AMP requires one) and never gets a custom address from this product. A value that the shared decision does not
 *    have (an empty description) leaves the vendor's tag as it is;
 *  - the robots tag only ever gains restrictions: noindex and nofollow are added (and a contradicting "index", "follow" or "all" is removed) when the shared decision or the final wp_robots directives say so,
 *    for a story that is not public always; the other directives of the vendor's tag, core's included, are kept. The final wp_robots directives (closed to plain names and values by the shared RobotsTag, asked
 *    live by the bridge) are merged in while the metadata module owns the tag, so a document without a robots tag (a story whose vendor head writer did not run) gets them: a directive with a value
 *    (max-snippet, max-image-preview, ...) that the document's tag already has is not changed, one it lacks is added;
 *  - the social tags of the snapshot replace the vendor tags of the same name (a tag of the vendor with another name stays, so a poster the shared decision does not know is not lost); a story that is not
 *    public loses its Open Graph, article and Twitter tags while the social module owns them, and gets none of the product's;
 *  - the structured data: the one script of the product (recognised by the identifiers of its own nodes) and the vendor's story article (a top level Article, recognised by the address it names) are replaced by ONE
 *    script written from StoryGraph::merge(); every other script (another plugin's data) stays. A story that is not public, a story that is noindex (by the shared decision or the final robots directives, whatever
 *    state the graph is in), a graph the projection did not give and a graph that StoryGraph refuses leave NO story script while the schema module owns it (never the vendor's fallback, never a partial graph);
 *    a graph that could not be built while nothing says noindex leaves the head's scripts exactly as they are. A head with a script that cannot be read as JSON, or with more than one story article, is left
 *    as it is, with a fixed diagnostic, because one owner cannot be proved. A second pass over a document the product already edited reads the story's own part (dates, poster, publisher with logo, products)
 *    back from its earlier script through the same closed shape and builds the graph again from the current snapshot: the same snapshot gives the same graph, a changed one a refreshed graph;
 *
 * Every tag it writes is a DOM node with escaped text or attributes (the JSON of the script has its tag, ampersand and quote characters written as hexadecimal escapes). Nothing is echoed. A head that is
 * missing is reported and nothing is created. The diagnostics are fixed codes; no address, name or value of the document reaches them.
 *
 * The limits are stated, not hidden: the order of the sanitizers of the vendor decides what runs after this editor (the vendor's validator may still remove a tag it does not allow, which this class cannot see),
 * and a robots tag that core or another plugin writes after the DOM stage is out of its reach.
 */
final class HeadEditor {

	/**
	 * Most scripts of the head that are looked at; more is a head that is not edited.
	 */
	public const MAX_SCRIPTS = 32;

	/**
	 * Longest script that is read as JSON, in bytes.
	 */
	public const MAX_SCRIPT_BYTES = 262144;

	/**
	 * Longest attribute value that is read, in bytes.
	 */
	public const MAX_ATTRIBUTE_BYTES = 8192;

	/**
	 * Deepest JSON that is decoded.
	 */
	private const JSON_DEPTH = 32;

	/**
	 * The part of an identifier that marks a node of the product's own graph.
	 */
	private const OWN_MARK = '#magneroseo-';

	/**
	 * The directives that the product's one union of directives (Robots::merge_directives()) merges by its own rules.
	 */
	private const MERGED = array( 'nosnippet', 'noimageindex', 'notranslate', 'noarchive', 'max-snippet', 'max-video-preview', 'max-image-preview', 'unavailable_after' );

	/**
	 * Letters of the two cases, for the case insensitive attribute tests of XPath 1.0.
	 */
	private const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/**
	 * Letters of the two cases, for the case insensitive attribute tests of XPath 1.0.
	 */
	private const LOWER = 'abcdefghijklmnopqrstuvwxyz';

	/**
	 * The document has no head.
	 */
	public const HEAD_MISSING = 'head_missing';

	/**
	 * The head has more scripts than are looked at; the structured data is not edited.
	 */
	public const SCHEMA_SCAN_BOUND = 'schema_scan_bound';

	/**
	 * A structured data script of the head cannot be read as JSON; one owner cannot be proved and the structured data is not edited.
	 */
	public const SCHEMA_UNREADABLE = 'schema_unreadable';

	/**
	 * The head has more than one story article; the structured data is not edited.
	 */
	public const SCHEMA_AMBIGUOUS = 'schema_ambiguous';

	/**
	 * The story gets no structured data of the product, and the vendor's story article was removed.
	 */
	public const SCHEMA_WITHHELD = 'schema_withheld';

	/**
	 * The graph was refused (StoryGraph's code follows), the vendor's story article was removed and nothing was written.
	 */
	public const SCHEMA_REFUSED = 'schema_refused';

	/**
	 * The projection could not give the graph of a public story; the head's structured data is left as it is.
	 */
	public const SCHEMA_UNAVAILABLE = 'schema_unavailable';

	/**
	 * The edit of one part stopped on an error of the DOM; the code is followed by the part.
	 */
	public const EDIT_FAILED = 'edit_failed';

	/**
	 * The fixed codes of the last apply().
	 *
	 * @var list<string>
	 */
	private array $diagnostics = array();

	/**
	 * Applies the snapshot the sanitizer was given to the document it was given, whatever else it was given. Anything that is not a DOM document or a snapshot is left alone, and a failure
	 * ends the edit: the document is never half trusted and no exception reaches the vendor's pipeline.
	 *
	 * @param mixed $document The DOM document of the sanitizer.
	 * @param mixed $args     The arguments of the sanitizer.
	 * @return list<string> The fixed codes of the edit.
	 */
	public static function run( mixed $document, mixed $args ): array {
		if ( ! $document instanceof DOMDocument || ! is_array( $args ) || ! ( $args['magnero_snapshot'] ?? null ) instanceof Snapshot ) {
			return array();
		}

		$editor = new self();

		try {
			$editor->apply( $document, $args['magnero_snapshot'] );
		} catch ( Throwable ) {
			return array( self::EDIT_FAILED );
		}

		return $editor->diagnostics();
	}

	/**
	 * The fixed codes of the last apply().
	 *
	 * @return list<string>
	 */
	public function diagnostics(): array {
		return $this->diagnostics;
	}

	/**
	 * Applies the snapshot to the head of the document.
	 *
	 * @param DOMDocument $document The document.
	 * @param Snapshot    $snapshot What the modules own and, for a public story, the shared values.
	 */
	public function apply( DOMDocument $document, Snapshot $snapshot ): void {
		$this->diagnostics = array();

		if ( ! $snapshot->owns() ) {
			return;
		}

		$head = $document->getElementsByTagName( 'head' )->item( 0 );

		if ( ! $head instanceof DOMElement ) {
			$this->diagnostics[] = self::HEAD_MISSING;

			return;
		}

		$xpath = new DOMXPath( $document );

		foreach ( array(
			'metadata' => $snapshot->metadata,
			'social'   => $snapshot->social,
			'schema'   => $snapshot->schema,
		) as $part => $owned ) {
			if ( ! $owned ) {
				continue;
			}

			try {
				match ( $part ) {
					'metadata' => $this->metadata( $document, $head, $xpath, $snapshot ),
					'social' => $this->social( $document, $head, $xpath, $snapshot ),
					default => $this->schema( $document, $head, $xpath, $snapshot ),
				};
			} catch ( Throwable ) {
				$this->diagnostics[] = self::EDIT_FAILED . ':' . $part;
			}
		}
	}

	/**
	 * The title, the description, the canonical link and the robots tag.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param Snapshot    $snapshot The snapshot.
	 */
	private function metadata( DOMDocument $document, DOMElement $head, DOMXPath $xpath, Snapshot $snapshot ): void {
		if ( $snapshot->is_public() ) {
			if ( is_string( $snapshot->title ) && '' !== $snapshot->title ) {
				$this->write_title( $document, $head, $xpath, $snapshot->title );
			}

			if ( is_string( $snapshot->description ) && '' !== $snapshot->description ) {
				$this->write_description( $document, $head, $xpath, $snapshot->description );
			}

			// Like the head output of normal pages, a custom canonical address is never given to a page whose decision (the shared one or the final wp_robots directives) says noindex.
			$canonical = $snapshot->noindex || $snapshot->final_noindex || ! is_string( $snapshot->canonical ) ? null : Url::sanitize( $snapshot->canonical );

			if ( null !== $canonical ) {
				$this->write_canonical( $document, $head, $xpath, $canonical );
			}
		}

		$this->write_robots( $document, $head, $xpath, $snapshot );
	}

	/**
	 * Writes the one title.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param string      $text     The plain title.
	 */
	private function write_title( DOMDocument $document, DOMElement $head, DOMXPath $xpath, string $text ): void {
		$titles = $this->children( $xpath, $head, './title' );
		$first  = array_shift( $titles );

		if ( ! $first instanceof DOMElement ) {
			$title = $document->createElement( 'title' );
			$title->appendChild( $document->createTextNode( $text ) );
			$this->insert( $head, $title );

			return;
		}

		if ( $first->textContent !== $text ) {
			while ( $first->firstChild instanceof DOMNode ) {
				$first->removeChild( $first->firstChild );
			}

			$first->appendChild( $document->createTextNode( $text ) );
		}

		$this->remove( $titles );
	}

	/**
	 * Writes the one meta description.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param string      $text     The description.
	 */
	private function write_description( DOMDocument $document, DOMElement $head, DOMXPath $xpath, string $text ): void {
		$tags  = $this->children( $xpath, $head, './meta[translate(@name,"' . self::UPPER . '","' . self::LOWER . '")="description"]' );
		$first = array_shift( $tags );

		if ( ! $first instanceof DOMElement ) {
			$meta = $document->createElement( 'meta' );
			$meta->setAttribute( 'name', 'description' );
			$meta->setAttribute( 'content', $text );
			$this->insert( $head, $meta );

			return;
		}

		$first->setAttribute( 'content', $text );
		$this->remove( $tags );
	}

	/**
	 * Writes the one canonical link.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param string      $url      The accepted canonical address.
	 */
	private function write_canonical( DOMDocument $document, DOMElement $head, DOMXPath $xpath, string $url ): void {
		$tags  = $this->children( $xpath, $head, './link[contains(concat(" ",normalize-space(translate(@rel,"' . self::UPPER . '","' . self::LOWER . '"))," ")," canonical ")]' );
		$first = array_shift( $tags );

		if ( ! $first instanceof DOMElement ) {
			$link = $document->createElement( 'link' );
			$link->setAttribute( 'rel', 'canonical' );
			$link->setAttribute( 'href', $url );
			$this->insert( $head, $link );

			return;
		}

		$first->setAttribute( 'href', $url );
		$this->remove( $tags );
	}

	/**
	 * Adds the restrictions of the shared decision to the robots tag, or writes the tag.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param Snapshot    $snapshot The snapshot.
	 */
	private function write_robots( DOMDocument $document, DOMElement $head, DOMXPath $xpath, Snapshot $snapshot ): void {
		$public = $snapshot->is_public();
		$tags   = $this->children( $xpath, $head, './meta[translate(@name,"' . self::UPPER . '","' . self::LOWER . '")="robots"]' );
		$base   = array();

		// The directives of every robots tag of the document, as one map. A directive that two tags both have is merged the restrictive way, like every other union of directives here.
		foreach ( $tags as $tag ) {
			$base = self::union( $base, self::directives( $tag->getAttribute( 'content' ) ) );
		}

		// The directives the shared decision contributes, then the final wp_robots directives (core's and every other callback's, closed by the bridge): the RESTRICTIVE union of the document's tag and
		// both. A document without a robots tag (a story whose vendor head writer did not run) gets them, and a valued directive (max-snippet, max-image-preview, ...) that the tag has keeps whichever
		// value restricts more, so neither a saved value nor a live one can loosen the other.
		$map = self::union( $base, $public ? self::directives( $snapshot->robots ) : array() );
		$map = self::union( $map, self::directives( $snapshot->final_robots ) );

		if ( ! $public || $snapshot->noindex || $snapshot->final_noindex ) {
			$map = self::restrict( $map, 'noindex', array( 'index', 'all' ) );
		}

		if ( ! $public || $snapshot->nofollow || $snapshot->final_nofollow ) {
			$map = self::restrict( $map, 'nofollow', array( 'follow', 'all' ) );
		}

		if ( array() === $map || ( 1 === count( $tags ) && $map === $base ) ) {
			return;
		}

		$first = array_shift( $tags );

		if ( ! $first instanceof DOMElement ) {
			$first = $document->createElement( 'meta' );
			$first->setAttribute( 'name', 'robots' );
			$this->insert( $head, $first );
		}

		$first->setAttribute( 'content', RobotsTag::content( $map ) );
		$this->remove( $tags );
	}

	/**
	 * The directives of a robots content as a map, the way the wp_robots filter keeps them: the name (lower case) to true for a bare directive, or to its value for a directive with one ("max-snippet:50"),
	 * the value exactly as written (an "unavailable_after" moment keeps its capital letters). A directive that appears twice is merged the restrictive way. Nothing for a content that is too long.
	 *
	 * @param string $content The content of a robots tag.
	 * @return array<string, string|true>
	 */
	private static function directives( string $content ): array {
		if ( strlen( $content ) > self::MAX_ATTRIBUTE_BYTES ) {
			return array();
		}

		$map = array();

		foreach ( explode( ',', $content ) as $token ) {
			$parts = explode( ':', trim( $token ), 2 );
			$name  = strtolower( trim( $parts[0] ) );
			$value = isset( $parts[1] ) ? trim( $parts[1] ) : '';

			if ( '' !== $name ) {
				$map = self::union( $map, array( $name => '' === $value ? true : $value ) );
			}
		}

		return $map;
	}

	/**
	 * The restrictive union of two maps of directives, with the product's one rule for it (Robots::merge_directives(), the very function the technical module uses): a flag that is on stays on and is added
	 * when it is not there, max-snippet and max-video-preview take the smaller number (-1 is "no limit"), max-image-preview takes the more restrictive word (none, standard, large), unavailable_after takes
	 * the earlier moment, and nosnippet outweighs the two limits. A directive that rule does not know (noindex, nofollow, none, and any other name) is added when it is not there; one that is there keeps its
	 * value. A value of a known directive that does not read as that directive's own form is another source's: it stays and the other one is not added.
	 *
	 * @param array<string, string|true> $base The directives so far.
	 * @param array<string, string|true> $more The directives to add.
	 * @return array<string, string|true>
	 */
	private static function union( array $base, array $more ): array {
		$chosen = array();

		foreach ( Directives::FLAGS as $name ) {
			$chosen[ $name ] = true === ( $more[ $name ] ?? null ) ? true : null;
		}

		$chosen['max_snippet']       = $more['max-snippet'] ?? null;
		$chosen['max_video_preview'] = $more['max-video-preview'] ?? null;
		$chosen['max_image_preview'] = $more['max-image-preview'] ?? null;
		$chosen['unavailable_after'] = $more['unavailable_after'] ?? null;

		$merged = Robots::merge_directives( $base, Directives::from_settings( $chosen ) );

		foreach ( $more as $name => $value ) {
			if ( ! in_array( $name, self::MERGED, true ) && ! array_key_exists( $name, $merged ) ) {
				$merged[ $name ] = $value;
			}
		}

		return $merged;
	}

	/**
	 * The directives with one restriction added and the directives it contradicts removed. A restriction that is there already keeps its place.
	 *
	 * @param array<string, string|true> $map        The directives.
	 * @param string                     $restrict   The restriction.
	 * @param array                      $contradict The directives to remove.
	 * @return array<string, string|true>
	 *
	 * @phpstan-param list<string> $contradict
	 */
	private static function restrict( array $map, string $restrict, array $contradict ): array {
		foreach ( $contradict as $name ) {
			unset( $map[ $name ] );
		}

		if ( ! array_key_exists( $restrict, $map ) ) {
			$map[ $restrict ] = true;
		}

		return $map;
	}

	/**
	 * The Open Graph, article and Twitter tags.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param Snapshot    $snapshot The snapshot.
	 */
	private function social( DOMDocument $document, DOMElement $head, DOMXPath $xpath, Snapshot $snapshot ): void {
		$existing = array();

		foreach ( $this->children( $xpath, $head, './meta[@property or @name]' ) as $tag ) {
			$key = strtolower( trim( $tag->hasAttribute( 'property' ) ? $tag->getAttribute( 'property' ) : $tag->getAttribute( 'name' ) ) );

			if ( str_starts_with( $key, 'og:' ) || str_starts_with( $key, 'article:' ) || str_starts_with( $key, 'twitter:' ) ) {
				$existing[] = array(
					'tag' => $tag,
					'key' => $key,
				);
			}
		}

		if ( ! $snapshot->is_public() ) {
			$this->remove( array_column( $existing, 'tag' ) );

			return;
		}

		$keys = array();

		foreach ( $snapshot->social_tags as $entry ) {
			$keys[] = strtolower( $entry['key'] );
		}

		$replaced = array();

		foreach ( $existing as $found ) {
			$image = ( in_array( 'og:image', $keys, true ) && str_starts_with( $found['key'], 'og:image' ) ) || ( in_array( 'twitter:image', $keys, true ) && str_starts_with( $found['key'], 'twitter:image' ) );

			if ( $image || in_array( $found['key'], $keys, true ) ) {
				$replaced[] = $found['tag'];
			}
		}

		$this->remove( $replaced );

		foreach ( $snapshot->social_tags as $entry ) {
			$meta = $document->createElement( 'meta' );
			$meta->setAttribute( $entry['attr'], $entry['key'] );
			$meta->setAttribute( 'content', $entry['content'] );
			$this->insert( $head, $meta );
		}
	}

	/**
	 * The structured data.
	 *
	 * @param DOMDocument $document The document.
	 * @param DOMElement  $head     Its head.
	 * @param DOMXPath    $xpath    The query of the document.
	 * @param Snapshot    $snapshot The snapshot.
	 */
	private function schema( DOMDocument $document, DOMElement $head, DOMXPath $xpath, Snapshot $snapshot ): void {
		// A known noindex (the shared decision or the final robots directives) is a policy of its own and does not depend on the graph: it is judged below, whatever the state of the graph is.
		$known_noindex = $snapshot->noindex || $snapshot->final_noindex;

		// A graph that could not be built is not a policy: with no known noindex nothing is known about the story, so nothing is removed and nothing is written.
		if ( $snapshot->is_public() && Snapshot::SCHEMA_UNAVAILABLE === $snapshot->schema_state && ! $known_noindex ) {
			$this->diagnostics[] = self::SCHEMA_UNAVAILABLE;

			return;
		}

		$scripts = $this->children( $xpath, $head, './script[translate(@type,"' . self::UPPER . '","' . self::LOWER . '")="application/ld+json"]' );

		if ( count( $scripts ) > self::MAX_SCRIPTS ) {
			$this->diagnostics[] = self::SCHEMA_SCAN_BOUND;

			return;
		}

		$own        = array();
		$own_graphs = array();
		$candidates = array();
		$vendor     = null;
		$expected   = $snapshot->is_public() ? Url::sanitize( $snapshot->url ) : null;

		foreach ( $scripts as $script ) {
			$text = trim( $script->textContent );

			if ( '' === $text ) {
				continue;
			}

			$decoded = self::decode( $text );

			if ( null === $decoded ) {
				$this->diagnostics[] = self::SCHEMA_UNREADABLE;

				return;
			}

			if ( self::is_own( $decoded ) ) {
				$own[]        = $script;
				$own_graphs[] = $decoded['@graph'];
			} elseif ( self::is_story_article( $decoded, $expected, $snapshot->is_public() ) ) {
				$candidates[] = $script;
				$vendor       = $decoded;
			}
		}

		if ( count( $candidates ) > 1 ) {
			$this->diagnostics[] = self::SCHEMA_AMBIGUOUS;

			return;
		}

		$old = array_merge( $own, $candidates );

		// By policy (not public, noindex by the shared decision or by the final robots directives, no graph from the projection) the story gets no structured data of the product, and the vendor's
		// fallback does not come back in its place.
		if ( ! $snapshot->is_public() || $known_noindex || Snapshot::SCHEMA_ON !== $snapshot->schema_state || array() === $snapshot->nodes ) {
			$this->replace( $head, $old, null );
			$this->diagnostics[] = self::SCHEMA_WITHHELD;

			return;
		}

		// The product's own script is there and the vendor's article is not: this document was edited already (a second pass over the same DOM). The story's own part of what was written (its dates,
		// poster, publisher with its logo and products) is read back from that script, through the same closed shape as the vendor's article, and the graph is built again from the CURRENT snapshot, so a
		// second pass gives the same graph for the same snapshot and a refreshed one for a changed snapshot. Only a graph that names this story's own article identifier is read; two own scripts are not.
		if ( null === $vendor && 1 === count( $own_graphs ) ) {
			$vendor = self::vendor_from_own( $own_graphs[0], $snapshot->url );
		}

		$merged = StoryGraph::merge( $vendor ?? $this->story_attributes( $document, $snapshot->url ), $snapshot->nodes, $snapshot->author, $snapshot->url, $snapshot->facts );

		if ( array() === $merged['nodes'] ) {
			$this->replace( $head, $old, null );
			$this->diagnostics[] = self::SCHEMA_REFUSED;
			$this->diagnostics   = array_merge( $this->diagnostics, $merged['diagnostics'] );

			return;
		}

		try {
			$json = JsonLd::encode( $merged['nodes'] );
		} catch ( InvalidArgumentException | RuntimeException ) {
			$this->replace( $head, $old, null );
			$this->diagnostics[] = self::SCHEMA_REFUSED;
			$this->diagnostics[] = StoryGraph::UNWRITABLE;

			return;
		}

		$script = $document->createElement( 'script' );
		$script->setAttribute( 'type', 'application/ld+json' );
		$script->appendChild( $document->createTextNode( $json ) );
		$this->replace( $head, $old, $script );
		$this->diagnostics = array_merge( $this->diagnostics, $merged['diagnostics'] );
	}

	/**
	 * The JSON of a script as an array (an object, or a list of objects, which JSON-LD allows), or null when it is too long, not JSON, or a bare value.
	 *
	 * @param string $text The text of the script.
	 * @return array<array-key, mixed>|null
	 */
	private static function decode( string $text ): ?array {
		if ( strlen( $text ) > self::MAX_SCRIPT_BYTES ) {
			return null;
		}

		try {
			$decoded = json_decode( $text, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return null;
		}

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Whether a decoded script is the product's own graph: a list of nodes, one of them with an identifier of the product.
	 *
	 * @param array<array-key, mixed> $data The decoded script.
	 */
	private static function is_own( array $data ): bool {
		$graph = $data['@graph'] ?? null;

		if ( ! is_array( $graph ) ) {
			return false;
		}

		foreach ( $graph as $node ) {
			if ( is_array( $node ) && is_string( $node['@id'] ?? null ) && str_contains( $node['@id'], self::OWN_MARK ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The story's own part of the product's earlier graph, as a vendor article: the dates, the poster, the products and the publisher (name and logo, from the node the article points at). Only the node
	 * with the article identifier of THIS story's address is read; unrelated nodes are never used, and the result goes through the same closed shape as the vendor's article (StoryGraph::merge()), so
	 * nothing in it is trusted. Null when the graph has no such article.
	 *
	 * @param array<array-key, mixed> $graph The "@graph" of the product's own script.
	 * @param string                  $url   The address of the story.
	 * @return array<string, mixed>|null
	 */
	private static function vendor_from_own( array $graph, string $url ): ?array {
		$article_id = Identity::from_url( $url, 'article' );
		$nodes      = array();

		foreach ( $graph as $node ) {
			if ( is_array( $node ) && is_string( $node['@id'] ?? null ) ) {
				$nodes[ $node['@id'] ] = $node;
			}
		}

		$article = null === $article_id ? null : ( $nodes[ $article_id ] ?? null );

		if ( ! is_array( $article ) ) {
			return null;
		}

		$vendor = array(
			'@type'            => 'Article',
			'mainEntityOfPage' => $url,
		);

		foreach ( array( 'datePublished', 'dateModified', 'image', 'mainEntity' ) as $field ) {
			if ( isset( $article[ $field ] ) ) {
				$vendor[ $field ] = $article[ $field ];
			}
		}

		$reference = is_array( $article['publisher'] ?? null ) ? ( $article['publisher']['@id'] ?? null ) : null;
		$publisher = is_string( $reference ) ? ( $nodes[ $reference ] ?? null ) : null;

		if ( is_array( $publisher ) && 'Organization' === ( $publisher['@type'] ?? null ) && isset( $publisher['name'] ) ) {
			$vendor['publisher'] = array(
				'@type' => 'Organization',
				'name'  => $publisher['name'],
			);

			if ( isset( $publisher['logo'] ) ) {
				$vendor['publisher']['logo'] = $publisher['logo'];
			}
		}

		return $vendor;
	}

	/**
	 * Whether a decoded script is the vendor's story article: a top level Article (not a graph) that names the address of the story. For a story that is not public the address is not asked (a revision has
	 * no address of its own that the snapshot knows); the shape alone decides.
	 *
	 * @param array<array-key, mixed> $data     The decoded script.
	 * @param string|null             $expected The accepted address of a public story.
	 * @param bool                    $public   Whether the story is public.
	 */
	private static function is_story_article( array $data, ?string $expected, bool $public ): bool {
		if ( 'Article' !== ( $data['@type'] ?? null ) || ! is_string( $data['mainEntityOfPage'] ?? null ) ) {
			return false;
		}

		return ! $public || ( null !== $expected && Url::sanitize( $data['mainEntityOfPage'] ) === $expected );
	}

	/**
	 * The publisher, the logo and the poster that the amp-story element carries, as a vendor article, for a document that has no vendor script. Null when it carries none.
	 *
	 * @param DOMDocument $document The document.
	 * @param string      $url      The address of the story.
	 * @return array<string, mixed>|null
	 */
	private function story_attributes( DOMDocument $document, string $url ): ?array {
		$story = $document->getElementsByTagName( 'amp-story' )->item( 0 );

		if ( ! $story instanceof DOMElement ) {
			return null;
		}

		$publisher = self::attribute( $story, 'publisher' );
		$logo      = self::attribute( $story, 'publisher-logo-src' );
		$poster    = self::attribute( $story, 'poster-portrait-src' );
		$article   = array(
			'@type'            => 'Article',
			'mainEntityOfPage' => $url,
		);

		if ( '' !== $publisher ) {
			$article['publisher'] = array(
				'@type' => 'Organization',
				'name'  => $publisher,
			);

			if ( '' !== $logo ) {
				$article['publisher']['logo'] = array(
					'@type' => 'ImageObject',
					'url'   => $logo,
				);
			}
		}

		if ( '' !== $poster ) {
			$article['image'] = array(
				'@type' => 'ImageObject',
				'url'   => $poster,
			);
		}

		return count( $article ) > 2 ? $article : null;
	}

	/**
	 * A bounded attribute value, empty when it is absent or too long.
	 *
	 * @param DOMElement $element The element.
	 * @param string     $name    The attribute.
	 */
	private static function attribute( DOMElement $element, string $name ): string {
		$value = trim( $element->getAttribute( $name ) );

		return strlen( $value ) > self::MAX_ATTRIBUTE_BYTES ? '' : $value;
	}

	/**
	 * The element children of the head that match a relative query.
	 *
	 * @param DOMXPath   $xpath      The query of the document.
	 * @param DOMElement $head       The head.
	 * @param string     $expression The XPath expression, relative to the head.
	 * @return list<DOMElement>
	 */
	private function children( DOMXPath $xpath, DOMElement $head, string $expression ): array {
		$found = array();
		$list  = $xpath->query( $expression, $head );

		if ( false === $list ) {
			return $found;
		}

		foreach ( $list as $node ) {
			if ( $node instanceof DOMElement ) {
				$found[] = $node;
			}
		}

		return $found;
	}

	/**
	 * Removes elements from their parent.
	 *
	 * @param array $nodes The nodes.
	 *
	 * @phpstan-param list<DOMNode> $nodes
	 */
	private function remove( array $nodes ): void {
		foreach ( $nodes as $node ) {
			if ( $node->parentNode instanceof DOMNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
	}

	/**
	 * Puts a new element into the head: before the AMP boilerplate style when the head has one (the boilerplate stays last), at the end otherwise.
	 *
	 * @param DOMElement $head The head.
	 * @param DOMElement $node The new element.
	 */
	private function insert( DOMElement $head, DOMElement $node ): void {
		foreach ( $head->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'style' === $child->tagName && $child->hasAttribute( 'amp-boilerplate' ) ) {
				$head->insertBefore( $node, $child );

				return;
			}
		}

		$head->appendChild( $node );
	}

	/**
	 * Replaces the old scripts by the new one (in the place of the first old one) or removes them.
	 *
	 * @param DOMElement      $head The head.
	 * @param array           $old  The scripts to remove.
	 * @param DOMElement|null $new  The new script, null for none.
	 *
	 * @phpstan-param list<DOMElement> $old
	 */
	private function replace( DOMElement $head, array $old, ?DOMElement $new ): void {
		if ( null !== $new ) {
			$anchor = $old[0] ?? null;

			if ( $anchor instanceof DOMElement && $anchor->parentNode === $head ) {
				$head->insertBefore( $new, $anchor );
			} else {
				$this->insert( $head, $new );
			}
		}

		$this->remove( $old );
	}
}
