<?php
/**
 * The preview of an import of posts and terms from another SEO plugin: a bounded, keyset-ordered scan that plans at most one operation part.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Conversion;
use MagneroSEO\Domain\Portability\ConvertOptions;
use MagneroSEO\Domain\Portability\Converters;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\Planner;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\SourceFacts;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostManagement;

/**
 * What one preview does, in this order, and what it never does:
 *
 *  1. It walks the posts (or the terms of one taxonomy) of the supported types by the primary key, one page of Capacity::READ_PAGE at a time, from the cursor
 *     it was given, and asks the reader of the source for the stored values of that page only. It never loads the whole site, never counts, and stops
 *     after Capacity::SCAN_OBJECTS objects (the answer says so and gives the cursor to continue from).
 *  2. For each object that holds a value of the source it converts the values (a declarative, pure conversion; no callback of the source), asks the
 *     person's right on that very object (an object the person may not edit is skipped and counted, never coerced), reads the CURRENT values of the
 *     target (the SEO document, the focus document, the typed schema entries) and keeps only the fields that really change. A field the target already has
 *     a value for is kept in the mode "keep" (the default), and replaced in the mode "overwrite". Blocked fields (a loss that blocks them) are never in the
 *     plan; an object whose source data is damaged (a key with two different values, an unreadable value) or whose target document cannot be written (a
 *     newer version, damaged, two rows) is refused as a whole and counted.
 *  3. It packs the plan into ONE operation part: whole objects only, at most Capacity::OBJECTS items and Capacity::item_budget() bytes with every before and
 *     after value; an object that does not fit starts the next part (the cursor), an object whose own rollback data is larger than Capacity::ITEM_BYTES is
 *     refused with a code. Nothing is cut and nothing is dropped.
 *
 * It writes nothing, anywhere. The plan becomes an operation only when the engine stores it as a preview, and nothing is written to a target until a
 * person confirms exactly that preview.
 */
final class ImportPlanner {

	/**
	 * The room an operation keeps for its header and the summary of the request.
	 */
	private const HEADER_ROOM = 6144;

