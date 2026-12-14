<?php
/**
 * Decides which address, if any, an object of the site may be sent to Google under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\Shape;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use Throwable;
use WP_Post;
use WP_Term;

/**
 * The one judge of "may this object be sent to Google". An object is a post, a term or a configured address (an address an administrator entitled on purpose). It is judged by plain facts
 * of WordPress, never by a request to the address: a post has to be public for an anonymous visitor by the shared facts of ObjectFacts (published, or a bbPress topic with a confirmed public closed status; without a
 * password; not of a private or hidden forum, of a forum under one, or of a BuddyPress group that is not public; what cannot be proven is refused), of a viewable post type that is not an attachment; a term has to be of a taxonomy that is
 * public; the site must not ask search engines to stay away (the "discourage" setting), and its home address has to be a public address itself (UrlPolicy: a local, a development or an
 * IP address site fails there by design, there is no exemption). The address is the permalink WordPress gives, judged by UrlPolicy (public host, no port, no secret-like path or query) and it
 * must lie on this very site (the same scheme and host as the home address, below its path) and must not be a place of WordPress itself: the administration, the login and the API are never sent, at
 * the places this installation really serves them (a core folder of its own, a home address under a folder, a changed REST prefix), not only at the fixed places of a plain one. A configured address is judged the same way
 * and has to lie on this site as well.
 *
 * It judges again at every outward step, because a post can be unpublished, protected, moved or deleted after it was queued. The title or name is for a screen only: a cleaned, cut text, never
 * a value of a filter that could run code. Nothing here sends anything or asks another server.
 */
final class Targets {

	/**
	 * The fixed words of a refusal that are not the words of UrlPolicy.
	 */
	public const NOT_FOUND    = 'not_found';
	public const NOT_PUBLIC   = 'not_public';
	public const UNSUPPORTED  = 'unsupported';
	public const SITE_PRIVATE = 'site_private';
	public const HOME         = 'home_not_public';
	public const OUTSIDE_SITE = 'outside_site';
	public const NO_URL       = 'no_url';

	/**
	 * Creates the judge.
	 *
	 * @param Closure      $home        Returns the configured home address (a text).
	 * @param Closure      $site_public Returns whether the site lets search engines in (the visibility setting).
	 * @param Closure|null $places      Returns the addresses of the places WordPress serves for itself on this installation (a list of text); the addresses WordPress builds (admin_url(), wp_login_url(), rest_url() and the
	 *                                  files of the core folder) when none is given.
	 */
	public function __construct(
		private readonly Closure $home,
		private readonly Closure $site_public,
		private readonly ?Closure $places = null,
	) {
	}

	/**
	 * The judged home address.
	 *
	 * @return array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string}
	 */
	public function home(): array {
		$home = ( $this->home )();

		return UrlPolicy::inspect( is_string( $home ) ? $home : '' );
	}

	/**
	 * The addresses of the places WordPress serves for itself on this installation: the administration, the login, the REST API and the endpoints of XML-RPC and of the cron, at the places the installation
	 * really has them (WordPress in a folder of its own, a home address under a folder, a REST prefix another plugin changed). They are asked of WordPress, never written as constants, and they are what
	 * an address of this site is compared with so that none of them is ever sent to another service (UrlPolicy::is_internal()).
	 *
	 * @return list<string>
	 */
	public function places(): array {
		$given = null === $this->places ? array(
			admin_url(),
			wp_login_url(),
			rest_url(),
			site_url( 'xmlrpc.php' ),
			site_url( 'wp-cron.php' ),
			site_url( 'wp-config.php' ),
		) : ( $this->places )();

		return is_array( $given ) ? array_values( array_filter( $given, 'is_string' ) ) : array();
	}

	/**
	 * Judges an object.
	 *
	 * @param string   $kind     "post", "term" or "url".
	 * @param int      $id       The ID of the post or term, or of the configured address.
	 * @param Settings $settings The settings (they hold the configured addresses).
	 * @return array{ok: bool, reason: string, url: string, label: string, parts: array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string}|null} The normalized address and its parts when ok, otherwise the fixed word of the refusal. The label is for a screen.
	 */
	public function resolve( string $kind, int $id, Settings $settings ): array {
		if ( ! in_array( $kind, Results::KINDS, true ) || $id < 1 ) {
			return self::no( self::NOT_FOUND );
		}

		$home = $this->home();

		if ( ! $home['ok'] ) {
			return self::no( self::HOME );
		}

		if ( true !== ( $this->site_public )() ) {
			return self::no( self::SITE_PRIVATE );
		}

		$found = match ( $kind ) {
			'post' => $this->post( $id ),
			'term' => $this->term( $id ),
			default => $this->configured( $id, $settings ),
		};

		if ( '' !== $found['reason'] ) {
			return self::no( $found['reason'] );
		}

		$parts = UrlPolicy::inspect( $found['url'] );

		if ( ! $parts['ok'] ) {
			return self::no( $parts['reason'] );
		}

		// A place of WordPress itself (the administration, the login, the API), wherever this installation keeps it, is refused with the word of the policy for a path it keeps out. A configured address is
		// no post or term, so nothing else vouches for it: it is judged here again at every outward step.
		$places = $this->places();

		if ( UrlPolicy::is_internal( $parts, $home, $places ) ) {
			return self::no( UrlPolicy::PATH );
		}

		if ( ! UrlPolicy::on_site( $parts, $home, $places ) ) {
			return self::no( self::OUTSIDE_SITE );
		}

		return array(
			'ok'     => true,
			'reason' => '',
			'url'    => $parts['url'],
			'label'  => $found['label'],
			'parts'  => $parts,
		);
	}

