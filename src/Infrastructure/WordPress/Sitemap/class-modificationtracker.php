<?php
/**
 * Watches the writes that change what a published post shows, and keeps its modification record for the sitemap lastmod.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Sitemap\Lastmod;
use MagneroSEO\Domain\Sitemap\MeaningfulChange;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressPublication;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names as SchemaNames;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostDocuments;
use RuntimeException;
use Throwable;
use WP_Post;

/**
 * Keeps the modification record (ModificationStore) of PUBLISHED posts of viewable types in step with their meaningful changes
 * (MeaningfulChange), so that the lastmod of a sitemap entry moves when the page output moved and stays still when it did not.
 * It is a base service (Bootstrap registers it whatever the sitemap switch says): the records are written while the sitemap is
 * off too, so a switch that is turned on later does not publish a stale date. The cost of that choice is the writes below, one
 * row of 128 bytes per published post that had a meaningful change, never a read on the front end, never a cron event, never a scan
 * of the posts. Nothing here outputs anything: the sitemap stays off while its switch is off.
 *
 * The events, all of them after the change was stored:
 *
 *  - wp_after_insert_post, the one hook of WordPress that gives the post before and after a save, with its terms and meta stored
 *    (the classic editor, the block editor's REST save, quick and bulk edit, WP-CLI, the scheduled publication): the fingerprint
 *    of the post before is compared with the one after. A difference is a meaningful change (stamped). No difference is a save
 *    that changed nothing, and then the record is settled in one compare-and-swap on the exact stored text: a post that has no
 *    record yet gets the date it had before the save pinned as its record, so that the later modification time of WordPress
 *    cannot move its lastmod; a record of the very same state is left alone and nothing is written; a record of ANOTHER state
 *    (the post changed while the product was not watching, or in a way that announced nothing) is replaced with the state and the
 *    clock, the time the change was seen. A new post (not an update) is not stamped: it has the modification time of WordPress
 *    until its first meaningful change.
 *  - magneroseo_meta_written, fired by MetaRepository after a write of the SEO document that succeeded and changed the
 *    normalised document: the REST route, the metabox, the meta API of the protected key, WP-CLI and the MCP tools all end in that
 *    one place. The normalised documents before and after are compared again here, so a write that changed nothing meaningful
 *    never moves a date. A refused, blocked, denied or failed write never reaches it.
 *  - added, updated and deleted post meta of the featured image ("_thumbnail_id"), of the SEO document when a writer other
 *    than MetaRepository changed it (a plain add of the key, or a direct meta write) and of the advanced schema document when a
 *    writer other than the product's own storage (PostDocuments) changed it. For the featured image and the SEO document such an
 *    event cannot tell what the state was before, so it is compared with the recorded fingerprint instead, and with no record it
 *    counts as a change. For the schema document the core action that comes BEFORE each write (add_post_meta, update_post_meta,
 *    delete_post_meta, which the by-mid functions fire too) is watched: the digest of the stored state is captured then, and paired
 *    with the digest read again after the write (added_/updated_/deleted_post_meta). A difference is evidence of a change and stamps
 *    with the clock; the same digest changes nothing (an edit of a switched off entry, a write while the schema switch is off); a
 *    state before that is damaged, blocked or has several rows, or no pairing at all, gives no evidence and is settled like an
 *    event that cannot tell the state before. At most MAX_WATCHED posts are watched at once, a write that begins forgets what an
 *    earlier write of the same post left, and a pairing is used once;
 *  - the action of the advanced schema (SchemaNames::EVENT), fired by the product after it wrote the schema document of a post and
 *    read it back, and only when what the page prints changed: it carries only the digests before and after. The digest is
 *    read again from the post as it is stored now, and the event is believed only when its digest after is that one; the
 *    two digests then give the fingerprints before and after, and a difference is stamped. An event whose digest after is
 *    not the stored one (a newer write already replaced it, or the schema is switched off) is settled like any other event
 *    that cannot tell the state before. The core meta actions that the product's own insert of that row fires first are
 *    ignored (PostDocuments::is_writing()): they come before the read back, and the insert may still be taken back.
 *  - magneroseo_commerce_changed, fired by the shop module after it saw data that feeds a public fact of a product (price, availability,
 *    brand, identifiers, variants, images). It carries no value and no state before, so it is an event that cannot tell the state
 *    before: the facts are read again (the commerce digest) and the product is settled against its record, exactly as a foreign write of
 *    the SEO document is; with no record it counts as a change, with the same digest it moves nothing;
 *  - before_delete_post and deleted_post, only to ignore the meta rows that WordPress deletes together with a post: nothing is
 *    written for a post that is being deleted.
 *
 * Three calls come from the propagation of the schema output (PropagationHandler, in bounded background batches) and not from a hook of WordPress: propagated() for a commit of the
 * template library (the caller proved or not, per page, that the template nodes differ before and after, and gives the time of the commit, which is the date), switched() for a switch of
 * the schema module and observe() for a page whose terms changed or lost a term a template depends on. They are the only way a change that no event of the post announces reaches the date.
 *
 * What is tracked is a published post of a viewable type other than the media library (a bbPress topic in its confirmed public closed status counts as published,
 * see BbPressPublication; the other events of the tracker still start from the post as it is stored); every other status (drafts, scheduled,
 * pending, private, trash, the "inherit" status of revisions and autosaves) and every other type is skipped, and a post that
 * becomes published is a meaningful change by its status. What counts as meaningful is MeaningfulChange; comments, the
 * content that a page builder keeps outside the post and the settings of the site are not seen. One recipe serves every path: all of
 * them read the same state (the post row, the SEO document, the featured image, the digest of the advanced schema document, the digest of the template
 * nodes and the digest of the shop facts) and make the fingerprint with the same function, so no path can record a state that another path would call
 * different. The digests come from readers that the bootstrap gives (each is empty while what it reads is off or says nothing about the page, because
 * what no page prints is no change of a page); without a reader the digest is always empty.
 *
 * Limits of the watching of the schema document, stated exactly: only writes that go through the meta functions of WordPress are seen. A direct
 * SQL write, an import that bypasses the meta API, delete_post_meta_by_key (it names no post: the actions carry the post 0), a rename of the key
 * of a row by update_metadata_by_mid away from the schema key (the actions carry the new key), and a write that WordPress itself refuses or that
 * changes nothing (no "after" action) are not seen; a pairing that cannot be made is never turned into evidence.
 *
 * What the template library does to a page is a site wide state: a template that starts or stops matching a post (the library changed, or the post got
 * or lost a term, or the term was deleted) changes what its page prints without any event of the post. The propagation (see above) carries those to the
 * date, bounded and in the background, so there is a delay between the change and the date (the date it gets is the time of the change, never the time
 * the batch ran); what is NOT seen: a library written by a path that does not go through the template storage (it is seen late, by the next event of each
 * page, or by the propagation that finds the library other than the one a task was made for), the nodes of the shop and local business modules and the core
 * graph (they are not part of the template digest), and a template whose effect only changes through the facts of a page that no event announces.
 *
 * A record that an older recipe made (the recipe 1, 2, 3 or 4) is settled by the store inside its compare-and-swap (see ModificationRecord):
 * every stamp and every settling of a save that changed nothing (stamp() and reconciled(), the only two ways the tracker writes on an event of the
 * post) hands in the exact evidence map of the recipes 1 to 4 (MeaningfulChange::historical_fingerprints()), computed once from the very post, SEO document,
 * featured image, schema digest and template digest that the fingerprint of the event is made from (the digest of the shop facts is read by the recipe 5 only,
 * the current one, so no older recipe is given it); the store's callback picks, from the record it finds in the
 * row at that moment, the fingerprint of the recipe of that record. So a save that changed nothing keeps the date of an old record, adding a
 * recipe moves no date, a record of the recipe 2 is never compared with a recipe 1 hash (the recipe 2 includes the schema digest, the recipe 1
 * does not) and no path decides a recipe before the compare-and-swap. What only a newer recipe sees (the schema digest for a record of the recipe
 * 1, the advanced robots fields for a record of either of the first two, the template digest for a record of the first three, the shop digest for any older one) is adopted at that old date when an event does not prove a change, and so is the first
 * appearance of those themselves, every one of them empty for a page nothing touches. An event that does prove a change (the product's own schema announcement,
 * a post row that differs before and after, a write of the SEO document by the repository whose normalised document before and after differ,
 * the robots fields included) is stamped with the clock; a write that changed nothing, a refused, blocked, failed or dry-run write (none of
 * them reaches an event) and a document that is the same before and after is not. A foreign write of the SEO document that cannot tell the
 * state before (a plain update of the key) is compared with the record: with a record of the current recipe a robots field it changed gives
 * another fingerprint and is stamped, while with a record of an older recipe the robots fields it changed are adopted at the old date, because
 * what the document was before the write is not known and a change time must not be invented.
 *
 * Failure is quiet and safe: no handler throws into the save that called it, every write is a compare-and-swap of one exact row
 * (see ModificationStore), a stored record that is not this version's to replace is left alone and the sitemap falls back to the
 * modification time of WordPress, and the outcome of the last event (written, unchanged, refused, conflict, corrupt, failed, or
 * skipped) is kept for outcome(), for a caller that wants to look (an action callback answers nothing). A change that happened while the product was not running (the plugin
 * deactivated, a direct database write, hooks removed) is not seen until the next event of the post (any save of it, even one
 * that changes nothing), and is then stamped with the time it was seen, never with an invented date.
 *
 * A digest of the template nodes that could not be read is not "no template output": the state says templates_known false, and fingerprint() throws for it, so
 * no event can compare or write a fingerprint made of a template digest that is unknown (the event ends as FAILED and the next event of the page recovers).
 *
 * @phpstan-type State array{post: object, document: array<string, string|bool>, thumbnail: int, advanced: string, known: bool, templates: string, templates_known: bool, commerce: string, commerce_known: bool}
 */
