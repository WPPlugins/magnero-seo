<?php
/**
 * The kind of failure a Google answer stands for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * Reads the status and the error part of a failed Google answer (the token endpoint, the Search Console API, the Analytics APIs) and names the
 * kind of failure with one code of Result. Only fixed words of the answer are read (the OAuth error code, the status word, the reason word); the
 * message text of Google is never kept or shown, so nothing in it can reach a page. A status of 0 is "no answer".
 */
final class GoogleError {

	/**
	 * Reason words that mean the quota is used up.
	 */
	private const QUOTA_REASONS = array( 'ratelimitexceeded', 'userratelimitexceeded', 'quotaexceeded', 'dailylimitexceeded', 'resource_exhausted' );

	/**
	 * The kind of failure of an answer that is not a success.
	 *
	 * @param int                          $status The HTTP status, 0 for no answer.
	 * @param array<array-key, mixed>|null $body   The decoded body, null when there is none or it is not JSON.
	 * @return string One of the failure codes of Result.
	 */
	public static function classify( int $status, ?array $body ): string {
		$words = self::words( $body );

		if ( in_array( 'invalid_grant', $words, true ) ) {
			return Result::AUTH;
		}

		if ( in_array( 'invalid_client', $words, true ) || in_array( 'unauthorized_client', $words, true ) ) {
			return Result::CLIENT;
		}

		if ( 429 === $status || array() !== array_intersect( $words, self::QUOTA_REASONS ) ) {
			return Result::QUOTA;
		}

		return match ( true ) {
			401 === $status || in_array( 'unauthenticated', $words, true ) => Result::AUTH,
			403 === $status || in_array( 'permission_denied', $words, true ) => Result::PERMISSION,
			404 === $status => Result::NOT_FOUND,
			400 === $status => Result::INVALID,
			0 === $status || $status >= 500 => Result::UNAVAILABLE,
			default => Result::FAILED,
		};
	}

	/**
	 * The lower-case fixed words of an error body: the OAuth "error", the Google "status" and the "reason" of each listed error.
	 *
	 * @param array<array-key, mixed>|null $body The decoded body.
	 * @return list<string>
	 */
	private static function words( ?array $body ): array {
		if ( null === $body ) {
			return array();
		}

		$words = array();
		$error = $body['error'] ?? null;

		if ( is_string( $error ) ) {
			$words[] = $error;
		}

		if ( is_array( $error ) ) {
			$words[] = $error['status'] ?? '';

			foreach ( is_array( $error['errors'] ?? null ) ? array_slice( $error['errors'], 0, 5 ) : array() as $one ) {
				$words[] = is_array( $one ) ? ( $one['reason'] ?? '' ) : '';
			}

			foreach ( is_array( $error['details'] ?? null ) ? array_slice( $error['details'], 0, 5 ) : array() as $one ) {
				$words[] = is_array( $one ) ? ( $one['reason'] ?? '' ) : '';
			}
		}

		return array_values( array_filter( array_map( static fn ( mixed $word ): string => is_string( $word ) && 1 === preg_match( '/^[A-Za-z_]{1,60}$/D', $word ) ? strtolower( $word ) : '', $words ) ) );
	}
}
