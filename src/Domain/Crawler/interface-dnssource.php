<?php
/**
 * Where the link checker gets the DNS records of a name from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One lookup of the A, AAAA and CNAME records of a name. The real source asks the resolver of the server; a contract check hands in a scripted one. The
 * answer carries records only (no HTTP, no connection): HostResolver follows the CNAME chain itself, with a bound, and judges every address it finds.
 *
 * The answer must be the WHOLE answer of the resolver: a source that cannot carry all of it (it has its own bound) answers "not ok" and never a prefix, because
 * HostResolver judges what it is given as if it were everything.
 */
interface DnsSource {

	/**
	 * The records of a name.
	 *
	 * @param string $name A host name in lower-case ASCII without a trailing dot.
	 * @return array{ok: bool, records: list<array{type: string, host: string, value: string}>} "ok" is false when the lookup itself failed (no answer, a resolver error); a name with no records at all is ok with an empty list. A record is "A" or "AAAA" with the address as its value, or "CNAME" with the target name as its value; "host" is the name the record belongs to, lower case, without a trailing dot.
	 */
	public function lookup( string $name ): array;
}
