<?php
/**
 * One line of the product SEO inventory.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * One line of the product SEO inventory: a product, the reported facts, the SEO fields the editor set, and what is missing (fixed
 * order: unreadable, no_price, no_image, no_description, no_sku, no_gtin, no_brand, no_seo_title, no_seo_description). A completeness
 * list, not a score; noindex is a fact of the line, not an issue. Pure and stateless.
 */
final class InventoryRow {

	/**
	 * Every issue code, in the order a line lists them.
	 */
	public const ISSUES = array( 'unreadable', 'no_price', 'no_image', 'no_description', 'no_sku', 'no_gtin', 'no_brand', 'no_seo_title', 'no_seo_description' );

	/**
	 * Creates the line; use create().
	 *
	 * @param int               $id              The product post ID.
	 * @param string            $title           The title of the product post.
	 * @param string            $status          The post status.
	 * @param ProductFacts|null $facts       The facts of the product, null when the shop gave none.
	 * @param bool              $seo_title       Whether the editor set an SEO title on the product.
	 * @param bool              $seo_description Whether the editor set a meta description on the product.
	 * @param bool              $noindex         Whether the editor set noindex on the product.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $title,
		public readonly string $status,
		public readonly ?ProductFacts $facts,
		public readonly bool $seo_title,
		public readonly bool $seo_description,
		public readonly bool $noindex,
	) {
	}

	/**
	 * Creates the line.
	 *
	 * @param int               $id              The product post ID.
	 * @param string            $title           The title of the product post.
	 * @param string            $status          The post status.
	 * @param ProductFacts|null $facts           The facts of the product, null when the shop gave none.
	 * @param bool              $seo_title       Whether the editor set an SEO title on the product.
	 * @param bool              $seo_description Whether the editor set a meta description on the product.
	 * @param bool              $noindex         Whether the editor set noindex on the product.
	 */
	public static function create( int $id, string $title, string $status, ?ProductFacts $facts, bool $seo_title, bool $seo_description, bool $noindex ): self {
		return new self( $id, $title, $status, $facts, $seo_title, $seo_description, $noindex );
	}

	/**
	 * The line as plain data: the facts the shop reported, what the editor set and what is missing.
	 *
	 * @return array{id: int, title: string, status: string, noindex: bool, seo_title: bool, seo_description: bool, price: string, high_price: string, currency: string, availability: string, sku: string, gtin: string, brand: string, images: int, issues: string[]}
	 */
	public function to_array(): array {
		$offer   = $this->facts?->offer;
		$summary = $this->facts?->price_summary();
		$set     = $this->facts?->variants;

		return array(
			'id'              => $this->id,
			'title'           => $this->title,
			'status'          => $this->status,
			'noindex'         => $this->noindex,
			'seo_title'       => $this->seo_title,
			'seo_description' => $this->seo_description,
			'price'           => $summary['low'] ?? '',
			'high_price'      => null === $summary || $summary['high'] === $summary['low'] ? '' : $summary['high'],
			'currency'        => $summary['currency'] ?? '',
			'price_partial'   => $summary['partial'] ?? false,
			'availability'    => $offer->availability ?? '',
			'sku'             => $this->facts->sku ?? '',
			'gtin'            => $this->facts->gtin ?? '',
			'brand'           => $this->facts->brand ?? '',
			'images'          => null === $this->facts ? 0 : count( $this->facts->images ),
			'variants'        => null === $set ? 0 : count( $set->variants ),
			'variants_total'  => $set->total ?? 0,
			'variants_capped' => $set->capped ?? false,
			'issues'          => $this->issues(),
		);
	}

	/**
	 * Whether any variant of the product has a value for a field of its own.
	 *
	 * @param string $field "sku" or "gtin".
	 */
	private function any_variant( string $field ): bool {
		$set = $this->facts?->variants;

		if ( null === $set ) {
			return false;
		}

		foreach ( $set->variants as $variant ) {
			if ( ( 'sku' === $field ? $variant->sku : $variant->gtin ) !== '' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What is missing, as issue codes in the fixed order.
	 *
	 * @return string[]
	 */
	public function issues(): array {
		if ( null === $this->facts ) {
			return array( 'unreadable' );
		}

		$found = array();

		// A product that has variants states its prices, its SKUs and its GTINs through them: the product's own are not what is missing then.
		foreach ( array(
			'no_price'           => null === $this->facts->price_summary(),
			'no_image'           => array() === $this->facts->images,
			'no_description'     => '' === $this->facts->description,
			'no_sku'             => '' === $this->facts->sku && ! $this->any_variant( 'sku' ),
			'no_gtin'            => '' === $this->facts->gtin && ! $this->any_variant( 'gtin' ),
			'no_brand'           => '' === $this->facts->brand,
			'no_seo_title'       => ! $this->seo_title,
			'no_seo_description' => ! $this->seo_description,
		) as $code => $missing ) {
			if ( $missing ) {
				$found[] = $code;
			}
		}

		return $found;
	}

	/**
	 * How many lines of a list have each issue.
	 *
	 * @param InventoryRow[] $rows The lines.
	 * @return array<string, int> Every issue code, with zero for the ones no line has.
	 */
	public static function count_issues( array $rows ): array {
		$counts = array_fill_keys( self::ISSUES, 0 );

		foreach ( $rows as $row ) {
			foreach ( $row->issues() as $code ) {
				++$counts[ $code ];
			}
		}

		return $counts;
	}
}
