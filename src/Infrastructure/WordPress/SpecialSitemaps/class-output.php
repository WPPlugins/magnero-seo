<?php
/**
 * Front end output of the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use MagneroSEO\Domain\Sitemap\Route as SitemapRoute;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\EpisodeItem;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use MagneroSEO\Domain\SpecialSitemaps\NewsConfig;
use MagneroSEO\Domain\SpecialSitemaps\NewsItem;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Domain\SpecialSitemaps\Route;
use MagneroSEO\Domain\SpecialSitemaps\SpecialError;
use MagneroSEO\Domain\SpecialSitemaps\VideoPage;
use MagneroSEO\Domain\SpecialSitemaps\Writer;
use MagneroSEO\Domain\SpecialSitemaps\Xml;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use SplTempFileObject;
use Throwable;
use WP_Rewrite;

/**
 * Serves the news sitemap, the video sitemap, their indexes and the podcast feed over HTTP, only while the module is on (the module calls register() once;
 * nothing is hooked, read or queried before that), the family of the address is on and complete, the site is public (the "discourage search engines"
 * option of WordPress, the one authority the core sitemaps and robots.txt use) and no other full SEO plugin owns the front end (PluginInspector). Otherwise
 * the request is left exactly as it was: the theme, REST, admin, ajax, cron and every other URL run as before. Constructing the class reads nothing and
 * hooks nothing, and registering again changes nothing. It removes nothing from anyone and writes no option, transient, file, table or cron event and
 * flushes no rewrite rule.
 *
 * One callback: template_redirect at priority 0, before the core renderers and the canonical redirect (priority 10). A request is looked at only when its
 * target contains one of the two words of our addresses; a request that is not a valid address of ours (Route::parse(), on the raw request path and the
 * raw query of REQUEST_URI, never on the query variables core derived from a rewrite rule, and no query variable other than ours and "paged" is read) is
 * left alone. A valid address is answered here and the request ends. The URL of every location comes from home_url( '/' ) through Site::base(); the Host
 * header, the site address of the core installation and the file system are never read. With index permalinks the explicit front controller prefix
 * "index.php/" after the home path is accepted once, as the generic sitemaps do.
 *
 * The answers, all with the no-cache headers (a copy of an answer is never kept here: the news sitemap ages by the minute, so any copy has to end at the
 * age-out of its oldest article and at any change, see NewsWindow):
 *  - 200 with the XML of a file or of an index, or with the RSS of the feed, completely built and measured in a bounded spool BEFORE the first header is
 *    sent, inside both limits of the document: its number of entries and its UTF-8 bytes (a file is at most 50,000 entries and 50 MiB, the news files at most
 *    1,000 entries, the feed at most 500 episodes and 4 MiB). Content-Type application/xml, or application/rss+xml, with charset=UTF-8; HEAD gets the same
 *    headers and no body. No Content-Length is set: output compression or buffering can change the bytes on the wire. The one limit that may shape a 200 is
 *    the product retention of the feed (the 500 newest episodes): the header X-Magnero-Seo-Special-Limit says "retention_cut" when accepted older episodes
 *    were left out, so the feed is never presented as the whole catalog. A document that a limit would only make LOOK complete is never sent: a scan that was
 *    ended by its limit before every post that decides the answer was looked at, and an index that would have to name more files than a family may have,
 *    are a 503 with the fixed reason scan_limit or capacity_files.
 *  - 404 for a family that is off or incomplete, a page that does not exist, a news sitemap or an index with nothing to list while the choice is "not_found"
 *    (the header X-Magnero-Seo-Special-State says "no_news"), and any valid address when the configuration cannot be read; 405 with "Allow: GET, HEAD" for any
 *    other method of a valid address.
 *  - 503 for a SourceError, a SpecialError (capacity, spool) and any other failure of the build (RuntimeException, InvalidArgumentException): a fixed text and
 *    a fixed reason code in the header X-Magnero-Seo-Special-Error, never XML, never a query, path, trace or any request input. Error and Throwable are not
 *    caught: a missing method or a type error stays the loud failure it is.
 *
 * The decision part is respond(): it uses no WordPress function of the request (the sources read the database), takes every fact as an argument and returns
 * the answer as a value. serve() only collects the facts of the request and sends what respond() decided.
 *
 * The routed operation (the optional last constructor argument, an OperationGuard, serve_routed() and the static routable_request()). With a guard every explicit boundary of serve() is a proof of the guard, before and
 * after it: each question of the front end, the read of the request, the privacy of the site, the inspector, the home address, the permalink forms, the clock, the stored configuration, the facts of the build (Sources::scope()),
 * every call of a source (the sources of a guarded instance are the guarded copies of Sources::with_guard()), and then the status, each header, the escaping of a text, each chunk of 8,192 bytes of a spool and the
 * end of the request. A proof that fails stops the NEXT explicit call with the fixed RuntimeException of the guard and the request is never ended after it; the operation stays refused once it was (serve_routed()
 * seals the closure of its caller), including after the catch of answered() turned the refusal into a 503 of the build: that answer is never sent. Nothing is rolled back, so what a status, a header or an output
 * handler already did stays done (a partial delivery is a limit of this class, not a state it can undo), and what happens inside one call (a driver, a hook, a getter, a source) is not seen. The decisions are the
 * very ones of respond(), the bounds the very ones of the writer (the entries and the FILE_BYTES or RSS_BYTES of each document, enforced while the spool is written), and a guarded body is read back in a bounded number
 * of rounds with a fixed private failure for a spool that cannot be read or does not end. The guarded public methods have their own latch, set before anything is asked: a reentry is a fixed RuntimeException and
 * calls nothing. A guarded respond() proves the operation before it decides anything and again before it hands any result on (the null of a target that is none of ours and the 405 included), so a refusal that
 * answered() turned into a 503 of the build is the fixed RuntimeException of the guard and never an answer. Without a guard (the constructors of today) nothing of this exists and every path is what it was.
 */
