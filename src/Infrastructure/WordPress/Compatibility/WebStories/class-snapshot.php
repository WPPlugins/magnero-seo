<?php
/**
 * What one Web Stories response gets from Magnero SEO, as plain values.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use MagneroSEO\Domain\Presentation\Projection;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\TagBuilder;
use MagneroSEO\Domain\Url;

/**
 * The input of one head editing: which of the three modules own their fields right now, in which mode the story is shown, and, for a story that an anonymous visitor may see, the values of the
 * shared projection (title, description, canonical address, robots, social tags, schema graph) with the safe public author name.
 *
 * It holds only text, numbers, booleans and lists of them: no post, no query, no object that could run something. It is made once per response, by the bridge, from the live state, and nothing of it
 * is stored anywhere. A story that is not public (not published, protected, a site that asks not to be indexed), a preview and a revision never get a projection: their snapshot says which modules own
 * their fields, and nothing else, so no private title, description, image or graph can be written from it.
 */
final class Snapshot {

	/**
	 * A story that the projection described for an anonymous visitor.
	 */
	public const PUBLISHED = 'public';

	/**
	 * A story that the projection refused (not published, protected, private site, unsupported, over a bound or failed).
	 */
	public const RESTRICTED = 'restricted';

	/**
	 * A preview of a story (a draft, a pending or a scheduled one, or a saved change that is not published yet).
	 */
	public const PREVIEW = 'preview';

	/**
	 * A revision of a story, shown to a user who holds the nonce of that story.
	 */
	public const REVISION = 'revision';

	/**
	 * The graph of the projection is there: the nodes are the shared graph of the page.
	 */
	public const SCHEMA_ON = 'on';

	/**
	 * The shared decision gives the page no graph by policy (noindex, not public): the story gets no structured data of the product.
	 */
	public const SCHEMA_EMPTY = 'empty';

	/**
	 * The graph could not be built or the projection did not answer for it: nothing is known about the policy, and nothing is written.
	 */
	public const SCHEMA_UNAVAILABLE = 'unavailable';

	/**
	 * Creates the snapshot; use the named constructors.
	 *
	 * @param string                                                  $mode          One of the mode constants.
	 * @param bool                                                    $metadata      Whether the metadata module owns the title, the description, the canonical link and the robots tag.
	 * @param bool                                                    $social        Whether the social module owns the Open Graph and Twitter tags.
	 * @param bool                                                    $schema        Whether the schema module owns the structured data.
	 * @param string                                                  $url           The address of the story, as WordPress builds its permalink; empty for a story that is not public.
	 * @param string|null                                             $title         The shared title, null while the metadata module is off or the story is not public.
	 * @param string|null                                             $description   The shared description, null like the title.
	 * @param string|null                                             $canonical     The canonical address, null when there is none (noindex) or the story is not public.
	 * @param bool                                                    $noindex       Whether the shared decision (the resolution of the main query, whatever the modules' switches say, and the robots of the projection when there are any) says noindex.
	 * @param bool                                                    $nofollow      Whether the shared decision says nofollow.
	 * @param bool                                                    $final_noindex Whether the final wp_robots directives, asked live and whatever the modules' switches say, say noindex.
	 * @param bool                                                    $final_nofollow Whether the final wp_robots directives say nofollow.
	 * @param string                                                  $final_robots  The final wp_robots directives, closed to plain names and values, as the content of a robots tag; empty for none.
	 * @param string                                                  $robots        The content of the robots tag that the shared decision contributes, empty for none.
	 * @param list<array{attr: string, key: string, content: string}> $social_tags   The Open Graph and Twitter tags: the attribute that names the tag ("property" or "name"), its name and its text.
	 * @param list<array<string, mixed>>                              $nodes         The graph of the shared projection, empty when there is none.
	 * @param string                                                  $schema_state  One of the SCHEMA_ constants: what the empty graph means.
	 * @param string                                                  $author        The safe public display name of the author, empty for none.
	 * @param array{headline?: string, description?: string}          $facts         The headline and description of the shared resolution for the article of the story.
	 */
	private function __construct(
		public readonly string $mode,
		public readonly bool $metadata,
		public readonly bool $social,
		public readonly bool $schema,
		public readonly string $url = '',
		public readonly ?string $title = null,
		public readonly ?string $description = null,
		public readonly ?string $canonical = null,
		public readonly bool $noindex = false,
		public readonly bool $nofollow = false,
		public readonly bool $final_noindex = false,
		public readonly bool $final_nofollow = false,
		public readonly string $final_robots = '',
		public readonly string $robots = '',
		public readonly array $social_tags = array(),
		public readonly array $nodes = array(),
		public readonly string $schema_state = self::SCHEMA_EMPTY,
		public readonly string $author = '',
		public readonly array $facts = array(),
	) {
	}

	/**
	 * The snapshot of a story that gets nothing of its own: only the switches and the mode.
	 *
	 * @param string $mode     One of the mode constants other than PUBLISHED.
	 * @param bool   $metadata Whether the metadata module owns its fields.
	 * @param bool   $social   Whether the social module owns its fields.
	 * @param bool   $schema   Whether the schema module owns its fields.
	 */
	public static function withheld( string $mode, bool $metadata, bool $social, bool $schema ): self {
		return new self( in_array( $mode, array( self::PREVIEW, self::REVISION ), true ) ? $mode : self::RESTRICTED, $metadata, $social, $schema );
	}

