<?php
/**
 * Decides which address, if any, IndexNow may be told about for stored pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\IndexDecision;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\IndexNow\Judge;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaScope;
use WP_Post;

/**
 * The one judge of "may this page be announced". It adds no indexing policy of its own: whether a page may be indexed is what the shared policy
 * (Indexing::decide, over the page's own stored SEO document, the site settings and the defaults of the optional modules such as the shop's cart,
 * checkout and account pages) says, the same decision the head and the sitemaps use, and the address is the canonical one that decision declares
 * for the page itself (Eligibility::accept, the sitemap's own seam). On top of that comes only what IndexNow needs: the address must be on the
 * configured HTTPS origin and below the home path (Origin::admits) and no redirect rule of the product may claim its path. A page that is a draft,
 * private, scheduled, password protected, trashed, noindex, whose canonical names another page, that does not exist or that is of a type the product
 * does not offer is refused with one fixed word. The product's accepted policy is "public, indexable, canonical pages only": the protocol also
 * knows deleted and redirected addresses, and this class deliberately does not announce them.
 *
 * What it reads, and how much, for a list of pages (at most JUDGE_BATCH per round): the post rows of the list with one query (the rows only: no meta,
 * no terms), and, for the pages of a supported type, the stored SEO document of each through the bounded readers of the sitemap (MetaRows measures the
 * rows on the database server and MetaScope answers get_post_meta() from them, within META_BUDGET bytes per round, so WordPress never loads every
 * meta key of every page for this). A page whose document alone does not fit the budget is refused with its own word ("unreadable") and the others go
 * on. What WordPress itself reads to build an address (the permalink structure, a parent chain) and what another plugin's filter reads is its own and
 * outside that budget. No other server is asked and nothing is crawled: the redirect question is answered by the product's own rules, locally,
 * through a closure the caller gives.
 *
 * It is judged again at every send, so a change since the page was queued is seen at the send.
 */
final class Targets implements Judge {

	/**
	 * The fixed words of a refusal.
	 */
	public const NOT_FOUND           = 'not_found';
	public const UNSUPPORTED         = 'unsupported_type';
	public const SITE_PRIVATE        = 'site_private';
	public const NOT_PUBLIC          = 'not_public';
	public const NOINDEX             = 'noindex';
	public const CANONICAL_ELSEWHERE = 'canonical_elsewhere';
	public const NO_CANONICAL        = 'no_canonical';
	public const OUTSIDE_SITE        = 'outside_site';
	public const INVALID_URL         = 'invalid_url';
	public const REDIRECTED          = 'redirected';
	public const UNREADABLE          = 'unreadable';

	/**
	 * Every refusal word.
	 */
	public const REASONS = array(
		self::NOT_FOUND,
		self::UNSUPPORTED,
		self::SITE_PRIVATE,
		self::NOT_PUBLIC,
		self::NOINDEX,
		self::CANONICAL_ELSEWHERE,
		self::NO_CANONICAL,
		self::OUTSIDE_SITE,
		self::INVALID_URL,
		self::REDIRECTED,
		self::UNREADABLE,
	);

	/**
	 * Creates the judge. Nothing is read here.
	 *
	 * @param SettingsRepository $settings   The site settings.
	 * @param MetaRepository     $meta       The per-page SEO documents.
	 * @param MetaRows           $rows       The bounded reader of the stored SEO documents.
	 * @param ObjectSupport      $support    The post types that carry Magnero SEO data.
	 * @param PageDefaults|null  $defaults   The defaults of single pages that optional modules know (the shop's own pages), the very object the head and the sitemaps ask; null for none.
	 * @param Closure|null       $redirected Takes an absolute path ("/old/") and returns whether a redirect rule of the product claims it; null when redirects are not asked.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $meta,
		private readonly MetaRows $rows,
		private readonly ObjectSupport $support,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?Closure $redirected = null,
	) {
	}

	/**
	 * Judges a list of pages.
	 *
	 * @param array<int, int> $post_ids The IDs of the pages (a list longer than JUDGE_BATCH is judged in rounds of that size).
	 * @param Origin          $origin   The site origin the addresses must be on.
	 * @return array<int, array{url: string|null, reason: string}> One answer for every ID given, by ID, in the order given.
	 *
	 * @phpstan-param list<int> $post_ids
	 */
	public function check_many( array $post_ids, Origin $origin ): array {
		$ids = array();

		foreach ( $post_ids as $id ) {
			if ( is_int( $id ) && $id > 0 && ! isset( $ids[ $id ] ) ) {
				$ids[ $id ] = $id;
			}
		}

		$answers = array();

		foreach ( array_chunk( array_values( $ids ), Limits::JUDGE_BATCH ) as $round ) {
			$answers += $this->round( $round, $origin );
		}

		$ordered = array();

		foreach ( $ids as $id ) {
			$ordered[ $id ] = $answers[ $id ] ?? self::no( self::NOT_FOUND );
		}

		return $ordered;
	}

