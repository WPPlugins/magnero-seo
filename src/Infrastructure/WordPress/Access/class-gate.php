<?php
/**
 * The one question every screen, form, service and route asks: does this person hold this permission?
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use Closure;
use MagneroSEO\Domain\Access\Authorizer;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Access\Policy;
use Throwable;
use WP_Error;
use WP_Site;
use WP_User;

/**
 * The WordPress side of the permission rule (Authorizer): it gathers the facts about a person (manage_options, the roles, the WordPress floor of the
 * permission) and the role policy, and asks the rule. Navigation, forms, services and REST or MCP routes all take their answer from here, so they
 * cannot disagree.
 *
 * - An administrator (manage_options) is answered first and the policy is not even read for them.
 * - The policy is read only when somebody else asks, and only for a permission that can be delegated and that something in this build follows.
 * - Nothing is written: no role, no capability, no user meta. The gate is a question, never a grant.
 * - The right on one post or term (edit_post, edit_term) is a different check that the gate never answers; per-object code asks Access, which asks
 *   the object right first and the permission second.
 *
 * A gate made by for_site() is bound to the site it was made for (AuthorityContext). Its policy is read and written on that site only, and every answer, the
 * administrator shortcut included, is refused while WordPress is on another site or the site could not be observed: a service that was made for one site never
 * answers with the rights of another because a callback switched sites. The refusal is a fixed answer (reason "context", or "not_proven" with fresh false), never
 * a grant, and never a denial that says anything about the person. A gate made with the constructor alone is the legacy gate and behaves as it always did.
 * The gate pins a site, never a person: the explicit user of allows_user(), decide() and decide_proven() (a cron job's actor while nobody is signed in) is asked
 * about as given and nobody is impersonated; allows() and permission() ask about the current person and refuse an answer given for a person who changed meanwhile.
 * Nothing about a permission or a user is kept by the gate.
 */
final class Gate {

	/**
	 * The site this gate is bound to; null for the legacy gate.
	 *
	 * @var AuthorityContext|null
	 */
	private ?AuthorityContext $context;

	/**
	 * Creates the gate.
	 *
	 * @param PolicyStore           $policy  The role policy.
	 * @param AuthorityContext|null $context The site the answers are bound to (the gate keeps its own copy); null is the legacy gate that is not bound to a site.
	 */
	public function __construct( private readonly PolicyStore $policy, ?AuthorityContext $context = null ) {
		$this->context = null === $context ? null : clone $context;
	}

	/**
	 * The gate of the site that is current now: its context is captured here, its policy is the option row of that site read and written through the same
	 * context, and both are the same origin. When the site could not be captured the gate still exists and refuses everything (there is no fallback to whatever
	 * site is current later). Nothing is read from the database here: no policy, no capability, no user.
	 */
	public static function for_site(): self {
		$context = AuthorityContext::pinned();

		return new self( new PolicyStore( new JsonDocument( PolicyStore::OPTION, $context ) ), $context );
	}

	/**
	 * Whether the gate is bound to a site (made by for_site() or given a context).
	 */
	public function is_bound(): bool {
		return null !== $this->context;
	}

