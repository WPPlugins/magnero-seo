<?php
/**
 * WordPress adapter of the per page choices and the breadcrumb ancestors of the schema graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Schema\Choice;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;
use WP_Post_Type;
use WP_Term;

/**
 * The two things the schema graph needs from the stored data of the page it describes, read from the objects themselves and
 * never from the main query: what the owner of the page chose (choice()) and the ancestors of its breadcrumb trail
 * (ancestors()). The pure builder decides what to do with them; this class only reads. It makes no write, no hook, no
 * request of its own and keeps nothing between two calls, so a changed choice, title, parent or category is seen by the next
 * call.
 *
 * The choice is the per object document of the exact meta row of the product ("_magneroseo_meta", read by the repositories the
 * caller gives, which is the very read the head output makes for the same object, so it adds no query of its own): the one of the
 * post for a singular context and the one of the term for a term archive. A context that is not one of those, an object that
 * is not public (the context says so) and an object without a row have no choice, which is the default of the product. The
 * document goes through the same strict reader as everywhere (MetaSchema::from_stored()) before Choice looks at it.
 *
 * The ancestors are the real hierarchy of the content, outermost first, the page itself and the home page left to the builder:
 *  - a page of a hierarchical post type: its parents, from the root down. A parent that is not public (not published, or password
 *    protected) is left out: a trail never links to an address that visitors cannot open.
 *  - a standard post: the one category it is filed under and that category's parents. The category is the one with the lowest ID
 *    of the categories of the post, and the default category (usually "Uncategorized") only when the post has no other, and then
 *    not at all: a post that is only in the default category has no category in its trail. This is the hierarchy of the
 *    content, a fixed rule so the trail never changes between two visits; it is not the path a visitor took and it is not
 *    claimed to be the breadcrumb a theme prints.
 *  - an entry of another post type: the archive of its post type when the type has one (its plural label and the archive
 *    address WordPress builds), then, for a hierarchical type, its parents.
 *  - a term archive: the parents of the term for a hierarchical taxonomy, none for a flat one.
 *  - a post type archive and an author archive: none (the home page and the page itself only).
 * The depth is bounded: at most MAX_ANCESTORS crumbs are read, and more than that is no trail at all (null), never a cut one. A
 * crumb that has no name or no address is left out here and again by the builder. The home page and every context that has no
 * trail give null.
 */
final class PageOptions {

	/**
	 * The most ancestors a trail reads (the builder adds the site and the page itself, for twelve items in all).
	 */
	public const MAX_ANCESTORS = 10;

	/**
	 * Creates the adapter.
	 *
	 * @param MetaRepository $post_meta Repository of the per post document.
	 * @param MetaRepository $term_meta Repository of the per term document.
	 */
	public function __construct(
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
	) {
	}

	/**
	 * What the owner of the page of a context chose, or no choice at all.
	 *
	 * @param Context $context The context of the request.
	 */
	public function choice( Context $context ): Choice {
		if ( $context->object_id < 1 || $context->is_restricted() ) {
			return Choice::none();
		}

		$repository = match ( $context->type ) {
			Context::SINGULAR => $this->post_meta,
			Context::TERM => $this->term_meta,
			default => null,
		};

		return null === $repository ? Choice::none() : Choice::from_document( $repository->get( $context->object_id ) );
	}

	/**
	 * The ancestors of the trail of the page of a context, outermost first, or null when it has no trail to give.
	 *
	 * @param Context $context The context of the request.
	 * @return array<int, array{name: string, url: string}>|null
	 */
	public function ancestors( Context $context ): ?array {
		return match ( $context->type ) {
			Context::SINGULAR => $this->of_post( $context ),
			Context::TERM => $this->of_term( $context ),
			Context::POST_TYPE_ARCHIVE, Context::AUTHOR => array(),
			default => null,
		};
	}

	/**
	 * The ancestors of a singular page, as read from the stored post.
	 *
	 * @param Context $context A singular context.
	 * @return array<int, array{name: string, url: string}>|null
	 */
	private function of_post( Context $context ): ?array {
		$post = get_post( $context->object_id );

		if ( ! $post instanceof WP_Post || (int) $post->ID !== $context->object_id || 'attachment' === $post->post_type || ObjectFacts::visibility( $post )['restricted'] ) {
			return null;
		}

		$type = get_post_type_object( (string) $post->post_type );

		if ( ! $type instanceof WP_Post_Type ) {
			return null;
		}

		$crumbs = array();

		if ( 'post' === $post->post_type ) {
			$crumbs = $this->category_crumbs( $post );
		} elseif ( $type->has_archive ) {
			$crumb = $this->archive_crumb( $type );

			if ( null !== $crumb ) {
				$crumbs[] = $crumb;
			}
		}

		if ( $type->hierarchical ) {
			$crumbs = array_merge( $crumbs, $this->parent_crumbs( $post ) );
		}

		return count( $crumbs ) > self::MAX_ANCESTORS ? null : $crumbs;
	}

