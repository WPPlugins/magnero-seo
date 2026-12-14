<?php
/**
 * The register of the audit rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

/**
 * The one list of the site audit rules (ANA-06): id, scope (one post, or the whole site), severity, category and a priority that
 * orders rules of the same severity (lower first). Every rule of RULES is a STORED-SOURCE check: it is decided from stored posts,
 * settings, other stored scans and the state of WordPress, never from a request to the live site. The checks that need a
 * live request are the HTTP phase (LIVE, listed by HTTP_CHECKS): they are decided only from what a real request to the same site
 * observed, by the diagnostics module and only after an explicit opt-in. A screen must show them apart from the stored rules and
 * must say "not run" for one that did not run, never "passed".
 *
 * The methods ids() and ids_of() answer for the stored phase only, on purpose: every list, count and tool that walks them reads stored findings
 * (a stored scan cannot contain a live rule), so a live rule must never appear there as "tested, no findings". has(), scope(),
 * severity(), category() and priority() answer for both phases, so that the one ignore list can hold a live rule too; phase() and
 * ids_in_phase() tell them apart.
 */
final class AuditCatalog {

	public const CRITICAL = 'critical';
	public const WARNING  = 'warning';
	public const INFO     = 'info';

	public const SCOPE_POST = 'post';
	public const SCOPE_SITE = 'site';

	public const PHASE_STORED = 'stored';
	public const PHASE_HTTP   = 'http';

	public const CATEGORY_INDEXING = 'indexing';
	public const CATEGORY_METADATA = 'metadata';
	public const CATEGORY_CONTENT  = 'content';
	public const CATEGORY_LINKS    = 'links';
	public const CATEGORY_IMAGES   = 'images';
	public const CATEGORY_SITE     = 'site';

