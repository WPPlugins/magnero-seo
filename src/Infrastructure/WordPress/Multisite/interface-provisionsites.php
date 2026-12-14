<?php
/**
 * The existing sites of one network, as the provisioning job reads and prepares them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite;

/**
 * The source of the network provisioning job: which sites a network has (a stable upper bound and keyset pages, never an offset) and the preparation of one site. It is created inside the
 * main-site scope of one network and answers for that network only. Every method is impure: it reads WordPress and the database, and none of them may be cached by a caller between calls.
 */
interface ProvisionSites {

	/**
	 * Whether the source is usable right now: the scope it was made in still holds and the plugin is still active in its network. A false is "cannot say", never a successful no-op.
	 *
	 * @phpstan-impure
	 */
	public function ready(): bool;

	/**
	 * The largest site ID of the network (0 when the network has no site, which was proved), or null when it cannot be said.
	 *
	 * @phpstan-impure
	 */
	public function ceiling(): ?int;

	/**
	 * The next site IDs of the network after $after and up to $ceiling, ascending, at most $limit of them (1 to 25); an empty list is a proved empty page and null is "cannot say".
	 *
	 * @param int $after   Last site ID already handled (0 at the start).
	 * @param int $ceiling Largest site ID to include.
	 * @param int $limit   Most IDs to answer.
	 * @return list<int>|null
	 *
	 * @phpstan-impure
	 */
	public function page( int $after, int $ceiling, int $limit ): ?array;

	/**
	 * Prepares the schema of one site and says what happened: a status word (verified, skipped, failed or the status of the schema result) and a fixed reason; never text of an exception.
	 *
	 * @param int $blog The site ID.
	 * @return array{status: string, reason: string}
	 *
	 * @phpstan-impure
	 */
	public function provision( int $blog ): array;
}
