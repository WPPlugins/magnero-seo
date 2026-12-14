<?php
/**
 * The typed, read-only observation of a started tool operation of the central Google broker, and the canonical request the broker must echo for it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Made from exactly one thing: the checked initial answer (BrokerOutcome of BrokerClient::inspection() or watch()) of a tool operation and the binding it was read under. It freezes what that answer proved:
 *
 *   operation_id  the UUID the broker stated for the stored operation (every state of a tool answer has one);
 *   kind          "inspection" or "watch";
 *   provenance    the six values of the answer, which the binding accepted;
 *   echo          the ENTIRE canonical request the broker echoed (inspection: kind, property_id, url; watch: kind, property_id, query, page, device, country, search_type, days AND the window start, end,
 *                 time zone and lag), rebuilt through the same request objects that built the start body and compared member by member.
 *
 * There is no constructor, no setter and no way to pass an address, a property, a key, a window or a URL: the body of the observation is {"operation_id": ..., "kind": ...} and nothing else, so a caller (or a bug)
 * cannot turn it into a second start, a second property or a second window. A watch window is derived by the broker from the Pacific day of each START; here it is frozen from the first answer, and the reader
 * (BrokerToolReader::observation_of()) accepts an observation only when it states the same operation, the same provenance and the same whole request, so a window never moves across Pacific midnight.
 *
 * The state of the initial answer is not judged here (a caller observes a pending one; a ready or stale one may be observed to learn its age): when and how often to ask, and when to stop, is the caller's policy
 * (BrokerOutcome::POLL_SECONDS and POLL_DEADLINE), which this object does not enforce. The public value objects of this family are checked by their readers and are not claimed unforgeable.
 */
final class BrokerObservationRequest {

	/**
	 * Creates the request; use from_outcome().
	 *
	 * @param string               $operation_id The operation UUID.
	 * @param string               $kind         BrokerOutcome::INSPECTION or WATCH.
	 * @param BrokerProvenance     $provenance   The provenance of the initial answer.
	 * @param array<string, mixed> $echo         The canonical request of the initial answer (the window of a watch included).
	 */
	private function __construct(
		public readonly string $operation_id,
		public readonly string $kind,
		public readonly BrokerProvenance $provenance,
		public readonly array $echo,
	) {
	}

	/**
	 * Makes the observation of a started operation; null unless the binding is the Search Console mapping that accepts the provenance of the outcome, the outcome is a tool outcome with a valid operation id, and its
	 * echo is, member by member, the canonical request of its own kind under that binding (a known kind, the property of the binding, a request the request objects accept, and for a watch a window of real Pacific
	 * days with as many days as asked).
	 *
	 * @param BrokerBinding $binding The pinned target the initial answer was read under.
	 * @param BrokerOutcome $outcome The checked initial answer of a tool.
	 */
	public static function from_outcome( BrokerBinding $binding, BrokerOutcome $outcome ): ?self {
		if ( BrokerProvider::GSC !== $binding->provider || ! $outcome->is_tool() || null === BrokerShape::uuid( $outcome->operation_id ) || ! $binding->accepts( $outcome->provenance ) ) {
			return null;
		}

		$echo = match ( $outcome->kind ) {
			BrokerOutcome::INSPECTION => self::inspection( $binding, $outcome->echo ),
			BrokerOutcome::WATCH => self::watch( $binding, $outcome->echo ),
			default => null,
		};

		return null === $echo ? null : new self( (string) $outcome->operation_id, $outcome->kind, $outcome->provenance, $echo );
	}

