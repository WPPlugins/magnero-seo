<?php
/**
 * The cursor and the attributes of the HTML sitemap: strict, bounded, pure.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * Where the HTML sitemap of a visitor continues, as a value, and the rules of the three shortcode attributes, as pure
 * functions of text. Nothing here knows WordPress, a request or a clock.
 *
 * The cursor names one source of the map and the last SCANNED identifier in it ("posts:post~120": the rows of that
 * source after 120 are next; "users~0" is the start of the users). It is the keyset position of Source::next(), never an
 * offset and never a count. The token is a short plain text of at most 512 bytes in one exact shape: a source key
 * ("users", "posts:{type}" or "taxonomies:{taxonomy}", the key rules of Route::is_subtype()), a tilde and the canonical
 * decimal digits of an identifier that fits a PHP integer (PHP_INT_MAX is a real one; nothing is added to it, no float
 * is made of it). Everything else is refused as it is, whatever the reason: a value that is not a string, one that is too
 * long, one that is not in that shape, a leading zero, a sign, a space, digits that do not fit an integer, a source key
 * that is not one of the keys the caller allows. Nothing is repaired, decoded, unserialized or trimmed, and no
 * source or query is asked about to judge a token.
 *
 * A cursor is untrusted navigation and nothing more: anyone can write one, it carries no right and no snapshot of the
 * store, and a position that no longer exists simply reads the rows after it.
 *
 * The three attributes of the shortcode (source, per_page, instance) are judged here too, on their exact text:
 * "source" is "all" or exactly one source key; "per_page" is the canonical decimal of 1 to 200; "instance" is a lower case
 * ASCII letter followed by up to 31 lower case letters, digits, underscores or hyphens. A value that fails is not
 * repaired and not replaced by the default.
 */
final class HtmlCursor {

	/**
	 * The prefix of the query variable of a map: the variable of the instance "main" is "magneroseo_map_main".
	 */
	public const QUERY_PREFIX = 'magneroseo_map_';

	/**
	 * The most bytes of a cursor token that is looked at; a longer value is refused without being read further.
	 */
	public const MAX_TOKEN_BYTES = 512;

	/**
	 * The source attribute value that stands for every source.
	 */
	public const ALL = 'all';

	/**
	 * The default instance name.
	 */
	public const DEFAULT_INSTANCE = 'main';

	/**
	 * The default number of links of a page.
	 */
	public const DEFAULT_PER_PAGE = 100;

	/**
	 * The most links a page may be asked to hold.
	 */
	public const MAX_PER_PAGE = 200;

	/**
	 * The most cursors of other maps that are carried in a link.
	 */
	public const MAX_OTHERS = 8;

	/**
	 * The shape of a source key: the sources of Bootstrap's factory.
	 */
	private const KEY_PATTERN = '/\A(?:users|(?:posts|taxonomies):[a-z0-9_-]{1,32})\z/D';

	/**
	 * The shape of a token: a source key, a tilde and the digits of an identifier.
	 */
	private const TOKEN_PATTERN = '/\A(users|(?:posts|taxonomies):[a-z0-9_-]{1,32})~(0|[1-9][0-9]{0,18})\z/D';

