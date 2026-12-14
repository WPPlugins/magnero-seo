<?php
/**
 * Requests an address and follows its redirects, one gated hop at a time, into one observation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\StatusJudge;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\Observation;
use MagneroSEO\Domain\Diagnostics\Status;

/**
 * The redirect-following layer above the Requester. A redirect is never followed by the transport: it comes back as an answer with its Location, and this class judges the next
 * hop exactly like the link checker does (StatusJudge::next_hop(): resolved against the address that answered, never a private or local address, never an address of the chain
 * already, at most Limits::HOPS redirects) and sends it through the Requester again, so EVERY hop is resolved, judged, pinned, rate gated, lease gated and counted against the
 * tick budget like any other request.
 *
 * Two modes. For a page, a robots.txt or a sitemap file OF THE SITE the chain must stay on the origin of the address that was asked (a hop to another origin is not followed:
 * the chain ends as "offsite" and the Location is reported as a value, never requested). For the import of rules from an address a person chose (an explicit, authenticated
 * preview) the chain may change origin, but every hop is judged and pinned, at most Limits::IMPORT_REDIRECTS of them.
 *
 * An http(s) address only, the standard port of its scheme only, no credential, no address with a query word that may carry a secret: Target refuses the rest, and a word of
 * Reason says why. Nothing is stored here: the result is plain data.
 */
final class Observer {

	/**
	 * Creates the observer.
	 *
	 * @param Requester $requester The one place that sends.
	 */
	public function __construct( private readonly Requester $requester ) {
	}

	/**
	 * Observes one page of the site: its answer, its redirects and the facts of its HTML.
	 *
	 * @param string      $url  The address the product advertises for the page.
	 * @param RequestGate $gate What the caller binds to every request.
	 * @return array{observation: Observation, wait: int}
	 */
	public function page( string $url, RequestGate $gate ): array {
		$got = $this->fetch( $url, PageFetcher::PAGE, $gate, true );

		if ( ! $got['ok'] ) {
			return array(
				'observation' => Observation::failed( $got['error'], $got['chain'], $got['chain_end'] ),
				'wait'        => $got['wait'],
			);
		}

		$https = 1 === preg_match( '#\Ahttps://#i', $got['final_url'] );
		$facts = null;
		$note  = '';

		if ( '' !== $got['chain_end'] ) {
			$note = 'redirect_not_followed';
		} elseif ( $got['status'] < 200 || $got['status'] >= 300 ) {
			$note = 'page_not_ok';
		} elseif ( 'text/html' !== $got['type'] && 'application/xhtml+xml' !== $got['type'] ) {
			$note = 'not_html';
		} elseif ( '' === $got['body'] ) {
			$note = 'empty_body';
		} else {
			$facts = PageReader::read( $got['body'], $got['truncated'], $https );
		}

		return array(
			'observation' => Observation::answered( $got['status'], $got['final_url'], $got['chain'], $got['chain_end'], $got['type'], $got['truncated'], $got['headers'], $got['headers_note'], $facts, $note ),
			'wait'        => 0,
		);
	}

