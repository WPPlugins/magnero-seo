<?php
/**
 * Bridge between Magnero SEO's head decisions and the output of the Web Stories plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use Closure;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\RobotsTag;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\Presentation\ProjectionService;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;
use WP_Post;

/**
 * Lets the three head modules (metadata, social, schema) decide the head of a Web Story, and nothing else.
 *
 * A story is not rendered through wp_head: the Web Stories plugin prints its head fields from its own action into the story's saved HTML (between two markers, which a story saved before the markers existed
 * may lack), buffers the whole response and sanitizes the DOM, either with its own sanitizer pipeline or, when a sufficient official AMP plugin is active, with the AMP plugin's. The bridge joins exactly those two
 * DOM stages, each at the moment the plugin has just listed its own story sanitizer for this very response:
 *
 *  - "web_stories_amp_sanitizers" (the plugin's own pipeline): when the plugin's story sanitizer is in the list and its bundled base sanitizer class exists, the bridge's LocalSanitizer is added;
 *  - "amp_content_sanitizers" (the AMP plugin's pipeline): the same, with the plugin's story sanitizer for AMP and the global AMP base sanitizer class, and the bridge's AmpSanitizer.
 *
 * Both are the same code (HeadEditor), given one snapshot made from the live state at that moment. Nothing is decided at boot, nothing is cached in a stored place, and the two sanitizer classes are
 * loaded only here, behind class_exists() of their parent, which is asked at this exact late hook and WITH autoload (a vendor that loads its classes lazily has not necessarily loaded the base class yet): with
 * no Web Stories plugin, for a request that is not a story, for a site where another SEO plugin owns the head and when the parent cannot be resolved, their files are never read and no parent is probed. The
 * constructor reads and hooks nothing.
 *
 * Because the plugins may load after this one (plugins load in the order of their paths), register() cannot see the plugin's constant at boot. It hooks ONE callback to "plugins_loaded" (or runs it now when that
 * is over), which looks at one constant; without the plugin that is all it ever does: no filter, no read, no settings, no probe.
 *
 * The snapshot is made from the shared projection, asked exactly as every other output of the product asks it: ProjectionService::by_subject( Subject::singular( ID ), false, false ), the public answer
 * (not a preview), plus the shared resolution of the main query (the same HeadOutput::resolution() every output reads), because the projection withholds the title, the description, the robots and the canonical
 * address while the metadata module is off and the three modules must still agree on noindex, nofollow and the headline; the final wp_robots directives are asked live too. The two reads are bracketed by
 * the native generations of posts, terms and users, and a story that changed in between is withheld. A story that the projection refuses (not published, protected, a site that asks not to be indexed, unsupported, over a bound), a preview and a revision get NO projection: the
 * modules that own their fields only get the restrictions (robots noindex, nofollow) and lose the vendor's fallback social and structured data; no private title, description, image, author or graph is
 * written. A site where another full SEO plugin owns the head gets nothing at all. The vendor's schema array has its author removed (the product writes its own, safe, one) while the schema module owns the
 * story, so the vendor's display name never reaches a response whose DOM stage could not run.
 *
 * The three modules are independent: the snapshot says which of them is on in the CURRENT settings, and the editor touches only the fields of those. The presentation module's switch plays no role.
 *
 * Known limits, stated and not hidden: the two sanitizer pipelines run when the response is finished, so a switch that changes in the same response afterwards is not seen; the real vendor buffering, the
 * AMP plugin's validator (which may remove a tag it does not allow) and the order of the sanitizers of two plugins are not proved by the unit stand-ins; the title is the shared one only for a public story
 * and is written into the DOM, where the vendor's own document title (a core filter the head output already owns) may differ for a revision.
 */
final class Bridge {

	/**
	 * The priority of every hook of the bridge: after the vendors' own callbacks (10), so that their sanitizers are in the list.
	 */
	private const PRIORITY = 20;

	/**
	 * The story sanitizer of the Web Stories plugin's own pipeline: its presence in the list proves the plugin is sanitizing a story with its own pipeline.
	 */
	private const LOCAL_VENDOR = 'Google\\Web_Stories\\AMP\\Story_Sanitizer';

	/**
	 * The story sanitizer of the Web Stories plugin for the AMP plugin's pipeline.
	 */
	private const OFFICIAL_VENDOR = 'Google\\Web_Stories\\AMP\\Integration\\AMP_Story_Sanitizer';

