<?php
/**
 * Records the changed SEO fields of an object, after a successful change, for every way the SEO document can change.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\RevisionLog;
use MagneroSEO\Domain\Portability\TypedRevisionLog;
use MagneroSEO\Infrastructure\Queue\Clock;
use Throwable;

/**
 * MIG11. It listens to TWO actions, and each of them is fired only after a change was really written AND read back. It is not polling and it scans nothing: it runs
 * only when a change happened, and only for the object that changed.
 *
 *  - Names::EVENT_META_WRITTEN, which the repository of the SEO document fires with the object type, the ID, the normalised document before and the normalised
 *    document after (and which this module's engine fires, inside a WriteContext, for its own writes). That is every successful change of the SEO fields of a post or
 *    a term: the editor box, the REST fields, the core meta API, the tools of the MCP server, an import, a CSV file, a bulk edit, a restore and a rollback. They go to
 *    the SEO history (RevisionStore, version 1, scalar values).
 *  - Names::EVENT_DOCUMENT_WRITTEN, which the focus store ("focus": the keyphrases and the cornerstone mark) and the schema entries service ("schema": the entries and
 *    the choice of the post about the templates) fire with the document name, the post ID and the normalised document before (null when the stored one could not be
 *    read) and after, and which the focus target of this module's engine fires for its own writes (the schema writes of the engine go through the service, which
 *    fires it). They go to the typed history (TypedRevisionStore, its own row), with typed values. A write is announced once by exactly one of them, so a change never
 *    makes two revisions.
 *
 *  - The entry says what CHANGED (the fields whose value differs, with the value before and after), who made it (the user of the request; 0 for a schedule or a
 *    command), where it came from and which operation (WriteContext), and when. A change that changed no field makes no entry; a write that failed, was refused, was
 *    stale or changed nothing never fired the action, so it makes none.
 *  - It NEVER breaks the save that it hears about: the action runs after the write is done, every exception is caught here, and nothing is returned or thrown. And a
 *    failure is not hidden either: it is counted for the request (failures()), the action "magneroseo_revision_not_recorded" is fired with the object, and the facade
 *    of this module reports it next to the result of the call that caused it (Code::REVISION_LOST), so a missing revision is never taken for a recorded one.
 *  - The recording is its own compare-and-swap on the revision row of the object (RevisionStore), made AFTER the commit of the change. It is never done inside the
 *    callback of a compare-and-swap of the SEO document (such a callback may run again and must have no effect of its own).
 *
 * What it does not hear, and why that is stated and not covered over: the existing sitemap action of the schema service (Names::EVENT of that service: two digests,
 * which cannot give back the entries before, and it is not fired for a change of a switched off entry) is not used; the typed history is made from the document
 * action above. A change made by something that writes the focus row or the schema row WITHOUT going through the focus store, the schema service or this module's
 * engine (a direct write to the meta table, an import of a file by WordPress itself, a migration of the product) is not announced by anyone and has no revision.
 * The hooks have to be registered (Services::register(): a registration the boot of the plugin owes); until then nothing is recorded, and nothing says it is.
 */
final class RevisionRecorder {

	/**
	 * How many recordings failed in this request.
	 *
	 * @var int
	 */
	private static int $failures = 0;

	/**
	 * Creates the recorder.
	 *
	 * @param RevisionStore      $store The store of the SEO revisions.
	 * @param TypedRevisionStore $typed The store of the typed revisions (focus and schema).
	 * @param Clock              $clock The clock.
	 */
	public function __construct(
		private readonly RevisionStore $store,
		private readonly TypedRevisionStore $typed,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Listens to the change of the SEO document and of the focus and schema documents of a post.
	 */
	public function register(): void {
		add_action( Names::EVENT_META_WRITTEN, array( $this, 'on_meta_written' ), 10, 4 );
		add_action( Names::EVENT_DOCUMENT_WRITTEN, array( $this, 'on_document_written' ), 10, 4 );
	}

	/**
	 * How many recordings failed in this request (a counter of the request, nothing is stored).
	 */
	public static function failures(): int {
		return self::$failures;
	}

	/**
	 * Records one change.
	 *
	 * @param mixed $type   The object type, "post" or "term".
	 * @param mixed $id     The post or term ID.
	 * @param mixed $before The normalised document before.
	 * @param mixed $after  The normalised document after.
	 */
	public function on_meta_written( mixed $type, mixed $id, mixed $before, mixed $after ): void {
		try {
			if ( ! in_array( $type, array( 'post', 'term' ), true ) || ! is_int( $id ) || $id < 1 || ! is_array( $before ) || ! is_array( $after ) ) {
				return;
			}

			$context = WriteContext::current();
			$made    = RevisionLog::make( $this->clock->now(), get_current_user_id(), $context['source'], $context['operation'], self::plain( $before ), self::plain( $after ) );

			if ( null === $made ) {
				return;
			}

			if ( RevisionStore::RECORDED !== $this->store->append( (string) $type, $id, $made ) ) {
				$this->failed( (string) $type, $id );
			}
		} catch ( Throwable ) {
			++self::$failures;
		}
	}

	/**
	 * Records one change of the focus document or of the schema entries of a post.
	 *
	 * @param mixed $document The document name, "focus" or "schema".
	 * @param mixed $id       The post ID.
	 * @param mixed $before   The normalised document before, null when it could not be read.
	 * @param mixed $after    The normalised document after.
	 */
	public function on_document_written( mixed $document, mixed $id, mixed $before, mixed $after ): void {
		try {
			if ( ! is_string( $document ) || ! in_array( $document, TypedRevisionLog::DOCUMENTS, true ) || ! is_int( $id ) || $id < 1 ) {
				return;
			}

			// A document after that is not exactly one of its kind is not a change this recorder can describe: it is a revision that is lost, and it is counted as one.
			if ( null === TypedRevisionLog::values_of( $document, $after ) ) {
				$this->failed( 'post', $id );

				return;
			}

			$context = WriteContext::current();
			$made    = TypedRevisionLog::make( $this->clock->now(), get_current_user_id(), $context['source'], $context['operation'], $document, $before, $after );

			if ( null === $made ) {
				return;
			}

			if ( TypedRevisionStore::RECORDED !== $this->typed->append( $id, $made ) ) {
				$this->failed( 'post', $id );
			}
		} catch ( Throwable ) {
			++self::$failures;
		}
	}

	/**
	 * Counts a recording that did not happen and tells whoever listens.
	 *
	 * @param string $type The object type.
	 * @param int    $id   The object ID.
	 */
	private function failed( string $type, int $id ): void {
		++self::$failures;

		try {
			do_action( 'magneroseo_revision_not_recorded', $type, $id );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * A document reduced to the values a revision keeps (texts and switches); anything else is left out.
	 *
	 * @param array<array-key, mixed> $document A document.
	 * @return array<string, string|bool>
	 */
	private static function plain( array $document ): array {
		$clean = array();

		foreach ( $document as $field => $value ) {
			if ( is_string( $field ) && ( is_string( $value ) || is_bool( $value ) ) ) {
				$clean[ $field ] = $value;
			}
		}

		return $clean;
	}
}
