<?php
/**
 * The focus document of a post (focus keyphrase, additional keyphrases, cornerstone mark) as a target of an operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;

/**
 * Reads and writes the "_magneroseo_focus" row of one post through the Focus contract of the analysis (the same value object the editor box and the
 * analysis tools use): the three fields of an item are "primary" (the focus keyphrase, a text or null), "extra" (the additional keyphrases, a list of
 * texts, empty for none) and "cornerstone" (a flag). The document is rebuilt with Focus::from_input() from what is stored now and the fields the item
 * changes, so every rule of the contract (at most 8 words and 100 characters, at most four additional phrases, no repeats under the rule of the
 * language, no markup) holds for what is written, and the stored text is the one Focus::to_document() makes (the matching key included, under the
 * Turkish or the standard rule of this site).
 *
 * It writes with the same one conditional statement as the SEO document (RowWriter): exact bytes, the row found by its meta_id, the fence of the run.
 *
 * The write does not go through the focus store (which fires its own announcement for an edit of the person): after a row really changed, and only then, this
 * class fires the same product action itself, "magneroseo_document_written" (the document name "focus", the post ID and the normalised focus before and after), inside
 * a WriteContext that names the operation and where the change came from (the source of this target for an apply, a rollback for a take-back). So a change made
 * here makes exactly one revision, with its source and its operation, and an edit of the person makes exactly one, from the store. A handler that throws does not
 * undo the write: the result says the events did not run.
 *
 * A row of a newer version, a damaged one, or two rows are never written (BLOCKED). Terms have no focus document: an item for a term is refused.
 */
final class FocusTarget implements Target {

