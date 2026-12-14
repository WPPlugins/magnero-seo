<?php
/**
 * Proves, right before an approved suggestion is first written, that what the draft was made from is still what is there.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\Content;
use MagneroSEO\Domain\AI\ContentSource;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Prompts;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\Portability\{Canon, Code, Item, Operation};
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\AI\ContentReader;
use MagneroSEO\Infrastructure\WordPress\AI\Store;

/**
 * The facade asks this question when a draft is approved, and the writer of the suggestion asks it again right before the FIRST write of the operation (the claim and the preview happen in between, and what a person may do
 * and what a page holds can change meanwhile): is the AI still switched on, are the model and the prompts the ones the draft was made with, and is the object still eligible for that person, with the very content (the
 * digest of the title, the excerpt, the stored SEO title and description and the text of the body) that the draft was made from? The answer is the empty text when everything is as it was, else a fixed word: "settings" (the
 * settings cannot be read), "disabled", "images" (an alternative text while the choice of the images is off), "content", "model", "prompt" or "expired". Retention is checked even for an APPLYING draft, which remains visible for reconciliation.
 *
 * It is NOT asked when an operation that was already confirmed is taken up again after a crash: the write may be the very reason the content differs, and that case is judged from the journal of the operation, never from
 * the content of the object (see PortabilityApplier).
 *
 * It reads through the same reader of the content and the same store of the settings as the facade does, so it can say nothing the facade could not: the right of the person on the object, the status of the post and the type
 * that was chosen are asked by the reader.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class AiBasis {

	/**
	 * Creates the check.
	 *
	 * @param ContentSource $content  The reader of the content that may be sent.
	 * @param Store         $settings The store of the settings.
	 * @param Clock         $clock    The current time at the first write.
	 *
	 * @phpstan-param Store<Settings> $settings
	 */
	public function __construct(
		private readonly ContentSource $content,
		private readonly Store $settings,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Why a draft is no longer what it was made from for this person, as a fixed word, or the empty text when it still is.
	 *
	 * @param array $draft The draft.
	 * @param int   $user  The person who approves it.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function stale( array $draft, int $user ): string {
		return $this->evaluate( $draft, $user, array(), array() );
	}

	/**
	 * Checks a dependent draft using only earlier durable writes of its already-bound operation.
	 *
	 * @param array     $draft The reviewed draft.
	 * @param int       $user Current actor.
	 * @param Operation $operation Fresh bound operation from the write guard.
	 * @param Item      $current Claimed item being written.
	 * @param AiPlanner $planner Fresh target readback.
	 * @phpstan-param Draft $draft
	 */
	public function stale_after( array $draft, int $user, Operation $operation, Item $current, AiPlanner $planner ): string {
		$held = $operation->item( $current->index );
		if ( Operation::KIND_AI !== $operation->kind || Operation::APPLYING !== $operation->status || $operation->actor !== $user || null === $held || ! Canon::same( $held->to_array(), $current->to_array() ) ) {
			return 'content';
		}
		$before = array();
		$after  = array();
		$alt    = Kind::needs_image( $draft['kind'] );
		foreach ( $operation->items as $prior ) {
			if ( $prior->index >= $current->index || $prior->object_type !== $current->object_type || $prior->object_id !== $current->object_id ) {
				continue;
			}
			$unchanged = Item::SKIPPED === $prior->state && Code::ALREADY_CURRENT === $prior->code && AiPlanner::unchanged( $prior );
			// An earlier change of the alternative text of this very object is a conflict, never a baseline: the image freshness of a later row is not adapted to it.
			if ( Item::TARGET_ALT === $prior->target && ! $unchanged ) {
				return 'content';
			}
			if ( ( Item::APPLIED !== $prior->state && ! $unchanged ) || Item::UNDO_NONE !== $prior->undo || 'holds' !== $planner->readback( $prior ) ) {
				return 'content';
			}
			if ( $unchanged || Item::TARGET_SEO !== $prior->target ) {
				continue;
			}
			foreach ( $prior->fields as $field ) {
				if ( ! in_array( $field->field, array( 'title', 'description' ), true ) || array_key_exists( $field->field, $before ) || ( null !== $field->before && ! is_string( $field->before ) ) || ! is_string( $field->after ) ) {
					return 'content';
				}
				$before[ $field->field ] = $field->before;
				$after[ $field->field ]  = $field->after;
			}
		}
		// An attachment is never rebuilt from earlier SEO writes: its image, source and alternative text are read fresh or the draft is stale.
		if ( $alt && array() !== $before ) {
			return 'content';
		}
		return $this->evaluate( $draft, $user, $before, $after );
	}

	/**
	 * Reads every live input before comparing the original digest.
	 *
	 * @param array                      $draft Reviewed draft.
	 * @param int                        $user Current actor.
	 * @param array<string, string|null> $before Proven earlier journal-before values.
	 * @param array<string, string>      $after Proven journal-after values, checked again against the live content read.
	 * @phpstan-param Draft $draft
	 */
	private function evaluate( array $draft, int $user, array $before, array $after ): string {
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return 'settings';
		}

		if ( true !== $settings->enabled() ) {
			return 'disabled';
		}

		if ( $draft['at'] <= $this->clock->now() - $settings->days() * 86400 ) {
			return 'expired';
		}

		// A first write of an alternative text is a use of the images: it needs the choice of the images that is in the settings NOW (the reader refuses it too, but nothing of the attachment is read for it). The take-back of an
		// already applied text never asks this question: it is the rollback of the journal, with no provider and no choice involved.
		if ( Kind::needs_image( $draft['kind'] ) && ! $settings->images_enabled() ) {
			return 'images';
		}

		$content = $this->content->read( $draft['kind'], $draft['oid'], $settings, $user );
		if ( $content instanceof Content && array() !== $before ) {
			$content = Kind::needs_image( $content->kind ) ? null : ContentReader::before( $content, $before, $after );
		}

		if ( ! $content instanceof Content || ! hash_equals( $draft['basis']['content'], $content->digest() ) ) {
			return 'content';
		}

		if ( $draft['basis']['model'] !== $settings->model() ) {
			return 'model';
		}

		return Prompts::version( $draft['kind'] ) === $draft['basis']['prompt'] ? '' : 'prompt';
	}
}