	/**
	 * One round: the rows of the pages with one query, then the pages of a supported type in prefixes that fit the budget of the SEO documents.
	 *
	 * @param array<int, int> $ids    The IDs, at most JUDGE_BATCH.
	 * @param Origin          $origin The site origin.
	 * @return array<int, array{url: string|null, reason: string}>
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function round( array $ids, Origin $origin ): array {
		// The post rows only: no meta and no terms (the second and the third argument).
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}

		$answers    = array();
		$candidates = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post ) {
				$answers[ $id ] = self::no( self::NOT_FOUND );

				continue;
			}

			if ( 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) || ! $this->support->supports_post_type( $post->post_type ) ) {
				$answers[ $id ] = self::no( self::UNSUPPORTED );

				continue;
			}

			$candidates[ $id ] = $post;
		}

		// The bounded reader wants the posts in strictly ascending order of their IDs.
		ksort( $candidates );

		$remaining = array_values( $candidates );

		while ( array() !== $remaining ) {
			try {
				$scope = MetaScope::prepare( $this->rows, $remaining, array( MetaRepository::KEY ), Limits::META_BUDGET );
			} catch ( SourceError | InvalidArgumentException ) {
				// The document of the first page cannot be read within the budget (or the database failed): that page is refused, the others go on.
				$first                 = array_shift( $remaining );
				$answers[ $first->ID ] = self::no( self::UNREADABLE );

				continue;
			}

			$covered   = max( 1, $scope->covered() );
			$slice     = array_slice( $remaining, 0, $covered );
			$remaining = array_slice( $remaining, $covered );

			$scope->run(
				function () use ( $slice, $origin, &$answers ): void {
					foreach ( $slice as $post ) {
						$answers[ $post->ID ] = $this->judge_post( $post, $origin );
					}
				}
			);
		}

		return $answers;
	}

	/**
	 * Judges one page whose row is loaded and whose SEO document the bounded scope answers.
	 *
	 * @param WP_Post $post   The page.
	 * @param Origin  $origin The site origin.
	 * @return array{url: string|null, reason: string}
	 */
	private function judge_post( WP_Post $post, Origin $origin ): array {
		$post_id  = (int) $post->ID;
		$decision = Indexing::decide(
			ObjectContexts::policy_post( $post, (bool) get_option( 'blog_public' ), null !== $this->defaults && $this->defaults->noindex( $post_id ) ),
			$this->settings->get(),
			$this->meta->get( $post_id )
		);
		$entry    = Eligibility::accept( $post_id, $decision, $origin->base() );

		if ( ! $entry instanceof Entry ) {
			return self::no( self::reason_of( $decision, $entry ) );
		}

		if ( '' !== $origin->admits( $entry->loc ) ) {
			return self::no( self::OUTSIDE_SITE );
		}

		if ( null !== $this->redirected ) {
			$path = wp_parse_url( $entry->loc, PHP_URL_PATH );

			if ( true === ( $this->redirected )( is_string( $path ) && '' !== $path ? $path : '/' ) ) {
				return self::no( self::REDIRECTED );
			}
		}

		return array(
			'url'    => $entry->loc,
			'reason' => '',
		);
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

	/**
	 * A refusal.
	 *
	 * @param string $reason One of REASONS.
	 * @return array{url: null, reason: string}
	 */
	private static function no( string $reason ): array {
		return array(
			'url'    => null,
			'reason' => $reason,
		);
	}
}
