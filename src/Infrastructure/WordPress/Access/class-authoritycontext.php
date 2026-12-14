<?php
/**
 * The intended site of an authority decision: captured once, then only compared with.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaSiteFrame;
use Throwable;
use wpdb;

/**
 * The site that a person's rights and the stored policy of the roles are asked about. pinned() captures the site that is current NOW: the global database object itself, the positive integer ID of the
 * blog, the name of the options table, the names of the users table and of the user meta table, and the prefix of the site's tables (get_blog_prefix() asked for that very blog: 1 to 64 letters, digits
 * and underscores). The options part is an owned, pinned OptionRowFrame and the users part is an immutable MetaSiteFrame of the kind USERS, so the table rules are the ones of those helpers and are not copied
 * here. A capture that cannot be proven closes the object for good: it never binds the site of a later first use, and the site it knew coming back does not reopen it.
 *
 * The methods enter() and holds() read only the environment and the methods of the database object: they send no statement and read no row, no capability or user cache and no role policy. Each one observes the whole
 * snapshot again and answers only when every part is exactly the captured one (the same database object, not an equal one, the same blog, the same table names and prefix); anything else, anything unknown and
 * anything that throws is "no" (null, false), and nothing is repaired or rebound. A retained object answers again when the captured site is back. No person is captured: a caller asks about an explicit
 * actor, so that a cron job can ask about its own actor while the current person is nobody.
 *
 * Every instance owns its binding state. option_frame() hands out a clone of the owned options frame (a closed context gives a closed frame), never the owned instance, and a clone of the context owns a clone
 * of it. Known limits, stated and not hidden: a getter of the database object is code that can do anything, nothing here is atomic, a switch away and back that happens invisibly inside one call, two sites that
 * one database object routes itself under the same blog ID and table names, and the physical database behind the object are not seen. This is the origin of a question, not a permission: nothing here grants,
 * switches a site, impersonates a person or resets a cache.
 *
 * @phpstan-type Site array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}
 */
final class AuthorityContext {

	/**
	 * The pattern of a table name and of the prefix: 1 to 64 letters, digits and underscores.
	 */
	private const PLAIN = '/\A[A-Za-z0-9_]{1,64}\z/D';

	/**
	 * The owned frame of the options table and the blog (closed for good when the capture failed).
	 *
	 * @var OptionRowFrame
	 */
	private OptionRowFrame $options;

	/**
	 * The frame of the users tables, null for a closed context. It never changes, so a clone may keep the same instance.
	 *
	 * @var MetaSiteFrame|null
	 */
	private ?MetaSiteFrame $users;

	/**
	 * The captured site, null for a closed context.
	 *
	 * @var Site|null
	 */
	private ?array $snapshot;

	/**
	 * Creates the context from what pinned() has captured.
	 *
	 * @param OptionRowFrame     $options  The pinned frame of the options table.
	 * @param MetaSiteFrame|null $users    The frame of the users tables.
	 * @param Site|null          $snapshot The captured site.
	 */
	private function __construct( OptionRowFrame $options, ?MetaSiteFrame $users, ?array $snapshot ) {
		$this->options  = $options;
		$this->users    = $users;
		$this->snapshot = $snapshot;
	}

	/**
	 * The context of the site that is current now. A site that cannot be proven (no database object, a blog that is not a positive integer, a table or a prefix that is not plain, anything that throws or
	 * that moves while it is read) makes a context that is closed for good; nothing is sent to a database.
	 *
	 * @phpstan-impure
	 */
	public static function pinned(): self {
		$options  = OptionRowFrame::pinned();
		$users    = null;
		$snapshot = null;

		try {
			$frame = $options->enter();

			if ( null !== $frame ) {
				$users    = MetaSiteFrame::capture( $frame['db'], MetaSiteFrame::USERS );
				$snapshot = self::observe( $frame['db'], $frame['blog'], $frame['table'] );
			}
		} catch ( Throwable ) {
			$users    = null;
			$snapshot = null;
		}

		$context = new self( $options, $users, $snapshot );

		// The whole snapshot is proven once more before anything is published, so that a capture that moved while it was read is not taken for one site.
		if ( null === $context->enter() ) {
			$context->close();
		}

		return $context;
	}

