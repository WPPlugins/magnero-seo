<?php
/**
 * The storage names of link editing.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use InvalidArgumentException;

/**
 * The exact option names and the post meta key link editing uses. They are given by the one place that owns the list of stored names (OwnedData), so that
 * uninstall deletes exactly what is written; nothing in link editing names a row itself. The constructor refuses a name that is not a plain product
 * name or is used twice, the same as the names of the other analysis modules (StorageNames).
 */
final class LinkEditNames {

	/**
	 * Creates the names.
	 *
	 * @param string $rules_option  Option of the automatic link rules and their site-wide settings.
	 * @param string $ledger_option Option of the ledger of operations (previews, running, finished).
	 * @param string $journal_meta  Post meta key of the journal of one post (what was changed in it and how to take it back).
	 * @throws InvalidArgumentException When a name is not a plain product name or is used twice.
	 */
	public function __construct(
		public readonly string $rules_option,
		public readonly string $ledger_option,
		public readonly string $journal_meta,
	) {
		foreach ( array( $rules_option, $ledger_option ) as $name ) {
			if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $name ) ) {
				throw new InvalidArgumentException( 'A storage name is not a plain product name.' );
			}
		}

		if ( 1 !== preg_match( '/^_magneroseo_[a-z0-9_]{1,50}$/D', $journal_meta ) ) {
			throw new InvalidArgumentException( 'A meta key is not a plain product key.' );
		}

		if ( $rules_option === $ledger_option ) {
			throw new InvalidArgumentException( 'A storage name is used twice.' );
		}
	}
}
