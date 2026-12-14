<?php
/**
 * The WooCommerce products as product facts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use Generator;
use MagneroSEO\Domain\Commerce\Dependency;
use MagneroSEO\Domain\Commerce\Offer;
use MagneroSEO\Domain\Commerce\ProductFacts;
use MagneroSEO\Domain\Commerce\ProductRead;
use MagneroSEO\Domain\Commerce\ProductReadSource;
use MagneroSEO\Domain\Commerce\Review;
use MagneroSEO\Domain\Commerce\Variant;
use MagneroSEO\Domain\Commerce\VariantAxis;
use MagneroSEO\Domain\Commerce\VariantSet;
use Throwable;

/**
 * Reads a WooCommerce product through WooCommerce's own functions and getters only (no order, customer or table; no write), via
 * Functions. Simple and external products give an Offer; other types none. The price is what WooCommerce shows (wc_get_price_to_display),
 * formatted with the shop's decimals (at most four); availability comes from the stock status. SKU, GTIN (get_global_unique_id), brand
 * (product_brand term, else "brand" attribute) and MPN ("mpn" attribute) are read as stored; nothing stands in for an empty one. Ratings and
 * reviews (when asked and enabled): get_rating_counts() and the five newest approved top-level reviews with a rating above zero.
 *
 * A variable product is NOT given a price range. Its published variations are its variants: they are read with ONE bounded query (wc_get_products
 * for the product's own published variations, at most VariantSet::MAX_VARIANTS of them, with the shop's own total) BEFORE anything of them is
 * turned into a value, and each becomes a Variant with its own price, SKU, GTIN, address and image (the variation's own values, never the parent's, read in
 * the "edit" context) and its value for each attribute the product's variations choose. The ID of the group is the product's own SKU and nothing
 * else. A variation that has no valid price is no variant (WooCommerce does not offer it either) and does not count as one that was not read; when the
 * shop has more variations than are read, the set says it is capped. When the variations cannot be read at all the facts carry the note
 * "variants_unreadable" and no price: the product's own output is then never replaced by a node without its prices (ProductSchema).
 */
final class WooProducts implements ProductReadSource {

	/**
	 * The product types that have an offer of their own.
	 */
	private const OFFER_TYPES = array( 'simple', 'external' );

	/**
	 * Creates the adapter.
	 *
	 * @param Functions $api The door to WooCommerce and WordPress functions.
	 */
	public function __construct( private readonly Functions $api ) {
	}

	/**
	 * The id of the shop plugin.
	 */
	public function provider(): string {
		return Dependency::WOOCOMMERCE;
	}

	/**
	 * The post type of WooCommerce products.
	 */
	public function post_type(): string {
		return 'product';
	}

	/**
	 * Whether WooCommerce is loaded: its version constant and its product function are there.
	 */
	public function is_available(): bool {
		return is_string( $this->api->constant( 'WC_VERSION' ) ) && $this->api->has( 'wc_get_product' );
	}

	/**
	 * The facts of one product.
	 *
	 * @param int  $post_id The ID of the product post.
	 * @param bool $reviews Whether the ratings and reviews are read as well.
	 */
	public function facts( int $post_id, bool $reviews ): ?ProductFacts {
		return $this->collect( $post_id, $reviews )->facts;
	}

	/**
	 * The typed read of one product: its facts, a known exclusion or the fact that the read could not be told.
	 *
	 * The read runs inside the monitor of the door, so that a failure of any native call or helper is never taken for a product that simply is not one. Facts that carry the note
	 * "variants_unreadable" are not a known product here (facts() still returns them as they are).
	 *
	 * @param int     $post_id The ID of the product post.
	 * @param bool    $reviews Whether the ratings and reviews are read as well.
	 * @param Closure $allow   Answers true while the current read may continue; it is not a permission.
	 */
	public function read_facts( int $post_id, bool $reviews, Closure $allow ): ProductRead {
		$observed = $this->api->monitor( fn (): ProductRead => $this->collect( $post_id, $reviews ), $allow );
		$read     = $observed['value'];

		if ( true !== $observed['known'] || ! $read instanceof ProductRead ) {
			return ProductRead::unavailable();
		}

		if ( null !== $read->facts && in_array( 'variants_unreadable', $read->facts->notes, true ) ) {
			return ProductRead::unavailable();
		}

		return $read;
	}

