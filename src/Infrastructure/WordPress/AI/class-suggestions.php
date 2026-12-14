<?php
/**
 * The facade of the suggestions: preview, consent and run, batches, drafts, approval and rejection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Domain\AI\ApplyResult;
use MagneroSEO\Domain\AI\Approval;
use MagneroSEO\Domain\AI\Content;
use MagneroSEO\Domain\AI\ContentSource;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\Estimate;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Ledger;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Outcome;
use MagneroSEO\Domain\AI\PreparedApplier;
use MagneroSEO\Domain\AI\PreviewImage;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\AI\Shape;
use MagneroSEO\Domain\AI\Suggestion;
use MagneroSEO\Domain\AI\SuggestionRequest;
use MagneroSEO\Domain\AI\SuggestionRequests;
use MagneroSEO\Domain\AI\Validator;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Everything a person does with a suggestion goes through this class, in the order the product promises, and every step asks the permission closure of the code that composes the plugin (the right to use the AI; on top of it
 * the right of the person on the very object is asked by the content reader and by the applier, and no tool or screen can widen it):
 *
 *  1. preview(): reads the stored object under the protections of ContentReader (a draft, a private, a protected or an unchosen post is never read), makes the exact payload (both request bodies) and records a PREVIEW that holds
 *     only digests, the worst-case ceiling of the tokens and an expiry. Nothing leaves the site, nothing is counted at the provider and nothing is spent. The answer shows the exact text that would be sent.
 *  2. run(): the person hands back the digest and the ceiling they were shown. The payload is made again from the stored object NOW; only a payload with the same digest and the same ceiling is sent (a changed page, model,
 *     ceiling or prompt is STALE and nothing is sent). The preview is then SPENT (compare-and-swap, so two requests cannot pay for one consent) and the gateway makes the one call: the worst case is held in the ledger first,
 *     the provider counts, the hold is lowered to the guarded estimate, the message is requested and the hold is ended by what is known. An answer is parsed by the validator: what it accepts becomes a DRAFT (pending,
 *     bound to what it was made from); what it does not is a fixed word ("invalid_text", "invalid_schema", ...) and the tokens stay spent. An unknown call (a timeout, an error without usage) is never repeated by itself.
 *  3. batch_preview(), batch_consent(), batch_run(): the same for several objects of one kind, with ONE digest over all the payloads and ONE ceiling over all of them to consent to, and a run that takes a few previews at a time
 *     and STOPS where the budget, the settings or the provider stop it. What was made before it stopped is kept; nothing is written because a batch ran.
 *  4. approve(): a SECOND consent, to the write of ONE draft into ONE object. The person hands back the digest of the draft they saw (Approval::digest()); the module is on; the draft has to be pending and still what it
 *     was made from (the content of the object, the model and the prompts); the draft is then CLAIMED (APPLYING, with the operation identifier that is the idempotency key of the write) by compare-and-swap BEFORE
 *     anything is written, and only then does the applier write it through the engine that owns that kind of write (the old value, the rights, the conflict check and the rollback are its), as the person who approved.
 *     Of two approvals only the one that holds the claim writes, and a rejection cannot take a draft that is being written. Without such an applier the answer is UNAVAILABLE, nothing is claimed and the draft stays
 *     pending: nothing is ever called applied that was not written. reject() says no; a draft is never published by itself.
 *     An answer of "nothing was written" gives the claim back; "applied" is recorded on the same operation; every other end (a failure, an unknown word) KEEPS the claim, because the write may have happened. A claim whose
 *     lease ran out is never resumed by itself: a person approves again, the facade asks again who is approving, the rights, the module, the settings, the model, the prompts and the digest, and the SAME operation is handed
 *     to the applier only when the applier says it is idempotent (Applier::is_idempotent()); otherwise nothing is sent and the answer is "needs_reconciliation".
 *  5. The retention is applied when a draft is READ, listed, approved or rejected and when a preview is shown, with the clock and the days of the settings as they are now, whether or not a preview swept the row (a
 *     draft that is being written is exempt); sweep() removes what is past its time on purpose, in one bounded write, for the person who manages the AI.
 *
 * The alternative text of an image (the only kind that sends an image) adds to this, and changes nothing of the text kinds:
 *  - The image kinds need the contract of images AND the choice of the images in the settings, checked before anything of the attachment is read; every request is made through SuggestionRequests, and the digest that is
 *    shown, stored and compared for them is the one of the request wrapped with the revision of the settings (consent_digest()), so a change of any setting never revives an old consent.
 *  - image() hands the exact prepared image of an open preview to the person who explicitly asks for it, as a transient PreviewImage; no other answer (the status, the lists, show(), the batch answers) holds a byte of an image.
 *  - run() needs the SHA-256 of that image (image_digest) and batch_consent() one such acknowledgment for EACH member, checked against the image prepared now; nothing is inferred from the text consent, and no byte is stored.
 *  - The gateway asks may_send() right before the count and right before the message: the person, the preview, the settings, the choice of the images and the request made fresh are judged again at that moment.
 *  - approve() of an image draft follows the choice of the images (a closed choice neither writes nor marks the draft stale); the take-back of an already applied text is the rollback of the journal and is not here.
 *
 * A model answer is DATA at every step: it is never executed, never followed as an instruction, never fetched as a link, and it never reaches an object except through an approved draft and the applier.
 *
 * @phpstan-import-type Preview from Drafts
 * @phpstan-import-type Batch from Drafts
 * @phpstan-import-type Draft from Drafts
 */
final class Suggestions {

	/**
	 * Creates the facade.
	 *
	 * @param Store         $settings    The store of the settings.
	 * @param Store         $drafts      The store of the previews, drafts and batches.
	 * @param Store         $ledger      The store of the ledger (read for the room that is left).
	 * @param ContentSource $content     The reader of the content that may be sent (ContentReader is the production one).
	 * @param Gateway       $gateway     The one door to the model.
	 * @param Applier       $applier     The door through which an approved suggestion is written.
	 * @param Context       $context     The time and the person.
	 * @param Closure       $can_suggest Returns whether the current person may use the AI suggestions; anything but true is no.
	 * @param Closure       $can_manage  Returns whether the current person manages the AI (sees the drafts of everybody); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Drafts> $drafts
	 * @phpstan-param Store<Ledger> $ledger
	 * @phpstan-param Closure(): bool $can_suggest
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $drafts,
		private readonly Store $ledger,
		private readonly ContentSource $content,
		private readonly Gateway $gateway,
		private readonly Applier $applier,
		private readonly Context $context,
		private readonly Closure $can_suggest,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * What a person who may use the suggestions needs to know before asking: whether a call can be made at all and why not, the model, the post types, what each kind needs, whether an approved one can be written, and the
	 * room that is left in the budget. Null when the caller may not use the suggestions.
	 *
	 * @return array<string, mixed>|null
	 */
	public function status(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];
		$ledger   = $this->ledger->read( true )['doc'];
		$kinds    = array();

		foreach ( Kind::all() as $kind ) {
			// An image kind can be asked for only when the build establishes the contract AND the settings (which have to be readable: an unreadable document fails closed) choose the images.
			$reason = '';

			if ( Kind::needs_image( $kind ) ) {
				$reason = ! Contract::images() ? 'image_unverified' : ( null !== $settings && $settings->images_enabled() ? '' : 'images_disabled' );
			}

			$kinds[] = array(
				'kind'      => $kind,
				'askable'   => '' === $reason,
				'reason'    => $reason,
				'writable'  => $this->applier->can_apply( $kind ),
				'resumable' => $this->applier->is_idempotent( $kind ),
			);
		}

		$room = array(
			'day'   => 0,
			'month' => 0,
		);

		if ( null !== $settings && null !== $ledger ) {
			$base = $ledger->expired( $now );

			$room['day']   = max( 0, $settings->day_cap() - $base->window( Ledger::day_key( $now ) )['used'] );
			$room['month'] = max( 0, $settings->month_cap() - $base->window( Ledger::month_key( $now ) )['used'] );
		}

