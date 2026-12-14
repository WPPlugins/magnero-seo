<?php
/**
 * The tools of the advanced schema: typed entries of a post and the template library.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;

/**
 * Delegates to the services of the advanced schema (PostManagement, TemplateManagement and PropagationManagement of Management), which carry their own authorization (the
 * WordPress right on the post with the CONTENT permission, and the SETTINGS permission for the templates), the strict domain validation of every entry and
 * the real revision of the document: a change is made from a fresh read, only when the caller's revision is the stored one, and written by compare-and-swap,
 * so a stale revision is refused atomically and a newer document is never overwritten. This handler adds no rule of its own: it maps the tools to the
 * calls and the answers of the services to Outcomes.
 *
 * Bound by tool name: "schema-types-list", "schema-post-get", "schema-diagnostics", "schema-post-preview", "schema-post-patch", "schema-post-delete",
 * "schema-templates-list", "schema-template-preview", "schema-template-create", "schema-template-update", "schema-template-delete",
 * "schema-template-entry-save", "schema-template-entry-delete", "schema-propagation-status", "schema-propagation-cancel" and "schema-propagation-resume" (see
 * SchemaSpec). A dry run and a preview write nothing. A stale answer carries no data: the caller reads the document again for its new revision. The three tools
 * of the propagation (the work that carries a change of the schema output to the sitemap dates) are answered by the third service (PropagationManagement); a site
 * that was built without it answers them as unavailable.
 */
final class SchemaHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Management $management The services of the advanced schema.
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
			'schema-types-list' => Outcome::read( array( 'schema' => Management::catalog() ) ),
			'schema-post-get' => $this->post_get( (int) $args['post_id'] ),
			'schema-diagnostics' => self::read( $this->management->posts->diagnostics( (int) $args['post_id'] ) ),
			'schema-post-preview' => $this->post_preview( $args ),
			'schema-post-patch' => $this->post_patch( $args, $dry ),
			'schema-post-delete' => self::write( $this->management->posts->delete( (int) $args['post_id'], array_values( (array) $args['entry_ids'] ), (string) $args['expected_revision'] ) ),
			'schema-templates-list' => $this->templates_list(),
			'schema-template-preview' => self::read( $this->management->templates->preview( (string) $args['template_id'], (int) $args['post_id'] ) ),
			'schema-template-create' => self::write( $this->management->templates->create( self::settings( $args ), (string) $args['expected_revision'], $dry, self::sample( $args ) ), $dry ),
			'schema-template-update' => self::write( $this->management->templates->update( (string) $args['template_id'], self::settings( $args ), (string) $args['expected_revision'], $dry, self::sample( $args ) ), $dry ),
			'schema-template-delete' => self::write( $this->management->templates->delete( (string) $args['template_id'], (string) $args['expected_revision'] ) ),
			'schema-template-entry-save' => self::write( $this->management->templates->save_entry( (string) $args['template_id'], (array) $args['entry'], (string) $args['expected_revision'], $dry, self::sample( $args ) ), $dry ),
			'schema-template-entry-delete' => self::write( $this->management->templates->delete_entry( (string) $args['template_id'], (string) $args['entry_id'], (string) $args['expected_revision'] ) ),
			'schema-propagation-status' => null === $this->management->propagation ? Outcome::refused( Outcome::UNAVAILABLE ) : self::read( $this->management->propagation->status() ),
			'schema-propagation-cancel' => null === $this->management->propagation ? Outcome::refused( Outcome::UNAVAILABLE ) : self::write( $this->management->propagation->cancel( (string) $args['task_id'] ) ),
			'schema-propagation-resume' => null === $this->management->propagation ? Outcome::refused( Outcome::UNAVAILABLE ) : self::write( $this->management->propagation->resume( (string) ( $args['task_id'] ?? '' ) ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * Reads the stored entries of a post.
	 *
	 * @param int $post_id The post ID.
	 */
	private function post_get( int $post_id ): Outcome {
		$snapshot = $this->management->posts->snapshot( $post_id );

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'schema' => $snapshot ) );
	}

	/**
	 * Previews a change of the entries of a post, or the stored state when no change is given.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function post_preview( array $args ): Outcome {
		$post_id = (int) $args['post_id'];
		$changes = self::changes( $args );

		return array() === $changes ? self::read( $this->management->posts->diagnostics( $post_id ) ) : self::read( $this->management->posts->preview( $post_id, $changes ) );
	}

	/**
	 * Makes a change of the entries of a post, or checks and previews it with dry_run.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function post_patch( array $args, bool $dry ): Outcome {
		$changes = self::changes( $args );

		if ( array() === $changes ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'remove', 'required', 'Give at least one of remove, upsert, add and templates.' ) ) );
		}

		return self::write( $this->management->posts->apply( (int) $args['post_id'], $changes, (string) $args['expected_revision'], $dry ), $dry );
	}

	/**
	 * Lists the templates.
	 */
	private function templates_list(): Outcome {
		$snapshot = $this->management->templates->snapshot();

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'templates' => $snapshot ) );
	}

	/**
	 * The operations of a change that the input carries.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return array<string, mixed>
	 */
	private static function changes( array $args ): array {
		return array_intersect_key( $args, array_flip( array( 'remove', 'upsert', 'add', 'templates' ) ) );
	}

	/**
	 * The settings of a template that the input carries.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return array<string, mixed>
	 */
	private static function settings( array $args ): array {
		return array_intersect_key( $args, array_flip( array( 'name', 'enabled', 'priority', 'conditions', 'rule' ) ) );
	}

	/**
	 * The post a dry run is previewed against, 0 for none.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private static function sample( array $args ): int {
		return isset( $args['preview_post_id'] ) ? (int) $args['preview_post_id'] : 0;
	}

	/**
	 * The outcome of a read or a preview: the data of the service, or its refusal.
	 *
	 * @param Result $result What the service answered.
	 */
	private static function read( Result $result ): Outcome {
		return Result::OK === $result->code ? Outcome::read( array( 'schema' => $result->data ) ) : self::refusal( $result );
	}

	/**
	 * The outcome of a write, or of a dry run of one.
	 *
	 * @param Result $result What the service answered.
	 * @param bool   $dry    Whether the call is a dry run.
	 */
	private static function write( Result $result, bool $dry = false ): Outcome {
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
	 * The refusal of a service as an Outcome. Only a write that reached the service and did not end well is "attempted".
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
			Result::OVER_CAPACITY => Outcome::refused( Outcome::INVALID, array( new Issue( '', 'over_capacity', 'The change would take the document over its limits (16 entries and 64 KiB per post, 100 templates and 256 KiB, 8 entries per template). Nothing was cut and nothing was written.' ) ) ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}
}
