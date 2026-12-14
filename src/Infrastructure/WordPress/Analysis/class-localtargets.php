<?php
/**
 * Finds the local target of internal links from stored posts and own rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use MagneroSEO\Domain\Analysis\Links\LinkClass;
use MagneroSEO\Domain\Analysis\Links\LinkClassifier;
use MagneroSEO\Domain\Analysis\Links\TargetInfo;
use MagneroSEO\Domain\Analysis\Links\TargetResolver;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;
use WP_Query;

/**
 * LNK-08: what an internal link points at, with no HTTP request. The address is matched to stored posts by the last part of the
 * path (the post name) in one WP_Query for all links of a batch, then confirmed against the post's own permalink; the state comes
 * from the post (published, not public, trashed, password protected, asked not to be indexed by the shared indexing policy).
 * A link written as "?p=12" looks the post up by id. An optional check lets an own redirect rule claim a path first.
 *
 * Heuristics, on purpose and reported as such: a published post whose name matches but whose full path does not is reported as
 * redirected (WordPress redirects such addresses to the real one); an address that matches nothing is "unknown" (an archive, a
 * file, or a page that is gone): this class cannot tell a broken link from an address WordPress serves by other means.
 */
final class LocalTargets implements TargetResolver {

	/**
	 * Most slugs looked up in one query.
	 */
	private const MAX_SLUGS = 300;

	/**
	 * Answers already worked out in this request, by key.
	 *
	 * @var array<string, TargetInfo>
	 */
	private array $known = array();

	/**
	 * Creates the resolver.
	 *
	 * @param ObjectSupport      $support  Supported post types.
	 * @param SettingsRepository $settings Site settings.
	 * @param MetaRepository     $meta     Magnero SEO meta of posts.
	 * @param Closure|null       $redirect Receives an absolute path ("/old/") and returns whether an own redirect rule claims it; null when redirects are not checked.
	 * @param PageDefaults|null  $defaults The defaults of single pages that optional modules know (the shop's own pages), the same object the head and the sitemaps ask; null for none.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $meta,
		private readonly ?Closure $redirect = null,
		private readonly ?PageDefaults $defaults = null,
	) {
	}

	/**
	 * Whether own redirect rules are checked at all.
	 */
	public function checks_redirects(): bool {
		return null !== $this->redirect;
	}

	/**
	 * The local target of each link.
	 *
	 * @param array<string, LinkClass> $links Internal links by TargetKey::of().
	 * @return array<string, TargetInfo>
	 */
	public function resolve( array $links ): array {
		$answer = array();
		$todo   = array();

		foreach ( $links as $key => $link ) {
			if ( isset( $this->known[ $key ] ) ) {
				$answer[ $key ] = $this->known[ $key ];
			} else {
				$todo[ $key ] = $link;
			}
		}

		$by_slug = $this->posts_by_slug( $todo );

		foreach ( $todo as $key => $link ) {
			$answer[ $key ]      = $this->one( $key, $link, $by_slug );
			$this->known[ $key ] = $answer[ $key ];
		}

		return $answer;
	}

	/**
	 * The target of one link.
	 *
	 * @param string                             $key     The link key.
	 * @param LinkClass                          $link    The link.
	 * @param array<string, array<int, WP_Post>> $by_slug Candidate posts by post name.
	 */
	private function one( string $key, LinkClass $link, array $by_slug ): TargetInfo {
		$hint = $link->post_id_hint();

		if ( $hint > 0 ) {
			$post = get_post( $hint );

			return $post instanceof WP_Post ? $this->of_post( $post ) : new TargetInfo( 0, TargetInfo::UNRESOLVED );
		}

		$path = $this->below_home( $link->lookup_path() );

		if ( '' === $path ) {
			return new TargetInfo( (int) get_option( 'page_on_front' ), TargetInfo::LIVE );
		}

		if ( null !== $this->redirect && ( $this->redirect )( '/' . $path . ( str_ends_with( $link->path, '/' ) ? '/' : '' ) ) ) {
			return new TargetInfo( 0, TargetInfo::REDIRECTED );
		}

		$slug       = $this->last_segment( $path );
		$candidates = array_merge( $by_slug[ $slug ] ?? array(), $by_slug[ $slug . '__trashed' ] ?? array() );

		foreach ( $candidates as $post ) {
			if ( 'publish' === $post->post_status && $this->permalink_path( $post ) === $path ) {
				return $this->of_post( $post );
			}
		}

		$published = array_values( array_filter( $candidates, static fn ( WP_Post $post ): bool => 'publish' === $post->post_status ) );

		if ( 1 === count( $published ) ) {
			return new TargetInfo( (int) $published[0]->ID, TargetInfo::REDIRECTED );
		}

		foreach ( $candidates as $post ) {
			if ( 'publish' !== $post->post_status ) {
				return $this->of_post( $post );
			}
		}

		return new TargetInfo( 0, TargetInfo::UNRESOLVED );
	}

