<?php
/**
 * Compares what a page really served with what the product decided (TEC-03).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The comparison of one Observation (the answer of a real request to a public page of the site) with one Expected (the typed decision of the shared resolver and policies),
 * as findings of the live rules of the audit (AuditCatalog::PHASE_HTTP). Every finding is a status and a fixed code (Status): a mismatch is ATTENTION, something that could not
 * be decided is INCONCLUSIVE (with the reason), a check that cannot be made here is UNAVAILABLE, and PASS is given only for something that was really observed and agrees. A
 * request that failed, a body cut at its bound, a page that is not HTML, structured data over its budget or a sitemap that was scanned in part never gives a pass and never
 * proves that something is absent.
 *
 * Which rule carries what (the ids are the ones announced for the HTTP phase, their words are the screen's):
 *
 *  - live_status_codes: the final HTTP status, the robots directives the page really carries (the robots meta tag and the X-Robots-Tag header, both compared with the index and
 *    follow decision of the resolver) and whether a crawler that may not fetch the page (the robots.txt that was really served) could ever see its noindex.
 *  - live_redirect_chains: whether the address the product advertises redirects, and how the chain ends (a loop, too many hops, another site).
 *  - live_canonical: the head identity of the page: the canonical link (count and address, against the canonical the resolver decided) and the title element (count and text).
 *  - live_structured_data: the JSON-LD the page prints (valid JSON, bounds) and whether the address of its page node is the canonical one. A body that was cut never gives a pass (the part that
 *    was not read can hold another block); what was observed in the part that was read (an invalid block, a page node that names another address) stays a finding.
 *  - live_mixed_content: insecure http:// references found in the parsed source of an https page. It describes the source that was parsed, not what a browser executed.
 *  - live_sitemap_status: whether the page is, or is not, in the sitemap the site serves, against what the product expects (decided only from files that were really scanned,
 *    and "absent" only when the whole sitemap was scanned without a gap).
 *
 * A canonical link is a signal that is compared with the product's own decision; no word here says which address a search engine selected. An external canonical address is
 * reported as a value and never requested. Pure: no network, no clock.
 */
final class Consistency {

	public const MEMBER  = 'member';
	public const ABSENT  = 'absent';
	public const UNKNOWN = 'unknown';

	/**
	 * The words of a request that was never sent: the status of such an observation is UNAVAILABLE, not INCONCLUSIVE.
	 */
	private const NO_REQUEST = array( 'unsupported_transport', 'unsupported_proxy', 'external_blocked', 'unsafe_address', 'not_enabled', 'not_permitted', 'object_gone', 'object_not_public', 'object_unsupported', 'url_unusable', 'origin_mismatch', 'sensitive_query', 'budget', 'lease_lost', 'unsupported_port', 'unsupported_scheme', 'invalid_url', 'local_only', 'unsupported_idn', 'rate_wait', 'rate_unreadable' );

	/**
	 * Judges one observed page.
	 *
	 * @param Expected                  $expected The decision of the product.
	 * @param Observation               $seen     What the request observed.
	 * @param array<string, mixed>      $member   Whether the page is in the sitemap that was scanned (MEMBER, ABSENT or UNKNOWN, and why when unknown).
	 * @param array<string, mixed>|null $blocked  Whether the robots.txt that was really served keeps a neutral crawler and Googlebot away from the page (true blocked, false allowed, null undecided); null when no robots.txt was read.
	 * @return Finding[]
	 *
	 * @phpstan-param array{state: string, reason: string} $member
	 * @phpstan-param array{any: bool|null, googlebot: bool|null}|null $blocked
	 */
	public static function judge( Expected $expected, Observation $seen, array $member, ?array $blocked ): array {
		return array_merge(
			self::status( $expected, $seen, $blocked ),
			self::redirects( $seen ),
			self::canonical( $expected, $seen ),
			self::structured( $expected, $seen ),
			self::mixed( $expected, $seen ),
			self::sitemap( $expected, $member )
		);
	}

