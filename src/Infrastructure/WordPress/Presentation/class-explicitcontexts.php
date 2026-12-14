<?php
/**
 * Builds the page context of ONE explicitly named page, without the main query.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use DateTimeZone;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\Multilingual\ContextLanguage;
use MagneroSEO\Infrastructure\WordPress\Multilingual\SubjectFrame;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Term;
use WP_User;

/**
 * Finds the stored object that a Subject names, judges whether it may be described, and builds its Context from the object itself and from explicit inputs only: nothing in here reads
 * or changes the main query, a conditional tag, the queried object, a query variable or the global post, and nothing is written. The builders of the shared object contexts do the
 * work for a post, a term and an author (ObjectContexts, the very code that describes them for the sitemaps and the schema); the pages that have no stored object (the posts index, the
 * archive of a post type, a date archive) are built here the way the context factory builds them for the main query, from explicit values.
 *
 * Two modes. The public mode (the default) describes only what a visitor may see: a post that is not published or is protected by a password, a post type or taxonomy the product does
 * not describe, an attachment, a closed page number and an object that does not exist are refused BEFORE anything of the object's SEO data is read, and the reason is a fixed word
 * (Reason). The preview mode is for the caller that has already proved the right to edit that very object: a post that is not public is described as what it is, which is the restricted
 * context of the shared policy (noindex and nofollow, no excerpt, no author, no images, no address), never as if it were published.
 *
 * Pages that have a number are checked against the page the content or the archive really has: the number of pages of a post split with the "nextpage" marker, and for an archive the
 * number of pages that the published posts of the term, the type, the author or the site fill with the number of posts per page of the site. A number that is above the last page is
 * OUT_OF_RANGE, as core answers it with a 404. A date archive is only described when it holds a published post (core answers an empty one with a 404), proved by one bounded query whose
 * answer is checked once more on the stored post, because the query still runs through the filters of other code. The paginated pages of a date archive are not described.
 *
 * The address of a page (url_for(), locate_url()) is the one the shared builders put on the context: the canonical address of a post, the address of a term, an author or an archive as
 * WordPress builds it, with the page added the way the context factory adds it. It is what the route resolver proves an address against.
 */
final class ExplicitContexts {

	/**
	 * Creates the builder. Nothing is read.
	 *
	 * @param ObjectSupport        $support  The post types and taxonomies that carry Magnero SEO data.
	 * @param PageDefaults|null    $defaults The defaults of single pages that optional modules know (the shop's cart, checkout and account pages), null for none.
	 * @param Provider|null        $custom   The reader of the mapped ACF fields (the one explicit dependency for them), null for none. It is asked only for a post that is public, in the preview mode too: a post that is not public is described as what it is and never carries a field value.
	 * @param ContextLanguage|null $language The reader of the language of a post or a term, null for none: then no language is asked and every context is what it always was.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?Provider $custom = null,
		private readonly ?ContextLanguage $language = null,
	) {
	}

	/**
	 * Whether the language layer is active now (a helper was given and a provider is in use): a probe of the state only, no provider is asked.
	 */
	public function language_active(): bool {
		return null !== $this->language && $this->language->active();
	}

	/**
	 * The frame of one page for one operation: the page is located and judged by the gates (support, visibility, existence, number, preview: the reason is returned and no language is asked for
	 * a page that is refused), and then, only for a post that is public or a term, the language is asked once. As soon as the provider answered, the page is located and judged AGAIN by the
	 * identifiers of the Subject (never by the fields of the object that was held: a hook could have changed them in place), and what decides what may be exposed is compared with the scalars
	 * noted before the question:
	 *  - the page is refused now (gone, another post or term than the one named, a type that is not supported any more, not public any more in the public mode): the reason is returned, nothing
	 *    of the other object is described, and the provider is not asked again;
	 *  - nothing changed: the language and the object belong together;
	 *  - the post became restricted (in the preview mode): the restricted snapshot, the locale of the site, no language applied;
	 *  - anything else changed (the type, the term taxonomy ID of the same term): the locale of the site and no cache, from the object as it is now.
	 * The cost is that second bounded location (WordPress object cache reads) for a page whose language was asked. A page that has no object a language is asked for (the posts index, the archive of
	 * a type, an author, a date) and a post that is not public (described as what it is in the preview mode) have a frame with no snapshot: the provider is not asked. A frame is not a permission.
	 *
	 * @param Subject $subject The page.
	 * @param bool    $preview Whether the caller proved the right to edit the object (the caller must have asked that right).
	 * @return array{frame: SubjectFrame|null, reason: string}
	 */
	public function language_frame( Subject $subject, bool $preview ): array {
		return $this->capture( $subject, $preview );
	}

