<?php
/**
 * The page of eligible objects the bulk editor shows: a bounded keyset page of posts or terms the person may edit, with what their SEO document holds now.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Term;

/**
 * The list of the bulk editor is NOT a query of the whole site. It is a keyset walk over the primary key (SourceDb: a page of IDs after a cursor, ordered by ID,
 * at most Capacity::READ_PAGE at a time) of ONE supported post type or ONE supported taxonomy, and it fills one page of the list:
 *
 *  - an object the person may not edit (the right asked of the person on that very post or term, as the engine asks it before every write) is not on the page and
 *    is only counted ("forbidden"): the list never shows, names or counts by title an object that cannot be edited;
 *  - an object whose stored document cannot be read as one (a newer version, damaged, two rows, over the bound of the read, a read that failed) is on the page
 *    with its reason and cannot be edited (a list never shows it as an empty document);
 *  - the filter "missing" keeps only the objects whose document does not set a given field;
 *  - at most Capacity::SCAN_OBJECTS objects are looked at for one page; when the page is not full by then the answer says so and gives the cursor to go on;
 *  - the page is Capacity::BULK_PAGE_MIN to BULK_PAGE_MAX objects, and "next" is the cursor of the page after it (null at the end). There is no total and no
 *    offset: nothing counts or loads the whole site.
 *
 * It reads and writes nothing else: the rows carry the plain text of the title and of the fields the table edits, never markup.
 */
final class BulkLister {

	/**
	 * Creates the lister.
	 *
	 * @param SourceDb      $db      The bounded database reads.
	 * @param ObjectSupport $support The supported post types and taxonomies.
	 * @param Rights        $rights  Who may write what.
	 * @param int           $blog    The ID of this site.
	 * @param string        $site    The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * One page of the list.
	 *
	 * @param int    $user     The user who looks.
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string $subtype  The post type of the posts, or the taxonomy of the terms.
	 * @param int    $after    The ID the page continues after, 0 for the first page.
	 * @param int    $per_page How many objects the page holds (clamped to the bounds).
	 * @param string $missing  A field of the SEO document: only objects that do not set it are listed; empty for no filter.
	 * @return array{status: string, code: string, rows: list<array{id: int, title: string, state: string, blocked: string, doc: array<string, string|bool>}>, next: int|null, forbidden: int, unreadable: int}
	 */
	public function page( int $user, string $type, string $subtype, int $after, int $per_page, string $missing ): array {
		$none = array(
			'status'     => 'refused',
			'code'       => Code::INVALID_REQUEST,
			'rows'       => array(),
			'next'       => null,
			'forbidden'  => 0,
			'unreadable' => 0,
		);

		$terms = Item::OBJECT_TERM === $type;

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || $after < 0 ) {
			return $none;
		}

		if ( $terms ? ! $this->support->supports_taxonomy( $subtype ) : ! $this->support->supports_post_type( $subtype ) ) {
			return $none;
		}

		$per_page = max( Capacity::BULK_PAGE_MIN, min( Capacity::BULK_PAGE_MAX, $per_page ) );
		$rows     = array();
		$taken    = 0;
		$last     = $after;
		$scanned  = 0;
		$more     = false;
		$out      = array(
			'forbidden'  => 0,
			'unreadable' => 0,
		);

		while ( $taken < $per_page && ! $more ) {
			if ( $scanned >= Capacity::SCAN_OBJECTS ) {
				$more = true;

				break;
			}

			$ids = $terms ? $this->db->term_ids( $subtype, $last, Capacity::READ_PAGE ) : $this->db->post_ids( $last, Capacity::READ_PAGE, array( $subtype ) );

			if ( null === $ids ) {
				return array_replace(
					$none,
					array(
						'status' => 'failed',
						'code'   => Code::READ_FAILED,
					)
				);
			}

			if ( array() === $ids ) {
				break;
			}

			if ( ! $terms ) {
				_prime_post_caches( $ids, false, false );
			}

			$docs = $this->db->meta( $type, $ids, array( OwnedData::META_KEY ) );

			foreach ( $ids as $id ) {
				++$scanned;

				if ( count( $rows ) >= $per_page ) {
					$more = true;

					break;
				}

				$last  = $id;
				$shell = Item::make( 1, Item::TARGET_SEO, $type, $id, $terms ? $subtype : '', array(), '', $this->blog, 0, array(), $this->site, array() );

				if ( '' !== $this->rights->refusal( $shell, $user ) ) {
					++$out['forbidden'];

					continue;
				}

				$doc = SeoDocs::read( $docs[ $id ] ?? array() );

				if ( '' !== $missing && null !== $doc && isset( $doc[ $missing ] ) ) {
					continue;
				}

				if ( null === $doc ) {
					++$out['unreadable'];
				}

				$rows[] = array(
					'id'      => $id,
					'title'   => $this->title_of( $type, $id, $subtype ),
					'state'   => $this->state_of( $type, $id, $subtype ),
					'blocked' => null === $doc ? Code::BLOCKED_DOCUMENT : '',
					'doc'     => $doc ?? array(),
				);

				++$taken;
			}

			if ( count( $ids ) < Capacity::READ_PAGE && ! $more ) {
				break;
			}
		}

