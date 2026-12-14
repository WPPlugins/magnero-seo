<?php
/**
 * The conditions of a central URL Inspection or keyword watch of a NAMED person, read fresh: the central twin of Boundary for Search Console work.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;

/**
 * Each look is one fresh reading, for the person it is asked for (a positive user id: the current person of a screen or a tool, the recorded actor of a queued unit, never another administrator when the request has
 * no current user), in the order the direct Boundary uses, with the central identity instead of the direct report binding: the settings and the family switch, the rights (reports + the object, or the
 * connections right for a configured address), the schedule for a scheduled unit, the backend selected NOW ("central": a direct or unreadable selection is refused with its own word and nothing falls back to
 * the other), the module switch, the FULL central identity of the person (CentralTools::scope(): a local session opened and read, no request) compared exactly with the identity a queued job was made under, and
 * then the object and its public address (judged again) inside the chosen property. A refusal is a fixed word and the unit sent nothing. The looks are the guard the runner hands to the actor session
 * (BrokerToolSession): pure reads, no write, no request. They are checks of a moment, not one atomic action with what they guard.
 */
final class CentralBoundary {

	/**
	 * Creates the boundary.
	 *
	 * @param Store        $settings   The store of the settings.
	 * @param Store        $watchlist  The store of the watchlist.
	 * @param Authority    $authority  The rights.
	 * @param Connection   $connection The module switch.
	 * @param CentralTools $central    The backend and the identity.
	 * @param Targets      $targets    The judge of the objects.
	 *
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $watchlist,
		private readonly Authority $authority,
		private readonly Connection $connection,
		private readonly CentralTools $central,
		private readonly Targets $targets,
	) {
	}

	/**
	 * The conditions of one central URL Inspection.
	 *
	 * @param int                       $actor The person.
	 * @param string                    $kind  "post", "term" or "url".
	 * @param int                       $id    The ID.
	 * @param array<string, mixed>|null $ident The central identity the job was made under, null for a call that has none.
	 * @return array{word: string, ident: array<string, mixed>|null, property: string, url: string, label: string}
	 */
	public function inspection( int $actor, string $kind, int $id, ?array $ident ): array {
		$stop     = static fn ( string $word ): array => array(
			'word'     => $word,
			'ident'    => null,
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

		$scope = $this->scope( $actor, $ident );

		if ( is_string( $scope ) ) {
			return $stop( $scope );
		}

		$target = $this->targets->resolve( $kind, $id, $settings );

		if ( ! $target['ok'] || null === $target['parts'] ) {
			return $stop( '' === $target['reason'] ? 'invalid_url' : $target['reason'] );
		}

		if ( ! UrlPolicy::within_property( $scope['property'], $target['parts'] ) ) {
			return $stop( 'outside_property' );
		}

		return array(
			'word'     => '',
			'ident'    => $scope['identity'],
			'property' => $scope['property'],
			'url'      => $target['url'],
			'label'    => $target['label'],
		);
	}

	/**
	 * The conditions of one central read of a watched keyword.
	 *
	 * @param int                       $actor  The person.
	 * @param int                       $item   The id of the watched item.
	 * @param array<string, mixed>|null $ident  The central identity the job was made under, null for a call that has none.
	 * @param string                    $origin QueueState::MANUAL or QueueState::SCHEDULE.
	 * @return array{word: string, ident: array<string, mixed>|null, property: string, item: WatchItem|null}
	 */
	public function watch( int $actor, int $item, ?array $ident, string $origin ): array {
		$stop     = static fn ( string $word ): array => array(
			'word'     => $word,
			'ident'    => null,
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

		if ( QueueState::SCHEDULE === $origin && ! $this->schedule_holds( $settings, $actor ) ) {
			return $stop( 'schedule_off' );
		}

		$scope = $this->scope( $actor, $ident );

		if ( is_string( $scope ) ) {
			return $stop( $scope );
		}

		$list = $this->watchlist->read( true )['doc'];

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

		if ( null !== $found->page && ! UrlPolicy::within_property( $scope['property'], UrlPolicy::inspect( $found->page ) ) ) {
			return $stop( 'outside_property' );
		}

		return array(
			'word'     => '',
			'ident'    => $scope['identity'],
			'property' => $scope['property'],
			'item'     => $found,
		);
	}

	/**
	 * The settings, read fresh; null when they cannot be read.
	 */
	public function current_settings(): ?Settings {
		$read = $this->settings->read( true );

		return $read['doc'] instanceof Settings ? $read['doc'] : null;
	}

	/**
	 * The backend, the module and the full identity of a person now, or the word of why not.
	 *
	 * @param int                       $actor The person.
	 * @param array<string, mixed>|null $ident The identity a queued job was made under, null for none.
	 * @return array{identity: array<string, mixed>, property: string}|string
	 */
	private function scope( int $actor, ?array $ident ): array|string {
		$mode = $this->central->mode();

		if ( CentralTools::CENTRAL !== $mode ) {
			return CentralTools::DIRECT === $mode ? 'backend_changed' : 'backend_unavailable';
		}

		if ( ! $this->connection->module_on() ) {
			return 'module_off';
		}

		$scope = $this->central->scope( $actor );

		if ( null === $scope ) {
			return 'central_not_ready';
		}

		return null !== $ident && $ident !== $scope['identity'] ? 'identity_changed' : $scope;
	}

	/**
	 * Whether the schedule of the watchlist is on and runs for this person, who must still manage the connections.
	 *
	 * @param Settings $settings The settings.
	 * @param int      $actor    The person.
	 */
	private function schedule_holds( Settings $settings, int $actor ): bool {
		$schedule = $settings->schedule( Settings::WATCHLIST );

		return true === ( $schedule['on'] ?? false ) && ( $schedule['actor'] ?? 0 ) === $actor && $this->authority->may_manage( $actor );
	}
}
