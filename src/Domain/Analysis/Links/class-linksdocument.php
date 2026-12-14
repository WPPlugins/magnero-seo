<?php
/**
 * The stored link facts of one post: its outgoing links, its incoming links, and its images.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\Document;

/**
 * Everything the link scan knows about one post (LNK-01 to LNK-04, LNK-07, LNK-08, IMG-01), in one bounded document:
 *
 *  - `edges`: its distinct outgoing links, at most MAX_EDGES (the rest is counted in the `ov` statistic);
 *  - `inbound`: the posts that link to it, with the anchor each uses, at most MAX_INBOUND; `inbound_capped` says that there are more;
 *  - `images`: the images with a missing or weak alt text, at most MAX_IMAGES (the rest is counted in `mo`);
 *  - `stats`: counters (see STATS);
 *  - two generations: `generation` is the scan generation the inbound list belongs to (a list of an older generation is ignored and
 *    rebuilt), `edges_generation` is the generation under which its outgoing links were registered in the lists of their targets;
 *  - the write-ahead record of the graph updates that start from this post (LinkGraphWriter): `claim` counts the changes that a scan or a
 *    forget of this post made to the record, so a scan that was overtaken can tell that it was; `journal` lists, at most MAX_JOURNAL, the
 *    posts whose incoming list may hold an entry of this post beyond what `edges` says (a scan that stopped halfway), so the next scan
 *    or forget of this post can take such an entry back; `revision`, on the document of a TARGET, counts the clean-ups that touched it, so
 *    that a write that was decided before such a clean-up cannot be stored after it;
 *  - `claim_token`: a token that the run that made the last claim chose for itself. A claim number alone is a counter that starts again
 *    from zero when the document is deleted and made anew, so a writer that stalled with number 1 could meet a number 1 of somebody else;
 *    a claim is held by the number AND the token, and a token is never chosen twice.
 *
 * Stored as {"v":2,"g":..,"og":..,"at":..,"o":[edges],"i":[[source,anchor]...],"ic":bool,"m":[images],"st":{...},"aw":true,"iw":true,
 * "tw":true,"sq":n,"j":[ids],"rv":n,"ct":"hex"}; "aw", "iw" and "tw" only exist when true, so a database search can find posts with weak
 * anchors, weak images or targets that need attention, and "i":[] finds posts that nothing links to; "sq", "j", "rv" and "ct" only exist
 * when they are not zero or empty ("ct" only next to a "sq"). Version 1 (the same without the last four) is read as it is and rewritten as
 * version 2 by the next change; a build that only knows version 1 stops at a version 2 document and leaves it alone, which keeps the
 * journal from being dropped by a rewrite.
 */
final class LinksDocument {

	public const VERSION = 2;

	public const MAX_EDGES   = 200;
	public const MAX_INBOUND = 100;
	public const MAX_IMAGES  = 50;

	/**
	 * Most posts a journal lists: the registered targets of a scan that stopped (at most MAX_EDGES), the targets it was adding (at most
	 * MAX_EDGES) and the leftovers of an earlier stop that could not be cleaned yet.
	 */
	public const MAX_JOURNAL = 600;

	/**
	 * Largest claim number or revision a document can hold. A number never wraps (a stale writer that holds claim 1 must not match a claim 1 that
	 * came after the counter started again): the writer refuses a post whose claim is within CLAIM_RESERVE of it, and a clean-up refuses a target
	 * whose revision is at it.
	 */
	public const MAX_CLAIM = 2000000000;

	/**
	 * Claim numbers kept free at the top: one run moves the claim on at most four times (cleaning an overlong journal, then a claim and a commit).
	 */
	public const CLAIM_RESERVE = 4;

	/**
	 * Counters: oi internal links, oe external links, ot other links (fragment, mail, phone ...), od distinct edges, ou unresolved
	 * internal targets, ob unpublished, trashed or protected targets, on noindex targets, or redirected targets, aw weak anchors, mi
	 * images, ma without alt, mw with a weak alt, md decorative (empty alt), mt without title, ov edges that did not fit, mo images
	 * that did not fit.
	 */
	public const STATS = array( 'oi', 'oe', 'ot', 'od', 'ou', 'ob', 'on', 'or', 'aw', 'mi', 'ma', 'mw', 'md', 'mt', 'ov', 'mo' );

