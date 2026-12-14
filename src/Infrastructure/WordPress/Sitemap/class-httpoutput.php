<?php
/**
 * Front end sitemap output: the index, the child files of the post types, the taxonomies and the authors, the /sitemap.xml alias and the robots.txt line.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use Generator;
use InvalidArgumentException;
use Iterator;
use IteratorAggregate;
use LogicException;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\CapacityError;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Limits;
use MagneroSEO\Domain\Sitemap\Plan;
use MagneroSEO\Domain\Sitemap\PlanStore;
use MagneroSEO\Domain\Sitemap\RequestContext;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\Sitemap\Stylesheet;
use MagneroSEO\Domain\Sitemap\XmlWriter;
use MagneroSEO\Infrastructure\Sitemap\CachedPlans;
use MagneroSEO\Infrastructure\Sitemap\WindowRenderer;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\Multilingual\RequestHome;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use RuntimeException;
use SplTempFileObject;
use Throwable;
use Traversable;
use WP_Rewrite;

/**
 * Serves the post, taxonomy and author sitemaps over HTTP and names them in robots.txt, only while Magnero SEO owns the sitemap of the site: the
 * sitemap switch is on, the site is public (the "discourage search engines" option of WordPress, the one authority the
 * core sitemaps and robots.txt use as well) and no other full SEO plugin owns the front end (PluginInspector). Otherwise
 * every callback hands its input back unchanged and does nothing else. Constructing the class reads nothing and hooks
 * nothing; the sitemap module calls register() once, only when it is on, and registering again changes nothing.
 *
 * Three callbacks, nothing removed from anyone:
 *  - template_redirect at priority 0, before the core sitemap renderer and the canonical redirect (both priority 10).
 *    A request that is not a valid sitemap address (Route::parse(), on the raw request path and the raw query of
 *    REQUEST_URI, never on the query variables core derived from a rewrite rule) is left alone, so the theme, REST,
 *    admin, ajax, cron and every other URL run exactly as before. A valid address is answered here and the request ends.
 *  - wp_sitemaps_enabled at the highest priority: false only while Magnero SEO owns the sitemap, so core registers none of
 *    its providers and no robots.txt line, and answers an invalid sitemap address with its own 404. When Magnero SEO does not
 *    own it (switch off, private site, another SEO plugin) the incoming value passes through untouched.
 *  - robots_txt at priority 100: one canonical "Sitemap:" line for the index, only when sitemap_robots_line is on, and
 *    never when the text already names that same URL. Every existing line and every foreign Sitemap line stays.
 *
 * The answers, all of them with the no-cache headers (the answer itself is never kept by this class, no generation token is
 * issued, so any token is an unissued one; the only thing that may be kept between requests is the list of windows of a source,
 * and only through the optional PlanStore described below):
 *  - 200 with the XML: the index (CachedPlans, that is PlanBuilder or a kept list, over every source) or one child file (the plan of
 *    the one source of that post type "posts:{type}", taxonomy "taxonomies:{taxonomy}" or of the authors "users", then WindowRenderer for the
 *    window of the page; the same post type and taxonomy name are two different sources), completely built and measured in a bounded spool BEFORE
 *    the first header is sent. Content-Type application/xml; charset=UTF-8; HEAD gets the same headers and no body. No
 *    Content-Length is set here: output compression or buffering can change the bytes on the wire, so a length counted
 *    before them could not be promised (the spool is still measured and checked against the plan or the window).
 *  - 301 for the /sitemap.xml alias, to the canonical index URL of the site (path form or flat query form, as its
 *    permalink structure says); 404 for a token, for the users while the author sitemap is not chosen or the author archives
 *    are noindex (the factory is not called for it), for a post type or taxonomy that is not a source, the users without a
 *    source, a page that does not exist and an index without a single child file; 405 with "Allow: GET, HEAD" for any
 *    other method of a valid address.
 *  - 503 for a SourceError, a CapacityError and any other failure of the build or of the spool (RuntimeException,
 *    InvalidArgumentException): a fixed text and a fixed reason code in the X-Magnero-Seo-Sitemap-Error header, never XML,
 *    never a query, path, trace or any request input. Error and Throwable are not caught: a missing method or a type error
 *    stays the loud failure it is.
 * The URL of every location comes from home_url() through Route; the Host header, siteurl and ABSPATH are never read. With a RequestHome (the optional last constructor argument) the home of a request for a
 * language-prefixed sitemap address is the home of that language, as a ready Polylang names it through its documented functions and only when it is the home of the site's origin and base path followed by the slug
 * (Polylang's own routing sends such an address here, and home_url() is not language aware at this point of the request); it is resolved once per request, after the gates and only for a sitemap-shaped target, and
 * the route, the plans, the kept lists, the alias redirect and every URL of that answer use that one home. A home that cannot be used, the bare root address and robots.txt keep the home of the site. Under the
 * scope of the request the language of the home must be the request language the frame read, or the answer is a 503 with the reason language_mismatch before any list is looked for.
 * With index permalinks (WP_Rewrite::using_index_permalinks()) the explicit front controller prefix "index.php/" is
 * accepted in front of a sitemap path, after the home path ("/index.php/wp-sitemap.xml", "/blog/index.php/..."). It is
 * one known prefix taken off exactly once, never decoded or repaired; without that mode it makes the path invalid. The
 * URLs the answers name stay the canonical home URL ones that core builds (no prefix), and the 301 goes to the same one.
 *
 * The users are one more source of the factory with the key "users" (its entries are an address each, no lastmod, no image):
 * the factory is trusted to give the source of the author archives only while the author sitemap is chosen and the archives
 * are not noindex, and this class does not read a user, a meta value or a post itself; for the users address, and for a
 * source of that key in the index, it also checks those two switches of the settings of the request.
 *
 * The plans (where each child file begins and ends, see Plan) are built by CachedPlans. With a PlanStore (the optional last
 * constructor argument; the bootstrap gives the object cache one) a source that has a kept list of its windows is not walked
 * again, a source without one is walked once and its list is kept, and the index is built from the lists of every source. The
 * keeper forgets what it knows changed; this class adds one safeguard of its own: when a child file is rendered from a KEPT list
 * and the renderer finds that the window is not the planned one (a window_mismatch), or the page the request names is not in the
 * kept list, the keeper is told to forget and the file is planned and rendered again ONCE from a fresh walk, so a stale list can
 * cost a second walk and never a wrong file. A fresh walk that fails is the 503 it always was. Without a PlanStore (null: the
 * unit tests and a site without the sitemap's keeper) every request walks its sources, exactly as before.
 *
 * The optional special callback (the last constructor argument; the bootstrap gives it the public bridge of the news and video sitemaps) adds the addresses of the eligible news and video FILES to
 * the end of the index, after every entry of the plan: the sitemap protocol does not allow an index inside an index, so a special index is never named here, and the podcast feed is no sitemap. The
 * callback is asked only for a valid request of the index, and a callback that gives nothing, or that is not given, leaves the index exactly as it was. The entries are checked as every entry is (a loc
 * that Entry refuses is left out), taken once each in the order given, at most SPECIAL_MAX of them (more is a failure of the build, a 503 with the reason render_failed, never a silent cut), and
 * written with the entries of the plan by the one writer (XmlWriter::write_index()), which measures the REAL combined document against the limits of the index: a combination that does not
 * fit is the CapacityError that every over-limit index is, a 503 with its reason, and never a shorter document that only looks complete. Only the generic index changes: the child files, the
 * plan, the keeper of the windows and robots_txt() are not touched, and the line of the special indexes in robots.txt is written by the bridge itself, by one hook.
 *
 * Not in this class: the HTML sitemap, the keeper itself and its invalidation hooks (see ObjectCachePlans), generation tokens,
 * the stylesheet itself (a static file of the plugin, see StylesheetAddress) and any ping. It writes no option, transient, file, table or cron event and flushes no rewrite rule.
 *
 * The browser stylesheet (the optional closure of with_styles(), not a constructor argument): a finished 200 sitemap of a GET gets one xml-stylesheet processing instruction between its XML declaration and its root element
 * (StylesheetSpool), so a browser shows a page instead of the XML tree. Only when the address of the closure is of the origin of the home URL of the request and Stylesheet accepts it, and only when the
 * result stays within the protocol maximum of bytes; every other answer (HEAD, 301, 404, 405, 503), the status, the headers (the XML content type included), the entries and the plans are untouched, and a
 * document that cannot take the instruction is the very plain XML it was. Without the closure nothing of this exists.
 *
 * With a language service (the optional last argument) one OperationFrame is captured for each answer that reaches a source and is carried to the factory, the
 * sources and the scope of the kept lists (see scope()): two languages never share a kept list, and a language that may not be cached (WPML, no list of
 * languages, no resolved request language, an unstable read) touches no keeper at all. The gates of serve() (the front end, the address, the switch, the site
 * privacy, another SEO plugin) are judged before it, and the route, the method, the token, the alias, the kind and the authors of respond() before the frame is
 * captured, so none of them asks the layer. Without a service nothing of this exists.
 *
 * The decision part is respond() and robots_with(): they use no WordPress function of their own, take every fact as an argument and
 * return the answer as a value, so they are tested without WordPress (respond() asks the language layer only when it was given one, and
 * then only after the gates above). serve(), core_enabled() and robots_txt() only
 * collect the facts of the request and send what respond() decided.
 *
 * The routed operation (the optional last constructor argument, an OperationGuard, and serve_routed()). With a guard every explicit boundary of serve() is a proof of the guard, before and after it: each read of the
 * request and of WordPress (front end, target, settings, privacy, the inspector, home, the resolver of the language home, permalinks, the language frame), the factory and every advance of what it returned, the key and
 * every batch of each source (GuardedSource), the special callback and every call of the keeper (GuardedPlanStore), then the status, each header, each chunk of the body and the end of the request. A proof that fails stops
 * the NEXT explicit call with the fixed RuntimeException of the guard (serve_routed() catches it) and the request is never ended after it; nothing is rolled back, so what a status, a header or an output handler already did stays done (a partial delivery is a limit of this class, not a
 * state it can undo), and what happens inside one call is not seen. The decisions are the very ones of respond(): serve_routed() runs the same serve() through a fresh scoped instance that carries the guard, and
 * without a guard (the constructors of today) nothing of this exists and every path is what it was.
 */
