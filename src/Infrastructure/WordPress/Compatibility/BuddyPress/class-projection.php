<?php
/**
 * What a public BuddyPress page says about itself to the SEO output: label or public name, summary, own URL, page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

use DomainException;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use Throwable;

/**
 * The projection of ONE captured BuddyPress route: an immutable value that is either "public" (a subtype, a short title, a summary, the page's own URL, its page number and whether this very view is noindex) or generic
 * ("restricted" or "unavailable": no title, no summary, no URL, nothing of the object). read() is the only way to get one; it never throws and it writes, fetches and schedules nothing.
 *
 * Order, for one supplied community Frame (a frame that is not a coherent community frame, an "unknown" one included, is the generic projection, and nothing is read for it):
 *  1. VisibilityReader::read( frame ) must say "public": it captures the route fresh before and after its anonymous facts and proves every gate (see its class comment). Anything else is generic, with its finite reason.
 *  2. The address and the request state are read, the directory's semantic state first (PublicUrl::directory_state(): front page and the digest of the registered type, read fresh; a type that is not the frame's, an
 *     unproven type or a wrong shaped helper is a refusal, and the snapshot is compared again like the URL, because a callback may change it while the URL stays equal): PublicUrl::base() (the object bound BuddyPress builders, chained and validated), the typed pagination of the GET or HEAD request (PublicUrl::request(): a malformed
 *     page is "paging", a filtered or searched view is noindex) and the member's default component pair (a live input of a member address). These are callbacks of code that is not ours.
 *  3. For every route that reads text of an object (a member, a group, a single activity item; a directory's label reads nothing) the proof is made AGAIN before that read: a fresh Request::capture() must have exactly the
 *     frame's identity (the cache token) and VisibilityReader::read() must still be public for it, so a state change inside a builder never lets a private name or description be read. Then the text: a translated label for
 *     a directory; the public display name of the proven member (ObjectFacts::public_author_name(): never an e-mail, login or profile field) for a member page; the name (and, on the group's home only, a short summary) of
 *     the proven public group for a group page, read from BuddyPress's group object with strict types (a positive integer or canonical decimal ID equal to the frame's, a text name, a text or missing description, the
 *     status exactly "public": no coercion of a foreign value); and the proven author's public name with an "Activity" label for a single activity item (no activity object is built, no content, no dynamic action, no
 *     private field is read); for a members or groups TYPE directory the proof is also made again first and the text is "Members: label" or "Groups: label" with the registered type's public label (plural name, else
 *     singular name; DirectoryType::label(), fresh and only for the frame's type digest; never route text). Text is plain (Text::from_html), bounded and never empty: a page without a usable title is generic ("text").
 *  4. Everything that calls code again (the default component pair, the address, the request state) is read once more BEFORE the last boundary, and the last boundary is then a fresh capture with exactly the frame's
 *     identity plus VisibilityReader::read() once more, which must still be public. After it only pure comparisons of the values already read, and the constructor, run: a difference ("changed") or a restricted
 *     answer is generic. This is a boundary check, not atomicity or a rollback of third party callbacks, and a public projection is a fact about one moment: it is no durable permission and no cache key.
 *
 * Nothing is memoized: every read() starts over. The projection has no object, no email, no login, no profile field, no body, no raw route or query and no database or exception text; the reason of a refusal is one
 * code of a closed list (every other message of an exception, vendor ones included, is "error"). identity() is the frame's internal cache token (a digest of route parts that may be private), for equality tests inside
 * the integration only, and it is never shown, logged or sent out.
 *
 * Cost, from the source and not measured: each VisibilityReader read makes at most the explicit metadata SELECTs of its route (none for a directory or a member page, one for a group page or a single activity item of
 * the activity component, two for an item of a group). A read() makes two such reads for an ORDINARY directory (the first and the last boundary; its translated label reads nothing) and three for every other route, a members or groups TYPE directory included (the
 * one before the text: a type's label is read from registered data by vendor code after the URL builders ran, so it needs the same fresh frame and anonymous proof as an object's text; it adds helper reads, no SELECT), so the explicit
 * SELECTs of one read() are: directory (ordinary or type) 0, member page 0, group page 3, single activity item of the activity component 3, item of a group 6; plus the vendor helpers' own reads (get_userdata, groups_get_group, the URL
 * builders, the capability and option helpers). There is no loop and no recursion: the sequence is finite and fixed.
 */
