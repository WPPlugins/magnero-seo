<?php
/**
 * The plain, escaped HTML of the public local business outputs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

/**
 * Turns the facts of LocalProjection into the HTML that a page prints, for the shortcodes and the blocks alike (so that the two cannot print different things): plain
 * elements with the classes "magneroseo-local-*", every text escaped on its way out, no script, no style file, no image, no iframe and no request. The only link that leaves
 * the site is the map link, which is a plain anchor (new tab, rel="noopener noreferrer") that exists only while the facts carry an address for it; the editor never loads a
 * map, and neither does a page. An empty string is the answer to everything that has nothing to show.
 */
final class LocalMarkup {

	/**
	 * The block of one location: the parts, in the order given, that the facts have something to show for.
	 *
	 * @param array<string, mixed> $facts The facts of the location (see LocalProjection::facts()).
	 * @param string[]             $parts The parts to show, from Parts::KNOWN.
	 */
	public function info( array $facts, array $parts ): string {
		$html = '';

		if ( in_array( 'name', $parts, true ) ) {
			$html .= '<p class="magneroseo-local-name"><strong>' . esc_html( (string) $facts['name'] ) . '</strong></p>';
		}

		if ( in_array( 'address', $parts, true ) ) {
			$html .= '<address class="magneroseo-local-address">' . implode( '<br />', array_map( 'esc_html', (array) $facts['address'] ) ) . '</address>';
		}

		if ( in_array( 'phone', $parts, true ) && is_array( $facts['phone'] ) ) {
			$html .= '<p class="magneroseo-local-phone"><a href="' . esc_url( (string) $facts['phone']['uri'], array( 'tel' ) ) . '">' . esc_html( (string) $facts['phone']['text'] ) . '</a></p>';
		}

		if ( in_array( 'url', $parts, true ) && '' !== $facts['url'] ) {
			$html .= '<p class="magneroseo-local-url"><a href="' . esc_url( (string) $facts['url'] ) . '" rel="noopener">' . esc_html( (string) $facts['url'] ) . '</a></p>';
		}

		if ( in_array( 'hours', $parts, true ) ) {
			$html .= $this->hours_html( (array) $facts['hours'] );
		}

		if ( in_array( 'payments', $parts, true ) ) {
			$html .= $this->payments_html( (array) $facts['payments'] );
		}

		if ( in_array( 'map', $parts, true ) ) {
			$html .= $this->map_html( $facts['map'] );
		}

		return '' === $html ? '' : '<div class="magneroseo-local magneroseo-local-info">' . $html . '</div>';
	}

	/**
	 * The block of the opening hours of one location, or an empty string when nothing is stated.
	 *
	 * @param array<string, mixed> $facts The facts of the location (see LocalProjection::facts()).
	 */
	public function hours( array $facts ): string {
		$html = $this->hours_html( (array) $facts['hours'] );

		return '' === $html ? '' : '<div class="magneroseo-local magneroseo-local-hours-block">' . $html . '</div>';
	}

	/**
	 * The list of locations: name, address, telephone and a link to the location's own page when the facts carry one.
	 *
	 * @param array<int, array<string, mixed>> $items The facts of each location, with the address of its page asked for.
	 */
	public function listing( array $items ): string {
		$html = '';

		foreach ( $items as $facts ) {
			$line = '<strong>' . esc_html( (string) $facts['name'] ) . '</strong> ' . esc_html( implode( ', ', (array) $facts['address'] ) );

			if ( is_array( $facts['phone'] ) ) {
				$line .= ' <a href="' . esc_url( (string) $facts['phone']['uri'], array( 'tel' ) ) . '">' . esc_html( (string) $facts['phone']['text'] ) . '</a>';
			}

			if ( '' !== $facts['page'] ) {
				$line .= ' <a href="' . esc_url( (string) $facts['page'] ) . '">' . esc_html__( 'Location page', 'magnero-seo' ) . '</a>';
			}

			$html .= '<li class="magneroseo-local-item">' . $line . '</li>';
		}

		return '' === $html ? '' : '<ul class="magneroseo-local magneroseo-local-list">' . $html . '</ul>';
	}

	/**
	 * The week and the upcoming exceptions as definition lists, or an empty string when nothing is stated.
	 *
	 * @param array<string, mixed> $hours The "hours" of the facts: "groups" and "exceptions".
	 */
	private function hours_html( array $hours ): string {
		$html = '';

		foreach ( (array) $hours['groups'] as $group ) {
			$html .= '<dt>' . esc_html( (string) $group['label'] ) . '</dt><dd>' . esc_html( (string) $group['text'] ) . '</dd>';
		}

		$exceptions = '';

		foreach ( (array) $hours['exceptions'] as $exception ) {
			$exceptions .= '<dt>' . esc_html( (string) $exception['label'] ) . ( '' === $exception['note'] ? '' : ' ' . esc_html( (string) $exception['note'] ) ) . '</dt><dd>' . esc_html( (string) $exception['text'] ) . '</dd>';
		}

		if ( '' === $html && '' === $exceptions ) {
			return '';
		}

		return ( '' === $html ? '' : '<dl class="magneroseo-local-hours">' . $html . '</dl>' ) . ( '' === $exceptions ? '' : '<dl class="magneroseo-local-hours-exceptions">' . $exceptions . '</dl>' );
	}

	/**
	 * The accepted payment methods and currencies, as one sentence each, or an empty string when there are none.
	 *
	 * @param array<string, mixed> $payments The "payments" of the facts: "methods" and "currencies".
	 */
	private function payments_html( array $payments ): string {
		$html = '';

		if ( array() !== $payments['methods'] ) {
			$html .= '<p class="magneroseo-local-payments">' . esc_html__( 'Payment methods:', 'magnero-seo' ) . ' ' . esc_html( implode( ', ', (array) $payments['methods'] ) ) . '</p>';
		}

		if ( array() !== $payments['currencies'] ) {
			$html .= '<p class="magneroseo-local-currencies">' . esc_html__( 'Currencies accepted:', 'magnero-seo' ) . ' ' . esc_html( implode( ', ', (array) $payments['currencies'] ) ) . '</p>';
		}

		return $html;
	}

	/**
	 * The map link, or an empty string when no provider is chosen (the facts carry no address for it).
	 *
	 * @param mixed $url The "map" of the facts: an address or null.
	 */
	private function map_html( mixed $url ): string {
		return is_string( $url ) && '' !== $url ? '<p class="magneroseo-local-map"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open map', 'magnero-seo' ) . '</a></p>' : '';
	}
}
