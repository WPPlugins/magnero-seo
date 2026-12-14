<?php
/**
 * The change events of the public SEO facts of shop products.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\ChangeFacts;
use MagneroSEO\Domain\Commerce\Dependency;
use Throwable;

/**
 * Turns the shop plugins' own change actions for the facts a product page can state (price, availability, brand, identifiers, variants, images; ChangeFacts) into ONE action of this
 * product, "magneroseo_commerce_changed", which a listener of another module (the sitemap's modification tracker, IndexNow) can use without knowing either shop plugin.
 *
 * The action is fired as do_action( 'magneroseo_commerce_changed', $post_id, $provider, $facts, $origins ): the ID of the product post (the product of a variation, never the variation's
 * own ID), the id of the shop plugin (Dependency::WOOCOMMERCE or Dependency::EDD), the fixed words of the facts that the changed DATA feeds (ChangeFacts::ALL order) and the fixed words
 * of where the change was seen (ORIGINS order). It is narrow on purpose:
 *
 *  - Evidence about data, not about the page. A fact word says that data which feeds that fact was written, never that what the page prints is different now: the shop plugin's actions
 *    do not say what the value was before. So the action carries NO state before, and that is explicit (BEFORE_UNKNOWN): no digest before is invented, guessed or read late.
 *  - Invalidation semantics. A listener treats the event as one that cannot tell the state before: it reads the facts again after the event (ProductDigest, through CommerceDigest)
 *    and settles the product by comparing that digest with the one it has kept, exactly as the modification tracker settles a foreign write of the SEO document. No kept digest means a
 *    change; the same digest means nothing the page prints moved, and the event moves no date and no key.
 *  - Seen after the save. The events are collected while the request runs and announced once, on "shutdown" (priority 5), or sooner when MAX_PENDING different products are waiting (a
 *    long import never keeps more than that in memory): by then the product, its variations and its terms are stored, so the digest a listener reads is complete. Many changes of one
 *    product in one request are one event with the union of their facts and origins. A callback of the action that throws never stops the rest or the shutdown.
 *  - Only what these hooks can see: a product or a variation saved through its WooCommerce object (the "updated props" of the product, a new, updated, trashed or deleted variation),
 *    a change of the product's brand terms (the taxonomy "product_brand": the set of terms of the product differs), and a write of a post meta key of an Easy Digital Downloads
 *    download that feeds a fact (its price, its price options, its SKU). A direct SQL write, an import that bypasses the objects and the meta API, a change that happened while this
 *    product was not running, the rename or deletion of a brand term (it moves every product of the brand without any event of a product) and a stock QUANTITY (no public fact:
 *    only the availability status is) are not seen; a post that is deleted is the business of the post's own events. A listener that has to be exact reads the facts again at its
 *    own moments as well.
 *  - Order, customer and download data is never read: the hooks look at product objects, product post IDs, term sets and the names of meta keys, and the action carries no value.
 *
 * Nothing is hooked until register() is called (the commerce module does it while it is on).
 */
final class CommerceChangeHooks {

	/**
	 * The name of the action (the call site spells it out, so a scanner of hook names reads it).
	 */
	public const EVENT = 'magneroseo_commerce_changed';

	/**
	 * The action never carries a state before the change: its listeners have to read the facts again.
	 */
	public const BEFORE_UNKNOWN = true;

	/**
	 * A WooCommerce product or variation was saved with changed properties.
	 */
	public const ORIGIN_WOO_PROPS = 'woo_props';

	/**
	 * A WooCommerce variation was created or updated.
	 */
	public const ORIGIN_WOO_VARIATION = 'woo_variation';

	/**
	 * A WooCommerce variation was trashed or is being deleted.
	 */
	public const ORIGIN_WOO_VARIATION_REMOVED = 'woo_variation_removed';

	/**
	 * The set of brand terms of a product changed.
	 */
	public const ORIGIN_BRAND_TERMS = 'brand_terms';

	/**
	 * A post meta key of an Easy Digital Downloads download that feeds a fact was written.
	 */
	public const ORIGIN_EDD_META = 'edd_meta';

	/**
	 * Every origin, in the order an event lists them.
	 */
	public const ORIGINS = array( self::ORIGIN_WOO_PROPS, self::ORIGIN_WOO_VARIATION, self::ORIGIN_WOO_VARIATION_REMOVED, self::ORIGIN_BRAND_TERMS, self::ORIGIN_EDD_META );

