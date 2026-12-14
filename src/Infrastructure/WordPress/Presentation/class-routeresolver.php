<?php
/**
 * Resolves an address of this site to the page it names, locally and with proof.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Presentation\OwnUrl;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\Subject;
use WP_MatchesMapRegex;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * Turns ONE address of this very site into the Subject it names, without a request, without the main query and without guessing. Nothing is fetched (the address is only read, see
 * OwnUrl), no global query is rewritten or run (no query_posts(), no parse_request(), no WP object), and no filter of other code is asked to route the address: the rules of the site
 * are the rewrite rules WordPress itself holds, matched with the same code that WP::parse_request() uses, and what they say is read as a CLOSED set of query variables.
 *
 * Three steps, each of them bounded.
 *  1. The variables. With pretty permalinks the path is matched against the rewrite rules in their order (the same verbose page check included) and the variables of the rule that matched
 *     are the page's; an address with a query is refused there, because a canonical address of such a site has none. With plain permalinks the page is named by the query alone and the
 *     path must be empty or the index file. Every variable must be one of the closed list below, or a query variable that a viewable post type or taxonomy registered; any other one is
 *     refused (a search, a feed, an embed, an attachment, a page of comments and so on are kinds of page the projection does not describe, an unknown argument is an unknown argument).
 *  2. The page. The variables name ONE kind of page, checked in the order of core's own conditions: a post by its ID, its page name or its name, a term by its taxonomy and slug (or the ID
 *     of a category), an author, a date, the archive of a post type, and the front page. A post or a page is looked up with get_page_by_path() (one prepared query, the same function core
 *     uses), a term with get_term_by(), an author with get_user_by(); several terms at once, a page of comments and a page number that does not belong to the kind are refused.
 *  3. The proof. The page that was found is asked for its own address (ExplicitContexts::locate_url(), the address the shared builders put on its context, in the public mode: a post that is
 *     not public, an object of a type the product does not describe and an object that does not exist give a reason and no address), and that address must be the SAME address as the one that
 *     was given: the same path below the home path and the same query (a trailing slash does not matter, and is noted). This is what keeps a lookup from resolving an address to an
 *     arbitrary page: whatever candidate the variables produced, the answer is the page that has exactly this address, and otherwise NOT_FOUND. A slug that two posts share under different
 *     dates may therefore resolve to NOT_FOUND for the later one; it never resolves to the wrong post.
 *
 * Every refusal is one fixed word of Reason; nothing of the input is returned but the fixed notes of the parser. Whether an object that exists may be described (a draft, a private post) is
 * decided by ExplicitContexts, never here, and the reason it gives is only meant for an authorized caller: the public route collapses it.
 */
final class RouteResolver {