	/**
	 * The snapshot of a public story, from the answer of the shared projection and the shared resolution of the same story.
	 *
	 * The projection withholds the parts whose module is off (its title, description, canonical address and robots are null while the metadata module is off), so what the three modules must agree on
	 * (noindex, nofollow, headline, description) is NOT read from it: it is the shared resolution's (HeadOutput::resolution(), which does not depend on any switch), the same decision every other output of
	 * the product reads. The projection's robots only add (the advanced directives of the technical module) while the metadata module is on. Whether an empty graph means "by policy" or "could not be
	 * built" is the projection's own word (the schema section of its scope), kept apart.
	 *
	 * @param Projection                                            $projection The projection of the page of the story (ProjectionService::by_subject()).
	 * @param Resolution                                            $decision   The shared resolution of the main query, which is that story.
	 * @param array{noindex: bool, nofollow: bool, content: string} $final      The final wp_robots directives, asked live: whether they say noindex and nofollow (whatever the modules' switches say) and their content, closed to plain names and values.
	 * @param bool                                                  $metadata   Whether the metadata module owns its fields.
	 * @param bool                                                  $social     Whether the social module owns its fields.
	 * @param bool                                                  $schema     Whether the schema module owns its fields.
	 * @param string                                                $url        The permalink of the story.
	 * @param string                                                $author     The safe public display name of the author, empty for none.
	 */
	public static function from_projection( Projection $projection, Resolution $decision, array $final, bool $metadata, bool $social, bool $schema, string $url, string $author ): self {
		$robots   = $projection->robots;
		$content  = is_array( $robots ) && is_string( $robots['content'] ?? null ) ? $robots['content'] : '';
		$noindex  = $decision->noindex || ( is_array( $robots ) && true === ( $robots['noindex'] ?? false ) );
		$nofollow = $decision->nofollow || ( is_array( $robots ) && true === ( $robots['nofollow'] ?? false ) );
		$graph    = is_array( $projection->schema ) ? ( $projection->schema['@graph'] ?? array() ) : array();
		$nodes    = is_array( $graph ) && array_is_list( $graph ) ? $graph : array();
		$sections = is_array( $projection->scope['sections'] ?? null ) ? $projection->scope['sections'] : array();
		$state    = $sections['schema'] ?? null;

		// "on" with a graph, "empty" by policy, anything else (off, missing, odd, or "on" without a graph) is unknown and writes nothing.
		if ( 'on' === $state && array() !== $nodes ) {
			$state = self::SCHEMA_ON;
		} elseif ( 'empty' === $state ) {
			$state = self::SCHEMA_EMPTY;
		} else {
			$state = self::SCHEMA_UNAVAILABLE;
		}

		return new self(
			self::PUBLISHED,
			$metadata,
			$social,
			$schema,
			$url,
			$metadata ? $projection->title : null,
			$metadata ? $projection->description : null,
			$metadata ? $projection->canonical : null,
			$noindex,
			$nofollow,
			$final['noindex'],
			$final['nofollow'],
			$final['content'],
			$content,
			$social ? self::tags( $projection->social ) : array(),
			$schema && self::SCHEMA_ON === $state ? $nodes : array(),
			$state,
			$schema ? $author : '',
			array(
				'headline'    => $decision->title,
				'description' => $decision->description,
			)
		);
	}

	/**
	 * Whether this is a story that an anonymous visitor may see and the projection described.
	 */
	public function is_public(): bool {
		return self::PUBLISHED === $this->mode;
	}

	/**
	 * Whether at least one module owns something of this response.
	 */
	public function owns(): bool {
		return $this->metadata || $this->social || $this->schema;
	}

	/**
	 * The social tags of the projection, as the shared tag builder writes them: the same order, and no tag without a text.
	 *
	 * @param array<string, mixed>|null $social The social part of a projection: "open_graph" and "twitter", each a map of text.
	 * @return list<array{attr: string, key: string, content: string}>
	 */
	private static function tags( ?array $social ): array {
		if ( null === $social ) {
			return array();
		}

		$open_graph = is_array( $social['open_graph'] ?? null ) ? $social['open_graph'] : array();
		$twitter    = is_array( $social['twitter'] ?? null ) ? $social['twitter'] : array();
		$tags       = array();

		foreach ( TagBuilder::social( new Resolution( '', '', null, false, false, self::texts( $open_graph ), self::texts( $twitter ) ) ) as $tag ) {
			$attr    = isset( $tag['attrs']['property'] ) ? 'property' : 'name';
			$key     = $tag['attrs'][ $attr ] ?? '';
			$content = $tag['attrs']['content'] ?? '';

			// An address of a tag is judged again; a value that is not a plain http(s) address makes the tag absent, never a changed one.
			if ( null !== $tag['url'] ) {
				$content = Url::sanitize( $content ) ?? '';
			}

			if ( '' !== $key && '' !== $content ) {
				$tags[] = array(
					'attr'    => $attr,
					'key'     => $key,
					'content' => $content,
				);
			}
		}

		return $tags;
	}

	/**
	 * The text values of a map, nothing else.
	 *
	 * @param array<array-key, mixed> $values A map of values.
	 * @return array<string, string>
	 */
	private static function texts( array $values ): array {
		$texts = array();

		foreach ( $values as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$texts[ $key ] = $value;
			}
		}

		return $texts;
	}
}