final class ModificationTracker {

	/**
	 * Nothing was looked at or written: the post is not a tracked one, or the event is not one that matters.
	 */
	public const SKIPPED = 'skipped';

	/**
	 * The post meta key of the featured image.
	 */
	private const THUMBNAIL_KEY = '_thumbnail_id';

	/**
	 * The kinds of meta event that carry the new value of the SEO document, as they are told apart.
	 */
	private const ADDED   = 'added';
	private const UPDATED = 'updated';
	private const DELETED = 'deleted';

	/**
	 * The most posts whose schema write is watched at once (the entries of the ones that never got their "after" action are the first to go).
	 */
	private const MAX_WATCHED = 16;

	/**
	 * The posts that WordPress is deleting right now, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	/**
	 * The schema digest that was stored when a write of the schema document of a post began (a write of another origin than the product's own storage), by post ID, with the
	 * kind of the write: null for a state that was not readable. At most MAX_WATCHED posts; a write forgets what an earlier one of the same post left, and the action after the
	 * write uses its entry once.
	 *
	 * @var array<int, array{kind: string, before: string|null}>
	 */
	private array $watching = array();

	/**
	 * The outcome of the last event that reached a handler: a ModificationStore status, or SKIPPED.
	 *
	 * @var string
	 */
	private string $outcome = self::SKIPPED;

