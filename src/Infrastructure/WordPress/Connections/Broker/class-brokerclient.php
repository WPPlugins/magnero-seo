<?php
/**
 * The fixed transport to the central Google broker: six signed requests to the one configured API origin, and a strict reading of what comes back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformCrypto;
use Throwable;

/**
 * Sends exactly the requests of BrokerRoute, to the API origin of the operator configuration (PlatformConfig) and to the fixed path of the pinned installation, signed with the key of the site that only the
 * BrokerAuthority can use.
 *
 * Every method is one fixed route of BrokerRoute:
 *
 *   status()    GET  /v1/installations/{uuid}/google/status               signs an empty body
 *   report()      POST /v1/installations/{uuid}/google/reports/{gsc|ga4}    signs the exact JSON bytes of a BrokerReportRequest
 *   inspection()  POST /v1/installations/{uuid}/google/tools/inspections    signs the exact JSON bytes of a BrokerInspectionRequest
 *   watch()       POST /v1/installations/{uuid}/google/tools/watch          signs the exact JSON bytes of a BrokerWatchRequest
 *   observe()     POST /v1/installations/{uuid}/google/tools/operations/read  signs the exact JSON bytes of a BrokerObservationRequest ({"operation_id", "kind"}; read-only, never a start)
 *
 * There is no method that takes a URL, a path, an HTTP method, a header, a query or a free body, and the pairing client (PlatformClient) is not touched or reused: its three fixed POSTs with the "{}" body and its 16 KiB
 * answer limit stay what they are. No query string is ever sent; no redirect is followed; certificates are checked; WordPress' unsafe-URL guard is on (lifted only for the explicit local exception of the
 * configuration, which PlatformConfig honours only on a local or development environment). A request has a finite timeout (BrokerRoute::TIMEOUT) and an answer limit per route (16 KiB for the status, 64 KiB for a tool,
 * 256 KiB for a report); an answer that reaches the limit is refused whole, never cut and read.
 *
 * Construction reads no option and sends nothing: the object holds the configuration, the authority and two seams. Every call goes through these steps, and the first that fails ends it:
 *
 *   1. the configuration is usable, and the pinned identity is the one of the configured API origin;
 *   2. the request is made (a typed request object that can be encoded and fits the body limit of the route), and the authority's CURRENT identity is compared with the pinned one before anything is signed
 *      (a defense in the transport: no identity or another one refuses with identity_unavailable or identity_changed and nothing is signed; the signer still checks on its own);
 *   3. the BrokerAuthority signs, at this moment, the one fixed message of this route for the pinned installation (it may refuse: the caller is not allowed, the site moved, the key was reset or replaced);
 *   4. one request is sent, and the status line, the answer limit, the envelope and every member are read strictly (BrokerReader and the report and tool readers), including the provenance of an outcome against the
 *      pinned binding for all four states and the echo of the query or request;
 *   5. after the answer, the authority is asked again for the current identity: an answer for an installation that is no longer the current one (a release, a move, a reset, another blog frame, another
 *      origin, or a signing key that was reset or replaced under the same installation id, which changes the public key fingerprint of the identity) is discarded as a MISMATCH named identity_changed, and
 *      nothing of it is returned.
 *
 * The result is always a BrokerReply: what happened to the request (a transport or protocol result word and a stable code) is never mixed up with the typed state of a report (pending, ready, stale and failed are
 * all an OK reply). No header, key, signature, body or message of the broker is returned, kept or logged by this class; there is no logging at all.
 */
final class BrokerClient {

	private const USER_AGENT = 'Magnero-SEO-WordPress';

	/**
	 * The transport: wp_remote_request() unless a seam is given.
	 *
	 * @var Closure
	 */
	private Closure $transport;

	/**
	 * Creates the client; reads no option and sends nothing.
	 *
	 * @param PlatformConfig  $config    The usable configuration (the trusted API origin and the local exception).
	 * @param BrokerAuthority $authority The holder of the identity and of the signing key of the site.
	 * @param Closure|null    $transport function ( string $url, array $args ): array|\WP_Error; wp_remote_request() when null.
	 * @param Closure|null    $clock     Gives the Unix time; time() when null.
	 */
	public function __construct( private readonly PlatformConfig $config, private readonly BrokerAuthority $authority, ?Closure $transport = null, private readonly ?Closure $clock = null ) {
		$this->transport = $transport ?? static fn ( string $url, array $args ): mixed => wp_remote_request( $url, $args );
	}

