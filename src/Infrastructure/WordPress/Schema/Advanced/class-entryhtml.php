<?php
/**
 * The visible HTML of a saved schema entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\Types;

/**
 * Prints what an entry says as plain, safe markup for the visitors of a page, from the saved entry and from nothing else. It is what the shortcode
 * of the entry shows, so the structured data and the visible text have one source: a question, a step, an ingredient, a price and a stock state that are
 * written as structured data are the ones the shortcode prints.
 *
 * The markup is fixed: a wrapper div with two classes, headings, paragraphs, definition, bulleted and numbered lists, and links for the addresses. Every
 * text goes through esc_html(), every address through esc_url(), every class and attribute through esc_attr(); nothing the entry holds is ever markup.
 * FAQ questions and answers, the steps of a how-to and the ingredients and instructions of a recipe have their own layout; every other type prints a
 * definition list of its facts, named with the (English) labels of the field table. Durations are written in words, a price as the amount and the
 * currency code, and a stock state as words ("In Stock"), exactly what the entry says and nothing added.
 *
 * It does not print what is not in the entry: no rating, no review, no price that was not given and no claim about search results.
 */
final class EntryHtml {

	/**
	 * The HTML of an entry, an empty string for an entry that has nothing to show.
	 *
	 * @param Entry $entry The entry.
	 */
	public static function render( Entry $entry ): string {
		$body = match ( $entry->type ) {
			'FAQPage' => self::faq( $entry->values ),
			'HowTo' => self::how_to( $entry->values ),
			'Recipe' => self::recipe( $entry->values ),
			default => self::facts( $entry ),
		};

		if ( '' === $body ) {
			return '';
		}

		return '<div class="magneroseo-schema-entry magneroseo-schema-' . esc_attr( strtolower( $entry->type ) ) . '" data-magneroseo-entry="' . esc_attr( $entry->id ) . '">' . $body . '</div>';
	}

	/**
	 * The questions and answers of a FAQ page.
	 *
	 * @param array<string, mixed> $v The values.
	 */
	private static function faq( array $v ): string {
		$out = isset( $v['name'] ) ? '<h2>' . esc_html( (string) $v['name'] ) . '</h2>' : '';

		if ( empty( $v['questions'] ) || ! is_array( $v['questions'] ) ) {
			return '';
		}

		$items = '';

		foreach ( $v['questions'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['question'], $item['answer'] ) ) {
				continue;
			}

			$items .= '<dt>' . esc_html( (string) $item['question'] ) . '</dt><dd>' . esc_html( (string) $item['answer'] ) . '</dd>';
		}

