<?php
/**
 * The HTTP answer for the llms.txt address.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * Decides the whole answer to a request for the guide as plain data, with no WordPress, no output and no clock: the status, the headers and the body. The adapter only sends it.
 *
 *  - Only GET and HEAD are answered ("Allow: GET, HEAD" and 405 for anything else).
 *  - A guide that is ready is 200 with the type "text/plain; charset=utf-8" and "X-Content-Type-Options: nosniff", "X-Robots-Tag: noindex, nofollow" (the guide itself is not a page for a search index) and
 *    "Cache-Control: no-cache" (a copy may be kept but must be checked again before it is used, so that a page that became private, protected or noindex is not named from an old copy), an "ETag" that names the exact text,
 *    and 304 without a body when the request names that ETag. A HEAD request gets the headers (the length of the text included) and no body.
 *  - A guide that is not published because the site is not public is 404: it is as if there were none. A guide that cannot be made right now (nothing public to name, more than the bounds allow, a reader that failed) is
 *    503 with a short plain text, "Cache-Control: no-store" and "Retry-After": it is never served half and never as a healthy empty file.
 */
final class LlmsResponse {

	/**
	 * The seconds a client is asked to wait after a 503.
	 */
	public const RETRY_AFTER = 300;

	/**
	 * The answer.
	 *
	 * @param string $method        The request method.
	 * @param string $state         One of the words of LlmsState.
	 * @param string $text          The text of the guide (used only when the state is OK).
	 * @param string $if_none_match The value of the "If-None-Match" header, empty for none.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function of( string $method, string $state, string $text, string $if_none_match ): array {
		$verb = strtoupper( $method );

		if ( 'GET' !== $verb && 'HEAD' !== $verb ) {
			return array(
				'status'  => 405,
				'headers' => array(
					'Allow'                  => 'GET, HEAD',
					'Content-Type'           => 'text/plain; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'no-store',
				),
				'body'    => '',
			);
		}

		if ( LlmsState::SITE_PRIVATE === $state ) {
			return self::plain( 404, "Not found.\n", 'HEAD' === $verb, array( 'Cache-Control' => 'no-store' ) );
		}

		if ( LlmsState::OK !== $state ) {
			return self::plain(
				503,
				"The llms.txt guide is not available right now.\n",
				'HEAD' === $verb,
				array(
					'Cache-Control' => 'no-store',
					'Retry-After'   => (string) self::RETRY_AFTER,
				)
			);
		}

		$etag    = '"' . substr( hash( 'sha256', $text ), 0, 32 ) . '"';
		$headers = array(
			'Content-Type'           => 'text/plain; charset=utf-8',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'Cache-Control'          => 'no-cache',
			'ETag'                   => $etag,
		);

		if ( self::matches( $if_none_match, $etag ) ) {
			return array(
				'status'  => 304,
				'headers' => $headers,
				'body'    => '',
			);
		}

		$headers['Content-Length'] = (string) strlen( $text );

		return array(
			'status'  => 200,
			'headers' => $headers,
			'body'    => 'HEAD' === $verb ? '' : $text,
		);
	}

	/**
	 * A short plain text answer.
	 *
	 * @param int                   $status The status.
	 * @param string                $text   The text.
	 * @param bool                  $head   Whether the request was HEAD (no body).
	 * @param array<string, string> $more   More headers.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private static function plain( int $status, string $text, bool $head, array $more ): array {
		return array(
			'status'  => $status,
			'headers' => array_merge(
				array(
					'Content-Type'           => 'text/plain; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'X-Robots-Tag'           => 'noindex, nofollow',
					'Content-Length'         => (string) strlen( $text ),
				),
				$more
			),
			'body'    => $head ? '' : $text,
		);
	}

	/**
	 * Whether an If-None-Match header names the ETag (a list of tags, weak ones included, or "*").
	 *
	 * @param string $header The header.
	 * @param string $etag   The ETag of the text.
	 */
	private static function matches( string $header, string $etag ): bool {
		if ( '' === trim( $header ) ) {
			return false;
		}

		foreach ( explode( ',', $header ) as $candidate ) {
			$tag = trim( $candidate );

			if ( '*' === $tag || $tag === $etag || 'W/' . $etag === $tag ) {
				return true;
			}
		}

		return false;
	}
}