	/**
	 * Reads the product once: the facts, or why there are none.
	 *
	 * @param int  $post_id The ID of the product post.
	 * @param bool $reviews Whether the ratings and reviews are read as well.
	 */
	private function collect( int $post_id, bool $reviews ): ProductRead {
		if ( $post_id < 1 ) {
			return ProductRead::excluded( 'invalid_id' );
		}

		if ( ! $this->is_available() ) {
			return ProductRead::excluded( 'provider_missing' );
		}

		$post_type = $this->api->call( 'get_post_type', array( $post_id ) );

		if ( 'product' !== $post_type ) {
			return is_string( $post_type ) ? ProductRead::excluded( 'not_product' ) : ProductRead::unavailable();
		}

		try {
			$product = $this->api->call( 'wc_get_product', array( $post_id ) );
			$type    = $this->api->invoke( $product, 'get_type' );

			if ( ! is_object( $product ) || ! is_string( $type ) ) {
				return ProductRead::unavailable();
			}

			$link     = $this->api->invoke( $product, 'get_permalink' );
			$link     = is_string( $link ) ? $link : '';
			$variable = 'variable' === $type;
			$group    = $variable ? $this->variants( $product, $post_id, $link ) : array(
				'set'   => null,
				'notes' => array(),
			);
			$data     = array(
				'name'        => $this->api->invoke( $product, 'get_name' ),
				'description' => $this->description( $product ),
				'sku'         => $this->api->invoke( $product, 'get_sku' ),
				'gtin'        => $this->api->invoke( $product, 'get_global_unique_id' ),
				'mpn'         => $this->api->invoke( $product, 'get_attribute', array( 'mpn' ) ),
				'brand'       => $this->brand( $post_id, $product ),
				'images'      => $this->images( $product ),
				'offer'       => $variable ? null : $this->offer( $product, $type, $link ),
				'variants'    => $group['set'],
				'group_id'    => null === $group['set'] ? '' : $this->api->invoke( $product, 'get_sku' ),
				'notes'       => $group['notes'],
			);

			if ( $reviews ) {
				$data += $this->review_data( $product, $post_id );
			}

			$facts = ProductFacts::create( $data );

			if ( null !== $facts ) {
				return ProductRead::known( $facts );
			}

			return is_string( $data['name'] ) ? ProductRead::excluded( 'invalid_name' ) : ProductRead::unavailable();
		} catch ( Throwable ) {
			return ProductRead::unavailable();
		}
	}

	/**
	 * The short description, else the description, without shortcodes.
	 *
	 * @param object $product The product.
	 */
	private function description( object $product ): string {
		$text = $this->api->invoke( $product, 'get_short_description' );

		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			$text = $this->api->invoke( $product, 'get_description' );
		}

		$plain = is_string( $text ) ? $this->api->call( 'strip_shortcodes', array( $text ) ) : '';

