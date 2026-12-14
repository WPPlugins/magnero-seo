<?php
/**
 * The errors of the MCP tools, with fixed words.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\Concurrency;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MCP\Tool;
use MagneroSEO\Domain\MCP\Validator;
use WP_Error;

/**
 * Builds the WP_Error a refused call ends with. A client of the MCP adapter only sees the message of the error, so the message is the whole answer: a
 * fixed sentence, the status word, a fixed reason word of the service when there is one, and the paths and codes of the refused fields. It never carries
 * a value that was sent, a stored value, a database message or an exception text.
 *
 * A write that was handed to a service and did not end well (the outcome says "attempted") is not told as a refusal before anything happened: the sentences of stale, blocked and busy then do not say that
 * nothing was changed and do not advise to repeat the call blindly (the service may have written, or may have been left half way). When the outcome carries a RECEIPT (see Outcome) the message says it
 * in fixed words and numbers, and the error data holds it too (key "receipt", only when it is not empty): whether a result row was written, and the units a run executed with the counters it
 * kept. An uncertain write comes with the fixed advice not to repeat the call automatically. Compatibility: every call that was NOT attempted reads exactly as before, an outcome without a receipt
 * adds no words and no data, and the error data of a call without a receipt is what it always was; the only change for an outcome without a receipt is the sentence of an ATTEMPTED stale, blocked or busy
 * (for every family: it no longer says "nothing was changed", and no longer advises to repeat the change).
 */
final class Fail {

	/**
	 * The fixed sentence of a status, as WordPress says it in the language of the request (the English text is the source). The words are literal gettext calls made when the error is built, never at load time and never on a
	 * variable. A status that is not known reads as the sentence of FAILED, as it always did.
	 *
	 * @param string $status The status of the outcome.
	 */
	private static function sentence( string $status ): string {
		return match ( $status ) {
			Outcome::INVALID => __( 'The input was refused.', 'magnero-seo' ),
			Outcome::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Outcome::NOT_FOUND => __( 'The object does not exist.', 'magnero-seo' ),
			Outcome::STALE => __( 'The data changed since it was read. Read it again and repeat the change.', 'magnero-seo' ),
			Outcome::BLOCKED => __( 'The stored data cannot be changed safely (a newer or damaged version). Nothing was changed.', 'magnero-seo' ),
			Outcome::BUSY => __( 'Another run is in progress. Nothing was changed.', 'magnero-seo' ),
			Outcome::UNAVAILABLE => __( 'The service this tool needs is not available.', 'magnero-seo' ),
			// Outcome::FAILED and every status that is not known.
			default => __( 'The change could not be completed. Read the data to see what is stored.', 'magnero-seo' ),
		};
	}

	/**
	 * The fixed sentence of a status whose write WAS attempted: no "nothing was changed", no advice to repeat blindly. Only stale, blocked and busy have one; the other statuses read as their ordinary sentence.
	 *
	 * @param string $status The status of the outcome.
	 */
	private static function attempted_sentence( string $status ): string {
		return match ( $status ) {
			Outcome::STALE => __( 'The data changed while the call was running. Read the data to see what is stored before doing anything again.', 'magnero-seo' ),
			Outcome::BLOCKED => __( 'The stored data could not be changed safely (a newer or damaged version). Read the data to see what is stored.', 'magnero-seo' ),
			Outcome::BUSY => __( 'Another run was in progress, or took over, while the call was running. Read the data to see what is stored before doing anything again.', 'magnero-seo' ),
			default => self::sentence( $status ),
		};
	}

	/**
	 * The language of a fixed sentence that the guard and the access rules hand to error(): ONLY these exact English sentences are said through gettext (each one a literal call), anything else that is
	 * handed over passes through unchanged. A message that is not one of them (a sentence of another caller, text built at run time, anything that was sent or stored) never reaches gettext.
	 *
	 * @param string $message The message handed to error().
	 */
	private static function known_message( string $message ): string {
		return match ( $message ) {
			'The MCP server is switched off on this site.' => __( 'The MCP server is switched off on this site.', 'magnero-seo' ),
			'The MCP server is read-only on this site: changes are switched off. A dry run is still allowed where the tool has one.' => __( 'The MCP server is read-only on this site: changes are switched off. A dry run is still allowed where the tool has one.', 'magnero-seo' ),
			'Authentication is required.' => __( 'Authentication is required.', 'magnero-seo' ),
			'This tool is only served over HTTPS.' => __( 'This tool is only served over HTTPS.', 'magnero-seo' ),
			'You are not allowed to do that.' => __( 'You are not allowed to do that.', 'magnero-seo' ),
			'The object does not exist.' => __( 'The object does not exist.', 'magnero-seo' ),
			'The input was refused. Fields: the object this tool works on is missing or not valid.' => __( 'The input was refused. Fields: the object this tool works on is missing or not valid.', 'magnero-seo' ),
			default => $message,
		};
	}