		return array(
			'ready'   => null !== $settings && '' === $settings->blocker(),
			'blocker' => null === $settings ? 'settings_unreadable' : $settings->blocker(),
			'model'   => null === $settings ? '' : $settings->model(),
			'types'   => null === $settings ? array() : $settings->types(),
			'kinds'   => $kinds,
			'images'  => array(
				'enabled'   => null !== $settings && $settings->images_enabled(),
				'available' => Contract::images(),
			),
			'room'    => $room,
			'unit'    => 'tokens',
		);
	}

	/**
	 * Makes the preview of a suggestion of one kind for one object: the exact payload and the worst-case cost, recorded for a short time. Nothing is sent and nothing is spent.
	 *
	 * @param string $kind      The kind.
	 * @param int    $object_id The post.
	 */
	public function preview( string $kind, int $object_id ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user     = $this->context->user();
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( '' !== $settings->blocker() ) {
			return new Result( Result::DISABLED, $settings->blocker() );
		}

		$made = $this->request( $kind, $object_id, $settings, $user );

		if ( $made instanceof Result ) {
			return $made;
		}

		$content = $made->content();
		$digest  = self::consent_digest( $made, $settings );
		$id      = 0;
		$word    = '';
		$done    = $this->drafts->update(
			static function ( Drafts $found ) use ( $made, $content, $digest, $settings, $user, $now, &$id, &$word ): ?Drafts {
				$add = $found->swept( $now, $settings->days() )->with_preview( $user, $content->kind, $content->object_type, $content->object_id, $digest, $content->digest(), $made->ceiling(), $now );

				if ( is_string( $add ) ) {
					$id   = 0;
					$word = $add;

					return null;
				}

				$id   = $add['id'];
				$word = '';

				return $add['doc'];
			}
		);

		if ( Store::APPLIED !== $done['status'] || $id < 1 || null === $done['doc'] ) {
			return '' !== $word ? new Result( Result::FAILED, $word ) : new Result( Result::FAILED, 'drafts_' . $done['status'] );
		}

		return new Result(
			Result::OK,
			'',
			$done['doc']->revision(),
			array(
				'preview'  => $id,
				'kind'     => $content->kind,
				'object'   => array(
					'type' => $content->object_type,
					'id'   => $content->object_id,
				),
				'digest'   => $digest,
				'ceiling'  => $made->ceiling(),
				'expires'  => $now + Limits::PREVIEW_TTL,
				'payload'  => $made->readable(),
				'estimate' => self::estimate( $made, $settings ),
				'cut'      => $content->cut,
				'words'    => self::words( $content->kind ),
			)
		);
	}

	/**
	 * Sends a previewed payload: the person consents to the digest and the ceiling they were shown. A changed page, model, ceiling or prompt, an expired or spent preview, or other numbers than the ones that were shown,
	 * send nothing. One consent pays for one call.
	 *
	 * The alternative text of an image needs one more explicit act: the SHA-256 of the actual prepared image the person looked at (see image()), as $image_digest. It is an acknowledgment of the selected pixels, not
	 * proof of what a person physically saw, and it is never inferred from the consent to the text, the digest or a switch. A text kind keeps the old three-argument contract and refuses a stray $image_digest.
	 *
	 * @param int         $preview      The preview.
	 * @param string      $digest       The digest the person was shown.
	 * @param int         $ceiling      The worst-case tokens the person was shown.
	 * @param string|null $image_digest The SHA-256 of the prepared image of an alternative text, null for a text kind.
	 */
	public function run( int $preview, string $digest, int $ceiling, ?string $image_digest = null ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->execute( $preview, $this->context->user(), $digest, $ceiling, $image_digest );
	}

	/**
	 * Records a generation job and returns only its bounded review summary.
	 *
	 * @param string $kind The kind of suggestion.
	 * @param array  $ids  The posts to preview.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function batch_prepare( string $kind, array $ids ): Result {
		return $this->batch_preview( $kind, $ids, false );
	}

	/**
	 * Makes the previews of one kind for several objects and the batch that holds them, with one digest over all the payloads and one ceiling over all of them. An object that cannot be read (not allowed, not public, not
	 * chosen, empty) is left out and named with its word; at least one has to remain. Nothing is sent and nothing is spent.
	 *
	 * @param string $kind             The kind.
	 * @param array  $ids              The posts (at most Limits::GENERATION_ITEMS, no repeat; whatever is not a whole number is left out and named "id", as callers may send anything).
	 * @param bool   $include_payloads Whether the legacy full payloads are returned.
	 *
	 * @phpstan-param list<mixed> $ids
	 */
	public function batch_preview( string $kind, array $ids, bool $include_payloads = true ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user     = $this->context->user();
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( '' !== $settings->blocker() ) {
			return new Result( Result::DISABLED, $settings->blocker() );
		}

		if ( ! array_is_list( $ids ) || array() === $ids || count( $ids ) > Limits::GENERATION_ITEMS || count( array_unique( $ids, SORT_REGULAR ) ) !== count( $ids ) ) {
			return new Result( Result::INVALID, 'ids' );
		}

		// The legacy full payloads are never returned for an image (the bodies carry the whole image as base64): the summary and the one-member pages are the way to read it.
		$include_payloads = $include_payloads && ! Kind::needs_image( $kind );
		// Only the metadata of a member is kept, never its request: a hundred image requests are not held in memory merely to journal their digests. Each request is dropped when the next one is read.
		$made     = array();
		$readable = array();
		$skipped  = array();

		foreach ( $ids as $id ) {
			$one = is_int( $id ) ? $this->request( $kind, $id, $settings, $user ) : new Result( Result::INVALID, 'id' );

			if ( $one instanceof Result ) {
				$skipped[] = array(
					'id'   => is_int( $id ) ? $id : 0,
					'word' => '' !== $one->detail ? $one->detail : $one->code,
				);

				continue;
			}

			$content = $one->content();
			$made[]  = array(
				'kind'    => $content->kind,
				'otype'   => $content->object_type,
				'oid'     => $content->object_id,
				'digest'  => self::consent_digest( $one, $settings ),
				'content' => $content->digest(),
				'ceiling' => $one->ceiling(),
				'bytes'   => $one->bytes(),
			);

			if ( $include_payloads ) {
				$readable[] = $one->readable();
			}

			unset( $one, $content );
		}

		if ( array() === $made ) {
			return new Result( Result::INVALID, 'no_items', 0, array( 'skipped' => $skipped ) );
		}

		$rows  = array();
		$total = 0;
		foreach ( $made as $member ) {
			$total += $member['ceiling'];
			$rows[] = array(
				'preview' => PHP_INT_MAX,
				'object'  => $member['oid'],
				'digest'  => $member['digest'],
				'ceiling' => $member['ceiling'],
				'bytes'   => $member['bytes'],
			);
		}
		$data = array(
			'batch'   => PHP_INT_MAX,
			'kind'    => $kind,
			'digest'  => str_repeat( 'f', 64 ),
			'ceiling' => $total,
			'expires' => PHP_INT_MAX,
			'items'   => $rows,
			'skipped' => $skipped,
		);
		if ( ! $include_payloads ) {
			$data['total']     = count( $made );
			$data['pages']     = count( $made );
			$data['read_tool'] = 'ai-batch-payloads';
			// Check with maximum-width stored IDs before CAS: an oversized answer must not leave a hidden job.
			$encoded = Canon::encode( array( 'revision' => PHP_INT_MAX ) + $data );
			if ( null === $encoded || strlen( $encoded ) > Limits::PREVIEW_SUMMARY_BYTES ) {
				return new Result( Result::BLOCKED, 'response_too_large' );
			}
		}

		$batch = 0;
		$items = array();
		$done  = $this->drafts->update(
			static function ( Drafts $found ) use ( $made, $settings, $user, $now, &$batch, &$items ): ?Drafts {
				$doc   = $found->swept( $now, $settings->days() );
				$added = array();

				foreach ( $made as $member ) {
					$add = $doc->with_preview( $user, $member['kind'], $member['otype'], $member['oid'], $member['digest'], $member['content'], $member['ceiling'], $now );

					if ( is_string( $add ) ) {
						return null;
					}

					$doc     = $add['doc'];
					$added[] = $add['id'];
				}

				$with = $doc->with_batch( $added, $now );

				if ( is_string( $with ) ) {
					return null;
				}

				$batch = $with['id'];
				$items = $added;

				return $with['doc'];
			}
		);

		if ( Store::APPLIED !== $done['status'] || $batch < 1 || null === $done['doc'] ) {
			return new Result( Result::FAILED, 'drafts_' . $done['status'] );
		}

		$row             = $done['doc']->batch( $batch );
		$data['batch']   = $batch;
		$data['digest']  = null === $row ? '' : $row['digest'];
		$data['expires'] = null === $row ? 0 : $row['ex'];
		foreach ( $items as $at => $item ) {
			$data['items'][ $at ]['preview'] = $item;
		}
		if ( $include_payloads ) {
			$data['payloads'] = $readable;
		}

		return new Result( Result::OK, '', $done['doc']->revision(), $data );
	}

	/**
	 * Reads one exact payload of an existing open job after revalidating every member.
	 * No preview, consent, provider call or storage write is performed.
	 *
	 * A job of the alternative text of images is revalidated by a bounded view instead: the stored identity, owner, kind, state, expiry, digest and ceiling of every member are checked, but only the member of the page is
	 * prepared fresh (rights, settings, image, alternative text, source) and compared with its row, and the answer says "freshness": "member". The whole selection is made fresh again, at its full native cost, only when the
	 * batch is consented to (batch_consent()) and at every send; nothing is skipped there and no image or cache is kept.
	 *
	 * @param int    $batch  The existing job.
	 * @param string $digest Its exact whole-job digest.
	 * @param int    $page   The one-based member to show.
	 */
	public function batch_payloads( int $batch, string $digest, int $page ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}
		if ( $page < 1 ) {
			return new Result( Result::INVALID, 'page' );
		}
		$user     = $this->context->user();
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];
		$doc      = $this->drafts->read( true )['doc'];
		if ( null === $settings || null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}
		$row = $doc->batch( $batch );
		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'batch' );
		}
		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}
		if ( $row['digest'] !== $digest ) {
			return new Result( Result::CONSENT, 'mismatch' );
		}
		if ( $row['cancelled'] || $row['ex'] <= $now ) {
			return new Result( Result::CONSENT, $row['cancelled'] ? 'cancelled' : 'expired' );
		}
		$total = count( $row['items'] );
		if ( $page > $total ) {
			return new Result( Result::INVALID, 'page' );
		}
		$images  = Kind::needs_image( $row['kind'] );
		$digests = array();
		$sum     = 0;
		$chosen  = null;
		$item    = array();
		foreach ( $row['items'] as $at => $id ) {
			$preview = $doc->preview( $id );
			if ( null === $preview || $preview['user'] !== $user || $preview['kind'] !== $row['kind'] || $preview['ex'] !== $row['ex'] ) {
				return new Result( Result::STALE, 'changed' );
			}
			if ( Drafts::OPEN !== $preview['state'] ) {
				return new Result( Result::CONSENT, 'not_open' );
			}
			// A text job is read member by member as it always was. An image job is too large for that (a hundred native preparations, twice, for every page, to look at one image): the persisted identity, ownership, kind,
			// state, digest and ceiling of EVERY member are checked from the stored rows, and only the member of this page is prepared fresh and judged against its row. The whole selection is made fresh again at the
			// consent of the batch and at every send.
			$made = $images && $at + 1 !== $page ? null : $this->request( $preview['kind'], $preview['oid'], $settings, $user );
			if ( null !== $made && ( ! $made instanceof SuggestionRequest || self::consent_digest( $made, $settings ) !== $preview['digest'] || $made->content()->digest() !== $preview['content'] || $made->ceiling() !== $preview['ceiling'] ) ) {
				return new Result( Result::STALE, 'changed' );
			}
			if ( $sum > PHP_INT_MAX - $preview['ceiling'] ) {
				return new Result( Result::BLOCKED, 'document' );
			}
			$sum      += $preview['ceiling'];
			$digests[] = $preview['digest'];
			if ( $at + 1 === $page && $made instanceof SuggestionRequest ) {
				$chosen = $made;
				$item   = array(
					'preview' => $preview['id'],
					'object'  => $preview['oid'],
					'digest'  => $preview['digest'],
					'ceiling' => $preview['ceiling'],
					'bytes'   => $made->bytes(),
				);
			}
		}
		if ( null === $chosen || Drafts::batch_digest( $digests ) !== $row['digest'] || $sum !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}
		// A later WordPress lookup hook may change an earlier object after it was read.
		// Revalidate the whole selection, then close over current policy and persisted job state. (An image job closes over the member of the page below, from the stored rows: see above).
		foreach ( ( $images ? array() : $row['items'] ) as $at => $id ) {
			$preview = $doc->preview( $id );
			$again   = null === $preview ? null : $this->request( $preview['kind'], $preview['oid'], $settings, $user );
			if ( null === $preview || ! $again instanceof SuggestionRequest || self::consent_digest( $again, $settings ) !== $preview['digest'] || $again->content()->digest() !== $preview['content'] || $again->ceiling() !== $preview['ceiling'] ) {
				return new Result( Result::STALE, 'changed' );
			}
			if ( $at + 1 === $page ) {
				$chosen = $again;
			}
		}
		$current_settings = $this->settings->read( true )['doc'];
		$current_doc      = $this->drafts->read( true )['doc'];
		if ( ! $this->allowed() || $this->context->user() !== $user ) {
			return new Result( Result::FORBIDDEN );
		}
		if ( $row['ex'] <= $this->context->now() ) {
			return new Result( Result::CONSENT, 'expired' );
		}
		if ( null === $current_settings || null === $current_doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}
		if ( $current_settings->to_array() !== $settings->to_array() || $current_doc->batch( $batch ) !== $row ) {
			return new Result( Result::STALE, 'changed' );
		}
		foreach ( $row['items'] as $id ) {
			if ( $current_doc->preview( $id ) !== $doc->preview( $id ) ) {
				return new Result( Result::STALE, 'changed' );
			}
		}

		$data = array(
			'batch'     => $batch,
			'kind'      => $row['kind'],
			'digest'    => $row['digest'],
			'ceiling'   => $row['ceiling'],
			'expires'   => $row['ex'],
			'total'     => $total,
			'pages'     => $total,
			'page'      => $page,
			'next_page' => $page === $total ? 0 : $page + 1,
			'item'      => $item,
			'payload'   => $chosen->readable(),
			'estimate'  => self::estimate( $chosen, $settings ),
			'cut'       => $chosen->content()->cut,
		);
		if ( $images ) {
			// Said plainly, never implied: this page is fresh for its own member; the whole selection is made fresh again by batch_consent() and by every send.
			$data['freshness'] = 'member';
		}
		// Measure the content JSON and its escaped string form without sanitizing or changing the reviewed bytes.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure byte measurement; wp_json_encode may sanitize the input.
		$json = json_encode( array( 'revision' => $current_doc->revision() ) + $data );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Match a JSON text nested in the MCP content envelope conservatively.
		$wire = false === $json ? false : json_encode( $json );
		if ( false === $wire || strlen( $wire ) > Limits::PREVIEW_PAGE_BYTES - 4096 ) {
			return new Result( Result::BLOCKED, 'response_too_large' );
		}
		return new Result( Result::OK, '', $current_doc->revision(), $data );
	}

	/**
	 * Records the consent of the person to a whole batch: the one digest and the one ceiling they were shown. Every payload is made again from the stored objects NOW, and a batch with a payload that changed since the
	 * preview is STALE as a whole. Nothing is sent by this call.
	 *
	 * A batch of the alternative text of images needs the explicit acknowledgment of EVERY member's prepared image: $image_reviews is a list with exactly one closed row {preview, image_digest} for each member, in the
	 * order of the batch, with no gap, no repeat, no foreign and no extra row, and each image_digest has to be the SHA-256 of the image that member prepares NOW (see image()). A missing, repeated, foreign or mismatched
	 * acknowledgment refuses the whole consent before anything is recorded. No image byte is stored: only the existing consent state is. A text batch keeps the old three-argument call and refuses a stray list.
	 *
	 * @param int        $batch         The batch.
	 * @param string     $digest        The digest the person was shown.
	 * @param int        $ceiling       The worst-case tokens the person was shown.
	 * @param array|null $image_reviews One {preview, image_digest} row per member of a batch of images, null for a text batch.
	 *
	 * @phpstan-param array<array-key, mixed>|null $image_reviews
	 */
	public function batch_consent( int $batch, string $digest, int $ceiling, ?array $image_reviews = null ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user     = $this->context->user();
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];
		$doc      = $this->drafts->read( true )['doc'];

		if ( null === $settings || null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}

		if ( '' !== $settings->blocker() ) {
			return new Result( Result::DISABLED, $settings->blocker() );
		}

		$row = $doc->batch( $batch );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'batch' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( $row['cancelled'] ) {
			return new Result( Result::CONSENT, 'cancelled' );
		}

		if ( $row['ex'] <= $now ) {
			return new Result( Result::CONSENT, 'expired' );
		}

		$images  = Kind::needs_image( $row['kind'] );
		$reviews = array();

		if ( ! $images && null !== $image_reviews ) {
			return new Result( Result::INVALID, 'image_reviews' );
		}

		if ( $images ) {
			if ( ! Contract::images() ) {
				return new Result( Result::UNAVAILABLE, 'image_unverified' );
			}

			if ( ! $settings->images_enabled() ) {
				return new Result( Result::DISABLED, 'images_disabled' );
			}

			if ( null === $image_reviews ) {
				return new Result( Result::CONSENT, 'image_ack_required' );
			}

			$reviews = self::reviews( $image_reviews, $row['items'] );

			if ( null === $reviews ) {
				return new Result( Result::CONSENT, 'image_reviews' );
			}
		}

		$digests  = array();
		$sum      = 0;
		$reviewed = array();

		foreach ( $row['items'] as $at => $item ) {
			$preview = $doc->preview( $item );
			$made    = null === $preview ? null : $this->request( $preview['kind'], $preview['oid'], $settings, $user );

			if ( null === $preview || ! $made instanceof SuggestionRequest || self::consent_digest( $made, $settings ) !== $preview['digest'] || $made->content()->digest() !== $preview['content'] ) {
				return new Result( Result::STALE, 'changed' );
			}

			if ( $images && ! self::acknowledged( $made, $reviews[ $at ] ) ) {
				return new Result( Result::CONSENT, 'image_mismatch' );
			}

			$digests[]         = $preview['digest'];
			$reviewed[ $item ] = $preview;
			$sum              += $made->ceiling();
		}

		if ( Drafts::batch_digest( $digests ) !== $digest || $sum !== $ceiling || $row['digest'] !== $digest || $row['ceiling'] !== $ceiling ) {
			return new Result( Result::CONSENT, 'mismatch' );
		}

		if ( $images ) {
			// The preparations above were slow: the person, the clock, the settings and the stored rows are closed again, WITHOUT preparing anything again, and the consent is recorded only over exactly the rows whose
			// pixels were acknowledged. (The check and the write are two steps of two reads of separate rows; the callback below is what makes the write itself conditional on the rows).
			$now = $this->context->now();

			if ( ! $this->allowed() || $this->context->user() !== $user ) {
				return new Result( Result::FORBIDDEN );
			}

			if ( $row['ex'] <= $now ) {
				return new Result( Result::CONSENT, 'expired' );
			}

			$current = $this->settings->read( true )['doc'];

			if ( null === $current || ! $current->images_enabled() || '' !== $current->blocker() || $current->revision() !== $settings->revision() ) {
				return new Result( Result::STALE, 'changed' );
			}

			if ( ! self::snapshot_holds( $this->drafts->read( true )['doc'], $batch, $row, $reviewed ) ) {
				return new Result( Result::STALE, 'changed' );
			}
		}

		$done = $this->drafts->update(
			static function ( Drafts $found ) use ( $batch, $user, $now, $images, $row, $reviewed ): ?Drafts {
				// Pure: only the document it is given and values captured above, so it is safe to run again on a fresh read. An image batch is recorded only over exactly the reviewed rows.
				return $images && ! self::snapshot_holds( $found, $batch, $row, $reviewed ) ? null : $found->with_batch_consent( $batch, $user, $now );
			}
		);

		if ( $images && in_array( $done['status'], array( Store::UNCHANGED, Store::CONFLICT ), true ) ) {
			// Nothing was recorded, and the pixels that were acknowledged are not claimed to be approved.
			return new Result( Result::STALE, 'changed' );
		}

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return new Result( Result::CONSENT, 'not_open', 0, array( 'revision' => null === $done['doc'] ? 0 : $done['doc']->revision() ) );
		}

		return new Result( Result::OK, '', $done['doc']->revision(), array( 'consented' => count( $row['items'] ) ) );
	}

	/**
	 * Runs the next previews of a consented batch (at most Limits::BATCH_PER_RUN), one call each, and stops where the budget, the settings, the key or the provider stop it. What was made is kept. The answer says what was
	 * done, what is left and why it stopped.
	 *
	 * @param int $batch The batch.
	 */
	public function batch_run( int $batch ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user = $this->context->user();
		$doc  = $this->drafts->read( true )['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}

		$row = $doc->batch( $batch );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'batch' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( $row['ex'] <= $this->context->now() ) {
			return new Result( Result::CONSENT, 'expired' );
		}

		$results = array();
		$stopped = '';
		$handled = 0;

		foreach ( $row['items'] as $item ) {
			$doc     = $this->drafts->read( true )['doc'];
			$current = null === $doc ? null : $doc->batch( $batch );
			if ( null === $doc || null === $current ) {
				return new Result( Result::FAILED, 'progress_unavailable' );
			}
			if ( ! $this->allowed() || $this->context->user() !== $user || $current['user'] !== $user ) {
				return new Result( Result::FORBIDDEN );
			}
			if ( $current['cancelled'] ) {
				$stopped = 'cancelled';
				break;
			}
			$preview = $doc->preview( $item );
			if ( null === $preview || Drafts::CONSENTED !== $preview['state'] ) {
				continue;
			}
			if ( $handled >= Limits::BATCH_PER_RUN ) {
				break;
			}
			++$handled;
			$one       = $this->execute( $item, $user, null, null );
			$results[] = array(
				'preview' => $item,
				'code'    => $one->code,
				'detail'  => $one->detail,
				'draft'   => (int) ( $one->data['draft'] ?? 0 ),
			);
			// Validator refusals are paid outcomes; all other failures pause this request.
			if ( ! $one->ok() && ! ( Result::PROVIDER === $one->code && str_starts_with( $one->detail, 'invalid_' ) ) ) {
				$stopped = '' !== $one->detail ? $one->code . ':' . $one->detail : $one->code;
				break;
			}
		}

		$last    = $this->drafts->read( true )['doc'];
		$current = null === $last ? null : $last->batch( $batch );
		if ( null === $last || null === $current ) {
			return new Result( Result::FAILED, 'progress_unavailable' );
		}
		if ( ! $this->allowed() || $this->context->user() !== $user || $current['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}
		$progress = self::generation_progress( $last, $current );
		return new Result(
			Result::OK,
			'',
			$last->revision(),
			array(
				'batch'     => $batch,
				'handled'   => $handled,
				'remaining' => $progress['pending'],
				'stopped'   => $current['cancelled'] ? 'cancelled' : ( $progress['incomplete'] > 0 ? 'incomplete' : $stopped ),
				'results'   => $results,
				'cancelled' => $current['cancelled'],
				'progress'  => $progress,
			)
		);
	}

	/**
	 * Cancels unstarted work without requiring a working provider key or enabled module.
	 *
	 * @param int $batch The batch owned by the current caller.
	 */
	public function batch_cancel( int $batch ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}
		$user = $this->context->user();
		$doc  = $this->drafts->read( true )['doc'];
		if ( null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}
		$row = $doc->batch( $batch );
		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'batch' );
		}
		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}
		$done    = $this->drafts->update(
			static function ( Drafts $found ) use ( $batch, $user ): ?Drafts {
				$next = $found->with_batch_cancel( $batch, $user );
				return $next === $found ? null : $next;
			}
		);
		$current = $done['doc'];
		$row     = null === $current ? null : $current->batch( $batch );
		if ( ! in_array( $done['status'], array( Store::APPLIED, Store::UNCHANGED ), true ) || null === $current || null === $row || $row['user'] !== $user || ! $row['cancelled'] ) {
			return new Result( Result::FAILED, 'cancel_not_stored' );
		}
		return new Result(
			Store::APPLIED === $done['status'] ? Result::OK : Result::NOTHING,
			'',
			$current->revision(),
			array(
				'batch'     => $batch,
				'cancelled' => true,
				'progress'  => self::generation_progress( $current, $row ),
			)
		);
	}

	/**
	 * Counts the persisted outcomes; a missing member is never assumed complete.
	 *
	 * @param Drafts $doc The fresh document.
	 * @param array  $batch The batch.
	 * @return array<string, int>
	 * @phpstan-param Batch $batch
	 */
	private static function generation_progress( Drafts $doc, array $batch ): array {
		$counts = array(
			'total'      => count( $batch['items'] ),
			'open'       => 0,
			'pending'    => 0,
			'running'    => 0,
			'generated'  => 0,
			'failed'     => 0,
			'cancelled'  => 0,
			'incomplete' => 0,
		);
		foreach ( $batch['items'] as $id ) {
			$row = $doc->preview( $id );
			$key = null === $row ? 'incomplete' : match ( true ) {
				Drafts::OPEN === $row['state'] => 'open',
				Drafts::CONSENTED === $row['state'] => 'pending',
				'running' === $row['word'] => 'running',
				$row['draft'] > 0 => 'generated',
				'cancelled' === $row['word'] => 'cancelled',
				default => 'failed',
			};
			++$counts[ $key ];
		}
		return $counts;
	}

	/**
	 * One page of the drafts (newest first) of the person, or of everybody for one who manages the AI, with the previews of the person that are still open. What is past its time (the drafts older than the days of the
	 * settings as they are now, the previews and batches that expired) is not listed and not counted, whether or not anything swept it; a draft that is being written is always listed. Null when the caller may not use
	 * the suggestions, or when the document or the settings (which hold the days) cannot be read.
	 *
	 * @param int $page The page, from 1.
	 * @return array<string, mixed>|null
	 */
	public function drafts( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$doc      = $this->drafts->read( true )['doc'];
		$settings = $this->settings->read( true )['doc'];

		if ( null === $doc || null === $settings ) {
			return null;
		}

		$now  = $this->context->now();
		$live = $doc->live( $now, $settings->days() );
		$user = $this->context->user();
		$all  = $this->manages();
		$rows = array();

		foreach ( array_reverse( $live->drafts() ) as $draft ) {
			if ( $all || $draft['user'] === $user ) {
				$rows[] = self::draft_view( $draft );
			}
		}

		$open = array();

		foreach ( array_reverse( $live->previews() ) as $preview ) {
			if ( $preview['user'] === $user && Drafts::SPENT !== $preview['state'] && $preview['ex'] > $now ) {
				$open[] = array(
					'preview' => $preview['id'],
					'kind'    => $preview['kind'],
					'object'  => $preview['oid'],
					'state'   => $preview['state'],
					'digest'  => $preview['digest'],
					'ceiling' => $preview['ceiling'],
					'expires' => $preview['ex'],
				);
			}
		}

		$batches = array();

		foreach ( array_reverse( $live->batches() ) as $batch ) {
			if ( $batch['user'] !== $user || $batch['ex'] <= $now ) {
				continue;
			}

			$consented = 0;

			foreach ( $batch['items'] as $item ) {
				$row        = $live->preview( $item );
				$consented += null !== $row && Drafts::CONSENTED === $row['state'] ? 1 : 0;
			}

			$batches[] = array(
				'batch'     => $batch['id'],
				'kind'      => $batch['kind'],
				'items'     => count( $batch['items'] ),
				'consented' => $consented,
				'digest'    => $batch['digest'],
				'ceiling'   => $batch['ceiling'],
				'expires'   => $batch['ex'],
				'cancelled' => $batch['cancelled'],
				'progress'  => self::generation_progress( $live, $batch ),
			);
		}

		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) );
		$page  = max( 1, min( $page, $pages ) );

		return array(
			'page'     => $page,
			'pages'    => $pages,
			'total'    => $total,
			'revision' => $doc->revision(),
			'counts'   => $live->counts(),
			'rows'     => array_slice( $rows, ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ),
			'previews' => $open,
			'batches'  => $batches,
		);
	}

	/**
	 * Shows an open preview of the person again: the exact payload made from the stored object NOW, its digest, its ceiling and its estimate, so that a person can read what they are about to send. A payload that is
	 * not the one the preview recorded (the page, the model, the ceiling or the prompt changed) is STALE and shows nothing.
	 *
	 * @param int $preview The preview.
	 */
	public function show( int $preview ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user     = $this->context->user();
		$settings = $this->settings->read( true )['doc'];
		$doc      = $this->drafts->read( true )['doc'];

		if ( null === $settings || null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}

		$row = $doc->preview( $preview );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( Drafts::OPEN !== $row['state'] ) {
			return new Result( Result::CONSENT, Drafts::SPENT === $row['state'] ? 'spent' : 'state' );
		}

		// A preview past its time is not shown, although nothing swept it: the same word as running it.
		if ( $row['ex'] <= $this->context->now() ) {
			return new Result( Result::CONSENT, 'expired' );
		}

		$made = $this->request( $row['kind'], $row['oid'], $settings, $user );

		if ( $made instanceof Result ) {
			return $made;
		}

		if ( self::consent_digest( $made, $settings ) !== $row['digest'] || $made->content()->digest() !== $row['content'] || $made->ceiling() !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}

		return new Result(
			Result::OK,
			'',
			$doc->revision(),
			array(
				'preview'  => $row['id'],
				'kind'     => $row['kind'],
				'digest'   => $row['digest'],
				'ceiling'  => $made->ceiling(),
				'expires'  => $row['ex'],
				'payload'  => $made->readable(),
				'estimate' => self::estimate( $made, $settings ),
				'cut'      => $made->content()->cut,
			)
		);
	}

	/**
	 * The exact prepared image of an open preview of the person, for the person who explicitly asks to look at it before consenting (and for nothing else): the very image the request carries, prepared fresh from the
	 * stored attachment NOW, as a transient PreviewImage that is never stored and never put in an ordinary answer. Nothing is written, nothing is counted and nothing is sent to the provider.
	 *
	 * It answers only after, in this order: the right to use the suggestions, the preview (the person's own, not expired, not spent, of a kind that needs an image), the choice of the images and the settings (the module
	 * on, a model, a key, a budget), a fresh request (which asks the reader for the right of the person on the attachment and its parents, its status, its type and its file), and the digest and the ceiling: the digest
	 * handed in has to be the one that show() and preview() gave, and the request made now has to be exactly the one the preview recorded (the same consent digest, which holds the settings revision, the same content and the
	 * same ceiling). After the image was prepared the person, the expiry, the settings and the stored preview row are read again, fresh: a preview that was spent, removed or replaced meanwhile never returns pixels. An
	 * absent, foreign, expired, spent or changed preview, a digest that is not the shown one, or anything that fails above never returns pixels.
	 *
	 * @param int    $preview The preview.
	 * @param string $digest  The digest of the preview as it was shown.
	 */
	public function image( int $preview, string $digest ): PreviewImage|Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$user     = $this->context->user();
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];
		$doc      = $this->drafts->read( true )['doc'];

		if ( null === $settings || null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}

		$row = $doc->preview( $preview );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( $row['ex'] <= $now || Drafts::SPENT === $row['state'] ) {
			return new Result( Result::CONSENT, Drafts::SPENT === $row['state'] ? 'spent' : 'expired' );
		}

		if ( ! Kind::needs_image( $row['kind'] ) ) {
			return new Result( Result::INVALID, 'kind' );
		}

		if ( '' !== $settings->blocker() ) {
			return new Result( Result::DISABLED, $settings->blocker() );
		}

		if ( ! hash_equals( $row['digest'], $digest ) ) {
			return new Result( Result::CONSENT, 'mismatch' );
		}

		$made = $this->request( $row['kind'], $row['oid'], $settings, $user );

		if ( $made instanceof Result ) {
			return $made;
		}

		if ( self::consent_digest( $made, $settings ) !== $row['digest'] || $made->content()->digest() !== $row['content'] || $made->ceiling() !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}

		$image = $made->content()->image;

		if ( null === $image ) {
			return new Result( Result::FAILED, 'image' );
		}

		// The person, the choice and the preview are asked once more after the image was prepared: a view is never handed out under a right or a choice that is gone while the file was being read.
		if ( ! $this->allowed() || $this->context->user() !== $user || $this->context->now() >= $row['ex'] ) {
			return new Result( Result::FORBIDDEN );
		}

		$again = $this->settings->read( true )['doc'];

		if ( null === $again || ! $again->images_enabled() || $again->revision() !== $settings->revision() ) {
			return new Result( Result::STALE, 'changed' );
		}

		// And the preview itself is read again, fresh: one that was spent, removed or replaced while the image was being prepared is not handed out under the snapshot it had when it was first read. It has to be the very
		// row the request was checked against. This is a read of the stored row only (no second preparation, no write).
		$gone = self::unchanged( $row, $this->drafts->read( true )['doc']?->preview( $preview ) );

		if ( null !== $gone ) {
			return $gone;
		}

		return PreviewImage::make( $row['id'], $row['digest'], $row['ceiling'], $row['ex'], $image ) ?? new Result( Result::FAILED, 'image' );
	}

	/**
	 * One draft with what a person needs to decide: the validated suggestion, its flags, what it was made from and the digest an approval has to hand back, and whether it is still fresh (the content of the object, the
	 * model and the prompts are what they were) and may be written now.
	 *
	 * @param int $id The draft.
	 */
	public function draft( int $id ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$seen = $this->find( $id );

		if ( $seen instanceof Result ) {
			return $seen;
		}

		$draft = $seen['draft'];
		$fresh = $this->freshness( $draft, $seen['settings'], $this->context->user() );
		$view  = self::draft_view( $draft );

		$view['fresh']    = '' === $fresh;
		$view['stale']    = $fresh;
		$view['writable'] = $this->applier->can_apply( $draft['kind'] );

		return new Result( Result::OK, '', $seen['revision'], $view );
	}

	/**
	 * Approves ONE draft: the second consent, to the write of this suggestion into this object. The person hands back the digest they saw; the module is on; the draft has to be pending and still what it was made from;
	 * then the draft is CLAIMED (APPLYING, with the operation identifier chosen before the call) by compare-and-swap, and only then does the applier write it as the person who approved, handed the claim. A draft that is
	 * no longer what it was made from becomes STALE and is not written. Without a wired applier nothing is written, nothing is claimed and the draft stays pending (UNAVAILABLE).
	 *
	 * What the applier answers decides the claim: APPLIED is recorded on the same operation; UNAVAILABLE, CONFLICT and BLOCKED give it back (nothing was written); every other end keeps it, and the draft cannot be rejected
	 * until it is reconciled. A draft that is being written is not written again by another approval, and a claim that outlived its attempt is resumed ONLY by an approval that asks everything again and only through an applier
	 * that says it is idempotent (see resume()); an exception of the applier is not caught: the claim stays and the exception goes to the caller.
	 *
	 * @param int    $id     The draft.
	 * @param string $digest The digest of the draft the person was shown (Approval::digest()).
	 */
	public function approve( int $id, string $digest ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$seen = $this->find( $id );

		if ( $seen instanceof Result ) {
			return $seen;
		}

		$draft    = $seen['draft'];
		$settings = $seen['settings'];
		$user     = $this->context->user();

		if ( ! $settings->enabled() ) {
			return new Result( Result::DISABLED, 'disabled' );
		}

		// A new write (or the resumption of a pending one) of an image draft is a use of the images: it follows the choice, and a closed choice neither writes nor marks the draft stale. The take-back of an already
		// applied alternative text is not here (it is the rollback of the journal, which no provider and no choice of the images is part of).
		if ( Kind::needs_image( $draft['kind'] ) && ! $settings->images_enabled() ) {
			return new Result( Result::DISABLED, 'images_disabled' );
		}

		if ( Drafts::APPLYING === $draft['state'] ) {
			return $this->resume( $draft, $settings, $user, $digest );
		}

		$fresh = $this->freshness( $draft, $settings, $user );

		if ( 'state' === $fresh ) {
			return new Result( Result::NOTHING, 'state' );
		}

		if ( '' !== $fresh ) {
			$this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_draft_state( $id, Drafts::STALE ) );

			return new Result( Result::STALE, $fresh );
		}

		if ( Approval::digest( $draft ) !== $digest ) {
			return new Result( Result::STALE, 'digest' );
		}

		if ( ! $this->applier->can_apply( $draft['kind'] ) ) {
			return new Result( Result::UNAVAILABLE, 'applier_unavailable' );
		}

		return $this->write( $draft, $user );
	}

	/**
	 * Says no to a draft. It is kept (as rejected) for the days of the settings, never written and never offered again. A draft that is being written (APPLYING) cannot be rejected: the object may already be changed.
	 *
	 * @param int $id The draft.
	 */
	public function reject( int $id ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$seen = $this->find( $id );

		if ( $seen instanceof Result ) {
			return $seen;
		}

		$done = $this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_draft_state( $id, Drafts::REJECTED ) );

		return Store::APPLIED === $done['status'] && null !== $done['doc'] ? new Result( Result::OK, '', $done['doc']->revision() ) : new Result( Result::NOTHING, 'state' );
	}

	/**
	 * Removes what is past its time from the row: the previews and batches that expired and the drafts older than the days of the settings, never a draft that is being written (APPLYING, whose write may have happened and
	 * that has to stay where it can be reconciled) and never a preview whose call is running. It is for the person who manages the AI, it is called on purpose (nothing here schedules it: no job, no cron, no hook), it is ONE
	 * compare-and-swap write of a document that is bounded in its rows and its bytes, it never calls the provider and the applier, and with nothing to drop it writes nothing and says so. What is past its time is hidden from
	 * every read whether or not this was ever called (see Drafts::live()).
	 *
	 * @return Result OK with how many rows of each kind went, NOTHING when there was nothing to drop.
	 */
	public function sweep(): Result {
		if ( ! $this->allowed() || ! $this->manages() ) {
			return new Result( Result::FORBIDDEN );
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		$now     = $this->context->now();
		$days    = $settings->days();
		$dropped = array(
			'drafts'   => 0,
			'previews' => 0,
			'batches'  => 0,
		);
		$done    = $this->drafts->update(
			static function ( Drafts $found ) use ( $now, $days, &$dropped ): ?Drafts {
				$next    = $found->swept( $now, $days );
				$dropped = array(
					'drafts'   => count( $found->drafts() ) - count( $next->drafts() ),
					'previews' => count( $found->previews() ) - count( $next->previews() ),
					'batches'  => count( $found->batches() ) - count( $next->batches() ),
				);

				return $next === $found ? null : $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, $done['state'] );
		}

		if ( null === $done['doc'] ) {
			return new Result( Result::FAILED, 'drafts_' . $done['status'] );
		}

		if ( Store::APPLIED === $done['status'] ) {
			return new Result( Result::OK, '', $done['doc']->revision(), array( 'dropped' => $dropped ) );
		}

		return Store::UNCHANGED === $done['status'] ? new Result( Result::NOTHING, '', $done['doc']->revision(), array( 'dropped' => $dropped ) ) : new Result( Result::FAILED, 'drafts_' . $done['status'] );
	}

	/**
	 * Whether the current person may use the suggestions, evaluated at this instant.
	 *
	 * @phpstan-impure
	 */
	private function allowed(): bool {
		return true === ( $this->can_suggest )();
	}

	/**
	 * Whether the current person manages the AI (sees the drafts of everybody).
	 */
	private function manages(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * The request of a kind for an object under the settings as they are, or the answer that says why there is none (the protections of the content reader, the bounds of the request). Every path of the facade reaches the
	 * request through SuggestionRequests, so a text kind is a Payload and the alternative text of an image is a VisionRequest, and nothing here decides it twice. An image kind is refused BEFORE anything of the object is read
	 * unless the contract of images is established AND the settings allow the images.
	 *
	 * @param string   $kind      The kind.
	 * @param int      $object_id The post, or the attachment for the alternative text.
	 * @param Settings $settings  The settings.
	 * @param int      $user      The person.
	 */
	private function request( string $kind, int $object_id, Settings $settings, int $user ): SuggestionRequest|Result {
		if ( Kind::is( $kind ) && Kind::needs_image( $kind ) ) {
			if ( ! Contract::images() ) {
				return new Result( Result::UNAVAILABLE, 'image_unverified' );
			}

			if ( ! $settings->images_enabled() ) {
				return new Result( Result::DISABLED, 'images_disabled' );
			}
		}

		$content = $this->content->read( $kind, $object_id, $settings, $user );

		if ( is_string( $content ) ) {
			return match ( $content ) {
				'forbidden' => new Result( Result::FORBIDDEN ),
				'not_found' => new Result( Result::NOT_FOUND, 'object' ),
				'image_unverified' => new Result( Result::UNAVAILABLE, $content ),
				'images_disabled' => new Result( Result::DISABLED, $content ),
				default => new Result( Result::INVALID, $content ),
			};
		}

		$request = SuggestionRequests::make( $content, $settings->model(), $settings->max_tokens() );

		return is_string( $request ) ? new Result( Result::INVALID, $request ) : $request;
	}

	/**
	 * The digest a person consents to, and the one that is stored on a preview and compared everywhere (a single run, a batch, a view, a reconstruction): the digest of the request itself for every text kind, EXACTLY as it
	 * has always been, and for the alternative text of an image that digest wrapped with the revision of the settings, so that an opt-in, a model, a key, a type, a budget or any other change of the settings (each grows the
	 * revision) can never revive an old image consent. The wrapped value is again 64 hexadecimal characters; the draft keeps the digest of the request itself as its payload basis.
	 *
	 * @param SuggestionRequest $request  The request.
	 * @param Settings          $settings The settings as they are now.
	 */
	private static function consent_digest( SuggestionRequest $request, Settings $settings ): string {
		return Kind::needs_image( $request->kind() ) ? hash( 'sha256', 'magneroseo-ai-image-consent-v1' . "\n" . $request->digest() . "\n" . $settings->revision() ) : $request->digest();
	}

	/**
	 * Why a preview row is no longer the one that was read, as a refusal, or null when the stored row now is exactly the row that was read (identity, owner, kind, object, digest, content, ceiling, expiry, state and outcome):
	 * a row that is gone is "preview", one that was spent is "spent", anything else that moved is "changed".
	 *
	 * @param array      $row     The preview as it was read first.
	 * @param array|null $current The preview as the document holds it now, null when it is gone.
	 *
	 * @phpstan-param Preview $row
	 * @phpstan-param Preview|null $current
	 */
	private static function unchanged( array $row, ?array $current ): ?Result {
		if ( null === $current ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $current === $row ) {
			return null;
		}

		return Drafts::SPENT === $current['state'] ? new Result( Result::CONSENT, 'spent' ) : new Result( Result::STALE, 'changed' );
	}

	/**
	 * Whether a document holds, exactly, the batch row and EVERY member preview row that were reviewed (and acknowledged): the batch row identical, and each member present and identical, with no member missing from the
	 * review. Pure: it only reads the document it is given. It compares rows of one document; it is no claim of atomicity with anything outside that document.
	 *
	 * @param Drafts|null       $found    The document, null when it could not be read.
	 * @param int               $batch    The batch.
	 * @param array             $row      The batch row that was reviewed.
	 * @param array<int, array> $reviewed The member preview rows that were reviewed, by identifier.
	 *
	 * @phpstan-param array<array-key, mixed> $row
	 * @phpstan-param array<int, array<array-key, mixed>> $reviewed
	 */
	private static function snapshot_holds( ?Drafts $found, int $batch, array $row, array $reviewed ): bool {
		if ( null === $found || $found->batch( $batch ) !== $row || count( $reviewed ) !== count( $row['items'] ) ) {
			return false;
		}

		foreach ( $row['items'] as $item ) {
			if ( ! isset( $reviewed[ $item ] ) || $found->preview( $item ) !== $reviewed[ $item ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What the person is told a preview is, in plain words (an image is only named there: its pixels come only from the explicit view).
	 *
	 * @param string $kind The kind.
	 */
	private static function words( string $kind ): string {
		if ( Kind::needs_image( $kind ) ) {
			return 'This is what would be sent to the model provider, in two requests (a count of the input, then the message), each with the image shown to you by the image view and named here only by its digest: look at that image before you consent. Nothing was sent yet and nothing was spent. The cost shown is the worst case; the real use is usually far lower.';
		}

		return 'This is exactly what would be sent to the model provider, in two requests (a count of the input, then the message). Nothing was sent yet and nothing was spent. The cost shown is the worst case; the real use is usually far lower.';
	}

	/**
	 * The acknowledged image digests of a batch, in the order of its members, or null when the rows are not exactly one closed row {preview, image_digest} for each member, in order (no gap, no repeat, no foreign or extra
	 * row, an image digest that is not 64 lower case hexadecimal characters).
	 *
	 * @param array $rows  The rows as they were handed in.
	 * @param array $items The previews of the batch, in order.
	 * @return list<string>|null
	 *
	 * @phpstan-param array<array-key, mixed> $rows
	 * @phpstan-param list<int> $items
	 */
	private static function reviews( array $rows, array $items ): ?array {
		if ( ! array_is_list( $rows ) || count( $rows ) !== count( $items ) ) {
			return null;
		}

		$digests = array();

		foreach ( $items as $at => $item ) {
			$row = $rows[ $at ];

			if ( ! is_array( $row ) || 2 !== count( $row ) || ! array_key_exists( 'preview', $row ) || ! array_key_exists( 'image_digest', $row ) || $row['preview'] !== $item || ! Shape::hex( $row['image_digest'], 64 ) ) {
				return null;
			}

			$digests[] = $row['image_digest'];
		}

		return $digests;
	}

	/**
	 * Whether an acknowledgment is the SHA-256 of the image a request carries now.
	 *
	 * @param SuggestionRequest $request      The request, rebuilt fresh.
	 * @param string|null       $image_digest What the person acknowledged.
	 */
	private static function acknowledged( SuggestionRequest $request, ?string $image_digest ): bool {
		$image = $request->content()->image;

		return null !== $image && null !== $image_digest && Shape::hex( $image_digest, 64 ) && hash_equals( $image->descriptor()['sha256'], $image_digest );
	}

	/**
	 * The estimate of the cost of a request in money, from the prices that were typed: the worst case, never a promise. Null when no price was typed.
	 *
	 * @param SuggestionRequest $request  The request.
	 * @param Settings          $settings The settings.
	 * @return array{micro_dollars: int, label: string}|null
	 */
	private static function estimate( SuggestionRequest $request, Settings $settings ): ?array {
		$money = Estimate::money( $request->input_ceiling(), $request->max_tokens(), $settings );

		return null === $money ? null : array(
			'micro_dollars' => $money,
			'label'         => 'worst_case_estimate_from_typed_prices',
		);
	}

	/**
	 * Why a draft is not fresh, or an empty text when it still is (see Approval::stale_word()); the current digest of the content is read now, as the person who asks.
	 *
	 * @param array    $draft    The draft.
	 * @param Settings $settings The settings as they are now.
	 * @param int      $user     The person.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function freshness( array $draft, Settings $settings, int $user ): string {
		// A closed choice of the images is its own word: the image is not read, and the draft is not said to have changed.
		if ( Drafts::PENDING === $draft['state'] && Kind::needs_image( $draft['kind'] ) && ! $settings->images_enabled() ) {
			return 'images';
		}

		$content = Drafts::PENDING === $draft['state'] ? $this->content->read( $draft['kind'], $draft['oid'], $settings, $user ) : null;

		return Approval::stale_word( $draft, $content instanceof Content ? $content->digest() : '', $settings->model() );
	}

	/**
	 * The draft with an identifier as a READ sees it, for the person who asks: it exists, the person made it or manages the AI, and it is not past its retention (the clock of the context and the days of the settings as
	 * they are NOW, so that nothing past its time is listed, read, approved or rejected just because no new preview swept it yet; a draft that is being written is exempt, see Drafts::live()). The answer says which of
	 * these failed: the settings or the document cannot be read (BLOCKED), no such draft (NOT_FOUND "draft"), another person's draft (FORBIDDEN), past its retention (NOT_FOUND "expired").
	 *
	 * @param int $id The draft.
	 * @return array{draft: array, settings: Settings, revision: int}|Result
	 *
	 * @phpstan-return array{draft: Draft, settings: Settings, revision: int}|Result
	 */
	private function find( int $id ): array|Result {
		$read     = $this->drafts->read( true );
		$doc      = $read['doc'];
		$settings = $this->settings->read( true )['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, $read['state'] );
		}

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		$stored = $doc->draft( $id );

		if ( null === $stored ) {
			return new Result( Result::NOT_FOUND, 'draft' );
		}

		if ( $stored['user'] !== $this->context->user() && ! $this->manages() ) {
			return new Result( Result::FORBIDDEN );
		}

		$draft = $doc->live( $this->context->now(), $settings->days() )->draft( $id );

		if ( null === $draft ) {
			return new Result( Result::NOT_FOUND, 'expired' );
		}

		return array(
			'draft'    => $draft,
			'settings' => $settings,
			'revision' => $doc->revision(),
		);
	}

	/**
	 * A prepared adapter first makes its journal preview, without writing content; that exact identifier is selected by the draft CAS. Other adapters keep the random identifier protocol. Only the winner applies;
	 * a loser discards only its own unconfirmed preview.
	 *
	 * @param array $draft The draft as the person was shown it.
	 * @param int   $user  The person who approved it.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function write( array $draft, int $user ): Result {
		$id = $draft['id'];

		if ( $this->applier instanceof PreparedApplier ) {
			$op = $this->applier->prepare( $draft, $user );

			if ( $op instanceof ApplyResult ) {
				return in_array( $op->status, array( ApplyResult::UNAVAILABLE, ApplyResult::CONFLICT, ApplyResult::BLOCKED ), true )
					? self::write_refusal( $op )
					: new Result( Result::FAILED, 'invalid_preparation' );
			}

			if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $op ) ) {
				return new Result( Result::FAILED, 'invalid_preparation' );
			}
		} else {
			$op = $this->context->random( 16 );
		}

		$now     = $this->context->now();
		$claimed = $this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_claim( $id, $user, $op, $now ) );
		$held    = null === $claimed['doc'] ? null : $claimed['doc']->draft( $id );

		if ( Store::APPLIED !== $claimed['status'] || null === $held ) {
			// A failed acknowledgement is not a proven loser: the claim might have committed. Keep its preview so the same operation can be reconciled.
			$lost = in_array( $claimed['status'], array( Store::UNCHANGED, Store::CONFLICT ), true )
				&& null !== $claimed['doc']
				&& ( $held['apply']['op'] ?? null ) !== $op;

			if ( $this->applier instanceof PreparedApplier && $lost ) {
				$this->applier->discard( $op, $user );
			}

			return self::lost( $claimed, $id );
		}

		return $this->end_write( $id, $op, $user, $this->apply_claimed( $held, $user ) );
	}

	/**
	 * Takes a claim that outlived its attempt again and asks the applier for the SAME operation, or says why it does not (see the class comment, step 4): nothing resumes by itself, and everything an approval asks is asked
	 * again, except that the content of the object may differ from the one the draft was made from (the write may be the reason).
	 *
	 * @param array    $draft    The draft that is being written, as the person was shown it.
	 * @param Settings $settings The settings as they are now.
	 * @param int      $user     The person who approves it now.
	 * @param string   $digest   The digest the person was shown.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function resume( array $draft, Settings $settings, int $user, string $digest ): Result {
		$id    = $draft['id'];
		$now   = $this->context->now();
		$claim = $draft['apply'];

		if ( null === $claim || Drafts::CLAIM !== $claim['status'] ) {
			return new Result( Result::NOTHING, 'state' );
		}

		// The attempt that holds the claim may still be writing.
		if ( $claim['at'] + Limits::APPLY_LEASE > $now ) {
			return new Result( Result::NOTHING, 'applying' );
		}

		$content = $this->content->read( $draft['kind'], $draft['oid'], $settings, $user );
		$word    = Approval::resume_word( $draft, $content instanceof Content, $settings->model() );

		if ( '' !== $word ) {
			return new Result( Result::STALE, $word );
		}

		if ( Approval::digest( $draft ) !== $digest ) {
			return new Result( Result::STALE, 'digest' );
		}

		if ( ! $this->applier->can_apply( $draft['kind'] ) ) {
			return new Result( Result::UNAVAILABLE, 'applier_unavailable' );
		}

		// Only an applier that answers a repeated operation with the result of the first write may be asked again; for any other nothing is sent and the claim stays until a person reconciles it by hand.
		if ( ! $this->applier->is_idempotent( $draft['kind'] ) ) {
			return new Result( Result::UNAVAILABLE, 'needs_reconciliation' );
		}

		$op    = $claim['op'];
		$taken = $this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_reclaim( $id, $op, $user, $now, Limits::APPLY_LEASE ) );
		$held  = null === $taken['doc'] ? null : $taken['doc']->draft( $id );

		if ( Store::APPLIED !== $taken['status'] || null === $held ) {
			return self::lost( $taken, $id );
		}

		return $this->end_write( $id, $op, $user, $this->apply_claimed( $held, $user ) );
	}

	/**
	 * A prepared adapter may complete only the operation that this claim names, both on the first attempt and on reconciliation.
	 *
	 * @param array $draft The claimed draft.
	 * @param int   $user  The approver.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function apply_claimed( array $draft, int $user ): ApplyResult {
		$answer = $this->applier->apply( $draft, $user );

		if ( $this->applier instanceof PreparedApplier && $answer->applied() && ( $draft['apply']['op'] ?? '' ) !== $answer->operation ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'operation_mismatch' );
		}

		return $answer;
	}

	/**
	 * Projects a definite no-write refusal, before a claim or after its safe release.
	 *
	 * @param ApplyResult $answer The definite refusal.
	 */
	private static function write_refusal( ApplyResult $answer ): Result {
		return match ( $answer->status ) {
			ApplyResult::CONFLICT => new Result( Result::STALE, 'conflict' ),
			ApplyResult::BLOCKED => new Result( Result::BLOCKED, $answer->detail ),
			default => new Result( Result::UNAVAILABLE, '' !== $answer->detail ? $answer->detail : 'applier_unavailable' ),
		};
	}

	/**
	 * Ends a write by what the applier answered. APPLIED is recorded by compare-and-swap on the claim (when it cannot be recorded the claim stays: the write is known to have happened and the same operation reconciles it).
	 * UNAVAILABLE, CONFLICT and BLOCKED are a definite "nothing was written": the claim is given back and the draft is pending again. Every other end (FAILED, a word this build does not know) is uncertain: the claim stays.
	 *
	 * @param int         $id     The draft.
	 * @param string      $op     The operation of the claim.
	 * @param int         $user   The person who approved it.
	 * @param ApplyResult $answer What the applier answered.
	 */
	private function end_write( int $id, string $op, int $user, ApplyResult $answer ): Result {
		if ( $answer->applied() ) {
			$row  = array(
				'status' => $answer->status,
				'op'     => $answer->operation,
				'at'     => $this->context->now(),
				'user'   => $user,
			);
			$done = $this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_applied( $id, $op, $row ) );
			$data = array( 'operation' => $answer->operation );

			if ( array() !== $answer->warnings ) {
				$data['warnings'] = $answer->warnings;
			}

			return Store::APPLIED === $done['status'] && null !== $done['doc']
				? new Result( Result::OK, '', $done['doc']->revision(), $data )
				: new Result( Result::FAILED, 'applied_not_recorded', 0, $data );
		}

		if ( in_array( $answer->status, array( ApplyResult::UNAVAILABLE, ApplyResult::CONFLICT, ApplyResult::BLOCKED ), true ) ) {
			$this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_release( $id, $op ) );

			return self::write_refusal( $answer );
		}

		return new Result( Result::FAILED, '' !== $answer->detail ? $answer->detail : 'not_confirmed' );
	}

	/**
	 * The answer for a claim that was not taken: the draft is held by another approval or is not pending any more (nothing was written by this one), or the document could not be read or written.
	 *
	 * @param array{status: string, state: string, doc: Drafts|null} $outcome What the update of the store ended in.
	 * @param int                                                    $id      The draft.
	 */
	private static function lost( array $outcome, int $id ): Result {
		if ( Store::BLOCKED === $outcome['status'] ) {
			return new Result( Result::BLOCKED, $outcome['state'] );
		}

		if ( Store::UNCHANGED !== $outcome['status'] ) {
			return new Result( Result::FAILED, 'claim_' . $outcome['status'] );
		}

		$row = null === $outcome['doc'] ? null : $outcome['doc']->draft( $id );

		return new Result( Result::NOTHING, null !== $row && Drafts::APPLYING === $row['state'] ? 'applying' : 'state' );
	}

	/**
	 * The view of a draft: what a person needs to read it, and the digest an approval has to hand back. No payload and no text of the provider other than the validated suggestion.
	 *
	 * @param array $draft The draft.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param Draft $draft
	 */
	private static function draft_view( array $draft ): array {
		return array(
			'draft'      => $draft['id'],
			'kind'       => $draft['kind'],
			'object'     => array(
				'type' => $draft['otype'],
				'id'   => $draft['oid'],
			),
			'user'       => $draft['user'],
			'created'    => $draft['at'],
			'state'      => $draft['state'],
			'suggestion' => $draft['suggestion'],
			'digest'     => Approval::digest( $draft ),
			'made_from'  => array(
				'model'  => $draft['basis']['model'],
				'prompt' => $draft['basis']['prompt'],
			),
			'usage'      => $draft['usage'],
			'applied'    => $draft['apply'],
		);
	}

	/**
	 * Spends a preview and makes the one call it pays for (see the class comment, step 2). With a digest the person consents now (the preview has to be open); without one the consent was recorded by the batch (the
	 * preview has to be consented to).
	 *
	 * @param int         $id           The preview.
	 * @param int         $user         The person.
	 * @param string|null $digest       The digest the person was shown, null for a preview of a consented batch.
	 * @param int|null    $ceiling      The worst-case tokens the person was shown, null for a preview of a consented batch.
	 * @param string|null $image_digest The SHA-256 of the prepared image the person acknowledged (an alternative text consented to now); null otherwise (a batch member was acknowledged by its batch).
	 */
	private function execute( int $id, int $user, ?string $digest, ?int $ceiling, ?string $image_digest = null ): Result {
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];
		$doc      = $this->drafts->read( true )['doc'];

		if ( null === $settings || null === $doc ) {
			return new Result( Result::BLOCKED, 'document' );
		}

		if ( '' !== $settings->blocker() ) {
			return new Result( Result::DISABLED, $settings->blocker() );
		}

		$row = $doc->preview( $id );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( $row['ex'] <= $now || Drafts::SPENT === $row['state'] || ( null === $digest ) !== ( Drafts::CONSENTED === $row['state'] ) ) {
			return new Result( Result::CONSENT, Drafts::SPENT === $row['state'] ? 'spent' : ( $row['ex'] <= $now ? 'expired' : 'state' ) );
		}

		$images = Kind::needs_image( $row['kind'] );

		// A stray acknowledgment of an image is never accepted for a kind that sends none, and nothing is read for it.
		if ( null !== $image_digest && ! $images ) {
			return new Result( Result::INVALID, 'image_digest' );
		}

		$request = $this->request( $row['kind'], $row['oid'], $settings, $user );

		if ( $request instanceof Result ) {
			return $request;
		}

		if ( self::consent_digest( $request, $settings ) !== $row['digest'] || $request->content()->digest() !== $row['content'] || $request->ceiling() !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}

		if ( null !== $digest && ( $digest !== $row['digest'] || $ceiling !== $row['ceiling'] ) ) {
			return new Result( Result::CONSENT, 'mismatch' );
		}

		// The acknowledgment is of THESE pixels, not of the text, the digest or a switch: required for a consent given now, and for a batch member it was checked when the batch consented (this fresh request is the same
		// image, by the consent digest above).
		if ( $images && null !== $digest ) {
			if ( null === $image_digest ) {
				return new Result( Result::CONSENT, 'image_ack_required' );
			}

			if ( ! self::acknowledged( $request, $image_digest ) ) {
				return new Result( Result::CONSENT, 'image_mismatch' );
			}
		}

		if ( $images ) {
			// The preparation was slow: the person, the clock, the settings and the stored preview are closed again, without preparing anything again. The final time is taken here, before the write.
			$now = $this->context->now();

			if ( ! $this->allowed() || $this->context->user() !== $user ) {
				return new Result( Result::FORBIDDEN );
			}

			if ( $row['ex'] <= $now ) {
				return new Result( Result::CONSENT, 'expired' );
			}

			$current = $this->settings->read( true )['doc'];

			if ( null === $current || ! $current->images_enabled() || '' !== $current->blocker() || $current->revision() !== $settings->revision() ) {
				return new Result( Result::STALE, 'changed' );
			}

			$gone = self::unchanged( $row, $this->drafts->read( true )['doc']?->preview( $id ) );

			if ( null !== $gone ) {
				return $gone;
			}
		}

		$consent = null !== $digest;
		$claimed = $this->drafts->update(
			static function ( Drafts $found ) use ( $id, $user, $now, $consent, $images, $row ): ?Drafts {
				// Pure, and safe to run again on a fresh read: an image preview is consented and spent only while the stored row is exactly the one whose pixels were acknowledged.
				if ( $images && $found->preview( $id ) !== $row ) {
					return null;
				}

				$next = $consent ? $found->with_consent( $id, $user, $now ) : $found;

				return null === $next ? null : $next->with_spent( $id, 0, 'running' );
			}
		);

		if ( Store::APPLIED !== $claimed['status'] ) {
			return $images && in_array( $claimed['status'], array( Store::UNCHANGED, Store::CONFLICT ), true ) && null !== $claimed['doc'] && $claimed['doc']->preview( $id ) !== $row && Drafts::SPENT !== ( $claimed['doc']->preview( $id )['state'] ?? '' )
				? new Result( Result::STALE, 'changed' )
				: new Result( Result::CONSENT, 'spent' );
		}

		return $this->finish( $row, $request, $this->gateway->run( $request, $this->may_send( $row, $request, $user ) ), $settings, $user );
	}

	/**
	 * The check the gateway asks right before each of the two external steps of an image request (the count and the message, which both disclose the image): an empty text allows it and a fixed word closes it. It reads
	 * everything fresh: the person may still use the suggestions and is still the one who consented, the preview is not past its time, the settings still hold the module and the choice of the images, and the request made
	 * NOW from the stored attachment is exactly the one consented to (the consent digest, with the settings revision, the content and the ceiling). It makes no request and no write; a text kind has none (null).
	 *
	 * @param array             $row     The preview that paid for the call.
	 * @param SuggestionRequest $request The request that is about to be sent.
	 * @param int               $user    The person who consented.
	 *
	 * @phpstan-param Preview $row
	 * @phpstan-return (Closure(): string)|null
	 */
	private function may_send( array $row, SuggestionRequest $request, int $user ): ?Closure {
		if ( ! Kind::needs_image( $request->kind() ) ) {
			return null;
		}

		$kind   = $row['kind'];
		$object = $row['oid'];
		$until  = $row['ex'];
		$bound  = $row['digest'];
		$digest = $row['content'];
		$total  = $row['ceiling'];

		return function () use ( $kind, $object, $until, $bound, $digest, $total, $user ): string {
			if ( ! $this->allowed() || $this->context->user() !== $user ) {
				return 'forbidden';
			}

			if ( $until <= $this->context->now() ) {
				return 'expired';
			}

			$settings = $this->settings->read( true )['doc'];

			if ( null === $settings ) {
				return 'settings';
			}

			if ( '' !== $settings->blocker() ) {
				return 'disabled';
			}

			if ( ! $settings->images_enabled() ) {
				return 'images_disabled';
			}

			$fresh = $this->request( $kind, $object, $settings, $user );

			if ( ! $fresh instanceof SuggestionRequest ) {
				return Result::FORBIDDEN === $fresh->code ? 'forbidden' : 'changed';
			}

			if ( self::consent_digest( $fresh, $settings ) !== $bound || $fresh->content()->digest() !== $digest || $fresh->ceiling() !== $total ) {
				return 'changed';
			}

			// The read above prepared the image again (a lookup that may run hooks and take time): the person, the preview and the settings are closed once more AFTER it, so that nothing that changed meanwhile is allowed.
			if ( ! $this->allowed() || $this->context->user() !== $user ) {
				return 'forbidden';
			}

			if ( $until <= $this->context->now() ) {
				return 'expired';
			}

			$after = $this->settings->read( true )['doc'];

			if ( null === $after ) {
				return 'settings';
			}

			if ( '' !== $after->blocker() ) {
				return 'disabled';
			}

			if ( ! $after->images_enabled() ) {
				return 'images_disabled';
			}

			return $after->revision() === $settings->revision() ? '' : 'changed';
		};
	}

	/**
	 * Ends a run: what the validator makes of the answer becomes a draft and the end of the call is written on the preview; every other end is a fixed word on the preview and in the answer.
	 *
	 * @param array             $row      The preview that paid for the call.
	 * @param SuggestionRequest $request  The request that was sent.
	 * @param Outcome           $outcome  What the gateway ended in.
	 * @param Settings          $settings The settings the call was made under.
	 * @param int               $user     The person who consented.
	 *
	 * @phpstan-param Preview $row
	 */
	private function finish( array $row, SuggestionRequest $request, Outcome $outcome, Settings $settings, int $user ): Result {
		$id  = $row['id'];
		$now = $this->context->now();

		if ( ! $outcome->ok() || null === $outcome->answer ) {
			$word = self::word( '' !== $outcome->word ? $outcome->word : $outcome->status );

			$this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_outcome( $id, 0, $word ) );

			return self::failure( $outcome, $word );
		}

		$parsed = Validator::parse( $row['kind'], $outcome->answer->text, $request->content() );

		if ( ! $parsed instanceof Suggestion ) {
			$word = self::word( 'invalid_' . $parsed );

			$this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_outcome( $id, 0, $word ) );

			return new Result( Result::PROVIDER, $word, 0, array( 'call' => $outcome->call ) );
		}

		$basis = array(
			'content'  => $request->content()->digest(),
			'model'    => $settings->model(),
			'prompt'   => $request->prompt_version(),
			'settings' => $settings->revision(),
			'payload'  => $request->digest(),
		);
		$input = $outcome->answer->input;
		$out   = $outcome->answer->output;
		$call  = $outcome->call;
		$made  = 0;
		$done  = $this->drafts->update(
			static function ( Drafts $found ) use ( $id, $user, $row, $basis, $parsed, $input, $out, $call, $now, &$made ): ?Drafts {
				$add = $found->with_draft( $user, $row, $basis, $parsed, $input, $out, $call, $now );

				if ( is_string( $add ) ) {
					$made = 0;

					return null;
				}

				$made = $add['id'];

				return $add['doc']->with_outcome( $id, $add['id'], '' );
			}
		);

		if ( Store::APPLIED !== $done['status'] || $made < 1 ) {
			$this->drafts->update( static fn ( Drafts $found ): ?Drafts => $found->with_outcome( $id, 0, 'draft_not_stored' ) );

			return new Result( Result::FAILED, 'draft_not_stored', 0, array( 'call' => $call ) );
		}

		return new Result(
			Result::OK,
			'',
			null === $done['doc'] ? 0 : $done['doc']->revision(),
			array(
				'draft'      => $made,
				'kind'       => $row['kind'],
				'suggestion' => $parsed->to_array(),
				'usage'      => array(
					'input'  => $input,
					'output' => $out,
					'call'   => $call,
				),
			)
		);
	}

	/**
	 * The answer for a call that did not end with a completed message.
	 *
	 * @param Outcome $outcome What the gateway ended in.
	 * @param string  $word    The fixed word of how it ended.
	 */
	private static function failure( Outcome $outcome, string $word ): Result {
		$data = array(
			'call'     => $outcome->call,
			'reserved' => $outcome->reserved,
			'state'    => null === $outcome->answer ? '' : $outcome->answer->state,
		);

		return match ( $outcome->status ) {
			Outcome::DISABLED => new Result( Result::DISABLED, $word, 0, $data ),
			Outcome::LOCKED => new Result( Result::LOCKED, $word, 0, $data ),
			Outcome::STALE => new Result( Result::STALE, $word, 0, $data ),
			Outcome::BUDGET => new Result( Result::BUDGET, $word, 0, $data ),
			default => new Result( Result::PROVIDER, $word, 0, $data ),
		};
	}

	/**
	 * A fixed word that is safe to store: lower case letters, digits and underscores, starting with a letter, at most 40 characters.
	 *
	 * @param string $word The word.
	 */
	private static function word( string $word ): string {
		$clean = substr( (string) preg_replace( '/[^a-z0-9_]/', '_', strtolower( $word ) ), 0, 40 );

		return 1 === preg_match( '/^[a-z]/', $clean ) ? $clean : 'failed';
	}
}
