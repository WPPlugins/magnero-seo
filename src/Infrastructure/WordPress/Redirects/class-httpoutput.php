<?php
/**
 * Front end HTTP adapter of the redirect rules: the redirect or the 410 that a stored rule asks for, and the hit it counts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use Closure;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Redirects\Preflight;
use MagneroSEO\Domain\Redirects\Request;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use Throwable;
use WP_Query;

/**
 * Answers a front end GET or HEAD request with the redirect or the "gone" of the one stored rule that applies to it, and counts that
 * answer as one hit, only while a switch it is given says so, no other full SEO plugin owns the front end (PluginInspector) and
 * the request is a plain page view. Otherwise every callback does nothing at all: it reads no clock, no repository, no setting
 * of the rules, sends no header and no body and does not end the request. Constructing the class reads nothing and hooks nothing;
 * the module calls register() once, only when it is on, and registering again changes nothing.
 *
 * One callback: template_redirect at priority 1, after the sitemap output (priority 0) and before the canonical redirect and the core
 * sitemap renderer (priority 10), so that a stored rule is answered before WordPress guesses another address. Nothing is removed
 * from anyone.
 *
 * The decision is plan(): it takes every fact as an argument and calls only the collaborators it was given, in this order, and
 * stops, without having called the next, at the first refusal:
 *  1. the context: a plain front end page view (not admin, ajax, cron, REST, XML-RPC, WP-CLI, a feed, a trackback, a preview), and the
 *     headers not yet sent; serve() collects those facts, the class reads no WordPress function in plan();
 *  2. Request::parse() of the raw method and the raw request target against the home URL and the REST prefix: GET and HEAD only,
 *     strict origin-form, no endpoint of WordPress, no special query name (see Request); the raw bytes are what the rules are
 *     matched on, never a rewritten form;
 *  3. the enabled closure (absent means off: nothing is on by default) and the ownership of the front end;
 *  4. the clock (an exact UTC "Y-m-d H:i:s", read here, as late as the decision allows; the production clock is gmdate()), then the
 *     lookup closure with the raw path, the raw query and that time (for a Repository, match(): at most two reads and no write; the
 *     preflight of item 7 calls it again, with the same time, for the later requests of a redirect chain);
 *  5. only a current answer may respond: status ok, a MatchResult that is a match, and a rule id that is a positive int. Every other
 *     outcome (no match, an invalid request, a regex error, the candidate budget, a gate that says the schema is not current, a
 *     database error, a corrupt row, an exception of the closure) passes the request on unchanged, with nothing logged and no
 *     fallback; a 410 is a match like a redirect;
 *  6. for a redirect: the location the match carries, byte for byte (status 301, 302, 307 or 308 as the rule says), must not be the
 *     request itself (Request::targets_itself(): the same canonical path and exact raw query after the fragment is cut, for a root
 *     relative location and for an absolute URL of the very origin of the home URL, default ports included), and its host must be
 *     the host of the home URL or a host of the explicit allowlist. The allowlist is the optional external hosts closure, empty by
 *     default (at most 100 entries are looked at, each one counting whether it is a host name, invalid or repeated, and the 101st is
 *     never requested; a collaborator or an iterator that fails leaves no allowlist at all): a host that a regex template produced
 *     is never allowed because it is there, and the Host header is never an authority. A location that cannot be read, or whose host is written with capitals (wp_validate_redirect() compares the host as
 *     written, so it could not be sent unchanged), is declined;
 *  7. for a redirect that passed all of that, the preflight of the chain it starts (Preflight, see below), after the original
 *     selection and the host checks and before anything is sent: it uses the same lookup closure and the same time, and any
 *     refusal of it declines the whole first response. A 410 needs no preflight.
 *
 * The answer, applied by send() only after plan() decided it, never twice for one request and never when the headers have gone out:
 *  - a redirect goes through wp_safe_redirect( location, status, "Magnero SEO" ), but only after wp_validate_redirect( location, "" )
 *    gave back exactly that location (so core's fallback, the admin URL, can never be the destination). For the length of the call
 *    three filters are added and then removed in a finally block: allowed_redirect_hosts at the highest priority returns exactly the
 *    allowed hosts of the plan (no other plugin can widen the list), wp_redirect at the highest priority returns false when an earlier
 *    filter changed the location (nothing is sent), and wp_redirect_status at the highest priority keeps the status of the rule. A
 *    filter that cancels the redirect (wp_redirect returning false) is a response that was not applied: no hit and no end. After an
 *    accepted redirect the no-cache headers are added; HEAD gets the same headers (a redirect has no body anyway).
 *  - a 410 is status_header( 410 ) with a fixed text/plain body for GET, no body for HEAD, no Location, and the same no-cache
 *    headers.
 * Nothing else is sent or printed, nothing of the request (path, query, host) is echoed, and no input is trusted for an authority.
 *
 * Hits: after a response was applied, the hit closure (for a Repository, record_hit()) is called once with the rule id and the same
 * time that selected the rule. A failure of the hit, including an exception, never replaces the response already applied. Then
 * the request is ended: by the finish closure (a native verification passes one that returns) or by exit. The class keeps a flag, so a
 * second serve() or run() of the same object never applies, counts or ends again, even when the finish closure returned.
 *
 * Collaborator failures: every injected closure (enabled, owns, clock, lookup, hit, external hosts) is run inside one guard that turns
 * an exception into a refusal (the answer a missing collaborator gives); a front end hook that runs on every page view must never be
 * the reason for a fatal error, and no failure is logged. The class does not catch anything else.
 *
 * The preflight of a chain (Preflight): the first response is the answer of the first rule and stays exactly that (its status, its
 * location, its rule id, its one hit); it is never replaced, shortened or collapsed into the end of a chain. Before it is applied the
 * location is followed through the rules the adapter would meet on the next requests, with the same lookup closure and the same
 * time (one reading of the clock serves every lookup and the hit): a loop of several rules (A to B to A, a cycle of three, a cycle
 * through fragments or through the spelling of an escape), a chain that never repeats a request but outgrows the bound of ten
 * responses (the first one included), and any hop whose lookup fails, throws, is not current, hits the candidate or regex budget or has
 * a malformed answer or rule id (no later rule is tried as a fallback) decline the whole first response: nothing is sent, counted or
 * ended. A chain that ends in no match, in a 410, in another origin, outside the home path or in an excluded endpoint is allowed; a
 * 410 at a later hop does not replace the first redirect, and only the rule of the first response is counted. The preflight costs at
 * most ten more lookups for a request, so at most eleven, each with the bound of the lookup itself (for a Repository at most two
 * SELECT statements and 509 rows, so at most 22 statements and 5599 rows for a request); that is a bound on the work of the
 * database, not on the wall-clock time. It reads the rules once, at that moment: it is a snapshot, not a transaction, and a rule
 * that changes afterwards can make the chain different when it is really followed. Which locations it follows, and the rest of its
 * limits, are in Preflight and Request::follow(). A location of another origin is not followed (its first hop still needs the
 * explicit allowlist above); that says nothing about the external address.
 *
 * What the class does not do: it manages no conflict between rules for an administrator (the admin side has its own Resolver
 * simulation), so RDR-05 is not complete with it. It writes no option, transient, cache, file, table, cron event or log line, logs no
 * 404, checks no capability, adds no REST route and no screen. The bootstrap wires it: it builds this output over the repository of
 * the rules and hands it to the redirect module, which the registry registers only while the stored setting "redirects_enabled" is
 * exactly true (an opt-in, false by default); the optional external hosts closure it passes is the stored "redirects_allowed_hosts"
 * (empty by default). This class reads neither setting itself, only the closures it was given.
 *
 * The raw request: serve() reads REQUEST_METHOD and REQUEST_URI from $_SERVER and gives them to plan() as the server received them.
 * WordPress adds slashes to $_SERVER before the plugins run (wp_magic_quotes()); wp_unslash() is the exact inverse of that and the
 * only thing done to the two values, which is what makes "raw" the bytes of the request (an apostrophe in a path is an apostrophe).
 * Request still refuses a backslash, so a request that really holds one is not read.
 *
 * @phpstan-type Plan array{kind: string, status: int, location: string, method: string, rule_id: int, now: string, hosts: string[]}
 */
