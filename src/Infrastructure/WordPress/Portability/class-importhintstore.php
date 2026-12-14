<?php
/**
 * The stored look for the data of other SEO plugins that the product does not have yet.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\ImportHint;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Reads and keeps the one document of ImportHint (Names::OPTION_IMPORT_HINT). The look is made at most once in ImportHint::LIFETIME seconds: for the sources that keep post meta (Yoast SEO, Rank Math,
 * SEOPress) one bounded statement counts, up to ImportHint::COUNT_CAP, the posts that hold a value of the source and no document of the product; for the one that keeps a table (All in One SEO) the
 * reader's own cheap question says whether it has posts. Nothing of a source is loaded, no post is read, and a database that cannot be asked gives "nothing found". The document is written by compare
 * and swap, so two requests never overwrite each other's dismissal with an older look; a write that loses is dropped and the next request looks again.
 *
 * This class decides nothing about who may see the result: the facade asks the rights of the person first.
 */
final class ImportHintStore {

	/**
	 * Creates the store.
	 *
	 * @param Sources $sources The readers of the sources (and their bounded database reads).
	 */
	public function __construct( private readonly Sources $sources ) {
	}

	/**
	 * The sources to tell the person about (found and not dismissed), looking again first when the look is old.
	 *
	 * @param int $now The time now.
	 * @return list<array{provider: string, label: string, posts: int}>
	 */
	public function visible( int $now ): array {
		$stored = Rows::option( Names::OPTION_IMPORT_HINT );
		$doc    = ImportHint::decode( $stored );

		if ( ImportHint::stale( $doc, $now ) ) {
			$doc = ImportHint::with_look( $doc, $this->look(), $now );

			$this->save( $stored, $doc );
		}

		$out = array();

		foreach ( ImportHint::visible( $doc ) as $row ) {
			$out[] = array(
				'provider' => $row['provider'],
				'label'    => Provider::label( $row['provider'] ),
				'posts'    => $row['posts'],
			);
		}

		return $out;
	}

	/**
	 * Dismisses the notice of one source for good (until the person starts an import from it, which changes nothing here). True when the dismissal is stored.
	 *
	 * @param string $provider A Provider identifier.
	 */
	public function dismiss( string $provider ): bool {
		if ( ! Provider::is_known( $provider ) ) {
			return false;
		}

		$stored = Rows::option( Names::OPTION_IMPORT_HINT );
		$doc    = ImportHint::with_dismissed( ImportHint::decode( $stored ), $provider );

		return $this->save( $stored, $doc );
	}

	/**
	 * What each source has that the product does not: a count of at least 1, or ImportHint::UNKNOWN_COUNT, by source; a source with nothing is not in the list.
	 *
	 * @return array<string, int>
	 */
	private function look(): array {
		$found = array();

		foreach ( Provider::ALL as $provider ) {
			$keys = ImportHint::post_keys( $provider );

			if ( array() !== $keys ) {
				$count = $this->sources->db()->count_posts_without( $keys, MetaRepository::KEY, ImportHint::COUNT_CAP );

				if ( $count >= 1 ) {
					$found[ $provider ] = $count;
				}

				continue;
			}

			$reader = $this->sources->reader( $provider );

			if ( null !== $reader && true === ( $reader->detect()['posts'] ?? false ) ) {
				$found[ $provider ] = ImportHint::UNKNOWN_COUNT;
			}
		}

		return $found;
	}

	/**
	 * Writes the document by compare and swap on what was read.
	 *
	 * @param string|null                                                             $stored The text that was read, null when there was none.
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc    The document.
	 */
	private function save( ?string $stored, array $doc ): bool {
		$text = ImportHint::encode( $doc );

		if ( '' === $text || $text === $stored ) {
			return '' !== $text;
		}

		return null === $stored ? Rows::insert_option( Names::OPTION_IMPORT_HINT, $text ) : Rows::replace_option( Names::OPTION_IMPORT_HINT, $stored, $text );
	}
}
