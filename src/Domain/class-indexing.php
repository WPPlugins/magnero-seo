<?php
/**
 * The shared indexing policy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * The one place that decides whether a page may be indexed and followed and which address it declares for itself:
 * context + settings + stored object meta in, one IndexDecision out. It is pure (no WordPress, no state), so the head
 * output (through the resolver) and every other output that has to agree with it ask the same code.
 *
 * Precedence, strongest first (the contract of the resolver, unchanged):
 *  1. site/environment privacy and content visibility (draft, private, password...): force noindex and nofollow and
 *     ignore every piece of custom data of that content (its stored meta is not even read);
 *  2. an author archive of an author who is not eligible (Context::$author_eligible, false while unknown): noindex
 *     whatever the setting or the object's own value says; this barrier is about indexing only and never changes nofollow;
 *  3. the editor's explicit value on the object;
 *  4. the post type / taxonomy / archive setting;
 *  5. the default of the type, and for a singular page the default an optional module knows for that very page
 *     (Context::$page_noindex, from PageDefaults: a shop's cart, checkout and account pages); a community page reads
 *     only that same flag (a filtered or searched directory view), has no stored meta and never a custom canonical.
 * A lower layer can never loosen a higher one; an explicit `noindex = false` only overrides the setting and the defaults.
 */
final class Indexing {

	/**
	 * Decides about one page.
	 *
	 * @param Context                 $context     Everything known about the page.
	 * @param Settings                $settings    Site wide settings.
	 * @param array<array-key, mixed> $stored_meta Stored per object meta (ignored for restricted content).
	 */
	public static function decide( Context $context, Settings $settings, array $stored_meta = array() ): IndexDecision {
		$restricted = $context->is_restricted();
		$meta       = $restricted ? array() : MetaSchema::from_stored( $stored_meta );

		$page        = max( 1, $context->page );
		$diagnostics = array();

		$own_url = null === $context->url ? null : Url::sanitize( $context->url );
		$url     = $own_url;
		$custom  = $meta['canonical'] ?? null;

		if ( null !== $custom ) {
			if ( 1 === $page && in_array( $context->type, array( Context::SINGULAR, Context::TERM ), true ) && is_string( $custom ) ) {
				$url = $custom;
			} else {
				// A paged URL is its own canonical; one custom address would merge every page into one.
				$diagnostics[] = 'custom_canonical_ignored';
			}
		}

		$site_private = ! $context->site_public;
		$forced       = $site_private || $restricted;
		$barred       = Context::AUTHOR === $context->type && ! $context->author_eligible;
		$noindex      = $forced || $barred || ( $meta['noindex'] ?? self::default_noindex( $context, $settings ) );
		$nofollow     = $forced || ( $meta['nofollow'] ?? false );

		return new IndexDecision(
			meta: $meta,
			own_url: $own_url,
			url: $url,
			noindex: $noindex,
			nofollow: $nofollow,
			diagnostics: $diagnostics,
			reason: self::reason( $site_private, $restricted, $barred, $noindex, $meta ),
		);
	}

	/**
	 * Which rule made the page noindex, empty when it is not.
	 *
	 * @param bool                       $site_private Whether the site asks not to be indexed.
	 * @param bool                       $restricted   Whether the content is not public.
	 * @param bool                       $barred       Whether the page is the archive of an author who is not eligible.
	 * @param bool                       $noindex      Whether the page is noindex.
	 * @param array<string, string|bool> $meta         The stored per object meta that counted.
	 */
	private static function reason( bool $site_private, bool $restricted, bool $barred, bool $noindex, array $meta ): string {
		if ( ! $noindex ) {
			return IndexDecision::REASON_NONE;
		}

		if ( $site_private ) {
			return IndexDecision::REASON_SITE_PRIVATE;
		}

		if ( $restricted ) {
			return IndexDecision::REASON_RESTRICTED;
		}

		if ( $barred ) {
			return IndexDecision::REASON_AUTHOR_INELIGIBLE;
		}

		return true === ( $meta['noindex'] ?? null ) ? IndexDecision::REASON_META_NOINDEX : IndexDecision::REASON_DEFAULT_NOINDEX;
	}

	/**
	 * The default robots decision for the type of the context.
	 *
	 * @param Context  $context  Everything known about the page.
	 * @param Settings $settings Site wide settings.
	 */
	private static function default_noindex( Context $context, Settings $settings ): bool {
		return match ( $context->type ) {
			Context::SINGULAR => $context->page_noindex || $settings->post_type_noindex( $context->subtype ),
			Context::POST_TYPE_ARCHIVE => $settings->post_type_noindex( $context->subtype ),
			Context::TERM => $settings->taxonomy_noindex( $context->subtype ),
			Context::AUTHOR => $settings->noindex_author_archives(),
			Context::DATE => $settings->noindex_date_archives(),
			Context::SEARCH => $settings->noindex_search(),
			Context::NOT_FOUND => true,
			// A community page (BuddyPress) has no stored settings or object meta: it is indexable unless the adapter marked this very view noindex (a filtered or searched directory). Privacy and visibility decided above.
			Context::COMMUNITY => $context->page_noindex,
			default => false,
		};
	}
}