	/**
	 * The worst status of each rule among findings (ATTENTION, then INCONCLUSIVE, then UNAVAILABLE, then PASS); a rule without a finding is not in the answer.
	 *
	 * @param Finding[] $findings The findings.
	 * @return array<string, string>
	 */
	public static function by_rule( array $findings ): array {
		$rank = array(
			Status::ATTENTION    => 4,
			Status::INCONCLUSIVE => 3,
			Status::UNAVAILABLE  => 2,
			Status::NOT_RUN      => 1,
			Status::PASS         => 0,
		);
		$out  = array();

		foreach ( $findings as $finding ) {
			if ( ! isset( $out[ $finding->rule ] ) || $rank[ $finding->status ] > $rank[ $out[ $finding->rule ] ] ) {
				$out[ $finding->rule ] = $finding->status;
			}
		}

		return $out;
	}

	/**
	 * The status, the robots directives and the crawl block of the page.
	 *
	 * @param Expected                                         $expected The decision.
	 * @param Observation                                      $seen     The observation.
	 * @param array{any: bool|null, googlebot: bool|null}|null $blocked  The robots.txt verdict, null when none was read.
	 * @return Finding[]
	 */
	private static function status( Expected $expected, Observation $seen, ?array $blocked ): array {
		$rule = 'live_status_codes';

		if ( ! $seen->is_answered() ) {
			return array( self::failure( $rule, $seen->error ) );
		}

		$status = $seen->status;
		$out    = array();

		if ( $status >= 200 && $status < 300 ) {
			$out[] = new Finding( $rule, Status::PASS );
		} elseif ( $status >= 300 && $status < 400 ) {
			$out[] = new Finding( $rule, Status::INCONCLUSIVE, 'redirect_not_followed', (string) $status );
		} else {
			$out[] = match ( true ) {
				404 === $status => new Finding( $rule, Status::ATTENTION, 'not_found', '404' ),
				410 === $status => new Finding( $rule, Status::ATTENTION, 'gone', '410' ),
				401 === $status => new Finding( $rule, Status::INCONCLUSIVE, 'unauthorized', '401' ),
				403 === $status => new Finding( $rule, Status::INCONCLUSIVE, 'forbidden', '403' ),
				429 === $status => new Finding( $rule, Status::INCONCLUSIVE, 'rate_limited', '429' ),
				$status >= 400 && $status < 500 => new Finding( $rule, Status::INCONCLUSIVE, 'client_error', (string) $status ),
				$status >= 500 && $status < 600 => new Finding( $rule, Status::INCONCLUSIVE, 'server_error', (string) $status ),
				default => new Finding( $rule, Status::INCONCLUSIVE, 'transport_error', (string) $status ),
			};
		}

		return $seen->is_ok() ? array_merge( $out, self::directives( $expected, $seen, $blocked ) ) : $out;
	}

	/**
	 * The robots directives of an answered page and the crawl block.
	 *
	 * @param Expected                                         $expected The decision.
	 * @param Observation                                      $seen     The observation of a successful answer.
	 * @param array{any: bool|null, googlebot: bool|null}|null $blocked  The robots.txt verdict, null when none was read.
	 * @return Finding[]
	 */
	private static function directives( Expected $expected, Observation $seen, ?array $blocked ): array {
		$rule  = 'live_status_codes';
		$out   = array();
		$facts = $seen->facts;
		$meta  = $facts instanceof PageFacts ? RobotsTokens::effective( $facts->robots ) : null;
		$head  = null === $seen->headers ? null : RobotsTokens::effective( $seen->headers['x-robots-tag'] ?? array() );

		if ( null === $head ) {
			$out[] = new Finding( $rule, Status::INCONCLUSIVE, 'x_robots_unavailable', $seen->headers_note );
		}

		$read_all = null !== $meta && null !== $head && $facts instanceof PageFacts && $facts->head_closed && ! $facts->truncated;
		$noindex  = ( null !== $meta && $meta['noindex'] ) || ( null !== $head && $head['noindex'] );
		$nofollow = ( null !== $meta && $meta['nofollow'] ) || ( null !== $head && $head['nofollow'] );
		$where    = self::where( null !== $meta && $meta['noindex'], null !== $head && $head['noindex'] );
		$follow   = self::where( null !== $meta && $meta['nofollow'], null !== $head && $head['nofollow'] );

		if ( ! $expected->noindex && $noindex ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'robots_noindex_unexpected', $where );
		} elseif ( $expected->noindex && ! $noindex ) {
			$out[] = $read_all ? new Finding( $rule, Status::ATTENTION, 'robots_noindex_missing' ) : new Finding( $rule, Status::INCONCLUSIVE, 'robots_not_fully_read' );
		}