final class Projection {

	/**
	 * The states.
	 */
	public const STATE_PUBLIC      = 'public';
	public const STATE_RESTRICTED  = 'restricted';
	public const STATE_UNAVAILABLE = 'unavailable';

	/**
	 * The refusal codes of this class and of PublicUrl that Visibility does not know; together with its restricted and unavailable reasons they are the closed list of reasons a projection may carry.
	 */
	private const LOCAL_REASONS = array( 'text', 'url', 'paging', 'method', 'site' );

	/**
	 * Longest title, in characters.
	 */
	private const TITLE_LENGTH = 200;

	/**
	 * Longest summary of a group, in characters (the same bound as every other automatic summary).
	 */
	private const SUMMARY_LENGTH = 160;

	/**
	 * Use read().
	 *
	 * @param string      $state    The state.
	 * @param string      $reason   The finite reason code ("proven" for a public one).
	 * @param string      $subtype  The community subtype (Context::COMMUNITY_*), restricted when generic.
	 * @param string      $title    The plain title, empty when generic.
	 * @param string      $excerpt  The plain summary, empty unless a public group's home.
	 * @param string|null $url      The page's own URL with its typed pagination, null when generic.
	 * @param int         $page     The 1-based page.
	 * @param bool        $noindex  Whether this very view is noindex (a filtered or searched view).
	 * @param string|null $identity The frame's internal cache token, null when the frame had none.
	 * @param string      $base     The validated page one address the projection was made from (empty when generic): an internal snapshot for stands().
	 * @param string      $default  The member's default component pair of the projection (empty when none): an internal snapshot for stands().
	 * @param string      $directory The directory's semantic state of the projection, front page and type (empty when not a directory): an internal snapshot for stands(), never output.
	 */
	private function __construct(
		private readonly string $state,
		private readonly string $reason,
		private readonly string $subtype,
		private readonly string $title,
		private readonly string $excerpt,
		private readonly ?string $url,
		private readonly int $page,
		private readonly bool $noindex,
		private readonly ?string $identity,
		private readonly string $base = '',
		private readonly string $default = '',
		private readonly string $directory = ''
	) {}

	/**
	 * Projects a captured route. Does not throw.
	 *
	 * @param Frame $frame The frame Request::capture() made.
	 */
	public static function read( Frame $frame ): self {
		try {
			return self::project( $frame );
		} catch ( DomainException $failure ) {
			return self::generic( $failure->getMessage(), $frame );
		} catch ( Throwable ) {
			return self::generic( 'error', $frame );
		}
	}

	/**
	 * The generic projection of a route that must not be read at all (a private site): no text, no address, nothing of the page; only the frame's internal identity is kept. Does not throw and reads nothing.
	 *
	 * @param Frame $frame The frame.
	 */
	public static function withheld( Frame $frame ): self {
		return self::generic( 'site', $frame );
	}

