<?php
/**
 * The one structured data graph of a Web Story.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use InvalidArgumentException;
use MagneroSEO\Domain\Schema\ArticleAuthor;
use MagneroSEO\Domain\Schema\GraphValidator;
use MagneroSEO\Domain\Schema\Identity;
use MagneroSEO\Domain\Schema\Timestamp;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use RuntimeException;

/**
 * Joins what the Web Stories plugin says about a story (an Article with its publisher and logo, the poster, the dates and, for a shopping story, a list of products) to the graph that the shared
 * projection built for the same page, so that the page has ONE graph and ONE article:
 *
 *  - the graph of the projection stays exactly as it is (site, page, breadcrumb trail, owner, advanced nodes) and is only added to;
 *  - the story's article is the article of the projection when it has one; otherwise a new Article node is made, with the identifier the shared identity gives an article of that address. There is never a second
 *    article and never a second writer of it;
 *  - the headline and the description are the shared decision's; the article points at the page node and the page node at the article;
 *  - the author is the safe public display name that the caller proved (ArticleAuthor judges it again: an address, an e-mail address or anything with markup is left out), never the vendor's value;
 *  - the vendor's publisher (name and logo), poster, dates and products are read through a closed shape (the fields below, each of a checked type and size) and written again from that shape: an unknown
 *    field, an object, a value of the wrong type or a value that cannot be written is dropped, never copied. The publisher is a reference to the site's owner node when that node is the same organization
 *    (and loses no logo), otherwise one small organization node of the story, so that the logo is kept.
 *
 * Bounds, all enforced here and none of them cut: at most 64 nodes, 32 fields per node, 8192 bytes per text, 20 products, 5 offers per product, 16 levels and 2048 elements of the vendor's data, and 256 KiB of encoded graph. Anything
 * over a bound, anything that is not valid UTF-8 or not of the shape, a vendor graph that describes another address, a dangling reference and a graph that cannot be written give NO nodes and one fixed
 * diagnostic: a partial graph is never published.
 *
 * It is a pure, stateless function: it reads no setting, request, user, clock or global, runs nothing of its input and holds nothing of it. Its result is plain data that JsonLd writes.
 */
final class StoryGraph {

	/**
	 * Most nodes of the final graph.
	 */
	public const MAX_NODES = 64;

	/**
	 * Most fields of one node.
	 */
	public const MAX_FIELDS = 32;

	/**
	 * Most bytes of one text.
	 */
	public const MAX_TEXT_BYTES = 8192;

	/**
	 * Most products of a story.
	 */
	public const MAX_PRODUCTS = 20;

	/**
	 * Deepest level of the vendor's data.
	 */
	public const MAX_DEPTH = 16;

	/**
	 * Most elements (keys, values and lists, all levels) of the vendor's data.
	 */
	public const MAX_ELEMENTS = 2048;

	/**
	 * Most bytes of the encoded graph.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * Largest width or height of an image.
	 */
	public const MAX_SIZE = 100000;

	/**
	 * Most offers of a product.
	 */
	private const MAX_OFFERS = 5;

	/**
	 * The projection gave no graph (a page with no graph: noindex, not public, or the schema is off).
	 */
	public const PROJECTED_EMPTY = 'projected_empty';

	/**
	 * The graph of the projection is not a list of nodes within the bounds.
	 */
	public const PROJECTED_INVALID = 'projected_invalid';

	/**
	 * The graph of the projection has no page node for the address of the story.
	 */
	public const PAGE_MISSING = 'page_missing';

	/**
	 * The graph of the projection already has more than one article.
	 */
	public const ARTICLE_CONFLICT = 'article_conflict';

	/**
	 * The vendor's data is not an article of the expected shape, or holds a value that cannot be written.
	 */
	public const VENDOR_INVALID = 'vendor_invalid';

	/**
	 * The vendor's data is over a bound (depth, elements, text, products).
	 */
	public const VENDOR_OVER_BOUND = 'vendor_over_bound';

	/**
	 * The vendor's article describes another address than the story.
	 */
	public const VENDOR_IDENTITY = 'vendor_identity_mismatch';

	/**
	 * There is no text for the headline of the article.
	 */
	public const HEADLINE_MISSING = 'headline_missing';

	/**
	 * The final graph is over a bound.
	 */
	public const OVER_BOUND = 'over_bound';

	/**
	 * The final graph holds a reference that nothing answers, or two nodes of one identifier.
	 */
	public const UNRESOLVED = 'unresolved_reference';

