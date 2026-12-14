<?php
/**
 * Settings option repository.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\WordPress\Localization\SettingsIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\VersionMessages;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;
use Throwable;

/**
 * The "magneroseo_settings" option.
 *
 * The register() method hooks the Settings API sanitiser onto the option. That is validation for the legacy and the direct WordPress writes (the options.php form of earlier versions, a plain
 * update_option() of another plugin or of WP-CLI), and nothing more: a document that fails validation is rejected as a whole and the stored value stays as it was, and a stored document of a newer
 * or unknown version (or one that is not a document) is handed back untouched, so that update_option() sees "unchanged" and writes nothing. It is NOT a guarantee about those writes. A plain
 * update_option() reads, sanitises and writes in steps that nothing makes atomic, so two of them can overtake each other, and a statement that does not go through update_option() is not seen at
 * all; the product does not claim to protect the option from either.
 *
 * What the product does guarantee is its own writers. The settings are ONE document, so a writer that changes some fields must not write back a whole document it derived from an older read:
 * whatever another writer changed in between (the two security choices above all: the hosts a redirect may go to and the deletion of the data on uninstall) would be taken back without anybody
 * noticing. Every writer of the product that changes the settings (the own REST route, the MCP tools, the setup guide and the handler of the settings form) therefore reads the row (fresh()),
 * derives its document from THAT read and writes it by one conditional statement on the exact bytes that were read (save_from()); a caller that has no basis of its own to give applies its patch
 * with patch(), which reads again and applies it again when the row changed meanwhile, a bounded number of times. A caller that names the document it expects (a fingerprint, a reviewed snapshot)
 * is never rebased onto a document it did not see: it reads once, compares, and writes over that read, and a row that changed after that is a refused write it must report. These writers never
 * rewrite a document of a newer or unknown version either (fresh() says "blocked").
 *
 * The row lives in the options table of the context the call runs in, and the context can change under a running process (switch_to_blog() makes $wpdb->options another table). The exact bytes of a row
 * are only a basis for THAT table, and an absent row or an identical document in another table says nothing about it. So fresh() names the options table it read (the "table" of the basis, taken
 * before the read), save_from() refuses a basis whose table is missing, malformed or not the current one (WRITE_FAILED, before anything is compared or written), and patch(), patch_input() and
 * save() keep the table they started in: a context that has moved stops the operation (WRITE_FAILED, false) instead of reading or writing the other table, and is never "rebased". The table name is
 * the only scope that is kept: it does not tell two databases that use the same table name apart, and a callback that changes the context from inside a statement or a cache call is not isolated by it.
 */
final class SettingsRepository {

	public const OPTION = OwnedData::OPTION_SETTINGS;

	public const GROUP = 'magneroseo_settings_group';

	/**
	 * What fresh() finds: no row (or none that could be read).
	 */
	public const FRESH_ABSENT = 'absent';

	/**
	 * What fresh() finds: a row that this build may write.
	 */
	public const FRESH_ROW = 'row';

	/**
	 * What fresh() finds: a row that is never written (a newer or unknown version, a damaged document).
	 */
	public const FRESH_BLOCKED = 'blocked';

	/**
	 * What save_from() and patch() answer: the row was changed.
	 */
	public const WRITE_WRITTEN = 'written';

	/**
	 * What save_from() and patch() answer: the document is the one that is stored; nothing was written.
	 */
	public const WRITE_UNCHANGED = 'unchanged';

	/**
	 * What save_from() and patch() answer: the row is not what the basis says (somebody changed it, removed it or created it); nothing of this write remains.
	 */
	public const WRITE_STALE = 'stale';

	/**
	 * What save_from() and patch() answer: the row is one that is never written; nothing was written.
	 */
	public const WRITE_BLOCKED = 'blocked';

	/**
	 * What save_from() and patch() answer: the write did not come to a state that can be called written (the document would not read back as itself, or the database refused).
	 */
	public const WRITE_FAILED = 'failed';

	/**
	 * What patch_input() answers: the input is not valid against the settings as the database holds them now; nothing was written.
	 */
	public const WRITE_INVALID = 'invalid';

	/**
	 * The most times patch() reads the row and applies its patch to it: the first attempt and the ones after a write that was proven to have been overtaken by another writer.
	 */
	public const PATCH_ATTEMPTS = 3;

