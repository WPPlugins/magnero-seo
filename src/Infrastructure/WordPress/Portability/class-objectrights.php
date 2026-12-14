<?php
/**
 * The real rights of the engine: WordPress's own right on each post and term, and the permissions of the role policy for the rest.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Post_Type;
use WP_Term;

/**
 * Who may do what, in the way the rest of the product asks it:
 *
 *  - An import from another SEO plugin, a redirect import and a settings import change the site as a whole: they need the security permission (the one
 *    that holds the data check and migration), which only an administrator holds. Whatever else they write, the right on every post and term is asked
 *    again for every item.
 *  - A CSV import and the restore of a revision need the WordPress right to edit posts at all; each post or term is then judged by its own right. A bulk edit needs that right too, or the
 *    person's own capability to edit the posts of a supported custom post type (a person who edits only such a type): that is all it widens, and each post or term is judged by its own right.
 *  - The right on one object is WordPress's own edit_post or edit_term for the person the run is made for, asked at the moment of the write and again at
 *    a rollback. It is never replaced by anything of the role policy: an object that the person cannot edit is skipped with a reason, not coerced. The
 *    ordinary SEO fields of an object keep that contract alone (the same one the editor box and the REST fields follow); the two documents that belong to
 *    the delegated content analysis follow the contract of their own services as well: the focus keyphrases and the typed schema entries of a post need the
 *    content permission of the role policy BESIDES the right to edit that post (Access::user_can_edit_post_with, as the analysis and the advanced schema
 *    ask it), and never one instead of the other. The same holds for the eight advanced robots directives of the SEO document of a post or a term (MetaSchema::ROBOTS_FIELDS):
 *    an item that sets, changes or removes one of them needs the content permission besides the right on the object, as the editor, the REST routes, MCP, the registered meta and
 *    the classic fields ask it; naming a directive with the value it already has asks for nothing, the rollback of an item asks the same question of the same item, and the fourteen
 *    base fields keep the right on the object alone.
 *  - The write of an approved AI suggestion (an operation of the kind "ai": a title, a description, a FAQ or a how-to entry of one post) needs the right to edit
 *    posts and the content permission to run, and, for every item whose source is "ai", the content permission besides the right on that very post, the
 *    same two at the write and at a rollback.
 *  - The one exception to the type list of ObjectSupport is the alternative text of an attachment (the item of the target "attachment_alt", source "ai", one field): it needs the right to edit THAT attachment and the
 *    content permission, both, at the write and at the rollback; an object that is not an existing attachment, or an item of any other shape, never gets the exception.
 *  - A redirect rule item needs the redirects permission and a settings item the settings permission (the policy decides for people who are not
 *    administrators; an administrator holds all of them).
 */
final class ObjectRights implements Rights {

	/**
	 * Creates the rights.
	 *
	 * @param Access        $access  The object rights.
	 * @param ObjectSupport $support The supported post types and taxonomies.
	 * @param Gate|null     $gate    The gate of the role policy, null delegates nothing (only administrators pass a permission).
	 */
	public function __construct(
		private readonly Access $access,
		private readonly ObjectSupport $support,
		private readonly ?Gate $gate = null,
	) {
	}

	/**
	 * Whether the person may run operations of a kind.
	 *
	 * @param string $kind    An Operation kind.
	 * @param int    $user_id The user ID.
	 */
	public function may_run( string $kind, int $user_id ): bool {
		if ( $user_id < 1 ) {
			return false;
		}

		// A bulk edit of listed objects is also open to a person who edits posts of a supported custom post type of their own (its own capability to edit its posts) without the core right to edit posts.
		// Nothing else is widened: every object is still judged by the right on that very object, and the CSV import and the restore of a revision stay with the core right.
		if ( Operation::KIND_BULK === $kind ) {
			return user_can( $user_id, 'edit_posts' ) || $this->edits_supported_type( $user_id );
		}

		if ( in_array( $kind, array( Operation::KIND_CSV, Operation::KIND_RESTORE ), true ) ) {
			return user_can( $user_id, 'edit_posts' );
		}

		// The write of an approved AI suggestion needs the right to edit posts AND the content permission of the role policy (the same two the suggestion was made under).
		if ( Operation::KIND_AI === $kind ) {
			return user_can( $user_id, 'edit_posts' ) && $this->holds( $user_id, Permission::CONTENT );
		}

		return $this->holds( $user_id, Permission::SECURITY );
	}

