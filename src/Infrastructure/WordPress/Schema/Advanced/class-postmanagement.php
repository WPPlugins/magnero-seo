<?php
/**
 * The one service that reads, previews and changes the schema entries of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\Diagnostic;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\FieldSet;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Domain\Schema\Advanced\Values;
use Throwable;

/**
 * Read, preview, add, replace and remove the typed schema entries of one post, with no transport: the editor box of the post, an MCP tool and anything else
 * use the same methods and the same rules. Every call asks Rights::post() first (the WordPress right on that very post, then the CONTENT permission),
 * so a caller that is not allowed gets FORBIDDEN and nothing is read or changed. The nonce of a form and the switches of a tool are the transport's own
 * checks at its own boundary; they never replace this one.
 *
 * Reads and previews never write. A change is made from a fresh read of the database row and carries the revision the caller read (20 hexadecimal digits
 * of the canonical document): a stored document that is not at that revision is refused as STALE and the revision of the stored one is given back, so a
 * newer document is never overwritten. A stored document of a newer version or damaged, or two rows of the key, is BLOCKED and never replaced. The write is
 * a compare-and-swap on the exact stored text (PostDocuments), read back before it is called OK. Every entry is read strictly (Entry::read() with
 * $strict): an unknown field, an invalid value, a list over its cap, a half-filled group or item refuses the whole change with issues and writes nothing;
 * a document over 16 entries or 64 KiB is OVER_CAPACITY; nothing is cut.
 *
 * A change is a set of operations applied to the document in one write: "remove" (the identifiers of entries), "upsert" (whole entries; an entry without
 * an "id" is a new one and gets the next free identifier, an entry with the identifier of a stored one replaces it), "add" (types of blank entries to
 * create, for a form that cannot know the identifier) and "templates" ("inherit" or "off"). With $dry the change is only checked and previewed.
 *
 * After a write that really changed what a page can print (the digest of PostDocument::digest() before and after differ) the action Names::EVENT is
 * fired once (by its text, written out in the call because the hook-name check of the plugin tools reads literal names only), after the write was read back, with the object type, the post ID and the two digests, for the sitemap modification tracker. A write that
 * changed nothing meaningful (a switched off entry, the same entry written again) fires nothing. Template changes never fire it: they change the output of
 * many posts at once and no date of any of them is invented.
 *
 * A second action, "magneroseo_document_written", is for the revision history: it is fired once, right after the write was read back, for EVERY change of the
 * stored document of the post (a switched off entry, a changed choice about the templates and the rest included), with the document name ("schema"), the post ID
 * and the stored form of the document before and after (PostDocument::to_array()). It is fired from here and never inside the retry of a compare-and-swap, only
 * when the write was really stored, and never for a change that was refused, stale, blocked, over its capacity, failed or unchanged. A listener that throws does
 * not undo the write and does not stop the caller. What it carries is the choice of THIS post about the templates, never the site's template library.
 */
final class PostManagement {

	/**
	 * The keys of a change.
	 */
	private const KEYS = array( 'remove', 'upsert', 'add', 'templates' );

	/**
	 * Creates the service.
	 *
	 * @param PostDocuments $documents The storage of the schema documents of the posts.
	 * @param AdvancedGraph $graph     The runtime, for the preview of what a document would write.
	 * @param Rights        $rights    Who may read and change the entries of a post.
	 */
	public function __construct(
		private readonly PostDocuments $documents,
		private readonly AdvancedGraph $graph,
		private readonly Rights $rights,
	) {
	}

	/**
	 * What is stored for a post: the state, the revision a change has to carry, the choice about the templates and every entry. Null for a caller that is
	 * not allowed.
	 *
	 * @param int $post_id The post ID.
	 * @return array{post_id: int, state: string, revision: string, writable: bool, templates: string, entries: array<int, array<string, mixed>>, limits: array<string, int>}|null
	 */
	public function snapshot( int $post_id ): ?array {
		if ( ! $this->rights->post( $post_id ) ) {
			return null;
		}

		$basis    = $this->documents->fresh( $post_id );
		$document = $basis['document'];

		return array(
			'post_id'   => $post_id,
			'state'     => $basis['state'],
			'revision'  => $document->revision(),
			'writable'  => PostDocument::BLOCKED !== $basis['state'] && PostDocument::CORRUPT !== $basis['state'],
			'templates' => $document->templates(),
			'entries'   => array_map( static fn ( Entry $entry ): array => $entry->to_array(), $document->entries() ),
			'limits'    => array(
				'entries' => Limits::ENTRIES_PER_POST,
				'bytes'   => Limits::POST_DOCUMENT_BYTES,
			),
		);
	}

