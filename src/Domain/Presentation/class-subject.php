<?php
/**
 * The page a projection is about.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * ONE page of the site that a projection can be made of, as plain values: what kind of page it is, which stored object it is about and which page of it (the page of the
 * content of a post that is split into pages, or the page of an archive). It is no address and it proves nothing: the route resolver finds it from an address and proves
 * that the page it names has exactly that address; a tool names it from an ID. It holds no object and reads nothing.
 *
 * The kinds are the ones the shared head output describes: a singular post, a term archive, the posts index of a site that shows the latest posts, the page that shows the
 * posts of a site with a static front page, the archive of a post type, the archive of an author and a date archive. Every number is a whole number: IDs and pages from 1,
 * a year from 1970 to 2100, a month from 1 to 12, a day from 1 to 31 (the calendar is the resolver's to judge); a subject that is not valid is null from the named constructors, so a
 * subject that exists is always well formed.
 */
final class Subject {

	public const SINGULAR          = 'singular';
	public const TERM              = 'term';
	public const HOME              = 'home';
	public const POSTS_PAGE        = 'posts_page';
	public const POST_TYPE_ARCHIVE = 'post_type_archive';
	public const AUTHOR            = 'author';
	public const DATE              = 'date';

	/**
	 * Every kind.
	 */
	public const KINDS = array( self::SINGULAR, self::TERM, self::HOME, self::POSTS_PAGE, self::POST_TYPE_ARCHIVE, self::AUTHOR, self::DATE );

	/**
	 * Creates the subject; the named constructors are the way in.
	 *
	 * @param string $kind    One of the kind constants.
	 * @param int    $id      The post, term or user ID, 0 when the page has none.
	 * @param string $subtype The taxonomy of a term, the post type of a post type archive; empty for the others.
	 * @param int    $page    The page, from 1.
	 * @param int    $year    The year of a date archive, 0 for the others.
	 * @param int    $month   The month of a date archive, 0 for a year archive and for the others.
	 * @param int    $day     The day of a date archive, 0 for a year or month archive and for the others.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly int $id,
		public readonly string $subtype,
		public readonly int $page,
		public readonly int $year,
		public readonly int $month,
		public readonly int $day,
	) {
	}

	/**
	 * A singular post, or one page of its content.
	 *
	 * @param int $id   The post ID.
	 * @param int $page The page of its content, from 1.
	 */
	public static function singular( int $id, int $page = 1 ): ?self {
		return $id < 1 || ! self::page_ok( $page ) ? null : new self( self::SINGULAR, $id, '', $page, 0, 0, 0 );
	}

	/**
	 * The archive of a term, or one page of it.
	 *
	 * @param int    $id       The term ID.
	 * @param string $taxonomy The taxonomy slug.
	 * @param int    $page     The page, from 1.
	 */
	public static function term( int $id, string $taxonomy, int $page = 1 ): ?self {
		return $id < 1 || ! self::slug_ok( $taxonomy ) || ! self::page_ok( $page ) ? null : new self( self::TERM, $id, $taxonomy, $page, 0, 0, 0 );
	}

	/**
	 * The posts index of a site that shows its latest posts, or one page of it.
	 *
	 * @param int $page The page, from 1.
	 */
	public static function home( int $page = 1 ): ?self {
		return self::page_ok( $page ) ? new self( self::HOME, 0, '', $page, 0, 0, 0 ) : null;
	}

	/**
	 * The page that shows the posts of a site with a static front page, or one page of it.
	 *
	 * @param int $id   The ID of the page that is chosen to show the posts.
	 * @param int $page The page of the posts, from 1.
	 */
	public static function posts_page( int $id, int $page = 1 ): ?self {
		return $id < 1 || ! self::page_ok( $page ) ? null : new self( self::POSTS_PAGE, $id, '', $page, 0, 0, 0 );
	}

	/**
	 * The archive of a post type, or one page of it.
	 *
	 * @param string $post_type The post type slug.
	 * @param int    $page      The page, from 1.
	 */
	public static function post_type_archive( string $post_type, int $page = 1 ): ?self {
		return ! self::slug_ok( $post_type ) || ! self::page_ok( $page ) ? null : new self( self::POST_TYPE_ARCHIVE, 0, $post_type, $page, 0, 0, 0 );
	}

	/**
	 * The archive of an author, or one page of it.
	 *
	 * @param int $id   The user ID.
	 * @param int $page The page, from 1.
	 */
	public static function author( int $id, int $page = 1 ): ?self {
		return $id < 1 || ! self::page_ok( $page ) ? null : new self( self::AUTHOR, $id, '', $page, 0, 0, 0 );
	}

	/**
	 * A date archive: a year, a month of a year or a day.
	 *
	 * @param int $year  The year, 1970 to 2100.
	 * @param int $month The month, 1 to 12, 0 for the archive of the year.
	 * @param int $day   The day, 1 to 31, 0 for the archive of the year or the month; a day needs a month.
	 */
	public static function date( int $year, int $month = 0, int $day = 0 ): ?self {
		if ( $year < 1970 || $year > 2100 || $month < 0 || $month > 12 || $day < 0 || $day > 31 || ( $day > 0 && 0 === $month ) ) {
			return null;
		}

		return new self( self::DATE, 0, '', 1, $year, $month, $day );
	}

	/**
	 * A stable text that names the page and its page number, for a memo of one request: the same subject always has the same key.
	 */
	public function key(): string {
		return implode( '|', array( $this->kind, $this->id, $this->subtype, $this->page, $this->year, $this->month, $this->day ) );
	}

	/**
	 * The subject as plain data (what the diagnostics of an authorized tool show about the page).
	 *
	 * @return array{kind: string, id: int, subtype: string, page: int}
	 */
	public function to_array(): array {
		return array(
			'kind'    => $this->kind,
			'id'      => $this->id,
			'subtype' => $this->subtype,
			'page'    => $this->page,
		);
	}

	/**
	 * Whether a page number is acceptable.
	 *
	 * @param int $page The page.
	 */
	private static function page_ok( int $page ): bool {
		return $page >= 1 && $page <= Limits::PAGE_MAX;
	}

	/**
	 * Whether a post type or taxonomy slug is acceptable: lowercase letters, digits, hyphens and underscores, 1 to 32 characters (the shape core allows for a key).
	 *
	 * @param string $slug The slug.
	 */
	private static function slug_ok( string $slug ): bool {
		return 1 === preg_match( '/\A[a-z0-9_-]{1,32}\z/D', $slug );
	}
}
