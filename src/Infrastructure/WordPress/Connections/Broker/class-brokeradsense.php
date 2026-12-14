<?php
/**
 * The AdSense earnings of the connected Google account: the report of the screen, asked on purpose and kept on the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use Throwable;

/**
 * The service behind the "AdSense earnings" card of the Analytics screen (docs/implementation/google-broker/CONTRACT.md "AdSense earnings"). It has no HTML, no nonce and no request reading: the admin layer (AdsensePanel)
 * owns those, and every method answers either what is kept or one closed result word, never a message, header, body or token of the broker (the plugin never has a Google token).
 *
 * Two operations and nothing else:
 *
 *   stored( $days )   the last good report of a range (7, 28 or 90 days) as the site kept it, or null. Local only: nothing is asked, nothing is written. This is what showing the screen uses.
 *   refresh( $days )  asks the broker for that range (ONE signed request for the AdSense account this site has mapped; the request names no account) and keeps a good answer (BrokerAdsenseCache). The result word:
 *                     "ok" (fresh and kept), "stale" (the broker answered the last page it had while Google could not be asked: kept, and shown as older), "pending" (the broker is still asking Google: nothing is kept
 *                     and the person asks again later), "no_account" (no AdSense account is chosen for this site), "not_granted" (the Google connection does not hold the AdSense permission, or was consented again
 *                     since the account was chosen), "needs_reconnect", "access_removed" (Google no longer lets this connection read the account), "quota", "unavailable", "not_connected", "forbidden" (the
 *                     person may not read reports now, the module is off or the central source is not chosen), "invalid", "malformed", "auth_expired", "disabled", "blocked", "failed".
 *
 * The right is asked live at each call through the closure the composition gives (the REPORTS permission, the module switch and the central source), and the authority's own policy asks it again when it signs. Nothing
 * here switches a module on, chooses a source or maps an account: the mapping is made in the picker of the connection card (BrokerLinking::map()).
 */
final class BrokerAdsense {

	/**
	 * Creates the service; reads, asks and writes nothing.
	 *
	 * @param BrokerAuthority    $authority The identity of the site.
	 * @param BrokerClient       $client    The signed transport.
	 * @param BrokerAdsenseCache $cache     The site-side cache.
	 * @param Closure|null       $permit    function (): bool, whether the current person may read the AdSense earnings now (the reports right, the module on, the central source); none is closed.
	 * @param Closure|null       $clock     Gives the Unix time; time() when null.
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerAdsenseCache $cache,
		private readonly ?Closure $permit = null,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Whether the card is offered to the current person now: the live right of the closure. Local only.
	 *
	 * @phpstan-impure
	 */
	public function available(): bool {
		try {
			return null !== $this->permit && true === ( $this->permit )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The last good report of a range, or null (not kept, not valid any more, another site's, or the person may not see it). Local only: nothing is asked.
	 *
	 * @param int $days The range in days: one of BrokerAdsenseRequest::RANGES.
	 * @return array{status: string, account: string, currency: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, fetched_at: int, fresh_until: int, start_date: string, end_date: string}|null
	 */
	public function stored( int $days ): ?array {
		if ( ! in_array( $days, BrokerAdsenseRequest::RANGES, true ) || ! $this->available() ) {
			return null;
		}

		try {
			$local = $this->authority->installation();
		} catch ( Throwable ) {
			return null;
		}

		return null === $local ? null : $this->cache->get( $local->installation_id, $days, $this->now() );
	}

	/**
	 * The AdSense publisher ID ("ca-pub-…", the form the tracking provider takes) of the account the last kept report was made for, or null when no report is kept (the site does not know its mapped account until the
	 * broker answered once, and it asks nothing here). Local only. It is a suggestion for the person to accept, never written anywhere by this class.
	 */
	public function publisher_id(): ?string {
		foreach ( BrokerAdsenseRequest::RANGES as $days ) {
			$kept = $this->stored( $days );

			if ( null !== $kept ) {
				return 'ca-' . substr( $kept['account'], strlen( 'accounts/' ) );
			}
		}

		return null;
	}

	/**
	 * Asks the broker for a range and keeps a good answer. The result word is in the description of the class.
	 *
	 * @param int $days The range in days: one of BrokerAdsenseRequest::RANGES.
	 */
	public function refresh( int $days ): string {
		if ( ! $this->available() ) {
			return 'forbidden';
		}

		$now   = $this->now();
		$range = BrokerAdsenseRequest::range( $days, $now );

		if ( null === $range ) {
			return 'invalid';
		}

		try {
			$local = $this->authority->installation();
		} catch ( Throwable ) {
			return 'blocked';
		}

		if ( null === $local ) {
			return 'not_connected';
		}

		$reply = $this->client->adsense_earnings( $local, $range['start_date'], $range['end_date'] );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerAdsenseReader::EARNINGS !== $data->kind ) {
			$word = $reply->is_ok() ? 'malformed' : self::word( $reply );

			if ( in_array( $word, array( 'no_account', 'not_connected' ), true ) ) {
				$this->cache->clear( $local->installation_id );
			}

			return $word;
		}

		$state = $data->get( 'status' );

		if ( BrokerAdsenseReader::PENDING === $state ) {
			return 'pending';
		}

		if ( BrokerAdsenseReader::FAILED === $state ) {
			return self::failure_word( (string) $data->get( 'failure' ) );
		}

		return $this->cache->put( $local->installation_id, $days, $range['start_date'], $range['end_date'], $data->fields, $now ) ? ( BrokerAdsenseReader::STALE === $state ? 'stale' : 'ok' ) : 'blocked';
	}

	/**
	 * The result word of a reply that is not good: the words of this report first, then the table of the connection service.
	 *
	 * @param BrokerReply $reply The reply.
	 */
	public static function word( BrokerReply $reply ): string {
		if ( BrokerReply::CONFLICT === $reply->result && 'mapping_missing' === $reply->code ) {
			return 'no_account';
		}

		if ( BrokerReply::CONFLICT === $reply->result && 'google_not_linked' === $reply->code ) {
			return 'not_connected';
		}

		$word = BrokerLinking::word( $reply );

		// "stale" means "the last report is shown again" here; the connection service uses it for a choice that is out of date, which is nothing a report can be.
		return 'stale' === $word ? 'failed' : $word;
	}

	/**
	 * The result word of a failure code the broker put in a "failed" answer.
	 *
	 * @param string $code The failure code.
	 */
	public static function failure_word( string $code ): string {
		return match ( $code ) {
			'google_needs_reconnect', 'invalid_grant' => 'needs_reconnect',
			'google_connection_unusable', 'access_denied' => 'not_granted',
			'property_access_removed' => 'access_removed',
			'quota_exceeded', 'budget_exhausted' => 'quota',
			'plan_upgrade_required' => 'upgrade_required',
			'provider_unavailable', 'transport_error', 'token_rejected', 'refresh_busy' => 'unavailable',
			'report_query_rejected', 'report_too_large' => 'invalid',
			default => 'failed',
		};
	}

	/**
	 * Unix seconds now.
	 */
	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}
}