	/**
	 * The captured site, when the current environment is exactly it: the database object itself, the blog, the three table names and the prefix. Null for a closed context, for another site, for anything that
	 * cannot be proven and for anything that throws. Reads only the environment; nothing is bound, repaired or restored.
	 *
	 * @return array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}|null
	 *
	 * @phpstan-impure
	 */
	public function enter(): ?array {
		$snapshot = $this->snapshot;
		$users    = $this->users;

		if ( null === $snapshot || null === $users ) {
			return null;
		}

		try {
			$frame = $this->options->enter();

			if ( null === $frame || $frame['db'] !== $snapshot['db'] || $frame['blog'] !== $snapshot['blog'] || $frame['table'] !== $snapshot['options'] ) {
				return null;
			}

			// The environment is observed again, whole (twice, see observe()), and compared exactly; the frames then prove it a last time, and the global database object once more after them, because
			// the reads above are code outside of this class.
			if ( self::observe( $snapshot['db'], $snapshot['blog'], $snapshot['options'] ) !== $snapshot ) {
				return null;
			}

			if ( ! $users->uses( $snapshot['db'], MetaSiteFrame::USERS ) || ! $users->holds() || ! $this->options->holds() || ( $GLOBALS['wpdb'] ?? null ) !== $snapshot['db'] ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		return $snapshot;
	}

	/**
	 * Whether the captured site is the current one, exactly (see enter()). Reads only the environment.
	 *
	 * @phpstan-impure
	 */
	public function holds(): bool {
		return null !== $this->enter();
	}

	/**
	 * A frame of the options table and the blog for a store of its own: a clone of the owned one, bound to the same captured site (a closed context gives a closed frame). The owned instance is never handed out.
	 */
	public function option_frame(): OptionRowFrame {
		return clone $this->options;
	}

	/**
	 * A clone owns a clone of the options frame and so shares no binding state with the original; the snapshot is a value and the users frame is immutable.
	 */
	public function __clone(): void {
		$this->options = clone $this->options;
	}

	/**
	 * Closes this context for good: it answers null and false in every site afterwards.
	 */
	private function close(): void {
		$this->options->invalidate();
		$this->users    = null;
		$this->snapshot = null;
	}

	/**
	 * The site of a database object, observed twice: the two readings must be equal, so that a prefix getter that answers differently while it is asked is not taken for one site.
	 *
	 * @param wpdb   $database The database object.
	 * @param int    $blog     The blog ID.
	 * @param string $options  The name of the options table.
	 * @return array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}|null Null when anything is missing, malformed, differs between the readings or throws.
	 *
	 * @phpstan-impure
	 */
	private static function observe( wpdb $database, int $blog, string $options ): ?array {
		$first  = self::reading( $database, $blog, $options );
		$second = null === $first ? null : self::reading( $database, $blog, $options );

		return null === $first || $first !== $second ? null : $first;
	}

	/**
	 * One reading of the site of a database object: the tables of the users and of the user meta and the prefix of the blog, each of them plain. Only the environment and the methods of the database object are read, and
	 * the reading ends by proving that the global database object is still the one that was read, after the last getter that was called.
	 *
	 * @param wpdb   $database The database object.
	 * @param int    $blog     The blog ID.
	 * @param string $options  The name of the options table.
	 * @return array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}|null Null when anything is missing, malformed or throws.
	 *
	 * @phpstan-impure
	 */
	private static function reading( wpdb $database, int $blog, string $options ): ?array {
		try {
			if ( ( $GLOBALS['wpdb'] ?? null ) !== $database ) {
				return null;
			}

			// Both names are asked for presence first (the first absent one ends the reading, the second is not asked), and only then read one after the other, then the prefix: the order of the
			// observations is the one this reading always had. The stubs declare the names as strings, but the live object may not have them (the plain-name proof below judges what was found).
			if ( ! self::present( $database, 'users' ) || ! self::present( $database, 'usermeta' ) ) {
				return null;
			}

			$users    = self::value( $database, 'users' );
			$usermeta = self::value( $database, 'usermeta' );
			$prefix   = $database->get_blog_prefix( $blog );

			if ( ( $GLOBALS['wpdb'] ?? null ) !== $database ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		foreach ( array( $options, $users, $usermeta, $prefix ) as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( self::PLAIN, $name ) ) {
				return null;
			}
		}

		return array(
			'db'       => $database,
			'blog'     => $blog,
			'options'  => $options,
			'users'    => $users,
			'usermeta' => $usermeta,
			'prefix'   => $prefix,
		);
	}

	/**
	 * Whether the live database object has a property now (isset(): unset and null are absent; the magic __isset of the object is asked). One observation; the declared type of the property is not trusted.
	 *
	 * It writes nothing itself (the magic method of the object is outside code, asked once), so it is not marked impure; the callers use each answer once, in the order of the reading.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function present( wpdb $database, string $name ): bool {
		return isset( $database->$name );
	}

	/**
	 * The value of a property of the live database object, read as it is now (the magic __get of the object is asked once). One observation, never validated here.
	 *
	 * It writes nothing itself, so it is not marked impure; the callers use each answer once, in the order of the reading.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function value( wpdb $database, string $name ): mixed {
		return $database->$name;
	}
}
