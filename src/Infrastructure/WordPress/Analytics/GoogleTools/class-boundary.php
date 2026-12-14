<?php
/**
 * Every condition an outward step of the Google tools is made under, read again each time it is asked.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\ServiceCredential;

/**
 * The questions "may this still be done, for this person, under this connection?" asked as one function per kind of work. Each is a fresh reading of the stored facts (the settings, the
 * connections module switch, the connection, the key, the watchlist and the object itself), never a value kept from an earlier look: the runner asks it before it asks for a token, again as the
 * last look before the request leaves, and again when the answer is back and before anything is stored or returned, because each of those steps takes time and a person can lose a right, a switch
 * can be turned off, a connection removed or made again, a key replaced or a post unpublished in between. A step after a step, never one atomic action: a request that has left cannot be called
 * back, and a change that lands between a look and the next step is seen by the next look and not before.
 *
 * The answer is a fixed word ("" when everything holds) and, when it holds, what the work needs: the identity, the address and the object. The words: module_off (the connections module is off),
 * disabled (the switch of this family is off), no_disclosure (PageSpeed was never accepted), forbidden (the person lost the right), schedule_off (the schedule that made the job was switched off or
 * handed to another person), identity_changed (the connection, the authorization, the property or the key is another one than the job was made under), not_connected, reauthorize, no_property,
 * connection_blocked, outside_property, item_gone, item_off, key_missing, key_locked, key_mismatch, settings_unreadable, and the words of the judge of the objects (Targets and UrlPolicy).
 */
final class Boundary {

	/**
	 * Creates the boundary.
	 *
	 * @param Store             $settings  The store of the settings.
	 * @param Store             $watchlist The store of the watchlist.
	 * @param Authority         $authority The rights.
	 * @param Connection        $connection The Search Console connection and the module switch.
	 * @param KeyStore          $keys      The PageSpeed key.
	 * @param Targets           $targets   The judge of the objects.
	 * @param CentralTools|null $central The central backend (none when the site has no broker parts). While it says "central" or "blocked", the DIRECT Search Console looks below refuse ("backend_changed" / "backend_unavailable"): a queued direct unit never runs, and a single direct call is never made, under another backend (PageSpeed is not Search Console work and is never refused by it).
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $watchlist,
		private readonly Authority $authority,
		private readonly Connection $connection,
		private readonly KeyStore $keys,
		private readonly Targets $targets,
		private readonly ?CentralTools $central = null,
	) {
	}

	/**
	 * The word that refuses a direct Search Console look under a backend that is not the direct one (read from the row now), empty when the backend is the direct one or the site has no broker parts.
	 */
	private function backend_word(): string {
		$mode = null === $this->central ? CentralTools::DIRECT : $this->central->mode();

		return CentralTools::DIRECT === $mode ? '' : ( CentralTools::CENTRAL === $mode ? 'backend_changed' : 'backend_unavailable' );
	}

	/**
	 * The conditions of one URL Inspection.
	 *
	 * @param int                       $actor The person whose rights the work runs under.
	 * @param string                    $kind  "post", "term" or "url".
	 * @param int                       $id    The ID of the object.
	 * @param array<string, mixed>|null $ident The identity the job was made under (a stored job identity), null for a call that has none.
	 * @return array{word: string, binding: ReportBinding|null, property: string, url: string, label: string}
	 */
	public function inspection( int $actor, string $kind, int $id, ?array $ident ): array {
		$stop     = static fn ( string $word ): array => array(
			'word'     => $word,
			'binding'  => null,
			'property' => '',
			'url'      => '',
			'label'    => '',
		);
		$settings = $this->current_settings();

		if ( null === $settings ) {
			return $stop( 'settings_unreadable' );
		}

		if ( ! $settings->enabled( Settings::INSPECTION ) ) {
			return $stop( 'disabled' );
		}

		if ( ! $this->authority->may_read_object( $actor, $kind, $id ) ) {
			return $stop( 'forbidden' );
		}

		if ( '' !== $this->backend_word() ) {
			return $stop( $this->backend_word() );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return $stop( self::connection_word( $conn ) );
		}

		if ( null !== $ident && ! self::same_binding( $conn['binding'], $ident ) ) {
			return $stop( 'identity_changed' );
		}

		$target = $this->targets->resolve( $kind, $id, $settings );

		if ( ! $target['ok'] || null === $target['parts'] ) {
			return $stop( '' === $target['reason'] ? 'invalid_url' : $target['reason'] );
		}

		if ( ! UrlPolicy::within_property( $conn['property']['id'], $target['parts'] ) ) {
			return $stop( 'outside_property' );
		}

		return array(
			'word'     => '',
			'binding'  => $conn['binding'],
			'property' => $conn['property']['id'],
			'url'      => $target['url'],
			'label'    => $target['label'],
		);
	}

