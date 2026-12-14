<?php
/**
 * Posts one message to the Slack webhook.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Verdict;
use MagneroSEO\Infrastructure\Http\Request;
use MagneroSEO\Infrastructure\Http\Response;
use MagneroSEO\Infrastructure\Http\Transport;

/**
 * The only place that sends to Slack. It makes ONE POST of a JSON document to the webhook the credential holds, over the transport it is given (the guarded one: the allowlist of SlackPolicy, no redirect followed, a
 * small cap on the answer), with a wait of at most SEND_TIMEOUT seconds, and answers a Verdict. The document is the text (already escaped by Message::slack_text(), so no mention, link or channel reference can be made
 * of it) and the flags that switch Slack's own interpretation off (no markup, no link or media preview, no name linking). The webhook is read from the credential for the length of the call and is in the request and nowhere
 * else: nothing of it reaches a verdict, a word, a history row or an error.
 *
 * What the answer means (the line between known and unknown):
 *
 *  - 200 and the body exactly "ok": TAKEN (Slack accepted the message; nobody is said to have seen it);
 *  - 429: RETRY with the wait Slack gave (the message was not posted);
 *  - 400: REFUSED (the document was not accepted; nothing was posted);
 *  - 403, 404, 410: HALT (the webhook is revoked, forbidden or points at a channel that is gone; nothing was posted and nothing will be until a person replaces the webhook);
 *  - the request was refused before it was sent (the allowlist): REFUSED;
 *  - a timeout, a broken connection, an answer that is too large, a redirect, a 5xx, a 200 with another body or any other 2xx: UNKNOWN. The message may have been posted; it is not sent again by itself.
 *  - any other 4xx: REFUSED.
 *
 * A timeout never proves that the message was not posted, so it is never turned into a retry.
 */
final class SlackSender {

	/**
	 * Creates the sender.
	 *
	 * @param Transport $transport The transport that sends (held to SlackPolicy by the guard).
	 */
	public function __construct( private readonly Transport $transport ) {
	}

	/**
	 * Posts the message.
	 *
	 * @param ServiceCredential $credential The webhook (a credential of ServiceCredential::SLACK_WEBHOOK).
	 * @param string            $text       The text, already escaped for Slack.
	 */
	public function send( ServiceCredential $credential, #[\SensitiveParameter] string $text ): Verdict {
		if ( ServiceCredential::SLACK_WEBHOOK !== $credential->provider() || '' === trim( $text ) ) {
			return Verdict::refused( 'invalid_input' );
		}

		$body = wp_json_encode(
			array(
				'text'         => $text,
				'mrkdwn'       => false,
				'unfurl_links' => false,
				'unfurl_media' => false,
				'link_names'   => 0,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		if ( ! is_string( $body ) ) {
			return Verdict::refused( 'encoding' );
		}

		$answer = $this->transport->send( new Request( 'POST', $credential->secret(), array( 'Content-Type' => 'application/json' ), $body, Limits::SEND_TIMEOUT, Limits::SEND_RESPONSE_BYTES ) );

		return self::verdict( $answer );
	}

	/**
	 * What an answer of the webhook means.
	 *
	 * @param Response $answer The answer of the transport.
	 */
	private static function verdict( Response $answer ): Verdict {
		if ( '' !== $answer->error ) {
			return match ( $answer->error ) {
				Response::BLOCKED => Verdict::refused( 'blocked' ),
				Response::REDIRECT => Verdict::unknown( 'redirect' ),
				Response::TOO_LARGE => Verdict::unknown( 'answer_too_large' ),
				default => Verdict::unknown( 'no_answer' ),
			};
		}

		$status = $answer->status;

		if ( 200 === $status ) {
			return 'ok' === trim( $answer->body ) ? Verdict::taken( 200 ) : Verdict::unknown( 'unexpected_answer', 200 );
		}

		if ( 429 === $status ) {
			return Verdict::retry_later( 'rate_limited', 429, (int) ( $answer->headers['retry-after'] ?? 0 ) );
		}

		if ( in_array( $status, array( 403, 404, 410 ), true ) ) {
			return Verdict::halted( 'webhook_gone', $status );
		}

		if ( 400 === $status ) {
			return Verdict::refused( 'bad_request', 400 );
		}

		if ( $status >= 500 ) {
			return Verdict::unknown( 'server_error', $status );
		}

		return $status >= 200 && $status < 300 ? Verdict::unknown( 'unexpected_answer', $status ) : Verdict::refused( 'rejected', $status );
	}
}