	/**
	 * Requests an address and follows its redirects.
	 *
	 * @param string      $url         The address.
	 * @param string      $kind        PageFetcher::PAGE, DOCUMENT or ROBOTS.
	 * @param RequestGate $gate        What the caller binds to every request.
	 * @param bool        $same_origin Whether the chain must stay on the origin of the address (true for the site's own addresses, false for the import of rules).
	 * @return array{ok: bool, error: string, status: int, body: string, type: string, truncated: bool, headers: array<string, string[]>|null, headers_note: string, final_url: string, chain: array<int, array{0: int, 1: string}>, chain_end: string, wait: int}
	 */
	public function fetch( string $url, string $kind, RequestGate $gate, bool $same_origin ): array {
		$start = Target::parse( $url );

		if ( is_string( $start ) ) {
			return self::answer( false, $start );
		}

		if ( $start->has_sensitive_query() ) {
			return self::answer( false, 'sensitive_query' );
		}

		$origin  = $start->origin();
		$current = $start;
		$hops    = array();
		$chain   = array();
		$limit   = $same_origin ? Limits::HOPS : Limits::IMPORT_REDIRECTS;

		for ( $count = 0; $count <= $limit + 1; ++$count ) {
			$raw = $this->requester->get( $current, $kind, $gate );

			if ( ! $raw['ok'] ) {
				return self::answer( false, $raw['error'], 0, '', '', false, null, 'unavailable', '', $chain, '', $raw['wait'] );
			}

			if ( ! StatusJudge::is_redirect( $raw['status'] ) ) {
				return self::answer( true, '', $raw['status'], $raw['body'], $raw['type'], $raw['truncated'], $raw['headers'], $raw['headers_note'], $current->redacted(), $chain );
			}

			$hops[]  = array( $raw['status'], $current->redacted(), $current->key() );
			$chain[] = array( $raw['status'], Status::clean( $current->redacted(), 160 ) );
			$next    = StatusJudge::next_hop( (string) $raw['location'], $current, $hops, $limit );

			if ( is_string( $next ) ) {
				return self::answer( true, '', $raw['status'], '', '', false, null, 'unavailable', $current->redacted(), $chain, self::end_of( $next ) );
			}

			if ( $same_origin && $next->origin() !== $origin ) {
				return self::answer( true, '', $raw['status'], '', '', false, null, 'unavailable', $next->redacted(), $chain, Observation::END_OFFSITE );
			}

			$current = $next;
		}

		return self::answer( true, '', 0, '', '', false, null, 'unavailable', $current->redacted(), $chain, Observation::END_TOO_MANY );
	}

	/**
	 * The word of how a chain ended, from the fixed word of the judge of the link checker.
	 *
	 * @param string $word A word of Reason.
	 */
	private static function end_of( string $word ): string {
		return match ( $word ) {
			Reason::REASON_REDIRECT_LOOP => Observation::END_LOOP,
			Reason::REASON_TOO_MANY_REDIRECTS => Observation::END_TOO_MANY,
			Reason::REASON_UNSAFE_REDIRECT => Observation::END_UNSAFE,
			default => Observation::END_INVALID,
		};
	}

	/**
	 * The answer of fetch().
	 *
	 * @param bool                                 $ok           Whether an answer arrived.
	 * @param string                               $error        The fixed word of a failure.
	 * @param int                                  $status       The final status.
	 * @param string                               $body         The body.
	 * @param string                               $type         The content type.
	 * @param bool                                 $truncated    Whether the body was cut.
	 * @param array<string, string[]>|null         $headers      The allowlisted headers.
	 * @param string                               $headers_note The word for null headers.
	 * @param string                               $final_url    The cleaned address that gave the final answer.
	 * @param array<int, array{0: int, 1: string}> $chain        The redirects followed.
	 * @param string                               $chain_end    How the chain ended, when it ended badly.
	 * @param int                                  $wait         Seconds until a closed host is ready.
	 * @return array{ok: bool, error: string, status: int, body: string, type: string, truncated: bool, headers: array<string, string[]>|null, headers_note: string, final_url: string, chain: array<int, array{0: int, 1: string}>, chain_end: string, wait: int}
	 */
	private static function answer( bool $ok, string $error, int $status = 0, string $body = '', string $type = '', bool $truncated = false, ?array $headers = null, string $headers_note = 'unavailable', string $final_url = '', array $chain = array(), string $chain_end = '', int $wait = 0 ): array {
		return array(
			'ok'           => $ok,
			'error'        => $error,
			'status'       => $status,
			'body'         => $body,
			'type'         => $type,
			'truncated'    => $truncated,
			'headers'      => $headers,
			'headers_note' => $headers_note,
			'final_url'    => Status::clean( $final_url, 512 ),
			'chain'        => $chain,
			'chain_end'    => $chain_end,
			'wait'         => $wait,
		);
	}
}
