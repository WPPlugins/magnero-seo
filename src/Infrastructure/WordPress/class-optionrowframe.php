<?php
/**
 * The site frame one option row store is bound to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Throwable;
use wpdb;

/**
 * The site frame of one store instance: the first public operation that finds a valid frame (the database object itself, a positive integer blog ID and an options table named
 * with letters, digits and underscores, 1 to 64 of them) binds the instance to it; the constructor reads no environment. Afterwards the instance works only while the current frame
 * is exactly that one, never silently moves to another (a replacement of the database object with the same names is another frame) and works again when the original frame
 * is back. A store asks enter() before it does anything outside and holds() after each outside call; a frame that moved meanwhile makes it answer "cannot say" (null, UNAVAILABLE,
 * FAILED or false) and never restores or cleans up anything by itself.
 *
 * Every store owns its own instance: the state is one frame of one store, never shared and never a map of sites. This protects the lifetime of one concrete instance, not a capability token:
 * bytes copied to another freshly constructed store prove nothing about their origin. Credentials and object IDs are not inspected or serialized; the database object is retained only as
 * an in-memory reference to compare identities with. Known limits: a switch away and back that happens invisibly inside one outside call, two sites of the same blog ID and table names that
 * one database object routes itself, and the lifetime of the composition around the instance are not seen here.
 *
 * A composition that must keep the site it began in does not wait for its first use: pinned() binds a new instance to the frame that is current now, and invalidate() closes an instance for
 * good. A closed instance (a pinned one whose frame was not valid, or one that was invalidated) says "cannot say" in every frame, also in the one it was pinned in and also after the
 * frame it knew is back, and never binds another; a clone of it is closed as well. A pinned instance with a valid frame behaves like any bound one: it works only in that frame and
 * again when that frame is back. Closing is a property of that one instance (and of the clones made from it afterwards), not a graph revocation and not a token that other stores honor.
 */
final class OptionRowFrame {

	/**
	 * The site frame this instance is bound to, null until the first public use that finds a valid one (and null for a closed instance).
	 *
	 * @var array{db: wpdb, blog: int, table: string}|null
	 */
	private ?array $frame = null;

	/**
	 * Whether this instance is closed for good: it binds nothing and holds nothing. Copied by a clone, never reset.
	 *
	 * @var bool
	 */
	private bool $closed = false;

	/**
	 * A new instance bound at once to the frame that is current now. When that frame is not valid the instance is closed for good, so that it can never bind another site later; reading the
	 * frame is the only thing done.
	 *
	 * @phpstan-impure
	 */
	public static function pinned(): self {
		$pinned = new self();
		$now    = self::capture();

		if ( null === $now ) {
			$pinned->closed = true;

			return $pinned;
		}

		$pinned->frame = $now;

		return $pinned;
	}

	/**
	 * Closes this instance for good: afterwards enter() answers null, holds() answers false and no frame is ever bound, whatever the current frame is. Only this instance (and the clones made
	 * from it afterwards) is closed; it is not a revocation of anything else.
	 */
	public function invalidate(): void {
		$this->closed = true;
		$this->frame  = null;
	}

	/**
	 * The frame of this operation: binds the instance to the current frame when it has none yet and that one is valid; otherwise it is the bound frame, and only while the current frame is
	 * exactly it. Null when the current frame is invalid, or is not the bound one, or when the instance is closed: the caller does nothing and answers "cannot say".
	 *
	 * @return array{db: wpdb, blog: int, table: string}|null
	 *
	 * @phpstan-impure
	 */
	public function enter(): ?array {
		if ( $this->closed ) {
			return null;
		}

		$now = self::capture();

		if ( null === $now ) {
			return null;
		}

		if ( null === $this->frame ) {
			$this->frame = $now;

			return $now;
		}

		return self::same( $this->frame, $now ) ? $this->frame : null;
	}

	/**
	 * Whether the instance is bound, not closed and the current frame is still exactly the bound one. Never binds.
	 *
	 * @phpstan-impure
	 */
	public function holds(): bool {
		if ( $this->closed ) {
			return false;
		}

		$now = self::capture();

		return null !== $this->frame && null !== $now && self::same( $this->frame, $now );
	}

	/**
	 * The frame that is current now, or null when it cannot be proven: no database object, a blog ID that is not a positive integer, an options table that is not a plain table name
	 * (letters, digits and underscores, 1 to 64), or anything that throws while it is read.
	 *
	 * @return array{db: wpdb, blog: int, table: string}|null
	 *
	 * @phpstan-impure
	 */
	private static function capture(): ?array {
		try {
			$database = $GLOBALS['wpdb'] ?? null;

			if ( ! $database instanceof wpdb ) {
				return null;
			}

			// The order of the observations is the one this frame always had: the name asked for presence, then the current blog, then the name read. The stub declares it as a string, but the live
			// object may not have it (the plain-name proof below judges what was found).
			if ( ! self::present( $database, 'options' ) ) {
				return null;
			}

			$blog  = get_current_blog_id();
			$table = self::value( $database, 'options' );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_int( $blog ) || $blog < 1 || ! is_string( $table ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
			return null;
		}

		return array(
			'db'    => $database,
			'blog'  => $blog,
			'table' => $table,
		);
	}

	/**
	 * Whether two frames are exactly the same: the same database object (not an equal one), the same blog and the same table.
	 *
	 * @param array{db: wpdb, blog: int, table: string} $first  A frame.
	 * @param array{db: wpdb, blog: int, table: string} $second Another frame.
	 */
	private static function same( array $first, array $second ): bool {
		return $first['db'] === $second['db'] && $first['blog'] === $second['blog'] && $first['table'] === $second['table'];
	}

	/**
	 * Whether the live database object has a property now (isset(): unset and null are absent; the magic __isset of the object is asked). One observation; the declared type of the property is not trusted.
	 *
	 * It writes nothing itself (the magic method of the object is outside code, asked once), so it is not marked impure; the caller uses each answer once, in the order of the frame.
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
	 * It writes nothing itself, so it is not marked impure; the caller uses each answer once, in the order of the frame.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function value( wpdb $database, string $name ): mixed {
		return $database->$name;
	}
}
