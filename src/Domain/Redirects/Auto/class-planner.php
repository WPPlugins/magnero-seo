<?php
/**
 * What to do with the redirects of an object whose public address changed: a plan, as plain steps, from the ledger and the two addresses.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects\Auto;

/**
 * Turns "this object used to be at one address and is now at another" and the ledger of the object into the steps that keep its redirects safe. A pure
 * function over its arguments: it reads no rule and writes nothing, the adapter does that and judges every step against the real rules before it acts.
 *
 * The steps, in the order they are carried out:
 *  - release: an entry of the ledger whose address is the address the object has now. The object has come back to a place it once left, so the rule that
 *    sends that place away must go (it would send visitors from live content to the old address: a loop with the rule that is made for the address
 *    the object has just left).
 *  - repoint: an entry whose rule points somewhere else than the new address. The rule is changed to point at the new address, so a visitor of an
 *    older address goes to the newest one in one answer (no chain).
 *  - create: the address the object has just left has no entry yet, so a rule from it to the new address is made. An entry that already stands for
 *    that address is repointed instead, never duplicated.
 * An entry that already points at the new address needs nothing. When the two addresses are the same, nothing is planned. An object that was not
 * public before has no address it left (old is null): only the entries of the ledger are brought up to date, for instance when a draft is published
 * at another address than it had before.
 *
 * A step names the address (source), the id of the rule that is already there (rule, null for a create), the address that rule points at now (from, null for
 * a create) and the address it has to point at afterwards (to, null for a release).
 *
 * @phpstan-type Step array{step: string, source: string, rule: int|null, from: string|null, to: string|null}
 */
final class Planner {

	public const RELEASE = 'release';
	public const REPOINT = 'repoint';
	public const CREATE  = 'create';

	/**
	 * Plans the redirects of one change.
	 *
	 * @param string|null $old     The canonical address the object had when it was last public, null when it was not public or it is not known.
	 * @param string      $current The canonical address the object has now.
	 * @param Ledger      $ledger  The ledger of the object.
	 * @return list<Step> The steps, the releases first.
	 */
	public static function plan( ?string $old, string $current, Ledger $ledger ): array {
		if ( null !== $old && $old === $current ) {
			return array();
		}

		$steps = array();

		foreach ( $ledger->entries() as $entry ) {
			if ( $entry['source'] === $current ) {
				$steps[] = array(
					'step'   => self::RELEASE,
					'source' => $entry['source'],
					'rule'   => $entry['rule'],
					'from'   => $entry['target'],
					'to'     => null,
				);
				continue;
			}

			if ( $entry['target'] !== $current ) {
				$steps[] = array(
					'step'   => self::REPOINT,
					'source' => $entry['source'],
					'rule'   => $entry['rule'],
					'from'   => $entry['target'],
					'to'     => $current,
				);
			}
		}

		if ( null !== $old && null === $ledger->find( $old ) ) {
			$steps[] = array(
				'step'   => self::CREATE,
				'source' => $old,
				'rule'   => null,
				'from'   => null,
				'to'     => $current,
			);
		}

		// The releases come first (the sort is stable), so that the address that is live again has no rule before anything is pointed at it.
		usort(
			$steps,
			static fn ( array $first, array $second ): int => ( self::RELEASE === $second['step'] ? 1 : 0 ) <=> ( self::RELEASE === $first['step'] ? 1 : 0 )
		);

		return $steps;
	}
}
