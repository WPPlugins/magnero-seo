<?php
/**
 * The six fixed requests the product may send to the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The whole route table, and nothing else: an operation is one of twelve words (six of the reports, tools and status, six of the connect and account routes below), and a word fixes the method, the path (with the installation id as its only part), the largest body the
 * broker accepts and the largest answer this side reads. There is no way to make a path, a method or a query from anything else, so a caller (or a bug) cannot reach another route of
 * the platform through the signing key of the site. The paths are the ones of the signed installation routes of the broker (apps/api routes/api.php and openapi/platform-api.v1.yaml at 885505e):
 *
 *   GET  /v1/installations/{uuid}/google/status                 (empty body)
 *   POST /v1/installations/{uuid}/google/reports/gsc            (JSON object, at most 2048 bytes)
 *   POST /v1/installations/{uuid}/google/reports/ga4            (JSON object, at most 2048 bytes)
 *   POST /v1/installations/{uuid}/google/tools/inspections      (JSON object, at most 4096 bytes)
 *   POST /v1/installations/{uuid}/google/tools/watch            (JSON object, at most 4096 bytes)
 *   POST /v1/installations/{uuid}/google/tools/operations/read  (JSON object of exactly operation_id and kind, at most 4096 bytes; the read-only observation of a started tool operation)
 *
 * The observation route (TOOL_READ) is the only way to look at a started tool operation again: the start routes (INSPECTION, WATCH) are never repeated as a poll, because a watch window is derived from the
 * Pacific day of each start. The operation id is a member of the body, never a second part of the path.
 *
 * The connect and account routes of the broker (CONTRACT.md §1 to §6 and §8; body at most 4096 / 1024 / 2048 bytes, the others none):
 *
 *   POST   /v1/installations/{uuid}/google/authorizations                   (attempt id, binding hash, return URL)
 *   GET    /v1/installations/{uuid}/google/authorizations/{tx}              (empty body; what the browser came back with)
 *   POST   /v1/installations/{uuid}/google/authorizations/{tx}/finalize     (attempt id and binding secret)
 *   GET    /v1/installations/{uuid}/google/properties                       (empty body; the live listing of the connected account)
 *   PUT    /v1/installations/{uuid}/google/mapping                          (the two chosen property ids and the revision)
 *   DELETE /v1/installations/{uuid}/google/link                             (empty body; disconnect)
 *
 * The account routes of the broker (the ones with a bearer token and an account id) are not here and are never reachable: the site has no customer token.
 */
final class BrokerRoute {

	public const STATUS     = 'status';
	public const REPORT_GSC = 'report_gsc';
	public const REPORT_GA4 = 'report_ga4';
	public const INSPECTION = 'inspection';
	public const WATCH      = 'watch';
	public const TOOL_READ  = 'tool_read';

	/**
	 * The connect and account routes (docs/implementation/google-broker/CONTRACT.md §1 to §6 and §8). The one-click connection of a Google account is made of these: they start an authorization, read what the browser came back
	 * with, finalize it with the binding secret, list the properties of the connected account, save the mapping and remove the link. Only the two authorization routes that name a transaction have a second path part, the
	 * transaction id (a lowercase UUID, "subject"); every other route is fixed by the installation id alone.
	 */
	public const AUTHORIZE     = 'authorize';
	public const AUTH_READ     = 'auth_read';
	public const AUTH_FINALIZE = 'auth_finalize';
	public const PROPERTIES    = 'properties';
	public const MAPPING       = 'mapping';
	public const UNLINK        = 'unlink';

	/**
	 * The two routes of "add this site to Search Console" (CONTRACT.md "Add this site to Search Console"): the META verification token of this site's own address, and the verification that then adds the property. Each
	 * carries exactly {"site_url"} (at most 1024 bytes) and none names a transaction.
	 *
	 *   POST /v1/installations/{uuid}/google/site/token
	 *   POST /v1/installations/{uuid}/google/site/verify
	 */
	public const SITE_TOKEN  = 'site_token';
	public const SITE_VERIFY = 'site_verify';