final class HttpOutput {

	public const KIND_REDIRECT = 'redirect';
	public const KIND_GONE     = 'gone';

	/**
	 * The priority of the template_redirect callback.
	 */
	public const PRIORITY = 1;

	/**
	 * The X-Redirect-By value of a redirect.
	 */
	public const REDIRECT_BY = 'Magnero SEO';

	/**
	 * The fixed body of a 410 for GET.
	 */
	public const GONE_BODY = 'Gone';

	/**
	 * The most entries of the explicit allowlist that are looked at: every entry counts, valid or not, and the next one is never
	 * asked of the iterator.
	 */
	public const MAX_ALLOWED_HOSTS = 100;

	/**
	 * The no-cache headers of an accepted response, the ones WordPress sends for nocache_headers().
	 */
	private const NO_CACHE = array(
		'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
		'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
		'Pragma'        => 'no-cache',
	);

	/**
	 * A host name of an allowlist: dot separated labels of letters, digits and inner hyphens.
	 */
	private const HOST_NAME = '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/D';

	/**
	 * Whether a response was applied by this object (it serves one request).
	 *
	 * @var bool
	 */
	private bool $served = false;

	/**
	 * Creates the output. Nothing is read, hooked or called here.
	 *
	 * @param PluginInspector $inspector      Detector of other SEO plugins: no other full SEO plugin may own the front end.
	 * @param Closure         $lookup         Given the raw path, the raw query and the UTC time, gives the answer of Repository::match() (an array with status, result and rule_id).
	 * @param Closure         $hit            Given the rule id and the UTC time, counts one hit (Repository::record_hit()); its answer is not looked at.
	 * @param Closure|null    $enabled        Gives true while the redirects are on; null (or anything but true) means off.
	 * @param Closure|null    $finish         Ends the request after a response was applied and counted; null for the real exit. A verification passes a closure that returns.
	 * @param Closure|null    $clock          Gives the current UTC time as an exact "Y-m-d H:i:s" text; null for gmdate().
	 * @param Closure|null    $external_hosts Gives the explicit allowlist of external host names (an iterable of texts); null for none.
	 */
	public function __construct(
		private readonly PluginInspector $inspector,
		private readonly Closure $lookup,
		private readonly Closure $hit,
		private readonly ?Closure $enabled = null,
		private readonly ?Closure $finish = null,
		private readonly ?Closure $clock = null,
		private readonly ?Closure $external_hosts = null,
	) {
	}

