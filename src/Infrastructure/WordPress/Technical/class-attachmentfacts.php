<?php
/**
 * The facts about the attachments that the images of a page name, read within budgets and never by the unbounded paths of the meta API.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;
use wpdb;

/**
 * Everything MediaOutput needs to know about an attachment before it may give an image a text, and nothing else: the narrow row of the attachment and of the parents that decide whether
 * it is public, the stored file, whether a stored alt text row exists, and (for the proof of the address of an image) the stored metadata. Each one is read by its own exact key, with the
 * bound applied before the value is moved into PHP or decoded; every answer is one of three states (see describe()): READY (all facts were established), SKIP (the attachment is not a public
 * image: nothing to say) or UNKNOWN (a fact could not be established, with the fixed word of the reason). An UNKNOWN fact never becomes permission: the caller leaves the image as it is.
 *
 * WHY IT EXISTS. The meta functions of WordPress (metadata_exists(), get_post_meta(), and through them get_attached_file(), wp_get_attachment_url(), wp_get_attachment_metadata() and so
 * wp_attachment_is_image(), which reads get_attached_file() BEFORE it looks at the MIME type) all end in update_meta_cache() when the meta cache of the attachment is cold, and that
 * selects every meta row of the attachment with its value, whatever its size, before any bound of this module can look at it. Priming the post rows with the meta cache switched off does
 * not change that for the reads that come later. So this class does not call any of those functions. It reads what it needs itself, and applies the filters that those functions apply, so
 * that a plugin that changes them is still heard (see FILTERS).
 *
 * THE OBJECT CACHE IS NOT READ. This class never calls wp_cache_get() (not for the "posts" group, not for "post_meta") and does not look at what the cache holds. WordPress forwards that call to
 * the object cache, which a drop-in (a persistent or a custom backend) may replace, and such a backend may fetch and decode the whole cached post or the whole cached meta document of an
 * attachment inside the call: nothing is known to be in the memory of PHP already, and no check of a cell afterwards can bound what the call moved. A cache that WordPress has filled is therefore
 * not used, and the price is one statement more for facts that were cached. Nothing is written to, evicted from or tested in the cache, no drop-in is inspected and no cache is switched off. What
 * stays outside this class: the object cache that WordPress, a theme or a plugin used before the hook that called it ran, and the options that wp_get_upload_dir() and wp_check_filetype() read.
 *
 * WHAT IS READ, and how each read is bounded (the statements are fixed and prepared; nothing is concatenated but the placeholders of a list of IDs):
 *
 *  1. The narrow row of every attachment and of the parents that decide its status: ID, type, status, MIME type, parent, whether a password is set (never the password) and the title, with the
 *     title moved only when it is at most Limits::TITLE_BYTES (the database says "over" without sending it). The content, the excerpt and every other column are never selected. At most
 *     Limits::PARENT_HOPS + 1 parents are followed (the bound the policy of the attachment pages uses), one statement for each step and for all the attachments together.
 *  2. The stored file ("_wp_attached_file") and, for the proof of an address, the stored metadata ("_wp_attachment_metadata"), by the exact bytes of the key (a look-alike key of the same
 *     post is never taken for it), in two statements each: the first measures, for every attachment, how many rows the key has, the byte length of the value of the first one and whether it
 *     is NULL, and moves no value; the values are loaded only for the attachments whose single row fits Limits::FILE_BYTES / Limits::METADATA_BYTES and only when their sum fits what is left of
 *     Limits::FACT_BYTES_PER_REQUEST, and the loading statement repeats BOTH bounds before it moves anything: the sum of the measured lengths as a guard over the chosen rows, and the bound of one value
 *     for every cell (a cell that is longer than its bound now is sent as NULL with its length, never as text), so a value that grew after it was measured is not moved either, not even when
 *     another cell shrank by as much and the sum still passes (the call fails, and no value of the batch is accepted).
 *  3. Whether a stored alt row ("_wp_attachment_image_alt") exists: one statement that counts the rows of the exact key and moves no value at all. A row with an empty value is a row: the
 *     decision of the author for a decorative image.
 *
 * ABSENCE IS ANSWERED, NEVER ASSUMED. WordPress answers a statement that failed, and one that never ran (the database is not ready, a "query" filter emptied the statement), with an empty list, and
 * a failed reconnect leaves the text of the error empty; an empty list therefore proves nothing, and no fact is "absent" because a list was empty. Every statement that decides an absence (the
 * rows of posts, the alt rows, the measuring of the stored file and of the stored metadata) asks for exactly one row for EACH of the posts it names: it starts from the list of those IDs and joins
 * the table to it with a LEFT JOIN, so a post that has no row is still an answered row, with NULL cells (a post) or a count of 0 (a key). The answer is accepted only when it has exactly one row for
 * every ID asked for, no other, none twice, with exactly the cells asked for and every cell of the kind that was asked for. A row that is missing, a list that is empty, an error text, a row of
 * another post, a second row of one, a cell of the wrong kind or a NULL where the post exists is FAILED (the whole batch is refused and the text is left as it came), never "no post", "no alt
 * row", "no file" or "no metadata". wpdb::flush() runs before each statement, so a statement that never ran can not be answered with the rows of the statement before it. The loading statement
 * needs no such proof: it has to return exactly the rows that were chosen, and anything else is FAILED. The text of the statement that wpdb last ran is not compared with the one that was
 * prepared (a plugin that rewrites statements harmlessly would then switch the module off). LIMIT of the proof: a "query" filter or a database layer that fabricates a complete, well-formed answer
 * is not told from the database; this is evidence of one read, not a sandbox.
 *
 * WHAT IS REFUSED, distinctly and without cutting anything: a key with more than one row (DUPLICATE), a value over its bound or metadata with too many entries or sizes (OVERSIZE), a value that
 * is not a stored text of the expected kind, metadata that cannot be unserialized without classes or is not an array, a file name that is longer than a file name can be (CORRUPT), a parent
 * that does not exist, a cycle (also an attachment that is its own parent) or a chain longer than the bound (CHAIN), an address that WordPress would take from the guid (ADDRESS), a database that
 * fails, does not run the statement or answers anything but what was asked (an answer that does not account for every post asked about is one of these), or a value that changed between the
 * statements that read it (FAILED), and a request budget that is spent (BUDGET). A post that really does not exist is not one of these: its row is answered, with NULL cells, and it is left out
 * (SKIP). load() tells two kinds apart: FAILED and BUDGET leave some attachments with no answer at all, so they refuse the whole batch (the caller returns the text exactly as it came); the
 * others are the answer of one attachment (UNKNOWN with its reason) and refuse only the images that name it.
 * Metadata is unserialized only after its byte length is checked, with no class allowed (SafeData), and a decoded array is bounded again (entries, sizes, file names) before a name of it is used.
 *
 * PUBLIC. An attachment is public when it is an attachment and every row of its chain says so: a row with a password is not public (the attachment itself, every parent that is an attachment
 * and the page it ends at: one protected link makes it not public, not only the first parent); an attachment whose status is "publish" is public; one whose status is "inherit" takes the
 * status of its parent, and a parent that is not an attachment must be published; a status other than "publish" and "inherit" (private, trash, auto-draft, anything unknown) is not public. A
 * parent of 0 is an attachment that is attached to nothing: public. A parent that is not 0 and is missing, is the attachment itself or came before in the chain, or lies beyond the bound is
 * not the same thing as no parent and is UNKNOWN (CHAIN), never public by WordPress's own assumption. This differs from get_post_status() on purpose: it assumes "publish" for a missing or
 * self parent, follows parents with no bound and without remembering where it has been (a cycle of two attachments does not end), reads the stored status of the page a TRASHED parent had
 * (an unbounded meta read) and passes the result through the filter "get_post_status". None of that is done here: a trashed parent is not public, and the filter is not applied.
 *
 * IMAGE. The same test as wp_attachment_is( 'image' ) of the local WordPress, written out over the bounded file: a file that is not empty (after the filter "get_attached_file") and a MIME type
 * that starts with "image/", or the MIME type "import" with the extension of an image. The MIME type of any other attachment is not an image and is left out (SKIP) without any meta read.
 *
 * ADDRESS (describe() with $identity). The address WordPress gives the attachment, built from the bounded stored file in the order and with the functions of wp_get_attachment_url() of the local
 * WordPress (the uploads folder, the scheme of an https page, then the filter "wp_get_attachment_url"), because a CDN plugin filters it and an image is tied to its attachment only by that
 * address. When the uploads folder has an error (WordPress would then take the guid of the attachment, a value this class does not read) the address is UNKNOWN (ADDRESS) and the image is left
 * as it is. The file names of the attachment are the stored file, the original image of a scaled one and the generated sizes, from the stored metadata after the filter
 * "wp_get_attachment_metadata" (applied to a non-empty array, as core does), at most Limits::SIZES_PER_ATTACHMENT of them: an attachment with more is not read partly.
 *
 * FILTERS. Applied, as the functions they come from apply them: "get_post_metadata" (a non-null answer replaces the read of the key: for the alt row, the file and the metadata), "get_attached_file",
 * "wp_get_attachment_url", "wp_get_attachment_metadata" and what wp_get_upload_dir(), is_ssl() and set_url_scheme() apply. NOT applied: "get_post_status", "default_post_metadata", "get_the_guid" and
 * "update_post_metadata_cache" (nothing here goes through the function that applies them). What a callback of an applied filter reads or allocates (for one, a callback that calls get_post_meta())
 * is outside every budget here, and so is anything WordPress, the theme or another plugin loaded before the hook that called this class ran (the filters of core that run before the one
 * of MediaOutput may already have loaded the meta of the attachments of a text; that was not traced in the local WordPress and nothing is claimed about it).
 *
 * MEMO. One object serves one request (MediaOutput keeps one). Everything that was established, a negative answer included, is kept by attachment ID, so an image that appears again, or a
 * second text that names an attachment of the first, reads nothing again, and the budgets are those of the whole request (Limits::FACT_ATTACHMENTS_PER_REQUEST attachments,
 * Limits::FACT_ROWS_PER_REQUEST rows, Limits::FACT_BYTES_PER_REQUEST bytes). After a failure or a spent budget nothing more is read for the rest of the request. The facts are a snapshot of the
 * first read: a change of the row in the same request is not seen. forget() starts a new one. Nothing is written, no cache is filled or emptied, no file and no address of a network is read.
 *
 * LIMITS. The statements are not one transaction: a row that changes between the statements of one batch can make a fact inconsistent; the guard of the loading statement and the checks of the
 * answers turn the cases they can detect into FAILED, and the rest is the race that every reader of these tables has. Written against the local WordPress (7.1.3) by reading its source; no
 * other version is claimed, and nothing here has been run.
 *
 * @phpstan-type Fact array{state: string, reason: string, title: string, file: string, alt_row: bool, url: string, names: list<string>}
 */
