<?php
/**
 * The immutable route identity of a BuddyPress request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

/**
 * What Magnero SEO knows about the BuddyPress route of one request: plain, bounded and secret-free values, and nothing else. It is built by Request::capture(); nothing else is expected to build it.
 *
 * A frame is IDENTITY, never a verdict. It carries no "public", no "indexable" and no "visible" fact, and no text of any kind (no name, title, description, profile field, image or content, no canonical URL, no
 * query string, no cookie, no nonce, no member or session detail). That a route is a member page, a group page or an activity page says nothing about whether an anonymous visitor may see it; that is a later
 * step's proof, made from BuddyPress's own anonymous-visibility answers, and never from this class.
 *
 * Raw navigation values are NOT kept. BuddyPress's current action and action variables can be path secrets (an activation key, an invitation or reset token), so the factory reads them once, to validate them, to
 * classify the action and to compute a digest of the whole navigation identity, and then drops them: the frame keeps the known component, a structural action class from a closed list, an action literal only when the
 * action is one of a short allowlist of non secret words, the number of variables, and the digest. A frame, its token and its diagnostics therefore never hold or print a raw action, variable or argument. The
 * digest (SHA-256 over a versioned, NUL separated form of the component, the action and the variables) is derived from route parts that may be private: it is a stable identifier of them, not anonymization and not
 * encryption, and a plain alphabet of a part says nothing about whether the part is public or confidential. It must stay internal (a cache key or an equality test), must never be shown, logged or sent out, and never
 * authorizes any output. No raw arbitrary route value is retained; only the allowlisted literals and the numeric IDs named here stay plain.
 *
 * The states:
 *  - "absent": BuddyPress is not there (its main function does not exist).
 *  - "pending": BuddyPress is there but WordPress and BuddyPress have not both finished parsing the request, so nothing can be told yet. Not cacheable.
 *  - "idle": the request is not a BuddyPress page (BuddyPress's own is_buddypress() says so), or it is a request that is never one (admin, ajax, REST, cron, XML-RPC, feed, embed, robots, trackback, preview).
 *  - "community": a BuddyPress page whose route was told exactly and validated.
 *  - "unknown": a BuddyPress page (or a request BuddyPress might have claimed) whose route could not be told exactly: a helper missing or throwing, an odd value, a value past its bound, colliding predicates or a
 *    component this class does not know. It is NEVER idle. Not cacheable. It carries one reason code and nothing else of the route.
 *
 * "community" and "unknown" both claim the route: claims_route() is true for them, and a consumer must then never fall through to the metadata of a native or backing post. "idle" and "absent" claim nothing.
 *
 * The kinds: "directory" (the members, groups or activity directory), "member" (a member's own pages, with the displayed member's ID), "group" (one group's pages, with the group's ID), "activity" (one single
 * activity item, with its ID; the displayed member and the group are kept as separate IDs when BuddyPress resolved them for the same route) and "other" (every other BuddyPress page that is told exactly, such as
 * registration, activation, group creation or the activity "p" redirect router, which is not a canonical single activity page; it is also what an unknown frame reports). A request that is not a BuddyPress route has
 * the kind "none".
 *
 * A members or groups TYPE directory (a registered type with a directory) is a "directory" frame that also carries the digest of its validated registered type (name, directory slug and type base, see
 * DirectoryType): type() and is_typed(). The digest is internal and part of the cache token, so a type directory never shares an identity with the ordinary directory or with another type, even when the members
 * rewrite route has an empty action. It is a plain identifier, not a name, and is never shown.
 *
 * Every field is validated when the frame is made. A factory given an impossible combination does not throw and does not repair it: it returns an "unknown" frame with the reason "invalid", so a bad caller
 * can never produce a community frame that looks exact. Over-long values are never cut; they are refused the same way.
 */
final class Frame {

	/**
	 * The states.
	 */
	public const STATE_ABSENT    = 'absent';
	public const STATE_PENDING   = 'pending';
	public const STATE_IDLE      = 'idle';
	public const STATE_COMMUNITY = 'community';
	public const STATE_UNKNOWN   = 'unknown';

	/**
	 * The kinds.
	 */
	public const KIND_NONE      = 'none';
	public const KIND_DIRECTORY = 'directory';
	public const KIND_MEMBER    = 'member';
	public const KIND_GROUP     = 'group';
	public const KIND_ACTIVITY  = 'activity';
	public const KIND_OTHER     = 'other';