	/**
	 * Whether WordPress is, right now, on the site this gate answers for: always true for the legacy gate, the observation of the context for a bound one.
	 *
	 * @phpstan-impure
	 */
	public function in_site(): bool {
		if ( null === $this->context ) {
			return true;
		}

		try {
			return $this->context->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person holds the permission. Nobody is allowed when not signed in.
	 *
	 * A bound gate captures the current person, answers for them and gives the answer only while the same person is still the current one and the site is still the
	 * gate's.
	 *
	 * @param string $permission A Permission constant.
	 */
	public function allows( string $permission ): bool {
		if ( null === $this->context ) {
			return $this->allows_user( get_current_user_id(), $permission );
		}

		try {
			$actor   = get_current_user_id();
			$allowed = $this->allows_user( $actor, $permission );

			return $allowed && $this->context->holds() && get_current_user_id() === $actor && $this->context->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether a person holds the permission.
	 *
	 * @param int    $user_id    The user ID; 0 and below are nobody.
	 * @param string $permission A Permission constant.
	 */
	public function allows_user( int $user_id, string $permission ): bool {
		return $this->decide( $user_id, $permission )['allowed'];
	}

	/**
	 * Whether a person holds the permission, and why: unknown, admin, admin_only, unavailable, floor, granted (with the role) or not_granted. A bound gate
	 * adds one reason: context (the site is not the one the gate is bound to, or could not be observed; nothing was read about the person).
	 *
	 * @param int    $user_id    The user ID; 0 and below are nobody.
	 * @param string $permission A Permission constant.
	 * @return array{allowed: bool, reason: string, role: string}
	 */
	public function decide( int $user_id, string $permission ): array {
		if ( $user_id <= 0 || ! Permission::is_known( $permission ) ) {
			return array(
				'allowed' => false,
				'reason'  => Permission::is_known( $permission ) ? 'anonymous' : 'unknown',
				'role'    => '',
			);
		}

		if ( null !== $this->context ) {
			return $this->decide_bound( $user_id, $permission, $this->context );
		}

		$is_admin = user_can( $user_id, 'manage_options' );

		// An administrator is answered without reading the policy; so is a permission that no policy can give.
		if ( $is_admin || Permission::is_admin_only( $permission ) || ! Permission::is_available( $permission ) ) {
			return Authorizer::decide( Policy::empty(), $permission, $is_admin, array(), false );
		}

		$floor = Permission::floor( $permission );
		$user  = get_userdata( $user_id );
		$roles = $user instanceof WP_User ? array_values( array_map( 'strval', $user->roles ) ) : array();

		return Authorizer::decide( $this->policy->get(), $permission, false, $roles, null !== $floor && user_can( $user_id, $floor ) );
	}

	/**
	 * The decision of a bound gate: the same Authorizer over the same facts, but the site is observed before the first native question (the administrator shortcut
	 * included), after every one of them and once more before the answer is given, and the user WordPress holds in its cache is used only when it is the requested
	 * person's facts of this site. Whatever throws, or whatever cannot be observed, is the refusal "context".
	 *
	 * @param int              $user_id    The user ID, above 0.
	 * @param string           $permission A known Permission constant.
	 * @param AuthorityContext $context    The context of the gate.
	 * @return array{allowed: bool, reason: string, role: string}
	 */
	private function decide_bound( int $user_id, string $permission, AuthorityContext $context ): array {
		try {
			$frame = $context->enter();

			if ( null === $frame ) {
				return self::outside();
			}

			$blog   = $frame['blog'];
			$prefix = $frame['prefix'];
			$native = self::native_user( $context, $user_id, $blog, $prefix );

			if ( null === $native || ! $context->holds() ) {
				return self::outside();
			}

			// The very user object that was validated is the one WordPress's capability layer judges: it is not fetched a second time by ID.
			$user     = $native['user'];
			$is_admin = $user instanceof WP_User && user_can( $user, 'manage_options' );

			if ( ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::outside();
			}

			// An administrator is answered without reading the policy; so is a permission that no policy can give.
			if ( $is_admin || Permission::is_admin_only( $permission ) || ! Permission::is_available( $permission ) ) {
				$decision = Authorizer::decide( Policy::empty(), $permission, $is_admin, array(), false );

				return self::holds_user( $context, $user, $user_id, $blog, $prefix ) ? $decision : self::outside();
			}

			$policy = $this->policy->get();

			if ( ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::outside();
			}

			$floor = Permission::floor( $permission );
			$roles = $user instanceof WP_User ? array_values( array_map( 'strval', $user->roles ) ) : array();

			// Reading the roles is an outside call too: the site and the user are observed again before the floor right is asked.
			if ( ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::outside();
			}

			$on_floor = null !== $floor && $user instanceof WP_User && user_can( $user, $floor );
			$decision = Authorizer::decide( $policy, $permission, false, $roles, $on_floor );

			return self::holds_user( $context, $user, $user_id, $blog, $prefix ) ? $decision : self::outside();
		} catch ( Throwable ) {
			return self::outside();
		}
	}

	/**
	 * Whether a person holds the permission, decided on facts that were read from the database in this call: the same decision as decide() (the same Authorizer, WordPress's own user_can() and
	 * its capability layer), but only for a person whose facts WordPress holds are proven to be the facts of the database (AuthorityFacts::prove_user()), and with the role policy read from the
	 * option row itself by a bounded statement that proves it ran (PolicyStore::proven()), never from the option cache or the memo. It is for the final check right before a write; decide() stays
	 * what it was for everything else.
	 *
	 * The answer has the three keys of decide() and `fresh`: true when the answer rests on facts proven in this call (an answer that needs no fact, such as "nobody", counts), false when a fact
	 * could not be proven. A false `fresh` always comes with allowed false and the reason "not_proven": the person, the capabilities, the roles or the policy could not be read provably, or what
	 * WordPress holds is not what the database holds (a cache that is behind, role definitions from a global, a network of sites). It never means "not allowed" and it never means "allowed": the
	 * caller must treat it as "not known, ask again later". A user that the database says does not exist is not allowed (reason "no_user"). The administrator path (manage_options) skips the
	 * policy only after the facts of the person are proven; a missing user, capabilities row or role never becomes an administrator. Nothing is written, replaced or cached, and the answer is
	 * not atomic with anything that comes after it.
	 *
	 * A bound gate proves the person on its own site (the same context goes through every probe) and answers "not_proven" with fresh false, before any native question, while the site is not
	 * the gate's or could not be observed.
	 *
	 * @param int    $user_id    The user ID; 0 and below are nobody.
	 * @param string $permission A Permission constant.
	 * @return array{allowed: bool, reason: string, role: string, fresh: bool}
	 */
	public function decide_proven( int $user_id, string $permission ): array {
		$known = Permission::is_known( $permission );

		if ( $user_id <= 0 || ! $known ) {
			return array(
				'allowed' => false,
				'reason'  => $known ? 'anonymous' : 'unknown',
				'role'    => '',
				'fresh'   => true,
			);
		}

		if ( null !== $this->context ) {
			return $this->decide_proven_bound( $user_id, $permission, $this->context );
		}

		$proof = AuthorityFacts::prove_user( $user_id );

		if ( AuthorityFacts::ABSENT === $proof['state'] ) {
			return array(
				'allowed' => false,
				'reason'  => 'no_user',
				'role'    => '',
				'fresh'   => true,
			);
		}

		if ( AuthorityFacts::PROVEN !== $proof['state'] ) {
			return self::not_proven();
		}

		$is_admin = user_can( $user_id, 'manage_options' );

		// An administrator is answered without reading the policy, and so is a permission that no policy can give: the facts of the person were proven above.
		if ( $is_admin || Permission::is_admin_only( $permission ) || ! Permission::is_available( $permission ) ) {
			return self::proven_answer( Authorizer::decide( Policy::empty(), $permission, $is_admin, array(), false ) );
		}

		$policy = $this->policy->proven();

		if ( ! $policy['available'] ) {
			return self::not_proven();
		}

		$floor = Permission::floor( $permission );
		$user  = get_userdata( $user_id );
		$roles = $user instanceof WP_User ? array_values( array_map( 'strval', $user->roles ) ) : array();

		return self::proven_answer( Authorizer::decide( $policy['policy'], $permission, false, $roles, null !== $floor && user_can( $user_id, $floor ) ) );
	}

	/**
	 * The proven decision of a bound gate; see decide_bound() for how the site is held. The proof of the person carries the same context, and the user WordPress holds is
	 * used only when it is the proven person's facts of this site.
	 *
	 * @param int              $user_id    The user ID, above 0.
	 * @param string           $permission A known Permission constant.
	 * @param AuthorityContext $context    The context of the gate.
	 * @return array{allowed: bool, reason: string, role: string, fresh: bool}
	 */
	private function decide_proven_bound( int $user_id, string $permission, AuthorityContext $context ): array {
		try {
			$frame = $context->enter();

			if ( null === $frame ) {
				return self::not_proven();
			}

			$proof = AuthorityFacts::prove_user( $user_id, $context );

			if ( ! $context->holds() ) {
				return self::not_proven();
			}

			if ( AuthorityFacts::ABSENT === $proof['state'] ) {
				return array(
					'allowed' => false,
					'reason'  => 'no_user',
					'role'    => '',
					'fresh'   => true,
				);
			}

			if ( AuthorityFacts::PROVEN !== $proof['state'] ) {
				return self::not_proven();
			}

			$blog   = $frame['blog'];
			$prefix = $frame['prefix'];
			$native = self::native_user( $context, $user_id, $blog, $prefix );
			$user   = null === $native ? null : $native['user'];

			if ( ! $user instanceof WP_User || ! $context->holds() ) {
				return self::not_proven();
			}

			// The validated user object itself is judged by WordPress's capability layer, never a second fetch by ID.
			$is_admin = user_can( $user, 'manage_options' );

			if ( ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::not_proven();
			}

			// An administrator is answered without reading the policy, and so is a permission that no policy can give: the facts of the person were proven above.
			if ( $is_admin || Permission::is_admin_only( $permission ) || ! Permission::is_available( $permission ) ) {
				$decision = Authorizer::decide( Policy::empty(), $permission, $is_admin, array(), false );

				return self::holds_user( $context, $user, $user_id, $blog, $prefix ) ? self::proven_answer( $decision ) : self::not_proven();
			}

			$policy = $this->policy->proven();

			if ( ! $policy['available'] || ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::not_proven();
			}

			$floor = Permission::floor( $permission );
			$roles = array_values( array_map( 'strval', $user->roles ) );

			// Reading the roles is an outside call too: the site and the user are observed again before the floor right is asked.
			if ( ! self::holds_user( $context, $user, $user_id, $blog, $prefix ) ) {
				return self::not_proven();
			}

			$on_floor = null !== $floor && user_can( $user, $floor );
			$decision = Authorizer::decide( $policy['policy'], $permission, false, $roles, $on_floor );

			return self::holds_user( $context, $user, $user_id, $blog, $prefix ) ? self::proven_answer( $decision ) : self::not_proven();
		} catch ( Throwable ) {
			return self::not_proven();
		}
	}

	/**
	 * The user WordPress holds for an ID, accepted only when it is that person's facts of the site the gate is bound to: the user it identifies is the requested one, it was built for the
	 * captured site and it reads its capabilities from that site's key. A cached user of another site (or one that does not say) is never trusted, least of all for the administrator shortcut. The site is
	 * observed right after the user was fetched, and no further native getter is called once it has moved.
	 *
	 * @param AuthorityContext $context The context of the gate.
	 * @param int              $user_id The requested user ID.
	 * @param int              $blog    The captured site.
	 * @param string           $prefix  The captured table prefix of the site.
	 * @return array{user: WP_User|null}|null The user (null when WordPress knows no such user); null when what WordPress holds can not be trusted for this site.
	 */
	private static function native_user( AuthorityContext $context, int $user_id, int $blog, string $prefix ): ?array {
		$user = get_userdata( $user_id );

		if ( ! $context->holds() ) {
			return null;
		}

		if ( false === $user ) {
			return array( 'user' => null );
		}

		return $user instanceof WP_User && self::scoped( $context, $user, $user_id, $blog, $prefix ) ? array( 'user' => $user ) : null;
	}

	/**
	 * Whether a user object is the requested person's facts of the bound site: it identifies the requested ID, was built for the captured site and reads its capabilities from that site's key. The site is
	 * observed after every observation of the object, and the next one is not made once it has moved.
	 *
	 * @param AuthorityContext $context The context of the gate.
	 * @param WP_User          $user    The user object.
	 * @param int              $user_id The requested user ID.
	 * @param int              $blog    The captured site.
	 * @param string           $prefix  The captured table prefix of the site.
	 */
	private static function scoped( AuthorityContext $context, WP_User $user, int $user_id, int $blog, string $prefix ): bool {
		// WP_User::get_site_id() exists in every WordPress the plugin runs on (7.1 or later), so there is no capability probe; the properties are observed as raw values, not as their declared types.
		$identity = self::whole( self::observed( $user, 'ID' ) );

		if ( $identity !== $user_id || ! $context->holds() ) {
			return false;
		}

		$site = $user->get_site_id();

		if ( $site !== $blog || ! $context->holds() ) {
			return false;
		}

		$key = self::observed( $user, 'cap_key' );

		if ( ! is_string( $key ) || $prefix . 'capabilities' !== $key || ! $context->holds() ) {
			return false;
		}

		return self::in_network( $context, $blog ) && $context->holds();
	}

	/**
	 * One property of a user object exactly as it is now: its value, or null when it is unset or null (the same isset() test as before, which also asks the magic method of the object). The declared type of
	 * the property is not trusted, only this observation.
	 *
	 * @param WP_User $user The user object.
	 * @param string  $name The property name.
	 */
	private static function observed( WP_User $user, string $name ): mixed {
		return isset( $user->$name ) ? $user->$name : null;
	}

	/**
	 * Whether, on a network of sites, the captured site belongs to the network WordPress is on: WordPress's own rights of a person include the super administrators of the CURRENT network
	 * (is_super_admin() reads that network's site option), and switching sites does not change the network. A site that is not a WP_Site of that network, a malformed site or network ID or a missing
	 * site is "no". Nothing is switched or proven beyond this membership; a single site has no network to ask. Asked only when a native right is asked, never when a gate is made. The site of the gate is
	 * observed between the native questions, and the next one is not asked once it has moved.
	 *
	 * @param AuthorityContext $context The context of the gate.
	 * @param int              $blog    The captured site.
	 */
	private static function in_network( AuthorityContext $context, int $blog ): bool {
		$network_install = is_multisite();

		if ( ! $context->holds() ) {
			return false;
		}

		if ( ! $network_install ) {
			return true;
		}

		$site = get_site( $blog );

		if ( ! $context->holds() ) {
			return false;
		}

		$network = get_current_network_id();

		if ( ! $context->holds() ) {
			return false;
		}

		$network = self::whole( $network );

		return $site instanceof WP_Site && null !== $network && self::whole( $site->blog_id ) === $blog && self::whole( $site->site_id ) === $network && $context->holds();
	}

	/**
	 * Whether the site is still the gate's and the user object that was judged still is the requested person's facts of it (null: no user was involved).
	 *
	 * @param AuthorityContext $context The context of the gate.
	 * @param WP_User|null     $user    The user object that was judged.
	 * @param int              $user_id The requested user ID.
	 * @param int              $blog    The captured site.
	 * @param string           $prefix  The captured table prefix of the site.
	 *
	 * @phpstan-impure
	 */
	private static function holds_user( AuthorityContext $context, ?WP_User $user, int $user_id, int $blog, string $prefix ): bool {
		if ( null !== $user && ! self::scoped( $context, $user, $user_id, $blog, $prefix ) ) {
			return false;
		}

		// The site is observed after the outside calls of the user check, not before.
		return $context->holds();
	}

	/**
	 * Whether a person holds one of WordPress's own rights, the way WordPress decides it, for the checks that are about the object or the administrator right and not about a permission of the
	 * role policy (Access asks it): manage_options (no object), edit_post and edit_term (a positive object ID). Any other capability, or an object that does not fit the right, is refused. No
	 * policy is read and no product permission is granted or implied: this is the native question only.
	 *
	 * The legacy gate asks user_can() by ID as it always did. A bound gate asks only while WordPress is on its site, only about the user WordPress holds for that ID when that user is the
	 * requested person's facts of this site (ID, get_site_id(), cap_key), passes THAT user object to user_can() (so a cached object of the current person that belongs to another site is never judged),
	 * and gives the answer only when the site and the user object are still the same afterwards. Whatever throws is refused. The answer is for the person given (no current person is read or required)
	 * and is not atomic with anything that follows.
	 *
	 * @param int    $user_id    The user ID; 0 and below are nobody.
	 * @param string $capability manage_options, edit_post or edit_term.
	 * @param int    $object_id  The post or term ID; 0 for manage_options.
	 */
	public function native_right( int $user_id, string $capability, int $object_id = 0 ): bool {
		$about_object = 'edit_post' === $capability || 'edit_term' === $capability;

		if ( $user_id <= 0 || ! ( $about_object ? $object_id > 0 : ( 'manage_options' === $capability && 0 === $object_id ) ) ) {
			return false;
		}

		if ( null === $this->context ) {
			return $about_object ? user_can( $user_id, $capability, $object_id ) : user_can( $user_id, $capability );
		}

		try {
			$frame = $this->context->enter();

			if ( null === $frame ) {
				return false;
			}

			$blog   = $frame['blog'];
			$prefix = $frame['prefix'];
			$native = self::native_user( $this->context, $user_id, $blog, $prefix );
			$user   = null === $native ? null : $native['user'];

			if ( ! $user instanceof WP_User || ! $this->context->holds() ) {
				return false;
			}

			$can = $about_object ? user_can( $user, $capability, $object_id ) : user_can( $user, $capability );

			return $can && self::holds_user( $this->context, $user, $user_id, $blog, $prefix );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * A positive whole number from the raw value of a user ID: an integer, or the canonical text of one.
	 *
	 * @param mixed $value The raw value.
	 */
	private static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}

		return is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/', $value ) ? (int) $value : null;
	}

	/**
	 * The answer of decide() for a bound gate that is not on its site: not allowed, nothing known about the person.
	 *
	 * @return array{allowed: bool, reason: string, role: string}
	 */
	private static function outside(): array {
		return array(
			'allowed' => false,
			'reason'  => 'context',
			'role'    => '',
		);
	}

	/**
	 * The answer of decide_proven() for a decision that rests on proven facts.
	 *
	 * @param array{allowed: bool, reason: string, role: string} $decision What the Authorizer decided.
	 * @return array{allowed: bool, reason: string, role: string, fresh: bool}
	 */
	private static function proven_answer( array $decision ): array {
		return array(
			'allowed' => $decision['allowed'],
			'reason'  => $decision['reason'],
			'role'    => $decision['role'],
			'fresh'   => true,
		);
	}

	/**
	 * The answer of decide_proven() when a fact could not be proven: not allowed, not known.
	 *
	 * @return array{allowed: bool, reason: string, role: string, fresh: bool}
	 */
	private static function not_proven(): array {
		return array(
			'allowed' => false,
			'reason'  => 'not_proven',
			'role'    => '',
			'fresh'   => false,
		);
	}

	/**
	 * A closure for the capability argument of a management service: true while the current person holds the permission.
	 *
	 * @param string $permission A Permission constant.
	 * @return Closure(): bool
	 */
	public function closure( string $permission ): Closure {
		return fn (): bool => $this->allows( $permission );
	}

	/**
	 * The answer for a REST or MCP route, in the four outcomes the product keeps apart: not signed in (401), signed in and not allowed (403) or allowed
	 * (true). An unknown permission is a 403 as well, never a pass. Not signed in is answered first, whatever the site; a bound gate answers 403 for a person
	 * whose site is not the gate's (or who changed while the question was asked), with the same fixed message.
	 *
	 * @param string $permission A Permission constant.
	 */
	public function permission( string $permission ): true|WP_Error {
		if ( null === $this->context ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'Authentication is required.', 'magnero-seo' ), array( 'status' => 401 ) );
			}

			return $this->allows( $permission ) ? true : new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
		}

		try {
			// The person who asked is captured before the login is observed, and is the one the answer is for: a callback that changes the current person meanwhile gives no success.
			$actor = get_current_user_id();

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'Authentication is required.', 'magnero-seo' ), array( 'status' => 401 ) );
			}

			// Right after the login observation and before anything is asked about the person: the site must hold, the current person must still be the one who asked, and the site must hold again.
			// Otherwise the fixed 403 is given without a user, a capability or the policy having been read.
			if ( ! $this->context->holds() || get_current_user_id() !== $actor || ! $this->context->holds() ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
			}

			if ( ! $this->allows( $permission ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
			}

			return $this->context->holds() && get_current_user_id() === $actor && $this->context->holds() ? true : new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
		} catch ( Throwable ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
		}
	}

	/**
	 * The policy store this gate reads, for the screens that show or change the policy. For a bound gate it is the store over the same context.
	 */
	public function policy(): PolicyStore {
		return $this->policy;
	}
}
