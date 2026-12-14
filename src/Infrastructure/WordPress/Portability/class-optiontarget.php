<?php
/**
 * The settings documents of the product (a fixed allowlist of options) as a target of an operation: exact compare-and-swap on the stored bytes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * An item of this target is one option row of the product. It has one pseudo field, "doc": the value before and the value after are the EXACT stored text
 * of the row (the serialized value, or the JSON text, as the database holds it), or null for "the row did not exist". The option name is the key of the
 * item and must be one of the names the target was built with (a fixed list; no name is ever taken from a request). Nothing is decoded, merged or
 * re-written on the way: the text the plan holds is the text that is stored, and the rollback puts the exact earlier text back.
 *
 * Writes: the row is read fresh; it must hold the value before (a row that holds the value after is already done, anything else is STALE and nothing is
 * written); the row is then replaced by ONE conditional statement on the exact stored bytes (Rows::replace_option), created by one INSERT that fails when
 * the row exists (Rows::insert_option), or deleted conditionally (Rows::delete_option). The fence of the run is checked ONCE, right before the statement:
 * the statement is the option API of the product's own row helpers, so it cannot carry the fence of a meta row write. A run that is cancelled in the few
 * milliseconds between that check and the statement still writes its option (which a rollback then takes back). Reported, not hidden.
 *
 * After a write the hooks that WordPress fires after update_option() and add_option() are fired for the row (update_option_{option}, updated_option,
 * add_option_{option}, added_option), with the decoded old and new value, so listeners of the product (the module registry, the caches of the sitemap) see
 * the change as they would see a save of the settings screen; a handler that throws does not undo the write (the result says so). The rows that the
 * product autoloads (the settings document and the small preference documents) are autoloaded again when this target creates them.
 */
final class OptionTarget implements Target {

	/**
	 * Creates the target.
	 *
	 * @param array<int, string> $allowed  The option names this target may write, in full.
	 * @param array<int, string> $autoload The subset of those names that the product keeps autoloaded.
	 * @param Clock              $clock    The clock.
	 *
	 * @phpstan-param list<string> $allowed
	 * @phpstan-param list<string> $autoload
	 */
	public function __construct(
		private readonly array $allowed,
		private readonly array $autoload,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The exact stored text of the row.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		if ( ! in_array( $item->key, $this->allowed, true ) ) {
			return array(
				'status' => 'blocked',
				'code'   => Code::NOT_SUPPORTED,
				'values' => array(),
			);
		}

		$read = VerifiedReads::option( $item->key );

		if ( ! $read['ok'] ) {
			return array(
				'status' => 'blocked',
				'code'   => Code::READ_FAILED,
				'values' => array(),
			);
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => array( 'doc' => $read['value'] ),
		);
	}

