<?php
/**
 * The CSV file: the export of the SEO fields of posts and terms, the upload of a file, and the preview of its rows part by part.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Csv;
use MagneroSEO\Domain\Portability\CsvTable;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Term;

/**
 * EXPORT. A bounded keyset walk over the posts of the supported types (or the terms of one supported taxonomy) in the order of their IDs, from a cursor: at most the
 * rows asked for (never more than Capacity::CSV_ROWS), at most Capacity::CSV_BYTES bytes, at most Capacity::SCAN_OBJECTS objects looked at; it never loads the whole
 * site. An object the person may not edit is not in the file and is only counted ("forbidden"); an object whose stored document cannot be read as one (a newer
 * version, damaged, two rows) is not in the file and is counted too: a file never shows an unreadable document as an empty one. When the walk stops before the end
 * (rows, bytes or objects) the answer gives the cursor of the next file; nothing is cut inside a row. The file is UTF-8 with a byte order mark, the cells that a
 * spreadsheet could read as a formula are protected by the reversible apostrophe rule (Csv), and the object is named by its ID.
 *
 * UPLOAD. The bytes are read in memory (never from a path or an address: the caller hands over the bytes of the file the person sent), judged as a whole and row by
 * row by CsvTable, and what is kept is only the valid rows, privately and for a limited time (UploadStore). A file with a structural problem is refused as a whole and
 * nothing is stored; a row with a problem is described (its line, a fixed word, the column) and left out.
 *
 * PREVIEW. plan() takes the rows of the upload from a cursor, at most Capacity::OBJECTS objects, and judges every row with the shared edit planner (the right of
 * the person on that object, the document read fresh, the fields that really change), in the mode "overwrite" (the default: the file is what the person wants) or
 * "keep" (only fields that are not set yet). A row whose object is missing, not allowed or unreadable is reported and left out, never coerced. At most EXAMINE_MAX rows
 * are looked at in one call; when that is used up before any change is found the answer says so and gives the cursor to continue from. A preview only READS the waiting
 * upload: it writes, queues and drops nothing (an expired upload is not dropped by it), the state of the stored row is told as it is (a newer, damaged or unreadable row is
 * refused with its own word, never "gone"), and the rights of the person are asked again after that read, before a row of the upload is used.
 *
 * The upload is stored by UploadStore, which asks the entitlement again right before its write (the callback of upload()) and answers typed: only a stored result carries an
 * identifier, and an upload that was replaced, not confirmed or blocked by a row that waits is told as such (put_code()).
 */
final class CsvService {

	/**
	 * The most rows one preview looks at, and the room an operation keeps for its header.
	 */
	public const EXAMINE_MAX  = 300;
	private const HEADER_ROOM = 16384;

	/**
	 * The most row problems a request summary names.
	 */
	private const ERRORS_SHOWN = 50;

	/**
	 * Creates the service.
	 *
	 * @param EditPlanner           $edits     The shared planner of one edit.
	 * @param UploadStore           $uploads   The private store of the uploaded file.
	 * @param SourceDb              $db        The bounded database reads (the pages of IDs, the stored documents of a page).
	 * @param ObjectSupport         $support   The supported post types and taxonomies.
	 * @param Rights                $rights    Who may write what.
	 * @param int                   $blog      The ID of this site.
	 * @param string                $site      The short hash of the home address of this site.
	 * @param AllowedVariables|null $variables The template variables of the registered ACF mappings, for the title and description templates of a file; none when null.
	 */
	public function __construct(
		private readonly EditPlanner $edits,
		private readonly UploadStore $uploads,
		private readonly SourceDb $db,
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
		private readonly ?AllowedVariables $variables = null,
	) {
	}

