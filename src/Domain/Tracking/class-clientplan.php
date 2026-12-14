<?php
/**
 * The closed bootstrap a page carries for the script of the browser.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The only thing the server tells a visitor's browser about the measurement, as plain data: the consent source and the consent types it may report, and for each provider that may run (Settings::active()) its id, its typed
 * target, its consent category, the name of its service in the consent source (empty for none), the word of its stop call and the exact cookies it creates. It is the same for every visitor and every request, so a page
 * that carries it can sit in any cache, and it holds NO visitor fact: no grant, no decision, no cookie value, no identifier of a person. The cookie prefix of the consent source is not in it either: the consent API
 * gives its own page the prefix it really uses, and the browser script reads it there, never from a setting and never from a default. The consent is read in the browser, from the consent source, after the page was delivered.
 *
 * It names the script a provider is loaded from (src) so that the screens show exactly what will be asked for after a consent; the script of the browser builds the same address itself and refuses a provider whose
 * address differs. What it never contains: markup, a script text, a header, a pixel address or a preconnect hint (nothing in the page asks any provider for anything before a consent), and no provider that cannot stop
 * (Contracts).
 */
final class ClientPlan {

	/**
	 * The version of the bootstrap.
	 */
	public const VERSION = 1;

	/**
	 * The consent types the source may report; any other word, or none, is no consent.
	 */
	public const TYPES = array( 'optin', 'optout' );

	/**
	 * The bootstrap of a site, or null when no provider may run (the page then carries nothing at all).
	 *
	 * @param Settings $settings The settings.
	 * @return array<string, mixed>|null
	 */
	public static function of( Settings $settings ): ?array {
		$entries = array();

		foreach ( $settings->active() as $part ) {
			$entries[] = array(
				'id'       => $part->provider(),
				'target'   => $part->target(),
				'site'     => $part->site(),
				'category' => $part->category(),
				'service'  => $part->service(),
				'stop'     => Contracts::stop( $part->provider() ),
				'src'      => self::script( $part->provider(), $part->target() ),
				'cookies'  => Cleanup::cookies( $part->provider(), $part->target() ),
			);
		}

		if ( array() === $entries ) {
			return null;
		}

		return array(
			'v'         => self::VERSION,
			'consent'   => array(
				'source' => Settings::SOURCE,
				'types'  => self::TYPES,
			),
			'providers' => $entries,
			'poll'      => Limits::POLL_MS,
			'load'      => Limits::LOAD_MS,
		);
	}

	/**
	 * The address a provider's script is loaded from after a consent, an empty text for a provider with none.
	 *
	 * @param string $provider The id of the provider.
	 * @param string $target   The canonical target.
	 */
	public static function script( string $provider, string $target ): string {
		return match ( $provider ) {
			Provider::GA4 => 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $target ),
			Provider::MATOMO => $target . '/matomo.js',
			Provider::ADSENSE => 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . rawurlencode( $target ),
			Provider::GADS => 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $target ),
			default => '',
		};
	}
}