	/**
	 * Whether the item can be written: the option is one of the allowed names and the text after fits what a journal keeps.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		$field = $item->field( 'doc' );

		if ( ! in_array( $item->key, $this->allowed, true ) || null === $field ) {
			return Code::NOT_SUPPORTED;
		}

		if ( ! is_string( $field->after ) || '' === $field->after || ( null !== $field->before && ! is_string( $field->before ) ) || strlen( $field->after ) > Capacity::ITEM_BYTES ) {
			return Code::INVALID_VALUE;
		}

		return '';
	}

	/**
	 * Writes the text after of the row, only while the row holds the text before.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		$problem = $this->validate( $item );
		$field   = $item->field( 'doc' );

		if ( '' !== $problem || null === $field || ! is_string( $field->after ) ) {
			return WriteResult::of( WriteResult::BLOCKED, '' === $problem ? Code::INVALID_VALUE : $problem );
		}

		$read = VerifiedReads::option( $item->key );

		if ( ! $read['ok'] ) {
			return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
		}

		$current = $read['value'];

		if ( Canon::same( $current, $field->after ) ) {
			return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
		}

		if ( ! Canon::same( $current, $field->before ) ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
		}

		return $this->put( $item->key, $current, $field->after, $fence );
	}

	/**
	 * Puts the earlier text back, only while the row still holds exactly the text this operation wrote.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$field = $item->field( 'doc' );

		if ( ! in_array( $item->key, $this->allowed, true ) || null === $field ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::NOT_SUPPORTED );
		}

		$read = VerifiedReads::option( $item->key );

		if ( ! $read['ok'] ) {
			return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
		}

		$current = $read['value'];

		if ( Canon::same( $current, $field->before ) ) {
			return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', true );
		}

		if ( ! Canon::same( $current, $field->after ) ) {
			return WriteResult::rolled_back( WriteResult::CONFLICT, Code::FIELD_CONFLICT, array( $field->with_undo( FieldChange::UNDO_CONFLICT ) ), '', true );
		}

		$written = $this->put( $item->key, $current, is_string( $field->before ) ? $field->before : null, $fence );

		if ( WriteResult::WRITTEN !== $written->status ) {
			return $written;
		}

		return WriteResult::rolled_back( WriteResult::RESTORED, '', array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), $written->row_hash, $written->events );
	}

	/**
	 * Judges an item that a run claimed and never settled: the row holds the text after (written), the text before (not written) or something else.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$field = $item->field( 'doc' );

		if ( ! in_array( $item->key, $this->allowed, true ) || null === $field ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::NOT_SUPPORTED );
		}

		$read = VerifiedReads::option( $item->key );

		// The database could not be asked: the item is not judged, and never counted as resolved.
		if ( ! $read['ok'] ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::READ_FAILED );
		}

		$current = $read['value'];

		if ( Canon::same( $current, $field->after ) ) {
			return WriteResult::written( 0, Canon::raw_hash( is_string( $current ) ? $current : null ), false );
		}

		if ( Canon::same( $current, $field->before ) ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Changes the row from the text that was read to the new text (null deletes the row), after the fence was checked once.
	 *
	 * @param string               $option  The option name.
	 * @param string|null          $current The exact text that was read, null when there was no row.
	 * @param string|null          $fresh   The exact new text, null to delete the row.
	 * @param array<string, mixed> $fence   The fence of the batch.
	 */
	private function put( string $option, ?string $current, ?string $fresh, array $fence ): WriteResult {
		if ( ! FencedSql::is_valid( $fence ) || ! FencedSql::is_open( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		if ( $this->clock->now() >= (int) $fence['deadline'] ) {
			return WriteResult::of( WriteResult::EXPIRED, Code::LEASE_EXPIRED );
		}

		if ( null === $current ) {
			if ( null === $fresh ) {
				return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
			}

			$done = Rows::insert_option( $option, $fresh );

			if ( $done && in_array( $option, $this->autoload, true ) && function_exists( 'wp_set_option_autoload' ) ) {
				wp_set_option_autoload( $option, true );
			}
		} elseif ( null === $fresh ) {
			$done = Rows::delete_option( $option, $current );
		} else {
			$done = Rows::replace_option( $option, $current, $fresh );
		}

		if ( ! $done ) {
			// Nothing changed: the row was changed by somebody else (or the statement failed); the exact text now stored tells which, and a database that
			// cannot be asked is not guessed at.
			$now = VerifiedReads::option( $option );

			if ( ! $now['ok'] ) {
				return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
			}

			return Canon::same( $now['value'], $current ) ? WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ) : WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
		}

		return WriteResult::written( 0, Canon::raw_hash( $fresh ), $this->announce( $option, $current, $fresh ) );
	}

	/**
	 * Fires the hooks WordPress fires after it saved an option, with the decoded old and new value.
	 *
	 * @param string      $option  The option name.
	 * @param string|null $old_raw The exact text before, null when there was no row.
	 * @param string|null $new_raw The exact text after, null when the row was deleted.
	 * @return bool Whether every handler ran without an error.
	 */
	private function announce( string $option, ?string $old_raw, ?string $new_raw ): bool {
		// The values the hooks get are decoded as plain data, never with an unserialize that could build a class from the text of a row (the old text is whatever the
		// row held, whoever wrote it). A text that cannot be read that way is not announced at all: the write stands, and the result says that the announcement did not
		// run (the same answer as a handler that threw), never that it did.
		$old = null === $old_raw ? array(
			'ok'    => true,
			'value' => false,
		) : SafeData::stored( $old_raw );
		$new = null === $new_raw ? array(
			'ok'    => true,
			'value' => false,
		) : SafeData::stored( $new_raw );

		if ( ! $old['ok'] || ! $new['ok'] ) {
			return false;
		}

		$old = $old['value'];
		$new = $new['value'];

		try {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- These are the core hooks that update_option(), add_option() and delete_option() fire after a saved change, fired for the same event with the same arguments, so their names must not be prefixed.
			if ( null === $new_raw ) {
				do_action( "delete_option_{$option}", $option );
				do_action( 'deleted_option', $option, $old );
			} elseif ( null === $old_raw ) {
				do_action( "add_option_{$option}", $option, $new );
				do_action( 'added_option', $option, $new );
			} else {
				do_action( "update_option_{$option}", $old, $new, $option );
				do_action( 'updated_option', $option, $old, $new );
			}
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}
}
