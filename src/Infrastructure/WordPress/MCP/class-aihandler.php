<?php
/**
 * The tools of the AI suggestions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\AI\ApplyResult;
use MagneroSEO\Domain\AI\BatchApproval;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\PreviewImage;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AI\VisionImage;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\AI\Services;
use MagneroSEO\Infrastructure\WordPress\AI\Suggestions;

/**
 * Delegates to the AI services, which the composition hands over as a closure that builds them the first time a call that passed the Guard needs them (never at boot, never for a refused caller). The management and the
 * suggestions carry their own authorization (the connections permission for the settings, the budget and the key; the content permission and the right on the post for the suggestions, whatever the Guard said), the real
 * revisions of the settings, the consents (the digest and the ceiling of a preview, the digest of a draft), the protections of the content (a draft, a private, a protected or an unchosen post is never read) and the checks at
 * the moment a call is made or a suggestion is written: the tools add no rule of their own, so the admin screen and the tools cannot disagree. Nothing here returns or logs a key, a request, a header or a message of the
 * provider; the only text of a page that leaves in an answer is the payload of a preview, which is what the caller asks to see, and the only text of the model is the validated suggestion of a draft. The only bytes that leave are
 * those of the tool ai-suggestion-image, as the image marker of the adapter (see image_outcome()); no other answer, status, list, failure or audit entry carries an image or its base64 text.
 */
