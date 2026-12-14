<?php
/**
 * The bounded product SEO inventory.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\InventoryRow;
use MagneroSEO\Domain\Commerce\ProductSource;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use WP_Post;
use WP_Query;

/**
 * One page of the product inventory: one WP_Query of the source's product post type (all product statuses, newest first, limited to what the signed in person may read: perm "readable", so the private products of somebody else are not listed to a person who may not read them), the SEO
 * fields the editor set (MetaRepository) and the reported facts without reviews. Twenty per page, at most fifty pages (the first
 * thousand products, with a flag). Read only; no order or customer. A variable product's line carries its variants as a bounded set (VariantSet::MAX_VARIANTS): the
 * worst case of one page is PER_PAGE products and, for each, one query of variations of at most that many. row() gives the one line of one product.
 */
final class InventoryReader {

	/**
	 * Products per page.
	 */
	public const PER_PAGE = 20;

	/**
	 * Most pages.
	 */
	public const MAX_PAGES = 50;

	/**
	 * Creates the reader.
	 *
	 * @param MetaRepository $post_meta The per object SEO data of posts.
	 */
	public function __construct( private readonly MetaRepository $post_meta ) {
	}

	/**
	 * One page of the inventory of a source.
	 *
	 * @param ProductSource $source The shop plugin adapter.
	 * @param int           $page   The page, from 1; out of range pages are clamped.
	 * @return array{rows: InventoryRow[], total: int, pages: int, page: int, capped: bool}
	 */
	public function page( ProductSource $source, int $page ): array {
		$empty = array(
			'rows'   => array(),
			'total'  => 0,
			'pages'  => 1,
			'page'   => 1,
			'capped' => false,
		);

		if ( ! $source->is_available() ) {
			return $empty;
		}

		$type_object     = get_post_type_object( $source->post_type() );
		$can_edit_others = is_object( $type_object ) && isset( $type_object->cap->edit_others_posts ) && is_string( $type_object->cap->edit_others_posts ) && current_user_can( $type_object->cap->edit_others_posts );
		$statuses        = $can_edit_others ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : array( 'publish', 'private' );

		$query = new WP_Query(
			array(
				'post_type'           => $source->post_type(),
				'post_status'         => $statuses,
				'perm'                => 'readable',
				'posts_per_page'      => self::PER_PAGE,
				'paged'               => max( 1, min( self::MAX_PAGES, $page ) ),
				'orderby'             => 'ID',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
			)
		);
		$total = (int) $query->found_posts;
		$rows  = array();

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post && current_user_can( 'read_post', $post->ID ) ) {
				$rows[] = $this->line( $source, $post );
			}
		}

		return array(
			'rows'   => $rows,
			'total'  => $total,
			'pages'  => max( 1, min( self::MAX_PAGES, (int) ceil( $total / self::PER_PAGE ) ) ),
			'page'   => max( 1, min( self::MAX_PAGES, $page ) ),
			'capped' => $total > self::PER_PAGE * self::MAX_PAGES,
		);
	}

	/**
	 * The line of ONE product, with the very same facts and SEO fields as its line of a page of the inventory (the product drawer of the editor reads it), or null when the post is
	 * not a post of the source's type or the shop plugin is not available. Caller checks who may see it; this only reads.
	 *
	 * @param ProductSource $source  The shop plugin adapter.
	 * @param int           $post_id The product post ID.
	 */
	public function row( ProductSource $source, int $post_id ): ?InventoryRow {
		$post = $post_id > 0 && $source->is_available() ? get_post( $post_id ) : null;

		return $post instanceof WP_Post && $post->post_type === $source->post_type() && current_user_can( 'read_post', $post->ID ) ? $this->line( $source, $post ) : null;
	}

	/**
	 * The line of a product post: the facts without reviews (for a variable product they include its variants, at most the bound of VariantSet, so a page of the inventory reads at most
	 * PER_PAGE products and, for each, one bounded query of variations and at most that many of them) and the SEO fields the editor set.
	 *
	 * @param ProductSource $source The shop plugin adapter.
	 * @param WP_Post       $post   The product post.
	 */
	private function line( ProductSource $source, WP_Post $post ): InventoryRow {
		$meta = $this->post_meta->get( $post->ID );

		return InventoryRow::create(
			$post->ID,
			get_the_title( $post ),
			$post->post_status,
			$source->facts( $post->ID, false ),
			'' !== (string) ( $meta['title'] ?? '' ),
			'' !== (string) ( $meta['description'] ?? '' ),
			true === ( $meta['noindex'] ?? false )
		);
	}
}
