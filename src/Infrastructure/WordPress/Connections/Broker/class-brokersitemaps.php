<?php
/**
 * Sitemap submission to Search Console through the central Google broker: the listing, the submission and the automatic one.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Connections\Result;
use Throwable;

/**
 * The service behind the "Google Search Console" row of the Sitemap screen (docs/implementation/google-broker/CONTRACT.md "Sitemap submission to Search Console"). It has no HTML, no nonce and no request reading: the admin layer
 * (SitemapGooglePanel) owns those, and every method answers a closed result word or a checked list, never a message, header, body or token of the broker (the plugin never has a Google token).
 *
 * What it needs, all from local state before anything is sent (BrokerStore::scope()): the central backend is chosen, the saved status pin is exactly this site's frame and holds a usable Search Console mapping. It signs for the
 * person who is logged in (the authority's policy: the right to manage the connections), so it can only run in a request of such a person, never in a cron event. The broker, not this class, decides what may be submitted: the
 * sitemap index of this site, inside the mapped property.
 *
 * The write permission. Search Console asks for the full "webmasters" scope for a submission. The saved status says whether the account allowed it (services.search_console_write); a connection made before the scope set changed
 * has the read-only scope: it keeps every read feature and the screen says "Reconnect to allow sitemap submission". The broker answers `write_not_granted` for it, which is the word "reconnect" here.
 *
 * Automatic submission (due() / submit( $address, true )): once after the property is mapped and again when the address of the index changes, only while the switch of BrokerSitemapStore is on, the account allowed it and the
 * address differs from the one an automatic submission last reached Search Console with. A failure is not repeated for the same address for six hours. A person who turned the switch off is never submitted for.
 *
 * Nothing of what Search Console says is stored: the listing is read live; the store keeps the switch, the address of the last automatic success and the last result word.
 */
final class BrokerSitemaps {

	/**
	 * Seconds a failed submission of one address is left alone by the automatic one.
	 */
	public const RETRY_AFTER = 21600;