		if ( ! $expected->nofollow && $nofollow ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'robots_nofollow_unexpected', $follow );
		} elseif ( $expected->nofollow && ! $nofollow ) {
			$out[] = $read_all ? new Finding( $rule, Status::ATTENTION, 'robots_nofollow_missing' ) : new Finding( $rule, Status::INCONCLUSIVE, 'robots_not_fully_read' );
		}

		if ( $expected->noindex || $noindex ) {
			$out[] = self::crawl_block( $blocked );
		}

		return $out;
	}

	/**
	 * Whether a noindex page can be seen by a crawler that the robots.txt keeps away.
	 *
	 * @param array{any: bool|null, googlebot: bool|null}|null $blocked The robots.txt verdict, null when none was read.
	 */
	private static function crawl_block( ?array $blocked ): Finding {
		$rule = 'live_status_codes';

		if ( null === $blocked ) {
			return new Finding( $rule, Status::INCONCLUSIVE, 'robots_txt_unknown' );
		}

		if ( true === $blocked['any'] || true === $blocked['googlebot'] ) {
			return new Finding( $rule, Status::ATTENTION, 'noindex_disallowed', true === $blocked['any'] ? 'any' : 'googlebot' );
		}

		if ( null === $blocked['any'] || null === $blocked['googlebot'] ) {
			return new Finding( $rule, Status::INCONCLUSIVE, 'robots_rules_undecided' );
		}

		return new Finding( $rule, Status::PASS );
	}

	/**
	 * The redirect chain of the page.
	 *
	 * @param Observation $seen The observation.
	 * @return Finding[]
	 */
	private static function redirects( Observation $seen ): array {
		$rule = 'live_redirect_chains';

		if ( ! $seen->is_answered() && array() === $seen->chain ) {
			return array( self::failure( $rule, $seen->error ) );
		}

		$hops = count( $seen->chain );

		return array(
			match ( $seen->chain_end ) {
				Observation::END_LOOP => new Finding( $rule, Status::ATTENTION, 'redirect_loop', (string) $hops ),
				Observation::END_TOO_MANY => new Finding( $rule, Status::ATTENTION, 'redirect_too_many', (string) $hops ),
				Observation::END_OFFSITE => new Finding( $rule, Status::ATTENTION, 'redirect_offsite', Status::clean( $seen->final_url ) ),
				Observation::END_INVALID, Observation::END_UNSAFE => new Finding( $rule, Status::INCONCLUSIVE, 'redirect_unusable', (string) $hops ),
				Observation::END_BUDGET => new Finding( $rule, Status::INCONCLUSIVE, 'budget_stopped', (string) $hops ),
				default => 0 === $hops ? new Finding( $rule, Status::PASS ) : new Finding( $rule, Status::ATTENTION, 'redirects', $hops . ' > ' . Status::clean( $seen->final_url, 160 ) ),
			},
		);
	}

	/**
	 * The canonical link and the title of the head.
	 *
	 * @param Expected    $expected The decision.
	 * @param Observation $seen     The observation.
	 * @return Finding[]
	 */
	private static function canonical( Expected $expected, Observation $seen ): array {
		$rule = 'live_canonical';

		if ( ! $seen->is_answered() ) {
			return array( self::failure( $rule, $seen->error ) );
		}

		if ( ! $seen->is_ok() ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'page_not_ok', (string) $seen->status ) );
		}

		$facts = $seen->facts;

		if ( ! $facts instanceof PageFacts ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, Status::is_word( $seen->facts_note ) ? $seen->facts_note : 'not_parsed' ) );
		}

		if ( ! $facts->head_closed ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, $facts->truncated ? 'head_truncated' : 'head_not_closed' ) );
		}

		return array_merge( self::canonical_link( $expected, $seen, $facts ), self::title( $expected, $facts ) );
	}

	/**
	 * The canonical link of a page whose head was read.
	 *
	 * @param Expected    $expected The decision.
	 * @param Observation $seen     The observation.
	 * @param PageFacts   $facts    The facts of the head.
	 * @return Finding[]
	 */
	private static function canonical_link( Expected $expected, Observation $seen, PageFacts $facts ): array {
		$rule = 'live_canonical';

		if ( 0 === $facts->canonical_count ) {
			return array( null === $expected->canonical ? new Finding( $rule, Status::PASS ) : new Finding( $rule, Status::ATTENTION, 'canonical_missing' ) );
		}

		if ( $facts->canonical_count > 1 ) {
			return array( new Finding( $rule, Status::ATTENTION, 'canonical_multiple', Status::clean( implode( ' | ', array_slice( $facts->canonicals, 0, 2 ) ) ) ) );
		}

		$found = self::normalize( $facts->canonicals[0] ?? '' );

		if ( null === $expected->canonical ) {
			// The product writes no canonical on a page it asks not to index; one that points at the page itself is harmless, one that points elsewhere is a mixed signal.
			$own = self::normalize( '' !== $seen->final_url ? $seen->final_url : $expected->url );

			return array( $found === $own ? new Finding( $rule, Status::PASS ) : new Finding( $rule, Status::ATTENTION, 'canonical_conflicts_noindex', Status::clean( $facts->canonicals[0] ?? '' ) ) );
		}

		$wanted = self::normalize( $expected->canonical );

		return array( $found === $wanted ? new Finding( $rule, Status::PASS ) : new Finding( $rule, Status::ATTENTION, 'canonical_differs', Status::clean( $facts->canonicals[0] ?? '' ) ) );
	}

	/**
	 * The title element of a page whose head was read.
	 *
	 * @param Expected  $expected The decision.
	 * @param PageFacts $facts    The facts of the head.
	 * @return Finding[]
	 */
	private static function title( Expected $expected, PageFacts $facts ): array {
		$rule = 'live_canonical';

		if ( 0 === $facts->title_count ) {
			return array( new Finding( $rule, Status::ATTENTION, 'title_missing' ) );
		}

		if ( $facts->title_count > 1 ) {
			return array( new Finding( $rule, Status::ATTENTION, 'title_multiple', (string) $facts->title_count ) );
		}

		$wanted = Status::clean( $expected->title, 300 );
		$found  = Status::clean( $facts->titles[0] ?? '', 300 );

		if ( '' !== $wanted && $found !== $wanted ) {
			return array( new Finding( $rule, Status::ATTENTION, 'title_differs', $found ) );
		}

		return array( new Finding( $rule, Status::PASS ) );
	}

	/**
	 * The structured data of the page.
	 *
	 * @param Expected    $expected The decision.
	 * @param Observation $seen     The observation.
	 * @return Finding[]
	 */
	private static function structured( Expected $expected, Observation $seen ): array {
		$rule = 'live_structured_data';

		if ( ! $seen->is_answered() ) {
			return array( self::failure( $rule, $seen->error ) );
		}

		if ( ! $seen->is_ok() ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'page_not_ok', (string) $seen->status ) );
		}

		$facts = $seen->facts;

		if ( ! $facts instanceof PageFacts ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, Status::is_word( $seen->facts_note ) ? $seen->facts_note : 'not_parsed' ) );
		}

		$data = $facts->jsonld;

		if ( $data['over'] ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'jsonld_over_budget' ) );
		}

		if ( $data['invalid'] > 0 ) {
			return array( new Finding( $rule, Status::ATTENTION, 'jsonld_invalid', (string) $data['invalid'] ) );
		}

		// What was observed stays a finding whatever was not read (a block that is not valid JSON, a page node that names another address, see below). What was NOT observed is never a pass: a body that
		// was cut at its bound can hold another block after the cut, a broken one among them, so only a body that was read whole can give a pass.
		if ( ! $expected->schema ) {
			return array( $facts->truncated ? new Finding( $rule, Status::INCONCLUSIVE, 'body_truncated' ) : new Finding( $rule, Status::PASS, '', 'not_expected' ) );
		}

		if ( 0 === $data['blocks'] ) {
			return array( $facts->truncated ? new Finding( $rule, Status::INCONCLUSIVE, 'body_truncated' ) : new Finding( $rule, Status::ATTENTION, 'schema_missing' ) );
		}

		if ( array() === $data['urls'] ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'no_page_node' ) );
		}

		$reference = 1 === $facts->canonical_count ? self::normalize( $facts->canonicals[0] ?? '' ) : self::normalize( $expected->canonical ?? $expected->url );

		foreach ( $data['urls'] as $url ) {
			if ( self::normalize( $url ) === $reference ) {
				return array( $facts->truncated ? new Finding( $rule, Status::INCONCLUSIVE, 'body_truncated' ) : new Finding( $rule, Status::PASS ) );
			}
		}

		return array( new Finding( $rule, Status::ATTENTION, 'schema_url_differs', Status::clean( (string) $data['urls'][0] ) ) );
	}

	/**
	 * The insecure references of an https page.
	 *
	 * @param Expected    $expected The decision.
	 * @param Observation $seen     The observation.
	 * @return Finding[]
	 */
	private static function mixed( Expected $expected, Observation $seen ): array {
		$rule = 'live_mixed_content';

		if ( ! $seen->is_answered() ) {
			return array( self::failure( $rule, $seen->error ) );
		}

		$https = '' !== $seen->final_url ? 1 === preg_match( '#\Ahttps://#i', $seen->final_url ) : $expected->https;

		if ( ! $https ) {
			return array( new Finding( $rule, Status::UNAVAILABLE, 'page_not_https' ) );
		}

		if ( ! $seen->is_ok() ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'page_not_ok', (string) $seen->status ) );
		}

		$facts = $seen->facts;

		if ( ! $facts instanceof PageFacts ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, Status::is_word( $seen->facts_note ) ? $seen->facts_note : 'not_parsed' ) );
		}

		if ( $facts->insecure['count'] > 0 ) {
			return array( new Finding( $rule, Status::ATTENTION, 'mixed_content', $facts->insecure['count'] . ' > ' . Status::clean( (string) ( $facts->insecure['samples'][0] ?? '' ), 160 ) ) );
		}

		return array( $facts->truncated ? new Finding( $rule, Status::INCONCLUSIVE, 'body_truncated' ) : new Finding( $rule, Status::PASS ) );
	}

	/**
	 * Whether the page is in the sitemap that was scanned.
	 *
	 * @param Expected                             $expected The decision.
	 * @param array{state: string, reason: string} $member   The membership answer.
	 * @return Finding[]
	 */
	private static function sitemap( Expected $expected, array $member ): array {
		$rule = 'live_sitemap_status';

		if ( null === $expected->sitemap ) {
			return array( new Finding( $rule, Status::UNAVAILABLE, 'sitemap_not_served' ) );
		}

		if ( self::UNKNOWN === $member['state'] ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, Status::is_word( $member['reason'] ) ? $member['reason'] : 'sitemap_not_scanned' ) );
		}

		$listed = self::MEMBER === $member['state'];

		if ( $listed === $expected->sitemap ) {
			return array( new Finding( $rule, Status::PASS ) );
		}

		return array( $listed ? new Finding( $rule, Status::ATTENTION, 'sitemap_unexpected_member' ) : new Finding( $rule, Status::ATTENTION, 'sitemap_missing_member' ) );
	}

	/**
	 * The finding of a request that was not answered: UNAVAILABLE for a request that was never sent (a gate stopped it), INCONCLUSIVE for a request that failed on the way.
	 *
	 * @param string $rule  The rule.
	 * @param string $error The fixed word of the failure.
	 */
	public static function failure( string $rule, string $error ): Finding {
		$code = Status::is_word( $error ) ? $error : 'transport_error';

		return new Finding( $rule, in_array( $code, self::NO_REQUEST, true ) ? Status::UNAVAILABLE : Status::INCONCLUSIVE, $code );
	}

	/**
	 * Where a directive was seen.
	 *
	 * @param bool $meta   Whether the meta tag has it.
	 * @param bool $header Whether the header has it.
	 */
	private static function where( bool $meta, bool $header ): string {
		return match ( true ) {
			$meta && $header => 'meta_and_header',
			$meta => 'meta',
			$header => 'header',
			default => '',
		};
	}

	/**
	 * An address in the form two addresses are compared in: no fragment, the scheme and the host in lower case, the rest exactly as written (no repair of a slash or a case).
	 *
	 * @param string $url An address as written.
	 */
	public static function normalize( string $url ): string {
		$url = trim( $url );
		$cut = strpos( $url, '#' );

		if ( false !== $cut ) {
			$url = substr( $url, 0, $cut );
		}

		return (string) preg_replace_callback(
			'#\A(https?)://([^/?]*)#i',
			static fn ( array $found ): string => strtolower( $found[1] ) . '://' . strtolower( $found[2] ),
			$url
		);
	}
}