	/**
	 * Creates the tracker.
	 *
	 * @param ModificationStore $store   The store of the records.
	 * @param Closure           $state   Answers the current state of a post that is tracked, with the ID and whether the digest of the template nodes is wanted (false when the caller brings its own); null for a post that is not: array{post: object, document: array<string, string|bool>, thumbnail: int, advanced?: string, known?: bool, templates?: string, templates_known?: bool, commerce?: string, commerce_known?: bool}|null (a state without a digest has an empty one, and a digest is known unless it says otherwise; a template digest that is present but not a text, or whose templates_known is not literally true, is unknown).
	 * @param Closure           $changed Called with nothing after a record was written, so that what was kept from the sitemap is forgotten.
	 *
	 * @phpstan-param Closure(int, bool): (array{post: object, document: array<string, string|bool>, thumbnail: int, advanced?: mixed, known?: mixed, templates?: mixed, templates_known?: mixed, commerce?: mixed, commerce_known?: mixed}|null) $state
	 */
	public function __construct(
		private readonly ModificationStore $store,
		private readonly Closure $state,
		private readonly Closure $changed,
	) {
	}

	/**
	 * The tracker of this site: the state of a post is read from WordPress.
	 *
	 * @param ModificationStore $store     The store of the records.
	 * @param Closure           $changed   Called with nothing after a record was written (the keeper of the sitemap windows forgets what it kept).
	 * @param Closure|null      $advanced  Gives the digest of the advanced schema document of a post that a page prints, with the post ID: an empty text for none (also while the schema switch is off), null when the stored document can not be read (damaged, blocked or several rows: it prints nothing, and what it was before is unknown); a null reader for a site without the advanced schema.
	 * @param Closure|null      $templates Gives the digest of the nodes that the schema templates make a page print (TemplateEffects::digest()), with the post ID: an empty text for none, null when it could not be read (the state is then unknown, never none); a null reader for a site without templates.
	 * @param Closure|null      $commerce  Gives the digest of the facts a product page states (CommerceDigest::reader()), with the post ID: an empty text for none, null when the facts could not be read; a null reader for a site without the shop module.
	 *
	 * @phpstan-param (Closure(int): (string|null))|null $advanced
	 * @phpstan-param (Closure(int): (string|null))|null $templates
	 * @phpstan-param (Closure(int): (string|null))|null $commerce
	 */
	public static function for_site( ModificationStore $store, Closure $changed, ?Closure $advanced = null, ?Closure $templates = null, ?Closure $commerce = null ): self {
		return new self( $store, static fn ( int $post_id, bool $with_templates = true ): ?array => self::read_state( $post_id, $advanced, $with_templates ? $templates : null, $commerce ), $changed );
	}

	/**
	 * Hooks the events. Hooking them again changes nothing.
	 */
	public function register(): void {
		add_action( 'wp_after_insert_post', array( $this, 'after_insert' ), 10, 4 );
		add_action( 'magneroseo_meta_written', array( $this, 'document_written' ), 10, 4 );
		add_action( SchemaNames::EVENT, array( $this, 'schema_written' ), 10, 4 );
		add_action( 'magneroseo_commerce_changed', array( $this, 'commerce_changed' ), 10, 4 );
		add_action( 'add_post_meta', array( $this, 'before_meta_added' ), 10, 3 );
		add_action( 'update_post_meta', array( $this, 'before_meta_updated' ), 10, 4 );
		add_action( 'delete_post_meta', array( $this, 'before_meta_deleted' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'meta_added' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'meta_updated' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'meta_deleted' ), 10, 4 );
		add_action( 'before_delete_post', array( $this, 'deleting' ), 10, 1 );
		add_action( 'deleted_post', array( $this, 'deleted' ), 10, 1 );
	}

	/**
	 * A post was saved with its terms and meta: compares what it was with what it is.
	 *
	 * @param mixed $post_id The post ID.
	 * @param mixed $post    The post after the save (not used: the state is read again).
	 * @param mixed $update  Whether an existing post was updated (false for a new post).
	 * @param mixed $before  The post before the save, null for a new post.
	 */
	public function after_insert( mixed $post_id = 0, mixed $post = null, mixed $update = false, mixed $before = null ): void {
		unset( $post );

		$this->run( fn (): string => $this->saved( self::id( $post_id ), $update, $before ) );
	}

	/**
	 * Runs the work of one event and keeps its outcome. An exception is never thrown into the save, the meta write or the delete that
	 * fired the event: it is a FAILED outcome, and the sitemap falls back to the modification time of WordPress for that post.
	 *
	 * @param Closure $work Does the work and answers its outcome.
	 */
	private function run( Closure $work ): void {
		try {
			$this->outcome = $work();
		} catch ( Throwable ) {
			$this->outcome = ModificationStore::FAILED;
		}
	}

