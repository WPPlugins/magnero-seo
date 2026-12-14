<?php
/**
 * The existing sites of one network, read from the main site by keyset pages, and the preparation of one of them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Redirects\TableSpec;
use Throwable;
use WP_Site;
use wpdb;

/**
 * The ProvisionSites of one explicit network, created INSIDE the scope of its main site (the main-site SiteContext run) and answering for that network only. It is a per-operation object: it is made, used for one
 * operation and dropped; it keeps no cache of a site list, a site row or an option.
 *
 * - When it is made it pins its own OptionRowFrame (the database object, the main site and its options table of that moment), captures the SiteContext of that moment (the current site AND the core switch stack, so that
 *   a drift of the stack alone is seen) and reads the name of the global sites table of the database object, which must be a plain SQL identifier (TableSpec::identifier(); otherwise the source is never ready). That is the only
 *   environment the constructor reads.
 * - ready() holds only when the source was not stopped, the database object handed in is the one of that frame, the pinned main site is still the current one in that same frame, the captured context still holds, the fresh row of
 *   the main site (get_site()) has canonical raw IDs and belongs to the supplied network, and the exact plugin basename is an active key of get_network_option( network, 'active_sitewide_plugins' ) read for THAT network (never
 *   the current network by assumption). The frame and the context are checked again after each outside call. It authorizes nobody (no acting user, no permission cache): the caller owns permission.
 * - ceiling() is MAX(blog_id) of the sites of this network (one prepared aggregate; 0 only when the aggregate row says NULL, which is the proof of an empty network), page() is a stable keyset page
 *   (blog_id > after AND blog_id <= ceiling AND site_id = network ORDER BY blog_id ASC LIMIT 1..25; never an offset and never an unbounded get_sites()). Table names are %i placeholders of validated
 *   identifiers and every value is prepared. The result buffers of the database object are flushed right before the statement, and the answer counts only when the database then proves that THIS
 *   statement ran: no error, last_query exactly the prepared text, the frame and the context unchanged. The rows are read back strictly: the exact column set, canonical decimal strings (or integers) within PHP_INT_MAX, ascending
 *   without duplicates, above the cursor and not above the ceiling, at most the limit; a dropped, replaced or failed statement, a malformed, unordered, duplicated or out-of-range row, or a row count that cannot be
 *   an answer is "cannot say" (null), never an empty page. A valid answer is published only after the whole readiness check passed again AFTER the query and the decoding (the activation can change during the SQL).
 *   Known limit: a database object that answers without running anything and leaves a last_query of the right text cannot be told from one that ran.
 * - provision() reads the fresh row of the site. Only a null answer of get_site() proves that the site is gone (skipped, site_missing); a row of another network now is skipped (site_moved); anything else that is not exactly
 *   the requested site (a value that is not a site, a malformed or another raw ID) is a FAILED answer (site_malformed), never a benign deletion. The row is then handed to SiteLifecycle::provision() (which switches into
 *   the site through the shared SiteContext, probes, runs the installer and gives the context back) and the answer is only the top-level status and the fixed reason of that report, after checking that the report belongs to this
 *   site and network. ready() is asked before and after every outside boundary. When the lifecycle reports a context failure (context_restore_failed, context_changed or context_unavailable) this source is STOPPED for good: even if the
 *   main site and the stack look as they were again, ready() stays false and nothing more is prepared through it (the caller must stop, nothing is unwound or repaired). A moved context after the work is a failed answer, never a
 *   success, and DDL that already ran is not rolled back. Nothing is thrown: any exception is the fixed reason "exception". No database, permission, cache or atomicity guarantee is made.
 */
final class ProvisioningSites implements ProvisionSites {

	/**
	 * The most IDs of one page.
	 */
	private const MAX_PAGE = 25;

	/**
	 * The reasons of the lifecycle that say its context scope could not be proved or given back; after one of them this source is stopped.
	 */
	private const CONTEXT = array( 'context_restore_failed', 'context_changed', 'context_unavailable' );

	/**
	 * The frame of this source: its own pinned helper, never shared.
	 *
	 * @var OptionRowFrame
	 */
	private readonly OptionRowFrame $frame;

	/**
	 * The context (current site and switch stack) of the moment this source was made; null when it could not be proven, which makes the source never ready.
	 *
	 * @var SiteContext|null
	 */
	private readonly ?SiteContext $origin;

	/**
	 * The name of the global sites table of the database object, empty when it is not a plain identifier.
	 *
	 * @var string
	 */
	private readonly string $blogs;

