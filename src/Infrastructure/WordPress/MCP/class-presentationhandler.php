<?php
/**
 * The tools of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Presentation\Management;
use MagneroSEO\Infrastructure\WordPress\Presentation\Result;

/**
 * Delegates to the one service of the public SEO projection (Management), which carries its own authorization (the REPORTS permission for the status, the SETTINGS permission for the switches and for the
 * projection of an address, the WordPress right on the object with the CONTENT permission for a post or a term, asked first), the strict validation of the whole input before anything is written and the
 * revision of the stored document: a change over another revision is refused as stale and nothing is written, and the switches are written by compare-and-swap. This handler adds no rule of its own: it maps
 * the tools to the calls and the answers of the service to Outcomes.
 *
 * Bound by tool name: "presentation-status", "presentation-settings-get", "presentation-settings-update", "presentation-url-get", "presentation-post-preview" and "presentation-term-preview" (see
 * PresentationSpec). Every tool but the update is a read, and a read and a dry run write nothing; none of them requests an address, renders a page or schedules anything. A stale answer carries no data:
 * the caller reads again for its new revision. A projection that could not be made is not a failure of the call: it is a read that says so, with the exact reason (an authorized caller may know why).
 */
final class PresentationHandler implements Handler {

	/**
	 * The switches an update of the settings may carry.
	 */
	private const SWITCHES = array( 'enabled', 'rest', 'preview', 'blocks' );

	/**
	 * Creates the handler.
	 *
	 * @param Management $management The service of the public SEO projection.
	 */
	public function __construct( private readonly Management $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'presentation-status' => $this->status(),
			'presentation-settings-get' => $this->settings_get(),
			'presentation-settings-update' => self::write( $this->management->update( array_intersect_key( $args, array_flip( self::SWITCHES ) ), (string) $args['expected_revision'], $dry ), $dry ),
			'presentation-url-get' => self::read( $this->management->project_url( (string) $args['url'] ) ),
			'presentation-post-preview' => self::read( $this->management->preview_post( (int) $args['post_id'] ) ),
			'presentation-term-preview' => self::read( $this->management->preview_term( (int) $args['term_id'], (string) $args['taxonomy'] ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * Reads what the projection is on this site.
	 */
	private function status(): Outcome {
		$status = $this->management->status();

		return null === $status ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'presentation' => $status ) );
	}

	/**
	 * Reads the switches with their revision.
	 */
	private function settings_get(): Outcome {
		$snapshot = $this->management->snapshot();

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'presentation' => $snapshot ) );
	}

	/**
	 * The outcome of a read of a projection.
	 *
	 * @param Result $result What the service answered.
	 */
	private static function read( Result $result ): Outcome {
		return Result::OK === $result->code ? Outcome::read( array( 'presentation' => $result->data ) ) : self::refusal( $result );
	}

	/**
	 * The outcome of a write, or of a dry run of one.
	 *
	 * @param Result $result What the service answered.
	 * @param bool   $dry    Whether the call is a dry run.
	 */
	private static function write( Result $result, bool $dry ): Outcome {
		if ( Result::OK === $result->code || Result::UNCHANGED === $result->code ) {
			$data = array( 'revision' => $result->revision ) + $result->data;

			if ( $dry ) {
				return Outcome::preview( array( 'dry_run' => true ) + $data );
			}

			return Result::UNCHANGED === $result->code ? Outcome::done( array( 'unchanged' => true ) + $data, 0 ) : Outcome::done( $data );
		}

		return self::refusal( $result );
	}

	/**
	 * The refusal of the service as an Outcome. Only a write that reached the service and did not end well is "attempted".
	 *
	 * @param Result $result What the service answered.
	 */
	private static function refusal( Result $result ): Outcome {
		$issues = array_values( array_filter( $result->issues, static fn ( mixed $issue ): bool => $issue instanceof Issue ) );

		return match ( $result->code ) {
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => Outcome::refused( Outcome::INVALID, $issues ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true, 'stale' ),
			Result::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, 'document_unreadable' ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}
}