	/**
	 * What a table stamp must look like: the name of one ordinary WordPress table (letters, digits, underscore and dollar, at most the 64 characters of a MySQL identifier). A database-qualified name or
	 * the table names of a custom database layer are not recognised: the stamp is then malformed and no write is made over it.
	 */
	private const TABLE_NAME = '/\A[0-9A-Za-z_$]{1,64}\z/';

	/**
	 * The raw option value the cached settings were built from.
	 *
	 * @var mixed
	 */
	private mixed $last_raw = null;

	/**
	 * The settings built from the last raw value.
	 *
	 * @var Settings|null
	 */
	private ?Settings $last_settings = null;

	/**
	 * Hooks the setting registration.
	 */
	public function register(): void {
		Hooks::on_action( 'init', array( $this, 'register_setting' ) );
	}

	/**
	 * Registers the option with the Settings API.
	 */
	public function register_setting(): void {
		// No 'default' here on purpose. With a registered default, get_option() answers that default for a missing
		// option, so update_option() sees "old value == new value" for a default-equal document and returns
		// without ever writing it (wp-includes/option.php, update_option: `$value === $old_value`). A saved
		// default document would then neither exist in the database nor be autoloaded. This class passes its
		// own default to every get_option() call instead.
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'description'       => 'Magnero SEO site settings.',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The current settings, built from the stored option.
	 */
	public function get(): Settings {
		$raw = get_option( self::OPTION, array() );

		if ( null === $this->last_settings || $raw !== $this->last_raw ) {
			$this->last_raw      = $raw;
			$this->last_settings = Settings::from_stored( $raw );
		}

		return $this->last_settings;
	}

	/**
	 * The decision that blocks every write (newer, unknown or damaged stored document, or a v1 one a write
	 * would alter), or null when writes are allowed.
	 */
	public function blocker(): ?VersionDecision {
		$decision = Versioning::settings( get_option( self::OPTION, null ), true );

		return $decision->is_blocked() ? $decision : null;
	}

	/**
	 * Reads the option row from the database (never from the options cache, which does not see what another process wrote) and says what a write may do with it: the exact stored text, the settings it
	 * holds and the reason it can not be written.
	 *
	 *  - FRESH_ABSENT: there is no row (or it could not be read: a write that creates the row is an INSERT that never replaces one, so it is safe either way); the settings are the defaults and raw is null.
	 *  - FRESH_ROW: a row that this build may write (a current document, an older one that converts without loss, an empty one). raw is the exact stored text and the settings are what it says.
	 *  - FRESH_BLOCKED: a row that is never written (a newer or unknown version, a damaged document, one that holds what this build would drop). The blocker says which; the settings are what the lenient
	 *    reader makes of it, shown and never written.
	 *
	 * The text is decoded as plain data with no class allowed (SafeData), never with an unserialize that could build an object.
	 *
	 * Whatever the answer is, it also carries "table": the options table of the current context, taken BEFORE the row was read. It is the scope a write over this basis is bound to (save_from()); it
	 * says nothing about the row, so a damaged or newer document is described as it is and the stamp only gates the writes. A context that can not name its table gives an empty stamp that no write accepts.
	 *
	 * @return array{state: string, raw: string|null, settings: Settings, blocker: VersionDecision|null, table: string}
	 */
	public function fresh(): array {
		$table = self::table();
		$raw   = Rows::option( self::OPTION );

		if ( null === $raw ) {
			return self::basis( self::FRESH_ABSENT, null, Settings::from_stored( null ), null, $table );
		}

		$read = SafeData::stored( $raw );

		if ( ! $read['ok'] ) {
			return self::basis( self::FRESH_BLOCKED, $raw, Settings::from_stored( null ), VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ), $table );
		}

		$decision = Versioning::settings( $read['value'], true );

		return self::basis( $decision->is_blocked() ? self::FRESH_BLOCKED : self::FRESH_ROW, $raw, Settings::from_stored( $read['value'] ), $decision->is_blocked() ? $decision : null, $table );
	}

