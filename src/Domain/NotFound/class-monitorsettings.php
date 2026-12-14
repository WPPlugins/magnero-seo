<?php
/**
 * The settings document of the 404 monitor: opt-in switch, retention, capacity and exclusions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

use InvalidArgumentException;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;

/**
 * The settings document of the 404 monitor (option "magneroseo_notfound_settings"), apart from the site settings. A pure value: no WordPress call.
 *
 * - Reader: lenient for the values a build has always had (an invalid value falls back to its default) and strict for what it did not (see Versions); the
 *   switch is on only for exactly true; a newer or unreadable document reads as the defaults. state() lets a writer refuse to overwrite such a document.
 * - Writer: parse() is strict. Any issue refuses the whole input and returns the unchanged base; a null resets a key to its default.
 * - Values: enabled (off by default), ttl_days 1-365 (30), max_rows 100-10000 (1000; 0 and negatives are refused), exclude_bots (on),
 *   exclude_extensions (at most 50, 1-10 letters or digits), exclude_paths (at most 50, rule-source form, 256 bytes, never "/"), exclude_patterns
 *   (at most 10, 256 bytes, valid for a redirect regex rule), ignore_paths (at most 200 exact addresses, rule-source form, 512 bytes, "/" allowed: the
 *   address itself and nothing that merely starts with it, which is what "ignore this 404" means). A list with one bad entry is invalid as a whole; an
 *   empty list is valid.
 * - Versions: the document has two formats, and the one written is the lowest that can say what the settings hold.
 *     - Version 1 (LEGACY_VERSION, the format every earlier build wrote and reads): the seven keys of LEGACY_KEYS and no other.
 *     - Version 2 (VERSION): the same keys and ignore_paths. It is written only while at least one address is ignored, so a site that ignores nothing
 *       keeps a document an earlier build still reads and writes as before. An earlier build that meets a version 2 document does not know the format: it
 *       reads the defaults and refuses to write over it (it never reads the document without the list and writes it back), so an ignored address cannot be
 *       lost by running an older build. Removing the last ignored address writes the version 1 document again.
 *     - The key sets are closed. A document with a key its version does not have (ignore_paths in a version 1 document, any unknown key in either) is not
 *       a document of this build: state() says invalid, it reads as the defaults and nothing writes over it. An ignore_paths value of a version 2 document
 *       that is not a valid list is invalid in the same way, never an empty list. A version above VERSION is "newer": read as the defaults, never written.
 *     - Reading never writes: from_stored() and state() change nothing, and a version 1 document is read as it is (ignore_paths is the empty list).
 */
final class MonitorSettings {

	/**
	 * The newest format of the document: the one that has ignore_paths. What a build of this class reads and writes up to.
	 */
	public const VERSION = 2;

	/**
	 * The format every earlier build wrote: the keys of LEGACY_KEYS.
	 */
	public const LEGACY_VERSION = 1;

	/**
	 * The formats of the document this build reads, and that a settings file may name.
	 */
	public const VERSIONS = array( self::LEGACY_VERSION, self::VERSION );

	public const STATE_ABSENT  = 'absent';
	public const STATE_CURRENT = 'current';
	public const STATE_NEWER   = 'newer';
	public const STATE_INVALID = 'invalid';

	public const TTL_DAYS_MIN     = 1;
	public const TTL_DAYS_MAX     = 365;
	public const TTL_DAYS_DEFAULT = 30;

	public const MAX_ROWS_MIN     = 100;
	public const MAX_ROWS_MAX     = 10000;
	public const MAX_ROWS_DEFAULT = 1000;

	/**
	 * The most entries of each list, counted on what is submitted.
	 */
	public const EXTENSIONS_MAX = 50;
	public const PATHS_MAX      = 50;
	public const PATTERNS_MAX   = 10;
	public const IGNORE_MAX     = 200;

	/**
	 * The longest entry of each list, in bytes. An ignored address may be as long as the monitor records one (Policy::MAX_PATH_BYTES).
	 */
	public const EXTENSION_MAX_BYTES   = 10;
	public const PATH_MAX_BYTES        = 256;
	public const PATTERN_MAX_BYTES     = 256;
	public const IGNORE_PATH_MAX_BYTES = 512;

