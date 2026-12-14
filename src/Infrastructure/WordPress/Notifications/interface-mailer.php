<?php
/**
 * The one way the notifications hand an email to the mail system of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Verdict;

/**
 * Sends ONE plain text message to ONE address and says what it knows: TAKEN when the mail system took it (never "delivered": a mail function that returns true only says the message left the site), REFUSED when it provably
 * did not leave (the address or the subject was refused before anything was handed over, the mail function said it could not), UNKNOWN when an error stopped it somewhere that does not say. The service takes a Mailer, so a
 * contract test hands it a scripted one and a real site hands it the WordPress one.
 */
interface Mailer {

	/**
	 * Sends the message.
	 *
	 * @param string $to      The address (one plain address, already judged by the settings).
	 * @param string $subject The subject (one line).
	 * @param string $body    The plain text.
	 */
	public function send( string $to, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $body ): Verdict;
}
