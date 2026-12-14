<?php
/**
 * The one place that operates the diagnostics: the screen and the tools both call these methods, under the same rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use Closure;
use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Analysis\Audit\IgnoreList;
use MagneroSEO\Domain\Crawler\Budget as NetBudget;
use MagneroSEO\Domain\Crawler\RobotsRules;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Domain\Diagnostics\Config;
use MagneroSEO\Domain\Diagnostics\Consistency;
use MagneroSEO\Domain\Diagnostics\Finding;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\LiveState;
use MagneroSEO\Domain\Diagnostics\Membership;
use MagneroSEO\Domain\Diagnostics\Result;
use MagneroSEO\Domain\Diagnostics\Results;
use MagneroSEO\Domain\Diagnostics\RobotsComposer;
use MagneroSEO\Domain\Diagnostics\RobotsReader;
use MagneroSEO\Domain\Diagnostics\RulesDocument;
use MagneroSEO\Domain\Diagnostics\Status;
use MagneroSEO\Domain\Diagnostics\VirtualRules;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Crawler\Rights;
use MagneroSEO\Infrastructure\WordPress\Crawler\Store;
use MagneroSEO\Infrastructure\WordPress\Schema\VisibleBreadcrumbs;
use WP_Post;

/**
 * Switch, author the virtual robots.txt rules (preview, save, restore, import from an address), check the served robots.txt and sitemaps, check one page, run the live audit phase
 * and read the results, with no transport of its own: the admin screen and the MCP tools call the same methods under the same rules. Every method asks WHO is asking first (the
 * current person, never a parameter) and answers "forbidden" before it reads or changes anything:
 *
 *  - reading the state needs the REPORTS or the CONTENT permission; the site level parts (the authored rules, the served robots.txt and sitemap observations, the example pages
 *    of a finding) only the site permission, and the findings of an object only for the person who may edit that object;
 *  - everything that changes the site (the switches, the rules, the import, a run of the live phase, an explicit check of the robots.txt or the sitemaps) needs the site permission
 *    (the SECURITY permission, which only an administrator holds) AND the WordPress right "manage_options". One page may be checked by anybody who may edit it (the content
 *    permission and the right on that very post), while the module and the opt-in are on;
 *  - nothing sends unless the module is on AND the explicit opt-in to requests is on AND this server can make a pinned, verified request AND the person asked for it by name:
 *    a screen, a status, a history or a settings call never starts a request, a job or an event (the construction of this class reads and writes nothing).
 *
 * Every change names the revision of what it changes (a stored document at another revision is refused as stale and nothing is written, restore included); a change that
 * replaces authored text or sends something needs the explicit confirmation of the caller, and a dry run judges and previews exactly as a real call and writes nothing and sends
 * nothing. A queued job of another type is never visible, cancellable or retryable here. The answer carries counters, fixed words and cleaned values, never a body, a header or a
 * message of a server.
 *
 * An explicit check of the robots.txt or of the sitemaps stores the epoch of the gate it was requested under with its observation, and publishes its response only while the module and the opt-in
 * are still on under that epoch (a response that arrives after a switch is answered with its reason and stores nothing); the screen compares the epoch each observation carries with the current
 * one and shows an observation of another epoch as an older one.
 */
final class Management {