	/**
	 * What a claim token looks like: 8 to 32 lowercase hexadecimal characters.
	 */
	public const TOKEN_PATTERN = '/^[0-9a-f]{8,32}$/D';

	public const FRAGMENT_ORPHAN = '"i":[]';
	public const FRAGMENT_ANCHOR = '"aw":true';
	public const FRAGMENT_IMAGE  = '"iw":true';
	public const FRAGMENT_TARGET = '"tw":true';

	/**
	 * Creates the document; blank(), with_scan() and from_document() are the way in.
	 *
	 * @param int                                             $generation       Generation of the inbound list.
	 * @param int                                             $edges_generation Generation under which the outgoing links were registered.
	 * @param int                                             $scanned_at       Unix time the outgoing links last changed, 0 for a post that was never scanned.
	 * @param Edge[]                                          $edges            The outgoing links.
	 * @param array<int, array{source: int, anchor: string}>  $inbound          The incoming links.
	 * @param bool                                            $inbound_capped   Whether there are more incoming links than are listed.
	 * @param array<int, array{src: string, codes: string[]}> $images           The images with an alt problem.
	 * @param array<string, int>                              $stats            Counters by STATS name.
	 * @param int                                             $claim            Number of the last change a scan or forget of this post made to its record, 0 for none.
	 * @param array<int, int>                                 $journal          Posts whose incoming list may hold an entry of this post that `edges` does not account for, ascending.
	 * @param int                                             $revision         Number of the clean-ups that touched this document as a target, 0 for none.
	 * @param string                                          $claim_token      The token of the run that made the last claim, empty for none (a document that no scan has claimed).
	 */
	private function __construct(
		public readonly int $generation,
		public readonly int $edges_generation,
		public readonly int $scanned_at,
		public readonly array $edges,
		public readonly array $inbound,
		public readonly bool $inbound_capped,
		public readonly array $images,
		public readonly array $stats,
		public readonly int $claim = 0,
		public readonly array $journal = array(),
		public readonly int $revision = 0,
		public readonly string $claim_token = '',
	) {
	}

	/**
	 * The same document with some fields replaced.
	 *
	 * @param array<string, mixed> $changes The new value of each field to replace, by property name.
	 */
	private function replaced( array $changes ): self {
		$next = $changes + get_object_vars( $this );

		return new self(
			(int) $next['generation'],
			(int) $next['edges_generation'],
			(int) $next['scanned_at'],
			(array) $next['edges'],
			(array) $next['inbound'],
			(bool) $next['inbound_capped'],
			(array) $next['images'],
			(array) $next['stats'],
			(int) $next['claim'],
			(array) $next['journal'],
			(int) $next['revision'],
			(string) $next['claim_token'],
		);
	}

	/**
	 * A document with nothing in it, for a post that was never scanned.
	 *
	 * @param int $generation Generation of the inbound list.
	 */
	public static function blank( int $generation ): self {
		return new self( $generation, 0, 0, array(), array(), false, array(), array() );
	}

	/**
	 * The same document with a new scan of the post: outgoing links, images and counters. The inbound list stays; the scanned
	 * time only moves when something changed.
	 *
	 * @param int                                             $now              Unix time.
	 * @param int                                             $edges_generation Generation the links are registered under.
	 * @param Edge[]                                          $edges            The outgoing links.
	 * @param array<int, array{src: string, codes: string[]}> $images           The images with an alt problem.
	 * @param array<string, int>                              $stats            Counters.
	 */
	public function with_scan( int $now, int $edges_generation, array $edges, array $images, array $stats ): self {
		$edges  = array_slice( $edges, 0, self::MAX_EDGES );
		$images = array_slice( $images, 0, self::MAX_IMAGES );
		$stats  = self::clean_stats( $stats );

		$same = $this->edges_generation === $edges_generation && self::edge_arrays( $edges ) === self::edge_arrays( $this->edges ) && $images === $this->images && $stats === $this->stats;

		return $this->replaced(
			array(
				'edges_generation' => $edges_generation,
				'scanned_at'       => $same && $this->scanned_at > 0 ? $this->scanned_at : $now,
				'edges'            => $edges,
				'images'           => $images,
				'stats'            => $stats,
			)
		);
	}

