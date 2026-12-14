<?php
/**
 * The mailer that sends through wp_mail().
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Recipient;
use MagneroSEO\Domain\Notifications\Verdict;
use Throwable;

/**
 * Sends one plain text email with wp_mail() and answers a Verdict. It gives the mail function exactly three things: the address (one plain address, judged here once more), the subject (one line, no line break) and the
 * body, with ONE fixed header (the content type, UTF-8, plain text). There is no way to pass a header, an attachment, a path, a cc, a bcc or a reply-to address through it, so nothing a person typed can become one.
 *
 * What wp_mail() returning true means is "the mail system of this site took the message" and nothing more: the verdict is TAKEN, which the outbox records as HANDED OFF, never as delivered. What it returning false means
 * is that PHP's mail layer could not hand the message over: REFUSED, which is not sent again by itself. An exception that escapes it is UNKNOWN (it may have been thrown after the message left). Filters other plugins
 * hook to wp_mail (to change the recipient, to log, to route through a service) run as they always do and are outside what this class can promise; the product adds none.
 */
final class WpMailer implements Mailer {

	/**
	 * Sends the message.
	 *
	 * @param string $to      The address.
	 * @param string $subject The subject.
	 * @param string $body    The plain text.
	 */
	public function send( string $to, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $body ): Verdict {
		if ( ! Recipient::address_ok( $to ) || '' === $subject || 1 === preg_match( '/[\r\n\x00]/', $subject ) || '' === trim( $body ) || str_contains( $body, "\0" ) ) {
			return Verdict::refused( 'invalid_input' );
		}

		try {
			$sent = wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} catch ( Throwable ) {
			return Verdict::unknown( 'mail_exception' );
		}

		return true === $sent ? Verdict::taken() : Verdict::refused( 'mail_not_handed_off' );
	}
}
