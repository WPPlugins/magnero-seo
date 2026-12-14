<?php
/**
 * The settings of the Google tools: the switches, the PageSpeed key's pairing, the schedules and the configured public addresses.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The versioned document of what an administrator chose, as plain data and with no secret in it: the three switches (URL Inspection, the keyword watchlist, PageSpeed;
 * every one OFF until somebody turns it on), the time the PageSpeed disclosure was accepted, whether a PageSpeed key is stored and the binding it was saved under (a flag and
 * an identity of 16 hexadecimal characters, never the key, its prefix, its length or a hash of it), the two schedules (each with the person who switched it on, whose rights it
 * runs under), and the configured public addresses that an administrator entitled for URL Inspection and PageSpeed (each judged by UrlPolicy once more wherever it is used).
 *
 * The revision grows by one with every change, so a form that was opened on an older revision is refused; every writer also names the exact stored text it is based on
 * (Store). A stored value that is not exactly what to_array() writes (another version, another shape) is not a Settings: from_stored() answers null and the caller keeps
 * what is stored and refuses to replace it.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The schedules and the services that have a switch.
	 */
	public const WATCHLIST  = 'watchlist';
	public const PAGESPEED  = 'pagespeed';
	public const INSPECTION = 'inspection';

	/**
	 * The document, normalized.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Creates the value from normalized data.
	 *
	 * @param array<string, mixed> $data The normalized document.
	 */
	private function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * The settings of a site that chose nothing: everything off.
	 */
	public static function defaults(): self {
		return new self(
			array(
				'version'    => self::VERSION,
				'revision'   => 0,
				'inspection' => false,
				'watchlist'  => false,
				'pagespeed'  => false,
				'ack'        => 0,
				'key'        => array(
					'stored'   => false,
					'binding'  => '',
					'saved_at' => 0,
				),
				'schedules'  => array(
					self::WATCHLIST => array(
						'on'       => false,
						'actor'    => 0,
						'interval' => 'daily',
						'since'    => 0,
					),
					self::PAGESPEED => array(
						'on'         => false,
						'actor'      => 0,
						'interval'   => 'weekly',
						'since'      => 0,
						'strategies' => array( 'MOBILE' ),
						'categories' => array( 'PERFORMANCE' ),
					),
				),
				'next_url'   => 1,
				'urls'       => array(),
			)
		);
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		$keys = array( 'version', 'revision', 'inspection', 'watchlist', 'pagespeed', 'ack', 'key', 'schedules', 'next_url', 'urls' );

		if ( ! Shape::exact( $document, $keys ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		$key       = $document['key'];
		$schedules = $document['schedules'];
		$urls      = self::read_urls( $document['urls'], $document['next_url'] );

		$shape = Shape::whole( $document['revision'], 0, 2147483647 )
			&& is_bool( $document['inspection'] ) && is_bool( $document['watchlist'] ) && is_bool( $document['pagespeed'] )
			&& Shape::whole( $document['ack'], 0, 4102444800 )
			&& Shape::exact( $key, array( 'stored', 'binding', 'saved_at' ) ) && is_bool( $key['stored'] ) && self::binding_ok( $key['stored'], $key['binding'] ) && Shape::whole( $key['saved_at'], 0, 4102444800 )
			&& Shape::exact( $schedules, array( self::WATCHLIST, self::PAGESPEED ) )
			&& null !== $urls;

		if ( ! $shape ) {
			return null;
		}

		$watch = self::read_schedule( $schedules[ self::WATCHLIST ], false );
		$speed = self::read_schedule( $schedules[ self::PAGESPEED ], true );

		if ( null === $watch || null === $speed ) {
			return null;
		}

		return new self(
			array(
				'version'    => self::VERSION,
				'revision'   => $document['revision'],
				'inspection' => $document['inspection'],
				'watchlist'  => $document['watchlist'],
				'pagespeed'  => $document['pagespeed'],
				'ack'        => $document['ack'],
				'key'        => array(
					'stored'   => $key['stored'],
					'binding'  => $key['binding'],
					'saved_at' => $key['saved_at'],
				),
				'schedules'  => array(
					self::WATCHLIST => $watch,
					self::PAGESPEED => $speed,
				),
				'next_url'   => $document['next_url'],
				'urls'       => $urls,
			)
		);
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		/**
		 * Written by this class only.
		 *
		 * @var int $revision
		 */
		$revision = $this->data['revision'];

		return $revision;
	}

	/**
	 * Whether the switch of a service is on.
	 *
	 * @param string $service INSPECTION, WATCHLIST or PAGESPEED.
	 */
	public function enabled( string $service ): bool {
		return in_array( $service, array( self::INSPECTION, self::WATCHLIST, self::PAGESPEED ), true ) && true === $this->data[ $service ];
	}

	/**
	 * The time the PageSpeed disclosure was accepted, 0 for never.
	 */
	public function ack(): int {
		/**
		 * Written by this class only.
		 *
		 * @var int $ack
		 */
		$ack = $this->data['ack'];

		return $ack;
	}

	/**
	 * The pairing of the PageSpeed key: whether one is stored and the binding it was saved under (empty for none).
	 *
	 * @return array{stored: bool, binding: string, saved_at: int}
	 */
	public function key(): array {
		/**
		 * Written by this class only.
		 *
		 * @var array{stored: bool, binding: string, saved_at: int} $key
		 */
		$key = $this->data['key'];

		return $key;
	}

	/**
	 * The schedule of a service.
	 *
	 * @param string $service WATCHLIST or PAGESPEED.
	 * @return array<string, mixed>
	 */
	public function schedule( string $service ): array {
		/**
		 * Written by this class only.
		 *
		 * @var array<string, array<string, mixed>> $schedules
		 */
		$schedules = $this->data['schedules'];

		return $schedules[ $service ] ?? array();
	}

	/**
	 * The configured public addresses.
	 *
	 * @return list<array{id: int, url: string, by: int, at: int}>
	 */
	public function urls(): array {
		/**
		 * Written by this class only.
		 *
		 * @var list<array{id: int, url: string, by: int, at: int}> $urls
		 */
		$urls = $this->data['urls'];

		return $urls;
	}

	/**
	 * One configured address, null when there is none of this id.
	 *
	 * @param int $id The id.
	 * @return array{id: int, url: string, by: int, at: int}|null
	 */
	public function url( int $id ): ?array {
		foreach ( $this->urls() as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * With other switches (null keeps a switch).
	 *
	 * @param bool|null $inspection The URL Inspection switch.
	 * @param bool|null $watchlist  The watchlist switch.
	 * @param bool|null $pagespeed  The PageSpeed switch.
	 */
	public function with_switches( ?bool $inspection, ?bool $watchlist, ?bool $pagespeed ): self {
		return $this->changed(
			array(
				'inspection' => $inspection ?? $this->data['inspection'],
				'watchlist'  => $watchlist ?? $this->data['watchlist'],
				'pagespeed'  => $pagespeed ?? $this->data['pagespeed'],
			)
		);
	}

	/**
	 * With the time the PageSpeed disclosure was accepted.
	 *
	 * @param int $time The Unix time.
	 */
	public function with_ack( int $time ): self {
		return $this->changed( array( 'ack' => max( 0, $time ) ) );
	}

	/**
	 * With the pairing of the PageSpeed key.
	 *
	 * @param bool   $stored  Whether a key is stored.
	 * @param string $binding The binding it was saved under, empty when none is stored.
	 * @param int    $time    The time it was saved, 0 when none is stored.
	 */
	public function with_key( bool $stored, string $binding, int $time ): self {
		$binding = $stored && self::binding_ok( true, $binding ) ? $binding : '';

		return $this->changed(
			array(
				'key' => array(
					'stored'   => $stored && '' !== $binding,
					'binding'  => $binding,
					'saved_at' => $stored && '' !== $binding ? max( 0, $time ) : 0,
				),
			)
		);
	}

	/**
	 * With the schedule of a service.
	 *
	 * @param string               $service  WATCHLIST or PAGESPEED.
	 * @param array<string, mixed> $schedule The schedule in the shape of the stored one; a schedule that is not valid leaves the document as it is.
	 */
	public function with_schedule( string $service, array $schedule ): self {
		$read = self::read_schedule( $schedule, self::PAGESPEED === $service );

		if ( ( self::WATCHLIST !== $service && self::PAGESPEED !== $service ) || null === $read ) {
			return $this;
		}

		/**
		 * Written by this class only.
		 *
		 * @var array<string, array<string, mixed>> $schedules
		 */
		$schedules = $this->data['schedules'];

		$schedules[ $service ] = $read;

		return $this->changed( array( 'schedules' => $schedules ) );
	}

	/**
	 * With a configured address added.
	 *
	 * @param string $url The address, already judged by UrlPolicy (the normalized form).
	 * @param int    $by  The person who entitled it.
	 * @param int    $at  The time.
	 * @return self|string The new settings, or a fixed word: "limit" (too many addresses) or "duplicate".
	 */
	public function with_url_added( string $url, int $by, int $at ): self|string {
		$urls = $this->urls();

		if ( count( $urls ) >= Limits::MAX_URLS ) {
			return 'limit';
		}

		foreach ( $urls as $entry ) {
			if ( $entry['url'] === $url ) {
				return 'duplicate';
			}
		}

		/**
		 * Written by this class only.
		 *
		 * @var int $next
		 */
		$next = $this->data['next_url'];

		$urls[] = array(
			'id'  => $next,
			'url' => $url,
			'by'  => max( 0, $by ),
			'at'  => max( 0, $at ),
		);

		return $this->changed(
			array(
				'next_url' => $next + 1,
				'urls'     => $urls,
			)
		);
	}

	/**
	 * With a configured address removed; the same settings (no change) when there is none of this id.
	 *
	 * @param int $id The id.
	 */
	public function with_url_removed( int $id ): self {
		$urls = array_values( array_filter( $this->urls(), static fn ( array $entry ): bool => $entry['id'] !== $id ) );

		return count( $urls ) === count( $this->urls() ) ? $this : $this->changed( array( 'urls' => $urls ) );
	}

	/**
	 * A copy with some fields replaced and the revision raised by one.
	 *
	 * @param array<string, mixed> $patch The replaced fields.
	 */
	private function changed( array $patch ): self {
		$data             = array_merge( $this->data, $patch );
		$data['revision'] = $this->revision() + 1;

		return new self( $data );
	}

	/**
	 * Whether a binding is as the key's pairing keeps it: empty when no key is stored, 16 hexadecimal characters when one is.
	 *
	 * @param bool  $stored  Whether a key is stored.
	 * @param mixed $binding The binding.
	 */
	private static function binding_ok( bool $stored, mixed $binding ): bool {
		return $stored ? Shape::hex( $binding, 16 ) : '' === $binding;
	}

	/**
	 * Reads one schedule; null when it is not exactly what a schedule is.
	 *
	 * @param mixed $value    The stored schedule.
	 * @param bool  $with_psi Whether it is the PageSpeed one (it also names the strategies and the categories).
	 * @return array<string, mixed>|null
	 */
	private static function read_schedule( mixed $value, bool $with_psi ): ?array {
		$keys = $with_psi ? array( 'on', 'actor', 'interval', 'since', 'strategies', 'categories' ) : array( 'on', 'actor', 'interval', 'since' );

		if ( ! Shape::exact( $value, $keys ) || ! is_bool( $value['on'] ) || ! Shape::whole( $value['actor'], 0, 2147483647 ) || ! Shape::word( $value['interval'], array_keys( Limits::INTERVALS ) ) || ! Shape::whole( $value['since'], 0, 4102444800 ) ) {
			return null;
		}

		// A schedule that is on has a person whose rights it runs under.
		if ( true === $value['on'] && $value['actor'] < 1 ) {
			return null;
		}

		$read = array(
			'on'       => $value['on'],
			'actor'    => $value['actor'],
			'interval' => $value['interval'],
			'since'    => $value['since'],
		);

		if ( ! $with_psi ) {
			return $read;
		}

		$strategies = self::words( $value['strategies'], PageSpeedRequest::STRATEGIES, 1, 2 );
		$categories = self::words( $value['categories'], PageSpeedRequest::CATEGORIES, 1, 4 );

		if ( null === $strategies || null === $categories ) {
			return null;
		}

		return $read + array(
			'strategies' => $strategies,
			'categories' => $categories,
		);
	}

	/**
	 * A list of distinct words of a fixed list.
	 *
	 * @param mixed    $value The value.
	 * @param string[] $words The words that exist.
	 * @param int      $min   The fewest.
	 * @param int      $max   The most.
	 * @return list<string>|null
	 */
	private static function words( mixed $value, array $words, int $min, int $max ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < $min || count( $value ) > $max ) {
			return null;
		}

		$clean = array();

		foreach ( $value as $word ) {
			if ( ! Shape::word( $word, $words ) || in_array( $word, $clean, true ) ) {
				return null;
			}

			$clean[] = $word;
		}

		return $clean;
	}

	/**
	 * Reads the configured addresses; null when they are not exactly what with_url_added() writes.
	 *
	 * @param mixed $value The stored list.
	 * @param mixed $next  The stored next id.
	 * @return list<array{id: int, url: string, by: int, at: int}>|null
	 */
	private static function read_urls( mixed $value, mixed $next ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > Limits::MAX_URLS || ! Shape::whole( $next, 1, 2147483647 ) ) {
			return null;
		}

		$clean = array();
		$ids   = array();
		$seen  = array();

		foreach ( $value as $entry ) {
			if ( ! Shape::exact( $entry, array( 'id', 'url', 'by', 'at' ) ) || ! Shape::whole( $entry['id'], 1, 2147483647 ) || $entry['id'] >= $next || ! is_string( $entry['url'] ) || ! Shape::whole( $entry['by'], 0, 2147483647 ) || ! Shape::whole( $entry['at'], 0, 4102444800 ) ) {
				return null;
			}

			$judged = UrlPolicy::inspect( $entry['url'] );

			if ( ! $judged['ok'] || $judged['url'] !== $entry['url'] || isset( $ids[ $entry['id'] ] ) || isset( $seen[ $entry['url'] ] ) ) {
				return null;
			}

			$ids[ $entry['id'] ]   = true;
			$seen[ $entry['url'] ] = true;
			$clean[]               = array(
				'id'  => $entry['id'],
				'url' => $entry['url'],
				'by'  => $entry['by'],
				'at'  => $entry['at'],
			);
		}

		return $clean;
	}
}
