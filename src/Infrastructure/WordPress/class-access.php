<?php
/**
 * Authorisation for Magnero SEO data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Authorisation for Magnero SEO data. Capability checks only; a nonce never replaces them.
 *
 * REST permission methods keep four outcomes apart: not signed in (401), object does not exist (404),
 * signed in but not allowed (403), allowed (true). Anonymous callers always get 401 first so they learn
 * nothing about which objects exist.
 *
 * Two kinds of right, never mixed up. The right on one object is WordPress's own (edit_post, edit_term) and is
 * checked by edit_post() and edit_term(); no grant of the product replaces it. A permission of the role policy
 * (Permission, answered by the Gate) is about the person and the feature, and permission() asks only that. An
 * action on an object that also needs a permission asks both, the object first, in edit_post_with() and
 * edit_term_with(). Without a gate nothing is delegated and only manage_options passes a permission.
 *
 * With a gate that is bound to a site (Gate::for_site()), every path here is bound to that site as well, the object-only ones included: while WordPress is on
 * another site, or the site cannot be observed, the answer is the fixed refusal (403, or "unavailable" for the proven form) and no post, term or capability is read first;
 * the site is observed between the support list, the object and the capability callbacks and once more before success, so an object of one site is never accepted after a callback
 * moved WordPress to another. The methods about the current person (permission(), manage_settings(), edit_post(), edit_term() and the two with-policy forms) also refuse an answer for a person
 * who changed meanwhile; the methods that are given a user (the user_can_* family) ask about exactly that user, with nobody signed in as well, and never pin or replace the current person.
 */
final class Access {

	/**
	 * Creates the access checker.
	 *
	 * @param ObjectSupport $support Post type and taxonomy support list.
	 * @param Gate|null     $gate    The gate of the role policy; null delegates nothing (only manage_options passes a permission).
	 */
	public function __construct( private readonly ObjectSupport $support, private readonly ?Gate $gate = null ) {
	}

	/**
	 * Whether the current user holds a permission of the role policy, as a REST permission result (401 not signed in, 403 not allowed).
	 *
	 * @param string $permission A Permission constant.
	 */
	public function permission( string $permission ): true|WP_Error {
		if ( null !== $this->gate ) {
			return $this->gate->permission( $permission );
		}

		if ( ! is_user_logged_in() ) {
			return $this->unauthenticated();
		}

		return current_user_can( 'manage_options' ) && Permission::is_known( $permission ) ? true : $this->forbidden();
	}

	/**
	 * Whether the current user may edit the SEO data of a post AND holds a permission of the role policy: the right on the post is asked first, so
	 * the answers 401, 404 and 403 of edit_post() come before the permission is looked at, and a permission never stands in for the right on the post.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $permission A Permission constant.
	 */
	public function edit_post_with( int $post_id, string $permission ): true|WP_Error {
		return $this->fenced(
			function () use ( $post_id, $permission ): true|WP_Error {
				$actor  = $this->actor();
				$object = $this->edit_post( $post_id );

				return true === $object ? $this->with_permission( $permission, $actor ) : $object;
			},
			fn (): WP_Error => $this->forbidden()
		);
	}

	/**
	 * Whether the current user may edit the SEO data of a term AND holds a permission of the role policy; see edit_post_with().
	 *
	 * @param string $taxonomy   Taxonomy slug.
	 * @param int    $term_id    Term ID.
	 * @param string $permission A Permission constant.
	 */
	public function edit_term_with( string $taxonomy, int $term_id, string $permission ): true|WP_Error {
		return $this->fenced(
			function () use ( $taxonomy, $term_id, $permission ): true|WP_Error {
				$actor  = $this->actor();
				$object = $this->edit_term( $taxonomy, $term_id );

				return true === $object ? $this->with_permission( $permission, $actor ) : $object;
			},
			fn (): WP_Error => $this->forbidden()
		);
	}

