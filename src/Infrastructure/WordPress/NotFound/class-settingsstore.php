<?php
/**
 * The option of the 404 monitor settings: reads it, writes it strictly and atomically and keeps the cleanup schedule in step with it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;
use Throwable;

/**
 * The option "magneroseo_notfound_settings" (OwnedData::OPTION_NOTFOUND_SETTINGS): a small versioned document (MonitorSettings), autoloaded because the
 * bootstrap needs its switch on every request. get() is lenient and never writes; save() and change() are strict and never write over a document of a newer or
 * unreadable version ("blocked"). register() keeps the cleanup schedule in step with every way the switch can change (added, updated, deleted).
 *
 * The document has two formats (MonitorSettings, "Versions"): a write is the lowest one that can say what the settings hold, so a document without
 * ignored addresses stays the version 1 document an earlier build reads, and one with ignored addresses is version 2, which an earlier build does not
 * read and so never writes over. A stored document whose keys its version does not have, or whose list of ignored addresses is not a valid list, is
 * "invalid" (blocked) and is never read as having none. Nothing here writes while reading: a version 1 document stays version 1 until a write changes
 * what it says.
 *
 * What a write is based on. The options cache of a request does not see what another request wrote, and update_option() writes by name without looking at what the row holds, so a
 * write that decided on a cached read could replace a document of a newer version (or one that is no document) that another request stored in between, and answer "saved". Every
 * write therefore reads the row from the database (fresh(): its number and its exact bytes, never get_option(), never blocker()) and is made by ONE statement that is conditioned on the
 * row number, the option name (on bytes as well: the collation of the column ignores case) and the exact bytes that were read, and changes nothing but the value (so the row, its number and its autoload flag stay), or, when there was no row, by ONE INSERT
 * that never replaces a row and autoloads the new row in the same statement. A statement that changed a row is not believed on its own: the row is read again by its number and must hold the
 * bytes that were written before the write is announced or answered as saved. A write that is overtaken (the row is not what was read: changed, deleted, deleted and created again, created) is
 * not forced: the change that was asked for is derived again from the document that is there now and written again, at most ATTEMPTS times in all, so what another writer changed in between
 * (any other setting, the ignored addresses) is kept; a document that this build may not write is never written, however late it appears; a change that is overtaken every time is not
 * written at all (STALE). Nothing but the strict patch of the caller is ever reapplied: the document that was read is never written back. The raw SQL of this class is the whole of it: the
 * shared Rows helper has no statement conditioned on the row number and inserts with the autoload flag off.
 *
 * The write does not go through update_option(), so the hooks WordPress fires after it saved an option (update_option_{option}, updated_option, or add_option_{option} and
 * added_option for the first row) are fired for it, with the old and new document, once the row is proven to hold the new document: the cleanup schedule follows through them (register()). A
 * write that was refused, overtaken, blocked or invalid fires nothing and schedules nothing. A listener that throws does not undo the write.
 */
final class SettingsStore {

	public const OPTION = OwnedData::OPTION_NOTFOUND_SETTINGS;

	/**
	 * Outcomes of save() and change().
	 */
	public const SAVED   = 'saved';
	public const INVALID = 'invalid';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * The change was overtaken by another writer at every attempt: nothing was written (callers read it as "try again", like a failed write).
	 */
	public const STALE = 'stale';

	/**
	 * The permission closure of change() refused an attempt: nothing was written. It is the word of Management::FORBIDDEN.
	 */
	public const DENIED = 'forbidden';

	/**
	 * What fresh() finds: no row.
	 */
	public const FRESH_ABSENT = 'absent';

	/**
	 * What fresh() finds: a row this build may write (a current document, or an empty one).
	 */
	public const FRESH_ROW = 'row';

	/**
	 * What fresh() finds: a row that is never written (a newer version, something that is no document of this build, or a value larger than MAX_BYTES).
	 */
	public const FRESH_BLOCKED = 'blocked';

	/**
	 * What fresh() finds: the database did not answer the read. Nothing is known, so nothing is written.
	 */
	public const FRESH_FAILED = 'failed';