	/**
	 * The parsers BuddyPress can route with. Any other answer is unknown.
	 */
	public const PARSER_REWRITES = 'rewrites';
	public const PARSER_LEGACY   = 'legacy';

	/**
	 * The structural classes of the action of a community frame. They describe the shape of the route and imply nothing about visibility: "view" is not "public".
	 *
	 * "home": no action, no variables. "view": a known browsing word (VIEW_ACTIONS) without variables, a single activity item without variables, "page" with numeric page variables only, or a members or groups
	 * type directory the caller proved against its registration (community() with a type digest; no word collision of its registered slug can make it an editing route). "edit": the route
	 * edits something. "manage": the route creates, administers, invites or deletes. "account": the component is a personal or session one (settings, notifications, messages, registration, activation). "other":
	 * anything else, including every action or variable that may be a token; its raw value is not kept.
	 */
	public const ACTION_NONE    = '';
	public const ACTION_HOME    = 'home';
	public const ACTION_VIEW    = 'view';
	public const ACTION_EDIT    = 'edit';
	public const ACTION_MANAGE  = 'manage';
	public const ACTION_ACCOUNT = 'account';
	public const ACTION_OTHER   = 'other';

	/**
	 * The reason codes of an unknown frame.
	 *
	 * "helper": a BuddyPress or WordPress function the route needs is missing. "shape": a function answered with a value of the wrong type or form. "limit": a value is past its bound (never cut). "collision":
	 * route kinds that cannot share a request claim the same one. "component": the component is not one this class knows. "route": the route is incoherent. "invalid": a factory was given an impossible
	 * combination. "error": something threw.
	 */
	public const REASONS = array( 'helper', 'shape', 'limit', 'collision', 'component', 'route', 'invalid', 'error' );

	/**
	 * The components this class knows by name: the BuddyPress core components and its registration and activation pages. "profile" (the real slug of the extended profile component) and "xprofile" (the
	 * component's ID, which BuddyPress maps to "profile" in bp_is_current_component()) are both kept as they are, never aliased into one another; "profile" alone does not restrict a route, its edit action does. A
	 * third party component, and the restricted "core" component BuddyPress uses for its own restricted routes, are unknown, on purpose: they never become native idle.
	 */
	public const COMPONENTS = array( 'activity', 'members', 'groups', 'profile', 'xprofile', 'settings', 'notifications', 'messages', 'friends', 'blogs', 'register', 'activate' );

	/**
	 * The components of a directory frame.
	 */
	public const DIRECTORY_COMPONENTS = array( 'members', 'groups', 'activity' );

	/**
	 * Components that are personal or session ones.
	 */
	public const ACCOUNT_COMPONENTS = array( 'settings', 'notifications', 'messages', 'register', 'activate' );

	/**
	 * Non secret browsing words that may stay as plain action literals, and the pagination word.
	 */
	public const VIEW_ACTIONS = array( 'home', 'just-me', 'public', 'activity', 'mentions', 'favorites', 'friends', 'groups', 'members', 'forum', 'page' );

	/**
	 * Non secret words of editing routes.
	 */
	public const EDIT_ACTIONS = array( 'edit', 'change-avatar', 'change-cover-image', 'delete-avatar' );

	/**
	 * Non secret words of management routes.
	 */
	public const MANAGE_ACTIONS = array( 'admin', 'create', 'delete', 'manage-members', 'invites', 'send-invites', 'requests', 'membership-requests' );

	/**
	 * Bounds. A value past a bound is refused, never truncated, so two different routes can never share one identity.
	 */
	public const COMPONENT_BYTES = 32;
	public const PART_BYTES      = 64;
	public const MAX_VARIABLES   = 8;
	public const LOCALE_BYTES    = 35;
	public const ID_DIGITS       = 18;

	/**
	 * Use the factories.
	 *
	 * @param string $state          The state.
	 * @param string $kind           The kind.
	 * @param int    $blog_id        The current blog (0 when not told).
	 * @param string $parser         The BuddyPress parser, or an empty text.
	 * @param string $locale         The locale, or an empty text.
	 * @param string $component      The current component, or an empty text.
	 * @param string $action_class   The structural class of the action, or an empty text.
	 * @param string $action_literal The action when it is an allowlisted non secret word, else an empty text.
	 * @param int    $variable_count The number of action variables.
	 * @param string $digest         The digest of the navigation identity, or an empty text.
	 * @param int    $object_id      The positive ID the kind is about (member, group or activity item); zero when the kind has none.
	 * @param int    $member_id      The displayed member's ID when BuddyPress resolved one for the route, else zero.
	 * @param int    $group_id       The current group's ID when BuddyPress resolved one for the route, else zero.
	 * @param string $reason         The reason code of an unknown frame, else an empty text.
	 * @param string $type           The digest of the registered type of a type directory (DirectoryType), else an empty text.
	 */
	private function __construct(
		private readonly string $state,
		private readonly string $kind,
		private readonly int $blog_id,
		private readonly string $parser,
		private readonly string $locale,
		private readonly string $component,
		private readonly string $action_class,
		private readonly string $action_literal,
		private readonly int $variable_count,
		private readonly string $digest,
		private readonly int $object_id,
		private readonly int $member_id,
		private readonly int $group_id,
		private readonly string $reason,
		private readonly string $type
	) {}

