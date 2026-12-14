<?php
/**
 * The public bridge between the news and video sitemaps and the generic sitemap index and robots.txt.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\NewsConfig;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Domain\SpecialSitemaps\Route;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Services;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Sources;
use RuntimeException;
use Throwable;
use WP_Rewrite;

/**
 * Tells the generic sitemap index and the robots.txt which news and video addresses are really there, with the PUBLIC contract of the special outputs and nothing else: the stored configuration
 * (is a family on and complete), the facts of the site that the files themselves ask (the site is public and no other full SEO plugin owns the front end) and the very sources the files are
 * built from (NewsSource::collect(), VideoSource::files(), the same bounds, the same indexing policy for every post). It never asks the management service: Management::status() is for administrators
 * and this bridge neither calls it nor acts as an administrator, so what it says can be said to anybody who asks for the sitemap or the robots.txt. It starts nothing: no publication, no scan
 * outside the bounded read a file of the family makes itself, no cron event, no request to any server, no write; reading the status of the files in the admin screen is a different path.
 *
 * What it says, for a site on which the family is on and complete:
 *
 *  - files(): the number of files of the news sitemap (the same count the index of the news files uses: 1,000 articles a file, at most 10 files; none when the index would be a 404 "no news" or a
 *    503 because a scan limit or the capacity ended the count) and of the video sitemap (the same count the index of the video files uses: at most 100 files, none when there is no page with a
 *    video or the pages would need more files than a family may have). A family whose count cannot be told (the database failed, a source broke its contract) is left out: an address that its
 *    own index would answer with a 503 is not announced.
 *  - locations(): the addresses. For the generic sitemap index (LOCATIONS_FILES) the ADDRESSES OF THE FILES, news file 1 to N and video file 1 to M, and never the address of a special index:
 *    the sitemap protocol does not allow an index inside an index, and the files are exactly the entries the special indexes name. For the robots.txt (LOCATIONS_INDEXES) the addresses of the
 *    special INDEXES of the families that have files, news first and video second. The podcast feed is an RSS feed and is never named as a sitemap, by either.
 *
 * robots.txt: register() hooks the one filter that writes the special lines. The line of the generic index is written by the generic sitemap output and these lines only by this one, so the lines
 * are written by exactly one hook each, whether the generic sitemap module is on or off. The lines follow the choice that already exists for them (sitemap_robots_line of the settings: "name the
 * sitemap in robots.txt"), only the lines that are not already in the text are added, in one block at the end, and nothing of the text, a foreign Sitemap line included, is changed or removed. A
 * robots.txt file that exists in the site folder is served by the web server and WordPress is not asked, so no line is added to it. While the module is off nothing is hooked, so nothing is added.
 *
 * Cost: the answers are made from the same bounded reads a file of the family makes (the news window is scanned at most as far as its limit, the video count is one grouped statement) and are kept
 * for the request only, never between requests, because the age-out of an article and every change of a post can change them. A generic index or a robots.txt on a site where a family is on asks
 * for them once per request.
 *
 * The routed operation (the optional last two constructor arguments, an OperationGuard and a guarded activity closure, and locations_routed() / robots_txt_routed()). Those two entries run the very same locations() and
 * robots_txt() through a fresh scoped instance that carries an OperationGuard whose closure is sealed (once it gave anything but the literal true, or threw, the operation stays refused). With a guard every explicit
 * boundary is a proof of the guard, before and after it: the clock, the settings, the stored configuration, whether the files are served (the guarded activity closure fences the privacy of the site and the inspector
 * separately; a legacy closure is one opaque call), the lazy handle of the services, the facts of the build, every call of a source (the sources of a guarded instance are the guarded copies of Sources::with_guard()),
 * the home address and the permalink form. The stored configuration and whether the files are served are asked BEFORE the request memo is looked at, so what an earlier answer told can never stand in for the
 * current privacy or configuration; the memo of a guarded instance is also keyed by the families that were ready, and a scoped instance starts from a copy of the memo of the original and hands its memo back only after
 * a proof that came after its last explicit call (a refused or foreign operation hands back nothing and leaves the memo as it was). A refusal gives exactly what was given in (robots_txt_routed()) or an empty list
 * (locations_routed()), whatever an existing catch of a source failure did with it. The guarded public methods have their own latch, set before anything is asked: a reentry is a fixed RuntimeException and calls nothing,
 * and the two routed entries have latches of their own that answer neutrally. Without a guard (the constructors of today) nothing of this exists and every path, the memo included, is what it was. What happens inside
 * one external call (a source, a driver, a hook) and an away-and-back switch that nobody can observe are not seen, and nothing is rolled back.
 */
