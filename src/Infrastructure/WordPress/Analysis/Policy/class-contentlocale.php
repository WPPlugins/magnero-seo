<?php
/**
 * The locale of the content of a post, for the analysis.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Policy;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use Throwable;
use WP_Post;

/**
 * ANA-01 and ANA-03. One answer to "in which locale is this content written?", used by the editor save, the background run, the command line and the tools alike, so that the
 * same post gets the same analysis whoever starts it:
 *
 *  - it is the locale of the SITE, get_locale() (the "WPLANG" setting and what a multilingual plugin filters it to for the content), never determine_locale() or the locale of
 *    the user who asked: an administrator whose own screens are in another language does not change the result of a post, and neither does a cron run that has no user;
 *  - a multilingual integration can give the locale of one post through the closure of the constructor (the language the post is written in), which is asked first and whose
 *    answer is used only when it is a plain locale; nothing is called when none was given, and an error in it is never fatal (the site locale is used);
 *  - no language is guessed from the text.
 *
 * ADM-08. The one adapter from the multilingual layer (LanguageService) to this seam is for_language(): every consumer of the analysis (the subject of a post, the service, the link
 * suggestions, the link editing, the portability of the focus, the AI content reader, the command line) takes the SAME ContentLocale, so none of them asks a provider on its own. Only the
 * locale of an answer that a provider named for that very post is used; an unusable answer, a post without a language, a layer that is off or in conflict, and a post that does not exist
 * all leave the site locale. The language of a post is never a permission: nothing here decides who may read or write anything.
 */
final class ContentLocale {

	/**
	 * Creates the resolver.
	 *
	 * @param Closure|null $resolver Receives the post (null for the site) and returns its locale, or null to leave it to the site; null for none.
	 *
	 * @phpstan-param (Closure(WP_Post|null): (string|null))|null $resolver
	 */
	public function __construct( private readonly ?Closure $resolver = null ) {
	}

	/**
	 * The resolver over the multilingual layer. A closure that was given explicitly keeps its place (it is the older seam and is asked first); without one, the locale of a post is the locale the
	 * layer names for it. Without both there is no resolver and the site locale is the answer.
	 *
	 * @param Closure|null         $resolver The explicit closure, null for none.
	 * @param LanguageService|null $language The multilingual layer, null for none.
	 *
	 * @phpstan-param (Closure(WP_Post|null): (string|null))|null $resolver
	 */
	public static function for_language( ?Closure $resolver, ?LanguageService $language ): self {
		if ( null !== $resolver || null === $language ) {
			return new self( $resolver );
		}

		return new self(
			static fn ( ?WP_Post $post ): ?string => null === $post ? null : $language->post( (int) $post->ID )->language?->locale
		);
	}

	/**
	 * Whether the locale can differ from one post to the next (a resolver was given). Without one every answer is the locale of the site.
	 */
	public function per_object(): bool {
		return null !== $this->resolver;
	}

	/**
	 * The locale of the content of a post given by its ID. Without a resolver this is the site locale and the post is not even read; with one, a post that does not exist has no language of its
	 * own and gets the site locale without a call to the resolver.
	 *
	 * @param int $post_id The post ID.
	 */
	public function of_id( int $post_id ): string {
		if ( null === $this->resolver ) {
			return get_locale();
		}

		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return $post instanceof WP_Post ? $this->of( $post ) : get_locale();
	}

	/**
	 * The locale of the content of a post, or of the site when no post is given.
	 *
	 * @param WP_Post|null $post The post, null for the site.
	 */
	public function of( ?WP_Post $post = null ): string {
		if ( null !== $this->resolver ) {
			try {
				$found = ( $this->resolver )( $post );

				if ( is_string( $found ) && 1 === preg_match( '/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,8}){0,2}$/D', trim( $found ) ) ) {
					return trim( $found );
				}
			} catch ( Throwable ) {
				// The site locale below is the answer; a failing integration never fails an analysis.
				unset( $found );
			}
		}

		return get_locale();
	}
}
