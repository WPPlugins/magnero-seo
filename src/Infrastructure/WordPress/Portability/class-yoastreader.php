<?php
/**
 * Reads what Yoast SEO (free and Premium) stored, without touching the plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\RedirectConverter;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\SourceFacts;
use MagneroSEO\Domain\Portability\YoastConverter;

/**
 * The places, all by exact name: the post meta "_yoast_wpseo_*" (YoastConverter::POST_KEYS); the data of every term in the ONE option "wpseo_taxonomy_meta"
 * (read once per request, only up to Capacity::SOURCE_OPTION_BYTES, unserialized without classes); the settings in the options "wpseo_titles" and
 * "wpseo_social"; the Premium redirects in the option "wpseo-premium-redirects-base" and, ONLY when that one is absent, in the older options
 * "wpseo-premium-redirects" and "wpseo-premium-redirects-regex" (the "export" options are derived copies of the same rules and are never read).
 * Nothing of Yoast is loaded, called or hooked, and nothing is written.
 */
final class YoastReader implements SourceReader {

	private const OPTION_TAXONOMY = 'wpseo_taxonomy_meta';
	private const OPTION_TITLES   = 'wpseo_titles';
	private const OPTION_SOCIAL   = 'wpseo_social';
	private const OPTION_REDIRECT = 'wpseo-premium-redirects-base';
	private const OPTION_OLD      = 'wpseo-premium-redirects';
	private const OPTION_OLD_RE   = 'wpseo-premium-redirects-regex';

	/**
	 * The decoded term option of this request: the state and the data.
	 *
	 * @var array{state: string, data: array<string, mixed>}|null
	 */
	private ?array $taxonomy = null;

	/**
	 * Creates the reader.
	 *
	 * @param SourceDb $db The bounded database reads.
	 */
	public function __construct( private readonly SourceDb $db ) {
	}

	/**
	 * The identifier of the source.
	 */
	public function provider(): string {
		return Provider::YOAST;
	}

