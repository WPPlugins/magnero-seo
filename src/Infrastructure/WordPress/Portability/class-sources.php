<?php
/**
 * The readers of the four sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Provider;

/**
 * Builds the reader of a source by its identifier, once. Nothing is read at construction.
 */
final class Sources {

	/**
	 * The readers built so far.
	 *
	 * @var array<string, SourceReader>
	 */
	private array $readers = array();

	/**
	 * Creates the registry.
	 *
	 * @param SourceDb $db The bounded database reads.
	 */
	public function __construct( private readonly SourceDb $db ) {
	}

	/**
	 * The bounded database reads these readers use (for the hints that are not a reader's own question).
	 */
	public function db(): SourceDb {
		return $this->db;
	}

	/**
	 * The reader of a source, null for an identifier that is not a source.
	 *
	 * @param string $provider A Provider identifier.
	 */
	public function reader( string $provider ): ?SourceReader {
		if ( ! Provider::is_known( $provider ) ) {
			return null;
		}

		$this->readers[ $provider ] ??= match ( $provider ) {
			Provider::YOAST => new YoastReader( $this->db ),
			Provider::RANKMATH => new RankMathReader( $this->db ),
			Provider::SEOPRESS => new SeopressReader( $this->db ),
			default => new AioseoReader( $this->db ),
		};

		return $this->readers[ $provider ];
	}

	/**
	 * What each source has on this site: the identifier, its name and what it holds (see SourceReader::detect()).
	 *
	 * @return list<array{provider: string, label: string, posts: bool, terms: bool, settings: bool, redirects: bool}>
	 */
	public function detected(): array {
		$out = array();

		foreach ( Provider::ALL as $provider ) {
			$reader = $this->reader( $provider );

			if ( null === $reader ) {
				continue;
			}

			$out[] = array(
				'provider' => $provider,
				'label'    => Provider::label( $provider ),
			) + $reader->detect();
		}

		return $out;
	}
}