	/**
	 * Whether this PUBLIC projection still stands at an output boundary, after code that is not ours ran. It does not rebuild the projection and reads no text: it re-reads only the safe typed state the prepared tags
	 * rest on, in this order, each against the snapshot this projection was made with (a fresh capture must have exactly its identity; the member's default component pair; the directory's front page and type state; the page one address; the typed page and
	 * the filtered state of the request; the address of that page), which are the callback producing reads, and ONLY THEN makes the last boundary (a fresh capture with its identity and a public VisibilityReader read).
	 * A generic projection never stands. Any difference, refusal or error is false. No raw value is kept.
	 */
	public function stands(): bool {
		if ( ! $this->is_public() || null === $this->identity ) {
			return false;
		}

		try {
			$fresh = Request::capture();

			if ( ! $fresh->is_community() || $fresh->cache_token() !== $this->identity ) {
				return false;
			}

			$argument = PublicUrl::argument( $fresh );
			$default  = PublicUrl::default_state( $fresh );
			$state    = PublicUrl::directory_state( $fresh );
			$base     = PublicUrl::base( $fresh );
			$query    = PublicUrl::request( $base, $argument, PublicUrl::defaults( $fresh ) );
			$url      = PublicUrl::with_page( $base, $argument, $query['page'] );

			self::prove( $this->identity );

			return $default === $this->default && $state === $this->directory && $base === $this->base && $query['page'] === $this->page && $query['filtered'] === $this->noindex && $url === $this->url;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The state.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Whether the page was proven public and has its own text and URL.
	 */
	public function is_public(): bool {
		return self::STATE_PUBLIC === $this->state;
	}

	/**
	 * The finite reason code of the state.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * The community subtype (one of the Context::COMMUNITY_* constants).
	 */
	public function subtype(): string {
		return $this->subtype;
	}

	/**
	 * The plain title, empty for a generic projection.
	 */
	public function title(): string {
		return $this->title;
	}

	/**
	 * The plain summary, empty unless the page is a public group's home.
	 */
	public function excerpt(): string {
		return $this->excerpt;
	}

	/**
	 * The own URL of the page with its typed pagination, null for a generic projection.
	 */
	public function url(): ?string {
		return $this->url;
	}

	/**
	 * The 1-based page.
	 */
	public function page(): int {
		return $this->page;
	}

	/**
	 * Whether this very view is noindex (a filtered or searched view).
	 */
	public function noindex(): bool {
		return $this->noindex;
	}

	/**
	 * The internal cache token of the frame this projection is about, or null when the frame had none. For equality tests inside the integration only: never output, log or send it.
	 */
	public function identity(): ?string {
		return $this->identity;
	}

	/**
	 * The generic projection of a refusal: restricted when the reason is a restricted one, else unavailable. The reason is one code of the closed list (Visibility's reasons and LOCAL_REASONS); any other text, a
	 * vendor exception message included, is "error".
	 *
	 * @param string $reason The code.
	 * @param Frame  $frame  The frame the projection was about.
	 */
	private static function generic( string $reason, Frame $frame ): self {
		$known = array_merge( Visibility::RESTRICTED_REASONS, Visibility::UNAVAILABLE_REASONS, self::LOCAL_REASONS );
		$code  = in_array( $reason, $known, true ) ? $reason : 'error';
		$state = in_array( $code, Visibility::RESTRICTED_REASONS, true ) ? self::STATE_RESTRICTED : self::STATE_UNAVAILABLE;

		return new self( $state, $code, Context::COMMUNITY_RESTRICTED, '', '', null, 1, false, $frame->cache_token() );
	}

	/**
	 * The projection of a community frame, or a DomainException with the finite reason of the refusal: see the class comment.
	 *
	 * @param Frame $frame The frame.
	 *
	 * @throws DomainException With the finite reason of the refusal: 'frame' for a frame that is not a community route, 'changed' for a frame that moved, or the reason of the step that failed.
	 */
	private static function project( Frame $frame ): self {
		$token = $frame->cache_token();

		if ( ! $frame->is_community() || null === $token ) {
			throw new DomainException( 'frame' );
		}

		// 1. The first proof, before anything of the page is read.
		self::prove( $token );

		// 2. The address and the request state: code that is not ours runs here.
		$default   = PublicUrl::default_state( $frame );
		$directory = PublicUrl::directory_state( $frame );
		$argument  = PublicUrl::argument( $frame );
		$defaults  = PublicUrl::defaults( $frame );
		$base      = PublicUrl::base( $frame );
		$query     = PublicUrl::request( $base, $argument, $defaults );
		$url       = PublicUrl::with_page( $base, $argument, $query['page'] );

		// 3. The proof again before the text of an object is read; an ordinary directory's label reads nothing, a type directory's label reads the registered type.
		if ( Frame::KIND_DIRECTORY !== $frame->kind() || $frame->is_typed() ) {
			self::prove( $token );
		}

		$text = self::text( $frame );

		// 4. Whatever calls code again is read before the last boundary; after it only pure comparisons run.
		$default_after   = PublicUrl::default_state( $frame );
		$directory_after = PublicUrl::directory_state( $frame );
		$base_after      = PublicUrl::base( $frame );
		$query_after     = PublicUrl::request( $base, $argument, $defaults );

		self::prove( $token );

		if ( $default_after !== $default || $directory_after !== $directory || $base_after !== $base || $query_after !== $query ) {
			throw new DomainException( 'changed' );
		}

		return new self( self::STATE_PUBLIC, Visibility::REASON_PROVEN, $text['subtype'], $text['title'], $text['excerpt'], $url, $query['page'], $query['filtered'], $token, $base, $default, $directory );
	}

	/**
	 * One boundary: a fresh capture of the route must have exactly the identity of the frame and VisibilityReader (which captures twice itself and proves every gate) must say "public" for it.
	 *
	 * @param string $token The cache token of the frame.
	 *
	 * @throws DomainException With the reason code 'changed' when the fresh capture is not the frame, or the reason code that refuse() raises when the route is not public.
	 */
	private static function prove( string $token ): void {
		$fresh = Request::capture();

		if ( $fresh->cache_token() !== $token ) {
			throw new DomainException( 'changed' );
		}

		$visibility = VisibilityReader::read( $fresh );

		if ( ! $visibility->is_public() ) {
			self::refuse( $visibility->reason() );
		}

		if ( $visibility->frame()->cache_token() !== $token ) {
			throw new DomainException( 'changed' );
		}
	}

	/**
	 * Throws the refusal of a Visibility that is not public. Every restricted and unavailable reason code of Visibility has its own literal branch, so the exception text is always one of this closed set and
	 * never a forwarded value; any other text (and the public reason, which cannot get here) is the "error" refusal. Always throws.
	 *
	 * @param string $reason The reason code of the Visibility.
	 *
	 * @throws DomainException Always.
	 */
	private static function refuse( string $reason ): void {
		switch ( $reason ) {
			case 'component_gate':
				throw new DomainException( 'component_gate' );
			case 'capability':
				throw new DomainException( 'capability' );
			case 'private_route':
				throw new DomainException( 'private_route' );
			case 'member_inactive':
				throw new DomainException( 'member_inactive' );
			case 'group_not_public':
				throw new DomainException( 'group_not_public' );
			case 'activity_hidden':
				throw new DomainException( 'activity_hidden' );
			case 'frame':
				throw new DomainException( 'frame' );
			case 'changed':
				throw new DomainException( 'changed' );
			case 'scope':
				throw new DomainException( 'scope' );
			case 'coverage':
				throw new DomainException( 'coverage' );
			case 'route':
				throw new DomainException( 'route' );
			case 'helper':
				throw new DomainException( 'helper' );
			case 'shape':
				throw new DomainException( 'shape' );
			case 'missing':
				throw new DomainException( 'missing' );
			case 'mismatch':
				throw new DomainException( 'mismatch' );
			case 'database':
				throw new DomainException( 'database' );
			default:
				throw new DomainException( 'error' );
		}
	}

	/**
	 * The subtype, the title and the summary of a proven public page: plain, bounded and never empty (an empty title is a "text" refusal).
	 *
	 * @param Frame $frame The frame.
	 *
	 * @return array{subtype: string, title: string, excerpt: string}
	 *
	 * @throws DomainException With the reason code 'text' for an empty or unusable text, or 'coverage' for a route with no page to name.
	 */
	private static function text( Frame $frame ): array {
		$excerpt = '';

		switch ( $frame->kind() ) {
			case Frame::KIND_DIRECTORY:
				$subtype = match ( $frame->component() ) {
					'members' => Context::COMMUNITY_MEMBERS_DIRECTORY,
					'groups' => Context::COMMUNITY_GROUPS_DIRECTORY,
					default => Context::COMMUNITY_ACTIVITY_DIRECTORY,
				};
				$title = match ( $frame->component() ) {
					'members' => __( 'Members', 'magnero-seo' ),
					'groups' => __( 'Groups', 'magnero-seo' ),
					default => __( 'Activity', 'magnero-seo' ),
				};

				if ( $frame->is_typed() ) {
					// The label is registered text, read only now (after the proof above) and only for the type the frame captured; it is plain and bounded below.
					$label = Text::from_html( DirectoryType::label( $frame->component(), $frame->type() ) );

					if ( '' === $label ) {
						throw new DomainException( 'text' );
					}

					if ( 'members' === $frame->component() ) {
						// translators: %s: the public label of a registered member type.
						$title = sprintf( __( 'Members: %s', 'magnero-seo' ), $label );
					} else {
						// translators: %s: the public label of a registered group type.
						$title = sprintf( __( 'Groups: %s', 'magnero-seo' ), $label );
					}
				}

				break;
			case Frame::KIND_MEMBER:
				$subtype = Context::COMMUNITY_MEMBER;
				$name    = self::member_name( $frame->member_id() );
				// translators: %s: the public name of a member.
				$title = 'activity' === $frame->component() ? sprintf( __( 'Activity by %s', 'magnero-seo' ), $name ) : $name;
				break;
			case Frame::KIND_ACTIVITY:
				$subtype = Context::COMMUNITY_ACTIVITY;
				// translators: %s: the public name of a member.
				$title = sprintf( __( 'Activity by %s', 'magnero-seo' ), self::member_name( $frame->member_id() ) );
				break;
			case Frame::KIND_GROUP:
				$subtype = Context::COMMUNITY_GROUP;
				$group   = self::group( $frame->group_id() );
				$name    = Text::from_html( $group['name'] );

				if ( '' === $name ) {
					throw new DomainException( 'text' );
				}

				if ( 'activity' === $frame->action_literal() ) {
					// translators: %s: the name of a group.
					$title = sprintf( __( 'Activity in %s', 'magnero-seo' ), $name );
				} elseif ( 'members' === $frame->action_literal() ) {
					// translators: %s: the name of a group.
					$title = sprintf( __( 'Members of %s', 'magnero-seo' ), $name );
				} else {
					$title   = $name;
					$excerpt = Text::truncate( Text::from_html( $group['description'] ), self::SUMMARY_LENGTH );
				}

				break;
			default:
				throw new DomainException( 'coverage' );
		}

		$title = Text::truncate( Text::from_html( $title ), self::TITLE_LENGTH );

		if ( '' === $title ) {
			throw new DomainException( 'text' );
		}

		return array(
			'subtype' => $subtype,
			'title'   => $title,
			'excerpt' => $excerpt,
		);
	}

	/**
	 * The public display name of a proven member, never an e-mail address: empty is a "text" refusal.
	 *
	 * @param int $member_id The member's ID from the frame.
	 *
	 * @throws DomainException With the reason code 'text' when the name is empty or unusable.
	 */
	private static function member_name( int $member_id ): string {
		$name = ObjectFacts::public_author_name( $member_id );

		if ( '' === $name ) {
			throw new DomainException( 'text' );
		}

		return $name;
	}

	/**
	 * The name and the description of the proven public group, read from BuddyPress's group object with strict types and no coercion: the ID must be a positive integer, or the canonical decimal text of one, equal to
	 * the frame's; the status exactly "public"; the name a text; the description a text, or missing (empty). Anything else is a refusal.
	 *
	 * @param int $group_id The group's ID from the frame.
	 *
	 * @return array{name: string, description: string}
	 *
	 * @throws DomainException With the reason code 'helper', 'mismatch', 'group_not_public', 'shape' or 'text' of the first check of the group that fails.
	 */
	private static function group( int $group_id ): array {
		if ( ! function_exists( 'groups_get_group' ) ) {
			throw new DomainException( 'helper' );
		}

		$group = groups_get_group( $group_id );

		if ( ! is_object( $group ) ) {
			throw new DomainException( 'mismatch' );
		}

		$id          = $group->id ?? null;
		$status      = $group->status ?? null;
		$name        = $group->name ?? null;
		$description = $group->description ?? '';

		if ( is_string( $id ) && 1 === preg_match( '/\A[1-9][0-9]{0,' . ( Frame::ID_DIGITS - 1 ) . '}\z/', $id ) ) {
			$id = (int) $id;
		}

		if ( ! is_int( $id ) || $id !== $group_id ) {
			throw new DomainException( 'mismatch' );
		}

		if ( 'public' !== $status ) {
			throw new DomainException( is_string( $status ) ? 'group_not_public' : 'shape' );
		}

		if ( ! is_string( $name ) || ! is_string( $description ) ) {
			throw new DomainException( 'text' );
		}

		return array(
			'name'        => $name,
			'description' => $description,
		);
	}
}
