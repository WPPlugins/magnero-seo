<?php
/**
 * The requests of the site as a whole: the served robots.txt and the served sitemap files (MAP-09, TEC-02).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Crawler\RobotsRules;
use MagneroSEO\Domain\Diagnostics\Consistency;
use MagneroSEO\Domain\Diagnostics\Finding;
use MagneroSEO\Domain\Diagnostics\Membership;
use MagneroSEO\Domain\Diagnostics\RobotsReader;
use MagneroSEO\Domain\Diagnostics\SitemapReader;
use MagneroSEO\Domain\Diagnostics\Status;
use MagneroSEO\Domain\Diagnostics\VirtualRules;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Each method makes the requests of one probe through the Observer (so every request is gated, pinned, rate limited and counted) and turns the answers into what the screens
 * and the tools keep: a bounded observation made of fixed words, numbers and cleaned addresses, and findings of the live rules (Status). The observation of the robots.txt carries the
 * configuration epoch of the gate it was requested under, so that a screen can tell that it is of an earlier configuration after a switch (an explicit check has no run to say so). What a
 * probe asks for is fixed by the product, never by a caller:
 *
 *  - robots(): the file at the ROOT of the home origin (the scheme, host and port of the home address and the literal path /robots.txt: never the folder of the home address,
 *    never the address of WordPress when it lives in a sub folder). It is fetched without consulting any robots policy: a policy that has not been fetched yet cannot decide
 *    whether the file that holds it may be fetched. What was SERVED is compared with the text WordPress would generate (RobotsPreview) and with the lines the product is
 *    expected to add (Inventory): a line or a block that is missing is reported with the heuristic of a physical file next to it, never as a proof of who served the file. The
 *    body is parsed for what it really says (sitemap lines, groups, a rule that keeps every crawler away from the site); a configuration is never read as delivery.
 *  - endpoint(): the index of one sitemap the product is expected to serve (general, news, video). An endpoint that is not served is NOT requested and contributes nothing.
 *  - child(): one child file of the general sitemap index, parsed into the digests that answer "is this page in the sitemap?" (Membership). Nothing of the body is kept.
 *
 * A request that a gate stopped (the budget, the host rate, the lease, a switch, a right) is returned with its word in "stopped" so that the caller ends its tick; a network
 * failure is a finding (inconclusive) and does not stop anything. Nothing is persisted here.
 */
final class Probes {

	/**
	 * The words of a request that a gate stopped before it was sent: the caller ends its tick on them.
	 */
	public const STOPS = array( 'budget', 'rate_wait', 'rate_unreadable', 'lease_lost', 'not_enabled', 'not_permitted', 'unsupported_transport', 'unsupported_proxy', 'external_blocked' );

	/**
	 * The content types a sitemap file may be served with.
	 */
	private const XML_TYPES = array( 'application/xml', 'text/xml' );

	/**
	 * Creates the probes.
	 *
	 * @param Observer      $observer  The gated requester that follows redirects.
	 * @param RobotsPreview $preview   The generated robots.txt and the physical file hint.
	 * @param Inventory     $inventory The sitemap endpoints the product is expected to serve.
	 * @param Context       $context   The time.
	 */
	public function __construct(
		private readonly Observer $observer,
		private readonly RobotsPreview $preview,
		private readonly Inventory $inventory,
		private readonly Context $context,
	) {
	}

	/**
	 * The address of the robots.txt at the root of the home origin, null when the home address is not usable.
	 */
	public function robots_url(): ?string {
		$parts = wp_parse_url( home_url( '/' ) );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}

