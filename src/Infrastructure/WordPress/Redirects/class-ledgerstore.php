<?php
/**
 * Where the original-path ledger of a post or a term is kept: one protected meta value.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use MagneroSEO\Domain\Redirects\Auto\Ledger;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * Reads and writes the Ledger of one object as the value of one protected meta key (a key that starts with an underscore is not shown or editable in the
 * custom fields of the editor, and it is not exposed by the REST API because it is never registered). The key is given to the constructor (the default
 * is META_KEY), so the data register of the product can hand over its own entry for it.
 *
 * - read() never writes and never throws: it asks the database for the row of the exact key (MetaRepository::exact_rows(): the key is matched on its bytes, a
 *   cache that is behind is never the answer), and gives the state of the stored text, the ledger for an absent or a current text, and the exact stored text. A
 *   text that is invalid or of a newer version is reported as it is and never repaired; a row that cannot be proven (the database did not answer, a second row of
 *   the key, a NULL or an oversize value) is "invalid" with no ledger, so the caller does nothing for the object.
 * - write() is a compare-and-swap: it stores the canonical text (or removes the row when the ledger is empty) only while the row still holds exactly the text the
 *   caller read (null: still no row). Another request that wrote in between is never overwritten and never deleted: the answer is false and its row stays as it is.
 *   The first row of an object is added and read back; when a second row of the key stands next to it (two requests added a first ledger at the same moment) this
 *   attempt takes back its own row, by its meta_id and the exact text it inserted, and answers false, so the row of the other request is the one that remains (in
 *   the worst interleaving both take theirs back and none remains; the next change of the object makes it).
 *   The text is slashed because the meta functions of WordPress remove the slashes they are given.
 */
final class LedgerStore {

	/**
	 * The kinds of object a ledger belongs to.
	 */
	public const KIND_POST = 'post';
	public const KIND_TERM = 'term';

	/**
	 * The default key of the meta value.
	 */
	public const META_KEY = '_magneroseo_redirect_origins';

	/**
	 * Creates the store.
	 *
	 * @param string $meta_key The key of the meta value; META_KEY by default.
	 */
	public function __construct( private readonly string $meta_key = self::META_KEY ) {
	}

	/**
	 * Reads the ledger of an object from the database.
	 *
	 * @param string $kind KIND_POST or KIND_TERM.
	 * @param int    $id   The id of the post or the term.
	 * @return array{state: string, ledger: Ledger|null, raw: string|null} The exact stored text is null when the object has no row; the ledger is set for the states absent (an empty one) and current.
	 */
	public function read( string $kind, int $id ): array {
		$rows = MetaRepository::exact_rows( self::type_of( $kind ), $id, $this->meta_key, Ledger::MAX_BYTES );

		// Not proven is not "no ledger": the database did not answer, the key has two rows, or the one row has no text this class can read.
		if ( null === $rows || count( $rows ) > 1 || ( array() !== $rows && MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) ) {
			return array(
				'state'  => Ledger::STATE_INVALID,
				'ledger' => null,
				'raw'    => null,
			);
		}

		$raw  = array() === $rows ? null : $rows[0]['value'];
		$read = Ledger::read( $raw );

		return array(
			'state'  => $read['state'],
			'ledger' => $read['ledger'],
			'raw'    => $raw,
		);
	}

	/**
	 * Stores the ledger of an object (or removes it when it has no entry) while the row is still what the caller read, and says whether what is stored now is exactly that.
	 *
	 * @param string      $kind     KIND_POST or KIND_TERM.
	 * @param int         $id       The id of the post or the term.
	 * @param Ledger      $ledger   The ledger.
	 * @param string|null $expected The exact text the caller read (read()['raw']), null when the object had no row.
	 */
	public function write( string $kind, int $id, Ledger $ledger, ?string $expected ): bool {
		$type = self::type_of( $kind );
		$rows = MetaRepository::exact_rows( $type, $id, $this->meta_key, Ledger::MAX_BYTES );

		if ( null === $rows || count( $rows ) > 1 ) {
			return false;
		}

		$row = $rows[0] ?? null;

		// A value that is not text (NULL, over the bound) is not a ledger of this class; the one that is there must be exactly the one the decision was made on.
		if ( null !== $row && MetaRepository::ROW_TEXT !== $row['kind'] ) {
			return false;
		}

		if ( ( null === $row ? null : $row['value'] ) !== $expected ) {
			return false;
		}

		if ( $ledger->is_empty() ) {
			return null === $row || Rows::delete_meta( $type, $row['meta_id'], $id, $this->meta_key, $row['value'] );
		}

		$text = $ledger->encode();

		if ( null === $row ) {
			return $this->insert( $type, $id, $text );
		}

		return $text === $row['value'] || Rows::replace_meta( $type, $row['meta_id'], $id, $this->meta_key, $row['value'], $text );
	}

	/**
	 * Adds the first row of the key and reads the rows back. Unique is off on purpose: the exact read of the caller was the check (the check of the meta API also sees look-alike keys), and a
	 * row that another request added after it is found by the read back. A second row of the key means this attempt lost the race: its own row, and only that row (by its meta_id, holding exactly the
	 * text it inserted), is taken back.
	 *
	 * @param string $type post or term.
	 * @param int    $id   The id of the post or the term.
	 * @param string $text The canonical text of the ledger.
	 */
	private function insert( string $type, int $id, string $text ): bool {
		try {
			$meta_id = add_metadata( $type, $id, $this->meta_key, wp_slash( $text ), false );
		} catch ( Throwable ) {
			return false;
		}

		if ( ! is_int( $meta_id ) || $meta_id < 1 ) {
			return false;
		}

		$rows = MetaRepository::exact_rows( $type, $id, $this->meta_key, Ledger::MAX_BYTES );

		// The rows cannot be read back provably: nothing is claimed.
		if ( null === $rows ) {
			return false;
		}

		if ( 1 === count( $rows ) && $rows[0]['meta_id'] === $meta_id ) {
			return MetaRepository::ROW_TEXT === $rows[0]['kind'] && $text === $rows[0]['value'];
		}

		Rows::delete_meta( $type, $meta_id, $id, $this->meta_key, $text );

		return false;
	}

	/**
	 * The object type of the meta functions for a kind of object.
	 *
	 * @param string $kind KIND_POST or KIND_TERM.
	 */
	private static function type_of( string $kind ): string {
		return self::KIND_TERM === $kind ? 'term' : 'post';
	}
}
