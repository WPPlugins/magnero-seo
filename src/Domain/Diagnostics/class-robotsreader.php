<?php
/**
 * Reads a robots.txt body that was really served (or generated) into the few facts the diagnosis shows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\RobotsRules;
use MagneroSEO\Domain\Url;

/**
 * The facts of a robots.txt text, nothing more: how many bytes and lines, its content digest, the "Sitemap:" lines it names (at most Limits::SITEMAP_LINES, each once; a
 * line whose address is not an absolute credential-free http or https address is counted, not listed), the agents of its groups, whether the product's own block is in it, whether
 * the body looks like an HTML page instead of a text file, and whether it keeps every crawler away from the whole site. Whether an address is blocked is judged by the RFC 9309
 * matcher of the link checker (RobotsRules), for a neutral crawler (the "*" group) and for Googlebot; an answer of null means that the text could not be read completely (a
 * body over the bound of the matcher), which is never "allowed" and never "blocked".
 *
 * It reads text only and never fetches anything; what the text means for a search engine is not claimed (a robots.txt asks crawlers not to FETCH an address, it does not
 * remove one from an index). Pure.
 */
final class RobotsReader {

	/**
	 * A product token that no group names, so that the matcher answers for the "*" group.
	 */
	private const NEUTRAL = 'magnero-seo-diagnostic';

	/**
	 * The most agents that are listed.
	 */
	private const AGENTS_MAX = 30;

	/**
	 * The facts of a robots.txt text.
	 *
	 * @param string $body The text.
	 * @return array{bytes: int, lines: int, digest: string, sitemaps: string[], sitemap_lines: int, sitemap_invalid: int, groups: int, agents: string[], own_block: bool, html: bool, blocks_all: bool|null, blocks_all_googlebot: bool|null}
	 */
	public static function read( string $body ): array {
		$text     = str_starts_with( $body, "\xEF\xBB\xBF" ) ? substr( $body, 3 ) : $body;
		$lines    = preg_split( '/\r\n|\r|\n/', $text );
		$lines    = is_array( $lines ) ? $lines : array();
		$sitemaps = array();
		$agents   = array();
		$groups   = 0;
		$open     = false;
		$total    = 0;
		$invalid  = 0;

		foreach ( $lines as $line ) {
			$cut   = strpos( $line, '#' );
			$line  = trim( false === $cut ? $line : substr( $line, 0, $cut ) );
			$colon = strpos( $line, ':' );

			if ( '' === $line || false === $colon ) {
				continue;
			}

			$field = strtolower( rtrim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );

			if ( 'sitemap' === $field ) {
				++$total;

				$address = Url::sanitize( $value );

				if ( null === $address ) {
					++$invalid;
				} elseif ( count( $sitemaps ) < Limits::SITEMAP_LINES && ! in_array( $address, $sitemaps, true ) ) {
					$sitemaps[] = $address;
				}

				continue;
			}

			if ( 'user-agent' === $field ) {
				if ( ! $open ) {
					++$groups;
				}

				$open = true;

				if ( count( $agents ) < self::AGENTS_MAX && '' !== $value && mb_strlen( $value, 'UTF-8' ) <= 64 && mb_check_encoding( $value, 'UTF-8' ) ) {
					$agents[ strtolower( $value ) ] = true;
				}

				continue;
			}

			if ( in_array( $field, array( 'allow', 'disallow', 'crawl-delay' ), true ) ) {
				$open = false;
			}
		}

		$head = strtolower( substr( ltrim( $text ), 0, 1024 ) );
		$html = str_starts_with( $head, '<' ) || str_contains( $head, '<html' ) || str_contains( $head, '<!doctype html' );

		return array(
			'bytes'                => strlen( $body ),
			'lines'                => count( $lines ),
			'digest'               => hash( 'sha256', $body ),
			'sitemaps'             => $sitemaps,
			'sitemap_lines'        => $total,
			'sitemap_invalid'      => $invalid,
			'groups'               => $groups,
			'agents'               => array_map( 'strval', array_keys( $agents ) ),
			'own_block'            => RobotsComposer::has_block( $body ),
			'html'                 => $html,
			'blocks_all'           => self::blocked( $body, self::NEUTRAL, '/' ),
			'blocks_all_googlebot' => self::blocked( $body, 'Googlebot', '/' ),
		);
	}

	/**
	 * Whether the text keeps a crawler away from an address: true (blocked), false (allowed), null (the text could not be read completely, or the match could not be decided).
	 *
	 * @param string $body   The text.
	 * @param string $token  The product token of the crawler (letters, hyphens and underscores).
	 * @param string $target The path and the query of the address, as they are sent.
	 */
	public static function blocked( string $body, string $token, string $target ): ?bool {
		$rules = RobotsRules::parse( $body, $token );

		if ( is_string( $rules ) ) {
			return null;
		}

		$allowed = $rules->allows( $target );

		return null === $allowed ? null : ! $allowed;
	}

	/**
	 * Whether a neutral crawler (the "*" group) and Googlebot are kept away from an address.
	 *
	 * @param string $body   The text.
	 * @param string $target The path and the query of the address.
	 * @return array{any: bool|null, googlebot: bool|null}
	 */
	public static function blocked_for( string $body, string $target ): array {
		return array(
			'any'       => self::blocked( $body, self::NEUTRAL, $target ),
			'googlebot' => self::blocked( $body, 'Googlebot', $target ),
		);
	}
}
