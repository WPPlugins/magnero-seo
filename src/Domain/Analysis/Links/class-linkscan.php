<?php
/**
 * Turns the links and images of one post into stored link facts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\ContentFacts;
use MagneroSEO\Domain\Analysis\LinkFact;

/**
 * The scan of one post (LNK-01, LNK-04, LNK-07, LNK-08, IMG-01): classifies every anchor from its address alone, asks the
 * resolver (stored posts and own rules, never the network) what each internal target is, merges repeated links into distinct edges
 * with a count, judges the anchor texts and the image alternatives, and keeps counters. A link to the post itself is not an edge.
 * The result is bounded: at most 200 edges and 50 listed images, the rest counted.
 */
final class LinkScan {

	/**
	 * Scans a post.
	 *
	 * @param ContentFacts   $content  The facts of the body.
	 * @param string         $page_url Absolute address of the post.
	 * @param string         $home_url Absolute address of the site.
	 * @param int            $self_id  Id of the post.
	 * @param TargetResolver $resolver Finds the local target of internal links.
	 * @return array{edges: Edge[], images: array<int, array{src: string, codes: string[]}>, stats: array<string, int>}
	 */
	public static function run( ContentFacts $content, string $page_url, string $home_url, int $self_id, TargetResolver $resolver ): array {
		$classified = array();
		$internal   = array();
		$stats      = array_fill_keys( LinksDocument::STATS, 0 );

		foreach ( $content->links as $index => $link ) {
			$link_class = LinkClassifier::classify( $link->href, $page_url, $home_url );

			if ( ! $link_class->is_page_link() ) {
				++$stats['ot'];

				continue;
			}

			$classified[ $index ] = $link_class;

			if ( LinkClass::INTERNAL === $link_class->kind && ! $link_class->has_flag( 'file' ) ) {
				$internal[ TargetKey::of( $link_class ) ] = $link_class;
			}
		}

		$targets = array() === $internal ? array() : $resolver->resolve( $internal );
		$edges   = array();

		foreach ( $classified as $index => $link_class ) {
			$link = $content->links[ $index ];
			$info = self::target( $link_class, $targets, $internal );

			if ( LinkClass::INTERNAL === $link_class->kind && $info->id === $self_id && $self_id > 0 ) {
				continue;
			}

			++$stats[ LinkClass::INTERNAL === $link_class->kind ? 'oi' : 'oe' ];
			self::merge( $edges, self::edge( $link_class, $link, $info ) );
		}

		$overflow = max( 0, count( $edges ) - LinksDocument::MAX_EDGES );
		$edges    = array_slice( array_values( $edges ), 0, LinksDocument::MAX_EDGES );

		$stats['ov'] = $overflow;
		$stats['od'] = count( $edges ) + $overflow;

		foreach ( $edges as $edge ) {
			self::count_edge( $stats, $edge );
		}

		$images = self::images( $content, $stats );

		return array(
			'edges'  => $edges,
			'images' => $images,
			'stats'  => $stats,
		);
	}

	/**
	 * The target of a link: a file, or what the resolver found.
	 *
	 * @param LinkClass                 $link_class    The classified link.
	 * @param array<string, TargetInfo> $targets  The resolver's answer by key.
	 * @param array<string, LinkClass>  $internal The internal links that were asked about.
	 */
	private static function target( LinkClass $link_class, array $targets, array $internal ): TargetInfo {
		if ( LinkClass::INTERNAL !== $link_class->kind ) {
			return new TargetInfo( 0, '' );
		}

		if ( $link_class->has_flag( 'file' ) ) {
			return new TargetInfo( 0, TargetInfo::FILE );
		}

		$key = TargetKey::of( $link_class );

		return isset( $internal[ $key ], $targets[ $key ] ) ? $targets[ $key ] : new TargetInfo( 0, TargetInfo::UNRESOLVED );
	}

	/**
	 * The edge of one link.
	 *
	 * @param LinkClass  $link_class The classified link.
	 * @param LinkFact   $link  The link as written.
	 * @param TargetInfo $info  Its local target.
	 */
	private static function edge( LinkClass $link_class, LinkFact $link, TargetInfo $info ): Edge {
		$flags = array();

		foreach ( array( 'nofollow', 'sponsored', 'ugc' ) as $token ) {
			if ( $link->has_rel( $token ) ) {
				$flags[] = $token;
			}
		}

		if ( '_blank' === $link->target ) {
			$flags[] = 'blank';
		}

		foreach ( $link_class->flags as $flag ) {
			if ( in_array( $flag, Edge::FLAGS, true ) ) {
				$flags[] = $flag;
			}
		}

		$internal = LinkClass::INTERNAL === $link_class->kind;
		$url      = $internal ? $link_class->path . ( '' === $link_class->query ? '' : '?' . $link_class->query ) : $link_class->host . self::external_path( $link_class->url );

		return new Edge(
			$internal ? Edge::INTERNAL : Edge::EXTERNAL,
			$info->id,
			Edge::cut( $url, Edge::URL_MAX ),
			Edge::cut( $link->text, Edge::ANCHOR_MAX ),
			array_values( array_unique( $flags ) ),
			$info->state,
			1,
			(string) AnchorQuality::judge( $link->text )
		);
	}

