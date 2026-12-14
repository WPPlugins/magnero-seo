<?php
/**
 * What happens to the page of a media attachment.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\AttachmentPolicy;
use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;
use WP_Query;

/**
 * Applies the attachment page policy (AttachmentPolicy) to the page WordPress shows for a media file. It is off by default; with the policy "off" (or the module off) nothing is hooked.
 *
 * Only a front end read of such a page is touched (the shared gate: an ordinary HTML page whose head Magnero SEO owns; GET or HEAD only, never a request that changes something, never
 * the admin, a REST call or a feed). Then, by the policy:
 *
 *  - REDIRECT: the page is sent with a 301 to the page of the parent of the attachment, and only that. The parent is followed through attachments of attachments for at most
 *    Limits::PARENT_HOPS steps and never twice (a cycle ends the search), and it has to be readable by anybody: published, without a password, of a type that can be viewed, on a site that is
 *    public. Its address is decided by the shared indexing policy (Indexing::decide(), the one the head asks): the address it declares for itself, which is its own address unless it has a
 *    custom canonical, and only an address on THIS site is ever a destination: the same origin as the home address (the same scheme, host and port, no user information), so an address on another
 *    port, another scheme or another host, or with credentials, never is (a canonical that points away falls back to the parent's own address, and failing that to none). There is never a redirect to a
 *    draft, a private or a protected post, to a page that is the page itself, to the file of the attachment or to anything outside the site. When WordPress does not send the redirect
 *    (wp_safe_redirect() answers false), the request does not end: the choice for "no destination" decides instead;
 *  - when there is no destination, the fallback the owner chose decides: keep the page and make it noindex (the default; its canonical link goes with it, as with every noindex page of the
 *    head), or answer 404;
 *  - NOINDEX: the page stays and is asked not to be indexed.
 * The noindex is one more directive in the one wp_robots tag (it adds, it removes nothing of any other code). WordPress itself may already send an attachment page to its file (the setting
 * that turns attachment pages off): that happens at the same hook with a later priority and is not touched; this runs first, so an owner who chose a policy gets it. The sitemap
 * never lists attachments (the sources of the sitemap leave the type out); that is a rule of the sitemap and is not changed here.
 */
final class AttachmentPages {

	/**
	 * The priorities: the redirect before the one of core and of the other redirects (10), the robots directive after the one of the head and of the advanced directives (110).
	 */
	public const REDIRECT_PRIORITY = 2;

	public const ROBOTS_PRIORITY = 112;