	/**
	 * Whether the current user may manage the settings, as a REST permission result.
	 */
	public function manage_settings(): true|WP_Error {
		return $this->fenced(
			function (): true|WP_Error {
				$actor = $this->actor();

				if ( ! is_user_logged_in() ) {
					return $this->unauthenticated();
				}

				// The administrator right is asked only on the site of the gate.
				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				$can = $this->current_can( $actor, 'manage_options' );

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				return $can ? true : $this->forbidden();
			},
			fn (): WP_Error => $this->forbidden()
		);
	}

	/**
	 * Whether the current user may edit the SEO data of a post, as a REST permission result.
	 *
	 * @param int $post_id Post ID.
	 */
	public function edit_post( int $post_id ): true|WP_Error {
		return $this->fenced(
			function () use ( $post_id ): true|WP_Error {
				$actor = $this->actor();

				if ( ! is_user_logged_in() ) {
					return $this->unauthenticated();
				}

				// A post is not even looked up for another site.
				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				$post = $post_id > 0 ? get_post( $post_id ) : null;

				// An object that was read while WordPress moved is never taken, nor reported as missing, and the support list is not asked about it.
				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				$supported = $post instanceof WP_Post && $this->support->supports_post_type( $post->post_type );

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				if ( ! $supported ) {
					return $this->not_found();
				}

				$can = $this->current_can( $actor, 'edit_post', $post_id );

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				return $can ? true : $this->forbidden();
			},
			fn (): WP_Error => $this->forbidden()
		);
	}

	/**
	 * Whether the current user may edit the SEO data of a term, as a REST permission result.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param int    $term_id  Term ID.
	 */
	public function edit_term( string $taxonomy, int $term_id ): true|WP_Error {
		return $this->fenced(
			function () use ( $taxonomy, $term_id ): true|WP_Error {
				$actor = $this->actor();

				if ( ! is_user_logged_in() ) {
					return $this->unauthenticated();
				}

				// A term is not even looked up for another site.
				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				$supported = $this->support->supports_taxonomy( $taxonomy );

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				if ( ! $supported ) {
					return $this->not_found();
				}

				$term = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				if ( ! $term instanceof WP_Term ) {
					return $this->not_found();
				}

				$can = $this->current_can( $actor, 'edit_term', $term_id );

				if ( ! $this->steady( $actor ) ) {
					return $this->forbidden();
				}

				return $can ? true : $this->forbidden();
			},
			fn (): WP_Error => $this->forbidden()
		);
	}

	/**
	 * Plain boolean forms for meta auth callbacks and form handlers.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 */
	public function user_can_edit_post( int $user_id, int $post_id ): bool {
		if ( $user_id <= 0 || $post_id <= 0 ) {
			return false;
		}

		return $this->fenced(
			fn (): bool => $this->steady( null ) && $this->user_right( $user_id, 'edit_post', $post_id ) && $this->steady( null ),
			static fn (): bool => false
		);
	}

	/**
	 * Whether a user may edit a term, as a plain boolean.
	 *
	 * @param int $user_id User ID.
	 * @param int $term_id Term ID.
	 */
	public function user_can_edit_term( int $user_id, int $term_id ): bool {
		if ( $user_id <= 0 || $term_id <= 0 ) {
			return false;
		}

		return $this->fenced(
			fn (): bool => $this->steady( null ) && $this->user_right( $user_id, 'edit_term', $term_id ) && $this->steady( null ),
			static fn (): bool => false
		);
	}

	/**
	 * Plain boolean form of edit_post_with() for an explicit user (a queue job, a background step, a closure that is handed the person): the right on
	 * the post is asked first, as WordPress's own edit_post check for that user, and the permission of the role policy second. Never true for a user who
	 * is nobody, and the permission never replaces the right on the post.
	 *
	 * @param int    $user_id    User ID.
	 * @param int    $post_id    Post ID.
	 * @param string $permission A Permission constant.
	 */
	public function user_can_edit_post_with( int $user_id, int $post_id, string $permission ): bool {
		return $this->user_can_edit_post( $user_id, $post_id ) && $this->user_holds( $user_id, $permission ) && $this->steady( null );
	}

