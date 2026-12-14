<?php
/**
 * The public facts of a location, worded for the visitor: what the shortcodes, the blocks and the editor preview all show.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use DateTimeZone;
use MagneroSEO\Domain\Local\Hours;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\MapLink;
use MagneroSEO\Domain\Local\Phone;
use WP_Locale;

/**
 * The one projection of a stored location into the words a page shows (plain, unescaped texts and lists; LocalMarkup escapes them for a page and the editor draws them
 * as text). It is built from the stored fields only, at the moment it is asked for, and it is never stored: nothing of a location is copied into a post, a block or
 * an option, so there is no second source that could drift. The words follow the language of the site (the names of the days, the date format) and its time zone for
 * "today" (the exceptions dated before it are left out). It reads and prints nothing and makes no request: the map is only the outward address of the chosen
 * provider (MapLink), the page of a location is only the permalink of a published, public page (never a private, password protected or unpublished one).
 */
final class LocalProjection {

	/**
	 * Primes the WordPress post cache for the linked pages of a list of locations in one query.
	 *
	 * @param Location[] $locations Locations whose linked page IDs should be primed.
	 */
	public function prime_pages( array $locations ): void {
		if ( ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();

		foreach ( $locations as $location ) {
			if ( $location instanceof Location && $location->page_id > 0 ) {
				$ids[ $location->page_id ] = $location->page_id;
			}
		}

		if ( array() !== $ids ) {
			_prime_post_caches( array_values( $ids ), false, false );
		}
	}

	/**
	 * The facts of a location.
	 *
	 * @param Location        $location  The location.
	 * @param LocalPrefs|null $prefs     The preferences (the map provider); null for no map link.
	 * @param bool            $with_page Whether the address of the page of the location is asked for (one lookup of the post).
	 * @return array{id: int, name: string, address: string[], phone: array{text: string, uri: string}|null, url: string, hours: array{groups: array<int, array{label: string, text: string, state: string}>, exceptions: array<int, array{label: string, note: string, text: string, state: string}>}, payments: array{methods: string[], currencies: string[]}, map: string|null, page: string}
	 */
	public function facts( Location $location, ?LocalPrefs $prefs, bool $with_page = false ): array {
		return array(
			'id'       => $location->id,
			'name'     => $location->name,
			'address'  => $location->address_lines(),
			'phone'    => '' === $location->phone ? null : array(
				'text' => $location->phone,
				'uri'  => Phone::uri( $location->phone ),
			),
			'url'      => $location->url,
			'hours'    => $this->hours( $location ),
			'payments' => array(
				'methods'    => array_map( array( $this, 'payment_label' ), $location->payments ),
				'currencies' => $location->currencies,
			),
			'map'      => null === $prefs ? null : MapLink::url( $prefs->map_provider, $location ),
			'page'     => $with_page ? $this->page_url( $location ) : '',
		);
	}

	/**
	 * The week and the upcoming exceptions of a location, worded: groups of neighbouring days with the same hours and the exceptions dated today (in the time zone of the
	 * site) or later. "state" is "closed", "all_day" or "intervals".
	 *
	 * @param Location $location The location.
	 * @return array{groups: array<int, array{label: string, text: string, state: string}>, exceptions: array<int, array{label: string, note: string, text: string, state: string}>}
	 */
	public function hours( Location $location ): array {
		$groups = array();

		foreach ( $location->hours->groups() as $group ) {
			$groups[] = array(
				'label' => $this->days_label( $group['days'] ),
				'text'  => $this->intervals_label( $group['intervals'] ),
				'state' => $this->state_of( $group['intervals'] ),
			);
		}

		$today      = wp_date( 'Y-m-d' );
		$today      = is_string( $today ) ? $today : gmdate( 'Y-m-d' );
		$exceptions = array();

		foreach ( $location->hours->upcoming( $today ) as $exception ) {
			$exceptions[] = array(
				'label' => $this->date_label( $exception['date'] ),
				'note'  => $exception['note'],
				'text'  => $this->intervals_label( $exception['intervals'] ),
				'state' => $this->state_of( $exception['intervals'] ),
			);
		}

		return array(
			'groups'     => $groups,
			'exceptions' => $exceptions,
		);
	}

	/**
	 * The address of the page that was named as the location's own, or an empty string when it is not a published, public page.
	 *
	 * @param Location $location The location.
	 */
	public function page_url( Location $location ): string {
		if ( $location->page_id < 1 || 'publish' !== get_post_status( $location->page_id ) || '' !== (string) get_post_field( 'post_password', $location->page_id ) ) {
			return '';
		}

		$url = get_permalink( $location->page_id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Whether the intervals of a day are none (closed), the whole day, or intervals.
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals; empty for closed.
	 */
	private function state_of( array $intervals ): string {
		return match ( Hours::day_text( $intervals ) ) {
			'closed' => 'closed',
			'24h' => 'all_day',
			default => 'intervals',
		};
	}

	/**
	 * The names of a group of neighbouring days: "Monday" or "Monday – Friday" (or "Monday, Wednesday" for two days).
	 *
	 * @param string[] $days Day names from Hours::DAYS.
	 */
	private function days_label( array $days ): string {
		$names = array_map( array( $this, 'day_name' ), $days );

		if ( count( $names ) > 2 ) {
			return $names[0] . ' – ' . $names[ count( $names ) - 1 ];
		}

		return implode( ', ', $names );
	}

	/**
	 * The name of a day in the language of the site.
	 *
	 * @param string $day A day name from Hours::DAYS.
	 */
	private function day_name( string $day ): string {
		global $wp_locale;

		$index = array_search( $day, array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ), true );

		return $wp_locale instanceof WP_Locale && false !== $index ? $wp_locale->get_weekday( (int) $index ) : ucfirst( $day );
	}

	/**
	 * The intervals of a day as people write them, "Closed" and "Open 24 hours" included. An interval that closes on the next day says so ("18:00–03:00 (next day)"), except
	 * one that closes at midnight, which ends the day it opened on.
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals; empty for closed.
	 */
	private function intervals_label( array $intervals ): string {
		$text = Hours::day_text( $intervals );

		if ( 'closed' === $text ) {
			return __( 'Closed', 'magnero-seo' );
		}

		if ( '24h' === $text ) {
			return __( 'Open 24 hours', 'magnero-seo' );
		}

		$labels = array();

		foreach ( $intervals as $interval ) {
			$label = $interval[0] . '–' . $interval[1];

			if ( Hours::is_overnight( $interval ) && '00:00' !== $interval[1] ) {
				/* translators: %s: an interval such as 18:00–03:00 that closes on the next day */
				$label = sprintf( __( '%s (next day)', 'magnero-seo' ), $label );
			}

			$labels[] = $label;
		}

		return implode( ', ', $labels );
	}

	/**
	 * A date written Y-m-d in the date format of the site, without any shift of time zone.
	 *
	 * @param string $date The date.
	 */
	private function date_label( string $date ): string {
		$stamp = strtotime( $date . ' 12:00:00 UTC' );
		$label = false === $stamp ? false : wp_date( (string) get_option( 'date_format' ), $stamp, new DateTimeZone( 'UTC' ) );

		return is_string( $label ) ? $label : $date;
	}

	/**
	 * The words of a payment method for the visitor.
	 *
	 * @param string $id A payment method id.
	 */
	private function payment_label( string $id ): string {
		return match ( $id ) {
			'cash' => __( 'Cash', 'magnero-seo' ),
			'credit_card' => __( 'Credit card', 'magnero-seo' ),
			'debit_card' => __( 'Debit card', 'magnero-seo' ),
			'bank_transfer' => __( 'Bank transfer', 'magnero-seo' ),
			'mobile' => __( 'Mobile payment', 'magnero-seo' ),
			'cheque' => __( 'Cheque', 'magnero-seo' ),
			default => '',
		};
	}
}
