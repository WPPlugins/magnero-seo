<?php
/**
 * The narrow WordPress and ACF API behind the custom field reader.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CustomFields;

use Closure;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;

/**
 * Ten separate seams, each one question: availability, blog, post facts, post type publicity, post type viewability, title, field definition, applicable groups, fields of a group
 * and one raw value. They are injected, so a test counts every call. Nothing here runs a callback of a field or falls back to general meta.
 *
 * The real API loads the raw post row with get_post() for the post facts and again for the title (WordPress serves it from its object cache or reads the
 * whole row, and a related post that bbPress governs lets ObjectFacts read its forum chain, post meta and BuddyPress groups the same way); what is consumed
 * from it is the facts of the post facts seam and, for the title seam, the title alone. No promise of zero queries is made. The post facts are the shared
 * ObjectFacts of the actual post: the effective status (get_post_status()) and the actual password flag, whether a bbPress topic with the closed status is confirmed as a public publication, and
 * whether the community (a private or hidden forum, a group forum, a broken link) keeps an anonymous visitor out. No current user, no capability.
 */
final class Api {

	/**
	 * ACF functions the real API needs.
	 */
	private const ACF_FUNCTIONS = array( 'get_field_object', 'get_field', 'acf_get_field_groups', 'acf_get_fields' );

	/**
	 * Availability seam.
	 *
	 * @var Closure
	 */
	private Closure $available;

	/**
	 * Blog seam.
	 *
	 * @var Closure
	 */
	private Closure $blog_id;

	/**
	 * Post facts seam.
	 *
	 * @var Closure
	 */
	private Closure $post;

	/**
	 * Post type visibility seam.
	 *
	 * @var Closure
	 */
	private Closure $type_public;

	/**
	 * Post type viewability seam.
	 *
	 * @var Closure
	 */
	private Closure $type_viewable;

	/**
	 * Title seam.
	 *
	 * @var Closure
	 */
	private Closure $title;

	/**
	 * Field definition seam.
	 *
	 * @var Closure
	 */
	private Closure $definition;

	/**
	 * Applicable groups seam.
	 *
	 * @var Closure
	 */
	private Closure $groups;

	/**
	 * Group fields seam.
	 *
	 * @var Closure
	 */
	private Closure $group_fields;

	/**
	 * Raw value seam.
	 *
	 * @var Closure
	 */
	private Closure $raw_value;

	/**
	 * Holds the seams.
	 *
	 * @param Closure $available     fn(): bool.
	 * @param Closure $blog_id       fn(): int.
	 * @param Closure $post          fn(int $post_id): ?array{type: string, status: string, password: bool, community_restricted: bool, publication: bool}, the effective status and the actual password flag, whether the community restricts the post (never folded into status or password) and whether a status other than "publish" is a confirmed public publication.
	 * @param Closure $type_public   fn(string $post_type): bool, whether the post type is public.
	 * @param Closure $type_viewable fn(string $post_type): bool, whether WordPress can show its posts on the front end.
	 * @param Closure $title         fn(int $post_id): string, the raw stored title; the real one answers an empty text unless the post is public right now.
	 * @param Closure $definition    fn(string $key, int $post_id): mixed, the field definition without its value.
	 * @param Closure $groups        fn(int $post_id): mixed, the field groups that apply to the post.
	 * @param Closure $group_fields  fn(string $group_key): mixed, the top level field definitions of a group.
	 * @param Closure $raw_value     fn(string $key, int $post_id): mixed, the unformatted value.
	 */
	public function __construct(
		Closure $available,
		Closure $blog_id,
		Closure $post,
		Closure $type_public,
		Closure $type_viewable,
		Closure $title,
		Closure $definition,
		Closure $groups,
		Closure $group_fields,
		Closure $raw_value
	) {
		$this->available     = $available;
		$this->blog_id       = $blog_id;
		$this->post          = $post;
		$this->type_public   = $type_public;
		$this->type_viewable = $type_viewable;
		$this->title         = $title;
		$this->definition    = $definition;
		$this->groups        = $groups;
		$this->group_fields  = $group_fields;
		$this->raw_value     = $raw_value;
	}

	/**
	 * The API over the installed WordPress and ACF functions: the documented field object, field group, field and value functions, nothing else.
	 */
	public static function wordpress(): self {
		return new self(
			static function (): bool {
				foreach ( self::ACF_FUNCTIONS as $function_name ) {
					if ( ! function_exists( $function_name ) ) {
						return false;
					}
				}

				return true;
			},
			static fn (): int => (int) get_current_blog_id(),
			static function ( int $post_id ): ?array {
				$post = get_post( $post_id, OBJECT, 'raw' );

				if ( ! $post instanceof \WP_Post ) {
					return null;
				}

				$facts = ObjectFacts::facts( $post );

				return array(
					'type'                 => $post->post_type,
					'status'               => $facts['status'],
					'password'             => $facts['protected'],
					'community_restricted' => $facts['access_restricted'],
					'publication'          => $facts['publication'],
				);
			},
			static fn ( string $post_type ): bool => self::post_type_public( $post_type ),
			static fn ( string $post_type ): bool => self::post_type_viewable( $post_type ),
			// The title is rechecked on the post it is read from: status, password, community and post type are asked again now, so a post that became
			// private or restricted after the post facts were read gives no title.
			static function ( int $post_id ): string {
				$post = get_post( $post_id, OBJECT, 'raw' );

				if ( ! $post instanceof \WP_Post || ObjectFacts::facts( $post )['restricted'] ) {
					return '';
				}

				if ( ! self::post_type_public( $post->post_type ) || ! self::post_type_viewable( $post->post_type ) ) {
					return '';
				}

				return $post->post_title;
			},
			// The four ACF functions are looked up at call time and a missing one answers false, which the reader refuses as an invalid definition, group or value.
			static fn ( string $key, int $post_id ): mixed => self::acf( 'get_field_object', array( $key, $post_id, false, false ) ),
			static fn ( int $post_id ): mixed => self::acf( 'acf_get_field_groups', array( array( 'post_id' => $post_id ) ) ),
			static fn ( string $group_key ): mixed => self::acf( 'acf_get_fields', array( $group_key ) ),
			static fn ( string $key, int $post_id ): mixed => self::acf( 'get_field', array( $key, $post_id, false ) )
		);
	}

