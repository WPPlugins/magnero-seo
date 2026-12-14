<?php
/**
 * The Easy Digital Downloads downloads as product facts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\Dependency;
use MagneroSEO\Domain\Commerce\Offer;
use MagneroSEO\Domain\Commerce\Price;
use MagneroSEO\Domain\Commerce\ProductFacts;
use MagneroSEO\Domain\Commerce\ProductRead;
use MagneroSEO\Domain\Commerce\ProductReadSource;
use Throwable;

/**
 * Reads an Easy Digital Downloads download through EDD's own functions and the post fields only (no order, customer, payment, license
 * or download file; no table; no write), via Functions. One price gives an Offer, variable prices an AggregateOffer; free is "0".
 * Availability is InStock (a published download has no stock; derived, not read). SKU only while EDD's SKU setting is on. EDD has no GTIN,
 * MPN, brand or reviews: none are made up.
 *
 * Prices are exact decimals and are compared as such (Price), never as floating point numbers. The variable prices of a download are counted BEFORE any of
 * them is looked at: a download that has more than Offer::MAX_PRICES of them gives no range (nothing is cut to fit one) and the note "prices_over_capacity", so the
 * product's own output is kept (ProductSchema). EDD itself loads the one stored value of the price options; this adapter does not walk it when it is over the bound.
 */
final class EddDownloads implements ProductReadSource {

	/**
	 * Creates the adapter.
	 *
	 * @param Functions $api The door to EDD and WordPress functions.
	 */
	public function __construct( private readonly Functions $api ) {
	}

	/**
	 * The id of the shop plugin.
	 */
	public function provider(): string {
		return Dependency::EDD;
	}

	/**
	 * The post type of EDD downloads.
	 */
	public function post_type(): string {
		return 'download';
	}

	/**
	 * Whether EDD is loaded: its version constant and its download function are there.
	 */
	public function is_available(): bool {
		return is_string( $this->api->constant( 'EDD_VERSION' ) ) && $this->api->has( 'edd_get_download' );
	}

	/**
	 * The facts of one download.
	 *
	 * @param int  $post_id The ID of the download post.
	 * @param bool $reviews Ignored: EDD has no ratings or reviews of its own.
	 */
	public function facts( int $post_id, bool $reviews ): ?ProductFacts {
		return $this->collect( $post_id, $reviews )->facts;
	}

	/**
	 * The facts of one download as a typed outcome: known, a known exclusion, or unavailable (an error or an answer that is no answer).
	 *
	 * @param int     $post_id The ID of the download post.
	 * @param bool    $reviews Ignored: EDD has no ratings or reviews of its own.
	 * @param Closure $allow   Answers literal true while the current read may continue; it is no permission.
	 */
	public function read_facts( int $post_id, bool $reviews, Closure $allow ): ProductRead {
		$outcome = $this->api->monitor( fn (): ProductRead => $this->collect( $post_id, $reviews ), $allow );
		$read    = $outcome['value'];

		if ( true !== $outcome['known'] || ! $read instanceof ProductRead ) {
			return ProductRead::unavailable();
		}

		// Typed-only: facts() keeps returning such facts with their notes, but they are not a known product here.
		if ( null !== $read->facts && in_array( 'variants_unreadable', $read->facts->notes, true ) ) {
			return ProductRead::unavailable();
		}

		return $read;
	}

	/**
	 * The one read of a download: the same calls in the same order as the facts always had, classified.
	 *
	 * @param int  $post_id The ID of the download post.
	 * @param bool $reviews Ignored: EDD has no ratings or reviews of its own.
	 */
	private function collect( int $post_id, bool $reviews ): ProductRead {
		unset( $reviews );

		if ( $post_id < 1 ) {
			return ProductRead::excluded( 'invalid_id' );
		}

		if ( ! $this->is_available() ) {
			return ProductRead::excluded( 'provider_missing' );
		}

		$type = $this->api->call( 'get_post_type', array( $post_id ) );

		if ( ! is_string( $type ) ) {
			return ProductRead::unavailable();
		}

		if ( 'download' !== $type ) {
			return ProductRead::excluded( 'not_product' );
		}

		if ( ! is_object( $this->api->call( 'edd_get_download', array( $post_id ) ) ) ) {
			return ProductRead::unavailable();
		}

		try {
			$link  = $this->api->call( 'get_permalink', array( $post_id ) );
			$price = $this->offer( $post_id, is_string( $link ) ? $link : '' );
			$title = $this->api->call( 'get_the_title', array( $post_id ) );
			$facts = array(
				'name'        => $title,
				'description' => $this->description( $post_id ),
				'sku'         => $this->sku( $post_id ),
				'images'      => $this->images( $post_id ),
				'offer'       => $price['offer'],
				'notes'       => $price['notes'],
			);

			if ( ! is_string( $title ) ) {
				return ProductRead::unavailable();
			}

			$product = ProductFacts::create( $facts );

			if ( null === $product ) {
				return ProductRead::excluded( 'invalid_name' );
			}

			return ProductRead::known( $product );
		} catch ( Throwable ) {
			return ProductRead::unavailable();
		}
	}