	/**
	 * The final graph cannot be written as safe JSON.
	 */
	public const UNWRITABLE = 'unwritable';

	/**
	 * Note: the supplied author name was refused and the article has none.
	 */
	public const AUTHOR_UNSAFE = 'author_unsafe';

	/**
	 * Note: the vendor's publisher was not usable (no name, or no identifier could be made) and is not in the graph.
	 */
	public const PUBLISHER_DROPPED = 'publisher_dropped';

	/**
	 * Note: the vendor's list of products was not of the expected shape, and it is not in the graph.
	 */
	public const PRODUCTS_DROPPED = 'products_dropped';

	/**
	 * Note: a product of the vendor had no name and is not in the graph.
	 */
	public const PRODUCT_DROPPED = 'product_dropped';

	/**
	 * Joins the vendor's story data to the graph of the projection.
	 *
	 * @param mixed                                          $vendor    The decoded article of the Web Stories plugin (an associative array), or null when there is none.
	 * @param array<array-key, mixed>                        $projected The nodes of the graph of the projection.
	 * @param string                                         $author    The safe public display name of the author, empty for none.
	 * @param string                                         $url       The address of the story (its permalink), which the vendor's article must name.
	 * @param array{headline?: string, description?: string} $facts     The shared headline and description of the story.
	 * @return array{nodes: list<array<string, mixed>>, diagnostics: list<string>} The nodes and the fixed notes; no nodes and one code when nothing may be published.
	 */
	public static function merge( mixed $vendor, array $projected, string $author, string $url, array $facts = array() ): array {
		if ( array() === $projected ) {
			return self::refused( self::PROJECTED_EMPTY );
		}

		if ( ! self::nodes_ok( $projected ) ) {
			return self::refused( self::PROJECTED_INVALID );
		}

		$nodes = array_values( $projected );
		$page  = self::page_index( $nodes, Url::sanitize( $url ) );

		if ( null === $page ) {
			return self::refused( self::PAGE_MISSING );
		}

		$articles = array();

		foreach ( $nodes as $index => $node ) {
			if ( in_array( $node['@type'], GraphValidator::ARTICLE_TYPES, true ) ) {
				$articles[] = $index;
			}
		}

		if ( count( $articles ) > 1 ) {
			return self::refused( self::ARTICLE_CONFLICT );
		}

		$page_url = (string) Url::sanitize( $nodes[ $page ]['url'] );
		$data     = self::empty_data();

		if ( null !== $vendor ) {
			$read = self::vendor( $vendor, array( (string) Url::sanitize( $url ), $page_url ) );

			if ( is_string( $read ) ) {
				return self::refused( $read );
			}

			$data = $read;
		}

		$notes   = $data['notes'];
		$page_id = (string) $nodes[ $page ]['@id'];
		$person  = ArticleAuthor::from_display_name( '' === $author ? null : $author );

		if ( array() !== $person['diagnostics'] ) {
			$notes[] = self::AUTHOR_UNSAFE;
		}

		$article = self::article( $nodes, $articles, $nodes[ $page ], $page_url, $page_id, $facts );

		if ( null === $article ) {
			return self::refused( null === Identity::from_url( $page_url, 'article' ) ? self::PAGE_MISSING : self::HEADLINE_MISSING );
		}

		$article_id = (string) $article['@id'];
		$extra      = array();

		foreach ( array(
			'datePublished' => $data['published'],
			'dateModified'  => $data['modified'],
			'author'        => $person['author'],
			'image'         => $data['image'],
		) as $field => $value ) {
			if ( null !== $value && ! isset( $article[ $field ] ) ) {
				$article[ $field ] = $value;
			}
		}

		if ( ! isset( $article['publisher'] ) && null !== $data['publisher'] ) {
			$publisher = self::publisher( $nodes, $data['publisher'], $page_url );

			if ( null === $publisher ) {
				$notes[] = self::PUBLISHER_DROPPED;
			} else {
				$article['publisher'] = array( '@id' => $publisher['id'] );

				if ( null !== $publisher['node'] ) {
					$extra[] = $publisher['node'];
				}
			}
		}

		if ( ! isset( $article['mainEntity'] ) && array() !== $data['products'] ) {
			$article['mainEntity'] = array(
				'@type'           => 'ItemList',
				'numberOfItems'   => count( $data['products'] ),
				'itemListElement' => $data['products'],
			);
		}

		if ( count( $article ) > self::MAX_FIELDS ) {
			return self::refused( self::OVER_BOUND );
		}

		if ( ! isset( $nodes[ $page ]['mainEntity'] ) ) {
			$nodes[ $page ]['mainEntity'] = array( '@id' => $article_id );
		}

		if ( array() === $articles ) {
			array_splice( $nodes, $page + 1, 0, array( $article ) );
		} else {
			$nodes[ $articles[0] ] = $article;
		}

		$nodes = array_merge( $nodes, $extra );
		$check = self::check( $nodes );

		return '' === $check ? array(
			'nodes'       => $nodes,
			'diagnostics' => $notes,
		) : self::refused( $check );
	}