	/**
	 * The query variables that name a kind of page the projection does not describe.
	 */
	private const CONTEXT_VARS = array( 's', 'feed', 'embed', 'attachment', 'attachment_id', 'cpage', 'withcomments', 'withoutcomments', 'robots', 'favicon', 'tb', 'trackback', 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet' );

	/**
	 * The query variables of the closed list that name a page.
	 */
	private const SCALAR_VARS = array( 'name', 'pagename', 'page', 'paged', 'year', 'monthnum', 'day', 'm', 'cat', 'author_name', 'author', 'p', 'page_id', 'post_type', 'taxonomy', 'term' );

	/**
	 * The spelling of each variable of a date archive: a year of four digits, a month and a day of one or two.
	 */
	private const DATE_PATTERNS = array(
		'year'     => '/\A[0-9]{4}\z/D',
		'monthnum' => '/\A[0-9]{1,2}\z/D',
		'day'      => '/\A[0-9]{1,2}\z/D',
	);

	/**
	 * Creates the resolver. Nothing is read.
	 *
	 * @param ExplicitContexts $contexts The finder of the object of a page and the source of its own address.
	 */
	public function __construct( private readonly ExplicitContexts $contexts ) {
	}

	/**
	 * Resolves an address.
	 *
	 * @param string $url The address as given.
	 * @return array{subject: Subject|null, reason: string, notes: list<string>}
	 */
	public function resolve( string $url ): array {
		$home   = home_url( '/' );
		$parsed = OwnUrl::parse( $url, $home );

		if ( ! $parsed['ok'] ) {
			return self::none( $parsed['reason'], $parsed['notes'] );
		}

		$vars = $this->vars( $parsed );

		if ( is_string( $vars ) ) {
			return self::none( $vars, $parsed['notes'] );
		}

		$found = $this->subject( $vars, $this->plain() );

		if ( null === $found['subject'] ) {
			return self::none( $found['reason'], $parsed['notes'] );
		}

		$located = $this->contexts->locate_url( $found['subject'] );

		if ( '' !== $located['reason'] ) {
			return self::none( $located['reason'], $parsed['notes'] );
		}

		$own = null === $located['url'] ? null : OwnUrl::parse( $located['url'], $home );

		if ( null === $own || ! $own['ok'] || ! self::same( $own, $parsed ) ) {
			return self::none( Reason::NOT_FOUND, $parsed['notes'] );
		}

		$notes = $parsed['notes'];

		if ( $own['trailing_slash'] !== $parsed['trailing_slash'] ) {
			$notes[] = 'trailing_slash_normalized';
		}

		return array(
			'subject' => $found['subject'],
			'reason'  => '',
			'notes'   => $notes,
		);
	}

	/**
	 * Whether the site uses plain permalinks (the page is named by the query alone).
	 */
	private function plain(): bool {
		global $wp_rewrite;

		return ! $wp_rewrite->using_permalinks();
	}

	/**
	 * The query variables the address stands for, or the reason it cannot be read.
	 *
	 * @param array{ok: bool, reason: string, segments: list<string>, trailing_slash: bool, query: array<string, string>, notes: list<string>} $parsed What OwnUrl read.
	 * @return array<string, string>|string The variables, or one of the reason constants.
	 */
	private function vars( array $parsed ): array|string {
		global $wp_rewrite;

		$segments = $parsed['segments'];

		if ( ! $wp_rewrite->using_permalinks() ) {
			// Plain permalinks: the page is named by the query alone, and the path is empty or the index file.
			return array() === $segments || array( (string) $wp_rewrite->index ) === $segments ? $parsed['query'] : Reason::UNSUPPORTED_CONTEXT;
		}

		// Pretty permalinks: the canonical address of a page has no query.
		if ( array() !== $parsed['query'] ) {
			return Reason::UNSUPPORTED_QUERY;
		}

		if ( $wp_rewrite->using_index_permalinks() && array() !== $segments && (string) $wp_rewrite->index === $segments[0] ) {
			array_shift( $segments );
		}

		return array() === $segments ? array() : $this->match_rules( implode( '/', $segments ) );
	}

	/**
	 * The variables of the first rewrite rule that matches a path, as WP::parse_request() finds them: the same pattern test, the same check of a verbose page rule and the same
	 * substitution of the matches into the query of the rule.
	 *
	 * @param string $request The path below the home path, decoded.
	 * @return array<string, mixed>|string The variables, or one of the reason constants.
	 */
	private function match_rules( string $request ): array|string {
		global $wp_rewrite;

		$rules = $wp_rewrite->wp_rewrite_rules();

		if ( ! is_array( $rules ) || array() === $rules ) {
			return Reason::UNSUPPORTED_CONTEXT;
		}

		foreach ( $rules as $match => $template ) {
			if ( ! is_string( $match ) || ! is_string( $template ) || 1 !== preg_match( "#^$match#", $request, $matches ) ) {
				continue;
			}

			// A verbose page rule only counts when the page it names exists and is not hidden, as core checks it.
			if ( $wp_rewrite->use_verbose_page_rules && 1 === preg_match( '/pagename=\$matches\[([0-9]+)\]/', $template, $named ) ) {
				$page = get_page_by_path( (string) ( $matches[ (int) $named[1] ] ?? '' ) );

				if ( ! $page instanceof WP_Post ) {
					continue;
				}

				$status = get_post_status_object( (string) $page->post_status );

				if ( null !== $status && ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search ) {
					continue;
				}
			}

			$vars = array();

			wp_parse_str( WP_MatchesMapRegex::apply( (string) preg_replace( '!^.+\?!', '', $template ), $matches ), $vars );

			return $vars;
		}

		return Reason::NOT_FOUND;
	}

	/**
	 * The page that a set of query variables names.
	 *
	 * @param array<array-key, mixed> $vars  The variables.
	 * @param bool                    $plain Whether the site uses plain permalinks (an unknown variable was then given by the caller).
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function subject( array $vars, bool $plain ): array {
		$unknown   = $plain ? Reason::UNSUPPORTED_QUERY : Reason::UNSUPPORTED_CONTEXT;
		$post_vars = self::post_type_vars();
		$tax_vars  = self::taxonomy_vars();

		$clean = array();

		foreach ( $vars as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				return self::nothing( $unknown );
			}

			if ( in_array( $key, self::CONTEXT_VARS, true ) ) {
				return self::nothing( Reason::UNSUPPORTED_CONTEXT );
			}

			if ( ! in_array( $key, self::SCALAR_VARS, true ) && ! isset( $post_vars[ $key ] ) && ! isset( $tax_vars[ $key ] ) ) {
				return self::nothing( $unknown );
			}

			// A rewrite rule fills a group that did not match with an empty text ("page=" on the address of a post): that variable is not there.
			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}

		$vars = $clean;

		// The query variable of a post type stands for the type and the name of the post, as WP::parse_request() reads it.
		foreach ( $post_vars as $query_var => $type ) {
			if ( ! isset( $vars[ $query_var ] ) ) {
				continue;
			}

			if ( isset( $vars['name'] ) || isset( $vars['pagename'] ) || isset( $vars['p'] ) || isset( $vars['page_id'] ) || ( isset( $vars['post_type'] ) && $type !== $vars['post_type'] ) ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$vars['post_type'] = $type;
			$vars['name']      = $vars[ $query_var ];

			unset( $vars[ $query_var ] );
		}

		$page  = self::number( $vars['page'] ?? '1' );
		$paged = self::number( $vars['paged'] ?? '1' );
		$type  = (string) ( $vars['post_type'] ?? '' );

		if ( null === $page || null === $paged || ( '' !== $type && 1 !== preg_match( '/\A[a-z0-9_-]{1,32}\z/D', $type ) ) ) {
			return self::nothing( Reason::UNSUPPORTED_QUERY );
		}

		if ( isset( $vars['p'] ) || isset( $vars['page_id'] ) || isset( $vars['pagename'] ) || isset( $vars['name'] ) ) {
			return $this->singular_subject( $vars, $page, $paged, $type );
		}

		// The pages below have no page of content: the "page" variable belongs to a post.
		if ( $page > 1 ) {
			return self::nothing( Reason::UNSUPPORTED_QUERY );
		}

		return $this->archive_subject( $vars, $tax_vars, $paged, $type );
	}

	/**
	 * A post, a page or the page that shows the posts.
	 *
	 * @param array<array-key, mixed> $vars  The variables.
	 * @param int                     $page  The page of its content.
	 * @param int                     $paged The page of an archive.
	 * @param string                  $type  The post type the variables name, empty for none.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function singular_subject( array $vars, int $page, int $paged, string $type ): array {
		if ( isset( $vars['p'] ) || isset( $vars['page_id'] ) ) {
			if ( isset( $vars['p'] ) && isset( $vars['page_id'] ) && $vars['p'] !== $vars['page_id'] ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$id = self::number( (string) ( $vars['p'] ?? $vars['page_id'] ) );

			if ( null === $id ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$post = get_post( $id );
		} elseif ( isset( $vars['pagename'] ) ) {
			$post = get_page_by_path( (string) $vars['pagename'], OBJECT, 'page' );
			$type = 'page';
		} else {
			$type = '' === $type ? 'post' : $type;
			$post = get_page_by_path( (string) $vars['name'], OBJECT, $type );
		}

		if ( ! $post instanceof WP_Post ) {
			return self::nothing( Reason::NOT_FOUND );
		}

		// A lookup by slug asks for one type, and core's lookup also answers with an attachment of that slug when there is no post of the type: an attachment is not described, and any other type than the one asked for is no match.
		if ( '' !== $type && $type !== $post->post_type ) {
			return self::nothing( 'attachment' === $post->post_type ? Reason::UNSUPPORTED_TYPE : Reason::NOT_FOUND );
		}

		$id = (int) $post->ID;

		// The page that shows the posts of a site with a static front page is paginated like an archive, every other post like a post.
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $id ) {
			return $page > 1 ? self::nothing( Reason::UNSUPPORTED_QUERY ) : self::found( Subject::posts_page( $id, $paged ) );
		}

		return $paged > 1 ? self::nothing( Reason::UNSUPPORTED_QUERY ) : self::found( Subject::singular( $id, $page ) );
	}

	/**
	 * A term archive, an author archive, a date archive, the archive of a post type or the front page.
	 *
	 * @param array<array-key, mixed> $vars     The variables.
	 * @param array<string, string>   $tax_vars The query variable of each viewable taxonomy.
	 * @param int                     $paged    The page of the archive.
	 * @param string                  $type     The post type the variables name, empty for none.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function archive_subject( array $vars, array $tax_vars, int $paged, string $type ): array {
		$requests = array();

		foreach ( $tax_vars as $query_var => $taxonomy ) {
			if ( isset( $vars[ $query_var ] ) ) {
				$requests[] = array(
					'taxonomy' => $taxonomy,
					'value'    => (string) $vars[ $query_var ],
				);
			}
		}

		if ( isset( $vars['taxonomy'] ) || isset( $vars['term'] ) ) {
			if ( ! isset( $vars['taxonomy'] ) || ! isset( $vars['term'] ) ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$requests[] = array(
				'taxonomy' => (string) $vars['taxonomy'],
				'value'    => (string) $vars['term'],
			);
		}

		if ( isset( $vars['cat'] ) ) {
			$requests[] = array(
				'taxonomy' => 'category',
				'value'    => '#' . (string) $vars['cat'],
			);
		}

		if ( count( $requests ) > 1 ) {
			return self::nothing( Reason::UNSUPPORTED_CONTEXT );
		}

		if ( array() !== $requests ) {
			return $this->term_subject( $requests[0]['taxonomy'], $requests[0]['value'], $paged );
		}

		if ( isset( $vars['author_name'] ) || isset( $vars['author'] ) ) {
			return $this->author_subject( $vars, $paged );
		}

		if ( isset( $vars['year'] ) || isset( $vars['monthnum'] ) || isset( $vars['day'] ) || isset( $vars['m'] ) ) {
			return $this->date_subject( $vars, $paged );
		}

		if ( '' !== $type ) {
			return self::found( Subject::post_type_archive( $type, $paged ) );
		}

		return $this->front_subject( $paged );
	}

	/**
	 * The archive of one term: by the slug of a taxonomy's query variable, by "taxonomy" and "term", or by the ID of a category (a value that starts with a number sign).
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param string $value    The slug (or a path of slugs, the last one counts), or "#" and an ID.
	 * @param int    $paged    The page of the archive.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function term_subject( string $taxonomy, string $value, int $paged ): array {
		if ( str_starts_with( $value, '#' ) ) {
			$id = self::number( substr( $value, 1 ) );

			if ( null === $id ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$term = get_term( $id, $taxonomy );
		} else {
			// Several terms at once ("a+b", "a,b") are no single archive.
			if ( '' === $value || str_contains( $value, '+' ) || str_contains( $value, ',' ) ) {
				return self::nothing( Reason::UNSUPPORTED_CONTEXT );
			}

			$parts = array_values( array_filter( explode( '/', $value ), static fn ( string $part ): bool => '' !== $part ) );
			$term  = array() === $parts ? false : get_term_by( 'slug', sanitize_title( $parts[ count( $parts ) - 1 ] ), $taxonomy );
		}

		if ( ! $term instanceof WP_Term ) {
			return self::nothing( Reason::NOT_FOUND );
		}

		return self::found( Subject::term( (int) $term->term_id, (string) $term->taxonomy, $paged ) );
	}

	/**
	 * The archive of one author, by the slug of the account ("author_name", the last segment counts) or by its ID.
	 *
	 * @param array<array-key, mixed> $vars  The variables.
	 * @param int                     $paged The page of the archive.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function author_subject( array $vars, int $paged ): array {
		if ( isset( $vars['author_name'] ) && isset( $vars['author'] ) ) {
			return self::nothing( Reason::UNSUPPORTED_QUERY );
		}

		if ( isset( $vars['author'] ) ) {
			$id   = self::number( (string) $vars['author'] );
			$user = null === $id ? false : get_userdata( $id );
		} else {
			$parts = array_values( array_filter( explode( '/', (string) $vars['author_name'] ), static fn ( string $part ): bool => '' !== $part ) );
			$user  = array() === $parts ? false : get_user_by( 'slug', sanitize_title( $parts[ count( $parts ) - 1 ] ) );
		}

		if ( ! $user instanceof WP_User ) {
			return self::nothing( Reason::NOT_FOUND );
		}

		return self::found( Subject::author( (int) $user->ID, $paged ) );
	}

	/**
	 * A date archive, by "year", "monthnum" and "day" or by "m" (YYYY, YYYYMM or YYYYMMDD). The pages of a date archive after the first are not described.
	 *
	 * @param array<array-key, mixed> $vars  The variables.
	 * @param int                     $paged The page of the archive.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function date_subject( array $vars, int $paged ): array {
		if ( $paged > 1 ) {
			return self::nothing( Reason::UNSUPPORTED_CONTEXT );
		}

		if ( isset( $vars['m'] ) ) {
			$parts = array();
			$read  = preg_match( '/\A([0-9]{4})([0-9]{2})?([0-9]{2})?\z/D', (string) $vars['m'], $parts );

			if ( isset( $vars['year'] ) || isset( $vars['monthnum'] ) || isset( $vars['day'] ) || 1 !== $read ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$year  = (int) $parts[1];
			$month = (int) ( $parts[2] ?? 0 );
			$day   = (int) ( $parts[3] ?? 0 );
		} else {
			foreach ( self::DATE_PATTERNS as $name => $pattern ) {
				if ( isset( $vars[ $name ] ) && 1 !== preg_match( $pattern, (string) $vars[ $name ] ) ) {
					return self::nothing( Reason::UNSUPPORTED_QUERY );
				}
			}

			if ( ! isset( $vars['year'] ) ) {
				return self::nothing( Reason::UNSUPPORTED_QUERY );
			}

			$year  = (int) $vars['year'];
			$month = (int) ( $vars['monthnum'] ?? 0 );
			$day   = (int) ( $vars['day'] ?? 0 );
		}

		$subject = Subject::date( $year, $month, $day );

		return null === $subject ? self::nothing( Reason::NOT_FOUND ) : self::found( $subject );
	}

	/**
	 * The front page: the posts index, or the page that is chosen to be the front page.
	 *
	 * @param int $paged The page of the posts index.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private function front_subject( int $paged ): array {
		$on_front = get_option( 'show_on_front' );

		if ( 'posts' === $on_front ) {
			return self::found( Subject::home( $paged ) );
		}

		$front = (int) get_option( 'page_on_front' );

		if ( 'page' !== $on_front || $front < 1 || $paged > 1 ) {
			return self::nothing( Reason::UNSUPPORTED_CONTEXT );
		}

		return self::found( Subject::singular( $front, 1 ) );
	}

	/**
	 * The query variable of each post type that a visitor can view and that has one, with the type it stands for.
	 *
	 * @return array<string, string>
	 */
	private static function post_type_vars(): array {
		$vars = array();

		foreach ( get_post_types( array(), 'objects' ) as $type => $object ) {
			if ( is_post_type_viewable( $object ) && is_string( $object->query_var ) && '' !== $object->query_var ) {
				$vars[ $object->query_var ] = (string) $type;
			}
		}

		return $vars;
	}

	/**
	 * The query variable of each taxonomy that a visitor can view and that has one, with the taxonomy it stands for.
	 *
	 * @return array<string, string>
	 */
	private static function taxonomy_vars(): array {
		$vars = array();

		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy => $object ) {
			if ( is_taxonomy_viewable( $object ) && is_string( $object->query_var ) && '' !== $object->query_var ) {
				$vars[ $object->query_var ] = (string) $taxonomy;
			}
		}

		return $vars;
	}

