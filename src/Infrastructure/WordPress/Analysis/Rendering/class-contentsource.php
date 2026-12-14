<?php
/**
 * The one place that decides what text an analysis reads for a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use Closure;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Analysis\Policy\RenderProvenance;
use Throwable;
use WP_Post;
use wpdb;

/**
 * ANA-02 and ADM-10. The content analysis and the link scan read the SAME text, made here, so that they cannot disagree about what a post says:
 *
 *  - when the policy chooses the saved text ("stored") the text is the content of the post with its shortcodes removed, nothing is rendered, and the provenance says so
 *    (coverage "stored", adapter "stored"); that is the earlier behaviour, kept as a choice;
 *  - otherwise ("rendered", the default) the first adapter that claims the post renders it inside the render context (a builder's adapter for a page built with that builder,
 *    the standard blocks-and-shortcodes adapter for everything else), and the result is bounded and checked.
 *
 * Nothing is ever made to look complete. When the adapter that claims the post cannot render it here (the builder is not active, its API is not there), when its way of using the
 * builder was not checked against the builder's source, when the render threw, when the text that went in or the text that came out was cut for size (512 KiB each), when the
 * content has more than 2000 blocks or more than 2000 brackets, when the batch deadline had already passed, or when tags of a builder or shortcodes with attributes are still in
 * the result unexpanded, the text is read anyway (the rendered text when there is one, the saved text with its shortcodes removed otherwise) and the provenance says "partial"
 * with the first of these reasons. A partial text never carries the fingerprint of a complete one, and is never reported as a full analysis of the page.
 *
 * Limits that remain, and are not hidden: the callbacks of blocks and shortcodes are other code, with side effects of their own, and a callback that does not return cannot
 * be stopped (the deadline is checked before a render, not during it); a shortcode written without attributes that stays unresolved is not found; output that depends on CSS,
 * scripts, the device or a conditional tag is not known. A change of a shared template, a reusable block, a global widget or the definition of a field makes the results of rendered
 * pages old when they are looked at, through the dependency stamp of the provenance (see stamp(): coarse, all pages at once, and blind to the values that fields and options hold);
 * the stamp also covers the site (blog ID, posts and options tables), the WordPress version, the theme and the set of active plugins, and the provenance names the version of the builder.
 * When the site frame cannot be proven while the stamp is made (see stamp()), nothing is rendered: the saved text is read and the provenance is partial, with the reason
 * "dependency_unavailable", scope "none" and no stamp.
 */
final class ContentSource {

	/**
	 * The version of this class's reading of the saved text (the "stored" adapter).
	 */
	public const VERSION = 1;

	/**
	 * Most bytes of content that go into a render, and of HTML that come out of it.
	 */
	public const MAX_INPUT  = 524288;
	public const MAX_OUTPUT = 524288;

	/**
	 * Most blocks, and most opening brackets (shortcodes), that a content may have to be rendered.
	 */
	public const MAX_BLOCKS   = 2000;
	public const MAX_BRACKETS = 2000;