	/**
	 * The context of a page, or the reason it cannot be described.
	 *
	 * With a frame (see language_frame()) the context is made from the very object the frame holds and with the locale of its snapshot, and the page is not located again; a frame made for another
	 * page or another mode is refused as UNAVAILABLE. Without a frame, the page is located and, when a language helper was given, its language is asked once, in the way language_frame() describes. A
	 * caller that settled the frame itself and found none (the layer was not active) says so with $frame_provided: the page is then located as it always was and the language is not asked.
	 *
	 * @param Subject           $subject        The page.
	 * @param Settings          $settings       Site wide settings.
	 * @param bool              $preview        Whether the caller proved the right to edit the object, so that a post that is not public is described as what it is.
	 * @param SubjectFrame|null $frame          The frame of the operation, null for none.
	 * @param bool              $frame_provided Whether the caller settled the frame (null included): then no frame is made here.
	 * @return array{context: Context|null, reason: string}
	 */
	public function for_subject( Subject $subject, Settings $settings, bool $preview, ?SubjectFrame $frame = null, bool $frame_provided = false ): array {
		if ( null !== $frame ) {
			if ( ! $frame->is_for( $subject, $preview ) ) {
				return array(
					'context' => null,
					'reason'  => Reason::UNAVAILABLE,
				);
			}
		} elseif ( null !== $this->language && ! $frame_provided ) {
			$captured = $this->capture( $subject, $preview );
			$frame    = $captured['frame'];

			if ( null === $frame ) {
				return array(
					'context' => null,
					'reason'  => $captured['reason'],
				);
			}
		}

		if ( null !== $frame ) {
			$object   = $frame->located;
			$snapshot = $frame->snapshot;
		} else {
			$located = $this->locate( $subject, $preview );

			if ( '' !== $located['reason'] ) {
				return array(
					'context' => null,
					'reason'  => $located['reason'],
				);
			}

			$object   = $located['object'];
			$snapshot = null;
		}

		$common = $this->common( $snapshot );
		$page   = $subject->page;
		$text   = $this->page_text( $page );
		$url    = $this->url_for( $subject, $object );

		$context = match ( $subject->kind ) {
			Subject::SINGULAR, Subject::POSTS_PAGE => $object instanceof WP_Post ? ObjectContexts::singular( $object, $settings, $common, $page, $text, Subject::POSTS_PAGE === $subject->kind || $page > 1 ? $url : null, false, $this->page_noindex( $object ), $this->custom ) : null,
			Subject::TERM => $object instanceof WP_Term ? ObjectContexts::term( $object, $common, $page, $text, $url ) : null,
			Subject::HOME => $this->home_context( $common, $page, $text, $url ),
			Subject::POST_TYPE_ARCHIVE => $object instanceof WP_Post_Type ? $this->post_type_context( $object, $common, $page, $text, $url ) : null,
			Subject::AUTHOR => $object instanceof WP_User ? ObjectContexts::author( $object, $settings, $common, $page, $text, $url, '' ) : null,
			Subject::DATE => $this->date_context( $subject, $common, $url ),
			default => null,
		};

		return null === $context ? array(
			'context' => null,
			'reason'  => Reason::UNAVAILABLE,
		) : array(
			'context' => $context,
			'reason'  => '',
		);
	}

