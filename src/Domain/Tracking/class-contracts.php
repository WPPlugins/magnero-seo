<?php
/**
 * What this build knows about stopping each provider.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The one table that says, for every provider, whether the product can honour a withdrawn consent with a stop that the provider itself documents. It is the only place that answers "can this provider be switched on":
 * the settings, the preview, the status of the administrator and the bootstrap of the page all ask it, and the browser script holds the same word and refuses a provider whose word it does not know.
 *
 *  - READY: the provider documents a stop that the browser script makes when consent is withdrawn (or is no longer an explicit allow) while the provider code is loading or running, and no provider code is requested
 *    before consent. The word in stop() names that call (the script has a handler for exactly the words below and nothing else).
 *  - UNSUPPORTED_STOP: no stop that stops an already running instance and prevents its further requests is established. The provider cannot be switched on: removing its script tag does not stop code that already runs, and
 *    a request that was sent cannot be recalled. This is a specific state the screens show, never "complete" and never a hidden failure.
 *
 * Evidence (evidence()): "documented_untested" says the stop is named by the provider's primary documentation (read on 13 October 2026 by the coordinator, from the pages named below) and has NOT been run in a browser against the
 * real provider script; "none" says no reliable stop guarantee was found. The documents, as read:
 *  - GA4 (developers.google.com/tag-platform/security/guides/privacy, "Turn off Google Analytics"): with window["ga-disable-<MEASUREMENT ID>"] set to true the tag "will first check if this property is set" before it writes a cookie
 *    or sends. The same guide also tells to set it before the first gtag call. A consent update to "denied" alone is NOT a network stop (cookieless pings can continue). The guide does not say an already sent request is
 *    cancelled, nor that every command that is already queued is dropped, and this product claims neither: it queues nothing before a consent and sets the flag at once when consent ends.
 *  - Matomo (developer.matomo.org/api-reference/tracking-javascript, "Managing Consent"): requireConsent keeps the tracker from sending and from writing cookies until consent is given; setConsentGiven gives it for the page
 *    view; forgetConsentGiven removes the one-time AND the remembered consent so that "the user will have to consent again in order to be tracked" (hasConsent is false after it); deleteCookies deletes the tracker's own
 *    cookies. requireCookieConsent still sends requests and is never used, and rememberConsentGiven (which writes a cookie of Matomo's own) is never called.
 *  - Clarity (learn.microsoft.com/clarity/setup-and-installation/clarity-consent-api-v2): a denial restarts a limited tracking without consent, and the older consent(false) wording of the same documentation contradicts it.
 *    No reliable guarantee of a stop with no further request was found, so Clarity stays UNSUPPORTED_STOP and its code is never loaded.
 *  - AdSense (support.google.com/adsense/answer/9042142, read on 19 November 2026): (adsbygoogle = window.adsbygoogle || []).pauseAdRequests = 1 "will pause ad requests", and the page documents
 *    requestNonPersonalizedAds = 1 for non-personalized requests. The script is asked for only after a consent, requests non-personalized ads (set before the script runs), and pauses its ad requests when consent ends.
 *    An ad that was already drawn stays on the page, and a request that was sent cannot be recalled; neither is claimed.
 *  - Google Ads (developers.google.com/tag-platform/security/guides/consent, read on 19 November 2026): Google documents consent mode only: an update to "denied" applies to a change from granted to denied, and with
 *    ad_storage denied "new cookies won't be set for advertising purposes"; ads_data_redaction redacts click identifiers. The page does NOT say that the tag stops sending, so the evidence is "documented_partial": the
 *    product loads the tag only after a consent (basic consent mode, nothing is requested before it), denies every storage of the tag when consent ends and expires the exact cookies the tag is known to write, and does
 *    not claim that no further request leaves the page (cookieless pings may), nor that a request that was sent is recalled.
 * If a later reading or a browser run contradicts an entry, this file is the one place to change (a READY provider becomes UNSUPPORTED_STOP; nothing else in the family names a provider's stop).
 */
final class Contracts {

	/**
	 * The provider has a stop that the script can make.
	 */
	public const READY = 'ready';

	/**
	 * No stop of a running instance is established.
	 */
	public const UNSUPPORTED_STOP = 'unsupported_stop';

	/**
	 * The words of evidence().
	 */
	public const DOCUMENTED_UNTESTED = 'documented_untested';
	public const DOCUMENTED_PARTIAL  = 'documented_partial';
	public const NONE                = 'none';

	/**
	 * The stop words.
	 *
	 * GA4: the documented opt-out flag of the measurement identifier is set (window["ga-disable-<id>"] = true), a consent update that denies every storage is sent and the exact cookies the script itself created are
	 * expired. Matomo: forgetConsentGiven and deleteCookies are pushed to the tracker (it was started with requireConsent and setConsentGiven; the call that remembers a consent in a cookie of Matomo's own is never made).
	 */
	public const STOP_GA4_FLAG      = 'ga_disable_flag';
	public const STOP_MATOMO_FORGET = 'forget_consent_given';

	/**
	 * AdSense: the ad requests of the page are paused (adsbygoogle.pauseAdRequests = 1) and the exact cookies the script wrote are expired. Google Ads: a consent update that denies every storage of the tag is sent for the
	 * part that is no longer allowed (all of it when no other Google tag of the page is running), the click identifiers are redacted and the exact cookies the tag wrote are expired.
	 */
	public const STOP_ADSENSE_PAUSE = 'adsense_pause_requests';
	public const STOP_GADS_CONSENT  = 'gtag_consent_denied';

	/**
	 * The table: the state, the stop word and the evidence of each provider.
	 */
	private const TABLE = array(
		Provider::GA4     => array(
			'state'    => self::READY,
			'stop'     => self::STOP_GA4_FLAG,
			'evidence' => self::DOCUMENTED_UNTESTED,
		),
		Provider::MATOMO  => array(
			'state'    => self::READY,
			'stop'     => self::STOP_MATOMO_FORGET,
			'evidence' => self::DOCUMENTED_UNTESTED,
		),
		Provider::CLARITY => array(
			'state'    => self::UNSUPPORTED_STOP,
			'stop'     => '',
			'evidence' => self::NONE,
		),
		Provider::ADSENSE => array(
			'state'    => self::READY,
			'stop'     => self::STOP_ADSENSE_PAUSE,
			'evidence' => self::DOCUMENTED_UNTESTED,
		),
		Provider::GADS    => array(
			'state'    => self::READY,
			'stop'     => self::STOP_GADS_CONSENT,
			'evidence' => self::DOCUMENTED_PARTIAL,
		),
	);

	/**
	 * The state of a provider: READY, or UNSUPPORTED_STOP (also for an id that is not a provider).
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function state( string $provider ): string {
		return self::TABLE[ $provider ]['state'] ?? self::UNSUPPORTED_STOP;
	}

	/**
	 * Whether a provider can be switched on.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function ready( string $provider ): bool {
		return self::READY === self::state( $provider );
	}

	/**
	 * The stop word of a provider, an empty text for one that has none.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function stop( string $provider ): string {
		return self::TABLE[ $provider ]['stop'] ?? '';
	}

	/**
	 * What the stop of the provider rests on: DOCUMENTED_UNTESTED, DOCUMENTED_PARTIAL or NONE (see the class comment).
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function evidence( string $provider ): string {
		return self::TABLE[ $provider ]['evidence'] ?? self::NONE;
	}
}
