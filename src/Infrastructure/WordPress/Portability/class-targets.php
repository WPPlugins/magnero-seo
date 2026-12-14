<?php
/**
 * The targets of the engine, by kind and by what the write is for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;

/**
 * A map from a key to a Target. The SEO document is written by three kinds of operation (an import, a CSV import, a bulk edit) and taken back by their
 * rollback; each of them announces its writes under its own source (see WriteContext), so the key of an SEO item is "seo:" and the kind of the operation
 * ("seo:import", "seo:csv", "seo:bulk") or "seo:rollback" for a rollback. Every other target has one key, its own word ("focus", "schema", "rule",
 * "option"), with one addition: the focus document and the schema entries of a post can also be written by the RESTORE of a revision, which is not the same
 * write as an import (a restore puts an earlier value back, field by field, and says so in its revision), so an item of those two targets in an operation
 * of the kind "restore" looks for "focus:restore" or "schema:restore" first, for the apply AND for the rollback of that operation (the target itself knows
 * which direction it is asked for), and falls back to the plain word when that key is not wired. A key with no target means that part is not wired, and the
 * engine refuses the item with a reason rather than skipping it silently.
 *
 * An operation of the kind "ai" (the write of an approved AI suggestion) is the one exception to all of that: its SEO item is written by "seo:ai" and taken back by "seo:rollback", its schema item is written by
 * "schema:ai" and taken back by "schema", and nothing else is ever reached from it (a focus, rule or option item of such an operation finds no target) but the alternative text of an attachment ("attachment_alt"), which is written
 * by "attachment_alt:ai" and taken back by "attachment_alt:rollback" and by no other kind of operation.
 */
final class Targets {

	/**
	 * Creates the map.
	 *
	 * @param array<string, Target> $map The targets by key.
	 */
	public function __construct( private readonly array $map ) {
	}

	/**
	 * The target of an item of an operation, null when none is wired.
	 *
	 * @param Operation $operation The operation.
	 * @param Item      $item      The item.
	 * @param bool      $rollback  Whether the write is a rollback.
	 */
	public function for_item( Operation $operation, Item $item, bool $rollback ): ?Target {
		// The write of an approved AI suggestion reaches ONLY the two targets that were made for it ("seo:ai" and "schema:ai", each limited to what the suggestion may change) and the plain take-back of the
		// same two; an item of any other target in an operation of that kind has no target at all, so the engine refuses it with a reason.
		if ( Operation::KIND_AI === $operation->kind ) {
			return match ( $item->target ) {
				Item::TARGET_SEO => $this->map[ $rollback ? 'seo:rollback' : 'seo:ai' ] ?? null,
				Item::TARGET_SCHEMA => $this->map[ $rollback ? 'schema' : 'schema:ai' ] ?? null,
				Item::TARGET_ALT => $this->map[ $rollback ? 'attachment_alt:rollback' : 'attachment_alt:ai' ] ?? null,
				default => null,
			};
		}

		// The alternative text of an attachment is reachable ONLY from the branch above: an import, a CSV import, a bulk edit, a restore or a settings operation never finds a target for it, even when the map holds one.
		if ( Item::TARGET_ALT === $item->target ) {
			return null;
		}

		if ( Item::TARGET_SEO === $item->target ) {
			return $this->map[ 'seo:' . ( $rollback ? 'rollback' : $operation->kind ) ] ?? null;
		}

		if ( Operation::KIND_RESTORE === $operation->kind && in_array( $item->target, array( Item::TARGET_FOCUS, Item::TARGET_SCHEMA ), true ) && isset( $this->map[ $item->target . ':restore' ] ) ) {
			return $this->map[ $item->target . ':restore' ];
		}

		return $this->map[ $item->target ] ?? null;
	}
}
