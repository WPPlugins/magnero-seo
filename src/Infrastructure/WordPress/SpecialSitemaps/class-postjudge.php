<?php
/**
 * Decides whether a post may be named in a special output, and with which address.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\IndexDecision;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * The one judge of "may this post be named in the news sitemap, the video sitemap or the podcast feed". It adds no indexing policy of its own: whether a
 * page may be indexed is what the shared policy (Indexing::decide, over the page's own stored SEO document, the site settings and the defaults of the
 * optional modules such as the shop's cart, checkout and account pages) says, the same decision the head, the sitemaps and IndexNow use, and the address is
 * the canonical one that decision declares for the page itself (Eligibility::accept, the sitemap's own seam: public, indexable, its own canonical, on
 * the origin and inside the path of the site). On top of that comes only: the posts excluded from the sitemaps by hand stay out, and no redirect rule of
 * the product may claim the path of the address (a page that is redirected is not the page).
 *
 * The answer is the accepted Entry (its address is what is written) or one fixed word of the reason. The words are the vocabulary of the diagnostics of
 * every family. The judge reads no meta of its own: the stored SEO document is given by the caller, which read it through the bounded scope.
 */
final class PostJudge {

	public const EXCLUDED            = 'excluded_manually';
	public const SITE_PRIVATE        = 'site_private';
	public const NOT_PUBLIC          = 'not_public';
	public const NOINDEX             = 'noindex';
	public const CANONICAL_ELSEWHERE = 'canonical_elsewhere';
	public const NO_CANONICAL        = 'no_canonical';
	public const OUTSIDE_SITE        = 'outside_site';
	public const INVALID_URL         = 'invalid_url';
	public const REDIRECTED          = 'redirected';
	public const UNSUPPORTED_TYPE    = 'unsupported_type';

	/**
	 * The fixed text of the refusal of a reentrant call of a guarded judge.
	 */
	private const REENTERED = 'The special sitemap judge is already being asked.';

	/**
	 * Whether usable_types() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $listing = false;

	/**
	 * Whether judge() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $judging = false;

	/**
	 * Creates the judge. Nothing is read here.
	 *
	 * @param ObjectSupport       $support    The post types that carry Magnero SEO data.
	 * @param PageDefaults|null   $defaults   The defaults of single pages that optional modules know (the shop's own pages), the very object the head and the sitemaps ask; null for none.
	 * @param Closure|null        $redirected Takes an absolute path ("/old/") and returns whether a redirect rule of the product claims it; null when redirects are not asked.
	 * @param OperationGuard|null $guard      The proof of a routed operation, null for none (the judge then decides exactly as it always did).
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?Closure $redirected = null,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * A copy of this judge with the same collaborators that answers under the proof of a routed operation (a guard it had is replaced). Nothing is asked here, and this judge is not changed. The copy has its own
	 * state, so its latches are free.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->support, $this->defaults, $this->redirected, $guard );
	}

	/**
	 * The post types of a family that a build may read: registered, publicly viewable, not the media library and carrying Magnero SEO data. A type that
	 * is none of these is not read, and is counted in the report.
	 *
	 * Under a guard every question of every type is asked on its own between two proofs (whether the type exists, whether it is viewable, whether it carries the data), in that order and only while the earlier
	 * ones were answered yes, and the operation is proved before the first question and before the list is handed on; the answer of a refused operation is the fixed RuntimeException of the guard and no list. Reentry
	 * into this method of the same judge, from a callback of a question, is refused with a fixed RuntimeException before anything is asked.
	 *
	 * @param array<int, string> $types  The post types the configuration names.
	 * @param Report             $report The report of the build.
	 * @return array<int, string>
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function usable_types( array $types, Report $report ): array {
		if ( null === $this->guard ) {
			return $this->usable_list( $types, $report );
		}

		if ( $this->listing ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->listing = true;

		try {
			$this->guard->check();

			$usable = $this->usable_list( $types, $report );

			$this->guard->check();

			return $usable;
		} finally {
			$this->listing = false;
		}
	}

	/**
	 * Whether a post type is registered, publicly viewable and not the media library (the part of usable_types() that needs no support list).
	 *
	 * @param string $type The post type.
	 */
	public static function is_usable_type( string $type ): bool {
		return 'attachment' !== $type && post_type_exists( $type ) && is_post_type_viewable( $type );
	}