	/**
	 * Creates the target.
	 *
	 * @param ObjectSupport      $support The supported post types and taxonomies.
	 * @param Clock              $clock   The clock (the lease of a batch is read from it right before the write).
	 * @param string             $source  The WriteContext source of the writes of this target ("import", "restore").
	 * @param ContentLocale|null $locale  The locale of the content of a post: the document of a post is read and written in the locale of that post, in every path; null for the site locale.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Clock $clock,
		private readonly string $source = WriteContext::IMPORT,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * The values the document holds right now for the fields of an item.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return array(
				'status' => 'blocked',
				'code'   => $state['blocked'],
				'values' => array(),
			);
		}

		$values = array();

		foreach ( $item->fields as $field ) {
			$values[ $field->field ] = $state['values'][ $field->field ] ?? null;
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => $values,
		);
	}

	/**
	 * Whether the item can be written in the form it was planned: the three values after build a valid focus, and the post and its document can be written.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return $state['blocked'];
		}

		$patch = array();

		foreach ( $item->fields as $field ) {
			if ( $field->changes() ) {
				$patch[ $field->field ] = $field->after;
			}
		}

		return null === $this->compose( $state['values'], $patch, $state['turkish'] ) ? Code::INVALID_VALUE : '';
	}

	/**
	 * Writes the values after of the item, only while its fields hold the values before.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
		}

		$patch = array();

		foreach ( $item->fields as $field ) {
			if ( ! $field->changes() ) {
				continue;
			}

			$current = $state['values'][ $field->field ] ?? null;

			if ( Canon::same( $current, $field->after ) ) {
				continue;
			}

			if ( ! Canon::same( $current, $field->before ) ) {
				return WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
			}

			$patch[ $field->field ] = $field->after;
		}

		if ( array() === $patch ) {
			return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
		}

		return $this->write( $state, $patch, $fence, $this->source );
	}

	/**
	 * Takes back what the operation wrote: the fields that still hold the value after go back to the value before; the others are left.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
		}

		$patch     = array();
		$fields    = array();
		$conflicts = 0;
		$restored  = 0;

		foreach ( $item->fields as $field ) {
			if ( ! $field->changes() || FieldChange::UNDO_RESTORED === $field->undo ) {
				$fields[] = $field;

				continue;
			}

			$current = $state['values'][ $field->field ] ?? null;

			if ( Canon::same( $current, $field->after ) ) {
				$patch[ $field->field ] = $field->before;
				$fields[]               = $field->with_undo( FieldChange::UNDO_RESTORED );
				++$restored;
			} elseif ( Canon::same( $current, $field->before ) ) {
				$fields[] = $field->with_undo( FieldChange::UNDO_RESTORED );
				++$restored;
			} else {
				$fields[] = $field->with_undo( FieldChange::UNDO_CONFLICT );
				++$conflicts;
			}
		}

		if ( array() === $patch ) {
			if ( 0 === $conflicts ) {
				return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, $fields, '', false );
			}

			return WriteResult::rolled_back( $restored > 0 ? WriteResult::PARTIAL : WriteResult::CONFLICT, Code::FIELD_CONFLICT, $fields, '', false );
		}

		$written = $this->write( $state, $patch, $fence, WriteContext::ROLLBACK );

		if ( WriteResult::WRITTEN !== $written->status ) {
			return $written;
		}

		return WriteResult::rolled_back( $conflicts > 0 ? WriteResult::PARTIAL : WriteResult::RESTORED, $conflicts > 0 ? Code::FIELD_CONFLICT : '', $fields, $written->row_hash, $written->events );
	}

	/**
	 * Judges an item that a run claimed and never settled.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], false );
		}

		$all_after  = true;
		$all_before = true;
		$changed    = 0;

		foreach ( $item->fields as $field ) {
			if ( ! $field->changes() ) {
				continue;
			}

			++$changed;

			$current = $state['values'][ $field->field ] ?? null;

			$all_after  = $all_after && Canon::same( $current, $field->after );
			$all_before = $all_before && Canon::same( $current, $field->before );
		}

		if ( 0 === $changed || $all_before ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		if ( $all_after ) {
			return WriteResult::written( $state['meta_id'], Canon::raw_hash( $state['raw'] ), false );
		}

		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Rebuilds the focus document from what is stored and a patch and writes it with one conditional statement, then announces the change.
	 *
	 * @param array{blocked: string, meta_id: int, raw: string|null, values: array<string, mixed>, post_id: int, turkish: bool} $state  The state that was read.
	 * @param array<string, mixed>                                                                                              $patch  The fields to change.
	 * @param array<string, mixed>                                                                                              $fence  The fence of the batch.
	 * @param string                                                                                                            $source The WriteContext source of the announcement.
	 */
	private function write( array $state, array $patch, array $fence, string $source ): WriteResult {
		$focus = $this->compose( $state['values'], $patch, $state['turkish'] );

		if ( null === $focus ) {
			return WriteResult::of( WriteResult::FAILED, Code::INVALID_VALUE );
		}

		$new_raw = $focus->to_document( $state['turkish'] );
		$result  = RowWriter::put( 'post', $state['post_id'], OwnedData::META_FOCUS, $state['meta_id'], $state['raw'], $new_raw, $fence, $this->clock );

		if ( WriteResult::WRITTEN !== $result->status ) {
			return $result;
		}

		// A write that stands next to a second row (see RowWriter) is not announced: what the document holds now is not known.
		$events = '' === $result->code ? $this->announce( $state['post_id'], $state['values'], $focus, (string) ( $fence['operation'] ?? '' ), $source ) : false;

		return WriteResult::written( $result->ref, $result->row_hash, $events, $result->code );
	}

	/**
	 * Tells the listeners that the focus document of a post changed, after the write: the document name, the post ID and the normalised focus before and after. A
	 * handler that throws does not undo the write.
	 *
	 * @param int                  $post_id   The post ID.
	 * @param array<string, mixed> $before    The values the document held before (primary, extra, cornerstone).
	 * @param Focus                $after     The focus that was written.
	 * @param string               $operation The operation identifier.
	 * @param string               $source    One of WriteContext::SOURCES.
	 * @return bool Whether every handler ran without an error.
	 */
	private function announce( int $post_id, array $before, Focus $after, string $operation, string $source ): bool {
		$now = array(
			'primary'     => null === $after->primary ? null : $after->primary->text,
			'extra'       => array_values( array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $after->extra ) ),
			'cornerstone' => $after->cornerstone,
		);

		if ( Canon::same( $before, $now ) ) {
			return true;
		}