	/**
	 * The same document with a post that links to this one (or the anchor it uses changed). A list of an older generation is dropped
	 * first. A new source above the limit is not listed and sets the capped flag.
	 *
	 * @param int    $source     Id of the linking post.
	 * @param string $anchor     Its anchor text.
	 * @param int    $generation Current scan generation.
	 */
	public function with_inbound( int $source, string $anchor, int $generation ): self {
		$base   = $this->generation === $generation ? $this : $this->reset_inbound( $generation );
		$anchor = Edge::cut( $anchor, Edge::ANCHOR_MAX );
		$list   = $base->inbound;

		foreach ( $list as $index => $entry ) {
			if ( $entry['source'] === $source ) {
				if ( $entry['anchor'] === $anchor ) {
					return $base;
				}

				$list[ $index ] = array(
					'source' => $source,
					'anchor' => $anchor,
				);

				return $base->replaced( array( 'inbound' => $list ) );
			}
		}

		if ( count( $list ) >= self::MAX_INBOUND ) {
			return $base->inbound_capped ? $base : $base->replaced( array( 'inbound_capped' => true ) );
		}

		$list[] = array(
			'source' => $source,
			'anchor' => $anchor,
		);

		return $base->replaced( array( 'inbound' => $list ) );
	}

	/**
	 * The same document without a post that no longer links to this one.
	 *
	 * @param int $source Id of the linking post.
	 */
	public function without_inbound( int $source ): self {
		$list = array_values( array_filter( $this->inbound, static fn ( array $entry ): bool => $entry['source'] !== $source ) );

		return count( $list ) === count( $this->inbound ) ? $this : $this->replaced( array( 'inbound' => $list ) );
	}

	/**
	 * The same document with its outgoing links marked as no longer registered in the lists of their targets (after the source was
	 * removed from those lists), so that the next scan of the post registers every one of them again.
	 */
	public function unregistered(): self {
		return 0 === $this->edges_generation ? $this : $this->replaced( array( 'edges_generation' => 0 ) );
	}

	/**
	 * The same document with an empty inbound list of a generation.
	 *
	 * @param int $generation Scan generation.
	 */
	public function reset_inbound( int $generation ): self {
		return $this->replaced(
			array(
				'generation'     => $generation,
				'inbound'        => array(),
				'inbound_capped' => false,
			)
		);
	}

	/**
	 * The same document after a scan or forget of this post claimed it: the claim number and the posts whose incoming list may hold an entry
	 * of this post, ascending and without repeats. Whatever else the document holds, the incoming list included, stays.
	 *
	 * @param int                    $claim   The new claim number (see next_claim()).
	 * @param array<int, int|string> $journal The posts that may hold an entry of this post.
	 * @param string|null            $token   The token of the run that claims (see TOKEN_PATTERN); null keeps the token the document has.
	 */
	public function with_claim( int $claim, array $journal, ?string $token = null ): self {
		$ids = array_values( array_unique( array_map( 'intval', $journal ) ) );

		sort( $ids );

		return $this->replaced(
			array(
				'claim'       => $claim,
				'journal'     => $ids,
				'claim_token' => $token ?? $this->claim_token,
			)
		);
	}

	/**
	 * The same document after the change that finished a scan or forget of this post: the claim number moves on and the journal is empty,
	 * every post in it having been taken care of. The token stays: it is the token of the run that made the claim this change settles.
	 *
	 * @param int $claim The new claim number (see next_claim()).
	 */
	public function settled( int $claim ): self {
		return $this->replaced(
			array(
				'claim'   => $claim,
				'journal' => array(),
			)
		);
	}

	/**
	 * The same document after a clean-up touched it as the target of a post: its revision moves on, which makes any write that was decided
	 * on the text before the clean-up fail its compare-and-swap. The caller has checked revisions_exhausted().
	 */
	public function with_next_revision(): self {
		return $this->replaced( array( 'revision' => $this->revision + 1 ) );
	}

	/**
	 * Whether the claim number is too close to MAX_CLAIM for a run to move it on (see CLAIM_RESERVE). The post's graph is then left as it is and
	 * the call fails, rather than a number being used twice.
	 */
	public function claims_exhausted(): bool {
		return $this->claim > self::MAX_CLAIM - self::CLAIM_RESERVE;
	}

	/**
	 * Whether the revision cannot move on any more, so that a clean-up could not make a stale write fail.
	 */
	public function revisions_exhausted(): bool {
		return $this->revision >= self::MAX_CLAIM;
	}