	/**
	 * What a save of a post means: a meaningful change, a save that changed nothing, or nothing that is tracked.
	 *
	 * @param int   $id     The post ID, 0 for none.
	 * @param mixed $update Whether an existing post was updated.
	 * @param mixed $before The post before the save, null for a new post.
	 */
	private function saved( int $id, mixed $update, mixed $before ): string {
		if ( true !== $update || 0 === $id || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		// Only the post row differs before and after a save: the SEO document (the robots fields included), the featured image and the schema digest are the ones stored now, and a change of any of
		// them is announced by its own event. So a save that changed nothing of the row can not make a schema-blind fingerprint out of a schema-aware state.
		$current = self::fingerprint( $state );

		if ( ! is_object( $before ) ) {
			return $this->stamp( $id, $state, $state['document'], false );
		}

		if ( self::fingerprint( $state, $before ) !== $current ) {
			return $this->stamp( $id, $state, $state['document'], true );
		}

		return $this->reconciled( $id, $state, $before );
	}

	/**
	 * The SEO document of a post was written by the product and read back: a meaningful change only when the normalised documents differ.
	 *
	 * @param mixed $object_type "post" or "term"; only posts are tracked.
	 * @param mixed $post_id     The post ID.
	 * @param mixed $before      The normalised document before.
	 * @param mixed $after       The normalised document after.
	 */
	public function document_written( mixed $object_type = '', mixed $post_id = 0, mixed $before = array(), mixed $after = array() ): void {
		$this->run( fn (): string => $this->written( $object_type, self::id( $post_id ), $before, $after ) );
	}

	/**
	 * What a written SEO document means.
	 *
	 * @param mixed $object_type "post" or "term".
	 * @param int   $id          The post ID, 0 for none.
	 * @param mixed $before      The normalised document before.
	 * @param mixed $after       The normalised document after.
	 */
	private function written( mixed $object_type, int $id, mixed $before, mixed $after ): string {
		if ( 'post' !== $object_type || 0 === $id || ! is_array( $before ) || ! is_array( $after ) || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		return $this->compared( $id, $before, $after );
	}

	/**
	 * The advanced schema document of a post was written by the product, stored and read back, and what its page prints changed.
	 *
	 * @param mixed $object_type "post"; only posts are tracked.
	 * @param mixed $post_id     The post ID.
	 * @param mixed $before      The digest of what the page printed before (an empty text for nothing).
	 * @param mixed $after       The digest after.
	 */
	public function schema_written( mixed $object_type = '', mixed $post_id = 0, mixed $before = '', mixed $after = '' ): void {
		$this->run( fn (): string => $this->schema_changed( $object_type, self::id( $post_id ), $before, $after ) );
	}

	/**
	 * What a written schema document means. The event carries only digests, so the post is read again: the event is a proof of a change only when its digest after is the one
	 * that is stored now (the state that is stamped is the stored one, never the one the event describes). Any other answer is an event whose state before is not known
	 * for this state, and is settled like one.
	 *
	 * @param mixed $object_type "post" or "term".
	 * @param int   $id          The post ID, 0 for none.
	 * @param mixed $before      The digest before.
	 * @param mixed $after       The digest after.
	 */
	private function schema_changed( mixed $object_type, int $id, mixed $before, mixed $after ): string {
		if ( 'post' !== $object_type || 0 === $id || ! is_string( $before ) || ! is_string( $after ) || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		if ( $after !== $state['advanced'] ) {
			return $this->stamp( $id, $state, $state['document'], false );
		}

		if ( self::fingerprint( $state, null, null, $before ) === self::fingerprint( $state, null, null, $after ) ) {
			return ModificationStore::UNCHANGED;
		}

		return $this->stamp( $id, $state, $state['document'], true );
	}

	/**
	 * The core action that comes before a row of post meta is added: when it is the schema document, the digest that is stored now is kept for the action after the write.
	 *
	 * @param mixed $object_id The post ID.
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The value that is about to be stored (not looked at).
	 */
	public function before_meta_added( mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $value );

		$this->watch( self::ADDED, $object_id, $meta_key );
	}

	/**
	 * The core action that comes before a row of post meta is updated (also by its ID).
	 *
	 * @param mixed $meta_id   The ID of the row (not looked at).
	 * @param mixed $object_id The post ID.
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The value that is about to be stored (not looked at).
	 */
	public function before_meta_updated( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id, $value );

		$this->watch( self::UPDATED, $object_id, $meta_key );
	}

	/**
	 * The core action that comes before rows of post meta are deleted (also by their ID).
	 *
	 * @param mixed $meta_ids  The IDs of the rows (not looked at).
	 * @param mixed $object_id The post ID (0 when a key is deleted for every post: that write names no post and is not seen).
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The value of the rows to delete (not looked at).
	 */
	public function before_meta_deleted( mixed $meta_ids = array(), mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_ids, $value );

		$this->watch( self::DELETED, $object_id, $meta_key );
	}

	/**
	 * Keeps the digest of the schema document of a post as it is stored before a write of another origin than the product's own storage. Nothing here may throw into the
	 * write, set an outcome or read more than the one state of the post: a failure only means that the write has no pairing.
	 *
	 * @param string $kind      ADDED, UPDATED or DELETED.
	 * @param mixed  $object_id The post ID.
	 * @param mixed  $meta_key  The meta key.
	 */
	private function watch( string $kind, mixed $object_id, mixed $meta_key ): void {
		$id = self::id( $object_id );

		if ( 0 === $id || ! is_string( $meta_key ) || OwnedData::META_SCHEMA !== $meta_key || isset( $this->deleting[ $id ] ) || PostDocuments::is_writing() ) {
			return;
		}

		// A write that begins forgets what an earlier one of this post left: a write that failed after this action never paired, and its entry must not be used for another.
		unset( $this->watching[ $id ] );

		try {
			$state = $this->tracked( $id );

			if ( null === $state ) {
				return;
			}

			// The oldest entry goes first (array_shift would renumber the post IDs that are the keys).
			if ( count( $this->watching ) >= self::MAX_WATCHED ) {
				$oldest = array_key_first( $this->watching );

				if ( null !== $oldest ) {
					unset( $this->watching[ $oldest ] );
				}
			}

			$this->watching[ $id ] = array(
				'kind'   => $kind,
				'before' => $state['known'] ? $state['advanced'] : null,
			);
		} catch ( Throwable ) {
			unset( $this->watching[ $id ] );
		}
	}