	/**
	 * An output over an accepted repository: the lookup is its match() and the hit is its record_hit(), and nothing else of it is used.
	 *
	 * @param Repository      $repository     The repository of the site.
	 * @param PluginInspector $inspector      Detector of other SEO plugins.
	 * @param Closure|null    $enabled        Gives true while the redirects are on; null means off.
	 * @param Closure|null    $finish         Ends the request after a response; null for the real exit.
	 * @param Closure|null    $clock          Gives the current UTC time as "Y-m-d H:i:s"; null for gmdate().
	 * @param Closure|null    $external_hosts Gives the explicit allowlist of external host names; null for none.
	 */
	public static function for_repository( Repository $repository, PluginInspector $inspector, ?Closure $enabled = null, ?Closure $finish = null, ?Closure $clock = null, ?Closure $external_hosts = null ): self {
		return new self(
			$inspector,
			static fn ( string $path, string $query, string $now ): array => $repository->match( $path, $query, $now ),
			static fn ( int $id, string $now ): array => $repository->record_hit( $id, $now ),
			$enabled,
			$finish,
			$clock,
			$external_hosts
		);
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), self::PRIORITY );
	}

	/**
	 * Answers the request when a rule applies and ends it, or does nothing at all. The cheapest checks come first: a request that is
	 * not a plain front end page view never reads a setting, the clock or the repository.
	 */
	public function serve(): void {
		if ( $this->served || ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) || ! self::is_front_request() ) {
			return;
		}

		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		$this->run( $method, $uri, home_url( '/' ), rest_get_url_prefix(), true, headers_sent(), fn (): bool => $this->inspector->owns_frontend() );
	}

	/**
	 * Decides, applies, counts and ends: the whole of serve() after the facts are collected. Public so that a verification can give
	 * the facts itself; the unit tests give a sender that records what would have been sent.
	 *
	 * @param mixed        $method       The request method as received, any type.
	 * @param mixed        $uri          The request target as received, any type.
	 * @param string       $home_url     The absolute home URL with its path.
	 * @param string       $rest_prefix  The REST prefix of the site, "" for none.
	 * @param bool         $supported    Whether the request is a plain front end page view.
	 * @param bool         $headers_sent Whether the headers have gone out already.
	 * @param Closure      $owns         Gives true when no other full SEO plugin owns the front end; called only when the decision gets that far.
	 * @param Closure|null $sender       Applies a plan and gives true only when the response really was applied; null for send(), which uses WordPress.
	 * @return bool Whether a response was applied (and counted, and the finish closure returned).
	 */
	public function run( mixed $method, mixed $uri, string $home_url, string $rest_prefix, bool $supported, bool $headers_sent, Closure $owns, ?Closure $sender = null ): bool {
		if ( $this->served ) {
			return false;
		}

		$plan = $this->plan( $method, $uri, $home_url, $rest_prefix, $supported, $headers_sent, $owns );

		if ( null === $plan ) {
			return false;
		}

		$applied = null === $sender ? $this->send( $plan ) : $sender( $plan );

		if ( true !== $applied ) {
			return false;
		}

		// From here on this object has answered its request: nothing is applied, counted or ended a second time.
		$this->served = true;

		$this->guarded( fn (): mixed => ( $this->hit )( $plan['rule_id'], $plan['now'] ), null );
		$this->end();

		return true;
	}

	/**
	 * The decision of a request, without sending anything (see the class comment for the order and the refusals).
	 *
	 * @param mixed   $method       The request method as received, any type.
	 * @param mixed   $uri          The request target as received, any type.
	 * @param string  $home_url     The absolute home URL with its path.
	 * @param string  $rest_prefix  The REST prefix of the site, "" for none.
	 * @param bool    $supported    Whether the request is a plain front end page view.
	 * @param bool    $headers_sent Whether the headers have gone out already.
	 * @param Closure $owns         Gives true when no other full SEO plugin owns the front end.
	 * @return Plan|null The answer to apply, or null to leave the request alone.
	 */
	public function plan( mixed $method, mixed $uri, string $home_url, string $rest_prefix, bool $supported, bool $headers_sent, Closure $owns ): ?array {
		if ( ! $supported || $headers_sent ) {
			return null;
		}

		$request = Request::parse( $method, $uri, $home_url, $rest_prefix );

		if ( null === $request || true !== $this->guarded( $this->enabled ?? static fn (): bool => false, false ) || true !== $this->guarded( $owns, false ) ) {
			return null;
		}

		$now = $this->guarded( $this->clock ?? static fn (): string => gmdate( 'Y-m-d H:i:s' ), null );

		if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return null;
		}

		$answer = $this->guarded( fn (): mixed => ( $this->lookup )( $request->path, $request->query, $now ), null );
		$result = is_array( $answer ) ? ( $answer['result'] ?? null ) : null;
		$id     = is_array( $answer ) ? ( $answer['rule_id'] ?? null ) : null;

		if ( Repository::OK !== ( $answer['status'] ?? null ) || ! $result instanceof MatchResult || ! $result->is_match() || ! is_int( $id ) || $id < 1 ) {
			return null;
		}

		$plan = array(
			'kind'     => $result->is_gone() ? self::KIND_GONE : self::KIND_REDIRECT,
			'status'   => $result->status,
			'location' => $result->is_gone() ? '' : $result->location,
			'method'   => $request->method,
			'rule_id'  => $id,
			'now'      => $now,
			'hosts'    => array( $request->home_host ),
		);

		if ( self::KIND_GONE === $plan['kind'] ) {
			return $plan;
		}

		$hosts = $this->allowed_hosts( $request, $plan['location'] );

		if ( null === $hosts || $request->targets_itself( $plan['location'] ) || ! $this->chain_is_allowed( $request, $result, $id, $now ) ) {
			return null;
		}

		$plan['hosts'] = $hosts;

		return $plan;
	}

	/**
	 * Whether the chain that the first answer starts passes the preflight: it uses the lookup closure of the output and the time that
	 * selected the first rule. Anything but an explicit "allowed" of the audit, including a failure of the audit itself, says no.
	 *
	 * @param Request     $request The request.
	 * @param MatchResult $first   The first answer, a redirect.
	 * @param int         $id      The id of the first rule.
	 * @param string      $now     The UTC time of the request.
	 */
	private function chain_is_allowed( Request $request, MatchResult $first, int $id, string $now ): bool {
		$verdict = $this->guarded( fn (): mixed => Preflight::check( $request, $first, $id, $now, $this->lookup ), null );

		return is_array( $verdict ) && true === ( $verdict['allowed'] ?? null );
	}

	/**
	 * The hosts a location may go to: the home host, and the host of the location when the explicit allowlist names it; null when the
	 * location cannot be read, its host is written with capitals (WordPress would not send it unchanged) or its host is neither.
	 *
	 * @param Request $request  The request.
	 * @param string  $location The location of the match.
	 * @return string[]|null
	 */
	private function allowed_hosts( Request $request, string $location ): ?array {
		$host = Request::host_of( $location );

		// WordPress compares the host of a redirect as it is written: a host in capitals could not be sent unchanged.
		if ( null === $host || strtolower( $host ) !== $host ) {
			return null;
		}

		if ( '' === $host || $request->home_host === $host ) {
			return array( $request->home_host );
		}

		return in_array( $host, $this->allowlist(), true ) ? array( $request->home_host, $host ) : null;
	}

	/**
	 * The explicit allowlist of external hosts: lower case host names. At most MAX_ALLOWED_HOSTS entries are looked at, and every
	 * entry counts, a valid host, an invalid one and a repeated one alike; the entry after the last one is never asked of the
	 * iterator. What is not a host name is not on the list. The whole reading (the call of the collaborator and the walk through
	 * what it gave, which for a generator is where its code runs) is one guarded step: when the collaborator, or the traversal, fails,
	 * the allowlist is empty, never the part of it that was read before the failure. Empty also when there is none.
	 *
	 * @return string[]
	 */
	private function allowlist(): array {
		$source = $this->external_hosts;

		if ( null === $source ) {
			return array();
		}

		$hosts = $this->guarded( static fn (): mixed => self::read_hosts( $source() ), null );

		return is_array( $hosts ) ? $hosts : array();
	}

	/**
	 * The host names of an allowlist as the collaborator gave it, in the bounds of allowlist(): the count is of the entries looked at,
	 * and the loop leaves right after the last permitted one, before the iterator is asked for another.
	 *
	 * @param mixed $given What the collaborator gave: an iterable of texts, anything else is no allowlist.
	 * @return string[]
	 */
	private static function read_hosts( mixed $given ): array {
		$hosts = array();
		$seen  = 0;

		if ( ! is_iterable( $given ) ) {
			return $hosts;
		}

		foreach ( $given as $host ) {
			$name = is_string( $host ) ? strtolower( $host ) : '';

			if ( '' !== $name && strlen( $name ) <= 253 && 1 === preg_match( self::HOST_NAME, $name ) ) {
				$hosts[] = $name;
			}

			++$seen;

			if ( $seen >= self::MAX_ALLOWED_HOSTS ) {
				break;
			}
		}

		return $hosts;
	}

	/**
	 * Runs a collaborator, and gives the fallback instead of its answer when it throws (nothing is logged).
	 *
	 * @param Closure $call     The collaborator.
	 * @param mixed   $fallback The answer of a collaborator that failed.
	 */
	private function guarded( Closure $call, mixed $fallback ): mixed {
		try {
			return $call();
		} catch ( Throwable ) {
			return $fallback;
		}
	}

	/**
	 * Applies a plan with WordPress: true only when the response really was applied.
	 *
	 * @param array<string, mixed> $plan The plan.
	 * @phpstan-param Plan $plan
	 */
	private function send( array $plan ): bool {
		if ( headers_sent() ) {
			return false;
		}

		return self::KIND_GONE === $plan['kind'] ? self::send_gone( $plan ) : self::send_redirect( $plan );
	}

	/**
	 * A redirect through wp_safe_redirect(), with the location exactly as the rule gave it (see the class comment).
	 *
	 * @param array<string, mixed> $plan The plan of a redirect.
	 * @phpstan-param Plan $plan
	 */
	private static function send_redirect( array $plan ): bool {
		$location = $plan['location'];
		$status   = $plan['status'];
		$hosts    = $plan['hosts'];

		$allow   = static fn (): array => $hosts;
		$observe = static fn ( mixed $url, mixed $code = 0 ): mixed => $location === $url && $status === $code ? $url : false;
		$keep    = static fn (): int => $status;

		add_filter( 'allowed_redirect_hosts', $allow, PHP_INT_MAX );
		add_filter( 'wp_redirect', $observe, PHP_INT_MAX, 2 );
		add_filter( 'wp_redirect_status', $keep, PHP_INT_MAX );

		try {
			// Core would send the admin URL instead of a location it refuses; that fallback is never wanted, so the location has to
			// survive the validation unchanged before anything is sent.
			if ( wp_validate_redirect( $location, '' ) !== $location ) {
				return false;
			}

			$sent = wp_safe_redirect( $location, $status, self::REDIRECT_BY );
		} finally {
			remove_filter( 'wp_redirect_status', $keep, PHP_INT_MAX );
			remove_filter( 'wp_redirect', $observe, PHP_INT_MAX );
			remove_filter( 'allowed_redirect_hosts', $allow, PHP_INT_MAX );
		}

		if ( true !== $sent ) {
			return false;
		}

		self::send_no_cache();

		return true;
	}

	/**
	 * A 410: the status, the fixed text for GET, nothing for HEAD, no Location.
	 *
	 * @param array<string, mixed> $plan The plan of a 410.
	 * @phpstan-param Plan $plan
	 */
	private static function send_gone( array $plan ): bool {
		status_header( 410 );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=UTF-8', true );
			header( 'X-Content-Type-Options: nosniff', true );
		}

		self::send_no_cache();

		if ( 'GET' === $plan['method'] ) {
			echo esc_html( self::GONE_BODY );
		}

		return true;
	}

	/**
	 * The no-cache headers of an accepted response.
	 */
	private static function send_no_cache(): void {
		if ( headers_sent() ) {
			return;
		}

		foreach ( self::NO_CACHE as $name => $value ) {
			header( $name . ': ' . $value, true );
		}
	}

	/**
	 * Ends the request after a response.
	 */
	private function end(): void {
		if ( null !== $this->finish ) {
			( $this->finish )();

			return;
		}

		exit;
	}

	/**
	 * Whether the request is a plain front end page view: not an admin, ajax, cron, REST, XML-RPC or WP-CLI request, and not a feed, a
	 * trackback, a preview or a customizer preview.
	 */
	private static function is_front_request(): bool {
		global $wp_query;

		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! $wp_query instanceof WP_Query ) {
			return false;
		}

		foreach ( array( 'REST_REQUEST', 'XMLRPC_REQUEST', 'WP_CLI' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				return false;
			}
		}

		return ! ( is_feed() || is_trackback() || is_preview() || is_customize_preview() );
	}
}