	/**
	 * The number after a claim number. It never wraps: the caller has checked claims_exhausted().
	 *
	 * @param int $claim A claim number.
	 */
	public static function next_claim( int $claim ): int {
		return $claim + 1;
	}

	/**
	 * How many posts are known to link to this one (a lower bound when capped).
	 */
	public function inbound_count(): int {
		return count( $this->inbound );
	}

	/**
	 * Whether nothing links to the post: its list belongs to the generation and is empty and complete.
	 *
	 * @param int $generation Current scan generation.
	 */
	public function is_orphan( int $generation ): bool {
		return $this->generation === $generation && array() === $this->inbound && ! $this->inbound_capped;
	}

	/**
	 * A counter.
	 *
	 * @param string $name A name of STATS.
	 */
	public function stat( string $name ): int {
		return $this->stats[ $name ] ?? 0;
	}

	/**
	 * The distinct anchor texts of the incoming links, most used first, with how many posts use each (loose comparison, first
	 * spelling shown).
	 *
	 * @return array<int, array{anchor: string, posts: int}>
	 */
	public function inbound_anchors(): array {
		$groups = array();

		foreach ( $this->inbound as $entry ) {
			$key = AnchorQuality::key( $entry['anchor'] );

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'anchor' => $entry['anchor'],
					'posts'  => 0,
				);
			}