	/**
	 * Creates the service.
	 *
	 * @param Store            $config    The stored configuration.
	 * @param Store            $rules     The stored authored rules.
	 * @param Store            $state     The stored live state.
	 * @param Store            $results   The stored observations.
	 * @param Store            $members   The stored sitemap digests.
	 * @param Requester        $requester The one place that sends.
	 * @param Observer         $observer  The observer of a page.
	 * @param Probes           $probes    The probes of the site as a whole.
	 * @param RobotsPreview    $preview   The generated robots.txt and the physical file hint.
	 * @param Inventory        $inventory The sitemap endpoints.
	 * @param ExpectedReader   $expected  What the product decided about an object.
	 * @param NoindexConflicts $conflicts The warning about a noindex page that robots.txt keeps away from crawlers.
	 * @param LiveQueue        $queue     The live phase inside the shared queue.
	 * @param AuditService     $audit     The audit service (the ignore list, the stored audit).
	 * @param Rights           $rights    Who may do what.
	 * @param Context          $context   The time and the random source.
	 * @param Closure          $manage    Takes a user ID and returns whether that user holds the WordPress right "manage_options".
	 * @param Closure|null     $trail     Returns the visible breadcrumb service, null when it is not wired.
	 *
	 * @phpstan-param Store<Config>        $config
	 * @phpstan-param Store<RulesDocument> $rules
	 * @phpstan-param Store<LiveState>     $state
	 * @phpstan-param Store<Results>       $results
	 * @phpstan-param Store<Membership>    $members
	 * @phpstan-param Closure(int): bool $manage
	 * @phpstan-param (Closure(): VisibleBreadcrumbs)|null $trail
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $rules,
		private readonly Store $state,
		private readonly Store $results,
		private readonly Store $members,
		private readonly Requester $requester,
		private readonly Observer $observer,
		private readonly Probes $probes,
		private readonly RobotsPreview $preview,
		private readonly Inventory $inventory,
		private readonly ExpectedReader $expected,
		private readonly NoindexConflicts $conflicts,
		private readonly LiveQueue $queue,
		private readonly AuditService $audit,
		private readonly Rights $rights,
		private readonly Context $context,
		private readonly Closure $manage,
		private readonly ?Closure $trail = null,
	) {
	}

	/**
	 * What the screen and the tools may show; null when the caller may not look at the diagnostics. Nothing is sent to any server and nothing is scheduled.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		$user = $this->rights->user();

		if ( ! $this->rights->reports( $user ) ) {
			return null;
		}

		$site    = $this->is_site( $user );
		$cfg     = $this->config->read();
		$config  = $cfg['document'] instanceof Config ? $cfg['document'] : Config::defaults();
		$problem = $this->requester->unsupported();
		$results = $this->results->read()['document'];
		$results = $results instanceof Results ? $results : Results::defaults();
		$live    = $this->state->read()['document'];
		$live    = $live instanceof LiveState ? $live : LiveState::defaults();
		$members = $this->members->read()['document'];
		$members = $members instanceof Membership ? $members : Membership::defaults();
		$job     = $this->queue->service()->status()->latest( LiveHandler::TYPE );
		$answer  = array(
			'scope'        => $site ? 'site' : 'own',
			'config_state' => $cfg['state'],
			'config'       => array(
				'revision'    => $config->revision,
				'enabled'     => $config->enabled,
				'http'        => $config->http,
				'gap'         => $config->gap,
				'breadcrumbs' => array(
					'on'        => $config->crumbs,
					'home'      => $config->home,
					'separator' => $config->separator,
				),
			),
			'transport'    => array(
				'supported' => '' === $problem,
				'reason'    => $problem,
			),
			'limits'       => Limits::to_array(),
			'checks'       => $this->checks( $config, $problem, $results, $live, $site ),
			'stored'       => $this->stored(),
			'live'         => $this->live_view( $live, $job, $results, $config, $site ),
		);

		if ( ! $site ) {
			return $answer;
		}

		$answer['robots']   = $this->robots_view( $results );
		$answer['sitemaps'] = $this->sitemap_view( $results, $members );

		return $answer;
	}

	/**
	 * Switches the module and the opt-in to requests on or off and sets the gap between two request starts to one origin. Giving the opt-in needs the explicit confirmation.
	 *
	 * @param bool|null $enabled  The module switch, null to leave it.
	 * @param bool|null $http     The opt-in to requests, null to leave it.
	 * @param int|null  $gap      Seconds between two request starts to one origin, null to leave it.
	 * @param int       $revision The revision of the configuration the caller based the change on.
	 * @param bool      $confirm  Whether the caller explicitly confirms the opt-in.
	 */
	public function configure( ?bool $enabled, ?bool $http, ?int $gap, int $revision, bool $confirm ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $enabled && null === $http && null === $gap ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		if ( null !== $gap && ( $gap < Limits::GAP_MIN || $gap > Limits::GAP_MAX ) ) {
			return new Result( Result::INVALID, 'gap' );
		}

		if ( true === $http && ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		if ( true === $http ) {
			$problem = $this->requester->unsupported();

			if ( '' !== $problem ) {
				return new Result( Result::UNAVAILABLE, Status::is_word( $problem ) ? $problem : 'unsupported_transport' );
			}
		}

		return $this->change_config(
			$revision,
			static function ( Config $current ) use ( $enabled, $http, $gap ): Config {
				$next = $current;

				if ( null !== $enabled && $enabled !== $next->enabled ) {
					$next = $next->with_enabled( $enabled );
				}

				if ( null !== $http && $http !== $next->http ) {
					$next = $next->with_http( $http );
				}

				return null !== $gap && $gap !== $next->gap ? $next->with_gap( $gap ) : $next;
			}
		);
	}

	/**
	 * Changes the choices of the visible breadcrumb: its own switch (off by default), the home label and the separator.
	 *
	 * @param bool   $on        The switch.
	 * @param string $home      The home label, empty for the default word.
	 * @param string $separator The separator.
	 * @param int    $revision  The revision of the configuration the caller based the change on.
	 */
	public function crumbs( bool $on, string $home, string $separator, int $revision ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$home      = trim( $home );
		$separator = '' === trim( $separator ) ? Config::DEFAULT_SEPARATOR : trim( $separator );

		if ( ! Config::label_ok( $home, Limits::LABEL_CHARS, true ) ) {
			return new Result( Result::INVALID, 'home' );
		}

		if ( ! Config::label_ok( $separator, Limits::SEPARATOR_CHARS, false ) ) {
			return new Result( Result::INVALID, 'separator' );
		}

		return $this->change_config( $revision, static fn ( Config $current ): Config => $current->with_crumbs( $on, $home, $separator ) );
	}

	/**
	 * The authored rules and their kept revisions, for administrators.
	 *
	 * @return array<string, mixed>|null
	 */
	public function rules_state(): ?array {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return null;
		}

		$read = $this->rules->read();
		$doc  = $read['document'];

		if ( ! $doc instanceof RulesDocument ) {
			return array(
				'state'    => $read['state'],
				'revision' => 0,
			);
		}

		return array(
			'state'    => $read['state'],
			'revision' => $doc->revision,
			'text'     => $doc->rules,
			'bytes'    => strlen( $doc->rules ),
			'at'       => $doc->at,
			'user'     => $doc->user,
			'how'      => $doc->how,
			'digest'   => $doc->current()->digest(),
			'history'  => array_map(
				static fn ( array $entry ): array => array(
					'rev'   => $entry['rev'],
					'at'    => $entry['at'],
					'user'  => $entry['user'],
					'how'   => $entry['how'],
					'bytes' => strlen( $entry['text'] ),
				),
				$doc->history
			),
		);
	}

	/**
	 * Judges an authored text and shows what the robots.txt would be with it, without writing anything: the issues of the grammar, the text that would be generated, and whether a
	 * noindex page of the stored audit would be kept away from crawlers by it (the three answers of NoindexConflicts: a conflict, none found, or unknown).
	 *
	 * @param string $text The authored text.
	 */
	public function rules_preview( string $text ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->judge_rules( $text, $this->rules_revision() );
	}

	/**
	 * Makes an authored text the current rules (a new revision; the one it replaces is kept in the history, at most twenty). It needs the revision the caller read and the explicit
	 * confirmation, writes only the option of the rules (never a file, never an .htaccess) and never reads anything from a request but its arguments.
	 *
	 * @param string $text     The authored text.
	 * @param int    $revision The revision of the rules the caller based the change on.
	 * @param bool   $dry      Whether to judge and preview only.
	 * @param bool   $confirm  Whether the caller explicitly confirms the change.
	 */
	public function rules_save( string $text, int $revision, bool $dry, bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$judged = $this->judge_rules( $text, $revision );

		if ( $dry || ! $judged->ok() ) {
			return $judged;
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm', $judged->revision );
		}

		$parsed = VirtualRules::parse( $text );

		if ( null === $parsed['rules'] ) {
			return new Result( Result::INVALID, 'rules' );
		}

		return $this->write_rules( $parsed['rules'], $revision, 'save' );
	}

	/**
	 * Makes the text of an earlier revision current again, as a NEW revision. It needs the revision the caller read (not the one it restores) and the explicit confirmation.
	 *
	 * @param int  $rev      The revision number of the kept state.
	 * @param int  $revision The revision of the rules the caller based the change on.
	 * @param bool $dry      Whether to judge and preview only.
	 * @param bool $confirm  Whether the caller explicitly confirms the change.
	 */
	public function rules_restore( int $rev, int $revision, bool $dry, bool $confirm ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$read = $this->rules->read();
		$doc  = $read['document'];

		if ( ! $doc instanceof RulesDocument ) {
			return new Result( Result::BLOCKED, 'rules' );
		}

		if ( $doc->revision !== $revision ) {
			return new Result( Result::STALE, 'revision', $doc->revision );
		}

		$entry = $doc->entry( $rev );

		if ( null === $entry ) {
			return new Result( Result::NOT_FOUND, 'revision', $doc->revision );
		}

		if ( $entry['text'] === $doc->rules ) {
			return new Result( Result::NOTHING, 'same', $doc->revision );
		}

		$judged = $this->judge_rules( $entry['text'], $revision );

		if ( $dry || ! $judged->ok() ) {
			return $judged;
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm', $doc->revision );
		}

		$now  = $this->context->now();
		$user = $this->rights->user();
		$done = false;
		$res  = $this->rules->update(
			static function ( RulesDocument $current ) use ( $revision, $rev, $now, $user, &$done ): ?RulesDocument {
				if ( $current->revision !== $revision ) {
					$done = false;

					return null;
				}

				$next = $current->restore( $rev, $now, $user );
				$done = null !== $next;

				return $next;
			}
		);

		return $this->written( $res, $done );
	}

