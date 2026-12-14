<?php
/**
 * The typed targets of the providers, checked strictly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The only way a target enters the settings: a GA4 measurement identifier, a Matomo origin and site number, a Clarity project identifier and the name of a service of the consent source. Each check answers the canonical
 * spelling or null; nothing is guessed, extended or repaired, and nothing that is not one of these shapes (a script, a tag, a path, a query, a fragment, a user name, an address that is not a public name) can pass. The
 * only normalisation is the spelling of what was typed: white space at both ends, the case of letters that have a fixed case in the identifier, and (for the origin) the case of the host, an explicit default port and one
 * trailing slash.
 */
final class Identifiers {

	/**
	 * The GA4 measurement identifier in its canonical spelling ("G-" and six to twelve upper case letters or digits), or null.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function ga4( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$id = strtoupper( trim( $value ) );

		return 1 === preg_match( '/^G-[A-Z0-9]{6,12}$/D', $id ) && strlen( $id ) <= Limits::GA4_ID_CHARS ? $id : null;
	}

	/**
	 * The Clarity project identifier in its canonical spelling (eight to sixteen lower case letters or digits), or null.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function clarity( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$id = strtolower( trim( $value ) );

		return 1 === preg_match( '/^[a-z0-9]{8,16}$/D', $id ) && strlen( $id ) <= Limits::CLARITY_CHARS ? $id : null;
	}

	/**
	 * The AdSense publisher identifier in its canonical spelling ("ca-pub-" and exactly sixteen digits, the prefix in lower case), or null. The identifier is not extended or repaired: "pub-…" without the prefix, a tag, an
	 * address or any other text is refused.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function adsense( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$id = strtolower( trim( $value ) );

		return 1 === preg_match( '/^ca-pub-[0-9]{16}$/D', $id ) && strlen( $id ) <= Limits::ADSENSE_CHARS ? $id : null;
	}

	/**
	 * The Google Ads tag identifier in its canonical spelling ("AW-" and eight to twelve digits), or null. A conversion label ("AW-…/label") is not part of the identifier and is refused.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function gads( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$id = strtoupper( trim( $value ) );

		return 1 === preg_match( '/^AW-[0-9]{8,12}$/D', $id ) && strlen( $id ) <= Limits::GADS_ID_CHARS ? $id : null;
	}

	/**
	 * The origin of a self-hosted Matomo in its canonical spelling ("https://" and a public host name of at least two labels whose last label is not all digits, then an optional port other than 443), or null. Another scheme,
	 * a user name, a path (but for one slash), a query, a fragment, an address that is only digits and dots, a name of one label and a host that is not plain ASCII (a name has to be written in its ASCII form) are all refused.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function matomo_origin( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$text = trim( $value );

		if ( '' === $text || strlen( $text ) > Limits::ORIGIN_CHARS + 15 ) {
			return null;
		}

		$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

		if ( 1 !== preg_match( '#^https://(' . $label . '(?:\.' . $label . ')+)(?::([0-9]{1,5}))?/?$#Di', $text, $found ) ) {
			return null;
		}

		$host = strtolower( $found[1] );
		$port = $found[2] ?? '';
		$tld  = substr( $host, (int) strrpos( $host, '.' ) + 1 );

		if ( strlen( $host ) > Limits::ORIGIN_CHARS || 1 === preg_match( '/^[0-9]+$/D', $tld ) ) {
			return null;
		}

		if ( '' !== $port && ( (int) $port < 1 || (int) $port > 65535 || (string) (int) $port !== $port ) ) {
			return null;
		}

		return 'https://' . $host . ( '' === $port || '443' === $port ? '' : ':' . $port );
	}

	/**
	 * The Matomo site number, or null when it is not a whole number from 1 to the largest.
	 *
	 * @param mixed $value The number as it was typed (a whole number, or text of digits).
	 */
	public static function matomo_site( mixed $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/D', trim( $value ) ) ) {
			$value = (int) trim( $value );
		}

		return is_int( $value ) && $value >= 1 && $value <= Limits::MATOMO_SITE_MAX ? $value : null;
	}

	/**
	 * The name of a service of the consent source, exactly as the consent management plugin registers it (a letter or a digit, then letters, digits, spaces and the characters . _ : / -, at most SERVICE_CHARS
	 * characters), or null. An empty text is not a name: "no mapping" is the empty text that the settings keep for it, and it never passes through here. The case is kept, because a service name is compared by
	 * the consent source as it is written there.
	 *
	 * @param mixed $value The text as it was typed.
	 */
	public static function service( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$name = trim( $value );

		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9 ._:\/-]*$/D', $name ) && strlen( $name ) <= Limits::SERVICE_CHARS ? $name : null;
	}
}
