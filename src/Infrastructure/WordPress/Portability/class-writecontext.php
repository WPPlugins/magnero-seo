<?php
/**
 * Says which operation a write belongs to while it is announced, so that the revision recorder can name where a change came from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Closure;

/**
 * A write of this module announces itself with the same action the SEO document repository fires for every other write (the editor box, the REST route,
 * the tools): the revision recorder listens to that one action. Without a hint it records the change as made by the person (source "edit"). While one of
 * this module's engines announces a change it runs the announcement inside run(), so the recorder reads the source ("import", "csv", "bulk", "restore",
 * "rollback", "settings") and the operation identifier from here instead. The context is a depth-counted stack in this request only; nothing is stored
 * and nothing outlives the call.
 */
final class WriteContext {

	public const EDIT     = 'edit';
	public const IMPORT   = 'import';
	public const CSV      = 'csv';
	public const BULK     = 'bulk';
	public const RESTORE  = 'restore';
	public const ROLLBACK = 'rollback';
	public const SETTINGS = 'settings';
	public const AI       = 'ai';

	/**
	 * The sources a revision can name.
	 */
	public const SOURCES = array( self::EDIT, self::IMPORT, self::CSV, self::BULK, self::RESTORE, self::ROLLBACK, self::SETTINGS, self::AI );

	/**
	 * The contexts that are open right now, innermost last.
	 *
	 * @var list<array{source: string, operation: string}>
	 */
	private static array $stack = array();

	/**
	 * Runs a function with a context.
	 *
	 * @param string  $source    One of SOURCES.
	 * @param string  $operation The operation identifier (32 hex digits), empty for none.
	 * @param Closure $run       The function to run; its answer is returned.
	 * @return mixed
	 */
	public static function run( string $source, string $operation, Closure $run ): mixed {
		self::$stack[] = array(
			'source'    => in_array( $source, self::SOURCES, true ) ? $source : self::EDIT,
			'operation' => 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation ) ? $operation : '',
		);

		try {
			return $run();
		} finally {
			array_pop( self::$stack );
		}
	}

	/**
	 * The context of the write that is being announced: the innermost open one, or an ordinary edit.
	 *
	 * @return array{source: string, operation: string}
	 */
	public static function current(): array {
		$last = end( self::$stack );

		return false === $last ? array(
			'source'    => self::EDIT,
			'operation' => '',
		) : $last;
	}
}