			++$groups[ $key ]['posts'];
		}

		$groups = array_values( $groups );

		usort( $groups, static fn ( array $a, array $b ): int => $b['posts'] <=> $a['posts'] );

		return $groups;
	}

	/**
	 * The stored document, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		$data = array(
			'v'  => self::VERSION,
			'g'  => $this->generation,
			'og' => $this->edges_generation,
			'at' => $this->scanned_at,
			'o'  => array_map( static fn ( Edge $edge ): array => $edge->to_array(), $this->edges ),
			'i'  => array_map( static fn ( array $entry ): array => array( $entry['source'], $entry['anchor'] ), $this->inbound ),
			'ic' => $this->inbound_capped,
			'm'  => $this->images,
			'st' => (object) $this->stats,
		);

		if ( $this->stat( 'aw' ) > 0 ) {
			$data['aw'] = true;
		}

		if ( $this->stat( 'ma' ) + $this->stat( 'mw' ) > 0 ) {
			$data['iw'] = true;
		}

		if ( $this->stat( 'ou' ) + $this->stat( 'ob' ) + $this->stat( 'on' ) + $this->stat( 'or' ) > 0 ) {
			$data['tw'] = true;
		}

		if ( $this->claim > 0 ) {
			$data['sq'] = $this->claim;
		}

		if ( array() !== $this->journal ) {
			$data['j'] = $this->journal;
		}

		if ( $this->revision > 0 ) {
			$data['rv'] = $this->revision;
		}

		if ( '' !== $this->claim_token ) {
			$data['ct'] = $this->claim_token;
		}

		return Document::encode( $data );
	}

	/**
	 * What a stored value is (a Document constant).
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function state( mixed $raw ): string {
		$document = Document::decode( $raw, self::VERSION );

		return Document::CURRENT === $document['state'] && null === self::from_document( $raw ) ? Document::INVALID : $document['state'];
	}

	/**
	 * The document of a stored value, or null when it is not exactly a document this class wrote.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$data       = $document['data'];
		$generation = Document::int( $data['g'] ?? null );
		$edges_gen  = Document::int( $data['og'] ?? null );
		$at         = Document::int( $data['at'] ?? null );
		$capped     = $data['ic'] ?? null;
		$out        = $data['o'] ?? null;
		$in         = $data['i'] ?? null;
		$images     = self::read_images( $data['m'] ?? null );
		$stats      = self::read_stats( $data['st'] ?? null );
		$claim      = Document::int( $data['sq'] ?? 0, 0, self::MAX_CLAIM );
		$revision   = Document::int( $data['rv'] ?? 0, 0, self::MAX_CLAIM );
		$journal    = self::read_journal( $data['j'] ?? array() );
		$token      = self::read_token( $data, $claim );

		if ( null === $generation || null === $edges_gen || null === $at || ! is_bool( $capped ) || null === $images || null === $stats || null === $claim || null === $revision || null === $journal || null === $token ) {
			return null;
		}

		if ( ! is_array( $out ) || ! array_is_list( $out ) || count( $out ) > self::MAX_EDGES || ! is_array( $in ) || ! array_is_list( $in ) || count( $in ) > self::MAX_INBOUND ) {
			return null;
		}

		$edges = array();

		foreach ( $out as $item ) {
			$edge = Edge::from_array( $item );

			if ( null === $edge ) {
				return null;
			}

			$edges[] = $edge;
		}

		$inbound = array();

		foreach ( $in as $item ) {
			$source = is_array( $item ) && 2 === count( $item ) ? Document::int( $item[0] ?? null, 1, 2000000000 ) : null;
			$anchor = is_array( $item ) ? Document::text( $item[1] ?? null, Edge::ANCHOR_MAX ) : null;

			if ( null === $source || null === $anchor ) {
				return null;
			}

			$inbound[] = array(
				'source' => $source,
				'anchor' => $anchor,
			);
		}

		return new self( $generation, $edges_gen, $at, $edges, $inbound, $capped, $images, $stats, $claim, $journal, $revision, $token );
	}

	/**
	 * Validates a stored claim token: none, or a token next to a claim number that is not zero.
	 *
	 * @param array<string, mixed> $data  Decoded document.
	 * @param int|null             $claim The validated claim number.
	 * @return string|null The token, empty for none, null when what is stored is not exactly what this class writes.
	 */
	private static function read_token( array $data, ?int $claim ): ?string {
		if ( ! array_key_exists( 'ct', $data ) ) {
			return '';
		}

		$token = $data['ct'];

		return is_string( $token ) && 1 === preg_match( self::TOKEN_PATTERN, $token ) && null !== $claim && $claim > 0 ? $token : null;
	}

	/**
	 * Validates a stored journal: a strictly ascending list of post ids, at most MAX_JOURNAL.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<int, int>|null
	 */
	private static function read_journal( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_JOURNAL ) {
			return null;
		}

		$ids  = array();
		$last = 0;

		foreach ( $raw as $item ) {
			$id = Document::int( $item, $last + 1, 2000000000 );

			if ( null === $id ) {
				return null;
			}

			$ids[] = $id;
			$last  = $id;
		}

		return $ids;
	}

	/**
	 * Validates stored counters.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<string, int>|null
	 */
	private static function read_stats( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$stats = array();

		foreach ( $raw as $name => $value ) {
			if ( ! in_array( $name, self::STATS, true ) || null === Document::int( $value, 0, 2000000000 ) ) {
				return null;
			}

			$stats[ (string) $name ] = $value;
		}

		return $stats;
	}

	/**
	 * Validates the stored image list.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<int, array{src: string, codes: string[]}>|null
	 */
	private static function read_images( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_IMAGES ) {
			return null;
		}

		$images = array();

		foreach ( $raw as $item ) {
			$src   = is_array( $item ) ? Document::text( $item['src'] ?? null, 80 ) : null;
			$codes = is_array( $item ) ? ( $item['codes'] ?? null ) : null;

			if ( null === $src || ! is_array( $codes ) || ! array_is_list( $codes ) || count( $codes ) > 6 ) {
				return null;
			}

			foreach ( $codes as $code ) {
				if ( ! is_string( $code ) || 1 !== preg_match( '/^[a-z_]{3,24}$/D', $code ) ) {
					return null;
				}
			}

			$images[] = array(
				'src'   => $src,
				'codes' => $codes,
			);
		}

		return $images;
	}

	/**
	 * Keeps only known counters.
	 *
	 * @param array<string, int> $stats Counters.
	 * @return array<string, int>
	 */
	private static function clean_stats( array $stats ): array {
		$clean = array();

		foreach ( self::STATS as $name ) {
			if ( isset( $stats[ $name ] ) && $stats[ $name ] > 0 ) {
				$clean[ $name ] = min( 2000000000, $stats[ $name ] );
			}
		}

		return $clean;
	}

	/**
	 * Edges as arrays, for comparison.
	 *
	 * @param Edge[] $edges Edges.
	 * @return array<int, array<string, mixed>>
	 */
	private static function edge_arrays( array $edges ): array {
		return array_map( static fn ( Edge $edge ): array => $edge->to_array(), $edges );
	}
}
