<?php
/**
 * The stored configuration of IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\IndexNow\Config;
use MagneroSEO\Domain\IndexNow\Result;

/**
 * The plain configuration (Config) in its one small autoloaded option, read leniently and written by compare-and-swap on the exact stored bytes.
 * Nothing stored is the default configuration (off); a stored value that is not a Config of this version (newer, damaged) is not readable: nothing
 * is used from it (the module stays off) and nothing ever replaces it (every write answers BLOCKED), so it stays as it is. update() makes a change
 * that does not depend on what a person saw: it reads fresh, applies the change to what is stored now and writes, and tries again at most twice
 * when somebody wrote in between; a form or a tool that was based on a revision uses write() with its own check instead.
 */
final class ConfigStore {

	/**
	 * The states of what is stored: the words of Config.
	 */
	public const ABSENT  = Config::ABSENT;
	public const CURRENT = Config::CURRENT;
	public const NEWER   = Config::NEWER;
	public const INVALID = Config::INVALID;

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
	 * What is stored as the options cache has it: the basis of a request that only needs to know the switch, never of a write.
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
	 * Whether the module is on: the stored switch, false when nothing is stored or the value cannot be read.
	 */
	public function enabled(): bool {
		$config = $this->cached()['config'];

		return null !== $config && $config->enabled;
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
				'config' => Config::defaults(),
				'raw'    => null,
			);
		}

		$state = Documents::PRESENT === $read['status'] ? Config::inspect( $read['document'] ) : self::INVALID;

		return array(
			'state'  => $state,
			'config' => self::CURRENT === $state ? Config::from_stored( $read['document'] ) : null,
			'raw'    => $read['raw'],
		);
	}
}