final class AttachmentFacts {

	/**
	 * The three states of an answer of describe().
	 */
	public const READY   = 'ready';
	public const SKIP    = 'skip';
	public const UNKNOWN = 'unknown';

	/**
	 * The fixed words of the reasons (the diagnostics of MediaOutput are these words).
	 */
	public const BUDGET    = 'media_budget';
	public const FAILED    = 'media_facts_failed';
	public const DUPLICATE = 'media_facts_duplicate';
	public const OVERSIZE  = 'media_facts_oversize';
	public const CORRUPT   = 'media_facts_corrupt';
	public const CHAIN     = 'media_chain_unproven';
	public const ADDRESS   = 'media_address_unproven';

	/**
	 * The meta keys WordPress itself uses.
	 */
	private const ALT_META  = '_wp_attachment_image_alt';
	private const FILE_META = '_wp_attached_file';
	private const DATA_META = '_wp_attachment_metadata';

	/**
	 * The states of a stored value (the words of the refusals are the states of the values that are refused).
	 */
	private const OK      = 'ok';
	private const ABSENT  = 'absent';
	private const PRESENT = 'present';

	/**
	 * The most bytes a cell of the type, the status and the MIME type of a post may have (the columns are 20, 20 and 100 bytes in the table; this is the check of the answer).
	 */
	private const COLUMN_BYTES = 255;

	/**
	 * The extensions of an image for a MIME type of "import", as wp_attachment_is() lists them.
	 */
	private const IMAGE_EXTENSIONS = array( 'jpg', 'jpeg', 'jpe', 'gif', 'png', 'webp', 'avif', 'heic' );

	/**
	 * The attachments this request has asked about, by ID (for the budget of the number of attachments).
	 *
	 * @var array<int, true>
	 */
	private array $seen = array();

	/**
	 * The narrow rows, by post ID: null for a post that does not exist.
	 *
	 * @var array<int, array{type: string, status: string, mime: string, parent: int, locked: bool, title: string, title_over: bool}|null>
	 */
	private array $nodes = array();

	/**
	 * The stored file of the attachments whose MIME type may be an image, by ID: the state (OK, ABSENT or a refusal word) and the stored text.
	 *
	 * @var array<int, array{state: string, value: string}>
	 */
	private array $files = array();

	/**
	 * Whether the attachment is an image (see the class comment), by ID, for those whose file was read.
	 *
	 * @var array<int, bool>
	 */
	private array $images = array();

	/**
	 * Whether a stored alt row exists, by ID: PRESENT, ABSENT or DUPLICATE.
	 *
	 * @var array<int, string>
	 */
	private array $alts = array();

	/**
	 * The address and the file names of the attachments, by ID: READY with both, or UNKNOWN with the reason.
	 *
	 * @var array<int, array{state: string, reason: string, url: string, names: list<string>}>
	 */
	private array $identities = array();

	/**
	 * The rows of posts read from the database by this request.
	 *
	 * @var int
	 */
	private int $rows = 0;

	/**
	 * The bytes of text moved into PHP (and decoded) by this request.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * The reason that nothing more is read for the rest of the request (FAILED or BUDGET), null while it may.
	 *
	 * @var string|null
	 */
	private ?string $refused = null;

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database of WordPress.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * The reader of this site (the database of WordPress), null when there is none.
	 */
	public static function for_site(): ?self {
		$database = $GLOBALS['wpdb'] ?? null;

		return $database instanceof wpdb ? new self( $database ) : null;
	}