	/**
	 * Makes the frame of a page (see language_frame()).
	 *
	 * @param Subject $subject The page.
	 * @param bool    $preview Whether a post that is not public may be described as what it is.
	 * @return array{frame: SubjectFrame|null, reason: string}
	 */
	private function capture( Subject $subject, bool $preview ): array {
		$located = $this->locate( $subject, $preview );

		if ( '' !== $located['reason'] ) {
			return array(
				'frame'  => null,
				'reason' => $located['reason'],
			);
		}

		$found    = $located['object'];
		$language = $this->language;

		// No language is asked for: no helper, a page without a post or a term, or a post that is not public (the preview of one is described as what it is, with the locale of the site).
		if ( null === $language || ! ( $found instanceof WP_Post || $found instanceof WP_Term ) || ( $found instanceof WP_Post && ObjectFacts::visibility( $found )['restricted'] ) ) {
			return self::framed( null === $found ? null : clone $found, null, $subject, $preview );
		}

		// What decides what may be exposed, as plain values, BEFORE the question: the provider can run code of other plugins while it is asked.
		$basis    = self::basis_of( $found );
		$snapshot = $language->snapshot_for_object( $found );

		// The layer went inactive between the probe and the answer, or the post was restricted by then: no language is applied.
		if ( null === $snapshot || $snapshot->is_restricted() ) {
			return self::framed( clone $found, $snapshot, $subject, $preview );
		}

		// The page is judged again, by the identifiers of the Subject (the object that was held may have been changed in place), before anything is keyed, cached or read of the object.
		$again = $this->locate( $subject, $preview );

		if ( '' !== $again['reason'] ) {
			return array(
				'frame'  => null,
				'reason' => $again['reason'],
			);
		}

		$after = $again['object'];

		if ( ! ( $after instanceof WP_Post || $after instanceof WP_Term ) ) {
			return array(
				'frame'  => null,
				'reason' => Reason::NOT_FOUND,
			);
		}

		if ( self::basis_of( $after ) === $basis ) {
			return self::framed( clone $after, $snapshot, $subject, $preview );
		}

		if ( $after instanceof WP_Post && ObjectFacts::visibility( $after )['restricted'] ) {
			return self::framed( clone $after, Snapshot::restricted(), $subject, $preview );
		}

		// Changed while the language was asked (the type, the term taxonomy ID): the answer is not applied to what it is now, and nothing is kept. The provider is never asked again.
		$asked = $snapshot->object_identity();

		return self::framed( clone $after, null === $asked ? Snapshot::unlocalized() : Snapshot::of_object( Identity::unresolved( $asked->provider ) ), $subject, $preview );
	}

	/**
	 * A frame as the result of a capture.
	 *
	 * @param WP_Post|WP_Term|WP_User|WP_Post_Type|null $located  The object (a copy).
	 * @param Snapshot|null                             $snapshot The language, null for none.
	 * @param Subject                                   $subject  The page.
	 * @param bool                                      $preview  The mode.
	 * @return array{frame: SubjectFrame|null, reason: string}
	 */
	private static function framed( WP_Post|WP_Term|WP_User|WP_Post_Type|null $located, ?Snapshot $snapshot, Subject $subject, bool $preview ): array {
		return array(
			'frame'  => new SubjectFrame( $located, $snapshot, $subject, $preview ),
			'reason' => '',
		);
	}

	/**
	 * What decides what may be exposed about a post or a term, as plain values: for a post the ID, the type, the status and whether a password protects it; for a term the three identifiers.
	 *
	 * @param WP_Post|WP_Term $found The object.
	 * @return array<string, bool|int|string>
	 */
	private static function basis_of( WP_Post|WP_Term $found ): array {
		if ( $found instanceof WP_Post ) {
			$visibility = ObjectFacts::visibility( $found );

			return array(
				'kind'      => 'post',
				'id'        => (int) $found->ID,
				'type'      => (string) $found->post_type,
				'status'    => $visibility['status'],
				'protected' => $visibility['protected'],
			);
		}

		return array(
			'kind'     => 'term',
			'id'       => (int) $found->term_id,
			'tax_id'   => (int) $found->term_taxonomy_id,
			'taxonomy' => (string) $found->taxonomy,
		);
	}