	/**
	 * BuddyPress is not there.
	 */
	public static function absent(): self {
		return new self( self::STATE_ABSENT, self::KIND_NONE, 0, '', '', '', self::ACTION_NONE, '', 0, '', 0, 0, 0, '', '' );
	}

	/**
	 * The request is not parsed far enough to tell.
	 */
	public static function pending(): self {
		return new self( self::STATE_PENDING, self::KIND_NONE, 0, '', '', '', self::ACTION_NONE, '', 0, '', 0, 0, 0, '', '' );
	}

	/**
	 * The request is not a BuddyPress page.
	 *
	 * @param int $blog_id The current blog; a positive ID, or the frame is unknown ("invalid").
	 */
	public static function idle( int $blog_id ): self {
		if ( $blog_id < 1 ) {
			return self::unknown( 'invalid' );
		}

		return new self( self::STATE_IDLE, self::KIND_NONE, $blog_id, '', '', '', self::ACTION_NONE, '', 0, '', 0, 0, 0, '', '' );
	}

	/**
	 * The route could not be told exactly.
	 *
	 * @param string $reason  One of REASONS; any other text becomes "error" (the reason is a code, never free text).
	 * @param int    $blog_id The current blog when it is known, else zero (a negative number is zero).
	 */
	public static function unknown( string $reason, int $blog_id = 0 ): self {
		$reason = in_array( $reason, self::REASONS, true ) ? $reason : 'error';

		return new self( self::STATE_UNKNOWN, self::KIND_OTHER, max( 0, $blog_id ), '', '', '', self::ACTION_NONE, '', 0, '', 0, 0, 0, $reason, '' );
	}

	/**
	 * A BuddyPress route told exactly. Every argument is validated; a combination that is not a coherent route is an "invalid" unknown frame. The raw action and variables are read here and dropped (see the class
	 * comment): the frame keeps their class, their number and their digest.
	 *
	 * The rules: the kind is one of the five route kinds; the blog is positive; the parser is "rewrites" or "legacy"; the locale is plain; the component is one of COMPONENTS; the action and every variable are
	 * plain parts within their bounds and there are at most MAX_VARIABLES variables; the IDs are zero or positive and within the digit bound. By kind: a directory is of a directory component and has no IDs; a group
	 * is of the "groups" component and its object ID is its group ID; a member is of no registration or activation component, its object ID is its member ID and it has no group ID; an activity is of the
	 * "activity" component, its action is exactly its object ID, and its member and group IDs are its own; an "other" frame has no IDs.
	 *
	 * @param string                  $kind      The kind.
	 * @param int                     $blog_id   The current blog.
	 * @param string                  $parser    The parser.
	 * @param string                  $locale    The locale.
	 * @param string                  $component The current component.
	 * @param string                  $action    The current action.
	 * @param array<array-key, mixed> $variables The raw action variables as BuddyPress holds them: nothing is assumed of the values or the keys before validation, and the frame is community only when they are a list of plain texts within their bounds.
	 * @param int                     $object_id The ID the kind is about (member, group or activity item), or zero.
	 * @param int                     $member_id The displayed member's ID, or zero.
	 * @param int                     $group_id  The current group's ID, or zero.
	 * @param string                  $type      The digest of the registered type (DirectoryType) when the route is a members or groups TYPE directory the caller proved, else an empty text. A type directory is a directory frame of the
	 *                                           "members" or "groups" component (either parser: the same exact shape is what the coordinator's rewrites and BP Classic legacy source reads show), with exactly the shape of its component (members: no action, no variable; groups: an action and exactly one variable); its
	 *                                           action class is "view" whatever the words of its registered base and slug are (a registered slug "edit" is a directory name, not an editing action), its action literal is empty, and
	 *                                           the digest is part of its identity, so it differs from the ordinary directory and from every other type. Any other combination is "invalid".
	 */
	public static function community( string $kind, int $blog_id, string $parser, string $locale, string $component, string $action, array $variables, int $object_id = 0, int $member_id = 0, int $group_id = 0, string $type = '' ): self {
		if ( ! self::coherent( $kind, $blog_id, $parser, $locale, $component, $action, $variables, $object_id, $member_id, $group_id, $type ) ) {
			return self::unknown( 'invalid', $blog_id );
		}

		$typed   = '' !== $type;
		$class   = $typed ? self::ACTION_VIEW : self::classify( $kind, $component, $action, $variables );
		$literal = ! $typed && self::ACTION_OTHER !== $class && self::ACTION_ACCOUNT !== $class && self::KIND_ACTIVITY !== $kind && in_array( $action, array_merge( self::VIEW_ACTIONS, self::EDIT_ACTIONS, self::MANAGE_ACTIONS ), true ) ? $action : '';

		return new self( self::STATE_COMMUNITY, $kind, $blog_id, $parser, $locale, $component, $class, $literal, count( $variables ), self::navigation_digest( $component, $action, $variables ), $object_id, $member_id, $group_id, '', $type );
	}

