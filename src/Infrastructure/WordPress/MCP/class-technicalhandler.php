<?php
/**
 * The tools of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Technical\Management;
use MagneroSEO\Infrastructure\WordPress\Technical\Result;

/**
 * Delegates to the one service of the technical module (Management), which carries its own authorization (the SETTINGS permission for the site settings, an administrator for the verification
 * codes, the WordPress right on the object with the CONTENT permission for the directives of a post or a term, asked first and for a dry run too), the strict validation of the whole input before
 * anything is written and the revision of the stored document: a change over another revision is refused as stale and nothing is written, and the settings are written by compare-and-swap. This
 * handler adds no rule of its own: it maps the tools to the calls and the answers of the service to Outcomes.
 *
 * Bound by tool name: "technical-settings-get", "technical-settings-update", "technical-post-robots-get", "technical-post-robots-update", "technical-term-robots-get" and
 * "technical-term-robots-update" (see TechnicalSpec). A read and a dry run write nothing. A stale answer carries no data: the caller reads again for its new revision.
 */
final class TechnicalHandler implements Handler {

	/**
	 * The groups of an update of the settings that the input carries.
	 */
	private const GROUPS = array( 'enabled', 'robots', 'pagination', 'media', 'attachments', 'verification', 'feed', 'links' );

	/**
	 * Creates the handler.
	 *
	 * @param Management $management The service of the technical module.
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
			'technical-settings-get' => $this->settings_get(),
			'technical-settings-update' => self::write( $this->management->update( array_intersect_key( $args, array_flip( self::GROUPS ) ), (string) $args['expected_revision'], $dry ), $dry ),
			'technical-post-robots-get' => self::read( $this->management->object_robots( 'post', (int) $args['post_id'] ) ),
			'technical-post-robots-update' => self::write( $this->management->update_object_robots( 'post', (int) $args['post_id'], (array) $args['fields'], (string) $args['expected_revision'], $dry ), $dry ),
			'technical-term-robots-get' => self::read( $this->management->object_robots( 'term', (int) $args['term_id'] ) ),
			'technical-term-robots-update' => self::write( $this->management->update_object_robots( 'term', (int) $args['term_id'], (array) $args['fields'], (string) $args['expected_revision'], $dry ), $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * Reads the settings with the words and limits of every choice.
	 */
	private function settings_get(): Outcome {
		$snapshot = $this->management->snapshot();

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'technical' => $snapshot + array( 'catalog' => Management::catalog() ) ) );
	}

	/**
	 * The outcome of a read.
	 *
	 * @param Result $result What the service answered.
	 */
	private static function read( Result $result ): Outcome {
		return Result::OK === $result->code ? Outcome::read( array( 'technical' => array( 'revision' => $result->revision ) + $result->data ) ) : self::refusal( $result );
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
