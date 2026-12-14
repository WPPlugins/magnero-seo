<?php
/**
 * The item of one edit of the SEO document of one object: the one judgement shared by the CSV import, the bulk editor and the restore of a revision.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\Planner;
use MagneroSEO\Domain\Portability\Provider;

/**
 * An edit says: for this post (or term), these fields should hold these values, and, when the person edited from what they saw, the values they saw. Everything
 * else is decided here, in this order, the same way every time:
 *
 *  1. the right of the person on that very object (Rights::refusal: the object exists, it is of a supported type, the person may edit it; for a term the taxonomy
 *     has to be the term's own). An object the person may not edit is refused with the reason. It is never coerced and never skipped quietly;
 *  2. the document of the object, read fresh (SeoTarget::snapshot): a stored document of a newer version, a damaged one, two rows, or a database that could not be
 *     asked refuses the edit with the reason;
 *  3. the values the person SAW (the "expected" values of an editor, or the latest values of a revision): a field that holds something else now is a stale
 *     editor conflict (Code::STALE_FIELD, with the field) and the whole edit is refused, so nobody's later change is written over;
 *  4. the shared planner (Planner::field_changes): a field that already holds the value is left out, a field that holds a value is kept in the mode "keep" and
 *     replaced in "overwrite";
 *  5. the item is judged by its target as the engine will judge it (SeoTarget::validate: the values after are exactly what the schema stores) and bounded
 *     (Capacity::ITEM_BYTES).
 *
 * Nothing is written. The answer carries the item (null when there is nothing to write), a refusal word and the field it is about, and the notes of the planning.
 */
final class EditPlanner {

	/**
	 * Creates the planner.
	 *
	 * @param SeoTarget $seo    The target of the SEO document (only read and validated here).
	 * @param Rights    $rights Who may write what.
	 * @param int       $blog   The ID of this site.
	 * @param string    $site   The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly SeoTarget $seo,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * Plans the edit of one object.
	 *
	 * @param int                             $index     The index the item gets.
	 * @param string                          $type      Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int                             $id        The post or term ID.
	 * @param string                          $taxonomy  The taxonomy of a term, empty for a post.
	 * @param array<string, string|bool|null> $wanted    The fields and the values they should hold (null unsets).
	 * @param string                          $mode      Provider::KEEP or Provider::OVERWRITE.
	 * @param array<string, string|bool|null> $expected  The values the person saw for some of the fields (a field that holds anything else now is a stale conflict).
	 * @param string                          $label     A plain word that names where the values came from ("csv", "bulk", "revision"), for the source keys.
	 * @param int                             $source_id The ID of the source (the line of a CSV file, the object itself), 0 for none.
	 * @param int                             $user      The user who asks.
	 * @return array{item: Item|null, code: string, field: string, notes: list<Loss>, unchanged: bool}
	 */
	public function plan( int $index, string $type, int $id, string $taxonomy, array $wanted, string $mode, array $expected, string $label, int $source_id, int $user ): array {
		$none = array(
			'item'      => null,
			'code'      => '',
			'field'     => '',
			'notes'     => array(),
			'unchanged' => false,
		);

		$probe = array();

		foreach ( $wanted as $field => $value ) {
			$probe[] = new FieldChange( (string) $field, null, $value );
		}

		$shell   = Item::make( 1, Item::TARGET_SEO, $type, $id, $taxonomy, $probe, '', $this->blog, $source_id, array(), $this->site, array() );
		$problem = $this->rights->refusal( $shell, $user );

		if ( '' !== $problem ) {
			return array_replace( $none, array( 'code' => $problem ) );
		}

		$snapshot = $this->seo->snapshot( $shell );

		if ( 'ok' !== $snapshot['status'] ) {
			return array_replace( $none, array( 'code' => $snapshot['code'] ) );
		}

		foreach ( $expected as $field => $saw ) {
			// Only a field that is written is compared: a field the person did not change cannot be written over.
			if ( array_key_exists( $field, $wanted ) && ! Canon::same( $snapshot['values'][ $field ] ?? null, $saw ) ) {
				return array_replace(
					$none,
					array(
						'code'  => Code::STALE_FIELD,
						'field' => (string) $field,
					)
				);
			}
		}

		$entries = array();

		foreach ( $wanted as $field => $value ) {
			$entries[ (string) $field ] = array(
				'value' => $value,
				'key'   => $label . ':' . $field,
				'state' => FieldChange::state_of( true, $value ),
			);
		}

		$plan = Planner::field_changes( $entries, $snapshot['values'], array(), $mode, Provider::TARGET_SEO );

		if ( array() === $plan['fields'] ) {
			return array_replace(
				$none,
				array(
					'notes'     => $plan['losses'],
					'unchanged' => true,
				)
			);
		}

		$keys = array();

		foreach ( $plan['fields'] as $change ) {
			$keys[] = $label . ':' . $change->field;
		}

		$item    = Item::make( $index, Item::TARGET_SEO, $type, $id, $taxonomy, $plan['fields'], '', $this->blog, $source_id, $keys, $this->site, $plan['losses'] );
		$invalid = $this->seo->validate( $item );

		if ( '' !== $invalid ) {
			return array_replace( $none, array( 'code' => $invalid ) );
		}

		if ( $item->size() > Capacity::ITEM_BYTES ) {
			return array_replace( $none, array( 'code' => Code::ITEM_TOO_LARGE ) );
		}

		return array_replace(
			$none,
			array(
				'item'  => $item,
				'notes' => $plan['losses'],
			)
		);
	}
}