	/**
	 * Whether the person holds, for at least one supported post type, that type's own capability to edit its posts (the capability a custom post type names for itself, read from the type, never a
	 * guessed name). The capability of a type that is not supported counts for nothing.
	 *
	 * @param int $user_id The user ID.
	 */
	private function edits_supported_type( int $user_id ): bool {
		foreach ( $this->support->post_types() as $type ) {
			$object = get_post_type_object( $type );

			if ( $object instanceof WP_Post_Type && is_string( $object->cap->edit_posts ?? null ) && '' !== $object->cap->edit_posts && user_can( $user_id, $object->cap->edit_posts ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the person may act on an operation that somebody made: its owner, or an administrator.
	 *
	 * @param int $owner   The user ID that asked for the preview.
	 * @param int $user_id The user ID that asks.
	 */
	public function may_manage( int $owner, int $user_id ): bool {
		return $user_id > 0 && ( $user_id === $owner || user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * Why the person may not write an item, empty when allowed.
	 *
	 * @param Item $item    The item.
	 * @param int  $user_id The user ID the run is made for.
	 */
	public function refusal( Item $item, int $user_id ): string {
		if ( $user_id < 1 ) {
			return Code::FORBIDDEN;
		}

		// The alternative text of an attachment is judged here, before the ordinary rules (which refuse attachments), and by nothing else.
		if ( Item::TARGET_ALT === $item->target ) {
			return $this->alt_refusal( $item, $user_id );
		}

		if ( Item::OBJECT_POST === $item->object_type ) {
			$post = $item->object_id > 0 ? get_post( $item->object_id ) : null;

			if ( ! $post instanceof WP_Post ) {
				return Code::OBJECT_MISSING;
			}

			if ( ! $this->support->supports_post_type( $post->post_type ) ) {
				return Code::NOT_SUPPORTED;
			}

			if ( ! $this->access->user_can_edit_post( $user_id, $item->object_id ) ) {
				return Code::FORBIDDEN;
			}

			if ( ( in_array( $item->target, array( Item::TARGET_FOCUS, Item::TARGET_SCHEMA ), true ) || self::changes_robots( $item ) || self::is_ai( $item ) ) && ! $this->holds( $user_id, Permission::CONTENT ) ) {
				return Code::FORBIDDEN;
			}

			return '';
		}

		if ( Item::OBJECT_TERM === $item->object_type ) {
			$term = $item->object_id > 0 && '' !== $item->key ? get_term( $item->object_id, $item->key ) : null;

			if ( ! $term instanceof WP_Term ) {
				return Code::OBJECT_MISSING;
			}

			if ( ! $this->support->supports_taxonomy( $item->key ) ) {
				return Code::NOT_SUPPORTED;
			}

			if ( ! $this->access->user_can_edit_term( $user_id, $item->object_id ) ) {
				return Code::FORBIDDEN;
			}

			// The advanced robots directives of a term need the content permission besides the right on the term, as everywhere else (the editor, REST, MCP, the registered meta, the classic fields).
			return self::changes_robots( $item ) && ! $this->holds( $user_id, Permission::CONTENT ) ? Code::FORBIDDEN : '';
		}

		if ( Item::OBJECT_RULE === $item->object_type ) {
			return $this->holds( $user_id, Permission::REDIRECTS ) ? '' : Code::FORBIDDEN;
		}

		return $this->holds( $user_id, Permission::SETTINGS ) ? '' : Code::FORBIDDEN;
	}

	/**
	 * Why the person may not write the alternative text of an attachment, empty when allowed: the item must be exactly that (a post object with an ID, no key, the source "ai", one field "alt"), the object an
	 * existing attachment, and the person must hold WordPress's own right to edit that attachment and the content permission of the role policy, asked again at every call (the apply and the rollback).
	 *
	 * @param Item $item    The item.
	 * @param int  $user_id The user ID the run is made for.
	 */
	private function alt_refusal( Item $item, int $user_id ): string {
		// An item built by hand can have no source, a sparse list or something that is not a field: each is refused here, before anything is read.
		$first = $item->fields[0] ?? null;

		if ( Item::OBJECT_POST !== $item->object_type || $item->object_id < 1 || '' !== $item->key || WriteContext::AI !== ( $item->source['p'] ?? null ) || 1 !== count( $item->fields ) || ! $first instanceof FieldChange || AltTarget::FIELD !== $first->field ) {
			return Code::INVALID_VALUE;
		}

		$post = get_post( $item->object_id );

		if ( ! $post instanceof WP_Post ) {
			return Code::OBJECT_MISSING;
		}

		if ( 'attachment' !== $post->post_type ) {
			return Code::NOT_SUPPORTED;
		}

		return $this->access->user_can_edit_post( $user_id, $item->object_id ) && $this->holds( $user_id, Permission::CONTENT ) ? '' : Code::FORBIDDEN;
	}

	/**
	 * Whether the item is the write of an approved AI suggestion (its source says "ai"): it needs the content permission besides the right on the object, at the apply and again at the rollback.
	 *
	 * @param Item $item The item.
	 */
	private static function is_ai( Item $item ): bool {
		return WriteContext::AI === $item->source['p'];
	}

	/**
	 * Whether the item changes an advanced robots directive of the SEO document: one of the eight robots fields of the item is set, changed or removed (its value after is not its value before). Naming a
	 * directive with the value it already has changes nothing and asks for nothing. The same question is asked when the item is taken back (the journal of the item has the same fields), so a rollback
	 * of a directive is a change of that directive. The fourteen base fields never make the item a robots item; an item with one of each is one write of one document and is judged as a whole.
	 *
	 * @param Item $item The item.
	 */
	private static function changes_robots( Item $item ): bool {
		if ( Item::TARGET_SEO !== $item->target ) {
			return false;
		}

		foreach ( $item->changed_fields() as $field ) {
			if ( in_array( $field->field, MetaSchema::ROBOTS_FIELDS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a person holds a permission of the role policy: the gate's answer, or, without a gate, whether the person is an administrator.
	 *
	 * @param int    $user_id    The user ID.
	 * @param string $permission A Permission constant.
	 */
	private function holds( int $user_id, string $permission ): bool {
		if ( null !== $this->gate ) {
			return $this->gate->allows_user( $user_id, $permission );
		}

		return user_can( $user_id, 'manage_options' ) && Permission::is_known( $permission );
	}
}