	/**
	 * What Yoast has on this site.
	 *
	 * @return array{posts: bool, terms: bool, settings: bool, redirects: bool}
	 */
	public function detect(): array {
		return array(
			'posts'     => $this->db->any_meta( 'post', array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', '_yoast_wpseo_canonical', '_yoast_wpseo_meta-robots-noindex' ) ),
			'terms'     => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION_TAXONOMY, 1 )['state'],
			'settings'  => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION_TITLES, 1 )['state'],
			'redirects' => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION_REDIRECT, 1 )['state'] || SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION_OLD, 1 )['state'] || SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION_OLD_RE, 1 )['state'],
		);
	}

	/**
	 * Whether the source site has a site name of its own.
	 */
	public function site_name_overridden(): bool {
		$read = $this->decoded( self::OPTION_TITLES );

		return 'ok' === $read['status'] && is_string( $read['value']['website_name'] ?? null ) && '' !== trim( $read['value']['website_name'] );
	}

	/**
	 * The stored values of up to one page of posts.
	 *
	 * @param array<int, int> $ids The post IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function post_facts( array $ids ): array {
		$out = array();

		foreach ( $this->db->meta( 'post', $ids, YoastConverter::POST_KEYS ) as $id => $rows ) {
			$values = FactBuilder::meta( $rows );
			$values = FactBuilder::with_image( $values, '_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id' );
			$values = FactBuilder::with_image( $values, '_yoast_wpseo_twitter-image', '_yoast_wpseo_twitter-image-id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The stored values of up to one page of terms of one taxonomy (entries of the one option).
	 *
	 * @param string          $taxonomy The taxonomy.
	 * @param array<int, int> $ids      The term IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function term_facts( string $taxonomy, array $ids ): array {
		$data  = $this->taxonomy_data();
		$state = $this->terms_state();
		$tree  = is_array( $data[ $taxonomy ] ?? null ) ? $data[ $taxonomy ] : array();
		$out   = array();

		// The one option that holds the term data of every taxonomy could not be read (it is over the bound and was never sent, or the database failed or the value is
		// damaged): every term is refused with the word of that, never read as "this term has no Yoast data".
		if ( in_array( $state, array( 'large', 'unreadable' ), true ) ) {
			foreach ( $ids as $id ) {
				$out[ $id ] = new SourceFacts( 'large' === $state ? array( '~big' => array( self::OPTION_TAXONOMY ) ) : array( '~err' => true ) );
			}

			return $out;
		}

		foreach ( $ids as $id ) {
			$entry = $tree[ $id ] ?? null;

			if ( ! is_array( $entry ) ) {
				continue;
			}

			$values = array();

			foreach ( YoastConverter::TERM_KEYS as $key ) {
				if ( array_key_exists( $key, $entry ) && ( is_string( $entry[ $key ] ) || null === $entry[ $key ] ) ) {
					$values[ $key ] = $entry[ $key ];
				}
			}

			if ( array() === $values ) {
				continue;
			}

			$values = FactBuilder::with_image( $values, 'wpseo_opengraph-image', 'wpseo_opengraph-image-id' );
			$values = FactBuilder::with_image( $values, 'wpseo_twitter-image', 'wpseo_twitter-image-id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The decoded settings options.
	 *
	 * @return array{status: string, source: array<string, mixed>}
	 */
	public function settings(): array {
		$titles = $this->decoded( self::OPTION_TITLES );

		if ( 'ok' !== $titles['status'] ) {
			return array(
				'status' => $titles['status'],
				'source' => array(),
			);
		}

		$social = $this->decoded( self::OPTION_SOCIAL );

		return array(
			'status' => 'ok',
			'source' => array(
				'titles' => is_array( $titles['value'] ) ? $titles['value'] : array(),
				'social' => 'ok' === $social['status'] && is_array( $social['value'] ) ? $social['value'] : array(),
			),
		);
	}

	/**
	 * One page of redirect records: the current option by position, or the older options when the current one is absent.
	 *
	 * @param int    $after     The position after which the page continues.
	 * @param int    $limit     How many entries at most.
	 * @param string $home_host The host of this site.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int}
	 */
	public function redirects( int $after, int $limit, string $home_host ): array {
		$current = $this->decoded( self::OPTION_REDIRECT );
		$rows    = array();
		$legacy  = false;

		if ( 'absent' === $current['status'] ) {
			$plain = $this->decoded( self::OPTION_OLD );
			$regex = $this->decoded( self::OPTION_OLD_RE );

			if ( 'absent' === $plain['status'] && 'absent' === $regex['status'] ) {
				return $this->page( 'absent', array(), null, 0 );
			}

			if ( ( 'ok' !== $plain['status'] && 'absent' !== $plain['status'] ) || ( 'ok' !== $regex['status'] && 'absent' !== $regex['status'] ) ) {
				return $this->page( 'ok' !== $plain['status'] && 'absent' !== $plain['status'] ? $plain['status'] : $regex['status'], array(), null, 0 );
			}

			$legacy = true;

			foreach ( array(
				array( $plain, 'plain' ),
				array( $regex, 'regex' ),
			) as $pair ) {
				foreach ( is_array( $pair[0]['value'] ) ? $pair[0]['value'] : array() as $origin => $entry ) {
					if ( is_array( $entry ) ) {
						$rows[] = array(
							'origin' => (string) $origin,
							'url'    => $entry['url'] ?? ( $entry['target'] ?? '' ),
							'type'   => $entry['type'] ?? null,
							'format' => $pair[1],
						);
					}
				}
			}
		} elseif ( 'ok' !== $current['status'] ) {
			return $this->page( $current['status'], array(), null, 0 );
		} else {
			foreach ( is_array( $current['value'] ) ? array_values( $current['value'] ) : array() as $entry ) {
				if ( is_array( $entry ) ) {
					$rows[] = $entry;
				}
			}
		}

		$slice   = array_slice( $rows, max( 0, $after ), $limit );
		$records = array();
		$skipped = 0;

		foreach ( array_values( $slice ) as $offset => $entry ) {
			$record = RedirectConverter::yoast( $entry, $home_host, $legacy );

			if ( null === $record ) {
				++$skipped;

				continue;
			}

			// The cursor value of an entry is the number of entries consumed once it is taken (the position, from 1).
			$record['row'] = max( 0, $after ) + $offset + 1;
			$records[]     = $record;
		}

		$next = max( 0, $after ) + count( $slice );

		return $this->page( 'ok', $records, $next < count( $rows ) ? $next : null, $skipped );
	}

	/**
	 * A page answer.
	 *
	 * @param string                     $status  The status.
	 * @param list<array<string, mixed>> $records The records.
	 * @param int|null                   $next    The next cursor.
	 * @param int                        $skipped Entries that are no entries.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int}
	 */
	private function page( string $status, array $records, ?int $next, int $skipped ): array {
		return array(
			'status'  => $status,
			'records' => $records,
			'next'    => $next,
			'skipped' => $skipped,
			'large'   => 0,
		);
	}

	/**
	 * One option decoded without classes.
	 *
	 * @param string $name The exact option name.
	 * @return array{status: string, value: mixed} status ok, absent, large or unreadable.
	 */
	private function decoded( string $name ): array {
		$read = $this->db->option( $name );

		if ( SourceDb::OPTION_ABSENT === $read['state'] ) {
			return array(
				'status' => 'absent',
				'value'  => null,
			);
		}

		if ( SourceDb::OPTION_LARGE === $read['state'] ) {
			return array(
				'status' => 'large',
				'value'  => null,
			);
		}

		// A database that failed is not an option that is absent and not one that decodes to nothing: it is unreadable.
		if ( SourceDb::OPTION_OK !== $read['state'] ) {
			return array(
				'status' => 'unreadable',
				'value'  => null,
			);
		}

		$decoded = SafeData::stored( (string) $read['raw'] );

		return array(
			'status' => $decoded['ok'] ? 'ok' : 'unreadable',
			'value'  => $decoded['value'],
		);
	}

	/**
	 * The data of the term option, read once per request: taxonomy => term ID => fields (empty when it is absent, too large or unreadable).
	 *
	 * @return array<string, mixed>
	 */
	private function taxonomy_data(): array {
		if ( null === $this->taxonomy ) {
			$read           = $this->decoded( self::OPTION_TAXONOMY );
			$this->taxonomy = array(
				'state' => $read['status'],
				'data'  => 'ok' === $read['status'] && is_array( $read['value'] ) ? $read['value'] : array(),
			);
		}

		return $this->taxonomy['data'];
	}

	/**
	 * Why the term option could not be read ("ok" when it was read, "absent", "large" or "unreadable").
	 */
	public function terms_state(): string {
		$this->taxonomy_data();

		return null === $this->taxonomy ? 'absent' : $this->taxonomy['state'];
	}
}
