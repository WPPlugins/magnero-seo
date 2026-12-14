<?php
/**
 * The digest of what the Product structured data of one product page states.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\ProductDigest;
use MagneroSEO\Domain\Commerce\ProductSchema;
use MagneroSEO\Domain\Commerce\ProductSource;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;

/**
 * Reads the facts of a product again, now, and answers the short fingerprint of what its page states (ProductDigest): the reader a listener of "magneroseo_commerce_changed" uses to settle a
 * product after an event that cannot tell the state before it (CommerceChangeHooks), and the one that can be handed to the modification tracker as the same kind of reader as the digest of the
 * advanced schema document. It reads, never writes, and reads no order, customer or download file.
 *
 * The answer is a text. An empty text means the page states nothing of this product through this module, for one of the reasons that make the Product output print nothing: the module or
 * its structured data preference is off, the schema switch is off, the post is not a product of an active shop plugin, the shop plugin reports no facts for it, or the facts make no node
 * (no price, no rating, no review and no variants; a capped set of variants or a price list over the bound, which keep the shop plugin's own output). Any other text is the digest of the facts
 * the page states (recipe in ProductDigest::RECIPE: a digest of another recipe is never compared with one of this). Null means the facts could not be read (something threw). The
 * competitor guard of the head output (another SEO plugin that owns the head) is NOT one of the reasons: it is a state of the site that comes and goes without any event of a product.
 */
final class CommerceDigest {

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings The site settings (the schema switch).
	 * @param CommercePrefsStore $prefs    The stored preferences, which hold the module switch.
	 * @param ProductSource[]    $sources  The shop plugin adapters.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly CommercePrefsStore $prefs,
		private readonly array $sources,
	) {
	}

	/**
	 * The reader as a closure over the post ID, for a caller that takes a reader.
	 *
	 * @return Closure(int): (string|null)
	 */
	public function reader(): Closure {
		return fn ( int $post_id ): ?string => $this->of( $post_id );
	}

	/**
	 * The digest of the facts a product page states, an empty text for a page that states none, null when the facts could not be read.
	 *
	 * @param int $post_id The product post ID.
	 */
	public function of( int $post_id ): ?string {
		try {
			$prefs = $this->prefs->prefs();

			if ( $post_id < 1 || null === $prefs || ! $prefs->enabled || ! $prefs->product_schema || ! $this->settings->get()->schema_enabled() ) {
				return '';
			}

			$source = $this->source_for( (string) get_post_type( $post_id ) );
			$facts  = null === $source ? null : $source->facts( $post_id, $prefs->include_reviews );
			$url    = get_permalink( $post_id );

			// The node is asked for with the product's own address: only whether one is made matters here, never what the address is.
			if ( null === $facts || ! is_string( $url ) || null === ProductSchema::node( $facts, $url, $prefs->include_reviews )['node'] ) {
				return '';
			}

			return ProductDigest::of( $facts, $prefs->include_reviews );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The source whose products are of a post type, or null.
	 *
	 * @param string $post_type The post type.
	 */
	private function source_for( string $post_type ): ?ProductSource {
		foreach ( $this->sources as $source ) {
			if ( $source->post_type() === $post_type && $source->is_available() ) {
				return $source;
			}
		}

		return null;
	}
}
