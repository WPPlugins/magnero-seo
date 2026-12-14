<?php
/**
 * The stored configuration of the news, video and podcast outputs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The configuration document (Config) in its one small autoloaded option, read leniently and written by compare-and-swap on the exact stored bytes
 * (the storage is a Documents object: the real one is one option row, a test hands in a memory one; the option name is the caller's).
 *
 * Nothing stored is the default configuration (every family off). A stored value that is not a Config of this version (newer, damaged, over its bound of
 * 256 KiB, or no longer meeting a rule) is not readable: nothing is used from it (the module stays off), and nothing ever replaces it (every write answers
 * BLOCKED), so it stays exactly as it is. The text of a stored value larger than the bound is not even decoded.
 *
 * cached() is the view of the options cache: the basis of a request that only needs to know the switch or the settings of a file, never of a write.
 * fresh() reads the database row itself and is the basis of a write: write() replaces the row only while it still holds exactly the bytes that were read
 * (STALE otherwise), and reads the row back before it says OK.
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
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the option.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * What is stored as the options cache has it.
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
	 * Whether any family is on: false when nothing is stored or the value cannot be read.
	 */
	public function enabled(): bool {
		$config = $this->cached()['config'];

		return null !== $config && $config->any_enabled();
	}

	/**
	 * Writes a configuration based on a fresh() read.
	 *
	 * @param Config                                                      $config The configuration to store.
	 * @param array{state: string, config: Config|null, raw: string|null} $basis  What fresh() returned before the change was made.
	 * @return string One of the codes OK, BLOCKED, OVER_CAPACITY, STALE, FAILED of Result.
	 */
	public function write( Config $config, array $basis ): string {
		if ( ! in_array( $basis['state'], array( self::ABSENT, self::CURRENT ), true ) ) {
			return Result::BLOCKED;
		}

		$json = JsonOption::encode( $config->to_array() );

		if ( null === $json ) {
			return Result::FAILED;
		}

		if ( strlen( $json ) > Limits::CONFIG_BYTES ) {
			return Result::OVER_CAPACITY;
		}

		return match ( $this->docs->write( $config->to_array(), $basis['raw'] ) ) {
			Documents::SAVED => Result::OK,
			Documents::STALE => Result::STALE,
			default => Result::FAILED,
		};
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

		if ( Documents::PRESENT !== $read['status'] || null === $read['raw'] || strlen( $read['raw'] ) > Limits::CONFIG_BYTES ) {
			return array(
				'state'  => self::INVALID,
				'config' => null,
				'raw'    => $read['raw'],
			);
		}

		$state = Config::inspect( $read['document'] );

		return array(
			'state'  => $state,
			'config' => self::CURRENT === $state ? Config::from_stored( $read['document'] ) : null,
			'raw'    => $read['raw'],
		);
	}
}
