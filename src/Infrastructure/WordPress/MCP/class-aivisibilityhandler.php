<?php
/**
 * The tools of the llms.txt guide and the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Management;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Services;

/**
 * Delegates to the AI visibility services, which the composition hands over as a closure that builds them the first time a call that passed the Guard needs them (never at boot, never for a refused caller). The management
 * and the sampling carry their own administrator authorization (the connections permission again, whatever the Guard said), the real revision of the settings (compare-and-swap, STALE otherwise), the consent of a sample (the digest and
 * the ceiling of a preview, spent once) and the checks at the moment a call is made: the tools add no rule of their own, so the admin screen and the tools cannot disagree. Nothing here returns or logs a key, a request, a header
 * or a message of the provider; the only text of the model that leaves in an answer is the plain text of a sample, which is what the caller asks to read, and the only text of the site is the guide.
 */
final class AiVisibilityHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Closure $services Receives nothing and returns the AI visibility services of this site, null when the family is not wired.
	 *
	 * @phpstan-param Closure(): (Services|null) $services
	 */
	public function __construct( private readonly Closure $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$services = ( $this->services )();

		if ( null === $services ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$management = $services->management;
		$sampling   = $services->sampling;
		$revision   = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$confirm    = true === ( $args['confirm'] ?? false );

		return match ( $tool ) {
			'ai-visibility-status' => self::read( $management->snapshot(), 'ai_visibility' ),
			'llms-preview' => self::read( $management->llms_preview(), 'llms' ),
			'llms-configure' => self::configure( $management, $args, $revision ),
			'brand-sampling-configure' => self::result( $management->set_sampling( self::listed( $args, 'brands' ), self::listed( $args, 'prompts' ), self::whole( $args, 'max_tokens' ), self::whole( $args, 'retention' ), $revision ) ),
			'brand-sampling-preview' => self::result( $sampling->preview( (int) ( $args['prompt'] ?? 0 ) ) ),
			'brand-sampling-run' => $confirm ? self::result( $sampling->run( (int) ( $args['preview'] ?? 0 ), (string) ( $args['digest'] ?? '' ), (int) ( $args['ceiling'] ?? 0 ) ) ) : self::unconfirmed(),
			'brand-samples' => self::read( $sampling->samples( (int) ( $args['page'] ?? 1 ) ), 'samples' ),
			'brand-sample-forget' => $confirm ? self::result( $sampling->forget( (int) ( $args['sample'] ?? 0 ) ) ) : self::unconfirmed(),
			'brand-samples-clear' => $confirm ? self::result( $sampling->clear() ) : self::unconfirmed(),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The change of the module switch and of the guide: the module switch first (when it is given), then the guide, each as one change on the revision the caller saw; the second one carries the revision the first one made.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 * @param int                  $revision   The revision of the settings the caller saw.
	 */
	private static function configure( Management $management, array $args, int $revision ): Outcome {
		$enabled = self::flag( $args, 'enabled' );
		$on      = self::flag( $args, 'llms_enabled' );
		$title   = array_key_exists( 'title', $args ) ? $args['title'] : null;
		$summary = array_key_exists( 'summary', $args ) ? $args['summary'] : null;
		$groups  = self::listed( $args, 'groups' );
		$guide   = null !== $on || null !== $title || null !== $summary || null !== $groups;

		if ( null === $enabled && ! $guide ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'enabled', 'invalid', 'This field was refused.' ) ) );
		}

		if ( null !== $enabled ) {
			$first = $management->set_enabled( $enabled, $revision );

			if ( ! $first->ok() && Result::NOTHING !== $first->code ) {
				return self::result( $first );
			}

			$revision = $first->revision > 0 ? $first->revision : $revision;

			if ( ! $guide ) {
				return self::result( $first );
			}
		}

		return self::result( $management->set_llms( $on, $title, $summary, $groups, $revision ) );
	}

	/**
	 * A read: the data under its name, or a refusal when the caller may not look.
	 *
	 * @param array<string, mixed>|null $data The data, null when the caller may not look or it cannot be read.
	 * @param string                    $name The name the data is returned under.
	 */
	private static function read( ?array $data, string $name ): Outcome {
		return null === $data ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( $name => $data ) );
	}

	/**
	 * A boolean argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function flag( array $args, string $name ): ?bool {
		return array_key_exists( $name, $args ) && is_bool( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * A whole number argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function whole( array $args, string $name ): ?int {
		return array_key_exists( $name, $args ) && is_int( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * A list argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 * @return array<array-key, mixed>|null
	 */
	private static function listed( array $args, string $name ): ?array {
		return array_key_exists( $name, $args ) && is_array( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * The refusal of a call that needs the explicit confirmation and was not given it.
	 */
	private static function unconfirmed(): Outcome {
		return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) );
	}

	/**
	 * The outcome of a call: counters and fixed words, never a key, a request or a message of the provider.
	 *
	 * @param Result $result What the facade answered.
	 */
	private static function result( Result $result ): Outcome {
		$data   = array( 'revision' => $result->revision ) + $result->data;
		$reason = '' !== $result->detail ? $result->detail : $result->code;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		return match ( $result->code ) {
			Result::OK => Outcome::done( $data, 1 ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::INVALID => self::invalid( $result->detail ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Result::BLOCKED, Result::LOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $reason ),
			Result::DISABLED, Result::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $reason ),
			Result::BUDGET, Result::CONSENT => Outcome::refused( Outcome::BLOCKED, array(), false, $reason ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $reason ),
		};
	}

	/**
	 * The refusal of an input: the name of the field when the detail names one, a fixed word otherwise.
	 *
	 * @param string $detail The detail word of the answer.
	 */
	private static function invalid( string $detail ): Outcome {
		$field = match ( $detail ) {
			'text' => 'title',
			'groups' => 'groups',
			'brands' => 'brands',
			'prompts' => 'prompts',
			'sampling' => 'max_tokens',
			'prompt' => 'prompt',
			'nothing' => 'enabled',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
