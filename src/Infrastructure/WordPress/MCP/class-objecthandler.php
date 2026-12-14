<?php
/**
 * The tools of the SEO data of one post or one term, and the searches that find them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Setup\Fingerprint;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Reads and changes the SEO fields through the meta repositories and the meta schema, the same as the editor box and the REST route.
 *
 * Rights. The right to edit the object was asked by the Guard before this runs (and the searches only list what the caller may edit); it stays the only right of the fourteen base fields. The
 * eight advanced robots directives need the content permission of the role policy as well, as they do in the technical module and in the sidebar of the editor, and it is asked here, of an ACTUAL
 * change of a directive (setting it, changing it, removing it), on the document the write is based on: a request that names a directive with the value it already has, or unsets one that is not set,
 * changes none and needs nothing, so a client that sends the whole document back keeps working. A refused request writes nothing at all, base fields included, and a dry run of a refused change is
 * refused too.
 *
 * Basis. The meta has no stored revision, so the basis of a write is the exact row: the document the fingerprint is made of, the document the change is merged into and the bytes the conditional write
 * is based on are ONE fresh read of the row (MetaRepository::fresh(), never the cache), and the write changes the row only while it still holds those bytes (MetaRepository::patch_from()). The
 * fingerprint a read or a preview hands out is therefore the one the write accepts, and a row that changed after the check is a refused write, never an overwrite. A caller that named the fingerprint
 * it expects is never rebased onto a document it did not see (STALE); a caller that named none has its change merged onto the document as it is, a bounded number of times, and what it does not name is
 * kept. A document that is not writable (a newer version, a damaged one) is never written, however late it appears.
 */
final class ObjectHandler implements Handler {