	/**
	 * Writes a whole settings document over the row that fresh() read, and only while the row still holds exactly the bytes that were read: one conditional statement on the exact stored text (or one
	 * INSERT that never replaces a row, when nothing was stored). A document that changed in between, however slightly, is a refused write (WRITE_STALE): the change of another writer is never taken
	 * back, and the caller reads again and decides. Nothing is retried here.
	 *
	 * The document is validated by the one settings schema before anything is written (it has to read back as itself), and a newer or damaged row is never written. What the write came to is told
	 * apart by looking at the row again: a row that holds other bytes is WRITE_STALE, a row exactly as it was read is WRITE_FAILED (the database refused). The hooks WordPress fires after it saved an
	 * option (update_option_{option}, updated_option, or add_option_{option} and added_option for the first row) are fired with the decoded old and new document, as update_option() fires them, so that
	 * the listeners of the product (the schema propagation, the module registry) see the change; a listener that throws does not undo the write. A row that this call creates is autoloaded, as
	 * the settings are everywhere else; the autoload flag of a row that exists is left as it is.
	 *
	 * The basis is also bound to the options table it was read from (its "table"). A basis whose table is missing (a basis of the time before the stamp, one that was rebuilt without it), empty,
	 * malformed or not the options table of the current context is WRITE_FAILED, decided before the document is compared with the basis and before anything is written: identical bytes or an absent row
	 * in another table are no proof about this one, and a refusal that is about the context is never WRITE_STALE (so no caller reads again and rebases onto another table). The context is looked at
	 * again before the row is read back after a refused statement, before the autoload flag and the announcement of a written row, after the autoload flag and between the two actions of the announcement
	 * (a listener of the first one may move the context), so that a context that moved meanwhile gets none of what follows: such a
	 * call answers WRITE_FAILED even when its statement did change a row, because it can not tell which table the statement reached (a row it did change is left as it is, never undone, and the
	 * announcement of that change is not made).
	 *
	 * @param array<string, mixed> $basis    What fresh() answered.
	 * @param Settings             $settings The document to store.
	 * @return string One of the WRITE_ constants.
	 *
	 * @phpstan-param array{state: string, raw: string|null, settings: Settings, blocker: VersionDecision|null, table?: mixed} $basis
	 */
	public function save_from( array $basis, Settings $settings ): string {
		if ( self::FRESH_BLOCKED === $basis['state'] ) {
			return self::WRITE_BLOCKED;
		}

		$table = $basis['table'] ?? null;

		if ( ! is_string( $table ) || ! self::in_table( $table ) ) {
			return self::WRITE_FAILED;
		}

		$document = $settings->to_array();

		// The document must read back as itself: a value the schema would change on its way in is never written.
		if ( Settings::from_stored( $document )->to_array() !== $document ) {
			return self::WRITE_FAILED;
		}

		if ( null !== $basis['raw'] && $basis['settings']->to_array() === $document ) {
			return self::WRITE_UNCHANGED;
		}

		$new = (string) maybe_serialize( $document );

		$done = null === $basis['raw'] ? Rows::insert_option( self::OPTION, $new ) : Rows::replace_option( self::OPTION, $basis['raw'], $new );

		if ( ! $done ) {
			// Nothing changed: the row was changed by somebody else (or created, when none was read), or the statement failed. What is stored now tells which, but only while it is still this table that is read.
			if ( ! self::in_table( $table ) ) {
				return self::WRITE_FAILED;
			}

			$stored = Rows::option( self::OPTION );

			if ( ! self::in_table( $table ) ) {
				return self::WRITE_FAILED;
			}

			return $stored === $basis['raw'] ? self::WRITE_FAILED : self::WRITE_STALE;
		}

		// The statement changed a row. What follows (the autoload flag, the announcement) goes to the current table, so it is only done while that is still the table of the basis.
		if ( ! self::in_table( $table ) ) {
			return self::WRITE_FAILED;
		}

		if ( null === $basis['raw'] && function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, true );

			if ( ! self::in_table( $table ) ) {
				return self::WRITE_FAILED;
			}
		}

		// The announcement is two actions and a listener of the first one may move the context: a move that is seen between them stops the rest, and the call does not claim a written row it could not announce.
		if ( ! $this->announce( $basis['raw'], $new, $table ) ) {
			return self::WRITE_FAILED;
		}