final class Output {

	/**
	 * The methods of a special address, as the Allow header of a 405 names them.
	 */
	public const ALLOW = 'GET, HEAD';

	/**
	 * Header of a 503: the fixed reason code of the failure.
	 */
	public const ERROR_HEADER = 'X-Magnero-Seo-Special-Error';

	/**
	 * Header of an answer that a limit shaped, and header of a 404 that is the truthful "nothing to list".
	 */
	public const LIMIT_HEADER = 'X-Magnero-Seo-Special-Limit';
	public const STATE_HEADER = 'X-Magnero-Seo-Special-State';

	/**
	 * Longest raw query string that is read at all; an address of ours has a few dozen bytes of query.
	 */
	private const MAX_QUERY_BYTES = 1024;

	/**
	 * Bytes of a guarded body that are read from the spool and printed at a time.
	 */
	private const CHUNK_BYTES = 8192;

	/**
	 * The fixed text of a guarded body that cannot be read back from its spool completely.
	 */
	private const STREAM_FAILED = 'The special sitemap could not be read back from its temporary stream.';

	/**
	 * The fixed text of a call of a guarded public method from inside itself.
	 */
	private const REENTERED = 'The special sitemap operation was entered again.';

	/**
	 * The words that a request target has to contain to be looked at at all.
	 */
	private const MARKS = array( 'magnero-', Names::QUERY_VAR );

	/**
	 * The query variables an address may carry; every other one is ignored.
	 */
	private const QUERY_KEYS = array( Names::QUERY_VAR, 'paged' );

	/**
	 * The no-cache headers of every answer, the ones WordPress sends for nocache_headers().
	 */
	private const NO_CACHE = array(
		'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
		'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
		'Pragma'        => 'no-cache',
	);

	/**
	 * Whether the callback was hooked.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * The sources the answers are read from: the ones that were given, or their guarded copies under the guard of the operation.
	 *
	 * @var Sources
	 */
	private readonly Sources $live;