	/**
	 * Reads the mapping state of the installation (a signed GET with an empty body).
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 */
	public function status( BrokerInstallation $installation ): BrokerReply {
		$sent = $this->send( BrokerRoute::STATUS, $installation, '' );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle(
			$installation,
			self::good( $sent['status'] ) ? BrokerReader::status( $sent['status'], $sent['text'], $installation ) : BrokerReader::error( $sent['status'], $sent['text'], $sent['retry'] )
		);
	}

	/**
	 * Requests or polls a report under a pinned binding (a signed POST of the exact JSON body). Asking again with the same request is the poll of a pending one.
	 *
	 * @param BrokerBinding       $binding The pinned target; its provider is the one of the request.
	 * @param BrokerReportRequest $request The typed request.
	 */
	public function report( BrokerBinding $binding, BrokerReportRequest $request ): BrokerReply {
		if ( $request->provider !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		$sent = $this->send( $request->operation(), $binding->installation, $request->body() );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle(
			$binding->installation,
			self::good( $sent['status'] ) ? BrokerReportReader::read( $sent['status'], $sent['text'], $binding, $request, $sent['now'] ) : BrokerReader::error( $sent['status'], $sent['text'], $sent['retry'] )
		);
	}

	/**
	 * Requests or polls a URL Inspection under a pinned Search Console binding.
	 *
	 * @param BrokerBinding           $binding The pinned target: the Search Console mapping.
	 * @param BrokerInspectionRequest $request The typed request.
	 */
	public function inspection( BrokerBinding $binding, BrokerInspectionRequest $request ): BrokerReply {
		if ( BrokerProvider::GSC !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		$sent = $this->send( $request->operation(), $binding->installation, $request->body() );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle(
			$binding->installation,
			self::good( $sent['status'] ) ? BrokerToolReader::inspection( $sent['status'], $sent['text'], $binding, $request, $sent['now'] ) : BrokerReader::error( $sent['status'], $sent['text'], $sent['retry'] )
		);
	}

	/**
	 * Requests or polls the read of one watched keyword under a pinned Search Console binding.
	 *
	 * @param BrokerBinding      $binding The pinned target: the Search Console mapping.
	 * @param BrokerWatchRequest $request The typed request.
	 */
	public function watch( BrokerBinding $binding, BrokerWatchRequest $request ): BrokerReply {
		if ( BrokerProvider::GSC !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		$sent = $this->send( $request->operation(), $binding->installation, $request->body() );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle(
			$binding->installation,
			self::good( $sent['status'] ) ? BrokerToolReader::watch( $sent['status'], $sent['text'], $binding, $request, $sent['now'] ) : BrokerReader::error( $sent['status'], $sent['text'], $sent['retry'] )
		);
	}

	/**
	 * Looks once at a started tool operation under a pinned Search Console binding: ONE signed POST of the exact {"operation_id", "kind"} body to the fixed observation route. It is read-only on the broker (no
	 * start, no Google call, no retry, no new window) and is never a repeat of inspection() or watch(). This method sends once and returns: it does not loop, sleep, queue, cache, write or schedule, and it does not enforce a
	 * poll cadence or a deadline (BrokerOutcome::POLL_SECONDS and POLL_DEADLINE are the caller's policy). An answer is accepted only for the very operation, provenance and whole request of the typed request
	 * (BrokerToolReader::observation_of()); HTTP 410 operation_expired is the terminal REJECTED reply, after which nothing is started or retried on its account.
	 *
	 * @param BrokerBinding            $binding The pinned target: the Search Console mapping the initial answer was read under.
	 * @param BrokerObservationRequest $request The typed request, made from the checked initial outcome.
	 */
	public function observe( BrokerBinding $binding, BrokerObservationRequest $request ): BrokerReply {
		if ( BrokerProvider::GSC !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		if ( ! $binding->accepts( $request->provenance ) ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provenance_mismatch' );
		}

		if ( ( $request->echo['property_id'] ?? null ) !== $binding->property ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'property_mismatch' );
		}

		$sent = $this->send( $request->operation(), $binding->installation, $request->body() );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle(
			$binding->installation,
			self::good( $sent['status'] ) ? BrokerToolReader::observation_of( $sent['status'], $sent['text'], $binding, $request, $sent['now'] ) : BrokerReader::observe_error( $sent['status'], $sent['text'], $sent['retry'] )
		);
	}

	/**
	 * Starts an authorization (CONTRACT.md §1): ONE signed POST of the exact JSON body. Asking again with the same attempt id is the same transaction.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $attempt_id   The attempt id, a lowercase UUID.
	 * @param string             $binding_hash The SHA-256 hex of the binding secret.
	 * @param string             $return_url   The WordPress admin address the browser comes back to.
	 */
	public function authorize( BrokerInstallation $installation, string $attempt_id, string $binding_hash, string $return_url ): BrokerReply {
		return $this->link( BrokerRoute::AUTHORIZE, $installation, BrokerLinkRequest::authorize( $attempt_id, $binding_hash, $return_url ), null, BrokerLinkReader::authorization( ... ) );
	}

	/**
	 * Reads an authorization (CONTRACT.md §3): ONE signed GET with an empty body. The answer is accepted only for the transaction that was asked for.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $transaction  The transaction id, a lowercase UUID.
	 */
	public function transaction( BrokerInstallation $installation, string $transaction ): BrokerReply {
		return $this->link(
			BrokerRoute::AUTH_READ,
			$installation,
			'',
			$transaction,
			static fn ( int $status, string $text ): BrokerReply => BrokerLinkReader::transaction( $status, $text, $transaction )
		);
	}

	/**
	 * Finalizes an authorization with the binding secret (CONTRACT.md §4): ONE signed POST of the exact JSON body. The secret goes only here, server to server, and is never kept, returned or logged by this class.
	 *
	 * @param BrokerInstallation $installation   The pinned installation frame.
	 * @param string             $transaction    The transaction id.
	 * @param string             $attempt_id     The attempt id of the authorization.
	 * @param string             $binding_secret The binding secret, base64url of 32 bytes.
	 */
	public function finalize( BrokerInstallation $installation, string $transaction, string $attempt_id, #[\SensitiveParameter] string $binding_secret ): BrokerReply {
		return $this->link( BrokerRoute::AUTH_FINALIZE, $installation, BrokerLinkRequest::finalize( $attempt_id, $binding_secret ), $transaction, BrokerLinkReader::connection( ... ) );
	}

	/**
	 * Lists the properties of the connected account (CONTRACT.md §5): ONE signed GET with an empty body.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 */
	public function properties( BrokerInstallation $installation ): BrokerReply {
		return $this->link( BrokerRoute::PROPERTIES, $installation, '', null, BrokerLinkReader::properties( ... ) );
	}

	/**
	 * Saves the mapping (CONTRACT.md §6): ONE signed PUT of the exact JSON body. A revision that is not the current one is a CONFLICT (revision_conflict).
	 *
	 * @param BrokerInstallation $installation   The pinned installation frame.
	 * @param string|null        $search_console The Search Console property id, or null for none.
	 * @param string|null        $analytics      The Analytics property id, or null for none.
	 * @param int|null           $revision       The revision of the mapping the choice was made on, null for none yet.
	 * @param string|false|null  $adsense        The AdSense account name or null for none; false (the default) leaves the member out, and the AdSense mapping stays as it is.
	 */
	public function map( BrokerInstallation $installation, ?string $search_console, ?string $analytics, ?int $revision, string|false|null $adsense = false ): BrokerReply {
		return $this->link( BrokerRoute::MAPPING, $installation, BrokerLinkRequest::mapping( $search_console, $analytics, $revision, $adsense ), null, BrokerLinkReader::mapping( ... ) );
	}

	/**
	 * Removes the link of this installation (CONTRACT.md §8): ONE signed DELETE with an empty body.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 */
	public function unlink( BrokerInstallation $installation ): BrokerReply {
		return $this->link( BrokerRoute::UNLINK, $installation, '', null, BrokerLinkReader::unlinked( ... ) );
	}

	/**
	 * Asks for the AdSense earnings of the account this site has mapped (CONTRACT.md "AdSense earnings", AD-1): ONE signed POST of the exact {"start_date","end_date"} body. The answer is accepted only for this very
	 * installation and range; a pending answer (HTTP 202) is an OK reply whose state is "pending": asking again later is the person's act, never a poll of this method.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $start        The first day, "YYYY-MM-DD".
	 * @param string             $end          The last day, "YYYY-MM-DD".
	 */
	public function adsense_earnings( BrokerInstallation $installation, string $start, string $end ): BrokerReply {
		$now = null === $this->clock ? time() : ( $this->clock )();

		return $this->link(
			BrokerRoute::ADSENSE,
			$installation,
			BrokerAdsenseRequest::body( $start, $end ),
			null,
			static fn ( int $status, string $text ): BrokerReply => BrokerAdsenseReader::read( $status, $text, $installation->installation_id, $start, $end, $now )
		);
	}

	/**
	 * Asks for the META verification token of this site's own address (CONTRACT.md "Add this site to Search Console", GSV-1): ONE signed POST of the exact {"site_url"} body. The answer is accepted only for that address.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $site         The URL-prefix address of the site (BrokerSiteRequest::address()).
	 */
	public function site_token( BrokerInstallation $installation, string $site ): BrokerReply {
		return $this->link(
			BrokerRoute::SITE_TOKEN,
			$installation,
			BrokerSiteRequest::site( $site ),
			null,
			static fn ( int $status, string $text ): BrokerReply => BrokerSiteReader::token( $status, $text, $site )
		);
	}

	/**
	 * Asks the broker to verify this site with Google and add the property (GSV-2): ONE signed POST of the exact {"site_url"} body. Google fetches the home page; nothing is fetched from this site by the broker. The answer is
	 * accepted only for that address.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $site         The URL-prefix address of the site (BrokerSiteRequest::address()).
	 */
	public function site_verify( BrokerInstallation $installation, string $site ): BrokerReply {
		return $this->link(
			BrokerRoute::SITE_VERIFY,
			$installation,
			BrokerSiteRequest::site( $site ),
			null,
			static fn ( int $status, string $text ): BrokerReply => BrokerSiteReader::verify( $status, $text, $site )
		);
	}

	/**
	 * Reads what Search Console says about the sitemaps of this site (CONTRACT.md "Sitemap submission to Search Console", SM-1): ONE signed GET with an empty body, under the pinned Search Console binding. The answer is
	 * accepted only for the property of that binding.
	 *
	 * @param BrokerBinding $binding The pinned target: the Search Console mapping.
	 */
	public function sitemaps( BrokerBinding $binding ): BrokerReply {
		if ( BrokerProvider::GSC !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		return $this->link(
			BrokerRoute::SITEMAPS,
			$binding->installation,
			'',
			null,
			static fn ( int $status, string $text ): BrokerReply => BrokerSitemapReader::sitemaps( $status, $text, $binding->property )
		);
	}

	/**
	 * Submits the sitemap index of this site to Search Console (SM-2): ONE signed PUT of the exact {"sitemap"} body, under the pinned Search Console binding. The answer is accepted only for that property and that very address.
	 * A repeat is the same request again: the broker's budgets and Google decide, nothing here retries.
	 *
	 * @param BrokerBinding $binding The pinned target: the Search Console mapping.
	 * @param string        $address The address of the sitemap index (BrokerSitemapRequest::fits()).
	 */
	public function submit_sitemap( BrokerBinding $binding, string $address ): BrokerReply {
		if ( BrokerProvider::GSC !== $binding->provider ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'provider_mismatch' );
		}

		return $this->link(
			BrokerRoute::SITEMAP_SUBMIT,
			$binding->installation,
			BrokerSitemapRequest::body( $address ),
			null,
			static fn ( int $status, string $text ): BrokerReply => BrokerSitemapReader::submitted( $status, $text, $binding->property, $address )
		);
	}

	/**
	 * One signed request of a connect or account route and the strict reading of its answer: a success status goes to the reader of the route, any other to BrokerReader::error(); the answer is settled against the identity.
	 *
	 * @param string             $operation    One of the connect and account operations of BrokerRoute.
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string|null        $body         The exact body bytes; the empty text for a route without a body; null when the request could not be encoded.
	 * @param string|null        $subject      The transaction id of an authorization route, null otherwise.
	 * @param Closure            $read         function ( int $status, string $text ): BrokerReply.
	 */
	private function link( string $operation, BrokerInstallation $installation, ?string $body, ?string $subject, Closure $read ): BrokerReply {
		$sent = $this->send( $operation, $installation, $body, $subject );

		if ( $sent instanceof BrokerReply ) {
			return $sent;
		}

		return $this->settle( $installation, self::good( $sent['status'] ) ? $read( $sent['status'], $sent['text'] ) : BrokerReader::error( $sent['status'], $sent['text'], $sent['retry'] ) );
	}

	/**
	 * Whether an HTTP status is a 2xx (the readers decide which ones a route accepts).
	 *
	 * @param int $status The HTTP status.
	 */
	private static function good( int $status ): bool {
		return $status >= 200 && $status < 300;
	}

	/**
	 * Steps 1 to 4: checks, signs and sends one request, and returns what came back as plain parts, or a reply that ends the call.
	 *
	 * @param string             $operation    One of the BrokerRoute operations.
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string|null        $body         The exact body bytes; the empty text for a route without a body; null when the request could not be encoded.
	 * @param string|null        $subject      The transaction id of the two authorization routes that name one; null for every other route.
	 * @return BrokerReply|array{status: int, text: string, retry: string, now: int}
	 */
	private function send( string $operation, BrokerInstallation $installation, ?string $body, ?string $subject = null ): BrokerReply|array {
		if ( ! $this->config->enabled() ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'not_configured' );
		}

		if ( $installation->api_origin !== $this->config->api_origin() ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'origin_changed' );
		}

		if ( null === $body ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'request_invalid' );
		}

		if ( strlen( $body ) > BrokerRoute::max_body( $operation ) ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'request_too_large' );
		}