	/**
	 * The most times change() reads the row and writes: the first attempt and the ones after a write that was proven to have been overtaken.
	 */
	public const ATTEMPTS = 3;

	/**
	 * The most bytes of the stored text that are read. The largest document of this build (every list full) is about 120 KiB serialized, so a value above this is not a document of this build:
	 * it is read as blocked, and is never loaded into memory.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * What a write came to: the row now holds the document.
	 */
	private const WROTE = 'wrote';

	/**
	 * What a write came to: the stored document already was this one, nothing was written.
	 */
	private const UNCHANGED = 'unchanged';

	/**
	 * The raw option value the cached settings were built from.
	 *
	 * @var mixed
	 */
	private mixed $last_raw = null;

	/**
	 * The settings built from the last raw value.
	 *
	 * @var MonitorSettings|null
	 */
	private ?MonitorSettings $last_settings = null;

	/**
	 * Creates the store.
	 *
	 * @param Schedule $schedule The schedule of the cleanup, kept in step with the stored switch.
	 */
	public function __construct( private readonly Schedule $schedule ) {
	}

	/**
	 * Hooks the option actions.
	 */
	public function register(): void {
		add_action( 'add_option_' . self::OPTION, array( $this, 'on_added' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( $this, 'on_updated' ), 10, 2 );
		add_action( 'delete_option_' . self::OPTION, array( $this, 'on_deleted' ) );
	}

	/**
	 * The option was created: schedule (or not) by what was stored.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  The stored value.
	 */
	public function on_added( mixed $option, mixed $value ): void {
		$this->schedule->sync( MonitorSettings::from_stored( $value )->enabled() );
	}

	/**
	 * The option was changed: schedule (or not) by what is stored now.
	 *
	 * @param mixed $old_value The previous value.
	 * @param mixed $value     The new value.
	 */
	public function on_updated( mixed $old_value, mixed $value ): void {
		$this->schedule->sync( MonitorSettings::from_stored( $value )->enabled() );
	}

	/**
	 * The option is being deleted: nothing is left to run.
	 */
	public function on_deleted(): void {
		$this->schedule->clear();
	}

	/**
	 * The current settings, built from the stored option (the defaults, with the monitor off, when nothing readable is stored). This is the cached, lenient read for the code that
	 * only needs the values (the recorder, the cleanup, the screens): no write is ever based on it.
	 */
	public function get(): MonitorSettings {
		$raw = get_option( self::OPTION, null );

		if ( null === $this->last_settings || $raw !== $this->last_raw ) {
			$this->last_raw      = $raw;
			$this->last_settings = MonitorSettings::from_stored( $raw );
		}

		return $this->last_settings;
	}

	/**
	 * Whether the stored value (as the options cache has it) is of a newer version or is no document: the state word, else null. It is for showing; a write asks fresh().
	 */
	public function blocker(): ?string {
		$state = MonitorSettings::state( get_option( self::OPTION, null ) );

		return MonitorSettings::STATE_NEWER === $state || MonitorSettings::STATE_INVALID === $state ? $state : null;
	}

	/**
	 * Reads the row from the database (never from the options cache, which does not see what another request wrote) and says what a write may do with it: its number, its exact stored
	 * text, the value the text decodes to and the settings it holds. One bounded statement: the text of a value above MAX_BYTES is not read.
	 *
	 *  - FRESH_ABSENT: there is no row; the settings are the defaults, id and raw are null (a write is an INSERT that never replaces a row).
	 *  - FRESH_ROW: a row this build may write: a current document of version 1 or 2, or an empty one (an empty text, false). id is the row number, raw the exact stored text (an empty text is
	 *    an empty string, not null), value what it decodes to.
	 *  - FRESH_BLOCKED: a row that is never written (a newer version, a document with keys its version does not have, a list of ignored addresses that is not a valid list, any other value, a
	 *    text that cannot be read as plain data, a value above MAX_BYTES). The blocker is the state word; the settings are what the lenient reader makes of it (the defaults), shown and never
	 *    written.
	 *  - FRESH_FAILED: the database did not answer. The settings are the defaults and nothing may be written.
	 *
	 * The text is decoded as plain data with no class allowed (SafeData), never with an unserialize that could build an object.
	 *
	 * @return array{state: string, id: int|null, raw: string|null, value: mixed, settings: MonitorSettings, blocker: string|null}
	 */
	public function fresh(): array {
		$rows = self::select_by_name();

		if ( null === $rows ) {
			return self::basis( self::FRESH_FAILED, null, null, null, MonitorSettings::default_settings(), null );
		}

		if ( array() === $rows ) {
			return self::basis( self::FRESH_ABSENT, null, null, null, MonitorSettings::default_settings(), null );
		}

		$row = self::decode_row( $rows[0] );

		if ( null === $row ) {
			return self::basis( self::FRESH_FAILED, null, null, null, MonitorSettings::default_settings(), null );
		}

		$raw = $row['text'];

		if ( null === $raw ) {
			return self::basis( self::FRESH_BLOCKED, $row['id'], null, null, MonitorSettings::default_settings(), MonitorSettings::STATE_INVALID );
		}

		$read = SafeData::stored( $raw );

		if ( ! $read['ok'] ) {
			return self::basis( self::FRESH_BLOCKED, $row['id'], $raw, null, MonitorSettings::default_settings(), MonitorSettings::STATE_INVALID );
		}

		$state = MonitorSettings::state( $read['value'] );

		if ( MonitorSettings::STATE_NEWER === $state || MonitorSettings::STATE_INVALID === $state ) {
			return self::basis( self::FRESH_BLOCKED, $row['id'], $raw, $read['value'], MonitorSettings::default_settings(), $state );
		}

		return self::basis( self::FRESH_ROW, $row['id'], $raw, $read['value'], MonitorSettings::from_stored( $read['value'] ), null );
	}

	/**
	 * The revision of the row that fresh() found: 64 lower case hexadecimal digits of a SHA-256 over a fixed tag, the state word, the row number and the exact stored text (each tagged, so that "no row",
	 * "no text" and an empty text are three different revisions and no two different rows can share one by concatenation). It is not stored anywhere: it is made again from the row every time, so it
	 * changes whenever the row, its number or any of its bytes changes, and is the same for an unchanged row.
	 *
	 * @param array{state: string, id: int|null, raw: string|null, value: mixed, settings: MonitorSettings, blocker: string|null} $basis What fresh() answered.
	 */
	public static function revision_of( array $basis ): string {
		$id  = null === $basis['id'] ? 'id:none' : 'id:' . $basis['id'];
		$raw = null === $basis['raw'] ? 'raw:none' : 'raw:' . strlen( $basis['raw'] ) . ':' . $basis['raw'];

		return hash( 'sha256', 'magneroseo-notfound-settings-revision-1|state:' . $basis['state'] . '|' . $id . '|' . $raw );
	}

	/**
	 * Applies a change to the stored settings, strictly: nothing is written unless the whole input is valid.
	 *
	 * The input is a patch (the keys to change, in the types parse() expects; see MonitorSettings::coerce_form()). It is applied to the document as the database holds it when the write is
	 * made (see change()), so a field the patch does not name is the document's own, whoever wrote it last. The statuses are SAVED (the row now holds what was meant, or already did), INVALID
	 * (with the issues), BLOCKED (the stored document is of a newer version or is no document: never written), FAILED (the database did not answer or did not change the row), STALE (the patch
	 * was overtaken at every attempt: nothing was written) and DENIED (the permission closure refused an attempt).
	 *
	 * @param array<array-key, mixed> $input  The keys to change (already in the types parse() expects; see MonitorSettings::coerce_form()).
	 * @param Closure|null            $permit Asked before every attempt that is about to write, a retry included: gives true when the write may be made; anything but true refuses it. Null for none.
	 * @return array{status: string, settings: MonitorSettings, issues: list<Issue>}
	 */
	public function save( array $input, ?Closure $permit = null ): array {
		$changed = $this->change( static fn (): array => $input, $permit );

		return array(
			'status'   => $changed['status'],
			'settings' => $changed['settings'],
			'issues'   => $changed['issues'],
		);
	}

	/**
	 * Applies a change that is derived from the document as the database holds it: for a change of a set inside the document (add this address to the ignored ones, take that one
	 * off) that must not write back a list it read earlier. One attempt reads the row (fresh()), asks $patch_for for the patch of THAT document, validates the patch strictly against it and
	 * writes the result over it by one conditional statement. When the row is not what the attempt read, the next attempt derives the patch again from what is there now, at most ATTEMPTS times
	 * in all. A document that is not writable stops every attempt (BLOCKED), at the first one or the last.
	 *
	 * $patch_for gets the settings of the document of the attempt and gives the patch for it, or null when that document already says what is wanted (nothing is written and the answer is
	 * SAVED with written false). It must have no effect of its own: it may run once for each attempt. The settings of the answer are the ones that were written, or the ones of the last
	 * document that was read.
	 *
	 * The permission is asked on every attempt, after the patch is derived and valid and before anything is written, and also before the answer "nothing to write": a person who may not
	 * make the change is not told what the document holds.
	 *
	 * The answer says which row it rests on: "row" is the number and the exact bytes of the document that holds what was wanted, as the write that was proven by reading the row again left it
	 * (written true) or as the read of the attempt found it (written false), or null when there is no such row. It is the proof for an action that must only follow while that document is still
	 * the stored one (a statement conditioned on those bytes), because nothing here can keep the row from changing the moment after the answer.
	 *
	 * A change that is bound to a revision ($expected, the text revision_of() gave for the row the person saw) is never rebased: the row that an attempt reads must be exactly the one the revision names, or
	 * the answer is STALE at once (after the permission, which is asked first), and a write that is overtaken is STALE at once, never read again and never derived again from the new document. Without
	 * $expected nothing differs from the rule above.
	 *
	 * @param Closure      $patch_for Gives the patch (array) for the settings of the document of the attempt, or null for no change.
	 * @param Closure|null $permit    Asked before every attempt that writes or concludes: gives true when it may be made; anything but true refuses it (DENIED). Null for none.
	 * @param string|null  $expected  The revision (see revision_of()) that the change is bound to, null for none.
	 * @return array{status: string, settings: MonitorSettings, issues: list<Issue>, written: bool, row: array{id: int, raw: string}|null}
	 *
	 * @phpstan-param Closure(MonitorSettings): (array<array-key, mixed>|null) $patch_for
	 * @phpstan-param (Closure(): mixed)|null $permit
	 */
	public function change( Closure $patch_for, ?Closure $permit = null, ?string $expected = null ): array {
		$settings = MonitorSettings::default_settings();

		for ( $attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt ) {
			$basis    = $this->fresh();
			$settings = $basis['settings'];

			if ( self::FRESH_BLOCKED === $basis['state'] ) {
				return self::answer( self::BLOCKED, $settings );
			}

			if ( self::FRESH_FAILED === $basis['state'] ) {
				return self::answer( self::FAILED, $settings );
			}

			if ( null !== $expected && ! hash_equals( self::revision_of( $basis ), $expected ) ) {
				return null !== $permit && true !== $permit() ? self::answer( self::DENIED, $settings ) : self::answer( self::STALE, $settings );
			}

			$patch = $patch_for( $settings );

			if ( null === $patch ) {
				if ( null !== $permit && true !== $permit() ) {
					return self::answer( self::DENIED, $settings );
				}

				return self::answer( self::SAVED, $settings, array(), false, self::proof( $basis['id'], $basis['raw'] ) );
			}

			$parsed = MonitorSettings::parse( $patch, $settings );

			if ( array() !== $parsed['issues'] ) {
				return self::answer( self::INVALID, $settings, $parsed['issues'] );
			}

			if ( null !== $permit && true !== $permit() ) {
				return self::answer( self::DENIED, $settings );
			}

			$came_to = $this->write_over( $basis, $parsed['settings'] );

			if ( self::STALE === $came_to['state'] ) {
				if ( null !== $expected ) {
					return self::answer( self::STALE, $settings );
				}

				continue;
			}

			if ( self::WROTE === $came_to['state'] ) {
				return self::answer( self::SAVED, $parsed['settings'], array(), true, self::proof( $came_to['id'], $came_to['raw'] ) );
			}

			if ( self::UNCHANGED === $came_to['state'] ) {
				return self::answer( self::SAVED, $parsed['settings'], array(), false, self::proof( $basis['id'], $basis['raw'] ) );
			}

			return self::answer( self::FAILED, $settings );
		}

		return self::answer( self::STALE, $settings );
	}

	/**
	 * The answer of fresh().
	 *
	 * @param string          $state    One of the FRESH_ constants.
	 * @param int|null        $id       The row number, null for none.
	 * @param string|null     $raw      The exact stored text, null for none (or not read).
	 * @param mixed           $value    What the text decodes to.
	 * @param MonitorSettings $settings The settings.
	 * @param string|null     $blocker  The state word that blocks the writes, null for none.
	 * @return array{state: string, id: int|null, raw: string|null, value: mixed, settings: MonitorSettings, blocker: string|null}
	 */
	private static function basis( string $state, ?int $id, ?string $raw, mixed $value, MonitorSettings $settings, ?string $blocker ): array {
		return array(
			'state'    => $state,
			'id'       => $id,
			'raw'      => $raw,
			'value'    => $value,
			'settings' => $settings,
			'blocker'  => $blocker,
		);
	}

	/**
	 * The answer of change().
	 *
	 * @param string                           $status   The status word.
	 * @param MonitorSettings                  $settings The settings.
	 * @param array<int, Issue>                $issues   The issues of a refused input.
	 * @param bool                             $written  Whether this call changed the row.
	 * @param array{id: int, raw: string}|null $row      The row the answer rests on, null for none.
	 * @return array{status: string, settings: MonitorSettings, issues: list<Issue>, written: bool, row: array{id: int, raw: string}|null}
	 *
	 * @phpstan-param list<Issue> $issues
	 */
	private static function answer( string $status, MonitorSettings $settings, array $issues = array(), bool $written = false, ?array $row = null ): array {
		return array(
			'status'   => $status,
			'settings' => $settings,
			'issues'   => $issues,
			'written'  => $written,
			'row'      => $row,
		);
	}

	/**
	 * The row a document rests on, or null when there is none.
	 *
	 * @param int|null    $id  The row number.
	 * @param string|null $raw The exact stored text.
	 * @return array{id: int, raw: string}|null
	 */
	private static function proof( ?int $id, ?string $raw ): ?array {
		return null === $id || null === $raw ? null : array(
			'id'  => $id,
			'raw' => $raw,
		);
	}

	/**
	 * Writes the document over the row that fresh() read, and only while the row still is that row with exactly the bytes that were read: one conditional statement on the row number, the
	 * name and the exact stored text, or one INSERT that never replaces a row when nothing was stored. A statement that changed one row is proven by reading the row again by its number: it
	 * has to hold the bytes that were written, or the write is not announced and not answered as made (STALE: the next attempt starts from what is there). What the write came to is told
	 * apart by looking at the row again when it changed nothing: another row, other bytes or no row is STALE (somebody changed, deleted, deleted and created again, or created the row), the row
	 * and bytes that were read are FAILED (the database refused). Only a proven change fires the hooks of the option (and with them the schedule).
	 *
	 * @param array{state: string, id: int|null, raw: string|null, value: mixed, settings: MonitorSettings, blocker: string|null} $basis    What fresh() answered.
	 * @param MonitorSettings                                                                                                     $settings The settings to store.
	 * @return array{state: string, id: int, raw: string} WROTE, UNCHANGED, STALE or FAILED, and for WROTE the row and the bytes that were proven.
	 */
	private function write_over( array $basis, MonitorSettings $settings ): array {
		$document = $settings->to_array();
		$stopped  = static fn ( string $state ): array => array(
			'state' => $state,
			'id'    => 0,
			'raw'   => '',
		);

		// The document that is stored already is this one (what update_option() sees as "unchanged"): nothing is written, so nothing is announced.
		if ( null !== $basis['raw'] && $basis['value'] === $document ) {
			return $stopped( self::UNCHANGED );
		}

		$new = (string) maybe_serialize( $document );

		if ( null === $basis['id'] || null === $basis['raw'] ) {
			$row_id = self::insert_row( $new );

			if ( 0 === $row_id ) {
				// The row exists now (somebody created it), or the statement failed. What is stored tells which.
				$rows = self::select_by_name();

				return $stopped( null !== $rows && array() === $rows ? self::FAILED : self::STALE );
			}
		} else {
			$row_id = $basis['id'];

			if ( ! self::update_row( $row_id, $basis['raw'], $new ) ) {
				// Nothing changed: the row was changed, deleted or replaced by somebody else, or the statement failed. The row as it is now tells which.
				$rows = self::select_by_name();
				$row  = null !== $rows && isset( $rows[0] ) ? self::decode_row( $rows[0] ) : null;

				return $stopped( null !== $row && $row['id'] === $row_id && $row['text'] === $basis['raw'] ? self::FAILED : self::STALE );
			}
		}

		// The statement said one row changed; the row has to say so too, by its number, before this write counts.
		$back = self::select_by_id( $row_id );
		$read = null !== $back && isset( $back[0] ) ? self::decode_row( $back[0] ) : null;

		if ( null === $read || $read['text'] !== $new ) {
			return $stopped( self::STALE );
		}

		$this->announce( null === $basis['raw'], $basis['value'], $document );

		return array(
			'state' => self::WROTE,
			'id'    => $row_id,
			'raw'   => $new,
		);
	}

	/**
	 * Fires the hooks WordPress fires after it saved an option, with the old and new value; a listener that throws does not undo the write.
	 *
	 * @param bool                 $created  Whether the row was created by this write.
	 * @param mixed                $old      The document that was stored before (decoded), when the row existed.
	 * @param array<string, mixed> $document The document that is stored now.
	 */
	private function announce( bool $created, mixed $old, array $document ): void {
		try {
			if ( $created ) {
				do_action( 'add_option_' . self::OPTION, self::OPTION, $document ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core hook that add_option() fires after the first row of this option is saved ("add_option_{option}"), fired for the same event with the same arguments: its name is core's, not ours to prefix.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core hook that add_option() fires after any option is added ("added_option"), fired for the same event with the same arguments: its name is core's, not ours to prefix.
				do_action( 'added_option', self::OPTION, $document );
			} else {
				do_action( 'update_option_' . self::OPTION, $old, $document, self::OPTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core hook that update_option() fires after the row of this option is changed ("update_option_{option}"), fired for the same event with the same arguments: its name is core's, not ours to prefix.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core hook that update_option() fires after any option is changed ("updated_option"), fired for the same event with the same arguments: its name is core's, not ours to prefix.
				do_action( 'updated_option', self::OPTION, $old, $document );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Reads the row of the option by its name, from the database: its number, the length of its value and the value itself when it is at most MAX_BYTES long (else null, so a huge value is
	 * never loaded). The name is compared on bytes as well, because the collation of the column ignores case.
	 *
	 * @return array<int, mixed>|null The rows (none, or one), or null when the database did not answer.
	 */
	private static function select_by_name(): ?array {
		global $wpdb;

		return self::run_select( (string) $wpdb->prepare( 'SELECT option_id, LENGTH(option_value) AS value_bytes, IF(LENGTH(option_value) <= %d, option_value, NULL) AS row_text FROM %i WHERE option_name = %s AND option_name = CAST(%s AS BINARY) LIMIT 1', self::MAX_BYTES, $wpdb->options, self::OPTION, self::OPTION ) );
	}

	/**
	 * Reads the row with exactly this number (and the name of the option) from the database, the way select_by_name() reads it: the proof that a write is in the row it was made to.
	 *
	 * @param int $id The row number.
	 * @return array<int, mixed>|null The rows (none, or one), or null when the database did not answer.
	 */
	private static function select_by_id( int $id ): ?array {
		global $wpdb;

		return self::run_select( (string) $wpdb->prepare( 'SELECT option_id, LENGTH(option_value) AS value_bytes, IF(LENGTH(option_value) <= %d, option_value, NULL) AS row_text FROM %i WHERE option_id = %d AND option_name = %s AND option_name = CAST(%s AS BINARY) LIMIT 1', self::MAX_BYTES, $wpdb->options, $id, self::OPTION, self::OPTION ) );
	}

	/**
	 * Runs one prepared one-row read of the option row and gives its rows, or null when the database refused it. wpdb answers an empty list for a read that failed as well as for a read that
	 * found no row, so the error text of that very statement is read too (the database text itself is never read out or printed): an empty list is "no row" only when the statement did not fail,
	 * and a failure is never taken for an absent row, a document that holds the address already, or a proof.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int, mixed>|null The rows (none, or one), or null when the database refused the read.
	 */
	private static function run_select( string $sql ): ?array {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reads the one row (LIMIT 1, a value over MAX_BYTES is not selected) of this option, or reads back the one row a write of this class just made; the statement was prepared by the caller, and the options cache does not see what another request wrote, so a cached copy would prove nothing. $sql is not data: run_select() is private and its only two callers, select_by_name() and select_by_id(), hand it what $wpdb->prepare() made of one literal statement each, in which the table is bound by a %i placeholder and every value by a %d or %s placeholder (two class constants and one int), so nothing unescaped can reach it.
		$rows   = $wpdb->get_results( $sql, 'ARRAY_A' );
		$failed = '' !== $wpdb->last_error;

		$wpdb->suppress_errors( $previous );

		return $failed || ! is_array( $rows ) ? null : array_values( $rows );
	}

	/**
	 * A row of those two statements as typed values, or null when it is not one: the number, and the text (null for a value above MAX_BYTES).
	 *
	 * @param mixed $row One row, as wpdb answers it (every value a text, or null).
	 * @return array{id: int, text: string|null}|null
	 */
	private static function decode_row( mixed $row ): ?array {
		if ( ! is_array( $row ) || ! isset( $row['option_id'] ) || ! is_numeric( $row['option_id'] ) || (int) $row['option_id'] < 1 ) {
			return null;
		}

		$text = $row['row_text'] ?? null;

		return array(
			'id'   => (int) $row['option_id'],
			'text' => is_string( $text ) ? $text : null,
		);
	}

	/**
	 * Replaces the value of one row, by one statement, only while the row has this number, this name (on bytes as well: the collation of the column ignores case, so a row that was renamed to
	 * another spelling is not this row) and holds exactly these bytes. Nothing but the value is written, so the number and the autoload flag of the row stay. The object cache of the option is
	 * cleared whatever the statement came to.
	 *
	 * @param int    $id       The row number that was read.
	 * @param string $expected The exact text that was read.
	 * @param string $value    The text to store.
	 * @return bool Whether exactly one row was changed.
	 */
	private static function update_row( int $id, string $expected, string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the one row of this option (its number, its name and its exact stored bytes): update_option() writes by name and cannot refuse to replace what another request stored since it was read. The option cache is cleared right below.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_id = %d AND option_name = %s AND option_name = CAST(%s AS BINARY) AND option_value = CAST(%s AS BINARY)', $wpdb->options, $value, $id, self::OPTION, self::OPTION, $expected ) );

		self::forget();

		return 1 === $affected;
	}

	/**
	 * Creates the row, by one statement that never replaces a row (the unique option_name index decides who creates it) and that autoloads the new row itself: a separate call that sets the
	 * flag afterwards could reach a row somebody else created in between. The monitor needs its switch on every request, hence autoloaded. The object cache of the option is cleared whatever
	 * the statement came to.
	 *
	 * @param string $value The text to store.
	 * @return int The number of the row that was created, 0 when none was.
	 */
	private static function insert_row( string $value ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic insert of the one row of this option that never replaces one, autoloaded in the same statement: add_option() overwrites on a duplicate, and Rows::insert_option() creates the row with the autoload flag off. The option cache is cleared right below.
		$affected = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", $wpdb->options, self::OPTION, $value ) );
		$row_id   = 1 === $affected ? (int) $wpdb->insert_id : 0;

		self::forget();

		return $row_id;
	}

	/**
	 * Clears the object cache of the option, as the options API does after its own writes, so the next get_option() reads the table.
	 */
	private static function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