	/**
	 * The lifecycle that prepares one site.
	 *
	 * @var SiteLifecycle
	 */
	private readonly SiteLifecycle $lifecycle;

	/**
	 * Whether the lifecycle reported a context failure: the source is never ready again. Assigned by provision() only, so it is not readonly.
	 *
	 * @var bool
	 */
	private bool $stopped = false;

	/**
	 * Creates the source; it must be made inside the scope of the main site.
	 *
	 * @param wpdb         $db      The database object of the main site (it must be the global one while the source is used).
	 * @param int          $network The explicit network ID.
	 * @param int          $main    The main site of that network.
	 * @param string       $plugin  The exact plugin basename ("folder/file.php").
	 * @param Closure|null $install Optional schema installer seam of SiteLifecycle (null runs the real installer inside each site).
	 */
	public function __construct( private readonly wpdb $db, private readonly int $network, private readonly int $main, private readonly string $plugin, ?Closure $install = null ) {
		$this->frame     = OptionRowFrame::pinned();
		$this->origin    = SiteContext::capture();
		$this->blogs     = self::table( $db->blogs ?? null );
		$this->lifecycle = new SiteLifecycle( $plugin, $install );
	}

	/**
	 * Whether the scope, the main site and the activation of the plugin in the network are as this source was made for.
	 *
	 * @phpstan-impure
	 */
	public function ready(): bool {
		try {
			return $this->verify();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The largest site ID of the network, 0 when the network is proved empty, null when it cannot be said.
	 *
	 * @phpstan-impure
	 */
	public function ceiling(): ?int {
		try {
			if ( ! $this->verify() ) {
				return null;
			}

			$rows = $this->rows( 'SELECT MAX(blog_id) AS max_blog FROM %i WHERE site_id = %d', $this->blogs, $this->network );
			$row  = null === $rows ? null : ( $rows[0] ?? null );

			if ( null === $rows || 1 !== count( $rows ) || ! is_array( $row ) || array( 'max_blog' ) !== array_keys( $row ) ) {
				return null;
			}

			$ceiling = null === $row['max_blog'] ? 0 : self::whole( $row['max_blog'] );

			// A valid answer is published only when everything it depended on still holds after the query and the decoding.
			return $this->verify() ? $ceiling : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The next site IDs of the network, ascending, after $after and up to $ceiling.
	 *
	 * @param int $after   Last site ID already handled (0 at the start).
	 * @param int $ceiling Largest site ID to include.
	 * @param int $limit   Most IDs to answer, 1 to 25.
	 * @return list<int>|null
	 *
	 * @phpstan-impure
	 */
	public function page( int $after, int $ceiling, int $limit ): ?array {
		if ( $after < 0 || $ceiling < 0 || $limit < 1 || $limit > self::MAX_PAGE ) {
			return null;
		}

		try {
			if ( ! $this->verify() ) {
				return null;
			}

			if ( $after >= $ceiling ) {
				return array();
			}

			$rows = $this->rows( 'SELECT blog_id FROM %i WHERE blog_id > %d AND blog_id <= %d AND site_id = %d ORDER BY blog_id ASC LIMIT %d', $this->blogs, $after, $ceiling, $this->network, $limit );

			if ( null === $rows || count( $rows ) > $limit ) {
				return null;
			}

			$ids  = array();
			$last = $after;

			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || array( 'blog_id' ) !== array_keys( $row ) ) {
					return null;
				}

				$id = self::whole( $row['blog_id'] );

				if ( null === $id || $id <= $last || $id > $ceiling ) {
					return null;
				}

				$ids[] = $id;
				$last  = $id;
			}

			// A valid page is published only when everything it depended on still holds after the query and the decoding.
			return $this->verify() ? $ids : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Prepares one site of this network and says what happened (status and a fixed reason).
	 *
	 * @param int $blog The site ID.
	 * @return array{status: string, reason: string}
	 *
	 * @phpstan-impure
	 */
	public function provision( int $blog ): array {
		if ( $blog < 1 ) {
			return self::answer( 'failed', 'site_malformed' );
		}

		try {
			if ( ! $this->verify() ) {
				return self::answer( 'failed', 'not_ready' );
			}

			$site = get_site( $blog );

			if ( ! $this->verify() ) {
				return self::answer( 'failed', 'not_ready' );
			}

			// Only the answer null proves that the site is gone; a value that is not exactly the requested site is bad data, never a deletion.
			if ( null === $site ) {
				return self::answer( 'skipped', 'site_missing' );
			}

			if ( ! $site instanceof WP_Site || self::whole( $site->blog_id ) !== $blog ) {
				return self::answer( 'failed', 'site_malformed' );
			}

			$owner = self::whole( $site->site_id );

			if ( null === $owner ) {
				return self::answer( 'failed', 'site_malformed' );
			}

			if ( $owner !== $this->network ) {
				return self::answer( 'skipped', 'site_moved' );
			}

			$report = $this->lifecycle->provision( $site );

			// A context that the lifecycle could not prove or give back ends this source, whatever the site and the stack look like now: nothing is unwound or repaired, and nothing more is prepared through it.
			if ( in_array( $report['reason'], self::CONTEXT, true ) ) {
				$this->stopped = true;

				return self::answer( 'failed', $report['reason'] );
			}

			// The work ran outside code: the answer only stands when this source is still ready afterwards and the report is the one of this site and network.
			if ( ! $this->verify() ) {
				return self::answer( 'failed', 'not_ready' );
			}

			if ( $report['blog'] !== $blog || $report['network'] !== $this->network ) {
				return self::answer( 'failed', 'result_foreign' );
			}

			return self::answer( $report['status'], $report['reason'] );
		} catch ( Throwable ) {
			return self::answer( 'failed', 'exception' );
		}
	}

	/**
	 * The readiness check, which may throw (ready() turns that into false). It observes the live site, the network and the plugin state each time, and the query, the site read and the lifecycle run between two
	 * asks, so each ask is a new question: this is impure and the check after the outside work is a real one.
	 *
	 * @phpstan-impure
	 */
	private function verify(): bool {
		if ( $this->stopped || null === $this->origin || '' === $this->blogs || '' === $this->plugin || $this->network < 1 || $this->main < 1 || ! is_multisite() ) {
			return false;
		}

		$frame = $this->frame->enter();

		if ( null === $frame || $frame['db'] !== $this->db || $frame['blog'] !== $this->main || ! $this->origin->holds() ) {
			return false;
		}

		$site = get_site( $this->main );

		if ( ! $this->held() || ! $site instanceof WP_Site || self::whole( $site->blog_id ) !== $this->main || self::whole( $site->site_id ) !== $this->network ) {
			return false;
		}

		$active = get_network_option( $this->network, 'active_sitewide_plugins', array() );

		return $this->held() && is_array( $active ) && isset( $active[ $this->plugin ] );
	}

	/**
	 * Whether the frame and the captured context are still exactly the ones this source was made in.
	 *
	 * @phpstan-impure
	 */
	private function held(): bool {
		return $this->frame->holds() && null !== $this->origin && $this->origin->holds();
	}

	/**
	 * Sends one prepared statement of literal text and placeholders and answers its rows, or null when the database cannot be shown to have answered THIS statement in this frame.
	 *
	 * @param string     $format Statement with %d and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return array<array-key, mixed>|null
	 */
	private function rows( string $format, int|string ...$values ): ?array {
		$statement = $this->db->prepare( $format, ...$values );

		if ( ! is_string( $statement ) || ! $this->held() ) {
			return null;
		}

		// Nothing of an earlier statement may be left for this one to be mistaken for: flush() clears last_result, last_query and last_error, so that a statement that is dropped before it runs leaves no text to match.
		$this->db->flush();

		if ( ! $this->held() ) {
			return null;
		}

		$rows = $this->db->get_results( $statement, ARRAY_A );

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || '' !== $this->db->last_error || $statement !== $this->db->last_query || ! $this->held() ) {
			return null;
		}

		return $rows;
	}

	/**
	 * A plain table name, or the empty string.
	 *
	 * @param mixed $name The property of the database object.
	 */
	private static function table( mixed $name ): string {
		if ( ! is_string( $name ) ) {
			return '';
		}

		try {
			TableSpec::identifier( $name, 64 );
		} catch ( InvalidArgumentException ) {
			return '';
		}

		return $name;
	}

	/**
	 * A raw site or network ID as a positive integer, or null: an int above zero, or a canonical decimal string (no sign, space or leading zero) within PHP_INT_MAX. A float, a bool or any other type is refused.
	 *
	 * @param mixed $raw The raw cell or property.
	 */
	private static function whole( mixed $raw ): ?int {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}

		if ( ! is_string( $raw ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $raw ) ) {
			return null;
		}

		$max = (string) PHP_INT_MAX;

		if ( strlen( $raw ) > strlen( $max ) || ( strlen( $raw ) === strlen( $max ) && strcmp( $raw, $max ) > 0 ) ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Shapes one answer.
	 *
	 * @param string $status A status word.
	 * @param string $reason A fixed reason word.
	 * @return array{status: string, reason: string}
	 */
	private static function answer( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}
}