	/**
	 * The post types whose items are shared by the pages that use them, so that a change of one of them changes the output of pages that were not touched: reusable blocks and
	 * synced patterns, template parts and navigation menus of block themes, the library of Elementor (saved templates and global widgets) and of Divi, and the definitions of
	 * Advanced Custom Fields (groups, fields, post types, taxonomies, option pages).
	 */
	private const SHARED_TYPES = array( 'wp_block', 'wp_template_part', 'wp_navigation', 'elementor_library', 'et_pb_layout', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' );

	/**
	 * The word that starts the dependency digest: it changes what the digest is made from, so a stored stamp of an earlier build is compared as changed the next time it is looked at.
	 */
	private const STAMP_REVISION = 'render-frame-1';

	/**
	 * The one kept dependency digest and the site frame it was made for (null when none is kept). The frame holds the database object only to be compared with the current one; it is never
	 * part of the digest.
	 *
	 * @var array{frame: array{db: object, blog: int, posts: string, options: string}, stamp: string}|null
	 */
	private static ?array $kept = null;

	/**
	 * Tags of the builders that leave unexpanded when their framework is not running.
	 */
	private const BUILDER_TAGS = '/\[\/?(?:et_pb_|vc_|wpb_|fusion_|elementor-|fl_builder|tcb_|av_)[a-z0-9_\-]*[^\[\]]{0,200}\]/i';

	/**
	 * A shortcode with an attribute (name key="value") that stayed in the text.
	 */
	private const ATTRIBUTED = '/\[\/?[a-z][a-z0-9_\-]{1,38}\s+[a-z][a-z0-9_\-]*=(?:"[^"\]]{0,200}"|\'[^\'\]]{0,200}\')[^\[\]]{0,200}\]/i';

	/**
	 * Creates the source.
	 *
	 * @param Closure                   $mode     Gives the way the text is chosen now (EffectivePolicy::RENDER_RENDERED or RENDER_STORED); asked on every call, so that a change of the policy applies from the next one.
	 * @param array<int, RenderAdapter> $adapters The adapters in the order they are asked; the last one has to claim every post.
	 * @param RenderContext             $context  The scoped state a render runs in.
	 * @param Closure|null              $expired  Gives whether the deadline of the batch has passed (nothing is rendered after it), null for no deadline.
	 *
	 * @phpstan-param Closure(): string $mode
	 * @phpstan-param (Closure(): bool)|null $expired
	 */
	public function __construct(
		private readonly Closure $mode,
		private readonly array $adapters,
		private readonly RenderContext $context = new RenderContext(),
		private readonly ?Closure $expired = null,
	) {
	}

	/**
	 * The way the text is chosen now.
	 */
	public function mode(): string {
		$mode = ( $this->mode )();

		return EffectivePolicy::RENDER_STORED === $mode ? EffectivePolicy::RENDER_STORED : EffectivePolicy::RENDER_RENDERED;
	}

	/**
	 * The HTML an analysis reads for a post, with its provenance.
	 *
	 * @param WP_Post $post The post (a published, public one: the caller has judged that).
	 */
	public function html( WP_Post $post ): RenderOutput {
		$input = (string) $post->post_content;

		// The saved text depends on nothing that is rendered, so its provenance holds no stamp: a changed template or theme does not make it old.
		if ( EffectivePolicy::RENDER_STORED === $this->mode() ) {
			return new RenderOutput( strip_shortcodes( $input ), RenderProvenance::stored( self::VERSION ) );
		}

		$stamp = self::stamp();

		$cut = strlen( $input ) > self::MAX_INPUT;

		if ( $cut ) {
			$input = (string) mb_strcut( $input, 0, self::MAX_INPUT, 'UTF-8' );
		}

		// Without a proven site frame the dependencies of a render cannot be named, so nothing is rendered and no adapter is asked: the saved text is read, as a partial result without a stamp.
		if ( '' === $stamp ) {
			return new RenderOutput( strip_shortcodes( $input ), RenderProvenance::make( 'standard', 1, '', RenderProvenance::COVERAGE_PARTIAL, 'dependency_unavailable', RenderProvenance::SCOPE_NONE, '' ) );
		}

		$adapter = $this->adapter_for( $post );

		if ( null === $adapter ) {
			return new RenderOutput( strip_shortcodes( $input ), RenderProvenance::make( 'standard', 1, '', RenderProvenance::COVERAGE_PARTIAL, 'no_adapter', RenderProvenance::SCOPE_NONE, $stamp ) );
		}

		$refusal = $this->refusal( $adapter, $post, $input );

		if ( null !== $refusal ) {
			return $this->fallback( $adapter, $input, $refusal, $stamp );
		}

		$reason = '';
		$html   = null;

		try {
			$html = $this->context->run( $post, static fn (): ?string => $adapter->render( $post, $input ) );
		} catch ( RenderFailure $failure ) {
			$reason = $failure->reason;
		} catch ( Throwable ) {
			$reason = 'render_error';
		}

		if ( '' !== $reason ) {
			return $this->fallback( $adapter, $input, $reason, $stamp );
		}

		if ( ! is_string( $html ) ) {
			return $this->fallback( $adapter, $input, 'render_declined', $stamp );
		}

		$reasons = array();

		if ( self::unresolved( $html ) > 0 ) {
			$reasons[] = 'unresolved_shortcodes';
		}

		if ( strlen( $html ) > self::MAX_OUTPUT ) {
			$html      = (string) mb_strcut( $html, 0, self::MAX_OUTPUT, 'UTF-8' );
			$reasons[] = 'output_truncated';
		}

		if ( $cut ) {
			$reasons[] = 'input_truncated';
		}

		if ( ! $adapter->verified() ) {
			$reasons[] = 'builder_unverified';
		}

		return new RenderOutput(
			$html,
			RenderProvenance::make(
				$adapter->id(),
				$adapter->version(),
				$adapter->provider(),
				array() === $reasons ? RenderProvenance::COVERAGE_FULL : RenderProvenance::COVERAGE_PARTIAL,
				$reasons[0] ?? '',
				RenderProvenance::SCOPE_VISITOR,
				$stamp
			)
		);
	}

	/**
	 * The first adapter that claims the post; an adapter that throws when asked does not claim it.
	 *
	 * @param WP_Post $post The post.
	 */
	private function adapter_for( WP_Post $post ): ?RenderAdapter {
		foreach ( $this->adapters as $adapter ) {
			try {
				if ( $adapter->claims( $post ) ) {
					return $adapter;
				}
			} catch ( Throwable ) {
				continue;
			}
		}

		return null;
	}

	/**
	 * Why nothing is rendered, or null when a render may start: the adapter cannot render here, the content is too complex, or the deadline has passed.
	 *
	 * @param RenderAdapter $adapter The adapter that claims the post.
	 * @param WP_Post       $post    The post.
	 * @param string        $input   The bounded content.
	 */
	private function refusal( RenderAdapter $adapter, WP_Post $post, string $input ): ?string {
		try {
			$why = $adapter->unavailable( $post, $input );
		} catch ( Throwable ) {
			return 'adapter_error';
		}

		if ( null !== $why ) {
			return 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $why ) ? $why : 'adapter_unavailable';
		}

		if ( substr_count( $input, '<!-- wp:' ) > self::MAX_BLOCKS ) {
			return 'too_many_blocks';
		}

		if ( substr_count( $input, '[' ) > self::MAX_BRACKETS ) {
			return 'too_many_shortcodes';
		}

		return null !== $this->expired && true === ( $this->expired )() ? 'deadline_reached' : null;
	}