	/**
	 * The path and query of an external address, without the host.
	 *
	 * @param string $url Absolute address.
	 */
	private static function external_path( string $url ): string {
		$parts = UrlParts::parse( $url );

		if ( null === $parts ) {
			return '';
		}

		$path = '/' === $parts->path ? '' : $parts->path;

		return $path . ( null === $parts->query || '' === $parts->query ? '' : '?' . $parts->query );
	}

	/**
	 * Adds an edge, merging it into an equal one that is there already (same kind, target and address).
	 *
	 * @param array<string, Edge> $edges The edges so far, changed in place.
	 * @param Edge                $edge  The new edge.
	 */
	private static function merge( array &$edges, Edge $edge ): void {
		$key = $edge->kind . '|' . $edge->target . '|' . $edge->url;

		if ( ! isset( $edges[ $key ] ) ) {
			$edges[ $key ] = $edge;

			return;
		}

		$old = $edges[ $key ];

		// The first anchor that says something wins over an empty one.
		$better = '' === $old->anchor && '' !== $edge->anchor;

		$edges[ $key ] = new Edge(
			$old->kind,
			$old->target,
			$old->url,
			$better ? $edge->anchor : $old->anchor,
			array_values( array_unique( array_merge( $old->flags, $edge->flags ) ) ),
			$old->state,
			$old->count + 1,
			$better ? $edge->problem : $old->problem
		);
	}

	/**
	 * Counts one edge into the target and anchor counters.
	 *
	 * @param array<string, int> $stats Counters, changed in place.
	 * @param Edge               $edge  The edge.
	 */
	private static function count_edge( array &$stats, Edge $edge ): void {
		if ( '' !== $edge->problem ) {
			++$stats['aw'];
		}

		if ( TargetInfo::UNRESOLVED === $edge->state ) {
			++$stats['ou'];
		} elseif ( in_array( $edge->state, array( TargetInfo::UNPUBLISHED, TargetInfo::TRASHED, TargetInfo::LOCKED ), true ) ) {
			++$stats['ob'];
		} elseif ( TargetInfo::NOINDEX === $edge->state ) {
			++$stats['on'];
		} elseif ( TargetInfo::REDIRECTED === $edge->state ) {
			++$stats['or'];
		}
	}

	/**
	 * The image counters and the list of images with an alt problem.
	 *
	 * @param ContentFacts       $content The facts of the body.
	 * @param array<string, int> $stats   Counters, changed in place.
	 * @return array<int, array{src: string, codes: string[]}>
	 */
	private static function images( ContentFacts $content, array &$stats ): array {
		$listed = array();

		foreach ( $content->images as $image ) {
			$codes = ImageAudit::inspect( $image );

			++$stats['mi'];

			if ( in_array( 'alt_empty', $codes, true ) ) {
				++$stats['md'];
			}

			if ( in_array( 'title_missing', $codes, true ) ) {
				++$stats['mt'];
			}

			$problems = array_values( array_filter( $codes, array( ImageAudit::class, 'is_alt_problem' ) ) );

			if ( array() === $problems ) {
				continue;
			}

			++$stats[ in_array( 'alt_missing', $problems, true ) ? 'ma' : 'mw' ];

			if ( count( $listed ) >= LinksDocument::MAX_IMAGES ) {
				++$stats['mo'];

				continue;
			}

			$listed[] = array(
				'src'   => Edge::cut( self::tail( $image->src ), 80 ),
				'codes' => array_slice( $problems, 0, 6 ),
			);
		}

		return $listed;
	}

	/**
	 * The file part of an image address: no scheme, host or query.
	 *
	 * @param string $src Image address.
	 */
	private static function tail( string $src ): string {
		$parts = UrlParts::parse( $src );
		$path  = null === $parts ? $src : $parts->path;
		$path  = '' === $path ? $src : $path;

		return mb_strlen( $path, 'UTF-8' ) > 80 ? '…' . mb_substr( $path, -79, null, 'UTF-8' ) : $path;
	}
}