	/**
	 * Forgets everything that was established and every count, as a new request would.
	 */
	public function forget(): void {
		$this->seen       = array();
		$this->nodes      = array();
		$this->files      = array();
		$this->images     = array();
		$this->alts       = array();
		$this->identities = array();
		$this->rows       = 0;
		$this->bytes      = 0;
		$this->refused    = null;
	}

	/**
	 * Establishes the facts of the attachments, within the budgets of the request, in at most a fixed number of statements whatever their number.
	 *
	 * @param array<array-key, mixed> $ids      The attachments, positive whole numbers (anything else is left out).
	 * @param bool                    $alt      Whether the stored alt row is needed.
	 * @param bool                    $identity Whether the address and the file names are needed (the proof of the address of an image).
	 * @return string|null Null when every attachment of the list has an answer (READY, SKIP or UNKNOWN for a reason of its own); BUDGET or FAILED when at least one has none because the request budget is
	 *                     spent or a read failed: the caller leaves what it was given as it is.
	 */
	public function load( array $ids, bool $alt, bool $identity ): ?string {
		$wanted = array();

		foreach ( $ids as $id ) {
			if ( is_int( $id ) && $id > 0 ) {
				$wanted[ $id ] = $id;
			}
		}

		ksort( $wanted );

		$wanted = array_values( $wanted );
		$fresh  = array_values( array_filter( $wanted, fn ( int $id ): bool => ! isset( $this->seen[ $id ] ) ) );

		if ( count( $this->seen ) + count( $fresh ) > Limits::FACT_ATTACHMENTS_PER_REQUEST ) {
			return self::BUDGET;
		}

		foreach ( $fresh as $id ) {
			$this->seen[ $id ] = true;
		}

		$this->stage_nodes( $wanted );
		$this->stage_files( $wanted );

		if ( $alt ) {
			$this->stage_alts( $wanted );
		}

		if ( $identity ) {
			$this->stage_identities( $wanted );
		}

		foreach ( $wanted as $id ) {
			$fact = $this->describe( $id, $alt, $identity );

			if ( self::UNKNOWN === $fact['state'] && ( self::BUDGET === $fact['reason'] || self::FAILED === $fact['reason'] ) ) {
				return $fact['reason'];
			}
		}

		return null;
	}

	/**
	 * What is known about one attachment, from what load() established (nothing is read here, and no filter is applied).
	 *
	 * @param int  $id       The attachment.
	 * @param bool $alt      Whether the alt row is asked for.
	 * @param bool $identity Whether the address and the file names are asked for.
	 * @return array<string, mixed> READY with the title of the attachment, its stored file, whether a stored alt row exists (only when $alt), its address and its stored file names (only when $identity);
	 *                              SKIP for a post that does not exist, is not an attachment, is not public or is not an image, with nothing else; UNKNOWN with one of the reason words.
	 *
	 * @phpstan-return Fact
	 */
	public function describe( int $id, bool $alt, bool $identity ): array {
		if ( ! array_key_exists( $id, $this->nodes ) ) {
			return self::answer( self::UNKNOWN, $this->refused ?? self::FAILED );
		}

		$node = $this->nodes[ $id ];

		if ( null === $node || 'attachment' !== $node['type'] ) {
			return self::answer( self::SKIP );
		}

		$proof = $this->prove( $id );

		if ( 'load' === $proof['status'] ) {
			return self::answer( self::UNKNOWN, $this->refused ?? self::FAILED );
		}

		if ( 'unknown' === $proof['status'] ) {
			return self::answer( self::UNKNOWN, $proof['reason'] );
		}

		if ( 'public' !== $proof['status'] || ! self::image_mime( $node['mime'] ) ) {
			return self::answer( self::SKIP );
		}

		$file = $this->files[ $id ] ?? null;

		if ( null === $file ) {
			return self::answer( self::UNKNOWN, $this->refused ?? self::FAILED );
		}

		if ( self::ABSENT === $file['state'] ) {
			return self::answer( self::SKIP );
		}

		if ( self::OK !== $file['state'] ) {
			return self::answer( self::UNKNOWN, $file['state'] );
		}

		if ( true !== ( $this->images[ $id ] ?? false ) ) {
			return self::answer( self::SKIP );
		}

		if ( $node['title_over'] ) {
			return self::answer( self::UNKNOWN, self::OVERSIZE );
		}

		$alt_row = false;

		if ( $alt ) {
			$stored = $this->alts[ $id ] ?? null;

			if ( null === $stored || self::DUPLICATE === $stored ) {
				return self::answer( self::UNKNOWN, $stored ?? ( $this->refused ?? self::FAILED ) );
			}

			$alt_row = self::PRESENT === $stored;
		}

		$url   = '';
		$names = array();

		if ( $identity ) {
			$known = $this->identities[ $id ] ?? null;

			if ( null === $known ) {
				return self::answer( self::UNKNOWN, $this->refused ?? self::FAILED );
			}

			if ( self::READY !== $known['state'] ) {
				return self::answer( self::UNKNOWN, $known['reason'] );
			}

			$url   = $known['url'];
			$names = $known['names'];
		}

		return array(
			'state'   => self::READY,
			'reason'  => '',
			'title'   => $node['title'],
			'file'    => $file['value'],
			'alt_row' => $alt_row,
			'url'     => $url,
			'names'   => $names,
		);
	}

	/**
	 * An answer of describe() with nothing in it but its state and its reason.
	 *
	 * @param string $state  READY, SKIP or UNKNOWN.
	 * @param string $reason The fixed word of the reason, an empty text for none.
	 * @return array<string, mixed>
	 *
	 * @phpstan-return Fact
	 */
	private static function answer( string $state, string $reason = '' ): array {
		return array(
			'state'   => $state,
			'reason'  => $reason,
			'title'   => '',
			'file'    => '',
			'alt_row' => false,
			'url'     => '',
			'names'   => array(),
		);
	}

	/**
	 * Reads the narrow rows of the attachments and, step by step, of the parents that decide their status.
	 *
	 * @param array<int, int> $ids The attachments.
	 * @phpstan-param list<int> $ids
	 */
	private function stage_nodes( array $ids ): void {
		$need = $ids;

		for ( $step = 0; $step <= Limits::PARENT_HOPS + 1 && null === $this->refused; ++$step ) {
			$missing = array();

			foreach ( $need as $id ) {
				if ( ! array_key_exists( $id, $this->nodes ) ) {
					$missing[ $id ] = $id;
				}
			}

			if ( array() !== $missing && ! $this->read_nodes( array_values( $missing ) ) ) {
				return;
			}

			$need = array();

			foreach ( $ids as $id ) {
				$proof = $this->prove( $id );

				if ( 'load' === $proof['status'] ) {
					$need[] = $proof['need'];
				}
			}

			if ( array() === $need ) {
				return;
			}
		}
	}