	/**
	 * The saved text with its shortcodes removed, as a partial result of the adapter that should have rendered the post, with the reason.
	 *
	 * @param RenderAdapter $adapter The adapter that claims the post.
	 * @param string        $input   The bounded content.
	 * @param string        $reason  Why it is partial.
	 * @param string        $stamp   The dependency stamp.
	 */
	private function fallback( RenderAdapter $adapter, string $input, string $reason, string $stamp ): RenderOutput {
		return new RenderOutput(
			strip_shortcodes( $input ),
			RenderProvenance::make( $adapter->id(), $adapter->version(), $adapter->provider(), RenderProvenance::COVERAGE_PARTIAL, $reason, RenderProvenance::SCOPE_NONE, $stamp )
		);
	}

	/**
	 * How many tags of a builder, or shortcodes with attributes, stayed unexpanded in a text.
	 *
	 * @param string $html The rendered HTML.
	 */
	private static function unresolved( string $html ): int {
		$builder    = preg_match_all( self::BUILDER_TAGS, $html );
		$attributed = preg_match_all( self::ATTRIBUTED, $html );

		return ( false === $builder ? 0 : $builder ) + ( false === $attributed ? 0 : $attributed );
	}

	/**
	 * The stamp of the dependencies of a render as they are NOW (see stamp()): what a stored result of a rendered text is compared with to tell that something it depended on has
	 * changed since (a lazy check at the time somebody looks, never a scan of the pages that use a template). An empty string says that the dependencies cannot be named now (see stamp()).
	 */
	public static function dependency_stamp(): string {
		return self::stamp();
	}

	/**
	 * A short digest of what a render depends on that can be known without scanning the site: the site (blog ID, posts table, options table), the WordPress version, the theme, the set
	 * of active plugins and the shared items that pages use (SHARED_TYPES: how many there are of each type and when the latest changed, from one grouped read of the posts table, no
	 * content). The digest is the same for the same site and the same facts in every process and holds nothing of the process (no object ID, no connection data).
	 *
	 * It is kept for ONE site frame at a time: the database object, the blog ID and the two table names that are current when it is asked. While the frame is the same it is read once;
	 * a frame that has changed drops the kept digest BEFORE anything is read and reads again (so A, then B, then A reads A a second time; there is never a list of sites). The frame
	 * is taken before the reads and compared again after them: when it is unknown, has moved, or a read threw or could not be read, the answer is an empty string, which is never kept.
	 * The digest of a build before this one was made from other parts (the revision word and the site are new), so a stored stamp of it is compared as changed the next time it is looked at; the stored result itself is read as it was.
	 *
	 * What it does NOT see, and is not claimed: a change that leaves the count and the latest modification time of a type as they were (the time is the one WordPress writes on every
	 * save, so only a write that bypasses it), definitions kept in files (ACF local JSON), the values that fields and options hold (ACF values of a page or of an option page, a
	 * menu, a widget area, a site option or a customizer setting), and what a theme file prints. A change of any shared item makes the results of ALL rendered pages old (there are no
	 * per page dependencies), which is more than strictly needed and never less.
	 */
	private static function stamp(): string {
		$frame = self::frame();

		if ( null === $frame ) {
			self::$kept = null;

			return '';
		}

		if ( null !== self::$kept && self::same_frame( self::$kept['frame'], $frame ) ) {
			return self::$kept['stamp'];
		}

		// The frame is not the one the kept digest was made for: it is dropped before anything is read, so that a read that fails leaves nothing of another site behind.
		self::$kept = null;

		try {
			$stamp = self::collect( $frame );
		} catch ( Throwable ) {
			return '';
		}

		$after = self::frame();

		if ( '' === $stamp || null === $after || ! self::same_frame( $frame, $after ) ) {
			return '';
		}

		self::$kept = array(
			'frame' => $frame,
			'stamp' => $stamp,
		);

		return $stamp;
	}

