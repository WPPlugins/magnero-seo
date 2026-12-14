<?php
/**
 * The lines an administrator adds to the ads.txt file, checked against the IAB ads.txt specification.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

/**
 * The only way text enters the file. A text is accepted as a whole or refused as a whole (with the number of the first line that is wrong and a fixed reason word); nothing is repaired, guessed or cut. What a line may be:
 *
 *  - blank, or a comment ("#" to the end of the line);
 *  - a record, "<advertising system host>, <account id>, <DIRECT or RESELLER>[, <certification authority id>]", optionally followed by a comment. The host is a plain lower case host name of at least two labels, the account
 *    id is made of letters, digits and the characters . _ : -, the relationship is DIRECT or RESELLER in any case and is written in upper case, the certification authority id is made of letters, digits and . _ -;
 *  - a variable, "NAME=value", for the names the specification defines: CONTACT, SUBDOMAIN, INVENTORYPARTNERDOMAIN, OWNERDOMAIN and MANAGERDOMAIN (a host name, and for MANAGERDOMAIN optionally a comma and a two letter
 *    country code); the name is written in upper case.
 *
 * Markup can never get in: "<", ">", double quotes and backslashes are refused everywhere (comments included), and so is every control character but the tab, a text that is not valid UTF-8 and a text with a NUL.
 * The accepted text is returned in its canonical spelling (line breaks as "\n", white space around the commas and at both ends of a line cleaned up, no blank line at the start or the end and no two blank lines in a
 * row), and reading that spelling again changes nothing: it is what the stored document holds.
 *
 * The file is served as plain text that a browser is told never to sniff, so this is a rule of the format, not the only protection against markup.
 */
final class Lines {

	/**
	 * The reasons a text is refused.
	 */
	public const TOO_LARGE      = 'too_large';
	public const TOO_MANY       = 'too_many_lines';
	public const LONG_LINE      = 'line_too_long';
	public const ENCODING       = 'encoding';
	public const CONTROL        = 'control';
	public const MARKUP         = 'markup';
	public const RECORD         = 'record';
	public const HOST           = 'host';
	public const ACCOUNT        = 'account';
	public const RELATIONSHIP   = 'relationship';
	public const CERTIFICATION  = 'certification';
	public const VARIABLE       = 'variable';
	public const VARIABLE_VALUE = 'variable_value';
	public const NOT_TEXT       = 'not_text';

	/**
	 * The variables of the specification, and the shape each one's value has.
	 */
	private const VARIABLES = array(
		'CONTACT'                => 'text',
		'SUBDOMAIN'              => 'host',
		'INVENTORYPARTNERDOMAIN' => 'host',
		'OWNERDOMAIN'            => 'host',
		'MANAGERDOMAIN'          => 'manager',
	);

	/**
	 * Checks a text and gives its canonical spelling.
	 *
	 * @param mixed $text The text as it was typed.
	 * @return array{ok: bool, text: string, line: int, reason: string} ok and the canonical text (empty for no line at all), or not ok, the number (from 1) of the first line that is wrong (0 when the text as a whole is) and the reason word.
	 */
	public static function parse( mixed $text ): array {
		if ( ! is_string( $text ) ) {
			return self::refuse( 0, self::NOT_TEXT );
		}

		if ( strlen( $text ) > Limits::EXTRA_BYTES * 2 ) {
			return self::refuse( 0, self::TOO_LARGE );
		}

		if ( 1 !== preg_match( '//u', $text ) ) {
			return self::refuse( 0, self::ENCODING );
		}

		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$lines = explode( "\n", $text );

		if ( count( $lines ) > Limits::EXTRA_LINES ) {
			return self::refuse( 0, self::TOO_MANY );
		}

		$out   = array();
		$blank = true;

		foreach ( $lines as $index => $raw ) {
			$number = $index + 1;

			if ( strlen( $raw ) > Limits::LINE_BYTES ) {
				return self::refuse( $number, self::LONG_LINE );
			}

			if ( 1 === preg_match( '/[\x00-\x08\x0B-\x1F\x7F]/', $raw ) ) {
				return self::refuse( $number, self::CONTROL );
			}

			if ( 1 === preg_match( '/[<>"\\\\]/', $raw ) ) {
				return self::refuse( $number, self::MARKUP );
			}

			$line = self::line( trim( $raw ) );

			if ( is_string( $line ) ) {
				// A word that is not a line: the reason.
				return self::refuse( $number, $line );
			}

			if ( '' === $line['text'] ) {
				// One blank line in a row at most, and none at the start.
				if ( ! $blank ) {
					$out[] = '';
				}

				$blank = true;

				continue;
			}

			$out[] = $line['text'];
			$blank = false;
		}

		while ( array() !== $out && '' === end( $out ) ) {
			array_pop( $out );
		}

		$canonical = implode( "\n", $out );

		if ( strlen( $canonical ) > Limits::EXTRA_BYTES ) {
			return self::refuse( 0, self::TOO_LARGE );
		}

		return array(
			'ok'     => true,
			'text'   => $canonical,
			'line'   => 0,
			'reason' => '',
		);
	}