	/**
	 * Whether the page of this request was asked not to be indexed.
	 *
	 * @var bool
	 */
	private bool $noindex = false;

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore      $store     The settings of the module.
	 * @param FrontGate          $gate      The gate of the front end.
	 * @param SettingsRepository $settings  The site settings (the shared indexing policy reads them).
	 * @param MetaRepository     $post_meta The SEO documents of posts (the shared indexing policy reads the one of the parent).
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly FrontGate $gate,
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
	) {
	}

	/**
	 * Hooks the redirect and the robots directive, only when the module is on and the policy is not "off".
	 */
	public function register(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || AttachmentPolicy::OFF === $settings->attachment_policy() ) {
			return;
		}

		add_action( 'template_redirect', array( $this, 'handle' ), self::REDIRECT_PRIORITY );
		add_filter( 'wp_robots', array( $this, 'robots' ), self::ROBOTS_PRIORITY );
	}

	/**
	 * Applies the policy to the page that is about to be shown.
	 */
	public function handle(): void {
		global $wp_query;

		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || AttachmentPolicy::OFF === $settings->attachment_policy() || ! $wp_query instanceof WP_Query ) {
			return;
		}

		if ( ! $this->gate->html_page() || ! $this->gate->read_request() || ! is_attachment() ) {
			return;
		}

		$attachment = get_queried_object();

		if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
			return;
		}

		$policy      = $settings->attachment_policy();
		$destination = AttachmentPolicy::REDIRECT === $policy ? $this->destination( $attachment ) : null;
		$decision    = AttachmentPolicy::decide(
			$policy,
			$settings->attachment_fallback(),
			$destination,
			(string) get_permalink( $attachment ),
			(string) wp_get_attachment_url( (int) $attachment->ID )
		);

		if ( AttachmentPolicy::ACTION_REDIRECT === $decision['action'] && null !== $decision['url'] ) {
			// wp_safe_redirect() answers false when it did not send the redirect (a filter, an address it does not allow): the request must not end with an empty answer then, so the
			// choice for "no destination" decides instead, as if there had been none.
			if ( wp_safe_redirect( $decision['url'], 301, 'Magnero SEO' ) ) {
				exit;
			}

			$decision = AttachmentPolicy::decide( $policy, $settings->attachment_fallback(), null, (string) get_permalink( $attachment ), (string) wp_get_attachment_url( (int) $attachment->ID ) );
		}

		if ( AttachmentPolicy::ACTION_NOT_FOUND === $decision['action'] ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();

			return;
		}

		$this->noindex = AttachmentPolicy::ACTION_NOINDEX === $decision['action'];
	}

	/**
	 * Adds noindex to the robots directives of the page when the policy asked for it.
	 *
	 * @param mixed $robots Directive map passed through the wp_robots filter.
	 */
	public function robots( mixed $robots ): mixed {
		return $this->noindex && is_array( $robots ) ? Robots::merge( $robots, true, false ) : $robots;
	}

	/**
	 * The address of the page the attachment belongs to, when that page may be a destination: the parent of the attachment (through attachments of attachments, bounded, never twice),
	 * published, without a password, of a viewable type, on a public site, with an address on this site that the shared indexing policy declares. Null for anything else.
	 *
	 * @param WP_Post $attachment The attachment.
	 */
	private function destination( WP_Post $attachment ): ?string {
		$seen      = array( (int) $attachment->ID => true );
		$parent_id = (int) $attachment->post_parent;

		for ( $hops = 0; $parent_id > 0 && $hops <= Limits::PARENT_HOPS; ++$hops ) {
			if ( isset( $seen[ $parent_id ] ) ) {
				return null;
			}

			$seen[ $parent_id ] = true;
			$parent             = get_post( $parent_id );

			if ( ! $parent instanceof WP_Post ) {
				return null;
			}

			if ( 'attachment' !== $parent->post_type ) {
				return $this->parent_url( $parent );
			}

			$parent_id = (int) $parent->post_parent;
		}

		return null;
	}

	/**
	 * The address a parent declares for itself, when everybody may read it and the address is on this site.
	 *
	 * @param WP_Post $parent_post The parent post.
	 */
	private function parent_url( WP_Post $parent_post ): ?string {
		$site_public = (bool) get_option( 'blog_public' );

		if ( ! $site_public || ! is_post_type_viewable( $parent_post->post_type ) ) {
			return null;
		}

		$context = ObjectContexts::policy_post( $parent_post, $site_public );

		if ( $context->is_restricted() ) {
			return null;
		}

		$decision = Indexing::decide( $context, $this->settings->get(), $this->post_meta->get( (int) $parent_post->ID ) );
		$own      = $decision->own_url;

		if ( null === $own ) {
			return null;
		}

		$declared = $decision->url ?? $own;

		if ( self::on_this_site( $declared ) ) {
			return $declared;
		}

		return self::on_this_site( $own ) ? $own : null;
	}

	/**
	 * Whether an address is on this very site: the same ORIGIN as the home address, which is the same scheme, the same host and the same port (the default of the scheme when none is written), with
	 * no user information. An address on another port, another scheme or another host, or one with credentials, is not the site, so it can not be a destination.
	 *
	 * @param string $url The address.
	 */
	private static function on_this_site( string $url ): bool {
		$here = self::origin( home_url() );
		$that = self::origin( $url );

		return null !== $here && $here === $that;
	}

	/**
	 * The origin of an http or https address, "scheme://host:port" in lower case, or null for any other address and for one with user information.
	 *
	 * @param string $url The address.
	 */
	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! isset( $parts['scheme'], $parts['host'] ) || ! is_string( $parts['scheme'] ) || ! is_string( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $parts['host'] ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}
}
