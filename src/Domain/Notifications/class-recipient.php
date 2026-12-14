<?php
/**
 * One address that receives emails, and what it asked for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * One email recipient, as plain data: the id ("r1", "r2": never reused inside one document), the address, the topics and the frequency it receives, the revision of this recipient (grows by one with every
 * change of the address, the topics or the frequency), the time the address was confirmed (the opt-in) and the person who confirmed it.
 *
 * The address is judged in one plain shape (ASCII, one address, no name, no comment, no quote, no angle bracket, no list), so that nothing typed can become a second recipient or a header of the message; it is
 * judged once more by the mail function of the site at the moment of sending. Every recipient is sent to alone: an address is never shown to another recipient, and the stored deliveries name the recipient
 * only by its id and its revision.
 *
 * The revision and the opt-in are what a queued delivery is pinned to: a delivery planned for revision 3 of "r2" is not sent when "r2" is revision 4 (changed), gone, or was confirmed again after the
 * delivery was planned (the address may belong to somebody else now).
 */
final class Recipient {

	/**
	 * Creates the value; use create() or from_array().
	 *
	 * @param string             $id        The id.
	 * @param string             $address   The address.
	 * @param array<int, string> $topics    The topics.
	 * @param string             $frequency The frequency.
	 * @param int                $rev       The revision of this recipient.
	 * @param int                $since     The time the address was confirmed.
	 * @param int                $actor     The person who confirmed it.
	 *
	 * @phpstan-param list<string> $topics
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $address,
		public readonly array $topics,
		public readonly string $frequency,
		public readonly int $rev,
		public readonly int $since,
		public readonly int $actor,
	) {
	}

	/**
	 * Whether a value is the id of a recipient.
	 *
	 * @param mixed $value The value.
	 */
	public static function id_ok( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^r[1-9][0-9]{0,5}$/D', $value );
	}

	/**
	 * Whether a text is one plain email address: an ASCII local part and a domain with at least one dot, at most 254 bytes in all and 64 in the local part.
	 *
	 * @param mixed $address The text.
	 */
	public static function address_ok( mixed $address ): bool {
		if ( ! is_string( $address ) || strlen( $address ) > Limits::ADDRESS_BYTES || 1 !== preg_match( '/^[A-Za-z0-9](?:[A-Za-z0-9._%+-]{0,62}[A-Za-z0-9])?@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D', $address ) ) {
			return false;
		}

		return ! str_contains( explode( '@', $address )[0], '..' );
	}

	/**
	 * The one spelling an address is kept in: trimmed, with the domain in lower case (the local part is kept as typed).
	 *
	 * @param string $address The address as typed.
	 */
	public static function canonical( string $address ): string {
		$address = trim( $address );
		$at      = strrpos( $address, '@' );

		return false === $at ? $address : substr( $address, 0, $at ) . '@' . strtolower( substr( $address, $at + 1 ) );
	}

	/**
	 * Makes a recipient; null when a part is not valid.
	 *
	 * @param string             $id        The id.
	 * @param string             $address   The address (canonical).
	 * @param array<int, string> $topics    The topics (canonical, see Topic::normalize()).
	 * @param string             $frequency The frequency.
	 * @param int                $rev       The revision of this recipient.
	 * @param int                $since     The time the address was confirmed.
	 * @param int                $actor     The person who confirmed it.
	 *
	 * @phpstan-param list<string> $topics
	 */
	public static function create( string $id, string $address, array $topics, string $frequency, int $rev, int $since, int $actor ): ?self {
		$normal = Topic::normalize( $topics );

		if ( ! self::id_ok( $id ) || ! self::address_ok( $address ) || self::canonical( $address ) !== $address || $normal !== $topics || ! Frequency::fits( $frequency, $topics ) ) {
			return null;
		}

		if ( ! Shape::whole( $rev, 1, 2147483647 ) || ! Shape::whole( $since, 1, 4102444800 ) || ! Shape::whole( $actor, 1, 2147483647 ) ) {
			return null;
		}

		return new self( $id, $address, $topics, $frequency, $rev, $since, $actor );
	}

	/**
	 * Reads a stored recipient; null when it is not exactly what to_array() writes.
	 *
	 * @param mixed $data The decoded value.
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! Shape::exact( $data, array( 'id', 'address', 'topics', 'frequency', 'rev', 'since', 'actor' ) ) ) {
			return null;
		}

		return is_string( $data['id'] ) && is_string( $data['address'] ) && is_array( $data['topics'] ) && is_string( $data['frequency'] ) && is_int( $data['rev'] ) && is_int( $data['since'] ) && is_int( $data['actor'] )
			? self::create( $data['id'], $data['address'], array_values( $data['topics'] ), $data['frequency'], $data['rev'], $data['since'], $data['actor'] )
			: null;
	}

	/**
	 * The stored form.
	 *
	 * @return array{id: string, address: string, topics: list<string>, frequency: string, rev: int, since: int, actor: int}
	 */
	public function to_array(): array {
		return array(
			'id'        => $this->id,
			'address'   => $this->address,
			'topics'    => $this->topics,
			'frequency' => $this->frequency,
			'rev'       => $this->rev,
			'since'     => $this->since,
			'actor'     => $this->actor,
		);
	}

	/**
	 * The same recipient with other choices: a new revision always, and a new opt-in time and person when the address changed.
	 *
	 * @param string             $address   The address (canonical).
	 * @param array<int, string> $topics    The topics.
	 * @param string             $frequency The frequency.
	 * @param int                $actor     The person who made the change.
	 * @param int                $now       The time.
	 *
	 * @phpstan-param list<string> $topics
	 */
	public function changed( string $address, array $topics, string $frequency, int $actor, int $now ): ?self {
		if ( $address === $this->address && $topics === $this->topics && $frequency === $this->frequency ) {
			return $this;
		}

		$moved = $address !== $this->address;

		return self::create( $this->id, $address, $topics, $frequency, $this->rev + 1, $moved ? $now : $this->since, $moved ? $actor : $this->actor );
	}

	/**
	 * The address with most of it hidden, for a screen or a tool that only needs to tell recipients apart: the first character, three stars and the domain.
	 */
	public function masked(): string {
		$at = strrpos( $this->address, '@' );

		return false === $at ? '***' : substr( $this->address, 0, 1 ) . '***' . substr( $this->address, $at );
	}
}