	/**
	 * An error with a code, a message and an HTTP status. The message is one of the fixed sentences of the guard and the access rules (said in the language of the request) or any other text, which is kept as it is.
	 *
	 * @param string               $code    A code starting with "mcp_".
	 * @param string               $message A fixed sentence.
	 * @param int                  $status  The HTTP status.
	 * @param bool|null            $audit   Whether the audit entry of an attempted write is stored; null when no write was attempted.
	 * @param array<string, mixed> $receipt The receipt of a failed attempt (closed again here by Outcome::receipt()); left out of the data when empty, so a call without a receipt has the data it always had.
	 */
	public static function error( string $code, string $message, int $status, ?bool $audit = null, array $receipt = array() ): WP_Error {
		return self::build( $code, self::known_message( $message ), $status, $audit, $receipt );
	}

	/**
	 * The error as it is, with a message that is already in its final words (from() has composed it from literal calls, so it is never said through gettext twice).
	 *
	 * @param string               $code    A code starting with "mcp_".
	 * @param string               $message The final message.
	 * @param int                  $status  The HTTP status.
	 * @param bool|null            $audit   Whether the audit entry of an attempted write is stored; null when no write was attempted.
	 * @param array<string, mixed> $receipt The receipt of a failed attempt (closed again here by Outcome::receipt()).
	 */
	private static function build( string $code, string $message, int $status, ?bool $audit, array $receipt ): WP_Error {
		$data    = array( 'status' => $status );
		$receipt = Outcome::receipt( $receipt );

		if ( null !== $audit ) {
			$data['audit'] = $audit ? 'logged' : 'failed';
		}

		if ( array() !== $receipt ) {
			$data['receipt'] = $receipt;
		}

		return new WP_Error( $code, $message, $data );
	}

	/**
	 * The error of a refused outcome.
	 *
	 * @param Outcome   $outcome A refusal.
	 * @param bool|null $audit   Whether the audit entry of an attempted write is stored; null when no write was attempted. It is said in the message too,
	 *                           because the message is all a client of the adapter sees.
	 */
	public static function from( Outcome $outcome, ?bool $audit = null, string $hint = '' ): WP_Error {
		$message = $outcome->attempted ? self::attempted_sentence( $outcome->status ) : self::sentence( $outcome->status );

		// The labels are fixed words; the reason word, the paths and codes of the fields and the receipt numbers are inserted as they are and never translated. The space between the parts stays outside the text.
		if ( '' !== $outcome->reason ) {
			/* translators: %s: a fixed lowercase reason word of the service, such as queue_busy */
			$message .= ' ' . sprintf( __( 'Reason: %s.', 'magnero-seo' ), $outcome->reason );
		}

		if ( array() !== $outcome->issues ) {
			/* translators: %s: the paths and codes of the refused fields, such as rule.source (invalid_rule) */
			$message .= ' ' . sprintf( __( 'Fields: %s.', 'magnero-seo' ), Validator::summary( $outcome->issues ) );
		}

		$message .= self::receipt_text( $outcome->receipt );

		// The fixed hint of a refusal about the value a write expects (see hint()), already in its final words.
		if ( '' !== $hint ) {
			$message .= ' ' . $hint;
		}

		if ( null !== $audit ) {
			$message .= ' ' . ( $audit ? __( 'Audit: logged.', 'magnero-seo' ) : __( 'Audit: failed (the operation itself was not rolled back and must not be repeated blindly).', 'magnero-seo' ) );
		}

		return self::build( 'mcp_' . $outcome->status, $message, $outcome->http(), $audit, $outcome->receipt );
	}