	/**
	 * The own address of a page that a visitor may see, or the reason there is none. It is the address the shared builders put on the context of that page, and what the route resolver
	 * proves an address against: the page is looked up in the public mode (a post that is not public, an object that does not exist and a type the product does not describe give a
	 * reason and no address).
	 *
	 * @param Subject $subject The page.
	 * @return array{url: string|null, reason: string}
	 */
	public function locate_url( Subject $subject ): array {
		$located = $this->locate( $subject, false );

		if ( '' !== $located['reason'] ) {
			return array(
				'url'    => null,
				'reason' => $located['reason'],
			);
		}

		return array(
			'url'    => $this->url_for( $subject, $located['object'] ),
			'reason' => '',
		);
	}

	/**
	 * Finds the object of a page and judges whether it may be described.
	 *
	 * @param Subject $subject The page.
	 * @param bool    $preview Whether a post that is not public may be described as what it is.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate( Subject $subject, bool $preview ): array {
		return match ( $subject->kind ) {
			Subject::SINGULAR => $this->locate_post( $subject, $preview, false ),
			Subject::POSTS_PAGE => $this->locate_post( $subject, $preview, true ),
			Subject::TERM => $this->locate_term( $subject ),
			Subject::HOME => $this->locate_home( $subject ),
			Subject::POST_TYPE_ARCHIVE => $this->locate_post_type( $subject ),
			Subject::AUTHOR => $this->locate_author( $subject ),
			Subject::DATE => $this->locate_date( $subject ),
			default => self::missing( Reason::UNSUPPORTED_CONTEXT ),
		};
	}

	/**
	 * A post, or the page that shows the posts.
	 *
	 * @param Subject $subject    The page.
	 * @param bool    $preview    Whether a post that is not public may be described as what it is.
	 * @param bool    $posts_page Whether the page is the one that shows the posts of a site with a static front page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_post( Subject $subject, bool $preview, bool $posts_page ): array {
		$post = get_post( $subject->id );

		if ( ! $post instanceof WP_Post || $subject->id !== (int) $post->ID ) {
			return self::missing( Reason::NOT_FOUND );
		}

		$type = (string) $post->post_type;

		if ( 'attachment' === $type || ! $this->support->supports_post_type( $type ) || ! is_post_type_viewable( $type ) ) {
			return self::missing( Reason::UNSUPPORTED_TYPE );
		}

		if ( ! $preview && ObjectFacts::visibility( $post )['restricted'] ) {
			return self::missing( Reason::NOT_PUBLIC );
		}

		$shows_posts = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $subject->id;

		if ( $posts_page && ! $shows_posts ) {
			return self::missing( Reason::NOT_FOUND );
		}

		$last = $posts_page ? $this->archive_pages( $this->published( 'post' ) ) : self::content_pages( $post );

		if ( $subject->page > $last ) {
			return self::missing( Reason::OUT_OF_RANGE );
		}

		return self::located( $post );
	}

	/**
	 * A term.
	 *
	 * @param Subject $subject The page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_term( Subject $subject ): array {
		$term = get_term( $subject->id, $subject->subtype );

		if ( ! $term instanceof WP_Term || $subject->id !== (int) $term->term_id || $subject->subtype !== $term->taxonomy ) {
			return self::missing( Reason::NOT_FOUND );
		}

		if ( ! $this->support->supports_taxonomy( (string) $term->taxonomy ) || ! is_taxonomy_viewable( (string) $term->taxonomy ) ) {
			return self::missing( Reason::UNSUPPORTED_TYPE );
		}

		if ( $subject->page > $this->archive_pages( (int) $term->count ) ) {
			return self::missing( Reason::OUT_OF_RANGE );
		}

		return self::located( $term );
	}

	/**
	 * The posts index of a site that shows its latest posts.
	 *
	 * @param Subject $subject The page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_home( Subject $subject ): array {
		if ( 'posts' !== get_option( 'show_on_front' ) ) {
			return self::missing( Reason::NOT_FOUND );
		}

		if ( $subject->page > $this->archive_pages( $this->published( 'post' ) ) ) {
			return self::missing( Reason::OUT_OF_RANGE );
		}

		return self::located( null );
	}

	/**
	 * The archive of a post type.
	 *
	 * @param Subject $subject The page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_post_type( Subject $subject ): array {
		$type = get_post_type_object( $subject->subtype );

		if ( ! $type instanceof WP_Post_Type ) {
			return self::missing( Reason::NOT_FOUND );
		}

		$name = (string) $type->name;

		if ( 'attachment' === $name || ! $type->has_archive || ! is_post_type_viewable( $type ) || ! $this->support->supports_post_type( $name ) ) {
			return self::missing( Reason::UNSUPPORTED_TYPE );
		}

		if ( ! is_string( get_post_type_archive_link( $name ) ) ) {
			return self::missing( Reason::NOT_FOUND );
		}

		if ( $subject->page > $this->archive_pages( $this->published( $name ) ) ) {
			return self::missing( Reason::OUT_OF_RANGE );
		}

		return self::located( $type );
	}

	/**
	 * The archive of an author. An author whose public name cannot be shown (the name is empty or an e-mail address) is not described.
	 *
	 * @param Subject $subject The page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_author( Subject $subject ): array {
		$user = get_userdata( $subject->id );

		if ( ! $user instanceof WP_User || $subject->id !== (int) $user->ID || ! is_user_member_of_blog( $subject->id ) ) {
			return self::missing( Reason::NOT_FOUND );
		}

		if ( '' === ObjectFacts::public_author_name( $subject->id ) ) {
			return self::missing( Reason::NOT_PUBLIC );
		}

		if ( $subject->page > $this->archive_pages( (int) count_user_posts( $subject->id, 'post', true ) ) ) {
			return self::missing( Reason::OUT_OF_RANGE );
		}

		return self::located( $user );
	}

	/**
	 * A date archive: a real calendar date that holds a published post.
	 *
	 * @param Subject $subject The page.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private function locate_date( Subject $subject ): array {
		if ( $subject->month > 0 && $subject->day > 0 && ! checkdate( $subject->month, $subject->day, $subject->year ) ) {
			return self::missing( Reason::NOT_FOUND );
		}

		return $this->has_posts_on( $subject->year, $subject->month, $subject->day ) ? self::located( null ) : self::missing( Reason::NOT_FOUND );
	}

	/**
	 * Whether a date archive holds a published, password free post of the standard type. One bounded query (the IDs of at most one post, no count, no caches, no sticky posts), and the
	 * ID it finds is checked once more on the stored post (published, no password, the type, the date), because the query still runs through the filters of other code and a post that
	 * is not public must never open an archive.
	 *
	 * @param int $year  The year.
	 * @param int $month The month, 0 for the whole year.
	 * @param int $day   The day, 0 for the whole month or year.
	 */
	private function has_posts_on( int $year, int $month, int $day ): bool {
		$args = array(
			'year'                   => $year,
			'post_type'              => 'post',
			'post_status'            => 'publish',
			'has_password'           => false,
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'ignore_sticky_posts'    => true,
			'orderby'                => 'none',
		);

		if ( $month > 0 ) {
			$args['monthnum'] = $month;
		}

		if ( $day > 0 ) {
			$args['day'] = $day;
		}

		$query     = new WP_Query( $args );
		$candidate = $query->posts[0] ?? null;
		$post_id   = $candidate instanceof WP_Post ? (int) $candidate->ID : ( is_int( $candidate ) ? $candidate : 0 );
		$post      = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return false;
		}

