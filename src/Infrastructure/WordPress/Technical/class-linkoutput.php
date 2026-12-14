<?php
/**
 * The target and rel of the links in the text of a post, as the owner chose them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\LinkPolicy;
use MagneroSEO\Domain\Technical\TechnicalSettings;
use WP_HTML_Tag_Processor;

/**
 * Gives the links of a text (the filter "the_content", after the shortcodes, the image text of MediaOutput and the links the link editor adds) what the links group of the settings asks for, at the
 * moment the page is built: target="_blank" with noopener for an external link without a target of its own, nofollow for an external link, sponsored for a link of the site under one of the path
 * prefixes. The rules are LinkPolicy's (see there what is internal, external, excluded and what is left alone). Nothing is stored: no post, block or meta row is written and nothing is requested, so
 * switching it off puts every page back exactly as it was. It is off by default; with the module off, or none of the three choices on (the excluded hosts alone change nothing), nothing is hooked.
 *
 * The text is read with the HTML reader of WordPress (WP_HTML_Tag_Processor), never with a regular expression: only the target and rel attributes of an <a> tag are set, a rel the author wrote is kept
 * and only the words it lacks are added after it, a target the author wrote is never changed, and everything else is returned byte for byte. The values are set through the reader, which escapes them.
 *
 * It runs only on an ordinary page of the front end that Magnero SEO owns the head of (FrontGate): not in the admin, a feed, a preview, an embed, a REST, AJAX or cron call or a command line run,
 * and not where another full SEO plugin owns the front end. The host of the site is the host of home_url(), read once for the request; when it can not be read nothing is changed.
 *
 * Bounds: a text over Limits::CONTENT_BYTES, with more than Limits::LINKS_PER_CONTENT links, or that the reader stopped in (markup it could not finish reading) is returned exactly as it came, with the
 * reason kept as a diagnostic (links_content_too_large, too_many_links, links_incomplete_markup, links_home_unknown); a text is never half changed.
 *
 * What is NOT covered, and is said so: links outside the text of a post (menus, widgets that do not use "the_content", the theme, comments, the excerpt that a theme prints from its own field), an
 * <area> tag, a path relative to the page (its base is not known to a filter of the text), and a host written in other letters than its ASCII form.
 */
final class LinkOutput {

	/**
	 * The priority on "the_content": after the shortcodes (11), the image text (14) and the links the link editor adds (20).
	 */
	private const PRIORITY = 25;

	/**
	 * The diagnostics of this request, a fixed word each, at most Limits::DIAGNOSTICS.
	 *
	 * @var list<string>
	 */
	private array $diagnostics = array();