	/**
	 * The hint added to a refusal of a tool that takes the value the read tool returned (a missing, malformed, conflicting or stale expected_fingerprint / expected_revision): which parameter to send
	 * and which read tool returns it. Empty when the tool takes neither. The words are literal gettext calls; only a tool name is inserted.
	 *
	 * @param Tool $tool The tool the refusal came from.
	 */
	public static function hint( Tool $tool ): string {
		$own = Concurrency::own_name( $tool );

		if ( null === $own ) {
			return '';
		}

		$read  = Concurrency::read_tool( $tool );
		$alias = Concurrency::LEGACY === $own;

		if ( null === $read ) {
			return $alias
				? __( 'Hint: send expected_fingerprint (the older name expected_revision also works) exactly as the read tool of this tool family returned it.', 'magnero-seo' )
				: __( 'Hint: send expected_fingerprint exactly as the read tool of this tool family returned it.', 'magnero-seo' );
		}

		return $alias
			/* translators: %s: the name of a read tool, such as magnero-seo-technical-settings-get */
			? sprintf( __( 'Hint: send expected_fingerprint (the older name expected_revision also works) exactly as %s returned it.', 'magnero-seo' ), $read )
			/* translators: %s: the name of a read tool, such as magnero-seo-post-seo-get */
			: sprintf( __( 'Hint: send expected_fingerprint exactly as %s returned it.', 'magnero-seo' ), $read );
	}

	/**
	 * Whether a refusal is about the value a write expects: it is stale, or one of its refused fields is expected_fingerprint or expected_revision.
	 *
	 * @param Outcome $outcome The refusal.
	 */
	public static function is_about_expected( Outcome $outcome ): bool {
		if ( Outcome::STALE === $outcome->status ) {
			return true;
		}

		foreach ( $outcome->issues as $issue ) {
			if ( Concurrency::NAME === $issue->path || Concurrency::LEGACY === $issue->path ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fixed words of a receipt, for the message (the message is all a client of the adapter sees): the closed state of the row of the result with its fixed advice, the units a run executed, and the
	 * counters it kept. Only the closed keys of Outcome::receipt(), numbers and fixed words; nothing else can be written here. An empty receipt adds nothing.
	 *
	 * @param array<string, mixed> $receipt The receipt of an outcome (closed by Outcome).
	 */
	private static function receipt_text( array $receipt ): string {
		$receipt = Outcome::receipt( $receipt );
		$text    = '';

		switch ( $receipt['written'] ?? '' ) {
			case 'yes':
				$text .= ' ' . __( 'Written: yes (the result row was written; read the stored results before repeating the call).', 'magnero-seo' );
				break;
			case 'uncertain':
				$text .= ' ' . __( 'Written: uncertain (it is not known whether the result row was written; do not repeat the call automatically, read the stored results first).', 'magnero-seo' );
				break;
			case 'no':
				$text .= ' ' . __( 'Written: no (the result row was not written).', 'magnero-seo' );
				break;
		}

		if ( isset( $receipt['processed'] ) ) {
			/* translators: %s: the number of units a run executed */
			$text .= ' ' . sprintf( __( 'Units run: %s.', 'magnero-seo' ), $receipt['processed'] );
		}

		if ( isset( $receipt['counts'] ) && is_array( $receipt['counts'] ) ) {
			$pairs = array();

			foreach ( $receipt['counts'] as $name => $count ) {
				$pairs[] = $name . '=' . $count;
			}

			/* translators: %s: the technical counters of a run, such as done=2, failed=1 (the counter names are never translated) */
			$text .= ' ' . sprintf( __( 'Counters: %s.', 'magnero-seo' ), implode( ', ', $pairs ) );

			if ( ( $receipt['counts']['lease_lost'] ?? 0 ) > 0 || ( $receipt['counts']['discarded'] ?? 0 ) > 0 || ( $receipt['counts']['unsettled'] ?? 0 ) > 0 ) {
				$text .= ' ' . __( 'Whether a unit that ran but was not recorded may run again is decided by the queue as it is now (work that was cancelled, changed or taken over by another run does not): read the queue before running it again.', 'magnero-seo' );
			}
		}

		return $text;
	}
}