	/**
	 * The most different products that wait for the announcement; reaching it announces them at once.
	 */
	public const MAX_PENDING = 200;

	/**
	 * The taxonomy of WooCommerce's brands.
	 */
	private const BRAND_TAXONOMY = 'product_brand';

	/**
	 * The changes that wait for the announcement, by product post ID.
	 *
	 * @var array<int, array{provider: string, facts: array<string, true>, origins: array<string, true>}>
	 */
	private array $pending = array();

	/**
	 * Hooks the shop plugins' actions and the announcement. Hooking again changes nothing.
	 */
	public function register(): void {
		add_action( 'woocommerce_product_object_updated_props', array( $this, 'woo_props_updated' ), 10, 2 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'woo_variation_saved' ), 10, 2 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'woo_variation_saved' ), 10, 2 );
		add_action( 'woocommerce_before_delete_product_variation', array( $this, 'woo_variation_removed' ), 10, 1 );
		add_action( 'woocommerce_trash_product_variation', array( $this, 'woo_variation_removed' ), 10, 1 );
		add_action( 'set_object_terms', array( $this, 'terms_set' ), 10, 6 );
		add_action( 'added_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'shutdown', array( $this, 'flush' ), 5 );
	}

	/**
	 * A WooCommerce product or variation was saved: the properties that really changed (WooCommerce's own list).
	 *
	 * @param mixed $product       The product object (a variation is one too).
	 * @param mixed $updated_props The names of the properties that changed.
	 */
	public function woo_props_updated( mixed $product = null, mixed $updated_props = array() ): void {
		$variation = true === Functions::method( $product, 'is_type', array( 'variation' ) );
		$facts     = ChangeFacts::from_woo_props( $updated_props, $variation );

		if ( array() !== $facts ) {
			$this->record( $this->product_of( $product, $variation ), Dependency::WOOCOMMERCE, $facts, self::ORIGIN_WOO_PROPS );
		}
	}

	/**
	 * A WooCommerce variation was created or updated.
	 *
	 * @param mixed $variation_id The ID of the variation.
	 * @param mixed $variation    The variation object.
	 */
	public function woo_variation_saved( mixed $variation_id = 0, mixed $variation = null ): void {
		unset( $variation_id );

		$this->record( $this->product_of( $variation, true ), Dependency::WOOCOMMERCE, array( ChangeFacts::VARIANTS ), self::ORIGIN_WOO_VARIATION );
	}

	/**
	 * A WooCommerce variation was trashed, or is about to be deleted (the post and its product are still there at both moments).
	 *
	 * @param mixed $variation_id The ID of the variation.
	 */
	public function woo_variation_removed( mixed $variation_id = 0 ): void {
		$id = is_numeric( $variation_id ) ? (int) $variation_id : 0;

		if ( $id > 0 ) {
			$this->record( (int) wp_get_post_parent_id( $id ), Dependency::WOOCOMMERCE, array( ChangeFacts::VARIANTS ), self::ORIGIN_WOO_VARIATION_REMOVED );
		}
	}

	/**
	 * The terms of an object were set: a change of the brand terms of a product when the set of terms differs (the same terms again are no change).
	 *
	 * @param mixed $object_id  The object ID.
	 * @param mixed $terms      The terms as given (not used).
	 * @param mixed $tt_ids     The term taxonomy IDs that were set.
	 * @param mixed $taxonomy   The taxonomy.
	 * @param mixed $append     Whether the terms were added to the existing ones.
	 * @param mixed $old_tt_ids The term taxonomy IDs the object had before.
	 */
	public function terms_set( mixed $object_id = 0, mixed $terms = null, mixed $tt_ids = array(), mixed $taxonomy = '', mixed $append = false, mixed $old_tt_ids = array() ): void {
		unset( $terms );

		if ( self::BRAND_TAXONOMY !== $taxonomy || ! is_numeric( $object_id ) ) {
			return;
		}

		$new     = $this->ids( $tt_ids );
		$old     = $this->ids( $old_tt_ids );
		$changed = array() !== array_diff( $new, $old ) || ( true !== $append && array() !== array_diff( $old, $new ) );

		if ( $changed && 'product' === get_post_type( (int) $object_id ) ) {
			$this->record( (int) $object_id, Dependency::WOOCOMMERCE, array( ChangeFacts::BRAND ), self::ORIGIN_BRAND_TERMS );
		}
	}

	/**
	 * A post meta row was added, updated or deleted: a change of an Easy Digital Downloads download when the key feeds a fact. The key is looked at first, so a write of any other key costs one array lookup.
	 *
	 * @param mixed $meta_id  The meta row ID (a list of them for a delete).
	 * @param mixed $post_id  The post ID.
	 * @param mixed $meta_key The meta key.
	 * @param mixed $value    The value (not used, never read).
	 */
	public function meta_changed( mixed $meta_id = 0, mixed $post_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id, $value );

		$fact = ChangeFacts::from_edd_meta_key( $meta_key );

		if ( null !== $fact && is_numeric( $post_id ) && 'download' === get_post_type( (int) $post_id ) ) {
			$this->record( (int) $post_id, Dependency::EDD, array( $fact ), self::ORIGIN_EDD_META );
		}
	}

	/**
	 * Announces the changes that wait, one action for each product, in the order they were first seen. An action of a product that is changed again by one of its callbacks waits for the next call; at
	 * most three rounds are made, so a callback that keeps changing products can not keep the request.
	 */
	public function flush(): void {
		for ( $round = 0; $round < 3 && array() !== $this->pending; ++$round ) {
			$batch         = $this->pending;
			$this->pending = array();

			foreach ( $batch as $post_id => $change ) {
				$this->announce( $post_id, $change );
			}
		}
	}

	/**
	 * How many products wait for the announcement.
	 */
	public function waiting(): int {
		return count( $this->pending );
	}

	/**
	 * Notes a change of a product, joining it to the ones of the same product that wait.
	 *
	 * @param int      $post_id  The product post ID; below 1 it is nobody's.
	 * @param string   $provider The id of the shop plugin.
	 * @param string[] $facts    The fact words the changed data feeds.
	 * @param string   $origin   The origin word.
	 */
	private function record( int $post_id, string $provider, array $facts, string $origin ): void {
		if ( $post_id < 1 || array() === $facts ) {
			return;
		}

		if ( ! isset( $this->pending[ $post_id ] ) ) {
			if ( count( $this->pending ) >= self::MAX_PENDING ) {
				$this->flush();
			}

			$this->pending[ $post_id ] = array(
				'provider' => $provider,
				'facts'    => array(),
				'origins'  => array(),
			);
		}

		foreach ( $facts as $fact ) {
			$this->pending[ $post_id ]['facts'][ $fact ] = true;
		}

		$this->pending[ $post_id ]['origins'][ $origin ] = true;
	}

	/**
	 * Fires the action of one product; nothing a callback throws leaves here.
	 *
	 * @param int   $post_id The product post ID.
	 * @param array $change  What was seen.
	 *
	 * @phpstan-param array{provider: string, facts: array<string, true>, origins: array<string, true>} $change
	 */
	private function announce( int $post_id, array $change ): void {
		$facts   = array_values( array_filter( ChangeFacts::ALL, static fn ( string $fact ): bool => isset( $change['facts'][ $fact ] ) ) );
		$origins = array_values( array_filter( self::ORIGINS, static fn ( string $origin ): bool => isset( $change['origins'][ $origin ] ) ) );

		try {
			do_action( 'magneroseo_commerce_changed', $post_id, $change['provider'], $facts, $origins );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The ID of the product post a changed object belongs to: the object itself, or for a variation its product; 0 when it cannot be told.
	 *
	 * @param mixed $product   The product or variation object.
	 * @param bool  $variation Whether it is a variation.
	 */
	private function product_of( mixed $product, bool $variation ): int {
		$id = Functions::method( $product, $variation ? 'get_parent_id' : 'get_id' );

		return is_int( $id ) && $id > 0 ? $id : 0;
	}

	/**
	 * The whole numbers of a list, sorted, without repeats; anything that is not a whole number or a list gives nothing.
	 *
	 * @param mixed $values The list.
	 * @return int[]
	 */
	private function ids( mixed $values ): array {
		$ids = array();

		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_numeric( $value ) ) {
				$ids[ (int) $value ] = (int) $value;
			}
		}

		sort( $ids );

		return $ids;
	}
}
