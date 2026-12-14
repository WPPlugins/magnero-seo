<?php
/**
 * Which pages may carry the measurement bootstrap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The one rule that says whether a request may carry the bootstrap of the measurement at all (the script of the browser is not even asked for on a page that it refuses). It decides from facts the caller has read,
 * as a map from a fixed word to a bool, and it fails closed: a fact that is missing, or that is not exactly false, is a reason to refuse. So a request the caller could not describe is never a page that is measured.
 *
 * The words, in the order they are reported: "admin" (a screen of the administration), "login" (the login and registration screens), "ajax" and "cron" (background requests), "rest" (the REST API and any request that
 * asks for JSON), "feed", "embed", "robots" and "trackback" (machine readable views), "preview" and "customize_preview" (a draft being looked at), "restricted" (a page that is not public: not published, protected by a
 * password or restricted by another module) and "sensitive" (a page of a shop that a visitor reaches with personal data in it: the cart, the checkout and the account).
 *
 * What this rule does not do: it knows nothing about consent (the browser decides that, per visitor, and nothing about a visitor is known to the server that renders a page which a cache may keep) and it does not look for
 * what other scripts a page carries.
 */
final class PagePolicy {

	/**
	 * The facts the rule needs, in the order of the words it reports.
	 */
	public const REASONS = array( 'admin', 'login', 'ajax', 'cron', 'rest', 'feed', 'embed', 'robots', 'trackback', 'preview', 'customize_preview', 'restricted', 'sensitive' );

	/**
	 * The first reason a request may not carry the bootstrap, or null when it may.
	 *
	 * @param array<string, mixed> $facts The facts by word; every word of REASONS has to be there and be false.
	 */
	public static function reason( array $facts ): ?string {
		foreach ( self::REASONS as $word ) {
			if ( false !== ( $facts[ $word ] ?? null ) ) {
				return $word;
			}
		}

		return null;
	}

	/**
	 * Whether a request may carry the bootstrap.
	 *
	 * @param array<string, mixed> $facts The facts by word.
	 */
	public static function eligible( array $facts ): bool {
		return null === self::reason( $facts );
	}
}
