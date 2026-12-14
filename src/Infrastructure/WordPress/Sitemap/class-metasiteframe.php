<?php
/**
 * The site frame a metadata reader or scope is bound to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Domain\Sitemap\SourceError;
use Throwable;
use wpdb;

/**
 * One immutable site frame of the metadata readers of the sitemap: the global database object itself, the positive integer ID of the current blog and the names of the tables of one kind of object (the posts, the
 * terms or the users) as that database object names them, each a plain name of 1 to 64 letters, digits and underscores. capture() proves all of it at once and fails with the fixed SourceError::order_broken() when it
 * cannot (an unknown kind, a database object that is not the global one, a blog or a table that is missing, malformed or that throws while it is read, or a frame that visibly moved while it was read: the facts are read
 * twice and must be equal, and each reading ends by proving that the global database object is still the one it read). It reads only the environment, never a database, a cache or a hook, and it takes no table name, no blog and no key from a caller: the kind picks fixed properties of the database object.
 *
 * A frame is the snapshot of one origin and never changes. holds() says whether the current environment is exactly that origin (and so is true again when the original frame comes back), check() fails with the
 * fixed SourceError::order_broken() when it is not, and uses() only compares the database object and the kind of this frame with the ones it is given, without reading anything. It never binds a later frame, restores or switches a
 * site. It is not a capability, an authority or a revocation token of anything that holds it: whoever holds a frame can only ask it these three questions.
 *
 * Known limits: a switch away and back that happens invisibly between two reads, two sites that one database object routes itself under the same blog ID and table names, and everything that happens inside a call to
 * code outside of this class are not seen here. A frame that moved after an outside effect was done cannot undo that effect.
 */
final class MetaSiteFrame {

	/**
	 * The kind of the post meta readers and scopes.
	 */
	public const POSTS = 'posts';

	/**
	 * The kind of the term meta readers and scopes.
	 */
	public const TERMS = 'terms';

	/**
	 * The kind of the user meta readers and scopes.
	 */
	public const USERS = 'users';

	/**
	 * The properties of the database object that name the tables of each kind, fixed here: the kind is the only choice a caller has.
	 */
	private const PROPERTIES = array(
		self::POSTS => array( 'posts', 'postmeta' ),
		self::TERMS => array( 'terms', 'termmeta', 'term_taxonomy' ),
		self::USERS => array( 'users', 'usermeta' ),
	);

	/**
	 * Creates the frame from facts that capture() has already proven.
	 *
	 * @param wpdb   $database The global database object.
	 * @param string $kind     One of the kinds above.
	 * @param int    $blog     The positive blog ID.
	 * @param array  $tables   The names of the tables of the kind, in the order of its properties.
	 *
	 * @phpstan-param list<string> $tables
	 */
	private function __construct(
		private readonly wpdb $database,
		private readonly string $kind,
		private readonly int $blog,
		private readonly array $tables
	) {
	}

	/**
	 * The frame that is current now for a kind of object. Nothing but the environment is read, twice, and nothing is cached, hooked or sent to a database.
	 *
	 * @param wpdb   $database The database object the caller works with: it has to be the global one.
	 * @param string $kind     One of the kinds of this class.
	 * @throws SourceError ORDER_BROKEN when the kind is unknown, the database object is not the global one, or the frame cannot be proven or moved while it was read.
	 *
	 * @phpstan-impure
	 */
	public static function capture( wpdb $database, string $kind ): self {
		$now = self::current( $kind );

		if ( null === $now || $now['database'] !== $database ) {
			throw SourceError::order_broken();
		}

		return new self( $database, $kind, $now['blog'], $now['tables'] );
	}

	/**
	 * Whether the current environment is exactly this frame: the same database object, the same blog and the same table names. False for anything that cannot be proven; never throws.
	 *
	 * @phpstan-impure
	 */
	public function holds(): bool {
		$now = self::current( $this->kind );

		return null !== $now && $now['database'] === $this->database && $now['blog'] === $this->blog && $now['tables'] === $this->tables;
	}

	/**
	 * Fails when the current environment is not exactly this frame.
	 *
	 * @throws SourceError ORDER_BROKEN when holds() is false.
	 *
	 * @phpstan-impure
	 */
	public function check(): void {
		if ( ! $this->holds() ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * Whether this frame is the frame of that database object and kind. Pure: nothing is read from the environment.
	 *
	 * @param wpdb   $database A database object.
	 * @param string $kind     A kind.
	 */
	public function uses( wpdb $database, string $kind ): bool {
		return $this->database === $database && $this->kind === $kind;
	}

	/**
	 * A frame is never serialized.
	 *
	 * @return never Never returned.
	 * @throws SourceError ORDER_BROKEN always.
	 *
	 * @phpstan-return array<mixed>
	 */
	public function __serialize(): array {
		throw SourceError::order_broken();
	}

	/**
	 * A frame is never rebuilt from data.
	 *
	 * @param array<mixed> $data Whatever was handed in; never used.
	 * @throws SourceError ORDER_BROKEN always.
	 */
	public function __unserialize( array $data ): void {
		throw SourceError::order_broken();
	}

	/**
	 * The frame of a kind that is current now, or null when it cannot be proven or moved between two reads. Only a Throwable of the environment is caught.
	 *
	 * @param string $kind The kind.
	 * @return array{database: wpdb, blog: int, tables: list<string>}|null
	 *
	 * @phpstan-impure
	 */
	private static function current( string $kind ): ?array {
		if ( ! isset( self::PROPERTIES[ $kind ] ) ) {
			return null;
		}

		$first  = self::observe( $kind );
		$second = null === $first ? null : self::observe( $kind );

		if ( null === $first || null === $second || $first['database'] !== $second['database'] || $first['blog'] !== $second['blog'] || $first['tables'] !== $second['tables'] ) {
			return null;
		}

		return $first;
	}

	/**
	 * One reading of the environment: the global database object, the current blog ID and the table names of the kind, every one validated.
	 *
	 * @param string $kind A known kind.
	 * @return array{database: wpdb, blog: int, tables: list<string>}|null Null when anything is missing or malformed or throws.
	 *
	 * @phpstan-impure
	 */
	private static function observe( string $kind ): ?array {
		try {
			$database = $GLOBALS['wpdb'] ?? null;

			if ( ! $database instanceof wpdb ) {
				return null;
			}

			$blog   = get_current_blog_id();
			$tables = array();

			foreach ( self::PROPERTIES[ $kind ] as $property ) {
				if ( ! isset( $database->{$property} ) ) {
					return null;
				}

				$table = $database->{$property};

				if ( ! is_string( $table ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
					return null;
				}

				$tables[] = $table;
			}

			// The blog read is code outside of this class: the global object is proven once more, last, so that a reading that replaced it meanwhile is not taken for the one that was read first.
			if ( ( $GLOBALS['wpdb'] ?? null ) !== $database ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_int( $blog ) || $blog < 1 ) {
			return null;
		}

		return array(
			'database' => $database,
			'blog'     => $blog,
			'tables'   => $tables,
		);
	}
}