	/**
	 * The AdSense earnings route (CONTRACT.md "AdSense earnings", AD-1): the earnings of the one AdSense account this site has mapped, by day, for the range it asks for. It carries exactly {"start_date","end_date"} (at
	 * most 1024 bytes), names no account and no transaction, and reads no Search Console or Analytics property (its provider is none).
	 *
	 *   POST /v1/installations/{uuid}/google/adsense/earnings
	 */
	public const ADSENSE = 'adsense_earnings';

	/**
	 * The two sitemap routes (CONTRACT.md "Sitemap submission to Search Console", SM-1 and SM-2): what Search Console says about this site's sitemaps, and the submission of the sitemap index of this site. Both name the one
	 * Search Console property the broker has mapped (never in the request); the submission carries exactly {"sitemap"} (at most 2560 bytes). Neither names a transaction.
	 *
	 *   GET /v1/installations/{uuid}/google/sitemaps   (empty body)
	 *   PUT /v1/installations/{uuid}/google/sitemaps   (JSON object of exactly sitemap, at most 2560 bytes)
	 */
	public const SITEMAPS       = 'sitemaps';
	public const SITEMAP_SUBMIT = 'sitemap_submit';

	/**
	 * Seconds a request may take, connecting included.
	 */
	public const TIMEOUT = 10;

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

	/**
	 * Method, path after the installation id (a "%s" is the transaction id of the two routes with a subject), provider (the one Google service the route reads), the largest body, the answer limit (an answer that fills it is
	 * refused) and whether the route names a transaction.
	 */
	private const FIXED = array(
		self::AUTHORIZE      => array(
			'method'   => 'POST',
			'tail'     => '/google/authorizations',
			'provider' => null,
			'body'     => 4096,
			'response' => 16384,
			'subject'  => false,
		),
		self::AUTH_READ      => array(
			'method'   => 'GET',
			'tail'     => '/google/authorizations/%s',
			'provider' => null,
			'body'     => 0,
			'response' => 16384,
			'subject'  => true,
		),
		self::AUTH_FINALIZE  => array(
			'method'   => 'POST',
			'tail'     => '/google/authorizations/%s/finalize',
			'provider' => null,
			'body'     => 1024,
			'response' => 16384,
			'subject'  => true,
		),
		self::PROPERTIES     => array(
			'method'   => 'GET',
			'tail'     => '/google/properties',
			'provider' => null,
			'body'     => 0,
			'response' => 262144,
			'subject'  => false,
		),
		self::MAPPING        => array(
			'method'   => 'PUT',
			'tail'     => '/google/mapping',
			'provider' => null,
			'body'     => 2048,
			'response' => 16384,
			'subject'  => false,
		),
		self::UNLINK         => array(
			'method'   => 'DELETE',
			'tail'     => '/google/link',
			'provider' => null,
			'body'     => 0,
			'response' => 16384,
			'subject'  => false,
		),
		self::SITE_TOKEN     => array(
			'method'   => 'POST',
			'tail'     => '/google/site/token',
			'provider' => null,
			'body'     => 1024,
			'response' => 16384,
			'subject'  => false,
		),
		self::SITE_VERIFY    => array(
			'method'   => 'POST',
			'tail'     => '/google/site/verify',
			'provider' => null,
			'body'     => 1024,
			'response' => 16384,
			'subject'  => false,
		),
		self::ADSENSE        => array(
			'method'   => 'POST',
			'tail'     => '/google/adsense/earnings',
			'provider' => null,
			'body'     => 1024,
			'response' => 65536,
			'subject'  => false,
		),
		self::SITEMAPS       => array(
			'method'   => 'GET',
			'tail'     => '/google/sitemaps',
			'provider' => BrokerProvider::GSC,
			'body'     => 0,
			'response' => 65536,
			'subject'  => false,
		),
		self::SITEMAP_SUBMIT => array(
			'method'   => 'PUT',
			'tail'     => '/google/sitemaps',
			'provider' => BrokerProvider::GSC,
			'body'     => 2560,
			'response' => 16384,
			'subject'  => false,
		),
		self::STATUS         => array(
			'method'   => 'GET',
			'tail'     => '/google/status',
			'provider' => null,
			'body'     => 0,
			'response' => 16384,
		),
		self::REPORT_GSC     => array(
			'method'   => 'POST',
			'tail'     => '/google/reports/gsc',
			'provider' => BrokerProvider::GSC,
			'body'     => 2048,
			'response' => 262144,
		),
		self::REPORT_GA4     => array(
			'method'   => 'POST',
			'tail'     => '/google/reports/ga4',
			'provider' => BrokerProvider::GA4,
			'body'     => 2048,
			'response' => 262144,
		),
		self::INSPECTION     => array(
			'method'   => 'POST',
			'tail'     => '/google/tools/inspections',
			'provider' => BrokerProvider::GSC,
			'body'     => 4096,
			'response' => 65536,
		),
		self::WATCH          => array(
			'method'   => 'POST',
			'tail'     => '/google/tools/watch',
			'provider' => BrokerProvider::GSC,
			'body'     => 4096,
			'response' => 65536,
		),
		self::TOOL_READ      => array(
			'method'   => 'POST',
			'tail'     => '/google/tools/operations/read',
			'provider' => BrokerProvider::GSC,
			'body'     => 4096,
			'response' => 65536,
		),
	);