	/**
	 * The state of a post as a link target.
	 *
	 * @param WP_Post $post The post.
	 */
	private function of_post( WP_Post $post ): TargetInfo {
		$id = (int) $post->ID;

		if ( 'trash' === $post->post_status ) {
			return new TargetInfo( $id, TargetInfo::TRASHED );
		}

		if ( 'publish' !== $post->post_status ) {
			return new TargetInfo( $id, TargetInfo::UNPUBLISHED );
		}

		if ( '' !== (string) $post->post_password ) {
			return new TargetInfo( $id, TargetInfo::LOCKED );
		}

		// The site's own privacy setting is left out on purpose: it would mark every target, and it is shown elsewhere.
		$decision = Indexing::decide( ObjectContexts::policy_post( $post, true, null !== $this->defaults && $this->defaults->noindex( $id ) ), $this->settings->get(), $this->meta->get( $id ) );

		return new TargetInfo( $id, $decision->noindex ? TargetInfo::NOINDEX : TargetInfo::LIVE );
	}

	/**
	 * The posts whose name is the last part of one of the paths, in one query.
	 *
	 * @param array<string, LinkClass> $links The links still to resolve.
	 * @return array<string, array<int, WP_Post>>
	 */
	private function posts_by_slug( array $links ): array {
		$slugs = array();

		foreach ( $links as $link ) {
			if ( 0 === $link->post_id_hint() ) {
				$path = $this->below_home( $link->lookup_path() );

				if ( '' !== $path ) {
					$slug                         = $this->last_segment( $path );
					$slugs[ $slug ]               = true;
					$slugs[ $slug . '__trashed' ] = true;
				}
			}
		}

		if ( array() === $slugs ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => array_merge( $this->support->post_types(), array( 'attachment' ) ),
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'post_name__in'          => array_slice( array_keys( $slugs ), 0, self::MAX_SLUGS ),
				'posts_per_page'         => self::MAX_SLUGS,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
				'lazy_load_term_meta'    => false,
			)
		);

		$found = array();

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$found[ (string) $post->post_name ][] = $post;
			}
		}

		return $found;
	}

	/**
	 * The path of a published post's permalink, below the home path, in lookup form.
	 *
	 * @param WP_Post $post The post.
	 */
	private function permalink_path( WP_Post $post ): string {
		$class = LinkClassifier::classify( (string) get_permalink( $post ), '', home_url() );

		return $this->below_home( $class->lookup_path() );
	}

	/**
	 * A lookup path without the path of the site address (a site in a sub-directory).
	 *
	 * @param string $path A lookup path.
	 */
	private function below_home( string $path ): string {
		$home = trim( mb_strtolower( rawurldecode( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ), 'UTF-8' ), '/' );

		if ( '' === $home ) {
			return $path;
		}

		if ( $path === $home ) {
			return '';
		}

		return str_starts_with( $path, $home . '/' ) ? substr( $path, strlen( $home ) + 1 ) : $path;
	}

	/**
	 * The last segment of a path.
	 *
	 * @param string $path A lookup path.
	 */
	private function last_segment( string $path ): string {
		$position = strrpos( $path, '/' );

		return false === $position ? $path : substr( $path, $position + 1 );
	}
}