	/**
	 * The base sanitizer that the Web Stories plugin bundles under its own namespace: the parent of LocalSanitizer.
	 */
	private const LOCAL_PARENT = 'Google\\Web_Stories_Dependencies\\AMP_Base_Sanitizer';

	/**
	 * The base sanitizer of the AMP plugin: the parent of AmpSanitizer.
	 */
	private const OFFICIAL_PARENT = 'AMP_Base_Sanitizer';

	/**
	 * Most diagnostics kept.
	 */
	private const MAX_DIAGNOSTICS = 16;

	/**
	 * Most directives of the final robots content that are carried whole.
	 */
	private const MAX_DIRECTIVES = 16;

	/**
	 * Most entries of the raw final robots map that are looked at as a whole: a larger map is only read by the fixed names of the known restrictions.
	 */
	private const MAX_RAW_DIRECTIVES = 64;

	/**
	 * The known restrictions, besides the switches of Directives::FLAGS: the three the shared Robots logic decides on and the four limits and moments. Every one of them is read by its fixed name.
	 */
	private const KNOWN_RESTRICTIONS = array( 'noindex', 'nofollow', 'none', 'max-snippet', 'max-video-preview', 'max-image-preview', 'unavailable_after' );

	/**
	 * The diagnostic of a final robots map that is over a bound (more than MAX_RAW_DIRECTIVES raw entries, or more than MAX_DIRECTIVES valid ones): only the known restrictions are carried.
	 */
	public const ROBOTS_OVER_BOUND = 'robots_directives_over_bound';

	/**
	 * The diagnostic of a sanitizer pipeline whose base class is not there: nothing is loaded and nothing is added.
	 */
	public const PARENT_MISSING = 'parent_missing';

	/**
	 * The diagnostic of a snapshot that could not be made.
	 */
	public const SNAPSHOT_FAILED = 'snapshot_failed';

	/**
	 * Whether register() already did its work.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether the filters were hooked.
	 *
	 * @var bool
	 */
	private bool $attached = false;

	/**
	 * The fixed codes of what the bridge declined to do, at most MAX_DIAGNOSTICS.
	 *
	 * @var list<string>
	 */
	private array $diagnostics = array();

	/**
	 * Creates the bridge. Nothing is read or hooked.
	 *
	 * @param SettingsRepository $settings   The settings repository, read again by every callback.
	 * @param HeadOutput         $head       The shared head output, whose resolution of the main query is the one decision of noindex, nofollow, headline and description that no module switch changes.
	 * @param ProjectionService  $projection The shared projection of a page (PresentationComposition::projection()).
	 * @param Closure|null       $author     The reader of the safe public display name of an author by user ID (a seam for tests); null for the product's own ObjectFacts::public_author_name().
	 *
	 * @phpstan-param (Closure(int): string)|null $author
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HeadOutput $head,
		private readonly ProjectionService $projection,
		private readonly ?Closure $author = null,
	) {
	}

	/**
	 * Decides when to look for the Web Stories plugin: now when "plugins_loaded" is over, at "plugins_loaded" otherwise. Calling it again changes nothing.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( did_action( 'plugins_loaded' ) > 0 ) {
			$this->attach();

			return;
		}

		add_action( 'plugins_loaded', array( $this, 'attach' ), self::PRIORITY );
	}

	/**
	 * Hooks the three filters, only when the Web Stories plugin defines its version constant. Without it nothing is hooked, read or probed.
	 */
	public function attach(): void {
		if ( $this->attached || ! defined( 'WEBSTORIES_VERSION' ) ) {
			return;
		}

		$this->attached = true;

		add_filter( 'web_stories_amp_sanitizers', array( $this, 'local_sanitizers' ), self::PRIORITY );
		add_filter( 'amp_content_sanitizers', array( $this, 'official_sanitizers' ), self::PRIORITY );
		add_filter( 'web_stories_story_schema_metadata', array( $this, 'schema_metadata' ), self::PRIORITY, 2 );
	}

	/**
	 * Adds the bridge's sanitizer to the Web Stories plugin's own pipeline, when that pipeline is sanitizing a story of this request.
	 *
	 * @param mixed $sanitizers The list of the plugin: class name => arguments.
	 */
	public function local_sanitizers( mixed $sanitizers ): mixed {
		return $this->add( $sanitizers, self::LOCAL_VENDOR, self::LOCAL_PARENT, LocalSanitizer::class );
	}