final class HttpOutput {

	/**
	 * The methods of a sitemap address, as the Allow header of a 405 names them.
	 */
	public const ALLOW = 'GET, HEAD';

	/**
	 * The one reason code of a failure that is neither a SourceError nor a CapacityError.
	 */
	public const RENDER_FAILED = 'render_failed';

	/**
	 * The reason code of an answer that is refused because the language of the address (the home of its language) and the language the content layer read for the request are not the same language.
	 */
	public const LANGUAGE_MISMATCH = 'language_mismatch';

	/**
	 * Header of a 503: the fixed reason code of the failure.
	 */
	public const ERROR_HEADER = 'X-Magnero-Seo-Sitemap-Error';

	/**
	 * Asks the special callback for the addresses of the files that the index names (the only thing it is asked for here).
	 */
	public const SPECIAL_FILES = 'files';

	/**
	 * The most special entries the index takes: ten news files and one hundred video files (the most a family may have), with room. More is a failure of the build, never a silent cut.
	 */
	private const SPECIAL_MAX = 128;

	/**
	 * Rows a source is asked to scan in one call (the most the post source takes).
	 */
	private const BATCH = 500;

	/**
	 * Longest raw query string that is read at all; a sitemap address has a few dozen bytes of query.
	 */
	private const MAX_QUERY_BYTES = 1024;

	/**
	 * Bytes of a guarded body that are read from the spool and printed at a time.
	 */
	private const CHUNK_BYTES = 8192;

	/**
	 * The fixed text of a guarded body that cannot be read back from its spool completely.
	 */
	private const STREAM_FAILED = 'The sitemap could not be read back from its temporary stream.';

	/**
	 * The query variables a sitemap address may carry; every other one is ignored.
	 */
	private const QUERY_KEYS = array( 'sitemap', 'sitemap-subtype', 'paged', Route::TOKEN_QUERY_VAR );

	/**
	 * The no-cache headers of every answer, the ones WordPress sends for nocache_headers().
	 */
	private const NO_CACHE = array(
		'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
		'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
		'Pragma'        => 'no-cache',
	);

	/**
	 * The keeper the plans are kept through: the one that was given, or that one inside the guard of the operation.
	 *
	 * @var PlanStore|null
	 */
	private readonly ?PlanStore $keeper;

	/**
	 * Gives the address of the browser stylesheet (a string), null for none (see with_styles()).
	 *
	 * @var Closure|null
	 */
	private ?Closure $styles = null;

	/**
	 * Whether serve_routed() is running, so that a callback it reaches that routes the request again cannot start a second operation.
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * Whether core_enabled_routed() is running (its own latch: the callbacks of one site may nest).
	 *
	 * @var bool
	 */
	private bool $enabling = false;

	/**
	 * Whether robots_txt_routed() is running (its own latch: the callbacks of one site may nest).
	 *
	 * @var bool
	 */
	private bool $listing = false;

