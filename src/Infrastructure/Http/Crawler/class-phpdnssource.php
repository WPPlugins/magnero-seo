<?php
/**
 * The DNS lookups of the link checker, made with PHP's resolver.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\DnsSource;

/**
 * Asks the resolver of the server for the A, AAAA and CNAME records of a name with dns_get_record() and flattens the answer into plain records (the type,
 * the lower-case owner name without a trailing dot, and the address or the target). The name is asked as a fully qualified name (with the trailing dot), so
 * a search domain of the server is never appended to it. It reads no hosts file and makes no connection.
 *
 * Honest limit: PHP has no timeout argument for this call; the resolver's own timeout applies (commonly a few seconds per server). A stalled resolver can
 * therefore take longer than the request budget of one run; the budget is checked before every request, so the run still ends after that one lookup. A
 * failed lookup (an error, or a name the resolver does not know) is the same answer for PHP: ok is false.
 */
final class PhpDnsSource implements DnsSource {

	/**
	 * Most records of one answer. An answer with more records is refused whole (the lookup is "not ok"), never cut.
	 */
	private const MAX_RECORDS = 64;

	/**
	 * The records of a name.
	 *
	 * @param string $name A host name in lower-case ASCII without a trailing dot.
	 * @return array{ok: bool, records: list<array{type: string, host: string, value: string}>}
	 */
	public function lookup( string $name ): array {
		if ( ! function_exists( 'dns_get_record' ) || '' === $name || strlen( $name ) > 253 ) {
			return array(
				'ok'      => false,
				'records' => array(),
			);
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises when a lookup fails, for the length of one call and restored in finally: the warning would put the host name that was asked about into a log.
		set_error_handler( static fn (): bool => true );

		try {
			$answer = dns_get_record( $name . '.', DNS_A | DNS_AAAA | DNS_CNAME );
		} finally {
			restore_error_handler();
		}

		if ( ! is_array( $answer ) ) {
			return array(
				'ok'      => false,
				'records' => array(),
			);
		}

		// The answer is handed over whole or not at all: a larger one is "not ok" (fail closed), never a prefix that would be judged in its name.
		if ( count( $answer ) > self::MAX_RECORDS ) {
			return array(
				'ok'      => false,
				'records' => array(),
			);
		}

		$records = array();

		foreach ( $answer as $record ) {
			if ( ! is_string( $record['type'] ?? null ) || ! is_string( $record['host'] ?? null ) ) {
				continue;
			}

			$value = match ( $record['type'] ) {
				'A' => $record['ip'] ?? null,
				'AAAA' => $record['ipv6'] ?? null,
				'CNAME' => $record['target'] ?? null,
				default => null,
			};

			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			$records[] = array(
				'type'  => $record['type'],
				'host'  => rtrim( strtolower( $record['host'] ), '.' ),
				'value' => rtrim( strtolower( $value ), '.' ),
			);
		}

		return array(
			'ok'      => true,
			'records' => $records,
		);
	}
}
