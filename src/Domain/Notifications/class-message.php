<?php
/**
 * One message, ready to be sent over any channel.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * A subject and the lines of a plain text, made by the Composer from numbers and fixed words only. It has no markup, no address, no link and no path: the Composer builds it from facts that hold none, and scrub()
 * takes out anything that still looks like one (a link, an address, an IP address, a path, a Slack mention) from a text that came from outside the product, such as the name of the site, before it is kept.
 *
 * The method email_text() is the body of an email; slack_text() is the text of a Slack message with the three characters Slack gives a meaning to (&, < and >) written as the entities the Slack API asks for, so that nothing in a
 * message can become a mention, a link or a channel reference. Both are cut at the bound of their channel and say so; a message that was shortened says "truncated".
 */
final class Message {

	/**
	 * Creates the message.
	 *
	 * @param string             $subject   The subject (a plain line).
	 * @param array<int, string> $lines     The lines of the body.
	 * @param array<int, string> $topics    The topics the message covers.
	 * @param bool               $truncated Whether lines were left out to stay within the bound.
	 *
	 * @phpstan-param list<string> $lines
	 * @phpstan-param list<string> $topics
	 */
	public function __construct(
		public readonly string $subject,
		public readonly array $lines,
		public readonly array $topics,
		public readonly bool $truncated = false,
	) {
	}

	/**
	 * Whether there is nothing to say.
	 */
	public function is_empty(): bool {
		return array() === $this->lines;
	}

	/**
	 * The plain text of an email.
	 */
	public function email_text(): string {
		return self::cut( implode( "\n", $this->lines ), Limits::EMAIL_BODY_CHARS );
	}

	/**
	 * The text of a Slack message: the subject, then the lines, with the three characters Slack interprets written as entities.
	 */
	public function slack_text(): string {
		$text = self::cut( $this->subject . "\n" . implode( "\n", $this->lines ), Limits::SLACK_TEXT_CHARS );

		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}

	/**
	 * A text with everything that identifies a page, a person or a network taken out: links, email addresses, IP addresses, paths and Slack mentions become a fixed marker. Control characters, markup brackets and runs of
	 * white space are cleaned as well. It is the last step before a text that did not come from a number or a fixed word is kept.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most characters.
	 */
	public static function scrub( string $text, int $max ): string {
		$text = Shape::clean( $text, 4 * $max );
		$text = (string) preg_replace( '#(?:https?|ftp)://\S+#iu', '[link removed]', $text );
		$text = (string) preg_replace( '#\bwww\.[A-Za-z0-9.-]+\S*#iu', '[link removed]', $text );
		$text = (string) preg_replace( '#[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}#u', '[address removed]', $text );
		$text = (string) preg_replace( '#\b(?:\d{1,3}\.){3}\d{1,3}\b#', '[ip removed]', $text );
		$text = (string) preg_replace( '#\b(?:[0-9A-Fa-f]{1,4}:){2,7}[0-9A-Fa-f]{1,4}\b#', '[ip removed]', $text );
		$text = (string) preg_replace( '#(?<![\w/])/[A-Za-z0-9._~%-]+(?:/[A-Za-z0-9._~%-]*)*#u', '[path removed]', $text );
		$text = (string) preg_replace( '#(?<![\w])[@!][A-Za-z0-9_.-]+#u', '', $text );

		return Shape::clean( $text, $max );
	}

	/**
	 * A text cut at a number of characters; a cut text ends with a mark that says so.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most characters.
	 */
	private static function cut( string $text, int $max ): string {
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
			return $text;
		}

		return rtrim( mb_substr( $text, 0, max( 0, $max - 12 ), 'UTF-8' ) ) . "\n(shortened)";
	}
}