	/**
	 * The meta action of a row that was added.
	 *
	 * @param mixed $meta_id   The ID of the row (not looked at).
	 * @param mixed $object_id The post ID.
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The value that was added.
	 */
	public function meta_added( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id );

		$this->run( fn (): string => $this->meta_event( self::ADDED, $object_id, $meta_key, $value ) );
	}

	/**
	 * The meta action of a row that was updated.
	 *
	 * @param mixed $meta_id   The ID of the row (not looked at).
	 * @param mixed $object_id The post ID.
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The new value.
	 */
	public function meta_updated( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id );

		$this->run( fn (): string => $this->meta_event( self::UPDATED, $object_id, $meta_key, $value ) );
	}

	/**
	 * The meta action of rows that were deleted.
	 *
	 * @param mixed $meta_ids  The IDs of the rows (not looked at).
	 * @param mixed $object_id The post ID.
	 * @param mixed $meta_key  The meta key.
	 * @param mixed $value     The value of the deleted row (not looked at).
	 */
	public function meta_deleted( mixed $meta_ids = array(), mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_ids, $value );

		$this->run( fn (): string => $this->meta_event( self::DELETED, $object_id, $meta_key, null ) );
	}

	/**
	 * The outcome of the last event that reached a handler: WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED of the store, or
	 * SKIPPED when nothing was looked at or written. For tests and for diagnostics; nothing decides on it.
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * The shop module saw data that feeds a public fact of a product. The action carries no value and no state before (it says so itself), so the event is settled like any other that cannot
	 * tell the state before: the facts are read again, and the record is compared with the state now. With no record it counts as a change, with the digest the record holds it moves nothing, and
	 * a record of an older recipe adopts the new digest at its old date (what the older recipe could not see is not given a date that was never seen).
	 *
	 * @param mixed $post_id  The ID of the product post (the product of a variation, never the variation's own ID).
	 * @param mixed $provider The shop plugin (not used: the facts are read through the shop module).
	 * @param mixed $facts    The fixed words of the facts the changed data feeds (not used).
	 * @param mixed $origins  The fixed words of where the change was seen (not used).
	 */
	public function commerce_changed( mixed $post_id = 0, mixed $provider = '', mixed $facts = array(), mixed $origins = array() ): void {
		unset( $provider, $facts, $origins );

		$this->run( fn (): string => $this->commerce_observed( self::id( $post_id ) ) );
	}

	/**
	 * What a change of the data of a product means.
	 *
	 * @param int $id The post ID, 0 for none.
	 */
	private function commerce_observed( int $id ): string {
		if ( 0 === $id || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		// The facts could not be read now: what the page states is not known, and nothing is guessed from that (a date would move for nothing, or stay for something).
		if ( ! $state['commerce_known'] ) {
			return ModificationStore::FAILED;
		}

		return $this->stamp( $id, $state, $state['document'], false );
	}

	/**
	 * A commit of the schema template library changed (or not) what the page of a post prints, and the date of that change is the time of the commit. Called by the propagation, one page at a
	 * time, never by a hook: the caller compared the template nodes of the page under the library before and after, and brings the digest of the nodes after ($templates) and the proof.
	 *
	 * Idempotent: the date is the time of the commit and the record is replaced only when its fingerprint differs, so a retry, a repeated batch or a crash in the middle of a walk writes nothing
	 * the second time, and a date never moves back or into the future (see ModificationRecord::propagate()).
	 *
	 * @param int    $post_id   The post ID.
	 * @param int    $at        The time of the commit, Unix seconds.
	 * @param bool   $proof     Whether the template nodes of the page differ before and after the commit.
	 * @param string $templates The digest of the template nodes of the page under the library after the commit (TemplateEffect::digest()), an empty text for none.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT, FAILED or SKIPPED.
	 */
	public function propagated( int $post_id, int $at, bool $proof, string $templates ): string {
		$this->run( fn (): string => $this->propagating( $post_id, $at, $proof, $templates, false ) );

		return $this->outcome;
	}

	/**
	 * The schema module was switched on or off, and the date of what that did to the page of a post is the time of the switch. Called by the propagation, one page at a time. Switched on, a page that
	 * now prints anything from the schema (its own entries, the templates) changed at the time of the switch; switched off, the record is compared with the state now and a page that printed
	 * something and prints nothing now is a change that is stamped with the clock (the state before is not read: the module is off). Idempotent, like propagated().
	 *
	 * @param int  $post_id The post ID.
	 * @param int  $at      The time of the switch, Unix seconds.
	 * @param bool $on      The new state of the schema module.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT, FAILED or SKIPPED.
	 */
	public function switched( int $post_id, int $at, bool $on ): string {
		$this->run( fn (): string => $this->propagating( $post_id, $at, $on, null, true ) );

		return $this->outcome;
	}

	/**
	 * A post whose page may have changed without any event of the post (it got or lost a term a template depends on, or the term was deleted): the state is read again and the record is
	 * compared with it, exactly as for an event that cannot tell the state before. With no record it counts as a change, with the same state it moves nothing.
	 *
	 * @param int $post_id The post ID.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT, FAILED or SKIPPED.
	 */
	public function observe( int $post_id ): string {
		$this->run( fn (): string => $post_id < 1 || isset( $this->deleting[ $post_id ] ) ? self::SKIPPED : $this->observed( $post_id, null ) );

		return $this->outcome;
	}

	/**
	 * Records the effect of a propagated change on one post, dated by the time of the change.
	 *
	 * @param int         $id        The post ID.
	 * @param int         $at        The time of the change, Unix seconds.
	 * @param bool        $proof     Whether the change is proven for this page; for a switch, whether it was switched on (a page that prints something then is a change).
	 * @param string|null $templates The digest of the template nodes to use, null to read the live one (a switch).
	 * @param bool        $toggled   Whether this is a switch of the module (the proof is then what the page prints now).
	 */
	private function propagating( int $id, int $at, bool $proof, ?string $templates, bool $toggled ): string {
		if ( $id < 1 || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		$state = $this->tracked( $id, null === $templates );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		// The digest that the caller supplies is a typed text the caller proved: it replaces the live component and makes it known. Without one, a live template digest that was unknown stays unknown.
		if ( null !== $templates ) {
			$state['templates']       = $templates;
			$state['templates_known'] = true;
		}

		if ( $toggled ) {
			$proof = $proof && ( '' !== $state['advanced'] || '' !== $state['templates'] );
		}

		$columns = get_object_vars( $state['post'] );

		return $this->settled( $this->store->propagate( $id, self::fingerprint( $state ), $at, $proof, self::evidence( $state, $state['document'] ), Lastmod::timestamp( $columns['post_modified_gmt'] ?? null ) ) );
	}

	/**
	 * WordPress starts to delete a post: its meta rows go with it and are no event.
	 *
	 * @param mixed $post_id The post ID.
	 */
	public function deleting( mixed $post_id = 0 ): void {
		$id = self::id( $post_id );

		if ( $id > 0 ) {
			$this->deleting[ $id ] = true;
		}
	}

	/**
	 * WordPress finished deleting a post.
	 *
	 * @param mixed $post_id The post ID.
	 */
	public function deleted( mixed $post_id = 0 ): void {
		unset( $this->deleting[ self::id( $post_id ) ] );
	}

	/**
	 * One meta event: the featured image, the SEO document written by somebody else than MetaRepository, or the advanced schema document written by somebody else
	 * than the product's own storage; every other key is nothing.
	 *
	 * @param string $kind      ADDED, UPDATED or DELETED.
	 * @param mixed  $object_id The post ID.
	 * @param mixed  $meta_key  The meta key.
	 * @param mixed  $value     The value that was stored (null for a delete).
	 */
	private function meta_event( string $kind, mixed $object_id, mixed $meta_key, mixed $value ): string {
		$id = self::id( $object_id );

		if ( ! is_string( $meta_key ) || 0 === $id || ( self::THUMBNAIL_KEY !== $meta_key && MetaRepository::KEY !== $meta_key && OwnedData::META_SCHEMA !== $meta_key ) || isset( $this->deleting[ $id ] ) ) {
			return self::SKIPPED;
		}

		if ( self::THUMBNAIL_KEY === $meta_key ) {
			return $this->observed( $id, null );
		}

		// The schema document: the product announces its own writes after reading them back (the action of the advanced schema), and the insert of its row fires this core
		// action first, before the read back and before a duplicate is taken back, so it is not a change yet. A writer of another origin is paired with the digest that was
		// kept before the write (see schema_observed()); the digest after is the one stored now, read again, never taken from the action.
		if ( OwnedData::META_SCHEMA === $meta_key ) {
			if ( PostDocuments::is_writing() ) {
				return self::SKIPPED;
			}

			$pair = $this->watching[ $id ] ?? null;

			unset( $this->watching[ $id ] );

			return $this->schema_observed( $id, $kind, $pair );
		}

		// The repository announces its own writes after reading them back, with the document before and after.
		if ( MetaRepository::is_writing() ) {
			return self::SKIPPED;
		}

		$after = self::DELETED === $kind ? array() : MetaSchema::from_stored( $value );

		return self::ADDED === $kind ? $this->compared( $id, array(), $after ) : $this->observed( $id, $after );
	}

	/**
	 * A write of the schema document by somebody else than the product's own storage, with what was kept before it. Evidence of a change exists only when the write is paired
	 * with a digest that was read before it (the same kind of write, the state before readable) and the digest read now is another: then the page output changed, and the
	 * record is stamped with the clock. The same digest leaves the date alone (an edit of a switched off entry, a write while the schema switch is off: the digest is the empty
	 * text on both sides then). Anything else (no pairing, another kind of write, a state before that was damaged, blocked or had several rows) is not evidence, and the event is
	 * settled like one that cannot tell the state before: the store compares the state with its record.
	 *
	 * @param int                       $id   Post ID.
	 * @param string                    $kind ADDED, UPDATED or DELETED.
	 * @param array<string, mixed>|null $pair What was kept before the write, null for none.
	 *
	 * @phpstan-param array{kind: string, before: string|null}|null $pair
	 */
	private function schema_observed( int $id, string $kind, ?array $pair ): string {
		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		if ( null === $pair || $pair['kind'] !== $kind || null === $pair['before'] ) {
			return $this->stamp( $id, $state, $state['document'], false );
		}

		if ( $pair['before'] === $state['advanced'] ) {
			return ModificationStore::UNCHANGED;
		}

		return $this->stamp( $id, $state, $state['document'], true );
	}

	/**
	 * A change of the SEO document with a known state before: stamped when the normalised documents give another fingerprint.
	 *
	 * @param int                        $id     Post ID.
	 * @param array<string, string|bool> $before The document before.
	 * @param array<string, string|bool> $after  The document after.
	 */
	private function compared( int $id, array $before, array $after ): string {
		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		// The digests are the ones stored now on both sides: the write of the SEO document did not change them.
		if ( self::fingerprint( $state, null, $before ) === self::fingerprint( $state, null, $after ) ) {
			return ModificationStore::UNCHANGED;
		}

		return $this->stamp( $id, $state, $after, true );
	}

	/**
	 * An event whose state before is not known: compared with the recorded fingerprint; with no record it counts as a change.
	 *
	 * @param int                             $id       Post ID.
	 * @param array<string, string|bool>|null $document The document that was stored, null to read the current one.
	 */
	private function observed( int $id, ?array $document ): string {
		$state = $this->tracked( $id );

		if ( null === $state ) {
			return self::SKIPPED;
		}

		return $this->stamp( $id, $state, $document ?? $state['document'], false );
	}

	/**
	 * Records a meaningful state: the post as stored now, the given SEO document, the featured image and the digests of the state, by the current recipe (the recipe 5). The
	 * same snapshot is also fingerprinted by each older recipe (the recipe 1, the recipe 2 with the schema digest, the recipe 3 with the robots fields and the recipe 4 with the template digest), as one exact map, so that the store can settle a record that
	 * an older recipe made inside its compare-and-swap, by the recipe of the record it finds there, without moving its date (see ModificationRecord). The map is handed over as the
	 * evidence argument, never as the single unlabelled text, which would be the recipe 1 only.
	 *
	 * @param int                        $id       Post ID.
	 * @param array<string, mixed>       $state    The state of the post (the shape of tracked()).
	 * @param array<string, string|bool> $document The SEO document of the state to record.
	 * @param bool                       $changed  Whether there is proof that the state differs from the one before the event.
	 *
	 * @phpstan-param State $state
	 */
	private function stamp( int $id, array $state, array $document, bool $changed ): string {
		$fingerprint = self::fingerprint( $state, null, $document );

		return $this->settled( $this->store->stamp( $id, $fingerprint, $changed, null, self::evidence( $state, $document ) ) );
	}

	/**
	 * Settles the record of a post whose save changed nothing meaningful: pins the date it had before the save when it has no record,
	 * leaves a record of the same state, and replaces a record of another state with the state and the clock (see
	 * ModificationRecord::reconcile()). The date to pin is the modification time that WordPress kept for the post before the save,
	 * taken only when it is a strictly valid date; with none, nothing is pinned and no date is invented.
	 *
	 * @param int                  $id     Post ID.
	 * @param array<string, mixed> $state  The state of the post, the same before and after the save (the digests and the featured image are the stored ones; the shape of tracked()).
	 * @param object               $before The post before the save.
	 *
	 * @phpstan-param State $state
	 */
	private function reconciled( int $id, array $state, object $before ): string {
		$fingerprint = self::fingerprint( $state );

		return $this->settled( $this->store->reconcile( $id, $fingerprint, Lastmod::timestamp( get_object_vars( $before )['post_modified_gmt'] ?? null ), null, self::evidence( $state, $state['document'] ) ) );
	}

	/**
	 * The fingerprints of a state by the recipes that are no longer current, as the exact map of the recipes 1, 2, 3 and 4: the same post, SEO document, featured image, schema digest and
	 * template digest as the fingerprint of the event is made from, read by each recipe's own policy (the recipe 1 knows no schema digest, the recipes 1 and 2 do not read the robots
	 * fields, the recipes 1 to 3 know no digest of the template nodes, and none of them knows the digest of the shop facts, which only the recipe 5 reads). A record that an
	 * older recipe made is compared with the one of its own recipe by the store inside its compare-and-swap (see ModificationRecord): the recipe of the stored record is chosen
	 * there, never here.
	 *
	 * @param array<string, mixed>       $state    The state of the post (the shape of tracked()).
	 * @param array<string, string|bool> $document The SEO document of the state.
	 * @return array<int, string> The fingerprint of the recipes 1, 2, 3 and 4, by recipe.
	 *
	 * @phpstan-param State $state
	 */
	private static function evidence( array $state, array $document ): array {
		return MeaningfulChange::historical_fingerprints( $state['post'], $document, $state['thumbnail'], $state['advanced'], $state['templates'] );
	}

	/**
	 * Tells what the sitemap kept that a record was written, and gives the outcome back.
	 *
	 * @param string $outcome The status of the write.
	 */
	private function settled( string $outcome ): string {
		if ( ModificationStore::WRITTEN === $outcome ) {
			( $this->changed )();
		}

		return $outcome;
	}

	/**
	 * The fingerprint of a state by the current recipe: the state as it is, except for the parts the caller names (the post before a save, another SEO document, another schema digest).
	 *
	 * @param array<string, mixed>            $state    The state of the post (the shape of tracked()).
	 * @param object|null                     $post     The post to use instead of the one of the state, null for the state's.
	 * @param array<string, string|bool>|null $document The SEO document to use instead of the one of the state, null for the state's.
	 * @param string|null                     $advanced The schema digest to use instead of the one of the state, null for the state's.
	 *
	 * @throws RuntimeException When the digest of the template nodes, of the advanced schema or of the commerce facts of the state is not known (nothing is fingerprinted, compared or written from it).
	 *
	 * @phpstan-param State $state
	 */
	private static function fingerprint( array $state, ?object $post = null, ?array $document = null, ?string $advanced = null ): string {
		if ( true !== $state['templates_known'] ) {
			throw new RuntimeException( 'The template digest of the page is not known.' );
		}

		if ( true !== $state['known'] ) {
			throw new RuntimeException( 'The advanced schema digest of the page is not known.' );
		}

		if ( true !== $state['commerce_known'] ) {
			throw new RuntimeException( 'The commerce digest of the page is not known.' );
		}

		return MeaningfulChange::fingerprint( $post ?? $state['post'], $document ?? $state['document'], $state['thumbnail'], $advanced ?? $state['advanced'], $state['templates'], $state['commerce'] );
	}

	/**
	 * The state of a post that is tracked, null for a post that is not.
	 *
	 * @param int  $id        Post ID.
	 * @param bool $templates Whether the digest of the template nodes is read (false when the caller brings it: it is then empty here).
	 * @return array{post: object, document: array<string, string|bool>, thumbnail: int, advanced: string, known: bool, templates: string, templates_known: bool, commerce: string, commerce_known: bool}|null
	 */
	private function tracked( int $id, bool $templates = true ): ?array {
		$state = ( $this->state )( $id, $templates );

		if ( ! is_array( $state ) ) {
			return null;
		}

		// Every raw component is taken with array_key_exists, never a null coalescing that would erase an explicit null: an absent key is the legacy known empty digest, a present one must be a text and its flag literally true.
		$digest    = array_key_exists( 'advanced', $state ) ? $state['advanced'] : '';
		$known     = array_key_exists( 'known', $state ) ? $state['known'] : true;
		$shop      = array_key_exists( 'commerce', $state ) ? $state['commerce'] : '';
		$shopped   = array_key_exists( 'commerce_known', $state ) ? $state['commerce_known'] : true;
		$nodes     = array_key_exists( 'templates', $state ) ? $state['templates'] : '';
		$nodes_set = array_key_exists( 'templates_known', $state ) ? $state['templates_known'] : true;

		return array(
			'post'            => $state['post'],
			'document'        => $state['document'],
			'thumbnail'       => $state['thumbnail'],
			'advanced'        => is_string( $digest ) ? $digest : '',
			'known'           => is_string( $digest ) && true === $known,
			'templates'       => is_string( $nodes ) ? $nodes : '',
			'templates_known' => is_string( $nodes ) && true === $nodes_set,
			'commerce'        => is_string( $shop ) ? $shop : '',
			'commerce_known'  => is_string( $shop ) && true === $shopped,
		);
	}

	/**
	 * A post ID that a hook passed: a whole number of 1 or more as a number or as digits, else 0.
	 *
	 * @param mixed $value The argument of the hook, any type.
	 */
	private static function id( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}

		return is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $value ) ? (int) $value : 0;
	}

	/**
	 * Whether a stored post is published for the record: its status is "publish", or it is a bbPress topic whose closed status BbPressPublication confirms as a
	 * registered public status (the status itself is never changed). The status read is the stored column, as before; the forum and group of the topic are not
	 * asked here (the sitemap and the head decide that), so the record only follows the publication of the topic.
	 *
	 * @param WP_Post $post The stored post.
	 */
	private static function published( WP_Post $post ): bool {
		return 'publish' === $post->post_status || BbPressPublication::confirms( $post, (string) $post->post_status );
	}

	/**
	 * The current state of a published post of a viewable type from WordPress, null for anything else: its row, its SEO document,
	 * its featured image and the digests of its advanced schema document, of the template nodes of its page and of the shop facts it states. The post comes from the post cache; the document, the image
	 * and the schema document come from the meta cache of the post (which every write of the product, and every core meta write, has
	 * already cleared when its action fires), so the state is the stored one and never one an event describes. A digest that could not be read
	 * is the empty text and says that it was not known (templates_known, like known and commerce_known); a failed template read is never read as "no template output",
	 * and a site without a template reader has a known empty digest.
	 *
	 * @param int          $post_id   Post ID.
	 * @param Closure|null $advanced  Gives the schema digest of a post: a text, null when the stored document can not be read; null for no reader.
	 * @param Closure|null $templates Gives the digest of the template nodes of a post: a text, null when it could not be read; null for no reader.
	 * @param Closure|null $commerce  Gives the digest of the shop facts of a post: a text, null when they could not be read; null for no reader.
	 * @return array{post: object, document: array<string, string|bool>, thumbnail: int, advanced: string, known: bool, templates: string, templates_known: bool, commerce: string, commerce_known: bool}|null
	 *
	 * @phpstan-param (Closure(int): (string|null))|null $advanced
	 * @phpstan-param (Closure(int): (string|null))|null $templates
	 * @phpstan-param (Closure(int): (string|null))|null $commerce
	 */
	private static function read_state( int $post_id, ?Closure $advanced, ?Closure $templates, ?Closure $commerce ): ?array {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || ! self::published( $post ) || 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return null;
		}

		$image = get_post_meta( $post_id, self::THUMBNAIL_KEY, true );

		$digest = null === $advanced ? '' : $advanced( $post_id );
		$nodes  = null === $templates ? '' : $templates( $post_id );
		$shop   = null === $commerce ? '' : $commerce( $post_id );

		return array(
			'post'            => $post,
			'document'        => MetaRepository::for_posts()->get( $post_id ),
			'thumbnail'       => is_scalar( $image ) ? (int) $image : 0,
			'advanced'        => is_string( $digest ) ? $digest : '',
			'known'           => is_string( $digest ),
			'templates'       => is_string( $nodes ) ? $nodes : '',
			'templates_known' => is_string( $nodes ),
			'commerce'        => is_string( $shop ) ? $shop : '',
			'commerce_known'  => is_string( $shop ),
		);
	}
}