	/**
	 * Creates the output. Nothing is read, hooked or called here, and the source factory is not called.
	 *
	 * @param SettingsRepository   $settings  Settings repository.
	 * @param PluginInspector      $inspector Detector of other SEO plugins.
	 * @param Closure              $factory   Called with the Settings of the request, only for a valid address that this output serves: gives the sources (iterable of Source) of the post types, the taxonomies and the authors, in a stable order. With a language service it is called with the Settings and the OperationFrame of the answer (a closure that takes one argument ignores the second); without one, with the Settings only, as always.
	 * @param Closure|null         $finish    Ends the request after an answer was sent; null for the real exit. A verification passes a closure that returns.
	 * @param PlanStore|null       $plans     The keeper of the windows of the sources, null for none (every request walks its sources).
	 * @param Closure|null         $special   Called with SPECIAL_FILES, the absolute home URL and whether the addresses have the path form, only for a valid request of the index: gives the addresses (a list of text) of the eligible news and video files that the index names after its own entries; null for none.
	 * @param LanguageService|null $language  The multilingual layer, null for none: then nothing is asked of it and the answer, the sources and the kept lists are exactly what they always were. With it, one OperationFrame is captured for each answer that reaches a source (after the address, the method, the token, the alias, the kind and the authors gates), the same frame is given to the factory and decides the scope of the kept lists.
	 * @param RequestHome|null     $homes     The resolver of the home URL a request lives under, null for none: then every address is read against, and every URL is built from, the home of the site (WordPress' home_url( '/' )), exactly as before. With it, serve() resolves the home once per request, only for a sitemap-shaped target of an owned request (after the gates above), and uses that one home for the route, the plans, the kept lists, the alias redirect and every URL of the answer (see RequestHome).
	 * @param OperationGuard|null  $guard     The proof of a routed operation, null for none: then nothing is proved and every path is what it always was. With it, every explicit boundary of serve() is proved before and after (see the class), the plans are kept through a GuardedPlanStore and the sources are read through GuardedSource objects.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
		private readonly Closure $factory,
		private readonly ?Closure $finish = null,
		private readonly ?PlanStore $plans = null,
		private readonly ?Closure $special = null,
		private readonly ?LanguageService $language = null,
		private readonly ?RequestHome $homes = null,
		private readonly ?OperationGuard $guard = null,
	) {
		$this->keeper = null === $plans || null === $guard ? $plans : new GuardedPlanStore( $plans, $guard );
	}

	/**
	 * Hooks the three callbacks. Hooking them again changes nothing.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
		add_filter( 'wp_sitemaps_enabled', array( $this, 'core_enabled' ), PHP_INT_MAX );
		add_filter( 'robots_txt', array( $this, 'robots_txt' ), 100, 2 );
	}

	/**
	 * Answers a valid sitemap address and ends the request, or does nothing at all. The cheapest checks come first: a
	 * request that is not a front end page view, or whose target does not even contain the word "sitemap", never reads a
	 * setting.
	 */
	public function serve(): void {
		if ( ! $this->is_front_request() ) {
			return;
		}

		$request = $this->read( static fn(): ?array => self::request() );

		if ( null === $request || ! str_contains( $request['uri'], 'sitemap' ) ) {
			return;
		}

		$settings = $this->read( fn(): Settings => $this->settings->get() );

		if ( ! $this->owns( $settings ) ) {
			return;
		}

		// One home for the whole request, resolved once and only now (the gates above ask nothing): the route, the plans, the kept lists, the alias redirect and every URL of the answer use it.
		$root     = $this->read( static fn(): string => home_url( '/' ) );
		$context  = $this->context( $request['uri'], $root );
		$pretty   = $this->pretty();
		$index    = $this->index_mode();
		$response = $this->decide( $request['method'], $request['uri'], $context->home, $pretty, $settings, $index, $context->slug );

		if ( null === $response ) {
			return;
		}

		$this->send( $response );
		$this->end();
	}