	/**
	 * The most bytes of the text a form posts for one list; a longer text is handed back as posted and refused.
	 */
	public const FORM_LIST_MAX_BYTES = 16384;

	/**
	 * The extensions that are not recorded until the owner changes the list.
	 */
	public const DEFAULT_EXTENSIONS = array( 'css', 'js', 'map', 'ico', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'woff', 'woff2', 'ttf', 'eot', 'otf', 'mp3', 'mp4', 'webm', 'php', 'asp', 'aspx', 'jsp', 'cgi' );

	/**
	 * The path prefixes that are not recorded until the owner changes the list.
	 */
	public const DEFAULT_PATHS = array( '/.well-known/', '/wp-content/', '/wp-includes/' );

	/**
	 * The keys of a version 1 document apart from the version, in the order they are written.
	 */
	public const LEGACY_KEYS = array( 'enabled', 'ttl_days', 'max_rows', 'exclude_bots', 'exclude_extensions', 'exclude_paths', 'exclude_patterns' );

	/**
	 * The keys of a version 2 document apart from the version, in the order they are written: the keys of version 1 and ignore_paths.
	 */
	public const KEYS = array( 'enabled', 'ttl_days', 'max_rows', 'exclude_bots', 'exclude_extensions', 'exclude_paths', 'exclude_patterns', 'ignore_paths' );

	private const BOOL_KEYS = array( 'enabled', 'exclude_bots' );

	private const LIST_KEYS = array( 'exclude_extensions', 'exclude_paths', 'exclude_patterns', 'ignore_paths' );

	/**
	 * Creates the settings from a complete, already normalised document.
	 *
	 * @param array<string, mixed> $data A complete document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The default document, in the format of version 1 (the monitor is off and nothing is ignored): what every earlier build wrote for the defaults, so a
	 * comparison with it (is the stored document the default?) means the same as it always did.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_merge( array( 'version' => self::LEGACY_VERSION ), self::default_values() );
	}

	/**
	 * The settings every reader gets when nothing usable is stored.
	 */
	public static function default_settings(): self {
		return new self( self::full_defaults() );
	}

	/**
	 * What a stored value is: nothing, a document this build reads (of version 1 or 2, with the keys of its version only and, in version 2, a valid
	 * ignore_paths), one of a newer version, or something that is no document (anything else, a key that the version does not have included).
	 *
	 * @param mixed $raw The stored option value, any type.
	 */
	public static function state( mixed $raw ): string {
		if ( null === $raw || false === $raw || '' === $raw ) {
			return self::STATE_ABSENT;
		}

		if ( ! is_array( $raw ) ) {
			return self::STATE_INVALID;
		}

		$version = $raw['version'] ?? null;

		if ( ! is_int( $version ) || $version < 1 ) {
			return self::STATE_INVALID;
		}

		if ( $version > self::VERSION ) {
			return self::STATE_NEWER;
		}

		// The key set of a version is closed: a key it does not have is never ignored and never read as empty.
		$known = self::LEGACY_VERSION === $version ? self::LEGACY_KEYS : self::KEYS;

		foreach ( array_keys( $raw ) as $key ) {
			if ( 'version' !== $key && ( ! is_string( $key ) || ! in_array( $key, $known, true ) ) ) {
				return self::STATE_INVALID;
			}
		}

		// The list of ignored addresses has no default to fall back to: one that is not exactly a valid list makes the whole document invalid.
		if ( array_key_exists( 'ignore_paths', $raw ) ) {
			$issues = array();
			$list   = self::value( 'ignore_paths', $raw['ignore_paths'], $issues );

			if ( array() !== $issues || ! $list[0] ) {
				return self::STATE_INVALID;
			}
		}

		return self::STATE_CURRENT;
	}