	/**
	 * The host and the port of the site, read once; false when they can not be read, null before the first read.
	 *
	 * @var array{host: string, port: int}|false|null
	 */
	private array|false|null $home = null;

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore $store The settings of the module.
	 * @param FrontGate     $gate  The gate of the front end.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly FrontGate $gate,
	) {
	}

	/**
	 * Hooks the filter, only when the module is on and one of the choices of the links group changes something.
	 */
	public function register(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ! $settings->links_active() ) {
			return;
		}

		add_filter( 'the_content', array( $this, 'content' ), self::PRIORITY );
	}

	/**
	 * The diagnostics of this request (see the class comment).
	 *
	 * @return list<string>
	 */
	public function diagnostics(): array {
		return $this->diagnostics;
	}

	/**
	 * Gives the links of a text what the settings ask for.
	 *
	 * @param mixed $content The text (HTML).
	 */
	public function content( mixed $content ): mixed {
		$settings = $this->settings();

		if ( null === $settings || ! is_string( $content ) || '' === $content || false === stripos( $content, '<a' ) ) {
			return $content;
		}

		$home = $this->home();

		if ( null === $home ) {
			$this->note( 'links_home_unknown' );

			return $content;
		}

		return $this->rewrite( $content, $settings, $home['host'], $home['port'] )['html'];
	}

	/**
	 * The text with the target and rel of its links set, and the diagnostic when it was left as it is.
	 *
	 * @param string            $content   The text (HTML).
	 * @param TechnicalSettings $settings  The settings.
	 * @param string            $home_host The host of the site, in lower case, without a trailing dot.
	 * @param int               $home_port The port of the site.
	 * @return array{html: string, diagnostic: string|null} The text (the very same string when nothing was changed or a bound was met) and the fixed word of the bound that was met, null for none.
	 */
	public function rewrite( string $content, TechnicalSettings $settings, string $home_host, int $home_port ): array {
		if ( strlen( $content ) > Limits::CONTENT_BYTES ) {
			return $this->unchanged( $content, 'links_content_too_large' );
		}

		$new_tab   = $settings->links_new_tab();
		$nofollow  = $settings->links_nofollow();
		$prefixes  = $settings->sponsored_prefixes();
		$excluded  = $settings->excluded_hosts();
		$processor = new WP_HTML_Tag_Processor( $content );
		$links     = 0;
		$changed   = false;

		// The changes are kept by the reader and only written into the text by get_updated_html(), so a bound met on the way returns the text exactly as it came.
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			++$links;

			if ( $links > Limits::LINKS_PER_CONTENT ) {
				return $this->unchanged( $content, 'too_many_links' );
			}

			$rel      = $processor->get_attribute( 'rel' );
			$decision = LinkPolicy::decide( $processor->get_attribute( 'href' ), $processor->get_attribute( 'target' ), $rel, $home_host, $home_port, $new_tab, $nofollow, $prefixes, $excluded );

			if ( null === $decision ) {
				continue;
			}

			if ( null !== $decision['target'] ) {
				$processor->set_attribute( 'target', $decision['target'] );

				$changed = true;
			}

			if ( $decision['rel'] !== $rel ) {
				$processor->set_attribute( 'rel', $decision['rel'] );

				$changed = true;
			}
		}

		if ( $processor->paused_at_incomplete_token() ) {
			return $this->unchanged( $content, 'links_incomplete_markup' );
		}

		return array(
			'html'       => $changed ? $processor->get_updated_html() : $content,
			'diagnostic' => null,
		);
	}

	/**
	 * The settings, when this request is an ordinary page of the front end that Magnero SEO owns the head of and the module is on with a choice of the links group; null otherwise.
	 */
	private function settings(): ?TechnicalSettings {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ! $settings->links_active() || ! $this->gate->html_page() ) {
			return null;
		}

		return $settings;
	}

	/**
	 * The host (in lower case, without a trailing dot) and the port (the default of the scheme when none is written) of home_url(), read once for the request; null when it is not an http or https
	 * address with a host.
	 *
	 * @return array{host: string, port: int}|null
	 */
	private function home(): ?array {
		if ( null === $this->home ) {
			$parts      = wp_parse_url( home_url( '/' ) );
			$scheme     = is_array( $parts ) && isset( $parts['scheme'] ) && is_string( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
			$host       = is_array( $parts ) && isset( $parts['host'] ) && is_string( $parts['host'] ) ? rtrim( strtolower( $parts['host'] ), '.' ) : '';
			$this->home = '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ? false : array(
				'host' => $host,
				'port' => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			);
		}

		return false === $this->home ? null : $this->home;
	}

	/**
	 * Keeps a diagnostic of this request, once.
	 *
	 * @param string $word The fixed word.
	 */
	private function note( string $word ): void {
		if ( count( $this->diagnostics ) < Limits::DIAGNOSTICS && ! in_array( $word, $this->diagnostics, true ) ) {
			$this->diagnostics[] = $word;
		}
	}

	/**
	 * Keeps a diagnostic of this request and answers the text as it came.
	 *
	 * @param string $content The text.
	 * @param string $word    The fixed word of the bound.
	 * @return array{html: string, diagnostic: string}
	 */
	private function unchanged( string $content, string $word ): array {
		$this->note( $word );

		return array(
			'html'       => $content,
			'diagnostic' => $word,
		);
	}
}