	/**
	 * The conditions of one read of a watched keyword.
	 *
	 * @param int                       $actor  The person whose rights the work runs under.
	 * @param int                       $item   The id of the watched item.
	 * @param array<string, mixed>|null $ident  The identity the job was made under, null for a call that has none.
	 * @param string                    $origin QueueState::MANUAL or QueueState::SCHEDULE (a scheduled job also needs the schedule to be on, with this person as its actor).
	 * @return array{word: string, binding: ReportBinding|null, property: string, item: WatchItem|null}
	 */
	public function watch( int $actor, int $item, ?array $ident, string $origin ): array {
		$stop     = static fn ( string $word ): array => array(
			'word'     => $word,
			'binding'  => null,
			'property' => '',
			'item'     => null,
		);
		$settings = $this->current_settings();

		if ( null === $settings ) {
			return $stop( 'settings_unreadable' );
		}

		if ( ! $settings->enabled( Settings::WATCHLIST ) ) {
			return $stop( 'disabled' );
		}

		if ( ! $this->authority->may_read( $actor ) ) {
			return $stop( 'forbidden' );
		}

		if ( QueueState::SCHEDULE === $origin && ! $this->schedule_holds( $settings, Settings::WATCHLIST, $actor ) ) {
			return $stop( 'schedule_off' );
		}

		if ( '' !== $this->backend_word() ) {
			return $stop( $this->backend_word() );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return $stop( self::connection_word( $conn ) );
		}

		if ( null !== $ident && ! self::same_binding( $conn['binding'], $ident ) ) {
			return $stop( 'identity_changed' );
		}

		$read = $this->watchlist->read( true );
		$list = $read['doc'];

		if ( ! $list instanceof Watchlist ) {
			return $stop( 'watchlist_unreadable' );
		}

		$found = $list->item( $item );

		if ( null === $found ) {
			return $stop( 'item_gone' );
		}

		if ( ! $found->enabled ) {
			return $stop( 'item_off' );
		}

		if ( null !== $found->page ) {
			$parts = UrlPolicy::inspect( $found->page );

			if ( ! UrlPolicy::within_property( $conn['property']['id'], $parts ) ) {
				return $stop( 'outside_property' );
			}
		}

		return array(
			'word'     => '',
			'binding'  => $conn['binding'],
			'property' => $conn['property']['id'],
			'item'     => $found,
		);
	}