		return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/robots.txt';
	}

	/**
	 * Requests the served robots.txt and judges it.
	 *
	 * @param RequestGate  $gate     What the caller binds to every request.
	 * @param VirtualRules $authored The authored rules of the module (empty for none).
	 * @param bool         $module   Whether the module is on (its block is expected in the served text only then).
	 * @return array{observation: array<string, mixed>, findings: Finding[], wait: int, stopped: string}
	 */
	public function robots( RequestGate $gate, VirtualRules $authored, bool $module ): array {
		$rule = 'live_robots_txt';
		$url  = $this->robots_url();
		$now  = $this->context->now();

		if ( null === $url ) {
			$finding = new Finding( $rule, Status::UNAVAILABLE, 'url_unusable' );

			return array(
				'observation' => self::failed_observation( $now, $gate->epoch, 'url_unusable', array( $finding ) ),
				'findings'    => array( $finding ),
				'wait'        => 0,
				'stopped'     => '',
			);
		}

		$got = $this->observer->fetch( $url, PageFetcher::ROBOTS, $gate, true );

		if ( ! $got['ok'] ) {
			$finding = Consistency::failure( $rule, $got['error'] );

			return array(
				'observation' => self::failed_observation( $now, $gate->epoch, $got['error'], array( $finding ) ),
				'findings'    => array( $finding ),
				'wait'        => $got['wait'],
				'stopped'     => in_array( $got['error'], self::STOPS, true ) ? $got['error'] : '',
			);
		}

		$physical  = $this->preview->physical_file_hint();
		$expected  = $this->inventory->lines();
		$readable  = '' === $got['chain_end'] && $got['status'] >= 200 && $got['status'] < 300;
		$facts     = $readable ? RobotsReader::read( $got['body'] ) : null;
		$findings  = self::judge_robots( $got, $facts, $expected, $authored, $module, $physical );
		$generated = RobotsReader::read( $this->preview->generated() );
		$neutral   = null !== $facts && ! $got['truncated'] ? RobotsRules::parse( $got['body'], 'magnero-seo-diagnostic' ) : null;
		$google    = null !== $facts && ! $got['truncated'] ? RobotsRules::parse( $got['body'], 'Googlebot' ) : null;

		$observation = array(
			'at'            => $now,
			'epoch'         => $gate->epoch,
			'state'         => 'answered',
			'error'         => '',
			'status'        => $got['status'],
			'type'          => Status::clean( $got['type'], 64 ),
			'final'         => $got['final_url'],
			'truncated'     => $got['truncated'],
			'chain'         => array_slice( $got['chain'], 0, 5 ),
			'chain_end'     => $got['chain_end'],
			'bytes'         => null === $facts ? 0 : $facts['bytes'],
			'digest'        => null === $facts ? '' : $facts['digest'],
			'lines'         => null === $facts ? 0 : $facts['lines'],
			'groups'        => null === $facts ? 0 : $facts['groups'],
			'sitemaps'      => null === $facts ? array() : array_map( static fn ( string $address ): string => Status::clean( $address, 512 ), array_slice( $facts['sitemaps'], 0, 20 ) ),
			'sitemap_lines' => null === $facts ? 0 : $facts['sitemap_lines'],
			'agents'        => null === $facts ? array() : $facts['agents'],
			'own_block'     => null !== $facts && $facts['own_block'],
			'html'          => null !== $facts && $facts['html'],
			'blocks_all'    => null === $facts ? null : $facts['blocks_all'],
			'blocks_all_g'  => null === $facts ? null : $facts['blocks_all_googlebot'],
			'physical'      => $physical,
			'generated'     => $generated['digest'],
			'expected'      => array_map( static fn ( string $address ): string => Status::clean( $address, 512 ), array_slice( $expected, 0, 10 ) ),
			'f'             => array_map( static fn ( Finding $finding ): array => $finding->to_array(), $findings ),
			'rules'         => $neutral instanceof RobotsRules ? $neutral->to_stored() : null,
			'rules_g'       => $google instanceof RobotsRules ? $google->to_stored() : null,
		);

		return array(
			'observation' => $observation,
			'findings'    => $findings,
			'wait'        => 0,
			'stopped'     => '',
		);
	}

	/**
	 * Requests the index of one sitemap endpoint and judges it. An endpoint that is not served is not requested.
	 *
	 * @param array{kind: string, url: string, serving: bool, line: bool} $endpoint The endpoint of the inventory.
	 * @param RequestGate                                                 $gate     What the caller binds to every request.
	 * @return array{entry: array<string, mixed>, finding: Finding|null, parsed: array<string, mixed>|null, wait: int, stopped: string}
	 */
	public function endpoint( array $endpoint, RequestGate $gate ): array {
		$base = array(
			'k'  => $endpoint['kind'],
			'u'  => Status::clean( $endpoint['url'], 300 ),
			'sv' => $endpoint['serving'],
			'ln' => $endpoint['line'],
			'st' => 0,
			'ty' => '',
			'ok' => false,
			'n'  => 0,
			'rs' => 'not_served',
			'cs' => Status::UNAVAILABLE,
		);

		if ( ! $endpoint['serving'] ) {
			return array(
				'entry'   => $base,
				'finding' => null,
				'parsed'  => null,
				'wait'    => 0,
				'stopped' => '',
			);
		}

		$unit = $this->unit( $endpoint['url'], $gate );

		return array(
			'entry'   => array_merge(
				$base,
				array(
					'st' => $unit['status'],
					'ty' => Status::clean( $unit['type'], 64 ),
					'ok' => Status::PASS === $unit['finding']->status,
					'n'  => null === $unit['parsed'] ? 0 : $unit['parsed']['count'],
					'rs' => $unit['finding']->code,
					'cs' => $unit['finding']->status,
				)
			),
			'finding' => $unit['finding'],
			'parsed'  => $unit['parsed'],
			'wait'    => $unit['wait'],
			'stopped' => $unit['stopped'],
		);
	}

	/**
	 * Requests one child file of the general sitemap index and reduces it to its digests.
	 *
	 * @param string      $url  The address of the child file (taken from the index that was served).
	 * @param RequestGate $gate What the caller binds to every request.
	 * @return array{key: string, status: int, count: int, over: bool, digests: string, ok: bool, finding: Finding, wait: int, stopped: string}
	 */
	public function child( string $url, RequestGate $gate ): array {
		$unit    = $this->unit( $url, $gate );
		$parsed  = $unit['parsed'];
		$urlset  = null !== $parsed && SitemapReader::URLSET === $parsed['kind'];
		$finding = $unit['finding'];

		if ( null !== $parsed && ! $urlset && Status::PASS === $finding->status ) {
			$finding = new Finding( $finding->rule, Status::ATTENTION, 'sitemap_nested_index' );
		}

		return array(
			'key'     => Membership::key_of( $url ),
			'status'  => $unit['status'],
			'count'   => $urlset ? $parsed['count'] : 0,
			'over'    => $unit['truncated'] || ( null !== $parsed && $parsed['over'] ),
			'digests' => $urlset ? $parsed['digests'] : '',
			'ok'      => $urlset && Status::PASS === $finding->status,
			'finding' => $finding,
			'wait'    => $unit['wait'],
			'stopped' => $unit['stopped'],
		);
	}

	/**
	 * Requests one sitemap document of the site and judges what came back.
	 *
	 * @param string      $url  The address.
	 * @param RequestGate $gate What the caller binds to every request.
	 * @return array{status: int, type: string, truncated: bool, parsed: array<string, mixed>|null, finding: Finding, wait: int, stopped: string}
	 */
	private function unit( string $url, RequestGate $gate ): array {
		$rule   = 'live_sitemap_status';
		$got    = $this->observer->fetch( $url, PageFetcher::DOCUMENT, $gate, true );
		$parsed = null;

		if ( ! $got['ok'] ) {
			$finding = Consistency::failure( $rule, $got['error'] );
		} elseif ( '' !== $got['chain_end'] ) {
			$finding = new Finding( $rule, Status::INCONCLUSIVE, 'redirect_not_followed', $got['chain_end'] );
		} elseif ( $got['status'] >= 200 && $got['status'] < 300 ) {
			$finding = $this->judge_document( $rule, $got, $parsed );
		} else {
			$finding = new Finding( $rule, 404 === $got['status'] || 410 === $got['status'] ? Status::ATTENTION : Status::INCONCLUSIVE, self::status_code( $got['status'] ), (string) $got['status'] );
		}

		return array(
			'status'    => $got['status'],
			'type'      => $got['type'],
			'truncated' => $got['ok'] && $got['truncated'],
			'parsed'    => $parsed,
			'finding'   => $finding,
			'wait'      => $got['wait'],
			'stopped'   => ! $got['ok'] && in_array( $got['error'], self::STOPS, true ) ? $got['error'] : '',
		);
	}

	/**
	 * Judges the body of a sitemap document that was answered with a 2xx.
	 *
	 * @param string                    $rule   The rule.
	 * @param array<string, mixed>      $got    The answer of the observer.
	 * @param array<string, mixed>|null $parsed The parse of the document (set when it was parsed).
	 */
	private function judge_document( string $rule, array $got, ?array &$parsed ): Finding {
		if ( $got['truncated'] ) {
			return new Finding( $rule, Status::INCONCLUSIVE, 'sitemap_truncated' );
		}

		if ( ! in_array( $got['type'], self::XML_TYPES, true ) ) {
			return new Finding( $rule, Status::ATTENTION, 'sitemap_type', Status::clean( (string) $got['type'], 64 ) );
		}

		$parsed = SitemapReader::read( (string) $got['body'] );

		if ( $parsed['ok'] ) {
			return new Finding( $rule, Status::PASS );
		}

		$status = match ( $parsed['reason'] ) {
			'xml_unavailable' => Status::UNAVAILABLE,
			'body_too_large' => Status::INCONCLUSIVE,
			default => Status::ATTENTION,
		};

		return new Finding( $rule, $status, $parsed['reason'] );
	}

	/**
	 * Judges what a robots.txt request answered.
	 *
	 * @param array<string, mixed>      $got       The answer of the observer.
	 * @param array<string, mixed>|null $facts     The facts of the body (RobotsReader), null when the body was not read.
	 * @param string[]                  $expected  The lines the product is expected to add.
	 * @param VirtualRules              $authored  The authored rules.
	 * @param bool                      $module    Whether the module is on.
	 * @param bool|null                 $physical  The physical file hint.
	 * @return Finding[]
	 */
	private static function judge_robots( array $got, ?array $facts, array $expected, VirtualRules $authored, bool $module, ?bool $physical ): array {
		$rule   = 'live_robots_txt';
		$status = (int) $got['status'];

		if ( '' !== $got['chain_end'] ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'redirect_not_followed', (string) $got['chain_end'] ) );
		}

		if ( $status < 200 || $status >= 300 ) {
			return array( new Finding( $rule, 404 === $status || 410 === $status ? Status::ATTENTION : Status::INCONCLUSIVE, 404 === $status || 410 === $status ? 'robots_not_served' : self::status_code( $status ), (string) $status ) );
		}

		if ( $got['truncated'] || null === $facts ) {
			return array( new Finding( $rule, Status::INCONCLUSIVE, 'robots_truncated' ) );
		}

		$out = array();

		if ( $facts['html'] ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'robots_html' );
		} elseif ( 'text/plain' !== $got['type'] ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'robots_type', Status::clean( (string) $got['type'], 64 ) );
		}

		if ( true === $facts['blocks_all'] || true === $facts['blocks_all_googlebot'] ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'robots_blocks_all', true === $facts['blocks_all'] ? 'any' : 'googlebot' );
		}

		foreach ( $expected as $line ) {
			if ( ! in_array( $line, $facts['sitemaps'], true ) ) {
				$out[] = new Finding( $rule, Status::ATTENTION, 'sitemap_line_missing', Status::clean( $line, 160 ) );

				break;
			}
		}

		if ( $module && ! $authored->is_empty() && ! $facts['own_block'] ) {
			$out[] = new Finding( $rule, Status::ATTENTION, 'virtual_rules_not_served', true === $physical ? 'physical_file' : 'unknown' );
		}

		return array() === $out ? array( new Finding( $rule, Status::PASS ) ) : $out;
	}

	/**
	 * The fixed word of a status that is not a success.
	 *
	 * @param int $status The HTTP status.
	 */
	private static function status_code( int $status ): string {
		return match ( true ) {
			404 === $status => 'not_found',
			410 === $status => 'gone',
			401 === $status => 'unauthorized',
			403 === $status => 'forbidden',
			429 === $status => 'rate_limited',
			$status >= 400 && $status < 500 => 'client_error',
			$status >= 500 && $status < 600 => 'server_error',
			default => 'transport_error',
		};
	}

	/**
	 * The observation of a request that was not answered.
	 *
	 * @param int       $now      Unix time.
	 * @param int|null  $epoch    The configuration epoch of the gate the request was made under, null for none.
	 * @param string    $error    The fixed word of the failure.
	 * @param Finding[] $findings The findings.
	 * @return array<string, mixed>
	 */
	private static function failed_observation( int $now, ?int $epoch, string $error, array $findings ): array {
		return array(
			'at'    => $now,
			'epoch' => $epoch,
			'state' => 'failed',
			'error' => Status::is_word( $error ) ? $error : 'transport_error',
			'f'     => array_map( static fn ( Finding $finding ): array => $finding->to_array(), $findings ),
		);
	}
}
