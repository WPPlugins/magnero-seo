<?php
/**
 * The hooks of the automatic redirects, as one object the redirect module registers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

/**
 * The post hooks and the term hooks of the automatic redirects (PostChanges, TermChanges) behind one register(). The redirect module registers it, and the
 * module registers only while the redirect module is on, so a switched-off module hooks, reads and writes nothing of this. Registering hooks callbacks and
 * reads nothing; every callback reads the option of the settings first and does nothing at all while the switch is off, which is its default.
 *
 * The bootstrap builds it with for_current_site(), handing over the name of the option of the settings and the key of the meta value of the ledger that the
 * data register of the product holds (the defaults of AutoSettingsStore and LedgerStore are used when none is given).
 */
final class AutoChanges {

	/**
	 * Creates the hooks.
	 *
	 * @param PostChanges $posts The hooks of the posts.
	 * @param TermChanges $terms The hooks of the terms.
	 */
	public function __construct( private readonly PostChanges $posts, private readonly TermChanges $terms ) {
	}

	/**
	 * The hooks over the repository of the current site.
	 *
	 * @param string $option   The name of the option of the settings; AutoSettingsStore::OPTION by default.
	 * @param string $meta_key The key of the meta value of the ledger; LedgerStore::META_KEY by default.
	 */
	public static function for_current_site( string $option = AutoSettingsStore::OPTION, string $meta_key = LedgerStore::META_KEY ): self {
		$auto = AutoRedirects::for_current_site( new AutoSettingsStore( $option ), new LedgerStore( $meta_key ) );

		return new self( new PostChanges( $auto ), new TermChanges( $auto ) );
	}

	/**
	 * Hooks the callbacks of the posts and of the terms.
	 */
	public function register(): void {
		$this->posts->register();
		$this->terms->register();
	}
}