		try {
			WriteContext::run(
				$source,
				$operation,
				static function () use ( $post_id, $before, $now ): void {
					do_action( Names::EVENT_DOCUMENT_WRITTEN, 'focus', $post_id, $before, $now ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The product's own action, named once in Names and fired by the focus store for the same event with the same arguments.
				}
			);
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * The focus a set of values and a patch make, null when the contract of Focus refuses it.
	 *
	 * @param array<string, mixed> $values  The values read.
	 * @param array<string, mixed> $patch   The fields to change.
	 * @param bool                 $turkish Whether the Turkish rule for the letter I applies: the locale of the post the values were read from.
	 */
	private function compose( array $values, array $patch, bool $turkish ): ?Focus {
		$merged  = array_replace( $values, $patch );
		$primary = $merged['primary'] ?? null;
		$extra   = $merged['extra'] ?? array();
		$corner  = $merged['cornerstone'] ?? false;

		if ( ( null !== $primary && ! is_string( $primary ) ) || ! is_array( $extra ) || ! array_is_list( $extra ) || ! is_bool( $corner ) ) {
			return null;
		}

		$result = Focus::from_input( $primary, $extra, $corner, $turkish );

		return $result['focus'];
	}

	/**
	 * Reads the row of the key of the post fresh from the database: the decision about writing it and the three values it holds.
	 *
	 * @param Item $item The item.
	 * @return array{blocked: string, meta_id: int, raw: string|null, values: array<string, mixed>, post_id: int, turkish: bool}
	 */
	private function read( Item $item ): array {
		$empty = array(
			'blocked' => '',
			'meta_id' => 0,
			'raw'     => null,
			'values'  => array(
				'primary'     => null,
				'extra'       => array(),
				'cornerstone' => false,
			),
			'post_id' => $item->object_id,
			'turkish' => false,
		);

		if ( Item::OBJECT_POST !== $item->object_type ) {
			return array_replace( $empty, array( 'blocked' => Code::NOT_SUPPORTED ) );
		}

		$post = $item->object_id > 0 ? get_post( $item->object_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return array_replace( $empty, array( 'blocked' => Code::OBJECT_MISSING ) );
		}

		if ( ! $this->support->supports_post_type( $post->post_type ) ) {
			return array_replace( $empty, array( 'blocked' => Code::NOT_SUPPORTED ) );
		}

		// One answer for the whole item: the document is read, composed and written in the locale of THIS post, so the three never disagree. It is asked for only after the post was found
		// and its type is supported, so a missing, unsupported or unsafe item makes no language call.
		$turkish          = Fold::is_turkish( null === $this->locale ? get_locale() : $this->locale->of( $post ) );
		$empty['turkish'] = $turkish;

		$rows = VerifiedReads::meta_rows_of_object( 'post', $item->object_id, OwnedData::META_FOCUS );

		// A database that could not be asked is not "there is no document": the item is neither judged nor written (Code::READ_FAILED).
		if ( null === $rows ) {
			return array_replace( $empty, array( 'blocked' => Code::READ_FAILED ) );
		}

		if ( count( $rows ) > 1 ) {
			return array_replace( $empty, array( 'blocked' => Code::DUPLICATE_ROWS ) );
		}

		if ( array() === $rows ) {
			return $empty;
		}

		$raw   = $rows[0]['meta_value'];
		$state = Document::decode( $raw, Focus::VERSION )['state'];

		if ( Document::NEWER === $state ) {
			return array_replace( $empty, array( 'blocked' => Code::FUTURE_DOCUMENT ) );
		}

		$focus = Document::CURRENT === $state ? Focus::from_document( $raw, $turkish ) : null;

		if ( null === $focus ) {
			return array_replace( $empty, array( 'blocked' => Code::CORRUPT_DOCUMENT ) );
		}

		return array(
			'blocked' => '',
			'meta_id' => $rows[0]['meta_id'],
			'raw'     => $raw,
			'values'  => array(
				'primary'     => null === $focus->primary ? null : $focus->primary->text,
				'extra'       => array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $focus->extra ),
				'cornerstone' => $focus->cornerstone,
			),
			'post_id' => $item->object_id,
			'turkish' => $turkish,
		);
	}
}
