<?php
/**
 * Migration stage of the per object meta rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Migration\Record;
use MagneroSEO\Domain\Migration\Stage;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;

/**
 * The migration stage of the "_magneroseo_meta" rows of posts or of terms, walked by ascending meta_id (so the
 * cursor survives rows being added or removed while the migration is between calls). Rows are written with
 * a compare-and-swap on the raw stored value.
 */
final class MetaStage implements Stage {

	/**
	 * Creates a stage for the meta rows of one object type.
	 *
	 * @param string $type Object type: post or term.
	 */
	private function __construct( private readonly string $type ) {
	}

	/**
	 * The stage of the post meta rows.
	 */
	public static function posts(): self {
		return new self( 'post' );
	}

	/**
	 * The stage of the term meta rows.
	 */
	public static function terms(): self {
		return new self( 'term' );
	}

	/**
	 * The stage name used in the checkpoint.
	 */
	public function name(): string {
		return 'term' === $this->type ? 'terms' : 'posts';
	}

	/**
	 * At most $limit meta rows after the cursor, as records.
	 *
	 * @param int $cursor Meta ID after which to read.
	 * @param int $limit  Maximum number of records.
	 */
	public function next( int $cursor, int $limit ): array {
		if ( $limit < 1 ) {
			return array();
		}

		$records = array();

		foreach ( Rows::meta_rows( $this->type, OwnedData::META_KEY, max( 0, $cursor ), $limit ) as $row ) {
			$records[] = $this->record( $row );
		}

		return $records;
	}

	/**
	 * The meta row with exactly this meta ID, or null when it is gone.
	 *
	 * @param int $cursor Meta ID of the row.
	 */
	public function find( int $cursor ): ?Record {
		$row = Rows::meta_row( $this->type, OwnedData::META_KEY, $cursor );

		return null === $row ? null : $this->record( $row );
	}

	/**
	 * Decides what to do with the stored meta value.
	 *
	 * @param mixed $value Stored value, already decoded.
	 */
	public function evaluate( mixed $value ): VersionDecision {
		return Versioning::meta( $value );
	}

	/**
	 * Writes or deletes the meta row only while its value is unchanged.
	 *
	 * @param Record                  $record    The record as it was read.
	 * @param array<array-key, mixed> $converted Converted document; an empty array deletes the row.
	 */
	public function replace( Record $record, array $converted ): string {
		$applied = array() === $converted
			? Rows::delete_meta( $this->type, $record->cursor, $record->object_id, OwnedData::META_KEY, $record->token )
			: Rows::replace_meta( $this->type, $record->cursor, $record->object_id, OwnedData::META_KEY, $record->token, maybe_serialize( $converted ) );

		if ( $applied ) {
			return self::APPLIED;
		}

		// Nothing was written. If the row still holds what we read, the write itself failed; otherwise it changed.
		$row = Rows::meta_row( $this->type, OwnedData::META_KEY, $record->cursor );

		return null !== $row && $row['meta_value'] === $record->token ? self::FAILED : self::CONFLICT;
	}

	/**
	 * Wraps a meta row as a migration record.
	 *
	 * @param array{meta_id: int, object_id: int, meta_value: string} $row Meta row as read by Rows.
	 */
	private function record( array $row ): Record {
		$read = SafeData::stored( $row['meta_value'] );

		// Decode without instantiating classes; an unreadable or object-bearing serialized row stays a non-empty string so Versioning blocks it as corrupt.
		return new Record( $row['meta_id'], $read['ok'] ? $read['value'] : $row['meta_value'], $row['meta_value'], $row['object_id'] );
	}
}