	/**
	 * Fetches the robots.txt of an address a person named, for a PREVIEW only: it never writes the rules. The request goes through the pinned fetcher of the link checker (http or
	 * https on the standard port, every address of the name judged, the certificate verified, no proxy, no cookie, no credential, at most five redirects each judged again), the
	 * decompressed body is at most 512 KiB, and the text must fit the whole grammar and 64 KiB: anything else is refused whole. The preview is kept for fifteen minutes under its
	 * digest; applying it needs that digest, the revision of the rules and the confirmation, and asks the rights again.
	 *
	 * @param string $url     The address of the robots.txt to read.
	 * @param bool   $confirm Whether the caller explicitly confirms the request.
	 */
	public function import_preview( string $url, bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$target = Target::parse( trim( $url ) );

		if ( is_string( $target ) ) {
			return new Result( Result::INVALID, 'url', 0, array( 'reason' => $target ) );
		}

		$begun = $this->begin( $user, null, null );

		if ( $begun instanceof Result ) {
			return $begun;
		}

		try {
			$got = $this->observer->fetch( $target->url(), PageFetcher::ROBOTS, $begun, false );
		} finally {
			$this->requester->release_lease( $begun->token );
		}

		if ( ! $got['ok'] ) {
			return $this->stopped( $got['error'], $got['wait'] );
		}

		if ( '' !== $got['chain_end'] || $got['status'] < 200 || $got['status'] >= 300 ) {
			return new Result( Result::FAILED, '' !== $got['chain_end'] ? 'redirect' : 'status', 0, array( 'status' => $got['status'] ) );
		}

		if ( $got['truncated'] || strlen( $got['body'] ) > Limits::IMPORT_BYTES ) {
			return new Result( Result::INVALID, 'too_large' );
		}

		$parsed = VirtualRules::parse( $got['body'] );

		if ( null === $parsed['rules'] ) {
			return new Result( Result::INVALID, 'rules', 0, array( 'issues' => $parsed['issues'] ) );
		}

		$rules = $parsed['rules'];
		$now   = $this->context->now();
		$host  = $target->host;
		$keep  = array(
			'd'    => $rules->digest(),
			'at'   => $now,
			'user' => $user,
			'text' => $rules->text,
			'src'  => strlen( $host ) <= 253 && 1 === preg_match( '/\A[a-z0-9.\-:]*\z/D', $host ) ? $host : '',
			'n'    => strlen( $got['body'] ),
		);
		$res   = $this->state->update( static fn ( LiveState $current ): LiveState => $current->with_preview( $keep ) );

		if ( ! Store::settled( $res['status'] ) ) {
			return new Result( Store::BLOCKED === $res['status'] ? Result::BLOCKED : Result::FAILED, 'state' );
		}

		return new Result(
			Result::OK,
			'preview',
			$this->rules_revision(),
			array(
				'digest'     => $rules->digest(),
				'bytes'      => strlen( $rules->text ),
				'directives' => $rules->directives,
				'host'       => $keep['src'],
				'valid_for'  => Limits::PREVIEW_TTL,
				'text'       => $rules->text,
			)
		);
	}

	/**
	 * Makes the previewed import the current rules (a new revision). It needs the digest of the preview (valid for fifteen minutes, for the same person), the revision of the rules
	 * and the confirmation; the right is asked again and nothing is fetched.
	 *
	 * @param string $digest   The digest the preview returned.
	 * @param int    $revision The revision of the rules the caller based the change on.
	 * @param bool   $dry      Whether to judge only.
	 * @param bool   $confirm  Whether the caller explicitly confirms the change.
	 */
	public function import_apply( string $digest, int $revision, bool $dry, bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$state   = $this->state->read()['document'];
		$preview = $state instanceof LiveState ? $state->preview_at( $this->context->now() ) : null;

		if ( null === $preview || $preview['user'] !== $user || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $digest ) || ! hash_equals( $preview['d'], $digest ) ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		$rules = VirtualRules::from_stored( $preview['text'] );

		if ( null === $rules || ! hash_equals( $rules->digest(), $digest ) ) {
			return new Result( Result::INVALID, 'preview' );
		}

		$judged = $this->judge_rules( $rules->text, $revision );

		if ( $dry || ! $judged->ok() ) {
			return $judged;
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm', $judged->revision );
		}

		$written = $this->write_rules( $rules, $revision, 'import' );

		if ( $written->ok() ) {
			$this->state->update( static fn ( LiveState $current ): ?LiveState => null === $current->preview ? null : $current->with_preview( null ) );
		}

		return $written;
	}

	/**
	 * Requests the robots.txt that is really served at the root of the home origin and judges it. It sends one request (at most five with its redirects).
	 *
	 * @param bool $confirm Whether the caller explicitly confirms the request.
	 */
	public function check_robots( bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$busy = $this->live_running();

		if ( null !== $busy ) {
			return $busy;
		}

		$origin = self::home_origin();
		$begun  = $this->begin( $user, $origin, null );

		if ( $begun instanceof Result ) {
			return $begun;
		}

		$config = $this->config->read()['document'];
		$rules  = $this->rules->read( false )['document'];

		try {
			$out = $this->probes->robots( $begun, $rules instanceof RulesDocument ? $rules->current() : VirtualRules::empty(), $config instanceof Config && $config->enabled );
		} finally {
			$this->requester->release_lease( $begun->token );
		}

		if ( '' !== $out['stopped'] ) {
			return $this->stopped( $out['stopped'], $out['wait'] );
		}

		// The response arrived after a wait on the network: it is published only while the module and the opt-in are still on under the epoch it was requested under.
		$changed = $this->changed_since( $begun );

		if ( null !== $changed ) {
			return $changed;
		}

		$observation = $out['observation'];
		$kept        = false;
		$res         = $this->results->update(
			static function ( Results $current ) use ( $observation, &$kept ): ?Results {
				$next = $current->with_robots( $observation );
				$kept = $next !== $current;

				return $kept ? $next : null;
			}
		);

		// An observation the stored row cannot take (too large, or the row cannot be used) is said so: a request was sent but nothing was recorded.
		if ( ! $kept || ! Store::settled( $res['status'] ) ) {
			return new Result( Store::BLOCKED === $res['status'] ? Result::BLOCKED : Result::FAILED, 'results' );
		}

		return new Result( Result::OK, 'checked', 0, array( 'robots' => self::public_observation( $observation ) ) );
	}

