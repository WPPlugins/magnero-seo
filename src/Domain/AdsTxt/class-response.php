<?php
/**
 * The answer to a request for the ads.txt file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

/**
 * Decides the status, the headers and the body of the answer, and nothing else. The text is sent as it is: plain UTF-8 text that a browser is told never to sniff (so it can never run as markup), with an ETag and
 * "Cache-Control: public, max-age=3600" (a crawler asks rarely, and a changed file shows within the hour); a request whose If-None-Match names the ETag gets a 304 without a body, and HEAD gets the headers only.
 * The page is marked "noindex" so that the file never competes with the pages of the site in a search.
 */
final class Response {

	/**
	 * The answer for a request.
	 *
	 * @param string $method       GET or HEAD (the caller never asks for another).
	 * @param string $content      The text of the file (not empty).
	 * @param string $if_none_match The If-None-Match header of the request, the empty text for none.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function of( string $method, string $content, string $if_none_match ): array {
		$etag    = self::etag( $content );
		$headers = array(
			'Content-Type'           => 'text/plain; charset=utf-8',
			'Cache-Control'          => 'public, max-age=' . Limits::CACHE_SECONDS,
			'ETag'                   => $etag,
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag'           => 'noindex',
		);

		if ( self::matches( $if_none_match, $etag ) ) {
			return array(
				'status'  => 304,
				'headers' => $headers,
				'body'    => '',
			);
		}

		return array(
			'status'  => 200,
			'headers' => $headers,
			'body'    => 'HEAD' === $method ? '' : $content,
		);
	}

	/**
	 * The ETag of a text: a strong one, made from the text.
	 *
	 * @param string $content The text.
	 */
	public static function etag( string $content ): string {
		return '"' . substr( hash( 'sha256', $content ), 0, 32 ) . '"';
	}

	/**
	 * Whether an If-None-Match header names the ETag ("*", or a comma separated list in which one entry is the ETag, a weak entry counted).
	 *
	 * @param string $header The header.
	 * @param string $etag   The ETag.
	 */
	private static function matches( string $header, string $etag ): bool {
		$header = trim( $header );

		if ( '' === $header || strlen( $header ) > 1024 ) {
			return false;
		}

		if ( '*' === $header ) {
			return true;
		}

		foreach ( explode( ',', $header ) as $entry ) {
			$entry = trim( $entry );

			if ( str_starts_with( $entry, 'W/' ) ) {
				$entry = substr( $entry, 2 );
			}

			if ( $entry === $etag ) {
				return true;
			}
		}

		return false;
	}
}