	/**
	 * The state.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The kind of route.
	 */
	public function kind(): string {
		return $this->kind;
	}

	/**
	 * The current blog (zero when it was not told).
	 */
	public function blog_id(): int {
		return $this->blog_id;
	}

	/**
	 * The BuddyPress parser of a community frame, else an empty text.
	 */
	public function parser(): string {
		return $this->parser;
	}

	/**
	 * The locale of a community frame, else an empty text.
	 */
	public function locale(): string {
		return $this->locale;
	}

	/**
	 * The current component (one of COMPONENTS) of a community frame, else an empty text.
	 */
	public function component(): string {
		return $this->component;
	}

	/**
	 * The structural class of the action (ACTION_*); an empty text unless the frame is a community one.
	 */
	public function action_class(): string {
		return $this->action_class;
	}

	/**
	 * The action when it is an allowlisted non secret word, else an empty text. An empty text does not mean "no action": see action_class().
	 */
	public function action_literal(): string {
		return $this->action_literal;
	}

	/**
	 * The number of action variables (their values are not kept).
	 */
	public function variable_count(): int {
		return $this->variable_count;
	}

	/**
	 * The digest of the whole navigation identity (component, action, variables) of a community frame, a 64 character hexadecimal text, else an empty text.
	 */
	public function digest(): string {
		return $this->digest;
	}

	/**
	 * The ID the kind is about: the member, the group or the single activity item; zero when the kind has none. An ID names a route; it is not a permission.
	 */
	public function object_id(): int {
		return $this->object_id;
	}

	/**
	 * The displayed member's ID when BuddyPress resolved one for the route (a member route, or a single activity route that carries a member), else zero.
	 */
	public function member_id(): int {
		return $this->member_id;
	}

	/**
	 * The current group's ID when BuddyPress resolved one for the route, else zero.
	 */
	public function group_id(): int {
		return $this->group_id;
	}

	/**
	 * The reason code of an unknown frame, else an empty text.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * The digest of the registered type of a type directory (a 64 character hexadecimal text, internal: never output), else an empty text. An empty text is the ordinary directory or a route that is not a directory.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Whether the frame is a registered member or group TYPE directory (type() is not empty).
	 */
	public function is_typed(): bool {
		return '' !== $this->type;
	}

	/**
	 * Whether BuddyPress is not there.
	 */
	public function is_absent(): bool {
		return self::STATE_ABSENT === $this->state;
	}

	/**
	 * Whether the request could not be classified yet.
	 */
	public function is_pending(): bool {
		return self::STATE_PENDING === $this->state;
	}

	/**
	 * Whether the request is not a BuddyPress page.
	 */
	public function is_idle(): bool {
		return self::STATE_IDLE === $this->state;
	}

	/**
	 * Whether the route was told exactly.
	 */
	public function is_community(): bool {
		return self::STATE_COMMUNITY === $this->state;
	}

	/**
	 * Whether the route could not be told exactly.
	 */
	public function is_unknown(): bool {
		return self::STATE_UNKNOWN === $this->state;
	}

	/**
	 * Whether a consumer must treat the request as a BuddyPress route and never fall through to the metadata of a native or backing post: true for "community" and for "unknown", false for the rest. It
	 * is NOT a visibility fact: a claimed route may well be private.
	 */
	public function claims_route(): bool {
		return self::STATE_COMMUNITY === $this->state || self::STATE_UNKNOWN === $this->state;
	}