	/**
	 * Requests the index of every sitemap the product is expected to serve (a map that is not served is not requested) and judges what came back. It never scans the child files:
	 * that is the job of the live phase.
	 *
	 * @param bool $confirm Whether the caller explicitly confirms the request.
	 */
	public function check_sitemaps( bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$busy = $this->live_running();

		if ( null !== $busy ) {
			return $busy;
		}

		$begun = $this->begin( $user, self::home_origin(), null );

		if ( $begun instanceof Result ) {
			return $begun;
		}

		$entries  = array();
		$findings = array();
		$stopped  = '';
		$wait     = 0;

		try {
			foreach ( $this->inventory->endpoints() as $endpoint ) {
				$probe = $this->probes->endpoint( $endpoint, $begun );

				if ( '' !== $probe['stopped'] ) {
					$stopped = $probe['stopped'];
					$wait    = $probe['wait'];

					break;
				}

				$entries[] = $probe['entry'];

				if ( null !== $probe['finding'] && Status::PASS !== $probe['finding']->status ) {
					$findings[] = $probe['finding'];
				}
			}
		} finally {
			$this->requester->release_lease( $begun->token );
		}

		if ( '' !== $stopped && array() === $entries ) {
			return $this->stopped( $stopped, $wait );
		}

		// The responses arrived after waits on the network: they are published only while the module and the opt-in are still on under the epoch they were requested under.
		$changed = $this->changed_since( $begun );

		if ( null !== $changed ) {
			return $changed;
		}

		$observation = array(
			'at'        => $this->context->now(),
			'epoch'     => $begun->epoch,
			'run'       => '',
			'endpoints' => $entries,
			'children'  => array(),
			'bad'       => 0,
			'partial'   => '' !== $stopped,
			'f'         => array_map( static fn ( Finding $finding ): array => $finding->to_array(), array() === $findings && '' === $stopped ? array( new Finding( 'live_sitemap_status', Status::PASS ) ) : $findings ),
		);

		$kept = false;
		$res  = $this->results->update(
			static function ( Results $current ) use ( $observation, &$kept ): ?Results {
				$next = $current->with_sitemap( $observation );
				$kept = $next !== $current;

				return $kept ? $next : null;
			}
		);

		if ( ! $kept || ! Store::settled( $res['status'] ) ) {
			return new Result( Store::BLOCKED === $res['status'] ? Result::BLOCKED : Result::FAILED, 'results' );
		}

		return new Result( Result::OK, '' === $stopped ? 'checked' : 'partial', 0, array( 'sitemaps' => self::public_sitemap( $observation ) ) );
	}

	/**
	 * Requests one public page of the site and compares what it served with what the product decided. The caller needs the content permission and the right to edit that very
	 * post; the page must be a published, password free post of a type the product manages; the address is the one the product advertises for it, never one of the caller.
	 *
	 * @param int  $post_id The post ID.
	 * @param bool $confirm Whether the caller explicitly confirms the request.
	 */
	public function check_page( int $post_id, bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->post( $user, $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$post     = get_post( $post_id );
		$expected = $post instanceof WP_Post ? $this->expected->read( $post ) : null;

		if ( null === $expected ) {
			return new Result( Result::NOT_FOUND, 'not_public' );
		}

		$busy = $this->live_running();

		if ( null !== $busy ) {
			return $busy;
		}

		$allowed = function () use ( $user, $post_id ): bool {
			$current = get_post( $post_id );

			return $this->rights->post( $user, $post_id ) && $current instanceof WP_Post && $this->expected->observable( $current );
		};
		$begun   = $this->begin( $user, self::home_origin(), $allowed );

		if ( $begun instanceof Result ) {
			return $begun;
		}

		try {
			$got = $this->observer->page( $expected->url, $begun );
		} finally {
			$this->requester->release_lease( $begun->token );
		}

		$seen = $got['observation'];

		if ( ! $seen->is_answered() && in_array( $seen->error, Probes::STOPS, true ) ) {
			return $this->stopped( $seen->error, $got['wait'] );
		}

		$members = $this->members->read()['document'];
		$results = $this->results->read()['document'];
		$target  = Target::parse( $expected->url );
		$robots  = $results instanceof Results ? $results->robots : null;
		$block   = null;

		if ( $target instanceof Target && is_array( $robots ) && is_array( $robots['rules'] ?? null ) ) {
			$any    = RobotsRules::from_stored( $robots['rules'] );
			$google = is_array( $robots['rules_g'] ?? null ) ? RobotsRules::from_stored( $robots['rules_g'] ) : null;
			$line   = $target->request_target();

			if ( null !== $any ) {
				$block = array(
					'any'       => null === $any->allows( $line ) ? null : ! $any->allows( $line ),
					'googlebot' => null === $google || null === $google->allows( $line ) ? null : ! $google->allows( $line ),
				);
			}
		}

		$member   = ( $members instanceof Membership ? $members : Membership::defaults() )->member( $expected->url );
		$findings = Consistency::judge( $expected, $seen, $member, $block );

		return new Result(
			Result::OK,
			'checked',
			0,
			array(
				'post_id'  => $post_id,
				'status'   => $seen->status,
				'findings' => array_map( static fn ( Finding $finding ): array => $finding->to_array(), $findings ),
				'headers'  => null === $seen->headers ? $seen->headers_note : 'read',
			)
		);
	}

	/**
	 * Queues a live run of the audit: the job of the shared queue that observes the robots.txt, the sitemaps and every public page, a bounded tick at a time. It starts no request
	 * itself (the schedule, or live_tick(), sends) and needs the explicit confirmation, the module and the opt-in.
	 *
	 * @param bool $confirm Whether the caller explicitly confirms the run.
	 */
	public function live_start( bool $confirm ): Result {
		$user = $this->rights->user();

		if ( ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled || ! $config->http ) {
			return new Result( Result::DISABLED, $config->enabled ? 'http_off' : 'module_off' );
		}

		$problem = $this->requester->unsupported();

		if ( '' !== $problem ) {
			return new Result( Result::UNAVAILABLE, Status::is_word( $problem ) ? $problem : 'unsupported_transport' );
		}

		$started = $this->queue->service()->start( LiveHandler::TYPE, array(), $user );

		return match ( $started['status'] ) {
			QueueService::STARTED => new Result( Result::OK, 'started', $config->revision, array( 'job' => null === $started['job'] ? '' : $started['job']->id ) ),
			QueueService::ALREADY => new Result( Result::BUSY, 'already_active', $config->revision, array( 'job' => null === $started['job'] ? '' : $started['job']->id ) ),
			QueueService::BLOCKED => new Result( Result::BLOCKED, 'queue' ),
			default => new Result( Result::FAILED, $started['status'] ),
		};
	}

	/**
	 * Runs one tick of the shared queue for the live phase now: the same bounded run the schedule makes (at most five requests and twenty seconds). It is an explicit action for a
	 * site where WP-Cron does not run by itself.
	 *
	 * @param bool $confirm Whether the caller explicitly confirms the run.
	 */
	public function live_tick( bool $confirm ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$job = $this->queue->service()->status()->latest( LiveHandler::TYPE );

		if ( null === $job || ! $job->is_active() ) {
			return new Result( Result::NOTHING, 'no_job' );
		}

		$tick = $this->queue->service()->tick();

		return new Result(
			Result::OK,
			$tick->outcome,
			0,
			array(
				'processed' => $tick->processed,
				'more'      => $tick->more,
			)
		);
	}

	/**
	 * Cancels a live job (a queued one at once, a running one after the batch in flight). A job of another type is not found here.
	 *
	 * @param string $job_id The job ID.
	 */
	public function live_cancel( string $job_id ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $this->is_live_job( $job_id ) ) {
			return new Result( Result::NOT_FOUND, 'job' );
		}

		$outcome = $this->queue->service()->cancel( $job_id );

		return match ( $outcome ) {
			QueueService::CANCELLED, QueueService::REQUESTED => new Result( Result::OK, $outcome ),
			QueueService::FINISHED => new Result( Result::NOTHING, $outcome ),
			QueueService::UNKNOWN => new Result( Result::NOT_FOUND, 'job' ),
			QueueService::BLOCKED => new Result( Result::BLOCKED, 'queue' ),
			default => new Result( Result::FAILED, $outcome ),
		};
	}