		return '' === $items ? '' : $out . '<dl>' . $items . '</dl>';
	}

	/**
	 * A how-to: its name, its description, the time, the supplies and tools and the numbered steps.
	 *
	 * @param array<string, mixed> $v The values.
	 */
	private static function how_to( array $v ): string {
		if ( empty( $v['steps'] ) || ! is_array( $v['steps'] ) ) {
			return '';
		}

		$out  = isset( $v['name'] ) ? '<h2>' . esc_html( (string) $v['name'] ) . '</h2>' : '';
		$out .= isset( $v['description'] ) ? '<p>' . esc_html( (string) $v['description'] ) . '</p>' : '';
		$out .= isset( $v['totalTime'] ) ? '<p>' . esc_html__( 'Total time:', 'magnero-seo' ) . ' ' . esc_html( self::duration( (string) $v['totalTime'] ) ) . '</p>' : '';
		$out .= self::bullets( __( 'Supplies', 'magnero-seo' ), $v['supply'] ?? array() );
		$out .= self::bullets( __( 'Tools', 'magnero-seo' ), $v['tool'] ?? array() );
		$out .= '<h3>' . esc_html__( 'Steps', 'magnero-seo' ) . '</h3>' . self::steps( $v['steps'] );

		return $out;
	}

	/**
	 * A recipe: its name, its description, the times, the yield, the ingredients and the numbered instructions.
	 *
	 * @param array<string, mixed> $v The values.
	 */
	private static function recipe( array $v ): string {
		if ( empty( $v['recipeIngredient'] ) || empty( $v['recipeInstructions'] ) || ! is_array( $v['recipeInstructions'] ) ) {
			return '';
		}

		$out  = isset( $v['name'] ) ? '<h2>' . esc_html( (string) $v['name'] ) . '</h2>' : '';
		$out .= isset( $v['description'] ) ? '<p>' . esc_html( (string) $v['description'] ) . '</p>' : '';

		$times = array(
			'prepTime'  => __( 'Preparation time:', 'magnero-seo' ),
			'cookTime'  => __( 'Cooking time:', 'magnero-seo' ),
			'totalTime' => __( 'Total time:', 'magnero-seo' ),
		);

		foreach ( $times as $name => $label ) {
			if ( isset( $v[ $name ] ) ) {
				$out .= '<p>' . esc_html( $label ) . ' ' . esc_html( self::duration( (string) $v[ $name ] ) ) . '</p>';
			}
		}

		$out .= isset( $v['recipeYield'] ) ? '<p>' . esc_html__( 'Yield:', 'magnero-seo' ) . ' ' . esc_html( (string) $v['recipeYield'] ) . '</p>' : '';
		$out .= self::bullets( __( 'Ingredients', 'magnero-seo' ), $v['recipeIngredient'] );
		$out .= '<h3>' . esc_html__( 'Instructions', 'magnero-seo' ) . '</h3>' . self::steps( $v['recipeInstructions'] );

		return $out;
	}

	/**
	 * The definition list of the facts of an entry of any other type: each field that is given, with its label.
	 *
	 * @param Entry $entry The entry.
	 */
	private static function facts( Entry $entry ): string {
		$rows = '';

		foreach ( Types::fields( $entry->type ) as $field ) {
			$name = (string) $field['name'];

			if ( ! isset( $entry->values[ $name ] ) ) {
				continue;
			}

			$text = self::flat( $field, $entry->values[ $name ] );

			if ( '' !== $text ) {
				$rows .= '<dt>' . esc_html( (string) $field['label'] ) . '</dt><dd>' . $text . '</dd>';
			}
		}

		return '' === $rows ? '' : '<dl>' . $rows . '</dl>';
	}

	/**
	 * One value of a field as escaped HTML text: a scalar as it is (an address as a link, a duration in words), a flag as "Yes", an offer as its price,
	 * currency and stock state, an object or a list as its parts joined.
	 *
	 * @param array<string, mixed> $field The field spec.
	 * @param mixed                $value The stored value.
	 */
	private static function flat( array $field, mixed $value ): string {
		$kind = (string) $field['kind'];

		if ( 'offers' === ( $field['name'] ?? '' ) && is_array( $value ) ) {
			return self::offer( $value );
		}

		if ( 'list' === $kind && is_array( $value ) ) {
			$parts = array();

			foreach ( $value as $item ) {
				$part = self::flat_member( (array) $field['item'], $item );

				if ( '' !== $part ) {
					$parts[] = $part;
				}
			}

			return implode( '; ', $parts );
		}

		return self::flat_member( $field, $value );
	}

	/**
	 * One member as escaped HTML text.
	 *
	 * @param array<string, mixed> $spec  The spec of the member.
	 * @param mixed                $value The stored value.
	 */
	private static function flat_member( array $spec, mixed $value ): string {
		$kind = (string) ( $spec['kind'] ?? '' );

		if ( 'object' === $kind && is_array( $value ) ) {
			$parts = array();

			foreach ( (array) $spec['fields'] as $member ) {
				$name = (string) $member['name'];

				if ( isset( $value[ $name ] ) && 'siteIdentity' !== $name ) {
					$part = self::flat_member( $member, $value[ $name ] );

					if ( '' !== $part ) {
						$parts[] = $part;
					}
				}
			}

			return implode( ', ', $parts );
		}

		if ( true === $value ) {
			return esc_html__( 'Yes', 'magnero-seo' );
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = (string) $value;

		return match ( $kind ) {
			'url' => '<a href="' . esc_url( $text ) . '">' . esc_html( $text ) . '</a>',
			'duration' => esc_html( self::duration( $text ) ),
			default => esc_html( $text ),
		};
	}

	/**
	 * An offer as its price, currency and stock state.
	 *
	 * @param array<string, mixed> $offer The values of the offer.
	 */
	private static function offer( array $offer ): string {
		$text = esc_html( (string) ( $offer['price'] ?? '' ) . ' ' . (string) ( $offer['priceCurrency'] ?? '' ) );

		if ( isset( $offer['availability'] ) ) {
			$text .= ' (' . esc_html( trim( (string) preg_replace( '/(?<=[a-z])(?=[A-Z])/', ' ', (string) $offer['availability'] ) ) ) . ')';
		}

		if ( isset( $offer['priceValidUntil'] ) ) {
			$text .= ', ' . esc_html__( 'price valid until', 'magnero-seo' ) . ' ' . esc_html( (string) $offer['priceValidUntil'] );
		}

		return trim( $text );
	}

	/**
	 * A bulleted list under a heading, empty for no items.
	 *
	 * @param string $heading The heading.
	 * @param mixed  $items   The items, a list of texts.
	 */
	private static function bullets( string $heading, mixed $items ): string {
		if ( ! is_array( $items ) || array() === $items ) {
			return '';
		}

		$out = '<h3>' . esc_html( $heading ) . '</h3><ul>';

		foreach ( $items as $item ) {
			$out .= '<li>' . esc_html( (string) $item ) . '</li>';
		}

		return $out . '</ul>';
	}

	/**
	 * The numbered steps of a how-to or a recipe.
	 *
	 * @param mixed $steps The steps, a list of arrays with "text" and perhaps "name", "url" and "image".
	 */
	private static function steps( mixed $steps ): string {
		if ( ! is_array( $steps ) ) {
			return '';
		}

		$out = '<ol>';

		foreach ( $steps as $step ) {
			$out .= '<li>' . ( isset( $step['name'] ) ? '<strong>' . esc_html( (string) $step['name'] ) . '</strong> ' : '' ) . esc_html( (string) ( $step['text'] ?? '' ) ) . '</li>';
		}

		return $out . '</ol>';
	}

	/**
	 * An ISO 8601 duration in words ("1 hour 30 minutes"). A value that is not a duration of the accepted shape is returned as it is.
	 *
	 * @param string $duration The duration.
	 */
	private static function duration( string $duration ): string {
		if ( 1 !== preg_match( '/\AP(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)(?:\.\d+)?S)?)?\z/', $duration, $found ) ) {
			return $duration;
		}

		$parts = array();

		foreach ( array( 1, 2, 3, 4, 5, 6, 7 ) as $index ) {
			$number = isset( $found[ $index ] ) && '' !== $found[ $index ] ? (int) $found[ $index ] : 0;

			if ( $number > 0 ) {
				$parts[] = self::unit( $index, $number );
			}
		}

		return array() === $parts ? $duration : implode( ' ', $parts );
	}

	/**
	 * A number of one unit of a duration in words.
	 *
	 * @param int $index  The group of the duration pattern: 1 years, 2 months, 3 weeks, 4 days, 5 hours, 6 minutes, 7 seconds.
	 * @param int $number The number, at least 1.
	 */
	private static function unit( int $index, int $number ): string {
		return match ( $index ) {
			/* translators: %d: number of years */
			1 => sprintf( _n( '%d year', '%d years', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of months */
			2 => sprintf( _n( '%d month', '%d months', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of weeks */
			3 => sprintf( _n( '%d week', '%d weeks', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of days */
			4 => sprintf( _n( '%d day', '%d days', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of hours */
			5 => sprintf( _n( '%d hour', '%d hours', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of minutes */
			6 => sprintf( _n( '%d minute', '%d minutes', $number, 'magnero-seo' ), $number ),
			/* translators: %d: number of seconds */
			default => sprintf( _n( '%d second', '%d seconds', $number, 'magnero-seo' ), $number ),
		};
	}
}