		return self::WRITE_WRITTEN;
	}

	/**
	 * Applies a patch of fields (the patch of SettingsSchema::parse(): a field that is not in it is left alone, null puts a field back to its default) to the settings as the database holds them when the
	 * write happens, for a caller that has no basis of its own to give: one fresh read, one conditional write on its exact bytes (save_from()). A row that is proven to have changed meanwhile is read
	 * again and the patch is applied to what is there now, at most PATCH_ATTEMPTS times in all, so a field that another writer changed in between (the two security choices above all) is kept; a
	 * document that is not writable is never written, however late it appears; a patch that is overtaken every time is not written at all (WRITE_STALE). The patch belongs to the options table of the
	 * context it started in: when the context has moved to another table (before an attempt reads, or while it reads), it stops with WRITE_FAILED and neither reads nor writes the other table; it
	 * never applies itself to what another table holds.
	 *
	 * @param array<string, mixed> $patch The patch of SettingsSchema::parse().
	 * @return array{status: string, blocker: VersionDecision|null} WRITE_WRITTEN, WRITE_UNCHANGED, WRITE_STALE, WRITE_BLOCKED (with the decision that blocks) or WRITE_FAILED.
	 */
	public function patch( array $patch ): array {
		$table = self::table();

		for ( $attempt = 1; $attempt <= self::PATCH_ATTEMPTS; ++$attempt ) {
			if ( ! self::in_table( $table ) ) {
				return array(
					'status'  => self::WRITE_FAILED,
					'blocker' => null,
				);
			}

			$basis = $this->fresh();

			if ( $table !== $basis['table'] || ! self::in_table( $table ) ) {
				return array(
					'status'  => self::WRITE_FAILED,
					'blocker' => null,
				);
			}

			if ( self::FRESH_BLOCKED === $basis['state'] ) {
				return array(
					'status'  => self::WRITE_BLOCKED,
					'blocker' => $basis['blocker'],
				);
			}

			$written = $this->save_from( $basis, $basis['settings']->with_patch( $patch ) );

			if ( self::WRITE_STALE === $written ) {
				continue;
			}

			return array(
				'status'  => $written,
				'blocker' => null,
			);
		}

		return array(
			'status'  => self::WRITE_STALE,
			'blocker' => null,
		);
	}

	/**
	 * Applies a settings INPUT (what a client sent, not yet judged) to the settings as the database holds them when the write happens. It is the writer for every input that
	 * the schema has to judge against the document it will be applied to: the templates may only use the variables of the ACF mappings that the document will hold, and a
	 * change of the mappings may not leave a stored template with a variable that is gone (see SettingsSchema::parse()). Judging the input once, against an earlier read, and
	 * writing the patch later would let another writer change a mapping in between; so each attempt reads the row fresh, judges the input against THAT read and writes the
	 * result by one conditional statement on the exact bytes that were read (save_from()). An input that is not valid against the fresh row is WRITE_INVALID with its
	 * issues and writes nothing; a row that is proven to have changed meanwhile is read again, at most PATCH_ATTEMPTS times in all; a document that is not writable is never
	 * written. Like patch(), it belongs to the options table of the context it started in: a context that has moved to another table stops it with WRITE_FAILED before anything of that table is read,
	 * judged or written.
	 *
	 * @param array<array-key, mixed> $input      The settings input keyed by setting name.
	 * @param string[]|null           $post_types Registered post types the input may name, null to accept any valid slug.
	 * @param string[]|null           $taxonomies Registered taxonomies the input may name, null to accept any valid slug.
	 * @return array{status: string, blocker: VersionDecision|null, issues: Issue[]} WRITE_WRITTEN, WRITE_UNCHANGED, WRITE_INVALID (with the issues), WRITE_STALE, WRITE_BLOCKED (with the decision that blocks) or WRITE_FAILED.
	 */
	public function patch_input( array $input, ?array $post_types, ?array $taxonomies ): array {
		$table = self::table();

		for ( $attempt = 1; $attempt <= self::PATCH_ATTEMPTS; ++$attempt ) {
			if ( ! self::in_table( $table ) ) {
				return array(
					'status'  => self::WRITE_FAILED,
					'blocker' => null,
					'issues'  => array(),
				);
			}

			$basis = $this->fresh();

			if ( $table !== $basis['table'] || ! self::in_table( $table ) ) {
				return array(
					'status'  => self::WRITE_FAILED,
					'blocker' => null,
					'issues'  => array(),
				);
			}

			if ( self::FRESH_BLOCKED === $basis['state'] ) {
				return array(
					'status'  => self::WRITE_BLOCKED,
					'blocker' => $basis['blocker'],
					'issues'  => array(),
				);
			}

			$parsed = SettingsSchema::parse( $input, $post_types, $taxonomies, $basis['settings'] );

			if ( array() !== $parsed['issues'] ) {
				// The sentences are presented against this attempt's own input, type lists and fresh basis (the very ones that were just judged); nothing is read again.
				return array(
					'status'  => self::WRITE_INVALID,
					'blocker' => null,
					'issues'  => SettingsIssueMessages::project( $parsed['issues'], $input, $post_types, $taxonomies, $basis['settings'] ),
				);
			}

			$written = $this->save_from( $basis, $basis['settings']->with_patch( $parsed['patch'] ) );

			if ( self::WRITE_STALE === $written ) {
				continue;
			}

			return array(
				'status'  => $written,
				'blocker' => null,
				'issues'  => array(),
			);
		}

		return array(
			'status'  => self::WRITE_STALE,
			'blocker' => null,
			'issues'  => array(),
		);
	}

	/**
	 * Replaces the whole settings document with this one, for a caller that owns the whole document (a fixture that puts it back): each attempt writes it over what is stored at that moment, by a
	 * conditional write on those exact bytes, so it is never a write that does not look at what it replaces. No caller that changes some fields of the settings uses it: they use patch() or fresh()
	 * and save_from(), which keep what they do not name. Every attempt is bound to the options table the call started in: a context that has moved to another table is false, with nothing read or
	 * written there.
	 *
	 * @param Settings $settings Settings to persist.
	 * @return bool Whether the stored document now equals $settings.
	 */
	public function save( Settings $settings ): bool {
		$table = self::table();

		for ( $attempt = 1; $attempt <= self::PATCH_ATTEMPTS; ++$attempt ) {
			if ( ! self::in_table( $table ) ) {
				return false;
			}

			$basis = $this->fresh();

			if ( $table !== $basis['table'] || ! self::in_table( $table ) ) {
				return false;
			}

			$written = $this->save_from( $basis, $settings );

			if ( self::WRITE_STALE === $written ) {
				continue;
			}

			return self::WRITE_WRITTEN === $written || self::WRITE_UNCHANGED === $written;
		}

		return false;
	}

	/**
	 * The answer of fresh().
	 *
	 * @param string               $state    One of the FRESH_ constants.
	 * @param string|null          $raw      The exact stored text, null for none.
	 * @param Settings             $settings The settings.
	 * @param VersionDecision|null $blocker  The decision that blocks the writes, null for none.
	 * @param string               $table    The options table of the context, taken before the row was read ('' when the context names none).
	 * @return array{state: string, raw: string|null, settings: Settings, blocker: VersionDecision|null, table: string}
	 */
	private static function basis( string $state, ?string $raw, Settings $settings, ?VersionDecision $blocker, string $table ): array {
		return array(
			'state'    => $state,
			'raw'      => $raw,
			'settings' => $settings,
			'blocker'  => $blocker,
			'table'    => $table,
		);
	}

	/**
	 * The options table of the current context, exactly as $wpdb names it ('' when it names none).
	 */
	private static function table(): string {
		global $wpdb;

		$table = $wpdb->options ?? null;

		return is_string( $table ) ? $table : '';
	}

	/**
	 * Whether the current context is this table: the stamp is the name of one table and it is the options table of the context right now.
	 *
	 * @param string $table The stamp.
	 *
	 * @phpstan-impure
	 */
	private static function in_table( string $table ): bool {
		return 1 === preg_match( self::TABLE_NAME, $table ) && self::table() === $table;
	}

	/**
	 * Fires the hooks WordPress fires after it saved an option, with the decoded old and new document; a listener that throws does not undo the write. The context is looked at again between the
	 * two actions: when it is no longer the table of the write, the second action is not fired and the answer is false (the first one already went out and is not taken back).
	 *
	 * @param string|null $old_raw The exact text before, null when there was no row.
	 * @param string      $new_raw The exact text after.
	 * @param string      $table   The options table the write went to.
	 * @return bool Whether the context was still the table of the write whenever it was looked at, up to and including the end (also when nothing was announced because a text could not be read, or a listener threw: the write stands).
	 */
	private function announce( ?string $old_raw, string $new_raw, string $table ): bool {
		$new = SafeData::stored( $new_raw );
		$old = null === $old_raw ? array(
			'ok'    => true,
			'value' => false,
		) : SafeData::stored( $old_raw );

		// A text that can not be read as plain data is not announced at all: the write stands.
		if ( ! $new['ok'] || ! $old['ok'] ) {
			return self::in_table( $table );
		}

		try {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- These are the core hooks that update_option() and add_option() fire after a saved change, fired for the same event with the same arguments, so their names must not be prefixed.
			if ( null === $old_raw ) {
				do_action( 'add_option_' . self::OPTION, self::OPTION, $new['value'] );

				if ( ! self::in_table( $table ) ) {
					return false;
				}

				do_action( 'added_option', self::OPTION, $new['value'] );
			} else {
				do_action( 'update_option_' . self::OPTION, $old['value'], $new['value'], self::OPTION );

				if ( ! self::in_table( $table ) ) {
					return false;
				}

				do_action( 'updated_option', self::OPTION, $old['value'], $new['value'] );
			}
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		} catch ( Throwable ) {
			// A listener that throws does not undo the write; a listener that moved the context before it threw is still a move.
			return self::in_table( $table );
		}

		return self::in_table( $table );
	}

	/**
	 * Option sanitiser for the legacy and the direct WordPress writes (options.php, a plain update_option()): treats the value as a complete settings document (a form post or a stored
	 * document), validates it strictly and returns the normalised document. On any problem the value that is
	 * currently stored is returned unchanged and the problems are reported through the Settings API. It validates; it does not make the write atomic (the writers of the product have save_from()).
	 *
	 * @param mixed $input Submitted or stored settings document.
	 */
	public function sanitize( mixed $input ): mixed {
		$stored   = get_option( self::OPTION, null );
		$decision = Versioning::settings( $stored, true );

		// A newer, unknown or damaged stored document, and a v1 one that this write would round-trip with loss
		// (an unknown field, an invalid value), is never rewritten: returning exactly what is stored makes
		// update_option() see "unchanged".
		if ( $decision->is_blocked() ) {
			$this->report( 'magneroseo_' . $decision->code, __( 'The settings were not saved.', 'magnero-seo' ) . ' ' . VersionMessages::message( $decision ) );

			return $stored;
		}

		// Rejecting must never store a non-document (false/'') and never rewrite a readable one: an existing
		// document is handed back as it is, an unset option falls back to the defaults.
		$current = is_array( $stored ) ? $stored : Settings::from_stored( null )->to_array();

		if ( ! is_array( $input ) ) {
			$this->report( 'magneroseo_invalid_settings', __( 'The settings were not saved: the submitted value is not a settings document.', 'magnero-seo' ) );

			return $current;
		}

		$input = SettingsSchema::coerce_form( $input );
		// The input is a COMPLETE document: what it does not say is the default, so it is judged as the document it will be, with no mapping borrowed from the stored one. A template that uses a
		// variable its own input does not register is refused, and the stored document stays: the value returned below is always valid on its own.
		$parsed = SettingsSchema::parse( $input, null, null );

		if ( array() !== $parsed['issues'] ) {
			// Presented against the same complete document, with no type list and no basis, exactly as it was judged above.
			foreach ( SettingsIssueMessages::project( $parsed['issues'], $input, null, null ) as $issue ) {
				$this->report( 'magneroseo_' . $issue->code, __( 'The settings were not saved.', 'magnero-seo' ) . ' ' . $issue->message );
			}

			return $current;
		}

		return Settings::from_stored( null )->with_patch( $parsed['patch'] )->to_array();
	}

	/**
	 * The Settings API message list only exists in the admin; outside it (REST, WP-CLI, cron) a rejected
	 * document is simply not stored.
	 *
	 * @param string $code    Settings error code.
	 * @param string $message Message shown to the user.
	 */
	private function report( string $code, string $message ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, $code, $message );
		}
	}
}
