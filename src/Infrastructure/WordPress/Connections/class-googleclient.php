<?php
/**
 * The calls to the Google services the product makes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\GoogleTools\InspectionResult;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\Observation;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedResult;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchQuery;
use MagneroSEO\Domain\Analytics\Properties;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\GoogleError;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Domain\Connections\TokenGrant;
use MagneroSEO\Infrastructure\Http\HostPolicy;
use MagneroSEO\Infrastructure\Http\Request;
use MagneroSEO\Infrastructure\Http\Response;
use MagneroSEO\Infrastructure\Http\Transport;

/**
 * The only code that talks to Google: the consent address, the code exchange, the refresh, the revocation, the two property listings, the two
 * reports, and (typed, each with its own bounded answer) the URL Inspection of one address, the read of one watched keyword and one PageSpeed
 * Insights measurement. Every call has a fixed address (nothing a caller can pass becomes a host or a path; a property id is judged by Service first) and goes
 * through the transport it was given, which is the guarded one in production and a scripted one in a contract test. On the two property listings and
 * the two reports the access token is carried only in the Authorization header of the one request that needs it. The token endpoint and the
 * revocation endpoint are the exceptions: they have no Authorization header and take their credentials in the form body (the client ID, the client
 * secret and the code or the refresh token for the token endpoint; a refresh token, or the access token when the answer had no refresh token, for the
 * revocation). An answer is read strictly and turned into a Result code and data; the body of an answer is never kept, logged or shown, and a Google
 * message is never repeated.
 */
final class GoogleClient {

	/**
	 * The consent screen (the browser goes there; the server never fetches it).
	 */
	public const AUTHORIZATION_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

	/**
	 * The token endpoint.
	 */
	public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	/**
	 * The revocation endpoint.
	 */
	public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

	/**
	 * The Search Console sites resource.
	 */
	public const SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites';

	/**
	 * The Analytics Admin account summaries.
	 */
	public const SUMMARIES_URL = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries';

	/**
	 * The Analytics Data API.
	 */
	public const DATA_URL = 'https://analyticsdata.googleapis.com/v1beta/';

	/**
	 * The Search Console URL Inspection endpoint (the indexed version of one address under one property; no live test, no request to index).
	 */
	public const INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

	/**
	 * The PageSpeed Insights v5 endpoint (the canonical host and path of the discovery document of 7 October 2026, revision 20261007).
	 */
	public const PAGESPEED_URL = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';

	/**
	 * Most pages read of the Analytics account summaries.
	 */
	private const MAX_PAGES = 3;

	/**
	 * Creates the client.
	 *
	 * @param Transport  $transport The transport every call goes through.
	 * @param HostPolicy $policy    The allowlist, to judge the address the browser is sent to.
	 */
	public function __construct( private readonly Transport $transport, private readonly HostPolicy $policy ) {
	}