	/**
	 * Judges one post.
	 *
	 * Under a guard the operation is proved before the post is looked at and before the answer is handed on, and each outside question is asked on its own between two proofs, in the order of the decision: the default of
	 * an optional module (only when there is one), the policy context of the post, the parsing of the address and then the redirect callback. The decision of the shared policy itself is pure and is made only after the context was
	 * proved. A refused operation gives the fixed RuntimeException of the guard and no answer; what happens inside one of the questions is one opaque call. Reentry into this method of the same judge is refused with a fixed
	 * RuntimeException before anything is asked.
	 *
	 * @param WP_Post $post     The stored post (as a query returns it).
	 * @param mixed   $seo_meta The stored SEO document of the post as get_post_meta() answers it, any type.
	 * @param Scope   $scope    The facts of the build.
	 * @return Entry|string The entry that may be written, or one fixed word of the reason it may not.
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function judge( WP_Post $post, mixed $seo_meta, Scope $scope ): Entry|string {
		if ( null === $this->guard ) {
			return $this->decided( $post, $seo_meta, $scope );
		}

		if ( $this->judging ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->judging = true;

		try {
			$this->guard->check();

			$answer = $this->decided( $post, $seo_meta, $scope );

			$this->guard->check();

			return $answer;
		} finally {
			$this->judging = false;
		}
	}

	/**
	 * The list of usable types: the questions of is_usable_type() and of the support list for every type, asked one by one when there is a guard.
	 *
	 * @param array<int, string> $types  The post types the configuration names.
	 * @param Report             $report The report of the build.
	 * @return array<int, string>
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function usable_list( array $types, Report $report ): array {
		$usable = array();

		foreach ( $types as $type ) {
			if ( $this->usable( $type ) ) {
				$usable[] = $type;
			} else {
				$report->add( self::UNSUPPORTED_TYPE, 0, 'post_types' );
			}
		}

		return $usable;
	}

	/**
	 * Whether one type is usable. Without a guard this is the static helper and the support list, as before. With a guard the compound helper is NOT used: the media library is excluded first (no question),
	 * then existence, viewability and the support list are each one proved call, each asked only when the earlier ones said yes.
	 *
	 * @param string $type The post type.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function usable( string $type ): bool {
		if ( null === $this->guard ) {
			return self::is_usable_type( $type ) && $this->support->supports_post_type( $type );
		}

		return 'attachment' !== $type
			&& $this->proved( static fn (): bool => post_type_exists( $type ) )
			&& $this->proved( static fn (): bool => is_post_type_viewable( $type ) )
			&& $this->proved( fn (): bool => $this->support->supports_post_type( $type ) );
	}

	/**
	 * The decision of judge(), with every outside question asked through proved().
	 *
	 * @param WP_Post $post     The stored post.
	 * @param mixed   $seo_meta The stored SEO document of the post, any type.
	 * @param Scope   $scope    The facts of the build.
	 * @return Entry|string The entry that may be written, or one fixed word of the reason it may not.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function decided( WP_Post $post, mixed $seo_meta, Scope $scope ): Entry|string {
		$post_id = (int) $post->ID;

		if ( isset( $scope->excluded[ $post_id ] ) ) {
			return self::EXCLUDED;
		}

		$defaults = $this->defaults;
		$noindex  = false;

		if ( null !== $defaults ) {
			$noindex = $this->proved( static fn (): bool => $defaults->noindex( $post_id ) );
		}

		$context  = $this->proved( static fn (): Context => ObjectContexts::policy_post( $post, $scope->site_public, $noindex ) );
		$decision = Indexing::decide( $context, $scope->settings, MetaSchema::from_stored( $seo_meta ) );
		$entry    = Eligibility::accept( $post_id, $decision, $scope->home );

		if ( ! $entry instanceof Entry ) {
			return self::reason_of( $decision, $entry );
		}

		$redirected = $this->redirected;

		if ( null !== $redirected ) {
			$path = $this->proved( static fn (): mixed => wp_parse_url( $entry->loc, PHP_URL_PATH ) );
			$path = is_string( $path ) && '' !== $path ? $path : '/';

			if ( true === $this->proved( static fn (): mixed => $redirected( $path ) ) ) {
				return self::REDIRECTED;
			}
		}

		return $entry;
	}

	/**
	 * Makes one outside call: straight when there is no guard, between the two proofs of the guard when there is one.
	 *
	 * @template T
	 * @param Closure $call The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $call
	 * @phpstan-impure
	 */
	private function proved( Closure $call ): mixed {
		return null === $this->guard ? $call() : $this->guard->run( $call );
	}

	/**
	 * The fixed word for a refusal of the shared policy or of the sitemap's seam.
	 *
	 * @param IndexDecision $decision What the shared policy said.
	 * @param string        $code     The reason of Eligibility (or of Entry).
	 */
	private static function reason_of( IndexDecision $decision, string $code ): string {
		if ( $decision->noindex ) {
			return match ( $decision->reason ) {
				IndexDecision::REASON_SITE_PRIVATE => self::SITE_PRIVATE,
				IndexDecision::REASON_RESTRICTED => self::NOT_PUBLIC,
				default => self::NOINDEX,
			};
		}

		return match ( $code ) {
			Eligibility::REASON_CANONICAL_ELSEWHERE => self::CANONICAL_ELSEWHERE,
			Eligibility::REASON_MISSING_CANONICAL, Eligibility::REASON_MISSING_OWN_URL => self::NO_CANONICAL,
			Eligibility::REASON_INVALID_HOME_URL, Eligibility::REASON_OUTSIDE_ORIGIN, Eligibility::REASON_FRAGMENT_URL, Eligibility::REASON_UNSAFE_PATH, Eligibility::REASON_OUTSIDE_SITE_PATH => self::OUTSIDE_SITE,
			default => self::INVALID_URL,
		};
	}
}
