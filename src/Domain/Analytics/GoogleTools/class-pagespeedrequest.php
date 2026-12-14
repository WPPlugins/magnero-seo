<?php
/**
 * One PageSpeed Insights request: an address, a strategy and exactly one category.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * Built only from validated parts. The strategy and the category are the upper case wire words of the v5 discovery document of 7 October 2026 (revision 20261007): MOBILE and
 * DESKTOP, PERFORMANCE, ACCESSIBILITY, BEST_PRACTICES and SEO. The deprecated PWA category and the AGENTIC_BROWSING category are not part of the product, so they are not here. One
 * request asks for exactly ONE category: the HTTP allowlist keeps the duplicate-query protection (a query word may appear once), and separate Lighthouse runs are never presented as one
 * measurement. The answer is narrowed by a fixed "fields" selector (only the few things the typed result reads); the selector, the strategy and the category are all fixed words
 * of this class, and only the address is the caller's (judged by UrlPolicy). The API key is no part of this value: the client adds it to the one request that needs it.
 */
final class PageSpeedRequest {

	/**
	 * The strategies.
	 */
	public const STRATEGIES = array( 'MOBILE', 'DESKTOP' );

	/**
	 * The categories.
	 */
	public const CATEGORIES = array( 'PERFORMANCE', 'ACCESSIBILITY', 'BEST_PRACTICES', 'SEO' );

	/**
	 * The key of each category in the Lighthouse result.
	 */
	public const KEYS = array(
		'PERFORMANCE'    => 'performance',
		'ACCESSIBILITY'  => 'accessibility',
		'BEST_PRACTICES' => 'best-practices',
		'SEO'            => 'seo',
	);

	/**
	 * Longest address of a request, in bytes: the whole request address (with the percent encoding of the address and of the selector) has to stay within what the HTTP allowlist accepts.
	 */
	public const MAX_URL = 1000;

	/**
	 * The performance audits whose figures are kept (the ids of Lighthouse).
	 */
	public const AUDITS = array( 'first-contentful-paint', 'largest-contentful-paint', 'total-blocking-time', 'cumulative-layout-shift', 'speed-index' );

	/**
	 * Creates the request; use of().
	 *
	 * @param string $url      The judged address (the normalized form).
	 * @param string $strategy One of STRATEGIES.
	 * @param string $category One of CATEGORIES.
	 */
	private function __construct(
		public readonly string $url,
		public readonly string $strategy,
		public readonly string $category,
	) {
	}

	/**
	 * Makes a request; null when the address is not one UrlPolicy accepts (in its normal form) or the strategy or the category is not one of the fixed words.
	 *
	 * @param string $url      The address.
	 * @param string $strategy The strategy.
	 * @param string $category The category.
	 */
	public static function of( string $url, string $strategy, string $category ): ?self {
		$judged = UrlPolicy::inspect( $url );

		if ( ! $judged['ok'] || $judged['url'] !== $url || strlen( $url ) > self::MAX_URL || ! in_array( $strategy, self::STRATEGIES, true ) || ! in_array( $category, self::CATEGORIES, true ) ) {
			return null;
		}

		return new self( $url, $strategy, $category );
	}

	/**
	 * The key of the category in the Lighthouse result.
	 */
	public function key(): string {
		return self::KEYS[ $this->category ];
	}

	/**
	 * The query of the request without the API key, in the order it is sent: the words and the values are the only ones the HTTP allowlist lets through.
	 *
	 * @return array<string, string>
	 */
	public function query(): array {
		return array(
			'url'      => $this->url,
			'strategy' => $this->strategy,
			'category' => $this->category,
			'fields'   => $this->fields(),
		);
	}

	/**
	 * The fixed selector of what the answer carries: its identity and time, the captcha word, the field data (kept apart), and from the Lighthouse result the addresses, the version, the
	 * time, the warnings, the runtime error, the form factor, the one category asked for and (for the performance category) the few audits whose figures are kept. No screenshot, no
	 * full audit list, no embedded page and no asset is asked for.
	 */
	public function fields(): string {
		$parts = array(
			'requestedUrl',
			'finalUrl',
			'finalDisplayedUrl',
			'lighthouseVersion',
			'fetchTime',
			'runWarnings',
			'runtimeError',
			'configSettings(formFactor)',
			'categories/' . $this->key() . '(id,score)',
		);

		if ( 'PERFORMANCE' === $this->category ) {
			foreach ( self::AUDITS as $audit ) {
				$parts[] = 'audits/' . $audit . '(score,numericValue,displayValue)';
			}
		}

		return 'id,analysisUTCTimestamp,captchaResult,loadingExperience(id,initial_url,overall_category,origin_fallback,metrics),lighthouseResult(' . implode( ',', $parts ) . ')';
	}
}