	/**
	 * Retries a failed live job from its checkpoint. A job of another type is not found here.
	 *
	 * @param string $job_id The job ID.
	 */
	public function live_retry( string $job_id ): Result {
		if ( ! $this->is_site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $this->is_live_job( $job_id ) ) {
			return new Result( Result::NOT_FOUND, 'job' );
		}

		$outcome = $this->queue->service()->retry( $job_id );

		return match ( $outcome ) {
			QueueService::QUEUED => new Result( Result::OK, $outcome ),
			QueueService::UNKNOWN => new Result( Result::NOT_FOUND, 'job' ),
			QueueService::ALREADY => new Result( Result::BUSY, $outcome ),
			QueueService::BLOCKED => new Result( Result::BLOCKED, 'queue' ),
			QueueService::NOT_FAILED, QueueService::RETRY_LIMIT => new Result( Result::INVALID, $outcome ),
			default => new Result( Result::FAILED, $outcome ),
		};
	}

	/**
	 * One page of the objects with findings of the live phase that the caller may see: only the objects the caller may edit are returned or counted.
	 *
	 * @param int    $page   The page, from 1.
	 * @param string $rule   Only the objects with a finding of this live rule, an empty text for all.
	 * @param string $status Only the findings of this status, an empty text for all.
	 * @return array<string, mixed>|null
	 */
	public function results_page( int $page, string $rule = '', string $status = '' ): ?array {
		$user = $this->rights->user();

		if ( ! $this->rights->reports( $user ) ) {
			return null;
		}

		$read    = $this->results->read();
		$results = $read['document'] instanceof Results ? $read['document'] : Results::defaults();
		$ignore  = $this->audit->ignore_list() ?? IgnoreList::blank();
		$rows    = array();

		if ( '' !== $rule && AuditCatalog::PHASE_HTTP !== AuditCatalog::phase( $rule ) ) {
			return null;
		}

		foreach ( $results->rows as $row ) {
			if ( ! $this->rights->object( $user, $row['p'] ) ) {
				continue;
			}

			$findings = array();

			foreach ( $row['f'] as $finding ) {
				if ( ( '' !== $rule && $finding['r'] !== $rule ) || ( '' !== $status && $finding['s'] !== $status ) ) {
					continue;
				}

				$finding['ignored'] = Status::ATTENTION === $finding['s'] && $ignore->is_ignored( $finding['r'], $row['p'] );
				$findings[]         = $finding;
			}

			if ( array() !== $findings ) {
				$rows[] = array(
					'post_id'  => $row['p'],
					'title'    => wp_strip_all_tags( get_the_title( $row['p'] ) ),
					'at'       => $row['at'],
					'findings' => $findings,
				);
			}
		}

		$per   = Limits::PAGE_ROWS;
		$total = count( $rows );
		$page  = max( 1, min( $page, max( 1, (int) ceil( $total / $per ) ) ) );

		return array(
			'revision' => $results->revision,
			'total'    => $total,
			'page'     => $page,
			'pages'    => max( 1, (int) ceil( $total / $per ) ),
			'dropped'  => $results->dropped,
			'stale'    => $this->stale( $results ),
			'rows'     => array_slice( $rows, ( $page - 1 ) * $per, $per ),
		);
	}