		$date = (string) $post->post_date;

		return substr( $date, 0, 4 ) === sprintf( '%04d', $year ) && ( 0 === $month || substr( $date, 5, 2 ) === sprintf( '%02d', $month ) ) && ( 0 === $day || substr( $date, 8, 2 ) === sprintf( '%02d', $day ) );
	}

	/**
	 * The own address of a located page, with its page number, or null when it has none.
	 *
	 * @param Subject $subject The page.
	 * @param mixed   $found   What locate() found.
	 */
	private function url_for( Subject $subject, mixed $found ): ?string {
		return match ( $subject->kind ) {
			Subject::SINGULAR => $found instanceof WP_Post ? $this->post_url( $found, $subject->page ) : null,
			Subject::POSTS_PAGE => $found instanceof WP_Post ? $this->paged_url( (string) get_permalink( $found ), $subject->page ) : null,
			Subject::TERM => $found instanceof WP_Term ? $this->paged_url( (string) ObjectFacts::term_url( $found ), $subject->page ) : null,
			Subject::HOME => $this->paged_url( home_url( '/' ), $subject->page ),
			Subject::POST_TYPE_ARCHIVE => $found instanceof WP_Post_Type ? $this->paged_url( (string) get_post_type_archive_link( (string) $found->name ), $subject->page ) : null,
			Subject::AUTHOR => $found instanceof WP_User ? $this->paged_url( (string) ObjectFacts::author_url( $found ), $subject->page ) : null,
			Subject::DATE => self::date_url( $subject ),
			default => null,
		};
	}

	/**
	 * The address of a published post and of one page of its content: the canonical address of page one as WordPress and the filters of the canonical address give it (see
	 * ObjectFacts::post_url()), and for a later page what core appends to it: a "page" argument on a site without pretty permalinks, the page number as a last path segment on a site with
	 * them. Null for a post that is not published.
	 *
	 * @param WP_Post $post The post.
	 * @param int     $page The page of its content, from 1.
	 */
	private function post_url( WP_Post $post, int $page ): ?string {
		$base = ObjectFacts::post_url( $post );

		if ( null === $base || $page <= 1 ) {
			return $base;
		}

		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return add_query_arg( 'page', $page, $base );
		}

		return trailingslashit( $base ) . user_trailingslashit( (string) $page, 'single_paged' );
	}

	/**
	 * The address of one page of an archive that starts at an address, null when there is no address.
	 *
	 * @param string $base URL of page one.
	 * @param int    $page Page number, from 1.
	 */
	private function paged_url( string $base, int $page ): ?string {
		global $wp_rewrite;

		if ( '' === $base ) {
			return null;
		}

		return Url::paged( $base, $page, (bool) $wp_rewrite->using_permalinks(), (bool) $wp_rewrite->use_trailing_slashes, (string) $wp_rewrite->pagination_base );
	}

	/**
	 * The address of a date archive.
	 *
	 * @param Subject $subject The page.
	 */
	private static function date_url( Subject $subject ): ?string {
		if ( $subject->month > 0 && $subject->day > 0 ) {
			$link = get_day_link( $subject->year, $subject->month, $subject->day );
		} elseif ( $subject->month > 0 ) {
			$link = get_month_link( $subject->year, $subject->month );
		} else {
			$link = get_year_link( $subject->year );
		}

		return '' !== $link ? $link : null;
	}

	/**
	 * Whether a default of an optional module makes a post noindex (the shop's cart, checkout and account pages), false for none.
	 *
	 * @param WP_Post $post The post.
	 */
	private function page_noindex( WP_Post $post ): bool {
		return null !== $this->defaults && $this->defaults->noindex( (int) $post->ID );
	}

	/**
	 * The values every context shares. The locale is the authoritative one of the snapshot when there is one (the locale a provider named for that very object), else the one of the site.
	 *
	 * @param Snapshot|null $snapshot The language of the operation, null for none.
	 * @return array{site_title: string, locale: string, site_public: bool}
	 */
	private function common( ?Snapshot $snapshot = null ): array {
		return array(
			'site_title'  => Text::from_html( (string) get_bloginfo( 'name' ) ),
			'locale'      => null === $snapshot ? get_locale() : $snapshot->locale( get_locale() ),
			'site_public' => (bool) get_option( 'blog_public' ),
		);
	}

	/**
	 * The label of a page of an archive or of a post, empty on page one: the string core uses for its own document title, translated by WordPress.
	 *
	 * @param int $page Page number, from 1.
	 */
	private function page_text( int $page ): string {
		if ( $page <= 1 ) {
			return '';
		}

		return sprintf(
			// translators: %s: page number.
			__( 'Page %s', 'magnero-seo' ),
			$page,
		);
	}

	/**
	 * The context of the posts index.
	 *
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares.
	 * @param int                                                          $page   Page number, from 1.
	 * @param string                                                       $text   The label of the page, empty on page one.
	 * @param string|null                                                  $url    Own address of this page.
	 */
	private function home_context( array $common, int $page, string $text, ?string $url ): Context {
		return new Context(
			...$common,
			type: Context::HOME,
			title: $common['site_title'],
			excerpt: Text::truncate( Text::from_html( (string) get_bloginfo( 'description' ) ), ObjectContexts::SUMMARY_LENGTH ),
			page: $page,
			page_text: $text,
			url: $url,
		);
	}

	/**
	 * The context of the archive of a post type.
	 *
	 * @param WP_Post_Type                                                 $type   The post type.
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares.
	 * @param int                                                          $page   Page number, from 1.
	 * @param string                                                       $text   The label of the page, empty on page one.
	 * @param string|null                                                  $url    Own address of this page.
	 */
	private function post_type_context( WP_Post_Type $type, array $common, int $page, string $text, ?string $url ): Context {
		return new Context(
			...$common,
			type: Context::POST_TYPE_ARCHIVE,
			subtype: (string) $type->name,
			title: Text::from_html( (string) ( $type->labels->name ?? $type->label ) ),
			page: $page,
			page_text: $text,
			url: $url,
		);
	}

	/**
	 * The context of a date archive.
	 *
	 * @param Subject                                                      $subject The page.
	 * @param array{site_title: string, locale: string, site_public: bool} $common  Values every context shares.
	 * @param string|null                                                  $url     Own address of this page.
	 */
	private function date_context( Subject $subject, array $common, ?string $url ): Context {
		$utc = new DateTimeZone( 'UTC' );

		if ( $subject->month > 0 && $subject->day > 0 ) {
			$title = (string) wp_date( (string) get_option( 'date_format' ), gmmktime( 0, 0, 0, $subject->month, $subject->day, $subject->year ), $utc );
		} elseif ( $subject->month > 0 ) {
			/* translators: monthly archives date format, see https://www.php.net/manual/datetime.format.php */
			$title = (string) wp_date( _x( 'F Y', 'monthly archives date format', 'magnero-seo' ), gmmktime( 0, 0, 0, $subject->month, 1, $subject->year ), $utc );
		} else {
			/* translators: yearly archives date format, see https://www.php.net/manual/datetime.format.php */
			$title = (string) wp_date( _x( 'Y', 'yearly archives date format', 'magnero-seo' ), gmmktime( 0, 0, 0, 1, 1, $subject->year ), $utc );
		}

		return new Context(
			...$common,
			type: Context::DATE,
			title: Text::from_html( $title ),
			page: 1,
			page_text: '',
			url: $url,
		);
	}

	/**
	 * The number of pages a post's content has: one, plus one for each "nextpage" marker that is not at the very beginning (core ignores a marker there).
	 *
	 * @param WP_Post $post The post.
	 */
	private static function content_pages( WP_Post $post ): int {
		$content = (string) $post->post_content;

		if ( ! str_contains( $content, '<!--nextpage-->' ) ) {
			return 1;
		}

		if ( str_starts_with( $content, '<!--nextpage-->' ) ) {
			$content = substr( $content, 15 );
		}

		return substr_count( $content, '<!--nextpage-->' ) + 1;
	}

	/**
	 * The number of pages that a number of published posts fills with the number of posts per page of the site: at least one (the first page of an object that exists is always there).
	 *
	 * @param int $total The number of published posts.
	 */
	private function archive_pages( int $total ): int {
		$per_page = max( 1, (int) get_option( 'posts_per_page' ) );

		return max( 1, (int) ceil( $total / $per_page ) );
	}

	/**
	 * The number of published posts of a post type, as WordPress counts them.
	 *
	 * @param string $post_type The post type.
	 */
	private function published( string $post_type ): int {
		$counts = wp_count_posts( $post_type );

		return is_object( $counts ) && isset( $counts->publish ) ? (int) $counts->publish : 0;
	}

	/**
	 * A found page.
	 *
	 * @param WP_Post|WP_Term|WP_User|WP_Post_Type|null $found The object, null for a page that has none.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private static function located( WP_Post|WP_Term|WP_User|WP_Post_Type|null $found ): array {
		return array(
			'object' => $found,
			'reason' => '',
		);
	}

	/**
	 * A page that cannot be described.
	 *
	 * @param string $reason One of the reason constants.
	 * @return array{object: WP_Post|WP_Term|WP_User|WP_Post_Type|null, reason: string}
	 */
	private static function missing( string $reason ): array {
		return array(
			'object' => null,
			'reason' => $reason,
		);
	}
}