final class SpecialDiscovery {

	/**
	 * Asks for the addresses of the files, for the generic sitemap index.
	 */
	public const LOCATIONS_FILES = 'files';

	/**
	 * Asks for the addresses of the special indexes, for the robots.txt.
	 */
	public const LOCATIONS_INDEXES = 'indexes';

	/**
	 * The most keys the memo of a guarded instance takes (an address of the site comes in two forms and three readiness shapes, so this is far more than a request needs).
	 */
	private const MEMO_MAX = 16;

	/**
	 * The fixed text of a call of a guarded public method from inside itself.
	 */
	private const REENTERED = 'The special sitemap discovery was entered again.';

	/**
	 * Whether the robots.txt filter was hooked.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * What was told in this request, by home address and form of the addresses.
	 *
	 * @var array<string, array{news: int, video: int}>
	 */
	private array $told = array();

	/**
	 * Whether locations_routed() is running (its own latch).
	 *
	 * @var bool
	 */
	private bool $locating = false;

	/**
	 * Whether robots_txt_routed() is running (its own latch).
	 *
	 * @var bool
	 */
	private bool $listing = false;

	/**
	 * The guarded public methods that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * Creates the bridge. Nothing is read, hooked or built here.
	 *
	 * @param ConfigStore         $config         The stored configuration (read from the options cache, which is the one read of a boot).
	 * @param Lazy                $services       The handle of the special services, built only when the sources are needed.
	 * @param SettingsRepository  $settings       The site settings (the choice of the Sitemap line of robots.txt).
	 * @param Closure             $active         Returns whether the files are served on this site: the site is public and no other full SEO plugin owns the front end.
	 * @param Closure             $clock          Returns the moment, Unix seconds UTC.
	 * @param OperationGuard|null $guard          The proof of a routed operation, null for none: then nothing is proved and every path is what it always was. With it, every explicit boundary is proved before and after (see the class).
	 * @param Closure|null        $guarded_active Takes the OperationGuard and returns whether the files are served, asking the privacy of the site and the inspector as two calls of that guard; null for none. A guarded instance uses it when it is there and the legacy closure as one opaque call otherwise; an instance without a guard never uses it.
	 *
	 * @phpstan-param Lazy<Services> $services
	 * @phpstan-param Closure(OperationGuard): mixed|null $guarded_active
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Lazy $services,
		private readonly SettingsRepository $settings,
		private readonly Closure $active,
		private readonly Closure $clock,
		private readonly ?OperationGuard $guard = null,
		private readonly ?Closure $guarded_active = null,
	) {
	}

	/**
	 * Hooks the robots.txt filter. Hooking it again changes nothing.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_filter( 'robots_txt', array( $this, 'robots_txt' ), 100, 2 );
	}

	/**
	 * The robots_txt filter: the text with the Sitemap line of every special index that has files, or exactly the incoming text.
	 *
	 * @param mixed $text        The robots.txt text computed so far.
	 * @param mixed $site_public Whether WordPress considers the site public.
	 */
	public function robots_txt( mixed $text, mixed $site_public = true ): mixed {
		$this->enter( 'robots_txt' );

		try {
			// With a guard the operation is proved before anything is decided and again before any answer, the incoming text included, is handed on. Without one nothing is asked here.
			$this->guard?->check();

			$answer = $this->robots_decided( $text, $site_public );

			$this->guard?->check();

			return $answer;
		} finally {
			$this->leave( 'robots_txt' );
		}
	}