	/**
	 * Ignores or restores a finding of the live phase with the ignore list of the audit: a whole rule (the site permission) or one rule on one post (the right to edit that post).
	 *
	 * @param string $operation One of AuditService::OPERATIONS.
	 * @param string $rule      A live rule id.
	 * @param int    $post_id   The post ID for ignore_post and unignore_post, 0 otherwise.
	 */
	public function ignore( string $operation, string $rule, int $post_id ): Result {
		$user = $this->rights->user();
		$post = in_array( $operation, array( 'ignore_post', 'unignore_post' ), true );

		if ( ! in_array( $operation, AuditService::OPERATIONS, true ) || AuditCatalog::PHASE_HTTP !== AuditCatalog::phase( $rule ) ) {
			return new Result( Result::INVALID, 'rule' );
		}

		if ( $post ? ! $this->rights->post( $user, $post_id ) : ! $this->is_site( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$saved = $this->audit->ignore( $operation, $rule, $post ? $post_id : 0 );

		return match ( $saved ) {
			AuditService::IGNORE_SAVED => new Result( Result::OK, 'saved' ),
			AuditService::IGNORE_FULL => new Result( Result::INVALID, 'full' ),
			AuditService::IGNORE_BLOCKED => new Result( Result::BLOCKED, 'ignore_list' ),
			AuditService::IGNORE_INVALID => new Result( Result::INVALID, 'rule' ),
			default => new Result( Result::FAILED, $saved ),
		};
	}

	/**
	 * The visible breadcrumb of a page as data (no request, nothing written), for the person who may edit it: the trail, or none with the reason it has none.
	 *
	 * @param int $post_id The post ID.
	 */
	public function breadcrumb_preview( int $post_id ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->post( $user, $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$service = null === $this->trail ? null : ( $this->trail )();

		if ( ! $service instanceof VisibleBreadcrumbs ) {
			return new Result( Result::UNAVAILABLE, 'breadcrumbs' );
		}

		$trail = $service->trail_of( $post_id );

		return new Result(
			Result::OK,
			null === $trail ? 'no_trail' : 'trail',
			0,
			array(
				'post_id' => $post_id,
				'items'   => $trail ?? array(),
			)
		);
	}

	/**
	 * Whether a person holds the site permission and the WordPress right "manage_options".
	 *
	 * @param int $user The user ID.
	 */
	private function is_site( int $user ): bool {
		return $this->rights->site( $user ) && true === ( $this->manage )( $user );
	}

	/**
	 * Judges an authored text: its issues, the text that would be generated, and the conflicts with the noindex pages.
	 *
	 * @param string $text     The authored text.
	 * @param int    $revision The revision the caller based the call on.
	 */
	private function judge_rules( string $text, int $revision ): Result {
		$read = $this->rules->read();
		$doc  = $read['document'];

		if ( ! $doc instanceof RulesDocument ) {
			return new Result( Result::BLOCKED, 'rules' );
		}

		if ( $doc->revision !== $revision ) {
			return new Result( Result::STALE, 'revision', $doc->revision );
		}

		$parsed = VirtualRules::parse( $text );

		if ( null === $parsed['rules'] ) {
			return new Result( Result::INVALID, 'rules', $doc->revision, array( 'issues' => $parsed['issues'] ) );
		}

		$rules     = $parsed['rules'];
		$public    = (bool) get_option( 'blog_public' );
		$generated = RobotsComposer::compose( RobotsComposer::strip( $this->preview->generated() ), $rules, $public );
		$scan      = $this->conflicts->scan( $generated );

		return new Result(
			Result::OK,
			'preview',
			$doc->revision,
			array(
				'digest'     => $rules->digest(),
				'bytes'      => strlen( $rules->text ),
				'directives' => $rules->directives,
				'changed'    => $rules->text !== $doc->rules,
				'blocks_all' => true === RobotsReader::blocked( $generated, 'magnero-seo-diagnostic', '/' ),
				'public'     => $public,
				'generated'  => $generated,
				'conflicts'  => $scan,
				'text'       => $rules->text,
			)
		);
	}

	/**
	 * Writes rules as the new current text, by compare-and-swap on the revision.
	 *
	 * @param VirtualRules $rules    The rules.
	 * @param int          $revision The revision the caller based the change on.
	 * @param string       $how      One of RulesDocument::HOWS.
	 */
	private function write_rules( VirtualRules $rules, int $revision, string $how ): Result {
		$now  = $this->context->now();
		$user = $this->rights->user();
		$done = false;
		$res  = $this->rules->update(
			static function ( RulesDocument $current ) use ( $rules, $revision, $now, $user, $how, &$done ): ?RulesDocument {
				if ( $current->revision !== $revision ) {
					$done = false;

					return null;
				}

				$next = $current->with_rules( $rules, $now, $user, $how );
				$done = $next !== $current;

				return $done ? $next : null;
			}
		);

		return $this->written( $res, $done );
	}

	/**
	 * The answer of a write of the rules.
	 *
	 * @param array<string, mixed> $res  The answer of the store (status, state, document).
	 * @param bool                 $done Whether the closure produced a change.
	 *
	 * @phpstan-param array{status: string, state: string, document: \MagneroSEO\Domain\Crawler\Document|null} $res
	 */
	private function written( array $res, bool $done ): Result {
		$doc = $res['document'];

		if ( Store::BLOCKED === $res['status'] ) {
			return new Result( Result::BLOCKED, 'rules' );
		}

		if ( Store::TOO_LARGE === $res['status'] ) {
			return new Result( Result::INVALID, 'too_large' );
		}

		$revision = $doc instanceof RulesDocument ? $doc->revision : 0;

		if ( Store::APPLIED === $res['status'] && $done ) {
			return new Result( Result::OK, 'saved', $revision );
		}

		if ( Store::UNCHANGED === $res['status'] && ! $done ) {
			return new Result( $doc instanceof RulesDocument ? Result::STALE : Result::NOTHING, 'revision', $revision );
		}

		return new Result( Store::CONFLICT === $res['status'] ? Result::BUSY : Result::FAILED, 'rules', $revision );
	}

	/**
	 * Changes the configuration by compare-and-swap on its revision.
	 *
	 * @param int     $revision The revision the caller based the change on.
	 * @param Closure $change   Takes the configuration and returns the new one.
	 *
	 * @phpstan-param Closure(Config): Config $change
	 */
	private function change_config( int $revision, Closure $change ): Result {
		$stale = false;
		$res   = $this->config->update(
			static function ( Config $current ) use ( $revision, $change, &$stale ): ?Config {
				if ( $current->revision !== $revision ) {
					$stale = true;

					return null;
				}

				$stale = false;
				$next  = $change( $current );

				return $next === $current ? null : $next;
			}
		);

		$doc      = $res['document'];
		$revision = $doc instanceof Config ? $doc->revision : 0;

		if ( Store::BLOCKED === $res['status'] ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $stale ) {
			return new Result( Result::STALE, 'revision', $revision );
		}

		if ( Store::APPLIED === $res['status'] ) {
			return new Result( Result::OK, 'saved', $revision );
		}

		return new Result( Store::UNCHANGED === $res['status'] ? Result::NOTHING : Result::FAILED, 'config', $revision );
	}

	/**
	 * The current revision of the rules, 0 when they cannot be read.
	 */
	private function rules_revision(): int {
		$doc = $this->rules->read()['document'];

		return $doc instanceof RulesDocument ? $doc->revision : 0;
	}

	/**
	 * What an explicit request needs before it may start: the module and the opt-in are on, this server can make a pinned request, and the network lease is free. The lease must be
	 * given back by the caller (release_lease() with the token of the gate).
	 *
	 * @param int          $user    The person.
	 * @param string|null  $origin  The only origin the request may go to, null for none.
	 * @param Closure|null $allowed A check that the person may still work on the object.
	 * @return RequestGate|Result The gate, or the answer that says why not.
	 */
	private function begin( int $user, ?string $origin, ?Closure $allowed ): RequestGate|Result {
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled || ! $config->http ) {
			return new Result( Result::DISABLED, $config->enabled ? 'http_off' : 'module_off' );
		}

		$problem = $this->requester->unsupported();

		if ( '' !== $problem ) {
			return new Result( Result::UNAVAILABLE, Status::is_word( $problem ) ? $problem : 'unsupported_transport' );
		}

		$token = $this->context->random( 16 );

		if ( ! $this->requester->lease( $token ) ) {
			return new Result( Result::BUSY, 'lease' );
		}

		return new RequestGate( $user, $config->epoch, $origin, $token, new NetBudget( $this->context->now() ), $allowed );
	}

	/**
	 * The answer for a request that a gate stopped.
	 *
	 * @param string $word The word of the gate.
	 * @param int    $wait Seconds until a closed host is ready.
	 */
	private function stopped( string $word, int $wait ): Result {
		return match ( true ) {
			'rate_wait' === $word || 'lease_lost' === $word || 'budget' === $word => new Result( Result::BUSY, $word, 0, array( 'wait' => $wait ) ),
			'not_enabled' === $word => new Result( Result::DISABLED, 'http_off' ),
			'not_permitted' === $word => new Result( Result::FORBIDDEN ),
			default => new Result( Result::UNAVAILABLE, Status::is_word( $word ) ? $word : 'transport_error' ),
		};
	}

	/**
	 * A busy answer while a live run is in progress (an explicit check never overwrites the observations of a run), null otherwise.
	 */
	private function live_running(): ?Result {
		$state = $this->state->read()['document'];
		$job   = $this->queue->service()->status()->latest( LiveHandler::TYPE );

		if ( $state instanceof LiveState && null !== $state->run && null !== $job && $job->is_active() && $job->id === $state->run['id'] ) {
			return new Result( Result::BUSY, 'live_running' );
		}

		return null;
	}

	/**
	 * Whether a job ID is a job of the live phase (a job of another type is never touched here).
	 *
	 * @param string $job_id The job ID.
	 */
	private function is_live_job( string $job_id ): bool {
		foreach ( $this->queue->service()->status()->jobs as $job ) {
			if ( $job->id === $job_id ) {
				return LiveHandler::TYPE === $job->type;
			}
		}

		return false;
	}

	/**
	 * Whether the configuration has changed since a request was made: the answer that says so (the module or the opt-in was switched off, or switched and back on, while the other server answered),
	 * null while the module and the opt-in are still on under the epoch of the gate the request was made under. Read from the row itself, right before an observation is stored.
	 *
	 * @param RequestGate $gate What the request was made under.
	 */
	private function changed_since( RequestGate $gate ): ?Result {
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled || ! $config->http ) {
			return new Result( Result::DISABLED, $config->enabled ? 'http_off' : 'module_off' );
		}

		return $config->epoch === $gate->epoch ? null : new Result( Result::STALE, 'config_changed' );
	}

	/**
	 * Whether an observation is of an earlier configuration (the module or the opt-in was switched since): it is history, never current. An observation carries the epoch of the gate it was requested
	 * under (an explicit check has no run); one that has none (a row of an earlier build) takes the epoch of the live run that the results remember, if there is one.
	 *
	 * @param Results                   $results     The observations.
	 * @param array<string, mixed>|null $observation One observation (the robots.txt, the sitemap), null for the rows of the run.
	 */
	private function stale( Results $results, ?array $observation = null ): bool {
		$config = $this->config->read( false )['document'];
		$epoch  = null !== $observation && is_int( $observation['epoch'] ?? null ) ? $observation['epoch'] : ( null === $results->run ? null : $results->run['epoch'] );

		return null !== $epoch && $config instanceof Config && $epoch !== $config->epoch;
	}

	/**
	 * The origin of the home address, null when it cannot be requested.
	 */
	private static function home_origin(): ?string {
		$target = Target::parse( home_url( '/' ) );

		return $target instanceof Target ? $target->origin() : null;
	}

	/**
	 * The state of every live check, apart from the stored ones: what was observed, or why it was not (the module is off, the opt-in is off, this server cannot ask, it was not run).
	 *
	 * @param Config    $config  The configuration.
	 * @param string    $problem Why this server cannot make a pinned request, an empty text when it can.
	 * @param Results   $results The observations.
	 * @param LiveState $live    The live state.
	 * @param bool      $site    Whether the caller holds the site permission (example pages are shown to it only).
	 * @return array<int, array<string, mixed>>
	 */
	private function checks( Config $config, string $problem, Results $results, LiveState $live, bool $site ): array {
		$reason = match ( true ) {
			! $config->enabled => 'module_off',
			! $config->http => 'http_off',
			'' !== $problem => Status::is_word( $problem ) ? $problem : 'unsupported_transport',
			default => '',
		};
		$summary = null !== $live->run ? $live->run_summary() : $live->last_summary();
		$out     = array();

		foreach ( AuditCatalog::ids_in_phase( AuditCatalog::PHASE_HTTP ) as $rule ) {
			$status = Status::NOT_RUN;
			$code   = 'not_run';
			$counts = array();
			$sample = array();

			if ( null !== $summary ) {
				foreach ( array( Status::ATTENTION, Status::INCONCLUSIVE, Status::UNAVAILABLE, Status::PASS ) as $word ) {
					$counts[ $word ] = $summary->count_of( $rule, $word );
				}

				$sample = $site ? ( $summary->samples[ $rule ] ?? array() ) : array();
				$status = self::worst( $counts, $status );
			}

			$site_status = $this->site_status( $rule, $results );

			if ( null !== $site_status ) {
				$status = self::rank( $site_status ) > self::rank( $status ) || Status::NOT_RUN === $status ? $site_status : $status;
			}

			if ( Status::NOT_RUN === $status && '' !== $reason ) {
				$status = Status::UNAVAILABLE;
				$code   = $reason;
			} elseif ( Status::NOT_RUN !== $status ) {
				// The rules about the site as a whole (the robots.txt, the sitemap) are judged by the epoch their own observation carries; the others by the run whose rows they are.
				$observed = match ( $rule ) {
					'live_robots_txt' => $results->robots,
					'live_sitemap_status' => $results->sitemap,
					default => null,
				};
				$code = $this->stale( $results, $observed ) ? 'older_configuration' : '';
			}

			$out[] = array(
				'rule'     => $rule,
				'scope'    => AuditCatalog::scope( $rule ),
				'severity' => AuditCatalog::severity( $rule ),
				'category' => AuditCatalog::category( $rule ),
				'status'   => $status,
				'reason'   => $code,
				'gate'     => $reason,
				'counts'   => $counts,
				'examples' => $sample,
			);
		}

		return $out;
	}

	/**
	 * The worst status among the findings of the site as a whole for a live rule, null when there is none.
	 *
	 * @param string  $rule    The rule.
	 * @param Results $results The observations.
	 */
	private function site_status( string $rule, Results $results ): ?string {
		$part = match ( $rule ) {
			'live_robots_txt' => $results->robots,
			'live_sitemap_status' => $results->sitemap,
			default => null,
		};

		if ( ! is_array( $part ) || ! is_array( $part['f'] ?? null ) ) {
			return null;
		}

		$best = null;

		foreach ( $part['f'] as $stored ) {
			$finding = Finding::from_array( $stored );

			if ( null !== $finding && ( null === $best || self::rank( $finding->status ) > self::rank( $best ) ) ) {
				$best = $finding->status;
			}
		}

		return $best;
	}

	/**
	 * The worst status of counts of a rule.
	 *
	 * @param array<string, int> $counts   The counts by status.
	 * @param string             $fallback The status when everything is zero.
	 */
	private static function worst( array $counts, string $fallback ): string {
		foreach ( array( Status::ATTENTION, Status::INCONCLUSIVE, Status::UNAVAILABLE, Status::PASS ) as $word ) {
			if ( ( $counts[ $word ] ?? 0 ) > 0 ) {
				return $word;
			}
		}

		return $fallback;
	}

	/**
	 * How serious a status is, for taking the worst.
	 *
	 * @param string $status A Status word.
	 */
	private static function rank( string $status ): int {
		return match ( $status ) {
			Status::ATTENTION => 4,
			Status::INCONCLUSIVE => 3,
			Status::UNAVAILABLE => 2,
			Status::NOT_RUN => 1,
			default => 0,
		};
	}

	/**
	 * The stored audit, apart from the live one: when it finished and how many findings it counted. It is stored-source evidence and never mixed with what was observed.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$state = $this->audit->state();

		if ( null === $state || null === $state->last ) {
			return array( 'finished' => 0 );
		}

		$totals = $state->last['summary']->severity_totals();

		return array(
			'finished' => $state->last['end'],
			'posts'    => $state->last['summary']->posts,
			'critical' => $totals[ AuditCatalog::CRITICAL ],
			'warning'  => $totals[ AuditCatalog::WARNING ],
			'info'     => $totals[ AuditCatalog::INFO ],
		);
	}

	/**
	 * The live phase: the job, the run in progress, the last run, the history and the coverage.
	 *
	 * @param LiveState $live    The live state.
	 * @param Job|null  $job     The newest live job.
	 * @param Results   $results The observations.
	 * @param Config    $config  The configuration.
	 * @param bool      $site    Whether the caller holds the site permission.
	 * @return array<string, mixed>
	 */
	private function live_view( LiveState $live, ?Job $job, Results $results, Config $config, bool $site ): array {
		$view = array(
			'revision' => $live->revision,
			'stale'    => $this->stale( $results ),
			'rows'     => $site ? count( $results->rows ) : 0,
			'dropped'  => $results->dropped,
			'history'  => $live->history,
			'job'      => null,
			'run'      => null,
			'last'     => null,
		);

		if ( null !== $job ) {
			$view['job'] = array(
				'id'        => $job->id,
				'status'    => $job->status,
				'stage'     => $job->stage,
				'processed' => $job->processed,
				'total'     => $job->total,
				'counters'  => $job->counters,
				'error'     => $job->error,
				'created'   => $job->created,
				'finished'  => $job->finished,
			);
		}

		if ( null !== $live->run ) {
			$view['run'] = array(
				'id'       => $live->run['id'],
				'at'       => $live->run['at'],
				'stage'    => $live->run['stage'],
				'waits'    => $live->run['waits'],
				'retrying' => count( $live->run['retry'] ),
				'current'  => $live->run['epoch'] === $config->epoch,
				'summary'  => $live->run_summary()->to_array(),
			);
		}

		if ( null !== $live->last ) {
			$view['last'] = array(
				'id'      => $live->last['id'],
				'at'      => $live->last['at'],
				'end'     => $live->last['end'],
				'planned' => $live->last['cov']['t'],
				'sitemap' => $live->last['cov']['m'],
				'summary' => $live->last['summary'],
				'site'    => $site ? $live->last['site'] : array(),
			);
		}

		return $view;
	}

	/**
	 * The robots.txt part of the snapshot, for administrators.
	 *
	 * @param Results $results The observations.
	 * @return array<string, mixed>
	 */
	private function robots_view( Results $results ): array {
		$generated = $this->preview->generated();
		$facts     = RobotsReader::read( $generated );

		return array(
			'url'       => $this->probes->robots_url(),
			'physical'  => $this->preview->physical_file_hint(),
			'generated' => array(
				'bytes'    => $facts['bytes'],
				'digest'   => $facts['digest'],
				'sitemaps' => $facts['sitemaps'],
				'text'     => mb_substr( $generated, 0, 8192, 'UTF-8' ),
			),
			'expected'  => $this->inventory->lines(),
			'served'    => null === $results->robots ? null : self::public_observation( $results->robots ) + array( 'stale' => $this->stale( $results, $results->robots ) ),
			'rules'     => $this->rules_state(),
			'preview'   => $this->preview_view(),
		);
	}

	/**
	 * The preview of an import that waits for its apply, for the person who made it (and only while it is valid), null for none.
	 *
	 * @return array<string, mixed>|null
	 */
	private function preview_view(): ?array {
		$state   = $this->state->read()['document'];
		$now     = $this->context->now();
		$preview = $state instanceof LiveState ? $state->preview_at( $now ) : null;

		if ( null === $preview || $preview['user'] !== $this->rights->user() ) {
			return null;
		}

		$rules = VirtualRules::from_stored( $preview['text'] );

		return array(
			'digest'     => $preview['d'],
			'host'       => $preview['src'],
			'bytes'      => strlen( $preview['text'] ),
			'directives' => null === $rules ? 0 : $rules->directives,
			'left'       => max( 0, Limits::PREVIEW_TTL - ( $now - $preview['at'] ) ),
			'text'       => mb_substr( $preview['text'], 0, 8192, 'UTF-8' ),
		);
	}

	/**
	 * The sitemap part of the snapshot, for administrators.
	 *
	 * @param Results    $results The observations.
	 * @param Membership $members The sitemap digests.
	 * @return array<string, mixed>
	 */
	private function sitemap_view( Results $results, Membership $members ): array {
		return array(
			'inventory'  => $this->inventory->endpoints(),
			'observed'   => null === $results->sitemap ? null : self::public_sitemap( $results->sitemap ) + array( 'stale' => $this->stale( $results, $results->sitemap ) ),
			'membership' => array(
				'state'      => $members->state,
				'files'      => count( $members->files ),
				'at'         => $members->at,
				'exhaustive' => $members->is_exhaustive(),
			),
		);
	}

	/**
	 * An observation of the robots.txt without the stored rules (they are working data for the live phase, not for a screen).
	 *
	 * @param array<string, mixed> $observation The stored observation.
	 * @return array<string, mixed>
	 */
	private static function public_observation( array $observation ): array {
		unset( $observation['rules'], $observation['rules_g'] );

		return $observation;
	}

	/**
	 * An observation of the sitemaps without the list of the child addresses.
	 *
	 * @param array<string, mixed> $observation The stored observation.
	 * @return array<string, mixed>
	 */
	private static function public_sitemap( array $observation ): array {
		$observation['children'] = count( is_array( $observation['children'] ?? null ) ? $observation['children'] : array() );

		// The places of the failed files are working data of the scan (the set that "bad" counts), not for a screen.
		unset( $observation['bad_at'] );

		return $observation;
	}
}
