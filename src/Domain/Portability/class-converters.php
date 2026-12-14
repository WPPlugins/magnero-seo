<?php
/**
 * The converter of each source, by its identifier.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * One switch, so that nothing else needs to know which class converts which source. A source that is not one of Provider::ALL has no converter (null): an
 * import of an unknown source is refused before anything is read.
 */
final class Converters {

	/**
	 * Converts the values of one post.
	 *
	 * @param string         $provider A Provider identifier.
	 * @param SourceFacts    $facts    The values of the post.
	 * @param ConvertOptions $options  The options.
	 */
	public static function post( string $provider, SourceFacts $facts, ConvertOptions $options ): ?Conversion {
		return match ( $provider ) {
			Provider::YOAST => YoastConverter::post( $facts, $options ),
			Provider::RANKMATH => RankMathConverter::post( $facts, $options ),
			Provider::SEOPRESS => SeopressConverter::post( $facts, $options ),
			Provider::AIOSEO => AioseoConverter::post( $facts, $options ),
			default => null,
		};
	}

	/**
	 * Converts the values of one term.
	 *
	 * @param string         $provider A Provider identifier.
	 * @param SourceFacts    $facts    The values of the term.
	 * @param ConvertOptions $options  The options.
	 */
	public static function term( string $provider, SourceFacts $facts, ConvertOptions $options ): ?Conversion {
		return match ( $provider ) {
			Provider::YOAST => YoastConverter::term( $facts, $options ),
			Provider::RANKMATH => RankMathConverter::term( $facts, $options ),
			Provider::SEOPRESS => SeopressConverter::term( $facts, $options ),
			Provider::AIOSEO => AioseoConverter::term( $facts, $options ),
			default => null,
		};
	}

	/**
	 * The object-level losses that the reader's own findings mean: they stop the whole object, because it is not known what the source meant, and the object
	 * is never imported from a part of its facts:
	 *
	 *  - "~dup": a key with two different values, or two rows of a table (the source is ambiguous);
	 *  - "~bad": a stored value that cannot be read safely;
	 *  - "~big": a stored value or a cell that is over the bound the read allows (it was never sent: it is not a missing value);
	 *  - "~overflow": the object has more rows of the fixed keys than any healthy object, so its rows are not all known;
	 *  - "~err": the database failed for this object (nothing else of it is known, and no copy of the source may stand in for the table that could not be read).
	 *
	 * @param SourceFacts $facts The values of the object.
	 * @return list<Loss>
	 */
	public static function source_losses( SourceFacts $facts ): array {
		$losses = array();

		foreach ( array(
			'~dup' => array( Code::SOURCE_DAMAGED, 'duplicate:' ),
			'~bad' => array( Code::SOURCE_UNREADABLE, 'unreadable:' ),
			'~big' => array( Code::SOURCE_TOO_LARGE, 'oversize:' ),
		) as $key => $kind ) {
			$list = $facts->get( $key );

			if ( is_array( $list ) ) {
				foreach ( $list as $name ) {
					$losses[] = new Loss( $kind[0], '', Loss::safe( $kind[1] . (string) $name ) );
				}
			}
		}

		if ( true === $facts->get( '~overflow' ) ) {
			$losses[] = new Loss( Code::SOURCE_DAMAGED, '', 'rows_overflow' );
		}

		if ( true === $facts->get( '~err' ) ) {
			$losses[] = new Loss( Code::SOURCE_UNREADABLE, '', 'read_failed' );
		}

		return $losses;
	}
}