	/**
	 * The category chain of a standard post: its one category and the parents of it, from the root down.
	 *
	 * @param WP_Post $post The stored post.
	 * @return array<int, array{name: string, url: string}>
	 */
	private function category_crumbs( WP_Post $post ): array {
		if ( ! is_object_in_taxonomy( 'post', 'category' ) ) {
			return array();
		}

		$terms = get_the_terms( $post, 'category' );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		$default = (int) get_option( 'default_category' );
		$others  = array();

		foreach ( $terms as $term ) {
			// The default category only stands in when it is the one category the post has, and then it stands for nothing.
			if ( $term instanceof WP_Term && (int) $term->term_id !== $default ) {
				$others[ (int) $term->term_id ] = $term;
			}
		}

		if ( array() === $others ) {
			return array();
		}

		ksort( $others );

		return $this->term_chain( reset( $others ), true );
	}

	/**
	 * The crumbs of a hierarchical term: its parents from the root down, and the term itself when asked.
	 *
	 * @param WP_Term $term        The term.
	 * @param bool    $with_itself Whether the term is the last crumb (a post under it) or the page itself (its own archive).
	 * @return array<int, array{name: string, url: string}>
	 */
	private function term_chain( WP_Term $term, bool $with_itself ): array {
		// The nearest parents first, at most one more than a trail may have (so a too deep one is seen as too deep), then from the root down.
		$ids = array_reverse( array_map( 'intval', array_slice( get_ancestors( (int) $term->term_id, (string) $term->taxonomy, 'taxonomy' ), 0, self::MAX_ANCESTORS + 1 ) ) );

		if ( $with_itself ) {
			$ids[] = (int) $term->term_id;
		}

		$crumbs = array();

		foreach ( $ids as $id ) {
			$member = (int) $term->term_id === $id ? $term : get_term( $id, (string) $term->taxonomy );
			$crumb  = $member instanceof WP_Term ? $this->term_crumb( $member ) : null;

			if ( null !== $crumb ) {
				$crumbs[] = $crumb;
			}
		}

		return $crumbs;
	}

	/**
	 * One term as a crumb, or null when it has no address.
	 *
	 * @param WP_Term $term The term.
	 * @return array{name: string, url: string}|null
	 */
	private function term_crumb( WP_Term $term ): ?array {
		$url = ObjectFacts::term_url( $term );

		return null === $url ? null : array(
			'name' => Text::from_html( (string) $term->name ),
			'url'  => $url,
		);
	}

	/**
	 * The archive of a post type as a crumb, or null when it has no archive address.
	 *
	 * @param WP_Post_Type $type The post type.
	 * @return array{name: string, url: string}|null
	 */
	private function archive_crumb( WP_Post_Type $type ): ?array {
		$url = get_post_type_archive_link( $type->name );

		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return array(
			'name' => Text::from_html( (string) $type->label ),
			'url'  => $url,
		);
	}

	/**
	 * The public parents of a page of a hierarchical type, from the root down.
	 *
	 * @param WP_Post $post The stored page.
	 * @return array<int, array{name: string, url: string}>
	 */
	private function parent_crumbs( WP_Post $post ): array {
		$crumbs = array();

		// The nearest parents first, at most one more than a trail may have, then from the root down.
		foreach ( array_reverse( array_slice( get_post_ancestors( $post ), 0, self::MAX_ANCESTORS + 1 ) ) as $id ) {
			$parent = get_post( (int) $id );

			if ( ! $parent instanceof WP_Post || ObjectFacts::visibility( $parent )['restricted'] ) {
				continue;
			}

			$url = ObjectFacts::post_url( $parent );

			if ( null !== $url ) {
				$crumbs[] = array(
					'name' => Text::from_html( (string) $parent->post_title ),
					'url'  => $url,
				);
			}
		}

		return $crumbs;
	}

	/**
	 * The ancestors of a term archive: the parents of a hierarchical term, none for a flat taxonomy.
	 *
	 * @param Context $context A term context.
	 * @return array<int, array{name: string, url: string}>|null
	 */
	private function of_term( Context $context ): ?array {
		$term = get_term( $context->object_id, $context->subtype );

		if ( ! $term instanceof WP_Term || (int) $term->term_id !== $context->object_id ) {
			return null;
		}

		$crumbs = is_taxonomy_hierarchical( (string) $term->taxonomy ) ? $this->term_chain( $term, false ) : array();

		return count( $crumbs ) > self::MAX_ANCESTORS ? null : $crumbs;
	}
}
