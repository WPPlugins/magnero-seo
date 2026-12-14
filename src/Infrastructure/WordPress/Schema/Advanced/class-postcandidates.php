<?php
/**
 * The posts that a selector of the propagation can reach, one bounded page at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\Condition;
use wpdb;

/**
 * Names the posts a change of the schema output can have moved the date of, as the tracker sees them: PUBLISHED posts of viewable types other than the media library. A scope is one of
 *
 *  - a post (Condition::POST): that post, when it is a candidate;
 *  - the posts of a term (Condition::TERM): the posts that have the term directly (the same reading the conditions of the templates are judged by);
 *  - the posts of a type (Condition::POST_TYPE): every candidate of the type;
 *  - SCHEMA: every candidate that has a schema document row of its own.
 *
 * One statement per page: a keyset walk (the IDs after the last one handled, in ascending order, at most the limit), so no offset is ever scanned, nothing but IDs is read, no post is loaded and no
 * cache is primed. The statements are prepared with literal text, placeholders and the names of the tables only. A database error is not an empty page: it answers null, and the caller stops and tries
 * again instead of believing that a scope is finished.
 */
final class PostCandidates {

	/**
	 * The scope of the posts that have a schema document of their own (it is not a selector of a template, so it is not one of the kinds of Condition).
	 */
	public const SCHEMA = 'schema';

	/**
	 * The most IDs of one page (at least Limits::PROPAGATION_IDS + 1 so term snapshots can detect truncation).
	 */
	public const MAX_PAGE = 501;

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database of WordPress.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * One page of the candidates of a scope: the IDs after $after, ascending, at most $limit of them.
	 *
	 * @param array<string, int|string> $scope The scope: "kind" (a Condition kind or SCHEMA), "subject" (the post type or taxonomy slug) and "id" (the post or term ID).
	 * @param int                       $after The last ID that was handled, 0 to start.
	 * @param int                       $limit The most IDs, 1 to MAX_PAGE.
	 * @return list<int>|null The IDs; empty when the scope has no more; null when the database failed.
	 */
	public function page( array $scope, int $after, int $limit ): ?array {
		$limit = max( 1, min( self::MAX_PAGE, $limit ) );
		$kind  = (string) ( $scope['kind'] ?? '' );
		$slug  = (string) ( $scope['subject'] ?? '' );
		$id    = (int) ( $scope['id'] ?? 0 );
		$types = self::types();

		if ( array() === $types ) {
			return array();
		}

		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$db    = $this->database;

		switch ( $kind ) {
			case Condition::POST:
				return $id < 1 ? array() : $this->ids(
					'SELECT p.ID FROM %i p WHERE p.ID = %d AND p.ID > %d AND p.post_status = %s AND p.post_type IN (' . $marks . ') ORDER BY p.ID ASC LIMIT %d',
					...array_merge( array( $db->posts, $id, $after, 'publish' ), $types, array( $limit ) )
				);

			case Condition::POST_TYPE:
				return in_array( $slug, $types, true ) ? $this->ids(
					'SELECT p.ID FROM %i p WHERE p.ID > %d AND p.post_status = %s AND p.post_type = %s ORDER BY p.ID ASC LIMIT %d',
					$db->posts,
					$after,
					'publish',
					$slug,
					$limit
				) : array();

			case Condition::TERM:
				return '' === $slug || $id < 1 ? array() : $this->ids(
					'SELECT DISTINCT p.ID FROM %i p INNER JOIN %i r ON r.object_id = p.ID INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s AND t.term_id = %d AND p.ID > %d AND p.post_status = %s AND p.post_type IN (' . $marks . ') ORDER BY p.ID ASC LIMIT %d',
					...array_merge( array( $db->posts, $db->term_relationships, $db->term_taxonomy, $slug, $id, $after, 'publish' ), $types, array( $limit ) )
				);

			case self::SCHEMA:
				return $this->ids(
					'SELECT DISTINCT p.ID FROM %i p INNER JOIN %i m ON m.post_id = p.ID WHERE m.meta_key = %s AND p.ID > %d AND p.post_status = %s AND p.post_type IN (' . $marks . ') ORDER BY p.ID ASC LIMIT %d',
					...array_merge( array( $db->posts, $db->postmeta, Names::META_KEY, $after, 'publish' ), $types, array( $limit ) )
				);

			default:
				return array();
		}
	}

	/**
	 * The candidates that have a term directly, read once (a snapshot, for a term that is about to be deleted): at most $limit IDs, ascending.
	 *
	 * @param string $taxonomy The taxonomy slug.
	 * @param int    $term_id  The term ID.
	 * @param int    $limit    The most IDs.
	 * @return list<int>|null The IDs; null when the database failed.
	 */
	public function of_term( string $taxonomy, int $term_id, int $limit ): ?array {
		return $this->page(
			array(
				'kind'    => Condition::TERM,
				'subject' => $taxonomy,
				'id'      => $term_id,
			),
			0,
			$limit
		);
	}

	/**
	 * The post types whose published posts the tracker follows: the viewable ones, the media library left out, in the order of their names.
	 *
	 * @return list<string>
	 */
	private static function types(): array {
		$types = array();

		foreach ( array_keys( get_post_types() ) as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) ) {
				$types[] = (string) $type;
			}
		}

		sort( $types, SORT_STRING );

		return $types;
	}

	/**
	 * Runs one prepared statement that answers post IDs.
	 *
	 * @param string     $format    The statement: literal text and %d, %s and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return list<int>|null The IDs in the order they came; null when the database failed or an answer is not an ID.
	 */
	private function ids( string $format, int|string ...$values ): ?array {
		$statement = $this->database->prepare( $format, ...$values );

		if ( ! is_string( $statement ) ) {
			return null;
		}

		$found = $this->database->get_col( $statement );

		if ( '' !== $this->database->last_error || ! is_array( $found ) ) {
			return null;
		}

		$ids = array();

		foreach ( $found as $cell ) {
			if ( ! is_string( $cell ) && ! is_int( $cell ) ) {
				return null;
			}

			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/', (string) $cell ) ) {
				return null;
			}

			$ids[] = (int) $cell;
		}

		return $ids;
	}
}