	/**
	 * Creates the planner.
	 *
	 * @param Sources             $sources  The readers of the four sources.
	 * @param SourceDb            $db       The bounded database reads (the pages of IDs).
	 * @param SeoTarget           $seo      The target of the SEO document (only read here).
	 * @param FocusTarget         $focus    The target of the focus document (only read here).
	 * @param PostManagement|null $schema  The service of the typed schema entries, null when it is not wired.
	 * @param ObjectSupport       $support  The supported post types and taxonomies.
	 * @param Rights              $rights   Who may write what.
	 * @param int                 $blog     The ID of this site.
	 * @param string              $site     The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly Sources $sources,
		private readonly SourceDb $db,
		private readonly SeoTarget $seo,
		private readonly FocusTarget $focus,
		private readonly ?PostManagement $schema,
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * Plans one part of an import of posts or terms.
	 *
	 * @param string               $provider A Provider identifier.
	 * @param string               $scope    Provider::SCOPE_POSTS or Provider::SCOPE_TERMS.
	 * @param array<string, mixed> $params   targets (list), mode, accept_semantic (bool), taxonomy (for terms), after (the cursor).
	 * @param int                  $user     The user who asks (the rights of every object are asked for this person).
	 */
	public function plan( string $provider, string $scope, array $params, int $user ): Plan {
		$reader = $this->sources->reader( $provider );

		if ( null === $reader ) {
			return Plan::refused( Code::PROVIDER_UNKNOWN );
		}

		if ( ! in_array( $scope, array( Provider::SCOPE_POSTS, Provider::SCOPE_TERMS ), true ) ) {
			return Plan::refused( Code::INVALID_REQUEST );
		}

		$terms    = Provider::SCOPE_TERMS === $scope;
		$targets  = $this->targets( $params, $terms );
		$mode     = isset( $params['mode'] ) && in_array( $params['mode'], Provider::MODES, true ) ? (string) $params['mode'] : Provider::KEEP;
		$taxonomy = $terms ? (string) ( $params['taxonomy'] ?? '' ) : '';
		$after    = isset( $params['after'] ) && is_int( $params['after'] ) && $params['after'] > 0 ? $params['after'] : 0;
		$options  = new ConvertOptions( true === ( $params['accept_semantic'] ?? false ), $reader->site_name_overridden(), $targets );

		if ( $terms && ( '' === $taxonomy || ! $this->support->supports_taxonomy( $taxonomy ) ) ) {
			return Plan::refused( Code::INVALID_REQUEST );
		}

		if ( ! $terms && array() === $this->support->post_types() ) {
			return Plan::refused( Code::NOTHING_TO_DO );
		}

		$request = array(
			'op'       => 'import',
			'scope'    => $scope,
			'targets'  => $targets,
			'mode'     => $mode,
			'accept'   => $options->accept_semantic,
			'taxonomy' => $taxonomy,
			'after'    => $after,
		);

		$stats = array(
			'scanned'   => 0,
			'with_data' => 0,
			'objects'   => 0,
			'unchanged' => 0,
			'forbidden' => 0,
			'refused'   => 0,
			'too_large' => 0,
			'losses'    => array(),
		);

		$items = array();
		$bytes = 0;
		$last  = $after;
		$next  = null;

		while ( true ) {
			if ( $stats['scanned'] >= Capacity::SCAN_OBJECTS ) {
				$next                = array( 'after' => $last );
				$stats['scan_limit'] = true;

				break;
			}

			$ids = $terms ? $this->db->term_ids( $taxonomy, $last, Capacity::READ_PAGE ) : $this->db->post_ids( $last, Capacity::READ_PAGE, $this->support->post_types() );

			// A page of IDs that the database could not give is a failed read, never "there are no more objects": the preview is refused, not made from what was read so far.
			if ( null === $ids ) {
				$request['stats'] = $stats;

				return Plan::refused( Code::READ_FAILED, $request );
			}

			if ( array() === $ids ) {
				break;
			}

			$facts = $terms ? $reader->term_facts( $taxonomy, $ids ) : $reader->post_facts( $ids );
			$stop  = false;

			foreach ( $ids as $id ) {
				++$stats['scanned'];

				$found = $facts[ $id ] ?? null;

				if ( null === $found ) {
					$last = $id;

					continue;
				}

				++$stats['with_data'];

				$made = $this->object( $provider, $terms, $id, $taxonomy, $found, $options, $mode, $user, count( $items ) + 1, $stats );

				if ( array() !== $made ) {
					$size = 0;

					foreach ( $made as $item ) {
						$size += $item->size();
					}

					if ( count( $items ) + count( $made ) > Capacity::OBJECTS || $bytes + $size > Capacity::item_budget() - self::HEADER_ROOM ) {
						$stop = true;

						break;
					}

					$bytes += $size;
					$items  = array_merge( $items, $made );

					++$stats['objects'];
				}

				$last = $id;
			}

			if ( $stop ) {
				$next = array( 'after' => $last );

				break;
			}

			if ( count( $ids ) < Capacity::READ_PAGE ) {
				break;
			}
		}

		$request['stats'] = $stats;

		return array() === $items && null === $next ? Plan::refused( Code::NOTHING_TO_DO, $request ) : Plan::ok( $items, $request, $next );
	}

	/**
	 * The items of one object (at most one per target), empty when there is nothing to write or the object is skipped; the counters are updated.
	 *
	 * @param string               $provider A Provider identifier.
	 * @param bool                 $term     Whether the object is a term.
	 * @param int                  $id       The post or term ID.
	 * @param string               $taxonomy The taxonomy of a term.
	 * @param SourceFacts          $facts    The values of the source.
	 * @param ConvertOptions       $options  The options.
	 * @param string               $mode     Provider::KEEP or Provider::OVERWRITE.
	 * @param int                  $user     The user who asks.
	 * @param int                  $index    The index the first item gets.
	 * @param array<string, mixed> $stats    The counters of the scan.
	 * @return list<Item>
	 */
	private function object( string $provider, bool $term, int $id, string $taxonomy, SourceFacts $facts, ConvertOptions $options, string $mode, int $user, int $index, array &$stats ): array {
		$type = $term ? Item::OBJECT_TERM : Item::OBJECT_POST;

		if ( array() !== Converters::source_losses( $facts ) ) {
			++$stats['refused'];
			$this->count( $stats, Converters::source_losses( $facts ) );

			return array();
		}

		$conversion = $term ? Converters::term( $provider, $facts, $options ) : Converters::post( $provider, $facts, $options );

		if ( null === $conversion ) {
			return array();
		}

		$this->count( $stats, $conversion->losses );

		foreach ( $conversion->losses as $loss ) {
			if ( $loss->is_blocking() && '' === $loss->field ) {
				++$stats['refused'];

				return array();
			}
		}

		if ( ! $conversion->has_values() ) {
			++$stats['unchanged'];

			return array();
		}

		$probe = Item::make( 1, Item::TARGET_SEO, $type, $id, $taxonomy, array(), $provider, $this->blog, $id, array(), $this->site, array() );

		if ( '' !== $this->rights->refusal( $probe, $user ) ) {
			++$stats['forbidden'];

			return array();
		}

		$items = array();
		$notes = array();

		$seo = $this->seo_item( $provider, $type, $id, $taxonomy, $conversion, $mode, $index, $notes );

		if ( 'refused' === $seo['status'] ) {
			++$stats['refused'];
			$this->count( $stats, array( new Loss( $seo['code'] ) ) );

			return array();
		}

		if ( null !== $seo['item'] ) {
			$items[] = $seo['item'];
		}

		if ( ! $term && $options->wants( Provider::TARGET_FOCUS ) && array() !== $conversion->focus ) {
			$focus = $this->focus_item( $provider, $id, $conversion, $mode, $index + count( $items ), $notes );

			if ( 'refused' === $focus['status'] ) {
				++$stats['refused'];
				$this->count( $stats, array( new Loss( $focus['code'] ) ) );

				return array();
			}

			if ( null !== $focus['item'] ) {
				$items[] = $focus['item'];
			}
		}

		if ( ! $term && $options->wants( Provider::TARGET_SCHEMA ) && array() !== $conversion->entries && null !== $this->schema ) {
			$schema = $this->schema_item( $provider, $id, $conversion, $index + count( $items ), $notes );

			if ( null !== $schema ) {
				$items[] = $schema;
			}
		}

		if ( array() === $items ) {
			++$stats['unchanged'];

			return array();
		}

		// The losses and the notes of the planning belong to the first item of the object (the others carry none, so nothing is counted twice).
		$all_losses = array_merge( $conversion->losses, $notes );
		$items[0]   = $items[0]->with( array( 'losses' => Item::bounded_losses( $all_losses ) ) );

		foreach ( $items as $item ) {
			if ( $item->size() > Capacity::ITEM_BYTES ) {
				++$stats['too_large'];

				return array();
			}
		}

		return $items;
	}