	/**
	 * A one way hint: true when the route is certainly, or may well be, a personal, account, editing, managing, token carrying or unclassified route, or its identity is unknown. True can only RESTRICT. False means
	 * nothing: it is no proof that a route is public, and no consumer may take the lack of this hint as anonymous access.
	 */
	public function restricts_hint(): bool {
		if ( self::STATE_UNKNOWN === $this->state ) {
			return true;
		}

		if ( self::STATE_COMMUNITY !== $this->state ) {
			return false;
		}

		return self::KIND_OTHER === $this->kind || ! in_array( $this->action_class, array( self::ACTION_HOME, self::ACTION_VIEW ), true );
	}

	/**
	 * Whether the frame may be part of a cache signature. Only absent, idle and community frames may; pending and unknown frames never.
	 */
	public function cacheable(): bool {
		return null !== $this->cache_token();
	}

	/**
	 * A deterministic short text of the whole route identity for a resolution cache, or null when the frame must not be cached (pending, unknown).
	 *
	 * The token holds the state, the blog, the parser, the locale, the kind, the component, the action class, the action literal, the number of variables, the digest of the navigation (so pagination and sub
	 * routes differ even though their values are not kept) and the three IDs, all of them validated values from a closed alphabet (no ";" or "=" can occur inside a value), so two different routes never share a
	 * token. It holds no raw action or variable, no query string, request body, cookie, nonce, session or member authentication detail, and no text of any member, group or activity. It is not a visibility fact:
	 * a token may only separate cache entries, never authorize output.
	 */
	public function cache_token(): ?string {
		switch ( $this->state ) {
			case self::STATE_ABSENT:
				return 'bp=absent';
			case self::STATE_IDLE:
				return 'bp=idle;blog=' . $this->blog_id;
			case self::STATE_COMMUNITY:
				return 'bp=community;blog=' . $this->blog_id . ';parser=' . $this->parser . ';locale=' . $this->locale . ';kind=' . $this->kind . ';comp=' . $this->component . ';aclass=' . $this->action_class . ';alit=' . $this->action_literal . ';nvars=' . $this->variable_count . ';nav=' . $this->digest . ';obj=' . $this->object_id . ';member=' . $this->member_id . ';group=' . $this->group_id . ';type=' . $this->type;
			default:
				return null;
		}
	}

	/**
	 * Whether a text is a plain route part: letters, digits and the four marks "_", ".", "~" and "-", at most PART_BYTES bytes. An empty text is allowed only when $allow_empty.
	 *
	 * @param string $part        The text.
	 * @param bool   $allow_empty Whether an empty text is a plain part.
	 */
	public static function plain_part( string $part, bool $allow_empty = false ): bool {
		if ( '' === $part ) {
			return $allow_empty;
		}

		return 1 === preg_match( '/\A[A-Za-z0-9_.~-]{1,' . self::PART_BYTES . '}\z/', $part );
	}

	/**
	 * Whether a text is a plain component slug within its bound.
	 *
	 * @param string $component The text.
	 */
	public static function plain_component( string $component ): bool {
		return 1 === preg_match( '/\A[a-z0-9_-]{1,' . self::COMPONENT_BYTES . '}\z/', $component );
	}

	/**
	 * The structural class of an action; the raw values end here.
	 *
	 * @param string                  $kind      The kind.
	 * @param string                  $component The component.
	 * @param string                  $action    The action.
	 * @param array<array-key, mixed> $variables The variables.
	 */
	private static function classify( string $kind, string $component, string $action, array $variables ): string {
		$parts = array_merge( array( $action ), $variables );

		if ( array() !== array_intersect( $parts, self::EDIT_ACTIONS ) ) {
			return self::ACTION_EDIT;
		}

		if ( array() !== array_intersect( $parts, self::MANAGE_ACTIONS ) ) {
			return self::ACTION_MANAGE;
		}

		if ( in_array( $component, self::ACCOUNT_COMPONENTS, true ) ) {
			return self::ACTION_ACCOUNT;
		}

		if ( self::KIND_ACTIVITY === $kind ) {
			return array() === $variables ? self::ACTION_VIEW : self::ACTION_OTHER;
		}

		if ( '' === $action ) {
			return array() === $variables ? self::ACTION_HOME : self::ACTION_OTHER;
		}

		if ( 'page' === $action ) {
			foreach ( $variables as $variable ) {
				if ( ! is_string( $variable ) || 1 !== preg_match( '/\A[1-9][0-9]{0,8}\z/', $variable ) ) {
					return self::ACTION_OTHER;
				}
			}

			return array() === $variables ? self::ACTION_OTHER : self::ACTION_VIEW;
		}

		return array() === $variables && in_array( $action, self::VIEW_ACTIONS, true ) ? self::ACTION_VIEW : self::ACTION_OTHER;
	}

