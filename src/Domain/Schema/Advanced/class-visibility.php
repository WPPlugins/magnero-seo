<?php
/**
 * The visible content policy of the advanced schema entries.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * Decides, for one entry, whether its content may be written as structured data, from the evidence the adapter gives (VisibleEvidence). The product does
 * not take anybody's word for visibility: there is no checkbox that says "this is on the page".
 *
 *  - "shortcode": the post holds the shortcode of the entry in its own content. The shortcode prints the saved entry, so what is seen and what is
 *    written are the same. Without the shortcode the entry is excluded ("not_visible").
 *  - "post_text": every text that the type names as visible (Types::visible(): all the questions and answers, the steps, the ingredients and
 *    instructions, the name or the title) has to be found in the plain text of the post. A list item that is not found is left out ("item_not_visible")
 *    and the node keeps the others; a name that is not found excludes the entry; a comparison that cannot be made excludes it too
 *    ("visibility_unverifiable"). The comparison is conservative and exact after the normalisation, not a promise about the rendered page: text that a
 *    page builder or a theme prints from a dynamic source is not seen, and an entry whose content is only there is not written.
 *  - "none": nothing is compared and the entry is written with the fixed note "visibility_unchecked". The content types (FAQ, HowTo, Recipe) never
 *    take "none".
 *  - Offers (the price, the currency and the stock state of a Product, a Car, an application or an event) are the one thing that text comparison cannot
 *    prove: the words for "in stock" differ by language and theme. An entry that has an offer is written only with "shortcode" (which prints the offer
 *    from the saved entry); with any other way it is excluded ("not_visible", field "offers"), so a price or a stock state that nobody can see on the
 *    page is never written.
 *
 * Pure: it only asks the evidence the questions of the interface.
 */
final class Visibility {

	/**
	 * Applies the policy to an entry.
	 *
	 * @param Entry                $entry    The entry, its placeholders already filled.
	 * @param string               $origin   The origin for the diagnostics: "post" or "template:" and the identifier of the template.
	 * @param VisibleEvidence|null $evidence The evidence of the post, null when there is none to give.
	 * @return array{entry: Entry|null, diagnostics: list<Diagnostic>} The entry as it may be written (null when it may not) and the fixed diagnostics.
	 */
	public static function apply( Entry $entry, string $origin, ?VisibleEvidence $evidence ): array {
		// An offer (price, currency, availability) is proven by the shortcode of the entry alone, whatever else the entry says.
		foreach ( Types::proof( $entry->type ) as $name ) {
			if ( isset( $entry->values[ $name ] ) && Types::VISIBILITY_SHORTCODE !== $entry->visibility ) {
				return self::refused( $entry, $origin, Diagnostic::NOT_VISIBLE, $name );
			}
		}

		if ( Types::VISIBILITY_NONE === $entry->visibility ) {
			return array(
				'entry'       => $entry,
				'diagnostics' => array( new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::VISIBILITY_UNCHECKED, '', Diagnostic::NOTE ) ),
			);
		}

		if ( null === $evidence || ! $evidence->verifiable() ) {
			return self::refused( $entry, $origin, Diagnostic::VISIBILITY_UNVERIFIABLE );
		}

		if ( Types::VISIBILITY_SHORTCODE === $entry->visibility ) {
			return $evidence->shortcode( $entry->id ) ? self::kept( $entry ) : self::refused( $entry, $origin, Diagnostic::NOT_VISIBLE );
		}

		return self::by_text( $entry, $origin, $evidence );
	}

	/**
	 * Compares the visible texts of an entry with the text of the post.
	 *
	 * @param Entry           $entry    The entry.
	 * @param string          $origin   The origin for the diagnostics.
	 * @param VisibleEvidence $evidence The evidence.
	 * @return array{entry: Entry|null, diagnostics: list<Diagnostic>}
	 */
	private static function by_text( Entry $entry, string $origin, VisibleEvidence $evidence ): array {
		$visible     = Types::visible( $entry->type );
		$values      = $entry->values;
		$diagnostics = array();

		foreach ( $visible['scalars'] as $name ) {
			if ( isset( $values[ $name ] ) && is_string( $values[ $name ] ) && ! $evidence->contains( $values[ $name ] ) ) {
				return self::refused( $entry, $origin, Diagnostic::NOT_VISIBLE, $name );
			}
		}

		foreach ( $visible['lists'] as $name => $members ) {
			if ( ! isset( $values[ $name ] ) || ! is_array( $values[ $name ] ) ) {
				continue;
			}

			$kept = array();

			foreach ( $values[ $name ] as $index => $item ) {
				if ( self::item_found( $item, $members, $evidence ) ) {
					$kept[] = $item;

					continue;
				}

				$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::ITEM_NOT_VISIBLE, $name . '.' . $index, Diagnostic::DROPPED );
			}

			if ( array() === $kept ) {
				unset( $values[ $name ] );
			} else {
				$values[ $name ] = $kept;
			}
		}

		return array(
			'entry'       => $entry->with_values( $values ),
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * Whether every named text of an item of a list is on the page: the members of an object item, or the text of a plain item.
	 *
	 * @param mixed              $item     The item.
	 * @param array<int, string> $members  The names of the members that have to be found; none for a list of plain texts.
	 * @param VisibleEvidence    $evidence The evidence.
	 *
	 * @phpstan-param list<string> $members
	 */
	private static function item_found( mixed $item, array $members, VisibleEvidence $evidence ): bool {
		if ( array() === $members ) {
			return is_string( $item ) && $evidence->contains( $item );
		}

		if ( ! is_array( $item ) ) {
			return false;
		}

		foreach ( $members as $member ) {
			if ( ! isset( $item[ $member ] ) || ! is_string( $item[ $member ] ) || ! $evidence->contains( $item[ $member ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An entry that is kept as it is.
	 *
	 * @param Entry $entry The entry.
	 * @return array{entry: Entry, diagnostics: list<Diagnostic>}
	 */
	private static function kept( Entry $entry ): array {
		return array(
			'entry'       => $entry,
			'diagnostics' => array(),
		);
	}

	/**
	 * An entry that is not written.
	 *
	 * @param Entry  $entry  The entry.
	 * @param string $origin The origin for the diagnostics.
	 * @param string $code   The fixed code.
	 * @param string $field  The finite name of the field, empty for none.
	 * @return array{entry: null, diagnostics: list<Diagnostic>}
	 */
	private static function refused( Entry $entry, string $origin, string $code, string $field = '' ): array {
		return array(
			'entry'       => null,
			'diagnostics' => array( new Diagnostic( $origin, $entry->id, $entry->type, $code, $field ) ),
		);
	}
}