	/**
	 * Reads the stored file of the attachments that are public and may be images, and decides which of them are images.
	 *
	 * @param array<int, int> $ids The attachments.
	 * @phpstan-param list<int> $ids
	 */
	private function stage_files( array $ids ): void {
		$todo = array();

		foreach ( $ids as $id ) {
			$node = $this->nodes[ $id ] ?? null;

			if ( isset( $this->files[ $id ] ) || null === $node || 'attachment' !== $node['type'] || ! self::image_mime( $node['mime'] ) || 'public' !== $this->prove( $id )['status'] ) {
				continue;
			}

			$todo[] = $id;
		}

		if ( array() === $todo || null !== $this->refused ) {
			return;
		}

		$read = $this->values( $todo, self::FILE_META, Limits::FILE_BYTES, false );

		if ( null === $read ) {
			return;
		}

		foreach ( $todo as $id ) {
			$fact  = $read[ $id ];
			$node  = $this->nodes[ $id ];
			$image = self::OK === $fact['state'] && null !== $node && self::is_image( $node['mime'], $fact['value'], $id );

			$this->files[ $id ] = array(
				'state' => $fact['state'],
				'value' => $fact['value'],
			);

			$this->images[ $id ] = $image;
		}
	}

	/**
	 * Reads whether a stored alt row exists, for the attachments that are images.
	 *
	 * @param array<int, int> $ids The attachments.
	 * @phpstan-param list<int> $ids
	 */
	private function stage_alts( array $ids ): void {
		$todo = array();

		foreach ( $ids as $id ) {
			if ( true === ( $this->images[ $id ] ?? false ) && ! isset( $this->alts[ $id ] ) ) {
				$todo[] = $id;
			}
		}

		if ( array() === $todo || null !== $this->refused ) {
			return;
		}

		$read = $this->alt_rows( $todo );

		if ( null === $read ) {
			return;
		}

		foreach ( $todo as $id ) {
			$this->alts[ $id ] = $read[ $id ];
		}
	}

	/**
	 * Reads the stored metadata of the attachments that are images and settles their address and file names.
	 *
	 * @param array<int, int> $ids The attachments.
	 * @phpstan-param list<int> $ids
	 */
	private function stage_identities( array $ids ): void {
		$todo = array();

		foreach ( $ids as $id ) {
			if ( true === ( $this->images[ $id ] ?? false ) && ! isset( $this->identities[ $id ] ) ) {
				$todo[] = $id;
			}
		}

		if ( array() === $todo || null !== $this->refused ) {
			return;
		}

		$read = $this->values( $todo, self::DATA_META, Limits::METADATA_BYTES, true );

		if ( null === $read ) {
			return;
		}

		foreach ( $todo as $id ) {
			$this->identities[ $id ] = self::identity( $id, $this->files[ $id ]['value'], $read[ $id ] );
		}
	}

	/**
	 * What the chain of an attachment says about whether it is public (see the class comment), from the rows that are known.
	 *
	 * @param int $id The attachment.
	 * @return array{status: string, reason: string, need: int} The status "public", "private" (not public), "skip" (no such post or not an attachment), "unknown" with the reason, or "load" with the ID of the row that has to be read first.
	 */
	private function prove( int $id ): array {
		if ( ! array_key_exists( $id, $this->nodes ) ) {
			return self::proof( 'load', '', $id );
		}

		$current = $this->nodes[ $id ];

		if ( null === $current || 'attachment' !== $current['type'] ) {
			return self::proof( 'skip' );
		}

		$visited = array( $id => true );
		$parents = 0;

		while ( true ) {
			if ( $current['locked'] ) {
				return self::proof( 'private' );
			}

			if ( 'attachment' !== $current['type'] ) {
				return self::proof( 'publish' === $current['status'] ? 'public' : 'private' );
			}

			if ( 'publish' === $current['status'] ) {
				return self::proof( 'public' );
			}

			if ( 'inherit' !== $current['status'] ) {
				return self::proof( 'private' );
			}

			$parent = $current['parent'];

			if ( 0 === $parent ) {
				return self::proof( 'public' );
			}

			if ( isset( $visited[ $parent ] ) || $parents > Limits::PARENT_HOPS ) {
				return self::proof( 'unknown', self::CHAIN );
			}

			if ( ! array_key_exists( $parent, $this->nodes ) ) {
				return self::proof( 'load', '', $parent );
			}

			$next = $this->nodes[ $parent ];

			if ( null === $next ) {
				return self::proof( 'unknown', self::CHAIN );
			}

			++$parents;

			$visited[ $parent ] = true;
			$current            = $next;
		}
	}