	/**
	 * The title of an object for a screen (a cleaned, cut text), empty when it is gone. For a post it is also empty whenever the post is not public for an anonymous visitor (the
	 * facts of post()): the title of a restricted post is never given.
	 *
	 * @param string   $kind     "post", "term" or "url".
	 * @param int      $id       The ID.
	 * @param Settings $settings The settings.
	 */
	public function label( string $kind, int $id, Settings $settings ): string {
		return match ( $kind ) {
			'post' => $this->post( $id )['label'],
			'term' => $this->term( $id )['label'],
			default => $this->configured( $id, $settings )['label'],
		};
	}

	/**
	 * A post that an anonymous visitor may read: public by the shared facts of ObjectFacts (published, or a bbPress topic whose closed status is a confirmed public
	 * publication; no password; not of a private or hidden forum, of an ancestor of it or of a group that is not public), a viewable type that is not an attachment.
	 * Whatever is restricted or cannot be proven, a failure included, is refused with no address and no title: neither is read before the facts say it may be, and an attachment
	 * (unsupported) gives no title either. The permalink is built by WordPress and may run filters of other plugins, so the same facts and type check are asked once more on the very same
	 * post after the address exists and before an address or a title is returned: a forum, group, status or password that changed during the building refuses cleanly. The post is not
	 * loaded again and nothing loops. The permissions of the current user never count. The stored status is not rewritten and nothing is kept between two calls. The facts are the
	 * reads of ObjectFacts: for a bbPress post they ask WordPress and the plugins for other posts, post meta and BuddyPress groups, twice per call; no promise of a number of queries is made.
	 *
	 * @param int $id The post ID.
	 * @return array{reason: string, url: string, label: string}
	 */
	private function post( int $id ): array {
		try {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post ) {
				return self::found( self::NOT_FOUND, '', '' );
			}

			if ( 'attachment' === $post->post_type ) {
				return self::found( self::UNSUPPORTED, '', '' );
			}

			if ( ! self::readable( $post ) ) {
				return self::found( self::NOT_PUBLIC, '', '' );
			}

			$link = get_permalink( $post );

			if ( ! self::readable( $post ) ) {
				return self::found( self::NOT_PUBLIC, '', '' );
			}

			$label = Shape::clean( $post->post_title, 80 );

			return is_string( $link ) && '' !== $link ? self::found( '', $link, $label ) : self::found( self::NO_URL, '', $label );
		} catch ( Throwable ) {
			// The text of a failure is never passed on.
			return self::found( self::NOT_PUBLIC, '', '' );
		}
	}

	/**
	 * Whether a post is public for an anonymous visitor now, by the shared facts: not restricted (status, password, bbPress forum chain and BuddyPress groups), a status that is "publish"
	 * or the confirmed public publication of a closed bbPress topic, and a viewable post type. Anything else is no proof. May throw; the caller refuses on a throwable.
	 * It reads the live state of the post and of the plugins that restrict it each time, and the permalink filters that run between two asks can change it, so it is impure: the second check of post() is a real one.
	 *
	 * @phpstan-impure
	 *
	 * @param WP_Post $post The post.
	 */
	private static function readable( WP_Post $post ): bool {
		$facts = ObjectFacts::facts( $post );

		return false === $facts['restricted'] && ( 'publish' === $facts['status'] || true === $facts['publication'] ) && is_post_type_viewable( $post->post_type );
	}

	/**
	 * A term of a public taxonomy.
	 *
	 * @param int $id The term ID.
	 * @return array{reason: string, url: string, label: string}
	 */
	private function term( int $id ): array {
		$term = get_term( $id );

		if ( ! $term instanceof WP_Term ) {
			return self::found( self::NOT_FOUND, '', '' );
		}

		$label    = Shape::clean( $term->name, 80 );
		$taxonomy = get_taxonomy( $term->taxonomy );

		if ( false === $taxonomy || true !== $taxonomy->public || true !== $taxonomy->publicly_queryable ) {
			return self::found( self::NOT_PUBLIC, '', $label );
		}

		$link = get_term_link( $term );

		return is_string( $link ) && '' !== $link ? self::found( '', $link, $label ) : self::found( self::NO_URL, '', $label );
	}

	/**
	 * A configured address.
	 *
	 * @param int      $id       The ID of the configured address.
	 * @param Settings $settings The settings.
	 * @return array{reason: string, url: string, label: string}
	 */
	private function configured( int $id, Settings $settings ): array {
		$entry = $settings->url( $id );

		return null === $entry ? self::found( self::NOT_FOUND, '', '' ) : self::found( '', $entry['url'], Shape::clean( $entry['url'], 80 ) );
	}

	/**
	 * What one kind of object gave.
	 *
	 * @param string $reason The fixed word of a refusal, empty when there is none.
	 * @param string $url    The address as WordPress gave it.
	 * @param string $label  The cleaned title or name.
	 * @return array{reason: string, url: string, label: string}
	 */
	private static function found( string $reason, string $url, string $label ): array {
		return array(
			'reason' => $reason,
			'url'    => $url,
			'label'  => $label,
		);
	}

	/**
	 * A refusal.
	 *
	 * @param string $reason The fixed word.
	 * @return array{ok: bool, reason: string, url: string, label: string, parts: null}
	 */
	private static function no( string $reason ): array {
		return array(
			'ok'     => false,
			'reason' => $reason,
			'url'    => '',
			'label'  => '',
			'parts'  => null,
		);
	}
}
