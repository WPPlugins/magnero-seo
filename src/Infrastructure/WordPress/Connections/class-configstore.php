<?php
/**
 * The stored configuration of the connections.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use Closure;
use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\Result;

/**
 * The plain configuration (Config) in its one non-autoloaded option, read leniently and written by compare-and-swap on the exact stored bytes.
 * Nothing stored is the empty configuration; a stored value that is not a Config of this version (newer, damaged) is "unreadable": nothing is
 * shown from it, and nothing ever replaces it (every write answers BLOCKED), so it stays as it is. update() makes a change that does not depend
 * on what a person saw (the consent callback, a token refresh that marks a service): it reads fresh, applies the change to what is stored now and
 * writes, and tries again at most twice when somebody wrote in between; a form that was opened on an older revision uses write() with its own
 * check instead.
 */
final class ConfigStore {

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A Config of this version is stored.
	 */
	public const CURRENT = 'current';

	/**
	 * Something else is stored.
	 */
	public const UNREADABLE = 'unreadable';

	/**
	 * Most attempts of update().
	 */
	private const ATTEMPTS = 3;

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the option.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * What is stored as the options cache has it: the basis of a page, never of a write.
	 *
	 * @return array{state: string, config: Config|null, raw: string|null}
	 */
	public function cached(): array {
		return self::interpret( $this->docs->cached() );
	}

	/**
	 * What is stored in the database row itself: the basis of a write.
	 *
	 * @return array{state: string, config: Config|null, raw: string|null}
	 */
	public function fresh(): array {
		return self::interpret( $this->docs->fresh() );
	}

	/**
	 * Writes a configuration based on a fresh() read.
	 *
	 * @param Config                                                      $config The configuration to store.
	 * @param array{state: string, config: Config|null, raw: string|null} $basis  What fresh() returned before the change was made.
	 * @return string One of the codes OK, BLOCKED, STALE, FAILED of Result.
	 */
	public function write( Config $config, array $basis ): string {
		if ( ! in_array( $basis['state'], array( self::ABSENT, self::CURRENT ), true ) ) {
			return Result::BLOCKED;
		}

		return match ( $this->docs->write( $config->to_array(), $basis['raw'] ) ) {
			Documents::SAVED => Result::OK,
			Documents::STALE => Result::STALE,
			default => Result::FAILED,
		};
	}

	/**
	 * Applies a change to what is stored now and writes it.
	 *
	 * @param Closure(Config): (Config|string) $change Takes the stored configuration and returns the new one, or a code of Result (any text) to stop without a write.
	 * @return array{code: string, config: Config|null} OK with the stored configuration, or the code that stopped it (BLOCKED, STALE after the attempts, FAILED, or the one the change returned).
	 */
	public function update( Closure $change ): array {
		$code = Result::STALE;

		for ( $attempt = 0; $attempt < self::ATTEMPTS; ++$attempt ) {
			$basis = $this->fresh();

			if ( null === $basis['config'] ) {
				return array(
					'code'   => Result::BLOCKED,
					'config' => null,
				);
			}

			$next = $change( $basis['config'] );

			if ( is_string( $next ) ) {
				return array(
					'code'   => $next,
					'config' => $basis['config'],
				);
			}

			$code = $this->write( $next, $basis );

			if ( Result::OK === $code ) {
				return array(
					'code'   => Result::OK,
					'config' => $next,
				);
			}

			if ( Result::STALE !== $code ) {
				break;
			}
		}

		return array(
			'code'   => $code,
			'config' => null,
		);
	}

	/**
	 * What a read of the storage is for this build.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What the storage said.
	 * @return array{state: string, config: Config|null, raw: string|null}
	 */
	private static function interpret( array $read ): array {
		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'state'  => self::ABSENT,
				'config' => Config::empty(),
				'raw'    => null,
			);
		}

		$config = null === $read['document'] ? null : Config::from_document( $read['document'] );

		return array(
			'state'  => null === $config ? self::UNREADABLE : self::CURRENT,
			'config' => $config,
			'raw'    => $read['raw'],
		);
	}
}
