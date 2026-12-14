<?php
/**
 * What the sidebar of the block editor reads of a post, and the staged save of what it changed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use MagneroSEO\Domain\Editor\Limits;
use MagneroSEO\Domain\Editor\Outcome;
use MagneroSEO\Domain\Editor\SaveRequest;
use MagneroSEO\Domain\Issue;
use Throwable;
use WP_Post;

/**
 * The one service behind the two calls of the sidebar, built over the doors the product already has (the SEO document repository, the advanced schema service, the technical module's
 * service for the robots directives, the analysis factory) and adding no rule, no storage and no right of its own.
 *
 * The method read() answers everything the four tabs show, as one answer made of independent parts ("meta", "robots", "schema", "focus", "analysis", "social"), each with a state of its own (ok, forbidden, blocked,
 * unavailable, not_found, module_off) so that one part that cannot be shown never hides another, plus the facts of the site and of the post the preview is made from. It only reads: no
 * default is stored, nothing is scheduled, nothing is requested over the network, and no analysis is run.
 *
 * save(): the staged save of the parts a request names (see SaveRequest), in two stages.
 *  1. Every requested part is JUDGED first (rights, then the whole input against the rules of the domain; a schema change as a dry run of the service). If any part is refused, NOTHING is
 *     written, whichever part it is, and every refusal is answered with its issues.
 *  2. The parts are written one after the other, in a fixed order (the SEO fields, then the schema entries, then the keyphrases), each through its own door, each with its own outcome. The parts
 *     are written by three different services and are not one transaction: one part can be saved while another is a conflict, and the answer says exactly that. An exception inside a part is that
 *     part's FAILED (no message is kept) and does not stop the next. A part that was not requested is not touched.
 * After the writes the answer carries a fresh read, so the sidebar shows what is stored now (for a part it saved, what it saved; for a conflict, what the other writer stored).
 */
final class EditorService {

	/**
	 * The version of the shape of the answers (the sidebar refuses a shape it does not know).
	 */
	public const VERSION = 1;

	/**
	 * Creates the service.
	 *
	 * @param MetaPart   $meta   The SEO document (the base fields and the robots directives).
	 * @param SchemaPart $schema The schema entries.
	 * @param FocusPart  $focus  The keyphrases and the stored analysis.
	 * @param SocialPart $social The social images the policy chooses.
	 * @param PageFacts  $facts  The facts of the site and the post.
	 */
	public function __construct(
		private readonly MetaPart $meta,
		private readonly SchemaPart $schema,
		private readonly FocusPart $focus,
		private readonly SocialPart $social,
		private readonly PageFacts $facts,
	) {
	}

	/**
	 * Everything the tabs show of a post.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, mixed>
	 */
	public function read( WP_Post $post ): array {
		$id    = (int) $post->ID;
		$meta  = $this->meta->read( $id );
		$focus = $this->focus->read( $post );
		$facts = $this->facts->read( $post );

		return array(
			'version' => self::VERSION,
			'post'    => array(
				'id'   => $id,
				'type' => (string) $post->post_type,
			),
			'parts'   => array(
				'meta'     => $meta['meta'],
				'robots'   => $meta['robots'],
				'schema'   => $this->schema->read( $id ),
				'focus'    => $focus['focus'],
				'analysis' => $focus['analysis'],
				// The social images are read from the stored document: when it cannot be read, no image is claimed.
				'social'   => 'ok' === ( $meta['meta']['state'] ?? '' ) ? $this->social->read( $post, $meta['document'] ) : array( 'state' => Outcome::UNAVAILABLE ),
			),
			'site'    => $facts['site'],
			'page'    => $facts['page'],
			'modules' => $facts['modules'],
		);
	}

	/**
	 * The other pages that use the keyphrase of the post, as the person may see them (an explicit, separate read).
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, mixed>
	 */
	public function reuse( WP_Post $post ): array {
		return array(
			'version' => self::VERSION,
			'post'    => array(
				'id'   => (int) $post->ID,
				'type' => (string) $post->post_type,
			),
			'reuse'   => $this->focus->reuse( (int) $post->ID ),
		);
	}

	/**
	 * Saves the parts a request names: every part is judged first, then written one by one with an outcome of its own.
	 *
	 * @param WP_Post     $post    The post.
	 * @param SaveRequest $request The request, already read strictly.
	 * @return array<string, mixed> "refused" (true when the first stage refused a part), "parts" (the refusals by part), "outcomes" (the outcome of each written part) and "state" (a fresh read, null when refused).
	 */
	public function save( WP_Post $post, SaveRequest $request ): array {
		$id      = (int) $post->ID;
		$refused = array();

		if ( null !== $request->meta ) {
			$this->refuse( $refused, Limits::PART_META, $this->meta->check( $id, $request->meta['fields'] ) );
		}

		if ( null !== $request->schema ) {
			$this->refuse( $refused, Limits::PART_SCHEMA, $this->schema->check( $id, $request->schema ) );
		}

		if ( null !== $request->focus ) {
			$this->refuse( $refused, Limits::PART_FOCUS, $this->focus->check( $post, $request->focus ) );
		}

		// First stage over: one refused part refuses the request, and nothing has been written.
		if ( array() !== $refused ) {
			return array(
				'refused'  => true,
				'parts'    => $refused,
				'outcomes' => array(),
				'state'    => null,
			);
		}

		$outcomes = array();

		if ( null !== $request->meta ) {
			$meta = $request->meta;

			$outcomes[ Limits::PART_META ] = $this->attempt( fn (): array => $this->meta->write( $id, $meta['token'], $meta['fields'] ) );
		}

		if ( null !== $request->schema ) {
			$schema = $request->schema;

			$outcomes[ Limits::PART_SCHEMA ] = $this->attempt( fn (): array => $this->schema->write( $id, $schema ) );
		}

		if ( null !== $request->focus ) {
			$focus = $request->focus;

			$outcomes[ Limits::PART_FOCUS ] = $this->attempt( fn (): array => $this->focus->write( $post, $focus ) );
		}

		return array(
			'refused'  => false,
			'parts'    => array(),
			'outcomes' => $outcomes,
			'state'    => $this->read( $post ),
		);
	}

	/**
	 * Adds the judgement of a part to the refusals when it did not let the request go on.
	 *
	 * @param array<string, array<string, mixed>> $refused The refusals so far; this call adds to it.
	 * @param string                              $part    One of the parts.
	 * @param array<string, mixed>                $checked What the part answered ("outcome": a word, empty when the part may go on; "issues": a list of Issue).
	 *
	 * @phpstan-param array{outcome: string, issues: list<Issue>} $checked
	 */
	private function refuse( array &$refused, string $part, array $checked ): void {
		if ( '' === $checked['outcome'] ) {
			return;
		}

		$refused[ $part ] = array(
			'outcome' => $checked['outcome'],
			'issues'  => array_map( static fn ( Issue $issue ): array => $issue->to_array(), $checked['issues'] ),
		);
	}

	/**
	 * Runs the write of one part, so that an exception inside it is that part's own failure: no message of it is kept, nothing is retried and the next part is still attempted.
	 *
	 * @param callable $write Writes the part and answers its outcome.
	 * @return array<string, mixed>
	 */
	private function attempt( callable $write ): array {
		try {
			$answer = $write();

			return is_array( $answer ) ? $answer : array(
				'outcome' => Outcome::FAILED,
				'note'    => 'no_answer',
			);
		} catch ( Throwable ) {
			return array(
				'outcome' => Outcome::FAILED,
				'note'    => 'exception',
			);
		}
	}
}