		return is_string( $plain ) ? $plain : '';
	}

	/**
	 * The first brand of the product: the name of its term in the product_brand taxonomy, else the "brand" attribute.
	 *
	 * @param int    $post_id The product post ID.
	 * @param object $product The product.
	 */
	private function brand( int $post_id, object $product ): string {
		$terms = $this->api->call( 'get_the_terms', array( $post_id, 'product_brand' ) );

		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( is_object( $term ) && isset( $term->name ) && is_string( $term->name ) && '' !== $term->name ) {
					return $term->name;
				}
			}
		}

		$attribute = $this->api->invoke( $product, 'get_attribute', array( 'brand' ) );

		return is_string( $attribute ) ? $attribute : '';
	}

	/**
	 * The addresses of the main image and the gallery images, at most the bound of the facts.
	 *
	 * The main image comes first, then the gallery in its order, each image once. The walk ends at the MAX_IMAGES-th distinct image: nothing behind it is looked at, copied or compared, however
	 * long the gallery is (a plugin can fill it with hundreds of images, and the list WooCommerce hands over is as long as it is). The images found so far are a set keyed by ID, so a repeat is found
	 * at once and the work is the number of elements in front of the last image that counts, not its square.
	 *
	 * @param object $product The product.
	 * @return string[]
	 */
	private function images( object $product ): array {
		$ids = array();

		foreach ( self::candidates( $this->api->invoke( $product, 'get_image_id' ), $this->api->invoke( $product, 'get_gallery_image_ids' ) ) as $id ) {
			if ( ! is_numeric( $id ) || (int) $id < 1 || isset( $ids[ (int) $id ] ) ) {
				continue;
			}

			$ids[ (int) $id ] = (int) $id;

			if ( count( $ids ) >= ProductFacts::MAX_IMAGES ) {
				break;
			}
		}

		if ( array() !== $ids ) {
			$this->api->call( '_prime_post_caches', array( array_values( $ids ), false, true ) );
		}

		$urls = array();

		foreach ( $ids as $id ) {
			$url = $this->api->call( 'wp_get_attachment_url', array( $id ) );

			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * The candidates for the images of a product, one at a time and in order: the main image, then the gallery when it is a list. Nothing is copied: the gallery is read where it is.
	 *
	 * @param mixed $main    What the product answers as its main image.
	 * @param mixed $gallery What the product answers as its gallery.
	 * @return Generator<int, mixed>
	 */
	private static function candidates( mixed $main, mixed $gallery ): Generator {
		yield $main;

		if ( is_array( $gallery ) ) {
			foreach ( $gallery as $id ) {
				yield $id;
			}
		}
	}

	/**
	 * The offer of a product that has one of its own, or null when it has none to state.
	 *
	 * @param object $product The product.
	 * @param string $type    Its WooCommerce type.
	 * @param string $url     Its address.
	 */
	private function offer( object $product, string $type, string $url ): ?Offer {
		$currency = $this->api->call( 'get_woocommerce_currency' );
		$price    = $this->api->invoke( $product, 'get_price' );

		if ( ! in_array( $type, self::OFFER_TYPES, true ) || ! is_string( $currency ) || ! is_scalar( $price ) || '' === (string) $price ) {
			return null;
		}

		$display = $this->api->call( 'wc_get_price_to_display', array( $product ) );
		$value   = is_scalar( $display ) && ! is_bool( $display ) && '' !== (string) $display ? $display : $price;

		return Offer::single( $this->amount( $value ), $currency, $this->availability( $product ), $url, $this->sale_end( $product ) );
	}

	/**
	 * The availability a stock status states, or an empty string for a status that is none of the three.
	 *
	 * @param object $product The product or variation.
	 */
	private function availability( object $product ): string {
		return match ( $this->api->invoke( $product, 'get_stock_status' ) ) {
			'instock' => 'InStock',
			'outofstock' => 'OutOfStock',
			'onbackorder' => 'BackOrder',
			default => '',
		};
	}

	/**
	 * The variants of a variable product, from its published variations: one bounded read, then one Variant for each variation that has a valid price.
	 *
	 * @param object $product The variable product.
	 * @param int    $post_id The product post ID.
	 * @param string $link    The address of the product's page.
	 * @return array{set: VariantSet|null, notes: string[]}
	 */
	private function variants( object $product, int $post_id, string $link ): array {
		$currency = $this->api->call( 'get_woocommerce_currency' );
		$found    = $this->api->call(
			'wc_get_products',
			array(
				array(
					'parent'   => $post_id,
					'type'     => 'variation',
					'status'   => 'publish',
					'limit'    => VariantSet::MAX_VARIANTS,
					'page'     => 1,
					'paginate' => true,
					'orderby'  => 'menu_order',
					'order'    => 'ASC',
					'return'   => 'objects',
				),
			)
		);
		$items    = is_object( $found ) && isset( $found->products ) ? $found->products : $found;

		if ( ! is_string( $currency ) || ! is_array( $items ) ) {
			return array(
				'set'   => null,
				'notes' => array( 'variants_unreadable' ),
			);
		}

		// The shop's own total says how many variations there are; nothing beyond the bound is turned into a value, whatever the query gave back.
		$read  = count( $items );
		$total = is_object( $found ) && isset( $found->total ) && is_int( $found->total ) && $found->total >= $read ? $found->total : $read;
		$items = array_slice( array_values( $items ), 0, VariantSet::MAX_VARIANTS );

		usort( $items, fn ( mixed $left, mixed $right ): int => $this->order_of( $left ) <=> $this->order_of( $right ) );

		$axes             = $this->axes( $product );
		$variation_images = array();
		$image_ids        = array();

		foreach ( $items as $index => $variation ) {
			if ( ! is_object( $variation ) ) {
				continue;
			}

			$image = $this->api->invoke( $variation, 'get_image_id', array( 'edit' ) );
			$id    = is_numeric( $image ) && (int) $image > 0 ? (int) $image : 0;

			$variation_images[ $index ] = $id;

			if ( $id > 0 ) {
				$image_ids[ $id ] = $id;
			}
		}

		if ( array() !== $image_ids ) {
			$this->api->call( '_prime_post_caches', array( array_values( $image_ids ), false, true ) );
		}

		$variants = array();

		foreach ( $items as $index => $variation ) {
			$variant = is_object( $variation ) ? $this->variant( $variation, $axes, $currency, $variation_images[ $index ] ?? 0 ) : null;

			if ( null !== $variant ) {
				$variants[] = $variant;
			}
		}

		// A variation that has no valid price is not offered, so it is neither a variant nor one that was left unread.
		$skipped = count( $items ) - count( $variants );
		$notes   = array() === $variants && $total > count( $items ) ? array( 'variants_unreadable' ) : array();

		return array(
			'set'   => VariantSet::create( $variants, array_map( static fn ( array $axis ): VariantAxis => $axis['axis'], $axes ), max( count( $variants ), $total - $skipped ), $link ),
			'notes' => $notes,
		);
	}

	/**
	 * The place of a variation in the order of the variants: the order the shop gave it, then its ID, so that equal places never fall by chance.
	 *
	 * @param mixed $variation A variation.
	 * @return array{0: int, 1: int}
	 */
	private function order_of( mixed $variation ): array {
		$place = $this->api->invoke( $variation, 'get_menu_order' );
		$id    = $this->api->invoke( $variation, 'get_id' );

		return array( is_int( $place ) ? $place : 0, is_int( $id ) ? $id : 0 );
	}

	/**
	 * The attributes the variations of a product choose a value of, as axes: its key (what the variations store their values under), its label and, for an attribute that is a
	 * taxonomy, the name of each term by its slug (the variation stores the slug; the name is what a page shows).
	 *
	 * @param object $product The variable product.
	 * @return list<array{axis: VariantAxis, taxonomy: bool, names: array<array-key, string>}>
	 */
	private function axes( object $product ): array {
		$attributes = $this->api->invoke( $product, 'get_attributes' );
		$axes       = array();

		foreach ( is_array( $attributes ) ? $attributes : array() as $key => $attribute ) {
			$name = is_object( $attribute ) ? $this->api->invoke( $attribute, 'get_name' ) : null;

			if ( ! is_string( $key ) || ! is_string( $name ) || true !== $this->api->invoke( $attribute, 'get_variation' ) ) {
				continue;
			}

			$taxonomy = true === $this->api->invoke( $attribute, 'is_taxonomy' );
			$label    = $taxonomy ? $this->api->call( 'wc_attribute_label', array( $name ) ) : $name;
			$axis     = VariantAxis::create( $key, $label );
			$names    = array();

			if ( null === $axis ) {
				continue;
			}

			if ( $taxonomy ) {
				$terms = $this->api->invoke( $attribute, 'get_terms' );

				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					if ( is_object( $term ) && isset( $term->slug, $term->name ) && is_string( $term->slug ) && is_string( $term->name ) ) {
						$names[ $term->slug ] = $term->name;
					}
				}
			}

			$axes[] = array(
				'axis'     => $axis,
				'taxonomy' => $taxonomy,
				'names'    => $names,
			);
		}

		return $axes;
	}

	/**
	 * The variant of one variation, or null when it has no valid price or no valid ID. Its SKU, GTIN and image are its own ("edit" context: the variation that has none does not
	 * borrow the product's).
	 *
	 * @param object                                                                          $variation The variation.
	 * @param list<array{axis: VariantAxis, taxonomy: bool, names: array<array-key, string>}> $axes      The axes of the product.
	 * @param string                                                                          $currency  The shop's currency.
	 */
	private function variant( object $variation, array $axes, string $currency, int $image_id ): ?Variant {
		$price = $this->api->invoke( $variation, 'get_price' );

		if ( ! is_scalar( $price ) || '' === (string) $price ) {
			return null;
		}

		$display = $this->api->call( 'wc_get_price_to_display', array( $variation ) );
		$value   = is_scalar( $display ) && ! is_bool( $display ) && '' !== (string) $display ? $display : $price;
		$offer   = Offer::single( $this->amount( $value ), $currency, $this->availability( $variation ), '', $this->sale_end( $variation ) );
		$url     = $image_id > 0 ? $this->api->call( 'wp_get_attachment_url', array( $image_id ) ) : null;

		return Variant::create(
			array(
				'id'     => $this->api->invoke( $variation, 'get_id' ),
				'name'   => $this->api->invoke( $variation, 'get_name' ),
				'sku'    => $this->api->invoke( $variation, 'get_sku', array( 'edit' ) ),
				'gtin'   => $this->api->invoke( $variation, 'get_global_unique_id', array( 'edit' ) ),
				'url'    => $this->api->invoke( $variation, 'get_permalink' ),
				'image'  => $url,
				'offer'  => $offer,
				'values' => $this->values( $variation, $axes ),
			)
		);
	}

	/**
	 * The value a variation has for each axis, by the key of the axis: the name of the term for a taxonomy attribute (a slug whose term is not known gives none), the stored text for
	 * another one. A variation that accepts any value of an attribute has none for it.
	 *
	 * @param object                                                                          $variation The variation.
	 * @param list<array{axis: VariantAxis, taxonomy: bool, names: array<array-key, string>}> $axes      The axes of the product.
	 * @return array<string, string>
	 */
	private function values( object $variation, array $axes ): array {
		$stored = $this->api->invoke( $variation, 'get_variation_attributes', array( false ) );
		$values = array();

		foreach ( $axes as $entry ) {
			$value = is_array( $stored ) ? ( $stored[ $entry['axis']->key ] ?? '' ) : '';

			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			$text = $entry['taxonomy'] ? ( $entry['names'][ $value ] ?? '' ) : $value;

			if ( '' !== $text ) {
				$values[ $entry['axis']->key ] = $text;
			}
		}

		return $values;
	}

	/**
	 * A price as WooCommerce formats it with the shop's decimals, at most four; an empty string when it cannot be formatted.
	 *
	 * @param mixed $value The price.
	 */
	private function amount( mixed $value ): string {
		$decimals = $this->api->call( 'wc_get_price_decimals' );
		$text     = is_scalar( $value ) ? $this->api->call( 'wc_format_decimal', array( $value, is_int( $decimals ) ? max( 0, min( 4, $decimals ) ) : 2 ) ) : null;

		return is_string( $text ) ? $text : '';
	}

	/**
	 * The last day of the sale price of a product that is on sale now and has a stored end date in the future, else an empty string.
	 *
	 * @param object $product The product or variation.
	 */
	private function sale_end( object $product ): string {
		if ( true !== $this->api->invoke( $product, 'is_on_sale' ) ) {
			return '';
		}

		$stamp = $this->api->invoke( $this->api->invoke( $product, 'get_date_on_sale_to' ), 'getTimestamp' );

		if ( ! is_int( $stamp ) || $stamp <= time() ) {
			return '';
		}

		$date = $this->api->call( 'wp_date', array( 'Y-m-d', $stamp ) );

		return is_string( $date ) && '' !== $date ? $date : gmdate( 'Y-m-d', $stamp );
	}

	/**
	 * The rating counts and the newest rated reviews of a product, when ratings are enabled for it.
	 *
	 * @param object $product The product.
	 * @param int    $post_id The product post ID.
	 * @return array{rating_counts?: array<int, int>, reviews?: Review[]}
	 */
	private function review_data( object $product, int $post_id ): array {
		if ( true !== $this->api->invoke( $product, 'get_reviews_allowed' ) || ( $this->api->has( 'wc_review_ratings_enabled' ) && true !== $this->api->call( 'wc_review_ratings_enabled' ) ) ) {
			return array();
		}

		$stored = $this->api->invoke( $product, 'get_rating_counts' );
		$counts = array();

		foreach ( is_array( $stored ) ? $stored : array() as $stars => $count ) {
			if ( is_numeric( $stars ) && is_numeric( $count ) ) {
				$counts[ (int) $stars ] = (int) $count;
			}
		}

		if ( array_sum( $counts ) < 1 ) {
			return array( 'rating_counts' => $counts );
		}

		$comments = $this->api->call(
			'get_comments',
			array(
				array(
					'number'      => ProductFacts::MAX_REVIEWS,
					'post_id'     => $post_id,
					'status'      => 'approve',
					'post_status' => 'publish',
					'post_type'   => 'product',
					'parent'      => 0,
					'orderby'     => 'comment_date_gmt',
					'order'       => 'DESC',
					'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Five rows of one product, the same query WooCommerce uses for its own review markup: only reviews that carry a rating above zero count.
						array(
							'key'     => 'rating',
							'type'    => 'NUMERIC',
							'compare' => '>',
							'value'   => 0,
						),
					),
				),
			)
		);
		$reviews  = array();

		foreach ( is_array( $comments ) ? $comments : array() as $comment ) {
			$review = $this->review( $comment );

			if ( null !== $review ) {
				$reviews[] = $review;
			}
		}

		return array(
			'rating_counts' => $counts,
			'reviews'       => $reviews,
		);
	}

	/**
	 * One review from a comment object, or null when it is not a valid review.
	 *
	 * @param mixed $comment A comment object of the product.
	 */
	private function review( mixed $comment ): ?Review {
		if ( ! is_object( $comment ) || ! isset( $comment->comment_ID, $comment->comment_author, $comment->comment_content, $comment->comment_date_gmt ) || ! is_string( $comment->comment_date_gmt ) ) {
			return null;
		}

		return Review::create(
			$comment->comment_author,
			$this->api->call( 'get_comment_meta', array( (int) $comment->comment_ID, 'rating', true ) ),
			$comment->comment_content,
			substr( $comment->comment_date_gmt, 0, 10 )
		);
	}
}