	/**
	 * The conditions of one PageSpeed measurement. When they hold, the answer carries the key the measurement is made with AND what it is pinned to: the binding of the settings it was opened for, the fingerprint
	 * of the encryption key and the exact stored bytes of the sealed row (KeyStore::open()); a refusal carries them empty, in the same shape. The sealed bytes are never shown: they only go to KeyStore::proves().
	 *
	 * @param int                       $actor  The person whose rights the work runs under.
	 * @param string                    $kind   "post", "term" or "url".
	 * @param int                       $id     The ID of the object.
	 * @param array<string, mixed>|null $ident  The identity the job was made under (a stored job identity), null for a call that has none.
	 * @param string                    $origin QueueState::MANUAL or QueueState::SCHEDULE.
	 * @return array{word: string, settings: Settings|null, url: string, label: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null, target: string}
	 */
	public function pagespeed( int $actor, string $kind, int $id, ?array $ident, string $origin ): array {
		$stop     = static fn ( string $word ): array => array(
			'word'       => $word,
			'settings'   => null,
			'url'        => '',
			'label'      => '',
			'credential' => null,
			'key_id'     => '',
			'binding'    => '',
			'raw'        => null,
			'target'     => '',
		);
		$settings = $this->current_settings();

		if ( null === $settings ) {
			return $stop( 'settings_unreadable' );
		}

		if ( ! $settings->enabled( Settings::PAGESPEED ) ) {
			return $stop( 'disabled' );
		}

		if ( $settings->ack() < 1 ) {
			return $stop( 'no_disclosure' );
		}

		if ( ! $this->connection->module_on() ) {
			return $stop( 'module_off' );
		}

		if ( ! $this->authority->may_read_object( $actor, $kind, $id ) ) {
			return $stop( 'forbidden' );
		}

		if ( QueueState::SCHEDULE === $origin && ! $this->schedule_holds( $settings, Settings::PAGESPEED, $actor ) ) {
			return $stop( 'schedule_off' );
		}

		$pair   = $settings->key();
		$target = Identity::key_target( $this->connection->site(), $pair['binding'] );

		if ( null !== $ident && ( ( $ident['site'] ?? null ) !== $this->connection->site() || ( $ident['key'] ?? null ) !== $pair['binding'] ) ) {
			return $stop( 'identity_changed' );
		}

		$judged = $this->targets->resolve( $kind, $id, $settings );

		if ( ! $judged['ok'] ) {
			return $stop( '' === $judged['reason'] ? 'invalid_url' : $judged['reason'] );
		}

		$key = $this->keys->open( $settings );

		if ( '' !== $key['word'] || null === $key['credential'] ) {
			return $stop( '' === $key['word'] ? 'key_missing' : $key['word'] );
		}

		return array(
			'word'       => '',
			'settings'   => $settings,
			'url'        => $judged['url'],
			'label'      => $judged['label'],
			'credential' => $key['credential'],
			'key_id'     => $key['key_id'],
			'binding'    => $key['binding'],
			'raw'        => $key['raw'],
			'target'     => $target,
		);
	}

	/**
	 * The settings as they are now (from the database row), null when they cannot be read.
	 */
	public function current_settings(): ?Settings {
		$read = $this->settings->read( true );

		return $read['doc'] instanceof Settings ? $read['doc'] : null;
	}

	/**
	 * Whether a schedule that made a job still stands: it is on, and the person who switched it on is the actor of the job and still manages the connections.
	 *
	 * @param Settings $settings The settings.
	 * @param string   $service  Settings::WATCHLIST or Settings::PAGESPEED.
	 * @param int      $actor    The actor of the job.
	 */
	private function schedule_holds( Settings $settings, string $service, int $actor ): bool {
		$schedule = $settings->schedule( $service );

		return true === ( $schedule['on'] ?? false ) && ( $schedule['actor'] ?? 0 ) === $actor && $this->authority->may_manage( $actor );
	}

	/**
	 * The fixed word for a connection that cannot be used.
	 *
	 * @param Result $result The reason of Connection::search_console().
	 */
	private static function connection_word( Result $result ): string {
		return match ( $result->code ) {
			Result::DISABLED => 'module_off',
			Result::NOT_CONNECTED => 'property' === $result->detail ? 'no_property' : 'not_connected',
			Result::AUTH => 'reauthorize',
			default => 'connection_blocked',
		};
	}

	/**
	 * Whether the connection now is the very identity a job was made under: the service, the site, the client, the authorization, the scope and the property, each equal.
	 *
	 * @param ReportBinding        $binding The identity now.
	 * @param array<string, mixed> $ident   The stored identity of the job.
	 */
	private static function same_binding( ReportBinding $binding, array $ident ): bool {
		$now = $binding->to_array();

		foreach ( array( 'service', 'site', 'client', 'authorization', 'scope', 'property' ) as $field ) {
			if ( ( $ident[ $field ] ?? null ) !== $now[ $field ] ) {
				return false;
			}
		}

		return true;
	}
}