	/**
	 * Makes a file of the SEO fields of a part of the site.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string $taxonomy The taxonomy of the terms, empty for posts.
	 * @param int    $after    The ID the file continues after, 0 for the beginning.
	 * @param int    $limit    The most rows (1 to Capacity::CSV_ROWS).
	 * @return array{ok: bool, code: string, csv: string, rows: int, next_after: int|null, skipped: array<string, int>}
	 */
	public function export( int $user, string $type, string $taxonomy, int $after, int $limit ): array {
		$none = array(
			'ok'         => false,
			'code'       => '',
			'csv'        => '',
			'rows'       => 0,
			'next_after' => null,
			'skipped'    => array(),
		);

		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return array_replace( $none, array( 'code' => Code::NOT_PERMITTED ) );
		}

		$terms = Item::OBJECT_TERM === $type;

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || ( $terms && ! $this->support->supports_taxonomy( $taxonomy ) ) || $after < 0 ) {
			return array_replace( $none, array( 'code' => Code::INVALID_REQUEST ) );
		}

		$limit   = max( 1, min( Capacity::CSV_ROWS, $limit ) );
		$types   = $this->support->post_types();
		$rows    = array( CsvTable::header() );
		$bytes   = strlen( Csv::encode( $rows ) );
		$skipped = array();
		$scanned = 0;
		$last    = $after;
		$more    = false;
		$taken   = 0;

		while ( $taken < $limit && ! $more ) {
			if ( $scanned >= Capacity::SCAN_OBJECTS ) {
				$more = true;

				break;
			}

			$ids = $terms ? $this->db->term_ids( $taxonomy, $last, Capacity::READ_PAGE ) : $this->db->post_ids( $last, Capacity::READ_PAGE, $types );

			// The database could not give a page of IDs: the file is refused, never made from what was read so far and called complete.
			if ( null === $ids ) {
				return array_replace( $none, array( 'code' => Code::READ_FAILED ) );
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

				$shell = Item::make( 1, Item::TARGET_SEO, $type, $id, $taxonomy, array(), '', $this->blog, 0, array(), $this->site, array() );

				if ( '' !== $this->rights->refusal( $shell, $user ) ) {
					$skipped['forbidden'] = ( $skipped['forbidden'] ?? 0 ) + 1;
					$last                 = $id;

					continue;
				}

				$read = SeoDocs::read( $docs[ $id ] ?? array() );

				if ( null === $read ) {
					$skipped['unreadable_document'] = ( $skipped['unreadable_document'] ?? 0 ) + 1;
					$last                           = $id;

					continue;
				}

				$row  = CsvTable::export_row( $type, $id, $taxonomy, $this->title_of( $type, $id, $taxonomy ), $this->url_of( $type, $id, $taxonomy ), $read );
				$size = strlen( Csv::encode( array( $row ) ) ) - strlen( Csv::BOM );

				if ( $bytes + $size > Capacity::CSV_BYTES - 1024 || $taken >= $limit ) {
					$more = true;

					break;
				}

				$rows[] = $row;
				$bytes += $size;
				$last   = $id;
				++$taken;

				if ( $scanned >= Capacity::SCAN_OBJECTS ) {
					$more = true;

					break;
				}
			}

			if ( count( $ids ) < Capacity::READ_PAGE && ! $more ) {
				break;
			}
		}

		if ( count( $rows ) < 2 && ! $more ) {
			return array_replace(
				$none,
				array(
					'code'    => Code::NOTHING_TO_DO,
					'skipped' => $skipped,
				)
			);
		}

		return array(
			'ok'         => true,
			'code'       => '',
			'csv'        => Csv::encode( $rows ),
			'rows'       => count( $rows ) - 1,
			'next_after' => $more ? $last : null,
			'skipped'    => $skipped,
		);
	}

	/**
	 * Reads the bytes of a file the person sent and keeps its rows for the previews.
	 *
	 * @param int    $user  The user who sent the file.
	 * @param string $bytes The bytes of the file.
	 * @param string $name  The name of the file as the browser gave it (kept as plain characters only).
	 * @return array{ok: bool, code: string, id: string, columns: list<string>, ignored: list<string>, issues: list<array{column: string, code: string}>, total: int, rows: int, error_count: int, errors: list<array{l: int, c: string, f: string}>}
	 */
	public function upload( int $user, string $bytes, string $name ): array {
		$none = array(
			'ok'          => false,
			'code'        => '',
			'id'          => '',
			'columns'     => array(),
			'ignored'     => array(),
			'issues'      => array(),
			'total'       => 0,
			'rows'        => 0,
			'error_count' => 0,
			'errors'      => array(),
		);

		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return array_replace( $none, array( 'code' => Code::NOT_PERMITTED ) );
		}

		$table = CsvTable::read( $bytes, null === $this->variables ? array() : $this->variables->all() );

		if ( ! $table['ok'] ) {
			return array_replace(
				$none,
				array(
					'code'    => $table['code'],
					'columns' => $table['columns'],
					'issues'  => $table['issues'],
				)
			);
		}

		if ( array() === $table['rows'] ) {
			return array_replace(
				$none,
				array(
					'code'        => Code::NOTHING_TO_DO,
					'columns'     => $table['columns'],
					'ignored'     => $table['ignored'],
					'total'       => $table['total'],
					'error_count' => $table['error_count'],
					'errors'      => $table['errors'],
				)
			);
		}

		// The store asks again, right before every write and after the proven read of the row, whether the person may still upload (the entitlement is asked here too, but a
		// read that runs the hooks of other plugins stands between that first question and the write). What it answers is typed: only a stored result carries an identifier.
		$put = $this->uploads->put( $user, $name, $table, fn (): bool => $this->rights->may_run( Operation::KIND_CSV, $user ) );

		if ( UploadStore::STORED !== $put['status'] ) {
			return array_replace( $none, array( 'code' => self::put_code( $put['status'], $put['state'] ) ) );
		}

		return array_replace(
			$none,
			array(
				'ok'          => true,
				'id'          => $put['id'],
				'columns'     => $table['columns'],
				'ignored'     => $table['ignored'],
				'total'       => $table['total'],
				'rows'        => count( $table['rows'] ),
				'error_count' => $table['error_count'],
				'errors'      => $table['errors'],
			)
		);
	}

	/**
	 * Plans one part of the rows of the waiting file.
	 *
	 * @param string $upload_id The identifier the upload gave.
	 * @param int    $offset    The position in the rows of the file the part starts at (from 0).
	 * @param string $mode      Provider::OVERWRITE (the default) or Provider::KEEP.
	 * @param int    $user      The user who asks.
	 */
	public function plan( string $upload_id, int $offset, string $mode, int $user ): Plan {
		$mode    = Provider::KEEP === $mode ? Provider::KEEP : Provider::OVERWRITE;
		$request = array(
			'op'     => 'csv',
			'scope'  => 'csv',
			'upload' => $upload_id,
			'offset' => $offset,
			'mode'   => $mode,
		);

		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		// A preview is a read: it writes nothing and drops nothing, not even an expired upload. The row is read with the proof of the answer and its state is told as it is: a
		// newer, a damaged or an unreadable row is never "gone", and it is never shown to be empty.
		$snapshot = $this->uploads->inspect();
		$upload   = $snapshot['doc'];

		$refusal = match ( $snapshot['state'] ) {
			UploadStore::UNAVAILABLE => Code::READ_FAILED,
			UploadStore::NEWER => Code::FUTURE_DOCUMENT,
			UploadStore::CORRUPT => Code::CORRUPT_DOCUMENT,
			default => '',
		};

		if ( '' !== $refusal ) {
			return Plan::refused( $refusal, $request );
		}

		// Absent, expired (no longer within its time: nothing of it is used, and nothing of it is said to a person who is not its owner) or another identifier.
		if ( UploadStore::CURRENT !== $snapshot['state'] || null === $upload || $upload['id'] !== $upload_id ) {
			return Plan::refused( Code::UPLOAD_GONE, $request );
		}

		// The right is asked again after the read (it runs the hooks of other plugins), and the owner rule is judged on this very snapshot, before a row of it is used.
		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) || ( $upload['owner'] !== $user && ! $this->rights->may_manage( $upload['owner'], $user ) ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		$rows  = $upload['rows'];
		$total = count( $rows );

		if ( $offset < 0 || $offset >= $total ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request );
		}

		$items    = array();
		$errors   = array();
		$by_code  = array();
		$bytes    = 0;
		$position = $offset;
		$looked   = 0;
		$same     = 0;
		$planned  = 0;

		while ( $position < $total && $looked < self::EXAMINE_MAX && $planned < Capacity::OBJECTS ) {
			$row = $rows[ $position ];

			$made = $this->edits->plan( $planned + 1, (string) $row['t'], (int) $row['i'], (string) $row['x'], (array) $row['f'], $mode, array(), 'csv', (int) $row['l'], $user );

			if ( null !== $made['item'] ) {
				if ( $bytes + $made['item']->size() > Capacity::item_budget() - self::HEADER_ROOM ) {
					break;
				}

				$bytes  += $made['item']->size();
				$items[] = $made['item'];
				++$planned;
			} elseif ( '' !== $made['code'] ) {
				$by_code[ $made['code'] ] = ( $by_code[ $made['code'] ] ?? 0 ) + 1;

				if ( count( $errors ) < self::ERRORS_SHOWN ) {
					$errors[] = array(
						'l' => (int) $row['l'],
						'c' => $made['code'],
						'f' => $made['field'],
					);
				}
			} else {
				++$same;
			}

			++$position;
			++$looked;
		}

		$next             = $position < $total ? array( 'offset' => $position ) : null;
		$request['stats'] = array(
			'file_rows'   => $total,
			'looked_at'   => $looked,
			'planned'     => count( $items ),
			'unchanged'   => $same,
			'refused'     => array_sum( $by_code ),
			'by_code'     => $by_code,
			'file_errors' => $upload['error_count'],
		);

		$request['errors']   = $errors;
		$request['file']     = $upload['name'];
		$request['next_row'] = $position;

		if ( array() === $items ) {
			return null === $next ? Plan::refused( Code::NOTHING_TO_DO, $request ) : Plan::refused( Code::SCAN_LIMIT, $request + array( 'next' => $next ) );
		}

		return Plan::ok( $items, $request, $next );
	}

	/**
	 * The word of the family for what the store answered to a put that did not store.
	 *
	 * @param string $status The status of UploadStore::put().
	 * @param string $state  The state that blocked it (UploadStore::NEWER or CORRUPT), empty for none.
	 */
	private static function put_code( string $status, string $state ): string {
		return match ( $status ) {
			UploadStore::TOO_BIG => Code::UPLOAD_TOO_LARGE,
			UploadStore::BLOCKED => UploadStore::NEWER === $state ? Code::FUTURE_DOCUMENT : Code::CORRUPT_DOCUMENT,
			UploadStore::UNAVAILABLE => Code::READ_FAILED,
			UploadStore::DENIED => Code::NOT_PERMITTED,
			UploadStore::CONFLICT => Code::UPLOAD_CHANGED,
			UploadStore::UNCONFIRMED => Code::UPLOAD_UNCONFIRMED,
			default => Code::STORE_FAILED,
		};
	}

	/**
	 * The title of an object as information for the person who edits the file: plain text, never markup.
	 *
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $id       The ID.
	 * @param string $taxonomy The taxonomy of a term.
	 */
	private function title_of( string $type, int $id, string $taxonomy ): string {
		if ( Item::OBJECT_TERM === $type ) {
			$term = get_term( $id, $taxonomy );

			return $term instanceof WP_Term ? wp_strip_all_tags( $term->name ) : '';
		}

		$post = get_post( $id );

		return $post instanceof WP_Post ? wp_strip_all_tags( $post->post_title ) : '';
	}

	/**
	 * The address of an object as information for the person who edits the file, empty for none.
	 *
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $id       The ID.
	 * @param string $taxonomy The taxonomy of a term.
	 */
	private function url_of( string $type, int $id, string $taxonomy ): string {
		if ( Item::OBJECT_TERM === $type ) {
			$link = get_term_link( $id, $taxonomy );

			return is_string( $link ) ? $link : '';
		}

		$link = get_permalink( $id );

		return is_string( $link ) ? $link : '';
	}
}
