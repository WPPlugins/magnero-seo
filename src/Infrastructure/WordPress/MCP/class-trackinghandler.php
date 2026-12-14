<?php
/**
 * The tools of the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Infrastructure\WordPress\Tracking\Management;

/**
 * Delegates to the management of the visitor measurement, which the composition hands over as a closure that builds it the first time a call that passed the Guard needs it (never at boot, never for a refused caller).
 * The management carries its own administrator authorization (the connections permission again, whatever the Guard said), the real revision of the settings (compare-and-swap, STALE otherwise), the rule that a
 * provider is switched on only with its target, the statement that nothing else sends the same pageviews and an established stop, and the guard of a stored document of a newer version or a damaged one: the tools add
 * no rule of their own, so the admin screen and the tools cannot disagree. No tool takes or returns a visitor, a consent, a cookie value or a decision of a consent plugin (the family knows none), and no answer holds
 * more than fixed words, counters and the typed targets the administrator wrote.
 */
final class TrackingHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Closure $management Receives nothing and returns the management of the visitor measurement, null when the family is not wired.
	 *
	 * @phpstan-param Closure(): (Management|null) $management
	 */
	public function __construct( private readonly Closure $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run (no tool of this family has one).
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		unset( $dry );

		$management = ( $this->management )();

		if ( null === $management ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$revision = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$provider = is_string( $args['provider'] ?? null ) ? $args['provider'] : '';

		return match ( $tool ) {
			'tracking-status' => $this->status( $management ),
			'tracking-preview' => $this->preview( $management ),
			'tracking-module' => self::result( $management->set_enabled( true === ( $args['enabled'] ?? false ), $revision ) ),
			'tracking-target' => self::result( $management->set_target( $provider, $args['target'] ?? '', $args['site'] ?? null, $revision ) ),
			'tracking-category' => self::result( $management->set_category( $provider, (string) ( $args['category'] ?? '' ), $revision ) ),
			'tracking-service' => self::result( $management->set_service( $provider, $args['service'] ?? '', $revision ) ),
			'tracking-switch' => $this->provider_switch( $management, $provider, $args, $revision ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * What is stored, as the management shows it.
	 *
	 * @param Management $management The management.
	 */
	private function status( Management $management ): Outcome {
		$snapshot = $management->snapshot();

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'tracking' => $snapshot ) );
	}

	/**
	 * What a page would carry; nothing is requested, written or simulated.
	 *
	 * @param Management $management The management.
	 */
	private function preview( Management $management ): Outcome {
		if ( null === $management->snapshot() ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$preview = $management->preview();

		return null === $preview ? Outcome::refused( Outcome::BLOCKED, array(), false, 'settings_unreadable' ) : Outcome::read( array( 'preview' => $preview ) );
	}

	/**
	 * Switches a provider. Switching on needs the explicit confirmation of the caller (the management asks for the statement of ownership); switching off never does.
	 *
	 * @param Management           $management The management.
	 * @param string               $provider   The provider.
	 * @param array<string, mixed> $args       The validated input.
	 * @param int                  $revision   The revision the caller saw.
	 */
	private function provider_switch( Management $management, string $provider, array $args, int $revision ): Outcome {
		$on = true === ( $args['on'] ?? false );

		if ( $on && true !== ( $args['confirm'] ?? false ) ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) );
		}

		$exclusive = true === ( $args['exclusive'] ?? false );

		return self::result( $management->switch_provider( $provider, $on, $exclusive, $revision ) );
	}

	/**
	 * The outcome of a call: fixed words, counters and the revision to base the next change on, never a visitor fact or a message of another server.
	 *
	 * @param Result $result What the management answered.
	 */
	private static function result( Result $result ): Outcome {
		$data = array( 'revision' => $result->revision ) + $result->data;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		return match ( $result->code ) {
			Result::OK => Outcome::done( $data ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => self::invalid( $result->detail ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Result::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $result->detail ),
			Result::UNSUPPORTED => Outcome::refused( Outcome::UNAVAILABLE, array(), false, '' === $result->detail ? 'unsupported_stop' : $result->detail ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $result->detail ),
		};
	}

	/**
	 * The refusal of an input: the name of the field when the detail names one, a fixed word otherwise.
	 *
	 * @param string $detail The detail word of the answer.
	 */
	private static function invalid( string $detail ): Outcome {
		$field = match ( $detail ) {
			'target' => 'target',
			'category' => 'category',
			'service' => 'service',
			'provider' => 'provider',
			'ownership' => 'exclusive',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
