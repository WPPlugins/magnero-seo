<?php
/**
 * Adds the authored virtual rules to the robots.txt text that WordPress and other code generated.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The composition behind the "robots_txt" filter (TEC-02). The text comes from WordPress and from whoever else filtered it; this class adds ONE block of the authored rules
 * between two comment lines that mark it as the product's (VirtualRules::MARK_BEGIN and MARK_END) and touches nothing else:
 *
 *  - idempotent: a complete block of the product that is already in the text is taken out first, so composing a text twice (or composing the answer of another run) gives the
 *    same text as composing it once. An unterminated marker is not a block of the product and is left as it is;
 *  - ordered: the block goes before the first "Sitemap:" line of the text, or at the end when there is none, so that the groups of a foreign plugin and the Sitemap lines
 *    that were added around it keep their meaning (a Sitemap line is not part of a group). Everything of the text, a foreign Sitemap line included, is kept line for line;
 *    only the number of blank lines at the two joins is made canonical;
 *  - no duplicate: an authored Sitemap line whose address the rest of the text already names is not written a second time;
 *  - private stays private: nothing is added while the site is not public (the "discourage search engines" choice), and a text that was composed before is cleaned of the
 *    block then. The safety lines of WordPress itself (the admin path) and every directive of other code are never removed or weakened by this class.
 *
 * A physical robots.txt file of the web server is served as it is and WordPress is never asked for it, so this class has nothing to say about it: the diagnosis says so.
 * Pure: it reads no setting, request, clock or global.
 */
final class RobotsComposer {

	/**
	 * The text with the block of the authored rules, or the text as it was.
	 *
	 * @param string       $text        The text that WordPress and other code generated so far.
	 * @param VirtualRules $rules       The authored rules.
	 * @param bool         $site_public Whether WordPress considers the site public.
	 */
	public static function compose( string $text, VirtualRules $rules, bool $site_public ): string {
		$has_block = str_contains( $text, VirtualRules::MARK_BEGIN );

		if ( ! $has_block && ( $rules->is_empty() || ! $site_public ) ) {
			return $text;
		}

		$clean = $has_block ? self::strip( $text ) : $text;

		if ( $rules->is_empty() || ! $site_public ) {
			return $clean;
		}

		$lines = preg_split( '/\r\n|\r|\n/', $clean );
		$lines = is_array( $lines ) ? $lines : array( $clean );
		$named = array();

		foreach ( $lines as $line ) {
			$address = self::sitemap_of( $line );

			if ( null !== $address ) {
				$named[ $address ] = true;
			}
		}

		$block = array();

		foreach ( explode( "\n", rtrim( $rules->text, "\n" ) ) as $line ) {
			$address = self::sitemap_of( $line );

			if ( null !== $address && isset( $named[ $address ] ) ) {
				continue;
			}

			$block[] = $line;
		}

		while ( array() !== $block && '' === trim( (string) end( $block ) ) ) {
			array_pop( $block );
		}

		while ( array() !== $block && '' === trim( (string) reset( $block ) ) ) {
			array_shift( $block );
		}

		if ( array() === $block ) {
			return $clean;
		}

		$at     = count( $lines );
		$before = $lines;

		foreach ( $lines as $index => $line ) {
			if ( null !== self::sitemap_of( $line ) ) {
				$at = $index;

				break;
			}
		}

		$after  = array_slice( $lines, $at );
		$before = array_slice( $before, 0, $at );

		while ( array() !== $before && '' === trim( (string) end( $before ) ) ) {
			array_pop( $before );
		}

		while ( array() !== $after && '' === trim( (string) reset( $after ) ) ) {
			array_shift( $after );
		}

		while ( array() !== $after && '' === trim( (string) end( $after ) ) ) {
			array_pop( $after );
		}

		$out = $before;

		if ( array() !== $out ) {
			$out[] = '';
		}

		$out[] = VirtualRules::MARK_BEGIN;
		$out   = array_merge( $out, $block );
		$out[] = VirtualRules::MARK_END;

		if ( array() !== $after ) {
			$out[] = '';
			$out   = array_merge( $out, $after );
		}

		return implode( "\n", $out ) . "\n";
	}

	/**
	 * The text without any complete block of the product; an unterminated marker is left as it is. The text itself when it has no marker.
	 *
	 * A complete block is a BEGIN line followed by an END line with no other BEGIN line between them. When another BEGIN arrives first, the older BEGIN is an orphan: it and the lines
	 * after it (foreign directives included) are kept unchanged, and the newer BEGIN starts the next candidate. An END with no BEGIN before it is an ordinary line. Marker lines are
	 * recognised after trimming whitespace; a marker with other text on its line is not a marker.
	 *
	 * @param string $text The text.
	 */
	public static function strip( string $text ): string {
		if ( ! str_contains( $text, VirtualRules::MARK_BEGIN ) ) {
			return $text;
		}

		$lines = preg_split( '/\r\n|\r|\n/', $text );

		if ( ! is_array( $lines ) ) {
			return $text;
		}

		$out    = array();
		$held   = array();
		$inside = false;

		foreach ( $lines as $line ) {
			if ( VirtualRules::MARK_BEGIN === trim( $line ) ) {
				// A newer BEGIN means the one held so far never had its END: it is an orphan, so it and the text after it are not ours and are kept as they are.
				if ( $inside ) {
					$out = array_merge( $out, $held );
				}

				$inside = true;
				$held   = array( $line );

				continue;
			}

			if ( $inside ) {
				$held[] = $line;

				// Only a BEGIN followed by its END with no other BEGIN between them is a complete block, and only that is dropped.
				if ( VirtualRules::MARK_END === trim( $line ) ) {
					$inside = false;
					$held   = array();
				}

				continue;
			}

			$out[] = $line;
		}

		return implode( "\n", $inside ? array_merge( $out, $held ) : $out );
	}

	/**
	 * Whether the text holds a complete block of the product.
	 *
	 * @param string $text The text.
	 */
	public static function has_block( string $text ): bool {
		return str_contains( $text, VirtualRules::MARK_BEGIN ) && str_contains( $text, VirtualRules::MARK_END ) && self::strip( $text ) !== $text;
	}

	/**
	 * The address a "Sitemap:" line names, null when the line is not one.
	 *
	 * @param string $line One line.
	 */
	private static function sitemap_of( string $line ): ?string {
		return 1 === preg_match( '/\A[ \t]*sitemap[ \t]*:[ \t]*(\S+)[ \t]*\z/i', $line, $found ) ? $found[1] : null;
	}
}