	/**
	 * Whether serve_routed() is running, so that a callback it reaches that routes the request again cannot start a second operation.
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * The guarded public methods that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * Creates the output. Nothing is read, hooked or called here (with a guard the guarded copy of the sources is made, which asks nothing either).
	 *
	 * @param ConfigStore         $config    The stored configuration.
	 * @param Sources             $sources   The three sources and the facts of a build.
	 * @param PluginInspector     $inspector Detector of other SEO plugins.
	 * @param Closure             $clock     Returns the moment, Unix seconds UTC.
	 * @param Closure|null        $finish    Ends the request after an answer was sent; null for the real exit. A verification passes a closure that returns.
	 * @param OperationGuard|null $guard     The proof of a routed operation, null for none: then nothing is proved and every path is what it always was. With it, every explicit boundary of serve() is proved before and after (see the class) and the sources are read through their guarded copies.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Sources $sources,
		private readonly PluginInspector $inspector,
		private readonly Closure $clock,
		private readonly ?Closure $finish = null,
		private readonly ?OperationGuard $guard = null,
	) {
		$this->live = null === $guard ? $sources : $sources->with_guard( $guard );
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/**
	 * Answers a valid address and ends the request, or does nothing at all. The cheapest checks come first: a request that is not a front end page view, or
	 * whose target does not contain one of our words, never reads an option.
	 */
	public function serve(): void {
		$this->enter( 'serve' );

		try {
			if ( ! $this->is_front_request() ) {
				return;
			}

			$request = $this->read( static fn (): ?array => self::request() );

			if ( null === $request || ! self::has_mark( $request['uri'] ) ) {
				return;
			}

			if ( ! (bool) $this->read( static fn (): mixed => get_option( 'blog_public' ) ) ) {
				return;
			}

			if ( ! $this->read( fn (): bool => $this->inspector->owns_frontend() ) ) {
				return;
			}

			// Each fact of the answer is its own explicit call, in the order the arguments of respond() always were evaluated: a call that moves the site stops the next one.
			$home   = $this->read( static fn (): string => home_url( '/' ) );
			$pretty = $this->pretty();
			$index  = $this->index_mode();
			$now    = (int) $this->read( fn (): mixed => ( $this->clock )() );

			$response = $this->respond( $request['method'], $request['uri'], $home, $pretty, $index, $now );

			if ( null === $response ) {
				return;
			}

			$this->send( $response );
			$this->end();
		} finally {
			$this->leave( 'serve' );
		}
	}

