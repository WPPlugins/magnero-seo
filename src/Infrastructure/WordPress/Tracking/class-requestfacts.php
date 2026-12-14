<?php
/**
 * Describes the running request for the page rule of the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

use Closure;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Tracking\PagePolicy;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use Throwable;
use WP_Post;

/**
 * The only reader of the conditional tags for this family: it answers every fact PagePolicy asks for, as a bool, for the request that is running. It is meant to be asked where the main query is known (the enqueue of the
 * front end scripts) and answers "true" (a reason to refuse) for a fact it cannot establish, so a request it cannot describe is never measured.
 *
 *  - The kinds of request: the administration, the login and registration screens, background requests (AJAX, cron), the REST API and anything that asks for JSON, feeds, embeds, the robots file, trackbacks, and the preview of a
 *    draft or of the customizer.
 *  - "restricted": the page the main query is about is not public: its status (an attachment is asked through its parent) is not "publish", a password is STORED on it, its type cannot be viewed on the front end, or another
 *    module says it is restricted (the optional closure; a closure that answers anything but exactly false, or throws, counts as "restricted"). It is judged from the stored facts that every visitor shares (ObjectFacts),
 *    never from what the visitor holds: a visitor with the cookie of the right password gets the page, and the page is still one that carries no bootstrap. An attachment is judged through the page it belongs to as well
 *    (its password too, through at most PARENT_HOPS parents), and a parent that cannot be found or a chain that cannot be followed to its end is refused.
 *  - "sensitive": the optional defaults of the pages (the same PageDefaults the head and the sitemaps ask, today the cart, the checkout and the account pages of a shop) say the page is noindex by default. Asked by the ID of
 *    the stored post only, so that this family and the indexing contract agree about the same page. Without PageDefaults nothing is sensitive that this class could know of, and the caller (the composition) is expected to hand
 *    the defaults of the shop when a shop module is on.
 *
 * It reads and writes nothing else, and it never reads a cookie, a header or any fact of the visitor.
 */
final class RequestFacts {

	/**
	 * How many parents above an attachment are followed for the facts of the page it belongs to (the bound the policy of the attachment pages uses).
	 */
	private const PARENT_HOPS = 3;

	/**
	 * Creates the reader.
	 *
	 * @param PageDefaults|null $defaults   The defaults of single pages that optional modules know, null for none.
	 * @param Closure|null      $restricted Takes the post of the main query (a WP_Post, or null when the query has none) and returns whether another module restricts the page; null for none.
	 * @param Closure|null      $sensitive  Takes the post of the main query (a WP_Post) and returns whether it is a sensitive page (such as a shop cart, checkout or account page) even when noindex defaults are off; null for none.
	 *
	 * @phpstan-param (Closure(WP_Post|null): bool)|null $restricted
	 * @phpstan-param (Closure(WP_Post): bool)|null $sensitive
	 */
	public function __construct(
		private readonly ?PageDefaults $defaults = null,
		private readonly ?Closure $restricted = null,
		private readonly ?Closure $sensitive = null,
	) {
	}

	/**
	 * The facts of the request that is running, by the words of PagePolicy::REASONS.
	 *
	 * @return array<string, bool>
	 */
	public function read(): array {
		$post = is_singular() ? get_queried_object() : null;
		$post = $post instanceof WP_Post ? $post : null;

		return array(
			'admin'             => is_admin(),
			'login'             => self::login(),
			'ajax'              => wp_doing_ajax(),
			'cron'              => wp_doing_cron(),
			'rest'              => ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_json_request(),
			'feed'              => is_feed(),
			'embed'             => is_embed(),
			'robots'            => is_robots(),
			'trackback'         => is_trackback(),
			'preview'           => is_preview(),
			'customize_preview' => is_customize_preview(),
			'restricted'        => $this->restricted( $post ),
			'sensitive'         => $this->sensitive( $post ),
		);
	}

	/**
	 * Whether the request may carry the bootstrap.
	 */
	public function eligible(): bool {
		return PagePolicy::eligible( $this->read() );
	}

	/**
	 * Whether the request is a login or registration screen.
	 */
	private static function login(): bool {
		return ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) || ( function_exists( 'is_login' ) && is_login() );
	}

	/**
	 * Whether the page of the main query is not public.
	 *
	 * @param WP_Post|null $post The post of the main query, null when it has none.
	 */
	private function restricted( ?WP_Post $post ): bool {
		if ( null !== $post && ( self::stored_restriction( $post ) || ! is_post_type_viewable( $post->post_type ) ) ) {
			return true;
		}

		if ( null === $this->restricted ) {
			return false;
		}

		try {
			return false !== ( $this->restricted )( $post );
		} catch ( Throwable ) {
			return true;
		}
	}

	/**
	 * Whether the STORED facts of a page say that not everybody may read it, the same for every visitor: the shared object facts (the status, which for an attachment is the status of its parent as core answers it, and
	 * the password that is stored on the post), and, for an attachment, the same facts of the page it belongs to and of the parents above it, at most PARENT_HOPS of them and never one twice. post_password_required() is
	 * not asked: it answers false for a visitor who holds the cookie of the right password, so it describes the visitor and not the page. A parent that cannot be found, a chain that comes back to itself and a chain
	 * that is longer than can be followed are facts that cannot be established, so the page counts as restricted.
	 *
	 * @param WP_Post $post The post of the main query.
	 */
	private static function stored_restriction( WP_Post $post ): bool {
		$seen = array();
		$page = $post;

		for ( $hop = 0; $hop <= self::PARENT_HOPS; ++$hop ) {
			if ( ObjectFacts::visibility( $page )['restricted'] ) {
				return true;
			}

			$parent_id = (int) $page->post_parent;

			if ( 'attachment' !== $page->post_type || $parent_id < 1 ) {
				return false;
			}

			$seen[ (int) $page->ID ] = true;
			$parent                  = isset( $seen[ $parent_id ] ) ? null : get_post( $parent_id );

			if ( ! $parent instanceof WP_Post ) {
				return true;
			}

			$page = $parent;
		}

		return true;
	}

	/**
	 * Whether the page of the main query is a page of a shop that is reached with personal data in it.
	 *
	 * @param WP_Post|null $post The post of the main query, null when it has none.
	 */
	private function sensitive( ?WP_Post $post ): bool {
		if ( null === $post ) {
			return false;
		}

		if ( null !== $this->sensitive ) {
			try {
				if ( false !== ( $this->sensitive )( $post ) ) {
					return true;
				}
			} catch ( Throwable ) {
				return true;
			}
		}

		if ( null === $this->defaults ) {
			return false;
		}

		try {
			return false !== $this->defaults->noindex( $post->ID );
		} catch ( Throwable ) {
			return true;
		}
	}
}