	/**
	 * Id => scope, severity, category, priority.
	 */
	private const RULES = array(
		'site_hidden'              => array( self::SCOPE_SITE, self::CRITICAL, self::CATEGORY_INDEXING, 1 ),
		'meta_title_missing'       => array( self::SCOPE_POST, self::CRITICAL, self::CATEGORY_METADATA, 10 ),
		'other_seo_plugin'         => array( self::SCOPE_SITE, self::WARNING, self::CATEGORY_SITE, 10 ),
		'canonical_offsite'        => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_INDEXING, 10 ),
		'orphan'                   => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_LINKS, 10 ),
		'image_alt_missing'        => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_IMAGES, 10 ),
		'meta_description_missing' => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_METADATA, 20 ),
		'metadata_off'             => array( self::SCOPE_SITE, self::WARNING, self::CATEGORY_SITE, 20 ),
		'thin_content'             => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_CONTENT, 20 ),
		'link_target_not_public'   => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_LINKS, 20 ),
		'meta_title_length'        => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_METADATA, 30 ),
		'analysis_problem'         => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_CONTENT, 30 ),
		'permalinks_plain'         => array( self::SCOPE_SITE, self::WARNING, self::CATEGORY_SITE, 30 ),
		'keyword_reused'           => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_CONTENT, 40 ),
		'not_https'                => array( self::SCOPE_SITE, self::WARNING, self::CATEGORY_SITE, 40 ),
		'noindex_published'        => array( self::SCOPE_POST, self::INFO, self::CATEGORY_INDEXING, 20 ),
		'canonical_custom'         => array( self::SCOPE_POST, self::INFO, self::CATEGORY_INDEXING, 30 ),
		'meta_description_length'  => array( self::SCOPE_POST, self::INFO, self::CATEGORY_METADATA, 40 ),
		'link_target_unknown'      => array( self::SCOPE_POST, self::INFO, self::CATEGORY_LINKS, 30 ),
		'link_target_redirected'   => array( self::SCOPE_POST, self::INFO, self::CATEGORY_LINKS, 31 ),
		'link_target_noindex'      => array( self::SCOPE_POST, self::INFO, self::CATEGORY_LINKS, 32 ),
		'link_text_weak'           => array( self::SCOPE_POST, self::INFO, self::CATEGORY_LINKS, 40 ),
		'image_alt_weak'           => array( self::SCOPE_POST, self::INFO, self::CATEGORY_IMAGES, 20 ),
		'sitemap_off'              => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 50 ),
		'robots_file_physical'     => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 51 ),
		'home_site_host_differs'   => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 52 ),
		'social_off'               => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 60 ),
		'schema_off'               => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 61 ),
		'redirects_off'            => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 62 ),
		'wp_cron_disabled'         => array( self::SCOPE_SITE, self::INFO, self::CATEGORY_SITE, 70 ),
	);

	/**
	 * The rules of the HTTP phase: id => scope, severity, category, priority. They are decided from what a real request to the same site observed (see the diagnostics module),
	 * never from stored data. live_sitemap_status is a rule of a post (is the page in the sitemap the site serves, as the product expects); the observations of the sitemap
	 * as a whole are kept by the same rule under the site, with no post.
	 */
	private const LIVE = array(
		'live_status_codes'    => array( self::SCOPE_POST, self::CRITICAL, self::CATEGORY_INDEXING, 2 ),
		'live_robots_txt'      => array( self::SCOPE_SITE, self::WARNING, self::CATEGORY_INDEXING, 5 ),
		'live_canonical'       => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_INDEXING, 11 ),
		'live_sitemap_status'  => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_INDEXING, 12 ),
		'live_redirect_chains' => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_LINKS, 13 ),
		'live_structured_data' => array( self::SCOPE_POST, self::WARNING, self::CATEGORY_METADATA, 14 ),
		'live_mixed_content'   => array( self::SCOPE_POST, self::INFO, self::CATEGORY_CONTENT, 15 ),
	);

	/**
	 * The checks that need a live request to the site, in the order they were announced. Without the diagnostics module (or without its explicit opt-in) they are NOT run:
	 * they are shown as not run, never as passed.
	 */
	public const HTTP_CHECKS = array( 'live_canonical', 'live_robots_txt', 'live_sitemap_status', 'live_status_codes', 'live_redirect_chains', 'live_structured_data', 'live_mixed_content' );

	/**
	 * Most rules an ignore list or a summary may name.
	 */
	public const MAX_RULES = 40;

	/**
	 * Every STORED-phase rule id, most important first (severity, then priority). The rules of the HTTP phase are not in this list (see the class comment).
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return self::order( array_map( 'strval', array_keys( self::RULES ) ) );
	}

	/**
	 * STORED-phase rule ids of one scope, most important first.
	 *
	 * @param string $scope SCOPE_POST or SCOPE_SITE.
	 * @return string[]
	 */
	public static function ids_of( string $scope ): array {
		return array_values( array_filter( self::ids(), static fn ( string $id ): bool => self::scope( $id ) === $scope ) );
	}

	/**
	 * The rule ids of one phase, most important first; none for a phase that does not exist.
	 *
	 * @param string $phase PHASE_STORED or PHASE_HTTP.
	 * @return string[]
	 */
	public static function ids_in_phase( string $phase ): array {
		return match ( $phase ) {
			self::PHASE_STORED => self::ids(),
			self::PHASE_HTTP => self::order( array_map( 'strval', array_keys( self::LIVE ) ) ),
			default => array(),
		};
	}

	/**
	 * The phase of a rule: PHASE_STORED, PHASE_HTTP, and '' for an unknown id (an unknown rule is never taken for a stored one, and never for a passed one).
	 *
	 * @param string $id Rule id.
	 */
	public static function phase( string $id ): string {
		if ( isset( self::RULES[ $id ] ) ) {
			return self::PHASE_STORED;
		}

		return isset( self::LIVE[ $id ] ) ? self::PHASE_HTTP : '';
	}

	/**
	 * Whether the id is a rule of this build, of either phase.
	 *
	 * @param string $id Rule id.
	 */
	public static function has( string $id ): bool {
		return isset( self::RULES[ $id ] ) || isset( self::LIVE[ $id ] );
	}

	/**
	 * The scope of a rule, '' for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function scope( string $id ): string {
		return ( self::RULES[ $id ] ?? self::LIVE[ $id ] ?? array() )[0] ?? '';
	}

	/**
	 * The severity of a rule, INFO for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function severity( string $id ): string {
		return ( self::RULES[ $id ] ?? self::LIVE[ $id ] ?? array() )[1] ?? self::INFO;
	}

	/**
	 * The category of a rule, '' for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function category( string $id ): string {
		return ( self::RULES[ $id ] ?? self::LIVE[ $id ] ?? array() )[2] ?? '';
	}

	/**
	 * The priority of a rule within its severity (lower first), 99 for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function priority( string $id ): int {
		return ( self::RULES[ $id ] ?? self::LIVE[ $id ] ?? array() )[3] ?? 99;
	}

	/**
	 * Rule ids in display order: critical before warning before info, then by priority, then by id.
	 *
	 * @param string[] $ids Rule ids.
	 * @return string[]
	 */
	public static function order( array $ids ): array {
		$rank = array(
			self::CRITICAL => 0,
			self::WARNING  => 1,
			self::INFO     => 2,
		);

		$ids = array_values( array_unique( $ids ) );

		usort(
			$ids,
			static function ( string $a, string $b ) use ( $rank ): int {
				$by = array(
					$rank[ self::severity( $a ) ] <=> $rank[ self::severity( $b ) ],
					self::priority( $a ) <=> self::priority( $b ),
					strcmp( $a, $b ),
				);

				foreach ( $by as $difference ) {
					if ( 0 !== $difference ) {
						return $difference;
					}
				}

				return 0;
			}
		);

		return $ids;
	}
}