	/**
	 * The item of the SEO document of one object.
	 *
	 * @param string           $provider   A Provider identifier.
	 * @param string           $type       Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int              $id         The post or term ID.
	 * @param string           $taxonomy   The taxonomy of a term.
	 * @param Conversion       $conversion The conversion.
	 * @param string           $mode       Provider::KEEP or Provider::OVERWRITE.
	 * @param int              $index      The index of the item.
	 * @param array<int, Loss> $notes      The notes of the planning, appended to.
	 * @return array{status: string, code: string, item: Item|null}
	 *
	 * @phpstan-param list<Loss> $notes
	 */
	private function seo_item( string $provider, string $type, int $id, string $taxonomy, Conversion $conversion, string $mode, int $index, array &$notes ): array {
		if ( array() === $conversion->fields ) {
			return array(
				'status' => 'ok',
				'code'   => '',
				'item'   => null,
			);
		}

		$probe = array();

		foreach ( $conversion->fields as $field => $entry ) {
			$probe[] = new FieldChange( $field, null, $entry['value'] );
		}

		$snapshot = $this->seo->snapshot( Item::make( 1, Item::TARGET_SEO, $type, $id, $taxonomy, $probe, $provider, $this->blog, $id, array(), $this->site, array() ) );

		if ( 'ok' !== $snapshot['status'] ) {
			return array(
				'status' => 'refused',
				'code'   => $snapshot['code'],
				'item'   => null,
			);
		}

		$plan  = Planner::field_changes( $conversion->fields, $snapshot['values'], array(), $mode, Provider::TARGET_SEO );
		$notes = array_merge( $notes, $plan['losses'] );

		if ( array() === $plan['fields'] ) {
			return array(
				'status' => 'ok',
				'code'   => '',
				'item'   => null,
			);
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'item'   => Item::make( $index, Item::TARGET_SEO, $type, $id, $taxonomy, $plan['fields'], $provider, $this->blog, $id, Conversion::keys_of( $conversion->fields ), $this->site, array() ),
		);
	}

	/**
	 * The item of the focus document of one post.
	 *
	 * @param string           $provider   A Provider identifier.
	 * @param int              $id         The post ID.
	 * @param Conversion       $conversion The conversion.
	 * @param string           $mode       Provider::KEEP or Provider::OVERWRITE.
	 * @param int              $index      The index of the item.
	 * @param array<int, Loss> $notes      The notes of the planning, appended to.
	 * @return array{status: string, code: string, item: Item|null}
	 *
	 * @phpstan-param list<Loss> $notes
	 */
	private function focus_item( string $provider, int $id, Conversion $conversion, string $mode, int $index, array &$notes ): array {
		$probe = array();

		foreach ( $conversion->focus as $field => $entry ) {
			$probe[] = new FieldChange( $field, null, $entry['value'] );
		}

		$snapshot = $this->focus->snapshot( Item::make( 1, Item::TARGET_FOCUS, Item::OBJECT_POST, $id, '', $probe, $provider, $this->blog, $id, array(), $this->site, array() ) );

		if ( 'ok' !== $snapshot['status'] ) {
			return array(
				'status' => 'refused',
				'code'   => $snapshot['code'],
				'item'   => null,
			);
		}

		$plan  = Planner::field_changes( $conversion->focus, $snapshot['values'], array(), $mode, Provider::TARGET_FOCUS );
		$notes = array_merge( $notes, $plan['losses'] );

		return array(
			'status' => 'ok',
			'code'   => '',
			'item'   => array() === $plan['fields'] ? null : Item::make( $index, Item::TARGET_FOCUS, Item::OBJECT_POST, $id, '', $plan['fields'], $provider, $this->blog, $id, Conversion::keys_of( $conversion->focus ), $this->site, array() ),
		);
	}

