<?php
/**
 * The stored analysis policy: one option document, changed only by compare-and-swap on its revision.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Policy;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Policy\PolicyDocument;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;

/**
 * Reads and writes the policy document (PolicyDocument) in one non-autoloaded option whose NAME IS GIVEN to the constructor (see PolicyNames); a store without a name is
 * "unwired": it reads nothing, writes nothing, and answers UNAVAILABLE to a save, so nothing can look saved that was not.
 *
 * A write is one compare-and-swap on the exact stored text (OptionDocuments::update()) that also checks the revision: the document is replaced only while the stored one still
 * has the revision the writer read (an absent document has revision 0). A stored document of a later version, or one that is not exactly a document this build wrote, is never
 * replaced (BLOCKED): no silent overwrite of a future, duplicated or damaged value. A write that lost a race to another writer is STALE (the writer reads again), never a
 * silent merge. The callback of the swap has no effect of its own, as the swap may run it more than once.
 */
final class PolicyStore {

	public const SAVED       = 'saved';
	public const UNCHANGED   = 'unchanged';
	public const STALE       = 'stale';
	public const BLOCKED     = 'blocked';
	public const UNAVAILABLE = 'unavailable';
	public const FAILED      = 'failed';

	/**
	 * The state of a store whose option name was not given.
	 */
	public const UNWIRED = 'unwired';

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments  $options Option document access.
	 * @param PolicyNames|null $names   The storage name, null while it is not given.
	 */
	public function __construct( private readonly OptionDocuments $options, private readonly ?PolicyNames $names = null ) {
	}

	/**
	 * Whether the storage name was given.
	 */
	public function wired(): bool {
		return null !== $this->names;
	}

	/**
	 * The stored policy: its state (Document::ABSENT, CURRENT, NEWER, INVALID, or UNWIRED) and the document when it is current.
	 *
	 * @return array{state: string, document: PolicyDocument|null}
	 */
	public function read(): array {
		if ( null === $this->names ) {
			return array(
				'state'    => self::UNWIRED,
				'document' => null,
			);
		}

		$raw   = $this->options->read( $this->names->option );
		$state = PolicyDocument::state( $raw );

		return array(
			'state'    => $state,
			'document' => Document::CURRENT === $state ? PolicyDocument::from_document( $raw ) : null,
		);
	}

	/**
	 * Replaces the stored policy with a document, only while the stored one still has the revision that was read.
	 *
	 * @param PolicyDocument $document          The new document (its revision is the expected one plus one).
	 * @param int            $expected_revision The revision of the stored document that was read; 0 when none was stored.
	 * @return string SAVED, UNCHANGED, STALE, BLOCKED, UNAVAILABLE or FAILED.
	 */
	public function save( PolicyDocument $document, int $expected_revision ): string {
		if ( null === $this->names ) {
			return self::UNAVAILABLE;
		}

		$text = $document->to_document();

		if ( null === $text ) {
			return self::FAILED;
		}

		$stale   = false;
		$blocked = false;
		$status  = $this->options->update(
			$this->names->option,
			static function ( ?string $current ) use ( $text, $expected_revision, &$stale, &$blocked ): string|false {
				$stale   = false;
				$blocked = false;
				$state   = PolicyDocument::state( $current );

				if ( Document::NEWER === $state || Document::INVALID === $state ) {
					$blocked = true;

					return false;
				}

				$stored  = Document::CURRENT === $state ? PolicyDocument::from_document( $current ) : null;
				$present = null === $stored ? 0 : $stored->revision;

				if ( $present !== $expected_revision ) {
					$stale = true;

					return false;
				}

				return $text;
			}
		);

		if ( OptionDocuments::APPLIED === $status ) {
			return self::SAVED;
		}

		if ( OptionDocuments::UNCHANGED === $status ) {
			return self::UNCHANGED;
		}

		if ( OptionDocuments::REFUSED === $status ) {
			return $blocked ? self::BLOCKED : ( $stale ? self::STALE : self::FAILED );
		}

		return self::FAILED;
	}
}