	/**
	 * Whether a canonical text holds at least one record or variable (a text of comments only, or an empty one, makes no file).
	 *
	 * @param string $text The canonical text.
	 */
	public static function has_entries( string $text ): bool {
		foreach ( explode( "\n", $text ) as $line ) {
			if ( '' !== $line && '#' !== $line[0] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The part of a canonical line that is not a comment, in lower case and with its white space squeezed: what two lines are compared by.
	 *
	 * @param string $line A canonical line.
	 */
	public static function key( string $line ): string {
		$mark = strpos( $line, '#' );
		$body = false === $mark ? $line : substr( $line, 0, $mark );

		return strtolower( trim( $body ) );
	}

	/**
	 * One trimmed line in its canonical spelling, or the reason word it is refused for.
	 *
	 * @param string $line The line without white space at either end.
	 * @return array{text: string}|string
	 */
	private static function line( string $line ): array|string {
		if ( '' === $line ) {
			return array( 'text' => '' );
		}

		if ( '#' === $line[0] ) {
			return array( 'text' => self::comment( substr( $line, 1 ) ) );
		}

		$mark    = strpos( $line, '#' );
		$comment = false === $mark ? '' : trim( substr( $line, $mark + 1 ) );
		$body    = trim( false === $mark ? $line : substr( $line, 0, $mark ) );
		$tail    = '' === $comment ? '' : ' # ' . $comment;

		if ( '' === $body ) {
			return array( 'text' => self::comment( $comment ) );
		}

		$equals = strpos( $body, '=' );
		$name   = false === $equals ? '' : trim( substr( $body, 0, $equals ) );
		$made   = false !== $equals && 1 === preg_match( '/\A[A-Za-z]+\z/D', $name ) ? self::variable( $name, trim( substr( $body, $equals + 1 ) ) ) : self::record( $body );

		return is_string( $made ) ? $made : array( 'text' => $made['text'] . $tail );
	}

	/**
	 * A comment line in its canonical spelling.
	 *
	 * @param string $text What follows the "#".
	 */
	private static function comment( string $text ): string {
		$text = trim( $text );

		return '' === $text ? '#' : '# ' . $text;
	}

	/**
	 * A record in its canonical spelling, or the reason word.
	 *
	 * @param string $body The line without its comment.
	 * @return array{text: string}|string
	 */
	private static function record( string $body ): array|string {
		$fields = array_map( 'trim', explode( ',', $body ) );

		if ( count( $fields ) < 3 || count( $fields ) > 4 ) {
			return self::RECORD;
		}

		$host = strtolower( $fields[0] );

		if ( ! self::host( $host ) ) {
			return self::HOST;
		}

		if ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/D', $fields[1] ) || strlen( $fields[1] ) > Limits::ACCOUNT_BYTES ) {
			return self::ACCOUNT;
		}

		$relationship = strtoupper( $fields[2] );

		if ( 'DIRECT' !== $relationship && 'RESELLER' !== $relationship ) {
			return self::RELATIONSHIP;
		}

		if ( isset( $fields[3] ) && ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $fields[3] ) || strlen( $fields[3] ) > Limits::CERTIFICATION_BYTES ) ) {
			return self::CERTIFICATION;
		}

		return array( 'text' => $host . ', ' . $fields[1] . ', ' . $relationship . ( isset( $fields[3] ) ? ', ' . $fields[3] : '' ) );
	}

	/**
	 * A variable in its canonical spelling, or the reason word.
	 *
	 * @param string $name  The name as typed.
	 * @param string $value The value as typed.
	 * @return array{text: string}|string
	 */
	private static function variable( string $name, string $value ): array|string {
		$name = strtoupper( $name );
		$kind = self::VARIABLES[ $name ] ?? null;

		if ( null === $kind ) {
			return self::VARIABLE;
		}

		if ( 'text' === $kind ) {
			return '' !== $value && strlen( $value ) <= Limits::CONTACT_BYTES ? array( 'text' => $name . '=' . $value ) : self::VARIABLE_VALUE;
		}

		if ( 'manager' === $kind ) {
			$parts = array_map( 'trim', explode( ',', $value ) );

			if ( count( $parts ) > 2 || ! self::host( strtolower( $parts[0] ) ) || ( isset( $parts[1] ) && 1 !== preg_match( '/\A[A-Za-z]{2}\z/D', $parts[1] ) ) ) {
				return self::VARIABLE_VALUE;
			}

			return array( 'text' => $name . '=' . strtolower( $parts[0] ) . ( isset( $parts[1] ) ? ', ' . strtoupper( $parts[1] ) : '' ) );
		}

		return self::host( strtolower( $value ) ) ? array( 'text' => $name . '=' . strtolower( $value ) ) : self::VARIABLE_VALUE;
	}

	/**
	 * Whether a text is a host name of at least two labels (letters, digits and hyphens, none starting or ending with a hyphen, the last one not all digits).
	 *
	 * @param string $host The lower case host name.
	 */
	private static function host( string $host ): bool {
		if ( '' === $host || strlen( $host ) > Limits::DOMAIN_BYTES ) {
			return false;
		}

		$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

		if ( 1 !== preg_match( '/\A' . $label . '(?:\.' . $label . ')+\z/D', $host ) ) {
			return false;
		}

		return 1 !== preg_match( '/\.[0-9]+\z/D', $host );
	}

	/**
	 * The answer of a refusal.
	 *
	 * @param int    $line   The number of the line, 0 for the text as a whole.
	 * @param string $reason The reason word.
	 * @return array{ok: bool, text: string, line: int, reason: string}
	 */
	private static function refuse( int $line, string $reason ): array {
		return array(
			'ok'     => false,
			'text'   => '',
			'line'   => $line,
			'reason' => $reason,
		);
	}
}