	/**
	 * Whether the request could be a special address at all, from the ambient facts of the request only: a front end page view (not admin, ajax, cron, REST or XML-RPC) whose target contains one of the words of our
	 * addresses. It reads no option, makes no source, scope, provider or lazy handle call and decides nothing about privacy or ownership: it is the cheap first question of a caller that routes the request to a site before
	 * it knows which one.
	 */
	public static function routable_request(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}

		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}

		$request = self::request();

		return null !== $request && self::has_mark( $request['uri'] );
	}

	/**
	 * Answers a valid address and ends the request exactly as serve() does, inside the routed operation of the closure: the same serve() runs through a fresh instance of this class that carries an OperationGuard (and
	 * the guarded copy of the sources), so every explicit boundary of it (see the class) is proved by $allow, before and after. The answer is never sent and the request is never ended after a proof failed; nothing is
	 * rolled back (a status, a header or a chunk that went out stays out: the delivery may be partial) and nothing else is sent in its place.
	 *
	 * The first thing done is the latch of this instance, set before the closure or any environment is asked: a callback that reaches serve_routed() of the same instance again does nothing. $allow gives the literal true
	 * while the operation may go on; any other answer, a throw, and every answer after the first one that was not true (the operation stays refused once it was) stop it. The failures of the spool or of the output and
	 * anything else thrown inside the operation (an Error included) are caught here, at the outer entry, and end the call quietly: this entry never leaks a throw into the request. The unguarded paths keep the errors of
	 * what they call unchanged. The latch is released when the call returns. A guard this instance was constructed with is not the guard of the operation: the operation has its own.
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
	 * A fresh instance with the same parts (and the original sources, not their guarded copy) that carries the guard of one routed operation. Nothing is asked here.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	private function with_guard( OperationGuard $guard ): self {
		return new self( $this->config, $this->sources, $this->inspector, $this->clock, $this->finish, $guard );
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
	 * Reads a request target as the address of a special file: the raw path before the first "?" (not decoded, not repaired) and the query variables of the
	 * raw query string. Null when it is not a valid address.
	 *
	 * With $index_mode the one prefix "index.php/" directly after the home path is taken off first, when something follows it.
	 *
	 * @param string $request_uri The request target as sent, for example /blog/magnero-news-sitemap.xml?x=1 .
	 * @param string $home_url    The absolute home URL, with its port and path.
	 * @param bool   $index_mode  Whether the site uses index permalinks.
	 */
	public static function route_of( string $request_uri, string $home_url, bool $index_mode = false ): ?Route {
		$mark = strpos( $request_uri, '?' );
		$path = false === $mark ? $request_uri : substr( $request_uri, 0, $mark );
		$raw  = false === $mark ? '' : substr( $request_uri, $mark + 1 );

		if ( ! str_starts_with( $path, '/' ) || strlen( $raw ) > self::MAX_QUERY_BYTES ) {
			return null;
		}

		try {
			$home_path = SitemapRoute::home_path( $home_url );

			if ( $index_mode ) {
				$path = self::without_front_controller( $path, $home_path );
			}

			return Route::parse( $path, self::query_of( $raw ), $home_path );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Decides the answer to a request, without sending anything.
	 *
	 * Null when the target is not a valid address of ours: the caller does nothing then. Otherwise the answer is built in full, the whole XML of a 200
	 * included, and only then returned; a HEAD request gets the same status and headers with an empty body. No Content-Length is among the headers. Whether
	 * the site is public and whether the product owns the front end are for the caller (serve()).
	 *
	 * @param string $method     The request method.
	 * @param string $uri        The request target as sent.
	 * @param string $home_url   The absolute home URL, with its port and path.
	 * @param bool   $pretty     True when the site has pretty permalinks (the path form of the URLs), false for the flat query form.
	 * @param bool   $index_mode Whether the site uses index permalinks, so that "index.php/" may stand in front of a path.
	 * @param int    $now        The moment, Unix seconds UTC.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}|null The answer.
	 */
	public function respond( string $method, string $uri, string $home_url, bool $pretty, bool $index_mode, int $now ): ?array {
		$this->enter( 'respond' );

		try {
			// With a guard the operation is proved before anything is decided, and again before any result is handed on: the null of a target that is none of ours, the 405, the 404, a HEAD answer and a 200 alike. So a
			// refusal that the existing catch of answered() turned into a 503 of the build never reaches the caller as an answer. Without a guard nothing is asked here and every path is what it always was.
			$this->guard?->check();

			$response = $this->decided( $method, $uri, $home_url, $pretty, $index_mode, $now );

			$this->guard?->check();

			return $response;
		} finally {
			$this->leave( 'respond' );
		}
	}

	/**
	 * The decision of respond(), unchanged: the address, the method, the stored configuration and the answer of the family.
	 *
	 * @param string $method     The request method.
	 * @param string $uri        The request target as sent.
	 * @param string $home_url   The absolute home URL, with its port and path.
	 * @param bool   $pretty     True when the site has pretty permalinks.
	 * @param bool   $index_mode Whether the site uses index permalinks.
	 * @param int    $now        The moment, Unix seconds UTC.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}|null The answer.
	 */
	private function decided( string $method, string $uri, string $home_url, bool $pretty, bool $index_mode, int $now ): ?array {
		$route = self::route_of( $uri, $home_url, $index_mode );

		if ( null === $route ) {
			return null;
		}

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return self::text( 405, 'Method Not Allowed', array( 'Allow' => self::ALLOW ) );
		}

		$stored = $this->read( fn () => $this->config->cached() );
		$config = $stored['config'];

		if ( null === $config || ! $config->family_ready( $route->family ) ) {
			$response = self::text( 404, 'Not Found' );
		} else {
			$response = $this->answered( $route, $config, $home_url, $pretty, $now );
		}

		if ( 'HEAD' === $method ) {
			$response['body'] = '';
		}

		return $response;
	}

	/**
	 * The answer to a valid address of a family that is on, failures included.
	 *
	 * @param Route  $route    The address.
	 * @param Config $config   The configuration.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @param int    $now      The moment, Unix seconds UTC.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private function answered( Route $route, Config $config, string $home_url, bool $pretty, int $now ): array {
		try {
			return $this->answer( $route, $config, $home_url, $pretty, $now );
		} catch ( SpecialError $error ) {
			return self::unavailable( $error->reason );
		} catch ( SourceError $error ) {
			return self::unavailable( $error->reason );
		} catch ( RuntimeException | InvalidArgumentException ) {
			return self::unavailable( SpecialError::RENDER_FAILED );
		}
	}

	/**
	 * The answer to a valid address of a family that is on.
	 *
	 * @param Route  $route    The address.
	 * @param Config $config   The configuration.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @param int    $now      The moment, Unix seconds UTC.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SpecialError             When a document does not fit its limits or its spool cannot be written.
	 * @throws SourceError              When a source fails or breaks its contract.
	 * @throws RuntimeException         When the database fails.
	 * @throws InvalidArgumentException When a source is given something it cannot read.
	 */
	private function answer( Route $route, Config $config, string $home_url, bool $pretty, int $now ): array {
		$scope = $this->read( fn (): Scope => $this->live->scope( $now, $home_url ) );

		if ( Config::FAMILY_NEWS === $route->family ) {
			return Route::ROLE_INDEX === $route->role ? $this->news_index( $config->news, $scope, $home_url, $pretty ) : $this->news_file( $route, $config->news, $scope );
		}

		if ( Config::FAMILY_VIDEO === $route->family ) {
			return Route::ROLE_INDEX === $route->role ? $this->video_index( $config, $home_url, $pretty ) : $this->video_file( $route, $config, $scope );
		}

		return $this->podcast( $config, $scope, $home_url, $pretty );
	}

	/**
	 * One news file: the slice of the accepted articles of the window that its page names.
	 *
	 * @param Route      $route The address.
	 * @param NewsConfig $news  The configuration of the news sitemap.
	 * @param Scope      $scope The facts of the build.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SpecialError When the scan limit ended the walk before the file was full.
	 */
	private function news_file( Route $route, NewsConfig $news, Scope $scope ): array {
		$take = Limits::NEWS_ENTRIES;
		$skip = ( $route->page - 1 ) * $take;
		$got  = $this->read( fn () => $this->live->news->collect( $news, $scope, $skip, $take, $skip + $take + 1, new Report() ) );

		// The scan limit ended the walk before the file was full: nothing is known about the articles that were not looked at, so the file would only look complete.
		if ( $got['scan_capped'] && count( $got['items'] ) < $take ) {
			throw SpecialError::scan_limit();
		}

		if ( array() === $got['items'] && ( $route->page > 1 || NewsConfig::EMPTY_NOT_FOUND === $news->when_empty ) ) {
			return self::text( 404, 'Not Found', $route->page > 1 ? array() : array( self::STATE_HEADER => 'no_news' ) );
		}

		$spool = self::spool( Xml::news_header(), self::news_pieces( $got['items'], $news ), Xml::urlset_footer(), Limits::NEWS_ENTRIES, Limits::FILE_BYTES, true );

		return self::xml( $spool, 'application/xml' );
	}

	/**
	 * The index of the news files.
	 *
	 * @param NewsConfig $news     The configuration of the news sitemap.
	 * @param Scope      $scope    The facts of the build.
	 * @param string     $home_url The absolute home URL.
	 * @param bool       $pretty   True for the path form of the URLs.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SpecialError When the index would name only some of the files, or cannot know how many there are.
	 */
	private function news_index( NewsConfig $news, Scope $scope, string $home_url, bool $pretty ): array {
		$stop = Limits::NEWS_ENTRIES * Limits::NEWS_MAX_FILES + 1;
		$got  = $this->read( fn () => $this->live->news->collect( $news, $scope, 0, 0, $stop, new Report() ) );

		// An index that names only some of the files, or that cannot know how many there are, would only look complete: it fails with a fixed reason.
		if ( $got['seen'] >= $stop ) {
			throw SpecialError::files();
		}

		if ( $got['scan_capped'] ) {
			throw SpecialError::scan_limit();
		}

		$files = (int) ceil( $got['seen'] / Limits::NEWS_ENTRIES );

		if ( 0 === $files ) {
			if ( NewsConfig::EMPTY_NOT_FOUND === $news->when_empty ) {
				return self::text( 404, 'Not Found', array( self::STATE_HEADER => 'no_news' ) );
			}

			$files = 1;
		}

		$spool = self::spool( Xml::index_header(), self::index_pieces( Config::FAMILY_NEWS, $files, $home_url, $pretty ), Xml::index_footer(), Limits::NEWS_MAX_FILES, Limits::FILE_BYTES, false );

		return self::xml( $spool, 'application/xml' );
	}

	/**
	 * One video file: the accepted pages of its window.
	 *
	 * @param Route  $route  The address.
	 * @param Config $config The configuration.
	 * @param Scope  $scope  The facts of the build.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private function video_file( Route $route, Config $config, Scope $scope ): array {
		$got = $this->read( fn () => $this->live->video->page( $config->video, $scope, $route->page, new Report() ) );

		if ( ! $got['exists'] ) {
			return self::text( 404, 'Not Found' );
		}

		$spool = self::spool( Xml::video_header(), self::video_pieces( $got['entries'] ), Xml::urlset_footer(), Limits::FILE_ENTRIES, Limits::FILE_BYTES, true );

		return self::xml( $spool, 'application/xml' );
	}

	/**
	 * The index of the video files.
	 *
	 * @param Config $config   The configuration.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SpecialError When there are more pages with videos than the most files a family may have.
	 */
	private function video_index( Config $config, string $home_url, bool $pretty ): array {
		$files = $this->read( fn () => $this->live->video->files( $config->video, new Report() ) );

		// More pages with videos than the most files a family may have: an index of only some of the files would only look complete.
		if ( $files['truncated'] ) {
			throw SpecialError::files();
		}

		if ( $files['files'] < 1 ) {
			return self::text( 404, 'Not Found' );
		}

		$spool = self::spool( Xml::index_header(), self::index_pieces( Config::FAMILY_VIDEO, $files['files'], $home_url, $pretty ), Xml::index_footer(), Limits::VIDEO_MAX_FILES, Limits::FILE_BYTES, false );

		return self::xml( $spool, 'application/xml' );
	}

	/**
	 * The podcast feed.
	 *
	 * @param Config $config   The configuration.
	 * @param Scope  $scope    The facts of the build.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 * @throws SpecialError When the scan limit ended the walk before every post was looked at.
	 */
	private function podcast( Config $config, Scope $scope, string $home_url, bool $pretty ): array {
		$feed = $this->read( fn () => $this->live->podcast->feed( $config->podcast, $scope, new Report() ) );

		// The scan limit ended the walk before every post was looked at: the 500 episodes would not be the newest of all, so no feed is made from them.
		if ( $feed['scan_capped'] ) {
			throw SpecialError::scan_limit();
		}

		$items = array_values( $feed['items'] );
		$last  = array() === $items ? null : $items[0]->published;
		$spool = self::spool( Xml::rss_header( $config->podcast, Route::file( Config::FAMILY_PODCAST )->url( $home_url, $pretty ), $last ), self::feed_pieces( $items ), Xml::rss_footer(), Limits::EPISODES, Limits::RSS_BYTES, true );

		// Retention is a product choice and is stated as one: the feed holds the 500 newest episodes, and a header says that accepted older ones were left out.
		return self::xml( $spool, 'application/rss+xml', $feed['retention_cut'] ? array( self::LIMIT_HEADER => 'retention_cut' ) : array() );
	}

	/**
	 * The markup of the news entries, one at a time.
	 *
	 * @param array<int, NewsItem> $items The articles.
	 * @param NewsConfig           $news  The configuration of the news sitemap.
	 * @return Generator<int, string>
	 */
	private static function news_pieces( array $items, NewsConfig $news ): Generator {
		foreach ( $items as $item ) {
			yield Xml::news_url( $item, $news->name, $news->language );
		}
	}

	/**
	 * The markup of the video entries, one at a time.
	 *
	 * @param array<int, VideoPage> $pages The pages with their videos.
	 * @return Generator<int, string>
	 */
	private static function video_pieces( array $pages ): Generator {
		foreach ( $pages as $page ) {
			yield Xml::video_url( $page );
		}
	}

	/**
	 * The markup of the feed items, one at a time.
	 *
	 * @param array<int, EpisodeItem> $items The episodes.
	 * @return Generator<int, string>
	 */
	private static function feed_pieces( array $items ): Generator {
		foreach ( $items as $item ) {
			yield Xml::rss_item( $item );
		}
	}

	/**
	 * The markup of the entries of an index: the files 1 to $files of a family.
	 *
	 * @param string $family   Config::FAMILY_NEWS or Config::FAMILY_VIDEO.
	 * @param int    $files    How many files.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @return Generator<int, string>
	 * @throws InvalidArgumentException When the family, the number of files or the home URL is not valid.
	 */
	private static function index_pieces( string $family, int $files, string $home_url, bool $pretty ): Generator {
		for ( $page = 1; $page <= $files; ++$page ) {
			yield Xml::index_entry( Route::file( $family, $page )->url( $home_url, $pretty ) );
		}
	}

	/**
	 * Writes a whole document to a spool, rewound, and checks it against the bytes the writer counted.
	 *
	 * @param string   $header      The header of the document.
	 * @param iterable $pieces      The markup of each entry.
	 * @param string   $footer      The footer of the document.
	 * @param int      $max_entries The most entries the document may hold.
	 * @param int      $max_bytes   The most bytes the document may hold.
	 * @param bool     $allow_empty Whether a document without any entry is written.
	 * @throws SpecialError When an entry would take the document over a limit, the document is empty and may not be, or the spool cannot be written.
	 *
	 * @phpstan-param iterable<string> $pieces
	 */
	private static function spool( string $header, iterable $pieces, string $footer, int $max_entries, int $max_bytes, bool $allow_empty ): SplTempFileObject {
		$spool   = new SplTempFileObject( Limits::SPOOL_MEMORY );
		$written = 0;

		$emit = static function ( string $piece ) use ( $spool, &$written ): void {
			$written += self::write_all( $spool, $piece );
		};

		$total = Writer::write( $emit, $header, $pieces, $footer, $max_entries, $max_bytes, $allow_empty );

		if ( $total['bytes'] !== $written ) {
			throw SpecialError::spool();
		}

		$spool->rewind();

		return $spool;
	}

	/**
	 * Writes one piece to the spool completely.
	 *
	 * @param SplTempFileObject $spool The spool.
	 * @param string            $piece What the writer emitted.
	 * @return int The bytes of the piece, all of them written.
	 * @throws SpecialError With a fixed reason when a write fails or writes nothing.
	 */
	private static function write_all( SplTempFileObject $spool, string $piece ): int {
		$remaining = $piece;

		while ( '' !== $remaining ) {
			try {
				$written = $spool->fwrite( $remaining );
			} catch ( RuntimeException | LogicException ) {
				throw SpecialError::spool();
			}

			if ( false === $written || $written < 1 ) {
				throw SpecialError::spool();
			}

			$remaining = substr( $remaining, $written );
		}

		return strlen( $piece );
	}

	/**
	 * A 200 with a finished document spool. No length header: the bytes on the wire are for the server and its output handlers.
	 *
	 * @param SplTempFileObject     $spool   The complete document, rewound.
	 * @param string                $type    The media type, without the charset.
	 * @param array<string, string> $headers Headers added to the standard ones.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private static function xml( SplTempFileObject $spool, string $type, array $headers = array() ): array {
		return array(
			'status'  => 200,
			'headers' => array_merge(
				self::NO_CACHE,
				array(
					'Content-Type'           => $type . '; charset=UTF-8',
					'X-Content-Type-Options' => 'nosniff',
				),
				$headers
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
	 * @param string $reason The reason code, a constant of SpecialError or SourceError.
	 * @return array{status: int, headers: array<string, string>, body: SplTempFileObject|string}
	 */
	private static function unavailable( string $reason ): array {
		return self::text( 503, 'Service Unavailable', array( self::ERROR_HEADER => $reason ) );
	}

	/**
	 * The path without the front controller prefix: the home path followed by "index.php/" and something more is turned into the home path followed by
	 * that rest. Taken off once, byte for byte; nothing else of the path is touched.
	 *
	 * @param string $path      The raw request path.
	 * @param string $home_path The path of the home URL, with a leading and a trailing slash.
	 */
	private static function without_front_controller( string $path, string $home_path ): string {
		$prefix = $home_path . 'index.php/';

		return str_starts_with( $path, $prefix ) && strlen( $path ) > strlen( $prefix ) ? $home_path . substr( $path, strlen( $prefix ) ) : $path;
	}

	/**
	 * The query variables of a raw query string that an address can carry. A name is decoded as PHP decodes it, a name with "[" is an array (which the
	 * route refuses), and the last one of a repeated name wins.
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
	 * Whether a request target contains one of the words of our addresses.
	 *
	 * @param string $uri The request target as sent.
	 */
	private static function has_mark( string $uri ): bool {
		foreach ( self::MARKS as $mark ) {
			if ( str_contains( $uri, $mark ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the request is a front end page view and not an admin, ajax, cron, REST or XML-RPC request.
	 */
	private function is_front_request(): bool {
		if ( $this->read( static fn (): bool => is_admin() ) || $this->read( static fn (): bool => wp_doing_ajax() ) || $this->read( static fn (): bool => wp_doing_cron() ) ) {
			return false;
		}

		return ! ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) );
	}

	/**
	 * Whether the site uses pretty permalinks, which decides the form of every URL of the files. With a guard it is one proved call.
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
	 * Whether the site uses index permalinks: its permalink structure starts with the front controller (index.php/...). With a guard it is one proved call.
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
	 * Sends a decided answer: the status, the headers (when none went out yet) and the body, which is streamed from the spool or is a fixed text. A HEAD
	 * answer has an empty body.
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
	 * Sends a decided answer under a guard: the proof before and after the status, before and after the question whether headers went out, before and after each header, the escaping of a text and the print of it, and
	 * before and after each chunk of the body. The proof before the status is the proof of the whole prepared answer: nothing of it is published after a failed one. A refusal in the middle leaves what already went out
	 * out (a partial delivery) and sends nothing more, and the caller does not end the request.
	 *
	 * @param array          $response The answer.
	 * @param OperationGuard $guard    The proof of the operation.
	 * @throws RuntimeException With a fixed text when a proof fails or the spool cannot be read back completely.
	 *
	 * @phpstan-param array{status: int, headers: array<string, string>, body: SplTempFileObject|string} $response
	 */
	private function send_guarded( array $response, OperationGuard $guard ): void {
		$status = $response['status'];

		$guard->run(
			static function () use ( $status ): void {
				status_header( $status );
			}
		);

		if ( ! $guard->run( static fn (): bool => headers_sent() ) ) {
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
	 * Prints a spool in chunks of CHUNK_BYTES, each between its proofs, never more than the largest document of the family (FILE_BYTES; the writer already held the feed to RSS_BYTES and every file to its own entry and byte
	 * limits when the spool was written) and in a bounded number of rounds: an empty read ends the body only at the real end of the spool, and a failed read, a read that stops early or a spool longer than any document may be
	 * is a failure with a fixed text, never a loop and never a body presented as complete.
	 *
	 * @param SplTempFileObject $spool The finished document, rewound.
	 * @param OperationGuard    $guard The proof of the operation.
	 * @throws RuntimeException With a fixed text when a proof fails or the spool cannot be read back completely.
	 */
	private static function stream( SplTempFileObject $spool, OperationGuard $guard ): void {
		$sent   = 0;
		$rounds = intdiv( Limits::FILE_BYTES, self::CHUNK_BYTES ) + 2;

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

			if ( $sent > Limits::FILE_BYTES ) {
				$error = new RuntimeException( self::STREAM_FAILED );

				throw $error;
			}

			$guard->run(
				static function () use ( $chunk ): void {
					echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A finished XML or RSS document read back from its own spool: the writer escaped every value, and escaping the pieces again would corrupt it.
				}
			);
		}

		$error = new RuntimeException( self::STREAM_FAILED );

		throw $error;
	}

	/**
	 * Ends the request after an answer. With a guard the proof comes immediately before the end, and a request is never ended after a refusal.
	 *
	 * @throws RuntimeException With the fixed text of the guard when the proof before the end fails.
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