	/**
	 * A whole number from 1 written in digits only, up to six digits; null for anything else.
	 *
	 * @param string $text The text.
	 */
	private static function number( string $text ): ?int {
		return 1 === preg_match( '/\A[1-9][0-9]{0,5}\z/D', $text ) ? (int) $text : null;
	}

	/**
	 * Whether two read addresses are the same address: the same path below the home path and the same query (the order of the arguments and a trailing slash do not matter).
	 *
	 * @param array{ok: bool, reason: string, segments: list<string>, trailing_slash: bool, query: array<string, string>, notes: list<string>} $own   The address of the page.
	 * @param array{ok: bool, reason: string, segments: list<string>, trailing_slash: bool, query: array<string, string>, notes: list<string>} $given The address that was given.
	 */
	private static function same( array $own, array $given ): bool {
		$own_query   = $own['query'];
		$given_query = $given['query'];

		ksort( $own_query );
		ksort( $given_query );

		return $own['segments'] === $given['segments'] && $own_query === $given_query;
	}

	/**
	 * A page that was found, or the refusal of a subject that is not well formed.
	 *
	 * @param Subject|null $subject The subject, null when the numbers of the page were not acceptable.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private static function found( ?Subject $subject ): array {
		return null === $subject ? self::nothing( Reason::UNSUPPORTED_QUERY ) : array(
			'subject' => $subject,
			'reason'  => '',
		);
	}

	/**
	 * No page.
	 *
	 * @param string $reason One of the reason constants.
	 * @return array{subject: Subject|null, reason: string}
	 */
	private static function nothing( string $reason ): array {
		return array(
			'subject' => null,
			'reason'  => $reason,
		);
	}

	/**
	 * The answer of a refused address.
	 *
	 * @param string             $reason One of the reason constants.
	 * @param array<int, string> $notes  The fixed notes of the parser.
	 * @return array{subject: Subject|null, reason: string, notes: list<string>}
	 *
	 * @phpstan-param list<string> $notes
	 */
	private static function none( string $reason, array $notes ): array {
		return array(
			'subject' => null,
			'reason'  => $reason,
			'notes'   => $notes,
		);
	}
}