		// The current identity is compared with the pinned one before anything is signed, so that the pin holds in the transport and not only in each authority. This is a defense, not the check:
		// sign() still judges the identity, the caller and the key on its own, and the answer is settled again afterwards.
		try {
			$current = $this->authority->installation();
		} catch ( Throwable ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'signer_failed' );
		}

		if ( null === $current ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'identity_unavailable' );
		}

		if ( ! $current->same_as( $installation ) ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'identity_changed' );
		}

		$now = null === $this->clock ? time() : ( $this->clock )();

		try {
			$nonce = PlatformCrypto::encode( random_bytes( 32 ) );
		} catch ( Throwable ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'nonce_failed' );
		}

		$signing = BrokerSigningRequest::for_operation( $installation, $operation, $now, $nonce, $body, $subject );

		if ( null === $signing ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'request_invalid' );
		}

		try {
			$signature = $this->authority->sign( $signing );
		} catch ( Throwable ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'signer_failed' );
		}

		if ( null === $signature ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'signer_refused' );
		}

		if ( null === PlatformCrypto::decode_exact( $signature, 64 ) ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'signature_invalid' );
		}

		$limit = BrokerRoute::max_response( $operation );
		$args  = array(
			'method'              => $signing->method,
			'timeout'             => BrokerRoute::TIMEOUT,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'blocking'            => true,
			'sslverify'           => true,
			'reject_unsafe_urls'  => ! $this->config->allow_local(),
			'limit_response_size' => $limit,
			'user-agent'          => self::USER_AGENT,
			'headers'             => array(
				'Accept'              => 'application/json',
				'X-Magnero-Timestamp' => (string) $now,
				'X-Magnero-Nonce'     => $nonce,
				'X-Magnero-Signature' => $signature,
			),
		);

		if ( '' !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $body;
		}

		try {
			$response = ( $this->transport )( $this->config->api_origin() . $signing->path, $args );
		} catch ( Throwable ) {
			return BrokerReply::failure( BrokerReply::UNAVAILABLE, 'transport_failed' );
		}

		if ( ! is_array( $response ) ) {
			return BrokerReply::failure( BrokerReply::UNAVAILABLE, 'transport_failed' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$text   = wp_remote_retrieve_body( $response );
		$retry  = wp_remote_retrieve_header( $response, 'retry-after' );

		if ( strlen( $text ) >= $limit ) {
			return BrokerReply::failure( BrokerReply::UNAVAILABLE, 'response_too_large', 0, $status );
		}

		return array(
			'status' => $status,
			'text'   => $text,
			'retry'  => is_string( $retry ) ? $retry : '',
			'now'    => $now,
		);
	}

	/**
	 * Step 5: lets an answer through only while the installation it was asked for is still the current identity of this site.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param BrokerReply        $reply        What was read.
	 */
	private function settle( BrokerInstallation $installation, BrokerReply $reply ): BrokerReply {
		try {
			$current = $this->authority->installation();
		} catch ( Throwable ) {
			$current = null;
		}

		return null !== $current && $current->same_as( $installation ) ? $reply : BrokerReply::failure( BrokerReply::MISMATCH, 'identity_changed', 0, $reply->status );
	}
}