	/**
	 * The result of a graph that may not be published.
	 *
	 * @param string $code The fixed code.
	 * @return array{nodes: list<array<string, mixed>>, diagnostics: list<string>}
	 */
	private static function refused( string $code ): array {
		return array(
			'nodes'       => array(),
			'diagnostics' => array( $code ),
		);
	}

	/**
	 * The vendor data of a story that has none.
	 *
	 * @return array{publisher: array{name: string, logo: array<string, mixed>|null}|null, image: array<string, mixed>|null, published: string|null, modified: string|null, products: list<array<string, mixed>>, notes: list<string>}
	 */
	private static function empty_data(): array {
		return array(
			'publisher' => null,
			'image'     => null,
			'published' => null,
			'modified'  => null,
			'products'  => array(),
			'notes'     => array(),
		);
	}

	/**
	 * Whether the nodes of the projection are a list of at most MAX_NODES nodes, each an associative array of at most MAX_FIELDS fields with a text "@id" (all different) and a text "@type".
	 *
	 * @param array<array-key, mixed> $nodes The nodes.
	 */
	private static function nodes_ok( array $nodes ): bool {
		if ( ! array_is_list( $nodes ) || count( $nodes ) > self::MAX_NODES ) {
			return false;
		}

		$ids = array();

		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || array_is_list( $node ) || count( $node ) > self::MAX_FIELDS || ! is_string( $node['@id'] ?? null ) || ! is_string( $node['@type'] ?? null ) || isset( $ids[ $node['@id'] ] ) ) {
				return false;
			}