	/**
	 * The decision of robots_txt(), unchanged: the text with the Sitemap line of every special index that has files, or exactly the incoming text.
	 *
	 * @param mixed $text        The robots.txt text computed so far.
	 * @param mixed $site_public Whether WordPress considers the site public.
	 */
	private function robots_decided( mixed $text, mixed $site_public ): mixed {
		if ( ! is_string( $text ) || ! $site_public ) {
			return $text;
		}

		$settings = $this->read( fn () => $this->settings->get() );

		if ( ! $settings->sitemap_robots_line() ) {
			return $text;
		}

		$home   = $this->read( static fn (): string => home_url( '/' ) );
		$pretty = $this->pretty();

		return self::robots_with( $text, $this->locations( self::LOCATIONS_INDEXES, $home, $pretty ) );
	}

	/**
	 * The robots_txt filter inside a routed operation: robots_txt() through a fresh scoped instance that carries an OperationGuard, so the settings, the home address, the permalink form and everything the locations
	 * ask are each a proved call and a context that moves after one stops the next. The answer is the incoming text, exactly, whenever the operation is refused (before the first question, in the middle, after the last
	 * one or by a throw), is reentered from inside itself or fails (any Throwable is caught at this outer entry); the line is added only by an operation that was proved to the end, and the memo of this instance
	 * takes what the operation learned only then. The first thing done is the latch of this entry; it is released when the call returns. The closure is sealed: once it gave anything but the literal true, or threw, the
	 * operation stays refused.
	 *
	 * @param mixed   $text        The robots.txt text computed so far.
	 * @param mixed   $site_public Whether WordPress considers the site public.
	 * @param Closure $allow       Called without arguments at every boundary; it must give the literal true for the operation to go on.
	 */
	public function robots_txt_routed( mixed $text, mixed $site_public, Closure $allow ): mixed {
		if ( $this->listing ) {
			return $text;
		}

		$this->listing = true;

		try {
			if ( ! is_string( $text ) || ! $site_public ) {
				return $text;
			}

			$guard = new OperationGuard( self::sealed( $allow ) );
			$copy  = $this->scoped( $guard );

			// The memo of this instance is copied and used only under a proof that came after the closure was first asked; what the scoped instance learns is handed back only after the last proof below.
			$guard->check();

			$copy->told = $this->told;

			$answer = $copy->robots_txt( $text, $site_public );

			$guard->check();

			$this->told = $copy->told;

			return $answer;
		} catch ( Throwable ) {
			return $text;
		} finally {
			$this->listing = false;
		}
	}

	/**
	 * The robots.txt text with a Sitemap line for every address that no line of the text names exactly yet, in one block at the end. Every line of the text is kept as it is.
	 *
	 * @param string             $text The robots.txt text.
	 * @param array<int, string> $urls The addresses, in the order they are written.
	 *
	 * @phpstan-param list<string> $urls
	 */
	public static function robots_with( string $text, array $urls ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$named = array();

		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( 1 === preg_match( '/\A[ \t]*sitemap[ \t]*:[ \t]*(\S+)[ \t]*\z/i', $line, $found ) ) {
				$named[ $found[1] ] = true;
			}
		}

		$block = '';

		foreach ( $urls as $url ) {
			if ( isset( $named[ $url ] ) ) {
				continue;
			}

			$block .= 'Sitemap: ' . $url . "\n";

			$named[ $url ] = true;
		}