	/**
	 * Reads whatever is stored, never throwing and never writing: a missing, newer or unreadable document gives the defaults, and a value of a current
	 * document that is not valid gives the default of that value only (except ignore_paths, which state() has already judged: it is valid here or the
	 * document is not current). The switch is on only when the stored value is exactly true. A version 1 document is read as it is, with nothing ignored.
	 *
	 * @param mixed $raw The stored option value, any type.
	 */
	public static function from_stored( mixed $raw ): self {
		$data = self::full_defaults();

		if ( self::STATE_CURRENT !== self::state( $raw ) || ! is_array( $raw ) ) {
			return new self( $data );
		}

		foreach ( self::LEGACY_VERSION === ( $raw['version'] ?? null ) ? self::LEGACY_KEYS : self::KEYS as $key ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}

			$issues = array();
			$parsed = self::value( $key, $raw[ $key ], $issues );

			if ( $parsed[0] && null !== $parsed[1] ) {
				$data[ $key ] = $parsed[1];
			}
		}

		return new self( $data );
	}

	/**
	 * Applies an input to a base, strictly. Unknown keys, wrong types, out of range numbers and bad list entries are issues; with any
	 * issue the returned settings are the base, unchanged, so a caller that stores them stores nothing new. A null value resets that
	 * key to its default. The version may be given as 1 or 2 (it only says which format the input came from: the format that is written is
	 * decided by the settings, see to_array()); an input that says version 1 and has ignore_paths is refused, because version 1 has no such key.
	 *
	 * @param array<array-key, mixed> $input The keys to change.
	 * @param self|null               $base  The settings the input is applied to; the defaults when null.
	 * @return array{settings: self, issues: list<Issue>}
	 */
	public static function parse( array $input, ?self $base = null ): array {
		$base   = $base ?? self::default_settings();
		$data   = $base->data;
		$issues = array();

		if ( ( $input['version'] ?? null ) === self::LEGACY_VERSION && array_key_exists( 'ignore_paths', $input ) ) {
			$issues[] = new Issue( 'ignore_paths', 'unknown_key', 'A version 1 document has no "ignore_paths".' );
		}

		foreach ( $input as $key => $value ) {
			$path = (string) $key;

			if ( 'version' === $key ) {
				if ( ! in_array( $value, self::VERSIONS, true ) ) {
					$issues[] = new Issue( $path, 'readonly', '"version" is read-only and is 1 or 2.' );
				}

				continue;
			}

			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				$issues[] = new Issue( $path, 'unknown_key', 'Unknown 404 monitor setting.' );
				continue;
			}

			if ( null === $value ) {
				$data[ $key ] = self::full_defaults()[ $key ];
				continue;
			}

			$parsed = self::value( $key, $value, $issues );

			if ( $parsed[0] ) {
				$data[ $key ] = $parsed[1];
			}
		}

		return array(
			'settings' => array() === $issues ? new self( $data ) : $base,
			'issues'   => $issues,
		);
	}

	/**
	 * Turns what a browser form posts into what parse() expects. A flag is true for "1", "true", "on" and "yes" and false for "0",
	 * "false", "off" and "no" (blank is null, the default); a whole number is plain digits (blank is null); a list is the text of its
	 * lines (one entry per line, blanks around a line ignored, empty lines skipped, one leading dot of an extension ignored), and a
	 * text with nothing in it is the empty list, not the default. Whatever cannot be read exactly is handed back as it was posted,
	 * so that parse() refuses it; nothing is guessed or cut short.
	 *
	 * @param array<array-key, mixed> $input What the form posted.
	 * @return array<array-key, mixed>
	 */
	public static function coerce_form( array $input ): array {
		foreach ( self::BOOL_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_bool( $input[ $key ] );
			}
		}

		foreach ( array( 'ttl_days', 'max_rows' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_integer( $input[ $key ] );
			}
		}

		foreach ( self::LIST_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_list( $input[ $key ], 'exclude_extensions' === $key );
			}
		}

		return $input;
	}

	/**
	 * The document as it is stored and written: the lowest format that can say what the settings hold (see the class comment). Version 1 with the
	 * seven keys of LEGACY_KEYS while no address is ignored (byte for byte what an earlier build writes), version 2 with ignore_paths as well while at
	 * least one is.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$document = array( 'version' => $this->document_version() );

		foreach ( 1 === $document['version'] ? self::LEGACY_KEYS : self::KEYS as $key ) {
			$document[ $key ] = $this->data[ $key ];
		}

		return $document;
	}

	/**
	 * Every setting this build knows with its value, ignore_paths included even when it is empty, under the version the document is written with: for a
	 * screen or a tool that shows the settings. It is not what is stored (see to_array()); the two have the same values.
	 *
	 * @return array<string, mixed>
	 */
	public function to_full_array(): array {
		$document = array( 'version' => $this->document_version() );

		foreach ( self::KEYS as $key ) {
			$document[ $key ] = $this->data[ $key ];
		}

		return $document;
	}

	/**
	 * The format the document is written in: 2 while an address is ignored, else 1.
	 */
	public function document_version(): int {
		return array() === $this->ignore_paths() ? self::LEGACY_VERSION : self::VERSION;
	}

	/**
	 * Whether the monitor is switched on. Off unless the value is exactly true.
	 */
	public function enabled(): bool {
		return true === $this->data['enabled'];
	}

	/**
	 * How many days a row is kept after it was last seen.
	 */
	public function ttl_days(): int {
		return (int) $this->data['ttl_days'];
	}

	/**
	 * The most rows the table may hold.
	 */
	public function max_rows(): int {
		return (int) $this->data['max_rows'];
	}

	/**
	 * Whether the requests of crawlers and scripts are left out.
	 */
	public function exclude_bots(): bool {
		return false !== $this->data['exclude_bots'];
	}

	/**
	 * The excluded file extensions, lower case.
	 *
	 * @return string[]
	 */
	public function exclude_extensions(): array {
		return $this->strings( 'exclude_extensions' );
	}

	/**
	 * The excluded path prefixes, in the canonical form of a rule source.
	 *
	 * @return string[]
	 */
	public function exclude_paths(): array {
		return $this->strings( 'exclude_paths' );
	}

	/**
	 * The excluded path patterns, as written (they are compiled by MatchRule where they are used).
	 *
	 * @return string[]
	 */
	public function exclude_patterns(): array {
		return $this->strings( 'exclude_patterns' );
	}

	/**
	 * The addresses that are not recorded, each one exactly (never as a prefix), in the canonical form of a rule source and measured from the site root
	 * like the other lists: the owner's "ignore this 404".
	 *
	 * @return string[]
	 */
	public function ignore_paths(): array {
		return $this->strings( 'ignore_paths' );
	}

	/**
	 * The values of the keys of version 1 when nothing is stored: the monitor is off.
	 *
	 * @return array<string, mixed>
	 */
	private static function default_values(): array {
		return array(
			'enabled'            => false,
			'ttl_days'           => self::TTL_DAYS_DEFAULT,
			'max_rows'           => self::MAX_ROWS_DEFAULT,
			'exclude_bots'       => true,
			'exclude_extensions' => self::DEFAULT_EXTENSIONS,
			'exclude_paths'      => self::DEFAULT_PATHS,
			'exclude_patterns'   => array(),
		);
	}

	/**
	 * The values of every key of the newest format when nothing is stored: the keys of version 1 and no ignored address.
	 *
	 * @return array<string, mixed>
	 */
	private static function full_defaults(): array {
		return self::default_values() + array( 'ignore_paths' => array() );
	}

	/**
	 * One list of the document as plain texts.
	 *
	 * @param string $key Key of the list.
	 * @return string[]
	 */
	private function strings( string $key ): array {
		$strings = array();

		foreach ( (array) $this->data[ $key ] as $entry ) {
			if ( is_string( $entry ) ) {
				$strings[] = $entry;
			}
		}

		return $strings;
	}

	/**
	 * Reads one value of a known key.
	 *
	 * @param string  $key     Key of the value.
	 * @param mixed   $value   The value as given, never null for a caller that resets.
	 * @param Issue[] &$issues Issues of the whole input.
	 * @return array{0: bool, 1: mixed} Whether the value is usable and the normalised value.
	 */
	private static function value( string $key, mixed $value, array &$issues ): array {
		if ( in_array( $key, self::BOOL_KEYS, true ) ) {
			if ( ! is_bool( $value ) ) {
				$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be true or false.', $key ) );

				return array( false, null );
			}

			return array( true, $value );
		}

		if ( 'ttl_days' === $key ) {
			return self::integer( $key, $value, self::TTL_DAYS_MIN, self::TTL_DAYS_MAX, $issues );
		}

		if ( 'max_rows' === $key ) {
			return self::integer( $key, $value, self::MAX_ROWS_MIN, self::MAX_ROWS_MAX, $issues );
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be a list of texts.', $key ) );

			return array( false, null );
		}

		$limit = match ( $key ) {
			'exclude_extensions' => self::EXTENSIONS_MAX,
			'exclude_paths' => self::PATHS_MAX,
			'ignore_paths' => self::IGNORE_MAX,
			default => self::PATTERNS_MAX,
		};

		if ( count( $value ) > $limit ) {
			$issues[] = new Issue( $key, 'too_many', sprintf( '"%s" must not have more than %d entries.', $key, $limit ) );

			return array( false, null );
		}

		$entries = array();

		foreach ( $value as $index => $entry ) {
			$clean = match ( $key ) {
				'exclude_extensions' => self::extension( $entry ),
				'exclude_paths' => self::path_prefix( $entry ),
				'ignore_paths' => self::exact_path( $entry ),
				default => self::pattern( $entry ),
			};

			if ( null === $clean ) {
				$issues[] = new Issue( $key, 'invalid_entry', sprintf( 'Entry %1$d of "%2$s" is not valid. %3$s', $index + 1, $key, self::entry_rule( $key ) ) );

				return array( false, null );
			}

			$entries[ $clean ] = $clean;
		}

		return array( true, array_values( $entries ) );
	}

	/**
	 * What a valid entry of a list looks like, for the message of a refused one.
	 *
	 * @param string $key Key of the list.
	 */
	private static function entry_rule( string $key ): string {
		return match ( $key ) {
			'exclude_extensions' => sprintf( 'An extension is 1 to %d letters or digits, written without the dot.', self::EXTENSION_MAX_BYTES ),
			'exclude_paths' => sprintf( 'A path starts with a slash, uses ASCII path characters only, has no query, fragment or dot segment, is at most %d bytes and is not just "/".', self::PATH_MAX_BYTES ),
			'ignore_paths' => sprintf( 'An ignored address starts with a slash, uses ASCII path characters only, has no query, fragment or dot segment, and is at most %d bytes.', self::IGNORE_PATH_MAX_BYTES ),
			default => sprintf( 'A pattern is 1 to %d bytes of printable ASCII without spaces, "#" and "(*", and it has to compile.', self::PATTERN_MAX_BYTES ),
		};
	}

	/**
	 * Checks one whole number.
	 *
	 * @param string  $key     Key of the value.
	 * @param mixed   $value   The value as given.
	 * @param int     $min     Smallest accepted value.
	 * @param int     $max     Largest accepted value.
	 * @param Issue[] &$issues Issues of the whole input.
	 * @return array{0: bool, 1: ?int}
	 */
	private static function integer( string $key, mixed $value, int $min, int $max, array &$issues ): array {
		if ( ! is_int( $value ) ) {
			$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be a whole number.', $key ) );

			return array( false, null );
		}

		if ( $value < $min || $value > $max ) {
			$issues[] = new Issue( $key, 'out_of_range', sprintf( '"%1$s" must be from %2$d to %3$d.', $key, $min, $max ) );

			return array( false, null );
		}

		return array( true, $value );
	}

	/**
	 * One extension in its lower case form, or null when it is not one: a text of 1 to 10 ASCII letters or digits.
	 *
	 * @param mixed $entry One entry as given.
	 */
	private static function extension( mixed $entry ): ?string {
		if ( ! is_string( $entry ) || strlen( $entry ) < 1 || strlen( $entry ) > self::EXTENSION_MAX_BYTES ) {
			return null;
		}

		$name = strtolower( $entry );

		return strspn( $name, 'abcdefghijklmnopqrstuvwxyz0123456789' ) === strlen( $name ) ? $name : null;
	}

	/**
	 * One path prefix in the canonical form of a rule source, or null when it is not valid: at most 256 bytes, a valid source path
	 * (Rule::normalize_source()), and not the root itself.
	 *
	 * @param mixed $entry One entry as given.
	 */
	private static function path_prefix( mixed $entry ): ?string {
		if ( ! is_string( $entry ) || strlen( $entry ) > self::PATH_MAX_BYTES ) {
			return null;
		}

		$canonical = Rule::normalize_source( $entry );

		return null === $canonical || '/' === $canonical ? null : $canonical;
	}

	/**
	 * One ignored address in the canonical form of a rule source, or null when it is not valid: at most 512 bytes and a valid source path
	 * (Rule::normalize_source()). The root itself is a valid address here (it is compared exactly, never as a prefix).
	 *
	 * @param mixed $entry One entry as given.
	 */
	private static function exact_path( mixed $entry ): ?string {
		if ( ! is_string( $entry ) || strlen( $entry ) > self::IGNORE_PATH_MAX_BYTES ) {
			return null;
		}

		return Rule::normalize_source( $entry );
	}

	/**
	 * One pattern as written, or null when it is not valid: at most 256 bytes and accepted by the redirect regex rule (printable ASCII,
	 * no space, no "#", no "(*", it compiles and runs on an empty subject without a PCRE error).
	 *
	 * @param mixed $entry One entry as given.
	 */
	private static function pattern( mixed $entry ): ?string {
		if ( ! is_string( $entry ) || strlen( $entry ) > self::PATTERN_MAX_BYTES ) {
			return null;
		}

		try {
			MatchRule::create( $entry, '/', 301, MatchRule::REGEX, '', MatchRule::QUERY_IGNORE, true, false );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $entry;
	}

	/**
	 * Reads a posted flag: blank is null, the usual true and false words become booleans, anything else is handed back as posted.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_bool( mixed $value ): mixed {
		if ( null === $value || is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$lower = strtolower( trim( $value ) );

			if ( '' === $lower ) {
				return null;
			}

			if ( in_array( $lower, array( '1', 'true', 'on', 'yes' ), true ) ) {
				return true;
			}

			if ( in_array( $lower, array( '0', 'false', 'off', 'no' ), true ) ) {
				return false;
			}
		}

		return $value;
	}

	/**
	 * Reads a posted whole number: blank is null, plain digits (no sign, no leading zero, at most six of them) become an integer,
	 * anything else is handed back as posted.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_integer( mixed $value ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return null;
		}

		return 1 === preg_match( '/^(?:0|[1-9][0-9]{0,5})$/D', $text ) ? (int) $text : $value;
	}

	/**
	 * Reads the posted text of a list: one entry per line. A text longer than FORM_LIST_MAX_BYTES is handed back as posted, and a
	 * value that is not a text (a list posted as name[]=...) is handed on untouched for parse() to judge. The text is cut at LF or CRLF,
	 * the blanks (spaces and tabs) around each line are ignored, an empty line is skipped and, for extensions, one leading dot is
	 * ignored. A text with no entry is the empty list.
	 *
	 * @param mixed $value     Posted value.
	 * @param bool  $extension Whether the entries are file extensions.
	 */
	private static function form_list( mixed $value, bool $extension ): mixed {
		if ( ! is_string( $value ) || strlen( $value ) > self::FORM_LIST_MAX_BYTES ) {
			return $value;
		}

		$lines = preg_split( '/\r?\n/', $value );

		if ( false === $lines ) {
			return $value;
		}

		$entries = array();

		foreach ( $lines as $line ) {
			$entry = trim( $line, " \t" );

			if ( $extension && str_starts_with( $entry, '.' ) ) {
				$entry = substr( $entry, 1 );
			}

			if ( '' !== $entry ) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}
}