	/**
	 * The excerpt, else the content, without shortcodes.
	 *
	 * @param int $post_id The download post ID.
	 */
	private function description( int $post_id ): string {
		$text = $this->api->call( 'get_post_field', array( 'post_excerpt', $post_id ) );

		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			$text = $this->api->call( 'get_post_field', array( 'post_content', $post_id ) );
		}

		$plain = is_string( $text ) ? $this->api->call( 'strip_shortcodes', array( $text ) ) : '';

		return is_string( $plain ) ? $plain : '';
	}

	/**
	 * The SKU, only while EDD's SKU setting is on.
	 *
	 * @param int $post_id The download post ID.
	 */
	private function sku( int $post_id ): string {
		if ( true !== $this->api->call( 'edd_use_skus' ) ) {
			return '';
		}

		$sku = $this->api->call( 'edd_get_download_sku', array( $post_id ) );

		return is_string( $sku ) ? $sku : '';
	}

	/**
	 * The address of the featured image.
	 *
	 * @param int $post_id The download post ID.
	 * @return string[]
	 */
	private function images( int $post_id ): array {
		$id  = $this->api->call( 'get_post_thumbnail_id', array( $post_id ) );
		$url = is_numeric( $id ) && (int) $id > 0 ? $this->api->call( 'wp_get_attachment_url', array( (int) $id ) ) : null;

		return is_string( $url ) && '' !== $url ? array( $url ) : array();
	}

	/**
	 * The offer of a download, with the notes of what the adapter could not state.
	 *
	 * @param int    $post_id The download post ID.
	 * @param string $url     Its address.
	 * @return array{offer: Offer|null, notes: string[]}
	 */
	private function offer( int $post_id, string $url ): array {
		$none     = array(
			'offer' => null,
			'notes' => array(),
		);
		$currency = $this->api->call( 'edd_get_currency' );

		if ( ! is_string( $currency ) ) {
			return $none;
		}

		if ( true !== $this->api->call( 'edd_has_variable_prices', array( $post_id ) ) ) {
			return array(
				'offer' => Offer::single( $this->amount( $this->api->call( 'edd_get_download_price', array( $post_id ) ) ), $currency, 'InStock', $url ),
				'notes' => array(),
			);
		}

		$prices = $this->api->call( 'edd_get_variable_prices', array( $post_id ) );

		if ( ! is_array( $prices ) ) {
			return $none;
		}

		// Counted before any price is looked at: more options than a range may cover give no range, and the product says so.
		if ( count( $prices ) > Offer::MAX_PRICES ) {
			return array(
				'offer' => null,
				'notes' => array( 'prices_over_capacity' ),
			);
		}

		$amounts = array();

		foreach ( $prices as $price ) {
			$amount = is_array( $price ) ? $this->amount( $price['amount'] ?? null ) : '';

			if ( '' !== $amount ) {
				$amounts[] = $amount;
			}
		}

		$bounds = Price::bounds( $amounts );

		return null === $bounds ? $none : array(
			'offer' => Offer::range( $bounds['low'], $bounds['high'], count( $amounts ), $currency, 'InStock', $url ),
			'notes' => array(),
		);
	}

	/**
	 * A price as a plain decimal text of at most four decimals: a text or a whole number that already is one is kept as it is, anything else EDD reports (a float, a text with
	 * zeros beyond the fourth decimal) is read by Price::from_shop(), and what is no exact price is an empty string.
	 *
	 * @param mixed $value The price as EDD gives it.
	 */
	private function amount( mixed $value ): string {
		$text = is_string( $value ) ? trim( $value ) : $value;

		return Price::read( $text ) ?? Price::from_shop( $text ) ?? '';
	}
}