	/**
	 * Whether the post type is registered and public.
	 *
	 * @param string $post_type Post type.
	 */
	private static function post_type_public( string $post_type ): bool {
		$object = get_post_type_object( $post_type );

		return null !== $object && true === $object->public;
	}

	/**
	 * Whether WordPress can show the posts of the post type on the front end.
	 *
	 * @param string $post_type Post type.
	 */
	private static function post_type_viewable( string $post_type ): bool {
		return true === is_post_type_viewable( $post_type );
	}

	/**
	 * Calls one of the four ACF functions of the contract. Any other name, or a function that does not exist, answers false.
	 *
	 * @param string            $function_name Name out of ACF_FUNCTIONS.
	 * @param array<int, mixed> $arguments     Arguments of the call.
	 */
	private static function acf( string $function_name, array $arguments ): mixed {
		if ( ! in_array( $function_name, self::ACF_FUNCTIONS, true ) || ! function_exists( $function_name ) ) {
			return false;
		}

		return call_user_func_array( $function_name, $arguments );
	}

	/**
	 * Whether the ACF functions of the contract exist.
	 */
	public function available(): bool {
		return true === ( $this->available )();
	}

	/**
	 * The id of the current blog.
	 */
	public function blog_id(): int {
		$id = ( $this->blog_id )();

		return is_int( $id ) ? $id : 0;
	}

	/**
	 * Type, effective status (get_post_status(), as ObjectFacts reports it), password flag, community restriction and confirmed publication of a post on
	 * the current blog, or null when there is no such post. Any other shape is null too: the type and the status are non-empty text, both flags must be
	 * present and booleans, and a confirmed publication is a status other than "publish". There is no
	 * default that opens a post whose visibility is unknown, and the community restriction is never folded into the status or the password.
	 *
	 * @param int $post_id Post id.
	 *
	 * @return array{type: string, status: string, password: bool, community_restricted: bool, publication: bool}|null
	 */
	public function post( int $post_id ): ?array {
		$facts = ( $this->post )( $post_id );

		if ( ! is_array( $facts ) || ! isset( $facts['type'], $facts['status'], $facts['password'], $facts['community_restricted'], $facts['publication'] ) ) {
			return null;
		}

		if ( ! is_string( $facts['type'] ) || '' === $facts['type'] || ! is_string( $facts['status'] ) || '' === $facts['status'] || ! is_bool( $facts['password'] ) ) {
			return null;
		}

		if ( ! is_bool( $facts['community_restricted'] ) || ! is_bool( $facts['publication'] ) || ( $facts['publication'] && 'publish' === $facts['status'] ) ) {
			return null;
		}

		return array(
			'type'                 => $facts['type'],
			'status'               => $facts['status'],
			'password'             => $facts['password'],
			'community_restricted' => $facts['community_restricted'],
			'publication'          => $facts['publication'],
		);
	}

	/**
	 * Whether the post type is public.
	 *
	 * @param string $post_type Post type.
	 */
	public function type_public( string $post_type ): bool {
		return true === ( $this->type_public )( $post_type );
	}

	/**
	 * Whether WordPress can show the posts of the post type on the front end (public and publicly queryable).
	 *
	 * @param string $post_type Post type.
	 */
	public function type_viewable( string $post_type ): bool {
		return true === ( $this->type_viewable )( $post_type );
	}

	/**
	 * The raw stored title of a post. Only asked for a post that already passed the visibility checks; the real seam checks again on the post it reads.
	 *
	 * @param int $post_id Post id.
	 */
	public function title( int $post_id ): string {
		$title = ( $this->title )( $post_id );

		return is_string( $title ) ? $title : '';
	}

	/**
	 * The definition of a field, without its value.
	 *
	 * @param string $key     Field key.
	 * @param int    $post_id Post id.
	 */
	public function definition( string $key, int $post_id ): mixed {
		return ( $this->definition )( $key, $post_id );
	}

	/**
	 * The field groups that apply to the post.
	 *
	 * @param int $post_id Post id.
	 */
	public function groups( int $post_id ): mixed {
		return ( $this->groups )( $post_id );
	}

	/**
	 * The top level field definitions of a group.
	 *
	 * @param string $group_key Group key.
	 */
	public function group_fields( string $group_key ): mixed {
		return ( $this->group_fields )( $group_key );
	}

	/**
	 * The unformatted value of one field of one post.
	 *
	 * @param string $key     Field key.
	 * @param int    $post_id Post id.
	 */
	public function raw_value( string $key, int $post_id ): mixed {
		return ( $this->raw_value )( $key, $post_id );
	}
}