	/**
	 * Adds the bridge's sanitizer to the AMP plugin's pipeline, when the Web Stories plugin has handed it a story of this request.
	 *
	 * @param mixed $sanitizers The list of the AMP plugin: class name => arguments.
	 */
	public function official_sanitizers( mixed $sanitizers ): mixed {
		return $this->add( $sanitizers, self::OFFICIAL_VENDOR, self::OFFICIAL_PARENT, AmpSanitizer::class );
	}

	/**
	 * Takes the author out of the vendor's structured data while the schema module owns the story: the product writes its own, safe author into the one graph it owns, and the vendor's display name is
	 * never an e-mail address or a private name that a response could carry when the DOM stage did not run.
	 *
	 * @param mixed $metadata The vendor's structured data array.
	 * @param mixed $post     The post the vendor built it for.
	 */
	public function schema_metadata( mixed $metadata, mixed $post = null ): mixed {
		if ( ! is_array( $metadata ) || ! isset( $metadata['author'] ) || ! $post instanceof WP_Post ) {
			return $metadata;
		}

		try {
			$story = Request::story();

			if ( null === $story || (int) $story->ID !== (int) $post->ID || $this->projection->provider_active() || ! $this->settings->get()->schema_enabled() ) {
				return $metadata;
			}
		} catch ( Throwable ) {
			return $metadata;
		}

		unset( $metadata['author'] );

		return $metadata;
	}

	/**
	 * The snapshot of this request, made from the live state: null when this is not a story request, when no module is on, when another full SEO plugin owns the head, or on any failure.
	 */
	public function snapshot(): ?Snapshot {
		try {
			$story = Request::story();

			if ( null === $story || $this->projection->provider_active() ) {
				return null;
			}

			$settings = $this->settings->get();
			$metadata = $settings->metadata_enabled();
			$social   = $settings->social_enabled();
			$schema   = $settings->schema_enabled();

			if ( ! $metadata && ! $social && ! $schema ) {
				return null;
			}

			$mode = Request::mode( $story );

			if ( Request::MODE_PUBLIC !== $mode ) {
				return Snapshot::withheld( Request::MODE_REVISION === $mode ? Snapshot::REVISION : Snapshot::PREVIEW, $metadata, $social, $schema );
			}

			// The shared decision and the projection are two reads of one stored story within this response: the generations of posts, terms and users are compared around them, and a story that changed
			// in between (another request wrote it, or this one did) is not described from half of each.
			$generation = self::generation();
			$subject    = Subject::singular( (int) $story->ID );
			$answer     = null === $subject ? null : $this->projection->by_subject( $subject, false, false );

			if ( null !== $answer && Reason::PROVIDER_ACTIVE === $answer->reason ) {
				// Another full SEO plugin took the head between the two questions: nothing is touched.
				return null;
			}

			// The one decision of noindex, nofollow, headline and description that no module switch changes (the projection withholds them while the metadata module is off): the resolution of the main
			// query, which is this story (Request::story() proved the queried object and the loop's post are one story, and the projection was asked for that very ID).
			$decision = null === $answer || null === $answer->projection ? null : $this->head->resolution();

			if ( null === $answer || null === $answer->projection || null === $decision || self::generation() !== $generation ) {
				return Snapshot::withheld( Snapshot::RESTRICTED, $metadata, $social, $schema );
			}

			return Snapshot::from_projection(
				$answer->projection,
				$decision,
				$this->final_robots(),
				$metadata,
				$social,
				$schema,
				(string) get_permalink( $story ),
				$schema ? $this->author_name( (int) $story->post_author ) : ''
			);
		} catch ( Throwable ) {
			$this->note( self::SNAPSHOT_FAILED );

			return null;
		}
	}

	/**
	 * The safe public display name of an author: never the e-mail address, empty when the name is not public.
	 *
	 * @param int $user_id The user ID.
	 */
	private function author_name( int $user_id ): string {
		return null === $this->author ? ObjectFacts::public_author_name( $user_id ) : ( $this->author )( $user_id );
	}