			$ids[ $node['@id'] ] = true;
		}

		return true;
	}

	/**
	 * The index of the page node (a page type with a "url") whose address is the story's, or null.
	 *
	 * @param list<array<string, mixed>> $nodes The nodes.
	 * @param string|null                $url   The accepted address of the story.
	 */
	private static function page_index( array $nodes, ?string $url ): ?int {
		if ( null === $url ) {
			return null;
		}

		foreach ( $nodes as $index => $node ) {
			if ( in_array( $node['@type'], GraphValidator::PAGE_TYPES, true ) && is_string( $node['url'] ?? null ) && Url::sanitize( $node['url'] ) === $url ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * The article node: the one of the projection, or a new one for the story. Null when no identifier or no headline can be made.
	 *
	 * @param list<array<string, mixed>> $nodes    The nodes.
	 * @param array                      $articles The indexes of the article nodes (none or one).
	 * @param array<string, mixed>       $page     The page node.
	 * @param string                     $page_url The accepted address of the page.
	 * @param string                     $page_id  The identifier of the page node.
	 * @param array<string, mixed>       $facts    The shared headline and description.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param list<int> $articles
	 */
	private static function article( array $nodes, array $articles, array $page, string $page_url, string $page_id, array $facts ): ?array {
		if ( array() !== $articles ) {
			return $nodes[ $articles[0] ];
		}

		$id       = Identity::from_url( $page_url, 'article' );
		$headline = self::text( $facts['headline'] ?? null ) ?? self::text( $page['name'] ?? null );

		if ( null === $id || null === $headline ) {
			return null;
		}

		$article = array(
			'@id'              => $id,
			'@type'            => 'Article',
			'headline'         => $headline,
			'mainEntityOfPage' => array( '@id' => $page_id ),
		);

		$description = self::text( $facts['description'] ?? null );

		if ( null !== $description ) {
			$article['description'] = $description;
		}

		return $article;
	}

	/**
	 * The publisher of the article: a reference to the owner node when that node is the same organization and loses no logo, otherwise a new small organization node of the story. Null when none can be made.
	 *
	 * @param list<array<string, mixed>>                           $nodes     The nodes.
	 * @param array{name: string, logo: array<string, mixed>|null} $publisher The vendor's publisher.
	 * @param string                                               $page_url  The accepted address of the page.
	 * @return array{id: string, node: array<string, mixed>|null}|null
	 */
	private static function publisher( array $nodes, array $publisher, string $page_url ): ?array {
		$home = null;

		foreach ( $nodes as $node ) {
			if ( 'WebSite' === $node['@type'] && is_string( $node['url'] ?? null ) ) {
				$home = Url::sanitize( $node['url'] );
			}
		}

		foreach ( $nodes as $node ) {
			if ( 'Organization' === $node['@type'] && is_string( $node['name'] ?? null ) && 0 === strcasecmp( $node['name'], $publisher['name'] ) && ( null === $publisher['logo'] || isset( $node['logo'] ) ) ) {
				return array(
					'id'   => (string) $node['@id'],
					'node' => null,
				);
			}
		}

		$id = Identity::from_url( $page_url, 'story-publisher' );

		if ( null === $id ) {
			return null;
		}

		foreach ( $nodes as $node ) {
			if ( $id === $node['@id'] ) {
				return null;
			}
		}

		$node = array(
			'@id'   => $id,
			'@type' => 'Organization',
			'name'  => $publisher['name'],
		);

		if ( null !== $home ) {
			$node['url'] = $home;
		}

		if ( null !== $publisher['logo'] ) {
			$node['logo'] = $publisher['logo'];
		}

		return array(
			'id'   => $id,
			'node' => $node,
		);
	}

	/**
	 * The vendor's article read through the closed shape, or the code of what is wrong with it.
	 *
	 * @param mixed $vendor The decoded article.
	 * @param array $urls   The addresses the article may name as its main page (the permalink and the page node's address).
	 * @return array{publisher: array{name: string, logo: array<string, mixed>|null}|null, image: array<string, mixed>|null, published: string|null, modified: string|null, products: list<array<string, mixed>>, notes: list<string>}|string
	 *
	 * @phpstan-param list<string> $urls
	 */
	private static function vendor( mixed $vendor, array $urls ): array|string {
		if ( ! is_array( $vendor ) || array_is_list( $vendor ) ) {
			return self::VENDOR_INVALID;
		}

		$count = 0;
		$scan  = self::scan( $vendor, 1, $count );

		if ( '' !== $scan ) {
			return $scan;
		}

		if ( 'Article' !== ( $vendor['@type'] ?? null ) ) {
			return self::VENDOR_INVALID;
		}

		$main = $vendor['mainEntityOfPage'] ?? null;
		$main = is_array( $main ) ? ( $main['@id'] ?? null ) : $main;
		$main = is_string( $main ) ? Url::sanitize( $main ) : null;

		if ( null === $main || ! in_array( $main, $urls, true ) ) {
			return self::VENDOR_IDENTITY;
		}

		$data      = self::empty_data();
		$publisher = $vendor['publisher'] ?? null;

		if ( is_array( $publisher ) && ! array_is_list( $publisher ) ) {
			$name = self::text( $publisher['name'] ?? null );

			if ( null === $name ) {
				$data['notes'][] = self::PUBLISHER_DROPPED;
			} else {
				$data['publisher'] = array(
					'name' => $name,
					'logo' => self::image( $publisher['logo'] ?? null ),
				);
			}
		}

		$data['image']     = self::image( $vendor['image'] ?? null );
		$data['published'] = Timestamp::accept( $vendor['datePublished'] ?? null );
		$data['modified']  = Timestamp::accept( $vendor['dateModified'] ?? null );

		if ( null !== ( $vendor['mainEntity'] ?? null ) ) {
			$products = self::products( $vendor['mainEntity'], $data['notes'] );

			if ( is_string( $products ) ) {
				return $products;
			}

			$data['products'] = $products;
		}

		return $data;
	}

	/**
	 * Checks the vendor's data for the bounds and for values that cannot be written.
	 *
	 * @param mixed $value The value.
	 * @param int   $depth The level of the value (the article itself is level 1).
	 * @param int   $count The number of elements met so far.
	 * @return string An empty text when all is well, else the code.
	 */
	private static function scan( mixed $value, int $depth, int &$count ): string {
		if ( $depth > self::MAX_DEPTH ) {
			return self::VENDOR_OVER_BOUND;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				++$count;

				if ( $count > self::MAX_ELEMENTS ) {
					return self::VENDOR_OVER_BOUND;
				}

				if ( is_string( $key ) && ( strlen( $key ) > self::MAX_TEXT_BYTES || ! mb_check_encoding( $key, 'UTF-8' ) ) ) {
					return self::VENDOR_INVALID;
				}

				$note = self::scan( $item, $depth + 1, $count );

				if ( '' !== $note ) {
					return $note;
				}
			}

			return '';
		}

		if ( is_string( $value ) ) {
			if ( strlen( $value ) > self::MAX_TEXT_BYTES ) {
				return self::VENDOR_OVER_BOUND;
			}

			return mb_check_encoding( $value, 'UTF-8' ) ? '' : self::VENDOR_INVALID;
		}

		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return '';
		}

		return is_float( $value ) && is_finite( $value ) ? '' : self::VENDOR_INVALID;
	}

	/**
	 * The products of a vendor's item list, or the code of a bound that is exceeded.
	 *
	 * @param mixed $list  The "mainEntity" of the vendor's article.
	 * @param array $notes The notes, added to.
	 * @return list<array<string, mixed>>|string
	 *
	 * @phpstan-param list<string> $notes
	 */
	private static function products( mixed $list, array &$notes ): array|string {
		$elements = is_array( $list ) ? ( $list['itemListElement'] ?? null ) : null;

		if ( ! is_array( $list ) || 'ItemList' !== ( $list['@type'] ?? null ) || ! is_array( $elements ) || ! array_is_list( $elements ) ) {
			$notes[] = self::PRODUCTS_DROPPED;

			return array();
		}

		if ( count( $elements ) > self::MAX_PRODUCTS ) {
			return self::VENDOR_OVER_BOUND;
		}

		$products = array();

		foreach ( $elements as $element ) {
			// More offers than the bound is over a bound, like every other bound here: the graph is refused, never cut to the first few.
			if ( is_array( $element ) && is_array( $element['offers'] ?? null ) && count( $element['offers'] ) > self::MAX_OFFERS ) {
				return self::VENDOR_OVER_BOUND;
			}

			$product = self::product( $element );

			if ( null === $product ) {
				$notes[] = self::PRODUCT_DROPPED;

				continue;
			}

			$products[] = $product;
		}

		return $products;
	}

	/**
	 * One product through the closed shape, or null when it has no name.
	 *
	 * @param mixed $product The vendor's product.
	 * @return array<string, mixed>|null
	 */
	private static function product( mixed $product ): ?array {
		$name = is_array( $product ) && ! array_is_list( $product ) ? self::text( $product['name'] ?? null ) : null;

		if ( null === $name || ! is_array( $product ) ) {
			return null;
		}

		$node = array(
			'@type' => 'Product',
			'name'  => $name,
		);

		foreach ( array( 'brand', 'productID', 'description' ) as $field ) {
			$text = self::text( $product[ $field ] ?? null );

			if ( null !== $text ) {
				$node[ $field ] = $text;
			}
		}

		foreach ( array( 'url', 'image' ) as $field ) {
			$address = is_string( $product[ $field ] ?? null ) ? Url::sanitize( $product[ $field ] ) : null;

			if ( null !== $address ) {
				$node[ $field ] = $address;
			}
		}

		$offers = self::offers( $product['offers'] ?? null );

		if ( array() !== $offers ) {
			$node['offers'] = $offers;
		}

		$rating = self::rating( $product['aggregateRating'] ?? null );

		if ( null !== $rating ) {
			$node['aggregateRating'] = $rating;
		}

		return $node;
	}

	/**
	 * The offers of a product, each with a plain decimal price and a three letter currency. More than MAX_OFFERS of them was refused before this runs (products()), never cut here.
	 *
	 * @param mixed $offers The vendor's offers.
	 * @return list<array<string, string>>
	 */
	private static function offers( mixed $offers ): array {
		$kept = array();

		if ( ! is_array( $offers ) || ! array_is_list( $offers ) ) {
			return $kept;
		}

		foreach ( $offers as $offer ) {
			$price    = is_array( $offer ) ? self::number( $offer['price'] ?? null ) : null;
			$currency = is_array( $offer ) && is_string( $offer['priceCurrency'] ?? null ) ? $offer['priceCurrency'] : '';

			if ( null !== $price && 1 === preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
				$kept[] = array(
					'@type'         => 'Offer',
					'price'         => $price,
					'priceCurrency' => $currency,
				);
			}
		}

		return $kept;
	}

	/**
	 * The aggregate rating of a product, or null.
	 *
	 * @param mixed $rating The vendor's rating.
	 * @return array<string, mixed>|null
	 */
	private static function rating( mixed $rating ): ?array {
		if ( ! is_array( $rating ) ) {
			return null;
		}

		$value = self::number( $rating['ratingValue'] ?? null );
		$count = $rating['reviewCount'] ?? null;
		$count = is_string( $count ) && 1 === preg_match( '/\A[0-9]{1,9}\z/', $count ) ? (int) $count : $count;

		if ( null === $value || ! is_int( $count ) || $count < 1 || $count > 999999999 || (float) $value > 1000.0 ) {
			return null;
		}

		$node = array(
			'@type'       => 'AggregateRating',
			'ratingValue' => $value,
			'reviewCount' => $count,
		);

		$address = is_string( $rating['url'] ?? null ) ? Url::sanitize( $rating['url'] ) : null;

		if ( null !== $address ) {
			$node['url'] = $address;
		}

		return $node;
	}

	/**
	 * A plain non-negative decimal number as text ("12", "12.50"), from an int, a finite float or a text of that form; null for anything else.
	 *
	 * @param mixed $value The value.
	 */
	private static function number( mixed $value ): ?string {
		if ( is_int( $value ) && $value >= 0 ) {
			$value = (string) $value;
		} elseif ( is_float( $value ) && is_finite( $value ) && $value >= 0.0 ) {
			$value = rtrim( rtrim( number_format( $value, 6, '.', '' ), '0' ), '.' );
		}

		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,12}(\.[0-9]{1,6})?\z/', $value ) ? $value : null;
	}

	/**
	 * A plain, non-empty text of at most MAX_TEXT_BYTES, or null.
	 *
	 * @param mixed $value The value.
	 */
	private static function text( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_TEXT_BYTES ) {
			return null;
		}

		$plain = Text::from_html( $value );

		return '' === $plain || strlen( $plain ) > self::MAX_TEXT_BYTES ? null : $plain;
	}

	/**
	 * An inline image object through the closed shape, or null: an address that passes the shared address check and, when given, sizes between 1 and MAX_SIZE.
	 *
	 * @param mixed $image The vendor's image.
	 * @return array<string, mixed>|null
	 */
	private static function image( mixed $image ): ?array {
		if ( ! is_array( $image ) || array_is_list( $image ) || ! is_string( $image['url'] ?? null ) ) {
			return null;
		}

		$address = Url::sanitize( $image['url'] );

		if ( null === $address ) {
			return null;
		}

		$node = array(
			'@type' => 'ImageObject',
			'url'   => $address,
		);

		foreach ( array( 'width', 'height' ) as $field ) {
			$size = $image[ $field ] ?? null;
			$size = is_string( $size ) && 1 === preg_match( '/\A[0-9]{1,6}\z/', $size ) ? (int) $size : $size;

			if ( is_int( $size ) && $size >= 1 && $size <= self::MAX_SIZE ) {
				$node[ $field ] = $size;
			}
		}

		return $node;
	}

	/**
	 * The final checks: the bounds, the identifiers, the references and the encoding.
	 *
	 * @param list<array<string, mixed>> $nodes The final nodes.
	 * @return string An empty text when the graph may be published, else the code.
	 */
	private static function check( array $nodes ): string {
		if ( count( $nodes ) > self::MAX_NODES ) {
			return self::OVER_BOUND;
		}

		$ids = array();

		foreach ( $nodes as $node ) {
			if ( count( $node ) > self::MAX_FIELDS ) {
				return self::OVER_BOUND;
			}

			if ( isset( $ids[ $node['@id'] ] ) ) {
				return self::UNRESOLVED;
			}

			$ids[ $node['@id'] ] = true;
		}

		foreach ( $nodes as $node ) {
			foreach ( array( 'mainEntityOfPage', 'publisher', 'mainEntity', 'isPartOf', 'breadcrumb' ) as $field ) {
				$reference = $node[ $field ] ?? null;

				if ( is_array( $reference ) && 1 === count( $reference ) && is_string( $reference['@id'] ?? null ) && ! isset( $ids[ $reference['@id'] ] ) ) {
					return self::UNRESOLVED;
				}
			}
		}

		try {
			$json = JsonLd::encode( $nodes );
		} catch ( InvalidArgumentException | RuntimeException ) {
			return self::UNWRITABLE;
		}

		return strlen( $json ) > self::MAX_BYTES ? self::OVER_BOUND : '';
	}
}