	/**
	 * Creates the service; reads, asks and writes nothing.
	 *
	 * @param BrokerAuthority    $authority The identity and the signing key of the site.
	 * @param BrokerClient       $client    The signed transport.
	 * @param BrokerStore        $store     The explicit backend and the saved status pin.
	 * @param BrokerSitemapStore $record    The switch and the last submission.
	 * @param Closure|null       $permit    function (): bool, whether the current person may manage the connections now; none is closed.
	 * @param Closure|null       $clock     function (): int, Unix seconds (time() when null).
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerStore $store,
		private readonly BrokerSitemapStore $record,
		private readonly ?Closure $permit = null,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Whether the current person may manage the connections now (impure: asks the live role state each time).
	 *
	 * @phpstan-impure
	 */
	public function allowed(): bool {
		try {
			return null !== $this->permit && true === ( $this->permit )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * What the row shows, from local state only (nothing is sent): whether a Search Console property is mapped through the central broker, whether the account allowed a submission (null when the saved status does not
	 * say: a broker of before the scope set), the automatic switch and the last submission. Null when the person may not manage the connections or the record cannot be read.
	 *
	 * @return array{linked: bool, property: string|null, write: bool|null, auto: bool, last: array{address: string, at: int, code: string}|null}|null
	 */
	public function state(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$kept = $this->record->get();

		if ( null === $kept ) {
			return null;
		}

		$target = $this->scope( false );
		$write  = null;

		if ( null !== $target ) {
			$pin   = $this->store->pinned( $target['local'] );
			$given = null === $pin ? null : ( $pin->status->services['search_console_write'] ?? null );
			$write = is_bool( $given ) ? $given : null;
		}

		return array(
			'linked'   => null !== $target,
			'property' => null === $target ? null : $target['binding']->property,
			'write'    => $write,
			'auto'     => $kept['auto'],
			'last'     => $kept['last'],
		);
	}

	/**
	 * What Search Console says about the sitemaps of this site, read live (one signed request).
	 *
	 * @return array{result: string, sitemaps: list<array{path: string, last_submitted: int|null, last_downloaded: int|null, pending: bool, is_index: bool, warnings: int, errors: int}>}
	 */
	public function listing(): array {
		$none = array(
			'result'   => '',
			'sitemaps' => array(),
		);

		if ( ! $this->allowed() ) {
			return array_merge( $none, array( 'result' => 'forbidden' ) );
		}

		$target = $this->scope( true );

		if ( null === $target ) {
			return array_merge( $none, array( 'result' => 'not_connected' ) );
		}

		$reply = $this->client->sitemaps( $target['binding'] );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerSitemapReader::SITEMAPS !== $data->kind ) {
			return array_merge( $none, array( 'result' => $reply->is_ok() ? 'malformed' : self::word( $reply ) ) );
		}

		/**
		 * The checked entries of the reader.
		 *
		 * @var list<array{path: string, last_submitted: int|null, last_downloaded: int|null, pending: bool, is_index: bool, warnings: int, errors: int}> $items
		 */
		$items = (array) $data->get( 'sitemaps' );

		return array(
			'result'   => 'ok',
			'sitemaps' => $items,
		);
	}

	/**
	 * Submits the sitemap index of this site (one signed request) and records the result. The result word: "submitted", "reconnect" (the account did not allow it: connect Google again), "address_refused" (the broker does not
	 * accept the address), and the words of BrokerLinking::word() (forbidden, not_connected, needs_reconnect, not_granted, property_missing, quota, unavailable, google_error, auth_expired, disabled, malformed, stale, blocked, invalid, failed).
	 *
	 * @param string $address   The address of the sitemap index.
	 * @param bool   $automatic Whether the automatic submission asks (it is then also recorded as the address that was reached).
	 */
	public function submit( string $address, bool $automatic = false ): string {
		if ( ! $this->allowed() ) {
			return 'forbidden';
		}

		if ( ! BrokerSitemapRequest::fits( $address ) ) {
			return 'invalid';
		}

		$target = $this->scope( true );

		if ( null === $target ) {
			return 'not_connected';
		}

		$reply = $this->client->submit_sitemap( $target['binding'], $address );
		$data  = $reply->link_data();
		$word  = BrokerSitemapStore::SUBMITTED;

		if ( ! $reply->is_ok() || null === $data || BrokerSitemapReader::SITEMAP_SUBMITTED !== $data->kind ) {
			$word = $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		// The record is a courtesy of the screen (the last result and the address an automatic submission reached): a failed write of it never changes what the person is told about Search Console.
		$this->record->record( $address, $this->now(), $word, $automatic );

		return $word;
	}

	/**
	 * Turns the automatic submission on or off.
	 *
	 * @param bool $auto The switch.
	 * @return string "ok", "forbidden", or the code of a failed write of the record (blocked, stale, failed).
	 */
	public function set_auto( bool $auto ): string {
		if ( ! $this->allowed() ) {
			return 'forbidden';
		}

		$result = $this->record->set_auto( $auto );

		return Result::OK === $result ? 'ok' : $result;
	}

	/**
	 * Whether an automatic submission of this address is due now: the person may manage the connections, the switch is on, a Search Console property is mapped through the central broker, the account allowed a submission (a
	 * saved status that does not say, or says no, is not due), the address is not the one an automatic submission last reached Search Console with, and a failure of this very address was not recent. Local state only.
	 *
	 * @param string $address The address of the sitemap index.
	 */
	public function due( string $address ): bool {
		if ( ! $this->allowed() || ! BrokerSitemapRequest::fits( $address ) ) {
			return false;
		}

		// From the options cache: this runs on every screen of the plugin for a person who manages the connections, and a decision that is a moment late only moves the submission to the next screen.
		$kept = $this->record->get();

		if ( null === $kept || ! $kept['auto'] || $kept['auto_address'] === $address ) {
			return false;
		}

		$last = $kept['last'];

		if ( null !== $last && BrokerSitemapStore::SUBMITTED !== $last['code'] && $last['address'] === $address && $this->now() - $last['at'] < self::RETRY_AFTER ) {
			return false;
		}

		$state = $this->state();

		return null !== $state && $state['linked'] && true === $state['write'];
	}

	/**
	 * The result word of a reply that is not good: the words of BrokerLinking::word() with the three of the sitemap routes (a connection that must be made again for the write permission, an address the broker refuses).
	 *
	 * @param BrokerReply $reply The reply.
	 */
	public static function word( BrokerReply $reply ): string {
		if ( BrokerReply::CONFLICT === $reply->result ) {
			return match ( $reply->code ) {
				'write_not_granted' => 'reconnect',
				'mapping_missing' => 'not_connected',
				default => BrokerLinking::word( $reply ),
			};
		}

		if ( BrokerReply::REJECTED === $reply->result && in_array( $reply->code, array( 'invalid_url', 'url_not_canonical', 'url_outside_site', 'sitemap_not_index', 'url_outside_property' ), true ) ) {
			return 'address_refused';
		}

		return BrokerLinking::word( $reply );
	}

	/**
	 * The local frame and the usable Search Console binding of the saved state, or null: the central backend is chosen and the pin is exactly this site's frame (BrokerStore::scope()).
	 *
	 * @param bool $fresh Whether the store is read from its row (a decision) or from the options cache (a screen).
	 * @return array{local: BrokerInstallation, binding: BrokerBinding}|null
	 */
	private function scope( bool $fresh ): ?array {
		try {
			$local = $this->authority->installation();
		} catch ( Throwable ) {
			return null;
		}

		if ( null === $local ) {
			return null;
		}

		$scope = $this->store->scope( $local, BrokerProvider::GSC, $fresh );

		return null === $scope ? null : array(
			'local'   => $local,
			'binding' => $scope['binding'],
		);
	}

	/**
	 * Unix seconds.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