	/**
	 * The most times a change that names no fingerprint is merged onto a fresh read of the document, when the row is proven to have changed under the write.
	 */
	private const WRITE_ATTEMPTS = 3;

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'posts-find' => $this->posts( $args ),
			'post-seo-get' => $this->get( $this->services->post_meta, (int) $args['post_id'], array( 'post_id' => (int) $args['post_id'] ) + $this->post_facts( (int) $args['post_id'] ) ),
			'post-seo-update' => $this->update( $this->services->post_meta, 'post', (int) $args['post_id'], $args, $dry ),
			'terms-find' => $this->terms( $args ),
			'term-seo-get' => $this->get(
				$this->services->term_meta,
				(int) $args['term_id'], array(
					'taxonomy' => (string) $args['taxonomy'],
					'term_id'  => (int) $args['term_id'],
				)
			),
			'term-seo-update' => $this->update( $this->services->term_meta, 'term', (int) $args['term_id'], $args, $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * One page of the posts the caller may edit, newest change first.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function posts( array $args ): Outcome {
		$supported = $this->services->support->post_types();
		$type      = isset( $args['post_type'] ) ? (string) $args['post_type'] : '';

		if ( '' !== $type && ! in_array( $type, $supported, true ) ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'post_type', 'invalid_choice', 'This post type is not supported.' ) ) );
		}

		$page     = isset( $args['page'] ) ? (int) $args['page'] : 1;
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 20;
		$query    = new WP_Query(
			array(
				'post_type'              => '' === $type ? $supported : $type,
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'posts_per_page'         => $per_page + 1,
				'offset'                 => ( $page - 1 ) * $per_page,
				's'                      => isset( $args['search'] ) ? (string) $args['search'] : '',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$ids      = array_map( 'intval', $query->posts );
		$more     = count( $ids ) > $per_page;
		$items    = array();

		foreach ( array_slice( $ids, 0, $per_page ) as $id ) {
			$post = get_post( $id );

			if ( $post instanceof WP_Post && $this->services->access->user_can_edit_post( get_current_user_id(), $id ) ) {
				$items[] = array( 'post_id' => $id ) + $this->post_facts( $id );
			}
		}

		return Outcome::read(
			array(
				'page'     => $page,
				'per_page' => $per_page,
				'has_more' => $more,
				'items'    => $items,
			)
		);
	}

	/**
	 * The public facts of a post: type, status, title and the time of the last change (UTC). The title is plain text.
	 *
	 * @param int $id The post ID.
	 * @return array<string, mixed>
	 */
	private function post_facts( int $id ): array {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post ) {
			return array();
		}

		return array(
			'post_type'   => $post->post_type,
			'status'      => $post->post_status,
			'title'       => wp_strip_all_tags( $post->post_title ),
			'modified_at' => '0000-00-00 00:00:00' === $post->post_modified_gmt ? null : str_replace( ' ', 'T', $post->post_modified_gmt ) . 'Z',
		);
	}

	/**
	 * One page of the terms of a taxonomy the caller may edit, by name.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function terms( array $args ): Outcome {
		$taxonomy = (string) $args['taxonomy'];

		if ( ! $this->services->support->supports_taxonomy( $taxonomy ) ) {
			return Outcome::refused( Outcome::NOT_FOUND );
		}

		$page     = isset( $args['page'] ) ? (int) $args['page'] : 1;
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 20;
		$found    = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
				'number'     => $per_page + 1,
				'offset'     => ( $page - 1 ) * $per_page,
				'search'     => isset( $args['search'] ) ? (string) $args['search'] : '',
			)
		);
		$terms    = is_array( $found ) ? $found : array();
		$more     = count( $terms ) > $per_page;
		$items    = array();

		foreach ( array_slice( $terms, 0, $per_page ) as $term ) {
			if ( $term instanceof WP_Term && $this->services->access->user_can_edit_term( get_current_user_id(), (int) $term->term_id ) ) {
				$items[] = array(
					'term_id' => (int) $term->term_id,
					'name'    => wp_strip_all_tags( $term->name ),
					'slug'    => $term->slug,
					'count'   => (int) $term->count,
					'parent'  => (int) $term->parent,
				);
			}
		}

		return Outcome::read(
			array(
				'taxonomy' => $taxonomy,
				'page'     => $page,
				'per_page' => $per_page,
				'has_more' => $more,
				'items'    => $items,
			)
		);
	}

	/**
	 * Reads the SEO fields of one object with their fingerprint. The document is read fresh from the database, the same read an update is based on, so the fingerprint that is handed out is
	 * the one a write accepts. A document that is not writable (a newer version, a damaged one, a v1 one that a write would alter) is shown as the lenient reader sees it and says it is not writable.
	 *
	 * @param MetaRepository       $repository The repository of the object type.
	 * @param int                  $id         The post or term ID.
	 * @param array<string, mixed> $identity   Who the object is, for the answer.
	 */
	private function get( MetaRepository $repository, int $id, array $identity ): Outcome {
		$basis = $repository->fresh( $id );

		if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$writable = MetaRepository::FRESH_BLOCKED !== $basis['state'];
		$document = $writable ? $basis['document'] : $repository->get( $id );

		return Outcome::read(
			$identity + array(
				'meta'        => MetaSchema::expand( $document ),
				'fingerprint' => Fingerprint::of( $document ),
				'writable'    => $writable,
			)
		);
	}

	/**
	 * Changes the SEO fields given in "fields" of one object (see the class for the rights and the basis of a write).
	 *
	 * Every attempt starts from a fresh read of the row. The fingerprint is compared on that read, the change is merged into that document, the right to the directives is asked for the directives that
	 * change in it, and the write is a compare-and-swap on the exact bytes of that read. A write that is refused because the row changed meanwhile (WRITE_STALE) is STALE for a caller that named the
	 * fingerprint it expects (nothing is retried: it did not see what is there now), and is tried again on the new document, at most WRITE_ATTEMPTS times in all, for a caller that named none (what it does
	 * not name is kept, and the right is asked again for what changes in the new document). Anything else ends the call at once and nothing is retried.
	 *
	 * @param MetaRepository       $repository The repository of the object type.
	 * @param string               $type       Object type: post or term.
	 * @param int                  $id         The post or term ID.
	 * @param array<string, mixed> $args       The validated input.
	 * @param bool                 $dry        Whether the call is a dry run.
	 */
	private function update( MetaRepository $repository, string $type, int $id, array $args, bool $dry ): Outcome {
		$fields = is_array( $args['fields'] ?? null ) ? $args['fields'] : array();

		// The templates of a post may use the variables of the ACF mappings registered for ITS post type (the settings as they are now); a term takes none.
		$post_type = 'post' === $type ? get_post_type( $id ) : false;
		$issues    = MetaSchema::validate( $fields, is_string( $post_type ) ? $this->services->settings->get()->acf_tokens( $post_type ) : array() );

		if ( array() !== $issues ) {
			return Outcome::refused( Outcome::INVALID, $issues );
		}

		$expected = array_key_exists( 'expected_fingerprint', $args ) ? (string) $args['expected_fingerprint'] : null;
		$patch    = MetaSchema::normalize_patch( $fields );
		$attempts = null === $expected ? self::WRITE_ATTEMPTS : 1;

		for ( $attempt = 1; $attempt <= $attempts; ++$attempt ) {
			$basis = $repository->fresh( $id );

			// The database did not answer provably: nothing is known about the row, so nothing is previewed or written (this is not an object without a row).
			if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
				return Outcome::refused( Outcome::UNAVAILABLE );
			}

			// A document that is never written (a newer version, a damaged one): said as it is, for a preview as for a write, instead of a preview that no write could follow.
			if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
				return Outcome::refused( Outcome::BLOCKED, array(), ! $dry );
			}

			$current = $basis['document'];
			$print   = Fingerprint::of( $current );

			if ( null !== $expected && ! hash_equals( $print, $expected ) ) {
				return Outcome::refused( Outcome::STALE );
			}

			$merged = MetaSchema::merge( $current, $patch );
			$before = MetaSchema::expand( $current );
			$after  = MetaSchema::expand( $merged );
			$list   = array();

			foreach ( $after as $field => $value ) {
				if ( $before[ $field ] !== $value ) {
					$list[] = array(
						'field' => $field,
						'from'  => $before[ $field ],
						'to'    => $value,
					);
				}
			}

			if ( ! $this->may_change( $type, $id, array_column( $list, 'field' ) ) ) {
				return Outcome::refused( Outcome::FORBIDDEN );
			}

			if ( $dry ) {
				return Outcome::preview(
					array(
						'dry_run'              => true,
						'changes'              => $list,
						'fingerprint'          => $print,
						'would_be_fingerprint' => Fingerprint::of( $merged ),
					)
				);
			}

			if ( array() === $list ) {
				return Outcome::read(
					array(
						'changes'     => array(),
						'fingerprint' => $print,
					)
				);
			}

			$written = $repository->patch_from( $id, $basis, $patch );

			if ( MetaRepository::WRITE_STALE === $written['status'] ) {
				continue;
			}

			return match ( $written['status'] ) {
				MetaRepository::WRITE_WRITTEN => Outcome::done(
					array(
						'changes'     => $list,
						'meta'        => MetaSchema::expand( $written['document'] ),
						'fingerprint' => Fingerprint::of( $written['document'] ),
					),
					count( $list )
				),
				MetaRepository::WRITE_UNCHANGED => Outcome::read(
					array(
						'changes'     => array(),
						'fingerprint' => $print,
					)
				),
				MetaRepository::WRITE_BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
				default => Outcome::refused( Outcome::FAILED, array(), true, $written['note'] ),
			};
		}

		// The row changed under every attempt (or under the only one, of a caller that named the fingerprint it expects): nothing of the change was written.
		return Outcome::refused( Outcome::STALE, array(), true );
	}

	/**
	 * Whether the caller may make a change of these fields: always for the base fields, and for the advanced robots directives only with the content permission of the role policy on top of the
	 * right on the object (asked of the person who is signed in, the object first and the permission second, as the technical module does).
	 *
	 * @param string       $type   Object type: post or term.
	 * @param int          $id     The post or term ID.
	 * @param array<mixed> $fields The names of the fields that change.
	 */
	private function may_change( string $type, int $id, array $fields ): bool {
		if ( array() === array_intersect( $fields, MetaSchema::ROBOTS_FIELDS ) ) {
			return true;
		}

		$user = get_current_user_id();

		return 'term' === $type
			? $this->services->access->user_can_edit_term_with( $user, $id, Permission::CONTENT )
			: $this->services->access->user_can_edit_post_with( $user, $id, Permission::CONTENT );
	}
}