	/**
	 * Whether a text is one of the six operations.
	 *
	 * @param mixed $operation The value.
	 */
	public static function is_known( mixed $operation ): bool {
		return is_string( $operation ) && isset( self::FIXED[ $operation ] );
	}

	/**
	 * The report operation of a provider.
	 *
	 * @param string $provider The provider.
	 */
	public static function for_report( string $provider ): ?string {
		return match ( $provider ) {
			BrokerProvider::GSC => self::REPORT_GSC,
			BrokerProvider::GA4 => self::REPORT_GA4,
			default => null,
		};
	}

	/**
	 * The HTTP method of an operation.
	 *
	 * @param string $operation The operation.
	 */
	public static function method( string $operation ): ?string {
		return self::FIXED[ $operation ]['method'] ?? null;
	}

	/**
	 * The provider an operation reads: "gsc" or "ga4" for a report, "gsc" for the tools and their observation (they always read the Search Console mapping), null for the status.
	 *
	 * @param string $operation The operation.
	 */
	public static function provider( string $operation ): ?string {
		return self::FIXED[ $operation ]['provider'] ?? null;
	}

	/**
	 * The path of an operation for one installation; null for an unknown operation or an installation id that is not a lowercase UUID. The two routes that name a transaction need its id as the subject (a lowercase UUID) and every
	 * other route needs none: a subject for a route without one, or none for a route with one, is no path.
	 *
	 * @param string      $operation       The operation.
	 * @param string      $installation_id The installation id.
	 * @param string|null $subject         The transaction id of an authorization route, null for every other route.
	 */
	public static function path( string $operation, string $installation_id, ?string $subject = null ): ?string {
		if ( ! isset( self::FIXED[ $operation ] ) || 1 !== preg_match( self::UUID, $installation_id ) ) {
			return null;
		}

		$named = self::FIXED[ $operation ]['subject'] ?? false;

		if ( ( null !== $subject ) !== $named || ( null !== $subject && 1 !== preg_match( self::UUID, $subject ) ) ) {
			return null;
		}

		return '/v1/installations/' . $installation_id . ( null === $subject ? self::FIXED[ $operation ]['tail'] : sprintf( self::FIXED[ $operation ]['tail'], $subject ) );
	}

	/**
	 * Whether a route names a transaction (its path needs the subject of path()).
	 *
	 * @param string $operation The operation.
	 */
	public static function has_subject( string $operation ): bool {
		return true === ( self::FIXED[ $operation ]['subject'] ?? false );
	}

	/**
	 * The most body bytes the broker accepts on the route (0 for the status: no body at all).
	 *
	 * @param string $operation The operation.
	 */
	public static function max_body( string $operation ): int {
		return self::FIXED[ $operation ]['body'] ?? 0;
	}

	/**
	 * The answer limit of the route in bytes; an answer that reaches it is refused, never cut.
	 *
	 * @param string $operation The operation.
	 */
	public static function max_response( string $operation ): int {
		return self::FIXED[ $operation ]['response'] ?? 0;
	}
}
