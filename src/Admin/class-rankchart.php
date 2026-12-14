<?php
/**
 * The small charts of the rank tracker: the sparkline of a list and the line chart of a keyword.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use DateTimeImmutable;

/**
 * Builds inline SVG text from numbers. It calls no WordPress function, so it can be tested alone, and it prints nothing: the caller echoes the string. Every figure in the markup is a number this class
 * formatted itself (a fixed number of decimals, a dot as the separator), every word is passed through htmlspecialchars(), and nothing of a visitor, a query text or an address is ever put into the markup.
 *
 * Search Console positions: 1 is the best place, so the axis is turned over: the smaller the number the higher on the chart. A day without a figure is a GAP in the line (never a point at a made-up
 * position), and a single day between two gaps is drawn as a dot. The colours are the product's own tokens with a fallback.
 */
final class RankChart {

	/**
	 * The stroke colour (a token of the admin theme with a fallback).
	 */
	private const STROKE = 'var(--o-primary, #42686e)';

	/**
	 * The colour of the axis text and the grid.
	 */
	private const MUTED = 'var(--o-muted, #6a6e78)';
	private const GRID  = 'var(--o-border, #dce1e7)';

	/**
	 * The sparkline of a list: one value for each day, null for a day without data.
	 *
	 * @param list<float|null> $values The positions, oldest first.
	 * @param string           $label  The words a screen reader gets.
	 */
	public static function spark( array $values, string $label ): string {
		$width  = 112;
		$height = 28;
		$pad    = 3;
		$known  = array_values( array_filter( $values, static fn ( ?float $value ): bool => null !== $value ) );

		if ( array() === $known ) {
			return '';
		}

		$low   = min( $known );
		$high  = max( $known );
		$range = $high - $low;
		$step  = count( $values ) > 1 ? ( $width - 2 * $pad ) / ( count( $values ) - 1 ) : 0.0;
		$path  = '';
		$dots  = '';
		$open  = false;
		$run   = array();

		foreach ( $values as $index => $value ) {
			if ( null === $value ) {
				$dots .= self::lone( $run );
				$run   = array();
				$open  = false;

				continue;
			}

			$x = $pad + $index * $step;
			$y = $range > 0.0 ? $pad + ( $value - $low ) / $range * ( $height - 2 * $pad ) : $height / 2;

			$path .= ( $open ? 'L' : 'M' ) . self::n( $x ) . ' ' . self::n( $y ) . ' ';
			$open  = true;
			$run[] = array( $x, $y );
		}

		$dots .= self::lone( $run );

		return '<svg class="magneroseo-rank-spark" xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . self::t( $label ) . '"><path d="' . trim( $path ) . '" fill="none" stroke="' . self::STROKE . '" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round"/>' . $dots . '</svg>';
	}

	/**
	 * The line chart of one keyword over a range of days.
	 *
	 * @param list<array{day: string, position: float, clicks: int, impressions: int}> $points The points, oldest first.
	 * @param string                                                                   $from   The first day of the chart.
	 * @param string                                                                   $to     The last day of the chart.
	 * @param string                                                                   $label  The words a screen reader gets.
	 */
	public static function line( array $points, string $from, string $to, string $label ): string {
		if ( array() === $points ) {
			return '';
		}

		$width  = 720;
		$height = 240;
		$left   = 44;
		$right  = 12;
		$top    = 12;
		$bottom = 26;
		$start  = new DateTimeImmutable( $from . ' 00:00:00 UTC' );
		$span   = max( 1, (int) $start->diff( new DateTimeImmutable( $to . ' 00:00:00 UTC' ) )->format( '%a' ) );
		$values = array_map( static fn ( array $point ): float => $point['position'], $points );
		$low    = max( 1.0, floor( min( $values ) - 1.0 ) );
		$high   = ceil( max( $values ) + 1.0 );
		$high   = $high <= $low ? $low + 1.0 : $high;
		$inner  = $height - $top - $bottom;
		$wide   = $width - $left - $right;
		$grid   = '';

		for ( $tick = 0; $tick <= 4; ++$tick ) {
			$value = $low + ( $high - $low ) * $tick / 4;
			$y     = $top + $inner * $tick / 4;
			$grid .= '<line x1="' . $left . '" x2="' . ( $width - $right ) . '" y1="' . self::n( $y ) . '" y2="' . self::n( $y ) . '" stroke="' . self::GRID . '" stroke-width="1"/>';
			$grid .= '<text x="' . ( $left - 6 ) . '" y="' . self::n( $y + 4 ) . '" text-anchor="end" font-size="11" fill="' . self::MUTED . '">' . self::n( $value, 0 ) . '</text>';
		}

		$grid .= '<text x="' . $left . '" y="' . ( $height - 6 ) . '" text-anchor="start" font-size="11" fill="' . self::MUTED . '">' . self::t( $from ) . '</text>';
		$grid .= '<text x="' . ( $width - $right ) . '" y="' . ( $height - 6 ) . '" text-anchor="end" font-size="11" fill="' . self::MUTED . '">' . self::t( $to ) . '</text>';

		$path = '';
		$dots = '';
		$run  = array();
		$last = null;

		foreach ( $points as $point ) {
			$day = (int) $start->diff( new DateTimeImmutable( $point['day'] . ' 00:00:00 UTC' ) )->format( '%r%a' );

			if ( $day < 0 || $day > $span ) {
				continue;
			}

			$x = $left + $wide * $day / $span;
			$y = $top + $inner * ( $point['position'] - $low ) / ( $high - $low );

			if ( null === $last || $day - $last > 1 ) {
				$dots .= self::lone( $run );
				$run   = array();
			}

			$path .= ( array() === $run ? 'M' : 'L' ) . self::n( $x ) . ' ' . self::n( $y ) . ' ';
			$run[] = array( $x, $y );
			$last  = $day;
		}

		$dots .= self::lone( $run );

		return '<svg class="magneroseo-rank-line" xmlns="http://www.w3.org/2000/svg" width="100%" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . self::t( $label ) . '" preserveAspectRatio="xMidYMid meet">' . $grid . '<path d="' . trim( $path ) . '" fill="none" stroke="' . self::STROKE . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>' . $dots . '</svg>';
	}

	/**
	 * A dot for a run of exactly one point (a line needs two).
	 *
	 * @param list<array{0: float, 1: float}> $run The points of the run so far.
	 */
	private static function lone( array $run ): string {
		return 1 === count( $run ) ? '<circle cx="' . self::n( $run[0][0] ) . '" cy="' . self::n( $run[0][1] ) . '" r="2" fill="' . self::STROKE . '"/>' : '';
	}

	/**
	 * A number as markup: a dot as the separator and no thousands separator, whatever the locale.
	 *
	 * @param float $value    The number.
	 * @param int   $decimals The decimals.
	 */
	private static function n( float $value, int $decimals = 1 ): string {
		return number_format( $value, $decimals, '.', '' );
	}

	/**
	 * Text as markup.
	 *
	 * @param string $text The text.
	 */
	private static function t( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}