	/**
	 * The address of the consent screen for one scope, or null when the policy does not accept it.
	 *
	 * @param string $client_id The client ID.
	 * @param string $redirect  The registered callback address.
	 * @param string $scope     The one scope asked for.
	 * @param string $state     The state.
	 */
	public function authorization_url( string $client_id, string $redirect, string $scope, #[\SensitiveParameter] string $state ): ?string {
		$url = self::AUTHORIZATION_URL . '?' . http_build_query(
			array(
				'client_id'     => $client_id,
				'redirect_uri'  => $redirect,
				'response_type' => 'code',
				'scope'         => $scope,
				'access_type'   => 'offline',
				'state'         => $state,
				'prompt'        => 'consent',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		return HostPolicy::OK === $this->policy->check_browser( $url ) ? $url : null;
	}

	/**
	 * Exchanges the code of a consent for the tokens.
	 *
	 * @param string $client_id     The client ID.
	 * @param string $client_secret The client secret.
	 * @param string $code          The code of the callback.
	 * @param string $redirect      The callback address of the consent request.
	 * @return array{result: Result, grant: TokenGrant|null}
	 */
	public function exchange( string $client_id, #[\SensitiveParameter] string $client_secret, #[\SensitiveParameter] string $code, string $redirect ): array {
		return $this->grant(
			array(
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'code'          => $code,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $redirect,
			)
		);
	}

	/**
	 * Gets a new access token with a refresh token.
	 *
	 * @param string $client_id     The client ID.
	 * @param string $client_secret The client secret.
	 * @param string $refresh_token The refresh token.
	 * @return array{result: Result, grant: TokenGrant|null}
	 */
	public function refresh( string $client_id, #[\SensitiveParameter] string $client_secret, #[\SensitiveParameter] string $refresh_token ): array {
		return $this->grant(
			array(
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'refresh_token' => $refresh_token,
				'grant_type'    => 'refresh_token',
			)
		);
	}

	/**
	 * Revokes a token at Google. A token that Google no longer knows is as good as revoked, so that answer is OK as well.
	 *
	 * @param string $token The refresh or access token.
	 */
	public function revoke( #[\SensitiveParameter] string $token ): Result {
		$response = $this->transport->send( Request::form( self::REVOKE_URL, array( 'token' => $token ) ) );

		if ( '' === $response->error && ( $response->ok() || ( 400 === $response->status && 'invalid_token' === ( $response->json()['error'] ?? '' ) ) ) ) {
			return new Result( Result::OK );
		}

		return self::failure( $response );
	}

	/**
	 * The Search Console sites the person may read a report of.
	 *
	 * @param string $access The access token.
	 * @return array{result: Result, properties: list<array{id: string, label: string}>}
	 */
	public function search_properties( #[\SensitiveParameter] string $access ): array {
		$call = $this->call( new Request( 'GET', self::SITES_URL, self::headers( $access ) ) );
		$list = null === $call['data'] ? null : Properties::from_search_console( $call['data'] );

		if ( ! $call['result']->ok() || null === $list ) {
			return array(
				'result'     => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
				'properties' => array(),
			);
		}

		return array(
			'result'     => new Result( Result::OK ),
			'properties' => $list,
		);
	}

	/**
	 * The Analytics 4 properties of the account summaries, at most three pages of them.
	 *
	 * @param string $access The access token.
	 * @return array{result: Result, properties: list<array{id: string, label: string}>}
	 */
	public function ga4_properties( #[\SensitiveParameter] string $access ): array {
		$properties = array();
		$token      = null;

		for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
			$url  = self::SUMMARIES_URL . '?pageSize=200' . ( null === $token ? '' : '&pageToken=' . rawurlencode( $token ) );
			$call = $this->call( new Request( 'GET', $url, self::headers( $access ) ) );
			$read = null === $call['data'] ? null : Properties::from_ga4( $call['data'] );

			if ( ! $call['result']->ok() || null === $read ) {
				return array(
					'result'     => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
					'properties' => array(),
				);
			}

			$properties = array_merge( $properties, $read['properties'] );
			$token      = $read['next'];

			if ( null === $token ) {
				break;
			}
		}

		return array(
			'result'     => new Result( Result::OK ),
			'properties' => $properties,
		);
	}

	/**
	 * Runs a Search Console search analytics query.
	 *
	 * @param string      $access   The access token.
	 * @param string      $property The Search Console property.
	 * @param SearchQuery $query    The query.
	 * @return array{result: Result, table: Table|null}
	 */
	public function search_report( #[\SensitiveParameter] string $access, string $property, SearchQuery $query ): array {
		if ( ! Service::is_property( Service::SEARCH_CONSOLE, $property ) ) {
			return $this->no_table( new Result( Result::INVALID, 'property' ) );
		}

		$call  = $this->call( Request::json( self::SITES_URL . '/' . rawurlencode( $property ) . '/searchAnalytics/query', $query->to_body(), self::headers( $access ) ) );
		$table = null === $call['data'] ? null : Table::from_search( $call['data'], $query );

		return $this->table_answer( $call['result'], $table );
	}

	/**
	 * Runs an Analytics Data API report.
	 *
	 * @param string   $access   The access token.
	 * @param string   $property The Analytics property, "properties/123".
	 * @param Ga4Query $query    The query.
	 * @return array{result: Result, table: Table|null}
	 */
	public function ga4_report( #[\SensitiveParameter] string $access, string $property, Ga4Query $query ): array {
		if ( ! Service::is_property( Service::GA4, $property ) ) {
			return $this->no_table( new Result( Result::INVALID, 'property' ) );
		}

		$call  = $this->call( Request::json( self::DATA_URL . $property . ':runReport', $query->to_body(), self::headers( $access ) ) );
		$table = null === $call['data'] ? null : Table::from_ga4( $call['data'], $query );

		return $this->table_answer( $call['result'], $table );
	}

	/**
	 * Inspects one address under one Search Console property: the indexed version Google holds of it. The access token goes in the Authorization header only; the body is exactly the two
	 * fields the API takes (the address and the property it lies under). The address has to be one UrlPolicy accepts, in its normal form, and inside the property (checked again here, however
	 * the caller judged it), so no other address and no other property can be sent. The answer is read at most Limits::RESPONSE_BYTES long and strictly; a message of Google is never repeated.
	 * The request cannot test whether the page could be indexed now and cannot ask Google to index it.
	 *
	 * @param string $access   The access token.
	 * @param string $property The Search Console property.
	 * @param string $url      The inspected address (the normalized form).
	 * @return array{result: Result, inspection: InspectionResult|null, retry_after: int}
	 */
	public function inspect_url( #[\SensitiveParameter] string $access, string $property, string $url ): array {
		$judged = UrlPolicy::inspect( $url );

		if ( ! Service::is_property( Service::SEARCH_CONSOLE, $property ) || ! $judged['ok'] || $judged['url'] !== $url || ! UrlPolicy::within_property( $property, $judged ) ) {
			return array(
				'result'      => new Result( Result::INVALID, 'target' ),
				'inspection'  => null,
				'retry_after' => 0,
			);
		}

		$json = Request::json(
			self::INSPECT_URL,
			array(
				'inspectionUrl' => $url,
				'siteUrl'       => $property,
			),
			self::headers( $access )
		);
		$call = $this->bounded_call( new Request( $json->method, $json->url, $json->headers, $json->body, Limits::REQUEST_SECONDS, Limits::RESPONSE_BYTES ) );
		$read = null === $call['data'] ? null : InspectionResult::from_response( $call['data'] );

		if ( ! $call['result']->ok() || null === $read ) {
			return array(
				'result'      => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
				'inspection'  => null,
				'retry_after' => $call['retry_after'],
			);
		}

		return array(
			'result'      => new Result( Result::OK ),
			'inspection'  => $read,
			'retry_after' => 0,
		);
	}

	/**
	 * Reads one watched keyword with the typed request of the watchlist (the exact query and its optional page, device and country together). The endpoint is the Search Analytics
	 * query of the property that the reports use; the existing report methods are not touched. The answer is read at most Limits::RESPONSE_BYTES long and strictly.
	 *
	 * @param string     $access   The access token.
	 * @param string     $property The Search Console property.
	 * @param WatchQuery $query    The request.
	 * @return array{result: Result, observation: Observation|null, retry_after: int}
	 */
	public function watch_report( #[\SensitiveParameter] string $access, string $property, WatchQuery $query ): array {
		if ( ! Service::is_property( Service::SEARCH_CONSOLE, $property ) ) {
			return array(
				'result'      => new Result( Result::INVALID, 'property' ),
				'observation' => null,
				'retry_after' => 0,
			);
		}

		$json = Request::json( self::SITES_URL . '/' . rawurlencode( $property ) . '/searchAnalytics/query', $query->to_body(), self::headers( $access ) );
		$call = $this->bounded_call( new Request( $json->method, $json->url, $json->headers, $json->body, Limits::REQUEST_SECONDS, Limits::RESPONSE_BYTES ) );
		$read = null === $call['data'] ? null : Observation::from_response( $call['data'], $query );

		if ( ! $call['result']->ok() || null === $read ) {
			return array(
				'result'      => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
				'observation' => null,
				'retry_after' => $call['retry_after'],
			);
		}

		return array(
			'result'      => new Result( Result::OK ),
			'observation' => $read,
			'retry_after' => 0,
		);
	}

	/**
	 * Runs one PageSpeed Insights measurement: one address, one strategy, one category, with the fixed narrow selector of the request. The API key of the typed credential travels in the one
	 * request address that needs it and nowhere else: it is not kept, not returned, not part of any result or failure, and the transport never follows a redirect. The answer is read at most
	 * Limits::RESPONSE_BYTES long (before anything is decoded) and strictly; a message of Google is never repeated. What third-party code that hooks the WordPress HTTP API sees of the request
	 * address is outside of this class.
	 *
	 * @param string           $api_key The PageSpeed API key.
	 * @param PageSpeedRequest $request The request.
	 * @return array{result: Result, measurement: PageSpeedResult|null, retry_after: int}
	 */
	public function pagespeed( #[\SensitiveParameter] string $api_key, PageSpeedRequest $request ): array {
		if ( ! ServiceCredential::is_secret( ServiceCredential::PAGESPEED, $api_key ) ) {
			return array(
				'result'      => new Result( Result::INVALID, 'key' ),
				'measurement' => null,
				'retry_after' => 0,
			);
		}

		$address = self::PAGESPEED_URL . '?' . http_build_query( $request->query() + array( 'key' => $api_key ), '', '&', PHP_QUERY_RFC3986 );
		$call    = $this->bounded_call( new Request( 'GET', $address, array( 'Accept' => 'application/json' ), '', Limits::REQUEST_SECONDS, Limits::RESPONSE_BYTES ) );
		$read    = null === $call['data'] ? null : PageSpeedResult::from_response( $call['data'], $request );

		if ( ! $call['result']->ok() || null === $read ) {
			return array(
				'result'      => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
				'measurement' => null,
				'retry_after' => $call['retry_after'],
			);
		}

		return array(
			'result'      => new Result( Result::OK ),
			'measurement' => $read,
			'retry_after' => 0,
		);
	}

	/**
	 * Sends a request and reads a JSON answer, like call(), and keeps the Retry-After the transport read (whole seconds, at most six digits; 0 when there is none or the call succeeded).
	 *
	 * @param Request $request The request.
	 * @return array{result: Result, data: array<array-key, mixed>|null, retry_after: int}
	 */
	private function bounded_call( Request $request ): array {
		$response = $this->transport->send( $request );
		$after    = isset( $response->headers['retry-after'] ) ? (int) $response->headers['retry-after'] : 0;

		if ( '' !== $response->error || ! $response->ok() ) {
			return array(
				'result'      => self::failure( $response ),
				'data'        => null,
				'retry_after' => $after,
			);
		}

		$data = $response->json();

		return array(
			'result'      => null === $data ? new Result( Result::MALFORMED ) : new Result( Result::OK ),
			'data'        => $data,
			'retry_after' => 0,
		);
	}

	/**
	 * One call to the token endpoint.
	 *
	 * @param array<string, string> $fields The form fields.
	 * @return array{result: Result, grant: TokenGrant|null}
	 */
	private function grant( #[\SensitiveParameter] array $fields ): array {
		$call  = $this->call( Request::form( self::TOKEN_URL, $fields ) );
		$grant = null === $call['data'] ? null : TokenGrant::from_response( $call['data'] );

		if ( ! $call['result']->ok() || null === $grant ) {
			return array(
				'result' => $call['result']->ok() ? new Result( Result::MALFORMED ) : $call['result'],
				'grant'  => null,
			);
		}

		return array(
			'result' => new Result( Result::OK ),
			'grant'  => $grant,
		);
	}

	/**
	 * Sends a request and reads a JSON answer.
	 *
	 * @param Request $request The request.
	 * @return array{result: Result, data: array<array-key, mixed>|null}
	 */
	private function call( Request $request ): array {
		$response = $this->transport->send( $request );

		if ( '' !== $response->error || ! $response->ok() ) {
			return array(
				'result' => self::failure( $response ),
				'data'   => null,
			);
		}

		$data = $response->json();

		return array(
			'result' => null === $data ? new Result( Result::MALFORMED ) : new Result( Result::OK ),
			'data'   => $data,
		);
	}

	/**
	 * The failure an answer stands for.
	 *
	 * @param Response $response The answer.
	 */
	private static function failure( Response $response ): Result {
		if ( Response::BLOCKED === $response->error ) {
			return new Result( Result::FAILED, 'blocked' );
		}

		if ( '' !== $response->error ) {
			return new Result( Result::UNAVAILABLE, $response->error );
		}

		return new Result( GoogleError::classify( $response->status, $response->json() ), 'http_' . $response->status );
	}

	/**
	 * The headers of an authorized request.
	 *
	 * @param string $access The access token.
	 * @return array<string, string>
	 */
	private static function headers( #[\SensitiveParameter] string $access ): array {
		return array(
			'Authorization' => 'Bearer ' . $access,
			'Accept'        => 'application/json',
		);
	}

	/**
	 * The answer of a report call.
	 *
	 * @param Result     $result The result of the call.
	 * @param Table|null $table  The table read from its body.
	 * @return array{result: Result, table: Table|null}
	 */
	private function table_answer( Result $result, ?Table $table ): array {
		if ( ! $result->ok() ) {
			return $this->no_table( $result );
		}

		return null === $table ? $this->no_table( new Result( Result::MALFORMED ) ) : array(
			'result' => $result,
			'table'  => $table,
		);
	}

	/**
	 * A failed report call.
	 *
	 * @param Result $result The failure.
	 * @return array{result: Result, table: null}
	 */
	private function no_table( Result $result ): array {
		return array(
			'result' => $result,
			'table'  => null,
		);
	}
}