	/**
	 * The final wp_robots directives, asked live (every callback, whatever its priority, and whether or not the metadata module is on): whether they say noindex and nofollow, and their content as the
	 * shared RobotsTag closes it (plain lower case names and plain values only; an object, a name or a value of any other shape is not carried). The content is bounded: a map of more than
	 * MAX_RAW_DIRECTIVES raw entries, or one with more than MAX_DIRECTIVES valid directives, carries only the known restrictions (noindex, nofollow, none, the Directives::FLAGS, max-snippet,
	 * max-video-preview, max-image-preview, unavailable_after), each by its fixed name and with the value RobotsTag closes, which are the ones a legacy document without a robots tag must not lose.
	 * Both overflows note ROBOTS_OVER_BOUND; an unknown extension beyond the bound is not carried, and that is reported, not hidden.
	 *
	 * @return array{noindex: bool, nofollow: bool, content: string}
	 */
	private function final_robots(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; applying it again is intended and the name must not be prefixed.
		$final = apply_filters( 'wp_robots', array() );

		if ( ! is_array( $final ) ) {
			return array(
				'noindex'  => false,
				'nofollow' => false,
				'content'  => '',
			);
		}

		if ( count( $final ) > self::MAX_RAW_DIRECTIVES ) {
			// The whole map is neither closed nor copied: only the fixed names are read.
			$closed = self::known( $final );

			$this->note( self::ROBOTS_OVER_BOUND );
		} else {
			$closed = RobotsTag::closed( $final );

			if ( count( $closed ) > self::MAX_DIRECTIVES ) {
				$closed = self::known( $closed );

				$this->note( self::ROBOTS_OVER_BOUND );
			}
		}

		return array(
			'noindex'  => Robots::is_noindex( $final ),
			'nofollow' => Robots::is_nofollow( $final ),
			'content'  => RobotsTag::content( $closed ),
		);
	}

	/**
	 * The known restrictions of a directive map, each read by its fixed name (at most eleven reads, however large the map is) and closed by the shared RobotsTag: a value that is not a plain text or
	 * true is not carried.
	 *
	 * @param array<array-key, mixed> $map The raw or the closed directive map.
	 * @return array<string, string|true>
	 */
	private static function known( array $map ): array {
		$known = array();

		foreach ( array_merge( self::KNOWN_RESTRICTIONS, Directives::FLAGS ) as $name ) {
			if ( array_key_exists( $name, $map ) ) {
				$known += RobotsTag::closed( array( $name => $map[ $name ] ) );
			}
		}

		return $known;
	}

	/**
	 * The native generations a snapshot is current for: the blog and the "last changed" of posts, terms and users (WordPress moves one on every post, term, user and meta write).
	 */
	private static function generation(): string {
		return implode( '|', array( get_current_blog_id(), wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ), wp_cache_get_last_changed( 'users' ) ) );
	}

	/**
	 * The fixed codes of what the bridge declined to do.
	 *
	 * @return list<string>
	 */
	public function diagnostics(): array {
		return $this->diagnostics;
	}

	/**
	 * Adds a sanitizer of the bridge to a vendor's list, once the vendor's own story sanitizer is in it and the parent class of ours exists.
	 *
	 * @param mixed  $sanitizers The list: class name => arguments.
	 * @param string $vendor     The vendor's story sanitizer that proves a story is being sanitized.
	 * @param string $parent     The parent class of ours, which must exist already (it is never autoloaded or asked for by name elsewhere).
	 * @param string $own        The bridge's sanitizer class.
	 */
	private function add( mixed $sanitizers, string $vendor, string $parent, string $own ): mixed {
		if ( ! is_array( $sanitizers ) || ! isset( $sanitizers[ $vendor ] ) ) {
			return $sanitizers;
		}

		$snapshot = $this->snapshot();

		if ( null === $snapshot ) {
			return $sanitizers;
		}

		// This is the late, exact hook: the vendor has just listed its own story sanitizer for this very response, so the parent class is the vendor's to resolve. It is asked WITH autoload, because a
		// vendor that loads its classes lazily (its own autoloader) has not necessarily loaded the base class yet, and it is only asked here, never at boot and never for a request that is not a story.
		// A parent that even the vendor's autoloader cannot give means the child is never loaded: a child of a missing class would be a fatal error.
		if ( ! class_exists( $parent ) ) {
			$this->note( self::PARENT_MISSING );

			return $sanitizers;
		}

		if ( ! class_exists( $own ) ) {
			$this->note( self::PARENT_MISSING );

			return $sanitizers;
		}

		$sanitizers[ $own ] = array( 'magnero_snapshot' => $snapshot );

		return $sanitizers;
	}

	/**
	 * Keeps a fixed code, without repeats and within the bound.
	 *
	 * @param string $code The code.
	 */
	private function note( string $code ): void {
		if ( count( $this->diagnostics ) < self::MAX_DIAGNOSTICS && ! in_array( $code, $this->diagnostics, true ) ) {
			$this->diagnostics[] = $code;
		}
	}
}