	/**
	 * Makes the observation of a started operation from its PERSISTED receipt (the queue's CentralToolOperation record, state "started"), without any Google or broker answer: the same strict checks as
	 * from_outcome(), applied to the stored receipt. Null unless the binding is the Search Console mapping that accepts the receipt's six provenance values, the operation id is a UUID, the kind is inspection or
	 * watch, and the stored echo is, member by member, the canonical request of its own kind under that binding (a watch window of real Pacific days with as many days as asked). The result freezes exactly the stored
	 * receipt: nothing is invented, and it is no new authority (the current binding, the queue claim and the actor session are still checked at every call).
	 *
	 * @param BrokerBinding        $binding   The pinned target the operation was started under.
	 * @param array<string, mixed> $operation The stored operation record.
	 */
	public static function from_receipt( BrokerBinding $binding, array $operation ): ?self {
		$receipt = $operation['receipt'] ?? null;
		$kind    = $operation['kind'] ?? null;

		if ( BrokerProvider::GSC !== $binding->provider || 'started' !== ( $operation['state'] ?? null ) || ! in_array( $kind, array( BrokerOutcome::INSPECTION, BrokerOutcome::WATCH ), true ) || ! BrokerShape::has_exactly( $receipt, array( 'operation_id', 'provenance', 'echo' ) ) ) {
			return null;
		}

		$id         = BrokerShape::uuid( $receipt['operation_id'] );
		$provenance = BrokerProvenance::from_array( $receipt['provenance'] );

		if ( null === $id || null === $provenance || ! $binding->accepts( $provenance ) ) {
			return null;
		}

		$echo = BrokerOutcome::INSPECTION === $kind ? self::inspection( $binding, $receipt['echo'] ) : self::watch( $binding, $receipt['echo'] );

		return null === $echo ? null : new self( $id, (string) $kind, $provenance, $echo );
	}

	/**
	 * The operation (route) of the request: the fixed read-only observation route, never a start route.
	 */
	public function operation(): string {
		return BrokerRoute::TOOL_READ;
	}

	/**
	 * The exact body bytes: {"operation_id": "...", "kind": "..."} and nothing else. Null when it cannot be encoded.
	 */
	public function body(): ?string {
		$text = wp_json_encode(
			array(
				'operation_id' => $this->operation_id,
				'kind'         => $this->kind,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The canonical request of an inspection echo.
	 *
	 * @param BrokerBinding $binding The binding.
	 * @param mixed         $echo    The echo of the initial answer.
	 * @return array<string, mixed>|null
	 */
	private static function inspection( BrokerBinding $binding, mixed $echo ): ?array {
		if ( ! BrokerShape::has_exactly( $echo, array( 'kind', 'property_id', 'url' ) ) || ! is_string( $echo['url'] ) ) {
			return null;
		}

		$request = BrokerInspectionRequest::of( $echo['url'] );

		if ( null === $request ) {
			return null;
		}

		$expected = $request->expected( $binding );

		return BrokerShape::same( $echo, $expected ) ? $expected : null;
	}

	/**
	 * The canonical request of a watch echo, with its frozen window.
	 *
	 * @param BrokerBinding $binding The binding.
	 * @param mixed         $echo    The echo of the initial answer.
	 * @return array<string, mixed>|null
	 */
	private static function watch( BrokerBinding $binding, mixed $echo ): ?array {
		if ( ! BrokerShape::has_exactly( $echo, array( 'kind', 'property_id', 'query', 'page', 'device', 'country', 'search_type', 'days', 'window' ) ) ) {
			return null;
		}

		$typed = is_string( $echo['query'] ) && is_string( $echo['search_type'] ) && is_int( $echo['days'] )
			&& ( null === $echo['page'] || is_string( $echo['page'] ) )
			&& ( null === $echo['device'] || is_string( $echo['device'] ) )
			&& ( null === $echo['country'] || is_string( $echo['country'] ) );

		if ( ! $typed ) {
			return null;
		}

		$request = BrokerWatchRequest::of( $echo['query'], $echo['page'], $echo['device'], $echo['country'], $echo['search_type'], $echo['days'] );
		$window  = BrokerToolReader::frozen_window( $echo['window'], $echo['days'] );

		if ( null === $request || null === $window ) {
			return null;
		}

		$expected = $request->expected( $binding ) + array( 'window' => $window );

		return BrokerShape::same( $echo, $expected ) ? $expected : null;
	}
}