	/**
	 * The final form of user_can_edit_post_with() for the check right before a write: the same two rights (WordPress's own edit_post for that user on that post, and the permission of the role
	 * policy), decided on facts that were read from the database in this call (Gate::decide_proven()), with an answer of its own for "could not be proven".
	 *
	 * The answer's reason is "" (allowed), "forbidden" (the user does not hold a right, the user does not exist, or the post is not editable by them) or "unavailable" (the facts of the person
	 * could not be proven: the database did not answer provably, or what WordPress holds is not what the database holds; with a bound gate also: WordPress is not on the site of the gate or could
	 * not be observed, before, between or after the questions). "unavailable" is never "allowed" and never a reason to treat the person as
	 * having lost the right: the caller asks again later. Without a gate nothing can be proven here and the answer is "unavailable". The right on the post is WordPress's own and is asked
	 * (user_can( $user_id, 'edit_post', $post_id )) only after the facts of the user are proven; the post is read the way WordPress reads it (its caches are the caller's to clean first), and
	 * the answer is not atomic with a write that follows it.
	 *
	 * @param int    $user_id    User ID.
	 * @param int    $post_id    Post ID.
	 * @param string $permission A Permission constant.
	 * @return array{allowed: bool, reason: string}
	 */
	public function user_can_edit_post_with_proven( int $user_id, int $post_id, string $permission ): array {
		if ( $user_id < 1 || $post_id < 1 ) {
			return array(
				'allowed' => false,
				'reason'  => 'forbidden',
			);
		}

		if ( null === $this->gate ) {
			return array(
				'allowed' => false,
				'reason'  => 'unavailable',
			);
		}

		return $this->fenced(
			function () use ( $user_id, $post_id, $permission ): array {
				if ( ! $this->steady( null ) ) {
					return self::unavailable();
				}

				$decided = $this->gate->decide_proven( $user_id, $permission );

				if ( ! $decided['fresh'] || ! $this->steady( null ) ) {
					return self::unavailable();
				}

				$allowed = $decided['allowed'] && $this->user_can_edit_post( $user_id, $post_id );

				// A right that was judged while WordPress moved is not known, neither granted nor refused.
				if ( ! $this->steady( null ) ) {
					return self::unavailable();
				}

				return array(
					'allowed' => $allowed,
					'reason'  => $allowed ? '' : 'forbidden',
				);
			},
			static fn (): array => self::unavailable()
		);
	}

	/**
	 * Plain boolean form of edit_term_with() for an explicit user; see user_can_edit_post_with().
	 *
	 * @param int    $user_id    User ID.
	 * @param int    $term_id    Term ID.
	 * @param string $permission A Permission constant.
	 */
	public function user_can_edit_term_with( int $user_id, int $term_id, string $permission ): bool {
		return $this->user_can_edit_term( $user_id, $term_id ) && $this->user_holds( $user_id, $permission ) && $this->steady( null );
	}

	/**
	 * Whether a user holds a permission of the role policy: the gate's answer, or, without a gate, whether the user is an administrator.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $permission A Permission constant.
	 */
	private function user_holds( int $user_id, string $permission ): bool {
		if ( null !== $this->gate ) {
			return $this->gate->allows_user( $user_id, $permission );
		}

		return $user_id > 0 && Permission::is_known( $permission ) && user_can( $user_id, 'manage_options' );
	}

	/**
	 * The permission of a call that asked the right on the object first: the gate's answer (never for another person than the one the call started with).
	 *
	 * @param string   $permission A Permission constant.
	 * @param int|null $actor      The current person the call started with; null when the gate is not bound.
	 */
	private function with_permission( string $permission, ?int $actor ): true|WP_Error {
		$answer = $this->permission( $permission );

		return true === $answer && ! $this->steady( $actor ) ? $this->forbidden() : $answer;
	}