		return '' === $block ? $text : $text . "\n" . $block;
	}

	/**
	 * The addresses of one kind, for the generic sitemap index or for the robots.txt (see the class comment). Empty when nothing is to be announced or the address cannot be made.
	 *
	 * @param string $kind     LOCATIONS_FILES or LOCATIONS_INDEXES; anything else is nothing.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses, false for the flat query form.
	 * @return list<string>
	 */
	public function locations( string $kind, string $home_url, bool $pretty ): array {
		$this->enter( 'locations' );

		try {
			// With a guard the operation is proved before anything is decided and again before any list, an empty one included, is handed on. Without one nothing is asked here.
			$this->guard?->check();

			$urls = $this->located( $kind, $home_url, $pretty );

			$this->guard?->check();

			return $urls;
		} finally {
			$this->leave( 'locations' );
		}
	}

	/**
	 * The decision of locations(), unchanged.
	 *
	 * @param string $kind     LOCATIONS_FILES or LOCATIONS_INDEXES; anything else is nothing.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses, false for the flat query form.
	 * @return list<string>
	 */
	private function located( string $kind, string $home_url, bool $pretty ): array {
		if ( self::LOCATIONS_FILES !== $kind && self::LOCATIONS_INDEXES !== $kind ) {
			return array();
		}

		$counts    = $this->files( $home_url, $pretty );
		$by_family = array(
			Config::FAMILY_NEWS  => $counts['news'],
			Config::FAMILY_VIDEO => $counts['video'],
		);
		$urls      = array();

		try {
			foreach ( $by_family as $family => $files ) {
				if ( self::LOCATIONS_INDEXES === $kind && $files > 0 ) {
					$urls[] = Route::index( $family )->url( $home_url, $pretty );
				}

				for ( $page = 1; self::LOCATIONS_FILES === $kind && $page <= $files; ++$page ) {
					$urls[] = Route::file( $family, $page )->url( $home_url, $pretty );
				}
			}
		} catch ( InvalidArgumentException ) {
			return array();
		}

		return $urls;
	}

	/**
	 * locations() inside a routed operation: the same method through a fresh scoped instance that carries an OperationGuard, so the clock, the settings, the configuration, whether the files are served, the lazy
	 * handle, the facts of the build and every call of a source are each a proved call and a context that moves after one stops the next. The answer is an empty list whenever the operation is refused (before the first
	 * question, in the middle, after the last one or by a throw, whatever an existing catch of a source failure made of it), is reentered from inside itself or fails (any Throwable is caught at this outer entry), and a
	 * kind that is not one of the two is an empty list before anything is asked. The addresses are returned only after the last proof, and the memo of this instance takes what the operation learned only then. The first
	 * thing done is the latch of this entry; it is released when the call returns. The closure is sealed: once it gave anything but the literal true, or threw, the operation stays refused.
	 *
	 * @param string  $kind     LOCATIONS_FILES or LOCATIONS_INDEXES.
	 * @param string  $home_url The absolute home URL.
	 * @param bool    $pretty   True for the path form of the addresses, false for the flat query form.
	 * @param Closure $allow    Called without arguments at every boundary; it must give the literal true for the operation to go on.
	 * @return list<string>
	 */
	public function locations_routed( string $kind, string $home_url, bool $pretty, Closure $allow ): array {
		if ( $this->locating ) {
			return array();
		}

		$this->locating = true;

		try {
			if ( self::LOCATIONS_FILES !== $kind && self::LOCATIONS_INDEXES !== $kind ) {
				return array();
			}

			$guard = new OperationGuard( self::sealed( $allow ) );
			$copy  = $this->scoped( $guard );

			// The memo of this instance is copied and used only under a proof that came after the closure was first asked; what the scoped instance learns is handed back only after the last proof below.
			$guard->check();

			$copy->told = $this->told;

			$urls = $copy->locations( $kind, $home_url, $pretty );

			$guard->check();

			$this->told = $copy->told;

			return $urls;
		} catch ( Throwable ) {
			return array();
		} finally {
			$this->locating = false;
		}
	}

	/**
	 * How many files each family has right now, 0 for a family that is off, incomplete, empty by its own choice or not answerable. Asked once per request for one home address and form.
	 *
	 * Under a guard the stored configuration and whether the files are served are asked first, every time, and only a family that is ready now can be answered from the memo (its key says which ones were); the answer is
	 * handed on after a proof that came after the last explicit call, and an answer of nothing (off, not ready) is never remembered.
	 *
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses.
	 * @return array{news: int, video: int}
	 */
	public function files( string $home_url, bool $pretty ): array {
		$this->enter( 'files' );

		try {
			// With a guard the operation is proved before anything is decided and again before any count is handed on. Without one nothing is asked here.
			$this->guard?->check();

			$counts = null === $this->guard ? $this->counted( $home_url, $pretty ) : $this->files_proved( $home_url, $pretty, $this->guard );

			$this->guard?->check();

			return $counts;
		} finally {
			$this->leave( 'files' );
		}
	}

	/**
	 * The decision of files() without a guard, unchanged: the memo of the request comes first, then the configuration and whether the files are served.
	 *
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses.
	 * @return array{news: int, video: int}
	 */
	private function counted( string $home_url, bool $pretty ): array {
		$key = $home_url . ( $pretty ? '|path' : '|flat' );

		if ( isset( $this->told[ $key ] ) ) {
			return $this->told[ $key ];
		}

		$none   = array(
			'news'  => 0,
			'video' => 0,
		);
		$config = $this->config->cached()['config'];

		// The files themselves are served only while the site is public and the product owns the front end, so nothing is announced otherwise.
		if ( null === $config || ! $config->any_enabled() || true !== ( $this->active )() ) {
			$this->told[ $key ] = $none;

			return $none;
		}

		$news  = $config->family_ready( Config::FAMILY_NEWS );
		$video = $config->family_ready( Config::FAMILY_VIDEO );

		if ( ! $news && ! $video ) {
			$this->told[ $key ] = $none;

			return $none;
		}

		$sources = $this->services->get()->sources;
		$counts  = array(
			'news'  => $news ? $this->news_files( $config, $sources, $home_url ) : 0,
			'video' => $video ? $this->video_files( $config, $sources ) : 0,
		);

		$this->told[ $key ] = $counts;

		return $counts;
	}

	/**
	 * files() under the guard of a routed operation: every explicit call is proved, the configuration and the activity are asked before the memo is looked at, and nothing is remembered or handed on without a proof
	 * after the last call.
	 *
	 * @param string         $home_url The absolute home URL.
	 * @param bool           $pretty   True for the path form of the addresses.
	 * @param OperationGuard $guard    The proof of the operation.
	 * @return array{news: int, video: int}
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function files_proved( string $home_url, bool $pretty, OperationGuard $guard ): array {
		$none   = array(
			'news'  => 0,
			'video' => 0,
		);
		$stored = $guard->run( fn () => $this->config->cached() );
		$config = $stored['config'];

		// The files themselves are served only while the site is public and the product owns the front end, so nothing is announced otherwise. This is asked before any remembered answer is used.
		if ( null === $config || ! $config->any_enabled() || ! $this->proved_active( $guard ) ) {
			return $none;
		}

		$news  = $config->family_ready( Config::FAMILY_NEWS );
		$video = $config->family_ready( Config::FAMILY_VIDEO );

		if ( ! $news && ! $video ) {
			return $none;
		}

		$key = $home_url . ( $pretty ? '|path' : '|flat' ) . ( $news ? '|news' : '' ) . ( $video ? '|video' : '' );

		if ( isset( $this->told[ $key ] ) ) {
			$known = $this->told[ $key ];

			$guard->check();

			return $known;
		}

		$services = $guard->run( fn () => $this->services->get() );
		$sources  = $services->sources->with_guard( $guard );
		$counts   = array(
			'news'  => $news ? $this->news_files( $config, $sources, $home_url ) : 0,
			'video' => $video ? $this->video_files( $config, $sources ) : 0,
		);

		$guard->check();

		if ( count( $this->told ) < self::MEMO_MAX ) {
			$this->told[ $key ] = $counts;
		}

		return $counts;
	}

	/**
	 * Whether the files are served on this site, asked as a proved call of the guard: through the guarded activity closure when there is one (it fences the privacy of the site and the inspector as two calls of the
	 * guard), through the legacy closure as one opaque call otherwise. Only the literal true is yes.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	private function proved_active( OperationGuard $guard ): bool {
		$guarded = $this->guarded_active;

		if ( null !== $guarded ) {
			return true === $guard->run( static fn (): mixed => $guarded( $guard ) );
		}

		return true === $guard->run( fn (): mixed => ( $this->active )() );
	}

	/**
	 * The files of the news sitemap, counted as its index counts them (Output::news_index()). 0 where the index would not answer with a 200.
	 *
	 * @param Config  $config   The configuration.
	 * @param Sources $sources  The sources and the facts of a build (the guarded copy under a guard).
	 * @param string  $home_url The absolute home URL.
	 */
	private function news_files( Config $config, Sources $sources, string $home_url ): int {
		$stop = Limits::NEWS_ENTRIES * Limits::NEWS_MAX_FILES + 1;

		// SourceError and SpecialError are RuntimeExceptions: a source that failed or broke its contract is a family that is not announced (its own index would be a 503). A refusal of the guard is a RuntimeException
		// too, and the operation stays refused after it (the closure is sealed), so what this returns then is never handed on.
		try {
			$now   = (int) $this->read( fn (): mixed => ( $this->clock )() );
			$scope = $this->read( fn () => $sources->scope( $now, $home_url ) );
			$got   = $this->read( fn () => $sources->news->collect( $config->news, $scope, 0, 0, $stop, new Report() ) );
		} catch ( RuntimeException | InvalidArgumentException ) {
			return 0;
		}

		// An index that cannot know how many files there are, or that would have to name more than a family may have, is a 503: it is not announced.
		if ( $got['scan_capped'] || $got['seen'] >= $stop ) {
			return 0;
		}

		$files = (int) ceil( $got['seen'] / Limits::NEWS_ENTRIES );

		if ( 0 === $files ) {
			return NewsConfig::EMPTY_NOT_FOUND === $config->news->when_empty ? 0 : 1;
		}

		return $files;
	}

	/**
	 * The files of the video sitemap, counted as its index counts them (Output::video_index()). 0 where the index would not answer with a 200.
	 *
	 * @param Config  $config  The configuration.
	 * @param Sources $sources The sources and the facts of a build (the guarded copy under a guard).
	 */
	private function video_files( Config $config, Sources $sources ): int {
		try {
			$files = $this->read( fn () => $sources->video->files( $config->video, new Report() ) );
		} catch ( RuntimeException | InvalidArgumentException ) {
			return 0;
		}

		return $files['truncated'] || $files['files'] < 1 ? 0 : $files['files'];
	}

	/**
	 * A fresh instance with the same parts that carries the guard of one routed operation (and an empty memo, which the caller fills under a proof). Nothing is asked here.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	private function scoped( OperationGuard $guard ): self {
		return new self( $this->config, $this->services, $this->settings, $this->active, $this->clock, $guard, $this->guarded_active );
	}

	/**
	 * The question of an operation that stays refused: once the closure of the caller gave anything but the literal true, or threw, every later question is refused without asking it again.
	 *
	 * @param Closure $allow The closure of the caller.
	 */
	private static function sealed( Closure $allow ): Closure {
		$lost = false;

		return static function () use ( $allow, &$lost ): bool {
			if ( $lost ) {
				return false;
			}

			try {
				$lost = true !== $allow();
			} catch ( Throwable ) {
				$lost = true;
			}

			return ! $lost;
		};
	}

	/**
	 * Makes one explicit call: directly without a guard, between its two proofs with one.
	 *
	 * @template T
	 * @param Closure $call The call.
	 * @return T What the call gave.
	 * @throws RuntimeException         With the fixed text of the guard when a proof fails (a SourceError or SpecialError of the call passes through unchanged).
	 * @throws InvalidArgumentException What the call throws when a source refuses a post type or a limit (a programming error); neither the guard nor this method turns it into anything else.
	 *
	 * @phpstan-param Closure(): T $call
	 */
	private function read( Closure $call ): mixed {
		return null === $this->guard ? $call() : $this->guard->run( $call );
	}

	/**
	 * Takes the latch of a guarded public method before anything is asked; without a guard there is no latch. Called outside the try block of the method, so that a refused reentry never releases the latch of the
	 * call it came from.
	 *
	 * @param string $name The method.
	 * @throws RuntimeException With a fixed text when the same method of this instance is already running.
	 */
	private function enter( string $name ): void {
		if ( null === $this->guard ) {
			return;
		}

		if ( isset( $this->busy[ $name ] ) ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->busy[ $name ] = true;
	}

	/**
	 * Releases the latch of a method.
	 *
	 * @param string $name The method.
	 */
	private function leave( string $name ): void {
		unset( $this->busy[ $name ] );
	}

	/**
	 * Whether the site uses pretty permalinks, which decides the form of every address (the form the files themselves use). With a guard it is one proved call.
	 */
	private function pretty(): bool {
		return $this->read(
			static function (): bool {
				global $wp_rewrite;

				return $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks();
			}
		);
	}
}