	/**
	 * Whether the request could be a sitemap request at all, from the ambient facts of the request only: a front end page view (not admin, ajax, cron, REST or XML-RPC) whose target contains the word "sitemap". It
	 * reads no setting, makes no source, plan, provider or language call and decides nothing about ownership: it is the cheap first question of a caller that routes the request to a site before it knows which one.
	 */
	public static function routable_request(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}

		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}

		$request = self::request();

		return null !== $request && str_contains( $request['uri'], 'sitemap' );
	}

	/**
	 * Answers a valid sitemap address and ends the request exactly as serve() does, inside the routed operation of the closure: the same serve() runs through a fresh instance of this class that carries an
	 * OperationGuard, so every explicit boundary of it (see the class) is proved by $allow, before and after. The answer is never sent and the request is never ended after a proof failed; nothing is rolled
	 * back (a status, a header or a chunk that went out stays out: the delivery may be partial) and nothing else is sent in its place.
	 *
	 * The first thing done is the latch of this instance: a callback that reaches serve_routed() of the same instance again does nothing. $allow gives the literal true while the operation may go on; any other
	 * answer, a throw, and every answer after the first one that was not true (the operation stays refused once it was) stop it. The control refusal, the failures of the spool or of the output and anything else
	 * thrown inside the operation (an Error included) are caught here at the outer boundary and end the call quietly: this entry never leaks a throw into the request. The unguarded paths and the wrappers keep the
	 * errors of what they call unchanged. The latch is released when the call returns. A guard this instance was constructed with is not the guard of the operation: the operation has its own.
	 *
	 * @param Closure $allow Called without arguments at every boundary of the operation; it must give the literal true for the operation to go on.
	 */
	public function serve_routed( Closure $allow ): void {
		if ( $this->routing ) {
			return;
		}

		$this->routing = true;

		try {
			$this->with_guard( new OperationGuard( self::sealed( $allow ) ) )->serve();
		} catch ( Throwable ) {
			return;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * A copy of this output that names a browser stylesheet: the closure gives its absolute address. It is called without arguments, only for the GET of a finished 200 sitemap, and
	 * an address that Stylesheet refuses or that is not of the origin of the home URL of the request is not named (see styled()). This instance is not changed and nothing is read or hooked here;
	 * without the call every document is exactly the plain XML it always was. The constructor is not widened for it, so every composition that builds the output as before is unchanged.
	 *
	 * @param Closure $styles Called without arguments and gives the absolute address of the stylesheet (a string).
	 */
	public function with_styles( Closure $styles ): self {
		$copy         = clone $this;
		$copy->styles = $styles;

		return $copy;
	}

	/**
	 * A fresh instance with the same parts (and the original keeper, not one that is already wrapped) that carries the guard of one routed operation.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	private function with_guard( OperationGuard $guard ): self {
		$copy         = new self( $this->settings, $this->inspector, $this->factory, $this->finish, $this->plans, $this->special, $this->language, $this->homes, $guard );
		$copy->styles = $this->styles;

		return $copy;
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
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $call
	 */
	private function read( Closure $call ): mixed {
		return null === $this->guard ? $call() : $this->guard->run( $call );
	}

	/**
	 * The values of what a factory gave, for a guarded operation: a list is read as it is (no code runs), an iterator or an aggregate is advanced through the guard, every step of it (the rewind, the validity, the
	 * current value and the advance), because that is the factory's own code resuming.
	 *
	 * @param iterable       $found The result of the factory.
	 * @param OperationGuard $guard The proof of the operation.
	 * @return Generator<int, mixed, mixed, void>
	 * @throws InvalidArgumentException When the result cannot be iterated.
	 *
	 * @phpstan-param iterable<mixed> $found
	 */
	private static function advance( iterable $found, OperationGuard $guard ): Generator {
		$iterator = $found;
		$depth    = 0;

		while ( $iterator instanceof IteratorAggregate ) {
			++$depth;

			if ( $depth > 8 ) {
				$error = new InvalidArgumentException( 'The sitemap sources must be iterable.' );

				throw $error;
			}

			$aggregate = $iterator;
			$iterator  = $guard->run( static fn(): Traversable => $aggregate->getIterator() );
		}

		if ( is_array( $iterator ) ) {
			foreach ( $iterator as $value ) {
				yield $value;
			}

			return;
		}

		if ( ! $iterator instanceof Iterator ) {
			$error = new InvalidArgumentException( 'The sitemap sources must be iterable.' );

			throw $error;
		}

		$guard->run(
			static function () use ( $iterator ): void {
				$iterator->rewind();
			}
		);

		while ( true === $guard->run( static fn(): bool => $iterator->valid() ) ) {
			yield $guard->run( static fn(): mixed => $iterator->current() );

			$guard->run(
				static function () use ( $iterator ): void {
					$iterator->next();
				}
			);
		}
	}

	/**
	 * The wp_sitemaps_enabled filter: false while Magnero SEO owns the sitemap, the incoming value otherwise.
	 *
	 * @param mixed $enabled The value computed so far.
	 */
	public function core_enabled( mixed $enabled ): mixed {
		return $this->owns( $this->read( fn(): Settings => $this->settings->get() ) ) ? false : $enabled;
	}

	/**
	 * The wp_sitemaps_enabled filter inside a routed operation: core_enabled() through a fresh scoped instance that carries an OperationGuard, so the settings, the privacy of the site and the inspector are each a
	 * proved call and a context that moves after one stops the next. The answer is the incoming value, exactly, whenever the operation is refused (before the first question, in the middle, after the last one or by a
	 * throw), is reentered from inside itself or fails: never false on the strength of a read that was not proved. The first thing done is the latch of this callback of this instance (the other callbacks have their own);
	 * it is released when the call returns. The answer of the closure is sealed as in serve_routed().
	 *
	 * @param mixed   $enabled The value computed so far.
	 * @param Closure $allow   Called without arguments at every boundary; it must give the literal true for the operation to go on.
	 */
	public function core_enabled_routed( mixed $enabled, Closure $allow ): mixed {
		if ( $this->enabling ) {
			return $enabled;
		}

		$this->enabling = true;

		try {
			$guard  = new OperationGuard( self::sealed( $allow ) );
			$answer = $this->with_guard( $guard )->core_enabled( $enabled );

			$guard->check();

			return $answer;
		} catch ( Throwable ) {
			return $enabled;
		} finally {
			$this->enabling = false;
		}
	}

	/**
	 * The robots_txt filter: the text with the one canonical Sitemap line, or exactly the incoming text.
	 *
	 * @param mixed $text        The robots.txt text computed so far.
	 * @param mixed $site_public Whether WordPress considers the site public.
	 */
	public function robots_txt( mixed $text, mixed $site_public = true ): mixed {
		if ( ! is_string( $text ) || ! $site_public ) {
			return $text;
		}

		$settings = $this->read( fn(): Settings => $this->settings->get() );

		if ( ! $settings->sitemap_robots_line() || ! $this->owns( $settings ) ) {
			return $text;
		}

		try {
			$root = $this->read( static fn(): string => home_url( '/' ) );

			return self::robots_with( $text, Route::index()->url( $root, $this->pretty() ) );
		} catch ( InvalidArgumentException ) {
			return $text;
		}
	}

	/**
	 * The robots_txt filter inside a routed operation: robots_txt() through a fresh scoped instance that carries an OperationGuard, so the settings, the privacy of the site, the inspector, the home and the permalink
	 * form are each a proved call and a context that moves after one stops the next. The answer is the incoming text, exactly, whenever the operation is refused (before the first question, in the middle, after the last
	 * one or by a throw), is reentered from inside itself or fails (any Throwable is caught at this outer boundary); the line is added only by an operation that was proved to the end. The first thing done is the latch of this callback of this instance (the other
	 * callbacks have their own); it is released when the call returns. The answer of the closure is sealed as in serve_routed().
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
			$guard  = new OperationGuard( self::sealed( $allow ) );
			$answer = $this->with_guard( $guard )->robots_txt( $text, $site_public );

			$guard->check();

			return $answer;
		} catch ( Throwable ) {
			return $text;
		} finally {
			$this->listing = false;
		}
	}

	/**
	 * The robots.txt text with the Sitemap line of the index, unless a line of the text already names exactly that URL.
	 * Everything of the text is kept, line for line.
	 *
	 * @param string $text      The robots.txt text.
	 * @param string $index_url The canonical URL of the index.
	 */
	public static function robots_with( string $text, string $index_url ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $text );

		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( 1 === preg_match( '/\A[ \t]*sitemap[ \t]*:[ \t]*(\S+)[ \t]*\z/i', $line, $found ) && $index_url === $found[1] ) {
				return $text;
			}
		}

		return $text . "\nSitemap: " . $index_url . "\n";
	}

	/**
	 * Reads a request target as a sitemap address: the raw path before the first "?" (not decoded, not repaired) and the
	 * query variables of the raw query string. Nothing else is looked at, so the query variables core derived from a
	 * rewrite rule cannot be mistaken for the query the visitor sent. Null when it is not a valid address.
	 *
	 * With $index_mode the one prefix "index.php/" directly after the home path is taken off first, when something follows
	 * it; "index.php/" alone, a second prefix and any other form are left as they are and are not addresses.
	 *
	 * @param string $request_uri The request target as sent, for example /blog/wp-sitemap-posts-post-1.xml?x=1 .
	 * @param string $home_url    The absolute home URL, with its port and path.
	 * @param bool   $index_mode  Whether the site uses index permalinks (the front controller is part of its paths).
	 */
	public static function route_of( string $request_uri, string $home_url, bool $index_mode = false ): ?Route {
		$mark = strpos( $request_uri, '?' );
		$path = false === $mark ? $request_uri : substr( $request_uri, 0, $mark );
		$raw  = false === $mark ? '' : substr( $request_uri, $mark + 1 );

		if ( ! str_starts_with( $path, '/' ) || strlen( $raw ) > self::MAX_QUERY_BYTES ) {
			return null;
		}

		try {
			$home_path = Route::home_path( $home_url );

			if ( $index_mode ) {
				$path = self::without_front_controller( $path, $home_path );
			}

			return Route::parse( $path, self::query_of( $raw ), $home_path );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Decides the answer to a request, without sending anything and without any WordPress function.
	 *
	 * Null when the target is not a valid sitemap address: the caller does nothing then. Otherwise the answer is built in
	 * full, the whole XML of a 200 included, and only then returned; a HEAD request gets the same status and headers with an
	 * empty body. No Content-Length is among the headers.
	 *
	 * @param string   $method     The request method.
	 * @param string   $uri        The request target as sent.
	 * @param string   $home_url   The absolute home URL, with its port and path.
	 * @param bool     $pretty     True when the site has pretty permalinks (the path form of the URLs), false for the flat query form.
	 * @param Settings $settings   The settings of the request.
	 * @param bool     $index_mode Whether the site uses index permalinks, so that "index.php/" may stand in front of a sitemap path.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}|null The answer.
	 */
	public function respond( string $method, string $uri, string $home_url, bool $pretty, Settings $settings, bool $index_mode = false ): ?array {
		return $this->decide( $method, $uri, $home_url, $pretty, $settings, $index_mode, null );
	}

	/**
	 * The decision of respond(), with the slug of the language the home URL belongs to when serve() resolved it for a language (null for the home of the site, and for every caller of respond()).
	 *
	 * @param string      $method     The request method.
	 * @param string      $uri        The request target as sent.
	 * @param string      $home_url   The absolute home URL the address is read under and every URL is built from.
	 * @param bool        $pretty     True when the site has pretty permalinks.
	 * @param Settings    $settings   The settings of the request.
	 * @param bool        $index_mode Whether the site uses index permalinks.
	 * @param string|null $url_slug   The slug of the language of the home URL, null for none.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}|null The answer.
	 */
	private function decide( string $method, string $uri, string $home_url, bool $pretty, Settings $settings, bool $index_mode, ?string $url_slug ): ?array {
		$route = self::route_of( $uri, $home_url, $index_mode );

		if ( null === $route ) {
			return null;
		}

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return self::text( 405, 'Method Not Allowed', array( 'Allow' => self::ALLOW ) );
		}

		$response = $this->answer( $route, $home_url, $pretty, $settings, $url_slug );

		if ( 'HEAD' === $method ) {
			$response['body'] = '';

			return $response;
		}

		return $this->styled( $response, $home_url );
	}

	/**
	 * The answer with the browser stylesheet instruction in its XML, when there is a stylesheet to name and the answer is a finished 200 sitemap; the very answer otherwise. Only the body of such an
	 * answer changes (the instruction follows the XML declaration); the status, the headers, the entries and every byte after the declaration are the ones of the answer. The address comes from the optional
	 * closure (one explicit, proved read), is named only when it is of the origin of the home URL of the request and Stylesheet accepts it, and the document is left exactly as it was when the
	 * instruction cannot be added safely (see StylesheetSpool). A spool that cannot be read back is the 503 of any other failure of the spool.
	 *
	 * @param array{status: int, headers: array<string, string>, body: SplTempFileObject|string} $response The answer of a GET.
	 * @param string                                                                             $home_url The absolute home URL the address was read under.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private function styled( array $response, string $home_url ): array {
		$body = $response['body'];

		if ( null === $this->styles || 200 !== $response['status'] || ! $body instanceof SplTempFileObject ) {
			return $response;
		}

		$address = $this->styles;
		$href    = $this->read( static fn(): mixed => $address() );

		if ( ! is_string( $href ) || ! Stylesheet::same_origin( $href, $home_url ) ) {
			return $response;
		}

		$instruction = Stylesheet::instruction( $href );

		if ( null === $instruction ) {
			return $response;
		}

		try {
			$response['body'] = StylesheetSpool::apply( $body, $instruction );
		} catch ( RuntimeException ) {
			return self::unavailable( self::RENDER_FAILED );
		}

		return $response;
	}

	/**
	 * The answer to a valid address of a GET or HEAD request.
	 *
	 * @param Route       $route    The address.
	 * @param string      $home_url The absolute home URL.
	 * @param bool        $pretty   True for the path form of the URLs.
	 * @param Settings    $settings The settings of the request.
	 * @param string|null $url_slug The slug of the language of the home URL (null for the home of the site): under the scope of the request it must be the request language of the frame.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private function answer( Route $route, string $home_url, bool $pretty, Settings $settings, ?string $url_slug = null ): array {
		// No generation token is ever issued, so a token is an unissued one, whatever else the address says.
		if ( null !== $route->token ) {
			return self::text( 404, 'Not Found' );
		}

		if ( $route->alias ) {
			return self::text( 301, '', array( 'Location' => Route::index()->url( $home_url, $pretty ) ) );
		}

		if ( ! in_array( $route->kind, array( Route::KIND_INDEX, Route::KIND_POSTS, Route::KIND_TAXONOMIES, Route::KIND_USERS ), true ) ) {
			return self::text( 404, 'Not Found' );
		}

		// The authors that are not chosen, or whose archives are noindex, have no file: no source is made for the answer.
		if ( Route::KIND_USERS === $route->kind && ! self::authors_served( $settings ) ) {
			return self::text( 404, 'Not Found' );
		}

		try {
			// The language of the answer is read once, only now that the address, the token, the alias, the kind and the authors are judged (none of them asks the layer), and the same frame is carried to the
			// sources, the scope and the kept lists, never captured again. Without a service there is no frame and nothing is asked.
			$language = $this->language;
			$frame    = null === $language ? null : $this->read( static fn(): OperationFrame => OperationFrame::capture( $language ) );

			// A frame whose reads disagreed is no language: the answer fails closed before any list is looked for or kept.
			if ( null !== $frame && OperationFrame::UNSTABLE === $frame->kind ) {
				return self::unavailable( SourceError::QUERY_FAILED );
			}

			// The language of the address and the language the content layer read are two readings of one request: under the scope of the request (the only one that has a request slug; the frame of all languages
			// has none and never decides a URL) they must be the same language, or nothing is built, looked for or kept for a language the address does not name.
			if ( null !== $url_slug && null !== $frame && $frame->is_active() && null !== $frame->request && $url_slug !== $frame->slug ) {
				return self::unavailable( self::LANGUAGE_MISMATCH );
			}

			return Route::KIND_INDEX === $route->kind ? $this->index( $home_url, $pretty, $settings, $frame ) : $this->child( $route, $home_url, $pretty, $settings, $frame );
		} catch ( SourceError | CapacityError $error ) {
			return self::unavailable( $error->reason );
		} catch ( RuntimeException | InvalidArgumentException ) {
			return self::unavailable( self::RENDER_FAILED );
		}
	}

	/**
	 * The index: one plan over every source, written to a spool.
	 *
	 * @param string              $home_url The absolute home URL.
	 * @param bool                $pretty   True for the path form of the URLs.
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the answer, null for none.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SourceError              When a source fails or breaks its contract.
	 * @throws CapacityError            When the plan or the index does not fit the limits.
	 * @throws RuntimeException         When the spool cannot be written.
	 * @throws InvalidArgumentException When a source or an entry is not acceptable.
	 */
	private function index( string $home_url, bool $pretty, Settings $settings, ?OperationFrame $frame ): array {
		$limits  = Limits::product( $settings->sitemap_urls_per_file() );
		$plan    = CachedPlans::index( $this->sources( $settings, $frame ), $home_url, $limits, $settings->sitemap_images(), self::BATCH, $pretty, $this->keeper, self::scope( $home_url, $pretty, $settings, $frame ) );
		$special = $this->special_entries( $home_url, $pretty );

		// An index without a single child file is a 404: the entries of the special files are child files too, so only an index with neither of them is one.
		if ( 0 === $plan->count && array() === $special ) {
			return self::text( 404, 'Not Found' );
		}

		return self::xml( self::index_spool( $plan, $limits, $special ) );
	}

	/**
	 * The entries of the special files that the index names after its own, from the optional callback: at most SPECIAL_MAX, each address once in the order given, every one accepted by Entry
	 * (an address that Entry refuses is left out, as a source leaves out a candidate it cannot accept). Nothing when no callback was given or it gave nothing.
	 *
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses.
	 * @return list<Entry>
	 * @throws InvalidArgumentException When the callback gives something that is not a list of text, or more addresses than the index takes.
	 */
	private function special_entries( string $home_url, bool $pretty ): array {
		if ( null === $this->special ) {
			return array();
		}

		$special   = $this->special;
		$locations = $this->read( static fn(): mixed => $special( self::SPECIAL_FILES, $home_url, $pretty ) );

		if ( ! is_array( $locations ) || count( $locations ) > self::SPECIAL_MAX ) {
			throw new InvalidArgumentException( 'The special sitemap addresses must be a short list.' );
		}

		$entries = array();
		$seen    = array();

		foreach ( $locations as $location ) {
			if ( ! is_string( $location ) ) {
				throw new InvalidArgumentException( 'The special sitemap addresses must be text.' );
			}

			$entry = isset( $seen[ $location ] ) ? null : Entry::accept( null, $location );

			if ( $entry instanceof Entry ) {
				$seen[ $location ] = true;
				$entries[]         = $entry;
			}
		}

		return $entries;
	}

	/**
	 * One child file: the plan of the one source of the post type, the taxonomy or the authors, then the complete file of the
	 * window of the page. The windows of a source depend on that source only, so no other source is read for it, and a post
	 * type and a taxonomy of the same name are two sources (the key says which).
	 *
	 * @param Route               $route    The address of the child file.
	 * @param string              $home_url The absolute home URL.
	 * @param bool                $pretty   True for the path form of the URLs.
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the answer, null for none.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SourceError              When the source fails or breaks its contract, or the window is not the planned one.
	 * @throws CapacityError            When an entry or the file does not fit the limits.
	 * @throws RuntimeException         When the spool cannot be written.
	 * @throws InvalidArgumentException When the source or an entry is not acceptable.
	 */
	private function child( Route $route, string $home_url, bool $pretty, Settings $settings, ?OperationFrame $frame ): array {
		$wanted = match ( $route->kind ) {
			Route::KIND_USERS      => 'users',
			Route::KIND_TAXONOMIES => 'taxonomies:' . $route->subtype,
			default                => 'posts:' . $route->subtype,
		};
		$source = null;

		foreach ( $this->sources( $settings, $frame ) as $candidate ) {
			if ( $candidate instanceof Source ) {
				$key = $candidate->key();

				if ( $wanted === $key ) {
					$source = $candidate;

					break;
				}
			}
		}

		if ( null === $source ) {
			return self::text( 404, 'Not Found' );
		}

		$limits = Limits::product( $settings->sitemap_urls_per_file() );
		$images = $settings->sitemap_images();
		$scope  = self::scope( $home_url, $pretty, $settings, $frame );

		// The first pass may use a kept list of the windows; when that list turns out to be stale the second pass walks the source.
		foreach ( array( false, true ) as $fresh ) {
			$kept   = false;
			$plan   = CachedPlans::source( $source, $home_url, $limits, $images, self::BATCH, $pretty, $this->keeper, $scope, $fresh, $kept );
			$window = $plan->child( $route );

			if ( null === $window ) {
				// A page that a kept list does not have may only be a list that is behind: ask again from a fresh walk of this source without flushing every other source's plan.
				if ( $kept ) {
					continue;
				}

				return self::text( 404, 'Not Found' );
			}

			try {
				return self::xml( WindowRenderer::render( $source, $window, $images, $limits, self::BATCH ) );
			} catch ( SourceError $error ) {
				$this->forget_or_fail( $error, $kept );
			}
		}

		// Unreachable in practice: the second pass never uses a kept list, so it returns or throws above.
		return self::text( 404, 'Not Found' );
	}

	/**
	 * Tells the keeper to forget when a window that came from a KEPT list is not the planned one (the list is stale), so the
	 * caller plans again from a fresh walk. Any other failure, and every failure of a fresh walk, is the error itself, unchanged.
	 *
	 * @param SourceError $error The failure of the render.
	 * @param bool        $kept  Whether the plan of the render came from a kept list.
	 * @throws SourceError The very error, unless it is the window mismatch of a kept list.
	 */
	private function forget_or_fail( SourceError $error, bool $kept ): void {
		if ( ! $kept || SourceError::WINDOW_MISMATCH !== $error->reason ) {
			throw $error;
		}

		$this->keeper?->forget();
	}

	/**
	 * The sources of the request, from the factory, as a list. Only objects are made here; a source reads nothing until it
	 * is asked for a batch. A source of the authors that the settings of the request do not serve is left out, so that the
	 * index never names a file that the users address would answer with a 404; a value that is not a source stays, for the
	 * plan builder to refuse.
	 *
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the answer: given to the factory as its second argument when there is one (an inactive frame too), and nothing is added to the call without it.
	 * @return array<int, mixed>
	 * @throws InvalidArgumentException When the factory gives something that is not iterable.
	 */
	private function sources( Settings $settings, ?OperationFrame $frame ): array {
		$found = $this->read( fn(): mixed => null === $frame ? ( $this->factory )( $settings ) : ( $this->factory )( $settings, $frame ) );

		if ( ! is_iterable( $found ) ) {
			throw new InvalidArgumentException( 'The sitemap sources must be iterable.' );
		}

		$served = self::authors_served( $settings );
		$list   = array();
		$guard  = $this->guard;

		// With a guard the advance of what the factory gave is guarded too (its own code resumes there) and every source is seen through a GuardedSource, so its key and its batches are proved from here on.
		foreach ( null === $guard ? $found : self::advance( $found, $guard ) as $source ) {
			if ( null !== $guard && $source instanceof Source ) {
				$source = new GuardedSource( $source, $guard );
			}

			if ( $served || ! $source instanceof Source || 'users' !== $source->key() ) {
				$list[] = $source;
			}
		}

		return $list;
	}

	/**
	 * The description of everything of the request that decides the windows of a source besides the content: the home address,
	 * the form of the addresses and every setting (the sitemap choices, the exclusions, the noindex defaults of the types). It is
	 * one short text, a fixed function of those values: two requests that differ in any of them never share a kept list.
	 *
	 * With the frame of the language of the answer: no frame, or an inactive one, is the very text it always was (the same bytes); an active frame that may be cached adds the text of its language (the
	 * state, the scope, the digest of the languages and, for the scope of the request, the identity and the authoritative locale of the request), so two languages never share a kept list; a frame
	 * that may not be cached (WPML, a list of languages that was not given, a request without a language, an unstable frame) is the empty text, which CachedPlans reads as "touch no keeper": nothing is
	 * looked for and nothing is kept. The text is made once for an answer and given to the reading and to the keeping alike.
	 *
	 * @param string              $home_url The absolute home URL.
	 * @param bool                $pretty   True for the path form of the URLs.
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the answer, null for none.
	 */
	private static function scope( string $home_url, bool $pretty, Settings $settings, ?OperationFrame $frame = null ): string {
		if ( null === $frame || OperationFrame::INACTIVE === $frame->kind ) {
			return md5( self::describe( array( $home_url, $pretty, $settings->to_array() ) ) );
		}

		if ( ! $frame->cacheable() ) {
			return '';
		}

		return md5( self::describe( array( $home_url, $pretty, $settings->to_array(), $frame->token() ) ) );
	}

	/**
	 * A value as exact text: type tags and lengths first, so no two different values give the same text.
	 *
	 * @param mixed $value Any value of a settings document: null, bool, int, string or an array of those.
	 */
	private static function describe( mixed $value ): string {
		if ( is_array( $value ) ) {
			$text = '[';

			foreach ( $value as $key => $item ) {
				$text .= self::describe( $key ) . '=>' . self::describe( $item ) . ',';
			}

			return $text . ']';
		}

		if ( is_bool( $value ) ) {
			return $value ? 'T' : 'F';
		}

		if ( is_int( $value ) ) {
			return 'i' . $value;
		}

		return is_string( $value ) ? 's' . strlen( $value ) . ':' . $value : 'n';
	}

	/**
	 * Whether the settings serve the author sitemap: the author sitemap is chosen and the author archives are not noindex.
	 *
	 * @param Settings $settings The settings of the request.
	 */
	private static function authors_served( Settings $settings ): bool {
		return $settings->sitemap_authors() && ! $settings->noindex_author_archives();
	}

	/**
	 * Writes the whole index to a spool, rewound, and checks it against the plan: the entries of the plan, and after them the special entries, if there are any.
	 *
	 * The index is measured by the writer while it is written, so the entries and the bytes of the REAL combined document are what the limits of the index are checked against. Without special
	 * entries the document is exactly the plan (its count and its bytes); with them it has the count of the plan plus theirs and more bytes than the plan, and the bytes written are the bytes
	 * the writer counted.
	 *
	 * @param Plan              $plan    The plan.
	 * @param Limits            $limits  The limits of the plan.
	 * @param array<int, Entry> $special The special entries that follow the entries of the plan.
	 * @phpstan-param list<Entry> $special
	 * @throws RuntimeException         When the spool cannot be made or written, or the written index is not the planned one.
	 * @throws CapacityError            When an entry would take the index over a limit.
	 * @throws InvalidArgumentException When an entry is not acceptable.
	 */
	private static function index_spool( Plan $plan, Limits $limits, array $special = array() ): SplTempFileObject {
		$spool   = new SplTempFileObject( WindowRenderer::SPOOL_MEMORY_BYTES );
		$written = 0;

		$emit = static function ( string $piece ) use ( $spool, &$written ): void {
			$written += self::write_all( $spool, $piece );
		};

		$total = XmlWriter::write_index( $emit, self::index_entries( $plan, $special ), $limits );
		$fits  = array() === $special ? $plan->bytes === $total['bytes'] : $plan->bytes < $total['bytes'];

		if ( $plan->count + count( $special ) !== $total['count'] || ! $fits || $total['bytes'] !== $written ) {
			$error = new RuntimeException( 'The sitemap index is not the planned one.' );

			throw $error;
		}

		$spool->rewind();

		return $spool;
	}

	/**
	 * The entries of the index: those of the plan, one at a time, then the special ones.
	 *
	 * @param Plan              $plan    The plan.
	 * @param array<int, Entry> $special The special entries.
	 * @return Generator<int, Entry, mixed, void>
	 *
	 * @phpstan-param list<Entry> $special
	 */
	private static function index_entries( Plan $plan, array $special ): Generator {
		foreach ( $plan->index_entries() as $entry ) {
			yield $entry;
		}

		foreach ( $special as $entry ) {
			yield $entry;
		}
	}

	/**
	 * Writes one piece to the spool completely.
	 *
	 * @param SplTempFileObject $spool The spool.
	 * @param string            $piece What the writer emitted.
	 * @return int The bytes of the piece, all of them written.
	 * @throws RuntimeException With a fixed text when a write fails or writes nothing.
	 */
	private static function write_all( SplTempFileObject $spool, string $piece ): int {
		$remaining = $piece;

		while ( '' !== $remaining ) {
			try {
				$written = $spool->fwrite( $remaining );
			} catch ( RuntimeException | LogicException ) {
				$error = new RuntimeException( 'The sitemap could not be written to its temporary stream.' );

				throw $error;
			}

			if ( false === $written || $written < 1 ) {
				$error = new RuntimeException( 'The sitemap could not be written to its temporary stream.' );

				throw $error;
			}

			$remaining = substr( $remaining, $written );
		}

		return strlen( $piece );
	}

	/**
	 * A 200 with a finished XML spool. No length header: the bytes on the wire are for the server and its output handlers.
	 *
	 * @param SplTempFileObject $spool The complete document, rewound.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private static function xml( SplTempFileObject $spool ): array {
		return array(
			'status'  => 200,
			'headers' => array_merge(
				self::NO_CACHE,
				array(
					'Content-Type'           => 'application/xml; charset=UTF-8',
					'X-Content-Type-Options' => 'nosniff',
				)
			),
			'body'    => $spool,
		);
	}

	/**
	 * An answer with a short fixed text (or none), never XML.
	 *
	 * @param int                   $status  The status code.
	 * @param string                $body    The fixed text, empty for none.
	 * @param array<string, string> $headers Headers added to the standard ones.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private static function text( int $status, string $body, array $headers = array() ): array {
		return array(
			'status'  => $status,
			'headers' => array_merge(
				self::NO_CACHE,
				array(
					'Content-Type'           => 'text/plain; charset=UTF-8',
					'X-Content-Type-Options' => 'nosniff',
				),
				$headers
			),
			'body'    => $body,
		);
	}

	/**
	 * The 503 of a failure: a fixed text and the fixed reason code, nothing of the failure itself.
	 *
	 * @param string $reason The reason code, a constant of SourceError or CapacityError or RENDER_FAILED.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private static function unavailable( string $reason ): array {
		return self::text( 503, 'Service Unavailable', array( self::ERROR_HEADER => $reason ) );
	}

	/**
	 * The path without the front controller prefix: the home path followed by "index.php/" and something more is turned
	 * into the home path followed by that rest. Taken off once, byte for byte; nothing else of the path is touched.
	 *
	 * @param string $path      The raw request path.
	 * @param string $home_path The path of the home URL, with a leading and a trailing slash.
	 */
	private static function without_front_controller( string $path, string $home_path ): string {
		$prefix = $home_path . 'index.php/';

		return str_starts_with( $path, $prefix ) && strlen( $path ) > strlen( $prefix ) ? $home_path . substr( $path, strlen( $prefix ) ) : $path;
	}

	/**
	 * The query variables of a raw query string that a sitemap address can carry. A name is decoded as PHP decodes it, a
	 * name with "[" is an array (which the route refuses), and the last one of a repeated name wins.
	 *
	 * @param string $raw The query string, without the "?".
	 * @return array<string, mixed>
	 */
	private static function query_of( string $raw ): array {
		$query = array();

		foreach ( explode( '&', $raw ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$name  = urldecode( $parts[0] );
			$open  = strpos( $name, '[' );
			$key   = false === $open ? $name : substr( $name, 0, $open );

			if ( in_array( $key, self::QUERY_KEYS, true ) ) {
				$query[ $key ] = false === $open ? urldecode( $parts[1] ?? '' ) : array( '' );
			}
		}

		return $query;
	}

	/**
	 * Whether Magnero SEO owns the sitemap of the site at this moment: the switch, the privacy of the site and the ownership
	 * of the front end. Every call decides again.
	 *
	 * @param Settings $settings The settings of the request.
	 */
	private function owns( Settings $settings ): bool {
		return $settings->sitemap_enabled() && (bool) $this->read( static fn(): mixed => get_option( 'blog_public' ) ) && $this->read( fn(): bool => $this->inspector->owns_frontend() );
	}

	/**
	 * The home URL the request is relative to: the home of its language when the resolver finds one that may be used, the home of the site otherwise and always without a resolver. The target is split the
	 * way route_of() splits it (the raw path before the first question mark, the variables of the raw query), and a target route_of() would refuse is not given to the resolver.
	 *
	 * @param string $uri       The request target as sent.
	 * @param string $root_home The absolute home URL of the site.
	 */
	private function context( string $uri, string $root_home ): RequestContext {
		if ( null === $this->homes ) {
			return RequestContext::root( $root_home );
		}

		$mark = strpos( $uri, '?' );
		$path = false === $mark ? $uri : substr( $uri, 0, $mark );
		$raw  = false === $mark ? '' : substr( $uri, $mark + 1 );

		if ( ! str_starts_with( $path, '/' ) || strlen( $raw ) > self::MAX_QUERY_BYTES ) {
			return RequestContext::root( $root_home );
		}

		$homes = $this->homes;

		return $this->read( static fn(): RequestContext => $homes->resolve( $root_home, $path, self::query_of( $raw ) ) );
	}

	/**
	 * Whether the request is a front end page view and not an admin, ajax, cron, REST or XML-RPC request. With a guard each of the three WordPress questions is its own proved call.
	 */
	private function is_front_request(): bool {
		if ( $this->read( static fn(): bool => is_admin() ) || $this->read( static fn(): bool => wp_doing_ajax() ) || $this->read( static fn(): bool => wp_doing_cron() ) ) {
			return false;
		}

		return ! ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) );
	}

	/**
	 * Whether the site uses pretty permalinks, which decides the form of every URL of the sitemaps (the form core uses).
	 */
	private function pretty(): bool {
		return $this->read(
			static function (): bool {
				global $wp_rewrite;

				return $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks();
			}
		);
	}

	/**
	 * Whether the site uses index permalinks: its permalink structure starts with the front controller (index.php/...).
	 */
	private function index_mode(): bool {
		return $this->read(
			static function (): bool {
				global $wp_rewrite;

				return $wp_rewrite instanceof WP_Rewrite && (bool) $wp_rewrite->using_index_permalinks();
			}
		);
	}

	/**
	 * The method and the target of the request, exactly as the server got them, or null when either is missing.
	 *
	 * @return array{method: string, uri: string}|null
	 */
	private static function request(): ?array {
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}

		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		if ( ! is_string( $method ) || ! is_string( $uri ) ) {
			return null;
		}

		return array(
			'method' => $method,
			'uri'    => $uri,
		);
	}

	/**
	 * Sends a decided answer: the status, the headers (when none went out yet) and the body, which is streamed from the
	 * spool in chunks or is a fixed text. A HEAD answer has an empty body.
	 *
	 * @param array{status: int, headers: array<string, string>, body: SplTempFileObject|string} $response The answer.
	 */
	private function send( array $response ): void {
		if ( null !== $this->guard ) {
			$this->send_guarded( $response, $this->guard );

			return;
		}

		status_header( $response['status'] );

		if ( ! headers_sent() ) {
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}

		$body = $response['body'];

		if ( $body instanceof SplTempFileObject ) {
			$body->fpassthru();

			return;
		}

		echo esc_html( $body );
	}

	/**
	 * Sends a decided answer under a guard: the proof before and after the status, before and after the question whether headers went out, before and after each header, and before and after each chunk of the body.
	 * The proof before the status is the proof of the whole prepared answer: nothing of it is published after a failed one. A refusal in the middle leaves what already went out out (a partial delivery) and sends
	 * nothing more, and the caller does not end the request.
	 *
	 * @param array{status: int, headers: array<string, string>, body: SplTempFileObject|string} $response The answer.
	 * @param OperationGuard                                                                     $guard    The proof of the operation.
	 * @throws RuntimeException With a fixed text when a proof fails or the spool cannot be read back completely.
	 */
	private function send_guarded( array $response, OperationGuard $guard ): void {
		$status = $response['status'];

		$guard->run(
			static function () use ( $status ): void {
				status_header( $status );
			}
		);

		if ( ! $guard->run( static fn(): bool => headers_sent() ) ) {
			foreach ( $response['headers'] as $name => $value ) {
				$guard->run(
					static function () use ( $name, $value ): void {
						header( $name . ': ' . $value, true );
					}
				);
			}
		}

		$body = $response['body'];

		if ( $body instanceof SplTempFileObject ) {
			self::stream( $body, $guard );

			return;
		}

		// The escaping is filterable WordPress work in its own proved call, so a site that moved during it is caught before anything is printed; the print is escaped again (a no-op on escaped text).
		$text = $guard->run( static fn(): string => esc_html( $body ) );

		$guard->run(
			static function () use ( $text ): void {
				echo wp_kses( $text, array() );
			}
		);
	}

	/**
	 * Prints a spool in chunks of CHUNK_BYTES, each between its proofs, never more than the protocol maximum of a document and in a bounded number of rounds: an empty read ends the body only at the real end of the
	 * spool, and a failed read, a read that stops early or a spool longer than any document may be is a failure with a fixed text, never a loop and never a body presented as complete.
	 *
	 * @param SplTempFileObject $spool The finished document, rewound.
	 * @param OperationGuard    $guard The proof of the operation.
	 * @throws RuntimeException With a fixed text when a proof fails or the spool cannot be read back completely.
	 */
	private static function stream( SplTempFileObject $spool, OperationGuard $guard ): void {
		$sent   = 0;
		$rounds = intdiv( Limits::MAX_BYTES, self::CHUNK_BYTES ) + 2;

		for ( $round = 0; $round < $rounds; ++$round ) {
			$guard->check();

			try {
				$chunk = $spool->fread( self::CHUNK_BYTES );
			} catch ( RuntimeException | LogicException ) {
				$chunk = false;
			}

			if ( false === $chunk || ( '' === $chunk && ! $spool->eof() ) ) {
				$error = new RuntimeException( self::STREAM_FAILED );

				throw $error;
			}

			if ( '' === $chunk ) {
				return;
			}

			$sent += strlen( $chunk );

			if ( $sent > Limits::MAX_BYTES ) {
				$error = new RuntimeException( self::STREAM_FAILED );

				throw $error;
			}

			$guard->run(
				static function () use ( $chunk ): void {
					echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A finished XML document read back from its own spool: the writer escaped every value, and escaping the pieces again would corrupt it.
				}
			);
		}

		$error = new RuntimeException( self::STREAM_FAILED );

		throw $error;
	}

	/**
	 * Ends the request after an answer. With a guard the proof comes immediately before the end, and a request is never ended after a refusal.
	 *
	 * @throws RuntimeException With a fixed text when the proof before the end fails.
	 */
	private function end(): void {
		$this->guard?->check();

		if ( null !== $this->finish ) {
			( $this->finish )();

			return;
		}

		exit;
	}
}