final class AiHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Closure $services Receives nothing and returns the AI services of this site, null when the family is not wired.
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

		$management  = $services->management;
		$suggestions = $services->suggestions;
		$revision    = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$confirm     = true === ( $args['confirm'] ?? false );
		$types       = isset( $args['types'] ) && is_array( $args['types'] ) ? $args['types'] : null;

		return match ( $tool ) {
			'ai-status' => self::read( $management->snapshot(), 'ai' ),
			'ai-configure' => self::result( $management->configure( self::flag( $args, 'enabled' ), self::text( $args, 'model' ), self::whole( $args, 'max_tokens' ), $types, self::whole( $args, 'retention' ), $revision, self::flag( $args, 'images' ) ) ),
			'ai-budget' => self::result( $management->set_budget( (int) ( $args['day'] ?? 0 ), (int) ( $args['month'] ?? 0 ), $revision ) ),
			'ai-prices' => self::result( $management->set_prices( $args['input'] ?? '', $args['output'] ?? '', $revision ) ),
			'ai-calls' => self::read( $management->calls( (int) ( $args['page'] ?? 1 ) ), 'calls' ),
			'ai-key-remove' => $confirm ? self::result( $management->key_remove( $revision ) ) : self::unconfirmed(),
			'ai-suggestion-status' => self::read( $suggestions->status(), 'suggestions' ),
			'ai-suggestion-preview' => self::result( $suggestions->preview( (string) ( $args['kind'] ?? '' ), (int) ( $args['post_id'] ?? 0 ) ) ),
			'ai-suggestion-image' => self::image_outcome( $suggestions->image( (int) ( $args['preview'] ?? 0 ), (string) ( $args['digest'] ?? '' ) ) ),
			'ai-suggestion-run' => $confirm ? self::run( $suggestions, $args ) : self::unconfirmed(),
			'ai-batch-prepare' => self::result( $suggestions->batch_prepare( (string) ( $args['kind'] ?? '' ), self::ids( $args, 'post_ids' ) ) ),
			'ai-batch-payloads' => self::result( $suggestions->batch_payloads( (int) ( $args['batch'] ?? 0 ), (string) ( $args['digest'] ?? '' ), (int) ( $args['page'] ?? 0 ) ) ),
			'ai-batch-preview' => self::result( $suggestions->batch_preview( (string) ( $args['kind'] ?? '' ), self::ids( $args, 'post_ids' ) ) ),
			'ai-batch-consent' => $confirm ? self::consent( $suggestions, $args ) : self::unconfirmed(),
			'ai-batch-run' => $confirm ? self::result( $suggestions->batch_run( (int) ( $args['batch'] ?? 0 ) ) ) : self::unconfirmed(),
			'ai-batch-cancel' => $confirm ? self::result( $suggestions->batch_cancel( (int) ( $args['batch'] ?? 0 ) ) ) : self::unconfirmed(),
			'ai-drafts' => self::read( $suggestions->drafts( (int) ( $args['page'] ?? 1 ) ), 'drafts' ),
			'ai-draft' => self::result( $suggestions->draft( (int) ( $args['draft'] ?? 0 ) ) ),
			'ai-draft-approve' => $confirm ? self::result( $suggestions->approve( (int) ( $args['draft'] ?? 0 ), (string) ( $args['digest'] ?? '' ) ) ) : self::unconfirmed(),
			'ai-draft-reject' => self::result( $suggestions->reject( (int) ( $args['draft'] ?? 0 ) ) ),
			'ai-drafts-recovery' => null === $services->batch ? Outcome::refused( Outcome::UNAVAILABLE ) : self::recovery_result( $services->batch->recovery_selection( $args['operation_id'] ?? null ), $args['operation_id'] ?? null ),
			'ai-drafts-approve' => null === $services->batch ? Outcome::refused( Outcome::UNAVAILABLE ) : self::batch_result( $services->batch->approve( $args['items'] ?? null, $confirm ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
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
	 * The run of one previewed suggestion. A text kind keeps the old three arguments exactly; an image acknowledgment is handed over only when the caller gave one (the service refuses an image kind without it, and a text kind with it).
	 *
	 * @param Suggestions          $suggestions The suggestions.
	 * @param array<string, mixed> $args        The validated input.
	 */
	private static function run( Suggestions $suggestions, array $args ): Outcome {
		$preview = (int) ( $args['preview'] ?? 0 );
		$digest  = (string) ( $args['digest'] ?? '' );
		$ceiling = (int) ( $args['ceiling'] ?? 0 );

		if ( ! array_key_exists( 'image_digest', $args ) ) {
			return self::result( $suggestions->run( $preview, $digest, $ceiling ) );
		}

		$image = $args['image_digest'];

		if ( ! is_string( $image ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $image ) ) {
			return self::invalid( 'image_digest' );
		}

		return self::result( $suggestions->run( $preview, $digest, $ceiling, $image ) );
	}

	/**
	 * The consent to a whole batch. The rows of image_reviews are read strictly and handed over in their order only when the caller gave them; the service checks them against the members of the batch (one row for each, no gap, repeat,
	 * foreign or extra row). A text batch keeps the old three arguments exactly.
	 *
	 * @param Suggestions          $suggestions The suggestions.
	 * @param array<string, mixed> $args        The validated input.
	 */
	private static function consent( Suggestions $suggestions, array $args ): Outcome {
		$batch   = (int) ( $args['batch'] ?? 0 );
		$digest  = (string) ( $args['digest'] ?? '' );
		$ceiling = (int) ( $args['ceiling'] ?? 0 );

		if ( ! array_key_exists( 'image_reviews', $args ) ) {
			return self::result( $suggestions->batch_consent( $batch, $digest, $ceiling ) );
		}

		$rows = self::image_reviews( $args['image_reviews'] );

		if ( null === $rows ) {
			return self::invalid( 'image_reviews' );
		}

		return self::result( $suggestions->batch_consent( $batch, $digest, $ceiling, $rows ) );
	}

	/**
	 * The acknowledgment rows of a batch of images, closed: a list of one to the size of a generation job of rows with exactly a positive whole preview number and 64 lower case hexadecimal characters. Anything else (a missing, extra
	 * or mistyped field, a row that is not a list entry) makes the whole list null; nothing is dropped, cut, fixed or coerced.
	 *
	 * @param mixed $value The value the caller gave.
	 * @return list<array{preview: int, image_digest: string}>|null
	 */
	public static function image_reviews( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value || count( $value ) > Limits::GENERATION_ITEMS ) {
			return null;
		}

		$rows = array();

		foreach ( $value as $row ) {
			if ( ! is_array( $row ) || 2 !== count( $row ) || ! is_int( $row['preview'] ?? null ) || $row['preview'] < 1 || ! is_string( $row['image_digest'] ?? null ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $row['image_digest'] ) ) {
				return null;
			}

			$rows[] = array(
				'preview'      => $row['preview'],
				'image_digest' => $row['image_digest'],
			);
		}

		return $rows;
	}

	/**
	 * The one tool that returns pixels. The answer of the service is the transient PreviewImage (or a refusal); the outcome is the top-level image marker of the MCP adapter (type image, the RAW bytes under results, the
	 * media type under mimeType, which the adapter encodes once into native image content) and, beside it, a closed metadata block that holds identities, hashes and counters only, never a byte. Anything that is not a valid image
	 * of the closed formats, or whose bytes do not hash to what it says, is refused with fixed words and no image. The bytes are never logged, audited, serialized into data or put into a message: the call is a read, so
	 * it is not audited at all.
	 *
	 * @param PreviewImage|Result $found What the suggestions answered.
	 */
	public static function image_outcome( PreviewImage|Result $found ): Outcome {
		if ( $found instanceof Result ) {
			return Result::OK === $found->code || Result::NOTHING === $found->code ? Outcome::refused( Outcome::FAILED ) : self::result( $found );
		}

		$descriptor = $found->image->descriptor();
		$raw        = base64_decode( $found->image->base64(), true );

		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) !== $descriptor['bytes'] || strlen( $raw ) > VisionImage::MAX_BYTES || ! in_array( $descriptor['mime'], VisionImage::mimes(), true ) || ! hash_equals( $descriptor['sha256'], hash( 'sha256', $raw ) ) ) {
			return Outcome::refused( Outcome::FAILED );
		}

		$again = VisionImage::make( $raw );

		if ( ! $again instanceof VisionImage || $again->descriptor() !== $descriptor || $found->preview < 1 || $found->expires < 1 || $found->ceiling < 0 || 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $found->digest ) ) {
			return Outcome::refused( Outcome::FAILED );
		}

		return Outcome::read(
			array(
				'type'     => 'image',
				'results'  => $raw,
				'mimeType' => $descriptor['mime'],
				'_meta'    => array(
					'magneroseo' => array(
						'preview'      => $found->preview,
						'digest'       => $found->digest,
						'ceiling'      => $found->ceiling,
						'expires'      => $found->expires,
						'image_digest' => $descriptor['sha256'],
						'mime'         => $descriptor['mime'],
						'bytes'        => $descriptor['bytes'],
						'width'        => $descriptor['width'],
						'height'       => $descriptor['height'],
					),
				),
			)
		);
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
	 * A text argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function text( array $args, string $name ): ?string {
		return array_key_exists( $name, $args ) && is_string( $args[ $name ] ) ? $args[ $name ] : null;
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
	 * A list of whole numbers argument; an empty list when it was not given or holds anything else.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 * @return list<int>
	 */
	private static function ids( array $args, string $name ): array {
		$list = $args[ $name ] ?? null;
		$out  = array();

		if ( ! is_array( $list ) ) {
			return array();
		}

		foreach ( $list as $id ) {
			if ( ! is_int( $id ) ) {
				return array();
			}

			$out[] = $id;
		}

		return $out;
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
			default => self::failed( $result, $reason ),
		};
	}


	/**
	 * A read-only recovery result. Never use the write-result projection for a read.
	 *
	 * @param Result $result The shared service answer.
	 * @param mixed  $operation The requested identifier, without coercion.
	 */
	private static function recovery_result( Result $result, mixed $operation ): Outcome {
		if ( Result::OK !== $result->code ) {
			$status = match ( $result->code ) {
				Result::FORBIDDEN => Outcome::FORBIDDEN,
				Result::NOT_FOUND => Outcome::NOT_FOUND,
				Result::INVALID => Outcome::INVALID,
				Result::STALE => Outcome::STALE,
				Result::DISABLED, Result::UNAVAILABLE => Outcome::UNAVAILABLE,
				Result::BLOCKED, Result::LOCKED, Result::NOTHING => Outcome::BLOCKED,
				default => Outcome::FAILED,
			};
			return Outcome::refused( $status );
		}

		$data      = $result->data;
		$selection = BatchApproval::from_input( $data['items'] ?? null );
		if ( ! is_string( $operation ) || null === Operation::slot_of( $operation ) || 3 !== count( $data ) || ( $data['operation'] ?? null ) !== $operation || null === $selection || $selection->items() !== $data['items'] || ( $data['count'] ?? null ) !== count( $selection->items() ) ) {
			return Outcome::refused( Outcome::FAILED );
		}

		return Outcome::read(
			array(
				'operation' => $operation,
				'items'     => $selection->items(),
				'count'     => count( $selection->items() ),
			)
		);
	}

	/**
	 * The outcome of the approval of a reviewed batch. The service's "applied" is the audited TOTAL of the selection and stays 20 on a repeat, so the count of the outcome (what the audit log keeps) is the service's
	 * "processed": the result rows this very call recorded for certain. Everything is projected through closed, bounded keys; nothing else of the service data is serialized.
	 *
	 * - done: the closed data and the processed count (a repeat that only reads the journal back is a done 0 with the total in the data);
	 * - nothing with "applying": another actor holds the claims, or an earlier run may still be going: a BUSY refusal with the closed receipt, never a "done 0" that would read as a completed approval;
	 * - nothing otherwise: a real no-change, a done 0;
	 * - failed: a refusal with the closed receipt (written, stored, operation, warnings, processed and the counters done = applied, skipped = unchanged, wait = pending, unsettled = uncertain);
	 * - every other answer (forbidden, stale, invalid, disabled and so on) is the ordinary refusal and carries no private receipt.
	 *
	 * @param Result $result What the batch approval answered.
	 */
	private static function batch_result( Result $result ): Outcome {
		$data   = self::batch_data( $result );
		$detail = 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $result->detail ) ? $result->detail : '';

		return match ( $result->code ) {
			Result::OK => Outcome::done( $data, $data['processed'] ?? 0 ),
			Result::NOTHING => 'applying' === $detail ? Outcome::refused_with_receipt( Outcome::BUSY, true, $detail, self::batch_receipt( $result ) ) : Outcome::done( $data, 0 ),
			Result::FAILED => Outcome::refused_with_receipt( Outcome::FAILED, true, '' === $detail ? Result::FAILED : $detail, self::batch_receipt( $result ) ),
			default => self::result( $result ),
		};
	}

	/**
	 * A count of the service as a whole number from 0 to the size of a batch, null for anything else.
	 *
	 * @param mixed $value The value the service gave.
	 */
	private static function batch_count( mixed $value ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= Limits::BATCH_ITEMS ? $value : null;
	}

	/**
	 * The closed data of a batch answer: the revision and the known, valid fields of the receipt of the service.
	 *
	 * @param Result $result What the batch approval answered.
	 * @return array<string, mixed>
	 */
	private static function batch_data( Result $result ): array {
		$raw  = $result->data;
		$data = array( 'revision' => $result->revision );

		$operation = $raw['operation'] ?? null;

		if ( is_string( $operation ) && null !== Operation::slot_of( $operation ) ) {
			$data['operation'] = $operation;
		}

		$written = $raw['written'] ?? null;

		if ( is_string( $written ) && in_array( $written, Outcome::WRITTEN, true ) ) {
			$data['written'] = $written;
		}

		if ( is_bool( $raw['stored'] ?? null ) ) {
			$data['stored'] = $raw['stored'];
		}

		foreach ( array( 'applied', 'unchanged', 'pending', 'uncertain' ) as $name ) {
			$count = self::batch_count( $raw[ $name ] ?? null );

			if ( null !== $count ) {
				$data[ $name ] = $count;
			}
		}

		$warnings = $raw['warnings'] ?? null;
		$warnings = is_array( $warnings ) ? ApplyResult::known_warnings( $warnings ) : array();

		if ( array() !== $warnings ) {
			$data['warnings'] = $warnings;
		}

		$processed = self::batch_count( $raw['processed'] ?? null );

		if ( null !== $processed ) {
			$data['processed'] = $processed;
		}

		return $data;
	}

	/**
	 * The receipt of a failed or busy batch, handed to Outcome::receipt() which closes it again: the counters of a run are named done (applied drafts), wait (pending drafts) and unsettled (uncertain drafts); skipped is the separately proven unchanged count.
	 *
	 * @param Result $result What the batch approval answered.
	 * @return array<string, mixed>
	 */
	private static function batch_receipt( Result $result ): array {
		$data    = self::batch_data( $result );
		$receipt = array_intersect_key( $data, array_flip( array( 'written', 'stored', 'operation', 'warnings', 'processed' ) ) );
		$counts  = array();

		foreach ( array(
			'applied'   => 'done',
			'unchanged' => 'skipped',
			'pending'   => 'wait',
			'uncertain' => 'unsettled',
		) as $from => $to ) {
			if ( 'unchanged' === $from && 0 === ( $data[ $from ] ?? 0 ) ) {
				continue;
			}
			if ( isset( $data[ $from ] ) ) {
				$counts[ $to ] = $data[ $from ];
			}
		}

		if ( array() !== $counts ) {
			$receipt['counts'] = $counts;
		}

		return $receipt;
	}

	/**
	 * An applied write whose draft result could not be stored is not an empty failure.
	 *
	 * @param Result $result The service result.
	 * @param string $reason The fixed reason word.
	 */
	private static function failed( Result $result, string $reason ): Outcome {
		if ( Result::FAILED !== $result->code || 'applied_not_recorded' !== $result->detail ) {
			return Outcome::refused( Outcome::FAILED, array(), true, $reason );
		}

		return Outcome::refused_with_receipt(
			Outcome::FAILED,
			true,
			$reason,
			array(
				'written'   => 'yes',
				'stored'    => false,
				'operation' => $result->data['operation'] ?? null,
				'warnings'  => $result->data['warnings'] ?? array(),
			)
		);
	}

	/**
	 * The refusal of an input: the name of the field when the detail names one, a fixed word otherwise.
	 *
	 * @param string $detail The detail word of the answer.
	 */
	private static function invalid( string $detail ): Outcome {
		$field = match ( $detail ) {
			'confirm' => 'confirm',
			'model' => 'model',
			'max_tokens' => 'max_tokens',
			'types' => 'types',
			'retention' => 'retention',
			'images' => 'images',
			'image_digest' => 'image_digest',
			'image_reviews' => 'image_reviews',
			'budget' => 'day',
			'prices' => 'input',
			'nothing' => 'enabled',
			'kind' => 'kind',
			'ids', 'id' => 'post_ids',
			'items' => 'items',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