	/**
	 * The site frame that is current now, or null when it cannot be proven: there is no database object, the blog ID is not a positive integer, or the posts or the options table
	 * name is not a plain table name (letters, digits and underscores, as WordPress allows a prefix). Nothing of the connection is read.
	 *
	 * @return array{db: object, blog: int, posts: string, options: string}|null
	 */
	private static function frame(): ?array {
		global $wpdb;

		try {
			if ( ! $wpdb instanceof wpdb ) {
				return null;
			}

			// The order of the observations is the one this frame always had: both names asked for presence (the first absent one ends it), then the current blog, then the two names read. The stubs
			// declare the names as strings, but the live object may not have them (the plain-name proof below judges what was found).
			if ( ! self::present( $wpdb, 'posts' ) || ! self::present( $wpdb, 'options' ) ) {
				return null;
			}

			$blog    = get_current_blog_id();
			$posts   = self::value( $wpdb, 'posts' );
			$options = self::value( $wpdb, 'options' );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_int( $blog ) || $blog < 1 || ! is_string( $posts ) || ! is_string( $options ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $posts ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $options ) ) {
			return null;
		}

		return array(
			'db'      => $wpdb,
			'blog'    => $blog,
			'posts'   => $posts,
			'options' => $options,
		);
	}

	/**
	 * Whether two frames are exactly the same: the same database object (not an equal one), the same blog and the same two tables.
	 *
	 * @param array{db: object, blog: int, posts: string, options: string} $first  A frame.
	 * @param array{db: object, blog: int, posts: string, options: string} $second Another frame.
	 */
	private static function same_frame( array $first, array $second ): bool {
		return $first['db'] === $second['db'] && $first['blog'] === $second['blog'] && $first['posts'] === $second['posts'] && $first['options'] === $second['options'];
	}

	/**
	 * Reads the dependencies and makes the digest for a frame: empty when the shared items could not be read.
	 *
	 * @param array{db: object, blog: int, posts: string, options: string} $frame The frame the reads are made in.
	 */
	private static function collect( array $frame ): string {
		$shared = self::shared();

		if ( 'unreadable' === $shared ) {
			return '';
		}

		$plugins = array_values( array_filter( (array) get_option( 'active_plugins', array() ), 'is_string' ) );

		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$plugins = array_map( 'strval', $plugins );

		sort( $plugins, SORT_STRING );

		return substr( sha1( implode( '|', array( self::STAMP_REVISION, $frame['blog'], $frame['posts'], $frame['options'], (string) ( $GLOBALS['wp_version'] ?? '' ), get_stylesheet(), get_template(), implode( ',', $plugins ), $shared ) ) ), 0, 16 );
	}

	/**
	 * What the shared items are now: for each type of SHARED_TYPES that has items, "type:count:latest change". An unreadable answer is a fixed word, so a failed read is never the same
	 * as a read that found nothing changed.
	 */
	private static function shared(): string {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( self::SHARED_TYPES ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One grouped read of how many items of the shared types there are and when the latest changed (no content, at most one row per type); the table is an identifier placeholder and every type a placeholder built from the count.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_type, COUNT(*) AS n, MAX(post_modified_gmt) AS m FROM %i WHERE post_type IN (' . $marks . ") AND post_status <> 'auto-draft' GROUP BY post_type ORDER BY post_type ASC", ...array_merge( array( $wpdb->posts ), self::SHARED_TYPES ) ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return 'unreadable';
		}

		$parts = array();

		foreach ( $rows as $row ) {
			$parts[] = (string) ( $row['post_type'] ?? '' ) . ':' . (string) ( $row['n'] ?? '' ) . ':' . (string) ( $row['m'] ?? '' );
		}

		return implode( ',', $parts );
	}

	/**
	 * Whether the live database object has a property now (isset(): unset and null are absent; the magic __isset of the object is asked). One observation; the declared type of the property is not trusted.
	 *
	 * It writes nothing itself (the magic method of the object is outside code, asked once), so it is not marked impure; the callers use each answer once, in the order of the frame.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function present( wpdb $database, string $name ): bool {
		return isset( $database->$name );
	}

	/**
	 * The value of a property of the live database object, read as it is now (the magic __get of the object is asked once). One observation, never validated here.
	 *
	 * It writes nothing itself, so it is not marked impure; the callers use each answer once, in the order of the frame.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function value( wpdb $database, string $name ): mixed {
		return $database->$name;
	}
}