	/**
	 * An answer of prove().
	 *
	 * @param string $status The status.
	 * @param string $reason The reason word of an "unknown".
	 * @param int    $need   The row to read first, of a "load".
	 * @return array{status: string, reason: string, need: int}
	 */
	private static function proof( string $status, string $reason = '', int $need = 0 ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'need'   => $need,
		);
	}

	/**
	 * Whether a MIME type may be that of an image: it starts with "image/" or it is "import" (whose extension decides).
	 *
	 * @param string $mime The MIME type of the attachment.
	 */
	private static function image_mime( string $mime ): bool {
		return str_starts_with( $mime, 'image/' ) || 'import' === $mime;
	}

	/**
	 * Whether an attachment is an image, as wp_attachment_is( 'image' ) of the local WordPress decides it, over the bounded stored file: the file as get_attached_file() makes it (and the filter of
	 * the same name) must not be empty, and then the MIME type starts with "image/", or it is "import" and the extension of the file is that of an image.
	 *
	 * @param string $mime The MIME type of the attachment.
	 * @param string $file The stored file ("_wp_attached_file"), not empty.
	 * @param int    $id   The attachment.
	 */
	private static function is_image( string $mime, string $file, int $id ): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_attached_file is the WordPress core filter that get_attached_file() applies to the path of an attachment; it is applied here over the bounded stored file exactly as core applies it, so its name must not be prefixed.
		$path = apply_filters( 'get_attached_file', self::composed( $file ), $id );

		// Core tests the path for truthiness ("! $file"), and the text "0" is not true in PHP.
		if ( ! is_string( $path ) || '' === $path || '0' === $path ) {
			return false;
		}

		if ( str_starts_with( $mime, 'image/' ) ) {
			return true;
		}

		if ( 'import' !== $mime ) {
			return false;
		}

		$check = wp_check_filetype( $path );

		return is_string( $check['ext'] ) && in_array( $check['ext'], self::IMAGE_EXTENSIONS, true );
	}

	/**
	 * The file as get_attached_file() of the local WordPress makes it before its filter: a relative one gets the folder of the uploads in front.
	 *
	 * @param string $file The stored file.
	 */
	private static function composed( string $file ): string {
		if ( '' === $file || '0' === $file || str_starts_with( $file, '/' ) || 1 === preg_match( '|^.:\\\|', $file ) ) {
			return $file;
		}

		$uploads = wp_get_upload_dir();

		return false === $uploads['error'] ? $uploads['basedir'] . '/' . $file : $file;
	}

	/**
	 * The narrow rows of posts, from one statement, within the budgets: one answered row for each post asked for (a post that does not exist is a row of NULL cells), so that a post is "not there" only
	 * when the database said so for that post (see the class comment).
	 *
	 * @param array<int, int> $ids The posts, not read yet.
	 * @phpstan-param list<int> $ids
	 * @return bool False when the request is refused from now on (see $refused).
	 */
	private function read_nodes( array $ids ): bool {
		sort( $ids );

		$pending = $ids;

		if ( array() === $pending ) {
			return true;
		}

		if ( $this->rows + count( $pending ) > Limits::FACT_ROWS_PER_REQUEST || $this->bytes + count( $pending ) * Limits::TITLE_BYTES > Limits::FACT_BYTES_PER_REQUEST ) {
			$this->refused = self::BUDGET;

			return false;
		}

		$answered = $this->asked(
			$pending,
			array( 'node_id', 'node_found', 'node_type', 'node_status', 'node_mime', 'node_parent', 'node_locked', 'title_bytes', 'node_title' ),
			'SELECT w.wanted_id AS node_id, p.ID AS node_found, p.post_type AS node_type, p.post_status AS node_status, p.post_mime_type AS node_mime, p.post_parent AS node_parent, ( CHAR_LENGTH( p.post_password ) > 0 ) AS node_locked, OCTET_LENGTH( p.post_title ) AS title_bytes, CASE WHEN OCTET_LENGTH( p.post_title ) <= %d THEN p.post_title ELSE NULL END AS node_title FROM ' . self::wanted( count( $pending ) ) . ' LEFT JOIN %i AS p ON p.ID = w.wanted_id ORDER BY w.wanted_id ASC',
			...array_merge( array( Limits::TITLE_BYTES ), $pending, array( $this->database->posts ) )
		);

		if ( null === $answered ) {
			return false;
		}

		$nodes   = array();
		$present = 0;

		foreach ( $pending as $id ) {
			$row = $answered[ $id ];

			if ( null === $row['node_found'] ) {
				// The statement ran and there is no such post: the answered row of that post has no cell but its ID.
				if ( array() !== array_filter( array_slice( $row, 1 ), static fn ( mixed $cell ): bool => null !== $cell ) ) {
					$this->refused = self::FAILED;

					return false;
				}

				$nodes[ $id ] = null;

				continue;
			}

			$node = self::node_of( $id, $row );

			if ( null === $node ) {
				$this->refused = self::FAILED;

				return false;
			}

			$nodes[ $id ] = $node;

			++$present;
		}

		$this->rows += $present;

		foreach ( $pending as $id ) {
			$node = $nodes[ $id ];

			$this->nodes[ $id ] = $node;

			if ( null !== $node ) {
				$this->bytes += strlen( $node['title'] );
			}
		}

		return true;
	}

	/**
	 * The narrow row of a post from the answered row of that post, null when the row is not exactly what was asked for.
	 *
	 * @param int                  $id  The post that was asked for.
	 * @param array<string, mixed> $row The answered row (see read_nodes()), whose "node_found" is not NULL.
	 * @return array{type: string, status: string, mime: string, parent: int, locked: bool, title: string, title_over: bool}|null
	 */
	private static function node_of( int $id, array $row ): ?array {
		if ( self::whole( $row['node_found'] ) !== $id ) {
			return null;
		}

		$parent = self::whole( $row['node_parent'] );
		$locked = self::whole( $row['node_locked'] );
		$bytes  = self::whole( $row['title_bytes'] );
		$title  = $row['node_title'];

		if ( null === $parent || null === $locked || $locked > 1 || null === $bytes || ! is_string( $row['node_type'] ) || ! is_string( $row['node_status'] ) || ! is_string( $row['node_mime'] ) ) {
			return null;
		}

		if ( strlen( $row['node_type'] ) > self::COLUMN_BYTES || strlen( $row['node_status'] ) > self::COLUMN_BYTES || strlen( $row['node_mime'] ) > self::COLUMN_BYTES ) {
			return null;
		}

		// A title over its bound is not sent (NULL): the length that was measured says so, and a title that was sent has exactly the length that was measured.
		if ( null === $title && $bytes <= Limits::TITLE_BYTES ) {
			return null;
		}

		if ( null !== $title && ( ! is_string( $title ) || strlen( $title ) !== $bytes || $bytes > Limits::TITLE_BYTES ) ) {
			return null;
		}

		return array(
			'type'       => $row['node_type'],
			'status'     => $row['node_status'],
			'mime'       => $row['node_mime'],
			'parent'     => $parent,
			'locked'     => 1 === $locked,
			'title'      => is_string( $title ) ? $title : '',
			'title_over' => null === $title,
		);
	}

	/**
	 * Whether a stored alt row exists for each attachment, by the filter "get_post_metadata" and then, for the rest, by one statement that counts the rows of the exact key and answers one row for each
	 * attachment asked for (a count of 0 is the answered absence of the row; an attachment that is not accounted for is a failed read, never an absence).
	 *
	 * @param array<int, int> $ids The attachments.
	 * @phpstan-param list<int> $ids
	 * @return array<int, string>|null PRESENT, ABSENT or DUPLICATE for each of them; null when the request is refused from now on.
	 */
	private function alt_rows( array $ids ): ?array {
		$out     = array();
		$pending = array();

		foreach ( $ids as $id ) {
			$answer = self::answered( $id, self::ALT_META );

			if ( $answer['hit'] ) {
				$out[ $id ] = (bool) $answer['raw'] ? self::PRESENT : self::ABSENT;

				continue;
			}

			$pending[] = $id;
		}

		if ( array() === $pending ) {
			return $out;
		}

		$answered = $this->asked(
			$pending,
			array( 'object_id', 'row_count' ),
			'SELECT w.wanted_id AS object_id, COUNT( m.meta_id ) AS row_count FROM ' . self::wanted( count( $pending ) ) . ' LEFT JOIN %i AS m ON m.post_id = w.wanted_id AND m.meta_key = %s AND m.meta_key = CAST( %s AS BINARY ) GROUP BY w.wanted_id ORDER BY w.wanted_id ASC',
			...array_merge( $pending, array( $this->database->postmeta, self::ALT_META, self::ALT_META ) )
		);

		if ( null === $answered ) {
			return null;
		}

		foreach ( $pending as $id ) {
			$count = self::whole( $answered[ $id ]['row_count'] );

			if ( null === $count ) {
				$this->refused = self::FAILED;

				return null;
			}

			if ( 0 === $count ) {
				$out[ $id ] = self::ABSENT;
			} else {
				$out[ $id ] = 1 === $count ? self::PRESENT : self::DUPLICATE;
			}
		}

		return $out;
	}

	/**
	 * The stored value of an exact key of each attachment, within the bound of one value and the budget of the request: from the filter "get_post_metadata" and, for the rest, from two statements (see
	 * the class comment). The object cache is not read.
	 *
	 * @param array<int, int> $ids    The attachments.
	 * @param string          $key    The exact meta key.
	 * @param int             $cap    The most bytes one value may have.
	 * @param bool            $arrays Whether a filter may answer with an array (the metadata is one).
	 * @phpstan-param list<int> $ids
	 * @return array<int, array{state: string, value: string, data: array<array-key, mixed>|null}>|null The value of each; null when the request is refused from now on.
	 */
	private function values( array $ids, string $key, int $cap, bool $arrays ): ?array {
		$out     = array();
		$pending = array();

		foreach ( $ids as $id ) {
			$answer = self::answered( $id, $key );

			if ( $answer['hit'] ) {
				$out[ $id ] = self::from_filter( $answer['single'], $cap, $arrays );

				continue;
			}

			$pending[] = $id;
		}

		foreach ( $out as $fact ) {
			$this->bytes += strlen( $fact['value'] );
		}

		if ( array() !== $pending ) {
			$read = $this->stored( $pending, $key, $cap );

			if ( null === $read ) {
				return null;
			}

			$out += $read;
		}

		if ( $this->bytes > Limits::FACT_BYTES_PER_REQUEST ) {
			$this->refused = self::BUDGET;

			return null;
		}

		return $out;
	}

	/**
	 * The two statements: the measuring one moves no value, and the loading one moves only the values that were chosen, with the sum of their measured lengths repeated as a guard.
	 *
	 * @param array<int, int> $ids The attachments.
	 * @param string          $key The exact meta key.
	 * @param int             $cap The most bytes one value may have.
	 * @phpstan-param list<int> $ids
	 * @return array<int, array{state: string, value: string, data: array<array-key, mixed>|null}>|null
	 */
	private function stored( array $ids, string $key, int $cap ): ?array {
		$marks    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$answered = $this->asked(
			$ids,
			array( 'object_id', 'meta_id', 'row_count', 'value_bytes', 'value_null' ),
			'SELECT w.wanted_id AS object_id, lowest.meta_id AS meta_id, COALESCE( lowest.row_count, 0 ) AS row_count, COALESCE( OCTET_LENGTH( picked.meta_value ), 0 ) AS value_bytes, ( picked.meta_value IS NULL ) AS value_null FROM ' . self::wanted( count( $ids ) ) . ' LEFT JOIN ( SELECT post_id AS object_id, MIN( meta_id ) AS meta_id, COUNT(*) AS row_count FROM %i WHERE post_id IN (' . $marks . ') AND meta_key = %s AND meta_key = CAST( %s AS BINARY ) GROUP BY post_id ) AS lowest ON lowest.object_id = w.wanted_id LEFT JOIN %i AS picked ON picked.meta_id = lowest.meta_id ORDER BY w.wanted_id ASC',
			...array_merge( $ids, array( $this->database->postmeta ), $ids, array( $key, $key, $this->database->postmeta ) )
		);

		if ( null === $answered ) {
			return null;
		}

		// One answered row for each attachment: a count of 0 is the answered absence of the key (and then no meta_id came), a count above 0 has the meta_id of its first row.
		$rows = array();

		foreach ( $ids as $id ) {
			$row   = $answered[ $id ];
			$count = self::whole( $row['row_count'] );
			$bytes = self::whole( $row['value_bytes'] );
			$null  = self::whole( $row['value_null'] );
			$meta  = null === $row['meta_id'] ? null : self::whole( $row['meta_id'] );

			// The shape of the answer has to agree with the count: no meta_id for a count of 0, the positive meta_id of the first row for any other.
			$shaped = 0 === $count ? null === $row['meta_id'] : ( null !== $meta && $meta > 0 );

			if ( null === $count || null === $bytes || null === $null || $null > 1 || ! $shaped ) {
				$this->refused = self::FAILED;

				return null;
			}

			$rows[ $id ] = array(
				'meta_id' => (int) $meta,
				'count'   => $count,
				'bytes'   => $bytes,
				'null'    => 1 === $null,
			);
		}

		$out    = array();
		$chosen = array();
		$total  = 0;

		foreach ( $ids as $id ) {
			$row = $rows[ $id ];

			// No row (a count of 0, answered), then more than one row (a value that may be huge is never looked at), then a value that is NULL or empty (core answers an empty text for it), then a value over its bound.
			if ( 0 === $row['count'] ) {
				$out[ $id ] = self::fact( self::ABSENT );
			} elseif ( $row['count'] > 1 ) {
				$out[ $id ] = self::fact( self::DUPLICATE );
			} elseif ( $row['null'] || 0 === $row['bytes'] ) {
				$out[ $id ] = self::fact( self::ABSENT );
			} elseif ( $row['bytes'] > $cap ) {
				$out[ $id ] = self::fact( self::OVERSIZE );
			} else {
				$chosen[ $id ] = $row['meta_id'];

				$total += $row['bytes'];
			}
		}

		if ( array() === $chosen ) {
			return $out;
		}

		if ( $this->bytes + $total > Limits::FACT_BYTES_PER_REQUEST ) {
			$this->refused = self::BUDGET;

			return null;
		}

		$loaded = $this->loaded( $key, $chosen, $total, $cap );

		return null === $loaded ? null : $out + $loaded;
	}

	/**
	 * The loading statement: the values of the chosen rows, in the same SELECT as the guard over the same rows. Two bounds hold in the statement, before anything is moved: the SUM of the lengths that
	 * were measured (rows that grew in total are held back), and the bound of ONE value ($cap: a cell is sent only when it is at most $cap bytes long now, else it is sent as NULL together with the
	 * length it has). The second one is needed in addition to the first: one cell can grow over its bound while another shrinks by as much, and the sum still passes. A cell that is over its bound now,
	 * or is NULL, or has another length than the one it was sent with, is a value that changed after it was measured: the whole batch is FAILED, and no value of it is accepted (no partial identity).
	 * Every chosen row has to come exactly once, with its own post, in any order, and nothing else may come.
	 *
	 * @param string          $key    The exact meta key.
	 * @param array<int, int> $chosen The meta_id by post ID, at least one.
	 * @param int             $total  The sum of the lengths that were measured: the guard.
	 * @param int             $cap    The most bytes one value may have (Limits::FILE_BYTES or Limits::METADATA_BYTES).
	 * @return array<int, array{state: string, value: string, data: array<array-key, mixed>|null}>|null
	 */
	private function loaded( string $key, array $chosen, int $total, int $cap ): ?array {
		$meta_ids = array_values( $chosen );
		$marks    = implode( ',', array_fill( 0, count( $meta_ids ), '%d' ) );
		$found    = $this->run(
			'SELECT complete.meta_id AS meta_id, complete.post_id AS object_id, OCTET_LENGTH( complete.meta_value ) AS value_bytes, CASE WHEN OCTET_LENGTH( complete.meta_value ) <= %d THEN complete.meta_value ELSE NULL END AS meta_value FROM %i AS complete CROSS JOIN ( SELECT COALESCE( SUM( COALESCE( OCTET_LENGTH( measured.meta_value ), 0 ) ), 0 ) AS total_bytes FROM %i AS measured WHERE measured.meta_id IN (' . $marks . ') AND measured.meta_key = CAST( %s AS BINARY ) ) AS budget WHERE complete.meta_id IN (' . $marks . ') AND complete.meta_key = CAST( %s AS BINARY ) AND budget.total_bytes <= %d ORDER BY complete.meta_id ASC',
			...array_merge( array( $cap, $this->database->postmeta, $this->database->postmeta ), $meta_ids, array( $key ), $meta_ids, array( $key, $total ) )
		);

		// The guard keeps every row back when the chosen rows grew after they were measured, and rows that are gone leave nothing either: the batch is not the one that was measured.
		if ( null === $found || count( $found ) !== count( $chosen ) ) {
			$this->refused = self::FAILED;

			return null;
		}

		// The rows are matched by their exact meta ID and post ID, in whatever order the database returns them (the order of the meta IDs is not the order of the posts): each chosen row has to
		// come exactly once, with the post it was chosen for, and nothing else may come. The cell has to be a text of exactly the length it was sent with, within the bound of one value.
		$expected = array_flip( $chosen );
		$values   = array();
		$taken    = array();
		$sum      = 0;

		foreach ( $found as $row ) {
			$cells   = is_array( $row ) && array( 'meta_id', 'object_id', 'value_bytes', 'meta_value' ) === array_keys( $row ) ? $row : null;
			$meta_id = null === $cells ? null : self::whole( $cells['meta_id'] );
			$post_id = null === $cells ? null : self::whole( $cells['object_id'] );
			$bytes   = null === $cells ? null : self::whole( $cells['value_bytes'] );

			if ( null === $cells || null === $meta_id || null === $post_id || null === $bytes || ! isset( $expected[ $meta_id ] ) || $expected[ $meta_id ] !== $post_id || isset( $taken[ $meta_id ] ) ) {
				$this->refused = self::FAILED;

				return null;
			}

			// Over its bound now (sent as NULL), NULL, not a text, or not as long as it was sent as: the value is not the one that was measured.
			if ( $bytes > $cap || ! is_string( $cells['meta_value'] ) || strlen( $cells['meta_value'] ) !== $bytes ) {
				$this->refused = self::FAILED;

				return null;
			}

			$taken[ $meta_id ] = true;

			$sum += $bytes;

			$values[ $post_id ] = self::fact( self::OK, $cells['meta_value'] );
		}

		if ( $sum > $total ) {
			$this->refused = self::FAILED;

			return null;
		}

		$this->bytes += $sum;

		return $values;
	}

	/**
	 * A stored value as a fact.
	 *
	 * @param string                       $state The state: OK, ABSENT or the word of a refusal.
	 * @param string                       $value The stored text of an OK.
	 * @param array<array-key, mixed>|null $data  The value as a filter gave it already decoded.
	 * @return array{state: string, value: string, data: array<array-key, mixed>|null}
	 */
	private static function fact( string $state, string $value = '', ?array $data = null ): array {
		return array(
			'state' => $state,
			'value' => $value,
			'data'  => $data,
		);
	}

	/**
	 * The fact of a value that the filter "get_post_metadata" answered (the single value, as get_post_meta() takes it): nothing, false and the empty text are ABSENT, a text is judged like a
	 * stored one, an array is the decoded metadata when the key is the one of the metadata, and anything else is CORRUPT.
	 *
	 * @param mixed $value  The answer.
	 * @param int   $cap    The most bytes a text may have.
	 * @param bool  $arrays Whether an array is a value of the key.
	 * @return array{state: string, value: string, data: array<array-key, mixed>|null}
	 */
	private static function from_filter( mixed $value, int $cap, bool $arrays ): array {
		if ( null === $value || false === $value || '' === $value ) {
			return self::fact( self::ABSENT );
		}

		if ( is_array( $value ) ) {
			return $arrays ? self::fact( self::OK, '', $value ) : self::fact( self::CORRUPT );
		}

		if ( ! is_string( $value ) ) {
			return self::fact( self::CORRUPT );
		}

		return strlen( $value ) > $cap ? self::fact( self::OVERSIZE ) : self::fact( self::OK, $value );
	}

	/**
	 * What the filter "get_post_metadata" answers for a key of an attachment, asked as get_post_meta( $id, $key, true ) and metadata_exists() ask it: a non-null answer replaces the read.
	 *
	 * @param int    $id  The attachment.
	 * @param string $key The meta key.
	 * @return array{hit: bool, raw: mixed, single: mixed} Whether somebody answered, the answer, and the answer as the single value (the first of a list).
	 */
	private static function answered( int $id, string $key ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_post_metadata is the WordPress core filter that get_post_meta() and metadata_exists() apply before they read a row; it is asked here with the same five arguments, so its name must not be prefixed.
		$check = apply_filters( 'get_post_metadata', null, $id, $key, true, 'post' );

		return array(
			'hit'    => null !== $check,
			'raw'    => $check,
			'single' => is_array( $check ) ? ( $check[0] ?? null ) : $check,
		);
	}

	/**
	 * The address and the file names of an attachment (see the class comment): metadata that is not readable (a refusal state, or a decoded value that is not within the bounds) gives UNKNOWN
	 * with the word of the refusal; no metadata at all gives the stored file as the only name.
	 *
	 * @param int                  $id   The attachment.
	 * @param string               $file The stored file, not empty.
	 * @param array<string, mixed> $meta The stored metadata as a fact.
	 * @return array{state: string, reason: string, url: string, names: list<string>}
	 *
	 * @phpstan-param array{state: string, value: string, data: array<array-key, mixed>|null} $meta
	 */
	private static function identity( int $id, string $file, array $meta ): array {
		$names = array( basename( $file ) );

		if ( self::ABSENT !== $meta['state'] ) {
			$data = self::OK === $meta['state'] ? ( $meta['data'] ?? self::decoded( $meta['value'] ) ) : $meta['state'];

			if ( is_string( $data ) ) {
				return self::unreadable( $data );
			}

			// An empty array is no metadata, and core does not filter it either.
			if ( array() !== $data ) {
				$reason = self::bounded( $data );

				if ( null !== $reason ) {
					return self::unreadable( $reason );
				}

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_get_attachment_metadata is the WordPress core filter of wp_get_attachment_metadata(); it is applied to a non-empty array exactly as core applies it, so its name must not be prefixed.
				$filtered = apply_filters( 'wp_get_attachment_metadata', $data, $id );

				if ( is_array( $filtered ) ) {
					$more = self::bounded( $filtered ) ?? self::names_of( $filtered );

					if ( is_string( $more ) ) {
						return self::unreadable( $more );
					}

					$names = array_merge( $names, $more );
				}
			}
		}

		$url = self::address( $id, $file );

		if ( null === $url ) {
			return self::unreadable( self::ADDRESS );
		}

		return array(
			'state'  => self::READY,
			'reason' => '',
			'url'    => $url,
			'names'  => array_values( array_unique( array_filter( $names, static fn ( string $name ): bool => '' !== $name ) ) ),
		);
	}

	/**
	 * An identity that could not be established.
	 *
	 * @param string $reason The word of the reason.
	 * @return array{state: string, reason: string, url: string, names: list<string>}
	 */
	private static function unreadable( string $reason ): array {
		return array(
			'state'  => self::UNKNOWN,
			'reason' => $reason,
			'url'    => '',
			'names'  => array(),
		);
	}

	/**
	 * The stored metadata as an array, unserialized with no class allowed and only after its length was checked (SafeData); CORRUPT when it is not readable or is not an array.
	 *
	 * @param string $raw The stored text, within its bound.
	 * @return array<array-key, mixed>|string The array, or the word of the refusal.
	 */
	private static function decoded( string $raw ): array|string {
		$decoded = SafeData::stored( $raw );

		return $decoded['ok'] && is_array( $decoded['value'] ) ? $decoded['value'] : self::CORRUPT;
	}

	/**
	 * The word of the refusal of metadata that has too many entries or too many generated sizes, null when it is within the bounds.
	 *
	 * @param array<array-key, mixed> $data The metadata.
	 */
	private static function bounded( array $data ): ?string {
		$sizes = $data['sizes'] ?? null;

		if ( count( $data ) > Limits::METADATA_ENTRIES || ( is_array( $sizes ) && count( $sizes ) > Limits::SIZES_PER_ATTACHMENT ) ) {
			return self::OVERSIZE;
		}

		return null;
	}

	/**
	 * The file names that the metadata names: the original image and the file of each generated size. An entry that is not an array or holds no text as file is no name (it can only make an
	 * image match less); a name longer than a file name can be is CORRUPT, never cut.
	 *
	 * @param array<array-key, mixed> $data The metadata, within the bounds of bounded().
	 * @return list<string>|string The names, or the word of the refusal.
	 */
	private static function names_of( array $data ): array|string {
		$found = array();
		$files = array();

		if ( isset( $data['original_image'] ) && is_string( $data['original_image'] ) ) {
			$files[] = $data['original_image'];
		}

		$sizes = $data['sizes'] ?? null;
		$list  = is_array( $sizes ) ? $sizes : array();

		foreach ( $list as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$files[] = $size['file'];
			}
		}

		foreach ( $files as $file ) {
			$name = basename( $file );

			if ( strlen( $name ) > Limits::FILE_NAME_BYTES ) {
				return self::CORRUPT;
			}

			$found[] = $name;
		}

		return $found;
	}

	/**
	 * The address WordPress gives an attachment, built from the bounded stored file in the order wp_get_attachment_url() of the local WordPress builds it: the uploads folder, the scheme of an
	 * https page, then the filter of the same name. Null when the uploads folder has an error (core would take the guid, which this class does not read), when no address comes out, or when the
	 * filter answers anything that is not a text.
	 *
	 * @param int    $id   The attachment.
	 * @param string $file The stored file, not empty.
	 */
	private static function address( int $id, string $file ): ?string {
		global $pagenow;

		$uploads = wp_get_upload_dir();

		if ( false !== $uploads['error'] ) {
			return null;
		}

		if ( str_starts_with( $file, $uploads['basedir'] ) ) {
			$url = str_replace( $uploads['basedir'], $uploads['baseurl'], $file );
		} elseif ( str_contains( $file, 'wp-content/uploads' ) ) {
			$url = trailingslashit( $uploads['baseurl'] . '/' . self::relative_path( $file ) ) . wp_basename( $file );
		} else {
			$url = $uploads['baseurl'] . '/' . $file;
		}

		if ( '' === $url ) {
			return null;
		}

		if ( is_ssl() && ! is_admin() && 'wp-login.php' !== $pagenow ) {
			$url = set_url_scheme( $url );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_get_attachment_url is the WordPress core filter of wp_get_attachment_url(); it is applied last, as core applies it, so its name must not be prefixed.
		$url = apply_filters( 'wp_get_attachment_url', $url, $id );

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * The directory of a stored file relative to the uploads folder, as _wp_get_attachment_relative_path() of the local WordPress makes it (a copy: that function is private to core).
	 *
	 * @param string $file The stored file.
	 */
	private static function relative_path( string $file ): string {
		$directory = dirname( $file );

		if ( '.' === $directory ) {
			return '';
		}

		if ( str_contains( $directory, 'wp-content/uploads' ) ) {
			$directory = ltrim( substr( $directory, (int) strpos( $directory, 'wp-content/uploads' ) + 18 ), '/' );
		}

		return $directory;
	}

	/**
	 * The statement that asks one row for each of the posts in $ids, and the answer as a map by ID, accepted only when it is exactly that: as many rows as IDs, each with exactly the cells in $cells
	 * (the first of them holds the ID that was asked for, as a whole number), every ID asked for once and no other. Null (and the request refused from now on) for anything else, among them a
	 * statement that failed, one that never ran (an empty list), a row that is missing and a row that is not one that was asked for: none of them is an absence.
	 *
	 * @param array<int, int>    $ids       The posts the statement asks about, at least one, each once.
	 * @param array<int, string> $cells     The names of the cells of a row, in order, the first one being the ID.
	 * @param string             $format    The statement, built from literal text and the placeholders (see wanted()), with %d, %s and %i placeholders only.
	 * @param int|string         ...$values One value for each placeholder.
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<string> $cells
	 * @return array<int, array<string, mixed>>|null
	 */
	private function asked( array $ids, array $cells, string $format, int|string ...$values ): ?array {
		$found = $this->run( $format, ...$values );

		if ( null === $found || count( $found ) !== count( $ids ) ) {
			$this->refused = self::FAILED;

			return null;
		}

		$wanted   = array_flip( $ids );
		$answered = array();

		foreach ( $found as $row ) {
			$id = is_array( $row ) && array_keys( $row ) === $cells ? self::whole( $row[ $cells[0] ] ) : null;

			if ( null === $id || ! isset( $wanted[ $id ] ) || isset( $answered[ $id ] ) ) {
				$this->refused = self::FAILED;

				return null;
			}

			$answered[ $id ] = $row;
		}

		return $answered;
	}

	/**
	 * The list of the IDs a statement asks about, as a derived table "w" with the cell "wanted_id": one SELECT of a placeholder for each ID, joined by UNION ALL. The statement joins the table it
	 * reads to it with a LEFT JOIN, so that every ID is an answered row whether the table has a row for it or not.
	 *
	 * @param int $count The number of IDs, at least one.
	 */
	private static function wanted( int $count ): string {
		return '( SELECT %d AS wanted_id' . str_repeat( ' UNION ALL SELECT %d', max( 0, $count - 1 ) ) . ' ) AS w';
	}

	/**
	 * Prepares and runs one statement; the rows as lists of cells, null (and the request refused from now on) when the database cannot prepare it, reports an error or answers anything that is not
	 * a list of rows (WordPress answers a failed statement with an empty list and says so only in last_error). The result of the statement before is cleared first (wpdb::flush()): a statement
	 * that never runs (the database is not ready, a "query" filter emptied it) returns before wpdb clears its result, and get_results() would then hand out the rows of the statement before it. An
	 * empty list is returned as it is; what it means is for the caller to say, and no caller reads it as an absence without the answered rows of asked().
	 *
	 * @param string     $format    Statement with %d, %s and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return list<mixed>|null
	 */
	private function run( string $format, int|string ...$values ): ?array {
		$statement = $this->database->prepare( $format, ...$values );

		if ( ! is_string( $statement ) ) {
			$this->refused = self::FAILED;

			return null;
		}

		$this->database->flush();

		$found = $this->database->get_results( $statement, ARRAY_A );

		if ( ! is_array( $found ) || '' !== $this->database->last_error || ! array_is_list( $found ) ) {
			$this->refused = self::FAILED;

			return null;
		}

		return $found;
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or leading zero that fit an integer. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	private static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
			return null;
		}

		$largest = (string) PHP_INT_MAX;

		if ( strlen( $value ) > strlen( $largest ) || ( strlen( $value ) === strlen( $largest ) && strcmp( $value, $largest ) > 0 ) ) {
			return null;
		}

		return (int) $value;
	}
}