	/**
	 * The item of the typed schema entries of one post: every wanted entry is given the next free identifier of the document, read strictly by the typed
	 * model (an entry that the model refuses is left out and reported), and an entry that the document already has (the same type and fields) is left out.
	 *
	 * @param string           $provider   A Provider identifier.
	 * @param int              $id         The post ID.
	 * @param Conversion       $conversion The conversion.
	 * @param int              $index      The index of the item.
	 * @param array<int, Loss> $notes      The notes of the planning, appended to.
	 *
	 * @phpstan-param list<Loss> $notes
	 */
	private function schema_item( string $provider, int $id, Conversion $conversion, int $index, array &$notes ): ?Item {
		if ( null === $this->schema ) {
			return null;
		}

		$snapshot = $this->schema->snapshot( $id );

		if ( null === $snapshot || ! $snapshot['writable'] ) {
			$notes[] = new Loss( Code::BLOCKED_DOCUMENT, '', 'schema' );

			return null;
		}

		$used     = array();
		$existing = array();

		foreach ( $snapshot['entries'] as $entry ) {
			if ( isset( $entry['id'] ) && is_string( $entry['id'] ) ) {
				$used[ $entry['id'] ] = true;
			}

			$existing[ Canon::hash( array( $entry['type'] ?? '', $entry['fields'] ?? array() ) ) ] = true;
		}

		$planned = array();
		$counter = 0;

		foreach ( $conversion->entries as $wanted ) {
			if ( isset( $existing[ Canon::hash( array( $wanted['type'] ?? '', $wanted['fields'] ?? array() ) ) ] ) ) {
				continue;
			}

			do {
				++$counter;
				$entry_id = 'i' . $counter;
			} while ( isset( $used[ $entry_id ] ) );

			$used[ $entry_id ] = true;

			$read = Entry::read( array( 'id' => $entry_id ) + $wanted, false, '', true );

			if ( null === $read['entry'] || array() !== $read['issues'] ) {
				$notes[] = new Loss( Code::SCHEMA_FIELD, '', Loss::safe( 'entry_refused:' . ( array() === $read['issues'] ? 'entry' : $read['issues'][0]->code ) ) );

				continue;
			}

			$planned[] = $read['entry']->to_array();
		}

		if ( array() === $planned ) {
			return null;
		}

		$text = Canon::encode( $planned );

		if ( null === $text ) {
			return null;
		}

		return Item::make( $index, Item::TARGET_SCHEMA, Item::OBJECT_POST, $id, '', array( new FieldChange( 'doc', null, $text, 'schema', 'a' ) ), $provider, $this->blog, $id, array( 'schema' ), $this->site, array() );
	}

	/**
	 * The documents the import may write: the asked-for ones that exist for the kind of object.
	 *
	 * @param array<string, mixed> $params The parameters.
	 * @param bool                 $terms  Whether the objects are terms.
	 * @return list<string>
	 */
	private function targets( array $params, bool $terms ): array {
		$asked   = isset( $params['targets'] ) && is_array( $params['targets'] ) ? $params['targets'] : array( Provider::TARGET_SEO, Provider::TARGET_FOCUS );
		$targets = array();

		foreach ( Provider::TARGETS as $target ) {
			if ( in_array( $target, $asked, true ) && ( ! $terms || Provider::TARGET_SEO === $target ) ) {
				$targets[] = $target;
			}
		}

		return array() === $targets ? array( Provider::TARGET_SEO ) : $targets;
	}

	/**
	 * Adds the losses of an object to the counters by word.
	 *
	 * @param array<string, mixed> $stats  The counters.
	 * @param array<int, Loss>     $losses The losses.
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	private function count( array &$stats, array $losses ): void {
		foreach ( $losses as $loss ) {
			$stats['losses'][ $loss->code ] = ( $stats['losses'][ $loss->code ] ?? 0 ) + 1;
		}
	}
}