	/**
	 * What the stored entries and the templates would write for the post, as the shared validator judges it, with a fixed diagnostic for everything left
	 * out. Reads only.
	 *
	 * @param int $post_id The post ID.
	 */
	public function diagnostics( int $post_id ): Result {
		if ( ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$preview = $this->graph->preview( $post_id );

		return null === $preview ? new Result( Result::NOT_FOUND ) : new Result( Result::OK, array(), '', self::view( $preview ) );
	}

	/**
	 * What the post would write after a change, without storing it. The change is checked like a real one; nothing is written.
	 *
	 * @param int                     $post_id The post ID.
	 * @param array<array-key, mixed> $changes The change.
	 */
	public function preview( int $post_id, array $changes ): Result {
		if ( ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis = $this->documents->fresh( $post_id );

		if ( PostDocument::BLOCKED === $basis['state'] || PostDocument::CORRUPT === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		$made = $this->made( $basis['document'], $changes );

		if ( array() !== $made['issues'] ) {
			return new Result( Result::INVALID, $made['issues'] );
		}

		if ( null === $made['document'] ) {
			return new Result( Result::OVER_CAPACITY );
		}

		$preview = $this->graph->preview( $post_id, $made['document'] );

		return null === $preview ? new Result( Result::NOT_FOUND ) : new Result( Result::OK, array(), $made['document']->revision(), self::view( $preview ) );
	}

	/**
	 * Makes a change: removes, replaces and adds entries and sets the choice about the templates, in one write.
	 *
	 * @param int                     $post_id  The post ID.
	 * @param array<array-key, mixed> $changes  The change: "remove", "upsert", "add" and "templates".
	 * @param string                  $revision The revision of the document the change is based on.
	 * @param bool                    $dry      Whether to only check and preview the change.
	 */
	public function apply( int $post_id, array $changes, string $revision, bool $dry = false ): Result {
		if ( ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis = $this->documents->fresh( $post_id );

		if ( PostDocument::BLOCKED === $basis['state'] || PostDocument::CORRUPT === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		$before = $basis['document'];

		if ( ! hash_equals( $before->revision(), $revision ) ) {
			return new Result( Result::STALE, array(), $before->revision() );
		}

		$made = $this->made( $before, $changes );

		if ( array() !== $made['issues'] ) {
			return new Result( Result::INVALID, $made['issues'] );
		}

		$after = $made['document'];

		if ( null === $after ) {
			return new Result( Result::OVER_CAPACITY );
		}

		if ( $dry ) {
			$preview = $this->graph->preview( $post_id, $after );

			return null === $preview ? new Result( Result::NOT_FOUND ) : new Result( Result::OK, array(), $after->revision(), self::view( $preview ) );
		}

		if ( $after->to_array() === $before->to_array() ) {
			return new Result( Result::UNCHANGED, array(), $before->revision() );
		}

		return $this->store( $post_id, $before, $after, $basis['raw'] );
	}

	/**
	 * Removes entries and nothing else.
	 *
	 * @param int                $post_id   The post ID.
	 * @param array<int, string> $entry_ids The identifiers of the entries.
	 * @param string             $revision  The revision of the document the change is based on.
	 *
	 * @phpstan-param list<string> $entry_ids
	 */
	public function delete( int $post_id, array $entry_ids, string $revision ): Result {
		return $this->apply( $post_id, array( 'remove' => $entry_ids ), $revision );
	}

	/**
	 * Writes the new document and settles what is announced.
	 *
	 * @param int          $post_id The post ID.
	 * @param PostDocument $before  The document the change was based on.
	 * @param PostDocument $after   The document to store.
	 * @param string|null  $raw     The exact stored text the change is based on.
	 */
	private function store( int $post_id, PostDocument $before, PostDocument $after, ?string $raw ): Result {
		$status = $this->documents->save( $post_id, $after, $raw );

		if ( PostDocuments::STALE === $status ) {
			return new Result( Result::STALE, array(), $this->documents->fresh( $post_id )['document']->revision() );
		}

		if ( PostDocuments::OVER_CAPACITY === $status ) {
			return new Result( Result::OVER_CAPACITY );
		}

		if ( PostDocuments::SAVED !== $status ) {
			return new Result( Result::FAILED );
		}

		// The history is told first and on its own: whatever a listener of the sitemap event below does, the revision of a change that stands is not lost to it.
		$this->announce( $post_id, $before, $after );

		$digest_before = $before->digest();
		$digest_after  = $after->digest();

		if ( $digest_before !== $digest_after ) {
			/**
			 * Fires after the schema document of a post was changed by the product, stored and read back, and what a page can print really changed: the
			 * object type ("post"), the post ID, the digest of the printable state before and the digest after (an empty string for none). Never fires
			 * for a write that was refused, stale, blocked or failed, nor for one that left the digest as it was (a switched off entry, the same entry).
			 *
			 * @param string $object_type   Always "post".
			 * @param int    $post_id       The post ID.
			 * @param string $digest_before The digest before.
			 * @param string $digest_after  The digest after.
			 */
			do_action( 'magneroseo_schema_written', 'post', $post_id, $digest_before, $digest_after );
		}

		return new Result( Result::OK, array(), $after->revision() );
	}

	/**
	 * Tells the revision history that the document of a post was changed, after the write was read back.
	 *
	 * @param int          $post_id The post ID.
	 * @param PostDocument $before  The document the change was based on.
	 * @param PostDocument $after   The document that was stored.
	 */
	private function announce( int $post_id, PostDocument $before, PostDocument $after ): void {
		try {
			/**
			 * Fires after the schema document of a post was changed by the product, stored and read back, for every change of what is stored: the document name
			 * ("schema"), the post ID and the stored form of the document before and after. Never fires for a write that was refused, stale, blocked, over its
			 * capacity, failed or unchanged.
			 *
			 * @param string               $document The document name, "schema".
			 * @param int                  $post_id  The post ID.
			 * @param array<string, mixed> $before   The stored form of the document before.
			 * @param array<string, mixed> $after    The stored form of the document after.
			 */
			do_action( 'magneroseo_document_written', 'schema', $post_id, $before->to_array(), $after->to_array() );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Applies a change to a document in memory and reads every entry strictly.
	 *
	 * @param PostDocument            $document The document the change is based on.
	 * @param array<array-key, mixed> $changes  The change.
	 * @return array{document: PostDocument|null, issues: list<Issue>} The new document, null when it would be over its capacity; the issues that refuse the change.
	 */
	private function made( PostDocument $document, array $changes ): array {
		$issues = array();

		foreach ( array_keys( $changes ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				$issues[] = Values::issue( '?', FieldSet::UNKNOWN_FIELD );
			}
		}

		$over = false;

		foreach ( self::list_of( $changes['remove'] ?? null, 'remove', $issues ) as $index => $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
				$issues[] = Values::issue( 'remove.' . $index, Values::INVALID_VALUE );
			} elseif ( null === $document->entry( $id ) ) {
				$issues[] = Values::issue( 'remove.' . $index, 'unknown_entry' );
			} else {
				$document = $document->without( $id );
			}
		}

		foreach ( self::list_of( $changes['upsert'] ?? null, 'upsert', $issues ) as $index => $raw ) {
			if ( is_array( $raw ) && ! array_key_exists( 'id', $raw ) ) {
				$raw['id'] = $document->next_id();
			}

			$read = Entry::read( $raw, false, 'upsert.' . $index, true );

			foreach ( $read['issues'] as $issue ) {
				$issues[] = $issue;
			}

			if ( null === $read['entry'] || array() !== $read['issues'] ) {
				continue;
			}

			$next = $document->with_entry( $read['entry'] );

			if ( null === $next ) {
				$over = true;
			} else {
				$document = $next;
			}
		}

		foreach ( self::list_of( $changes['add'] ?? null, 'add', $issues ) as $index => $type ) {
			$entry = is_string( $type ) ? Entry::blank( $document->next_id(), $type, false ) : null;

			if ( null === $entry ) {
				$issues[] = Values::issue( 'add.' . $index, Values::INVALID_CHOICE );

				continue;
			}

			$next = $document->with_entry( $entry );

			if ( null === $next ) {
				$over = true;
			} else {
				$document = $next;
			}
		}

		if ( array_key_exists( 'templates', $changes ) ) {
			if ( is_string( $changes['templates'] ) && in_array( $changes['templates'], array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true ) ) {
				$document = $document->with_templates( $changes['templates'] );
			} else {
				$issues[] = Values::issue( 'templates', Values::INVALID_CHOICE );
			}
		}

		return array(
			'document' => $over ? null : $document,
			'issues'   => $issues,
		);
	}

	/**
	 * A list of a change, or an empty one (an issue when it is not a list of at most the entries of a post).
	 *
	 * @param mixed             $value  The candidate.
	 * @param string            $path   The path for an issue.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return array<int, mixed>
	 */
	private static function list_of( mixed $value, string $path, array &$issues ): array {
		if ( null === $value || array() === $value ) {
			return array();
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > Limits::ENTRIES_PER_POST ) {
			$issues[] = Values::issue( $path, is_array( $value ) && array_is_list( $value ) ? FieldSet::TOO_MANY : Values::INVALID_TYPE );

			return array();
		}

		return $value;
	}

	/**
	 * A preview as plain data: the nodes that would print, the diagnostics as arrays and the notes.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, diagnostics: list<Diagnostic>, public: bool, notes: list<string>, state: string, templates: list<string>} $preview What the runtime answered.
	 * @return array<string, mixed>
	 */
	private static function view( array $preview ): array {
		return array(
			'state'       => $preview['state'],
			'public'      => $preview['public'],
			'nodes'       => $preview['nodes'],
			'diagnostics' => array_map( static fn ( Diagnostic $diagnostic ): array => $diagnostic->to_array(), $preview['diagnostics'] ),
			'notes'       => $preview['notes'],
			'templates'   => $preview['templates'],
			'types'       => Types::names(),
		);
	}
}