	/**
	 * Whether the current person holds one of WordPress's own rights (manage_options, edit_post, edit_term). Without a bound gate this is current_user_can() as it always was; with one it is the gate's
	 * native right for the person the call started with, which judges the user WordPress holds for that ID on the site of the gate, never a cached current-user object that may belong to another site.
	 *
	 * @param int|null $actor      The current person the call started with; null when the gate is not bound.
	 * @param string   $capability manage_options, edit_post or edit_term.
	 * @param int      $object_id  The post or term ID; 0 for manage_options.
	 */
	private function current_can( ?int $actor, string $capability, int $object_id = 0 ): bool {
		if ( null !== $actor && null !== $this->gate && $this->gate->is_bound() ) {
			return $this->gate->native_right( $actor, $capability, $object_id );
		}

		return $object_id > 0 ? current_user_can( $capability, $object_id ) : current_user_can( $capability );
	}

	/**
	 * Whether an explicit user holds one of WordPress's own rights on an object (edit_post, edit_term): user_can() as it always was, or, with a bound gate, the gate's native right for exactly that user.
	 *
	 * @param int    $user_id    The user ID.
	 * @param string $capability edit_post or edit_term.
	 * @param int    $object_id  The post or term ID.
	 */
	private function user_right( int $user_id, string $capability, int $object_id ): bool {
		if ( null !== $this->gate && $this->gate->is_bound() ) {
			return $this->gate->native_right( $user_id, $capability, $object_id );
		}

		return user_can( $user_id, $capability, $object_id );
	}

	/**
	 * The current person a call about the current person starts with; null when the gate is not bound (nothing is held still then).
	 */
	private function actor(): ?int {
		if ( null === $this->gate || ! $this->gate->is_bound() ) {
			return null;
		}

		return get_current_user_id();
	}

	/**
	 * Whether the call is still where it started: always true without a bound gate; otherwise WordPress is on the site of the gate and, when a current person was
	 * captured, it is still the same person. An explicit user's methods pass null and are not tied to the current person.
	 *
	 * @param int|null $actor The current person the call started with, or null.
	 *
	 * @phpstan-impure
	 */
	private function steady( ?int $actor ): bool {
		if ( null === $this->gate || ! $this->gate->is_bound() ) {
			return true;
		}

		if ( ! $this->gate->in_site() ) {
			return false;
		}

		// The person is read last of the outside calls, so the site is observed once more after it.
		return null === $actor || ( get_current_user_id() === $actor && $this->gate->in_site() );
	}

	/**
	 * Runs a check; with a bound gate whatever it throws is the refused answer, without one the check runs as it always did.
	 *
	 * @template T
	 * @param Closure $check   The check.
	 * @param Closure $refused Makes the answer when the check threw.
	 * @return T
	 *
	 * @phpstan-param Closure(): T $check
	 * @phpstan-param Closure(): T $refused
	 */
	private function fenced( Closure $check, Closure $refused ): mixed {
		if ( null === $this->gate || ! $this->gate->is_bound() ) {
			return $check();
		}

		try {
			return $check();
		} catch ( Throwable ) {
			return $refused();
		}
	}

	/**
	 * The answer of the proven form when nothing could be proven.
	 *
	 * @return array{allowed: bool, reason: string}
	 */
	private static function unavailable(): array {
		return array(
			'allowed' => false,
			'reason'  => 'unavailable',
		);
	}

	/**
	 * The 401 answer for a caller that is not signed in.
	 */
	private function unauthenticated(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Authentication is required.', 'magnero-seo' ), array( 'status' => 401 ) );
	}

	/**
	 * The 403 answer for a signed in caller that is not allowed.
	 */
	private function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
	}

	/**
	 * The 404 answer for an object that does not exist or is not supported.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'magneroseo_not_found', __( 'The requested object does not exist.', 'magnero-seo' ), array( 'status' => 404 ) );
	}
}