	/**
	 * The digest of a navigation identity: versioned and NUL separated, so a plain part can never merge with its neighbour.
	 *
	 * @param string                  $component The component.
	 * @param string                  $action    The action.
	 * @param array<array-key, mixed> $variables The variables.
	 */
	private static function navigation_digest( string $component, string $action, array $variables ): string {
		return hash( 'sha256', implode( "\0", array_merge( array( 'bp-nav-v1', $component, $action ), $variables ) ) );
	}

	/**
	 * Whether the pieces of a community frame make a coherent route.
	 *
	 * @param string                  $kind      The kind.
	 * @param int                     $blog_id   The blog.
	 * @param string                  $parser    The parser.
	 * @param string                  $locale    The locale.
	 * @param string                  $component The component.
	 * @param string                  $action    The action.
	 * @param array<array-key, mixed> $variables The variables.
	 * @param int                     $object_id The object ID.
	 * @param int                     $member_id The member ID.
	 * @param int                     $group_id  The group ID.
	 * @param string                  $type      The digest of the registered type, or an empty text.
	 */
	private static function coherent( string $kind, int $blog_id, string $parser, string $locale, string $component, string $action, array $variables, int $object_id, int $member_id, int $group_id, string $type ): bool {
		if ( ! in_array( $kind, array( self::KIND_DIRECTORY, self::KIND_MEMBER, self::KIND_GROUP, self::KIND_ACTIVITY, self::KIND_OTHER ), true ) || $blog_id < 1 ) {
			return false;
		}

		if ( ! in_array( $parser, array( self::PARSER_REWRITES, self::PARSER_LEGACY ), true ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{1,' . self::LOCALE_BYTES . '}\z/', $locale ) ) {
			return false;
		}

		// Only a type directory's action and variables (registered words: the type base and the directory slug) may also carry safe percent escapes; every other route keeps the plain alphabet. This is a pure shape
		// check (DirectoryType::safe_segment() reads nothing); that the words ARE the registered ones is Request's proof.
		$typed = '' !== $type;

		if ( ! self::plain_component( $component ) || ! in_array( $component, self::COMPONENTS, true ) || ! ( $typed && '' !== $action ? DirectoryType::safe_segment( $action ) : self::plain_part( $action, true ) ) || count( $variables ) > self::MAX_VARIABLES || ! array_is_list( $variables ) ) {
			return false;
		}

		foreach ( $variables as $variable ) {
			if ( ! is_string( $variable ) || ! ( $typed ? DirectoryType::safe_segment( $variable ) : self::plain_part( $variable ) ) ) {
				return false;
			}
		}

		foreach ( array( $object_id, $member_id, $group_id ) as $id ) {
			if ( $id < 0 || strlen( (string) $id ) > self::ID_DIGITS ) {
				return false;
			}
		}

		if ( '' !== $type ) {
			// A type directory: a members or groups directory (either parser), with the exact shape of its component (see community()).
			if ( self::KIND_DIRECTORY !== $kind || ! in_array( $component, array( 'members', 'groups' ), true ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $type ) ) {
				return false;
			}

			if ( 'members' === $component ? ( '' !== $action || array() !== $variables ) : ( '' === $action || 1 !== count( $variables ) ) ) {
				return false;
			}
		}

		switch ( $kind ) {
			case self::KIND_DIRECTORY:
				return in_array( $component, self::DIRECTORY_COMPONENTS, true ) && 0 === $object_id && 0 === $member_id && 0 === $group_id;
			case self::KIND_GROUP:
				return 'groups' === $component && $object_id > 0 && $group_id === $object_id && 0 === $member_id;
			case self::KIND_ACTIVITY:
				return 'activity' === $component && $object_id > 0 && (string) $object_id === $action;
			case self::KIND_MEMBER:
				return ! in_array( $component, array( 'register', 'activate' ), true ) && $object_id > 0 && $member_id === $object_id && 0 === $group_id;
			default:
				return 0 === $object_id && 0 === $member_id && 0 === $group_id;
		}
	}
}