		return array(
			'status'     => 'ok',
			'code'       => '',
			'rows'       => $rows,
			// A page that is exactly full may or may not be the last one: the cursor is given, and the page after it says there is nothing more when that is so.
			'next'       => $more || count( $rows ) >= $per_page ? $last : null,
			'forbidden'  => $out['forbidden'],
			'unreadable' => $out['unreadable'],
		);
	}

	/**
	 * The rows of a NAMED selection of posts of one post type (the posts picked on the post list screen), in the order they were named. The IDs come from a request and are a service boundary: they are never
	 * repaired. A selection that is not a non-empty list of distinct positive integers (no key, no numeric string, no float, no zero, no repeat) is refused as a whole, before the post cache is primed, before
	 * any metadata is read and before any right is asked; so is a post type that the object support does not list. Of a valid selection the first Capacity::READ_PAGE IDs are read; the rest is counted as
	 * "forbidden", never dropped. A post that does not exist or is of another post type is not a row and is counted as "forbidden" without a right being asked (the answer never tells the two apart), and a post
	 * the person may not edit (the right asked of the person on that very post, as the engine asks it before every write) is not a row and is counted as well. A post whose stored document cannot be read as one is
	 * a row with its reason. It reads and writes nothing else.
	 *
	 * @param int          $user      The user who looks.
	 * @param string       $post_type The post type of the posts.
	 * @param array<mixed> $ids       The post IDs, as named.
	 * @return array{status: string, code: string, rows: list<array{id: int, title: string, state: string, blocked: string, doc: array<string, string|bool>}>, forbidden: int, unreadable: int}
	 */
	public function for_posts( int $user, string $post_type, array $ids ): array {
		$none = array(
			'status'     => 'refused',
			'code'       => Code::INVALID_REQUEST,
			'rows'       => array(),
			'forbidden'  => 0,
			'unreadable' => 0,
		);

		if ( ! self::selection( $ids ) || ! $this->support->supports_post_type( $post_type ) ) {
			return $none;
		}

		$read = array_slice( $ids, 0, Capacity::READ_PAGE );
		$out  = array(
			'forbidden'  => count( $ids ) - count( $read ),
			'unreadable' => 0,
		);
		$rows = array();

		_prime_post_caches( $read, false, false );

		$docs = $this->db->meta( Item::OBJECT_POST, $read, array( OwnedData::META_KEY ) );

		foreach ( $read as $id ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post || $post->post_type !== $post_type ) {
				++$out['forbidden'];

				continue;
			}

			$shell = Item::make( 1, Item::TARGET_SEO, Item::OBJECT_POST, $id, '', array(), '', $this->blog, 0, array(), $this->site, array() );

			if ( '' !== $this->rights->refusal( $shell, $user ) ) {
				++$out['forbidden'];

				continue;
			}

			$doc = SeoDocs::read( $docs[ $id ] ?? array() );

			if ( null === $doc ) {
				++$out['unreadable'];
			}

			$rows[] = array(
				'id'      => $id,
				'title'   => wp_strip_all_tags( $post->post_title ),
				'state'   => $post->post_status,
				'blocked' => null === $doc ? Code::BLOCKED_DOCUMENT : '',
				'doc'     => $doc ?? array(),
			);
		}

		return array(
			'status'     => 'ok',
			'code'       => '',
			'rows'       => $rows,
			'forbidden'  => $out['forbidden'],
			'unreadable' => $out['unreadable'],
		);
	}

	/**
	 * Whether the value is a non-empty list (keys 0, 1, 2, ...) of distinct positive integers: exactly that, with nothing cast, filtered or merged.
	 *
	 * @param array<mixed> $ids The selection.
	 * @phpstan-assert-if-true list<positive-int> $ids
	 */
	private static function selection( array $ids ): bool {
		if ( array() === $ids || ! array_is_list( $ids ) ) {
			return false;
		}

		$seen = array();

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return false;
			}

			$seen[ $id ] = true;
		}

		return true;
	}

	/**
	 * The title of an object as plain text.
	 *
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $id       The ID.
	 * @param string $subtype  The taxonomy of a term.
	 */
	private function title_of( string $type, int $id, string $subtype ): string {
		if ( Item::OBJECT_TERM === $type ) {
			$term = get_term( $id, $subtype );

			return $term instanceof WP_Term ? wp_strip_all_tags( $term->name ) : '';
		}

		$post = get_post( $id );

		return $post instanceof WP_Post ? wp_strip_all_tags( $post->post_title ) : '';
	}

	/**
	 * The status of a post (draft, publish, ...), empty for a term.
	 *
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $id       The ID.
	 * @param string $subtype  The taxonomy of a term.
	 */
	private function state_of( string $type, int $id, string $subtype ): string {
		if ( Item::OBJECT_TERM === $type || '' === $subtype ) {
			return '';
		}

		$post = get_post( $id );

		return $post instanceof WP_Post ? $post->post_status : '';
	}
}
