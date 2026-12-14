<?php
/**
 * The small record of the sitemap submission to Search Console: the automatic-submission switch and what was last submitted.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\Result;

/**
 * One closed, versioned document over an injected Documents storage (the registered row OwnedData::OPTION_SITEMAP_GOOGLE, NOT autoloaded, framed by the composition):
 *
 *   {version, auto, auto_address, last}
 *
 *  - auto: whether the sitemap index is submitted to Search Console by itself (once after the property is mapped, and when the address of the index changes). Default true: nothing stored means on; a person turns it off.
 *  - auto_address: the address of the sitemap index that an AUTOMATIC submission last reached Search Console with ("" when none), so a submission is made again only when the address differs from it.
 *  - last: the last submission, by a person or by the automatic one, null when there was none: {address, at (Unix seconds), code}, code "submitted" or the closed result word of the failure (BrokerSitemaps).
 *
 * It holds no Google credential, no token, no answer of Search Console and no property: what Search Console says about a sitemap is read live and never kept. Working data: whatever is lost, the next submission starts again. A value that is
 * not exactly this document (damaged, a newer version) reads as unreadable and is never replaced: every write answers BLOCKED. A write is based on a fresh read and replaces the row only while it still holds the bytes that were read.
 */
final class BrokerSitemapStore {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The most bytes of the stored document this store reads or writes.
	 */
	public const MAX_BYTES = 2048;

	/**
	 * The result word of a submission that Search Console accepted.
	 */
	public const SUBMITTED = 'submitted';

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the registered row, framed by the composition.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * What is stored (the defaults when nothing is), or null when the stored value cannot be read.
	 *
	 * @param bool $fresh Whether to read the row itself (for a decision) instead of the options cache.
	 * @return array{auto: bool, auto_address: string, last: array{address: string, at: int, code: string}|null}|null
	 */
	public function get( bool $fresh = false ): ?array {
		return self::read( $fresh ? $this->docs->fresh() : $this->docs->cached() );
	}

	/**
	 * Turns the automatic submission on or off.
	 *
	 * @param bool $auto The switch.
	 * @return string The code of a Result: OK, BLOCKED, STALE or FAILED.
	 */
	public function set_auto( bool $auto ): string {
		return $this->change( static fn ( array $now ): array => array_merge( $now, array( 'auto' => $auto ) ) );
	}

	/**
	 * Records a submission: the last one, and, when it was the automatic one that Search Console accepted, the address it reached it with.
	 *
	 * @param string $address   The address of the sitemap index.
	 * @param int    $at        Unix seconds.
	 * @param string $code      "submitted" or the closed word of the failure.
	 * @param bool   $automatic Whether the automatic submission made it.
	 * @return string The code of a Result: OK, BLOCKED, STALE or FAILED.
	 */
	public function record( string $address, int $at, string $code, bool $automatic ): string {
		if ( ! self::address_ok( $address ) || $at < 0 || 1 !== preg_match( '/^[a-z_]{1,48}$/D', $code ) ) {
			return Result::FAILED;
		}

		return $this->change(
			static function ( array $now ) use ( $address, $at, $code, $automatic ): array {
				$now['last'] = array(
					'address' => $address,
					'at'      => $at,
					'code'    => $code,
				);

				if ( $automatic && self::SUBMITTED === $code ) {
					$now['auto_address'] = $address;
				}

				return $now;
			}
		);
	}

	/**
	 * Applies a change to a fresh read and writes it only while the row still holds the bytes that were read.
	 *
	 * @param callable $apply function ( array $now ): array, the new content.
	 */
	private function change( callable $apply ): string {
		$basis = $this->docs->fresh();
		$now   = self::read( $basis );

		if ( null === $now ) {
			return Result::BLOCKED;
		}

		$next = $apply( $now );

		return match ( $this->docs->write(
			array(
				'version'      => self::VERSION,
				'auto'         => $next['auto'],
				'auto_address' => $next['auto_address'],
				'last'         => $next['last'],
			),
			$basis['raw']
		) ) {
			Documents::SAVED => Result::OK,
			Documents::STALE => Result::STALE,
			default => Result::FAILED,
		};
	}

	/**
	 * Whether a text may be kept as a sitemap address.
	 *
	 * @param string $address The address.
	 */
	private static function address_ok( string $address ): bool {
		return BrokerSitemapRequest::fits( $address );
	}

	/**
	 * The content of a read: the defaults for no row, the document for a current one, null for anything else.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What the storage said.
	 * @return array{auto: bool, auto_address: string, last: array{address: string, at: int, code: string}|null}|null
	 */
	private static function read( array $read ): ?array {
		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'auto'         => true,
				'auto_address' => '',
				'last'         => null,
			);
		}

		$document = $read['document'];

		if ( Documents::PRESENT !== $read['status'] || null === $document || array_keys( $document ) !== array( 'version', 'auto', 'auto_address', 'last' ) || self::VERSION !== $document['version'] || ! is_bool( $document['auto'] ) ) {
			return null;
		}

		$address = $document['auto_address'];
		$last    = $document['last'];

		if ( ! is_string( $address ) || ( '' !== $address && ! self::address_ok( $address ) ) ) {
			return null;
		}

		if ( null !== $last ) {
			if ( ! is_array( $last ) || array_keys( $last ) !== array( 'address', 'at', 'code' ) || ! is_string( $last['address'] ) || ! self::address_ok( $last['address'] ) || ! is_int( $last['at'] ) || $last['at'] < 0 || ! is_string( $last['code'] ) || 1 !== preg_match( '/^[a-z_]{1,48}$/D', $last['code'] ) ) {
				return null;
			}
		}

		return array(
			'auto'         => $document['auto'],
			'auto_address' => $address,
			'last'         => $last,
		);
	}
}