	/**
	 * The shape of an instance name.
	 */
	private const INSTANCE_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}\z/D';

	/**
	 * The shape of the canonical decimal of the page size, before its range is judged.
	 */
	private const PER_PAGE_PATTERN = '/\A[1-9][0-9]{0,2}\z/D';

	/**
	 * Creates the cursor; use at() or parse().
	 *
	 * @param string $source The key of the source the next rows are read from.
	 * @param int    $after  The last scanned identifier in that source, at least 0.
	 */
	private function __construct(
		public readonly string $source,
		public readonly int $after,
	) {
	}

	/**
	 * The cursor at a position of a source, or null when the key is not a source key or the identifier is negative.
	 *
	 * @param string $source The source key.
	 * @param int    $after  The last scanned identifier, 0 for the start of the source.
	 */
	public static function at( string $source, int $after ): ?self {
		return self::is_source( $source ) && $after >= 0 ? new self( $source, $after ) : null;
	}

	/**
	 * Judges a token by its shape alone: no list of sources is asked, so it says only that the text is a well formed
	 * position. A value that is not a string, is longer than 512 bytes or has another shape gives null.
	 *
	 * @param mixed $raw The candidate token, any type.
	 */
	public static function shaped( mixed $raw ): ?self {
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_TOKEN_BYTES || 1 !== preg_match( self::TOKEN_PATTERN, $raw, $found ) ) {
			return null;
		}

		$digits = $found[2];

		// A number with more digits than PHP_INT_MAX saturates when it is cast and no longer reads back as the same digits.
		return (string) (int) $digits === $digits ? new self( $found[1], (int) $digits ) : null;
	}

	/**
	 * Judges a token and the source it names: well formed (see shaped()) and the source one of the allowed keys.
	 *
	 * @param mixed    $raw     The candidate token, any type.
	 * @param string[] $allowed The keys of the sources this map may read.
	 */
	public static function parse( mixed $raw, array $allowed ): ?self {
		$cursor = self::shaped( $raw );

		return null !== $cursor && in_array( $cursor->source, $allowed, true ) ? $cursor : null;
	}

	/**
	 * The token of the cursor, the exact text parse() reads back.
	 */
	public function token(): string {
		return $this->source . '~' . $this->after;
	}

	/**
	 * The name of the query variable of an instance.
	 *
	 * @param string $instance A valid instance name (see is_instance()).
	 */
	public static function query_key( string $instance ): string {
		return self::QUERY_PREFIX . $instance;
	}

	/**
	 * The cursors of the other maps of the page that a link has to keep: the query variables whose name is the prefix and
	 * a valid instance name other than this one, and whose value is a well formed token. Everything else of the request is
	 * dropped. At most eight are kept, the first ones in the order of their names, so that a link stays short.
	 *
	 * @param array<array-key, mixed> $query    The query variables of the request, as given.
	 * @param string                  $instance The instance whose own variable is left out.
	 * @return array<string, string> The variable name and the token, by name in ascending order.
	 */
	public static function others( array $query, string $instance ): array {
		$own   = self::query_key( $instance );
		$found = array();

		foreach ( $query as $name => $value ) {
			if ( ! is_string( $name ) || $name === $own || ! str_starts_with( $name, self::QUERY_PREFIX ) || ! self::is_instance( substr( $name, strlen( self::QUERY_PREFIX ) ) ) ) {
				continue;
			}

			if ( self::shaped( $value ) instanceof self && is_string( $value ) ) {
				$found[ $name ] = $value;
			}
		}

		ksort( $found, SORT_STRING );

		return array_slice( $found, 0, self::MAX_OTHERS, true );
	}

	/**
	 * Whether the text is a source key.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	public static function is_source( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::KEY_PATTERN, $value );
	}

	/**
	 * Whether the text is a valid instance name.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	public static function is_instance( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::INSTANCE_PATTERN, $value );
	}

	/**
	 * The page size of an attribute value: the canonical decimal of 1 to 200, null for anything else.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	public static function per_page( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( self::PER_PAGE_PATTERN, $value ) ) {
			return null;
		}

		$number = (int) $value;

		return $number <= self::MAX_PER_PAGE ? $number : null;
	}

	/**
	 * The three attributes of the shortcode, judged on their exact text. The values are what the shortcode parser gave (strings;
	 * nothing is coerced here), the missing ones are the defaults.
	 *
	 * @param array<array-key, mixed> $atts The attributes after the defaults were applied: "source", "per_page" and "instance".
	 * @return array{source: string, per_page: int, instance: string}|null The attributes, or null when any of them is not valid.
	 */
	public static function attributes( array $atts ): ?array {
		$source   = $atts['source'] ?? self::ALL;
		$per_page = self::per_page( $atts['per_page'] ?? (string) self::DEFAULT_PER_PAGE );
		$instance = $atts['instance'] ?? self::DEFAULT_INSTANCE;

		if ( ( self::ALL !== $source && ! self::is_source( $source ) ) || null === $per_page || ! self::is_instance( $instance ) ) {
			return null;
		}

		return array(
			'source'   => (string) $source,
			'per_page' => $per_page,
			'instance' => (string) $instance,
		);
	}
}
